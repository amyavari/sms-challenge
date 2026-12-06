<?php

declare(strict_types=1);

use App\Services\ProviderLatencyTracker;
use App\Services\WeightedRandomProviderSelector;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Random\Engine\Mt19937;
use Random\Randomizer;

beforeEach(function (): void {
    Config::set('operators.ewma_alpha', 0.2);
    Config::set('operators.latency_floor_ms', 10);
    Config::set('operators.cold_start_latency_ms', 1000);
});

it('returns null when no providers are configured', function (): void {
    $selector = makeWeightedSelector([]);

    expect($selector->select())
        ->toBeNull();
});

it('returns the only provider', function (): void {
    $selector = makeWeightedSelector(['provider-a']);

    expect($selector->select())
        ->toBe('provider-a');
});

it('excludes providers already tried', function (): void {
    $selector = makeWeightedSelector(['provider-a', 'provider-b']);

    expect($selector->select(['provider-a']))
        ->toBe('provider-b');
});

it('returns null when every provider is excluded', function (): void {
    $selector = makeWeightedSelector(['provider-a', 'provider-b']);

    expect($selector->select(['provider-a', 'provider-b']))
        ->toBeNull();
});

it('gives a lower-latency provider a larger share', function (): void {
    $tracker = resolve(ProviderLatencyTracker::class);

    $tracker->record('provider-a', 100);
    $tracker->record('provider-b', 400);

    $counts = countProviderSelections(
        makeWeightedSelector(['provider-a', 'provider-b'], tracker: $tracker),
        times: 1000,
    );

    // Provider A is 4x faster, so its expected share is 4x bigger.
    // We assert 2x to keep the test stable.
    expect(shareOfSelections($counts, 'provider-a', 1000))
        ->toBeGreaterThan(shareOfSelections($counts, 'provider-b', 1000) * 2);
});

it('keeps cold-start providers roughly even', function (): void {
    $counts = countProviderSelections(
        makeWeightedSelector(['provider-a', 'provider-b']),
        times: 1000,
    );

    // Both start at the same latency, so the share is almost 0.5.
    expect(shareOfSelections($counts, 'provider-a', 1000))->toBeBetween(0.4, 0.6)
        ->and(shareOfSelections($counts, 'provider-b', 1000))->toBeBetween(0.4, 0.6);
});

it('shifts traffic away after a provider degrades', function (): void {
    $tracker = resolve(ProviderLatencyTracker::class);

    $tracker->record('provider-a', 100);
    $tracker->record('provider-b', 100);

    $selector = makeWeightedSelector(['provider-a', 'provider-b'], tracker: $tracker);

    $before = countProviderSelections($selector, times: 400);

    $tracker->record('provider-a', 800);
    $tracker->record('provider-a', 800);
    $tracker->record('provider-a', 800);

    $after = countProviderSelections($selector, times: 400);

    // B should gain at least 15 percentage points after A degrades.
    expect(shareOfSelections($after, 'provider-b', 400))
        ->toBeGreaterThan(shareOfSelections($before, 'provider-b', 400) + 0.15);
});

// --------------
// Helpers
// --------------

/**
 * @param  list<string>  $providers
 */
function makeWeightedSelector(array $providers, int $seed = 42, ?ProviderLatencyTracker $tracker = null): WeightedRandomProviderSelector
{
    return new WeightedRandomProviderSelector(
        $tracker ?? resolve(ProviderLatencyTracker::class),
        new Randomizer(new Mt19937($seed)),
        $providers,
    );
}

/**
 * @return array<string, int>
 */
function countProviderSelections(WeightedRandomProviderSelector $selector, int $times): array
{
    return Collection::times($times, function () use ($selector): string {
        $provider = $selector->select();

        throw_if($provider === null, RuntimeException::class, 'The selector returned no provider.');

        return $provider;
    })->countBy()->all();
}

/**
 * Share of selections for one provider as a fraction of the total.
 *
 * @param  array<string, int>  $counts
 */
function shareOfSelections(array $counts, string $provider, int $total): float
{
    return ($counts[$provider] ?? 0) / $total;
}
