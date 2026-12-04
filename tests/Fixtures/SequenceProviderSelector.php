<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Contracts\ProviderSelector;

final class SequenceProviderSelector implements ProviderSelector
{
    /**
     * @var list<string>
     */
    private array $providers;

    /**
     * @var list<array<string>>
     */
    private array $exclusions = [];

    public function __construct(string ...$providers)
    {
        $this->providers = array_values($providers);
    }

    /**
     * {@inheritdoc}
     */
    public function select(array $excluded = []): ?string
    {
        $this->exclusions[] = $excluded;

        while ($this->providers !== []) {
            $provider = array_shift($this->providers);

            if (! in_array($provider, $excluded, true)) {
                return $provider;
            }
        }

        return null;
    }

    public function calls(): int
    {
        return count($this->exclusions);
    }

    /**
     * @return list<array<string>>
     */
    public function exclusions(): array
    {
        return $this->exclusions;
    }
}
