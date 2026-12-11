<?php

declare(strict_types=1);

namespace App\Core;

/**
 * JSON-lines logger writing to storage/logs/app-YYYY-MM-DD.log.
 * Context keys that look like secrets are redacted before writing.
 */
final class Logger
{
    private const LEVELS = ['debug' => 100, 'info' => 200, 'warning' => 300, 'error' => 400];
    private const SECRET_KEYS = '/pass|secret|token|api[_-]?key|authorization|install[_-]?key/i';

    private string $directory;
    private int $threshold;
    private string $requestId;

    public function __construct(string $directory, string $level = 'info', string $requestId = '-')
    {
        $this->directory = rtrim($directory, '/');
        $this->threshold = self::LEVELS[strtolower($level)] ?? self::LEVELS['info'];
        $this->requestId = $requestId;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        if ((self::LEVELS[$level] ?? 0) < $this->threshold) {
            return;
        }

        $line = json_encode([
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'request_id' => $this->requestId,
            'message' => $message,
            'context' => self::redact($context),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $file = $this->directory . '/app-' . gmdate('Y-m-d') . '.log';
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0775, true);
        }
        if (@file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('[azurlane-companion] ' . $line);
        }
    }

    /**
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private static function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEYS, $key)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::redact($value);
            } elseif ($value instanceof \Throwable) {
                $context[$key] = [
                    'class' => get_class($value),
                    'message' => $value->getMessage(),
                    'file' => $value->getFile() . ':' . $value->getLine(),
                ];
            }
        }
        return $context;
    }
}
