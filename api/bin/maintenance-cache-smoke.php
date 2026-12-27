<?php
declare(strict_types=1);

// Exercise the CLI functions without running a production maintenance pass.
// A second connection cannot share these temporary tables. The real worker
// and rollback path are covered by search-prune-rust-smoke.php.
putenv('VAAK_RUST_BSKY_FOLLOWED_CACHE=0');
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

foreach (['deleted-mentions-prune'=>'mentions', 'deleted-dms-prune'=>'direct_messages'] as $command=>$table) {
    $db->exec("CREATE TEMP TABLE $table (id INTEGER PRIMARY KEY, deleted_at TEXT)");
    $db->exec("INSERT INTO $table VALUES (1,NULL),(2,'2023-12-31T23:59:59+00:00'),(3,'2024-01-01T00:00:00+00:00'),(4,'2024-01-02')");
    foreach ([null, 6, 181] as $invalidDays) {
        try {
            ap_maintain_cache_prune($db, 1706659200, false, $command, $invalidDays);
            throw new RuntimeException('invalid soft-delete window accepted');
        } catch (InvalidArgumentException $e) {
            maintenance_check($e->getMessage() === 'Invalid soft-delete retention', "$table window rejected");
        }
    }
    $db->beginTransaction();
    maintenance_check(ap_maintain_cache_prune($db, 1706659200, true, $command, 30) === 1, "$table dry run");
    maintenance_check(ap_maintain_cache_prune($db, 1706659200, false, $command, 30) === 1, "$table fallback");
    maintenance_check($db->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === [1,3,4], "$table strict cutoff and live rows");
    $db->rollBack();
    maintenance_check((int)$db->query("SELECT count(*) FROM $table")->fetchColumn() === 4, "$table caller rollback");
    $db->exec("DROP TABLE $table");
}

$db->exec('CREATE TEMP TABLE ap_cold_archive (id INTEGER PRIMARY KEY, archived_at TEXT)');
$db->exec("INSERT INTO ap_cold_archive VALUES (1,'2023-12-31T23:59:59+00:00'),(2,'2024-01-01T00:00:00+00:00')");
foreach ([null, 29, 1826] as $invalidDays) {
    try {
        ap_maintain_cache_prune($db, 1711843200, false, 'cold-archive-prune', $invalidDays);
        throw new RuntimeException('invalid archive window accepted');
    } catch (InvalidArgumentException $e) {
        maintenance_check($e->getMessage() === 'Invalid archive retention', 'invalid archive window rejected');
    }
}
$db->beginTransaction();
maintenance_check(ap_maintain_cache_prune($db, 1711843200, true, 'cold-archive-prune', 90) === 1, 'archive dry run');
maintenance_check(ap_maintain_cache_prune($db, 1711843200, false, 'cold-archive-prune', 90) === 1, 'archive fallback');
maintenance_check($db->query('SELECT id FROM ap_cold_archive')->fetchAll(PDO::FETCH_COLUMN) === [2], 'exact archive cutoff');
$db->rollBack();

$db->exec('CREATE TEMP TABLE ap_home_suppression (owner_user_id BIGINT, actor_id TEXT, suppressed_until TEXT, PRIMARY KEY(owner_user_id,actor_id))');
$db->exec("INSERT INTO ap_home_suppression VALUES (1,'shared','2023-12-31T23:59:59+00:00'),(2,'shared','2024-01-01T00:00:00+00:00'),(1,'other','2025-01-01')");
$db->beginTransaction();
maintenance_check(ap_maintain_cache_prune($db, 1704067200, true, 'home-suppression-prune') === 1, 'Home expiry dry run');
maintenance_check(ap_maintain_cache_prune($db, 1704067200, false, 'home-suppression-prune') === 1, 'Home expiry fallback');
maintenance_check($db->query("SELECT owner_user_id FROM ap_home_suppression WHERE actor_id='shared'")->fetchAll(PDO::FETCH_COLUMN) === [2], 'same actor, different viewer, exact cutoff');
$db->rollBack();
maintenance_check((int)$db->query('SELECT count(*) FROM ap_home_suppression')->fetchColumn() === 3, 'Home expiry honors caller rollback');

$db->exec("INSERT INTO ap_home_suppression VALUES (1,'https://mkultra.monster/@a','2025'),(2,'https://example/users/CMDR_NOVA/','2025'),(3,'https://example/users/cmdrXnova','2025')");
$db->beginTransaction();
maintenance_check(ap_maintain_cache_prune($db, 1704067200, true, 'home-exempt-prune') === 2, 'local and exact admin only');
maintenance_check(ap_maintain_cache_prune($db, 1704067200, false, 'home-exempt-prune') === 2, 'exempt cleanup fallback');
maintenance_check((int)$db->query("SELECT count(*) FROM ap_home_suppression WHERE actor_id='https://example/users/cmdrXnova'")->fetchColumn() === 1, 'underscore is literal');
$db->rollBack();

$db->exec('CREATE TEMP TABLE ap_asks (id INTEGER PRIMARY KEY, answered INTEGER, created_at TEXT)');
$db->exec("INSERT INTO ap_asks VALUES (1,0,'2023-12-31T23:59:59+00:00'),(2,0,'2024-01-01T00:00:00+00:00'),(3,1,'2023-01-01')");
$db->beginTransaction();
maintenance_check(ap_maintain_cache_prune($db, 1704240000, true, 'ask-prune') === 1, 'dry run counts only expired unanswered Asks');
maintenance_check(ap_maintain_cache_prune($db, 1704240000, false, 'ask-prune') === 1, 'Ask fallback deletes only expired rows');
maintenance_check($db->query('SELECT id FROM ap_asks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [2,3], 'exact cutoff and answered Asks retained');
$db->rollBack();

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

reference_load($api.'/ap-bsky.php', ['ap_bsky_followed_handle_map', 'ap_bsky_owner_follows_ref',
    'ap_bsky_actor_profile_cache_upsert', 'ap_bsky_profile_cache_invalidate',
    'ap_bsky_profile_cache_scope', 'ap_bsky_profile_cache_version_memo',
    'ap_bsky_graph_sync_get', 'ap_bsky_graph_sync_delete']);
function ap_bsky_actor_refresh_migrate(?PDO $db = null): bool { return true; }
function ap_bsky_graph_sync_migrate(): void {}
function ap_bsky_resolve_handle_did(...$args): never { throw new RuntimeException('Unexpected live resolve'); }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['maps'][$key][0] ?? null; }
$db->exec("CREATE TEMP TABLE bsky_graph_sync(owner_user_id bigint, kind text, target_did text,
    PRIMARY KEY(owner_user_id,kind,target_did));
    CREATE TEMP TABLE bsky_actor_profiles(actor_ref text PRIMARY KEY, did text, profile_json text, updated_at text);
    CREATE TEMP TABLE bsky_actor_viewers(owner_user_id bigint, actor_ref text, following_uri text,
        followed_by integer, updated_at text, PRIMARY KEY(owner_user_id,actor_ref));
    CREATE INDEX fixture_profile_did ON bsky_actor_profiles(did)");
$edge = $db->prepare("INSERT INTO bsky_graph_sync VALUES (?,'follow',?)");
$put = $db->prepare("INSERT INTO bsky_actor_profiles VALUES (?,?,?,?)");
foreach ([1,17] as $owner) {
    $did = "did:plc:$owner";
    $edge->execute([$owner, $did]);
    $put->execute([$did, $did, json_encode(['handle'=>" USER$owner.test "]), '2026-12-26']);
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
maintenance_check(ap_bsky_owner_follows_ref(1,'https://bsky.app/profile/User1.Test')
    && !ap_bsky_owner_follows_ref(17,'user1.test'), 'warm hit scoped to owner');
$put->execute(['user1.test','did:plc:other','{}','2026-12-27']);
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(1,'user1.test') && ap_bsky_followed_handle_map(1) === [],
    'reassigned handle defeats old Redis and fresh rebuild');
maintenance_check(ap_bsky_owner_follows_ref(1,'did:plc:1'), 'durable DID remains followed');
ap_bsky_graph_sync_delete(17,'follow','did:plc:17');
maintenance_check(!ap_bsky_owner_follows_ref(17,'user17.test'), 'stale Redis cannot restore removed edge');

$db->beginTransaction();
for ($i=0; $i<1001; $i++) {
    $did = "did:plc:batch$i";
    $edge->execute([2,$did]);
    $put->execute([$did,$did,json_encode(['did'=>$did,'handle'=>"test$i.example"]),'2026-12-26']);
}
$db->commit();
$db->reads = 0;
maintenance_check(ap_bsky_owner_follows_ref(2,'test1000.example')
    && count($maps['vaak:bsky:followed-handles:2'][0]) === 1001 && $maps['vaak:bsky:followed-handles:2'][1] === 90,
    'cold request builds complete owner map in bounded chunks');
maintenance_check(ap_bsky_owner_follows_ref(2,'test200.example') && !ap_bsky_owner_follows_ref(2,'unknown.test')
    && $db->reads === 10, '1001 follows use one graph, six profile, three alias reads and no repeated scan');
unset($GLOBALS['ap_bsky_followed_maps']);
$db->reads = 0;
maintenance_check(ap_bsky_owner_follows_ref(2,'test200.example') && ap_bsky_owner_follows_ref(2,'test200.example')
    && $db->reads === 1, 'warm verification is one query per distinct positive');
$db->exec("INSERT INTO bsky_graph_sync VALUES (3,'follow','did:plc:priority'),(3,'block','did:plc:1')");
$did = 'did:plc:priority';
$put->execute(['unrelated',$did,'{"handle":"last.test"}','2026-12-27']);
maintenance_check(ap_bsky_followed_handle_map(3) === ['last.test'=>$did], 'newest by DID fallback');
$put->execute(['https://bsky.app/profile/'.rawurlencode($did),$did,'{"handle":"encoded.test"}','2026-12-25']);
maintenance_check(ap_bsky_followed_handle_map(3) === ['encoded.test'=>$did], 'encoded DID URL outranks fallback');
$put->execute(['https://bsky.app/profile/'.$did,$did,'{"handle":"raw.test"}','2026-12-24']);
maintenance_check(ap_bsky_followed_handle_map(3) === ['raw.test'=>$did], 'plain URL outranks encoded');
$put->execute([$did,$did,'invalid-json','2026-12-23']);
maintenance_check(ap_bsky_followed_handle_map(3) === [], 'malformed canonical cannot fall through');
$db->prepare("UPDATE bsky_actor_profiles SET profile_json=? WHERE actor_ref=?")
    ->execute(['{"handle":"test0.example"}','did:plc:batch1000']);
maintenance_check(count(ap_bsky_followed_handle_map(2)) === 999, 'duplicate handles across batches suppressed');
$db->prepare("UPDATE bsky_actor_profiles SET profile_json=? WHERE actor_ref=?")
    ->execute(['{"handle":"new-name.example"}','did:plc:batch200']);
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(2,'test200.example'), 'canonical rename defeats old positive');
maintenance_check(ap_bsky_owner_follows_ref(2,'new-name.example'), 'old name lookup discovers new canonical name');
$warm = $maps['vaak:bsky:followed-handles:2'];
$did = 'did:plc:batch201';
ap_bsky_actor_profile_cache_upsert($did, 17, ['did'=>$did, 'handle'=>' Renamed.Example ',
    'viewer'=>['following'=>'private-viewer-data']]);
$hint = 'vaak:bsky:handle-hint:v1:renamed.example';
maintenance_check($maps[$hint] === [['did'=>$did],600] && $maps['vaak:bsky:followed-handles:2'] === $warm,
    'DID-only refresh shares just public identity and preserves warm owner map');
$db->reads = 0;
maintenance_check(ap_bsky_owner_follows_ref(2,'https://bsky.app/profile/Renamed.Example')
    && ap_bsky_owner_follows_ref(2,'renamed.example') && $db->reads === 1, 'new name first uses one indexed verification');
maintenance_check(!ap_bsky_owner_follows_ref(2,'test201.example') && !ap_bsky_owner_follows_ref(17,'renamed.example'),
    'old name and unrelated viewer rejected');
$db->reads = 0;
maintenance_check(!ap_bsky_owner_follows_ref(2,'unknown.example') && !ap_bsky_owner_follows_ref(2,'unknown.example')
    && $db->reads === 1, 'unknown name uses one memoized alias probe');
$maps['vaak:bsky:followed-handles:2'][0]['renamed.example'] = 'did:plc:batch202';
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(ap_bsky_owner_follows_ref(2,'renamed.example'), 'stale owner candidate can be replaced after verification');
unset($maps[$hint], $GLOBALS['ap_bsky_followed_maps']);
$maps['vaak:bsky:followed-handles:2'] = $warm;
$db->reads = 0;
maintenance_check(ap_bsky_owner_follows_ref(2,'renamed.example')
    && ap_bsky_owner_follows_ref(2,'https://bsky.app/profile/Renamed.Example')
    && $db->reads === 2 && !isset($maps[$hint]) && $maps['vaak:bsky:followed-handles:2'] === $warm,
    'evicted hint with stale owner map: new name first, two indexed reads total');
maintenance_check(!ap_bsky_owner_follows_ref(17,'renamed.example') && !ap_bsky_owner_follows_ref(2,'test201.example'),
    'alias recovery still rejects another owner and the old name');
maintenance_check(!str_contains($db->query("SELECT profile_json FROM bsky_actor_profiles WHERE actor_ref='renamed.example'")->fetchColumn(), 'viewer')
    && !$db->query("SELECT 1 FROM bsky_actor_viewers WHERE actor_ref='renamed.example'")->fetchColumn(),
    'inferred alias has no viewer data');
$maps[$hint] = [['did'=>'did:plc:batch202'],600];
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(ap_bsky_owner_follows_ref(2,'renamed.example'), 'stale reverse hint cannot mask a verified rename');
unset($maps[$hint]);
$put->execute(['https://bsky.app/profile/renamed.example','did:plc:other','{}','2026-12-27']);
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(2,'renamed.example'), 'disagreeing alias forms fail closed after eviction');
$db->exec("DELETE FROM bsky_actor_profiles WHERE actor_ref='https://bsky.app/profile/renamed.example'");
$db->exec("UPDATE bsky_actor_profiles SET did='did:plc:other' WHERE actor_ref='renamed.example'");
ap_bsky_actor_profile_cache_upsert($did, 17, ['did'=>$did, 'handle'=>'renamed.example']);
maintenance_check($db->query("SELECT did FROM bsky_actor_profiles WHERE actor_ref='renamed.example'")->fetchColumn() === 'did:plc:other',
    'DID refresh cannot take over a conflicting alias');
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(2,'renamed.example'), 'alias transfer defeats public hint');
$db->exec("UPDATE bsky_actor_profiles SET did='did:plc:batch201' WHERE actor_ref='renamed.example'");
unset($maps[$hint]);
ap_bsky_graph_sync_delete(2,'follow',$did);
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(2,'renamed.example'), 'durable alias cannot restore an unfollow');
// A further rename leaves a real historical alias behind. Only the
// canonical name should survive, including when the second hint is lost.
$next = 'did:plc:batch202';
ap_bsky_actor_profile_cache_upsert($next, 17, ['did'=>$next, 'handle'=>'middle.example']);
ap_bsky_actor_profile_cache_upsert('https://bsky.app/profile/'.$next, 17, ['did'=>$next, 'handle'=>'final.example']);
unset($maps['vaak:bsky:handle-hint:v1:middle.example'], $maps['vaak:bsky:handle-hint:v1:final.example']);
maintenance_check(ap_bsky_owner_follows_ref(2,'final.example') && !ap_bsky_owner_follows_ref(2,'middle.example'),
    'two renames with evicted hints ignore historical alias even when its DID is still followed');
$db->exec("UPDATE bsky_actor_profiles SET profile_json='invalid' WHERE actor_ref='did:plc:batch202'");
unset($GLOBALS['ap_bsky_followed_maps']);
maintenance_check(!ap_bsky_owner_follows_ref(2,'final.example'), 'alias cannot bypass a malformed canonical row');
$db->exec('DROP TABLE bsky_actor_profiles');
$before = $maps;
maintenance_check(ap_bsky_followed_handle_map_warm(2) === 0 && $maps === $before, 'failed load never poisons Redis');
$db->reads = 0;
maintenance_check(!ap_bsky_owner_follows_ref(3,'failure.example') && !ap_bsky_owner_follows_ref(3,'retry.example')
    && $db->reads === 2 && $maps === $before, 'read failure held only for this request');
putenv('VAAK_RUST_PREVIEW_PRUNE=0');
$db->exec("CREATE TEMP TABLE link_preview_cards (url text PRIMARY KEY, expires_at text NOT NULL)");
$at = 1704067200;
$insert = $db->prepare("INSERT INTO link_preview_cards VALUES (?,?)");
for ($i = 0; $i < 501; $i++) $insert->execute(["old-$i", gmdate('c',$at-1)]);
$insert->execute(['exact', gmdate('c',$at)]);
maintenance_check(ap_maintain_cache_prune($db,$at,true, 'preview-prune') === 501, 'preview dry count');
maintenance_check(ap_maintain_cache_prune($db,$at,false, 'preview-prune') === 501, 'preview rollback pages');
maintenance_check($db->query("SELECT url FROM link_preview_cards")->fetchAll(PDO::FETCH_COLUMN) === ['exact'], 'strict preview expiry');
putenv('VAAK_RUST_EMOJI_PRUNE=0');
$db->exec("CREATE TEMP TABLE remote_custom_emojis (host text, shortcode text, updated_at text, PRIMARY KEY(host,shortcode));
    CREATE TEMP TABLE remote_emoji_host_meta (host text PRIMARY KEY, fetched_at text);
    INSERT INTO remote_custom_emojis VALUES ('one.test','wave','2023-12-31T23:59:59+00:00'),
        ('one.test','keep','2024-01-01T00:00:00+00:00'), ('did:plc:two','wave','2024-01-01T00:00:01+00:00');
    INSERT INTO remote_emoji_host_meta VALUES ('one.test','2024-01-01T00:00:00+00:00'),
        ('did:plc:two','2023-12-31T23:59:59+00:00')");
maintenance_check(ap_maintain_emoji_prune($db,$at+7*86400,7,true) === [1,1], 'emoji dry run');
maintenance_check(ap_maintain_emoji_prune($db,$at+7*86400,7,false) === [1,1], 'emoji rollback');
maintenance_check(ap_maintain_emoji_prune($db,$at+7*86400,7,false) === [0,0], 'emoji idempotent');
maintenance_check($db->query("SELECT host FROM remote_custom_emojis WHERE shortcode='wave'")->fetchColumn() === 'did:plc:two'
    && $db->query("SELECT host FROM remote_emoji_host_meta")->fetchColumn() === 'one.test', 'independent host clocks');
putenv('VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE=0');
$db->exec("CREATE TEMP TABLE ap_notification_projection (owner_user_id integer, notification_id text,
    updated_at text, PRIMARY KEY(owner_user_id,notification_id));
    INSERT INTO ap_notification_projection VALUES (1,'same','2023-12-31T23:59:59+00:00'),
        (2,'same','2024-01-01T00:00:00+00:00'), (1,'fresh','2024-01-01T00:00:01+00:00')");
$projection = static fn (bool $dry) => ap_maintain_cache_prune($db,$at+30*86400,$dry,'notification-projection-prune');
maintenance_check($projection(true) === 1 && $projection(false) === 1, 'projection count and fallback');
maintenance_check($projection(false) === 0 && (int)$db->query("SELECT owner_user_id FROM ap_notification_projection
    WHERE notification_id='same'")->fetchColumn() === 2, 'projection owner and strict cutoff');
echo "maintenance-cache-smoke: PASS ($checks checks)\n";
