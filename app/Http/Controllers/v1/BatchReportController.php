<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Enums\SentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BatchResource;
use App\Models\Batch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class BatchReportController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->resolveUser($request);
        $perPage = $this->perPage($request);

        $paginator = $user->batches()
            ->latest()
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        $paginator->withQueryString()->appends(['per_page' => $perPage]);

        return BatchResource::collection($paginator);
    }

    public function show(Request $request, Batch $batch): BatchResource
    {
        $user = $this->resolveUser($request);

        if ($batch->user_id !== $user->getKey()) {
            $this->logger->warning('security.access_denied', [
                'user_id' => $user->getKey(),
                'batch_id' => $batch->getKey(),
                'resource' => 'batch',
            ]);

            abort(Response::HTTP_NOT_FOUND);
        }

        return BatchResource::make($batch)
            ->additional([
                'meta' => [
                    'summary' => [
                        'status_counts' => $this->statusCounts($batch),
                    ],
                ],
            ]);
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(Batch $batch): array
    {
        $rawCounts = $batch->messages()
            ->where('created_at', $batch->created_at)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return Arr::mapWithKeys(
            SentStatus::cases(),
            fn (SentStatus $status): array => [
                $status->value => (int) $rawCounts->get($status->value, 0),
            ],
        );
    }
}
