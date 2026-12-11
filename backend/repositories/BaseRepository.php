<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use InvalidArgumentException;

/**
 * Shared INSERT/UPDATE builders. Column names always come from a whitelist
 * defined in code; values are always bound as parameters.
 */
abstract class BaseRepository
{
    protected Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $allowedColumns
     */
    protected function insertRow(string $table, array $data, array $allowedColumns): int
    {
        $data = $this->filterColumns($data, $allowedColumns);
        if ($data === []) {
            throw new InvalidArgumentException('Nothing to insert into ' . $table);
        }
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        return $this->db->insert($sql, array_values($data));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $allowedColumns
     */
    protected function updateRow(string $table, int $id, array $data, array $allowedColumns): int
    {
        $data = $this->filterColumns($data, $allowedColumns);
        if ($data === []) {
            return 0;
        }
        $assignments = implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($data)));
        $params = array_values($data);
        $params[] = $id;
        return $this->db->execute(sprintf('UPDATE %s SET %s WHERE id = ?', $table, $assignments), $params);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $allowedColumns
     * @return array<string, mixed>
     */
    private function filterColumns(array $data, array $allowedColumns): array
    {
        $filtered = [];
        foreach ($data as $column => $value) {
            if (!in_array($column, $allowedColumns, true)) {
                continue;
            }
            $filtered[$column] = is_array($value)
                ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : $value;
        }
        return $filtered;
    }

    /**
     * @param array<int, int> $ids
     */
    protected static function placeholders(array $ids): string
    {
        return implode(', ', array_fill(0, max(1, count($ids)), '?'));
    }
}
