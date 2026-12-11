<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A ship in the player's personal collection.
 *
 * Reference data (stats, skills, slots) lives in ref_ships and is attached as
 * the separate "reference" block so personal and reference data never mix.
 */
final class Ship extends Model
{
    /** Columns that may be written through the API. */
    public const WRITABLE = [
        'game_id', 'name', 'rarity', 'faction', 'ship_type', 'level', 'experience', 'stars', 'limit_break',
        'retrofitted', 'affinity', 'oathed', 'owned', 'notes', 'source', 'ocr_confidence',
    ];

    public int $id;
    public ?int $gameId;
    public string $name;
    public string $rarity;
    public string $faction;
    public string $shipType;
    public int $level;
    public int $experience;
    public int $stars;
    public int $limitBreak;
    public bool $retrofitted;
    public int $affinity;
    public bool $oathed;
    public bool $owned;
    public ?string $notes;
    public string $source;
    public ?float $ocrConfidence;
    public ?string $createdAt;
    public ?string $updatedAt;
    /** From the reference join: null when the ship is not linked to reference data. */
    public ?bool $retrofitAvailable = null;
    public ?string $thumbnailUrl = null;
    /** @var array<int, array<string, mixed>>|null */
    public ?array $equipment = null;
    /** @var array<int, array<string, mixed>>|null */
    public ?array $fleets = null;
    /** @var array<string, mixed>|null */
    public ?array $reference = null;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $ship = new self();
        $ship->id = (int) $row['id'];
        $ship->gameId = self::nullableInt($row['game_id'] ?? null);
        $ship->name = (string) $row['name'];
        $ship->rarity = (string) $row['rarity'];
        $ship->faction = (string) $row['faction'];
        $ship->shipType = (string) $row['ship_type'];
        $ship->level = (int) $row['level'];
        $ship->experience = (int) $row['experience'];
        $ship->stars = (int) $row['stars'];
        $ship->limitBreak = (int) $row['limit_break'];
        $ship->retrofitted = (bool) $row['retrofitted'];
        $ship->affinity = (int) $row['affinity'];
        $ship->oathed = (bool) $row['oathed'];
        $ship->owned = (bool) $row['owned'];
        $ship->notes = $row['notes'] ?? null;
        $ship->source = (string) ($row['source'] ?? 'manual');
        $ship->ocrConfidence = self::nullableFloat($row['ocr_confidence'] ?? null);
        $ship->createdAt = self::iso($row['created_at'] ?? null);
        $ship->updatedAt = self::iso($row['updated_at'] ?? null);
        if (array_key_exists('ref_has_retrofit', $row)) {
            $ship->retrofitAvailable = self::nullableBool($row['ref_has_retrofit']);
            $ship->thumbnailUrl = $row['ref_thumbnail_url'] ?? null;
        }
        return $ship;
    }

    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'game_id' => $this->gameId,
            'name' => $this->name,
            'rarity' => $this->rarity,
            'faction' => $this->faction,
            'ship_type' => $this->shipType,
            'level' => $this->level,
            'experience' => $this->experience,
            'stars' => $this->stars,
            'limit_break' => $this->limitBreak,
            'retrofitted' => $this->retrofitted,
            'retrofit_available' => $this->retrofitAvailable,
            'affinity' => $this->affinity,
            'oathed' => $this->oathed,
            'owned' => $this->owned,
            'notes' => $this->notes,
            'source' => $this->source,
            'ocr_confidence' => $this->ocrConfidence,
            'thumbnail_url' => $this->thumbnailUrl,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
        if ($this->equipment !== null) {
            $data['equipment'] = $this->equipment;
        }
        if ($this->fleets !== null) {
            $data['fleets'] = $this->fleets;
        }
        if ($this->equipment !== null || $this->reference !== null) {
            $data['reference'] = $this->reference;
        }
        return $data;
    }
}
