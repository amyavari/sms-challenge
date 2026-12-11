<?php

declare(strict_types=1);

namespace App\Actions;

use App\Dtos\StoreCreditChargeDto;
use App\Enums\LedgerType;
use App\Logging\AppLogger;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class ChargeAccountAction
{
    public function __construct(
        private CreateLedgerEntryAction $createLedgerEntry,
        private AppLogger $logger,
    ) {}

    public function handle(User $user, StoreCreditChargeDto $data): int
    {
        return DB::transaction(function () use ($user, $data): int {
            $this->createLedgerEntry->handle($user, LedgerType::Charge, $data->amount);

            $user->account()->increment('balance', $data->amount);

            $balance = $user->account()->value('balance');

            DB::afterCommit(fn () => $this->logger->info('credit.charged', [
                'user_id' => $user->getKey(),
                'amount' => $data->amount,
                'balance_after' => $balance,
            ]));

            return $balance;
        });
    }
}
