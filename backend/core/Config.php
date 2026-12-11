<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\ConfigException;

/**
 * Read-only configuration loaded from config/config.php and merged over defaults.
 */
final class Config
{
    /** @var array<string, mixed> */
    private array $items;

    /**
     * @param array<string, mixed> $items
     */
    public function __construct(array $items)
    {
        $this->items = $items;
    }

    public static function load(string $root): self
    {
        $file = $root . '/config/config.php';
        if (!is_file($file)) {
            throw new ConfigException(
                'Backend is not configured: copy config.example.php to config/config.php and edit it.'
            );
        }

        try {
            $user = require $file;
        } catch (\ParseError $e) {
            // Logged in full for the server owner; the client only gets the line
            // number, because PHP's parse message can quote values (passwords).
            error_log('[azurlane-companion] config/config.php: ' . $e->getMessage() . ' on line ' . $e->getLine());
            throw new ConfigException(sprintf(
                'config/config.php has a PHP syntax error on line %d. Check the commas, quotes and semicolons around that line (the PHP error log has the details).',
                $e->getLine()
            ));
        } catch (\Throwable $e) {
            error_log('[azurlane-companion] config/config.php: ' . $e->getMessage() . ' on line ' . $e->getLine());
            throw new ConfigException(sprintf('config/config.php failed to load (error on line %d; see the PHP error log).', $e->getLine()));
        }
        if (!is_array($user)) {
            throw new ConfigException('config/config.php must return an array.');
        }

        return new self(self::merge(self::defaults($root), $user));
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(string $root): array
    {
        return [
            'app' => [
                'name' => 'Azur Lane Companion API',
                'version' => '1.0.0',
                'env' => 'production',
                'debug' => false,
                // null = auto-detect from the location of index.php (recommended).
                'base_path' => null,
            ],
            'database' => [
                'host' => '127.0.0.1',
                'port' => 3306,
                'socket' => null,
                'name' => 'azurlane_companion',
                'user' => 'root',
                'password' => '',
                'connect_timeout' => 5,
            ],
            'security' => [
                'install_key' => '',
                'require_https' => false,
                'https_exempt_ips' => ['127.0.0.1', '::1'],
                'trusted_proxies' => ['127.0.0.1', '::1'],
                'cors_allowed_origins' => [],
                'max_body_bytes' => 1048576,
                'max_import_bytes' => 10485760,
                'rate_limit' => [
                    'enabled' => true,
                    'requests_per_minute' => 240,
                    'auth_failures_per_window' => 20,
                    'auth_failure_window_seconds' => 900,
                ],
            ],
            'reference' => [
                'ships_url' => 'https://raw.githubusercontent.com/iujab/Lycoris-AzurAPI/main/data/ships.json',
                'version_url' => 'https://raw.githubusercontent.com/iujab/Lycoris-AzurAPI/main/data/version.json',
                'http_timeout' => 90,
                'max_download_bytes' => 52428800,
                'ca_bundle' => null,
                'memory_limit' => '512M',
            ],
            'logging' => [
                'level' => 'info',
                'path' => $root . '/storage/logs',
            ],
            'storage_path' => $root . '/storage',
        ];
    }

    /**
     * Dot-notation lookup, e.g. get('database.host').
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            $isAssoc = is_array($value) && $value !== [] && array_keys($value) !== range(0, count($value) - 1);
            if ($isAssoc && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
