<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureUsingTestDatabase();
        $this->preventRealHttpRequest();
        $this->fakeSleep();
    }

    // ---------------
    // Helper methods
    // ---------------

    private function ensureUsingTestDatabase(): void
    {
        $connection = config()->string('database.default');
        $database = config()->string("database.connections.{$connection}.database");

        if ($connection !== 'pgsql' || ! Str::contains($database, '_test')) {
            throw new RuntimeException(
                sprintf('Refusing to run tests against non-test database [%s] using [%s] connection.', $database, $connection)
            );
        }
    }

    private function preventRealHttpRequest(): void
    {
        Http::preventStrayRequests();
    }

    private function fakeSleep(): void
    {
        Sleep::fake(syncWithCarbon: true);
    }
}
