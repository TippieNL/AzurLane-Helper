<?php

declare(strict_types=1);

/**
 * Azur Lane Companion API — front controller.
 *
 * Every API request is rewritten to this file by .htaccess. When mod_rewrite is
 * unavailable the API still works through /index.php/api/... or ?route=/api/...
 */

define('APP_ROOT', __DIR__);

require APP_ROOT . '/core/Autoloader.php';

\App\Core\Autoloader::register(APP_ROOT);

(new \App\Core\App(APP_ROOT))->run();
