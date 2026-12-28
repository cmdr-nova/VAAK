<?php
declare(strict_types=1);
// Disposable loopback PostgreSQL only. No network publisher is loaded.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_retry_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Set a loopback vaak_retry_fixture DSN and VAAK_WORKER_BIN');
}
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
if ($db->query("SELECT to_regclass('bsky_crosspost_retries')")->fetchColumn() !== null) {
    throw new RuntimeException('Use a fresh database');
}
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-bsky.php', [
    'ap_bsky_crosspost_retries_migrate', 'ap_bsky_crosspost_retry_pause_owner',
    'ap_bsky_result_is_rate_limited', 'ap_bsky_result_retry_after_sec', 'ap_bsky_clamp_retry_delay',
]);
reference_load(dirname(__DIR__).'/ap-redis.php', ['ap_worker_backpressure_limit']);
require dirname(__DIR__).'/ap-bsky-retry-effects.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_driver(): string { return 'pgsql'; }
function ap_redis_metric_inc(string $key): void { $GLOBALS['metrics'][] = $key; }
function ap_bsky_crosspost_retry_one(array $row): array {
    $GLOBALS['sent'][] = $row['note_id'];
    if ($row['owner_user_id'] == 1) return ['ok'=>false, 'status'=>429];
    ap_db()->exec("UPDATE bsky_crosspost_retries SET status='done' WHERE id=".(int)$row['id']);
    return ['ok'=>true];
}
function verify_retry(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    ++$GLOBALS['checks'];
}
$checks = 0;
$metrics = [];
ap_bsky_crosspost_retries_migrate();
putenv('VAAK_RUST_BSKY_RETRY_PLAN=1');
verify_retry(ap_bsky_retry_native_ids(5) === [], 'empty native batch');
$db->exec("INSERT INTO bsky_crosspost_retries(note_id, owner_user_id, next_attempt_at, created_at, updated_at)
    SELECT 'post-'||n, CASE WHEN n<3 THEN 1 ELSE 2 END,
        CASE WHEN n<=5 THEN '2000' ELSE '2999' END, '2000','2000' FROM generate_series(1,250) n");
verify_retry(ap_bsky_retry_native_ids(4) === [1,2,3] && $metrics === ['worker_backpressure'], 'delayed backlog');
verify_retry(ap_bsky_retry_php_ids(4) === [1,2,3], 'rollback parity');
foreach (['1','0'] as $flag) {
    putenv('VAAK_RUST_BSKY_RETRY_PLAN='.$flag);
    $sent = [];
    $db->exec("UPDATE bsky_crosspost_retries SET status='pending', next_attempt_at='2000' WHERE id<=5");
    $stats = ap_bsky_crosspost_retry_worker_run(4);
    verify_retry($sent === ['post-1','post-3'] && $stats['claimed'] === 2 && $stats['failed'] === 1
        && $stats['ok'] === 1, '429 skips same owner only');
    verify_retry((int)$db->query("SELECT count(*) FROM bsky_crosspost_retries WHERE owner_user_id=1
        AND next_attempt_at > '".gmdate('c')."' AND attempts=0 AND status='pending' AND claimed_at IS NULL")->fetchColumn() === 2,
        'preserve retry budget');
}
putenv('VAAK_RUST_BSKY_RETRY_PLAN=1');
$db->exec("UPDATE bsky_crosspost_retries SET status='processing', claimed_at=CASE WHEN id<=102 THEN '2000' ELSE '2999' END");
$db->beginTransaction();
$db->query('SELECT id FROM bsky_crosspost_retries WHERE id=1 FOR UPDATE');
verify_retry(ap_bsky_retry_native_ids(1) === null, 'transaction stays in PHP');
$db->rollBack();
$other = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
$other->beginTransaction();
$other->query('SELECT id FROM bsky_crosspost_retries WHERE id=1 FOR UPDATE');
verify_retry(ap_bsky_retry_native_ids(99) === range(2,21), 'skip locked and cap batch');
$other->rollBack();
verify_retry((int)$db->query("SELECT count(*) FROM bsky_crosspost_retries WHERE status='pending' AND claimed_at IS NULL")->fetchColumn() === 100, 'bounded recovery');
ap_bsky_retry_native_ids(5);
verify_retry((int)$db->query("SELECT count(*) FROM bsky_crosspost_retries WHERE status='processing'")->fetchColumn() === 148, 'recover remainder and preserve fresh leases');
$db->exec("UPDATE bsky_crosspost_retries SET next_attempt_at='2000', status='pending',
    note_id=CASE WHEN id=2 THEN 'post-1/' ELSE note_id END");
verify_retry(ap_bsky_retry_native_ids(1) === [3] && ap_bsky_retry_php_ids(1) === [3], 'ambiguous slash pair cannot starve unrelated posts');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
verify_retry(ap_bsky_retry_native_ids(5) === null, 'unavailable binary');
echo "Bluesky retry planning passed ($checks checks)\n";
