<?php

declare(strict_types=1);

namespace App\Actions;

use App\Dtos\StoreNormalMessageDto;
use App\Enums\SmsType;
use App\Jobs\SendNormalMessagesJob;
use App\Logging\AppLogger;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CreateNormalBatchAction
{
    public function __construct(
        private InsertBatchMessagesAction $insertBatchMessages,
        private DeductAccountBalanceAction $deductAccountBalance,
        private AppLogger $logger,
    ) {}

    /**
     * @return array{batch_id: string, total_sms: int, duplicates_removed: int, total_cost: int}
     */
    public function handle(User $user, StoreNormalMessageDto $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $allRecipients = $data->recipients;

            $recipients = $this->uniqueRecipients($allRecipients);
            $totalCost = $this->calculateTotalCost($recipients->count());
            $duplicatesRemoved = $this->countDuplicatesRemoved($allRecipients, $recipients);

            $batch = $user->batches()->createOrFirst(
                ['reference' => $data->reference],
                [
                    'text' => $data->message,
                    'type' => SmsType::Normal,
                    'recipients_count' => $recipients->count(),
                    'total_cost' => $totalCost,
                ],
            );

            if ($batch->wasRecentlyCreated) {
                $this->deductAccountBalance->handle($user, $batch, $totalCost);

                $this->insertBatchMessages->handle($batch, $recipients->all(), SmsType::Normal);

                dispatch(new SendNormalMessagesJob($batch))->onQueue('normal');
            }

            DB::afterCommit(fn () => $this->logger->info('sms.batch.accepted', [
                'batch_id' => $batch->getKey(),
                'user_id' => $user->getKey(),
                'type' => SmsType::Normal->value,
                'recipients_count' => $batch->recipients_count,
                'total_cost' => $batch->total_cost,
                'duplicates_removed' => $duplicatesRemoved,
                'created' => $batch->wasRecentlyCreated,
            ]));

            return [
                'batch_id' => $batch->getKey(),
                'total_sms' => $batch->recipients_count,
                'duplicates_removed' => $duplicatesRemoved,
                'total_cost' => $batch->total_cost,
            ];
        });
    }

    /**
     * @param  array<string>  $recipients
     * @return Collection<int, string>
     */
    private function uniqueRecipients(array $recipients): Collection
    {
        return collect($recipients)->unique()->values();
    }

    /**
     * @param  array<string>  $recipients
     * @param  Collection<int, string>  $uniqueRecipients
     */
    private function countDuplicatesRemoved(array $recipients, Collection $uniqueRecipients): int
    {
        return count($recipients) - $uniqueRecipients->count();
    }

    private function calculateTotalCost(int $recipientsCount): int
    {
        return $recipientsCount * config()->integer('billing.sms_price');
    }
}
