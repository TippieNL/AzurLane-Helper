<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\ValidationException;
use App\Core\Logger;
use App\Core\Rule;
use App\Core\Str;
use App\Core\Validator;
use App\Repositories\EquipmentRepository;
use App\Repositories\FleetRepository;
use App\Repositories\ImportHistoryRepository;
use App\Repositories\ShipRepository;
use App\Repositories\SyncHistoryRepository;
use App\Services\Import\CsvParser;
use App\Services\Import\ImportReport;
use App\Services\Import\RowMapper;
use Throwable;

/**
 * JSON/CSV import with preview, validation, identification, duplicate
 * detection and safe merging.
 *
 * Every import runs inside one database transaction. A preview (dry_run)
 * executes exactly the same code path and then rolls back, so the preview
 * report always matches what a real import would do.
 *
 * Options:
 *   dry_run          preview only, nothing is saved
 *   mode             merge (default) | replace (wipes ships, equipment, fleets first; needs confirm=replace)
 *   on_duplicate     update (default) | skip
 *   strict           abort the whole import if any row is invalid
 *   include_unowned  also create records for rows marked as not owned
 *                    (default: yes for this app's backup format, no for CSV
 *                    and other lists, which usually contain every ship)
 */
final class ImportService
{
    public const FORMAT = 'azurlane-companion';
    public const FORMAT_VERSION = 1;
    private const MAX_ROWS = 5000;

    private Database $db;
    private ShipService $shipService;
    private EquipmentService $equipmentService;
    private FleetService $fleetService;
    private ShipRepository $ships;
    private EquipmentRepository $equipment;
    private FleetRepository $fleets;
    private ImportHistoryRepository $history;
    private SyncHistoryRepository $sync;
    private CsvParser $csv;
    private Logger $logger;

    public function __construct(
        Database $db,
        ShipService $shipService,
        EquipmentService $equipmentService,
        FleetService $fleetService,
        ShipRepository $ships,
        EquipmentRepository $equipment,
        FleetRepository $fleets,
        ImportHistoryRepository $history,
        SyncHistoryRepository $sync,
        CsvParser $csv,
        Logger $logger
    ) {
        $this->db = $db;
        $this->shipService = $shipService;
        $this->equipmentService = $equipmentService;
        $this->fleetService = $fleetService;
        $this->ships = $ships;
        $this->equipment = $equipment;
        $this->fleets = $fleets;
        $this->history = $history;
        $this->sync = $sync;
        $this->csv = $csv;
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $query raw query parameters
     * @return array<string, mixed>
     */
    public static function options(array $query): array
    {
        $options = Validator::validate($query, [
            'dry_run' => Rule::bool()->default(false),
            'mode' => Rule::enum(['merge', 'replace'])->default('merge')->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
            'confirm' => Rule::string(0, 20)->nullable(),
            'on_duplicate' => Rule::enum(['update', 'skip'])->default('update')->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
            'strict' => Rule::bool()->default(false),
            // null = automatic: true for this app's own backup format, false otherwise.
            'include_unowned' => Rule::bool()->nullable(),
            'type' => Rule::enum(['ships', 'equipment'])->default('ships')->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
        ]);

        if ($options['mode'] === 'replace' && !$options['dry_run'] && ($options['confirm'] ?? null) !== 'replace') {
            throw new ValidationException(
                ['confirm' => ['must be "replace" to confirm deleting all ships, equipment and fleets before importing']],
                'Replace mode needs explicit confirmation.'
            );
        }
        return $options;
    }

    /**
     * @param array<string, mixed> $options from options() plus filename/token_id
     * @return array<string, mixed>
     */
    public function importJson(string $content, array $options): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (trim($content) === '') {
            throw new HttpException(422, 'empty_import', 'The import file is empty.');
        }
        try {
            $document = json_decode($content, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new HttpException(400, 'invalid_json', 'The import file is not valid JSON: ' . $e->getMessage());
        }
        if (!is_array($document)) {
            throw new HttpException(422, 'invalid_import', 'The import file must contain a JSON object or array.');
        }

        // Accept an API response envelope ({"success": true, "data": {...}}) as well.
        if (isset($document['success'], $document['data']) && is_array($document['data'])) {
            $document = $document['data'];
        }
        // A bare list is treated as a list of ships.
        if ($document !== [] && array_keys($document) === range(0, count($document) - 1)) {
            $document = ['ships' => $document];
        }

        if (isset($document['format']) && $document['format'] !== self::FORMAT) {
            throw new HttpException(422, 'unsupported_format', sprintf('Unsupported import format "%s".', (string) $document['format']));
        }
        if (isset($document['version']) && (int) $document['version'] > self::FORMAT_VERSION) {
            throw new HttpException(422, 'unsupported_version', sprintf('Import format version %d is newer than this server supports (%d).', (int) $document['version'], self::FORMAT_VERSION));
        }

        $sections = [];
        foreach (['equipment', 'ships', 'fleets'] as $section) {
            if (!array_key_exists($section, $document)) {
                continue;
            }
            $rows = $document[$section];
            if (!is_array($rows) || ($rows !== [] && array_keys($rows) !== range(0, count($rows) - 1))) {
                throw new HttpException(422, 'invalid_import', sprintf('"%s" must be a list.', $section));
            }
            $sections[$section] = $rows;
        }
        if ($sections === []) {
            throw new HttpException(422, 'invalid_import', 'Nothing to import: expected "ships", "equipment" and/or "fleets" lists.');
        }

        $mappedSections = [
            'equipment' => array_map(static fn ($r) => is_array($r) ? RowMapper::equipment($r) : $r, $sections['equipment'] ?? []),
            'ships' => array_map(static function ($r) {
                if (!is_array($r)) {
                    return $r;
                }
                $mapped = RowMapper::ship($r);
                if (array_key_exists('equipment', $r)) {
                    $mapped['equipment'] = $r['equipment'];
                }
                return $mapped;
            }, $sections['ships'] ?? []),
            'fleets' => $sections['fleets'] ?? [],
        ];

        // A native backup only contains ships the user chose to track, so its
        // not-owned entries are restored too. Third-party lists usually
        // contain every ship in the game, so those are skipped by default.
        $options['include_unowned'] ??= isset($document['format']);

        return $this->run($content, 'json', 'all', $mappedSections, array_keys($sections), 1, $options, []);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function importCsv(string $content, string $entity, array $options): array
    {
        $parsed = $this->csv->parse($content, self::MAX_ROWS);
        $warnings = [];
        $unknown = RowMapper::unknownColumns($parsed['headers'], $entity);
        if ($unknown !== []) {
            $warnings[] = 'Ignored columns: ' . implode(', ', $unknown);
        }

        $rows = array_map(
            static fn (array $r): array => $entity === 'equipment' ? RowMapper::equipment($r) : RowMapper::ship($r),
            $parsed['rows']
        );
        $sections = ['equipment' => [], 'ships' => [], 'fleets' => []];
        $sections[$entity] = $rows;
        $options['include_unowned'] ??= false;

        // Row numbers refer to CSV records; the header is record 1.
        return $this->run($content, 'csv', $entity, $sections, [$entity], 2, $options, $warnings);
    }

    /**
     * @param array{equipment: array<int, mixed>, ships: array<int, mixed>, fleets: array<int, mixed>} $sections
     * @param array<int, string> $entities
     * @param array<string, mixed> $options
     * @param array<int, string> $warnings
     * @return array<string, mixed>
     */
    private function run(
        string $content,
        string $format,
        string $entityType,
        array $sections,
        array $entities,
        int $firstRow,
        array $options,
        array $warnings
    ): array {
        $rowCount = count($sections['equipment']) + count($sections['ships']) + count($sections['fleets']);
        if ($rowCount > self::MAX_ROWS) {
            throw new HttpException(422, 'too_many_rows', sprintf('An import may contain at most %d rows.', self::MAX_ROWS));
        }

        $started = microtime(true);
        $dryRun = (bool) $options['dry_run'];
        $checksum = hash('sha256', $content);
        $previous = $this->history->findByChecksum($checksum);
        $report = new ImportReport($entities);
        foreach ($warnings as $warning) {
            $report->warn($warning);
        }
        if ($previous !== null) {
            $report->warn(sprintf('This exact file was already imported on %s (import #%d).', $previous['created_at'], $previous['id']));
        }

        $deleted = null;
        $this->db->beginTransaction();
        try {
            if ($options['mode'] === 'replace') {
                $deleted = [
                    'fleets' => $this->fleets->deleteAll(),
                    'ships' => $this->ships->deleteAll(),
                    'equipment' => $this->equipment->deleteAll(),
                ];
            }

            // Equipment first so ship loadouts can reference it, fleets last.
            $this->importEquipment($sections['equipment'], $firstRow, $options, $report);
            $loadouts = $this->importShips($sections['ships'], $firstRow, $options, $report);
            $this->applyLoadouts($loadouts, $report);
            $this->importFleets($sections['fleets'], $firstRow, $options, $report);

            $abort = $options['strict'] && $report->errorCount() > 0;
            if ($dryRun || $abort) {
                $this->db->rollBack();
            } else {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            $this->db->rollBack();
            $this->logger->error('Import aborted', ['format' => $format, 'exception' => $e]);
            if (!$dryRun) {
                $this->record($format, $entityType, $options, $checksum, 'failed', $report, $started);
            }
            throw $e;
        }

        $result = [
            'dry_run' => $dryRun,
            'format' => $format,
            'entity_type' => $entityType,
            'mode' => $options['mode'],
            'on_duplicate' => $options['on_duplicate'],
            'strict' => (bool) $options['strict'],
            'include_unowned' => (bool) $options['include_unowned'],
            'filename' => $options['filename'] ?? null,
            'checksum' => $checksum,
            'previously_imported' => $previous === null ? null : ['import_id' => $previous['id'], 'imported_at' => $previous['created_at']],
            'deleted' => $deleted,
            'import_id' => null,
        ] + $report->toArray();

        if ($options['strict'] && $report->errorCount() > 0) {
            $result['status'] = 'failed';
            $result['message'] = 'Strict mode: nothing was imported because some rows are invalid.';
            if (!$dryRun) {
                $result['import_id'] = $this->record($format, $entityType, $options, $checksum, 'failed', $report, $started);
                throw new HttpException(422, 'import_failed', $result['message'], $result);
            }
            return $result;
        }

        if (!$dryRun) {
            $result['import_id'] = $this->record($format, $entityType, $options, $checksum, $report->status(), $report, $started);
            $this->logger->info('Import completed', ['format' => $format, 'totals' => $report->totals()]);
        }
        return $result;
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<string, mixed> $options
     */
    private function importEquipment(array $rows, int $firstRow, array $options, ImportReport $report): void
    {
        $seen = [];
        foreach ($rows as $index => $input) {
            $rowNo = $index + $firstRow;
            if (!is_array($input)) {
                $report->add('equipment', $rowNo, null, 'error', null, ['row must be an object']);
                continue;
            }
            $name = isset($input['name']) && is_string($input['name']) ? Str::clean($input['name']) : null;
            $input['source'] = $input['source'] ?? 'import';

            try {
                $existing = $this->findExistingEquipment($input);
                $data = $this->equipmentService->prepare($input, $existing);
                if ($existing === null) {
                    $existing = $this->findExistingEquipment($data);
                    if ($existing !== null) {
                        $data = $this->equipmentService->prepare($input, $existing);
                    }
                }

                $level = (int) ($data['enhancement_level'] ?? $existing['enhancement_level'] ?? 0);
                $keys = ['n:' . Str::key((string) ($data['name'] ?? $existing['name'] ?? '')) . '+' . $level];
                $gameId = $data['game_id'] ?? $existing['game_id'] ?? null;
                if ($gameId !== null) {
                    $keys[] = 'g:' . $gameId . '+' . $level;
                }
                if ($existing !== null) {
                    $keys[] = 'id:' . $existing['id'];
                }
                $duplicateOf = $this->firstSeen($seen, $keys);
                if ($duplicateOf !== null) {
                    $report->add('equipment', $rowNo, $name, 'error', null, [sprintf('duplicate of row %d in this file', $duplicateOf)]);
                    continue;
                }

                if ($existing === null) {
                    $keys[] = 'id:' . $this->equipmentService->insert($data);
                    $this->markSeen($seen, $keys, $rowNo);
                    $report->add('equipment', $rowNo, $name, 'create');
                    continue;
                }
                $this->markSeen($seen, $keys, $rowNo);
                if ($options['on_duplicate'] === 'skip') {
                    $report->add('equipment', $rowNo, $name, 'skip', null, ['already exists']);
                    continue;
                }
                unset($data['source']);
                $changes = $this->equipmentService->changes($existing, $data);
                if ($changes === []) {
                    $report->add('equipment', $rowNo, $name, 'unchanged');
                    continue;
                }
                $this->equipmentService->save((int) $existing['id'], $data);
                $report->add('equipment', $rowNo, $name, 'update', $changes);
            } catch (ValidationException $e) {
                $report->add('equipment', $rowNo, $name, 'error', null, $e->flatten());
            } catch (ConflictException $e) {
                $report->add('equipment', $rowNo, $name, 'error', null, [$e->getMessage()]);
            }
        }
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<string, mixed> $options
     * @return array<int, array{row: int, name: string, items: mixed}> ship id => loadout to apply
     */
    private function importShips(array $rows, int $firstRow, array $options, ImportReport $report): array
    {
        $seen = [];
        $loadouts = [];
        foreach ($rows as $index => $input) {
            $rowNo = $index + $firstRow;
            if (!is_array($input)) {
                $report->add('ships', $rowNo, null, 'error', null, ['row must be an object']);
                continue;
            }
            $name = isset($input['name']) && is_scalar($input['name']) ? Str::clean((string) $input['name']) : null;
            $loadout = array_key_exists('equipment', $input) ? $input['equipment'] : null;
            unset($input['equipment']);

            try {
                $existing = $this->findExistingShip($input);
                $owned = array_key_exists('owned', $input) ? Validator::toBool($input['owned']) : true;
                if ($existing === null && $owned === false && !$options['include_unowned']) {
                    $report->add('ships', $rowNo, $name, 'skip', null, ['not owned (use include_unowned=1 to import it anyway)']);
                    continue;
                }

                if ($existing === null) {
                    $input['source'] = $input['source'] ?? 'import';
                }
                $data = $this->shipService->prepare($input, $existing);
                if ($existing === null) {
                    // The reference data may have supplied the canonical name/game_id.
                    $existing = $this->findExistingShip($data);
                    if ($existing !== null) {
                        unset($input['source']);
                        $data = $this->shipService->prepare($input, $existing);
                    }
                }
                $name = (string) ($data['name'] ?? $existing['name'] ?? $name);

                // A row is a duplicate when it shares any identity (name, game_id
                // or the database row it resolves to) with an earlier row.
                $keys = ['n:' . Str::key($name)];
                $gameId = $data['game_id'] ?? $existing['game_id'] ?? null;
                if ($gameId !== null) {
                    $keys[] = 'g:' . $gameId;
                }
                if ($existing !== null) {
                    $keys[] = 'id:' . $existing['id'];
                }
                $duplicateOf = $this->firstSeen($seen, $keys);
                if ($duplicateOf !== null) {
                    $report->add('ships', $rowNo, $name, 'error', null, [sprintf('duplicate of row %d in this file', $duplicateOf)]);
                    continue;
                }

                if ($existing === null) {
                    $shipId = $this->shipService->insert($data);
                    $keys[] = 'id:' . $shipId;
                    $this->markSeen($seen, $keys, $rowNo);
                    $report->add('ships', $rowNo, $name, 'create');
                } elseif ($options['on_duplicate'] === 'skip') {
                    $this->markSeen($seen, $keys, $rowNo);
                    $report->add('ships', $rowNo, $name, 'skip', null, ['already exists']);
                    continue;
                } else {
                    $this->markSeen($seen, $keys, $rowNo);
                    $shipId = (int) $existing['id'];
                    $changes = $this->shipService->changes($existing, $data);
                    if ($changes === []) {
                        $report->add('ships', $rowNo, $name, 'unchanged');
                    } else {
                        $this->shipService->save($shipId, $data);
                        $report->add('ships', $rowNo, $name, 'update', $changes);
                    }
                }

                if ($loadout !== null) {
                    $loadouts[$shipId] = ['row' => $rowNo, 'name' => $name, 'items' => $loadout];
                }
            } catch (ValidationException $e) {
                $report->add('ships', $rowNo, $name, 'error', null, $e->flatten());
            } catch (ConflictException $e) {
                $report->add('ships', $rowNo, $name, 'error', null, [$e->getMessage()]);
            }
        }
        return $loadouts;
    }

    /**
     * Loadout entries reference equipment portably: {"slot", "name" or "game_id",
     * "enhancement_level"} (or a local "equipment_id").
     *
     * @param array<int, array{row: int, name: string, items: mixed}> $loadouts
     */
    private function applyLoadouts(array $loadouts, ImportReport $report): void
    {
        foreach ($loadouts as $shipId => $loadout) {
            $items = $loadout['items'];
            if (!is_array($items) || ($items !== [] && array_keys($items) !== range(0, count($items) - 1))) {
                $report->loadoutFailed($loadout['row'], $loadout['name'], ['equipment must be a list']);
                continue;
            }

            $resolved = [];
            $messages = [];
            foreach ($items as $i => $item) {
                if (!is_array($item)) {
                    $messages[] = sprintf('equipment.%d: must be an object', $i);
                    continue;
                }
                $equipmentId = $this->resolveEquipmentId($item);
                if ($equipmentId === null) {
                    $messages[] = sprintf(
                        'equipment.%d: "%s" +%d is not in the inventory',
                        $i,
                        (string) ($item['name'] ?? $item['game_id'] ?? $item['equipment_id'] ?? '?'),
                        (int) ($item['enhancement_level'] ?? 0)
                    );
                    continue;
                }
                $resolved[] = ['slot' => $item['slot'] ?? null, 'equipment_id' => $equipmentId];
            }
            if ($messages !== []) {
                $report->loadoutFailed($loadout['row'], $loadout['name'], $messages);
                continue;
            }

            try {
                $this->shipService->applyLoadout($shipId, $this->shipService->validateLoadoutInput($resolved));
                $report->loadoutApplied();
            } catch (ValidationException $e) {
                $report->loadoutFailed($loadout['row'], $loadout['name'], $e->flatten());
            }
        }
    }

    /**
     * @param array<string, int> $seen
     * @param array<int, string> $keys
     */
    private function firstSeen(array $seen, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                return $seen[$key];
            }
        }
        return null;
    }

    /**
     * @param array<string, int> $seen
     * @param array<int, string> $keys
     */
    private function markSeen(array &$seen, array $keys, int $rowNo): void
    {
        foreach ($keys as $key) {
            $seen[$key] ??= $rowNo;
        }
    }

    /**
     * @param array<int, mixed> $rows
     * @param array<string, mixed> $options
     */
    private function importFleets(array $rows, int $firstRow, array $options, ImportReport $report): void
    {
        $seen = [];
        foreach ($rows as $index => $raw) {
            $rowNo = $index + $firstRow;
            if (!is_array($raw)) {
                $report->add('fleets', $rowNo, null, 'error', null, ['row must be an object']);
                continue;
            }
            $name = isset($raw['name']) && is_string($raw['name']) ? Str::clean($raw['name']) : null;

            try {
                if ($name === null || $name === '') {
                    throw new ValidationException(['name' => ['is required']]);
                }
                $key = Str::key($name);
                if (isset($seen[$key])) {
                    $report->add('fleets', $rowNo, $name, 'error', null, [sprintf('duplicate of row %d in this file', $seen[$key])]);
                    continue;
                }
                $seen[$key] = $rowNo;

                $input = array_intersect_key($raw, array_flip(['name', 'fleet_type', 'purpose', 'formation', 'notes']));
                $messages = [];
                if (array_key_exists('ships', $raw)) {
                    [$input['ships'], $messages] = $this->resolveFleetShips($raw['ships']);
                }

                $existing = $this->fleets->findByName($name);
                if ($existing !== null && $options['on_duplicate'] === 'skip') {
                    $report->add('fleets', $rowNo, $name, 'skip', null, ['already exists']);
                    continue;
                }
                [$data, $assignments] = $this->fleetService->prepare($input, $existing);

                if ($existing === null) {
                    $fleetId = $this->fleetService->insert($data);
                    $this->fleets->replaceAssignments($fleetId, $assignments ?? []);
                    $report->add('fleets', $rowNo, $name, 'create', null, $messages);
                    continue;
                }

                $fleetId = (int) $existing['id'];
                $changes = [];
                foreach ($data as $field => $value) {
                    if (($existing[$field] ?? null) !== $value) {
                        $changes[$field] = ['from' => $existing[$field] ?? null, 'to' => $value];
                    }
                }
                if ($assignments !== null) {
                    $current = array_map(static fn (array $r): string => $r['position'] . ':' . $r['slot'] . ':' . $r['ship_id'], $this->fleets->assignments([$fleetId])[$fleetId] ?? []);
                    $wanted = array_map(static fn (array $a): string => $a['position'] . ':' . $a['slot'] . ':' . $a['ship_id'], $assignments);
                    sort($current);
                    sort($wanted);
                    if ($current !== $wanted) {
                        $changes['ships'] = ['from' => count($current) . ' ships', 'to' => count($wanted) . ' ships'];
                    }
                }
                if ($changes === []) {
                    $report->add('fleets', $rowNo, $name, 'unchanged', null, $messages);
                    continue;
                }
                $this->fleetService->save($fleetId, $data);
                if ($assignments !== null) {
                    $this->fleets->replaceAssignments($fleetId, $assignments);
                }
                $this->fleets->touch($fleetId);
                $report->add('fleets', $rowNo, $name, 'update', $changes, $messages);
            } catch (ValidationException $e) {
                $report->add('fleets', $rowNo, $name, 'error', null, $e->flatten());
            } catch (ConflictException $e) {
                $report->add('fleets', $rowNo, $name, 'error', null, [$e->getMessage()]);
            }
        }
    }

    /**
     * Converts portable fleet entries ({"name"/"game_id"/"ship_id", "position",
     * "slot"}) into ship ids. Unknown ships are left out with a warning.
     *
     * @return array{0: array<int, array<string, mixed>>|mixed, 1: array<int, string>}
     */
    private function resolveFleetShips(mixed $entries): array
    {
        if (!is_array($entries)) {
            return [$entries, []]; // FleetService reports the type error
        }
        $resolved = [];
        $messages = [];
        foreach ($entries as $i => $entry) {
            if (!is_array($entry)) {
                $resolved[] = $entry;
                continue;
            }
            $ship = null;
            if (isset($entry['game_id']) && Validator::toInt($entry['game_id']) !== null) {
                $ship = $this->ships->findByGameId((int) Validator::toInt($entry['game_id']));
            }
            if ($ship === null && isset($entry['name']) && is_string($entry['name'])) {
                $ship = $this->ships->findByName(Str::clean($entry['name']));
            }
            if ($ship === null && isset($entry['ship_id']) && !isset($entry['name']) && !isset($entry['game_id'])) {
                $resolved[] = $entry;
                continue;
            }
            if ($ship === null) {
                $messages[] = sprintf('ships.%d: "%s" is not in the collection and was left out', $i, (string) ($entry['name'] ?? $entry['game_id'] ?? '?'));
                continue;
            }
            $resolved[] = ['ship_id' => (int) $ship['id'], 'position' => $entry['position'] ?? null, 'slot' => $entry['slot'] ?? null];
        }
        return [$resolved, $messages];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    private function findExistingShip(array $input): ?array
    {
        $gameId = isset($input['game_id']) ? Validator::toInt($input['game_id']) : null;
        if ($gameId !== null && $gameId > 0) {
            $row = $this->ships->findByGameId($gameId);
            if ($row !== null) {
                return $row;
            }
        }
        if (isset($input['name']) && is_scalar($input['name']) && Str::clean((string) $input['name']) !== '') {
            return $this->ships->findByName(Str::clean((string) $input['name']));
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    private function findExistingEquipment(array $input): ?array
    {
        $level = isset($input['enhancement_level']) ? Validator::toInt($input['enhancement_level']) : 0;
        if ($level === null) {
            return null; // invalid level -> validation reports it
        }
        $gameId = isset($input['game_id']) ? Validator::toInt($input['game_id']) : null;
        if ($gameId !== null && $gameId > 0) {
            $row = $this->equipment->findByGameIdAndLevel($gameId, $level);
            if ($row !== null) {
                return $row;
            }
        }
        if (isset($input['name']) && is_scalar($input['name']) && Str::clean((string) $input['name']) !== '') {
            return $this->equipment->findByNameAndLevel(Str::clean((string) $input['name']), $level);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function resolveEquipmentId(array $item): ?int
    {
        if (isset($item['name']) || isset($item['game_id'])) {
            $row = $this->findExistingEquipment($item);
            return $row === null ? null : (int) $row['id'];
        }
        $id = isset($item['equipment_id']) ? Validator::toInt($item['equipment_id']) : null;
        if ($id === null) {
            return null;
        }
        return $this->equipment->find($id) === null ? null : $id;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function record(string $format, string $entityType, array $options, string $checksum, string $status, ImportReport $report, float $started): int
    {
        $totals = $report->totals();
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $tokenId = $options['token_id'] ?? null;
        $filename = isset($options['filename']) && $options['filename'] !== '' ? (string) $options['filename'] : null;

        try {
            $id = $this->history->create([
                'format' => $format,
                'entity_type' => $entityType,
                'mode' => $options['mode'],
                'filename' => $filename === null ? null : substr($filename, 0, 255),
                'checksum' => $checksum,
                'status' => $status,
                'rows_total' => $totals['rows'],
                'created_count' => $totals['created'],
                'updated_count' => $totals['updated'],
                'unchanged_count' => $totals['unchanged'],
                'skipped_count' => $totals['skipped'],
                'error_count' => $totals['errors'],
                'summary' => $report->summary(),
                'errors' => array_slice($report->errors(), 0, 50),
                'token_id' => $tokenId,
                'duration_ms' => $durationMs,
            ]);
            $this->sync->record(
                'import',
                $status === 'failed' ? 'failed' : 'success',
                $filename === null ? $format : $format . ': ' . $filename,
                [
                    'processed' => $totals['rows'],
                    'created' => $totals['created'],
                    'updated' => $totals['updated'],
                    'failed' => $totals['errors'],
                ],
                sprintf('Import %s (%s, %s mode)', $status, $format, $options['mode']),
                $tokenId,
                ['import_id' => $id]
            );
            return $id;
        } catch (Throwable $e) {
            $this->logger->error('Could not record import history', ['exception' => $e]);
            return 0;
        }
    }
}
