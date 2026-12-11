<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * The database could not be reached. The original PDOException is kept as
 * "previous" for logging only and is never sent to clients.
 */
final class DatabaseException extends RuntimeException
{
}
