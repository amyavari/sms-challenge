<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\RefundFailedChunkAction;
use App\Enums\SentStatus;
use App\Facades\Operator;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class SendNormalMessagesJob implements ShouldQueue
{
    use Queueable;

    private bool $hasMoreMessages = false;

    private int $chunkSize;

    public function __construct(
        public readonly string $batchId,
    ) {
        $this->chunkSize = max(1, config()->integer('messages.max_batch_size')); // Can't be less than 1
    }

    public function handle(RefundFailedChunkAction $refundFailedChunk): void
    {
        $batch = $this->findBatch();

        if (! $batch instanceof Batch) {
            return;
        }

        $chunkId = $this->newChunkId();

        $messages = $this->claimChunk($batch, $chunkId);

        if ($messages === []) {
            return;
        }

        $operator = Operator::driver();

        try {
            $operator->sendNormal($chunkId, $messages);
        } catch (ConnectionException $connectionException) {
            Log::warning('Normal SMS chunk status is unknown after a timeout.', [
                'batch_id' => $batch->getKey(),
                'chunk_id' => $chunkId,
                'error' => $connectionException->getMessage(),
                'operator' => $operator::class,
            ]);

            $this->updateChunkStatus($chunkId, SentStatus::Unknown);

            $this->dispatchChunkStatusReport($batch, $chunkId);

            $this->dispatchNextChunk($batch);

            return;
        }

        if ($operator->successful()) {
            $this->updateChunkStatus($chunkId, SentStatus::Successful);
        } else {
            $failedReason = sprintf('%s - %s', $operator->errorCode(), $operator->error());

            $refundFailedChunk->handle($batch, $chunkId, $failedReason);
        }

        $this->dispatchNextChunk($batch);
    }

    private function findBatch(): ?Batch
    {
        return Batch::query()->find($this->batchId);
    }

    private function newChunkId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @return array<string, string>
     */
    private function claimChunk(Batch $batch, string $chunkId): array
    {
        return DB::transaction(function () use ($batch, $chunkId): array {
            $messages = $this->getQueuedMessages($batch);

            if ($messages->isEmpty()) {
                return [];
            }

            $this->markMessagesAsProcessing($batch, $messages, $chunkId);

            return $this->buildOperatorMessages($batch, $messages);
        });
    }

    /**
     * @return Collection<int, Message>
     */
    private function getQueuedMessages(Batch $batch): Collection
    {
        $messages = $batch->messages()
            ->where('status', SentStatus::Queued)
            ->orderBy('id')
            ->limit($this->chunkSize + 1) // `+ 1` to know whether another chunk exists
            ->get(['id', 'recipient']);

        $this->hasMoreMessages = $messages->count() > $this->chunkSize;

        return $messages->take($this->chunkSize);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function markMessagesAsProcessing(Batch $batch, Collection $messages, string $chunkId): void
    {
        $batch->messages()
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
    private function buildOperatorMessages(Batch $batch, Collection $messages): array
    {
        return $messages
            ->mapWithKeys(fn (Message $message): array => [$message->recipient => $batch->text])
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

    private function dispatchChunkStatusReport(Batch $batch, string $chunkId): void
    {
        $delay = config()->integer('messages.report_delay_seconds');

        dispatch(new ReportNormalChunkStatusJob($chunkId, (string) $batch->getKey()))
            ->delay(now()->addSeconds($delay))
            ->onQueue('normal');
    }

    private function dispatchNextChunk(Batch $batch): void
    {
        if ($this->hasMoreMessages) {
            dispatch(new self((string) $batch->getKey()))->onQueue('normal');
        }
    }
}
