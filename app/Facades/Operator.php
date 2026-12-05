<?php

declare(strict_types=1);

namespace App\Facades;

use App\Services\OperatorManager;
use Illuminate\Support\Facades\Facade;
use Override;
use Tests\Fixtures\FakeOperator;

/**
 * @method static \App\Contracts\Operator driver(?string $driver = null) Get a driver instance
 * @method static \App\Contracts\Operator sendNormal(string $chunkId, array<string,string> $messages) Send a batch of normal SMS messages.
 * @method static \App\Contracts\Operator sendExpress(string $chunkId, array<string,string> $messages) Send a batch of express SMS messages.
 */
final class Operator extends Facade
{
    /**
     * Fakes operator calls for testing purposes.
     */
    public static function fake(?string $operator = null): FakeOperator
    {
        $operatorManager = self::getFacadeRoot();

        $operator ??= $operatorManager->getDefaultDriver();

        $fakeOperator = self::$app->make(FakeOperator::class);

        $operatorManager->extend($operator, fn () => $fakeOperator);

        return $fakeOperator;
    }

    /**
     * {@inheritdoc}
     */
    #[Override]
    protected static function getFacadeAccessor()
    {
        return OperatorManager::class;
    }
}
