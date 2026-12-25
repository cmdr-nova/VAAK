#!/usr/bin/env php
<?php
declare(strict_types=1);
// Actual fallback SQL against disposable in-memory fixtures, no bootstrap.
function ap_db_now(): string { return '2026-10-10T12:00:00Z'; }
function ap_db(): PDO { return $GLOBALS['db']; }
require_once dirname(__DIR__) . '/ap-recommendations.php';
$f=json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/recommendations/interactions.json'),true,512,JSON_THROW_ON_ERROR);
$db=new PDO('sqlite::memory:');$GLOBALS['db']=$db;
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE ap_users (id INTEGER,actor_id TEXT);
 CREATE TABLE masto_favourites (owner_user_id INTEGER,object_id TEXT);
 CREATE TABLE masto_bookmarks (owner_user_id INTEGER,object_id TEXT);
 CREATE TABLE masto_reblogs (owner_user_id INTEGER,object_id TEXT);
 CREATE TABLE outbox_notes (id TEXT,in_reply_to TEXT,raw_create_json TEXT);
 CREATE TABLE quote_authorizations (requester_actor TEXT,quoted_note_id TEXT);
 CREATE TABLE ap_user_signals (owner_user_id INTEGER,signal_type TEXT,target_key TEXT,weight REAL,metadata_json TEXT);');
foreach (['users'=>'ap_users','favourites'=>'masto_favourites','bookmarks'=>'masto_bookmarks','reblogs'=>'masto_reblogs','outbox'=>'outbox_notes','authorizations'=>'quote_authorizations','signals'=>'ap_user_signals'] as $field=>$table) {
 foreach ($f[$field] as $row) $db->prepare('INSERT INTO '.$table.' VALUES ('.implode(',',array_fill(0,count($row),'?')).')')->execute($row);
}
$urls=array_map(static fn($key)=>'https://remote.test/posts/'.$key,[...$f['consumed'],...$f['unseen']]);
$hits=ap_home_recommendation_interacted_objects(201,$urls);
$count=0;
foreach ($f['consumed'] as $key) { if (!isset($hits['https://remote.test/posts/'.$key])) throw new RuntimeException('not consumed: '.$key); $count++; }
foreach ($f['unseen'] as $key) { if (isset($hits['https://remote.test/posts/'.$key])) throw new RuntimeException('incorrectly consumed: '.$key); $count++; }
if (ap_home_recommendation_interacted_objects(0,$urls)!==[]) throw new RuntimeException('guest isolation');$count++;
if (ap_home_recommendation_interacted_objects(201,[])!==[]) throw new RuntimeException('empty batch');$count++;
$other=ap_home_recommendation_interacted_objects(202,$urls);
if (isset($other['https://remote.test/posts/quote']) || !isset($other['https://remote.test/posts/other-quote'])) throw new RuntimeException('owner namespace isolation');$count++;
$db->exec("ALTER TABLE ap_user_signals ADD COLUMN platform TEXT; ALTER TABLE ap_user_signals ADD COLUMN created_at TEXT;");
ap_home_recommendation_record_publication(['id'=>'https://mkultra.monster/users/alice_1/notes/new','in_reply_to'=>'https://remote.test/posts/deleted-reply'], ['object'=>['quote'=>'https://remote.test/posts/deleted-quote']]);
$history=ap_home_recommendation_interacted_objects(201,['https://remote.test/posts/deleted-reply','https://remote.test/posts/deleted-quote']);
if (count($history)!==2) throw new RuntimeException('durable reply/quote history');$count++;
if (ap_home_recommendation_interacted_objects(202,['https://remote.test/posts/deleted-reply','https://remote.test/posts/deleted-quote'])!==[]) throw new RuntimeException('publication owner isolation');$count++;
$pgsql = ap_home_recommendation_interacted_sql(true, 2);
$sqliteSql = ap_home_recommendation_interacted_sql(false, 1);
if (str_contains($pgsql, 'AS MATERIALIZED') || str_contains($sqliteSql, 'AS MATERIALIZED')) throw new RuntimeException('lookup still materializes the owner history');$count++;
if (!str_contains($pgsql, 'EXISTS') || !str_contains($pgsql, 'LIMIT 1') || !str_contains($pgsql, "o.id ^@ (v.actor || '/notes/')")) throw new RuntimeException('postgres lookup is not a bounded prefix probe');$count++;
if (str_contains($pgsql, ' LIKE ')) throw new RuntimeException('actor prefix must not use LIKE');$count++;
// Replay the same ranked window before and after an action, including the
// ordinary copy of the same AT URI. The real SQL must stay owner-scoped.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', ['admin_tl_ranked_rows','admin_tl_rank_entry','admin_tl_rank_from_timeline','admin_tl_hydrate']);
function admin_owner_user_id(): int { return $GLOBALS['viewer']; }
function ap_bsky_post_item_by_uri(string $uri): array {
    $GLOBALS['cards'][] = $uri;
    return ['post'=>['uri'=>$uri], 'indexed_at'=>ap_db_now()];
}
function ap_bsky_home_filter_items(array $items, int $owner): array { return $items; }
function admin_event_is_empty_private_stub(array $row): bool { return false; }
$ranked = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/recommendations/bluesky.json'),true,512,JSON_THROW_ON_ERROR);
$viewer = 201;
$window = admin_tl_ranked_rows($ranked);
$insert = $db->prepare('INSERT INTO ap_user_signals (owner_user_id, signal_type, target_key, weight, metadata_json) VALUES (?,?,?,?,?)');
foreach (['impression','click','dwell'] as $kind) $insert->execute([201,$kind,$ranked[2]['id'],1,'{}']);
$before = admin_tl_hydrate($window,'home');
if (array_column(array_map('admin_tl_rank_entry',$before),'s') !== array_column($ranked,'s')) {
    throw new RuntimeException('Bluesky source lost in ranked round trip');
}
$count++;
foreach ([$before, array_reverse($before)] as $order) {
    $deduped = admin_tl_rank_from_timeline($order);
    if (count($deduped) !== 2 || array_column($deduped,'s','id')[$ranked[0]['id']] !== 'bluesky') {
        throw new RuntimeException('Follow must win either merge order');
    }
    $count++;
}
$db->exec("CREATE TABLE events(id INTEGER PRIMARY KEY, object_id TEXT);
    INSERT INTO events VALUES(9,'https://remote.test/posts/boost')");
$window[] = ['k'=>'event','id'=>'9','s'=>'recommendation'];
$insert->execute([201,'like','queued',1,json_encode(['uri'=>$ranked[0]['id'].'/'])]);
$cards = [];
$after = admin_tl_hydrate($window,'home');
if ($after !== array_slice($before,1) || $cards !== array_column(array_slice($ranked,1),'id')) {
    throw new RuntimeException('Consumed cards should be skipped before hydration, retaining follow and passive');
}
$count++;
$viewer = 202;
if (count(admin_tl_hydrate($window,'home')) !== 4) throw new RuntimeException('Bluesky viewer isolation');
$count++;
$viewer = 201;
foreach (['boost','reply','quote','bookmark'] as $kind) {
    $uri = 'at://did:plc:test/app.bsky.feed.post/'.$kind;
    $insert->execute([201,$kind,$uri,1,'{}']);
    if (admin_tl_hydrate([['k'=>'bsky','id'=>$uri,'s'=>'recommendation']],'home') !== []) {
        throw new RuntimeException('Unconsumed Bluesky '.$kind);
    }
    $count++;
}
echo "recommendations-behavior: PASS ($count checks; isolated SQLite, no network)\n";
