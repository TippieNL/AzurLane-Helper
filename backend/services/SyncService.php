<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Models\Model;
use App\Repositories\AppMetaRepository;
use App\Repositories\ImportHistoryRepository;
use App\Repositories\SyncHistoryRepository;

/**
 * Synchronisation overview for clients: what changed when, and the state
 * of reference data, imports and other sync jobs.
 */
final class SyncService
{
    private Database $db;
    private SyncHistoryRepository $sync;
    private ImportHistoryRepository $imports;
    private AppMetaRepository $meta;
    private ReferenceService $reference;
    private Config $config;

    public function __construct(
        Database $db,
        SyncHistoryRepository $sync,
        ImportHistoryRepository $imports,
        AppMetaRepository $meta,
        ReferenceService $reference,
        Config $config
    ) {
        $this->db = $db;
        $this->sync = $sync;
        $this->imports = $imports;
        $this->meta = $meta;
        $this->reference = $reference;
        $this->config = $config;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $row = $this->db->fetchOne(
            'SELECT (SELECT COUNT(*) FROM ships) AS ships, (SELECT MAX(updated_at) FROM ships) AS ships_updated,'
            . ' (SELECT COUNT(*) FROM equipment) AS equipment, (SELECT MAX(updated_at) FROM equipment) AS equipment_updated,'
            . ' (SELECT COUNT(*) FROM fleets) AS fleets, (SELECT MAX(updated_at) FROM fleets) AS fleets_updated'
        ) ?? [];

        $changes = [
            'ships' => Model::iso($row['ships_updated'] ?? null),
            'equipment' => Model::iso($row['equipment_updated'] ?? null),
            'fleets' => Model::iso($row['fleets_updated'] ?? null),
        ];
        $latest = array_filter($changes);
        rsort($latest);

        return [
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'api_version' => (string) $this->config->get('app.version'),
            'schema_version' => $this->meta->get('schema_version'),
            'counts' => [
                'ships' => (int) ($row['ships'] ?? 0),
                'equipment' => (int) ($row['equipment'] ?? 0),
                'fleets' => (int) ($row['fleets'] ?? 0),
            ],
            'last_data_change' => $latest[0] ?? null,
            'last_changes' => $changes,
            'reference' => $this->reference->status() + [
                'last_sync' => $this->sync->latest(ReferenceSyncService::SYNC_TYPE),
            ],
            'last_import' => $this->imports->latest(),
            'recent_syncs' => $this->sync->recent(10),
        ];
    }
}
