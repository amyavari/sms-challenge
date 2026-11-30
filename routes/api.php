<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::get('/v1/ping', fn (): JsonResponse => response()->json(['message' => 'pong']))
    ->name('api.v1.ping');
