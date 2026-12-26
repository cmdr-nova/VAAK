<?php
declare(strict_types=1);
/**
 * Bluesky deletes: remembered Jetstream deletes, the delete sweep for posts by
 * accounts nobody follows, and the cached timeline body filter. SQLite in
 * memory, XRPC recorded.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_post_gone_migrate', 'ap_bsky_post_gone_remember', 'ap_bsky_post_is_gone',
    'ap_bsky_confirm_post_batch',
]);
reference_load(dirname(__DIR__) . '/ap-mastodon.php', ['ap_masto_timeline_body_drop_deleted_bsky']);
const AP_BSKY_PUBLIC_API = 'https://public.api.test';
const AP_BSKY_GONE_CHECK_POINTS = [300, 1800, 10800, 43200, 129600];
const AP_BSKY_GONE_SWEEP_WINDOW = 172800;
const AP_BSKY_GONE_SWEEP_BATCH = 100;
require dirname(__DIR__) . '/ap-bsky-gone-sweep.php';

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_driver(PDO $db): string { return 'sqlite'; }
function ap_bsky_posts_migrate(): void {}
$GLOBALS['calls'] = [];
$GLOBALS['gone'] = [];
$GLOBALS['xrpc_down'] = false;
function ap_bsky_xrpc(string $host, string $nsid, string $method, array $query, $body, $tok, int $timeout): array
{
    $uris = $query['uris'];
    $GLOBALS['calls'][] = $uris;
    if (isset($GLOBALS['bad_body'])) return ['ok' => true, 'status' => 200, 'body' => $GLOBALS['bad_body']];
    if ($GLOBALS['xrpc_down']) return ['ok' => false, 'status' => 502];
    $posts = [];
    foreach ($uris as $u) {
        if (!isset($GLOBALS['gone'][$u])) $posts[] = ['uri' => $u];
    }
    return ['ok' => true, 'status' => 200, 'body' => json_encode(['posts' => $posts]), 'json' => ['posts' => $posts]];
}
$GLOBALS['tombstoned'] = [];
function ap_bsky_tombstone_uri(string $uri, ?int $owner = null, bool $remember = false): bool
{
    $GLOBALS['tombstoned'][] = $uri;
    ap_db()->prepare('DELETE FROM bsky_posts WHERE bsky_uri = ?')->execute([$uri]);
    return true;
}

$fail = [];
$check = static function (bool $ok, string $what) use (&$fail): void { if (!$ok) $fail[] = $what; };

// Check schedule.
$p = 1_000_000;
$check(!ap_bsky_gone_check_due($p, null, $p + 100), 'not due before 5 min');
$check(ap_bsky_gone_check_due($p, null, $p + 301), 'due at 5 min');
$check(!ap_bsky_gone_check_due($p, $p + 400, $p + 1000), 'checked after 5 min point');
$check(ap_bsky_gone_check_due($p, $p + 400, $p + 1900), 'due at 30 min');
$check(ap_bsky_gone_check_due($p, $p + 2000, $p + 43300), 'due at 12 h');
$check(!ap_bsky_gone_check_due($p, null, $p + 172900), 'past the window');

$db = ap_db();
$db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, author_did TEXT, published_at TEXT, indexed_at TEXT, seen_at TEXT)');
$db->exec('CREATE TABLE bsky_sessions (owner_user_id INTEGER, did TEXT)');
$db->exec('CREATE TABLE bsky_graph_sync (owner_user_id INTEGER, kind TEXT, target_did TEXT)');
$db->exec("INSERT INTO bsky_sessions VALUES (1, 'did:plc:me')");
$db->exec("INSERT INTO bsky_graph_sync VALUES (1, 'follow', 'did:plc:friend')");
ap_bsky_post_gone_migrate();

// Remembered deletes.
ap_bsky_post_gone_remember('at://did:plc:friend/app.bsky.feed.post/del');
ap_bsky_post_gone_remember('at://did:plc:friend/app.bsky.feed.post/del');
ap_bsky_post_gone_remember('at://did:plc:friend/app.bsky.feed.repost/r1');
$check(ap_bsky_post_is_gone('at://did:plc:friend/app.bsky.feed.post/del'), 'remembered delete');
$check(!ap_bsky_post_is_gone('at://did:plc:friend/app.bsky.feed.post/live'), 'live post not gone');
$check(!ap_bsky_post_is_gone('at://did:plc:friend/app.bsky.feed.repost/r1'), 'reposts are not remembered');

// Sweep: strangers only, at their check points.
$now = 2_000_000_000;
$ins = $db->prepare('INSERT INTO bsky_posts VALUES (?, ?, ?, NULL, ?)');
$at = static fn(int $ago): string => gmdate('c', $now - $ago);
$ins->execute(['at://did:plc:stranger/app.bsky.feed.post/a', 'did:plc:stranger', $at(600), $at(10)]);
$ins->execute(['at://did:plc:stranger/app.bsky.feed.post/b', 'did:plc:stranger', $at(2000), $at(10)]);
$ins->execute(['at://did:plc:stranger/app.bsky.feed.post/new', 'did:plc:stranger', $at(60), $at(10)]);
$ins->execute(['at://did:plc:friend/app.bsky.feed.post/f', 'did:plc:friend', $at(600), $at(10)]);
$ins->execute(['at://did:plc:me/app.bsky.feed.post/m', 'did:plc:me', $at(600), $at(10)]);
$GLOBALS['gone']['at://did:plc:stranger/app.bsky.feed.post/b'] = true;

foreach (['{}', '{"posts":{}}', '{"posts":[{}]}', '{"posts":[{"uri":"other"}]}', '{"error":"bad","posts":[]}'] as $invalid) {
    $GLOBALS['bad_body'] = $invalid;
    $r = ap_bsky_gone_sweep(100, 8.0, $now);
    $check($r['failed'] === 2 && !$GLOBALS['tombstoned'], 'invalid response rejected ' . $invalid);
}
$GLOBALS['bad_body'] = '{"posts":[]}';
$check(ap_bsky_confirm_post_batch(['at://did:plc:stranger/app.bsky.feed.post/b'], 6) === [], 'valid empty result');
unset($GLOBALS['bad_body']);
$GLOBALS['calls'] = [];
$GLOBALS['xrpc_down'] = true;
$r = ap_bsky_gone_sweep(100, 8.0, $now);
$check($r === ['checked' => 0, 'removed' => 0, 'failed' => 2], 'failed call removes nothing ' . json_encode($r));
$check($GLOBALS['tombstoned'] === [], 'failed call tombstones nothing');

$GLOBALS['xrpc_down'] = false;
$GLOBALS['calls'] = [];
$r = ap_bsky_gone_sweep(100, 8.0, $now);
$asked = $GLOBALS['calls'][0] ?? [];
sort($asked);
$check($asked === ['at://did:plc:stranger/app.bsky.feed.post/a', 'at://did:plc:stranger/app.bsky.feed.post/b'], 'asked only due strangers ' . json_encode($asked));
$check($r === ['checked' => 2, 'removed' => 1, 'failed' => 0], 'sweep result ' . json_encode($r));
$check($GLOBALS['tombstoned'] === ['at://did:plc:stranger/app.bsky.feed.post/b'], 'deleted stranger tombstoned');
$GLOBALS['calls'] = [];
ap_bsky_gone_sweep(100, 8.0, $now + 30);
$check($GLOBALS['calls'] === [], 'checked post not asked again before its next point');

// Cached timeline body filter.
$body = json_encode([
    ['id' => '1', 'uri' => 'at://did:plc:stranger/app.bsky.feed.post/a', 'emojis' => [], 'account' => ['fields' => new stdClass()]],
    ['id' => '2', 'uri' => 'at://did:plc:stranger/app.bsky.feed.post/b'],
    ['id' => '3', 'uri' => 'https://mkultra.monster/users/a/notes/1', 'quote' => ['quoted_status' => ['uri' => 'at://did:plc:x/app.bsky.feed.post/uncached']]],
    ['id' => '4', 'uri' => 'https://mkultra.monster/users/a/notes/2', 'reblog' => ['uri' => 'at://did:plc:stranger/app.bsky.feed.post/b']],
], JSON_UNESCAPED_SLASHES);
$out = json_decode(ap_masto_timeline_body_drop_deleted_bsky($body), true);
$check(array_column($out, 'id') === ['1', '3'], 'body filter ids ' . json_encode(array_column($out, 'id')));
$check(str_contains(ap_masto_timeline_body_drop_deleted_bsky($body), '"fields":{}'), 'empty objects survive re-encode');
$plain = '[{"id":"9","uri":"https://x.test/1"}]';
$check(ap_masto_timeline_body_drop_deleted_bsky($plain) === $plain, 'non-Bluesky body untouched');

if ($fail !== []) {
    fwrite(STDERR, implode("\n", $fail) . "\n");
    exit(1);
}
echo "bsky-deleted-posts-smoke: ok\n";
