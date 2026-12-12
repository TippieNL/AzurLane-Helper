<?php

declare(strict_types=1);

/**
 * KSWEB / Apache diagnostics for the Azur Lane Companion backend.
 *
 * KSWEB keeps Apache's configuration in its private app folder, which file
 * managers can't open. PHP runs as the KSWEB app, so it can read it. This page
 * prints the Apache settings that decide whether the backend's .htaccess files
 * work, which .htaccess version is installed, and the end of Apache's error log.
 *
 * Read-only: it changes nothing and never reads the backend's config.php.
 *
 * Use:
 *   1. Copy this file to the htdocs ROOT (next to the backend folder, not into it).
 *   2. On the phone, open http://127.0.0.1:8000/ksweb-diag.php (your port).
 *   3. Delete the file again when done.
 */

if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit("Open this page on the phone itself (127.0.0.1).\n");
}
if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}

const KSWEB_ROOTS = ['/data/data/ru.kslabs.ksweb', '/data/user/0/ru.kslabs.ksweb'];
const LOG_CANDIDATES = [
    '/storage/emulated/0/ksweb/log/apache/error_log',
    '/storage/emulated/0/ksweb/log/apache/error.log',
    '/sdcard/ksweb/log/apache/error_log',
    '/mnt/sdcard/ksweb/log/apache/error_log',
];
const DIRECTIVES = '/^\s*(<\/?(Directory|VirtualHost)\b|DocumentRoot|AllowOverride|ServerRoot|ErrorLog|Include|Listen'
    . '|(#\s*)?LoadModule\s+(rewrite|headers|alias|dir|authz_core|access_compat|fastcgi|fcgid|proxy_fcgi|proxy)_module)/i';

function section(string $title): void
{
    echo "\n== {$title} ", str_repeat('=', max(3, 70 - strlen($title))), "\n";
}

/** @return list<string> */
function tailLines(string $file, int $bytes = 65536): array
{
    $size = (int) @filesize($file);
    $handle = @fopen($file, 'rb');
    if ($handle === false) {
        return [];
    }
    if ($size > $bytes) {
        fseek($handle, -$bytes, SEEK_END);
    }
    $data = (string) stream_get_contents($handle);
    fclose($handle);
    $lines = preg_split('/\r?\n/', rtrim($data)) ?: [];
    if ($size > $bytes) {
        array_shift($lines); // probably cut in half
    }
    return $lines;
}

section('Environment');
echo 'PHP ', PHP_VERSION, ' (', PHP_SAPI, ")\n";
echo 'Server: ', $_SERVER['SERVER_SOFTWARE'] ?? '?', "\n";
echo 'Document root: ', $_SERVER['DOCUMENT_ROOT'] ?? '?', "\n";
echo 'This file: ', __FILE__, "\n";
echo 'open_basedir: ', ini_get('open_basedir') ?: '(none)', "\n";

// --- Backend folders and their .htaccess version -------------------------------
section('Backend .htaccess files');
$docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__), '/');
$backends = [];
foreach ([__DIR__, $docRoot] as $base) {
    foreach ((array) glob($base . '/*/core/App.php') as $app) {
        $backends[dirname($app, 2)] = true;
    }
}
if ($backends === []) {
    echo "No backend folder (one with core/App.php) found next to this file.\n";
}
foreach (array_keys($backends) as $dir) {
    echo $dir, "\n";
    foreach (['', 'config', 'core', 'database', 'storage'] as $sub) {
        $file = $dir . ($sub === '' ? '' : '/' . $sub) . '/.htaccess';
        $label = '  ' . ($sub === '' ? '' : $sub . '/') . '.htaccess: ';
        if (!is_file($file)) {
            echo $label, "MISSING (hidden files not copied?)\n";
            continue;
        }
        $text = (string) @file_get_contents($file);
        $old = $sub === '' ? preg_match('/^\s*Options\s/m', $text) : !str_contains($text, 'RedirectMatch');
        echo $label, $old ? 'OLD version (needs AllowOverride All)' : 'new version', "\n";
    }
    echo '  install.lock: ', is_file($dir . '/storage/install.lock') ? 'present' : 'missing', "\n";
}

// --- Apache configuration ------------------------------------------------------
section('Apache configuration (KSWEB)');
$confFiles = [];
$serverRoot = null;
foreach (KSWEB_ROOTS as $root) {
    $conf = $root . '/components/httpd/conf';
    if (!is_dir($conf)) {
        continue;
    }
    $serverRoot ??= $root . '/components/httpd';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($conf, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && preg_match('/\.conf$/', $file->getFilename()) && count($confFiles) < 60) {
            $confFiles[(string) realpath($file->getPathname())] = true;
        }
    }
    break; // both roots are the same folder
}
if ($confFiles === []) {
    echo "Can't read KSWEB's Apache folder (", KSWEB_ROOTS[0], "/components/httpd/conf).\n";
    echo "PHP may run as another user here, or open_basedir blocks it.\n";
}

$errorLogs = [];
foreach (array_keys($confFiles) as $file) {
    $matches = [];
    foreach ((array) @file($file, FILE_IGNORE_NEW_LINES) as $i => $line) {
        if (!is_string($line) || !preg_match(DIRECTIVES, $line)) {
            continue;
        }
        $matches[] = sprintf('%5d: %s', $i + 1, rtrim($line));
        if (preg_match('/^\s*ServerRoot\s+"?([^"\s]+)/i', $line, $m)) {
            $serverRoot = $m[1];
        }
        if (preg_match('/^\s*ErrorLog\s+"?([^"\s]+)/i', $line, $m) && !str_starts_with($m[1], '|')) {
            $errorLogs[] = $m[1];
        }
    }
    if ($matches !== []) {
        echo "\n", $file, "\n", implode("\n", array_slice($matches, 0, 80)), "\n";
    }
}

// --- Apache error log ----------------------------------------------------------
section('Apache error log');
$candidates = [];
foreach ($errorLogs as $log) {
    $candidates[] = str_starts_with($log, '/') ? $log : rtrim((string) $serverRoot, '/') . '/' . $log;
}
$candidates = array_values(array_unique(array_merge($candidates, LOG_CANDIDATES)));
$shown = false;
foreach ($candidates as $log) {
    if (!is_file($log) || !is_readable($log)) {
        continue;
    }
    $shown = true;
    $lines = tailLines($log);
    echo $log, "\n";
    $relevant = array_values(array_filter($lines, static fn (string $l): bool => (bool) preg_match('/htaccess|azurlane|not allowed|Invalid command/i', $l)));
    echo "-- lines about .htaccess / the backend (newest last):\n";
    echo $relevant === [] ? "   (none)\n" : implode("\n", array_slice($relevant, -12)) . "\n";
    echo "-- last lines:\n", implode("\n", array_slice($lines, -8)), "\n\n";
}
if (!$shown) {
    echo "No readable Apache error log. Tried:\n  ", implode("\n  ", $candidates), "\n";
}

echo "\nDone. Delete this file from htdocs when you have what you need.\n";
