<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Exceptions\NotFoundException;
use App\Core\Pagination;
use App\Core\QueryFilter;
use App\Core\Rule;
use App\Core\Validator;
use App\Models\GameData;
use App\Models\Model;
use App\Repositories\AppMetaRepository;
use App\Repositories\ReferenceShipRepository;

/**
 * Read access to the reference catalogue (game data, not personal data).
 */
final class ReferenceService
{
    public const META_VERSION = 'reference.ships.version';
    public const META_SYNCED_AT = 'reference.ships.synced_at';
    public const META_SOURCE = 'reference.ships.source';

    private ReferenceShipRepository $reference;
    private AppMetaRepository $meta;

    public function __construct(ReferenceShipRepository $reference, AppMetaRepository $meta)
    {
        $this->reference = $reference;
        $this->meta = $meta;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function list(array $query, Pagination $page, bool $onlyMissing = false): array
    {
        $params = Validator::validate($query, [
            'search' => Rule::string(1, 100),
            'faction' => Rule::string(1, 500),
            'rarity' => Rule::string(1, 200),
            'ship_type' => Rule::string(1, 300),
            'has_retrofit' => Rule::bool(),
            'sort' => Rule::enum(array_keys(ReferenceShipRepository::sortColumns())),
            'order' => Rule::enum(['asc', 'desc'])->normalize(static fn ($v) => is_string($v) ? strtolower($v) : null),
        ], true);

        $filter = new QueryFilter();
        if (isset($params['search'])) {
            $filter->whereContains(['r.name_en', 'r.name_jp', 'r.name_cn', 'r.code'], (string) $params['search']);
        }
        if (isset($params['faction'])) {
            $filter->whereIn('r.faction', array_map(
                static fn (string $f): string => (string) GameData::normalizeFaction($f),
                ShipService::splitList((string) $params['faction'])
            ));
        }
        if (isset($params['rarity'])) {
            $filter->whereIn('r.rarity', array_map(
                static fn (string $r): string => GameData::normalizeRarity($r) ?? $r,
                ShipService::splitList((string) $params['rarity'])
            ));
        }
        if (isset($params['ship_type'])) {
            $hullTypes = $this->reference->hullTypes();
            $filter->whereIn('r.hull_type', array_map(
                static fn (string $t): string => GameData::normalizeShipType($t, $hullTypes) ?? $t,
                ShipService::splitList((string) $params['ship_type'])
            ));
        }
        if (isset($params['has_retrofit'])) {
            $filter->where('r.has_retrofit = ?', $params['has_retrofit'] ? 1 : 0);
        }

        $sort = (string) ($params['sort'] ?? 'name');
        $order = (string) ($params['order'] ?? 'asc');
        $result = $this->reference->search($filter, $sort, $order, $page, $onlyMissing);

        $applied = $params;
        unset($applied['sort'], $applied['order']);
        return [
            'items' => array_map([self::class, 'presentSummary'], $result['rows']),
            'meta' => [
                'pagination' => $page->meta($result['total']),
                'filters' => (object) $applied,
                'sort' => ['by' => $sort, 'order' => $order],
                'reference' => $this->status(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $gameId): array
    {
        $row = $this->reference->find($gameId);
        if ($row === null) {
            throw new NotFoundException('Reference ship not found.');
        }
        return self::presentDetail($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $meta = $this->meta->getMany([self::META_VERSION, self::META_SYNCED_AT, self::META_SOURCE]);
        return [
            'ships' => $this->reference->count(),
            'data_version' => $meta[self::META_VERSION],
            'last_synced_at' => $meta[self::META_SYNCED_AT],
            'source' => $meta[self::META_SOURCE],
            'provider' => 'Lycoris-AzurAPI (unofficial community data, GPL-3.0)',
        ];
    }

    /**
     * Allowed values for clients (dropdowns, validation), including the
     * factions and hull types present in the synced reference data.
     *
     * @return array<string, mixed>
     */
    public function enums(): array
    {
        $enums = GameData::describe();
        $enums['reference_factions'] = $this->reference->factions();
        $enums['reference_ship_types'] = $this->reference->hullTypes();
        return $enums;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function presentSummary(array $row): array
    {
        return [
            'game_id' => (int) $row['game_id'],
            'name' => (string) $row['name_en'],
            'names' => ['en' => $row['name_en'], 'jp' => $row['name_jp'], 'cn' => $row['name_cn'], 'code' => $row['code']],
            'rarity' => (string) $row['rarity'],
            'stars' => Model::nullableInt($row['stars']),
            'class' => $row['class_name'],
            'ship_type' => (string) $row['hull_type'],
            'retrofit_ship_type' => $row['retrofit_hull_type'],
            'faction' => (string) $row['faction'],
            'has_retrofit' => (bool) $row['has_retrofit'],
            'thumbnail_url' => $row['thumbnail_url'],
            'wiki_url' => $row['wiki_url'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function presentDetail(array $row): array
    {
        return self::presentSummary($row) + [
            'stats' => Model::decodeJson($row['stats'] ?? null),
            'slots' => Model::decodeJson($row['slots'] ?? null),
            'skills' => Model::decodeJson($row['skills'] ?? null),
            'limit_breaks' => Model::decodeJson($row['limit_breaks'] ?? null),
            'fleet_tech' => Model::decodeJson($row['fleet_tech'] ?? null),
            'construction' => Model::decodeJson($row['construction'] ?? null),
            'obtained_from' => Model::decodeJson($row['obtained_from'] ?? null),
            'data_version' => $row['data_version'] ?? null,
            'synced_at' => Model::iso($row['synced_at'] ?? null),
        ];
    }
}
