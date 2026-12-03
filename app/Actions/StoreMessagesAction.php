<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class StoreMessagesAction
{
    /**
     * @param  array<string>  $recipients
     */
    public function handle(User $user, Batch $batch, array $recipients, SmsType $type): void
    {
        DB::transaction(function () use ($user, $batch, $recipients, $type): void {
            $now = now();
            $chunkSize = config()->integer('messages.insert_chunk_size');
            $table = Message::query()->getModel()->getTable();

            collect($recipients)
                ->chunk($chunkSize)
                ->each(fn (Collection $chunk) => DB::table($table)->insert(
                    $chunk->map(fn (string $recipient): array => [
                        'user_id' => $user->getKey(),
                        'batch_id' => $batch->getKey(),
                        'recipient' => $recipient,
                        'type' => $type->value,
                        'status' => SentStatus::Queued->value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all()
                ));
        });
    }
}
