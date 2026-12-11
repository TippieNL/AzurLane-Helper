<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination;
use App\Core\QueryFilter;
use App\Models\Equipment;
use App\Models\GameData;

/**
 * Persistence for the equipment inventory.
 */
final class EquipmentRepository extends BaseRepository
{
    private const FROM = ' FROM equipment e LEFT JOIN ('
        . 'SELECT equipment_id, COUNT(*) AS equipped_count FROM ship_equipment GROUP BY equipment_id'
        . ') u ON u.equipment_id = e.id';
    private const SELECT = 'SELECT e.*, COALESCE(u.equipped_count, 0) AS equipped_count' . self::FROM;

    /**
     * @return array<string, string>
     */
    public static function sortColumns(): array
    {
        return [
            'name' => 'e.name',
            'type' => 'e.equipment_type',
            'category' => 'e.category',
            'rarity' => GameData::raritySortSql('e.rarity'),
            'enhancement_level' => 'e.enhancement_level',
            'quantity' => 'e.quantity',
            'created_at' => 'e.created_at',
            'updated_at' => 'e.updated_at',
            'id' => 'e.id',
        ];
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function search(QueryFilter $filter, string $sort, string $order, Pagination $page): array
    {
        $total = (int) $this->db->fetchValue('SELECT COUNT(*)' . self::FROM . $filter->sql(), $filter->params());
        $orderBy = self::sortColumns()[$sort] ?? 'e.name';
        $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';

        $rows = $this->db->fetchAll(
            self::SELECT . $filter->sql() . " ORDER BY {$orderBy} {$direction}, e.id ASC LIMIT ? OFFSET ?",
            array_merge($filter->params(), [$page->perPage, $page->offset()])
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE e.id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByNameAndLevel(string $name, int $enhancementLevel): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE e.name = ? AND e.enhancement_level = ?', [$name, $enhancementLevel]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByGameIdAndLevel(int $gameId, int $enhancementLevel): ?array
    {
        return $this->db->fetchOne(self::SELECT . ' WHERE e.game_id = ? AND e.enhancement_level = ?', [$gameId, $enhancementLevel]);
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>> keyed by id
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE e.id IN (' . self::placeholders($ids) . ')', array_values($ids));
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
        return $this->db->fetchAll(self::SELECT . ' ORDER BY e.name ASC, e.enhancement_level ASC');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        return $this->insertRow('equipment', $data, Equipment::WRITABLE);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $this->updateRow('equipment', $id, $data, Equipment::WRITABLE);
    }

    public function delete(int $id): bool
    {
        return $this->db->execute('DELETE FROM equipment WHERE id = ?', [$id]) > 0;
    }

    public function deleteAll(): int
    {
        return $this->db->execute('DELETE FROM equipment');
    }

    public function count(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM equipment');
    }

    public function equippedCount(int $id): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ship_equipment WHERE equipment_id = ?', [$id]);
    }

    /**
     * Ships that have this equipment stack equipped.
     *
     * @return array<int, array<string, mixed>>
     */
    public function equippedOn(int $id): array
    {
        $rows = $this->db->fetchAll(
            'SELECT s.id, s.name, s.ship_type, se.slot FROM ship_equipment se JOIN ships s ON s.id = se.ship_id'
            . ' WHERE se.equipment_id = ? ORDER BY s.name, se.slot',
            [$id]
        );
        return array_map(static fn (array $r): array => [
            'ship_id' => (int) $r['id'],
            'ship_name' => (string) $r['name'],
            'ship_type' => (string) $r['ship_type'],
            'slot' => (int) $r['slot'],
        ], $rows);
    }
}
