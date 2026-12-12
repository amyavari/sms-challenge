<?php

declare(strict_types=1);

use App\Enums\LedgerType;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Jobs\ReportNormalChunkStatusJob;
use App\Jobs\SendExpressMessagesJob;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;

beforeEach(function (): void {
    Config::set('messages.sweeper_stale_after_seconds', 300);
    Config::set('messages.sweeper_lookback_seconds', 7_200);
    Config::set('messages.sweeper_scan_limit', 100);
    Config::set('messages.sweeper_express_expiry_margin_seconds', 30);
    Config::set('billing.sms_price', 10);

    Date::setTestNow('2026-12-11 12:00:00');

    Queue::fake();
});

it('returns success and reports an empty sweep', function (): void {
    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();
});

it('reports each recovery category separately', function (): void {
    createStuckNormalChunk();

    createStuckExpressChunk(expiresAt: now()->subSecond());
    createStuckExpressChunk(expiresAt: now()->subSecond());

    createStuckExpressChunk(expiresAt: now()->addMinute());
    createStuckExpressChunk(expiresAt: now()->addMinute());
    createStuckExpressChunk(expiresAt: now()->addMinute());

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 1 normal chunk(s).')
        ->expectsOutputToContain('Refunded 2 express chunk(s).')
        ->expectsOutputToContain('Requeued 3 express chunk(s).')
        ->assertSuccessful();
});

it('ignores fresh processing messages', function (): void {
    createStuckNormalChunk(processingSince: now());
    createStuckExpressChunk(expiresAt: now()->addMinute(), processingSince: now());

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    expect(Message::query()->pluck('status'))
        ->each->toBe(SentStatus::Processing);

    Queue::assertNothingPushed();
});

it('ignores messages that are not processing', function (): void {
    $createdAt = now()->subMinutes(10);

    // normal and express
    foreach (SmsType::cases() as $type) {
        $batch = Batch::factory()
            ->state([
                'type' => $type,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])
            ->create();

        // All statuses except processing
        foreach (SentStatus::cases() as $status) {
            if ($status === SentStatus::Processing) {
                continue;
            }

            Message::factory()
                ->state([
                    'type' => $type,
                    'status' => $status,
                    'chunk_id' => $status === SentStatus::Queued ? null : (string) Str::uuid(),
                    'sent_at' => $status === SentStatus::Queued ? null : $createdAt,
                    'expires_at' => $type === SmsType::Express ? now()->addMinute() : null,
                ])
                ->for($batch)
                ->atBatchTime($batch)
                ->create();
        }
    }

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('dispatches a report job for a stuck normal chunk', function (): void {
    $batch = createStuckNormalChunk(count: 3);
    $chunkId = (string) Message::query()->value('chunk_id');

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 1 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    Queue::assertPushedOn(
        'normal',
        ReportNormalChunkStatusJob::class,
        fn (ReportNormalChunkStatusJob $job): bool => $job->chunkId === $chunkId && $job->batch->is($batch),
    );

    expect(Message::query()->where('status', SentStatus::Processing)->count())
        ->toBe(3);
});

it('ignores normal chunks older than the sweeper lookback', function (): void {
    createStuckNormalChunk(processingSince: now()->subHours(3));

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('refunds an expired express chunk', function (): void {
    $user = createUser(initialBalance: 0);

    $batch = createStuckExpressChunk(expiresAt: now()->subSecond(), user: $user); // Each express batch has one message

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 1 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    $messages = Message::query()->get();

    expect($messages->pluck('status'))
        ->each->toBe(SentStatus::Failed);
    expect($messages->pluck('failed_reason'))
        ->each->toBe('express_stuck');

    expect($user->account()->value('balance'))
        ->toBe(10); // 0 + (1 * 10)

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'chunk_id' => Message::query()->value('chunk_id'),
        'type' => LedgerType::Refund,
        'amount' => 10,
    ]);

    Queue::assertNotPushed(SendExpressMessagesJob::class);
});

it('refunds an express chunk that is inside the expiry margin', function (): void {
    createStuckExpressChunk(expiresAt: now()->addSeconds(20));

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 1 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    expect(Message::query()->value('status'))
        ->toBe(SentStatus::Failed);

    Queue::assertNotPushed(SendExpressMessagesJob::class);
});

it('requeues an express chunk that still has time', function (): void {
    createStuckExpressChunk(expiresAt: now()->addMinute());

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 1 express chunk(s).')
        ->assertSuccessful();

    expect(Message::query()->firstOrFail())
        ->status->toBe(SentStatus::Queued)
        ->chunk_id->toBeNull()
        ->sent_at->toBeNull()
        ->failed_reason->toBeNull();

    Queue::assertPushedOn('express', SendExpressMessagesJob::class);
    Queue::assertPushedOnce(SendExpressMessagesJob::class);
});

it('refunds each batch of a shared express chunk separately', function (): void {
    $chunkId = (string) Str::uuid();

    $batches = Collection::times(
        2,
        fn (): Batch => createStuckExpressChunk(
            expiresAt: now()->subSecond(),
            chunkId: $chunkId,
            user: createUser(initialBalance: 0),
        ),
    );

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 0 normal chunk(s).')
        ->expectsOutputToContain('Refunded 2 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    assertDatabaseCount(LedgerEntry::class, 2);

    foreach ($batches as $batch) {
        expect($batch->user->account()->value('balance'))
            ->toBe(10); // 0 + (1 * 10)
    }
});

it('does not refund or requeue an express chunk twice when run again', function (): void {
    createStuckExpressChunk(expiresAt: now()->subSecond());
    createStuckExpressChunk(expiresAt: now()->addMinute());

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Refunded 1 express chunk(s).')
        ->expectsOutputToContain('Requeued 1 express chunk(s).')
        ->assertSuccessful();

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Refunded 0 express chunk(s).')
        ->expectsOutputToContain('Requeued 0 express chunk(s).')
        ->assertSuccessful();

    assertDatabaseCount(LedgerEntry::class, 1);

    Queue::assertPushedOnce(SendExpressMessagesJob::class);
});

it('dispatches the report job again while a normal chunk is still stuck', function (): void {
    createStuckNormalChunk();

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 1 normal chunk(s).')
        ->assertSuccessful();

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 1 normal chunk(s).')
        ->assertSuccessful();

    Queue::assertPushedTimes(ReportNormalChunkStatusJob::class, 2);
});

it('sweeps at most the configured scan limit', function (): void {
    Config::set('messages.sweeper_scan_limit', 2);

    createStuckNormalChunk();
    createStuckNormalChunk();
    createStuckNormalChunk();

    $this->artisan('messages:sweep')
        ->expectsOutputToContain('Swept 2 normal chunk(s).')
        ->assertSuccessful();

    Queue::assertPushedTimes(ReportNormalChunkStatusJob::class, 2);
});

it('is registered in the scheduler', function (): void {
    Artisan::call('schedule:list');

    expect(Artisan::output())
        ->toContain('messages:sweep');
});

// --------------
// Helpers
// --------------

function createStuckNormalChunk(int $count = 3, ?CarbonInterface $processingSince = null): Batch
{
    $processingSince ??= now()->subMinutes(10);

    $batch = Batch::factory()->normal()->for(createUser())->create([
        'created_at' => $processingSince,
        'updated_at' => $processingSince,
    ]);

    Message::factory()
        ->normal()
        ->processing()
        ->count($count)
        ->for($batch)
        ->state([
            'user_id' => $batch->user_id,
            'chunk_id' => (string) Str::uuid(),
            'sent_at' => $processingSince,
        ])
        ->atBatchTime($batch)
        ->create();

    return $batch;
}

function createStuckExpressChunk(
    CarbonInterface $expiresAt,
    ?CarbonInterface $processingSince = null,
    ?string $chunkId = null,
    ?User $user = null,
): Batch {
    $processingSince ??= now()->subMinutes(10);
    $chunkId ??= (string) Str::uuid();
    $user ??= createUser(initialBalance: 0);

    $batch = Batch::factory()->express()->for($user)->create([
        'created_at' => $processingSince,
        'updated_at' => $processingSince,
    ]);

    Message::factory()
        ->express()
        ->processing()
        ->for($batch)
        ->state([
            'user_id' => $batch->user_id,
            'chunk_id' => $chunkId,
            'sent_at' => $processingSince,
            'expires_at' => $expiresAt,
        ])
        ->atBatchTime($batch)
        ->create();

    return $batch;
}
