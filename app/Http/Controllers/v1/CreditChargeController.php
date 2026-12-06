<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\ChargeAccountAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreditChargeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

final class CreditChargeController extends Controller
{
    public function store(StoreCreditChargeRequest $request, ChargeAccountAction $chargeAccount): JsonResponse
    {
        $user = $this->resolveUser($request);

        $validated = $request->safe();

        $balance = $chargeAccount->handle($user, (int) Arr::get($validated, 'amount'));

        return response()->json(
            data: ['balance' => $balance],
            status: Response::HTTP_CREATED
        );
    }
}
