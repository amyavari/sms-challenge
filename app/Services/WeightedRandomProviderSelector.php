<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ProviderSelector;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Random\Randomizer;

final readonly class WeightedRandomProviderSelector implements ProviderSelector
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        private ProviderLatencyTracker $latencyTracker,
        private Randomizer $randomizer,
        private array $providers,
    ) {}

    /**
     * {@inheritdoc}
     */
    public function select(array $excluded = []): ?string
    {
        $candidates = $this->candidates($excluded);

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $weights = $this->weights($candidates->all());
        $roll = $this->randomizer->getFloat(0, array_sum($weights));

        return $this->rolledProvider($roll, $weights) ?? $candidates->last();
    }

    /**
     * @param  list<string>  $excluded
     * @return Collection<int, string>
     */
    private function candidates(array $excluded): Collection
    {
        return collect($this->providers)->diff($excluded)->values();
    }

    /**
     * @param  list<string>  $providers
     * @return array<string, float>
     */
    private function weights(array $providers): array
    {
        return Arr::mapWithKeys(
            $providers,
            fn (string $provider): array => [$provider => $this->calculateWeight($provider)],
        );
    }

    private function calculateWeight(string $provider): float
    {
        $floor = (float) config()->integer('operators.latency_floor_ms');

        return 1 / max($this->latencyTracker->get($provider), $floor);
    }

    /**
     * @param  array<string, float>  $weights
     */
    private function rolledProvider(float $roll, array $weights): ?string
    {
        foreach ($weights as $provider => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return $provider;
            }
        }

        return null;
    }
}
