<?php

declare(strict_types=1);

namespace App\Models;

/**
 * One equipment stack in the inventory: identical gear at the same
 * enhancement level, with the number of copies owned.
 */
final class Equipment extends Model
{
    public const WRITABLE = [
        'game_id', 'name', 'category', 'equipment_type', 'rarity', 'enhancement_level', 'quantity', 'stats',
        'notes', 'source', 'ocr_confidence',
    ];

    public int $id;
    public ?int $gameId;
    public string $name;
    public string $category;
    public string $type;
    public string $rarity;
    public int $enhancementLevel;
    public int $quantity;
    /** @var array<string, mixed>|null */
    public ?array $stats;
    public ?string $notes;
    public string $source;
    public ?float $ocrConfidence;
    public ?string $createdAt;
    public ?string $updatedAt;
    public int $equippedCount = 0;
    /** @var array<int, array<string, mixed>>|null */
    public ?array $equippedOn = null;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $item = new self();
        $item->id = (int) $row['id'];
        $item->gameId = self::nullableInt($row['game_id'] ?? null);
        $item->name = (string) $row['name'];
        $item->category = (string) $row['category'];
        $item->type = (string) $row['equipment_type'];
        $item->rarity = (string) $row['rarity'];
        $item->enhancementLevel = (int) $row['enhancement_level'];
        $item->quantity = (int) $row['quantity'];
        $item->stats = self::decodeJson($row['stats'] ?? null);
        $item->notes = $row['notes'] ?? null;
        $item->source = (string) ($row['source'] ?? 'manual');
        $item->ocrConfidence = self::nullableFloat($row['ocr_confidence'] ?? null);
        $item->createdAt = self::iso($row['created_at'] ?? null);
        $item->updatedAt = self::iso($row['updated_at'] ?? null);
        $item->equippedCount = (int) ($row['equipped_count'] ?? 0);
        return $item;
    }

    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'game_id' => $this->gameId,
            'name' => $this->name,
            'category' => $this->category,
            'type' => $this->type,
            'rarity' => $this->rarity,
            'enhancement_level' => $this->enhancementLevel,
            'quantity' => $this->quantity,
            'equipped_count' => $this->equippedCount,
            'available_quantity' => max(0, $this->quantity - $this->equippedCount),
            'stats' => $this->stats === [] ? null : $this->stats,
            'notes' => $this->notes,
            'source' => $this->source,
            'ocr_confidence' => $this->ocrConfidence,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
        if ($this->equippedOn !== null) {
            $data['equipped_on'] = $this->equippedOn;
        }
        return $data;
    }
}
