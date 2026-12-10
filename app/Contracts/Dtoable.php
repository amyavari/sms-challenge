<?php

declare(strict_types=1);

namespace App\Contracts;

interface Dtoable
{
    public function toDto(): Dto;
}
