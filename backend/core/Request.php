<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\HttpException;

/**
 * Immutable-ish view of the incoming HTTP request.
 *
 * The body is read lazily (and with a byte limit) so oversized uploads are
 * rejected before they are pulled into memory.
 */
final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, string> lowercase header name => value */
    private array $headers;
    /** @var array<string, mixed> */
    private array $server;
    /** @var array<string, mixed> */
    private array $files;
    private ?string $body = null;
    private int $bodyLimit;
    /** @var array<string, mixed> */
    private array $attributes = [];
    /** @var array<string, string> */
    private array $routeParams = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     */
    public function __construct(
        string $method,
        string $path,
        array $query,
        array $headers,
        array $server,
        array $files = [],
        ?string $body = null,
        int $bodyLimit = 1048576
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
        $this->headers = $headers;
        $this->server = $server;
        $this->files = $files;
        $this->body = $body;
        $this->bodyLimit = $bodyLimit;
    }

    public static function fromGlobals(?string $configuredBasePath, int $bodyLimit): self
    {
        $server = $_SERVER;
        $method = (string) ($server['REQUEST_METHOD'] ?? 'GET');

        return new self(
            $method,
            self::resolvePath($server, $_GET, $configuredBasePath),
            $_GET,
            self::collectHeaders($server),
            $server,
            $_FILES,
            null,
            $bodyLimit
        );
    }

    /**
     * Turns REQUEST_URI into an application path such as "/api/ships/5",
     * stripping the installation sub-directory (base path) and "/index.php".
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $get
     */
    public static function resolvePath(array $server, array $get, ?string $configuredBasePath): string
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $path = rawurldecode($path);

        if ($configuredBasePath !== null && $configuredBasePath !== '') {
            $base = '/' . trim($configuredBasePath, '/');
        } else {
            $scriptName = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? ''));
            $base = rtrim(str_replace('\\', '/', dirname($scriptName)), '/.');
        }

        if ($base !== '' && $base !== '/' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }
        if ($path === '/index.php' || str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        }

        // Fallback for servers without URL rewriting: index.php?route=/api/health
        if (($path === '' || $path === '/') && isset($get['route']) && is_string($get['route'])) {
            $path = $get['route'];
        }

        $path = '/' . trim($path, '/');
        return preg_replace('#/{2,}#', '/', $path) ?? $path;
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function collectHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        // Apache + CGI/FastCGI frequently hides the Authorization header.
        if (!isset($headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $key) {
                if (!empty($server[$key]) && is_string($server[$key])) {
                    $headers['authorization'] = $server[$key];
                    break;
                }
            }
        }
        if (!isset($headers['authorization']) && function_exists('apache_request_headers')) {
            foreach ((array) apache_request_headers() as $name => $value) {
                if (strtolower((string) $name) === 'authorization' && is_string($value)) {
                    $headers['authorization'] = $value;
                }
            }
        }

        return $headers;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function queryAll(): array
    {
        return $this->query;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $value = $this->query[$key] ?? $default;
        return is_string($value) ? trim($value) : $value;
    }

    public function queryBool(string $key, bool $default = false): bool
    {
        $value = $this->query($key);
        if ($value === null || $value === '') {
            return $default;
        }
        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    public function contentLength(): ?int
    {
        $length = $this->header('content-length');
        if ($length === null || $length === '' || !ctype_digit($length)) {
            return null;
        }
        return (int) $length;
    }

    public function contentType(): string
    {
        return strtolower(trim(explode(';', (string) $this->header('content-type', ''))[0]));
    }

    public function setBodyLimit(int $bytes): void
    {
        $this->bodyLimit = $bytes;
    }

    public function bodyLimit(): int
    {
        return $this->bodyLimit;
    }

    /**
     * Raw request body, read at most once and never beyond the configured limit.
     */
    public function body(): string
    {
        if ($this->body !== null) {
            return $this->body;
        }

        $stream = fopen('php://input', 'rb');
        if ($stream === false) {
            return $this->body = '';
        }
        $data = stream_get_contents($stream, $this->bodyLimit + 1);
        fclose($stream);
        $data = $data === false ? '' : $data;

        if (strlen($data) > $this->bodyLimit) {
            throw new HttpException(413, 'payload_too_large', 'Request body is too large.', [
                'max_bytes' => $this->bodyLimit,
            ]);
        }

        return $this->body = $data;
    }

    /**
     * Body decoded as a JSON object/array.
     *
     * @return array<mixed>
     */
    public function json(): array
    {
        $body = $this->body();
        if (trim($body) === '') {
            throw new HttpException(400, 'empty_body', 'Request body must contain a JSON object.');
        }

        // Strip a UTF-8 byte order mark (common in files saved by Windows editors).
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }

        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new HttpException(400, 'invalid_json', 'Request body is not valid JSON: ' . $e->getMessage());
        }

        if (!is_array($data)) {
            throw new HttpException(400, 'invalid_json', 'Request body must be a JSON object or array.');
        }

        return $data;
    }

    /**
     * Returns an uploaded file (multipart/form-data) or null.
     *
     * @return array{name: string, tmp_name: string, size: int}|null
     */
    public function uploadedFile(string $field): ?array
    {
        $file = $this->files[$field] ?? null;
        if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
            return null;
        }

        $error = (int) $file['error'];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpException(413, 'payload_too_large', 'Uploaded file exceeds the server upload limit.', [
                'php_upload_max_filesize' => (string) ini_get('upload_max_filesize'),
            ]);
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new HttpException(400, 'upload_failed', 'File upload failed (PHP upload error ' . $error . ').');
        }

        return [
            'name' => basename((string) ($file['name'] ?? 'upload')),
            'tmp_name' => (string) $file['tmp_name'],
            'size' => (int) ($file['size'] ?? 0),
        ];
    }

    /**
     * File content for import endpoints: a multipart "file" field or the raw body.
     *
     * @return array{content: string, filename: ?string}
     */
    public function payload(string $field = 'file'): array
    {
        if ($this->contentType() === 'multipart/form-data') {
            $file = $this->uploadedFile($field);
            if ($file === null) {
                throw new HttpException(400, 'missing_file', 'Multipart request must contain a "' . $field . '" file field.');
            }
            if ($file['size'] > $this->bodyLimit) {
                throw new HttpException(413, 'payload_too_large', 'Uploaded file is too large.', [
                    'max_bytes' => $this->bodyLimit,
                ]);
            }
            $content = file_get_contents($file['tmp_name']);
            return ['content' => $content === false ? '' : $content, 'filename' => $file['name']];
        }

        $filename = $this->query('filename');
        return [
            'content' => $this->body(),
            'filename' => is_string($filename) && $filename !== '' ? basename($filename) : null,
        ];
    }

    /**
     * @param array<string, string> $params
     */
    public function setRouteParams(array $params): void
    {
        $this->routeParams = $params;
    }

    public function routeParam(string $name): ?string
    {
        return $this->routeParams[$name] ?? null;
    }

    public function setAttribute(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    /**
     * Client IP, honouring X-Forwarded-For / CF-Connecting-IP only when the
     * direct peer is a trusted proxy (e.g. a tunnel running on the same phone).
     *
     * @param array<int, string> $trustedProxies
     */
    public function clientIp(array $trustedProxies): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
        if (!in_array($remote, $trustedProxies, true)) {
            return $remote;
        }

        $candidates = [];
        if ($this->header('cf-connecting-ip')) {
            $candidates[] = (string) $this->header('cf-connecting-ip');
        }
        if ($this->header('x-forwarded-for')) {
            // Right-most entry that is not itself a trusted proxy is the real client.
            $forwarded = array_reverse(array_map('trim', explode(',', (string) $this->header('x-forwarded-for'))));
            foreach ($forwarded as $ip) {
                if (!in_array($ip, $trustedProxies, true)) {
                    $candidates[] = $ip;
                    break;
                }
            }
        }

        foreach ($candidates as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }
        return $remote;
    }

    /**
     * @param array<int, string> $trustedProxies
     */
    public function isSecure(array $trustedProxies): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        if (in_array($remote, $trustedProxies, true)) {
            return strtolower((string) $this->header('x-forwarded-proto', '')) === 'https';
        }
        return false;
    }

    /**
     * True when the request came through a trusted reverse proxy/tunnel.
     *
     * @param array<int, string> $trustedProxies
     */
    public function isProxied(array $trustedProxies): bool
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        return in_array($remote, $trustedProxies, true)
            && ($this->header('x-forwarded-for') !== null || $this->header('cf-connecting-ip') !== null);
    }
}
