<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\GameData;
use App\Models\Model;

/**
 * Aggregate queries for collection statistics and daily snapshots.
 */
final class CollectionRepository extends BaseRepository
{
    /** A reference ship counts as owned when an owned personal ship is linked to it (or shares its name while unlinked). */
    private const OWNED_REF = '(EXISTS (SELECT 1 FROM ships s WHERE s.owned = 1 AND s.game_id = r.game_id)'
        . ' OR EXISTS (SELECT 1 FROM ships s2 WHERE s2.owned = 1 AND s2.game_id IS NULL AND s2.name = r.name_en))';

    /**
     * @return array<string, mixed>
     */
    public function shipTotals(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS tracked,'
            . ' COALESCE(SUM(owned = 1), 0) AS owned,'
            . ' COALESCE(SUM(owned = 1 AND level >= 120), 0) AS level_120_plus,'
            . ' COALESCE(SUM(owned = 1 AND level >= ?), 0) AS max_level,'
            . ' COALESCE(SUM(owned = 1 AND limit_break >= ?), 0) AS max_limit_break,'
            . ' COALESCE(SUM(owned = 1 AND retrofitted = 1), 0) AS retrofitted,'
            . ' COALESCE(SUM(owned = 1 AND oathed = 1), 0) AS oathed,'
            . ' COALESCE(SUM(owned = 1 AND game_id IS NULL), 0) AS unidentified,'
            . ' AVG(CASE WHEN owned = 1 THEN level END) AS average_level,'
            . ' MAX(updated_at) AS last_updated'
            . ' FROM ships',
            [GameData::MAX_SHIP_LEVEL, GameData::MAX_LIMIT_BREAK]
        ) ?? [];

        return [
            'tracked' => (int) ($row['tracked'] ?? 0),
            'owned' => (int) ($row['owned'] ?? 0),
            'level_120_plus' => (int) ($row['level_120_plus'] ?? 0),
            'max_level' => (int) ($row['max_level'] ?? 0),
            'max_limit_break' => (int) ($row['max_limit_break'] ?? 0),
            'retrofitted' => (int) ($row['retrofitted'] ?? 0),
            'oathed' => (int) ($row['oathed'] ?? 0),
            'unidentified' => (int) ($row['unidentified'] ?? 0),
            'average_level' => $row['average_level'] === null ? null : round((float) $row['average_level'], 2),
            'last_updated' => Model::iso($row['last_updated'] ?? null),
        ];
    }

    /**
     * Owned-ship counts grouped by a column (rarity, faction, ship_type).
     *
     * @return array<string, int>
     */
    public function shipBreakdown(string $column): array
    {
        if (!in_array($column, ['rarity', 'faction', 'ship_type'], true)) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT {$column} AS label, COUNT(*) AS total FROM ships WHERE owned = 1 GROUP BY {$column} ORDER BY total DESC, label ASC"
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['label']] = (int) $row['total'];
        }
        return $result;
    }

    /**
     * @return array{total: int, owned: int}
     */
    public function referenceCompletion(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS total, COALESCE(SUM(' . self::OWNED_REF . '), 0) AS owned FROM ref_ships r'
        ) ?? [];
        return ['total' => (int) ($row['total'] ?? 0), 'owned' => (int) ($row['owned'] ?? 0)];
    }

    /**
     * Completion per faction (reference ships owned / reference ships).
     *
     * @return array<int, array<string, mixed>>
     */
    public function factionCompletion(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.faction, COUNT(*) AS total, COALESCE(SUM(' . self::OWNED_REF . '), 0) AS owned'
            . ' FROM ref_ships r GROUP BY r.faction ORDER BY total DESC, r.faction ASC'
        );
        return array_map(static fn (array $r): array => [
            'faction' => (string) $r['faction'],
            'owned' => (int) $r['owned'],
            'total' => (int) $r['total'],
            'percent' => (int) $r['total'] === 0 ? 0.0 : round((int) $r['owned'] / (int) $r['total'] * 100, 2),
        ], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function equipmentTotals(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS stacks, COALESCE(SUM(quantity), 0) AS total, MAX(updated_at) AS last_updated FROM equipment'
        ) ?? [];
        $equipped = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ship_equipment');

        $byCategory = [];
        foreach ($this->db->fetchAll('SELECT category, COUNT(*) AS stacks, COALESCE(SUM(quantity), 0) AS total FROM equipment GROUP BY category ORDER BY category') as $r) {
            $byCategory[(string) $r['category']] = ['stacks' => (int) $r['stacks'], 'quantity' => (int) $r['total']];
        }
        $byRarity = [];
        foreach ($this->db->fetchAll('SELECT rarity, COALESCE(SUM(quantity), 0) AS total FROM equipment GROUP BY rarity') as $r) {
            $byRarity[(string) $r['rarity']] = (int) $r['total'];
        }

        return [
            'stacks' => (int) ($row['stacks'] ?? 0),
            'total' => (int) ($row['total'] ?? 0),
            'equipped' => $equipped,
            'by_category' => (object) $byCategory,
            'by_rarity' => (object) $byRarity,
            'last_updated' => Model::iso($row['last_updated'] ?? null),
        ];
    }

    /**
     * @return array{count: int, last_updated: ?string}
     */
    public function fleetTotals(): array
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS total, MAX(updated_at) AS last_updated FROM fleets') ?? [];
        return ['count' => (int) ($row['total'] ?? 0), 'last_updated' => Model::iso($row['last_updated'] ?? null)];
    }

    /**
     * Upserts today's snapshot row.
     *
     * @param array<string, mixed> $snapshot
     */
    public function saveSnapshot(array $snapshot): void
    {
        $columns = [
            'snapshot_date', 'ships_owned', 'ships_tracked', 'reference_ships', 'reference_owned', 'completion_percent',
            'ships_max_level', 'ships_max_limit_break', 'ships_retrofitted', 'ships_oathed', 'average_level',
            'equipment_stacks', 'equipment_total', 'fleets', 'breakdown',
        ];
        $values = [];
        foreach ($columns as $column) {
            $value = $snapshot[$column] ?? null;
            $values[] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $value;
        }
        $updates = implode(', ', array_map(
            static fn (string $c): string => $c . ' = VALUES(' . $c . ')',
            array_slice($columns, 1)
        ));
        $this->db->execute(
            'INSERT INTO collection_stats (' . implode(', ', $columns) . ') VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ') ON DUPLICATE KEY UPDATE ' . $updates
            . ', computed_at = CURRENT_TIMESTAMP',
            $values
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(int $days): array
    {
        $rows = $this->db->fetchAll(
            'SELECT snapshot_date, ships_owned, completion_percent, equipment_total, fleets FROM collection_stats'
            . ' WHERE snapshot_date >= (CURRENT_DATE - INTERVAL ? DAY) ORDER BY snapshot_date ASC',
            [$days]
        );
        return array_map(static fn (array $r): array => [
            'date' => (string) $r['snapshot_date'],
            'ships_owned' => (int) $r['ships_owned'],
            'completion_percent' => $r['completion_percent'] === null ? null : (float) $r['completion_percent'],
            'equipment_total' => (int) $r['equipment_total'],
            'fleets' => (int) $r['fleets'],
        ], $rows);
    }
}
