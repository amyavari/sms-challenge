<?php

declare(strict_types=1);

namespace App\Enums;

enum SentStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Successful = 'successful';
    case Failed = 'failed';
    case Unknown = 'unknown';
}
