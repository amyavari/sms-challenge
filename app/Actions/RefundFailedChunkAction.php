<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SentStatus;
use App\Logging\AppLogger;
use App\Models\Batch;
use Illuminate\Support\Facades\DB;

final readonly class RefundFailedChunkAction
{
    public function __construct(
        private RefundAccountBalanceAction $refundAccountBalance,
        private AppLogger $logger,
    ) {}

    public function handle(Batch $batch, string $chunkId, string $reason): void
    {
        DB::transaction(function () use ($batch, $chunkId, $reason): void {
            $failedMessages = $batch->messages()
                ->where('created_at', $batch->created_at)
                ->where('chunk_id', $chunkId)
                ->where('status', SentStatus::Processing)
                ->update([
                    'status' => SentStatus::Failed,
                    'failed_reason' => $reason,
                ]);

            if ($failedMessages === 0) {
                return;
            }

            $refundAmount = $failedMessages * config()->integer('billing.sms_price');

            $this->refundAccountBalance->handle($batch->user, $batch, $refundAmount, $chunkId);

            DB::afterCommit(fn () => $this->logger->info('sms.chunk.refunded', [
                'batch_id' => $batch->getKey(),
                'chunk_id' => $chunkId,
                'user_id' => $batch->user_id,
                'messages_failed' => $failedMessages,
                'refund_amount' => $refundAmount,
                'reason' => $reason,
            ]));
        });
    }
}
