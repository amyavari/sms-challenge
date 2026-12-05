<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Batch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

final class BatchResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'batches';
    }

    /**
     * Get the resource's attributes.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        /** @var Batch $batch */
        $batch = $this->resource;

        return [
            'reference' => $batch->reference,
            'type' => $batch->type->value,
            'text' => $batch->text,
            'recipients_count' => $batch->recipients_count,
            'total_cost' => $batch->total_cost,
            'currency' => config()->string('billing.currency'),
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Get the resource's links.
     *
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        /** @var Batch $batch */
        $batch = $this->resource;

        return [
            'self' => route('api.v1.batches.show', $batch),
            'messages' => route('api.v1.batches.messages.index', $batch),
        ];
    }
}
