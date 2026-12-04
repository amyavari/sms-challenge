<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\CreateExpressBatchAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExpressMessageRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class ExpressMessageController extends Controller
{
    public function store(StoreExpressMessageRequest $request, CreateExpressBatchAction $createExpressBatch): JsonResponse
    {
        $user = $this->resolveUser($request);
        $validated = $request->safe()->collect();

        $batchId = $createExpressBatch->handle($user, $validated);

        return response()->json(
            ['batch_id' => $batchId],
            Response::HTTP_ACCEPTED
        );
    }
}
