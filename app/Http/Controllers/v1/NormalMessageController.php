<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\CreateNormalBatchAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreNormalMessageRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class NormalMessageController extends Controller
{
    public function store(StoreNormalMessageRequest $request, CreateNormalBatchAction $createNormalBatch): JsonResponse
    {
        $user = $this->resolveUser($request);
        $validated = $request->safe()->collect();

        $result = $createNormalBatch->handle($user, $validated);

        return response()->json([
            ...$result,
            'currency' => config()->string('billing.currency'),
        ], Response::HTTP_ACCEPTED);
    }
}
