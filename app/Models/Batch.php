<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SmsType;
use Database\Factories\BatchFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * @property-read string $user-id
 * @property-read string $reference
 * @property-read SmsType $type
 * @property-read string $text
 * @property-read int $recipients_count
 * @property-read int $total_cost
 */
final class Batch extends Model
{
    /** @use HasFactory<BatchFactory> */
    use HasFactory, HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Message, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    #[Override]
    protected function casts()
    {
        return [
            'type' => SmsType::class,
            'recipients_count' => 'integer',
            'total_cost' => 'integer',
        ];
    }
}
