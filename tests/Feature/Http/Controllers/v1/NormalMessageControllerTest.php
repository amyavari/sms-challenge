<?php

declare(strict_types=1);

use App\Enums\LedgerType;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Jobs\SendNormalMessagesJob;
use App\Models\Account;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pest\Expectation;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseEmpty;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

beforeEach(function (): void {
    Queue::fake();

    Config::set('billing.currency', 'Rial');
    Config::set('billing.sms_price', 10);
    Config::set('messages.max_recipients', 1_000);
    Config::set('messages.max_text_length', 70);
});

it('receives messages', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertAccepted();
});

it('stores batch in the database', function (): void {
    $user = createUser(initialBalance: 100);

    $reference = Str::random();

    post(route('api.v1.normal.store'), normalPayload(reference: $reference), authHeader($user));

    assertDatabaseHas(Batch::class, [
        'user_id' => $user->getKey(),
        'reference' => $reference,
        'type' => SmsType::Normal,
        'text' => 'Simple SMS message',
        'recipients_count' => 2,
        'total_cost' => 20, // 2 * 10
    ]);
});

it('stores each message per recipient in the database', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Message::class, [
        'batch_id' => $batch->getKey(),
        'user_id' => $user->getKey(),
        'recipient' => '09120000001',
        'type' => SmsType::Normal,
        'status' => SentStatus::Queued,
    ]);

    assertDatabaseHas(Message::class, [
        'batch_id' => $batch->getKey(),
        'user_id' => $user->getKey(),
        'recipient' => '09120000002',
        'type' => SmsType::Normal,
        'status' => SentStatus::Queued,
    ]);
});

it('stamps messages with the batch created_at', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user));

    $batch = Batch::query()->sole();

    Message::query()->get()->each(
        fn (Message $message): Expectation => expect($message->created_at?->equalTo($batch->created_at))
            ->toBeTrue()
    );
});

it('stores messages in bulk', function (): void {
    Config::set('messages.insert_chunk_size', 200);

    $user = createUser(initialBalance: 100_000);

    // 1_000 messages as test
    $recipients = Arr::map(
        range(1, 1_000),
        fn (int $number): string => '0912'.Str::padLeft((string) $number, 7, '0'),
    );

    $queries = collect();
    DB::listen(fn (QueryExecuted $query) => $queries->push($query->sql));

    $startedAt = hrtime(true);

    $payload = normalPayload(recipients: $recipients);

    post(route('api.v1.normal.store'), $payload, authHeader($user));

    $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

    $insertMessageQueries = $queries->filter(fn (string $sql): bool => Str::startsWith($sql, 'insert into "messages"'));

    expect(Message::query()->count())
        ->toBe(1_000);
    expect($insertMessageQueries)
        ->count()->toBe(5); // 1000 / 200
    expect($elapsedMs)
        ->toBeLessThan(2_000);
});

it('charges user for their messages', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 80, // 100 - (2 * 10)
    ]);

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'type' => LedgerType::Deduction,
        'amount' => 20,
    ]);

    assertDatabaseHas(Batch::class, [
        'id' => $batch->getKey(),
        'recipients_count' => 2,
        'total_cost' => 20,
    ]);
});

it('charges and stores only unique recipients', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = normalPayload(recipients: ['09120000001', '09120000002', '09120000001']);

    post(route('api.v1.normal.store'), $payload, authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 80, // 100 - (2 * 10)
    ]);

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'type' => LedgerType::Deduction,
        'amount' => 20,
    ]);

    assertDatabaseHas(Batch::class, [
        'id' => $batch->getKey(),
        'recipients_count' => 2,
        'total_cost' => 20,
    ]);

    assertDatabaseCount(Message::class, 2);

    expect(Message::query()->where('recipient', '09120000001')->count())
        ->toBe(1);
});

it('returns the batch summary', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = normalPayload(recipients: ['09120000001', '09120000002', '09120000001']);

    $response = post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    $response->assertJson([
        'total_sms' => 2,
        'duplicates_removed' => 1,
        'total_cost' => 20,
        'currency' => 'Rial',
        'batch_id' => $batch->getKey(),
    ]);
});

it('rejects the request when the balance is insufficient', function (): void {
    $user = createUser(initialBalance: 10);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertPaymentRequired()
        ->assertJson(['message' => 'Insufficient balance.']);

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 10,
    ]);

    assertDatabaseEmpty(Batch::class);
    assertDatabaseEmpty(Message::class);
    assertDatabaseEmpty(LedgerEntry::class);
});

it('uses the entire balance', function (): void {
    $user = createUser(initialBalance: 20);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertAccepted();

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 0,
    ]);

    assertDatabaseCount(Batch::class, 1);
    assertDatabaseCount(Message::class, 2);
});

it('rejects more recipients than the configured limit', function (): void {
    Config::set('messages.max_recipients', 2);

    $user = createUser(initialBalance: 100);

    $payload = normalPayload(recipients: ['09120000001', '09120000002', '09120000003']);

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients');

    assertDatabaseEmpty(Batch::class);
});

it('validates the message', function (mixed $message): void {
    $user = createUser(initialBalance: 100);

    $payload = [...normalPayload(), 'message' => $message];

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message');
})->with([
    'missing' => ['message' => null],
    'not a string' => ['message' => ['Simple SMS message']],
    'too long' => ['message' => Str::repeat('a', 71)],
]);

it('accepts a message with the maximum length', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(Str::repeat('a', 70)), authHeader($user))
        ->assertAccepted();
});

it('validates that recipients is an array', function (mixed $recipients): void {
    $user = createUser(initialBalance: 100);

    $payload = [...normalPayload(), 'recipients' => $recipients];

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients');
})->with([
    'missing' => ['recipients' => null],
    'not an array' => ['recipients' => '09120000001'],
    'empty' => ['recipients' => []],
]);

it('validates each recipient', function (mixed $recipient): void {
    $user = createUser(initialBalance: 100);

    $payload = [...normalPayload(), 'recipients' => [$recipient]];

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients.0');
})->with([
    'missing' => ['recipient' => null],
    'not a string' => ['recipient' => 9120000001],
    'wrong prefix' => ['recipient' => '08120000001'],
    'too short' => ['recipient' => '0912000000'],
    'too long' => ['recipient' => '091200000012'],
    'not numeric' => ['recipient' => '0912abc0001'],
]);

it('validates the reference', function (mixed $reference): void {
    $user = createUser(initialBalance: 100);

    $payload = [...normalPayload(), 'reference' => $reference];

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reference');
})->with([
    'missing' => ['reference' => null],
    'not a string' => ['reference' => ['reference']],
]);

it('returns the original batch for a duplicate reference of the same user', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = normalPayload(recipients: ['09120000001']);

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted()
        ->assertJson(['batch_id' => $batch->getKey()]);

    assertDatabaseCount(Batch::class, 1);
    assertDatabaseCount(Message::class, 1);
    assertDatabaseCount(LedgerEntry::class, 1);
    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 90, // charged once
    ]);
});

it('allows the same reference for different users', function (): void {
    $firstUser = createUser(initialBalance: 100);
    $secondUser = createUser(initialBalance: 100);

    $payload = normalPayload(recipients: ['09120000001']);

    post(route('api.v1.normal.store'), $payload, authHeader($firstUser))
        ->assertAccepted();

    post(route('api.v1.normal.store'), $payload, authHeader($secondUser))
        ->assertAccepted();

    assertDatabaseCount(Batch::class, 2);
    Queue::assertPushed(SendNormalMessagesJob::class, 2);
});

it('dispatches the normal SMS job with the batch', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    Queue::assertPushedOn(
        'normal',
        SendNormalMessagesJob::class,
        fn (SendNormalMessagesJob $job): bool => $job->batch->getKey() === $batch->getKey()
    );
});

it('dispatches only one starting job for a large batch', function (): void {
    Config::set('messages.insert_chunk_size', 200);

    $user = createUser(initialBalance: 100_000);

    $recipients = Arr::map(
        range(1, 1_000),
        fn (int $number): string => '0912'.Str::padLeft((string) $number, 7, '0'),
    );

    $payload = normalPayload(recipients: $recipients);

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOnce(SendNormalMessagesJob::class);
});

it('dispatches only one normal SMS job for a duplicate reference', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = normalPayload();

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted();

    post(route('api.v1.normal.store'), $payload, authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOnce(SendNormalMessagesJob::class);
});

it('does not dispatch a normal SMS job when the balance is insufficient', function (): void {
    $user = createUser(initialBalance: 0);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertPaymentRequired();

    Queue::assertNothingPushed();
});

it('rate limits normal messages per user', function (): void {
    Config::set('rate_limits.normal.user', 1);
    Config::set('rate_limits.normal.ip', 100);

    $user = createUser(initialBalance: 100);

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertAccepted();

    post(route('api.v1.normal.store'), normalPayload(), authHeader($user))
        ->assertStatus(429);
});

// --------------
// Helpers
// --------------

/**
 * @param  array<string>  $recipients
 * @return array{message: string, recipients: array<string>, reference: string}
 */
function normalPayload(
    string $message = 'Simple SMS message',
    array $recipients = ['09120000001', '09120000002'],
    ?string $reference = null,
): array {
    return [
        'message' => $message,
        'recipients' => $recipients,
        'reference' => $reference ?? Str::random(),
    ];
}
