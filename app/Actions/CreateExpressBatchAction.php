<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SmsType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class CreateExpressBatchAction
{
    public function __construct(
        private InsertBatchMessagesAction $insertBatchMessages,
    ) {}

    /**
     * @param  Collection<string, mixed>  $data
     */
    public function handle(User $user, Collection $data): string
    {
        return DB::transaction(function () use ($user, $data): string {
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
                $this->insertBatchMessages->handle(
                    $batch,
                    $this->normalizeRecipientToList($data),
                    SmsType::Express,
                    $this->resolveExpiresAt($data)
                );
            }

            return $batch->getKey();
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
