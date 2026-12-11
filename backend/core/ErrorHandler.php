<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\DatabaseException;
use App\Core\Exceptions\HttpException;
use ErrorException;
use PDOException;
use Throwable;

/**
 * Converts PHP errors to exceptions and exceptions to safe JSON responses.
 * Internal details (SQL, paths, stack traces) are only logged, and only
 * returned to the client when app.debug is enabled.
 */
final class ErrorHandler
{
    private Logger $logger;
    private bool $debug;
    private string $requestId;

    public function __construct(Logger $logger, bool $debug, string $requestId)
    {
        $this->logger = $logger;
        $this->debug = $debug;
        $this->requestId = $requestId;
    }

    public function register(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');

        set_error_handler(function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
                $this->logger->debug('PHP deprecation: ' . $message, ['file' => $file . ':' . $line]);
                return true;
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        register_shutdown_function(function (): void {
            $error = error_get_last();
            $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if ($error === null || !in_array($error['type'], $fatal, true)) {
                return;
            }
            $this->logger->error('Fatal error: ' . $error['message'], ['file' => $error['file'] . ':' . $error['line']]);
            if (!headers_sent()) {
                Response::error(500, 'internal_error', 'An unexpected error occurred.', null, $this->requestId, [
                    'X-Request-Id' => $this->requestId,
                ])->send();
            }
        });
    }

    public function render(Throwable $e): Response
    {
        if ($e instanceof HttpException) {
            if ($e->getStatus() >= 500) {
                $this->logger->error($e->getMessage(), ['code' => $e->getErrorCode(), 'previous' => $e->getPrevious()]);
            }
            return Response::error(
                $e->getStatus(),
                $e->getErrorCode(),
                $e->getMessage(),
                $e->getDetails(),
                $this->requestId,
                $e->getHeaders()
            );
        }

        if ($e instanceof DatabaseException) {
            $this->logger->error('Database unavailable', ['exception' => $e->getPrevious() ?? $e]);
            return Response::error(503, 'database_unavailable', 'The database is unavailable.', $this->debugDetails($e->getPrevious() ?? $e), $this->requestId);
        }

        if ($e instanceof PDOException) {
            $this->logger->error('Database error', ['exception' => $e]);
            return Response::error(500, 'database_error', 'A database error occurred.', $this->debugDetails($e), $this->requestId);
        }

        $this->logger->error('Unhandled exception', ['exception' => $e, 'trace' => $e->getTraceAsString()]);
        return Response::error(500, 'internal_error', 'An unexpected error occurred.', $this->debugDetails($e), $this->requestId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function debugDetails(Throwable $e): ?array
    {
        if (!$this->debug) {
            return null;
        }
        return [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'location' => $e->getFile() . ':' . $e->getLine(),
        ];
    }
}
