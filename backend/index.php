<?php

declare(strict_types=1);

/**
 * Azur Lane Companion API — front controller.
 *
 * Every API request is rewritten to this file by .htaccess. When mod_rewrite is
 * unavailable the API still works through /index.php/api/... or ?route=/api/...
 */

// Checked before any other file is loaded: on PHP 7 the rest of the code
// would not even parse, and the client would get an empty HTTP 500.
if (PHP_VERSION_ID < 80000) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => [
            'code' => 'php_version_unsupported',
            'message' => 'The backend needs PHP 8.0 or newer; this server runs PHP ' . PHP_VERSION . '.',
        ],
    ]);
    exit;
}

define('APP_ROOT', __DIR__);

require APP_ROOT . '/core/Autoloader.php';

\App\Core\Autoloader::register(APP_ROOT);

(new \App\Core\App(APP_ROOT))->run();
