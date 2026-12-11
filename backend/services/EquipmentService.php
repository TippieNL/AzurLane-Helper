<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Pagination;
use App\Core\QueryFilter;
use App\Core\Rule;
use App\Core\Validator;
use App\Models\Equipment;
use App\Models\GameData;
use App\Repositories\EquipmentRepository;
use PDOException;

/**
 * Business rules for the equipment inventory.
 *
 * A stack is unique per (name, enhancement level). The category is derived
 * from the equipment type, and quantity may never drop below the number of
 * copies currently equipped on ships.
 */
final class EquipmentService
{
    private Database $db;
    private EquipmentRepository $equipment;

    public function __construct(Database $db, EquipmentRepository $equipment)
    {
        $this->db = $db;
        $this->equipment = $equipment;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $query, Pagination $page): array
    {
        $params = Validator::validate($query, [
            'search' => Rule::string(1, 100),
            'category' => Rule::string(1, 100),
            'type' => Rule::string(1, 300),
            'rarity' => Rule::string(1, 200),
            'min_enhancement' => Rule::int(0, GameData::MAX_ENHANCEMENT),
            'max_enhancement' => Rule::int(0, GameData::MAX_ENHANCEMENT),
            'equipped' => Rule::bool(),
            'available' => Rule::bool(),
            'game_id' => Rule::int(1),
            'updated_since' => Rule::string(1, 40)->check(static fn (string $v): ?string => strtotime($v) === false ? 'must be an ISO-8601 date/time' : null),
            'sort' => Rule::enum(array_keys(EquipmentRepository::sortColumns())),
            'order' => Rule::enum(['asc', 'desc'])->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
        ], true);

        $filter = new QueryFilter();
        if (isset($params['search'])) {
            $filter->whereContains(['e.name', 'e.notes'], (string) $params['search']);
        }
        if (isset($params['category'])) {
            $categories = array_map('strtolower', ShipService::splitList((string) $params['category']));
            foreach ($categories as $category) {
                if (!in_array($category, GameData::EQUIPMENT_CATEGORIES, true)) {
                    throw new ValidationException(['category' => ['must be one of: ' . implode(', ', GameData::EQUIPMENT_CATEGORIES)]], 'Invalid filter.');
                }
            }
            $filter->whereIn('e.category', $categories);
        }
        if (isset($params['type'])) {
            $filter->whereIn('e.equipment_type', array_map(
                static fn (string $t): string => (string) GameData::normalizeEquipmentType($t),
                ShipService::splitList((string) $params['type'])
            ));
        }
        if (isset($params['rarity'])) {
            $rarities = [];
            foreach (ShipService::splitList((string) $params['rarity']) as $value) {
                $rarity = GameData::normalizeRarity($value, true);
                if ($rarity === null) {
                    throw new ValidationException(['rarity' => [sprintf('"%s" is not a recognised value', $value)]], 'Invalid filter.');
                }
                $rarities[] = $rarity;
            }
            $filter->whereIn('e.rarity', $rarities);
        }
        if (isset($params['min_enhancement'])) {
            $filter->where('e.enhancement_level >= ?', $params['min_enhancement']);
        }
        if (isset($params['max_enhancement'])) {
            $filter->where('e.enhancement_level <= ?', $params['max_enhancement']);
        }
        if (isset($params['equipped'])) {
            $filter->where($params['equipped'] ? 'COALESCE(u.equipped_count, 0) > 0' : 'COALESCE(u.equipped_count, 0) = 0');
        }
        if (isset($params['available'])) {
            $filter->where($params['available'] ? 'e.quantity > COALESCE(u.equipped_count, 0)' : 'e.quantity <= COALESCE(u.equipped_count, 0)');
        }
        if (isset($params['game_id'])) {
            $filter->where('e.game_id = ?', $params['game_id']);
        }
        if (isset($params['updated_since'])) {
            $filter->where('e.updated_at >= ?', gmdate('Y-m-d H:i:s', (int) strtotime((string) $params['updated_since'])));
        }

        $sort = (string) ($params['sort'] ?? 'name');
        $order = (string) ($params['order'] ?? 'asc');
        $result = $this->equipment->search($filter, $sort, $order, $page);

        $applied = $params;
        unset($applied['sort'], $applied['order']);
        return [
            'items' => array_map(static fn (array $row): array => Equipment::fromRow($row)->toArray(), $result['rows']),
            'meta' => [
                'pagination' => $page->meta($result['total']),
                'filters' => (object) $applied,
                'sort' => ['by' => $sort, 'order' => $order],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        $row = $this->equipment->find($id);
        if ($row === null) {
            throw new NotFoundException('Equipment not found.');
        }
        $item = Equipment::fromRow($row);
        $item->equippedOn = $this->equipment->equippedOn($id);
        return $item->toArray();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $data = $this->prepare($input, null);
        return $this->get($this->insert($data));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $id, array $input): array
    {
        $existing = $this->equipment->find($id);
        if ($existing === null) {
            throw new NotFoundException('Equipment not found.');
        }
        $data = $this->prepare($input, $existing);
        $this->db->transaction(function () use ($id, $data): void {
            $this->save($id, $data);
        });
        return $this->get($id);
    }

    /**
     * Deletes a stack; it is removed from every ship loadout (FK cascade).
     *
     * @return array<string, mixed>
     */
    public function delete(int $id): array
    {
        $row = $this->equipment->find($id);
        if ($row === null) {
            throw new NotFoundException('Equipment not found.');
        }
        $unequipped = $this->equipment->equippedOn($id);
        $this->equipment->delete($id);
        return ['id' => $id, 'name' => (string) $row['name'], 'deleted' => true, 'unequipped_from' => $unequipped];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    public function prepare(array $input, ?array $existing): array
    {
        if (!array_key_exists('type', $input) && array_key_exists('equipment_type', $input)) {
            $input['type'] = $input['equipment_type'];
        }
        $partial = $existing !== null;

        $data = Validator::validate($input, [
            'game_id' => Rule::int(1, 2147483647)->nullable(),
            'name' => $partial ? Rule::string(1, 120) : Rule::string(1, 120)->required(),
            'type' => $partial ? Rule::string(1, 40)->normalize(static fn ($v) => GameData::normalizeEquipmentType($v))
                : Rule::string(1, 40)->required()->normalize(static fn ($v) => GameData::normalizeEquipmentType($v)),
            'rarity' => ($partial ? Rule::enum(GameData::EQUIPMENT_RARITIES) : Rule::enum(GameData::EQUIPMENT_RARITIES)->required())
                ->normalize(static fn ($v) => GameData::normalizeRarity($v, true)),
            'enhancement_level' => Rule::int(0, GameData::MAX_ENHANCEMENT)->default(0),
            'quantity' => Rule::int(0, 100000)->default(1),
            'stats' => Rule::map()->nullable(),
            'notes' => Rule::string(0, 500)->nullable(),
            'source' => Rule::enum(['manual', 'import', 'ocr'])->default('manual'),
            'ocr_confidence' => Rule::number(0, 1)->nullable(),
        ], $partial);

        if (isset($data['type'])) {
            $data['equipment_type'] = $data['type'];
            $data['category'] = GameData::equipmentCategory((string) $data['type']);
            unset($data['type']);
        }
        if (array_key_exists('stats', $data) && $data['stats'] === []) {
            $data['stats'] = null;
        }

        if ($existing !== null && isset($data['quantity'])) {
            $equipped = $this->equipment->equippedCount((int) $existing['id']);
            if ($data['quantity'] < $equipped) {
                throw new ConflictException(sprintf(
                    'Quantity cannot be lower than the %d cop%s currently equipped. Unequip them first.',
                    $equipped,
                    $equipped === 1 ? 'y' : 'ies'
                ), ['equipped_count' => $equipped]);
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        try {
            return $this->equipment->create($data);
        } catch (PDOException $e) {
            throw $this->conflict($e);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(int $id, array $data): void
    {
        try {
            $this->equipment->update($id, $data);
        } catch (PDOException $e) {
            throw $this->conflict($e);
        }
    }

    /**
     * @param array<string, mixed> $existing raw DB row
     * @param array<string, mixed> $data prepared data
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function changes(array $existing, array $data): array
    {
        $current = [
            'game_id' => $existing['game_id'] === null ? null : (int) $existing['game_id'],
            'name' => (string) $existing['name'],
            'category' => (string) $existing['category'],
            'equipment_type' => (string) $existing['equipment_type'],
            'rarity' => (string) $existing['rarity'],
            'enhancement_level' => (int) $existing['enhancement_level'],
            'quantity' => (int) $existing['quantity'],
            'stats' => Equipment::decodeJson($existing['stats'] ?? null),
            'notes' => $existing['notes'] ?? null,
            'ocr_confidence' => $existing['ocr_confidence'] === null ? null : (float) $existing['ocr_confidence'],
        ];
        $changes = [];
        foreach ($data as $field => $value) {
            if (!array_key_exists($field, $current)) {
                continue;
            }
            $old = $current[$field];
            $same = is_float($value) || is_float($old)
                ? ($old !== null && $value !== null && abs((float) $old - (float) $value) < 0.00005)
                : $old == $value && gettype($old) === gettype($value);
            if (!$same) {
                $changes[$field] = ['from' => $old, 'to' => $value];
            }
        }
        return $changes;
    }

    private function conflict(PDOException $e): \Throwable
    {
        if (!Database::isDuplicateKey($e)) {
            return $e;
        }
        if (str_contains($e->getMessage(), 'uq_equipment_game_enhancement')) {
            return new ConflictException('Equipment with this game_id and enhancement level already exists.');
        }
        return new ConflictException('Equipment with this name and enhancement level already exists. Update its quantity instead.');
    }
}
