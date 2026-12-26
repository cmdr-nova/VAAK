<?php
declare(strict_types=1);
/**
 * Author-feed delete reconcile checks missing cached posts with one AppView
 * getPosts call per 25 URIs (not one per URI) and still tombstones only the
 * posts AppView does not return. SQLite in memory, XRPC recorded.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_reconcile_author_cache_deletes', 'ap_bsky_confirm_post_batch', 'ap_bsky_purge_missing_uris']);
const AP_BSKY_PUBLIC_API = 'https://public.api.test';

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_posts_migrate(): void {}
function ap_bsky_uri_is_session_repo(string $uri): bool { return false; }
function ap_bsky_get_record_direct(string $uri, int $t): array { return []; }
$GLOBALS['calls'] = [];
$GLOBALS['tombstoned'] = [];
$GLOBALS['gone'] = [];
function ap_bsky_xrpc(string $host, string $nsid, string $method, array $query, $body, $tok, int $timeout): array
{
    $uris = $query['uris'];
    $GLOBALS['calls'][] = count($uris);
    $posts = [];
    foreach ($uris as $u) {
        if (!isset($GLOBALS['gone'][$u])) $posts[] = ['uri' => $u];
    }
    return ['ok' => true, 'status' => 200, 'body' => json_encode(['posts' => $posts]), 'json' => ['posts' => $posts]];
}
function ap_bsky_tombstone_uri(string $uri, ?int $owner): bool { $GLOBALS['tombstoned'][] = $uri; return true; }

$db = ap_db();
$db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, author_did TEXT, published_at TEXT, indexed_at TEXT)');
$ins = $db->prepare('INSERT INTO bsky_posts VALUES (?, ?, ?, ?)');
$did = 'did:plc:author';
$feed = [];
for ($i = 0; $i < 3; $i++) {
    $uri = "at://$did/app.bsky.feed.post/live$i";
    $ins->execute([$uri, $did, '2026-12-03T08:00:00+00:00', null]);
    $feed[] = ['post' => ['uri' => $uri, 'record' => ['createdAt' => '2026-12-03T07:00:00Z']]];
}
// 60 cached replies the posts_and_author_threads feed leaves out; 2 were deleted.
for ($i = 0; $i < 60; $i++) {
    $ins->execute(["at://$did/app.bsky.feed.post/reply$i", $did, '2026-12-03T08:30:00+00:00', null]);
}
$GLOBALS['gone']["at://$did/app.bsky.feed.post/reply7"] = true;
$GLOBALS['gone']["at://$did/app.bsky.feed.post/reply42"] = true;
// Older than the feed window: never checked.
$ins->execute(["at://$did/app.bsky.feed.post/old", $did, '2026-11-01T00:00:00+00:00', null]);

$n = ap_bsky_reconcile_author_cache_deletes($did, $feed, 1);
sort($GLOBALS['tombstoned']);
$fail = [];
if ($GLOBALS['calls'] !== [25, 25, 10]) $fail[] = 'calls ' . json_encode($GLOBALS['calls']);
if ($n !== 2) $fail[] = "tombstoned count $n";
if ($GLOBALS['tombstoned'] !== ["at://$did/app.bsky.feed.post/reply42", "at://$did/app.bsky.feed.post/reply7"]) $fail[] = 'tombstoned ' . json_encode($GLOBALS['tombstoned']);
if ($fail !== []) {
    fwrite(STDERR, implode("\n", $fail) . "\n");
    exit(1);
}
echo "bsky-author-reconcile-batch-smoke: ok\n";
