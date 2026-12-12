<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination;
use App\Core\QueryFilter;

/**
 * Persistence for fleets and fleet ship assignments.
 */
final class FleetRepository extends BaseRepository
{
    private const COLUMNS = ['name', 'fleet_type', 'purpose', 'formation', 'notes'];

    /**
     * @return array<string, string>
     */
    public static function sortColumns(): array
    {
        return ['name' => 'f.name', 'fleet_type' => 'f.fleet_type', 'created_at' => 'f.created_at', 'updated_at' => 'f.updated_at', 'id' => 'f.id'];
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function search(QueryFilter $filter, string $sort, string $order, Pagination $page): array
    {
        $total = (int) $this->db->fetchValue('SELECT COUNT(*) FROM fleets f' . $filter->sql(), $filter->params());
        $orderBy = self::sortColumns()[$sort] ?? 'f.name';
        $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
        $rows = $this->db->fetchAll(
            'SELECT f.* FROM fleets f' . $filter->sql() . " ORDER BY {$orderBy} {$direction}, f.id ASC LIMIT ? OFFSET ?",
            array_merge($filter->params(), [$page->perPage, $page->offset()])
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM fleets WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        return $this->db->fetchOne('SELECT * FROM fleets WHERE name = ?', [$name]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT * FROM fleets ORDER BY name ASC');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        return $this->insertRow('fleets', $data, self::COLUMNS);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $this->updateRow('fleets', $id, $data, self::COLUMNS);
    }

    public function touch(int $id): void
    {
        $this->db->execute('UPDATE fleets SET updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM fleets WHERE id = ?', [$id]) > 0;
    }

    public function deleteAll(): int
    {
        return $this->db->execute('DELETE FROM fleets');
    }

    public function count(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM fleets');
    }

    /**
     * Ship assignments (joined with ship data) grouped by fleet id.
     *
     * @param array<int, int>|null $fleetIds null = all fleets
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function assignments(?array $fleetIds = null): array
    {
        $sql = 'SELECT fs.fleet_id, fs.position, fs.slot, s.id AS ship_id, s.game_id, s.name, s.ship_type, s.rarity,'
            . ' s.faction, s.level, s.limit_break, s.retrofitted, r.thumbnail_url AS ref_thumbnail_url'
            . ' FROM fleet_ships fs JOIN ships s ON s.id = fs.ship_id LEFT JOIN ref_ships r ON r.game_id = s.game_id';
        $params = [];
        if ($fleetIds !== null) {
            if ($fleetIds === []) {
                return [];
            }
            $sql .= ' WHERE fs.fleet_id IN (' . self::placeholders($fleetIds) . ')';
            $params = array_values($fleetIds);
        }
        $sql .= " ORDER BY fs.fleet_id, FIELD(fs.position, 'main', 'vanguard', 'submarine'), fs.slot";

        $grouped = [];
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $grouped[(int) $row['fleet_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * @param array<int, array{ship_id: int, position: string, slot: int}> $assignments
     */
    public function replaceAssignments(int $fleetId, array $assignments): void
    {
        $this->db->execute('DELETE FROM fleet_ships WHERE fleet_id = ?', [$fleetId]);
        foreach ($assignments as $assignment) {
            $this->db->execute(
                'INSERT INTO fleet_ships (fleet_id, ship_id, position, slot) VALUES (?, ?, ?, ?)',
                [$fleetId, $assignment['ship_id'], $assignment['position'], $assignment['slot']]
            );
        }
    }
}
