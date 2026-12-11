<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * Configuration is missing or invalid. The message is safe to show (no secrets).
 */
final class ConfigException extends RuntimeException
{
}
