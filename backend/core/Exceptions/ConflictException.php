<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * The request conflicts with existing data (duplicate keys, integrity rules).
 */
final class ConflictException extends HttpException
{
    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(string $message, ?array $details = null)
    {
        parent::__construct(409, 'conflict', $message, $details);
    }
}
