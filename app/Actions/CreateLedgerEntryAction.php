<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\LedgerType;
use App\Logging\AppLogger;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class CreateLedgerEntryAction
{
    public function __construct(
        private AppLogger $logger,
    ) {}

    public function handle(User $user, LedgerType $type, int $amount, ?Batch $batch = null, ?string $chunkId = null): LedgerEntry
    {
        $ledgerEntry = $user->ledgerEntries()->create([
            'type' => $type,
            'amount' => $amount,
            'batch_id' => $batch?->getKey(),
            'chunk_id' => $chunkId,
        ]);

        DB::afterCommit(fn () => $this->logger->info('ledger.created', [
            'ledger_id' => $ledgerEntry->getKey(),
            'user_id' => $user->getKey(),
            'type' => $type->value,
            'amount' => $amount,
            'batch_id' => $batch?->getKey(),
            'chunk_id' => $chunkId,
        ]));

        return $ledgerEntry;
    }
}
