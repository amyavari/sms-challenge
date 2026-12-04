<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\LedgerType;
use App\Models\Batch;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class RefundAccountBalanceAction
{
    public function __construct(
        private CreateLedgerEntryAction $createLedgerEntry
    ) {}

    public function handle(User $user, Batch $batch, int $amount, string $chunkId): void
    {
        DB::transaction(function () use ($user, $batch, $amount, $chunkId): void {
            $this->createLedgerEntry->handle($user, LedgerType::Refund, $amount, $batch, $chunkId);

            $user->account()->increment('balance', $amount);
        });
    }
}
