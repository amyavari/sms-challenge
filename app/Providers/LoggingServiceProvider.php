<?php

declare(strict_types=1);

namespace App\Providers;

use App\Logging\AppLogger;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Override;

final class LoggingServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    #[Override]
    public function register(): void
    {
        $this->app->scoped(AppLogger::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        $this->configureSlowQueryLogging();
    }

    /**
     * Log individual queries and total database time only above their thresholds.
     */
    private function configureSlowQueryLogging(): void
    {
        $slowQueryMs = config()->integer('logging.observability.slow_query_ms');
        $slowQueryTotalMs = config()->integer('logging.observability.slow_query_total_ms');

        DB::listen(function (QueryExecuted $query) use ($slowQueryMs): void {
            if ($query->time < $slowQueryMs) {
                return;
            }

            $this->app->make(AppLogger::class)->warning('db.slow_query', [
                'connection' => $query->connectionName,
                'duration_ms' => (int) round($query->time),
                'sql' => Str::limit($query->sql, 500),
            ]);
        });

        DB::whenQueryingForLongerThan($slowQueryTotalMs, function (Connection $connection, QueryExecuted $query): void {
            $this->app->make(AppLogger::class)->warning('db.slow_total', [
                'connection' => $query->connectionName,
                'total_ms' => (int) round($connection->totalQueryDuration()),
            ]);
        });
    }
}
