<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Core\Str;
use App\Core\Validator;

/**
 * Maps rows from supported import formats onto API field names.
 *
 * Supported column/field spellings include this API's own export, generic
 * spreadsheets ("Ship Name", "LB", "Lv", "Nation") and the CSV exported by
 * Retropaint's "Azur Lane Fleet Tech Tracker" (name, level, faction, rarity,
 * hull, isObtained; ships with a retrofit exported as "Name (Retrofit)").
 */
final class RowMapper
{
    private const SHIP_FIELDS = [
        'name' => 'name', 'shipname' => 'name', 'ship' => 'name',
        'gameid' => 'game_id', 'shipid' => 'game_id', 'refid' => 'game_id', 'referenceid' => 'game_id',
        'rarity' => 'rarity',
        'faction' => 'faction', 'nation' => 'faction', 'nationality' => 'faction',
        'shiptype' => 'ship_type', 'type' => 'ship_type', 'hull' => 'ship_type', 'hulltype' => 'ship_type',
        'level' => 'level', 'lv' => 'level', 'lvl' => 'level',
        'experience' => 'experience', 'exp' => 'experience', 'xp' => 'experience',
        'stars' => 'stars', 'star' => 'stars',
        'limitbreak' => 'limit_break', 'limitbreaks' => 'limit_break', 'lb' => 'limit_break',
        'retrofitted' => 'retrofitted', 'retrofit' => 'retrofitted', 'isretrofitted' => 'retrofitted', 'retro' => 'retrofitted',
        'affinity' => 'affinity', 'aff' => 'affinity',
        'oathed' => 'oathed', 'oath' => 'oathed', 'isoathed' => 'oathed', 'married' => 'oathed',
        'owned' => 'owned', 'isowned' => 'owned', 'obtained' => 'owned', 'isobtained' => 'owned',
        'notes' => 'notes', 'note' => 'notes', 'comment' => 'notes', 'comments' => 'notes',
        'source' => 'source',
        'ocrconfidence' => 'ocr_confidence', 'confidence' => 'ocr_confidence',
        'equipment' => 'equipment',
    ];

    private const EQUIPMENT_FIELDS = [
        'name' => 'name', 'equipmentname' => 'name', 'equipment' => 'name', 'gear' => 'name', 'item' => 'name',
        'gameid' => 'game_id', 'equipmentid' => 'game_id', 'refid' => 'game_id',
        'type' => 'type', 'equipmenttype' => 'type', 'kind' => 'type',
        'rarity' => 'rarity',
        'enhancementlevel' => 'enhancement_level', 'enhancement' => 'enhancement_level', 'enhance' => 'enhancement_level',
        'plus' => 'enhancement_level', 'level' => 'enhancement_level', 'lv' => 'enhancement_level',
        'quantity' => 'quantity', 'qty' => 'quantity', 'count' => 'quantity', 'amount' => 'quantity',
        'stats' => 'stats',
        'notes' => 'notes', 'note' => 'notes',
        'source' => 'source',
        'ocrconfidence' => 'ocr_confidence', 'confidence' => 'ocr_confidence',
    ];

    /** Informational export columns that are deliberately not imported. */
    private const IGNORED = ['id', 'category', 'equippedcount', 'availablequantity', 'createdat', 'updatedat', 'retrofitavailable', 'thumbnailurl'];

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function ship(array $row): array
    {
        $mapped = self::map($row, self::SHIP_FIELDS);

        // "Javelin (Retrofit)" -> name "Javelin". The Fleet Tech Tracker adds
        // this suffix to every ship that HAS a retrofit (when its "retrofit
        // forms" setting is on) and raises the rarity to the retrofit rarity;
        // it does not record whether the player actually retrofitted the
        // ship. So the suffix only identifies the ship: retrofitted is taken
        // from an explicit column, and the inflated rarity is dropped unless
        // that column says the ship is retrofitted.
        if (isset($mapped['name']) && is_string($mapped['name'])
            && preg_match('/^(.*\S)\s*\((?:retrofit|retro|kai)\)$/iu', Str::clean($mapped['name']), $m)) {
            $mapped['name'] = $m[1];
            $retrofitted = $mapped['retrofitted'] ?? '';
            if ($retrofitted === '' || $retrofitted === null || Validator::toBool($retrofitted) !== true) {
                unset($mapped['rarity']);
            }
        }
        // Placeholder factions used by trackers for collab ships.
        if (isset($mapped['faction']) && is_string($mapped['faction'])
            && in_array(Str::lower(trim($mapped['faction'])), ['misc', 'unknown', '-', 'n/a'], true)) {
            unset($mapped['faction']);
        }
        // Trackers export unobtained ships with a placeholder level (0 or 1).
        $notOwned = isset($mapped['owned']) && $mapped['owned'] !== '' && Validator::toBool($mapped['owned']) === false;
        if (isset($mapped['level']) && ($notOwned || (string) $mapped['level'] === '0')) {
            unset($mapped['level']);
        }
        // "MLB" (max limit break) = 3, "LB2" = 2.
        if (isset($mapped['limit_break']) && is_string($mapped['limit_break'])) {
            $lb = strtolower(trim($mapped['limit_break']));
            $mapped['limit_break'] = $lb === 'mlb' ? 3 : (string) preg_replace('/^lb\s*/', '', $lb);
        }
        return $mapped;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function equipment(array $row): array
    {
        $mapped = self::map($row, self::EQUIPMENT_FIELDS);
        if (isset($mapped['enhancement_level']) && is_string($mapped['enhancement_level'])) {
            $mapped['enhancement_level'] = ltrim(trim($mapped['enhancement_level']), '+');
        }
        if (isset($mapped['stats']) && is_string($mapped['stats'])) {
            $stats = trim($mapped['stats']);
            if ($stats === '') {
                unset($mapped['stats']);
            } else {
                $decoded = json_decode($stats, true);
                $mapped['stats'] = is_array($decoded) ? $decoded : $stats; // invalid JSON -> validation error
            }
        }
        return $mapped;
    }

    /**
     * Column names that will not be imported (for a warning in the report).
     *
     * @param array<int, string> $headers
     * @return array<int, string>
     */
    public static function unknownColumns(array $headers, string $entity): array
    {
        $fields = $entity === 'equipment' ? self::EQUIPMENT_FIELDS : self::SHIP_FIELDS;
        $unknown = [];
        foreach ($headers as $header) {
            $key = self::key($header);
            if ($key !== '' && !isset($fields[$key]) && !in_array($key, self::IGNORED, true)) {
                $unknown[] = $header;
            }
        }
        return $unknown;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private static function map(array $row, array $fields): array
    {
        $mapped = [];
        foreach ($row as $column => $value) {
            $field = $fields[self::key((string) $column)] ?? null;
            if ($field === null || array_key_exists($field, $mapped)) {
                continue; // first matching column wins
            }
            if (is_string($value)) {
                $value = CsvParser::unescapeCell(trim($value));
            }
            $mapped[$field] = $value;
        }
        return $mapped;
    }

    private static function key(string $column): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($column));
    }
}
