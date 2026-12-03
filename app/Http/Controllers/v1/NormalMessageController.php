<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Actions\StoreNormalMessageAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreNormalMessageRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class NormalMessageController extends Controller
{
    public function store(StoreNormalMessageRequest $request, StoreNormalMessageAction $storeNormalMessage): JsonResponse
    {
        $user = $this->resolveUser($request);
        $validated = $request->collect();

        $batchId = $storeNormalMessage->handle($user, $validated);

        return response()->json(
            ['batch_id' => $batchId],
            Response::HTTP_ACCEPTED
        );
    }
}
