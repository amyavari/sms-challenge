<?php

declare(strict_types=1);

use App\Actions\RefundFailedChunkAction;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseCount;

it('refunds the failed chunk only once', function (): void {
    Config::set('billing.sms_price', 10);

    $user = createUser(initialBalance: 100);

    $chunkId = (string) Str::uuid();

    $batch = Batch::factory()
        ->normal()
        ->for($user)
        ->create();

    Message::factory()
        ->processing()
        ->count(3)
        ->for($batch)
        ->for($user)
        ->state(['chunk_id' => $chunkId])
        ->atBatchTime($batch)
        ->create();

    $action = resolve(RefundFailedChunkAction::class);

    $action->handle($batch, $chunkId, '401 - Error');
    $action->handle($batch, $chunkId, 'retried');

    expect($user->account()->value('balance'))
        ->toBe(130); // 100 + (3 * 10)

    assertDatabaseCount(LedgerEntry::class, 1); // Has only one
});
