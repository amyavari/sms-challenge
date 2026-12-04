<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\ProviderSelector;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Facades\Operator;
use App\Models\Message;
use App\Services\ProviderLatencyTracker;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SendExpressMessagesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private bool $hasMoreMessages = false;

    private int $chunkSize;

    /**
     * @param  array<string>  $skippedProviders
     */
    public function __construct(
        public readonly ?string $chunkId = null,
        public readonly array $skippedProviders = [],
    ) {
        $this->chunkSize = max(1, config()->integer('messages.express_batch_size'));
    }

    public function uniqueId(): string
    {
        return $this->chunkId === null
            ? 'send-express-messages'
            : 'send-express-chunk:'.$this->chunkId;
    }

    public function uniqueFor(): int
    {
        return config()->integer('messages.express_unique_for');
    }

    public function handle(
        ProviderSelector $providerSelector,
        ProviderLatencyTracker $latencyTracker,
    ): void {
        if ($this->chunkId !== null) {
            // Chunk-scoped retries are implemented in the next commit.
            return;
        }

        $chunkId = $this->newChunkId();

        $messages = $this->claimChunk($chunkId);

        if ($messages->isEmpty()) {
            return;
        }

        $this->dispatchNextChunk();

        $provider = $providerSelector->select($this->skippedProviders);

        if ($provider === null) {
            $this->updateChunkStatus($chunkId, SentStatus::Failed, 'express_unavailable');

            return;
        }

        $operator = Operator::driver($provider);
        $startedAt = now()->getPreciseTimestamp(3);

        $operator->sendExpress($chunkId, $this->buildMessages($messages));

        $elapsedMs = (int) round(now()->getPreciseTimestamp(3) - $startedAt);

        $latencyTracker->record($provider, $elapsedMs);

        if ($operator->successful()) {
            $this->updateChunkStatus($chunkId, SentStatus::Successful);

            return;
        }

        $failedReason = sprintf('%s - %s', $operator->errorCode(), $operator->error());

        $this->updateChunkStatus($chunkId, SentStatus::Failed, $failedReason);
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
            $messages = Message::query()
                ->with('batch')
                ->where('type', SmsType::Express)
                ->where('status', SentStatus::Queued)
                ->oldest()
                ->orderBy('id')
                ->limit($this->chunkSize + 1) // `+ 1` to know whether another chunk exists
                ->lock('for update skip locked')
                ->get();

            if ($messages->isEmpty()) {
                return $messages;
            }

            $this->hasMoreMessages = $messages->count() > $this->chunkSize;

            $uniqueMessages = $messages->take($this->chunkSize)->unique('recipient')->values();

            $this->markMessagesAsProcessing($uniqueMessages, $chunkId);

            return $uniqueMessages;
        });
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function markMessagesAsProcessing(Collection $messages, string $chunkId): void
    {
        Message::query()
            ->whereIn('id', $messages->pluck('id'))
            ->update([
                'chunk_id' => $chunkId,
                'status' => SentStatus::Processing,
                'sent_at' => now(),
            ]);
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

    private function updateChunkStatus(string $chunkId, SentStatus $status, ?string $reason = null): void
    {
        Message::query()
            ->where('chunk_id', $chunkId)
            ->where('status', SentStatus::Processing)
            ->update([
                'status' => $status,
                'failed_reason' => $reason,
            ]);
    }

    private function dispatchNextChunk(): void
    {
        if ($this->hasMoreMessages) {
            dispatch(new self())->onQueue('express');
        }
    }
}
