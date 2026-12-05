<?php

declare(strict_types=1);

return [
    'default' => env('OPERATOR_DEFAULT', ''),

    'ewma_alpha' => env('OPERATOR_EWMA_ALPHA', 0.2),

    'latency_floor_ms' => env('OPERATOR_LATENCY_FLOOR_MS', 10),

    'cold_start_latency_ms' => env('OPERATOR_COLD_START_LATENCY_MS', 1000),

    // Timed-out calls are recorded as having this latency in the EWMA
    'call_timeout_ms' => env('OPERATOR_CALL_TIMEOUT_MS', 5000),
];
