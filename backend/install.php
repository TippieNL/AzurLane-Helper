<?php

declare(strict_types=1);

/**
 * Azur Lane Companion — one-time installer.
 *
 * Creates the database tables (database/install.sql) and the first admin
 * API token, then writes storage/install.lock so it cannot run again.
 *
 * Browser:  http://localhost/azurlane/install.php
 * CLI:      php install.php --key=<install_key> [--create-database] [--token-name=Admin]
 *
 * Protected by security.install_key from config/config.php. Delete
 * storage/install.lock to run it again (existing data is never dropped).
 */

use App\Core\Config;
use App\Core\Database;
use App\Core\Exceptions\ConfigException;
use App\Repositories\ApiTokenRepository;
use App\Services\TokenService;

define('APP_ROOT', __DIR__);
require APP_ROOT . '/core/Autoloader.php';
\App\Core\Autoloader::register(APP_ROOT);

ini_set('display_errors', '0');
date_default_timezone_set('UTC');

$isCli = PHP_SAPI === 'cli';
$lockFile = APP_ROOT . '/storage/install.lock';

/**
 * Splits an SQL script into statements, ignoring "--" comments and
 * semicolons inside quoted strings.
 *
 * @return array<int, string>
 */
function alc_split_sql(string $sql): array
{
    $statements = [];
    $buffer = '';
    $quote = null;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        if ($quote === null && $char === '-' && ($sql[$i + 1] ?? '') === '-') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $length : $end;
            $buffer .= "\n";
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            if ($quote === null) {
                $quote = $char;
            } elseif ($quote === $char && ($sql[$i - 1] ?? '') !== '\\') {
                $quote = null;
            }
        }
        if ($char === ';' && $quote === null) {
            if (trim($buffer) !== '') {
                $statements[] = trim($buffer);
            }
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    if (trim($buffer) !== '') {
        $statements[] = trim($buffer);
    }
    return $statements;
}

/**
 * @param array<string, mixed> $config database section
 */
function alc_create_database(array $config): void
{
    $name = (string) $config['name'];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
        throw new RuntimeException('Database name may only contain letters, digits and underscores.');
    }
    $dsn = !empty($config['socket'])
        ? sprintf('mysql:unix_socket=%s;charset=utf8mb4', $config['socket'])
        : sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['host'], (int) $config['port']);
    $pdo = new PDO($dsn, (string) $config['user'], (string) $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

/**
 * Runs the installation and returns a log of steps.
 *
 * @return array{steps: array<int, string>, token: string}
 */
function alc_install(Config $config, bool $createDatabase, string $tokenName, string $lockFile): array
{
    $steps = [];

    if (PHP_VERSION_ID < 80000) {
        throw new RuntimeException('PHP 8.0 or newer is required (found ' . PHP_VERSION . ').');
    }
    foreach (['pdo_mysql', 'json'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException("The PHP extension {$extension} is required.");
        }
    }
    $steps[] = 'PHP ' . PHP_VERSION . ' with pdo_mysql: OK';
    foreach (['mbstring', 'curl'] as $extension) {
        if (!extension_loaded($extension)) {
            $steps[] = "Warning: optional extension {$extension} is missing (a fallback is used).";
        }
    }

    $logs = (string) $config->get('logging.path');
    if (!is_dir($logs)) {
        @mkdir($logs, 0775, true);
    }
    if (!is_writable($logs) || !is_writable(dirname($lockFile))) {
        throw new RuntimeException('The storage/ and storage/logs/ directories must be writable by the web server.');
    }
    $steps[] = 'storage/ is writable: OK';

    $dbConfig = (array) $config->get('database');
    if ($createDatabase) {
        alc_create_database($dbConfig);
        $steps[] = 'Database "' . $dbConfig['name'] . '" created (or already present).';
    }

    $db = new Database($dbConfig);
    $db->pdo();
    $steps[] = 'Connected to MySQL/MariaDB ' . (string) $db->fetchValue('SELECT VERSION()');

    $sql = file_get_contents(APP_ROOT . '/database/install.sql');
    if ($sql === false) {
        throw new RuntimeException('database/install.sql is missing.');
    }
    $statements = alc_split_sql($sql);
    foreach ($statements as $statement) {
        $db->pdo()->exec($statement);
    }
    $steps[] = sprintf('Schema installed (%d statements).', count($statements));

    $tokens = new TokenService(new ApiTokenRepository($db));
    $issued = $tokens->issue(['name' => $tokenName, 'scope' => 'admin']);
    $steps[] = 'Admin API token "' . $tokenName . '" created.';

    if (file_put_contents($lockFile, gmdate('c') . "\n") === false) {
        throw new RuntimeException('Could not write storage/install.lock.');
    }
    $steps[] = 'Installer locked (storage/install.lock).';

    return ['steps' => $steps, 'token' => $issued['token']];
}

function alc_html(string $title, string $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . htmlspecialchars($title) . '</title><style>'
        . 'body{font-family:system-ui,sans-serif;background:#0d1117;color:#e6edf3;max-width:640px;margin:2rem auto;padding:0 1rem;line-height:1.5}'
        . 'h1{color:#58a6ff;font-size:1.4rem}input[type=password],input[type=text]{width:100%;padding:.6rem;margin:.3rem 0 1rem;border-radius:6px;border:1px solid #30363d;background:#161b22;color:#e6edf3;box-sizing:border-box}'
        . 'button{background:#238636;color:#fff;border:0;padding:.7rem 1.2rem;border-radius:6px;font-size:1rem}'
        . 'code,.token{background:#161b22;border:1px solid #30363d;border-radius:6px;padding:.15rem .35rem;word-break:break-all}'
        . '.token{display:block;padding:.8rem;font-size:1.05rem;color:#3fb950}.error{color:#f85149}.muted{color:#8b949e}li{margin:.2rem 0}'
        . '</style></head><body>' . $body . '</body></html>';
}

$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

// ---------------------------------------------------------------------------
if (is_file($lockFile)) {
    $message = 'Already installed. Delete storage/install.lock to run the installer again.';
    if ($isCli) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
    alc_html('Already installed', '<h1>Azur Lane Companion</h1><p>' . $e($message) . '</p>', 403);
    exit;
}

try {
    $config = Config::load(APP_ROOT);
} catch (ConfigException $ex) {
    if ($isCli) {
        fwrite(STDERR, $ex->getMessage() . PHP_EOL);
        exit(1);
    }
    alc_html('Not configured', '<h1>Azur Lane Companion</h1><p class="error">' . $e($ex->getMessage()) . '</p>', 500);
    exit;
}

$installKey = (string) $config->get('security.install_key', '');
if (strlen($installKey) < 16) {
    $message = 'Set security.install_key (at least 16 random characters) in config/config.php first.';
    if ($isCli) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
    alc_html('Install key missing', '<h1>Azur Lane Companion</h1><p class="error">' . $e($message) . '</p>', 500);
    exit;
}

// --- CLI ---------------------------------------------------------------------
if ($isCli) {
    $options = getopt('', ['key:', 'create-database', 'token-name:']);
    $key = (string) ($options['key'] ?? '');
    if (!hash_equals($installKey, $key)) {
        fwrite(STDERR, "Invalid or missing --key (must equal security.install_key).\n");
        exit(1);
    }
    try {
        $result = alc_install($config, isset($options['create-database']), (string) ($options['token-name'] ?? 'Admin (installer)'), $lockFile);
    } catch (Throwable $ex) {
        fwrite(STDERR, 'Installation failed: ' . $ex->getMessage() . PHP_EOL);
        exit(1);
    }
    foreach ($result['steps'] as $step) {
        echo '  - ' . $step . PHP_EOL;
    }
    echo PHP_EOL . 'Admin API token (shown once, store it now):' . PHP_EOL . $result['token'] . PHP_EOL;
    exit(0);
}

// --- Browser -----------------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$error = null;

if ($method === 'POST') {
    $key = (string) ($_POST['install_key'] ?? '');
    $tokenName = trim((string) ($_POST['token_name'] ?? '')) ?: 'Admin (installer)';
    if (!hash_equals($installKey, $key)) {
        sleep(2); // slow down guessing
        $error = 'The install key is not correct.';
    } else {
        try {
            $result = alc_install($config, isset($_POST['create_database']), substr($tokenName, 0, 80), $lockFile);
            $steps = implode('', array_map(static fn (string $s): string => '<li>' . htmlspecialchars($s) . '</li>', $result['steps']));
            alc_html('Installed', '<h1>Installation complete</h1><ul>' . $steps . '</ul>'
                . '<p><strong>Your admin API token</strong> (shown only once &mdash; copy it into the Android app or a password manager now):</p>'
                . '<code class="token">' . $e($result['token']) . '</code>'
                . '<p>Test it:</p><code>curl -H "Authorization: Bearer &lt;token&gt;" http://localhost' . $e(rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/')) . '/api/sync/status</code>'
                . '<p class="muted">Create a separate read-only token for Claude/MCP later with POST /api/system/tokens. '
                . 'You may delete install.php now; it is locked either way.</p>');
            exit;
        } catch (Throwable $ex) {
            $error = 'Installation failed: ' . ($ex instanceof PDOException ? 'database error: ' . $ex->getMessage() : $ex->getMessage());
        }
    }
}

alc_html('Install Azur Lane Companion', '<h1>Install Azur Lane Companion API</h1>'
    . ($error !== null ? '<p class="error">' . $e($error) . '</p>' : '')
    . '<p class="muted">Creates the tables in database <code>' . $e((string) $config->get('database.name')) . '</code> on <code>'
    . $e((string) $config->get('database.host')) . '</code> and your first admin API token.</p>'
    . '<form method="post" autocomplete="off">'
    . '<label>Install key (security.install_key from config.php)<input type="password" name="install_key" required></label>'
    . '<label>Token name<input type="text" name="token_name" value="Admin (installer)" maxlength="80"></label>'
    . '<p><label><input type="checkbox" name="create_database" value="1"> Create the database if it does not exist (needs CREATE privilege)</label></p>'
    . '<button type="submit">Install</button></form>');
