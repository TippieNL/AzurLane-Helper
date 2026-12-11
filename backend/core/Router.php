<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\HttpException;

/**
 * Central route table.
 *
 * Patterns use {name} or {name:regex} placeholders, e.g. /api/ships/{id:\d+}.
 * Route options carry per-route policy such as the required auth scope
 * ("auth" => "read") or a larger body limit ("max_body" => bytes).
 */
final class Router
{
    /** @var array<int, array{methods: array<int, string>, pattern: string, regex: string, handler: array{0: class-string, 1: string}, options: array<string, mixed>}> */
    private array $routes = [];
    private string $groupPrefix = '';
    /** @var array<string, mixed> */
    private array $groupOptions = [];

    /**
     * @param array<int, string>|string $methods
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function add(array|string $methods, string $pattern, array $handler, array $options = []): void
    {
        $methods = array_map('strtoupper', (array) $methods);
        $pattern = $this->groupPrefix . $pattern;
        $this->routes[] = [
            'methods' => $methods,
            'pattern' => $pattern,
            'regex' => $this->compile($pattern),
            'handler' => $handler,
            'options' => array_merge($this->groupOptions, $options),
        ];
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function get(string $pattern, array $handler, array $options = []): void
    {
        $this->add('GET', $pattern, $handler, $options);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function post(string $pattern, array $handler, array $options = []): void
    {
        $this->add('POST', $pattern, $handler, $options);
    }

    /**
     * PUT and PATCH share the same (partial update) handler.
     *
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function put(string $pattern, array $handler, array $options = []): void
    {
        $this->add(['PUT', 'PATCH'], $pattern, $handler, $options);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed> $options
     */
    public function delete(string $pattern, array $handler, array $options = []): void
    {
        $this->add('DELETE', $pattern, $handler, $options);
    }

    /**
     * Registers routes sharing a prefix and options (e.g. an auth scope).
     *
     * @param array<string, mixed> $options
     * @param callable(Router): void $callback
     */
    public function group(string $prefix, array $options, callable $callback): void
    {
        $previousPrefix = $this->groupPrefix;
        $previousOptions = $this->groupOptions;

        $this->groupPrefix = $previousPrefix . $prefix;
        $this->groupOptions = array_merge($previousOptions, $options);
        try {
            $callback($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
            $this->groupOptions = $previousOptions;
        }
    }

    /**
     * @return array{handler: array{0: class-string, 1: string}, params: array<string, string>, options: array<string, mixed>}
     */
    public function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        $lookupMethod = $method === 'HEAD' ? 'GET' : $method;
        $allowed = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            if (!in_array($lookupMethod, $route['methods'], true)) {
                array_push($allowed, ...$route['methods']);
                continue;
            }

            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }
            return ['handler' => $route['handler'], 'params' => $params, 'options' => $route['options']];
        }

        if ($allowed !== []) {
            $allowed = array_values(array_unique($allowed));
            if (in_array('GET', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
            $allowed[] = 'OPTIONS';
            throw new HttpException(
                405,
                'method_not_allowed',
                sprintf('Method %s is not allowed for %s.', $method, $path),
                ['allowed_methods' => $allowed],
                ['Allow' => implode(', ', $allowed)]
            );
        }

        throw new HttpException(404, 'route_not_found', sprintf('No endpoint matches %s %s.', $method, $path));
    }

    /**
     * @return array<int, array{methods: array<int, string>, pattern: string, options: array<string, mixed>}>
     */
    public function routes(): array
    {
        return array_map(static fn (array $route): array => [
            'methods' => $route['methods'],
            'pattern' => $route['pattern'],
            'options' => $route['options'],
        ], $this->routes);
    }

    private function compile(string $pattern): string
    {
        $regex = preg_replace_callback(
            '#\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}#',
            static fn (array $m): string => '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')',
            $pattern
        );
        return '#^' . $regex . '$#';
    }
}
