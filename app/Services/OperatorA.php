<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Operator;

final class OperatorA implements Operator
{
    /**
     * {@inheritdoc}
     */
    public function sendNormal(string $chunkId, array $messages): self
    {
        //
        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param  array<string, string>  $messages
     */
    public function sendExpress(string $chunkId, array $messages): self
    {
        //
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function successful(): bool
    {
        //
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function error(): ?string
    {
        //
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode(): ?string
    {
        //
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function reference(): ?string
    {
        //
        return null;
    }
}
