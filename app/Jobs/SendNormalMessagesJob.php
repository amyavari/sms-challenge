<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendNormalMessagesJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $batchId,
    ) {}

    public function handle(): void
    {
        // Sending the first chunk is implemented in the next TDD step.
    }
}
