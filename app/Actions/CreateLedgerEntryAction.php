<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\LedgerType;
use App\Models\LedgerEntry;
use App\Models\User;

final readonly class CreateLedgerEntryAction
{
    public function handle(User $user, LedgerType $type, int $amount): LedgerEntry
    {
        return $user->ledgerEntries()->create([
            'type' => $type,
            'amount' => $amount,
        ]);
    }
}
