<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\LedgerType;
use App\Models\Batch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final readonly class DeductAccountBalanceAction
{
    public function __construct(
        private CreateLedgerEntryAction $createLedgerEntry
    ) {}

    public function handle(User $user, Batch $batch, int $amount): void
    {
        DB::transaction(function () use ($user, $batch, $amount): void {
            $affected = $user->account()
                ->where('balance', '>=', $amount)
                ->decrement('balance', $amount);

            abort_if(! $affected, Response::HTTP_PAYMENT_REQUIRED, 'Insufficient balance.');

            $this->createLedgerEntry->handle($user, LedgerType::Deduction, $amount, $batch);
        });
    }
}
