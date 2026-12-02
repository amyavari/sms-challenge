<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\ChargeAccountAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreditChargeRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class CreditChargeController extends Controller
{
    public function store(StoreCreditChargeRequest $request, ChargeAccountAction $chargeAccount): JsonResponse
    {
        $user = User::query()->find($request->header('X-User-Id'));
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $validated = $request->safe()->only('amount');

        $balance = $chargeAccount->handle($user, (int) $validated['amount']);

        return response()->json(
            data: ['balance' => $balance],
            status: Response::HTTP_CREATED
        );
    }
}
