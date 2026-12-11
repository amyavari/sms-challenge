<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RefundFailedChunkAction;
use App\Contracts\ProviderSelector;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Facades\Operator;
use App\Logging\AppLogger;
use App\Models\Batch;
use App\Models\Message;
use App\Services\ProviderLatencyTracker;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SendExpressMessagesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const string EXPIRED_ERROR = 'express_expired';

    private const string TIMEOUT_ERROR = 'express_timeout';

    private const string UNAVAILABLE_ERROR = 'express_unavailable';

    private bool $hasMoreMessages = false;

    private int $chunkSize;

    public function __construct()
    {
        $this->chunkSize = max(1, config()->integer('messages.express_batch_size'));
    }

    public function uniqueId(): string
    {
        return 'send-express-messages';
    }

    public function uniqueFor(): int
    {
        return config()->integer('messages.express_unique_for');
    }

    public function handle(
        ProviderSelector $providerSelector,
        ProviderLatencyTracker $latencyTracker,
        RefundFailedChunkAction $refundFailedChunk,
        AppLogger $logger,
    ): void {
        $logger->start();
        Context::add('job_id', (string) Str::uuid());

        $logger->info('queue.job.started', [
            'job' => self::class,
            'queue' => $this->queue,
        ]);

        $chunkId = $this->newChunkId();

        $messages = $this->claimChunk($chunkId);

        if ($messages->isEmpty()) {
            $logger->info('queue.job.empty');

            return;
        }

        $this->dispatchNextChunk();

        $expiresAt = $this->earliestExpiry($messages);

        $failedReason = $this->isExpired($expiresAt)
            ? self::EXPIRED_ERROR
            : $this->sendChunkWithFailover($messages, $chunkId, $expiresAt, $providerSelector, $latencyTracker, $logger);

        if ($failedReason !== null) {
            $logger->warning(
                $failedReason === self::EXPIRED_ERROR ? 'sms.chunk.expired' : 'sms.chunk.failed',
                [
                    'chunk_id' => $chunkId,
                    'messages_count' => $messages->count(),
                    'batch_count' => $messages->pluck('batch_id')->unique()->count(),
                    'reason' => $failedReason,
                ],
            );

            $this->refundChunkBatches($messages, $chunkId, $failedReason, $refundFailedChunk);

            $logger->info('queue.job.completed', [
                'messages_count' => $messages->count(),
            ]);

            return;
        }

        $this->markChunkAsSuccessful($chunkId, $messages);

        $logger->info('queue.job.completed', [
            'messages_count' => $messages->count(),
        ]);
    }

    private function newChunkId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @return Collection<int, Message>
     */
    private function claimChunk(string $chunkId): Collection
    {
        return DB::transaction(function () use ($chunkId): Collection {
            $messages = $this->getQueuedMessages();

            $uniqueMessages = $messages->unique('recipient')->values();

            $this->markMessagesAsProcessing($uniqueMessages, $chunkId);

            return $uniqueMessages;
        });
    }

    /**
     * @return Collection<int, Message>
     */
    private function getQueuedMessages(): Collection
    {
        $lookback = config()->integer('messages.express_lookback_seconds');

        $messages = Message::query()
            ->with('batch:id,user_id,text,created_at')
            ->where('type', SmsType::Express)
            ->where('status', SentStatus::Queued)
            ->where('created_at', '>=', now()->subSeconds($lookback))
            ->oldest()
            ->orderBy('id')
            ->limit($this->chunkSize + 1) // `+ 1` to know whether another chunk exists
            ->lock('FOR UPDATE SKIP LOCKED')
            ->select(['id', 'batch_id', 'recipient', 'expires_at', 'created_at'])
            ->get();

        $this->hasMoreMessages = $messages->count() > $this->chunkSize;

        return $messages->take($this->chunkSize);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function markMessagesAsProcessing(Collection $messages, string $chunkId): void
    {
        $times = $messages->pluck('created_at');

        Message::query()
            ->whereIn('id', $messages->modelKeys())
            ->whereBetween('created_at', [$times->min(), $times->max()])
            ->update([
                'chunk_id' => $chunkId,
                'status' => SentStatus::Processing,
                'sent_at' => now(),
            ]);
    }

    private function dispatchNextChunk(): void
    {
        if ($this->hasMoreMessages) {
            dispatch(new self())->onQueue('express');
        }
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function earliestExpiry(Collection $messages): ?CarbonInterface
    {
        $earliest = null;

        foreach ($messages as $message) {
            $expiresAt = $message->expires_at;

            if ($expiresAt === null) {
                continue;
            }

            if ($earliest === null || $expiresAt->lessThan($earliest)) {
                $earliest = $expiresAt;
            }
        }

        return $earliest;
    }

    private function isExpired(?CarbonInterface $expiresAt): bool
    {
        return $expiresAt instanceof CarbonInterface && $expiresAt->lessThanOrEqualTo(now());
    }

    /**
     * Send the chunk to the next untried provider until one accepts or all fail.
     *
     * @param  Collection<int, Message>  $messages
     * @return string|null The failure reason, or null when the chunk was sent.
     */
    private function sendChunkWithFailover(
        Collection $messages,
        string $chunkId,
        ?CarbonInterface $expiresAt,
        ProviderSelector $providerSelector,
        ProviderLatencyTracker $latencyTracker,
        AppLogger $logger,
    ): ?string {
        $operatorMessages = $this->buildMessages($messages);
        $triedProviders = [];
        $lastFailure = null;

        while (true) {
            $provider = $providerSelector->select($triedProviders);

            if ($provider === null) {
                return $lastFailure ?? self::UNAVAILABLE_ERROR;
            }

            $operator = Operator::driver($provider);
            $startedAt = $this->getNowMilliseconds();
            $timedOut = false;

            try {
                $operator->sendExpress($chunkId, $operatorMessages);
            } catch (ConnectionException) {
                $timedOut = true;
            }

            $durationMs = $this->elapsedMillisecondsSince($startedAt);

            if (! $timedOut && $operator->successful()) {
                $latencyTracker->record($provider, $durationMs);

                $logger->info('sms.chunk.sent', [
                    'chunk_id' => $chunkId,
                    'provider' => $provider,
                    'messages_count' => $messages->count(),
                    'batch_count' => $messages->pluck('batch_id')->unique()->count(),
                    'duration_ms' => $durationMs,
                ]);

                return null;
            }

            $this->recordFailedAttempt(
                $chunkId,
                $provider,
                $timedOut ? 'timeout' : 'rejected',
                $latencyTracker,
                $logger,
                $durationMs,
            );

            $triedProviders[] = $provider;
            $lastFailure = $timedOut
                ? self::TIMEOUT_ERROR
                : sprintf('%s - %s', $operator->errorCode(), $operator->error());

            if ($this->isExpired($expiresAt)) {
                return self::EXPIRED_ERROR;
            }
        }
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return array<string, string>
     */
    private function buildMessages(Collection $messages): array
    {
        return $messages
            ->mapWithKeys(fn (Message $message): array => [$message->recipient => $message->batch->text])
            ->all();
    }

    private function getNowMilliseconds(): float
    {
        return now()->getPreciseTimestamp(3);
    }

    private function elapsedMillisecondsSince(float $startedAt): int
    {
        return (int) round($this->getNowMilliseconds() - $startedAt);
    }

    private function recordFailedAttempt(
        string $chunkId,
        string $provider,
        string $reason,
        ProviderLatencyTracker $latencyTracker,
        AppLogger $logger,
        int $durationMs,
    ): void {
        $logger->warning('sms.provider.failed', [
            'chunk_id' => $chunkId,
            'provider' => $provider,
            'reason' => $reason,
            'duration_ms' => $durationMs,
        ]);

        $latencyTracker->recordFailure($provider);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function markChunkAsSuccessful(string $chunkId, Collection $messages): void
    {
        $times = $messages->pluck('created_at');

        Message::query()
            ->where('chunk_id', $chunkId)
            ->where('status', SentStatus::Processing)
            ->whereBetween('created_at', [$times->min(), $times->max()])
            ->update([
                'status' => SentStatus::Successful,
                'failed_reason' => null,
                'sent_at' => now(),
            ]);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function refundChunkBatches(
        Collection $messages,
        string $chunkId,
        string $reason,
        RefundFailedChunkAction $refundFailedChunk,
    ): void {
        $messages
            ->map(fn (Message $message): Batch => $message->batch)
            ->unique('id')
            ->each(fn (Batch $batch) => $refundFailedChunk->handle($batch, $chunkId, $reason));
    }
}
