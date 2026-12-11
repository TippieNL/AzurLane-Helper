<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\Pagination;
use App\Repositories\CollectionRepository;
use Throwable;

/**
 * Collection statistics and missing-ship analysis.
 *
 * Completion is measured against the synced reference catalogue, which
 * covers every server region (EN/JP/CN). Ships not yet released on EN are
 * therefore counted as missing; the response says so explicitly.
 */
final class CollectionService
{
    private CollectionRepository $collection;
    private ReferenceService $reference;
    private Logger $logger;

    public function __construct(CollectionRepository $collection, ReferenceService $reference, Logger $logger)
    {
        $this->collection = $collection;
        $this->reference = $reference;
        $this->logger = $logger;
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(int $historyDays = 0): array
    {
        $ships = $this->collection->shipTotals();
        $completion = $this->collection->referenceCompletion();
        $equipment = $this->collection->equipmentTotals();
        $fleets = $this->collection->fleetTotals();

        $percent = $completion['total'] > 0 ? round($completion['owned'] / $completion['total'] * 100, 2) : null;
        $byRarity = $this->collection->shipBreakdown('rarity');
        $byFaction = $this->collection->shipBreakdown('faction');
        $byType = $this->collection->shipBreakdown('ship_type');

        $lastUpdated = array_filter([$ships['last_updated'], $equipment['last_updated'], $fleets['last_updated']]);
        rsort($lastUpdated);

        $stats = [
            'ships' => [
                'owned' => $ships['owned'],
                'tracked' => $ships['tracked'],
                'not_owned' => $ships['tracked'] - $ships['owned'],
                'level_120_plus' => $ships['level_120_plus'],
                'max_level' => $ships['max_level'],
                'max_limit_break' => $ships['max_limit_break'],
                'retrofitted' => $ships['retrofitted'],
                'oathed' => $ships['oathed'],
                'unidentified' => $ships['unidentified'],
                'average_level' => $ships['average_level'],
                'by_rarity' => (object) $byRarity,
                'by_faction' => (object) $byFaction,
                'by_type' => (object) $byType,
            ],
            'collection' => [
                'reference_ships' => $completion['total'],
                'owned_reference_ships' => $completion['owned'],
                'missing_ships' => $completion['total'] - $completion['owned'],
                'completion_percent' => $percent,
                'by_faction' => $completion['total'] > 0 ? $this->collection->factionCompletion() : [],
                'note' => $completion['total'] === 0
                    ? 'Reference data has not been synced yet (POST /api/reference/sync), so completion cannot be calculated.'
                    : 'Completion is relative to every ship in the reference data, including ships not yet released on the EN server.',
            ],
            'equipment' => $equipment,
            'fleets' => ['count' => $fleets['count']],
            'reference' => $this->reference->status(),
            'last_updated' => $lastUpdated[0] ?? null,
            'computed_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        try {
            $this->collection->saveSnapshot([
                'snapshot_date' => gmdate('Y-m-d'),
                'ships_owned' => $ships['owned'],
                'ships_tracked' => $ships['tracked'],
                'reference_ships' => $completion['total'],
                'reference_owned' => $completion['owned'],
                'completion_percent' => $percent,
                'ships_max_level' => $ships['max_level'],
                'ships_max_limit_break' => $ships['max_limit_break'],
                'ships_retrofitted' => $ships['retrofitted'],
                'ships_oathed' => $ships['oathed'],
                'average_level' => $ships['average_level'],
                'equipment_stacks' => $equipment['stacks'],
                'equipment_total' => $equipment['total'],
                'fleets' => $fleets['count'],
                'breakdown' => ['rarity' => $byRarity, 'faction' => $byFaction, 'ship_type' => $byType],
            ]);
        } catch (Throwable $e) {
            $this->logger->warning('Could not save collection snapshot', ['exception' => $e]);
        }

        if ($historyDays > 0) {
            $stats['history'] = $this->collection->history($historyDays);
        }
        return $stats;
    }

    /**
     * Reference ships that are not in the owned collection.
     *
     * @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function missing(array $query, Pagination $page): array
    {
        return $this->reference->list($query, $page, true);
    }
}
