<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RefundFailedChunkAction;
use App\Enums\SentStatus;
use App\Facades\Operator;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

#[DeleteWhenMissingModels]
#[Tries(30)]
final class SendNormalMessagesJob implements ShouldQueue
{
    use Queueable;

    private bool $hasMoreMessages = false;

    private int $chunkSize;

    public function __construct(
        public readonly Batch $batch,
    ) {
        $this->chunkSize = max(1, config()->integer('messages.max_batch_size')); // Can't be less than 1
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            new WithoutOverlapping($this->batch->user_id)
                ->releaseAfter(5)
                ->expireAfter(120),
        ];
    }

    public function handle(RefundFailedChunkAction $refundFailedChunk): void
    {
        $chunkId = $this->newChunkId();

        $messages = $this->claimChunk($chunkId);

        if ($messages === []) {
            return;
        }

        $operator = Operator::driver();

        try {
            $operator->sendNormal($chunkId, $messages);
        } catch (ConnectionException $connectionException) {
            Log::warning('sms.chunk.unknown', [
                'batch_id' => $this->batch->getKey(),
                'chunk_id' => $chunkId,
                'error' => $connectionException->getMessage(),
                'operator' => $operator::class,
            ]);

            $this->updateChunkStatus($chunkId, SentStatus::Unknown);

            $this->dispatchChunkStatusReport($chunkId);

            $this->dispatchNextChunk();

            return;
        }

        if ($operator->successful()) {
            $this->updateChunkStatus($chunkId, SentStatus::Successful);
        } else {
            $failedReason = sprintf('%s - %s', $operator->errorCode(), $operator->error());

            $refundFailedChunk->handle($this->batch, $chunkId, $failedReason);
        }

        $this->dispatchNextChunk();
    }

    private function newChunkId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @return array<string, string>
     */
    private function claimChunk(string $chunkId): array
    {
        return DB::transaction(function () use ($chunkId): array {
            $messages = $this->getQueuedMessages();

            if ($messages->isEmpty()) {
                return [];
            }

            $this->markMessagesAsProcessing($messages, $chunkId);

            return $this->buildOperatorMessages($messages);
        });
    }

    /**
     * @return Collection<int, Message>
     */
    private function getQueuedMessages(): Collection
    {
        $messages = $this->batch->messages()
            ->where('created_at', $this->batch->created_at)
            ->where('status', SentStatus::Queued)
            ->orderBy('id')
            ->limit($this->chunkSize + 1) // `+ 1` to know whether another chunk exists
            ->select(['id', 'recipient'])
            ->get();

        $this->hasMoreMessages = $messages->count() > $this->chunkSize;

        return $messages->take($this->chunkSize);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function markMessagesAsProcessing(Collection $messages, string $chunkId): void
    {
        $this->batch->messages()
            ->where('created_at', $this->batch->created_at)
            ->whereIn('id', $messages->modelKeys())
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
    private function buildOperatorMessages(Collection $messages): array
    {
        return $messages
            ->mapWithKeys(fn (Message $message): array => [$message->recipient => $this->batch->text])
            ->all();
    }

    private function updateChunkStatus(string $chunkId, SentStatus $status, ?string $reason = null): void
    {
        $this->batch->messages()
            ->where('created_at', $this->batch->created_at)
            ->where('chunk_id', $chunkId)
            ->where('status', SentStatus::Processing)
            ->update([
                'status' => $status,
                'failed_reason' => $reason,
            ]);
    }

    private function dispatchChunkStatusReport(string $chunkId): void
    {
        $delay = config()->integer('messages.report_delay_seconds');

        dispatch(new ReportNormalChunkStatusJob($this->batch, $chunkId))
            ->delay(now()->addSeconds($delay))
            ->onQueue('normal');
    }

    private function dispatchNextChunk(): void
    {
        if ($this->hasMoreMessages) {
            dispatch(new self($this->batch))->onQueue('normal');
        }
    }
}
