<?php

declare(strict_types=1);

use App\Enums\LedgerType;
use App\Models\Account;
use App\Models\LedgerEntry;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

it("charges the user's account and returns the new balance", function (): void {
    $user = createUser(initialBalance: 200);

    $data = ['amount' => 1000];

    post(route('api.v1.credit.charges.store'), $data, authHeader($user))
        ->assertCreated()
        ->assertJson([
            'balance' => 1200, // 1000 + previous 200
        ]);

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 1200, // 1000 + previous 200
    ]);

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'type' => LedgerType::Charge,
        'amount' => 1000,
    ]);
});

it('only accepts a positive integer as the amount', function (mixed $amount): void {
    $user = createUser(initialBalance: 200);

    $data = ['amount' => $amount];

    post(route('api.v1.credit.charges.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
})->with([
    'null' => ['amount' => null],
    'float' => ['amount' => 23.2],
    'negative' => ['amount' => -10],
]);
