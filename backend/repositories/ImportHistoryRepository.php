<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Pagination;
use App\Models\Model;

final class ImportHistoryRepository extends BaseRepository
{
    private const COLUMNS = [
        'format', 'entity_type', 'mode', 'filename', 'checksum', 'status', 'rows_total', 'created_count',
        'updated_count', 'unchanged_count', 'skipped_count', 'error_count', 'summary', 'errors', 'token_id', 'duration_ms',
    ];

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        return $this->insertRow('import_history', $data, self::COLUMNS);
    }

    /**
     * Most recent successful import of identical content, if any.
     *
     * @return array<string, mixed>|null
     */
    public function findByChecksum(string $checksum): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM import_history WHERE checksum = ? AND status <> 'failed' ORDER BY id DESC LIMIT 1",
            [$checksum]
        );
        return $row === null ? null : self::present($row);
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function paginate(Pagination $page): array
    {
        $total = (int) $this->db->fetchValue('SELECT COUNT(*) FROM import_history');
        $rows = $this->db->fetchAll(
            'SELECT * FROM import_history ORDER BY id DESC LIMIT ? OFFSET ?',
            [$page->perPage, $page->offset()]
        );
        return ['rows' => array_map([self::class, 'present'], $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM import_history ORDER BY id DESC LIMIT 1');
        return $row === null ? null : self::present($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'format' => (string) $row['format'],
            'entity_type' => (string) $row['entity_type'],
            'mode' => (string) $row['mode'],
            'filename' => $row['filename'],
            'checksum' => (string) $row['checksum'],
            'status' => (string) $row['status'],
            'rows_total' => (int) $row['rows_total'],
            'created' => (int) $row['created_count'],
            'updated' => (int) $row['updated_count'],
            'unchanged' => (int) $row['unchanged_count'],
            'skipped' => (int) $row['skipped_count'],
            'errors' => (int) $row['error_count'],
            'summary' => Model::decodeJson($row['summary']),
            'error_samples' => Model::decodeJson($row['errors']),
            'duration_ms' => (int) $row['duration_ms'],
            'created_at' => Model::iso($row['created_at']),
        ];
    }
}
