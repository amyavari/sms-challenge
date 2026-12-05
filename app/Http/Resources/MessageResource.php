<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

final class MessageResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'messages';
    }

    /**
     * Get the resource's attributes.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        /** @var Message $message */
        $message = $this->resource;

        return [
            'recipient' => $message->recipient,
            'type' => $message->type->value,
            'status' => $message->status->value,
            'failed_reason' => $message->failed_reason,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'expires_at' => $message->expires_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
        ];
    }
}
