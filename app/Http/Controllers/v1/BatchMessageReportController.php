<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Batch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

final class BatchMessageReportController extends Controller
{
    public function index(Request $request, Batch $batch): AnonymousResourceCollection
    {
        $user = $this->resolveUser($request);

        if ($batch->user_id !== $user->getKey()) {
            $this->logger->warning('security.access_denied', [
                'user_id' => $user->getKey(),
                'batch_id' => $batch->getKey(),
                'resource' => 'batch_messages',
            ]);

            abort(Response::HTTP_NOT_FOUND);
        }

        $perPage = $this->perPage($request);

        $paginator = $batch->messages()
            ->where('created_at', $batch->created_at)
            ->orderBy('id')
            ->cursorPaginate($perPage);

        $paginator->withQueryString()->appends(['per_page' => $perPage]);

        return MessageResource::collection($paginator);
    }
}
