<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final readonly class ProviderLatencyTracker
{
    public function record(string $provider, int $latency): void
    {
        $floorMs = config()->integer('operators.latency_floor_ms');
        $sample = max($latency, $floorMs);

        $key = $this->key($provider);

        $current = Cache::get($key);

        if (! is_numeric($current)) {
            Cache::forever($key, $sample);

            return;
        }

        Cache::forever($key, $this->calculateEwma($sample, $current));
    }

    public function recordFailure(string $provider): void
    {
        $timeoutMs = config()->integer('operators.call_timeout_ms');

        $this->record($provider, $timeoutMs);
    }

    public function get(string $provider): float
    {
        $coldStartMs = config()->integer('operators.cold_start_latency_ms');

        return (float) Cache::get($this->key($provider), $coldStartMs);
    }

    private function key(string $provider): string
    {
        return "operators:latency:{$provider}";
    }

    private function calculateEwma(int $sample, float $current): float
    {
        $alpha = config()->float('operators.ewma_alpha');

        return ($alpha * $sample) + ((1 - $alpha) * $current);
    }
}
