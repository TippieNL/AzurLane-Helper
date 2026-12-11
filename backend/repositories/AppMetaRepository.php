<?php

declare(strict_types=1);

namespace App\Repositories;

final class AppMetaRepository extends BaseRepository
{
    public function get(string $key): ?string
    {
        $value = $this->db->fetchValue('SELECT meta_value FROM app_meta WHERE meta_key = ?', [$key]);
        return $value === null ? null : (string) $value;
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, string|null>
     */
    public function getMany(array $keys): array
    {
        $values = array_fill_keys($keys, null);
        if ($keys === []) {
            return $values;
        }
        $rows = $this->db->fetchAll(
            'SELECT meta_key, meta_value FROM app_meta WHERE meta_key IN (' . implode(', ', array_fill(0, count($keys), '?')) . ')',
            array_values($keys)
        );
        foreach ($rows as $row) {
            $values[(string) $row['meta_key']] = $row['meta_value'] === null ? null : (string) $row['meta_value'];
        }
        return $values;
    }

    public function set(string $key, ?string $value): void
    {
        $this->db->execute(
            'INSERT INTO app_meta (meta_key, meta_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)',
            [$key, $value]
        );
    }
}
