<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Facades\Config;

use function Pest\Laravel\get;

it("returns user's credit", function (): void {
    Config::set('billing.currency', 'Rial');
    Config::set('billing.sms_price', 10);

    $user = User::factory()->has(Account::factory(['balance' => 200]))->create();

    $header = ['X-User-Id' => $user->getKey()];

    get(route('api.v1.credit.show'), $header)
        ->assertOk()
        ->assertJson([
            'balance' => 200,
            'remaining_sms' => 20,
            'sms_price' => 10,
            'currency' => 'Rial',
        ]);
});
