<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class InsertBatchMessagesAction
{
    /**
     * @param  array<string>  $recipients
     */
    public function handle(Batch $batch, array $recipients, SmsType $type, ?CarbonInterface $expiresAt = null): void
    {
        DB::transaction(function () use ($batch, $recipients, $type, $expiresAt): void {
            $now = $batch->created_at ?? now();
            $chunkSize = config()->integer('messages.insert_chunk_size');
            $table = Message::query()->getModel()->getTable();

            collect($recipients)
                ->chunk($chunkSize)
                ->each(fn (Collection $chunk) => DB::table($table)->insert(
                    $chunk->map(fn (string $recipient): array => [
                        'user_id' => $batch->user_id,
                        'batch_id' => $batch->getKey(),
                        'recipient' => $recipient,
                        'type' => $type->value,
                        'status' => SentStatus::Queued->value,
                        'expires_at' => $expiresAt,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all()
                ));
        });
    }
}
