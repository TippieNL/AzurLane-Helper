<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\MiddlewareInterface;

/**
 * Runs a request through a middleware stack (first item = outermost layer).
 */
final class Pipeline
{
    /**
     * @param array<int, MiddlewareInterface> $middleware
     * @param callable(Request): Response $core
     */
    public static function run(array $middleware, Request $request, callable $core): Response
    {
        $next = $core;
        foreach (array_reverse($middleware) as $layer) {
            $next = static fn (Request $r): Response => $layer->process($r, $next);
        }
        return $next($request);
    }
}
