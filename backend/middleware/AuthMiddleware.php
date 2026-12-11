<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\RateLimitRepository;
use App\Services\TokenService;

/**
 * API-key authentication.
 *
 * Accepts "Authorization: Bearer <token>" or "X-API-Key: <token>" and checks
 * the token's scope against the route's requirement (read < write < admin).
 * Repeated failures from one client IP are throttled.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    private TokenService $tokens;
    private RateLimitRepository $limits;
    private Logger $logger;
    private bool $throttle;
    private int $maxFailures;
    private int $failureWindow;
    private string $scope = 'read';

    public function __construct(TokenService $tokens, RateLimitRepository $limits, Config $config, Logger $logger)
    {
        $this->tokens = $tokens;
        $this->limits = $limits;
        $this->logger = $logger;
        $this->throttle = (bool) $config->get('security.rate_limit.enabled', true);
        $this->maxFailures = max(1, (int) $config->get('security.rate_limit.auth_failures_per_window', 20));
        $this->failureWindow = max(60, (int) $config->get('security.rate_limit.auth_failure_window_seconds', 900));
    }

    public function requiring(string $scope): self
    {
        $clone = clone $this;
        $clone->scope = $scope;
        return $clone;
    }

    public function process(Request $request, callable $next): Response
    {
        $ip = (string) $request->attribute('client_ip', '0.0.0.0');
        $failBucket = 'authfail:' . $ip;

        if ($this->throttle && $this->limits->current($failBucket, $this->failureWindow) >= $this->maxFailures) {
            throw new HttpException(429, 'too_many_auth_failures', 'Too many failed authentication attempts. Try again later.', null, [
                'Retry-After' => (string) $this->failureWindow,
            ]);
        }

        $plain = self::extractToken($request);
        if ($plain === null) {
            throw new HttpException(
                401,
                'unauthorized',
                'Missing API key. Send "Authorization: Bearer <token>" or "X-API-Key: <token>".',
                null,
                ['WWW-Authenticate' => 'Bearer realm="azurlane-companion"']
            );
        }

        $token = $this->tokens->authenticate($plain);
        if ($token === null) {
            if ($this->throttle) {
                $this->limits->hit($failBucket, $this->failureWindow);
            }
            $this->logger->warning('Rejected API key', ['ip' => $ip, 'prefix' => substr($plain, 0, 8)]);
            throw new HttpException(
                401,
                'invalid_token',
                'API key is invalid, expired or revoked.',
                null,
                ['WWW-Authenticate' => 'Bearer realm="azurlane-companion", error="invalid_token"']
            );
        }

        if (!$token->allows($this->scope)) {
            throw new HttpException(403, 'insufficient_scope', sprintf('This endpoint requires a token with "%s" scope.', $this->scope), [
                'required_scope' => $this->scope,
                'token_scope' => $token->scope,
            ]);
        }

        $this->tokens->recordUse($token, $ip);
        $request->setAttribute('token', $token);
        return $next($request);
    }

    public static function extractToken(Request $request): ?string
    {
        $authorization = trim((string) $request->header('authorization', ''));
        if ($authorization !== '' && preg_match('/^Bearer\s+(\S+)$/i', $authorization, $m)) {
            return $m[1];
        }
        $apiKey = trim((string) $request->header('x-api-key', ''));
        return $apiKey !== '' ? $apiKey : null;
    }
}
