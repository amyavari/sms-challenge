<?php

declare(strict_types=1);

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

beforeEach(function (): void {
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
        'recipient' => '09121234567',
        'type' => SmsType::Express,
        'status' => SentStatus::Queued,
    ]);

    assertDatabaseCount(Message::class, 1);
});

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
function expressPayload(string $message = 'Express SMS message', string $recipient = '09121234567', ?string $reference = null): array
{
    return [
        'message' => $message,
        'recipient' => $recipient,
        'reference' => $reference ?? Str::random(),
    ];
}
