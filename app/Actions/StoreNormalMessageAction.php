<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SmsType;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class StoreNormalMessageAction
{
    public function __construct(
        private StoreMessagesAction $storeMessage
    ) {}

    /**
     * @param  Collection<string, mixed>  $data
     */
    public function handle(User $user, Collection $data): string
    {
        return DB::transaction(function () use ($user, $data): string {
            $recipientsNumber = count($data->get('recipients'));
            $totalCost = $recipientsNumber * config()->integer('billing.sms_price');

            $batch = $user->batches()->create([
                'reference' => $data->get('reference'),
                'text' => $data->get('message'),
                'type' => SmsType::Normal,
                'recipients_count' => $recipientsNumber,
                'total_cost' => $totalCost,
            ]);

            $this->storeMessage->handle($user, $batch, $data->get('recipients'), SmsType::Normal);

            return $batch->getKey();
        });
    }
}
