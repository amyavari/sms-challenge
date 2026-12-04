<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LedgerType;
use Database\Factories\LedgerEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * @property-read string $user_id
 * @property-read ?string $batch_id
 * @property-read ?string $chunk_id
 * @property-read int $amount
 * @property-read LedgerType $type
 */
final class LedgerEntry extends Model
{
    /** @use HasFactory<LedgerEntryFactory> */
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
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'type' => LedgerType::class,
        ];
    }
}
