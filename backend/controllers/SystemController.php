<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Services\SystemService;
use App\Services\TokenService;

final class SystemController extends BaseController
{
    private SystemService $system;
    private TokenService $tokens;
    private Config $config;

    public function __construct(SystemService $system, TokenService $tokens, Config $config)
    {
        $this->system = $system;
        $this->tokens = $tokens;
        $this->config = $config;
    }

    /**
     * GET /api/system/info — diagnostics (admin).
     *
     * The "request" block shows how this request was seen, to verify a
     * tunnel/reverse proxy: behind a correctly configured HTTPS tunnel,
     * proxied and secure are true and client_ip is your real address.
     */
    public function info(Request $request): Response
    {
        $trusted = array_map('strval', (array) $this->config->get('security.trusted_proxies', []));
        $info = $this->system->info();
        $info['request'] = [
            'client_ip' => $request->clientIp($trusted),
            'remote_addr' => (string) $request->server('REMOTE_ADDR', ''),
            'proxied' => $request->isProxied($trusted),
            'secure' => $request->isSecure($trusted),
        ];
        return Response::success($info);
    }

    /**
     * GET /api/system/tokens
     */
    public function tokens(Request $request): Response
    {
        return Response::success($this->tokens->list());
    }

    /**
     * POST /api/system/tokens {"name": "...", "scope": "read|write|admin", "expires_at": null}
     * The plain token is returned exactly once.
     */
    public function createToken(Request $request): Response
    {
        $issued = $this->tokens->issue($this->jsonObject($request));
        return Response::success([
            'token' => $issued['token'],
            'record' => $issued['record']->toArray(),
            'warning' => 'Store this token now: it cannot be shown again.',
        ], [], 201);
    }

    /**
     * DELETE /api/system/tokens/{id} — revokes a token.
     */
    public function revokeToken(Request $request): Response
    {
        return Response::success($this->tokens->revoke($this->id($request))->toArray());
    }
}
