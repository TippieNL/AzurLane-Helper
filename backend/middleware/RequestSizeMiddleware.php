<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Str;
use App\Core\Response;

/**
 * Rejects oversized requests based on Content-Length before the body is read,
 * and caps how much of a chunked body Request::body() will read.
 */
final class RequestSizeMiddleware implements MiddlewareInterface
{
    private int $limit;

    public function __construct(Config $config, ?int $routeLimit = null)
    {
        $this->limit = $routeLimit ?? (int) $config->get('security.max_body_bytes', 1048576);
    }

    public function process(Request $request, callable $next): Response
    {
        $request->setBodyLimit($this->limit);

        $length = $request->contentLength();
        if ($length !== null && $length > $this->limit) {
            throw new HttpException(413, 'payload_too_large', 'Request body is too large.', [
                'max_bytes' => $this->limit,
                'received_bytes' => $length,
            ]);
        }

        // PHP silently drops multipart bodies larger than post_max_size.
        $postMax = Str::iniBytes((string) ini_get('post_max_size'));
        if ($length !== null && $postMax > 0 && $length > $postMax && $request->contentType() === 'multipart/form-data') {
            throw new HttpException(413, 'payload_too_large', 'Upload exceeds the PHP post_max_size setting.', [
                'post_max_size' => (string) ini_get('post_max_size'),
            ]);
        }

        return $next($request);
    }
}
