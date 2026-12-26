<?php
declare(strict_types=1);

// Exercise the CLI functions without running a production maintenance pass.
// A second connection cannot share these temporary tables. The real worker
// and rollback path are covered by search-prune-rust-smoke.php.
putenv('VAAK_RUST_SEARCH_PRUNE=0');
putenv('VAAK_RUST_SEARCH_INDEX=0');
require_once __DIR__ . '/maintenance-cache-fixture.php';
require_once __DIR__ . '/migration-reference-functions.php';
$api = dirname(__DIR__);
require_once $api . '/ap-maintain-cache.php';
reference_load($api . '/ap-db.php', ['ap_fix_utf8']);
reference_load($api . '/ap-search-fts.php', [
    'ap_search_fts_meta_get', 'ap_search_fts_meta_set', 'ap_search_fts_index_event_row',
    'ap_search_fts_normalize_body', 'ap_search_fts_upsert', 'ap_search_fts_delete',
]);
$db = maintenance_fixture_db();
function ap_db(): PDO { return $GLOBALS['db']; }
// Production checks public.ap_search_docs. This fixture uses only temporary tables.
function ap_search_fts_available(): bool { return true; }

$checks = 0;
function maintenance_check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$db->exec('CREATE TEMP TABLE ap_search_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
$db->exec('CREATE TEMP TABLE ap_search_docs (source TEXT, source_pk INTEGER, object_id TEXT,
    created_at TEXT, body TEXT, UNIQUE(source, source_pk))');
$db->exec('CREATE TEMP TABLE events (id INTEGER PRIMARY KEY, type TEXT, action_taken TEXT,
    summary TEXT, spoiler_text TEXT, object_id TEXT, created_at TEXT)');
$db->exec('CREATE TEMP TABLE mentions (id INTEGER PRIMARY KEY, deleted_at TEXT)');
$db->exec('CREATE TEMP TABLE masto_statuses (local_id INTEGER PRIMARY KEY)');
$db->exec('CREATE TEMP TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY)');
$insert = $db->prepare("INSERT INTO events VALUES (?, 'Create', 'log', 'test &amp; #Search', 'cw', ?, '2026-12-01')");
$db->beginTransaction();
for ($i = 1; $i <= 101; $i++) {
    $insert->execute([$i, "https://example.test/n/$i/"]);
}
$db->commit();
$db->exec("INSERT INTO events (id,type,action_taken,summary) VALUES
    (102,'Create','deleted','deleted'), (103,'Delete','log','gone'), (104,'Create','log','')");
maintenance_check(ap_search_fts_catch_up_events(100, 1) === 100, 'stop at the batch budget');
maintenance_check(ap_search_fts_meta_get('event_index_id') === '100', 'persist cursor');
maintenance_check(ap_search_fts_catch_up_events(100, 1) === 1, 'resume at next eligible post');
maintenance_check(ap_search_fts_meta_get('event_index_id') === '101', 'exclude deleted and empty events');
maintenance_check(ap_search_fts_catch_up_events() === 0, 'repeat pass is idle');
$row = $db->query('SELECT object_id, body FROM ap_search_docs WHERE source_pk = 101')->fetch();
maintenance_check($row === ['object_id' => 'https://example.test/n/101', 'body' => 'cw test & #Search htag_search'], 'preserve URL, warning and tag normalization');

$db->exec('DELETE FROM events WHERE id = 1');
$db->exec("INSERT INTO mentions VALUES (1,NULL),(2,'deleted')");
$db->exec('INSERT INTO masto_statuses VALUES (1)');
$db->exec("INSERT INTO bsky_posts VALUES ('at://live')");
$db->exec("INSERT INTO ap_search_docs (source,source_pk,object_id) VALUES
    ('mention',1,NULL), ('mention',2,NULL), ('mention',3,NULL),
    ('status',1,NULL), ('status',2,NULL), ('bsky_post',1,'at://live'), ('bsky_post',2,'at://gone')");
maintenance_check(ap_search_fts_forget_missing() === 5, 'remove orphan events, deleted and absent mentions, missing statuses and Bluesky posts');
maintenance_check((int) $db->query('SELECT COUNT(*) FROM ap_search_docs')->fetchColumn() === 103, 'retain all live documents');
maintenance_check(ap_search_fts_forget_missing() === 0, 'repeat cleanup is idle');

function ap_bsky_graph_sync_list(int $owner, string $kind): array
{
    maintenance_check($kind === 'follow', 'only follow edges');
    return [['target_did' => "did:plc:$owner"], ['target_did' => 'bad']];
}
function ap_bsky_actor_profile_cache_get(string $did, int $owner): array
{
    maintenance_check($did === "did:plc:$owner", 'owner-scoped cached profile lookup');
    return ['profile' => ['handle' => " USER$owner.test "]];
}
function ap_redis_json_set(string $key, array $value, int $ttl): void
{
    $GLOBALS['maps'][$key] = [$value, $ttl];
}
$maps = [];
maintenance_check(ap_bsky_followed_handle_map_warm(0) === 0 && !$maps, 'no ownerless cache');
foreach ([1, 17] as $owner) {
    maintenance_check(ap_bsky_followed_handle_map_warm($owner) === 1, 'only valid follow identities');
}
maintenance_check($maps === [
    'vaak:bsky:followed-handles:1' => [['user1.test' => 'did:plc:1'], 300],
    'vaak:bsky:followed-handles:17' => [['user17.test' => 'did:plc:17'], 300],
], 'separate owner maps with original TTL');
echo "maintenance-cache-smoke: PASS ($checks checks)\n";
