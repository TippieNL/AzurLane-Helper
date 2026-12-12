<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Maps the App\* namespaces onto the lowercase directory layout of the backend.
 *
 * Explicit prefix mapping (instead of naive PSR-4 path guessing) keeps class
 * loading identical on case-sensitive (ext4/f2fs) and case-insensitive
 * (Android shared storage / sdcardfs) file systems.
 */
final class Autoloader
{
    private const PREFIXES = [
        'App\\Core\\' => 'core',
        'App\\Controllers\\' => 'controllers',
        'App\\Models\\' => 'models',
        'App\\Repositories\\' => 'repositories',
        'App\\Services\\' => 'services',
        'App\\Middleware\\' => 'middleware',
    ];

    public static function register(string $root): void
    {
        spl_autoload_register(static function (string $class) use ($root): void {
            foreach (self::PREFIXES as $prefix => $directory) {
                if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
                $file = $root . '/' . $directory . '/' . $relative . '.php';
                if (is_file($file)) {
                    require $file;
                }
                return;
            }
        });
    }
}
