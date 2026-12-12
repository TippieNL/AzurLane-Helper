<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Optionally rejects plain-HTTP requests. Requests from exempt addresses
 * (by default the phone itself: 127.0.0.1 / ::1) may still use HTTP so the
 * Android app can talk to http://localhost. Traffic arriving through a
 * trusted tunnel is judged by its X-Forwarded-Proto header and real client IP.
 */
final class HttpsMiddleware implements MiddlewareInterface
{
    private bool $required;
    /** @var array<int, string> */
    private array $exemptIps;
    /** @var array<int, string> */
    private array $trustedProxies;

    public function __construct(Config $config)
    {
        $this->required = (bool) $config->get('security.require_https', false);
        $this->exemptIps = array_map('strval', (array) $config->get('security.https_exempt_ips', []));
        $this->trustedProxies = array_map('strval', (array) $config->get('security.trusted_proxies', []));
    }

    public function process(Request $request, callable $next): Response
    {
        if (!$this->required || $request->isSecure($this->trustedProxies)) {
            return $next($request);
        }

        $clientIp = (string) $request->attribute('client_ip', '');
        if (!$request->isProxied($this->trustedProxies) && in_array($clientIp, $this->exemptIps, true)) {
            return $next($request);
        }

        throw new HttpException(403, 'https_required', 'HTTPS is required for this API.');
    }
}
