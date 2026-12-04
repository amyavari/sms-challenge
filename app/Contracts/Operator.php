<?php

declare(strict_types=1);

namespace App\Contracts;

interface Operator
{
    /**
     * Send a batch of normal SMS messages.
     *
     * @param  array<string, string>  $messages
     */
    public function sendNormal(string $chunkId, array $messages): self;

    /**
     * Send a batch of express SMS messages.
     *
     * @param  array<string, string>  $messages
     */
    public function sendExpress(string $chunkId, array $messages): self;

    /**
     * Whether the last send was successful.
     */
    public function successful(): bool;

    /**
     * Error message for the last failed send.
     */
    public function error(): ?string;

    /**
     * Error code for the last failed send.
     */
    public function errorCode(): ?string;

    /**
     * Provider reference for the last successful send.
     */
    public function reference(): ?string;
}
