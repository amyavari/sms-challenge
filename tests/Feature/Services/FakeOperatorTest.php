<?php

declare(strict_types=1);

use App\Facades\Operator;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use Tests\Fixtures\FakeOperator;

it('returns a fake driver for the default operator', function (): void {
    Config::set('operators.default', 'default-operator');

    Operator::fake();

    expect(Operator::driver('default-operator'))
        ->toBeInstanceOf(FakeOperator::class);
});

it('returns a fake driver for a named operator', function (): void {
    Operator::fake('test-operator');

    expect(Operator::driver('test-operator'))
        ->toBeInstanceOf(FakeOperator::class);
});

it('reports success when configured to succeed', function (): void {
    $fake = Operator::fake();

    // Generates a random reference.
    $fake->asSuccessful();

    expect(Operator::driver())
        ->successful()->toBeTrue()
        ->error()->toBeNull()
        ->errorCode()->toBeNull()
        ->reference()->toBeString()->toHaveLength(6);

    // Uses the given reference.
    $fake->asSuccessful(reference: '12345');

    expect(Operator::driver())
        ->successful()->toBeTrue()
        ->reference()->toBe('12345');
});

it('reports failure when configured to fail', function (): void {
    $fake = Operator::fake();

    // Uses the default error code and message.
    $fake->asFailed();

    expect(Operator::driver())
        ->successful()->toBeFalse()
        ->error()->toBe('Failed.')
        ->errorCode()->toBe('400')
        ->reference()->toBeNull();

    // Uses the given error code and message.
    $fake->asFailed(errorCode: '12', errorMessage: 'Custom Error code');

    expect(Operator::driver())
        ->successful()->toBeFalse()
        ->error()->toBe('Custom Error code')
        ->errorCode()->toBe('12')
        ->reference()->toBeNull();
});

it('reports success when not configured', function (): void {
    $fake = Operator::fake();

    expect(Operator::driver())
        ->successful()->toBeTrue();
});

it('sleeps for the configured latency when sending a normal message', function (): void {
    $fake = Operator::fake();
    $fake->latency(ms: 200);

    Operator::driver()->sendNormal('chunk-1', ['0912' => 'message']);

    Sleep::assertSlept(
        fn (CarbonInterval $duration): bool => $duration->milliseconds === 200,
        times: 1
    );
});

it('sleeps for the configured latency when sending an express message', function (): void {
    $fake = Operator::fake();
    $fake->latency(ms: 200);

    Operator::driver()->sendExpress('chunk-1', ['0912' => 'otp']);

    Sleep::assertSlept(
        fn (CarbonInterval $duration): bool => $duration->milliseconds === 200,
        times: 1
    );
});

it('throws a connection exception when configured to throw on a normal message', function (): void {
    $fake = Operator::fake();
    $fake->throw();

    expect(fn () => Operator::driver()->sendNormal('chunk-1', ['0912' => 'message']))
        ->toThrow(ConnectionException::class);
});

it('throws a connection exception when configured to throw on an express message', function (): void {
    $fake = Operator::fake();
    $fake->throw();

    expect(fn () => Operator::driver()->sendExpress('chunk-1', ['0912' => 'otp']))
        ->toThrow(ConnectionException::class);
});
