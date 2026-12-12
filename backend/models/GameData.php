<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Str;

/**
 * Canonical game vocabulary (rarities, hull types, factions, equipment types,
 * fleet rules) plus normalisers that map common abbreviations and spellings
 * (DD, HMS, "super rare", "SR"...) onto canonical values.
 *
 * Hull type and faction names match the Lycoris-AzurAPI reference data, so
 * personal records join cleanly with reference records.
 */
final class GameData
{
    public const SHIP_RARITIES = ['Normal', 'Rare', 'Elite', 'Super Rare', 'Ultra Rare', 'Priority', 'Decisive'];
    public const EQUIPMENT_RARITIES = ['Normal', 'Rare', 'Elite', 'Super Rare', 'Ultra Rare'];

    /** Rarity sort order (low -> high). Priority/Decisive are research (PR/DR) ships. */
    public const RARITY_RANK = [
        'Normal' => 1, 'Rare' => 2, 'Elite' => 3, 'Super Rare' => 4, 'Priority' => 5, 'Ultra Rare' => 6, 'Decisive' => 7,
    ];

    private const RARITY_ALIASES = [
        'n' => 'Normal', 'common' => 'Normal', 'normal' => 'Normal', 'white' => 'Normal',
        'r' => 'Rare', 'rare' => 'Rare', 'blue' => 'Rare',
        'e' => 'Elite', 'elite' => 'Elite', 'epic' => 'Elite', 'purple' => 'Elite',
        'sr' => 'Super Rare', 'ssr' => 'Super Rare', 'super rare' => 'Super Rare', 'superrare' => 'Super Rare',
        'super-rare' => 'Super Rare', 'gold' => 'Super Rare',
        'ur' => 'Ultra Rare', 'ultra rare' => 'Ultra Rare', 'ultrarare' => 'Ultra Rare', 'ultra-rare' => 'Ultra Rare',
        'rainbow' => 'Ultra Rare',
        'pr' => 'Priority', 'priority' => 'Priority',
        'dr' => 'Decisive', 'decisive' => 'Decisive',
    ];

    /** Hull type => default fleet position ("any" = not enforced). */
    public const SHIP_TYPES = [
        'Destroyer' => 'vanguard',
        'Light Cruiser' => 'vanguard',
        'Heavy Cruiser' => 'vanguard',
        'Large Cruiser' => 'vanguard',
        'Battlecruiser' => 'main',
        'Battleship' => 'main',
        'Aviation Battleship' => 'main',
        'Light Carrier' => 'main',
        'Aircraft Carrier' => 'main',
        'Monitor' => 'main',
        'Repair' => 'main',
        'Submarine' => 'submarine',
        'Aviation Submarine' => 'submarine',
        // Position depends on the individual ship; not enforced.
        'Munition Ship' => 'any',
        'Sailing Frigate' => 'any',
        'Guided-Missile Destroyer' => 'any',
    ];

    private const SHIP_TYPE_ALIASES = [
        'dd' => 'Destroyer', 'destroyer' => 'Destroyer',
        'cl' => 'Light Cruiser', 'light cruiser' => 'Light Cruiser',
        'ca' => 'Heavy Cruiser', 'heavy cruiser' => 'Heavy Cruiser',
        'cb' => 'Large Cruiser', 'large cruiser' => 'Large Cruiser',
        'bc' => 'Battlecruiser', 'battlecruiser' => 'Battlecruiser', 'battle cruiser' => 'Battlecruiser',
        'bb' => 'Battleship', 'battleship' => 'Battleship',
        'bbv' => 'Aviation Battleship', 'aviation battleship' => 'Aviation Battleship',
        'cvl' => 'Light Carrier', 'light carrier' => 'Light Carrier', 'light aircraft carrier' => 'Light Carrier',
        'cv' => 'Aircraft Carrier', 'aircraft carrier' => 'Aircraft Carrier', 'carrier' => 'Aircraft Carrier',
        'bm' => 'Monitor', 'monitor' => 'Monitor',
        'ar' => 'Repair', 'repair' => 'Repair', 'repair ship' => 'Repair',
        'ss' => 'Submarine', 'submarine' => 'Submarine',
        'ssv' => 'Aviation Submarine', 'aviation submarine' => 'Aviation Submarine', 'submarine carrier' => 'Aviation Submarine',
        'ae' => 'Munition Ship', 'munition ship' => 'Munition Ship',
        'ix' => 'Sailing Frigate', 'ixs' => 'Sailing Frigate', 'ixm' => 'Sailing Frigate', 'ixv' => 'Sailing Frigate',
        'sailing frigate' => 'Sailing Frigate', 'sailing frigate (submarine)' => 'Sailing Frigate',
        'sailing frigate (main)' => 'Sailing Frigate', 'sailing frigate (vanguard)' => 'Sailing Frigate',
        'ddg' => 'Guided-Missile Destroyer', 'guided-missile destroyer' => 'Guided-Missile Destroyer',
        'guided missile destroyer' => 'Guided-Missile Destroyer',
    ];

    private const FACTION_ALIASES = [
        'uss' => 'Eagle Union', 'eagle union' => 'Eagle Union',
        'hms' => 'Royal Navy', 'royal navy' => 'Royal Navy',
        'ijn' => 'Sakura Empire', 'sakura empire' => 'Sakura Empire',
        'kms' => 'Iron Blood', 'iron blood' => 'Iron Blood', 'ironblood' => 'Iron Blood',
        'roc' => 'Dragon Empery', 'pran' => 'Dragon Empery', 'dragon empery' => 'Dragon Empery',
        'sn' => 'Northern Parliament', 'northern parliament' => 'Northern Parliament',
        'ffnf' => 'Iris Libre', 'iris libre' => 'Iris Libre',
        'mnf' => 'Vichya Dominion', 'vichya dominion' => 'Vichya Dominion',
        'rn' => 'Sardegna Empire', 'sardegna empire' => 'Sardegna Empire',
        'mot' => 'Tempesta', 'tempesta' => 'Tempesta',
        'meta' => 'META',
        'universal' => 'Universal',
    ];

    /** Equipment type => category. Unknown types are accepted with category "other". */
    public const EQUIPMENT_TYPES = [
        'DD Gun' => 'weapon',
        'CL Gun' => 'weapon',
        'CA Gun' => 'weapon',
        'CB Gun' => 'weapon',
        'BB Gun' => 'weapon',
        'Torpedo' => 'weapon',
        'Submarine Torpedo' => 'weapon',
        'AA Gun' => 'weapon',
        'AA Gun (Time Fuze)' => 'weapon',
        'Fighter' => 'aircraft',
        'Dive Bomber' => 'aircraft',
        'Torpedo Bomber' => 'aircraft',
        'Seaplane' => 'aircraft',
        'Auxiliary' => 'auxiliary',
        'Anti-Submarine' => 'auxiliary',
        'Cargo' => 'auxiliary',
        'Augment Module' => 'augment',
    ];

    public const EQUIPMENT_CATEGORIES = ['weapon', 'aircraft', 'auxiliary', 'augment', 'other'];

    private const EQUIPMENT_TYPE_ALIASES = [
        'dd gun' => 'DD Gun', 'dd main gun' => 'DD Gun', 'destroyer gun' => 'DD Gun', 'artillery (destroyer)' => 'DD Gun',
        'cl gun' => 'CL Gun', 'cl main gun' => 'CL Gun', 'light cruiser gun' => 'CL Gun', 'artillery (light cruiser)' => 'CL Gun',
        'ca gun' => 'CA Gun', 'ca main gun' => 'CA Gun', 'heavy cruiser gun' => 'CA Gun', 'artillery (heavy cruiser)' => 'CA Gun',
        'cb gun' => 'CB Gun', 'cb main gun' => 'CB Gun', 'large cruiser gun' => 'CB Gun',
        'bb gun' => 'BB Gun', 'bb main gun' => 'BB Gun', 'battleship gun' => 'BB Gun', 'artillery (battleship)' => 'BB Gun',
        'torpedo' => 'Torpedo', 'torpedoes' => 'Torpedo',
        'submarine torpedo' => 'Submarine Torpedo', 'sub torpedo' => 'Submarine Torpedo', 'torpedo (submarine)' => 'Submarine Torpedo',
        'aa gun' => 'AA Gun', 'anti-air gun' => 'AA Gun', 'anti air gun' => 'AA Gun', 'aa' => 'AA Gun',
        'aa gun (time fuze)' => 'AA Gun (Time Fuze)', 'aa time fuze' => 'AA Gun (Time Fuze)', 'aa gun (fuze)' => 'AA Gun (Time Fuze)',
        'fighter' => 'Fighter', 'dive bomber' => 'Dive Bomber', 'torpedo bomber' => 'Torpedo Bomber',
        'seaplane' => 'Seaplane', 'reconnaissance' => 'Seaplane',
        'auxiliary' => 'Auxiliary', 'aux' => 'Auxiliary',
        'anti-submarine' => 'Anti-Submarine', 'asw' => 'Anti-Submarine', 'anti submarine' => 'Anti-Submarine',
        'cargo' => 'Cargo',
        'augment' => 'Augment Module', 'augment module' => 'Augment Module',
    ];

    public const FLEET_TYPES = ['surface', 'submarine'];
    public const FLEET_PURPOSES = ['general', 'campaign', 'event', 'exercise', 'operation_siren', 'commission', 'other'];
    public const FORMATIONS = ['line_ahead', 'double_line', 'diamond'];
    public const FLEET_POSITIONS = ['main', 'vanguard', 'submarine'];
    /** Maximum ships per position. */
    public const POSITION_CAPACITY = ['main' => 3, 'vanguard' => 3, 'submarine' => 3];
    /** Which positions each fleet type may use. */
    public const FLEET_TYPE_POSITIONS = ['surface' => ['main', 'vanguard'], 'submarine' => ['submarine']];

    public const MAX_SHIP_LEVEL = 125;
    public const MAX_AFFINITY = 200;
    public const MAX_LIMIT_BREAK = 3;
    public const MAX_STARS = 6;
    public const MAX_ENHANCEMENT = 13;
    /** Equipment slots per ship: 1-5 gear slots, 6 = augment module. */
    public const MAX_EQUIPMENT_SLOT = 6;

    public static function normalizeRarity(mixed $value, bool $equipment = false): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $key = Str::key((string) $value);
        $key = (string) preg_replace('/\s*[★☆*]+\s*$/u', '', $key);
        $rarity = self::RARITY_ALIASES[$key] ?? null;
        if ($rarity !== null && $equipment && !in_array($rarity, self::EQUIPMENT_RARITIES, true)) {
            return null;
        }
        return $rarity;
    }

    /**
     * @param array<int, string> $extraTypes hull types seen in the reference data
     */
    public static function normalizeShipType(mixed $value, array $extraTypes = []): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $key = Str::key($value);
        if (isset(self::SHIP_TYPE_ALIASES[$key])) {
            return self::SHIP_TYPE_ALIASES[$key];
        }
        foreach ($extraTypes as $type) {
            if (Str::key($type) === $key) {
                return Str::clean($type);
            }
        }
        return null;
    }

    /**
     * Factions are open-ended (collabs keep adding new ones): known
     * abbreviations are canonicalised, anything else is kept as typed.
     */
    public static function normalizeFaction(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = Str::clean($value);
        if ($clean === '') {
            return null;
        }
        return self::FACTION_ALIASES[Str::lower($clean)] ?? $clean;
    }

    public static function normalizeEquipmentType(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = Str::clean($value);
        if ($clean === '') {
            return null;
        }
        return self::EQUIPMENT_TYPE_ALIASES[Str::lower($clean)] ?? $clean;
    }

    public static function equipmentCategory(string $type): string
    {
        return self::EQUIPMENT_TYPES[$type] ?? 'other';
    }

    public static function positionForShipType(string $shipType): string
    {
        return self::SHIP_TYPES[$shipType] ?? 'any';
    }

    public static function normalizeEnumValue(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        return str_replace([' ', '-'], '_', Str::key($value));
    }

    /**
     * SQL CASE expression that orders rarities from low to high.
     */
    public static function raritySortSql(string $column): string
    {
        $sql = 'CASE ' . $column;
        foreach (self::RARITY_RANK as $rarity => $rank) {
            $sql .= " WHEN '" . $rarity . "' THEN " . $rank;
        }
        return $sql . ' ELSE 0 END';
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(): array
    {
        return [
            'ship_rarities' => self::SHIP_RARITIES,
            'equipment_rarities' => self::EQUIPMENT_RARITIES,
            'ship_types' => array_map(
                static fn (string $type, string $position): array => ['name' => $type, 'position' => $position],
                array_keys(self::SHIP_TYPES),
                array_values(self::SHIP_TYPES)
            ),
            'known_factions' => array_values(array_unique(array_values(self::FACTION_ALIASES))),
            'equipment_types' => array_map(
                static fn (string $type, string $category): array => ['name' => $type, 'category' => $category],
                array_keys(self::EQUIPMENT_TYPES),
                array_values(self::EQUIPMENT_TYPES)
            ),
            'equipment_categories' => self::EQUIPMENT_CATEGORIES,
            'fleet_types' => self::FLEET_TYPES,
            'fleet_purposes' => self::FLEET_PURPOSES,
            'formations' => self::FORMATIONS,
            'fleet_positions' => self::FLEET_POSITIONS,
            'position_capacity' => self::POSITION_CAPACITY,
            'fleet_type_positions' => self::FLEET_TYPE_POSITIONS,
            'limits' => [
                'max_ship_level' => self::MAX_SHIP_LEVEL,
                'max_affinity' => self::MAX_AFFINITY,
                'max_limit_break' => self::MAX_LIMIT_BREAK,
                'max_stars' => self::MAX_STARS,
                'max_enhancement' => self::MAX_ENHANCEMENT,
                'max_equipment_slot' => self::MAX_EQUIPMENT_SLOT,
            ],
        ];
    }
}
