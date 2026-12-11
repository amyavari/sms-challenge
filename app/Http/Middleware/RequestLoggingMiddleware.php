<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Logging\AppLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequestLoggingMiddleware
{
    public function __construct(
        private AppLogger $logger,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        Context::forget('user_id');
        Context::add('request_id', (string) Str::uuid());

        $this->logger->start();

        $response = $next($request);

        $this->logRequest($request, $response);

        return $response;
    }

    private function logRequest(Request $request, Response $response): void
    {
        $context = [
            'method' => $request->method(),
            'route' => $request->route()?->getName() ?? $request->path(),
            'status' => $response->getStatusCode(),
            'user_id' => Context::get('user_id'),
        ];

        $this->isSlowRequest()
                    ? $this->logger->warning('http.request', $context)
                    : $this->logger->info('http.request', $context);
    }

    private function isSlowRequest(): bool
    {
        return $this->logger->elapsedMs() >= config()->integer('logging.observability.slow_request_ms');
    }
}
