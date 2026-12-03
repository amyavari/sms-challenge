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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();
});

it('stores batch in the database', function (): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => $reference = Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user));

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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Message::class, [
        'batch_id' => $batch->getKey(),
        'user_id' => $user->getKey(),
        'recipient' => '09121234567',
        'type' => SmsType::Normal,
        'status' => SentStatus::Queued,
    ]);

    assertDatabaseHas(Message::class, [
        'batch_id' => $batch->getKey(),
        'user_id' => $user->getKey(),
        'recipient' => '09131234568',
        'type' => SmsType::Normal,
        'status' => SentStatus::Queued,
    ]);
});

it('stores messages in bulk', function (): void {
    Config::set('messages.insert_chunk_size', 200);

    $user = createUser(initialBalance: 100_000);

    // 1_000 messages as test
    $recipients = collect(range(1, 1_000))
        ->map(fn (int $number): string => '0912'.Str::padLeft((string) $number, 7, '0'))
        ->all();

    $queries = collect();
    DB::listen(fn (QueryExecuted $query) => $queries->push($query->sql));

    $startedAt = hrtime(true);

    $body = [
        'message' => 'Bulk SMS message',
        'recipients' => $recipients,
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $body, authHeader($user));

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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user));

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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568', '09121234567'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user));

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

    expect(Message::query()->where('recipient', '09121234567')->count())
        ->toBe(1);
});

it('returns the batch summary', function (): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568', '09121234567'],
        'reference' => Str::random(),
    ];

    $response = post(route('api.v1.normal.store'), $data, authHeader($user))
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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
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

    $body = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $body, authHeader($user))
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

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568', '09141234569'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients');

    assertDatabaseEmpty(Batch::class);
});

it('validates the message', function (mixed $message): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => $message,
        'recipients' => ['09121234567'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message');
})->with([
    'missing' => ['message' => null],
    'not a string' => ['message' => ['Simple SMS message']],
    'too long' => ['message' => Str::repeat('a', 71)],
]);

it('accepts a message with the maximum length', function (): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => Str::repeat('a', 70),
        'recipients' => ['09121234567'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();
});

it('validates that recipients is an array', function (mixed $recipients): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => $recipients,
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients');
})->with([
    'missing' => ['recipients' => null],
    'not an array' => ['recipients' => '09121234567'],
    'empty' => ['recipients' => []],
]);

it('validates each recipient', function (mixed $recipient): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => [$recipient],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipients.0');
})->with([
    'missing' => ['recipient' => null],
    'not a string' => ['recipient' => 9121234567],
    'wrong prefix' => ['recipient' => '08121234567'],
    'too short' => ['recipient' => '0912123456'],
    'too long' => ['recipient' => '091212345678'],
    'not numeric' => ['recipient' => '0912abc4567'],
]);

it('validates the reference', function (mixed $reference): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567'],
        'reference' => $reference,
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reference');
})->with([
    'missing' => ['reference' => null],
    'not a string' => ['reference' => ['reference']],
]);

it('returns the original batch for a duplicate reference of the same user', function (): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    post(route('api.v1.normal.store'), $data, authHeader($user))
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
    Queue::fake();

    $firstUser = createUser(initialBalance: 100);
    $secondUser = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($firstUser))
        ->assertAccepted();

    post(route('api.v1.normal.store'), $data, authHeader($secondUser))
        ->assertAccepted();

    assertDatabaseCount(Batch::class, 2);
    Queue::assertPushed(SendNormalMessagesJob::class, 2);
});

it('dispatches the normal SMS job with the batch', function (): void {
    Queue::fake();

    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    Queue::assertPushedOn(
        'normal',
        SendNormalMessagesJob::class,
        fn (SendNormalMessagesJob $job): bool => $job->batchId === $batch->getKey()
    );
});

it('dispatches only one starting job for a large batch', function (): void {
    Queue::fake();

    Config::set('messages.insert_chunk_size', 200);

    $user = createUser(initialBalance: 100_000);

    $recipients = collect(range(1, 1_000))
        ->map(fn (int $number): string => '0912'.Str::padLeft((string) $number, 7, '0'))
        ->all();

    $data = [
        'message' => 'Bulk SMS message',
        'recipients' => $recipients,
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOnce(SendNormalMessagesJob::class);
});

it('dispatches only one normal SMS job for a duplicate reference', function (): void {
    Queue::fake();

    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOnce(SendNormalMessagesJob::class);
});

it('does not dispatch a normal SMS job when the balance is insufficient', function (): void {
    Queue::fake();

    $user = createUser(initialBalance: 0);

    $data = [
        'message' => 'Simple SMS message',
        'recipients' => ['09121234567', '09131234568'],
        'reference' => Str::random(),
    ];

    post(route('api.v1.normal.store'), $data, authHeader($user))
        ->assertPaymentRequired();

    Queue::assertNothingPushed();
});

// --------------
// Helpers
// --------------
