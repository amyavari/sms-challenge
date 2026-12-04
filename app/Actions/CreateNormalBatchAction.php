<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SmsType;
use App\Jobs\SendNormalMessagesJob;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CreateNormalBatchAction
{
    public function __construct(
        private InsertBatchMessagesAction $insertBatchMessages,
        private DeductAccountBalanceAction $deductAccountBalance,
    ) {}

    /**
     * @param  Collection<string, mixed>  $data
     * @return array{batch_id: string, total_sms: int, duplicates_removed: int, total_cost: int}
     */
    public function handle(User $user, Collection $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            /** @var array<string> $allRecipients */
            $allRecipients = $data->get('recipients');

            $recipients = $this->uniqueRecipients($allRecipients);
            $totalCost = $this->calculateTotalCost($recipients->count());
            $duplicatesRemoved = $this->countDuplicatesRemoved($allRecipients, $recipients);

            $batch = $user->batches()->createOrFirst(
                ['reference' => $data->get('reference')],
                [
                    'text' => $data->get('message'),
                    'type' => SmsType::Normal,
                    'recipients_count' => $recipients->count(),
                    'total_cost' => $totalCost,
                ],
            );

            if ($batch->wasRecentlyCreated) {
                $this->deductAccountBalance->handle($user, $batch, $totalCost);

                $this->insertBatchMessages->handle($batch, $recipients->all(), SmsType::Normal);

                dispatch(new SendNormalMessagesJob((string) $batch->getKey()))->onQueue('normal');
            }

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
