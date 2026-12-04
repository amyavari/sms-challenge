<?php

declare(strict_types=1);

namespace App\Enums;

enum SmsType: string
{
    case Normal = 'normal';
    case Express = 'express';
}
