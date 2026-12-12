<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Models\Equipment;
use App\Models\Fleet;
use App\Models\Ship;
use App\Repositories\AppMetaRepository;
use App\Repositories\EquipmentRepository;
use App\Repositories\FleetRepository;
use App\Repositories\ShipRepository;
use App\Services\Import\CsvParser;

/**
 * Builds the portable backup document and CSV exports.
 *
 * The JSON document references equipment and ships by name/game_id (never
 * by local database ids), so it can be imported into any installation.
 */
final class ExportService
{
    private ShipRepository $ships;
    private EquipmentRepository $equipment;
    private FleetRepository $fleets;
    private AppMetaRepository $meta;
    private CsvParser $csv;
    private Config $config;

    public function __construct(
        ShipRepository $ships,
        EquipmentRepository $equipment,
        FleetRepository $fleets,
        AppMetaRepository $meta,
        CsvParser $csv,
        Config $config
    ) {
        $this->ships = $ships;
        $this->equipment = $equipment;
        $this->fleets = $fleets;
        $this->meta = $meta;
        $this->csv = $csv;
        $this->config = $config;
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        $loadouts = $this->ships->loadouts();
        $ships = [];
        foreach ($this->ships->all() as $row) {
            $ship = Ship::fromRow($row);
            $ships[] = [
                'game_id' => $ship->gameId,
                'name' => $ship->name,
                'rarity' => $ship->rarity,
                'faction' => $ship->faction,
                'ship_type' => $ship->shipType,
                'level' => $ship->level,
                'experience' => $ship->experience,
                'stars' => $ship->stars,
                'limit_break' => $ship->limitBreak,
                'retrofitted' => $ship->retrofitted,
                'affinity' => $ship->affinity,
                'oathed' => $ship->oathed,
                'owned' => $ship->owned,
                'notes' => $ship->notes,
                'source' => $ship->source,
                'ocr_confidence' => $ship->ocrConfidence,
                'equipment' => array_map(static fn (array $e): array => [
                    'slot' => $e['slot'],
                    'name' => $e['name'],
                    'game_id' => $e['game_id'],
                    'enhancement_level' => $e['enhancement_level'],
                ], $loadouts[$ship->id] ?? []),
                'updated_at' => $ship->updatedAt,
            ];
        }

        $equipment = [];
        foreach ($this->equipment->all() as $row) {
            $item = Equipment::fromRow($row);
            $equipment[] = [
                'game_id' => $item->gameId,
                'name' => $item->name,
                'type' => $item->type,
                'category' => $item->category,
                'rarity' => $item->rarity,
                'enhancement_level' => $item->enhancementLevel,
                'quantity' => $item->quantity,
                'stats' => $item->stats,
                'notes' => $item->notes,
                'source' => $item->source,
                'ocr_confidence' => $item->ocrConfidence,
                'updated_at' => $item->updatedAt,
            ];
        }

        $assignments = $this->fleets->assignments();
        $fleets = [];
        foreach ($this->fleets->all() as $row) {
            $fleet = Fleet::fromRow($row);
            $fleets[] = [
                'name' => $fleet->name,
                'fleet_type' => $fleet->fleetType,
                'purpose' => $fleet->purpose,
                'formation' => $fleet->formation,
                'notes' => $fleet->notes,
                'ships' => array_map(static fn (array $a): array => [
                    'name' => (string) $a['name'],
                    'game_id' => $a['game_id'] === null ? null : (int) $a['game_id'],
                    'position' => (string) $a['position'],
                    'slot' => (int) $a['slot'],
                ], $assignments[$fleet->id] ?? []),
                'updated_at' => $fleet->updatedAt,
            ];
        }

        return [
            'format' => ImportService::FORMAT,
            'version' => ImportService::FORMAT_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'generator' => $this->config->get('app.name') . ' ' . $this->config->get('app.version'),
            'reference_data_version' => $this->meta->get(ReferenceService::META_VERSION),
            'counts' => ['ships' => count($ships), 'equipment' => count($equipment), 'fleets' => count($fleets)],
            'ships' => $ships,
            'equipment' => $equipment,
            'fleets' => $fleets,
        ];
    }

    public function shipsCsv(): string
    {
        $headers = ['id', 'game_id', 'name', 'rarity', 'faction', 'ship_type', 'level', 'experience', 'stars',
            'limit_break', 'retrofitted', 'affinity', 'oathed', 'owned', 'notes', 'updated_at'];
        $rows = array_map(static fn (array $row): array => array_intersect_key(
            Ship::fromRow($row)->toArray(),
            array_flip($headers)
        ), $this->ships->all());
        return $this->csv->write($headers, $rows);
    }

    public function equipmentCsv(): string
    {
        $headers = ['id', 'game_id', 'name', 'type', 'category', 'rarity', 'enhancement_level', 'quantity',
            'equipped_count', 'stats', 'notes', 'updated_at'];
        $rows = array_map(static fn (array $row): array => array_intersect_key(
            Equipment::fromRow($row)->toArray(),
            array_flip($headers)
        ), $this->equipment->all());
        return $this->csv->write($headers, $rows);
    }
}
