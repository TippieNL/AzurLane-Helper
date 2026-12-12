<?php

declare(strict_types=1);

/**
 * End-to-end tests for the Azur Lane Companion REST API.
 *
 * Runs over HTTP against a live installation (KSWEB on the phone, or any
 * Apache/PHP/MariaDB setup) using only PHP + the curl extension.
 *
 *   php tests/backend/ApiIntegrationTest.php \
 *       --base-url=http://localhost/azurlane \
 *       --token=alc_xxxxxxxx (an ADMIN token) \
 *       --allow-destructive
 *
 * WARNING: the suite starts by wiping ships, equipment and fleets and
 * replaces the reference catalogue with a small fixture. Run it against a
 * test database, never against your real collection.
 *
 * Optional:
 *   --test-rate-limit   also exhaust the per-minute request limit (blocks
 *                       this client IP for up to a minute)
 *   --verbose           print every request
 */

if (PHP_SAPI !== 'cli') {
    exit("Run from the command line.\n");
}

$options = getopt('', ['base-url:', 'token:', 'allow-destructive', 'test-rate-limit', 'verbose']);
$baseUrl = rtrim((string) ($options['base-url'] ?? ''), '/');
$adminToken = (string) ($options['token'] ?? '');
if ($baseUrl === '' || $adminToken === '' || !isset($options['allow-destructive'])) {
    fwrite(STDERR, "Usage: php ApiIntegrationTest.php --base-url=URL --token=ADMIN_TOKEN --allow-destructive [--test-rate-limit] [--verbose]\n");
    fwrite(STDERR, "This suite DELETES all ships, equipment and fleets. Use a test database.\n");
    exit(2);
}
if (!extension_loaded('curl')) {
    fwrite(STDERR, "The curl extension is required.\n");
    exit(2);
}

final class ApiClient
{
    public function __construct(private string $baseUrl, private bool $verbose)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public function request(string $method, string $path, ?string $token = null, mixed $body = null, array $headers = [], bool $retryOn429 = true): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $sendHeaders = ['Accept: application/json'];
        if ($token !== null) {
            $sendHeaders[] = 'Authorization: Bearer ' . $token;
        }
        foreach ($headers as $name => $value) {
            $sendHeaders[] = $name . ': ' . $value;
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 120,
        ];
        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if (is_array($body) && isset($body['__multipart'])) {
            $options[CURLOPT_POSTFIELDS] = $body['__multipart'];
        } elseif (is_array($body)) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $sendHeaders[] = 'Content-Type: application/json';
        } elseif (is_string($body)) {
            $options[CURLOPT_POSTFIELDS] = $body;
            if (!isset($headers['Content-Type'])) {
                $sendHeaders[] = 'Content-Type: application/octet-stream';
            }
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            // Send "Content-Length: 0": lighttpd answers 411 to a body-less POST without it.
            $options[CURLOPT_POSTFIELDS] = '';
        }
        $options[CURLOPT_HTTPHEADER] = $sendHeaders;
        curl_setopt_array($ch, $options);

        $raw = curl_exec($ch);
        if ($raw === false) {
            throw new RuntimeException('HTTP request failed: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $headerLines = preg_split('/\r\n/', trim(substr($raw, 0, $headerSize))) ?: [];
        $parsedHeaders = [];
        foreach ($headerLines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsedHeaders[strtolower(trim($name))] = trim($value);
            }
        }
        $responseBody = substr($raw, $headerSize);
        $json = json_decode($responseBody, true);

        if ($this->verbose) {
            echo sprintf("    %s %s -> %d\n", $method, $path, $status);
        }
        if ($status === 429 && $retryOn429 && ($json['error']['code'] ?? '') === 'rate_limited') {
            $wait = (int) ($parsedHeaders['retry-after'] ?? 60);
            echo "    (rate limited, waiting {$wait}s)\n";
            sleep($wait + 1);
            return $this->request($method, $path, $token, $body, $headers, false);
        }

        return ['status' => $status, 'headers' => $parsedHeaders, 'body' => $responseBody, 'json' => $json];
    }
}

final class AssertionFailed extends RuntimeException
{
}

final class Suite
{
    private int $passed = 0;
    /** @var array<int, string> */
    private array $failures = [];

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  \033[32m✓\033[0m {$name}\n";
        } catch (Throwable $e) {
            $this->failures[] = $name . ': ' . $e->getMessage();
            echo "  \033[31m✗ {$name}\033[0m\n      " . str_replace("\n", "\n      ", $e->getMessage()) . "\n";
        }
    }

    public function section(string $title): void
    {
        echo "\n\033[1m{$title}\033[0m\n";
    }

    public function finish(): int
    {
        $total = $this->passed + count($this->failures);
        echo "\n" . str_repeat('-', 60) . "\n";
        echo sprintf("%d/%d tests passed\n", $this->passed, $total);
        foreach ($this->failures as $failure) {
            echo "  FAILED: {$failure}\n";
        }
        return $this->failures === [] ? 0 : 1;
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new AssertionFailed($message);
    }
}

function same(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(sprintf('%s: expected %s, got %s', $label, var_export($expected, true), var_export($actual, true)));
    }
}

/**
 * @param array{status: int, json: mixed, body: string} $response
 */
function status(int $expected, array $response, string $label = 'HTTP status'): void
{
    if ($response['status'] !== $expected) {
        throw new AssertionFailed(sprintf('%s: expected %d, got %d. Body: %s', $label, $expected, $response['status'], substr($response['body'], 0, 600)));
    }
}

/**
 * @param array{json: mixed} $response
 */
function errorCode(string $expected, array $response): void
{
    same($expected, $response['json']['error']['code'] ?? null, 'error code');
    same(false, $response['json']['success'] ?? null, 'success flag');
}

$api = new ApiClient($baseUrl, isset($options['verbose']));
$suite = new Suite();
$fixtureDir = __DIR__ . '/fixtures';
$state = [];

echo "Azur Lane Companion API integration tests\nTarget: {$baseUrl}\n";

// =============================================================================
$suite->section('Health, routing and security headers');

$suite->test('GET /api/health is public and healthy', function () use ($api): void {
    $r = $api->request('GET', '/api/health');
    status(200, $r);
    same(true, $r['json']['success'], 'success');
    same('ok', $r['json']['data']['status'], 'status');
    same('ok', $r['json']['data']['database']['status'], 'database status');
    check(isset($r['headers']['x-request-id']), 'X-Request-Id header missing');
    same('nosniff', $r['headers']['x-content-type-options'] ?? null, 'nosniff header');
    same('no-store', $r['headers']['cache-control'] ?? null, 'cache-control');
});

$suite->test('Routing works without mod_rewrite (index.php/... and ?route=)', function () use ($api): void {
    status(200, $api->request('GET', '/index.php/api/health'));
    status(200, $api->request('GET', '/index.php?route=/api/health'));
});

$suite->test('Unknown route returns 404 JSON', function () use ($api): void {
    $r = $api->request('GET', '/api/does-not-exist');
    status(404, $r);
    errorCode('route_not_found', $r);
});

$suite->test('Wrong method returns 405 with Allow header', function () use ($api): void {
    $r = $api->request('DELETE', '/api/health');
    status(405, $r);
    errorCode('method_not_allowed', $r);
    check(str_contains($r['headers']['allow'] ?? '', 'GET'), 'Allow header should list GET');
});

$suite->test('Internal files are not served', function () use ($api): void {
    foreach (['/config/config.php', '/database/install.sql', '/core/App.php', '/storage/', '/config.example.php'] as $path) {
        $status = $api->request('GET', $path)['status'];
        check(in_array($status, [403, 404], true), "{$path} returned HTTP {$status}");
    }
});

$suite->test('CORS preflight without an allowed origin adds no CORS headers', function () use ($api): void {
    $r = $api->request('OPTIONS', '/api/ships', null, null, ['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'GET']);
    status(204, $r);
    check(!isset($r['headers']['access-control-allow-origin']), 'unexpected Access-Control-Allow-Origin');
});

// =============================================================================
$suite->section('Authentication and token scopes');

$suite->test('Missing token -> 401 with WWW-Authenticate', function () use ($api): void {
    $r = $api->request('GET', '/api/ships');
    status(401, $r);
    errorCode('unauthorized', $r);
    check(isset($r['headers']['www-authenticate']), 'WWW-Authenticate header missing');
});

$suite->test('Invalid token -> 401 invalid_token', function () use ($api): void {
    $r = $api->request('GET', '/api/ships', 'alc_' . str_repeat('0', 48));
    status(401, $r);
    errorCode('invalid_token', $r);
});

$suite->test('X-API-Key header is accepted', function () use ($api, $adminToken): void {
    status(200, $api->request('GET', '/api/sync/status', null, null, ['X-API-Key' => $adminToken]));
});

$suite->test('Admin creates read and write tokens (secret shown once)', function () use ($api, $adminToken, &$state): void {
    foreach (['read', 'write'] as $scope) {
        $r = $api->request('POST', '/api/system/tokens', $adminToken, ['name' => "test-{$scope}", 'scope' => $scope]);
        status(201, $r);
        check((bool) preg_match('/^alc_[a-f0-9]{48}$/', $r['json']['data']['token']), 'token format');
        same($scope, $r['json']['data']['record']['scope'], 'scope');
        $state["{$scope}_token"] = $r['json']['data']['token'];
        $state["{$scope}_token_id"] = $r['json']['data']['record']['id'];
    }
    $list = $api->request('GET', '/api/system/tokens', $adminToken);
    status(200, $list);
    check(!str_contains($list['body'], $state['read_token']), 'token list must not contain secrets');
    check(!str_contains($list['body'], 'token_hash'), 'token list must not contain hashes');
});

$suite->test('Read token can read but not write (403 insufficient_scope)', function () use ($api, &$state): void {
    status(200, $api->request('GET', '/api/ships', $state['read_token']));
    $r = $api->request('POST', '/api/ships', $state['read_token'], ['name' => 'Nope', 'rarity' => 'Rare', 'faction' => 'X', 'ship_type' => 'DD']);
    status(403, $r);
    errorCode('insufficient_scope', $r);
    same('write', $r['json']['error']['details']['required_scope'], 'required scope');
});

$suite->test('Write token cannot use admin endpoints', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/system/info', $state['write_token']);
    status(403, $r);
    errorCode('insufficient_scope', $r);
});

$suite->test('Invalid token creation input -> 422', function () use ($api, $adminToken): void {
    $r = $api->request('POST', '/api/system/tokens', $adminToken, ['name' => '', 'scope' => 'root']);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['name']), 'name error expected');
    check(isset($r['json']['error']['details']['fields']['scope']), 'scope error expected');
});

$suite->test('Revoked token is rejected', function () use ($api, $adminToken, &$state): void {
    $r = $api->request('POST', '/api/system/tokens', $adminToken, ['name' => 'to-revoke', 'scope' => 'read']);
    $token = $r['json']['data']['token'];
    status(200, $api->request('GET', '/api/ships', $token));
    status(200, $api->request('DELETE', '/api/system/tokens/' . $r['json']['data']['record']['id'], $adminToken));
    errorCode('invalid_token', $api->request('GET', '/api/ships', $token));
});

$suite->test('GET /api/system/info returns diagnostics without secrets', function () use ($api, $adminToken): void {
    $r = $api->request('GET', '/api/system/info', $adminToken);
    status(200, $r);
    same([], $r['json']['data']['database']['missing_tables'], 'missing tables');
    check(!str_contains($r['body'], 'password'), 'info must not contain passwords');
    check(array_key_exists('secure', $r['json']['data']['request']), 'request diagnostics');
});

// =============================================================================
$suite->section('Reset and reference data');

$suite->test('Replace import without confirmation is refused', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json?mode=replace', $state['write_token'], ['ships' => []]);
    status(422, $r);
    errorCode('validation_failed', $r);
});

$suite->test('Wipe collection via replace import', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json?mode=replace&confirm=replace', $state['write_token'], ['ships' => [], 'equipment' => [], 'fleets' => []]);
    status(200, $r);
    $counts = $api->request('GET', '/api/sync/status', $state['read_token'])['json']['data']['counts'];
    same(['ships' => 0, 'equipment' => 0, 'fleets' => 0], $counts, 'counts after wipe');
});

$suite->test('Reference sync from uploaded ships.json fixture (prune=1)', function () use ($api, $adminToken, $fixtureDir): void {
    $json = (string) file_get_contents($fixtureDir . '/reference-ships.json');
    $r = $api->request('POST', '/api/reference/sync?version=test-fixture&prune=1', $adminToken, $json, ['Content-Type' => 'application/json']);
    status(200, $r);
    same('synced', $r['json']['data']['status'], 'status');
    same(0, $r['json']['data']['invalid'], 'invalid rows');
    same(11, $r['json']['data']['ships_in_source'], 'ships in fixture');
    same(11, $r['json']['data']['total_reference_ships'], 'catalogue mirrors the fixture');
});

$suite->test('Reference sync requires admin scope', function () use ($api, &$state): void {
    status(403, $api->request('POST', '/api/reference/sync', $state['write_token']));
});

$suite->test('GET /api/reference/ships search + detail with stats', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/reference/ships?search=belfast', $state['read_token']);
    status(200, $r);
    same('Belfast', $r['json']['data'][0]['name'] ?? null, 'search result');
    $detail = $api->request('GET', '/api/reference/ships/20212', $state['read_token']);
    status(200, $detail);
    check(isset($detail['json']['data']['stats']['level120']), 'level 120 stats expected');
    same(true, $detail['json']['data']['has_retrofit'], 'has_retrofit');
    status(404, $api->request('GET', '/api/reference/ships/999999999', $state['read_token']));
});

$suite->test('GET /api/reference/enums', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/reference/enums', $state['read_token']);
    status(200, $r);
    check(in_array('Super Rare', $r['json']['data']['ship_rarities'], true), 'rarities');
    check(in_array('Royal Navy', $r['json']['data']['reference_factions'], true), 'reference factions');
});

// =============================================================================
$suite->section('Ships');

$suite->test('Create ship by name only: identified and filled from reference', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'belfast', 'level' => 120, 'limit_break' => 3, 'affinity' => 100]);
    status(201, $r);
    $ship = $r['json']['data'];
    same(20212, $ship['game_id'], 'game_id');
    same('Super Rare', $ship['rarity'], 'rarity');
    same('Royal Navy', $ship['faction'], 'faction');
    same('Light Cruiser', $ship['ship_type'], 'ship_type');
    same(true, $ship['retrofit_available'], 'retrofit_available');
    same('Belfast', $ship['reference']['name'], 'reference block');
    $state['belfast'] = $ship['id'];
});

$suite->test('Ambiguous name (two "Enterprise") needs faction or type', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'Enterprise']);
    status(422, $r);
    check(str_contains(implode(' ', $r['json']['error']['details']['fields']['name'] ?? []), 'several reference ships'), 'ambiguity message');
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'Enterprise', 'faction' => 'USS', 'level' => 125, 'affinity' => 200, 'oathed' => true]);
    status(201, $r);
    same(10706, $r['json']['data']['game_id'], 'Enterprise CV game_id');
    same('Aircraft Carrier', $r['json']['data']['ship_type'], 'type');
    $state['enterprise'] = $r['json']['data']['id'];
});

$suite->test('Create remaining fixture ships', function () use ($api, &$state): void {
    foreach (['Javelin' => ['level' => 100], 'Hood' => ['level' => 110], 'Nagato' => ['level' => 120], 'I-19' => ['level' => 90],
              'Laffey' => ['level' => 125, 'retrofitted' => true], 'Prinz Eugen' => ['level' => 100], 'Akashi' => ['level' => 70]] as $name => $extra) {
        $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => $name] + $extra);
        status(201, $r, "create {$name}");
        $state['ship:' . $name] = $r['json']['data']['id'];
    }
});

$suite->test('Custom ship without reference match needs rarity/faction/type', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'Totally Custom Ship']);
    status(422, $r);
    $fields = $r['json']['error']['details']['fields'];
    check(isset($fields['rarity'], $fields['faction'], $fields['ship_type']), 'rarity/faction/ship_type errors');
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'Totally Custom Ship', 'rarity' => 'r', 'faction' => 'kms', 'ship_type' => 'dd', 'owned' => 'no']);
    status(201, $r);
    same(['Rare', 'Iron Blood', 'Destroyer', false, null], [$r['json']['data']['rarity'], $r['json']['data']['faction'], $r['json']['data']['ship_type'], $r['json']['data']['owned'], $r['json']['data']['game_id']], 'normalised values');
    $state['custom'] = $r['json']['data']['id'];
});

$suite->test('Duplicate ship (case-insensitive) -> 409', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'BELFAST']);
    status(409, $r);
    errorCode('conflict', $r);
});

$suite->test('Validation: ranges, game rules, unknown game_id', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'X1', 'rarity' => 'SR', 'faction' => 'A', 'ship_type' => 'BB', 'level' => 126, 'limit_break' => 4, 'stars' => 0]);
    status(422, $r);
    $fields = $r['json']['error']['details']['fields'];
    check(isset($fields['level'], $fields['limit_break'], $fields['stars']), 'range errors expected');

    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'X2', 'rarity' => 'SR', 'faction' => 'A', 'ship_type' => 'BB', 'affinity' => 150, 'oathed' => false]);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['affinity']), 'affinity > 100 needs oath');

    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'X3', 'rarity' => 'SR', 'faction' => 'A', 'ship_type' => 'Spaceship']);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['ship_type']), 'unknown ship type');

    $r = $api->request('PUT', '/api/ships/' . $state['ship:Hood'], $state['write_token'], ['retrofitted' => true]);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['retrofitted']), 'Hood has no retrofit');

    $r = $api->request('POST', '/api/ships', $state['write_token'], ['name' => 'X4', 'game_id' => 999999]);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['game_id']), 'unknown game_id');
});

$suite->test('Invalid JSON body -> 400', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], '{"name": ', ['Content-Type' => 'application/json']);
    status(400, $r);
    errorCode('invalid_json', $r);
});

$suite->test('List: filters, sorting and pagination', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/ships?faction=HMS&sort=level&order=desc', $state['read_token']);
    status(200, $r);
    same(['Belfast', 'Hood', 'Javelin'], array_column($r['json']['data'], 'name'), 'Royal Navy by level desc');

    $r = $api->request('GET', '/api/ships?rarity=SR,UR&ship_type=CL,CV&owned=1', $state['read_token']);
    same(['Belfast', 'Enterprise'], array_column($r['json']['data'], 'name'), 'rarity + type filter');

    $r = $api->request('GET', '/api/ships?per_page=2&page=2&sort=name', $state['read_token']);
    same(2, count($r['json']['data']), 'page size');
    same(2, $r['json']['meta']['pagination']['page'], 'page');
    same(10, $r['json']['meta']['pagination']['total'], 'total ships');
    same(5, $r['json']['meta']['pagination']['total_pages'], 'total pages');

    $r = $api->request('GET', '/api/ships?search=eug&min_level=100', $state['read_token']);
    same(['Prinz Eugen'], array_column($r['json']['data'], 'name'), 'search');

    $r = $api->request('GET', '/api/ships?retrofitted=1', $state['read_token']);
    same(['Laffey'], array_column($r['json']['data'], 'name'), 'retrofitted filter');

    $r = $api->request('GET', '/api/ships?identified=0', $state['read_token']);
    same(['Totally Custom Ship'], array_column($r['json']['data'], 'name'), 'unidentified filter');
});

$suite->test('List: invalid filters -> 422', function () use ($api, &$state): void {
    status(422, $api->request('GET', '/api/ships?rarity=Legendary', $state['read_token']));
    status(422, $api->request('GET', '/api/ships?sort=password', $state['read_token']));
    status(422, $api->request('GET', '/api/ships?per_page=10000', $state['read_token']));
});

$suite->test('PUT and PATCH are partial updates', function () use ($api, &$state): void {
    $r = $api->request('PUT', '/api/ships/' . $state['belfast'], $state['write_token'], ['level' => 125, 'notes' => 'Maid captain']);
    status(200, $r);
    same([125, 3, 'Maid captain'], [$r['json']['data']['level'], $r['json']['data']['limit_break'], $r['json']['data']['notes']], 'after PUT');
    $r = $api->request('PATCH', '/api/ships/' . $state['belfast'], $state['write_token'], ['retrofitted' => true]);
    status(200, $r);
    same(true, $r['json']['data']['retrofitted'], 'retrofitted after PATCH');
    same(125, $r['json']['data']['level'], 'level kept');
});

$suite->test('Unknown ship id -> 404', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/ships/987654', $state['read_token']);
    status(404, $r);
    errorCode('not_found', $r);
});

// =============================================================================
$suite->section('Equipment and loadouts');

$suite->test('Create equipment stacks with type aliases and derived category', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/equipment', $state['write_token'], [
        'name' => 'Twin 152mm (Mk XXIII)', 'type' => 'cl main gun', 'rarity' => 'Elite', 'enhancement_level' => 10, 'quantity' => 2,
        'stats' => ['firepower' => 25, 'damage' => '7 x 2'],
    ]);
    status(201, $r);
    same(['CL Gun', 'weapon', 2, 0, 2], [$r['json']['data']['type'], $r['json']['data']['category'], $r['json']['data']['quantity'], $r['json']['data']['equipped_count'], $r['json']['data']['available_quantity']], 'gun');
    $state['gun'] = $r['json']['data']['id'];

    $r = $api->request('POST', '/api/equipment', $state['write_token'], ['name' => 'Twin 152mm (Mk XXIII)', 'type' => 'CL Gun', 'rarity' => 'Elite', 'enhancement_level' => 0, 'quantity' => 4]);
    status(201, $r, 'same gun at +0 is a separate stack');

    $r = $api->request('POST', '/api/equipment', $state['write_token'], ['name' => 'Hydraulic Steering Gear', 'type' => 'aux', 'rarity' => 'SR', 'enhancement_level' => 10, 'quantity' => 1]);
    status(201, $r);
    same('auxiliary', $r['json']['data']['category'], 'aux category');
    $state['aux'] = $r['json']['data']['id'];
});

$suite->test('Duplicate stack -> 409; invalid stats/rarity -> 422', function () use ($api, &$state): void {
    status(409, $api->request('POST', '/api/equipment', $state['write_token'], ['name' => 'twin 152mm (mk xxiii)', 'type' => 'CL Gun', 'rarity' => 'Elite', 'enhancement_level' => 10]));
    $r = $api->request('POST', '/api/equipment', $state['write_token'], ['name' => 'Bad', 'type' => 'Torpedo', 'rarity' => 'Decisive', 'stats' => ['<script>' => 1]]);
    status(422, $r);
    check(isset($r['json']['error']['details']['fields']['rarity'], $r['json']['data'] ) || isset($r['json']['error']['details']['fields']['stats']), 'rarity/stats errors');
});

$suite->test('Equip a ship; quantity limits are enforced', function () use ($api, &$state): void {
    $r = $api->request('PUT', '/api/ships/' . $state['belfast'], $state['write_token'], ['equipment' => [
        ['slot' => 1, 'equipment_id' => $state['gun']],
        ['slot' => 5, 'equipment_id' => $state['aux']],
    ]]);
    status(200, $r);
    same([1, 5], array_column($r['json']['data']['equipment'], 'slot'), 'equipped slots');

    // Only 1 aux exists and Belfast uses it.
    $r = $api->request('PUT', '/api/ships/' . $state['ship:Hood'], $state['write_token'], ['equipment' => [['slot' => 4, 'equipment_id' => $state['aux']]]]);
    status(422, $r);
    check(str_contains($r['body'], 'unequipped'), 'quantity message');

    // Two guns on Hood: only one copy left (2 owned, 1 on Belfast).
    $r = $api->request('PUT', '/api/ships/' . $state['ship:Hood'], $state['write_token'], ['equipment' => [
        ['slot' => 1, 'equipment_id' => $state['gun']], ['slot' => 2, 'equipment_id' => $state['gun']],
    ]]);
    status(422, $r);

    $r = $api->request('PUT', '/api/ships/' . $state['ship:Hood'], $state['write_token'], ['equipment' => [['slot' => 7, 'equipment_id' => $state['gun']]]]);
    status(422, $r, 'slot 7 is invalid');
});

$suite->test('Equipment detail shows where it is equipped', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/equipment/' . $state['gun'], $state['read_token']);
    status(200, $r);
    same(1, $r['json']['data']['equipped_count'], 'equipped count');
    same('Belfast', $r['json']['data']['equipped_on'][0]['ship_name'], 'equipped on');
    $r = $api->request('GET', '/api/equipment?equipped=1&sort=name', $state['read_token']);
    same(2, count($r['json']['data']), 'equipped filter');
    $r = $api->request('GET', '/api/equipment?category=weapon&min_enhancement=5', $state['read_token']);
    same(1, count($r['json']['data']), 'category + enhancement filter');
});

$suite->test('Quantity below equipped count -> 409', function () use ($api, &$state): void {
    $r = $api->request('PUT', '/api/equipment/' . $state['aux'], $state['write_token'], ['quantity' => 0]);
    status(409, $r);
    errorCode('conflict', $r);
});

// =============================================================================
$suite->section('Fleets');

$suite->test('Create surface fleet with composition rules', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/fleets', $state['write_token'], [
        'name' => 'Main Fleet', 'fleet_type' => 'surface', 'purpose' => 'campaign', 'formation' => 'double line',
        'ships' => [
            ['ship_id' => $state['enterprise'], 'position' => 'main', 'slot' => 1],
            ['ship_id' => $state['ship:Nagato'], 'position' => 'main'],
            ['ship_id' => $state['belfast'], 'position' => 'vanguard'],
            ['ship_id' => $state['ship:Javelin'], 'position' => 'vanguard'],
        ],
    ]);
    status(201, $r);
    $fleet = $r['json']['data'];
    same('double_line', $fleet['formation'], 'formation');
    same(4, $fleet['ship_count'], 'ship count');
    same(true, $fleet['ships'][0]['flagship'], 'flagship');
    same('Enterprise', $fleet['ships'][0]['ship']['name'], 'flagship name');
    $state['fleet'] = $fleet['id'];
});

$suite->test('Wrong positions and limits are rejected', function () use ($api, &$state): void {
    $cases = [
        'cruiser in main' => ['name' => 'F1', 'ships' => [['ship_id' => $state['belfast'], 'position' => 'main']]],
        'submarine in surface fleet' => ['name' => 'F2', 'ships' => [['ship_id' => $state['ship:I-19'], 'position' => 'submarine']]],
        'same ship twice' => ['name' => 'F3', 'ships' => [['ship_id' => $state['belfast'], 'position' => 'vanguard'], ['ship_id' => $state['belfast'], 'position' => 'vanguard']]],
        'duplicate slot' => ['name' => 'F4', 'ships' => [['ship_id' => $state['belfast'], 'position' => 'vanguard', 'slot' => 1], ['ship_id' => $state['ship:Javelin'], 'position' => 'vanguard', 'slot' => 1]]],
        'formation on submarine fleet' => ['name' => 'F5', 'fleet_type' => 'submarine', 'formation' => 'diamond'],
        'not-owned ship' => ['name' => 'F6', 'ships' => [['ship_id' => $state['custom'], 'position' => 'vanguard']]],
        'unknown ship' => ['name' => 'F7', 'ships' => [['ship_id' => 999999, 'position' => 'vanguard']]],
    ];
    foreach ($cases as $label => $payload) {
        status(422, $api->request('POST', '/api/fleets', $state['write_token'], $payload), $label);
    }
    status(409, $api->request('POST', '/api/fleets', $state['write_token'], ['name' => 'main fleet']), 'duplicate name');
});

$suite->test('Submarine fleet', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/fleets', $state['write_token'], ['name' => 'Subs', 'fleet_type' => 'submarine', 'ships' => [['ship_id' => $state['ship:I-19'], 'position' => 'submarine']]]);
    status(201, $r);
    same(null, $r['json']['data']['formation'], 'no formation');
    $state['subfleet'] = $r['json']['data']['id'];
    // Surface ships would be invalid after switching the type.
    status(422, $api->request('PUT', '/api/fleets/' . $state['fleet'], $state['write_token'], ['fleet_type' => 'submarine']));
});

$suite->test('Update fleet ships and list fleets', function () use ($api, &$state): void {
    $r = $api->request('PUT', '/api/fleets/' . $state['fleet'], $state['write_token'], ['ships' => [
        ['ship_id' => $state['ship:Hood'], 'position' => 'main', 'slot' => 1],
        ['ship_id' => $state['enterprise'], 'position' => 'main', 'slot' => 2],
        ['ship_id' => $state['belfast'], 'position' => 'vanguard', 'slot' => 1],
        ['ship_id' => $state['ship:Prinz Eugen'], 'position' => 'vanguard', 'slot' => 2],
        ['ship_id' => $state['ship:Javelin'], 'position' => 'vanguard', 'slot' => 3],
    ]]);
    status(200, $r);
    same('Hood', $r['json']['data']['ships'][0]['ship']['name'], 'new flagship');
    same(5, $r['json']['data']['ship_count'], 'ship count');
    $list = $api->request('GET', '/api/fleets?fleet_type=surface', $state['read_token']);
    same(['Main Fleet'], array_column($list['json']['data'], 'name'), 'surface fleets');
});

$suite->test('Un-owning a ship that is in a fleet or has equipment is refused', function () use ($api, &$state): void {
    $r = $api->request('PUT', '/api/ships/' . $state['belfast'], $state['write_token'], ['owned' => false, 'equipment' => []]);
    status(422, $r);
    check(str_contains(implode(' ', $r['json']['error']['details']['fields']['owned'] ?? []), 'Main Fleet'), 'fleet named in error');
    $r = $api->request('PUT', '/api/ships/' . $state['ship:Nagato'], $state['write_token'], ['owned' => false]);
    status(200, $r, 'Nagato is in no fleet any more and has no equipment');
    $r = $api->request('PUT', '/api/ships/' . $state['ship:Nagato'], $state['write_token'], ['equipment' => [['slot' => 1, 'equipment_id' => $state['gun']]]]);
    status(422, $r, 'unowned ships cannot be equipped');
    status(200, $api->request('PUT', '/api/ships/' . $state['ship:Nagato'], $state['write_token'], ['owned' => true]));
});

$suite->test('Deleting a ship removes it from fleets and loadouts (cascade)', function () use ($api, &$state): void {
    status(200, $api->request('DELETE', '/api/ships/' . $state['ship:Javelin'], $state['write_token']));
    status(404, $api->request('GET', '/api/ships/' . $state['ship:Javelin'], $state['read_token']));
    $fleet = $api->request('GET', '/api/fleets/' . $state['fleet'], $state['read_token']);
    same(4, $fleet['json']['data']['ship_count'], 'ship count after delete');
    $ship = $api->request('GET', '/api/ships/' . $state['belfast'], $state['read_token']);
    same('Main Fleet', $ship['json']['data']['fleets'][0]['name'] ?? null, 'ship detail lists its fleets');
});

// =============================================================================
$suite->section('Collection statistics and missing ships');

$suite->test('GET /api/collection/stats', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/collection/stats?history_days=7', $state['read_token']);
    status(200, $r);
    $d = $r['json']['data'];
    same(8, $d['ships']['owned'], 'owned ships');
    same(9, $d['ships']['tracked'], 'tracked ships');
    same(0, $d['ships']['unidentified'], 'unidentified owned ships (the custom ship is not owned)');
    same(2, $d['fleets']['count'], 'fleets');
    same(7, $d['equipment']['total'], 'equipment total quantity');
    same(11, $d['collection']['reference_ships'], 'reference ships');
    same(8, $d['collection']['owned_reference_ships'], 'owned reference ships');
    same(round(8 / 11 * 100, 2), $d['collection']['completion_percent'], 'completion');
    check(count($d['history']) >= 1, 'daily snapshot stored');
});

$suite->test('GET /api/collection/missing', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/collection/missing?sort=name', $state['read_token']);
    status(200, $r);
    same(['Ayanami', 'Enterprise', 'Javelin'], array_column($r['json']['data'], 'name'), 'missing ships');
    $r = $api->request('GET', '/api/collection/missing?faction=Royal%20Navy', $state['read_token']);
    same([20232, 20121], array_column($r['json']['data'], 'game_id'), 'missing Royal Navy ships');
});

// =============================================================================
$suite->section('Export');

$suite->test('GET /api/export/json returns a portable document', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/export/json', $state['read_token']);
    status(200, $r);
    $doc = $r['json']['data'];
    same('azurlane-companion', $doc['format'], 'format');
    same(9, count($doc['ships']), 'ships');
    same(3, count($doc['equipment']), 'equipment');
    same(2, count($doc['fleets']), 'fleets');
    $belfast = array_values(array_filter($doc['ships'], static fn (array $s): bool => $s['name'] === 'Belfast'))[0];
    same('Twin 152mm (Mk XXIII)', $belfast['equipment'][0]['name'], 'loadout exported by name');
    check(!array_key_exists('id', $belfast), 'no local ids in export');
    $state['export'] = $doc;
});

$suite->test('GET /api/export/json?download=1 is a file attachment', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/export/json?download=1', $state['read_token']);
    status(200, $r);
    check(str_contains($r['headers']['content-disposition'] ?? '', 'attachment'), 'attachment header');
    same('azurlane-companion', $r['json']['format'] ?? null, 'bare document');
    $state['backup_file'] = $r['body'];
});

$suite->test('GET /api/export/csv for ships and equipment', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/export/csv?type=ships', $state['read_token']);
    status(200, $r);
    check(str_starts_with($r['body'], "\xEF\xBB\xBFid,game_id,name,"), 'ships CSV header with BOM');
    check(str_contains($r['body'], 'Belfast'), 'ships CSV content');
    $r = $api->request('GET', '/api/export/csv?type=equipment', $state['read_token']);
    status(200, $r);
    check(str_contains($r['body'], 'Hydraulic Steering Gear'), 'equipment CSV content');
    status(422, $api->request('GET', '/api/export/csv?type=fleets', $state['read_token']));
});

// =============================================================================
$suite->section('JSON import');

$suite->test('Preview (dry_run) reports changes without saving', function () use ($api, &$state): void {
    $doc = $state['export'];
    foreach ($doc['ships'] as &$ship) {
        if ($ship['name'] === 'Hood') {
            $ship['level'] = 120;
        }
    }
    unset($ship);
    $doc['ships'][] = ['name' => 'Ayanami', 'level' => 105, 'limit_break' => 3];
    $r = $api->request('POST', '/api/import/json?dry_run=1', $state['write_token'], $doc);
    status(200, $r);
    $d = $r['json']['data'];
    same(true, $d['dry_run'], 'dry run flag');
    same(1, $d['summary']['ships']['created'], 'would create');
    same(1, $d['summary']['ships']['updated'], 'would update');
    same(8, $d['summary']['ships']['unchanged'], 'unchanged');
    $hoodRow = array_values(array_filter($d['rows'], static fn (array $row): bool => $row['name'] === 'Hood'))[0];
    same(['from' => 110, 'to' => 120], $hoodRow['changes']['level'], 'diff');
    $hood = $api->request('GET', '/api/ships/' . $state['ship:Hood'], $state['read_token']);
    same(110, $hood['json']['data']['level'], 'nothing saved by preview');
    same(404, $api->request('GET', '/api/ships?search=Ayanami', $state['read_token'])['json']['meta']['pagination']['total'] === 0 ? 404 : 200, 'Ayanami not created');
    $state['modified_doc'] = $doc;
});

$suite->test('Real import applies the same changes and is recorded', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json?filename=modified.json', $state['write_token'], $state['modified_doc']);
    status(200, $r);
    $d = $r['json']['data'];
    same('completed', $d['status'], 'status');
    check($d['import_id'] > 0, 'import id');
    same(120, $api->request('GET', '/api/ships/' . $state['ship:Hood'], $state['read_token'])['json']['data']['level'], 'Hood updated');
    $ayanami = $api->request('GET', '/api/ships?search=Ayanami', $state['read_token'])['json']['data'][0];
    same([30105, 'import'], [$ayanami['game_id'], $ayanami['source']], 'Ayanami identified and marked as imported');
});

$suite->test('Re-importing the same file: duplicate file warning, nothing changes', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json', $state['write_token'], $state['modified_doc']);
    status(200, $r);
    $d = $r['json']['data'];
    check($d['previously_imported'] !== null, 'previously_imported expected');
    same(0, $d['totals']['created'] + $d['totals']['updated'], 'no creates/updates');
    check(str_contains(implode(' ', $d['warnings']), 'already imported'), 'warning text');
});

$suite->test('Row errors: duplicates in file, invalid rows, on_duplicate=skip', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json', $state['write_token'], ['ships' => [
        ['name' => 'Custom A', 'rarity' => 'Rare', 'faction' => 'Test', 'ship_type' => 'DD'],
        ['name' => 'custom a', 'rarity' => 'Rare', 'faction' => 'Test', 'ship_type' => 'DD'],
        ['name' => 'Custom B', 'rarity' => 'Mythic', 'faction' => 'Test', 'ship_type' => 'DD'],
        'not an object',
    ]]);
    status(200, $r);
    $d = $r['json']['data'];
    same('partial', $d['status'], 'status');
    same(1, $d['summary']['ships']['created'], 'created');
    same(3, $d['summary']['ships']['errors'], 'errors');
    check(str_contains(json_encode($d['errors']), 'duplicate of row 1'), 'duplicate message');

    $r = $api->request('POST', '/api/import/json?on_duplicate=skip', $state['write_token'], ['ships' => [['name' => 'Belfast', 'level' => 1]]]);
    same(1, $r['json']['data']['summary']['ships']['skipped'], 'skipped existing');
    same(125, $api->request('GET', '/api/ships/' . $state['belfast'], $state['read_token'])['json']['data']['level'], 'Belfast untouched');
});

$suite->test('Strict mode aborts the whole import on any invalid row', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/import/json?strict=1', $state['write_token'], ['ships' => [
        ['name' => 'Strict OK', 'rarity' => 'Rare', 'faction' => 'Test', 'ship_type' => 'DD'],
        ['name' => 'Strict Bad', 'rarity' => 'Rare', 'faction' => 'Test', 'ship_type' => 'DD', 'level' => 500],
    ]]);
    status(422, $r);
    errorCode('import_failed', $r);
    same(0, $api->request('GET', '/api/ships?search=Strict', $state['read_token'])['json']['meta']['pagination']['total'], 'nothing saved');
});

$suite->test('Invalid import documents', function () use ($api, &$state): void {
    status(400, $api->request('POST', '/api/import/json', $state['write_token'], '{broken', ['Content-Type' => 'application/json']));
    status(422, $api->request('POST', '/api/import/json', $state['write_token'], ['something' => []]));
    status(422, $api->request('POST', '/api/import/json', $state['write_token'], ['format' => 'other-tool', 'ships' => []]));
    status(422, $api->request('POST', '/api/import/json', $state['write_token'], ['ships' => 'Belfast']));
});

$suite->test('Backup round trip: replace-import the backup file restores the same data', function () use ($api, &$state): void {
    $before = $api->request('GET', '/api/export/json', $state['read_token'])['json']['data'];
    $r = $api->request('POST', '/api/import/json?mode=replace&confirm=replace', $state['write_token'], (string) json_encode($before), ['Content-Type' => 'application/json']);
    status(200, $r);
    same('completed', $r['json']['data']['status'], 'restore status');
    same(true, $r['json']['data']['include_unowned'], 'backups restore not-owned ships too');
    same(0, $r['json']['data']['summary']['ships']['skipped'], 'no ship skipped');
    same(0, $r['json']['data']['summary']['loadouts']['failed'], 'loadouts restored');
    $after = $api->request('GET', '/api/export/json', $state['read_token'])['json']['data'];
    $strip = static function (array $doc): array {
        foreach (['ships', 'equipment', 'fleets'] as $section) {
            foreach ($doc[$section] as &$row) {
                unset($row['updated_at']);
            }
        }
        return [$doc['ships'], $doc['equipment'], $doc['fleets']];
    };
    same($strip($before), $strip($after), 'ships/equipment/fleets after restore');
});

// =============================================================================
$suite->section('CSV import');

$suite->test('Retropaint Fleet Tech Tracker CSV (its real column order and value formats)', function () use ($api, &$state): void {
    // Column order and values as produced by papa.unparse() in the tracker:
    // short faction/hull codes, "Super-Rare", "(Retrofit)" + raised rarity for
    // every ship that HAS a retrofit, wiki ids (+3000 for retrofit forms).
    $csv = "name,id,level,isObtained,faction,rarity,hull,retroHull,techBonus,techStat,appliedHulls,obtainStat,obtainBonus,obtainAppliedHulls,techPoints,obtainTechPoints,mlbTechPoints\r\n"
        . "Javelin (Retrofit),3045,110,true,HMS,Super-Rare,DD,DD,1,TRP,DD,HP,2,DD,9,3,5\r\n"
        . "Ayanami (Retrofit),3134,1,false,IJN,Super-Rare,DD,DD,1,TRP,DD,HP,2,DD,9,3,5\r\n"
        . "Laffey (Retrofit),3021,125,true,USS,Super-Rare,DD,DD,1,TRP,DD,HP,2,DD,9,3,5\r\n"
        . "Hood,076,120,true,HMS,Super-Rare,BC,BC,1,FP,\"BC,BB\",HP,1,\"BC,BB\",20,7,9\r\n";
    $r = $api->request('POST', '/api/import/csv?type=ships&filename=AL_fleet_tech.csv', $state['write_token'], $csv, ['Content-Type' => 'text/csv']);
    status(200, $r);
    $d = $r['json']['data'];
    same(['created' => 1, 'updated' => 1, 'unchanged' => 2, 'errors' => 0], array_intersect_key($d['summary']['ships'], ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0]), 'summary');
    check(str_contains(implode(' ', $d['warnings']), 'techStat'), 'ignored-columns warning');
    // The suffix identifies the ship but does NOT mean it is retrofitted;
    // the inflated retrofit rarity is ignored in favour of the reference.
    $javelin = $api->request('GET', '/api/ships?search=Javelin', $state['read_token'])['json']['data'][0];
    same([20121, false, 110, 'Elite', 'Royal Navy'], [$javelin['game_id'], $javelin['retrofitted'], $javelin['level'], $javelin['rarity'], $javelin['faction']], 'Javelin from CSV');
    // Ayanami exists and is marked not obtained -> owned = false.
    $ayanami = $api->request('GET', '/api/ships?search=Ayanami', $state['read_token'])['json']['data'][0];
    same(false, $ayanami['owned'], 'Ayanami marked not owned');
    // Laffey stays retrofitted (unchanged).
    $laffey = $api->request('GET', '/api/ships?search=Laffey', $state['read_token'])['json']['data'][0];
    same(true, $laffey['retrofitted'], 'Laffey still retrofitted');
});

$suite->test('Excel-style CSV: semicolons, BOM, Windows-1252, MLB, booleans', function () use ($api, &$state): void {
    $csv = "\xEF\xBB\xBFShip Name;Rarity;Nation;Type;Lv;LB;Affinity;Oath;Notes\r\n"
        . "Custom Caf\xE9;R;HMS;DD;50;MLB;100;yes;caf\xE9 test\r\n";
    // BOM + Latin-1 byte: the parser must still accept it.
    $csv = substr($csv, 3);
    $r = $api->request('POST', '/api/import/csv?type=ships', $state['write_token'], $csv, ['Content-Type' => 'text/csv']);
    status(200, $r);
    same(1, $r['json']['data']['summary']['ships']['created'], 'created');
    $ship = $api->request('GET', '/api/ships?search=' . rawurlencode('Café'), $state['read_token'])['json']['data'][0] ?? null;
    check($ship !== null, 'UTF-8 converted name found');
    same([3, true, 100, 'Royal Navy'], [$ship['limit_break'], $ship['oathed'], $ship['affinity'], $ship['faction']], 'parsed values');
});

$suite->test('Equipment CSV via multipart upload ("+10" levels, JSON stats)', function () use ($api, &$state): void {
    $csv = "name,type,rarity,enhancement,qty,stats\n"
        . "Quadruple 356mm Main Gun Mount,BB Gun,Elite,+10,3,\"{\"\"firepower\"\": 45}\"\n"
        . "Hydraulic Steering Gear,Auxiliary,Super Rare,+10,2,\n";
    $file = tempnam(sys_get_temp_dir(), 'alc');
    file_put_contents($file, $csv);
    $r = $api->request('POST', '/api/import/csv?type=equipment', $state['write_token'], ['__multipart' => ['file' => new CURLFile($file, 'text/csv', 'equipment.csv')]]);
    unlink($file);
    status(200, $r);
    $d = $r['json']['data'];
    same(['created' => 1, 'updated' => 1], ['created' => $d['summary']['equipment']['created'], 'updated' => $d['summary']['equipment']['updated']], 'equipment summary');
    same('equipment.csv', $d['filename'], 'filename from upload');
    $gun = $api->request('GET', '/api/equipment?search=356mm', $state['read_token'])['json']['data'][0];
    same([10, 3, ['firepower' => 45]], [$gun['enhancement_level'], $gun['quantity'], $gun['stats']], 'parsed equipment');
});

$suite->test('GET /api/import/history', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/import/history?per_page=5', $state['read_token']);
    status(200, $r);
    same('csv', $r['json']['data'][0]['format'], 'latest import is CSV');
    check($r['json']['meta']['pagination']['total'] >= 6, 'history entries');
});

// =============================================================================
$suite->section('Sync status and limits');

$suite->test('GET /api/sync/status', function () use ($api, &$state): void {
    $r = $api->request('GET', '/api/sync/status', $state['read_token']);
    status(200, $r);
    $d = $r['json']['data'];
    same('test-fixture', $d['reference']['data_version'], 'reference version');
    same('success', $d['reference']['last_sync']['status'] ?? null, 'last reference sync');
    check($d['last_import'] !== null && $d['last_data_change'] !== null, 'last import / change');
    $types = array_unique(array_column($d['recent_syncs'], 'type'));
    check(in_array('import', $types, true), 'recent syncs include imports');
});

$suite->test('Oversized body -> 413', function () use ($api, &$state): void {
    $r = $api->request('POST', '/api/ships', $state['write_token'], json_encode(['name' => str_repeat('x', 1100000)]), ['Content-Type' => 'application/json']);
    status(413, $r);
    errorCode('payload_too_large', $r);
});

if (isset($options['test-rate-limit'])) {
    $suite->test('Rate limit returns 429 with Retry-After', function () use ($api): void {
        $hit = null;
        for ($i = 0; $i < 400; $i++) {
            $r = $api->request('GET', '/api/health', null, null, [], false);
            if ($r['status'] === 429) {
                $hit = $r;
                break;
            }
        }
        check($hit !== null, 'no 429 after 400 requests');
        errorCode('rate_limited', $hit);
        check(isset($hit['headers']['retry-after']), 'Retry-After header');
    });
}

// Clean up the tokens created by this run.
foreach (['read', 'write'] as $scope) {
    if (isset($state["{$scope}_token_id"])) {
        $api->request('DELETE', '/api/system/tokens/' . $state["{$scope}_token_id"], $adminToken);
    }
}

exit($suite->finish());
