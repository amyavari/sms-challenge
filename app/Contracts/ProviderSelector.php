<?php

declare(strict_types=1);

namespace App\Contracts;

interface ProviderSelector
{
    /**
     * Select a provider while skipping the providers already tried.
     *
     * @param  array<string>  $excluded
     */
    public function select(array $excluded = []): ?string;
}
