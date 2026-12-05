<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\Operator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

final class FakeOperator implements Operator
{
    private bool $successful = true;

    private int $latency = 0;

    private bool $throw = false;

    private ?string $errorMessage = null;

    private ?string $errorCode = null;

    private ?string $reference = null;

    private string $calledMethod = '';

    private int $calls = 0;

    /**
     * @var array<string,mixed>
     */
    private array $receivedParameters = [];

    /**
     * Configure the fake to report a successful API call.
     * A random reference is generated when not specified.
     */
    public function asSuccessful(?string $reference = null): self
    {
        $this->successful = true;

        $this->reference = $reference;

        return $this;
    }

    /**
     * Configure the fake to report a failed API call.
     */
    public function asFailed(string $errorCode = '400', string $errorMessage = 'Failed.'): self
    {
        $this->successful = false;

        $this->errorCode = $errorCode;
        $this->errorMessage = $errorMessage;

        return $this;
    }

    /**
     * Set the latency in milliseconds applied to each API call.
     */
    public function latency(int $ms): self
    {
        $this->latency = $ms;

        return $this;
    }

    /**
     * Configure the fake to throw a connection exception.
     */
    public function throw(): self
    {
        $this->throw = true;

        return $this;
    }

    public function receivedParameter(string $parameter): mixed
    {
        return Arr::get($this->receivedParameters, $parameter);
    }

    /**
     * @param  string  $method  'normal','express'
     */
    public function methodIsCalled(string $method): bool
    {
        return $this->calledMethod === $method;
    }

    /**
     * Number of send calls made to this fake.
     */
    public function calls(): int
    {
        return $this->calls;
    }

    /**
     * {@inheritdoc}
     */
    public function sendNormal(string $chunkId, array $messages): self
    {
        $this->calledMethod = 'normal';
        $this->calls++;
        $this->receivedParameters = ['chunkId' => $chunkId, 'messages' => $messages];

        $this->sleepIfConfigured();

        $this->throwIfConfigured();

        return $this;
    }

    /**
     * {@inheritdoc}
     *
     * @param  array<string, string>  $messages
     */
    public function sendExpress(string $chunkId, array $messages): self
    {
        $this->calledMethod = 'express';
        $this->calls++;
        $this->receivedParameters = ['chunkId' => $chunkId, 'messages' => $messages];

        $this->sleepIfConfigured();

        $this->throwIfConfigured();

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function successful(): bool
    {
        return $this->successful;
    }

    /**
     * {@inheritdoc}
     */
    public function error(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * {@inheritdoc}
     */
    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /**
     * {@inheritdoc}
     */
    public function reference(): ?string
    {
        if (! $this->successful) {
            return null;
        }

        return $this->reference ?? Str::random(6);
    }

    private function sleepIfConfigured(): void
    {
        if ($this->latency > 0) {
            Sleep::for($this->latency)->milliseconds();
        }
    }

    private function throwIfConfigured(): void
    {
        throw_if($this->throw, ConnectionException::class, 'Fake driver time out.');
    }
}
