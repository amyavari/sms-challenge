<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RefundFailedChunkAction;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Jobs\ReportNormalChunkStatusJob;
use App\Jobs\SendExpressMessagesJob;
use App\Models\Message;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

#[Description('Recover SMS messages stuck in processing after a worker died')]
#[Signature('messages:sweep')]
final class SweepStuckMessagesCommand extends Command
{
    private const string EXPRESS_STUCK_REASON = 'express_stuck';

    public function handle(RefundFailedChunkAction $refundFailedChunk): int
    {
        $staleBefore = now()->subSeconds(config()->integer('messages.sweeper_stale_after_seconds'));
        $lookbackStart = now()->subSeconds(config()->integer('messages.sweeper_lookback_seconds')); // Bound created_at so TimescaleDB can skip old chunks
        $expressDeadline = now()->addSeconds(config()->integer('messages.sweeper_express_expiry_margin_seconds'));

        $normalMessageChunks = $this->stuckChunks(SmsType::Normal, $staleBefore, $lookbackStart);
        $expressMessageChunks = $this->stuckChunks(SmsType::Express, $staleBefore, $lookbackStart);

        $sweptChunks = $this->dispatchNormalChunkStatusReport($normalMessageChunks);
        $refundedChunks = $this->refundExpiringExpressChunks($expressMessageChunks, $expressDeadline, $refundFailedChunk);
        $requeuedChunks = $this->requeueExpressChunksWithTimeLeft($expressMessageChunks, $expressDeadline, $staleBefore, $lookbackStart);

        $this->info(sprintf('Swept %d normal chunk(s).', $sweptChunks));
        $this->info(sprintf('Refunded %d express chunk(s).', $refundedChunks));
        $this->info(sprintf('Requeued %d express chunk(s).', $requeuedChunks));

        return self::SUCCESS;
    }

    /**
     * @return EloquentCollection<int, Message>
     */
    private function stuckChunks(SmsType $type, CarbonInterface $staleBefore, CarbonInterface $lookbackStart): EloquentCollection
    {
        $scanLimit = config()->integer('messages.sweeper_scan_limit');

        return Message::query()
            ->with(['batch:id,user_id,created_at', 'batch.user:id']) // Refunds need the owner
            ->where('type', $type)
            ->where('status', SentStatus::Processing)
            ->whereNotNull('chunk_id')
            ->where('sent_at', '<=', $staleBefore)
            ->where('created_at', '>=', $lookbackStart)
            ->select(['batch_id', 'chunk_id', 'expires_at'])
            ->groupBy('batch_id', 'chunk_id', 'expires_at')
            ->orderBy(DB::raw('MIN(id)')) // oldest chunks first, so the next run makes progress
            ->limit($scanLimit)
            ->get();
    }

    /**
     * @param  EloquentCollection<int, Message>  $messages
     */
    private function dispatchNormalChunkStatusReport(EloquentCollection $messages): int
    {
        $messages->each(function (Message $message): void {
            dispatch(new ReportNormalChunkStatusJob($message->batch, (string) $message->chunk_id))
                ->onQueue('normal');
        });

        return $messages->count();
    }

    /**
     * @param  EloquentCollection<int, Message>  $messages
     */
    private function refundExpiringExpressChunks(
        EloquentCollection $messages,
        CarbonInterface $deadline,
        RefundFailedChunkAction $refundFailedChunk,
    ): int {
        return $messages
            ->filter(fn (Message $message): bool => $this->expiresBy($message, $deadline))
            ->each(fn (Message $message) => $this->refundExpressChunk($message, $refundFailedChunk))
            ->count();
    }

    /**
     * @param  EloquentCollection<int, Message>  $messages
     */
    private function requeueExpressChunksWithTimeLeft(
        EloquentCollection $messages,
        CarbonInterface $deadline,
        CarbonInterface $staleBefore,
        CarbonInterface $lookbackStart,
    ): int {
        $messagesWithTimeLeft = $messages->reject(
            fn (Message $message): bool => $this->expiresBy($message, $deadline),
        );

        if ($messagesWithTimeLeft->isEmpty()) {
            return 0;
        }

        Message::query()
            ->whereIn('chunk_id', $messagesWithTimeLeft->pluck('chunk_id'))
            ->where('type', SmsType::Express)
            ->where('status', SentStatus::Processing)
            ->where('sent_at', '<=', $staleBefore)
            ->where('created_at', '>=', $lookbackStart)
            ->update([
                'status' => SentStatus::Queued,
                'chunk_id' => null,
                'sent_at' => null,
                'failed_reason' => null,
            ]);

        dispatch(new SendExpressMessagesJob())->onQueue('express');

        return $messagesWithTimeLeft->count();
    }

    private function expiresBy(Message $message, CarbonInterface $deadline): bool
    {
        return $message->expires_at === null
            || $message->expires_at->lessThanOrEqualTo($deadline);
    }

    private function refundExpressChunk(Message $message, RefundFailedChunkAction $refundFailedChunk): void
    {
        $refundFailedChunk->handle($message->batch, (string) $message->chunk_id, self::EXPRESS_STUCK_REASON);
    }
}
