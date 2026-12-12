<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class RateLimitServiceProvider extends ServiceProvider
{
    private const string PING = 'ping';

    private const string NORMAL_MESSAGE = 'normal';

    private const string EXPRESS_MESSAGE = 'express';

    private const string CREDIT_REPORT = 'credit';

    private const string MESSAGE_REPORTS = 'reports';

    /**
     * Bootstrap the endpoint rate limiters.
     */
    public function boot(): void
    {
        RateLimiter::for(self::PING, fn (Request $request): Limit => $this->ipLimit(self::PING, $request));

        RateLimiter::for(self::NORMAL_MESSAGE, fn (Request $request): array => $this->limits(self::NORMAL_MESSAGE, $request));
        RateLimiter::for(self::EXPRESS_MESSAGE, fn (Request $request): array => $this->limits(self::EXPRESS_MESSAGE, $request));
        RateLimiter::for(self::CREDIT_REPORT, fn (Request $request): array => $this->limits(self::CREDIT_REPORT, $request));
        RateLimiter::for(self::MESSAGE_REPORTS, fn (Request $request): array => $this->limits(self::MESSAGE_REPORTS, $request));
    }

    /**
     * @return list<Limit>
     */
    private function limits(string $name, Request $request): array
    {
        $limits = [
            $this->ipLimit($name, $request),
        ];

        $userId = $request->header('X-User-Id');

        if (is_string($userId) && filled($userId)) {
            $limits[] = $this->userLimit($name, $userId);
        }

        return $limits;
    }

    private function ipLimit(string $name, Request $request): Limit
    {
        return Limit::perMinute(config()->integer("rate_limits.{$name}.ip"))
            ->by('ip:'.$request->ip());
    }

    private function userLimit(string $name, string $userId): Limit
    {
        return Limit::perMinute(config()->integer("rate_limits.{$name}.user"))
            ->by('user:'.$userId);
    }
}
