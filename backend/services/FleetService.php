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
use App\Models\Fleet;
use App\Models\GameData;
use App\Repositories\FleetRepository;
use App\Repositories\ShipRepository;
use PDOException;

/**
 * Fleet management with composition rules:
 *   surface fleet   -> up to 3 main + 3 vanguard ships, formation required
 *   submarine fleet -> up to 3 submarines, no formation
 * Ship hull types must fit the position they are assigned to (main/vanguard/
 * submarine); hull types whose position varies per ship are not restricted.
 */
final class FleetService
{
    private Database $db;
    private FleetRepository $fleets;
    private ShipRepository $ships;

    public function __construct(Database $db, FleetRepository $fleets, ShipRepository $ships)
    {
        $this->db = $db;
        $this->fleets = $fleets;
        $this->ships = $ships;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $query, Pagination $page): array
    {
        $params = Validator::validate($query, [
            'search' => Rule::string(1, 100),
            'fleet_type' => Rule::enum(GameData::FLEET_TYPES)->normalize(static fn ($v) => GameData::normalizeEnumValue($v)),
            'purpose' => Rule::enum(GameData::FLEET_PURPOSES)->normalize(static fn ($v) => GameData::normalizeEnumValue($v)),
            'sort' => Rule::enum(array_keys(FleetRepository::sortColumns())),
            'order' => Rule::enum(['asc', 'desc'])->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
        ], true);

        $filter = new QueryFilter();
        if (isset($params['search'])) {
            $filter->whereContains(['f.name', 'f.notes'], (string) $params['search']);
        }
        if (isset($params['fleet_type'])) {
            $filter->where('f.fleet_type = ?', $params['fleet_type']);
        }
        if (isset($params['purpose'])) {
            $filter->where('f.purpose = ?', $params['purpose']);
        }

        $sort = (string) ($params['sort'] ?? 'name');
        $order = (string) ($params['order'] ?? 'asc');
        $result = $this->fleets->search($filter, $sort, $order, $page);
        $assignments = $this->fleets->assignments(array_map(static fn (array $r): int => (int) $r['id'], $result['rows']));

        $items = [];
        foreach ($result['rows'] as $row) {
            $items[] = $this->present($row, $assignments[(int) $row['id']] ?? []);
        }

        $applied = $params;
        unset($applied['sort'], $applied['order']);
        return [
            'items' => $items,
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
        $row = $this->fleets->find($id);
        if ($row === null) {
            throw new NotFoundException('Fleet not found.');
        }
        return $this->present($row, $this->fleets->assignments([$id])[$id] ?? []);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        [$data, $assignments] = $this->prepare($input, null);
        $id = $this->db->transaction(function () use ($data, $assignments): int {
            $id = $this->insert($data);
            $this->fleets->replaceAssignments($id, $assignments ?? []);
            return $id;
        });
        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $id, array $input): array
    {
        $existing = $this->fleets->find($id);
        if ($existing === null) {
            throw new NotFoundException('Fleet not found.');
        }
        [$data, $assignments] = $this->prepare($input, $existing);
        $this->db->transaction(function () use ($id, $data, $assignments): void {
            $this->save($id, $data);
            if ($assignments !== null) {
                $this->fleets->replaceAssignments($id, $assignments);
                $this->fleets->touch($id);
            }
        });
        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $id): array
    {
        $row = $this->fleets->find($id);
        if ($row === null) {
            throw new NotFoundException('Fleet not found.');
        }
        $this->fleets->delete($id);
        return ['id' => $id, 'name' => (string) $row['name'], 'deleted' => true];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     * @return array{0: array<string, mixed>, 1: array<int, array{ship_id: int, position: string, slot: int}>|null}
     */
    public function prepare(array $input, ?array $existing): array
    {
        $partial = $existing !== null;
        $enum = static fn ($v) => GameData::normalizeEnumValue($v);
        $data = Validator::validate($input, [
            'name' => $partial ? Rule::string(1, 60) : Rule::string(1, 60)->required(),
            'fleet_type' => Rule::enum(GameData::FLEET_TYPES)->default('surface')->normalize($enum),
            'purpose' => Rule::enum(GameData::FLEET_PURPOSES)->default('general')->normalize($enum),
            'formation' => Rule::enum(GameData::FORMATIONS)->nullable()->normalize($enum),
            'notes' => Rule::string(0, 500)->nullable(),
        ], $partial);

        $fleetType = (string) ($data['fleet_type'] ?? $existing['fleet_type'] ?? 'surface');
        $formationProvided = array_key_exists('formation', $data);
        $formation = $formationProvided ? $data['formation'] : ($existing['formation'] ?? null);

        $errors = [];
        if ($fleetType === 'submarine') {
            if ($formationProvided && $formation !== null) {
                $errors['formation'][] = 'is not used by submarine fleets';
            }
            $data['formation'] = null;
        } elseif ($formation === null) {
            // Surface fleets always have a formation; line ahead is the game default.
            $data['formation'] = 'line_ahead';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $assignments = null;
        if (array_key_exists('ships', $input)) {
            $assignments = $this->validateAssignments($fleetType, $input['ships']);
        } elseif ($existing !== null && $fleetType !== $existing['fleet_type']) {
            // Changing the fleet type must keep existing assignments valid.
            $current = array_map(static fn (array $r): array => [
                'ship_id' => (int) $r['ship_id'],
                'position' => (string) $r['position'],
                'slot' => (int) $r['slot'],
            ], $this->fleets->assignments([(int) $existing['id']])[(int) $existing['id']] ?? []);
            $this->validateAssignments($fleetType, $current);
        }

        return [$data, $assignments];
    }

    /**
     * @return array<int, array{ship_id: int, position: string, slot: int}>
     */
    public function validateAssignments(string $fleetType, mixed $items): array
    {
        $maxShips = array_sum(GameData::POSITION_CAPACITY);
        if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
            throw new ValidationException(['ships' => ['must be a list of {ship_id, position, slot} objects']]);
        }
        if (count($items) > $maxShips) {
            throw new ValidationException(['ships' => [sprintf('must contain at most %d ships', $maxShips)]]);
        }

        $allowedPositions = GameData::FLEET_TYPE_POSITIONS[$fleetType] ?? [];
        $errors = [];
        $entries = [];
        foreach ($items as $index => $item) {
            try {
                $entries[$index] = Validator::validate(is_array($item) ? $item : [], [
                    'ship_id' => Rule::int(1)->required(),
                    'position' => Rule::enum(GameData::FLEET_POSITIONS)->required()
                        ->normalize(static fn ($v) => is_string($v) ? strtolower(trim($v)) : null),
                    'slot' => Rule::int(1, 3),
                ]);
            } catch (ValidationException $e) {
                foreach ($e->getErrors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $errors["ships.{$index}.{$field}"][] = $message;
                    }
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, 'The fleet ship assignments are invalid.');
        }

        $ships = $this->ships->findMany(array_values(array_unique(array_map(static fn (array $e): int => (int) $e['ship_id'], $entries))));
        $usedSlots = [];
        $usedShips = [];
        $result = [];

        // Explicit slots first, so auto-numbered entries fill the gaps.
        uasort($entries, static fn (array $a, array $b): int => isset($a['slot']) === isset($b['slot']) ? 0 : (isset($a['slot']) ? -1 : 1));

        foreach ($entries as $index => $entry) {
            $prefix = "ships.{$index}";
            $shipId = (int) $entry['ship_id'];
            $position = (string) $entry['position'];

            if (!in_array($position, $allowedPositions, true)) {
                $errors["{$prefix}.position"][] = sprintf('"%s" is not available in a %s fleet (allowed: %s)', $position, $fleetType, implode(', ', $allowedPositions));
                continue;
            }
            $ship = $ships[$shipId] ?? null;
            if ($ship === null) {
                $errors["{$prefix}.ship_id"][] = sprintf('ship %d does not exist', $shipId);
                continue;
            }
            if (!(bool) $ship['owned']) {
                $errors["{$prefix}.ship_id"][] = sprintf('"%s" is not marked as owned', $ship['name']);
                continue;
            }
            if (isset($usedShips[$shipId])) {
                $errors["{$prefix}.ship_id"][] = sprintf('"%s" is assigned more than once', $ship['name']);
                continue;
            }
            $required = GameData::positionForShipType((string) $ship['ship_type']);
            if ($required !== 'any' && $required !== $position) {
                $errors["{$prefix}.position"][] = sprintf('"%s" (%s) belongs in the %s position', $ship['name'], $ship['ship_type'], $required);
                continue;
            }

            $slot = $entry['slot'] ?? null;
            if ($slot === null) {
                for ($candidate = 1; $candidate <= GameData::POSITION_CAPACITY[$position]; $candidate++) {
                    if (!isset($usedSlots[$position][$candidate])) {
                        $slot = $candidate;
                        break;
                    }
                }
                if ($slot === null) {
                    $errors["{$prefix}.position"][] = sprintf('the %s position is full (max %d ships)', $position, GameData::POSITION_CAPACITY[$position]);
                    continue;
                }
            } elseif (isset($usedSlots[$position][$slot])) {
                $errors["{$prefix}.slot"][] = sprintf('%s slot %d is already taken', $position, $slot);
                continue;
            }

            $usedSlots[$position][$slot] = true;
            $usedShips[$shipId] = true;
            $result[] = ['ship_id' => $shipId, 'position' => $position, 'slot' => (int) $slot];
        }

        if ($errors !== []) {
            ksort($errors);
            throw new ValidationException($errors, 'The fleet ship assignments are invalid.');
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        try {
            return $this->fleets->create($data);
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
            $this->fleets->update($id, $data);
        } catch (PDOException $e) {
            throw $this->conflict($e);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>> $assignmentRows
     * @return array<string, mixed>
     */
    private function present(array $row, array $assignmentRows): array
    {
        $fleet = Fleet::fromRow($row);
        $fleet->ships = array_map([Fleet::class, 'assignmentFromRow'], $assignmentRows);
        return $fleet->toArray();
    }

    private function conflict(PDOException $e): \Throwable
    {
        return Database::isDuplicateKey($e) ? new ConflictException('A fleet with this name already exists.') : $e;
    }
}
