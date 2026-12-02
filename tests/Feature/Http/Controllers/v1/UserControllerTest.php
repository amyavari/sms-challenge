<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\User;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

it('Creates user and returns their ID', function (): void {
    $response = post(route('api.v1.users.store'));

    $createdUser = User::query()->sole(); // This also assert there is one and only one user in the database.

    $response
        ->assertCreated()
        ->assertJson([
            'user_id' => $createdUser->getKey(),
        ]);
});

it('creates an account for the new user with balance equal to 0', function (): void {
    post(route('api.v1.users.store'));

    $createdUser = User::query()->sole();

    assertDatabaseHas(Account::class, [
        'user_id' => $createdUser->getKey(),
        'balance' => 0,
    ]);
});
