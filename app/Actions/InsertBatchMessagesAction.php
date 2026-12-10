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
use LogicException;

final readonly class InsertBatchMessagesAction
{
    /**
     * @param  array<string>  $recipients
     */
    public function handle(Batch $batch, array $recipients, SmsType $type, ?CarbonInterface $expiresAt = null): void
    {
        DB::transaction(function () use ($batch, $recipients, $type, $expiresAt): void {
            // Every message of a batch shares the batch created_at, so every
            // later SELECT/UPDATE can include the Timescale partition predicate.
            $createdAt = $batch->created_at;

            throw_unless($createdAt instanceof CarbonInterface, LogicException::class, 'Cannot insert batch messages without the batch created_at timestamp.');

            $chunkSize = config()->integer('messages.insert_chunk_size');
            $table = (new Message)->getTable();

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
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ])->all()
                ));
        });
    }
}
