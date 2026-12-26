<?php
declare(strict_types=1);

// Only an empty disposable DB. The real worker needs its own PostgreSQL session.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('FOLLOW_CACHE_TEST_DSN') ?: '';
$worker = getenv('VAAK_WORKER_BIN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_follow_cache_fixture$/D', $dsn)
    || !is_executable($worker)) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_BSKY_FOLLOWED_CACHE=1');
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->query("SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace")->fetchColumn() != 0) {
    throw new RuntimeException('Expected empty database');
}
require __DIR__.'/migration-reference-functions.php';
require dirname(__DIR__).'/ap-maintain-cache.php';
reference_load(dirname(__DIR__).'/ap-bsky.php', ['ap_bsky_followed_handle_map']);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_redis_json_set(string $key, array $value, int $ttl): void {
    $GLOBALS['writes'][] = [$key, $value, $ttl];
}
function verify_cache(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}
$checks = 0;
$writes = [];
$db->exec(<<<'SQL'
CREATE TABLE bsky_graph_sync(owner_user_id bigint,kind text,target_did text, PRIMARY KEY(owner_user_id,kind,target_did));
CREATE TABLE bsky_actor_profiles(actor_ref text PRIMARY KEY,did text,profile_json text,updated_at text);
CREATE INDEX fixture_did ON bsky_actor_profiles(did);
INSERT INTO bsky_graph_sync SELECT 1,'follow','did:plc:'||lpad(i::text,4,'0') FROM generate_series(1,1001) i;
INSERT INTO bsky_actor_profiles SELECT target_did,target_did,
    json_build_object('did',target_did,'handle',' USER'||right(target_did,4)||'.Test ')::text,'2026-12-25' FROM bsky_graph_sync;
INSERT INTO bsky_graph_sync VALUES (2,'block','did:plc:0010'),(2,'follow','did:plc:0011');
UPDATE bsky_actor_profiles SET profile_json='{"handle":"user0001.test"}' WHERE actor_ref IN ('did:plc:0500','did:plc:1001');
UPDATE bsky_actor_profiles SET profile_json='invalid' WHERE actor_ref='did:plc:0002';
UPDATE bsky_actor_profiles SET did='did:plc:outside' WHERE actor_ref='did:plc:0003';
UPDATE bsky_actor_profiles SET profile_json='{"did":"did:plc:outside","handle":"wrong.test"}' WHERE actor_ref='did:plc:0004';
DELETE FROM bsky_actor_profiles WHERE actor_ref IN ('did:plc:0007','did:plc:0008','did:plc:0009');
INSERT INTO bsky_actor_profiles VALUES
('https://bsky.app/profile/did:plc:0002','did:plc:0002','{"handle":"stale.test"}','2026-12-26'),
('user0005.test','did:plc:outside','{}','2026-12-26'),
('https://bsky.app/profile/user0006.test',NULL,'{}','2026-12-26'),
('https://bsky.app/profile/did:plc:0007','did:plc:0007','{"handle":"raw.test"}','a'),
('https://bsky.app/profile/did%3Aplc%3A0007','did:plc:0007','{"handle":"encoded-loser.test"}','b'),
('https://bsky.app/profile/did%3Aplc%3A0008','did:plc:0008','{"handle":"encoded.test"}','a'),
('historical','did:plc:0008','{"handle":"ignored.test"}','c'),
('alias1','did:plc:0009','{"handle":"older.test"}','a'),
('alias2','did:plc:0009','{"handle":"newest.test"}','b');
SQL);
$expected = ap_bsky_followed_handle_map(1);
$actual = ap_bsky_followed_handle_map_native($db,1);
verify_cache(is_array($actual) && count($actual)===993 && $expected == $actual, 'whole native map matches PHP');
verify_cache(isset($actual['raw.test'],$actual['encoded.test'],$actual['newest.test']), 'profile precedence');
verify_cache(!isset($actual['user0001.test']) && !isset($actual['stale.test']), 'cross-page collisions and malformed rows');
verify_cache(ap_bsky_followed_handle_map_native($db,2) === ['user0011.test'=>'did:plc:0011'], 'owner and kind');
verify_cache(ap_bsky_followed_handle_map_native($db,3) === [], 'empty is a valid result');
verify_cache(ap_bsky_followed_handle_map_warm(1)===993 && $writes == [['vaak:bsky:followed-handles:1',$expected,300]], 'single owner publish');
$db->beginTransaction();
verify_cache(ap_bsky_followed_handle_map_native($db,1)===null, 'transaction stays on PHP connection');
$db->rollBack();
putenv('VAAK_RUST_BSKY_FOLLOWED_CACHE=0');
verify_cache(ap_bsky_followed_handle_map_native($db,2)===null && ap_bsky_followed_handle_map_warm(2)===1,'rollback switch');
putenv('VAAK_RUST_BSKY_FOLLOWED_CACHE=1');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
verify_cache(ap_bsky_followed_handle_map_warm(2)===1 && $writes[2]===['vaak:bsky:followed-handles:2',['user0011.test'=>'did:plc:0011'],300], 'missing binary fallback');
putenv('VAAK_WORKER_BIN='.$worker);
$db->exec('CREATE TEMP TABLE bsky_actor_profiles (LIKE public.bsky_actor_profiles)');
verify_cache(ap_bsky_followed_handle_map_native($db,1)===null,'different relation rejected before acknowledgement');
$db->exec('DROP TABLE pg_temp.bsky_actor_profiles; ALTER TABLE bsky_actor_profiles RENAME COLUMN profile_json TO omitted');
$failed = false;
try { ap_bsky_followed_handle_map_warm(1); } catch (RuntimeException $e) { $failed = true; }
verify_cache($failed && count($writes)===3, 'post-handshake failure preserves cache');
echo "bsky followed cache PASS ($checks checks)\n";
