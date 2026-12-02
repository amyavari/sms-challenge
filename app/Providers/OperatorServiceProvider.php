<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Operator;
use App\Services\OperatorA;
use App\Services\OperatorManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;

final class OperatorServiceProvider extends ServiceProvider
{
    /**
     * List of all operators to register
     */
    public const array OPERATORS = [
        'operator-a' => OperatorA::class,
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
    }
}
