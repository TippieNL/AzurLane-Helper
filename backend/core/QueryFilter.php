<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Builds a parameterised WHERE clause from optional filters.
 * Column names are always supplied by code, never by the client.
 */
final class QueryFilter
{
    /** @var array<int, string> */
    private array $clauses = [];
    /** @var array<int, mixed> */
    private array $params = [];

    public function where(string $clause, mixed ...$params): self
    {
        $this->clauses[] = $clause;
        array_push($this->params, ...$params);
        return $this;
    }

    /**
     * @param array<int, mixed> $values
     */
    public function whereIn(string $column, array $values): self
    {
        $values = array_values($values);
        if ($values === []) {
            $this->clauses[] = '1 = 0';
            return $this;
        }
        $this->clauses[] = $column . ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
        array_push($this->params, ...$values);
        return $this;
    }

    /**
     * Case-insensitive "contains" search across several columns.
     *
     * @param array<int, string> $columns
     */
    public function whereContains(array $columns, string $term): self
    {
        $escaped = '%' . addcslashes($term, '%_\\') . '%';
        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $column . ' LIKE ?';
            $this->params[] = $escaped;
        }
        $this->clauses[] = '(' . implode(' OR ', $parts) . ')';
        return $this;
    }

    public function sql(): string
    {
        return $this->clauses === [] ? '' : ' WHERE ' . implode(' AND ', $this->clauses);
    }

    /**
     * @return array<int, mixed>
     */
    public function params(): array
    {
        return $this->params;
    }
}
