<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SmsType;
use App\Jobs\SendExpressMessagesJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CreateExpressBatchAction
{
    public function __construct(
        private InsertBatchMessagesAction $insertBatchMessages,
        private DeductAccountBalanceAction $deductAccountBalance,
    ) {}

    /**
     * @param  Collection<string, mixed>  $data
     * @return array{batch_id: string, total_cost: int}
     */
    public function handle(User $user, Collection $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $totalCost = config()->integer('billing.sms_price');

            $batch = $user->batches()->createOrFirst(
                ['reference' => $data->get('reference')],
                [
                    'text' => $data->get('message'),
                    'type' => SmsType::Express,
                    'recipients_count' => 1,
                    'total_cost' => $totalCost,
                ],
            );

            if ($batch->wasRecentlyCreated) {
                $this->deductAccountBalance->handle($user, $batch, $totalCost);

                $this->insertBatchMessages->handle(
                    $batch,
                    $this->normalizeRecipientToList($data),
                    SmsType::Express,
                    $this->resolveExpiresAt($data)
                );

                dispatch(new SendExpressMessagesJob())->onQueue('express');
            }

            return [
                'batch_id' => $batch->getKey(),
                'total_cost' => $batch->total_cost,
            ];
        });
    }

    /**
     * @param  Collection<string, mixed>  $data
     * @return array<string>
     */
    private function normalizeRecipientToList(Collection $data): array
    {
        return [(string) $data->get('recipient')];
    }

    /**
     * @param  Collection<string, mixed>  $data
     */
    private function resolveExpiresAt(Collection $data): CarbonInterface
    {
        $expiresAt = $data->get('expires_at');

        return is_string($expiresAt)
               ? CarbonImmutable::parse($expiresAt)
               : now()->addSeconds(config()->integer('messages.express_give_up_after'));
    }
}
