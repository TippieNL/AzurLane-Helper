<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * Collects per-row outcomes of an import (or preview) and renders the report.
 */
final class ImportReport
{
    private const MAX_ROWS = 1000;
    private const MAX_ERRORS = 200;

    /** @var array<string, array<string, int>> */
    private array $summary = [];
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];
    private int $rowCount = 0;
    /** @var array<int, array<string, mixed>> */
    private array $errors = [];
    private int $errorCount = 0;
    /** @var array<int, string> */
    private array $warnings = [];
    /** @var array<string, int> */
    private array $loadouts = ['applied' => 0, 'failed' => 0];

    /**
     * @param array<int, string> $entities
     */
    public function __construct(array $entities)
    {
        foreach ($entities as $entity) {
            $this->summary[$entity] = ['total' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0];
        }
    }

    /**
     * @param array<string, mixed>|null $changes
     * @param array<int, string> $messages
     */
    public function add(string $entity, int $row, ?string $name, string $action, ?array $changes = null, array $messages = []): void
    {
        $bucket = match ($action) {
            'create' => 'created',
            'update' => 'updated',
            'unchanged' => 'unchanged',
            'skip' => 'skipped',
            default => 'errors',
        };
        $this->summary[$entity] ??= ['total' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0];
        $this->summary[$entity]['total']++;
        $this->summary[$entity][$bucket]++;

        $entry = ['entity' => $entity, 'row' => $row, 'name' => $name, 'action' => $action];
        if ($changes !== null && $changes !== []) {
            $entry['changes'] = $changes;
        }
        if ($messages !== []) {
            $entry['messages'] = array_values($messages);
        }

        $this->rowCount++;
        if (count($this->rows) < self::MAX_ROWS) {
            $this->rows[] = $entry;
        }
        if ($action === 'error') {
            $this->errorCount++;
            if (count($this->errors) < self::MAX_ERRORS) {
                $this->errors[] = ['entity' => $entity, 'row' => $row, 'name' => $name, 'messages' => array_values($messages)];
            }
        }
    }

    public function warn(string $message): void
    {
        if (count($this->warnings) < self::MAX_ERRORS) {
            $this->warnings[] = $message;
        }
    }

    public function loadoutApplied(): void
    {
        $this->loadouts['applied']++;
    }

    /**
     * A loadout failure does not undo the ship row; it is reported as an error.
     *
     * @param array<int, string> $messages
     */
    public function loadoutFailed(int $row, string $shipName, array $messages): void
    {
        $this->loadouts['failed']++;
        $this->errorCount++;
        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = ['entity' => 'loadout', 'row' => $row, 'name' => $shipName, 'messages' => array_values($messages)];
        }
    }

    public function errorCount(): int
    {
        return $this->errorCount;
    }

    /**
     * @return array<string, int>
     */
    public function totals(): array
    {
        $totals = ['rows' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => $this->errorCount];
        foreach ($this->summary as $counts) {
            $totals['rows'] += $counts['total'];
            foreach (['created', 'updated', 'unchanged', 'skipped'] as $key) {
                $totals[$key] += $counts[$key];
            }
        }
        return $totals;
    }

    public function status(): string
    {
        $totals = $this->totals();
        if ($this->errorCount === 0) {
            return 'completed';
        }
        return ($totals['created'] + $totals['updated'] + $totals['unchanged'] + $this->loadouts['applied']) > 0 ? 'partial' : 'failed';
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $summary = $this->summary;
        $summary['loadouts'] = $this->loadouts;
        return $summary;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status(),
            'totals' => $this->totals(),
            'summary' => $this->summary(),
            'rows' => $this->rows,
            'rows_truncated' => $this->rowCount > count($this->rows),
            'errors' => $this->errors,
            'warnings' => $this->warnings,
        ];
    }
}
