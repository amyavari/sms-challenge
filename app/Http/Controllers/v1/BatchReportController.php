<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1;

use App\Enums\SentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BatchResource;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class BatchReportController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->resolveUser($request);
        $perPage = $this->perPage($request);

        $paginator = $user->batches()->latest()
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        $paginator->withQueryString()->appends(['per_page' => $perPage]);

        return BatchResource::collection($paginator);
    }

    public function show(Request $request, Batch $batch): BatchResource
    {
        $user = $this->resolveUser($request);

        abort_if($batch->user_id !== $user->getKey(), Response::HTTP_NOT_FOUND);

        return BatchResource::make($batch)
            ->additional([
                'meta' => [
                    'summary' => [
                        'status_counts' => $this->statusCounts($batch),
                    ],
                ],
            ]);
    }

    private function perPage(Request $request): int
    {
        $default = config()->integer('reports.default_per_page');
        $max = config()->integer('reports.max_per_page');

        $requested = $request->input('per_page');

        if (! is_numeric($requested)) {
            return $default;
        }

        $requested = (int) $requested;

        return $requested > 0 ? min($requested, $max) : $default;
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(Batch $batch): array
    {
        $rawCounts = Message::query()
            ->where('batch_id', $batch->getKey())
            ->where('created_at', '>=', $batch->created_at)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return collect(SentStatus::cases())
            ->mapWithKeys(fn (SentStatus $status): array => [
                $status->value => (int) $rawCounts->get($status->value, 0),
            ])
            ->all();
    }
}
