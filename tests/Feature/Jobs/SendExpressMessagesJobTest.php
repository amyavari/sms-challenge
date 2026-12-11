<?php

declare(strict_types=1);

use App\Contracts\ProviderSelector;
use App\Enums\LedgerType;
use App\Enums\SentStatus;
use App\Facades\Operator;
use App\Jobs\SendExpressMessagesJob;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\User;
use App\Services\ProviderLatencyTracker;
use App\Services\WeightedRandomProviderSelector;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Fixtures\SequenceProviderSelector;

use function Pest\Laravel\assertDatabaseHas;

beforeEach(function (): void {
    Config::set('messages.express_batch_size', 20);
    Config::set('billing.sms_price', 10);
    Config::set('operators.default', 'operator-a');
    Config::set('operators.ewma_alpha', 0.2);
    Config::set('operators.latency_floor_ms', 10);
    Config::set('operators.cold_start_latency_ms', 1000);
    Config::set('operators.call_timeout_ms', 5000);

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a'));

    Queue::fake();
});

it("sends a chunk with each batch's text", function (): void {
    $firstBatch = createExpressBatch('First message');
    queueExpressMessage($firstBatch, '09120000001');

    $secondBatch = createExpressBatch('Second message');
    queueExpressMessage($secondBatch, '09120000002');

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator)
        ->receivedParameter('messages')->toEqual([
            '09120000001' => 'First message',
            '09120000002' => 'Second message',
        ]);
});

it('sends at most express_batch_size messages', function (): void {
    $batch = createExpressBatch();

    foreach (range(1, 25) as $index) {
        queueExpressMessage($batch, sprintf('0912%07d', $index));
    }

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator)
        ->receivedParameter('messages')->toHaveLength(20);
    expect(Message::query()->whereNotNull('chunk_id')->count())
        ->toBe(20);
    expect(Message::query()->where('status', SentStatus::Queued)->count())
        ->toBe(5);
});

it('ignores queued normal messages', function (): void {
    $batch = createExpressBatch();
    queueExpressMessage($batch, '09120000001');

    $normal = Message::factory()->normal()->queued()->create();

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator->receivedParameter('messages'))
        ->toEqual(['09120000001' => 'Express message']);

    $normal->refresh();

    expect($normal)
        ->status->toBe(SentStatus::Queued)
        ->chunk_id->toBeNull();
});

it('keeps the oldest message per recipient in a chunk', function (): void {
    Date::setTestNow('2026-12-04 12:00:00');

    $oldestBatch = createExpressBatch('Oldest message');
    $oldest = queueExpressMessage($oldestBatch, '09120000001');

    Date::setTestNow('2026-12-04 12:00:01');

    $newestBatch = createExpressBatch('Newest message');
    $newest = queueExpressMessage($newestBatch, '09120000001');

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator->receivedParameter('messages'))
        ->toEqual(['09120000001' => 'Oldest message']);

    $oldest->refresh();
    $newest->refresh();

    expect($oldest)
        ->status->toBe(SentStatus::Successful);
    expect($newest)
        ->status->toBe(SentStatus::Queued)
        ->chunk_id->toBeNull();
});

it('sends a smaller chunk when duplicates are filtered', function (): void {
    $batch = createExpressBatch();

    foreach (range(1, 10) as $index) {
        queueExpressMessage($batch, '09120000001');
    }

    foreach (range(2, 6) as $index) {
        queueExpressMessage($batch, sprintf('0912%07d', $index));
    }

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator)
        ->receivedParameter('messages')->toHaveLength(6);
    expect(Message::query()->where('status', SentStatus::Successful)->count())
        ->toBe(6);
    expect(Message::query()->where('status', SentStatus::Queued)->count())
        ->toBe(9);
});

it('marks the chunk successful and sets sent_at', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->asSuccessful();

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Successful)
        ->sent_at->not->toBeNull()
        ->failed_reason->toBeNull()
        ->chunk_id->not->toBeNull();
});

it('sets sent_at to the delivery time on success for SLA tracking', function (): void {
    Date::setTestNow('2026-12-04 12:00:00');

    $message = queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->latency(ms: 3000);

    callSendExpressJob();

    $message->refresh();

    expect($message->sent_at?->toDateTimeString())
        ->toBe('2026-12-04 12:00:03');
});

it('marks the chunk failed when the only provider rejects', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->asFailed(errorCode: '401', errorMessage: 'Error');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('401 - Error')
        ->sent_at->not->toBeNull();
});

it('retries the next provider when the first rejects', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    $providerA = Operator::fake('provider-a')->asFailed();
    $providerB = Operator::fake('provider-b');

    callSendExpressJob();

    expect($providerA)->calls()->toBe(1);
    expect($providerB)->calls()->toBe(1);

    expect($providerB->receivedParameter('chunkId'))
        ->toBe($providerA->receivedParameter('chunkId'));
});

it('retries the next provider when the operator times out', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    $providerA = Operator::fake('provider-a')->throw();
    $providerB = Operator::fake('provider-b');

    callSendExpressJob();

    expect($providerA)->calls()->toBe(1);
    expect($providerB)->calls()->toBe(1);
});

it('never calls the same provider twice in one attempt', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-a', 'provider-b'));

    $providerA = Operator::fake('provider-a')->asFailed();
    $providerB = Operator::fake('provider-b');

    callSendExpressJob();

    expect($providerA)->calls()->toBe(1);
    expect($providerB)->calls()->toBe(1);
});

it('marks the chunk successful and stop trying when the next provider accepts', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b', 'provider-c'));

    Operator::fake('provider-a')->asFailed();
    $providerB = Operator::fake('provider-b')->asSuccessful();
    $providerC = Operator::fake('provider-c');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Successful)
        ->failed_reason->toBeNull()
        ->sent_at->not->toBeNull();

    expect($providerB)->calls()->toBe(1);
    expect($providerC)->calls()->toBe(0);
});

it('marks the chunk successful and stop trying when the next provider accepts after a timeout', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b', 'provider-c'));

    Operator::fake('provider-a')->throw();
    $providerB = Operator::fake('provider-b')->asSuccessful();
    $providerC = Operator::fake('provider-c');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Successful)
        ->failed_reason->toBeNull();

    expect($providerB)->calls()->toBe(1);
    expect($providerC)->calls()->toBe(0);
});

it('records the timeout penalty for the rejected provider', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed();
    Operator::fake('provider-b');

    callSendExpressJob();

    expect(resolve(ProviderLatencyTracker::class)->get('provider-a'))
        ->toEqual(5000);
});

it('records the timeout penalty for the timed-out provider', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->throw();
    Operator::fake('provider-b');

    callSendExpressJob();

    expect(resolve(ProviderLatencyTracker::class)->get('provider-a'))
        ->toEqual(5000);
});

it('marks every batch failed when all providers reject', function (): void {
    $user = createUser();

    $first = queueExpressMessage(createExpressBatch('First', $user), '09120000001');
    $second = queueExpressMessage(createExpressBatch('Second', $user), '09120000002');

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed();
    Operator::fake('provider-b')->asFailed();

    callSendExpressJob();

    $first->refresh();
    $second->refresh();

    expect($first)
        ->status->toBe(SentStatus::Failed)
        ->sent_at->not->toBeNull();
    expect($second)
        ->status->toBe(SentStatus::Failed)
        ->sent_at->not->toBeNull();

    expect($first->chunk_id)
        ->toBe($second->chunk_id);
});

it('marks the chunk failed when every provider times out', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->throw();
    Operator::fake('provider-b')->throw();

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('express_timeout');
});

it('marks the chunk failed when no provider is available', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector());

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('express_unavailable');

    expect($operator)
        ->methodIsCalled('express')->toBeFalse();
});

it('marks the chunk failed when it has expired', function (): void {
    $message = queueExpressMessage(
        createExpressBatch(),
        expiresAt: now()->subSecond(),
    );

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('express_expired');

    expect($operator)
        ->methodIsCalled('express')->toBeFalse();
});

it('stops trying providers when the chunk expires mid-attempt', function (): void {
    $message = queueExpressMessage(
        createExpressBatch(),
        expiresAt: now()->addSeconds(5),
    );

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    $providerA = Operator::fake('provider-a')->asFailed()->latency(ms: 10_000);
    $providerB = Operator::fake('provider-b');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('express_expired');

    expect($providerA)->calls()->toBe(1);
    expect($providerB)->calls()->toBe(0);
});

it('uses the last provider error as failed_reason', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed(errorCode: '401', errorMessage: 'First error');
    Operator::fake('provider-b')->asFailed(errorCode: '503', errorMessage: 'Last error');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('503 - Last error');
});

it('refunds every batch when all providers reject', function (): void {
    $user = createUser(initialBalance: 100);

    $firstBatch = createExpressBatch('First', $user);
    $first = queueExpressMessage($firstBatch, '09120000001');

    $secondBatch = createExpressBatch('Second', $user);
    $second = queueExpressMessage($secondBatch, '09120000002');

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed();
    Operator::fake('provider-b')->asFailed();

    callSendExpressJob();

    $first->refresh();
    $second->refresh();

    expect($user->account()->value('balance'))
        ->toBe(120); // 100 + (2 * 10)

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $firstBatch->getKey(),
        'chunk_id' => $first->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $secondBatch->getKey(),
        'chunk_id' => $second->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);
});

it('refunds the chunk when every provider times out', function (): void {
    $user = createUser(initialBalance: 100);
    $batch = createExpressBatch(user: $user);
    $message = queueExpressMessage($batch);

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->throw();
    Operator::fake('provider-b')->throw();

    callSendExpressJob();

    $message->refresh();

    expect($user->account()->value('balance'))
        ->toBe(110); // 100 + 10

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => $message->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);
});

it('refunds the chunk when no provider is available', function (): void {
    $user = createUser(initialBalance: 100);
    $batch = createExpressBatch(user: $user);
    $message = queueExpressMessage($batch);

    app()->instance(ProviderSelector::class, new SequenceProviderSelector());

    callSendExpressJob();

    $message->refresh();

    expect($user->account()->value('balance'))
        ->toBe(110); // 100 + 10

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => $message->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);
});

it('refunds the chunk when it has expired', function (): void {
    $user = createUser(initialBalance: 100);
    $batch = createExpressBatch(user: $user);
    $message = queueExpressMessage($batch, expiresAt: now()->subSecond());

    Operator::fake('provider-a');

    callSendExpressJob();

    $message->refresh();

    expect($user->account()->value('balance'))
        ->toBe(110); // 100 + 10

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => $message->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);
});

it('refunds the chunk when it expires mid-attempt', function (): void {
    $user = createUser(initialBalance: 100);
    $batch = createExpressBatch(user: $user);
    $message = queueExpressMessage($batch, expiresAt: now()->addSeconds(5));

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed()->latency(ms: 10_000);
    Operator::fake('provider-b');

    callSendExpressJob();

    $message->refresh();

    expect($user->account()->value('balance'))
        ->toBe(110); // 100 + 10

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => $message->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);
});

it('refunds only the claimed message and leaves a duplicate queued', function (): void {
    Date::setTestNow('2026-12-04 12:00:00');

    $user = createUser(initialBalance: 100);
    $expiresAt = now()->addMinute();

    $chunkedBatch = createExpressBatch('Chunked', $user);
    $chunked = queueExpressMessage($chunkedBatch, '09120000001', expiresAt: $expiresAt);

    Date::setTestNow('2026-12-04 12:00:01');

    $duplicateBatch = createExpressBatch('Duplicate', $user);
    $duplicate = queueExpressMessage($duplicateBatch, '09120000001', expiresAt: $expiresAt);

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed();
    Operator::fake('provider-b')->asFailed();

    callSendExpressJob();

    $chunked->refresh();
    $duplicate->refresh();

    expect($chunked)
        ->status->toBe(SentStatus::Failed)
        ->expires_at->not->toBeNull();
    expect($duplicate)
        ->status->toBe(SentStatus::Queued)
        ->chunk_id->toBeNull()
        ->expires_at->not->toBeNull();

    expect($user->account()->value('balance'))
        ->toBe(110); // only the claimed message is refunded

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $chunkedBatch->getKey(),
        'chunk_id' => $chunked->chunk_id,
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);

    expect(LedgerEntry::query()->where('batch_id', $duplicateBatch->getKey())->exists())
        ->toBeFalse();
});

it('logs a warning for every rejected provider', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->asFailed();
    Operator::fake('provider-b')->asFailed();

    Log::shouldReceive('info')->zeroOrMoreTimes();
    Log::shouldReceive('warning')
        ->withArgs(fn (string $message): bool => $message === 'sms.chunk.failed')
        ->once();
    Log::shouldReceive('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'sms.provider.failed'
            && Arr::get($context, 'reason') === 'rejected'
        )
        ->twice();

    callSendExpressJob();
});

it('logs a warning for every timed-out provider', function (): void {
    queueExpressMessage(createExpressBatch());

    app()->instance(ProviderSelector::class, new SequenceProviderSelector('provider-a', 'provider-b'));

    Operator::fake('provider-a')->throw();
    Operator::fake('provider-b')->throw();

    Log::shouldReceive('info')->zeroOrMoreTimes();
    Log::shouldReceive('warning')
        ->withArgs(fn (string $message): bool => $message === 'sms.chunk.failed')
        ->once();
    Log::shouldReceive('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'sms.provider.failed'
            && Arr::get($context, 'reason') === 'timeout'
        )
        ->twice();

    callSendExpressJob();
});

it('records the measured API latency in EWMA', function (): void {
    queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->latency(ms: 200);

    callSendExpressJob();

    expect(resolve(ProviderLatencyTracker::class)->get('provider-a'))
        ->toEqualWithDelta(200, 50);
});

it('uses EWMA and weighted random to select the fastest provider', function (): void {
    Config::set('messages.express_batch_size', 1);
    Config::set('operators.default', 'provider-b');

    $tracker = resolve(ProviderLatencyTracker::class);

    $tracker->record('provider-a', 100);
    $tracker->record('provider-b', 1000);

    app()->instance(ProviderSelector::class, new WeightedRandomProviderSelector(
        $tracker,
        new Randomizer(new Mt19937(42)),
        ['provider-a', 'provider-b'],
    ));

    $providerA = Operator::fake('provider-a')->latency(ms: 100);
    $providerB = Operator::fake('provider-b')->latency(ms: 100);

    $batch = createExpressBatch();

    foreach (range(1, 50) as $index) {
        queueExpressMessage($batch, sprintf('0912%07d', $index));
    }

    foreach (range(1, 50) as $_) {
        callSendExpressJob();
    }

    // Provider A starts 10x faster, so most chunks should go to it.
    expect($providerA)
        ->calls()->toBeGreaterThan($providerB->calls() * 2);
});

it('does not claim messages older than the express lookback window', function (): void {
    Config::set('messages.express_lookback_seconds', 3_600);

    Date::setTestNow('2026-12-04 12:00:00');

    $batch = createExpressBatch();
    $stale = queueExpressMessage(
        $batch,
        '09120000001',
        createdAt: now()->subHours(2),
        expiresAt: now()->addMinute(),
    );

    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator)
        ->methodIsCalled('express')->toBeFalse();

    expect($stale->refresh())
        ->status->toBe(SentStatus::Queued)
        ->chunk_id->toBeNull();
});

it('does nothing when no queued express messages exist', function (): void {
    $operator = Operator::fake('provider-a');

    callSendExpressJob();

    expect($operator)
        ->methodIsCalled('express')->toBeFalse();

    Queue::assertNothingPushed();
});

it('dispatches the next chunk job when queued express messages remain', function (): void {
    Config::set('messages.express_batch_size', 10);

    $batch = createExpressBatch();

    foreach (range(1, 12) as $index) {
        queueExpressMessage($batch, sprintf('0912%07d', $index));
    }

    Operator::fake('provider-a');

    callSendExpressJob();

    Queue::assertPushedOn('express', SendExpressMessagesJob::class);
});

it('does not dispatch the next chunk job when no messages remain', function (): void {
    Config::set('messages.express_batch_size', 10);

    $batch = createExpressBatch();

    foreach (range(1, 10) as $index) {
        queueExpressMessage($batch, sprintf('0912%07d', $index));
    }

    Operator::fake('provider-a');

    callSendExpressJob();

    Queue::assertNothingPushed();
});

it('claims distinct messages on two sequential runs', function (): void {
    Config::set('messages.express_batch_size', 1);

    $batch = createExpressBatch();
    $first = queueExpressMessage($batch, '09120000001');
    $second = queueExpressMessage($batch, '09120000002');

    Operator::fake('provider-a');

    callSendExpressJob();
    callSendExpressJob();

    $first->refresh();
    $second->refresh();

    expect($first)
        ->chunk_id->not->toBeNull();
    expect($second)
        ->chunk_id->not->toBeNull();

    expect($first->chunk_id)
        ->not->toBe($second->chunk_id);
});

it('queues only one chunk job at a time', function (): void {
    Config::set('messages.express_batch_size', 1);

    $batch = createExpressBatch();
    queueExpressMessage($batch, '09120000001');
    queueExpressMessage($batch, '09120000002');

    Operator::fake('provider-a');

    dispatch(new SendExpressMessagesJob());
    dispatch(new SendExpressMessagesJob());

    Queue::assertPushedOnce(SendExpressMessagesJob::class);
});

// --------------
// Helpers
// --------------

function createExpressBatch(string $text = 'Express message', ?User $user = null): Batch
{
    $user ??= createUser();

    return Batch::factory()
        ->express()
        ->for($user)
        ->state(['text' => $text])
        ->create();
}

function queueExpressMessage(
    Batch $batch,
    string $recipient = '09120000009',
    ?CarbonInterface $createdAt = null,
    ?CarbonInterface $expiresAt = null,
): Message {
    $createdAt ??= $batch->created_at;

    return Message::factory()
        ->express()
        ->queued()
        ->for($batch)
        ->state([
            'user_id' => $batch->user_id,
            'recipient' => $recipient,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'expires_at' => $expiresAt,
        ])
        ->create();
}

function callSendExpressJob(): void
{
    $job = new SendExpressMessagesJob();

    app()->call($job->handle(...)); // To have service container DI
}
