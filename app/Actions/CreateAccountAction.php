<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Account;
use App\Models\User;

final readonly class CreateAccountAction
{
    public function handle(User $user): Account
    {
        return $user->account()->create([
            'balance' => 0,
        ]);
    }
}
