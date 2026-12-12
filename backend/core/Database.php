<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\DatabaseException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper: lazy connection, prepared statements only, typed binding
 * and transaction helpers.
 *
 * Native (non-emulated) prepares are used, so every query uses positional "?"
 * placeholders and LIMIT/OFFSET values are bound as integers.
 */
final class Database
{
    /** @var array<string, mixed> */
    private array $config;
    private ?PDO $pdo = null;

    /**
     * @param array<string, mixed> $config the "database" config section
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = $this->connect();
        }
        return $this->pdo;
    }

    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    private function connect(): PDO
    {
        $name = (string) $this->config['name'];
        if (!empty($this->config['socket'])) {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $this->config['socket'], $name);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $this->config['host'],
                (int) $this->config['port'],
                $name
            );
        }

        try {
            $pdo = new PDO($dsn, (string) $this->config['user'], (string) $this->config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_TIMEOUT => (int) ($this->config['connect_timeout'] ?? 5),
            ]);
            // All DATETIME values are stored and returned in UTC.
            $pdo->exec("SET time_zone = '+00:00'");
            // Strict mode: invalid values raise errors instead of being silently truncated.
            $pdo->exec(
                "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,"
                . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'"
            );
        } catch (PDOException $e) {
            throw new DatabaseException('Database connection failed.', 0, $e);
        }

        return $pdo;
    }

    /**
     * @param array<int, mixed> $params
     */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        $position = 1;
        foreach ($params as $value) {
            $statement->bindValue($position++, ...$this->typed($value));
        }
        $statement->execute();
        return $statement;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<int, mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * Executes a write statement and returns the number of affected rows.
     *
     * @param array<int, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * Executes an INSERT and returns the new auto-increment id.
     *
     * @param array<int, mixed> $params
     */
    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Runs $callback inside a transaction. Nested calls join the outer
     * transaction instead of opening a new one.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            return $callback();
        }

        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        $this->pdo()->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo()->commit();
    }

    public function rollBack(): void
    {
        if ($this->pdo()->inTransaction()) {
            $this->pdo()->rollBack();
        }
    }

    /**
     * True when the exception is a duplicate-key violation (SQLSTATE 23000 / 1062).
     */
    public static function isDuplicateKey(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private function typed(mixed $value): array
    {
        if ($value === null) {
            return [null, PDO::PARAM_NULL];
        }
        if (is_bool($value)) {
            return [$value ? 1 : 0, PDO::PARAM_INT];
        }
        if (is_int($value)) {
            return [$value, PDO::PARAM_INT];
        }
        if (is_float($value)) {
            return [(string) $value, PDO::PARAM_STR];
        }
        return [(string) $value, PDO::PARAM_STR];
    }
}
