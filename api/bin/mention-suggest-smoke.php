<?php
declare(strict_types=1);
/**
 * Composer @mention suggestions (api/ap-mention-suggest.php): sources, order,
 * handles written per network, hidden accounts, Bridgy twins and the Bluesky
 * fallback. SQLite in memory, Bluesky calls stubbed. No Postgres or Redis.
 */
$checks = 0;
function ms_check(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    $GLOBALS['checks']++;
}

$GLOBALS['ms_db'] = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
function ap_db(): PDO
{
    return $GLOBALS['ms_db'];
}
$GLOBALS['ms_bsky_session'] = ['owner_user_id' => 1, 'pds_host' => 'https://pds.example', 'did' => 'did:plc:self'];
$GLOBALS['ms_xrpc_calls'] = [];
$GLOBALS['ms_pds_fails'] = false;
function ap_bsky_session_row(int $owner): ?array
{
    return $owner === 1 ? $GLOBALS['ms_bsky_session'] : null;
}
function ap_bsky_session_did(?array $s): string
{
    return (string) ($s['did'] ?? '');
}
function ap_bsky_access_token(int $owner, bool $force = false, int $timeout = 6): array
{
    return ['ok' => true, 'access' => 'tok'];
}
const AP_BSKY_PUBLIC_API = 'https://public.api.bsky.app';
function ap_bsky_xrpc(string $base, string $nsid, string $method = 'GET', ?array $query = null, ?array $body = null, ?string $bearer = null, int $timeout = 6): array
{
    $GLOBALS['ms_xrpc_calls'][] = [$base, $nsid, $query, $bearer];
    if ($base === 'https://pds.example' && $GLOBALS['ms_pds_fails']) {
        return ['ok' => false, 'status' => 502];
    }
    return ['ok' => true, 'json' => ['actors' => [
        ['did' => 'did:plc:stranger', 'handle' => 'alicat.bsky.social', 'displayName' => 'Ali Cat', 'avatar' => 'https://cdn.bsky.app/a.jpg', 'viewer' => []],
        ['did' => 'did:plc:friend', 'handle' => 'alison.bsky.social', 'displayName' => '', 'viewer' => ['following' => 'at://x']],
        ['did' => 'did:plc:blocked', 'handle' => 'alibad.bsky.social', 'viewer' => ['blocking' => 'at://y']],
        ['did' => 'did:plc:listed', 'handle' => 'alilist.bsky.social', 'viewer' => []],
        ['did' => 'did:plc:self', 'handle' => 'me.bsky.social', 'viewer' => []],
        ['did' => 'did:plc:bad', 'handle' => 'handle.invalid', 'viewer' => []],
        ['did' => 'did:plc:alicetwin', 'handle' => 'alitwin.bsky.mkultra.monster', 'displayName' => 'Alice Twin', 'viewer' => ['following' => 'at://t']],
        ['did' => 'did:plc:zed', 'handle' => 'alized.bsky.social', 'displayName' => 'Zed on Bluesky', 'viewer' => []],
        ['did' => 'did:plc:js', 'handle' => 'alijs.bsky.social', 'avatar' => 'javascript:alert(1)', 'viewer' => []],
    ]]];
}
function ap_search_account_hidden(array $acc, int $owner): bool
{
    return in_array((string) ($acc['uri'] ?? ''), ['https://mute.example/users/alimuted'], true);
}
function admin_actor_avatar_url(?string $actorId): string
{
    return 'https://cdn.example/av/' . md5((string) $actorId) . '.webp';
}
function ap_local_avatar_url(?string $icon): string
{
    return $icon ?: 'https://mkultra.monster/img/avatar/local-default.webp';
}

$db = ap_db();
$db->exec("CREATE TABLE ap_users(id INTEGER PRIMARY KEY, actor_key TEXT, username TEXT, actor_id TEXT, disabled_at TEXT);
CREATE TABLE actor_profile(actor_key TEXT PRIMARY KEY, name TEXT, icon_url TEXT);
CREATE TABLE remote_actors(actor_id TEXT PRIMARY KEY, username TEXT, display_name TEXT, host TEXT, updated_at TEXT);
CREATE TABLE following(owner_actor_id TEXT, actor_id TEXT, followed_at TEXT, host TEXT);
CREATE TABLE followers(owner_actor_id TEXT, actor_id TEXT, followed_at TEXT, host TEXT, username TEXT);
CREATE TABLE bsky_hide_dids(owner_user_id INTEGER, did TEXT, reason TEXT);
CREATE TABLE bsky_sessions(owner_user_id INTEGER PRIMARY KEY, handle TEXT, did TEXT);");
$me = 'https://mkultra.monster/users/cmdr_nova';
$db->exec("INSERT INTO ap_users VALUES
 (1,'cmdr_nova','cmdr_nova','$me',NULL),
 (2,'alice_local','alice_local','https://mkultra.monster/users/alice_local',NULL),
 (3,'gone','alias_gone','https://mkultra.monster/users/gone','2026-01-01'),
 (4,'zed','zed','https://mkultra.monster/users/zed',NULL);
INSERT INTO bsky_sessions VALUES (1,'me.bsky.social','did:plc:self'),
 (2,'alitwin.bsky.mkultra.monster','did:plc:alicetwin'), (4,'old-zed.bsky.social','did:plc:zed');
INSERT INTO actor_profile VALUES ('alice_local','Alice Here',NULL);
INSERT INTO remote_actors VALUES
 ('https://mastodon.example/users/alix','alix','Alix','mastodon.example','2026-12-01'),
 ('https://other.example/users/alina','alina','Alina <b>x</b>','other.example','2026-12-02'),
 ('https://mute.example/users/alimuted','alimuted','Muted','mute.example','2026-12-03'),
 ('https://bsky.brid.gy/ap/did:plc:friend','alison.bsky.social','Bridged','bsky.brid.gy','2026-12-04'),
 ('https://far.example/users/alistair','alistair','Stranger','far.example','2026-11-01'),
 ('https://far.example/users/x_ali','x_ali','Contains only','far.example','2026-11-01'),
 ('https://evil.example/users/bad','ali\"><img','Bad','evil.example','2026-11-01');
INSERT INTO following VALUES ('$me','https://mastodon.example/users/alix','2026-12-01','mastodon.example'),
 ('$me','https://mute.example/users/alimuted','2026-12-01','mute.example'),
 ('$me','https://bsky.brid.gy/ap/did:plc:friend','2026-12-01','bsky.brid.gy');
INSERT INTO followers VALUES ('$me','https://other.example/users/alina','2026-12-01','other.example','alina');
INSERT INTO bsky_hide_dids VALUES (1,'did:plc:listed','listblock');");

require dirname(__DIR__) . '/ap-mention-suggest.php';

// Parsing.
ms_check(ap_mention_suggest_parse('@ali') === ['raw' => 'ali', 'user' => 'ali', 'host' => ''], 'parse plain');
ms_check(ap_mention_suggest_parse('Ali@Mast')['host'] === 'mast', 'parse host part');
ms_check(ap_mention_suggest_parse('') === null && ap_mention_suggest_parse('a b') === null
    && ap_mention_suggest_parse("a'--") === null && ap_mention_suggest_parse('@host') !== null
    && ap_mention_suggest_parse(str_repeat('a', 101)) === null, 'parse rejects junk');
ms_check(ap_mention_suggest_like_prefix('a_b%') === 'a\\_b\\%%', 'LIKE wildcards escaped');

$rows = ap_mention_suggest(1, $me, 'ali');
$inserts = array_column($rows, 'insert');
ms_check(count($rows) <= AP_MENTION_SUGGEST_LIMIT, 'limit kept');
ms_check($inserts[0] === '@alice_local' && $rows[0]['network'] === 'local' && $rows[0]['name'] === 'Alice Here', 'local first, as bare @user');
ms_check($rows[0]['bsky_handle'] === '@alitwin.bsky.mkultra.monster', 'local row carries its Bluesky handle');
ms_check(!in_array('@alitwin.bsky.mkultra.monster', $inserts, true), 'Bluesky twin folded into the VAAK row');
ms_check(in_array('@zed', $inserts, true) && !in_array('@alized.bsky.social', $inserts, true)
    && array_column($rows, null, 'insert')['@zed']['bsky_handle'] === '@old-zed.bsky.social', 'Bluesky-only hit on a twin (matched by DID) shows as the VAAK account');
ms_check(!array_key_exists('did', $rows[3]), 'internal did key not sent');
ms_check(!in_array('@cmdr_nova', $inserts, true) && !in_array('@alias_gone', $inserts, true), 'self and disabled left out');
ms_check(in_array('@alix@mastodon.example', $inserts, true), 'followed fediverse account as @user@host');
ms_check(in_array('@alison.bsky.social', $inserts, true), 'followed Bluesky account as @handle');
$rank = array_flip($inserts);
ms_check($rank['@alix@mastodon.example'] < $rank['@alicat.bsky.social']
    && $rank['@alison.bsky.social'] < $rank['@alina@other.example'], 'followed accounts before the rest');
ms_check(!in_array('@alimuted@mute.example', $inserts, true), 'VAAK-muted account hidden');
ms_check(!in_array('@alibad.bsky.social', $inserts, true) && !in_array('@alilist.bsky.social', $inserts, true)
    && !in_array('@me.bsky.social', $inserts, true) && !in_array('@handle.invalid', $inserts, true), 'Bluesky blocks, block lists, self and invalid handles hidden');
ms_check(!in_array('@alison.bsky.social@bsky.brid.gy', $inserts, true), 'Bridgy twin dropped when Bluesky is connected');
ms_check(!in_array('@x_ali@far.example', $inserts, true), 'strangers match by username prefix only');
foreach ($rows as $r) {
    ms_check(preg_match('/^@[A-Za-z0-9_.\-]+(@[a-z0-9.\-]+)?$/', $r['insert']) === 1, 'insert is a plain handle: ' . $r['insert']);
    ms_check($r['avatar'] === '' || str_starts_with($r['avatar'], 'https://'), 'avatar https or empty');
}
$byInsert = array_column($rows, null, 'insert');
ms_check(isset($byInsert['@alijs.bsky.social']) && $byInsert['@alijs.bsky.social']['avatar'] === '', 'javascript: avatar dropped');
ms_check($byInsert['@alison.bsky.social']['name'] === 'alison.bsky.social', 'empty display name falls back to handle');
$last = end($GLOBALS['ms_xrpc_calls']);
ms_check($last[0] === 'https://pds.example' && $last[1] === 'app.bsky.actor.searchActorsTypeahead' && $last[3] === 'tok', 'Bluesky asked through the session');

// Host part: only fediverse, no Bluesky call.
$GLOBALS['ms_xrpc_calls'] = [];
$rows = ap_mention_suggest(1, $me, 'al@other');
ms_check(array_column($rows, 'insert') === ['@alina@other.example'], 'user@host narrows to that host');
ms_check($GLOBALS['ms_xrpc_calls'] === [], 'no Bluesky call for user@host');

// Session call fails: public AppView fallback.
$GLOBALS['ms_pds_fails'] = true;
$GLOBALS['ms_xrpc_calls'] = [];
$rows = ap_mention_suggest(1, $me, 'alis');
ms_check(count($GLOBALS['ms_xrpc_calls']) === 2 && $GLOBALS['ms_xrpc_calls'][1][0] === AP_BSKY_PUBLIC_API
    && $GLOBALS['ms_xrpc_calls'][1][3] === null, 'falls back to the public AppView without a token');
ms_check(in_array('@alistair@far.example', array_column($rows, 'insert'), true), 'stranger found by prefix');

// No Bluesky account: no Bluesky rows, Bridgy twin stays as a fediverse handle.
$GLOBALS['ms_xrpc_calls'] = [];
$db->exec("INSERT INTO following VALUES ('https://mkultra.monster/users/alice_local','https://bsky.brid.gy/ap/did:plc:friend','2026-12-01','bsky.brid.gy')");
$rows = ap_mention_suggest(2, 'https://mkultra.monster/users/alice_local', 'alis');
ms_check($GLOBALS['ms_xrpc_calls'] === [], 'no Bluesky call without a Bluesky account');
ms_check(in_array('@alison.bsky.social@bsky.brid.gy', array_column($rows, 'insert'), true), 'Bridgy handle offered without Bluesky');
ms_check(ap_mention_suggest(0, '', 'ali') === [], 'signed-out owner gets nothing');

echo "mention-suggest-smoke: $checks checks ok\n";
