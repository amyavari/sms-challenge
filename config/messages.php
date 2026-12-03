<?php

declare(strict_types=1);

return [
    // PostgreSQL allows 65,535 bind parameters per statement. With 7 columns
    // per message, 200 rows per insert is a safe and fast default.
    'insert_chunk_size' => env('MESSAGES_INSERT_CHUNK_SIZE', 200),
];
