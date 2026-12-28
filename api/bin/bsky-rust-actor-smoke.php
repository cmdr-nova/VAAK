<?php
declare(strict_types=1);
// Requires an empty disposable database. Only network effects are stubbed.
$dsn = getenv('BSKY_WORKER_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_worker_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Set a loopback vaak_worker_fixture DSN and VAAK_WORKER_BIN');
}
putenv('AP_DB_DSN=' . $dsn);
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('CREATE TABLE ap_users(id integer primary key, disabled_at text); CREATE TABLE bsky_sessions (owner_user_id bigint primary key, did text)');
$db->exec("CREATE TABLE bsky_actor_refresh_queue (
    owner_user_id integer, actor_ref text, status text, queued_at text, next_attempt_at text,
    attempts integer, locked_at text, last_error text, PRIMARY KEY(owner_user_id, actor_ref))");
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-redis.php', ['ap_worker_backpressure_limit']);
function ap_redis_metric_inc(string $metric, int $amount = 1): void {
    if ($metric === 'worker_backpressure') $GLOBALS['pressureMetrics'] += $amount;
}
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_own_posts_backfill_ref', 'ap_bsky_own_posts_backfill_parse',
    'ap_bsky_own_posts_backfill_enqueue', 'ap_bsky_session_did',
]);
require_once dirname(__DIR__) . '/ap-rust-worker-bridge.php';
require_once dirname(__DIR__) . '/ap-bsky-actor-effects.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_session_row(int $owner): array { return ['did' => 'did:plc:current']; }
function ap_bsky_actor_refresh_migrate(): bool { return true; }
function ap_bsky_get_profile(int $owner, string $ref): array
{
    $GLOBALS['calls'][] = [$owner, $ref];
    if ($ref === 'superseded') {
        ap_db()->exec("UPDATE bsky_actor_refresh_queue SET status='pending',locked_at=NULL WHERE actor_ref='superseded'");
    }
    return $ref === 'fail' ? ['ok' => false] : ['ok' => true, 'profile' => ['did' => 'did:plc:fixture']];
}
function ap_bsky_actor_profile_cache_upsert(string $ref, int $owner, array $profile): void
{
    $GLOBALS['profiles'][] = [$owner, $ref];
}
function ap_bsky_import_own_feed_as_local(int $owner, array $feed): void { $GLOBALS['imports'][] = [$owner,$feed]; }
function ap_bsky_get_author_feed(int $owner, int $limit, ?string $cursor, string $did = ''): array
{
    if ($limit === 25) return ['ok' => true, 'feed' => ['fixture'], 'cursor' => 'next'];
    $GLOBALS['feeds'][] = [$owner, $limit, $did];
    return ['ok' => $owner !== 7];
}
function ap_bsky_reconcile_own_reposts(int $owner): array
{
    $GLOBALS['calls'][] = [$owner, 'sync'];
    return ['ok' => true];
}
function ap_bsky_public_profile_counts(string $handle, int $limit, bool $force): array
{
    $GLOBALS['calls'][] = [$handle, $limit, $force];
    return ['ok' => true];
}
function verify_actor(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
$checks = 0;
$calls = $profiles = $feeds = [];
$db->exec("INSERT INTO bsky_actor_refresh_queue VALUES
 (1,'__vaak_sync__:reposts','pending','2025','2025',0,NULL,NULL),
 (2,'__vaak_profile_counts__:name.test','pending','2020','2020',0,NULL,NULL),
 (7,'shared','pending','2020','2020',0,NULL,NULL),
 (8,'shared','pending','2020','2020',0,NULL,NULL),
 (9,'fail','pending','2020','2020',0,NULL,NULL),
 (10,'fail','pending','2020','2020',7,NULL,NULL),
 (11,'stale','processing','2020','2020',2,'2020',NULL),
 (12,'lost','processing','2020','2020',7,NULL,NULL),
 (13,'active','processing','2020','2020',1,'2999',NULL),
 (14,'superseded','pending','2020','2020',0,NULL,NULL),
 (15,'delayed','pending','2020','2999',0,NULL,NULL)");
$pressureMetrics = 0;
$db->exec("INSERT INTO bsky_actor_refresh_queue(owner_user_id,actor_ref,status,queued_at,next_attempt_at,attempts)
        SELECT 33,'pressure-'||i,'pending','2020','2999',0 FROM generate_series(1,5001) i");
$stats = ap_bsky_actor_refresh_worker_run(7);
verify_actor($pressureMetrics === 1 && !isset($stats['backpressure']), 'pressure metric exactly once');
$db->exec("DELETE FROM bsky_actor_refresh_queue WHERE owner_user_id=33");
verify_actor(!empty($stats['rust']) && $stats['claimed'] === 1 && $calls === [[1,'sync']], 'Rust sync priority and batch cap');
$stats = ap_bsky_actor_refresh_worker_run(12);
verify_actor($stats['claimed'] === 6 && $stats['succeeded'] === 3 && $stats['retried'] === 1
    && $stats['failed'] === 1 && $stats['superseded'] === 1, 'claim and completion totals');
verify_actor($calls[1] === ['name.test',120,true], 'profile count dispatch');
verify_actor(array_slice($profiles,0,2) === [[7,'shared'],[8,'shared']], 'separate owner profile writes');
verify_actor($feeds[0] === [7,40,'did:plc:fixture'], 'best effort feed uses profile DID');
$rows = $db->query('SELECT owner_user_id, status, attempts, next_attempt_at, locked_at FROM bsky_actor_refresh_queue')->fetchAll(PDO::FETCH_UNIQUE);
verify_actor($rows[7]['status'] === 'succeeded', 'soft feed failure keeps profile success');
verify_actor($rows[9]['status'] === 'pending' && $rows[9]['attempts'] === 1 && strtotime($rows[9]['next_attempt_at']) > time(), 'delayed retry');
verify_actor($rows[10]['status'] === 'failed' && $rows[12]['status'] === 'failed', 'eighth failure and missing lock');
verify_actor($rows[11]['status'] === 'pending' && $rows[11]['attempts'] === 3 && $rows[11]['locked_at'] === null, 'stale lease recovered');
verify_actor($rows[13]['locked_at'] === '2999' && $rows[15]['attempts'] === 0, 'live and future jobs untouched');
verify_actor($rows[14]['status'] === 'pending', 'old lease cannot finish a new request');
$db->exec("UPDATE bsky_actor_refresh_queue SET actor_ref='fallback' WHERE owner_user_id=14");
putenv('VAAK_RUST_ACTOR_REFRESH=0');
$stats = ap_bsky_actor_refresh_worker_run(1);
verify_actor(empty($stats['rust']) && $stats['succeeded'] === 1, 'PHP rollback');
putenv('VAAK_RUST_ACTOR_REFRESH=1');
$imports = [];
ap_bsky_own_posts_backfill_enqueue(17, 'did:plc:old');
ap_bsky_own_posts_backfill_enqueue(18, 'did:plc:current');
$stats = ap_bsky_actor_refresh_worker_run(2);
verify_actor(!empty($stats['rust']) && $stats['succeeded'] === 2 && $imports === [[18,['fixture']]], 'old DID never imports after relink');
$next = $db->query("SELECT actor_ref,next_attempt_at FROM bsky_actor_refresh_queue WHERE owner_user_id=18 AND status='pending'")->fetch();
verify_actor(ap_bsky_own_posts_backfill_parse($next['actor_ref'])['cursor'] === 'next'
    && strtotime($next['next_attempt_at']) > time(), 'schedule one delayed continuation');
$db->exec("UPDATE bsky_actor_refresh_queue SET status='processing', locked_at='held' WHERE owner_user_id=18 AND status='pending'");
ap_bsky_own_posts_backfill_enqueue(18, 'did:plc:current', 'next');
verify_actor($db->query("SELECT locked_at FROM bsky_actor_refresh_queue WHERE owner_user_id=18 AND status='processing'")->fetchColumn() === 'held', 'coalescing preserves live lease');
echo "bsky-rust-actor PASS ($checks checks)\n";
