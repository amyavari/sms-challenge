<?php

declare(strict_types=1);

use App\Enums\SentStatus;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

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

    $first = Message::factory()->for($batch)->for($user)->create();
    $second = Message::factory()->for($batch)->for($user)->create();
    $other = Message::factory()->for($otherBatch)->for($user)->create();
    $foreign = Message::factory()->for($foreignBatch)->for($otherUser)->create();

    $response = getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk();

    expect(messageReportDataIds($response))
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

    $oldest = Message::factory()->for($batch)->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:01:00'),
        'updated_at' => Date::parse('2026-12-01 08:01:00'),
    ]);

    $middle = Message::factory()->for($batch)->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:02:00'),
        'updated_at' => Date::parse('2026-12-01 08:02:00'),
    ]);

    $newest = Message::factory()->for($batch)->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:03:00'),
        'updated_at' => Date::parse('2026-12-01 08:03:00'),
    ]);

    $response = getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk();

    expect(messageReportDataIds($response))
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
        'recipient' => '09121234567',
        'type' => SmsType::Normal,
        'status' => SentStatus::Failed,
        'failed_reason' => 'operator timeout',
        'sent_at' => Date::parse('2026-12-01 08:05:00'),
        'expires_at' => Date::parse('2026-12-01 08:10:00'),
        'created_at' => Date::parse('2026-12-01 08:01:00'),
        'updated_at' => Date::parse('2026-12-01 08:06:00'),
    ]);

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data.0.type', 'messages')
        ->assertJsonPath('data.0.id', (string) $message->getKey())
        ->assertJsonPath('data.0.attributes.recipient', '09121234567')
        ->assertJsonPath('data.0.attributes.type', 'normal')
        ->assertJsonPath('data.0.attributes.status', 'failed')
        ->assertJsonPath('data.0.attributes.failed_reason', 'operator timeout')
        ->assertJsonPath('data.0.attributes.sent_at', Date::parse('2026-12-01 08:05:00')->toIso8601String())
        ->assertJsonPath('data.0.attributes.expires_at', Date::parse('2026-12-01 08:10:00')->toIso8601String())
        ->assertJsonPath('data.0.attributes.created_at', Date::parse('2026-12-01 08:01:00')->toIso8601String())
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

    Message::factory()->for($batch)->for($user)->count(5)->create();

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

    Message::factory()->for($batch)->for($user)->count(3)->create();

    getJson(route('api.v1.batches.messages.index', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
});

it('honors a custom per_page', function (): void {
    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(5)->create();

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

    Message::factory()->for($batch)->for($user)->count(3)->create();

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

    Message::factory()->for($batch)->for($user)->count(5)->create();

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

// --------------
// Helpers
// --------------

/**
 * @param  TestResponse<Response>  $response
 * @return array<int, string>
 */
function messageReportDataIds(TestResponse $response): array
{
    /** @var array<int, array{id: string}> $data */
    $data = $response->json('data');

    $ids = [];

    foreach ($data as $item) {
        $ids[] = $item['id'];
    }

    return $ids;
}
