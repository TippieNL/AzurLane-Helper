<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Exceptions\DatabaseException;
use App\Core\Str;
use App\Repositories\AppMetaRepository;
use PDOException;
use Throwable;

/**
 * Health checks and diagnostic information (never exposes secrets).
 */
final class SystemService
{
    public const SCHEMA_VERSION = 1;
    private const TABLES = [
        'ships', 'equipment', 'ship_equipment', 'fleets', 'fleet_ships', 'collection_stats', 'import_history',
        'api_tokens', 'sync_history', 'ref_ships', 'rate_limits', 'app_meta',
    ];

    private Database $db;
    private AppMetaRepository $meta;
    private Config $config;

    public function __construct(Database $db, AppMetaRepository $meta, Config $config)
    {
        $this->db = $db;
        $this->meta = $meta;
        $this->config = $config;
    }

    /**
     * Lightweight public health check.
     *
     * @return array{healthy: bool, data: array<string, mixed>}
     */
    public function health(): array
    {
        $started = microtime(true);
        $database = ['status' => 'ok'];
        try {
            $this->db->fetchValue('SELECT 1');
            $database['latency_ms'] = (int) round((microtime(true) - $started) * 1000);
            $schema = $this->meta->get('schema_version');
            $database['schema_version'] = $schema === null ? null : (int) $schema;
            if ($schema === null) {
                $database['status'] = 'not_installed';
            }
        } catch (DatabaseException $e) {
            $database = ['status' => 'unreachable'];
        } catch (PDOException $e) {
            // Connected, but the schema is missing (e.g. install.sql not imported yet).
            $database = ['status' => 'not_installed'];
        }

        $storageWritable = is_writable((string) $this->config->get('logging.path'));
        $healthy = $database['status'] === 'ok';

        return [
            'healthy' => $healthy,
            'data' => [
                'status' => $healthy ? 'ok' : 'degraded',
                'service' => (string) $this->config->get('app.name'),
                'version' => (string) $this->config->get('app.version'),
                'time' => gmdate('Y-m-d\TH:i:s\Z'),
                'database' => $database,
                'storage' => ['logs_writable' => $storageWritable],
            ],
        ];
    }

    /**
     * Detailed diagnostics for the Settings screen (admin only).
     *
     * @return array<string, mixed>
     */
    public function info(): array
    {
        $tables = [];
        $missing = [];
        foreach (self::TABLES as $table) {
            try {
                $tables[$table] = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ' . $table);
            } catch (PDOException $e) {
                $tables[$table] = null;
                $missing[] = $table;
            }
        }

        $server = null;
        try {
            $server = (string) $this->db->fetchValue('SELECT VERSION()');
        } catch (Throwable $e) {
            $server = null;
        }

        $schema = null;
        try {
            $schema = $this->meta->get('schema_version');
        } catch (Throwable $e) {
            $schema = null;
        }

        $sizeBytes = null;
        try {
            $sizeBytes = (int) $this->db->fetchValue(
                'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
        } catch (Throwable $e) {
            $sizeBytes = null;
        }

        return [
            'app' => [
                'name' => (string) $this->config->get('app.name'),
                'version' => (string) $this->config->get('app.version'),
                'environment' => (string) $this->config->get('app.env'),
                'debug' => (bool) $this->config->get('app.debug'),
            ],
            'php' => [
                'version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'extensions' => [
                    'pdo_mysql' => extension_loaded('pdo_mysql'),
                    'mbstring' => extension_loaded('mbstring'),
                    'curl' => extension_loaded('curl'),
                    'openssl' => extension_loaded('openssl'),
                    'json' => extension_loaded('json'),
                ],
                'memory_limit' => (string) ini_get('memory_limit'),
                'post_max_size' => (string) ini_get('post_max_size'),
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'max_execution_time' => (int) ini_get('max_execution_time'),
            ],
            'database' => [
                'server_version' => $server,
                'name' => (string) $this->config->get('database.name'),
                'schema_version' => $schema === null ? null : (int) $schema,
                'expected_schema_version' => self::SCHEMA_VERSION,
                'size_bytes' => $sizeBytes,
                'tables' => $tables,
                'missing_tables' => $missing,
            ],
            'storage' => [
                'logs_path_writable' => is_writable((string) $this->config->get('logging.path')),
                'free_bytes' => @disk_free_space((string) $this->config->get('storage_path')) ?: null,
            ],
            'security' => [
                'require_https' => (bool) $this->config->get('security.require_https'),
                'cors_allowed_origins' => (array) $this->config->get('security.cors_allowed_origins'),
                'trusted_proxies' => (array) $this->config->get('security.trusted_proxies'),
                'rate_limit_per_minute' => (int) $this->config->get('security.rate_limit.requests_per_minute'),
                'max_body_bytes' => (int) $this->config->get('security.max_body_bytes'),
                'max_import_bytes' => (int) $this->config->get('security.max_import_bytes'),
                'php_post_max_bytes' => Str::iniBytes((string) ini_get('post_max_size')),
            ],
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }
}
