<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class CreateUserAction
{
    public function __construct(
        private CreateAccountAction $createAccount
    ) {}

    public function handle(): User
    {
        return DB::transaction(function (): User {
            $user = User::factory()->create();

            $this->createAccount->handle($user);

            return $user;
        });
    }
}
