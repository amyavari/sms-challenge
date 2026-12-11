<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Logging\AppLogger;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

abstract class Controller
{
    public function __construct(
        protected readonly AppLogger $logger,
    ) {}

    protected function resolveUser(Request $request): User
    {
        $user = User::query()->find($request->header('X-User-Id'));

        if (! $user) {
            $this->logger->warning('security.unauthenticated', [
                'method' => $request->method(),
                'route' => $request->route()?->getName(),
                'path' => $request->path(),
            ]);

            abort(Response::HTTP_UNAUTHORIZED);
        }

        Context::add('user_id', $user->getKey());

        return $user;
    }

    protected function perPage(Request $request): int
    {
        $default = config()->integer('reports.default_per_page');
        $max = config()->integer('reports.max_per_page');

        $requested = $request->input('per_page');

        if (! is_numeric($requested)) {
            return $default;
        }

        $requested = (int) $requested;

        return $requested > 0 ? min($requested, $max) : $default;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function withConfiguredCurrency(array $data): array
    {
        return array_merge($data, [
            'currency' => config()->string('billing.currency'),
        ]);
    }
}
