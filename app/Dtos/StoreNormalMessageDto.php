<?php

declare(strict_types=1);

namespace App\Dtos;

use App\Contracts\Dto;

final readonly class StoreNormalMessageDto implements Dto
{
    /**
     * @param  array<string>  $recipients
     */
    public function __construct(
        public string $message,
        public array $recipients,
        public string $reference,
    ) {}
}
