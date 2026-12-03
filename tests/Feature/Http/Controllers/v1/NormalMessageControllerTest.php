<?php

declare(strict_types=1);

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\post;

beforeEach(function (): void {
    Config::set('billing.sms_price', 10);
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
        ->count()->toBe(5); // 1000/200
    expect($elapsedMs)
        ->toBeLessThan(2_000);
});

// --------------
// Helpers
// --------------
