<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

use function Pest\Laravel\get;

it("returns user's credit", function (): void {
    Config::set('billing.currency', 'Rial');
    Config::set('billing.sms_price', 10);

    $user = createUser(initialBalance: 200);

    get(route('api.v1.credit.show'), authHeader($user))
        ->assertOk()
        ->assertJson([
            'balance' => 200,
            'remaining_sms' => 20,
            'sms_price' => 10,
            'currency' => 'Rial',
        ]);
});
