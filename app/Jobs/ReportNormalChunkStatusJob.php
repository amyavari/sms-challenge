<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Batch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReportNormalChunkStatusJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Batch $batch,
        public readonly string $chunkId,
    ) {}

    public function handle(): void
    {
        // TODO: implement the workflow described below.

        /**
         * Planned workflow:
         * 1. Ask the operator for the chunk status: chunkStatus($chunkId).
         * 2. successful() === true  -> mark the chunk's messages as successful.
         * 3. successful() === false -> refund the chunk through RefundFailedChunkAction
         *    (marks them as failed with the operator error).
         * 4. If the operator never received the chunk, put its messages back to queued,
         *    remove chunk_ID for them and dispatch SendNormalMessagesJob for the batch again.
         */
    }
}
