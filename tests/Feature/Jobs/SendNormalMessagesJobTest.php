<?php

declare(strict_types=1);

use App\Actions\RefundFailedChunkAction;
use App\Enums\LedgerType;
use App\Enums\SentStatus;
use App\Facades\Operator;
use App\Jobs\ReportNormalChunkStatusJob;
use App\Jobs\SendNormalMessagesJob;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\assertDatabaseHas;

beforeEach(function (): void {
    Config::set('messages.max_batch_size', 30);
    Config::set('operators.default', 'fake-operator');

    Queue::fake();
});

it('sends a chunk of queued messages to the operator and insert the chunk ID', function (): void {
    $batchId = createBatchMessages(count: 50, text: 'Simple Message');

    $operator = Operator::fake();

    callSendNormalJob($batchId);

    $chunk = Message::query()->whereNotNull('chunk_id')->get();
    $chunkId = $chunk->first()->chunk_id;

    expect($operator)
        ->methodIsCalled('normal')->toBeTrue()
        ->receivedParameter('chunkId')->toBe($chunkId);

    expect($operator->receivedParameter('messages'))
        ->toHaveLength(30) // Config's chunk size
        ->toHaveKeys($chunk->pluck('recipient')->all())
        ->each->toBe('Simple Message');

    expect(Message::query()->whereNull('chunk_id')->count())
        ->toBe(20); // Untouched
});

it('marks the chunk successful when the operator accepts it', function (): void {
    $batchId = createBatchMessages(count: 50);

    Operator::fake()->asSuccessful();

    callSendNormalJob($batchId);

    $chunk = Message::query()->whereNotNull('chunk_id')->get();
    $untouched = Message::query()->whereNull('chunk_id')->get();

    expect($chunk)
        ->toHaveLength(30); // Config's chunk size
    expect($chunk->pluck('status'))
        ->each->toBe(SentStatus::Successful);
    expect($chunk->pluck('sent_at'))
        ->each->not->toBeNull();

    expect($untouched)
        ->toHaveLength(20);
    expect($untouched->pluck('status'))
        ->each->toBe(SentStatus::Queued);
    expect($untouched->pluck('sent_at'))
        ->each->toBeNull();

    Queue::assertNotPushed(ReportNormalChunkStatusJob::class);
});

it('marks the chunk failed when the operator rejects it', function (): void {
    $batchId = createBatchMessages(count: 50);

    Operator::fake()->asFailed(errorCode: '401', errorMessage: 'Error');

    callSendNormalJob($batchId);

    $chunk = Message::query()->whereNotNull('chunk_id')->get();
    $untouched = Message::query()->whereNull('chunk_id')->get();

    expect($chunk)
        ->toHaveLength(30); // Config's chunk size
    expect($chunk->pluck('status'))
        ->each->toBe(SentStatus::Failed);
    expect($chunk->pluck('failed_reason'))
        ->each->toBe('401 - Error');
    expect($chunk->pluck('sent_at'))
        ->each->not->toBeNull();

    expect($untouched)
        ->toHaveLength(20);
    expect($untouched->pluck('status'))
        ->each->toBe(SentStatus::Queued);
    expect($untouched->pluck('sent_at'))
        ->each->toBeNull();

    Queue::assertNotPushed(ReportNormalChunkStatusJob::class);
});

it('refunds the failed chunk', function (): void {
    Config::set('billing.sms_price', 10);

    $user = createUser(initialBalance: 100);

    $batch = Batch::factory()
        ->normal()
        ->for($user)
        ->create();

    Message::factory()
        ->queued()
        ->count(3)
        ->for($batch)
        ->for($user)
        ->atBatchTime($batch)
        ->create();

    Operator::fake()->asFailed(errorCode: '401', errorMessage: 'Error');

    callSendNormalJob((string) $batch->getKey());

    $chunkId = (string) Message::query()->whereNotNull('chunk_id')->value('chunk_id');

    expect($user->account()->value('balance'))
        ->toBe(130); // 100 + (3 * 10)

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => $chunkId,
        'type' => LedgerType::Refund,
        'amount' => 30,
    ]);
});

it('marks the chunk unknown when the operator times out', function (): void {
    $batchId = createBatchMessages(count: 50);

    Operator::fake()->throw();

    Log::shouldReceive('warning')->once();

    callSendNormalJob($batchId);

    $chunk = Message::query()->whereNotNull('chunk_id')->get();
    $untouched = Message::query()->whereNull('chunk_id')->get();

    expect($chunk)
        ->toHaveLength(30); // Config's chunk size
    expect($chunk->pluck('status'))
        ->each->toBe(SentStatus::Unknown);
    expect($chunk->pluck('sent_at'))
        ->each->not->toBeNull();

    expect($untouched)
        ->toHaveLength(20);
    expect($untouched->pluck('status'))
        ->each->toBe(SentStatus::Queued);
    expect($untouched->pluck('sent_at'))
        ->each->toBeNull();
});

it('logs warning when the operator times out', function (): void {
    $batchId = createBatchMessages();

    Operator::fake()->throw();

    Log::shouldReceive('warning')
        ->withArgs(fn (string $message): bool => $message === 'sms.chunk.unknown')
        ->once();

    callSendNormalJob($batchId);
});

it('dispatches one report job after the chunk becomes unknown', function (): void {
    Config::set('messages.report_delay_seconds', 30);

    Date::setTestNow('2026-12-04 12:00:00');

    $batchId = createBatchMessages();

    Operator::fake()->throw();

    callSendNormalJob($batchId);

    $chunkId = Message::query()->whereNotNull('chunk_id')->value('chunk_id');

    Queue::assertPushedOn(
        'normal',
        ReportNormalChunkStatusJob::class,
        fn (ReportNormalChunkStatusJob $job): bool => $job->chunkId === $chunkId
            && $job->batch->getKey() === $batchId
            && $job->delay->getTimestamp() === 1796385630, // 2026-12-04 12:00:30
    );
});

it('dispatches the next job while messages remain', function (): void {
    $batchId = createBatchMessages(count: 50);

    Operator::fake();

    callSendNormalJob($batchId);

    Queue::assertPushedOn('normal', SendNormalMessagesJob::class);
});

it('does not dispatch a next job when all messages are claimed', function (): void {
    $batchId = createBatchMessages(count: 20);

    Operator::fake();

    callSendNormalJob($batchId);

    Queue::assertNothingPushed();
});

it('does nothing when the batch has no queued messages', function (): void {
    $batch = Batch::factory()->normal()->create();

    $operator = Operator::fake();

    callSendNormalJob((string) $batch->getKey());

    expect($operator)
        ->methodIsCalled('normal')->toBeFalse();

    Queue::assertNothingPushed();
});

// --------------
// Helpers
// --------------

function createBatchMessages(int $count = 50, string $text = 'Text message'): string
{
    $batch = Batch::factory()->normal()->state(['text' => $text])->create();

    Message::factory()
        ->queued()
        ->count($count)
        ->for($batch)
        ->state(['user_id' => $batch->user_id])
        ->atBatchTime($batch)
        ->create();

    return (string) $batch->getKey();
}

function callSendNormalJob(string $batchId): void
{
    $batch = Batch::query()->findOrFail($batchId);

    $job = new SendNormalMessagesJob($batch);

    $job->handle(resolve(RefundFailedChunkAction::class));
}
