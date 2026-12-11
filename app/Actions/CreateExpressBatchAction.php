<?php

declare(strict_types=1);

namespace App\Actions;

use App\Dtos\StoreExpressMessageDto;
use App\Enums\SmsType;
use App\Jobs\SendExpressMessagesJob;
use App\Logging\AppLogger;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final readonly class CreateExpressBatchAction
{
    public function __construct(
        private InsertBatchMessagesAction $insertBatchMessages,
        private DeductAccountBalanceAction $deductAccountBalance,
        private AppLogger $logger,
    ) {}

    /**
     * @return array{batch_id: string, total_cost: int}
     */
    public function handle(User $user, StoreExpressMessageDto $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $totalCost = config()->integer('billing.sms_price');

            $batch = $user->batches()->createOrFirst(
                ['reference' => $data->reference],
                [
                    'text' => $data->message,
                    'type' => SmsType::Express,
                    'recipients_count' => 1,
                    'total_cost' => $totalCost,
                ],
            );

            if ($batch->wasRecentlyCreated) {
                $this->deductAccountBalance->handle($user, $batch, $totalCost);

                $this->insertBatchMessages->handle(
                    $batch,
                    [$data->recipient],
                    SmsType::Express,
                    $this->resolveExpiresAt($data->expiresAt),
                );

                dispatch(new SendExpressMessagesJob())->onQueue('express');
            }

            DB::afterCommit(fn () => $this->logger->info('sms.batch.accepted', [
                'batch_id' => $batch->getKey(),
                'user_id' => $user->getKey(),
                'type' => SmsType::Express->value,
                'recipients_count' => 1,
                'total_cost' => $batch->total_cost,
                'duplicates_removed' => 0,
                'created' => $batch->wasRecentlyCreated,
            ]));

            return [
                'batch_id' => $batch->getKey(),
                'total_cost' => $batch->total_cost,
            ];
        });
    }

    private function resolveExpiresAt(?CarbonInterface $expiresAt): CarbonInterface
    {
        return $expiresAt ?? now()->addSeconds(config()->integer('messages.express_give_up_after'));
    }
}
