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
use App\Models\GameData;
use App\Models\Ship;
use App\Repositories\EquipmentRepository;
use App\Repositories\ReferenceShipRepository;
use App\Repositories\ShipRepository;
use PDOException;

/**
 * Business rules for the personal ship collection.
 *
 * - Ships are identified against the reference catalogue (by game_id or exact
 *   name); missing rarity/faction/type are filled from it.
 * - Game rules are enforced where they are certain (affinity above 100
 *   requires an oath; retrofit only for ships that have one).
 * - Loadouts may not use more copies of an equipment stack than are owned.
 */
final class ShipService
{
    private const BOOL_FIELDS = ['retrofitted', 'oathed', 'owned'];

    private Database $db;
    private ShipRepository $ships;
    private EquipmentRepository $equipment;
    private ReferenceShipRepository $reference;

    public function __construct(
        Database $db,
        ShipRepository $ships,
        EquipmentRepository $equipment,
        ReferenceShipRepository $reference
    ) {
        $this->db = $db;
        $this->ships = $ships;
        $this->equipment = $equipment;
        $this->reference = $reference;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $query, Pagination $page): array
    {
        $params = Validator::validate($query, [
            'search' => Rule::string(1, 100),
            'faction' => Rule::string(1, 500),
            'rarity' => Rule::string(1, 200),
            'ship_type' => Rule::string(1, 300),
            'owned' => Rule::bool(),
            'retrofitted' => Rule::bool(),
            'oathed' => Rule::bool(),
            'identified' => Rule::bool(),
            'game_id' => Rule::int(1),
            'min_level' => Rule::int(1, GameData::MAX_SHIP_LEVEL),
            'max_level' => Rule::int(1, GameData::MAX_SHIP_LEVEL),
            'limit_break' => Rule::int(0, GameData::MAX_LIMIT_BREAK),
            'updated_since' => Rule::string(1, 40)->check(static fn (string $v): ?string => strtotime($v) === false ? 'must be an ISO-8601 date/time' : null),
            'sort' => Rule::enum(array_keys(ShipRepository::sortColumns())),
            'order' => Rule::enum(['asc', 'desc'])->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
        ], true);

        $filter = new QueryFilter();
        if (isset($params['search'])) {
            $filter->whereContains(['s.name', 's.notes'], (string) $params['search']);
        }
        if (isset($params['faction'])) {
            $filter->whereIn('s.faction', array_map(
                static fn (string $f): string => (string) GameData::normalizeFaction($f),
                self::splitList((string) $params['faction'])
            ));
        }
        if (isset($params['rarity'])) {
            $filter->whereIn('s.rarity', $this->normalizeList('rarity', (string) $params['rarity'], static fn ($v) => GameData::normalizeRarity($v)));
        }
        if (isset($params['ship_type'])) {
            $hullTypes = $this->reference->hullTypes();
            $filter->whereIn('s.ship_type', $this->normalizeList('ship_type', (string) $params['ship_type'], static fn ($v) => GameData::normalizeShipType($v, $hullTypes)));
        }
        foreach (['owned', 'retrofitted', 'oathed'] as $flag) {
            if (isset($params[$flag])) {
                $filter->where("s.{$flag} = ?", $params[$flag] ? 1 : 0);
            }
        }
        if (isset($params['identified'])) {
            $filter->where($params['identified'] ? 's.game_id IS NOT NULL' : 's.game_id IS NULL');
        }
        if (isset($params['game_id'])) {
            $filter->where('s.game_id = ?', $params['game_id']);
        }
        if (isset($params['min_level'])) {
            $filter->where('s.level >= ?', $params['min_level']);
        }
        if (isset($params['max_level'])) {
            $filter->where('s.level <= ?', $params['max_level']);
        }
        if (isset($params['limit_break'])) {
            $filter->where('s.limit_break = ?', $params['limit_break']);
        }
        if (isset($params['updated_since'])) {
            $filter->where('s.updated_at >= ?', gmdate('Y-m-d H:i:s', (int) strtotime((string) $params['updated_since'])));
        }

        $sort = (string) ($params['sort'] ?? 'name');
        $order = (string) ($params['order'] ?? 'asc');
        $result = $this->ships->search($filter, $sort, $order, $page);

        $applied = $params;
        unset($applied['sort'], $applied['order']);
        return [
            'items' => array_map(static fn (array $row): array => Ship::fromRow($row)->toArray(), $result['rows']),
            'meta' => [
                'pagination' => $page->meta($result['total']),
                'filters' => (object) $applied,
                'sort' => ['by' => $sort, 'order' => $order],
            ],
        ];
    }

    /**
     * Full ship record: personal data, equipment loadout, fleets and the
     * separate reference block.
     *
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        $row = $this->ships->find($id);
        if ($row === null) {
            throw new NotFoundException('Ship not found.');
        }
        $ship = Ship::fromRow($row);
        $ship->equipment = $this->ships->loadouts([$id])[$id] ?? [];
        $ship->fleets = $this->ships->fleetsOf($id);
        if ($ship->gameId !== null) {
            $ref = $this->reference->find($ship->gameId);
            $ship->reference = $ref === null ? null : ReferenceService::presentDetail($ref);
        }
        return $ship->toArray();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $data = $this->prepare($input, null);
        $loadout = array_key_exists('equipment', $input) ? $this->validateLoadoutInput($input['equipment']) : null;

        $id = $this->db->transaction(function () use ($data, $loadout): int {
            $id = $this->insert($data);
            if ($loadout !== null) {
                $this->applyLoadout($id, $loadout);
            }
            return $id;
        });
        return $this->get($id);
    }

    /**
     * Partial update: omitted fields keep their current value.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $id, array $input): array
    {
        $existing = $this->ships->find($id);
        if ($existing === null) {
            throw new NotFoundException('Ship not found.');
        }
        $data = $this->prepare($input, $existing);
        $loadout = array_key_exists('equipment', $input) ? $this->validateLoadoutInput($input['equipment']) : null;

        $this->db->transaction(function () use ($id, $data, $loadout): void {
            $this->save($id, $data);
            if ($loadout !== null) {
                $this->applyLoadout($id, $loadout);
            }
        });
        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $id): array
    {
        $row = $this->ships->find($id);
        if ($row === null) {
            throw new NotFoundException('Ship not found.');
        }
        $this->ships->delete($id);
        return ['id' => $id, 'name' => (string) $row['name'], 'deleted' => true];
    }

    /**
     * Validates and normalises ship input, resolving it against reference
     * data. With $existing (an update) the input is partial.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed> column => value, ready for the repository
     * @throws ValidationException
     */
    public function prepare(array $input, ?array $existing): array
    {
        $partial = $existing !== null;
        $data = Validator::validate($input, $this->rules(), $partial);
        $errors = [];

        // --- Identify the ship in the reference catalogue -------------------
        $ref = null;
        $referenceLoaded = $this->reference->count() > 0;
        if (array_key_exists('game_id', $data) && $data['game_id'] !== null) {
            $ref = $this->reference->find((int) $data['game_id']);
            if ($ref === null && $referenceLoaded) {
                $errors['game_id'][] = 'does not match any ship in the reference data';
            }
        } elseif (!array_key_exists('game_id', $data) || $existing === null) {
            $gameId = $existing['game_id'] ?? null;
            if ($gameId !== null) {
                $ref = $this->reference->find((int) $gameId);
            } elseif (isset($data['name'])) {
                $matches = $this->matchReferenceByName((string) $data['name'], $data);
                if (count($matches) === 1) {
                    $ref = $matches[0];
                    $data['game_id'] = (int) $ref['game_id'];
                    // The match is case/accent-insensitive: store the canonical spelling.
                    $data['name'] = (string) $ref['name_en'];
                } elseif (count($matches) > 1 && !$partial
                    && (!isset($data['rarity']) || !isset($data['faction']) || !isset($data['ship_type']))) {
                    $errors['name'][] = sprintf(
                        'matches several reference ships (%s); add game_id, faction or ship_type',
                        implode(', ', array_map(static fn (array $r): string => sprintf('%d: %s %s', $r['game_id'], $r['faction'], $r['hull_type']), $matches))
                    );
                }
            }
        }

        // --- Fill blanks from reference data (creation only) ----------------
        if (!$partial) {
            if ($ref !== null) {
                $data['name'] = $data['name'] ?? (string) $ref['name_en'];
                $data['rarity'] = $data['rarity'] ?? GameData::normalizeRarity((string) $ref['rarity']);
                $data['faction'] = $data['faction'] ?? (string) $ref['faction'];
                if (!isset($data['ship_type'])) {
                    $retrofitType = $ref['retrofit_hull_type'] ?? null;
                    $data['ship_type'] = (!empty($data['retrofitted']) && $retrofitType) ? (string) $retrofitType : (string) $ref['hull_type'];
                }
                if (!array_key_exists('stars', $input) && $ref['stars'] !== null) {
                    $data['stars'] = max(1, min(GameData::MAX_STARS, (int) $ref['stars']));
                }
            }
            foreach (['name', 'rarity', 'faction', 'ship_type'] as $field) {
                if (!isset($data[$field]) || $data[$field] === '') {
                    $errors[$field][] = $ref === null && $field !== 'name'
                        ? 'is required (or give a name/game_id that matches the reference data)'
                        : 'is required';
                }
            }
        }

        // --- Cross-field game rules on the resulting record -----------------
        $effective = array_merge($existing === null ? [] : self::normalizeRow($existing), $data);
        if (!array_key_exists('oathed', $input) && ($effective['affinity'] ?? 0) > 100) {
            // Affinity above 100 is only possible after an oath.
            $data['oathed'] = true;
            $effective['oathed'] = true;
        }
        if (($effective['affinity'] ?? 0) > 100 && empty($effective['oathed'])) {
            $errors['affinity'][] = 'can only exceed 100 for oathed ships';
        }
        if (!empty($effective['oathed']) && ($effective['affinity'] ?? 0) < 100) {
            $errors['oathed'][] = 'requires an affinity of at least 100';
        }
        if (!empty($effective['retrofitted']) && $ref !== null && !(bool) $ref['has_retrofit']) {
            $errors['retrofitted'][] = 'this ship has no retrofit according to the reference data';
        }
        // Fleets and loadouts only hold owned ships: un-owning a ship must not
        // leave it in a fleet or keep its equipment counted as in use.
        if ($existing !== null && (bool) $existing['owned'] && ($data['owned'] ?? true) === false) {
            $fleets = $this->ships->fleetsOf((int) $existing['id']);
            if ($fleets !== []) {
                $errors['owned'][] = sprintf(
                    'the ship is in fleet(s) %s; remove it from those fleets first',
                    implode(', ', array_map(static fn (array $f): string => '"' . $f['name'] . '"', $fleets))
                );
            }
            $clearsLoadout = array_key_exists('equipment', $input) && $input['equipment'] === [];
            if (!$clearsLoadout && ($this->ships->loadouts([(int) $existing['id']])[(int) $existing['id']] ?? []) !== []) {
                $errors['owned'][] = 'the ship still has equipment; unequip it first (or send "equipment": [] in the same request)';
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $data;
    }

    /**
     * Reference ships with this exact name, narrowed by faction/ship type
     * when the name alone is ambiguous.
     *
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    private function matchReferenceByName(string $name, array $data): array
    {
        $matches = $this->reference->findAllByName($name);
        if (count($matches) <= 1) {
            return $matches;
        }
        foreach (['faction' => 'faction', 'ship_type' => 'hull_type'] as $field => $column) {
            if (!isset($data[$field])) {
                continue;
            }
            $narrowed = array_values(array_filter(
                $matches,
                static fn (array $r): bool => strcasecmp((string) $r[$column], (string) $data[$field]) === 0
                    || ($column === 'hull_type' && strcasecmp((string) ($r['retrofit_hull_type'] ?? ''), (string) $data[$field]) === 0)
            ));
            if ($narrowed !== []) {
                $matches = $narrowed;
            }
        }
        return $matches;
    }

    /**
     * Inserts a prepared record, turning duplicate keys into 409 Conflict.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        try {
            return $this->ships->create($data);
        } catch (PDOException $e) {
            throw $this->conflict($e, $data);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(int $id, array $data): void
    {
        try {
            $this->ships->update($id, $data);
        } catch (PDOException $e) {
            throw $this->conflict($e, $data);
        }
    }

    /**
     * Fields that would change if $data were written over $existing.
     *
     * @param array<string, mixed> $existing raw DB row
     * @param array<string, mixed> $data prepared data
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public function changes(array $existing, array $data): array
    {
        $current = self::normalizeRow($existing);
        $changes = [];
        foreach ($data as $field => $value) {
            if (!in_array($field, Ship::WRITABLE, true) || $field === 'source') {
                continue;
            }
            $old = $current[$field] ?? null;
            if (is_float($value) || is_float($old)) {
                $same = $old !== null && $value !== null && abs((float) $old - (float) $value) < 0.00005;
            } else {
                $same = $old === $value;
            }
            if (!$same) {
                $changes[$field] = ['from' => $old, 'to' => $value];
            }
        }
        return $changes;
    }

    /**
     * Validates a loadout payload: [{"slot": 1, "equipment_id": 5}, ...].
     *
     * @return array<int, int> slot => equipment id
     */
    public function validateLoadoutInput(mixed $items): array
    {
        if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            throw new ValidationException(['equipment' => ['must be a list of {slot, equipment_id} objects']]);
        }
        $slots = [];
        $errors = [];
        foreach ($items as $index => $item) {
            try {
                $entry = Validator::validate(is_array($item) ? $item : [], [
                    'slot' => Rule::int(1, GameData::MAX_EQUIPMENT_SLOT)->required(),
                    'equipment_id' => Rule::int(1)->required(),
                ]);
            } catch (ValidationException $e) {
                foreach ($e->getErrors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $errors["equipment.{$index}.{$field}"][] = $message;
                    }
                }
                continue;
            }
            if (isset($slots[$entry['slot']])) {
                $errors["equipment.{$index}.slot"][] = 'is used more than once';
                continue;
            }
            $slots[(int) $entry['slot']] = (int) $entry['equipment_id'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        ksort($slots);
        return $slots;
    }

    /**
     * Replaces a ship's loadout after checking that every equipment stack
     * exists and has enough unequipped copies.
     *
     * @param array<int, int> $slots slot => equipment id
     */
    public function applyLoadout(int $shipId, array $slots): void
    {
        $ids = array_values(array_unique($slots));
        $stacks = $this->equipment->findMany($ids);
        $usage = $this->ships->equipmentUsage($ids, $shipId);
        $wanted = array_count_values($slots);

        $errors = [];
        if ($slots !== []) {
            $ship = $this->ships->find($shipId);
            if ($ship !== null && !(bool) $ship['owned']) {
                $errors['equipment'][] = 'only owned ships can have equipment';
            }
        }
        foreach ($slots as $slot => $equipmentId) {
            if (!isset($stacks[$equipmentId])) {
                $errors["equipment.slot_{$slot}"][] = sprintf('equipment %d does not exist', $equipmentId);
            }
        }
        foreach ($wanted as $equipmentId => $count) {
            if (!isset($stacks[$equipmentId])) {
                continue;
            }
            $available = (int) $stacks[$equipmentId]['quantity'] - ($usage[$equipmentId] ?? 0);
            if ($count > $available) {
                $errors['equipment'][] = sprintf(
                    '"%s" +%d: %d needed but only %d of %d unequipped',
                    $stacks[$equipmentId]['name'],
                    $stacks[$equipmentId]['enhancement_level'],
                    $count,
                    max(0, $available),
                    (int) $stacks[$equipmentId]['quantity']
                );
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, 'The equipment loadout is invalid.');
        }

        $this->ships->replaceLoadout($shipId, $slots);
        $this->ships->touch($shipId);
    }

    /**
     * @return array<string, Rule>
     */
    private function rules(): array
    {
        $hullTypes = $this->reference->hullTypes();
        $shipTypes = array_values(array_unique(array_merge(array_keys(GameData::SHIP_TYPES), $hullTypes)));

        return [
            'game_id' => Rule::int(1, 2147483647)->nullable(),
            'name' => Rule::string(1, 100),
            'rarity' => Rule::enum(GameData::SHIP_RARITIES)->normalize(static fn ($v) => GameData::normalizeRarity($v)),
            'faction' => Rule::string(1, 60)->normalize(static fn ($v) => GameData::normalizeFaction($v)),
            'ship_type' => Rule::enum($shipTypes)->normalize(static fn ($v) => GameData::normalizeShipType($v, $hullTypes)),
            'level' => Rule::int(1, GameData::MAX_SHIP_LEVEL)->default(1),
            'experience' => Rule::int(0, 2147483647)->default(0),
            'stars' => Rule::int(1, GameData::MAX_STARS)->default(1),
            'limit_break' => Rule::int(0, GameData::MAX_LIMIT_BREAK)->default(0),
            'retrofitted' => Rule::bool()->default(false),
            'affinity' => Rule::int(0, GameData::MAX_AFFINITY)->default(0),
            'oathed' => Rule::bool()->default(false),
            'owned' => Rule::bool()->default(true),
            'notes' => Rule::string(0, 500)->nullable(),
            'source' => Rule::enum(['manual', 'import', 'ocr'])->default('manual'),
            'ocr_confidence' => Rule::number(0, 1)->nullable(),
        ];
    }

    /**
     * DB row -> values comparable with prepared data (bools as bool, ints as int).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function normalizeRow(array $row): array
    {
        $normalized = [];
        foreach (Ship::WRITABLE as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }
            $value = $row[$column];
            if (in_array($column, self::BOOL_FIELDS, true)) {
                $value = (bool) $value;
            } elseif ($column === 'ocr_confidence') {
                $value = $value === null ? null : (float) $value;
            } elseif (in_array($column, ['game_id', 'level', 'experience', 'stars', 'limit_break', 'affinity'], true)) {
                $value = $value === null ? null : (int) $value;
            }
            $normalized[$column] = $value;
        }
        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    public static function splitList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @return array<int, string>
     */
    private function normalizeList(string $field, string $value, callable $normalizer): array
    {
        $result = [];
        foreach (self::splitList($value) as $item) {
            $normalized = $normalizer($item);
            if ($normalized === null) {
                throw new ValidationException([$field => [sprintf('"%s" is not a recognised value', $item)]], 'Invalid filter.');
            }
            $result[] = $normalized;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function conflict(PDOException $e, array $data): \Throwable
    {
        if (!Database::isDuplicateKey($e)) {
            return $e;
        }
        $message = $e->getMessage();
        if (str_contains($message, 'uq_ships_game_id')) {
            return new ConflictException('Another ship is already linked to this game_id.', ['game_id' => $data['game_id'] ?? null]);
        }
        return new ConflictException('A ship with this name already exists.', ['name' => $data['name'] ?? null]);
    }
}
