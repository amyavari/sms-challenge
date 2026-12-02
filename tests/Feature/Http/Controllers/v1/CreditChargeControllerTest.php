<?php

declare(strict_types=1);

use App\Enums\LedgerType;
use App\Models\Account;
use App\Models\LedgerEntry;
use App\Models\User;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

it("charges the user's account and returns the new balance", function (): void {
    $user = User::factory()->has(Account::factory(['balance' => 200]))->create();

    $data = ['amount' => 1000];
    $header = ['X-User-Id' => $user->getKey()];

    post(route('api.v1.credit.charges.store'), $data, $header)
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
    $user = User::factory()->has(Account::factory(['balance' => 200]))->create();

    post(
        uri: route('api.v1.credit.charges.store'),
        data: ['amount' => $amount],
        headers: ['X-User-Id' => $user->getKey()]
    )
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
})->with([
    'null' => ['amount' => null],
    'float' => ['amount' => 23.2],
    'negative' => ['amount' => -10],
]);
