<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Response;
use Throwable;

/**
 * Turns exceptions thrown further down the stack into JSON error responses,
 * so outer middleware (CORS) can still decorate error responses.
 */
final class ErrorBoundaryMiddleware implements MiddlewareInterface
{
    private ErrorHandler $handler;

    public function __construct(ErrorHandler $handler)
    {
        $this->handler = $handler;
    }

    public function process(Request $request, callable $next): Response
    {
        try {
            return $next($request);
        } catch (Throwable $e) {
            return $this->handler->render($e);
        }
    }
}
