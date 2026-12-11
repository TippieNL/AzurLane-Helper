<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;

/**
 * CORS for browser-based clients. Native clients (the Android app, Claude's
 * MCP connector, curl) do not need CORS; by default no origin is allowed.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    private const ALLOWED_METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    private const ALLOWED_HEADERS = 'Authorization, X-API-Key, Content-Type, Accept, X-Request-Id';
    private const EXPOSED_HEADERS = 'X-Request-Id, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining, Content-Disposition';

    /** @var array<int, string> */
    private array $allowedOrigins;

    public function __construct(Config $config)
    {
        $this->allowedOrigins = array_values(array_map(
            static fn ($origin): string => rtrim((string) $origin, '/'),
            (array) $config->get('security.cors_allowed_origins', [])
        ));
    }

    public function process(Request $request, callable $next): Response
    {
        $origin = $request->header('origin');
        $allowOrigin = $this->resolveAllowedOrigin($origin);

        if ($request->method() === 'OPTIONS') {
            $response = Response::empty(204)->withHeader('Allow', self::ALLOWED_METHODS);
            if ($allowOrigin !== null && $request->header('access-control-request-method') !== null) {
                $response = $this->decorate($response, $allowOrigin)
                    ->withHeader('Access-Control-Allow-Methods', self::ALLOWED_METHODS)
                    ->withHeader('Access-Control-Allow-Headers', self::ALLOWED_HEADERS)
                    ->withHeader('Access-Control-Max-Age', '600');
            }
            return $response;
        }

        $response = $next($request);
        return $allowOrigin === null ? $response : $this->decorate($response, $allowOrigin);
    }

    private function resolveAllowedOrigin(?string $origin): ?string
    {
        if ($origin === null || $origin === '' || $this->allowedOrigins === []) {
            return null;
        }
        if (in_array('*', $this->allowedOrigins, true)) {
            return '*';
        }
        return in_array(rtrim($origin, '/'), $this->allowedOrigins, true) ? $origin : null;
    }

    private function decorate(Response $response, string $allowOrigin): Response
    {
        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $allowOrigin)
            ->withHeader('Access-Control-Expose-Headers', self::EXPOSED_HEADERS);
        return $allowOrigin === '*' ? $response : $response->withHeader('Vary', 'Origin');
    }
}
