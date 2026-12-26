<?php
declare(strict_types=1);

/**
 * Grid lineage mirror for the Phyrian family tree.
 * Never calls OpenSim: a stub stands in for vaak_lineage_export. Use a disposable
 * PostgreSQL DSN for integration checks or SQLite for standalone runs.
 */
$apiDir = dirname(__DIR__);
require_once $apiDir . '/ap-phyrian.php';
require_once $apiDir . '/ap-phyrian-bridge.php';

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $label;
    }
};

$check(!function_exists('ap_phyrian_bridge_lineage_sync'), 'shared bridge excludes the CLI importer');
require_once $apiDir . '/ap-phyrian-lineage-sync.php';

$a = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$b = 'BBBBBBBB-BBBB-BBBB-BBBB-BBBBBBBBBBBB';
$export = ['players' => [
    ['avatar_uuid' => $a, 'avatar_name' => "  Ada\n <i>Gridborn</i> ", 'parent_uuid' => $b, 'strain' => 'Grid Tide', 'generation' => 99, 'imprinted_at' => '2026-10-18T10:00:00Z'],
    ['avatar_uuid' => $b, 'avatar_name' => 'Bex Root', 'parent_uuid' => 'not-a-uuid', 'strain' => 'Grid Tide', 'generation' => 0, 'imprinted_at' => '2026-10-18 12:00:00'],
    ['avatar_uuid' => $a, 'avatar_name' => 'Duplicate', 'strain' => 'X'],
    ['avatar_uuid' => 'bogus', 'avatar_name' => 'Bad', 'strain' => 'X'],
    ['avatar_uuid' => 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'parent_uuid' => 'cccccccc-cccc-cccc-cccc-cccccccccccc', 'strain' => 'Self', 'imprinted_at' => '2026-10-18T12:00:00+02:00'],
    'junk',
]];
$rows = ap_phyrian_bridge_normalize_lineage($export);
$fixture = json_decode(file_get_contents($apiDir . '/fixtures/phyrian-lineage.json'), true, 512, JSON_THROW_ON_ERROR);
$check(ap_phyrian_bridge_normalize_lineage($fixture['export']) === $fixture['expected'], 'Rust and PHP share normalization examples');
if (function_exists('curl_init')) {
    foreach ([400, 404, 409] as $status) {
        $check(ap_phyrian_lineage_worker_result($status, 0, false) === null, "pre-dispatch rejection $status allows fallback");
    }
    $check(ap_phyrian_lineage_worker_result(0, CURLE_COULDNT_CONNECT, false) === null, 'refused connection permits PHP');
    foreach ([[0, CURLE_OPERATION_TIMEDOUT], [200, 0], [401, 0], [422, 0], [500, 0]] as [$http, $errno]) {
        $check((ap_phyrian_lineage_worker_result($http, $errno, '{}')['ok'] ?? null) === false, "no second writer after ambiguous or failed import $http");
    }
    $result = ap_phyrian_lineage_worker_result(200, 0, '{"ok":true,"rows":2,"worlds":false}');
    $check($result === ['ok' => true, 'rows' => 2, 'worlds' => false], 'optional world failure is still a successful import');
}
$check(count($rows) === 3, 'bad uuids, duplicates and junk are dropped');
$check($rows[0]['avatar_name'] === 'Ada Gridborn', 'names are stripped and collapsed');
$check($rows[0]['parent_uuid'] === strtolower($b), 'parent uuids are lowercased');
$check($rows[0]['generation'] === 10 && $rows[1]['generation'] === 1, 'generation is clamped');
$check($rows[1]['parent_uuid'] === null && $rows[2]['parent_uuid'] === null, 'bad or self parents become none');
$check($rows[0]['imprinted_at'] === '2026-10-18T10:00:00Z' && $rows[2]['imprinted_at'] === '2026-10-18T12:00:00+02:00', 'explicit-offset timestamps are kept');
$check($rows[1]['imprinted_at'] === null, 'naive timestamps are dropped instead of guessed');
$check(ap_phyrian_bridge_normalize_lineage([]) === [] && ap_phyrian_bridge_normalize_lineage(['players' => 'x']) === [], 'missing players list normalizes to nothing');

$dsn = getenv('PHYRIAN_LINEAGE_TEST_PG_DSN') ?: 'sqlite::memory:';
if ($dsn !== 'sqlite::memory:' && !str_starts_with($dsn, 'pgsql:')) {
    throw new InvalidArgumentException('Expected a PostgreSQL fixture DSN');
}
$db = new PDO($dsn);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
    // Missing-table tests must never fall through to a persistent mirror.
    $db->exec('SET search_path TO pg_temp, pg_catalog');
}
$db->exec('CREATE TEMP TABLE phyrian_grid_lineage (avatar_uuid TEXT PRIMARY KEY, avatar_name TEXT, parent_uuid TEXT, strain TEXT, generation INTEGER, imprinted_at TIMESTAMPTZ, synced_at TIMESTAMPTZ)');
$db->exec("CREATE TEMP TABLE phyrian_grid_lineage_worlds (avatar_uuid TEXT PRIMARY KEY, world TEXT NOT NULL DEFAULT 'opensim')");
$db->exec("INSERT INTO phyrian_grid_lineage (avatar_uuid, avatar_name, strain, generation) VALUES ('dddddddd-dddd-dddd-dddd-dddddddddddd', 'Stale', 'Old', 1)");

$calls = [];
$ok = static function (string $action, array $body) use (&$calls, $a, $b): array {
    $calls[] = $action;
    return ['ok' => true, 'http' => 200, 'data' => ['ok' => true, 'players' => [
        ['avatar_uuid' => $a, 'avatar_name' => 'Ada', 'parent_uuid' => $b, 'strain' => 'Grid Tide', 'generation' => 3, 'imprinted_at' => '2026-10-18T10:00:00Z'],
        ['avatar_uuid' => $b, 'avatar_name' => 'Bex', 'strain' => 'Grid Tide', 'generation' => 2, 'world' => 'sl'],
    ]]];
};
$res = ap_phyrian_bridge_lineage_sync($db, $ok);
$check(!empty($res['ok']) && $res['rows'] === 2 && $calls === ['vaak_lineage_export'], 'sync calls the export once and stores its rows');
$stored = $db->query('SELECT avatar_uuid, parent_uuid FROM phyrian_grid_lineage ORDER BY avatar_uuid')->fetchAll(PDO::FETCH_KEY_PAIR);
$check(count($stored) === 2 && !isset($stored['dddddddd-dddd-dddd-dddd-dddddddddddd']), 'sync replaces stale rows');
$check(($stored[$a] ?? '') === strtolower($b), 'parent link is stored');
$worlds = $db->query('SELECT avatar_uuid, world FROM phyrian_grid_lineage_worlds')->fetchAll(PDO::FETCH_KEY_PAIR);
$check(($worlds[strtolower($b)] ?? '') === 'sl' && ($worlds[strtolower($a)] ?? '') === 'opensim', 'world is stored, defaulting to opensim');
$check(($res['worlds'] ?? null) === true, 'sync reports the worlds were stored');
$check(ap_phyrian_bridge_lineage_world('', 'Visitor Name @hg.osgrid.org') === 'hypergrid', 'an @ name without a world reads as hypergrid');
$check(ap_phyrian_bridge_lineage_world('mars', 'Plain Name') === 'opensim', 'an unknown world falls back to opensim');
$check(ap_phyrian_bridge_lineage_world('both', 'Plain Name') === 'both', 'a grid avatar linked to Second Life keeps both');

$missing = static fn (string $action, array $body): array => ['ok' => false, 'http' => 400, 'error' => 'Unknown action.'];
$res = ap_phyrian_bridge_lineage_sync($db, $missing);
$check(empty($res['ok']) && (int) $db->query('SELECT COUNT(*) FROM phyrian_grid_lineage')->fetchColumn() === 2, 'a grid without the export changes nothing');
$noList = static fn (string $action, array $body): array => ['ok' => true, 'http' => 200, 'data' => ['ok' => true]];
$res = ap_phyrian_bridge_lineage_sync($db, $noList);
$check(empty($res['ok']) && (int) $db->query('SELECT COUNT(*) FROM phyrian_grid_lineage')->fetchColumn() === 2, 'a response without players does not wipe the mirror');

$invalid = static fn (): array => ['ok' => true, 'data' => ['players' => [['avatar_uuid' => 'invalid']]]];
$res = ap_phyrian_bridge_lineage_sync($db, $invalid);
$check(empty($res['ok']) && (int) $db->query('SELECT COUNT(*) FROM phyrian_grid_lineage')->fetchColumn() === 2, 'invalid-only export preserves the tree');

$db->exec('DROP TABLE phyrian_grid_lineage_worlds');
$res = ap_phyrian_bridge_lineage_sync($db, $ok);
$check(!empty($res['ok']) && $res['worlds'] === false && !$db->inTransaction(), 'missing world migration leaves the tree usable');

// Fail after the DELETE and first insert, so rollback must restore both original rows.
$conflict = static function (string $action, array $body) use ($ok): array {
    $export = $ok($action, $body);
    $export['data']['players'][0]['avatar_name'] = 'Changed';
    $export['data']['players'][1]['avatar_name'] = 'Changed';
    return $export;
};
$db->exec('CREATE UNIQUE INDEX fixture_distinct_names ON phyrian_grid_lineage (avatar_name)');
$res = ap_phyrian_bridge_lineage_sync($db, $conflict);
$check(empty($res['ok']) && !$db->inTransaction(), 'a store failure rolls back and reports');
$check($db->query('SELECT avatar_name FROM phyrian_grid_lineage ORDER BY avatar_uuid')->fetchAll(PDO::FETCH_COLUMN) === ['Ada', 'Bex'], 'failed import preserves previous mirror');

if ($failures !== []) {
    fwrite(STDERR, "phyrian-grid-lineage-smoke FAIL\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "phyrian-grid-lineage-smoke PASS ({$checks} checks)\n";
