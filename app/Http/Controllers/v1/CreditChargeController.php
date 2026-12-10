<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\ChargeAccountAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreditChargeRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class CreditChargeController extends Controller
{
    public function store(StoreCreditChargeRequest $request, ChargeAccountAction $chargeAccount): JsonResponse
    {
        $user = $this->resolveUser($request);

        $balance = $chargeAccount->handle($user, $request->toDto());

        return response()->json(
            data: ['balance' => $balance],
            status: Response::HTTP_CREATED
        );
    }
}
