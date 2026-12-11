<?php

/**
 * Azur Lane Companion API — configuration template.
 *
 * 1. Copy this file to config/config.php
 * 2. Fill in the database credentials and a random install_key.
 * 3. Never commit or share config/config.php.
 *
 * Every key is optional: omitted keys fall back to the defaults in
 * core/Config.php. Paths are relative to the backend directory.
 */

return [
    'app' => [
        'env' => 'production',
        // Never enable debug on an Internet-reachable installation: it adds
        // exception details to error responses.
        'debug' => false,
        // null = detect the sub-directory automatically (recommended).
        // Set e.g. '/azurlane' only if a reverse proxy rewrites the path.
        'base_path' => null,
    ],

    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        // Unix socket instead of TCP (leave null on KSWEB unless TCP fails).
        'socket' => null,
        'name' => 'azurlane_companion',
        'user' => 'alc_user',
        'password' => 'change-me',
    ],

    'security' => [
        // Required once by install.php. Use 16+ random characters, e.g. from
        // a password manager. It is only checked while installing.
        'install_key' => '',

        // Reject plain HTTP except from the addresses below. Turn this on
        // once the API is exposed through an HTTPS tunnel.
        'require_https' => false,
        'https_exempt_ips' => ['127.0.0.1', '::1'],

        // Peers allowed to set X-Forwarded-For / X-Forwarded-Proto. A tunnel
        // client (cloudflared, ngrok) running on the phone connects from
        // 127.0.0.1, so keep localhost here when using one.
        'trusted_proxies' => ['127.0.0.1', '::1'],

        // Browser origins allowed to call the API (CORS). Native apps and
        // Claude's MCP connector do not need CORS. Example: ['https://example.com']
        'cors_allowed_origins' => [],

        // Request body limits in bytes. PHP's post_max_size/upload_max_filesize
        // must be at least max_import_bytes for large imports.
        'max_body_bytes' => 1048576,      // 1 MiB
        'max_import_bytes' => 10485760,   // 10 MiB

        'rate_limit' => [
            'enabled' => true,
            'requests_per_minute' => 240,
            'auth_failures_per_window' => 20,
            'auth_failure_window_seconds' => 900,
        ],
    ],

    'reference' => [
        // Lycoris-AzurAPI ship dataset (unofficial, community maintained).
        'ships_url' => 'https://raw.githubusercontent.com/iujab/Lycoris-AzurAPI/main/data/ships.json',
        'version_url' => 'https://raw.githubusercontent.com/iujab/Lycoris-AzurAPI/main/data/version.json',
        'http_timeout' => 90,
        // Path to a CA certificate bundle (cacert.pem) if PHP's cURL cannot
        // verify HTTPS certificates on the phone. TLS verification is never
        // disabled; alternatively upload ships.json to /api/reference/sync.
        'ca_bundle' => null,
        // Parsing the ~5 MB dataset needs more memory than PHP's default.
        'memory_limit' => '512M',
    ],

    'logging' => [
        // debug | info | warning | error
        'level' => 'info',
    ],
];
