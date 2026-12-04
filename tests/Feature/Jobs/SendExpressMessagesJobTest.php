<?php

declare(strict_types=1);

use App\Contracts\ProviderSelector;
use App\Enums\SentStatus;
use App\Facades\Operator;
use App\Jobs\SendExpressMessagesJob;
use App\Models\Batch;
use App\Models\Message;
use App\Models\User;
use App\Services\ProviderLatencyTracker;
use App\Services\WeightedRandomProviderSelector;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Fixtures\SequenceProviderSelector;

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

it('marks the chunk failed when the selected provider rejects', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->asFailed(errorCode: '401', errorMessage: 'Error');

    callSendExpressJob();

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('401 - Error')
        ->sent_at->not->toBeNull();
});

it('marks the chunk failed when no provider is available', function (): void {
    $message = queueExpressMessage(createExpressBatch());

    $operator = Operator::fake('provider-a');

    callSendExpressJob(skippedProviders: ['provider-a']);

    $message->refresh();

    expect($message)
        ->status->toBe(SentStatus::Failed)
        ->failed_reason->toBe('express_unavailable')
        ->sent_at->not->toBeNull();

    expect($operator)
        ->methodIsCalled('express')->toBeFalse();
});

it('records the measured API latency in EWMA', function (): void {
    queueExpressMessage(createExpressBatch());

    Operator::fake('provider-a')->latency(ms: 200);

    callSendExpressJob();

    expect(resolve(ProviderLatencyTracker::class)->get('provider-a'))
        ->toEqual(200);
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

    Queue::assertPushedOn(
        'express',
        SendExpressMessagesJob::class,
        fn (SendExpressMessagesJob $job): bool => $job->chunkId === null
            && $job->skippedProviders === [],
    );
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

function queueExpressMessage(Batch $batch, string $recipient = '09121234567', ?CarbonInterface $createdAt = null): Message
{
    return Message::factory()
        ->express()
        ->queued()
        ->for($batch)
        ->state([
            'user_id' => $batch->user_id,
            'recipient' => $recipient,
            'created_at' => $createdAt ?? now(),
        ])
        ->create();
}

/**
 * @param  array<string>  $skippedProviders
 */
function callSendExpressJob(?string $chunkId = null, array $skippedProviders = []): void
{
    $job = new SendExpressMessagesJob($chunkId, $skippedProviders);

    app()->call($job->handle(...)); // To have service container DI
}
