<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SentStatus;
use App\Models\Batch;
use Illuminate\Support\Facades\DB;

final readonly class RefundFailedChunkAction
{
    public function __construct(
        private RefundAccountBalanceAction $refundAccountBalance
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
        });
    }
}
