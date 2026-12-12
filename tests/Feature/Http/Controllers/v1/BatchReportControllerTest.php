<?php

declare(strict_types=1);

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

// --------------
// List
// --------------

it('returns only the current user batches', function (): void {
    $user = createUser();
    $otherUser = createUser();

    $first = Batch::factory()->for($user)->create();
    $second = Batch::factory()->for($user)->create();
    $foreign = Batch::factory()->for($otherUser)->create();

    $response = getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertOk();

    $batchIds = Arr::pluck($response->json('data'), 'id');
    expect($batchIds)
        ->toEqualCanonicalizing([$first->getKey(), $second->getKey()]);

    $response->assertJsonMissing(['id' => $foreign->getKey()]);
});

it('returns a JSON:API collection with the expected type and attributes', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->normal()->create([
        'reference' => 'order-123',
        'text' => 'Simple SMS',
        'recipients_count' => 2,
        'total_cost' => 20,
    ]);

    getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data.0.type', 'batches')
        ->assertJsonPath('data.0.id', $batch->getKey())
        ->assertJsonPath('data.0.attributes.reference', 'order-123')
        ->assertJsonPath('data.0.attributes.type', 'normal')
        ->assertJsonPath('data.0.attributes.text', 'Simple SMS')
        ->assertJsonPath('data.0.attributes.recipients_count', 2)
        ->assertJsonPath('data.0.attributes.total_cost', 20)
        ->assertJsonPath('data.0.attributes.currency', 'Rial')
        ->assertJsonPath('data.0.links.self', route('api.v1.batches.show', $batch))
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'type',
                    'attributes' => [
                        'reference',
                        'type',
                        'text',
                        'recipients_count',
                        'total_cost',
                        'currency',
                        'created_at',
                        'updated_at',
                    ],
                    'links' => ['self'],
                ],
            ],
        ]);
});

it('orders batches newest first', function (): void {
    $user = createUser();

    $oldest = Batch::factory()->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:00:00'),
        'updated_at' => Date::parse('2026-12-01 08:00:00'),
    ]);

    $middle = Batch::factory()->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:01:00'),
        'updated_at' => Date::parse('2026-12-01 08:01:00'),
    ]);

    $newest = Batch::factory()->for($user)->create([
        'created_at' => Date::parse('2026-12-01 08:02:00'),
        'updated_at' => Date::parse('2026-12-01 08:02:00'),
    ]);

    $response = getJson(route('api.v1.batches.index'), authHeader($user))->assertOk();

    $batchIds = Arr::pluck($response->json('data'), 'id');
    expect($batchIds)
        ->toBe([$newest->getKey(), $middle->getKey(), $oldest->getKey()]);
});

it('paginates batches with a stable keyset', function (): void {
    $user = createUser();

    Batch::factory()->for($user)->count(5)->create();

    $response = getJson(route('api.v1.batches.index', ['per_page' => 2]), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data');

    expect($response->json('links.next'))
        ->toBeString();
    expect($response->json('meta.next_cursor'))
        ->toBeString();
});

it('uses the default per_page when omitted', function (): void {
    Config::set('reports.default_per_page', 2);

    $user = createUser();

    Batch::factory()->for($user)->count(5)->create();

    $response = getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
});

it('honors a custom per_page', function (): void {
    $user = createUser();

    Batch::factory()->for($user)->count(5)->create();

    getJson(route('api.v1.batches.index', ['per_page' => 3]), authHeader($user))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.per_page', 3);
});

it('clamps per_page above the configured maximum', function (): void {
    Config::set('reports.max_per_page', 2);

    $user = createUser();

    Batch::factory()->for($user)->count(3)->create();

    $response = getJson(route('api.v1.batches.index', ['per_page' => 50]), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
});

it('falls back to the default per_page when the value is invalid', function (mixed $perPage): void {
    Config::set('reports.default_per_page', 2);

    $user = createUser();

    Batch::factory()->for($user)->count(5)->create();

    getJson(route('api.v1.batches.index', ['per_page' => $perPage]), authHeader($user))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 2);
})->with([
    'zero' => [0],
    'negative' => [-1],
    'not an integer' => ['abc'],
    'an array' => [['2']],
]);

it('returns an empty collection when the user has no batches', function (): void {
    $user = createUser();

    getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data', []);
});

it('rejects a list request without a user header', function (): void {
    getJson(route('api.v1.batches.index'))
        ->assertUnauthorized();
});

// --------------
// Detail
// --------------

it('returns a single batch resource', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->normal()->create([
        'reference' => 'order-123',
        'text' => 'Simple SMS',
        'recipients_count' => 2,
        'total_cost' => 20,
    ]);

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('data.type', 'batches')
        ->assertJsonPath('data.id', $batch->getKey())
        ->assertJsonPath('data.attributes.reference', 'order-123')
        ->assertJsonPath('data.attributes.type', 'normal')
        ->assertJsonPath('data.attributes.text', 'Simple SMS')
        ->assertJsonPath('data.attributes.recipients_count', 2)
        ->assertJsonPath('data.attributes.total_cost', 20)
        ->assertJsonPath('data.attributes.currency', 'Rial')
        ->assertJsonPath('data.links.self', route('api.v1.batches.show', $batch))
        ->assertJsonStructure([
            'data' => [
                'id',
                'type',
                'attributes' => [
                    'reference',
                    'type',
                    'text',
                    'recipients_count',
                    'total_cost',
                    'currency',
                    'created_at',
                    'updated_at',
                ],
                'links' => ['self'],
            ],
            'meta' => [
                'summary' => [
                    'status_counts' => [
                        'queued',
                        'processing',
                        'successful',
                        'failed',
                        'unknown',
                    ],
                ],
            ],
        ]);
});

it('returns 404 for another user batch', function (): void {
    $owner = createUser();
    $otherUser = createUser();

    $batch = Batch::factory()->for($owner)->create();

    getJson(route('api.v1.batches.show', $batch), authHeader($otherUser))
        ->assertNotFound();
});

it('returns 404 for an unknown batch', function (): void {
    $user = createUser();

    getJson(route('api.v1.batches.show', (string) Str::uuid()), authHeader($user))
        ->assertNotFound();
});

it('returns 404 for a malformed batch id', function (): void {
    $user = createUser();

    getJson(route('api.v1.batches.show', 'not-a-uuid'), authHeader($user))
        ->assertNotFound();
});

it('rejects a detail request without a user header', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.show', $batch))
        ->assertUnauthorized();
});

it('returns status counts for every status including zeros', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->create();

    Message::factory()->for($batch)->for($user)->count(2)->queued()->atBatchTime($batch)->create();
    Message::factory()->for($batch)->for($user)->count(1)->processing()->atBatchTime($batch)->create();
    Message::factory()->for($batch)->for($user)->count(3)->successful()->atBatchTime($batch)->create();
    Message::factory()->for($batch)->for($user)->count(1)->failed()->atBatchTime($batch)->create();
    Message::factory()->for($batch)->for($user)->count(1)->unknown()->atBatchTime($batch)->create();

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('meta.summary.status_counts.queued', 2)
        ->assertJsonPath('meta.summary.status_counts.processing', 1)
        ->assertJsonPath('meta.summary.status_counts.successful', 3)
        ->assertJsonPath('meta.summary.status_counts.failed', 1)
        ->assertJsonPath('meta.summary.status_counts.unknown', 1);
});

it('counts only messages of the requested batch and user', function (): void {
    $user = createUser();
    $otherUser = createUser();

    $batch = Batch::factory()->for($user)->create();
    $otherBatch = Batch::factory()->for($user)->create();
    $foreignBatch = Batch::factory()->for($otherUser)->create();

    Message::factory()->for($batch)->for($user)->count(2)
        ->successful()->atBatchTime($batch)->create();

    Message::factory()->for($otherBatch)->for($user)->count(5)
        ->successful()->atBatchTime($otherBatch)->create();

    Message::factory()->for($foreignBatch)->for($otherUser)->count(7)
        ->successful()->atBatchTime($foreignBatch)->create();

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('meta.summary.status_counts.successful', 2)
        ->assertJsonPath('meta.summary.status_counts.queued', 0);
});

it('returns zero counts for a batch with no messages', function (): void {
    $user = createUser();

    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertOk()
        ->assertJsonPath('meta.summary.status_counts.queued', 0)
        ->assertJsonPath('meta.summary.status_counts.processing', 0)
        ->assertJsonPath('meta.summary.status_counts.successful', 0)
        ->assertJsonPath('meta.summary.status_counts.failed', 0)
        ->assertJsonPath('meta.summary.status_counts.unknown', 0);
});

it('rate limits the batches index per user', function (): void {
    Config::set('rate_limits.reports.user', 1);
    Config::set('rate_limits.reports.ip', 100);

    $user = createUser();

    getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertOk();

    getJson(route('api.v1.batches.index'), authHeader($user))
        ->assertStatus(429);
});

it('rate limits the batch report per user', function (): void {
    Config::set('rate_limits.reports.user', 1);
    Config::set('rate_limits.reports.ip', 100);

    $user = createUser();
    $batch = Batch::factory()->for($user)->create();

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertOk();

    getJson(route('api.v1.batches.show', $batch), authHeader($user))
        ->assertStatus(429);
});
