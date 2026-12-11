<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination;
use App\Core\QueryFilter;
use App\Models\GameData;

/**
 * Read/write access to the reference ship catalogue (ref_ships).
 * Only the reference sync service writes here.
 */
final class ReferenceShipRepository extends BaseRepository
{
    public const COLUMNS = [
        'game_id', 'name_en', 'name_jp', 'name_cn', 'code', 'rarity', 'stars', 'class_name', 'hull_type',
        'retrofit_hull_type', 'faction', 'has_retrofit', 'thumbnail_url', 'wiki_url', 'stats', 'slots', 'skills',
        'limit_breaks', 'fleet_tech', 'construction', 'obtained_from', 'data_version', 'content_hash',
    ];

    private const LIST_COLUMNS = 'r.game_id, r.name_en, r.name_jp, r.name_cn, r.code, r.rarity, r.stars, r.class_name,'
        . ' r.hull_type, r.retrofit_hull_type, r.faction, r.has_retrofit, r.thumbnail_url, r.wiki_url, r.synced_at';

    /** @var array<int, string>|null */
    private ?array $hullTypes = null;

    /**
     * @return array<string, string>
     */
    public static function sortColumns(): array
    {
        return [
            'name' => 'r.name_en',
            'game_id' => 'r.game_id',
            'rarity' => GameData::raritySortSql('r.rarity'),
            'faction' => 'r.faction',
            'ship_type' => 'r.hull_type',
        ];
    }

    public function count(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ref_ships');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $gameId): ?array
    {
        return $this->db->fetchOne('SELECT * FROM ref_ships WHERE game_id = ?', [$gameId]);
    }

    /**
     * Exact (case-insensitive) English name matches. Several ships can share
     * a name (e.g. Enterprise CV and Enterprise CL, collab ships).
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllByName(string $name): array
    {
        return $this->db->fetchAll('SELECT * FROM ref_ships WHERE name_en = ? ORDER BY game_id', [$name]);
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function search(QueryFilter $filter, string $sort, string $order, Pagination $page, bool $onlyMissing = false): array
    {
        $where = $filter->sql();
        $params = $filter->params();
        if ($onlyMissing) {
            // Not owned: no owned personal ship linked by game_id, nor an unlinked one with the same name.
            $missing = 'NOT EXISTS (SELECT 1 FROM ships s WHERE s.owned = 1 AND s.game_id = r.game_id)'
                . ' AND NOT EXISTS (SELECT 1 FROM ships s2 WHERE s2.owned = 1 AND s2.game_id IS NULL AND s2.name = r.name_en)';
            $where = $where === '' ? ' WHERE ' . $missing : $where . ' AND ' . $missing;
        }

        $total = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ref_ships r' . $where, $params);
        $orderBy = self::sortColumns()[$sort] ?? 'r.name_en';
        $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
        $rows = $this->db->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . ' FROM ref_ships r' . $where
            . " ORDER BY {$orderBy} {$direction}, r.game_id ASC LIMIT ? OFFSET ?",
            array_merge($params, [$page->perPage, $page->offset()])
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Distinct hull types present in the reference data (cached per request).
     *
     * @return array<int, string>
     */
    public function hullTypes(): array
    {
        if ($this->hullTypes === null) {
            $this->hullTypes = array_map(
                'strval',
                array_column($this->db->fetchAll('SELECT DISTINCT hull_type FROM ref_ships ORDER BY hull_type'), 'hull_type')
            );
        }
        return $this->hullTypes;
    }

    /**
     * @return array<int, string> distinct factions
     */
    public function factions(): array
    {
        return array_map(
            'strval',
            array_column($this->db->fetchAll('SELECT DISTINCT faction FROM ref_ships ORDER BY faction'), 'faction')
        );
    }

    /**
     * @return array<int, string> game_id => content hash
     */
    public function contentHashes(): array
    {
        $hashes = [];
        foreach ($this->db->fetchAll('SELECT game_id, content_hash FROM ref_ships') as $row) {
            $hashes[(int) $row['game_id']] = (string) $row['content_hash'];
        }
        return $hashes;
    }

    /**
     * @param array<int, int> $gameIds
     */
    public function deleteMany(array $gameIds, int $chunkSize = 500): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values($gameIds), $chunkSize) as $chunk) {
            $deleted += $this->db->execute(
                'DELETE FROM ref_ships WHERE game_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_map('intval', $chunk)
            );
        }
        if ($deleted > 0) {
            $this->hullTypes = null;
        }
        return $deleted;
    }

    /**
     * Inserts or replaces reference rows using multi-row upserts.
     *
     * @param array<int, array<string, mixed>> $rows each row keyed by self::COLUMNS
     */
    public function upsert(array $rows, int $chunkSize = 50): void
    {
        $columns = self::COLUMNS;
        $updates = implode(', ', array_map(
            static fn (string $c): string => $c . ' = VALUES(' . $c . ')',
            array_filter($columns, static fn (string $c): bool => $c !== 'game_id')
        ));
        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ', CURRENT_TIMESTAMP)';

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    $params[] = is_array($value)
                        ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                        : $value;
                }
            }
            $sql = 'INSERT INTO ref_ships (' . implode(', ', $columns) . ', synced_at) VALUES '
                . implode(', ', array_fill(0, count($chunk), $rowPlaceholder))
                . ' ON DUPLICATE KEY UPDATE ' . $updates . ', synced_at = CURRENT_TIMESTAMP';
            $this->db->execute($sql, $params);
        }
        $this->hullTypes = null;
    }
}
