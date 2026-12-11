<?php

declare(strict_types=1);

namespace App\Core;

/**
 * HTTP response value object.
 *
 * JSON envelope used by every API endpoint:
 *   success: {"success": true,  "data": ..., "meta": {...}}
 *   error:   {"success": false, "error": {"code": "...", "message": "...", "details": {...}, "request_id": "..."}}
 */
final class Response
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_THROW_ON_ERROR;

    private int $status;
    /** @var array<string, string> */
    private array $headers;
    private string $body;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status = 200, array $headers = [], string $body = '')
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function json(mixed $payload, int $status = 200, array $headers = []): self
    {
        $headers['Content-Type'] = 'application/json; charset=utf-8';
        return new self($status, $headers, json_encode($payload, self::JSON_FLAGS));
    }

    /**
     * @param array<string, mixed> $meta
     */
    public static function success(mixed $data, array $meta = [], int $status = 200): self
    {
        $payload = ['success' => true, 'data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        return self::json($payload, $status);
    }

    /**
     * @param array<string, mixed>|null $details
     * @param array<string, string> $headers
     */
    public static function error(
        int $status,
        string $code,
        string $message,
        ?array $details = null,
        ?string $requestId = null,
        array $headers = []
    ): self {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null && $details !== []) {
            $error['details'] = $details;
        }
        if ($requestId !== null) {
            $error['request_id'] = $requestId;
        }
        return self::json(['success' => false, 'error' => $error], $status, $headers);
    }

    /**
     * Non-JSON response (CSV export, file downloads).
     *
     * @param array<string, string> $headers
     */
    public static function raw(string $body, string $contentType, int $status = 200, array $headers = []): self
    {
        $headers['Content-Type'] = $contentType;
        return new self($status, $headers, $body);
    }

    public static function empty(int $status = 204): self
    {
        return new self($status);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(bool $includeBody = true): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . str_replace(["\r", "\n"], '', $value), true);
            }
            if ($this->status !== 204 && $this->status !== 304) {
                header('Content-Length: ' . strlen($this->body));
            }
        }
        if ($includeBody && $this->status !== 204 && $this->status !== 304) {
            echo $this->body;
        }
    }
}
