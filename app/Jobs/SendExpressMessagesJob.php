<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendExpressMessagesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string>  $skippedProviders
     */
    public function __construct(
        public readonly ?string $chunkId = null,
        public readonly array $skippedProviders = [],
    ) {}

    public function uniqueId(): string
    {
        return $this->chunkId === null
            ? 'send-express-messages'
            : 'send-express-chunk:'.$this->chunkId;
    }

    public function uniqueFor(): int
    {
        return config()->integer('messages.express_unique_for');
    }

    public function handle(): void
    {
        // The drainer and retry modes are implemented in the next commit.
    }
}
