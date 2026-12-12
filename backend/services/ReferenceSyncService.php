<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Exceptions\HttpException;
use App\Core\Logger;
use App\Core\Str;
use App\Repositories\AppMetaRepository;
use App\Repositories\ReferenceShipRepository;
use App\Repositories\ShipRepository;
use App\Repositories\SyncHistoryRepository;
use Throwable;

/**
 * Synchronises the reference ship catalogue from Lycoris-AzurAPI
 * (data/ships.json, an AzurAPI-compatible dataset generated from the
 * game's own data files for EN/JP/CN).
 *
 * - Only stored fields are kept (identity, rarity, hull, faction, stats,
 *   slots, skills, limit breaks, fleet tech, construction, sources).
 * - Each row carries a content hash; unchanged ships are skipped, so a
 *   re-sync only writes what actually changed.
 * - Values are copied verbatim (whitespace trimmed); nothing is invented.
 */
final class ReferenceSyncService
{
    public const SYNC_TYPE = 'reference_ships';

    private Database $db;
    private ReferenceShipRepository $reference;
    private ShipRepository $ships;
    private SyncHistoryRepository $sync;
    private AppMetaRepository $meta;
    private HttpClient $http;
    private Config $config;
    private Logger $logger;

    public function __construct(
        Database $db,
        ReferenceShipRepository $reference,
        ShipRepository $ships,
        SyncHistoryRepository $sync,
        AppMetaRepository $meta,
        HttpClient $http,
        Config $config,
        Logger $logger
    ) {
        $this->db = $db;
        $this->reference = $reference;
        $this->ships = $ships;
        $this->sync = $sync;
        $this->meta = $meta;
        $this->http = $http;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * Downloads the dataset unless the stored version is already current.
     *
     * @return array<string, mixed>
     */
    public function syncFromRemote(bool $force, ?int $tokenId, bool $prune = false): array
    {
        $this->prepareRuntime();
        $this->sync->failStale(self::SYNC_TYPE);

        $timeout = (int) $this->config->get('reference.http_timeout', 90);
        $maxBytes = (int) $this->config->get('reference.max_download_bytes', 52428800);
        $shipsUrl = (string) $this->config->get('reference.ships_url');
        $versionUrl = (string) $this->config->get('reference.version_url', '');

        $version = null;
        if ($versionUrl !== '') {
            try {
                $versionDoc = json_decode($this->http->get($versionUrl, 30, 65536), true);
                if (is_array($versionDoc) && isset($versionDoc['generatedAt']) && is_string($versionDoc['generatedAt'])) {
                    $version = Str::limit($versionDoc['generatedAt'], 40);
                }
            } catch (HttpException $e) {
                $this->logger->warning('Could not read reference version file', ['message' => $e->getMessage()]);
            }
        }

        $current = $this->meta->get(ReferenceService::META_VERSION);
        if (!$force && $version !== null && $version === $current && $this->reference->count() > 0) {
            $this->sync->record(self::SYNC_TYPE, 'success', $shipsUrl, ['processed' => 0], 'Already up to date (' . $version . ').', $tokenId);
            return [
                'status' => 'up_to_date',
                'data_version' => $version,
                'ships' => $this->reference->count(),
                'message' => 'Reference data is already up to date. Use force=1 to re-import it anyway.',
            ];
        }

        $json = $this->http->get($shipsUrl, $timeout, $maxBytes);
        return $this->syncFromJson($json, $version, $shipsUrl, $tokenId, $prune);
    }

    /**
     * Imports a ships.json document (downloaded or uploaded by an admin).
     *
     * With $prune, reference ships that are not in the document are removed.
     * Personal ships keep their game_id; they just lose the reference join.
     *
     * @return array<string, mixed>
     */
    public function syncFromJson(string $json, ?string $version, string $source, ?int $tokenId, bool $prune = false): array
    {
        $this->prepareRuntime();
        $started = microtime(true);
        $version = $version ?? 'sha1:' . substr(sha1($json), 0, 12);
        $syncId = $this->sync->start(self::SYNC_TYPE, $source, $tokenId);

        try {
            if (str_starts_with($json, "\xEF\xBB\xBF")) {
                $json = substr($json, 3);
            }
            try {
                $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new HttpException(422, 'invalid_reference_data', 'Reference data is not valid JSON: ' . $e->getMessage());
            }
            unset($json);
            if (!is_array($data)) {
                throw new HttpException(422, 'invalid_reference_data', 'Reference data must be a JSON object or list of ships.');
            }

            $hashes = $this->reference->contentHashes();
            $rows = [];
            $seen = [];
            $counts = ['processed' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'invalid' => 0];
            $invalidSamples = [];

            foreach ($data as $key => $ship) {
                $counts['processed']++;
                $row = $this->normalize($ship);
                if ($row === null || isset($seen[$row['game_id']])) {
                    $counts['invalid']++;
                    if (count($invalidSamples) < 10) {
                        $invalidSamples[] = is_array($ship) ? (string) ($ship['id'] ?? $key) : (string) $key;
                    }
                    continue;
                }
                $seen[$row['game_id']] = true;

                $existingHash = $hashes[$row['game_id']] ?? null;
                if ($existingHash === $row['content_hash']) {
                    $counts['unchanged']++;
                    continue;
                }
                $counts[$existingHash === null ? 'created' : 'updated']++;
                $row['data_version'] = $version;
                $rows[] = $row;
            }
            unset($data);

            if ($seen === []) {
                throw new HttpException(422, 'invalid_reference_data', 'No valid ships were found in the reference data.');
            }

            $obsolete = $prune ? array_keys(array_diff_key($hashes, $seen)) : [];
            $linked = $this->db->transaction(function () use ($rows, $version, $source, $obsolete): int {
                $this->reference->upsert($rows);
                $this->reference->deleteMany($obsolete);
                $this->meta->set(ReferenceService::META_VERSION, $version);
                $this->meta->set(ReferenceService::META_SYNCED_AT, gmdate('Y-m-d\TH:i:s\Z'));
                $this->meta->set(ReferenceService::META_SOURCE, Str::limit($source, 255));
                return $this->ships->linkToReference();
            });

            $summary = [
                'status' => 'synced',
                'data_version' => $version,
                'source' => $source,
                'ships_in_source' => $counts['processed'],
                'created' => $counts['created'],
                'updated' => $counts['updated'],
                'unchanged' => $counts['unchanged'],
                'removed' => count($obsolete),
                'invalid' => $counts['invalid'],
                'invalid_samples' => $invalidSamples,
                'personal_ships_linked' => $linked,
                'total_reference_ships' => $this->reference->count(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
            $this->sync->finish($syncId, 'success', [
                'processed' => $counts['processed'],
                'created' => $counts['created'],
                'updated' => $counts['updated'],
                'failed' => $counts['invalid'],
            ], sprintf('Reference ships synced (%d new, %d updated, %d unchanged, %d removed).', $counts['created'], $counts['updated'], $counts['unchanged'], count($obsolete)), [
                'data_version' => $version,
                'personal_ships_linked' => $linked,
            ]);
            $this->logger->info('Reference data synced', $summary);
            return $summary;
        } catch (Throwable $e) {
            $message = $e instanceof HttpException ? $e->getMessage() : 'Reference sync failed: internal error (see logs).';
            $this->sync->finish($syncId, 'failed', [], $message);
            throw $e;
        }
    }

    /**
     * Maps one Lycoris/AzurAPI ship object onto a ref_ships row.
     *
     * @return array<string, mixed>|null
     */
    private function normalize(mixed $ship): ?array
    {
        if (!is_array($ship) || !isset($ship['id']) || !is_scalar($ship['id']) || !ctype_digit((string) $ship['id'])) {
            return null;
        }
        $gameId = (int) $ship['id'];
        $names = is_array($ship['names'] ?? null) ? $ship['names'] : [];
        $nameEn = self::text($names['en'] ?? null, 100);
        $rarity = self::text($ship['rarity'] ?? null, 20);
        $hull = self::text($ship['hullType'] ?? null, 40);
        $faction = self::text($ship['nationality'] ?? null, 60);
        if ($gameId <= 0 || $gameId > 2147483647 || $nameEn === null || $rarity === null || $hull === null || $faction === null) {
            return null;
        }

        $stars = $ship['stars']['value'] ?? null;
        $row = [
            'game_id' => $gameId,
            'name_en' => $nameEn,
            'name_jp' => self::text($names['jp'] ?? null, 100),
            'name_cn' => self::text($names['cn'] ?? null, 100),
            'code' => self::text($names['code'] ?? null, 120),
            'rarity' => $rarity,
            'stars' => is_int($stars) && $stars >= 0 && $stars <= 255 ? $stars : null,
            'class_name' => self::text($ship['class'] ?? null, 100),
            'hull_type' => $hull,
            'retrofit_hull_type' => self::text($ship['retrofitHullType'] ?? null, 40),
            'faction' => $faction,
            'has_retrofit' => (bool) ($ship['retrofit'] ?? false),
            'thumbnail_url' => self::url($ship['thumbnail'] ?? null),
            'wiki_url' => self::url($ship['wikiUrl'] ?? null),
            'stats' => self::json($ship['stats'] ?? null),
            'slots' => self::json($ship['slots'] ?? null),
            'skills' => self::json($ship['skills'] ?? null),
            'limit_breaks' => self::json($ship['limitBreaks'] ?? null),
            'fleet_tech' => self::json($ship['fleetTech'] ?? null),
            'construction' => self::json($ship['construction'] ?? null),
            'obtained_from' => self::json($ship['obtainedFrom'] ?? null),
        ];
        $row['content_hash'] = sha1((string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $row;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $clean = Str::clean((string) $value);
        return $clean === '' ? null : Str::limit($clean, $max);
    }

    private static function url(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 255 || !preg_match('#^https://#i', $value)) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_URL) === false ? null : $value;
    }

    /**
     * @return array<mixed>|null
     */
    private static function json(mixed $value): ?array
    {
        return is_array($value) && $value !== [] ? $value : null;
    }

    private function prepareRuntime(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $wanted = (string) $this->config->get('reference.memory_limit', '512M');
        $current = (string) ini_get('memory_limit');
        if ($current !== '-1' && Str::iniBytes($current) < Str::iniBytes($wanted)) {
            @ini_set('memory_limit', $wanted);
        }
    }
}
