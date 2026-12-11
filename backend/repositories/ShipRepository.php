<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination;
use App\Core\QueryFilter;
use App\Models\GameData;
use App\Models\Ship;

/**
 * Persistence for the personal ship collection and ship equipment loadouts.
 */
final class ShipRepository extends BaseRepository
{
    private const SELECT = 'SELECT s.*, r.has_retrofit AS ref_has_retrofit, r.thumbnail_url AS ref_thumbnail_url'
        . ' FROM ships s LEFT JOIN ref_ships r ON r.game_id = s.game_id';

    /**
     * @return array<string, string> sort key => SQL expression
     */
    public static function sortColumns(): array
    {
        return [
            'name' => 's.name',
            'level' => 's.level',
            'rarity' => GameData::raritySortSql('s.rarity'),
            'faction' => 's.faction',
            'ship_type' => 's.ship_type',
            'affinity' => 's.affinity',
            'limit_break' => 's.limit_break',
            'stars' => 's.stars',
            'created_at' => 's.created_at',
            'updated_at' => 's.updated_at',
            'id' => 's.id',
        ];
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function search(QueryFilter $filter, string $sort, string $order, Pagination $page): array
    {
        $total = (int) $this->db->fetchValue('SELECT COUNT(*) FROM ships s' . $filter->sql(), $filter->params());
        $orderBy = self::sortColumns()[$sort] ?? 's.name';
        $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';

        $rows = $this->db->fetchAll(
            self::SELECT . $filter->sql() . " ORDER BY {$orderBy} {$direction}, s.id ASC LIMIT ? OFFSET ?",
            array_merge($filter->params(), [$page->perPage, $page->offset()])
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE s.id = ?', [$id]);
    }

    /**
     * Case-insensitive (collation utf8mb4_unicode_ci) name lookup.
     *
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE s.name = ?', [$name]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByGameId(int $gameId): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE s.game_id = ?', [$gameId]);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>> keyed by ship id
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE s.id IN (' . self::placeholders($ids) . ')', array_values($ids));
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        return $byId;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll(self::SELECT . ' ORDER BY s.name ASC');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        return $this->insertRow('ships', $data, Ship::WRITABLE);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $this->updateRow('ships', $id, $data, Ship::WRITABLE);
    }

    /**
     * Bumps updated_at (e.g. after a loadout change, which lives in another table).
     */
    public function touch(int $id): void
    {
        $this->db->execute('UPDATE ships SET updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM ships WHERE id = ?', [$id]) > 0;
    }

    public function deleteAll(): int
    {
        return $this->db->execute('DELETE FROM ships');
    }

    public function count(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ships');
    }

    /**
     * Equipment loadout of one or more ships, grouped by ship id.
     *
     * @param array<int, int>|null $shipIds null = all ships
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function loadouts(?array $shipIds = null): array
    {
        $sql = 'SELECT se.ship_id, se.slot, e.id AS equipment_id, e.game_id, e.name, e.category, e.equipment_type,'
            . ' e.rarity, e.enhancement_level'
            . ' FROM ship_equipment se JOIN equipment e ON e.id = se.equipment_id';
        $params = [];
        if ($shipIds !== null) {
            if ($shipIds === []) {
                return [];
            }
            $sql .= ' WHERE se.ship_id IN (' . self::placeholders($shipIds) . ')';
            $params = array_values($shipIds);
        }
        $sql .= ' ORDER BY se.ship_id, se.slot';

        $grouped = [];
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $grouped[(int) $row['ship_id']][] = [
                'slot' => (int) $row['slot'],
                'equipment_id' => (int) $row['equipment_id'],
                'game_id' => $row['game_id'] === null ? null : (int) $row['game_id'],
                'name' => (string) $row['name'],
                'category' => (string) $row['category'],
                'type' => (string) $row['equipment_type'],
                'rarity' => (string) $row['rarity'],
                'enhancement_level' => (int) $row['enhancement_level'],
            ];
        }
        return $grouped;
    }

    /**
     * @param array<int, int> $slots slot number => equipment id
     */
    public function replaceLoadout(int $shipId, array $slots): void
    {
        $this->db->execute('DELETE FROM ship_equipment WHERE ship_id = ?', [$shipId]);
        foreach ($slots as $slot => $equipmentId) {
            $this->db->execute(
                'INSERT INTO ship_equipment (ship_id, equipment_id, slot) VALUES (?, ?, ?)',
                [$shipId, $equipmentId, $slot]
            );
        }
    }

    /**
     * How many copies of each equipment stack are equipped, optionally
     * ignoring one ship (whose loadout is about to be replaced).
     *
     * @param array<int, int> $equipmentIds
     * @return array<int, int> equipment id => equipped count
     */
    public function equipmentUsage(array $equipmentIds, ?int $excludeShipId = null): array
    {
        if ($equipmentIds === []) {
            return [];
        }
        $sql = 'SELECT equipment_id, COUNT(*) AS used FROM ship_equipment WHERE equipment_id IN ('
            . self::placeholders($equipmentIds) . ')';
        $params = array_values($equipmentIds);
        if ($excludeShipId !== null) {
            $sql .= ' AND ship_id <> ?';
            $params[] = $excludeShipId;
        }
        $usage = [];
        foreach ($this->db->fetchAll($sql . ' GROUP BY equipment_id', $params) as $row) {
            $usage[(int) $row['equipment_id']] = (int) $row['used'];
        }
        return $usage;
    }

    /**
     * Fleets a ship is assigned to.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fleetsOf(int $shipId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT f.id, f.name, fs.position, fs.slot FROM fleet_ships fs JOIN fleets f ON f.id = fs.fleet_id'
            . ' WHERE fs.ship_id = ? ORDER BY f.name',
            [$shipId]
        );
        return array_map(static fn (array $r): array => [
            'fleet_id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'position' => (string) $r['position'],
            'slot' => (int) $r['slot'],
        ], $rows);
    }

    /**
     * Fills in game_id for unlinked ships whose name matches exactly one
     * reference ship that no other personal ship is linked to.
     */
    public function linkToReference(): int
    {
        return $this->db->execute(
            'UPDATE ships s'
            . ' JOIN (SELECT name_en, MIN(game_id) AS game_id FROM ref_ships GROUP BY name_en HAVING COUNT(*) = 1) r'
            . ' ON r.name_en = s.name'
            . ' SET s.game_id = r.game_id'
            . ' WHERE s.game_id IS NULL'
            . ' AND r.game_id NOT IN (SELECT game_id FROM (SELECT game_id FROM ships WHERE game_id IS NOT NULL) AS linked)'
        );
    }
}
