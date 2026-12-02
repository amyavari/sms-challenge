<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CreditController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = User::query()->find($request->header('X-User-Id'));
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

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
