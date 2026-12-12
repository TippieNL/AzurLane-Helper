<?php

declare(strict_types=1);

namespace App\Models;

/**
 * A planned fleet with its ship assignments (position + slot).
 */
final class Fleet extends Model
{
    public int $id;
    public string $name;
    public string $fleetType;
    public string $purpose;
    public ?string $formation;
    public ?string $notes;
    public ?string $createdAt;
    public ?string $updatedAt;
    /** @var array<int, array<string, mixed>> */
    public array $ships = [];

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $fleet = new self();
        $fleet->id = (int) $row['id'];
        $fleet->name = (string) $row['name'];
        $fleet->fleetType = (string) $row['fleet_type'];
        $fleet->purpose = (string) $row['purpose'];
        $fleet->formation = $row['formation'] ?? null;
        $fleet->notes = $row['notes'] ?? null;
        $fleet->createdAt = self::iso($row['created_at'] ?? null);
        $fleet->updatedAt = self::iso($row['updated_at'] ?? null);
        return $fleet;
    }

    /**
     * Converts joined fleet_ships + ships rows into assignment entries.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function assignmentFromRow(array $row): array
    {
        return [
            'position' => (string) $row['position'],
            'slot' => (int) $row['slot'],
            'flagship' => $row['position'] === 'main' && (int) $row['slot'] === 1,
            'ship' => [
                'id' => (int) $row['ship_id'],
                'game_id' => self::nullableInt($row['game_id'] ?? null),
                'name' => (string) $row['name'],
                'ship_type' => (string) $row['ship_type'],
                'rarity' => (string) $row['rarity'],
                'faction' => (string) $row['faction'],
                'level' => (int) $row['level'],
                'limit_break' => (int) $row['limit_break'],
                'retrofitted' => (bool) $row['retrofitted'],
                'thumbnail_url' => $row['ref_thumbnail_url'] ?? null,
            ],
        ];
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'fleet_type' => $this->fleetType,
            'purpose' => $this->purpose,
            'formation' => $this->formation,
            'notes' => $this->notes,
            'ship_count' => count($this->ships),
            'ships' => $this->ships,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
