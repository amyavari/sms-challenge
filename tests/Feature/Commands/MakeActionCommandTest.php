<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

function cleanUp(): void
{
    $actionPath = app_path('Actions/TestAction.php');

    if (File::exists($actionPath)) {
        File::delete($actionPath);
    }
}

beforeEach(fn () => cleanUp());
afterEach(fn () => cleanUp());

it('creates a new action file', function (string $actionName): void {
    $exitCode = Artisan::call('make:action', ['name' => $actionName]);

    expect($exitCode)->toBe(0);

    $expectedFilePath = app_path('Actions/TestAction.php');

    expect(File::exists($expectedFilePath))->toBeTrue();

    expect(File::get($expectedFilePath))
        ->toContain('declare(strict_types=1);')
        ->toContain('namespace App\Actions;')
        ->toContain('final readonly class TestAction')
        ->toContain('public function handle()');
})->with([
    'TestAction',
    'TestAction.php',
]);

it('fials when the action already exists', function (): void {
    $actionName = 'TestAction';

    Artisan::call('make:action', ['name' => $actionName]);

    $exitCode = Artisan::call('make:action', ['name' => $actionName]);

    expect($exitCode)->toBe(1);
});

it('appends the "Action" suffix when the name has none', function (string $actionName): void {
    $exitCode = Artisan::call('make:action', ['name' => $actionName]);

    expect($exitCode)->toBe(0);

    $expectedFilePath = app_path('Actions/TestAction.php');

    expect(File::exists($expectedFilePath))->toBeTrue();

    expect(File::get($expectedFilePath))
        ->toContain('final readonly class TestAction');
})->with([
    'Test',
    'Test.php',
]);
