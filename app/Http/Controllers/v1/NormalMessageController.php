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

        $result = $createNormalBatch->handle($user, $request->toDto());

        return response()->json(
            data: $this->withConfiguredCurrency($result),
            status: Response::HTTP_ACCEPTED,
        );
    }
}
