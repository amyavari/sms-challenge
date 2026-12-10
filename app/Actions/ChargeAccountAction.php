<?php

declare(strict_types=1);

namespace App\Actions;

use App\Dtos\StoreCreditChargeDto;
use App\Enums\LedgerType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class ChargeAccountAction
{
    public function __construct(
        private CreateLedgerEntryAction $createLedgerEntry
    ) {}

    public function handle(User $user, StoreCreditChargeDto $data): int
    {
        return DB::transaction(function () use ($user, $data): int {
            $this->createLedgerEntry->handle($user, LedgerType::Charge, $data->amount);

            $user->account()->increment('balance', $data->amount);

            return $user->account()->value('balance');
        });
    }
}
