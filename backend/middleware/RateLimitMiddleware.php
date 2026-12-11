<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\RateLimitRepository;
use Throwable;

/**
 * Per-client-IP request limit (fixed one-minute window).
 * Fails open when the database is down so /api/health can still report it.
 */
final class RateLimitMiddleware implements MiddlewareInterface
{
    private RateLimitRepository $limits;
    private Logger $logger;
    private bool $enabled;
    private int $perMinute;

    public function __construct(RateLimitRepository $limits, Config $config, Logger $logger)
    {
        $this->limits = $limits;
        $this->logger = $logger;
        $this->enabled = (bool) $config->get('security.rate_limit.enabled', true);
        $this->perMinute = max(1, (int) $config->get('security.rate_limit.requests_per_minute', 240));
    }

    public function process(Request $request, callable $next): Response
    {
        if (!$this->enabled || $request->method() === 'OPTIONS') {
            return $next($request);
        }

        $ip = (string) $request->attribute('client_ip', '0.0.0.0');
        try {
            $hits = $this->limits->hit('ip:' . $ip, 60);
        } catch (Throwable $e) {
            $this->logger->warning('Rate limiter unavailable; request allowed', ['exception' => $e]);
            return $next($request);
        }

        if ($hits > $this->perMinute) {
            $retryAfter = 60 - (time() % 60);
            throw new HttpException(429, 'rate_limited', 'Too many requests. Try again later.', [
                'limit_per_minute' => $this->perMinute,
                'retry_after_seconds' => $retryAfter,
            ], [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $this->perMinute,
                'X-RateLimit-Remaining' => '0',
            ]);
        }

        return $next($request)
            ->withHeader('X-RateLimit-Limit', (string) $this->perMinute)
            ->withHeader('X-RateLimit-Remaining', (string) max(0, $this->perMinute - $hits));
    }
}
