<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SentStatus;
use App\Enums\SmsType;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Override;

/**
 * @property-read string $user_id
 * @property-read string $batch_id
 * @property-read string $recipient
 * @property-read SmsType $type
 * @property-read SentStatus $status
 * @property-read string|null $failed_reason
 * @property-read Carbon|null $sent_at
 * @property-read Carbon|null $expires_at
 */
final class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Batch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    #[Override]
    protected function casts()
    {
        return [
            'type' => SmsType::class,
            'status' => SentStatus::class,
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
