<?php

declare(strict_types=1);

use App\Services\ProviderLatencyTracker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

beforeEach(function (): void {
    Config::set('operators.ewma_alpha', 0.2);
    Config::set('operators.latency_floor_ms', 10);
    Config::set('operators.cold_start_latency_ms', 1000);
    Config::set('operators.call_timeout_ms', 5000);
});

it('initializes EWMA with the first sample', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->record('operator-a', 200);

    expect($tracker->get('operator-a'))
        ->toEqual(200);
});

it('blends later samples with alpha', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->record('operator-a', 200);
    $tracker->record('operator-a', 400);

    expect($tracker->get('operator-a'))
        ->toEqual(240); // 0.2 * 400 + 0.8 * 200
});

it('stores the EWMA in the cache', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->record('operator-a', 200);
    $tracker->record('operator-a', 400);

    expect(Cache::get('operators:latency:operator-a'))
        ->toEqual(240); // 0.2 * 400 + 0.8 * 200
});

it('clamps samples below the floor', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->record('operator-a', 2);

    expect($tracker->get('operator-a'))
        ->toEqual(10);
});

it('keeps providers isolated', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->record('operator-a', 100);
    $tracker->record('operator-b', 500);

    expect($tracker->get('operator-a'))->toEqual(100);

    expect($tracker->get('operator-b'))->toEqual(500);
});

it('returns the cold-start latency before the first sample', function (): void {
    $tracker = makeProviderLatencyTracker();

    expect($tracker->get('operator-a'))
        ->toEqual(1000);
});

it('records a failure as the configured timeout', function (): void {
    $tracker = makeProviderLatencyTracker();

    $tracker->recordFailure('operator-a');

    expect($tracker->get('operator-a'))
        ->toEqual(5000);
});

// --------------
// Helpers
// --------------

function makeProviderLatencyTracker(): ProviderLatencyTracker
{
    return resolve(ProviderLatencyTracker::class);
}
