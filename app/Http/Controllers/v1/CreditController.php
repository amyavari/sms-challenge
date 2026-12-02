<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CreditController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $this->resolveUser($request);

        $balance = $user->account->balance;

        $smsPrice = config()->integer('billing.sms_price');
        $currency = config()->string('billing.currency');

        $remainingSms = (int) ($balance / $smsPrice);

        return response()->json([
            'balance' => $balance,
            'remaining_sms' => $remainingSms,
            'sms_price' => $smsPrice,
            'currency' => $currency,
        ]);
    }
}
