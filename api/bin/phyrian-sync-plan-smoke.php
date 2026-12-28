<?php
declare(strict_types=1);
// Fresh loopback PostgreSQL only. No OpenSim credentials or requests.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_sync_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Expected local vaak_sync_fixture and VAAK_WORKER_BIN');
}
require dirname(__DIR__) . '/ap-phyrian-sync-plan.php';
require dirname(__DIR__) . '/ap-phyrian-bridge.php';
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_column_exists(): bool { return false; }
function mirror_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
function native_plan(int $owner, int $limit): array {
    $row = ap_db()->query("SELECT pg_backend_pid(), 'phyrian_bridge_links'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $plan = ap_rust_worker_exchange('phyrian-sync-plan', [
        '--backend', (string)$row[0], '--table', (string)$row[1],
        '--owner', (string)$owner, '--limit', (string)$limit
    ], static fn() => throw new RuntimeException('Unexpected operation'));
    mirror_check($plan !== null && array_keys($plan) === ['ids'], 'native ID-only response');
    return $plan['ids'];
}
$checks = 0;
if ($db->query("SELECT to_regclass('phyrian_bridge_links')")->fetchColumn() !== null) {
    throw new RuntimeException('Expected an empty fixture');
}
ap_phyrian_bridge_migrate();
mirror_check(native_plan(0, 200) === [], 'empty');
$db->exec("INSERT INTO phyrian_bridge_links(owner_user_id, avatar_uuid, last_synced_at)
    SELECT n, 'fixture-'||n, CASE WHEN n <= 200 THEN now() ELSE NULL END FROM generate_series(1, 2010) n;
    UPDATE phyrian_bridge_links SET status='pending' WHERE owner_user_id=201;
    UPDATE phyrian_bridge_links SET unlinked_at=now() WHERE owner_user_id=202;
    UPDATE phyrian_bridge_links SET last_synced_at=now()-interval '1 day' WHERE owner_user_id=200");
mirror_check(native_plan(0, 200) === range(203,402), 'fresh low IDs cannot crowd out untouched links');
mirror_check(native_plan(0, 0) === [203], 'minimum');
mirror_check(count(native_plan(0, 5000)) === 2000, 'maximum');
mirror_check(native_plan(201, 20) === [] && native_plan(202, 20) === [], 'pending and unlinked');
mirror_check(native_plan(1, 20) === [1], 'targeted fresh link remains available for force');
$db->exec("UPDATE phyrian_bridge_links SET last_synced_at=now() WHERE owner_user_id BETWEEN 203 AND 402");
mirror_check(native_plan(0, 200) === range(403,602), 'next batch progresses');
$db->exec("UPDATE phyrian_bridge_links SET last_synced_at=now() WHERE owner_user_id > 402");
$expected = [200,1,2,3];
mirror_check(native_plan(0,4) === $expected, 'oldest then stable IDs');
foreach (['1','0'] as $flag) {
    putenv('VAAK_RUST_PHYRIAN_SYNC_PLAN='.$flag);
    mirror_check(ap_phyrian_sync_owners($db,0,4) === $expected, 'adapter parity');
    mirror_check(ap_phyrian_sync_owners($db,200,1) === [200], 'targeted parity');
}
putenv('VAAK_RUST_PHYRIAN_SYNC_PLAN=1');
$db->beginTransaction();
$db->exec("UPDATE phyrian_bridge_links SET unlinked_at=now() WHERE owner_user_id=200");
mirror_check(ap_phyrian_sync_owners($db,200,1) === [], 'transaction visibility');
$result = ap_phyrian_bridge_sync_from_opensim(200, true);
mirror_check(!$result['ok'] && !empty($result['skipped']), 'unlink after planning blocks forced dispatch');
$db->rollBack();
mirror_check(!empty(ap_phyrian_bridge_sync_from_opensim(1)['skipped']), 'fresh link skips');
// Invalid fixture UUIDs exercise the real failure path without grid I/O.
$db->exec("UPDATE phyrian_bridge_links SET last_synced_at=NULL");
$first = native_plan(0,200);
foreach ($first as $id) {
    $result = ap_phyrian_sync_attempt($db, $id, false);
    if (!empty($result['ok'])) throw new RuntimeException('Expected failed mirror');
}
mirror_check((int)$db->query("SELECT count(*) FROM phyrian_bridge_links
    WHERE sync_failures=1 AND last_synced_at IS NULL")->fetchColumn() === 200, 'failures leave success untouched');
foreach (['1','0'] as $flag) {
    putenv('VAAK_RUST_PHYRIAN_SYNC_PLAN='.$flag);
    mirror_check(ap_phyrian_sync_owners($db,0,200) === range(203,402), 'full failed batch rotates');
    mirror_check(ap_phyrian_sync_owners($db,0,1,true) === [203], 'bulk force respects cooldown');
    mirror_check(ap_phyrian_sync_owners($db,1,1) === [], 'target respects cooldown');
    mirror_check(ap_phyrian_sync_owners($db,1,1,true) === [1], 'targeted force bypass');
    mirror_check(ap_phyrian_sync_owners($db,202,1,true) === [], 'force still requires link');
}
putenv('VAAK_RUST_PHYRIAN_SYNC_PLAN=1');
foreach ([10,20,40,80,120,120] as $minutes) {
    $db->exec("UPDATE phyrian_bridge_links SET sync_failed_at=now()-interval '$minutes minutes'+interval '30 seconds' WHERE owner_user_id=1");
    mirror_check(native_plan(1,1) === [], 'before deadline');
    $db->exec("UPDATE phyrian_bridge_links SET sync_failed_at=now()-interval '$minutes minutes' WHERE owner_user_id=1");
    mirror_check(native_plan(1,1) === [1], 'due again');
    ap_phyrian_sync_attempt($db,1,false);
}
$old = ap_phyrian_bridge_link_for_user(1);
$db->exec("UPDATE phyrian_bridge_links SET last_synced_at=now() WHERE owner_user_id=1");
mirror_check(!ap_phyrian_sync_failure($db,$old), 'late failure after success');
mirror_check(native_plan(1,1) === [1], 'success cancels cooldown');
mirror_check(!empty(ap_phyrian_sync_attempt($db,1,false)['skipped']), 'fresh TTL still applies');
ap_phyrian_sync_attempt($db,1,true);
mirror_check((int)$db->query("SELECT sync_failures FROM phyrian_bridge_links WHERE owner_user_id=1")->fetchColumn() === 1, 'success resets streak');
$old = ap_phyrian_bridge_link_for_user(203);
$db->exec("UPDATE phyrian_bridge_links SET verified_at=now() WHERE owner_user_id=203");
mirror_check(!ap_phyrian_sync_failure($db,$old), 'replacement verification protected');
$old = ap_phyrian_bridge_link_for_user(204);
mirror_check(ap_phyrian_sync_failure($db,$old) && !ap_phyrian_sync_failure($db,$old), 'duplicate result ignored');
$expected = native_plan(0,4);
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
mirror_check(ap_phyrian_sync_owners($db,0,4) === $expected, 'missing binary');
echo "phyrian-sync-plan: {$checks} passed\n";
