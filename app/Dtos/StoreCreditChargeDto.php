<?php

declare(strict_types=1);

namespace App\Dtos;

use App\Contracts\Dto;

final readonly class StoreCreditChargeDto implements Dto
{
    public function __construct(
        public int $amount,
    ) {}
}
