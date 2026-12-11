<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Model;

final class SyncHistoryRepository extends BaseRepository
{
    public function start(string $type, ?string $source, ?int $tokenId): int
    {
        return $this->db->insert(
            "INSERT INTO sync_history (sync_type, status, source, token_id) VALUES (?, 'running', ?, ?)",
            [$type, $source === null ? null : substr($source, 0, 255), $tokenId]
        );
    }

    /**
     * @param array<string, int> $counts processed/created/updated/failed
     * @param array<string, mixed>|null $details
     */
    public function finish(int $id, string $status, array $counts, ?string $message, ?array $details = null): void
    {
        $this->db->execute(
            'UPDATE sync_history SET status = ?, items_processed = ?, items_created = ?, items_updated = ?,'
            . ' items_failed = ?, message = ?, details = ?, finished_at = CURRENT_TIMESTAMP WHERE id = ?',
            [
                $status,
                $counts['processed'] ?? 0,
                $counts['created'] ?? 0,
                $counts['updated'] ?? 0,
                $counts['failed'] ?? 0,
                $message === null ? null : substr($message, 0, 500),
                $details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $id,
            ]
        );
    }

    /**
     * Records an already-finished event in one step.
     *
     * @param array<string, int> $counts
     * @param array<string, mixed>|null $details
     */
    public function record(string $type, string $status, ?string $source, array $counts, ?string $message, ?int $tokenId, ?array $details = null): int
    {
        $id = $this->start($type, $source, $tokenId);
        $this->finish($id, $status, $counts, $message, $details);
        return $id;
    }

    /**
     * Marks syncs stuck in "running" (e.g. PHP timed out) as failed.
     */
    public function failStale(string $type, int $olderThanSeconds = 900): void
    {
        $this->db->execute(
            "UPDATE sync_history SET status = 'failed', message = 'Interrupted (timed out or aborted).',"
            . " finished_at = CURRENT_TIMESTAMP WHERE sync_type = ? AND status = 'running'"
            . ' AND started_at < (CURRENT_TIMESTAMP - INTERVAL ? SECOND)',
            [$type, $olderThanSeconds]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(string $type, ?string $status = null): ?array
    {
        $sql = 'SELECT * FROM sync_history WHERE sync_type = ?';
        $params = [$type];
        if ($status !== null) {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $row = $this->db->fetchOne($sql . ' ORDER BY id DESC LIMIT 1', $params);
        return $row === null ? null : self::present($row);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recent(int $limit = 10): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM sync_history ORDER BY id DESC LIMIT ?', [$limit]);
        return array_map([self::class, 'present'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['sync_type'],
            'status' => (string) $row['status'],
            'source' => $row['source'],
            'items_processed' => (int) $row['items_processed'],
            'items_created' => (int) $row['items_created'],
            'items_updated' => (int) $row['items_updated'],
            'items_failed' => (int) $row['items_failed'],
            'message' => $row['message'],
            'details' => Model::decodeJson($row['details']),
            'started_at' => Model::iso($row['started_at']),
            'finished_at' => Model::iso($row['finished_at']),
        ];
    }
}
