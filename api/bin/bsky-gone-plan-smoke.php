<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Rust needs to see the same tables as PHP. Use a new, empty disposable DB.
$dsn = getenv('BSKY_SWEEP_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_sweep_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_posts_migrate(): void {}
function ap_bsky_post_gone_migrate(): void {}
const AP_BSKY_PUBLIC_API = 'https://public.test';
const AP_BSKY_GONE_CHECK_POINTS = [300, 1800, 10800, 43200, 129600];
const AP_BSKY_GONE_SWEEP_WINDOW = 172800;
const AP_BSKY_GONE_SWEEP_BATCH = 100;
require dirname(__DIR__) . '/ap-bsky-gone-sweep.php';
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_confirm_post_batch']);
function ap_bsky_xrpc($host, $nsid, $method, $query, $body, $token, $timeout): array {
    $GLOBALS['sizes'][] = count($query['uris']);
    $posts = array_map(static fn ($uri) => ['uri'=>$uri], $query['uris']);
    return ['ok'=>true, 'status'=>200, 'body'=>json_encode(['posts'=>$posts])];
}
function ap_bsky_tombstone_uri($uri): bool { throw new RuntimeException('Unexpected tombstone'); }
$db->exec("CREATE TABLE bsky_posts (bsky_uri text PRIMARY KEY, author_did text, published_at text, indexed_at text, seen_at text);
CREATE TABLE bsky_post_gone_checks (bsky_uri text PRIMARY KEY, checked_at text);
CREATE TABLE bsky_sessions (did text);
CREATE TABLE bsky_graph_sync (kind text, target_did text);
INSERT INTO bsky_sessions VALUES ('did:plc:own');
INSERT INTO bsky_graph_sync VALUES ('follow','did:plc:followed'),('block','did:plc:stranger')");
$now = 2000000000;
$stamp = static fn ($age) => gmdate('c', $now-$age);
$add = $db->prepare('INSERT INTO bsky_posts VALUES (?,?,?,?,?)');
foreach (['own','followed','stranger'] as $name) {
    $did = 'did:plc:' . $name;
    $add->execute(["at://$did/app.bsky.feed.post/mine", $did, $stamp(300), null, $stamp(0)]);
}
$did = 'did:plc:stranger';
$prefix = "at://$did/app.bsky.feed.post/";
$add->execute(['at://did:plc:own/app.bsky.feed.post/wrong', $did, $stamp(360), null, $stamp(0)]);
foreach ([299, 172801, -1] as $age) $add->execute([$prefix.$age,$did,$stamp($age),null,$stamp(0)]);
for ($i=0; $i<105; $i++) $add->execute([$prefix.sprintf('k%03d',$i),$did,null,$stamp(1800),$stamp(10)]);
$db->prepare('INSERT INTO bsky_post_gone_checks VALUES (?,?)')->execute([$prefix.'k000',$stamp(0)]);
$check = static function ($ok,$label) { if (!$ok) throw new RuntimeException($label); };
putenv('VAAK_RUST_BSKY_GONE_PLAN=0');
$expected = ap_bsky_gone_plan(100, $now);
$check(count($expected)===100 && $expected[0]===$prefix.'mine' && $expected[1]===$prefix.'k001' && end($expected)===$prefix.'k099', 'PHP selection');
putenv('VAAK_RUST_BSKY_GONE_PLAN=1');
$id = $db->query("SELECT pg_backend_pid(), 'bsky_posts'::regclass::oid")->fetch(PDO::FETCH_NUM);
$args = ['--backend',(string)$id[0],'--table',(string)$id[1],'--limit','100','--now',(string)$now];
$plan = ap_rust_worker_exchange('bsky-gone-plan',$args,static fn () => throw new RuntimeException('Unexpected operation'));
$check(($plan['due'] ?? null)===$expected, 'real Rust worker plan');
$check(ap_bsky_gone_sweep(100,-1,$now)['checked']===0 && empty($sizes), 'expired budget');
$r = ap_bsky_gone_sweep(100,8,$now);
$check($sizes===[25,25,25,25] && $r===['checked'=>100,'removed'=>0,'failed'=>0], 'bounded chunks');
$check(count(ap_bsky_gone_plan(100,$now))===5, 'only outstanding rows due');
echo "Bluesky PostgreSQL sweep PASS\n";
