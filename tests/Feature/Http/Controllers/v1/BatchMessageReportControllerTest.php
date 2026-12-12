<?php

declare(strict_types=1);

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;

beforeEach(function (): void {
    Config::set('billing.currency', 'Rial');
    Config::set('reports.default_per_page', 20);
    Config::set('reports.max_per_page', 100);
});

it('returns only messages of the requested batch', function (): void {
    $user = createUser();
    $otherUser = createUser();

    $batch = Batch::factory()->for($user)->create();
    $otherBatch = Batch::factory()->for($user)->create();
    $foreignBatch = Batch::factory()->for($otherUser)->create();

    $first = Message::factory()->for($batch)->for($user)->atBatchTime($batch)->create();
    $second = Message::factory()->for($batch)->for($user)->atBatchTime($batch)->create();
    $other = Message::factory()->for($otherBatch)->for($user)->atBatchTime($otherBatch)->create();
    $foreign = Message::factory()->for($foreignBatch)->for($otherUser)->atBatchTime($foreignBatch)->create();

    $response = getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk();

    $messageIds = Arr::pluck($response->json('data'), 'id');
    expect($messageIds)
        ->toEqualCanonicalizing([(string) $first->getKey(), (string) $second->getKey()]);

    $response
        ->assertJsonMissing(['id' => (string) $other->getKey()])
        ->assertJsonMissing(['id' => (string) $foreign->getKey()]);
});

it('orders messages oldest first', function (): void {
    $user = createUser();
    $createdAt = Date::parse('2026-12-01 08:00:00');

    $batch = Batch::factory()->for($user)->create([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    $oldest = Message::factory()->for($batch)->for($user)->atBatchTime($batch)->create();
    $middle = Message::factory()->for($batch)->for($user)->atBatchTime($batch)->create();
    $newest = Message::factory()->for($batch)->for($user)->atBatchTime($batch)->create();

    $response = getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk();

    $messageIds = Arr::pluck($response->json('data'), 'id');
    expect($messageIds)
        ->toBe([
            (string) $oldest->getKey(),
            (string) $middle->getKey(),
            (string) $newest->getKey(),
        ]);
});

it('returns a JSON:API collection with message attributes', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:00:00'),
        'updated_at' => Date::parse('2026-12-01 08:00:00'),
    ]);

    $message = Message::factory()->for($batch)->for($user)->create([
        'recipient' => '09120000001',
        'type' => SmsType::Normal,
        'status' => SentStatus::Failed,
        'failed_reason' => 'operator timeout',
        'sent_at' => Date::parse('2026-12-01 08:05:00'),
        'expires_at' => Date::parse('2026-12-01 08:10:00'),
        'created_at' => Date::parse('2026-12-01 08:00:00'),
        'updated_at' => Date::parse('2026-12-01 08:06:00'),
    ]);

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data.0.type', 'messages')
        ->assertJsonPath('data.0.id', (string) $message->getKey())
        ->assertJsonPath('data.0.attributes.recipient', '09120000001')
        ->assertJsonPath('data.0.attributes.type', 'normal')
        ->assertJsonPath('data.0.attributes.status', 'failed')
        ->assertJsonPath('data.0.attributes.failed_reason', 'operator timeout')
        ->assertJsonPath('data.0.attributes.sent_at', Date::parse('2026-12-01 08:05:00')->toIso8601String())
        ->assertJsonPath('data.0.attributes.expires_at', Date::parse('2026-12-01 08:10:00')->toIso8601String())
        ->assertJsonPath('data.0.attributes.created_at', Date::parse('2026-12-01 08:00:00')->toIso8601String())
        ->assertJsonPath('data.0.attributes.updated_at', Date::parse('2026-12-01 08:06:00')->toIso8601String())
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'type',
                    'attributes' => [
                        'recipient',
                        'type',
                        'status',
                        'failed_reason',
                        'sent_at',
                        'expires_at',
                        'created_at',
                        'updated_at',
                    ],
                ],
            ],
        ]);
});

it('paginates messages with a stable keyset', function (): void {
    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(5)->atBatchTime($batch)->create();

    $queries = ['batch' => $batch, 'per_page' => 2];
    $response = getJson(route('api.v1.batches.messages.index', $queries), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    expect($response->json('links.next'))->toBeString();
    expect($response->json('meta.next_cursor'))->toBeString();
});

it('uses the default per_page when omitted', function (): void {
    Config::set('reports.default_per_page', 2);

    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(3)->atBatchTime($batch)->create();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
});

it('honors a custom per_page', function (): void {
    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(5)->atBatchTime($batch)->create();

    $queries = ['batch' => $batch, 'per_page' => 3];
    getJson(route('api.v1.batches.messages.index', $queries), authHeader($user))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.per_page', 3);
});

it('clamps per_page above the configured maximum', function (): void {
    Config::set('reports.max_per_page', 2);

    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(3)->atBatchTime($batch)->create();

    $queries = ['batch' => $batch, 'per_page' => 50];
    getJson(route('api.v1.batches.messages.index', $queries), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
});

it('falls back to the default per_page when the value is invalid', function (mixed $perPage): void {
    Config::set('reports.default_per_page', 2);

    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(5)->atBatchTime($batch)->create();

    $queries = ['batch' => $batch, 'per_page' => $perPage];
    getJson(route('api.v1.batches.messages.index', $queries), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
})->with([
    'zero' => [0],
    'negative' => [-1],
    'not an integer' => ['abc'],
    'an array' => [['2']],
]);

it('returns an empty collection when the batch has no messages', function (): void {
    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data', []);
});

it('returns 404 for another user batch', function (): void {
    $owner = createUser();
    $otherUser = createUser();

    $batch = Batch::factory()->for($owner)->create();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($otherUser))
        ->assertNotFound();
});

it('returns 404 for an unknown batch', function (): void {
    $user = createUser();

    getJson(route('api.v1.batches.messages.index', (string) Str::uuid()), authHeader($user))
        ->assertNotFound();
});

it('returns 404 for a malformed batch id', function (): void {
    $user = createUser();

    getJson(route('api.v1.batches.messages.index', 'not-a-uuid'), authHeader($user))
        ->assertNotFound();
});

it('rejects a request without a user header', function (): void {
    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.messages.index', $batch))
        ->assertUnauthorized();
});

it('rate limits the batch messages report per user', function (): void {
    Config::set('rate_limits.reports.user', 1);
    Config::set('rate_limits.reports.ip', 100);

    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertStatus(429);
});
