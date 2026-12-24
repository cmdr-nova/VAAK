<?php
declare(strict_types=1);
/**
 * Moderation lists deleted (or unsubscribed) on Bluesky must stop applying in
 * VAAK: the list mirror goes, and so do the Bluesky hide rows that came from
 * it, without one full hide-set pull per list. A failed subscription fetch
 * must not switch an owned list's action off.
 * SQLite in memory; no network.
 */
$api = getenv('VAAK_BSKY_LIST_API') ?: dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

const AP_LIST_MAX_MEMBERS = 500;

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['pdo']->exec("CREATE TABLE bsky_hide_dids (owner_user_id INTEGER NOT NULL, did TEXT NOT NULL, reason TEXT NOT NULL,
    list_uri TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL, PRIMARY KEY (owner_user_id, did, reason, list_uri))");
$GLOBALS['pdo']->exec("CREATE TABLE masto_lists (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_user_id INTEGER NOT NULL, title TEXT,
    list_kind TEXT, bsky_list_uri TEXT, bsky_moderation_action TEXT DEFAULT 'none', bsky_mod_action_uri TEXT, bsky_list_source TEXT,
    replies_policy TEXT, exclusive INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)");
$GLOBALS['pdo']->exec("CREATE TABLE masto_list_accounts (list_id INTEGER NOT NULL, actor_id TEXT NOT NULL, bsky_did TEXT, bsky_item_uri TEXT,
    added_at TEXT, PRIMARY KEY (list_id, actor_id))");

// nsid (getList: nsid + ' ' + list uri) => json, null = 500, 'gone' = List not found.
$GLOBALS['xrpc'] = [];
$GLOBALS['hide_refreshes'] = 0;
$GLOBALS['touched'] = 0;

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_db_now(): string { return gmdate('c'); }
function ap_db_last_insert_id(string $table, string $column = 'id', ?PDO $db = null): int { return (int) ap_db()->lastInsertId(); }
function ap_bsky_session_row(int $owner): ?array { return $owner === 1 ? ['did' => 'did:plc:valerie', 'pds_host' => 'https://pds.example'] : null; }
function ap_bsky_account_xrpc(int $owner, string $nsid, string $method = 'GET', ?array $query = null, ?array $body = null): array
{
    $key = $nsid === 'app.bsky.graph.getList' ? $nsid . ' ' . ($query['list'] ?? '') : $nsid;
    $j = array_key_exists($key, $GLOBALS['xrpc']) ? $GLOBALS['xrpc'][$key] : ['cursor' => null];
    if ($j === 'gone') return ['ok' => false, 'status' => 400, 'error' => 'List not found'];
    return $j === null ? ['ok' => false, 'status' => 500, 'error' => 'InternalServerError'] : ['ok' => true, 'status' => 200, 'json' => $j];
}
function ap_bsky_refresh_hide_set(int $owner, bool $force = false): array { $GLOBALS['hide_refreshes']++; return ['ok' => true]; }
function ap_bsky_hide_notifications_touch(int $owner): void { $GLOBALS['touched']++; }
function ap_bsky_hide_did_set_clear_cache(?int $owner = null): void {}
function ap_bsky_add_graph_list_member(int $owner, string $listUri, string $did): array { return ['ok' => false, 'error' => 'List not found']; }
function ap_bsky_resolve_target_did(string $actor, int $owner): ?string { return null; }

reference_load($api . '/ap-bsky.php', ['ap_bsky_get_graph_list']);
reference_load($api . '/ap-lists.php', [
    'ap_lists_sync_bsky', 'ap_lists_bsky_action_for_uri', 'ap_lists_drop_bsky_hide_rows', 'ap_lists_moderation_cache_clear',
]);

$checks = 0;
function ls_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['checks']++;
}
function ls_lists(): array
{
    return ap_db()->query('SELECT bsky_list_uri, bsky_moderation_action FROM masto_lists ORDER BY bsky_list_uri')->fetchAll(PDO::FETCH_KEY_PAIR);
}
function ls_hide(): array
{
    return array_map(static fn(array $r): string => $r['reason'] . ' ' . $r['did'] . ' ' . $r['list_uri'],
        ap_db()->query('SELECT reason, did, list_uri FROM bsky_hide_dids ORDER BY reason, did, list_uri')->fetchAll());
}
function ls_seed_list(string $uri, string $action, string $source, string $did): void
{
    $now = gmdate('c');
    ap_db()->prepare("INSERT INTO masto_lists (owner_user_id, title, list_kind, bsky_list_uri, bsky_moderation_action, bsky_list_source, replies_policy, created_at, updated_at) VALUES (1, ?, 'moderation', ?, ?, ?, 'list', ?, ?)")
        ->execute([$uri, $uri, $action, $source, $now, $now]);
    $id = (int) ap_db()->lastInsertId();
    ap_db()->prepare('INSERT INTO masto_list_accounts (list_id, actor_id, bsky_did, added_at) VALUES (?, ?, ?, ?)')
        ->execute([$id, 'https://bsky.app/profile/' . $did, $did, $now]);
    if ($action !== 'none') {
        ap_db()->prepare('INSERT INTO bsky_hide_dids VALUES (1, ?, ?, ?, ?)')
            ->execute([$did, $action === 'block' ? 'listblock' : 'listmute', $uri, $now]);
    }
}
function ls_list_view(string $uri): array
{
    return ['uri' => $uri, 'name' => $uri, 'purpose' => 'app.bsky.graph.defs#modlist'];
}

$own1 = 'at://did:plc:valerie/app.bsky.graph.list/one';
$own2 = 'at://did:plc:valerie/app.bsky.graph.list/two';
$kept = 'at://did:plc:valerie/app.bsky.graph.list/kept';
$sub = 'at://did:plc:other/app.bsky.graph.list/sub';
ls_seed_list($own1, 'block', 'bsky', 'did:plc:a');
ls_seed_list($own2, 'mute', 'vaak', 'did:plc:b');
ls_seed_list($kept, 'block', 'bsky', 'did:plc:c');
ls_seed_list($sub, 'block', 'subscription', 'did:plc:d');
// did:plc:a is also blocked directly: that block must stay.
ap_db()->exec("INSERT INTO bsky_hide_dids VALUES (1, 'did:plc:a', 'block', '', '2026-12-01T00:00:00+00:00')");

// Two owned lists and the subscribed list were deleted on Bluesky.
$GLOBALS['xrpc'] = [
    'app.bsky.graph.getLists' => ['lists' => [ls_list_view($kept)]],
    'app.bsky.graph.getListBlocks' => ['lists' => [ls_list_view($kept)]],
    'app.bsky.graph.getListMutes' => ['lists' => []],
    'app.bsky.graph.getList ' . $kept => ['items' => [['uri' => 'at://item/c', 'subject' => ['did' => 'did:plc:c']]]],
    'app.bsky.graph.getList ' . $sub => 'gone',
];
$res = ap_lists_sync_bsky(1, true);
ls_check(!empty($res['ok']), 'sync ok');
ls_check(ls_lists() === [$kept => 'block'], 'deleted lists removed, kept list still blocks: ' . json_encode(ls_lists()));
ls_check((int) ap_db()->query('SELECT COUNT(*) FROM masto_list_accounts')->fetchColumn() === 1, 'members of deleted lists removed');
ls_check(ls_hide() === ['block did:plc:a ', 'listblock did:plc:c ' . $kept], 'hide rows of deleted lists dropped: ' . json_encode(ls_hide()));
ls_check($GLOBALS['hide_refreshes'] === 0, 'no full hide-set pull per deleted list');
ls_check($GLOBALS['touched'] >= 1, 'hide caches touched');

// getListBlocks fails: the kept list must keep blocking.
$GLOBALS['xrpc']['app.bsky.graph.getListBlocks'] = null;
$res = ap_lists_sync_bsky(1, true);
ls_check(!empty($res['ok']), 'sync ok with failed subscriptions');
ls_check(ls_lists() === [$kept => 'block'], 'partial subscription fetch keeps the action: ' . json_encode(ls_lists()));
ls_check(in_array('listblock did:plc:c ' . $kept, ls_hide(), true), 'partial fetch keeps hide rows');

// Unsubscribed on Bluesky (list still exists): action off, its hide rows go.
$GLOBALS['xrpc']['app.bsky.graph.getListBlocks'] = ['lists' => []];
$res = ap_lists_sync_bsky(1, true);
ls_check(ls_lists() === [$kept => 'none'], 'unsubscribed owned list is inactive');
ls_check(ls_hide() === ['block did:plc:a '], 'unsubscribed list hide rows dropped: ' . json_encode(ls_hide()));

// getLists fails: nothing is deleted.
$GLOBALS['xrpc']['app.bsky.graph.getLists'] = null;
$res = ap_lists_sync_bsky(1, true);
ls_check(empty($res['ok']) && ls_lists() === [$kept => 'none'], 'failed getLists deletes nothing');

echo "bsky-list-delete-sync-smoke: {$checks} checks passed\n";
