<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Operator;
use App\Contracts\ProviderSelector;
use App\Services\OperatorA;
use App\Services\OperatorB;
use App\Services\OperatorManager;
use App\Services\ProviderLatencyTracker;
use App\Services\WeightedRandomProviderSelector;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Random\Randomizer;

final class OperatorServiceProvider extends ServiceProvider
{
    /**
     * List of all operators to register
     */
    public const array OPERATORS = [
        'operator-a' => OperatorA::class,
        'operator-b' => OperatorB::class,
    ];

    /**
     * Register services.
     */
    #[Override]
    public function register(): void
    {
        $this->app->singleton(function (Application $app): OperatorManager {
            $manager = new OperatorManager($app);

            foreach (self::OPERATORS as $operator => $class) {
                $manager->extend($operator, fn (): Operator => $app->make($class));
            }

            return $manager;
        });

        $this->app->singleton(
            ProviderSelector::class,
            fn (Application $app): ProviderSelector => new WeightedRandomProviderSelector(
                $app->make(ProviderLatencyTracker::class),
                $app->make(Randomizer::class),
                array_keys(self::OPERATORS),
            ),
        );
    }
}
