<?php

declare(strict_types=1);

use App\Http\Controllers\v1\BatchMessageReportController;
use App\Http\Controllers\v1\BatchReportController;
use App\Http\Controllers\v1\CreditChargeController;
use App\Http\Controllers\v1\CreditController;
use App\Http\Controllers\v1\ExpressMessageController;
use App\Http\Controllers\v1\NormalMessageController;
use App\Http\Controllers\v1\UserController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('/v1')->name('api.v1.')->group(function (): void {
    Route::get('/ping', fn (): JsonResponse => response()->json(['message' => 'pong']))
        ->middleware('throttle:ping')
        ->name('ping');

    Route::post('/users', [UserController::class, 'store'])
        ->name('users.store');

    Route::post('/credit/charges', [CreditChargeController::class, 'store'])
        ->name('credit.charges.store');

    Route::get('/credit', [CreditController::class, 'show'])
        ->middleware('throttle:credit')
        ->name('credit.show');

    Route::post('/normal', [NormalMessageController::class, 'store'])
        ->middleware('throttle:normal')
        ->name('normal.store');

    Route::post('/express', [ExpressMessageController::class, 'store'])
        ->middleware('throttle:express')
        ->name('express.store');

    Route::get('/batches', [BatchReportController::class, 'index'])
        ->middleware('throttle:reports')
        ->name('batches.index');

    Route::get('/batches/{batch}', [BatchReportController::class, 'show'])
        ->whereUuid('batch')
        ->middleware('throttle:reports')
        ->name('batches.show');

    Route::get('/batches/{batch}/messages', [BatchMessageReportController::class, 'index'])
        ->whereUuid('batch')
        ->middleware('throttle:reports')
        ->name('batches.messages.index');
});
