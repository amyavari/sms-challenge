<?php

declare(strict_types=1);

return [
    // PostgreSQL allows 65,535 bind parameters per statement. With 7 columns
    // per message, 200 rows per insert is a safe and fast default.
    'insert_chunk_size' => env('MESSAGES_INSERT_CHUNK_SIZE', 200),

    'max_recipients' => env('MESSAGES_MAX_RECIPIENTS', 1_000),

    'max_text_length' => env('MESSAGES_MAX_TEXT_LENGTH', 70),

    'max_batch_size' => env('MESSAGES_MAX_BATCH_SIZE', 100),

    'report_delay_seconds' => env('MESSAGES_REPORT_DELAY_SECONDS', 30),

    'express_batch_size' => env('MESSAGES_EXPRESS_BATCH_SIZE', 20),

    // Express messages older than this are not claimed by the express jobs
    'express_lookback_seconds' => env('MESSAGES_EXPRESS_LOOKBACK_SECONDS', 3_600),

    // Seconds
    'express_give_up_after' => env('MESSAGES_EXPRESS_GIVE_UP_AFTER', 120),

    // Seconds
    'express_unique_for' => env('MESSAGES_EXPRESS_UNIQUE_FOR', 30),

    // Sweeper: recover messages left in `processing` by a dead worker
    'sweeper_stale_after_seconds' => env('MESSAGES_SWEEPER_STALE_AFTER_SECONDS', 300),

    'sweeper_lookback_seconds' => env('MESSAGES_SWEEPER_LOOKBACK_SECONDS', 7_200),

    'sweeper_scan_limit' => env('MESSAGES_SWEEPER_SCAN_LIMIT', 100),

    // Express chunks this close to expiry are refunded instead of requeued,
    // so a near-expiry message cannot expire a whole chunk in the send job
    'sweeper_express_expiry_margin_seconds' => env('MESSAGES_SWEEPER_EXPRESS_EXPIRY_MARGIN_SECONDS', 30),
];
