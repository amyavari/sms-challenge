<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

final class AppLogger
{
    private ?float $startedAt = null;

    public function start(): void
    {
        $this->startedAt = now()->getPreciseTimestamp(3);
    }

    public function elapsedMs(): int
    {
        if ($this->startedAt === null) {
            return 0;
        }

        return (int) round(now()->getPreciseTimestamp(3) - $this->startedAt);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $message, array $context = []): void
    {
        Log::info($message, $this->withElapsed($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $message, array $context = []): void
    {
        Log::warning($message, $this->withElapsed($context));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function error(string $message, array $context = []): void
    {
        Log::error($message, $this->withElapsed($context));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function withElapsed(array $context): array
    {
        if (! Arr::has($context, 'elapsed_ms')) {
            Arr::set($context, 'elapsed_ms', $this->elapsedMs());
        }

        return $context;
    }
}
