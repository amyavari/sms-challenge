<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\LedgerType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class ChargeAccountAction
{
    public function __construct(
        private CreateLedgerEntryAction $createLedgerEntry
    ) {}

    public function handle(User $user, int $amount): int
    {
        return DB::transaction(function () use ($user, $amount): int {
            $this->createLedgerEntry->handle($user, LedgerType::Charge, $amount);

            $user->account()->update([
                'balance' => DB::raw("balance + {$amount}"),
            ]);

            return $user->account->balance;
        });
    }
}
