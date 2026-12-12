<?php

declare(strict_types=1);

use App\Enums\LedgerType;
use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Jobs\SendExpressMessagesJob;
use App\Models\Account;
use App\Models\Batch;
use App\Models\LedgerEntry;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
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
    Config::set('messages.max_text_length', 70);
    Config::set('messages.express_give_up_after', 120);
});

it('receives an express message', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();
});

it('stores batch in the database', function (): void {
    $user = createUser(initialBalance: 100);

    $reference = Str::random();

    post(route('api.v1.express.store'), expressPayload(reference: $reference), authHeader($user));

    assertDatabaseHas(Batch::class, [
        'user_id' => $user->getKey(),
        'reference' => $reference,
        'type' => SmsType::Express,
        'text' => 'Express SMS message',
        'recipients_count' => 1,
        'total_cost' => 10,
    ]);
});

it('stores the message in the database', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Message::class, [
        'batch_id' => $batch->getKey(),
        'user_id' => $user->getKey(),
        'recipient' => '09120000001',
        'type' => SmsType::Express,
        'status' => SentStatus::Queued,
    ]);

    assertDatabaseCount(Message::class, 1);
});

it('stamps the message with the batch created_at', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user));

    $batch = Batch::query()->sole();
    $message = Message::query()->sole();

    expect($message->created_at?->equalTo($batch->created_at))
        ->toBeTrue();
});

it('charges user for their message', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user));

    $batch = Batch::query()->sole();

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 90, // 100 - 10
    ]);

    assertDatabaseHas(LedgerEntry::class, [
        'user_id' => $user->getKey(),
        'batch_id' => $batch->getKey(),
        'type' => LedgerType::Deduction,
        'amount' => 10,
    ]);
});

it('returns the batch summary', function (): void {
    $user = createUser(initialBalance: 100);

    $response = post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    $response->assertJson([
        'batch_id' => $batch->getKey(),
        'total_cost' => 10,
        'currency' => 'Rial',
    ]);
});

it('rejects the request when the balance is insufficient', function (): void {
    $user = createUser(initialBalance: 9);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertPaymentRequired()
        ->assertJson(['message' => 'Insufficient balance.']);

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 9,
    ]);

    assertDatabaseEmpty(Batch::class);
    assertDatabaseEmpty(Message::class);
    assertDatabaseEmpty(LedgerEntry::class);
});

it('uses the entire balance', function (): void {
    $user = createUser(initialBalance: 10);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();

    assertDatabaseHas(Account::class, [
        'user_id' => $user->getKey(),
        'balance' => 0,
    ]);

    assertDatabaseCount(Batch::class, 1);
    assertDatabaseCount(Message::class, 1);
});

it('validates the message', function (mixed $message): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => $message,
        'recipient' => '09120000001',
        'reference' => Str::random(),
    ];

    post(route('api.v1.express.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message');
})->with([
    'missing' => ['message' => null],
    'not a string' => ['message' => ['Express SMS message']],
    'too long' => ['message' => Str::repeat('a', 71)],
]);

it('accepts a message with the maximum length', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(message: Str::repeat('a', 70)), authHeader($user))
        ->assertAccepted();

    expect(Batch::query()->sole()->text)
        ->toHaveLength(70);
});

it('validates the recipient', function (mixed $recipient): void {
    $user = createUser(initialBalance: 100);

    $data = [
        'message' => 'Express SMS message',
        'recipient' => $recipient,
        'reference' => Str::random(),
    ];

    post(route('api.v1.express.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('recipient');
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

    $data = [
        'message' => 'Express SMS message',
        'recipient' => '09120000001',
        'reference' => $reference,
    ];

    post(route('api.v1.express.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reference');
})->with([
    'missing' => ['reference' => null],
    'not a string' => ['reference' => ['reference']],
]);

it('returns the original batch for a duplicate reference of the same user', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = expressPayload();

    post(route('api.v1.express.store'), $payload, authHeader($user))
        ->assertAccepted();

    $batch = Batch::query()->sole();

    post(route('api.v1.express.store'), $payload, authHeader($user))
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

    $reference = Str::random();

    post(route('api.v1.express.store'), expressPayload(reference: $reference), authHeader($firstUser))
        ->assertAccepted();

    post(route('api.v1.express.store'), expressPayload(reference: $reference), authHeader($secondUser))
        ->assertAccepted();

    assertDatabaseCount(Batch::class, 2);
    assertDatabaseCount(Message::class, 2);

    expect(Batch::query()->where('reference', $reference)->count())
        ->toBe(2);
});

it('dispatches the express SMS job', function (): void {
    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOn('express', SendExpressMessagesJob::class);
});

it('dispatches only one express SMS job for a duplicate reference', function (): void {
    $user = createUser(initialBalance: 100);

    $payload = expressPayload();

    post(route('api.v1.express.store'), $payload, authHeader($user))
        ->assertAccepted();

    post(route('api.v1.express.store'), $payload, authHeader($user))
        ->assertAccepted();

    Queue::assertPushedOnce(SendExpressMessagesJob::class);
});

it('dispatches only one express SMS job for two users at the same time', function (): void {
    $firstUser = createUser(initialBalance: 100);
    $secondUser = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($firstUser))
        ->assertAccepted();

    post(route('api.v1.express.store'), expressPayload(), authHeader($secondUser))
        ->assertAccepted();

    assertDatabaseCount(Batch::class, 2);
    assertDatabaseCount(Message::class, 2);

    Queue::assertPushedOnce(SendExpressMessagesJob::class);
});

it('does not dispatch an express SMS job when the balance is insufficient', function (): void {
    $user = createUser(initialBalance: 0);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertPaymentRequired();

    Queue::assertNothingPushed();
});

it('rate limits express messages per user', function (): void {
    Config::set('rate_limits.express.user', 1);
    Config::set('rate_limits.express.ip', 100);

    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertStatus(429);
});

it('validates expires_at', function (mixed $expiresAt): void {
    Date::setTestNow('2026-12-04 12:00:00');

    $user = createUser(initialBalance: 100);

    $data = [
        ...expressPayload(),
        'expires_at' => $expiresAt,
    ];

    post(route('api.v1.express.store'), $data, authHeader($user))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('expires_at');
})->with([
    'in the past' => ['expiresAt' => '2026-12-04 11:59:59'],
    'now' => ['expiresAt' => '2026-12-04 12:00:00'],
    'not a date' => ['expiresAt' => 'not-a-date'],
    'not a string' => ['expiresAt' => ['2026-12-04 12:03:00']],
]);

it('sets expires_at when the user provides it', function (): void {
    Date::setTestNow('2026-12-04 12:00:00');

    $user = createUser(initialBalance: 100);

    $data = [
        ...expressPayload(),
        'expires_at' => '2026-12-04 12:03:00',
    ];

    post(route('api.v1.express.store'), $data, authHeader($user))
        ->assertAccepted();

    expect(Message::query()->sole()->expires_at?->toDateTimeString())
        ->toBe('2026-12-04 12:03:00');
});

it('uses the configured give-up deadline when the user does not provide expires_at', function (): void {
    Config::set('messages.express_give_up_after', 120); // 2 minutes

    Date::setTestNow('2026-12-04 12:00:00');

    $user = createUser(initialBalance: 100);

    post(route('api.v1.express.store'), expressPayload(), authHeader($user))
        ->assertAccepted();

    expect(Message::query()->sole()->expires_at?->toDateTimeString())
        ->toBe('2026-12-04 12:02:00');
});

// --------------
// Helpers
// --------------

/**
 * @return array{message: string, recipient: string, reference: string}
 */
function expressPayload(string $message = 'Express SMS message', string $recipient = '09120000001', ?string $reference = null): array
{
    return [
        'message' => $message,
        'recipient' => $recipient,
        'reference' => $reference ?? Str::random(),
    ];
}
