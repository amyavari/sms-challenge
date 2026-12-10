<?php

declare(strict_types=1);

namespace App\Dtos;

use App\Contracts\Dto;
use Carbon\CarbonInterface;

final readonly class StoreExpressMessageDto implements Dto
{
    public function __construct(
        public string $message,
        public string $recipient,
        public string $reference,
        public ?CarbonInterface $expiresAt,
    ) {}
}
