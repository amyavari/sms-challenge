<?php

declare(strict_types=1);

namespace App\Enums;

enum LedgerType: string
{
    case Charge = 'charge';
    case Deduction = 'deduction';
    case Refund = 'refund';
}
