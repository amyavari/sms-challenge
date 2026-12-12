<?php

declare(strict_types=1);

return [
    'ping' => [
        'ip' => env('RATE_LIMIT_PING_IP', 120),
    ],

    'normal' => [
        'user' => env('RATE_LIMIT_NORMAL_USER', 60),
        'ip' => env('RATE_LIMIT_NORMAL_IP', 300),
    ],

    'express' => [
        'user' => env('RATE_LIMIT_EXPRESS_USER', 3_000),
        'ip' => env('RATE_LIMIT_EXPRESS_IP', 6_000),
    ],

    'credit' => [
        'user' => env('RATE_LIMIT_CREDIT_USER', 120),
        'ip' => env('RATE_LIMIT_CREDIT_IP', 600),
    ],

    'reports' => [
        'user' => env('RATE_LIMIT_REPORTS_USER', 120),
        'ip' => env('RATE_LIMIT_REPORTS_IP', 600),
    ],
];
