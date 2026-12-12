<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An error that maps directly onto an HTTP response.
 * The message is always safe to show to API clients.
 */
class HttpException extends RuntimeException
{
    private int $status;
    private string $errorCode;
    /** @var array<string, mixed>|null */
    private ?array $details;
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, mixed>|null $details
     * @param array<string, string> $headers
     */
    public function __construct(
        int $status,
        string $errorCode,
        string $message,
        ?array $details = null,
        array $headers = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->headers = $headers;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDetails(): ?array
    {
        return $this->details;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
