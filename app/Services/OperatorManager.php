<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Manager;

final class OperatorManager extends Manager
{
    /**
     * Get the default driver name.
     */
    public function getDefaultDriver(): ?string
    {
        return $this->config->get('operators.default');
    }
}
