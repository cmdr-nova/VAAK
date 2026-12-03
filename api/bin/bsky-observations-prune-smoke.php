<?php
declare(strict_types=1);
/**
 * ap_bsky_posts_prune also drops bsky_post_observations rows whose post left
 * the cache, once they are older than the cutoff. Observations for cached
 * posts, and recent orphans (the post may still be on its way in), stay.
 * SQLite in memory; no network.
 */
$api = dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db = $GLOBALS['pdo'];
$db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, seen_at TEXT NOT NULL)');
$db->exec('CREATE TABLE bsky_post_links (bsky_uri TEXT PRIMARY KEY, seen_at TEXT NOT NULL)');
$db->exec('CREATE TABLE bsky_crossposts (bsky_uri TEXT)');
$db->exec('CREATE TABLE bsky_post_observations (bsky_uri TEXT NOT NULL, owner_user_id INTEGER NOT NULL,
    first_seen_at TEXT NOT NULL, last_seen_at TEXT NOT NULL, PRIMARY KEY (bsky_uri, owner_user_id))');

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_bsky_posts_migrate(): void {}
function ap_bsky_post_links_migrate(): void {}
function ap_bsky_post_observations_migrate(?PDO $db = null): void {}

reference_load($api . '/ap-bsky.php', ['ap_bsky_posts_prune']);

$old = '2026-10-01T00:00:00+00:00';
$cutoff = '2026-11-01T00:00:00+00:00';
$new = '2026-11-20T00:00:00+00:00';
$db->exec("INSERT INTO bsky_posts VALUES ('at://old-post', '{$old}'), ('at://kept-post', '{$new}')");
$obs = $db->prepare('INSERT INTO bsky_post_observations VALUES (?, ?, ?, ?)');
foreach ([
    ['at://kept-post', 1, $old, $old],      // cached post: stays even when old
    ['at://old-post', 1, $old, $old],       // post pruned in this run: goes
    ['at://gone-long-ago', 1, $old, $old],  // orphan, old: goes
    ['at://gone-long-ago', 2, $old, $old],  // same orphan, other owner: goes
    ['at://not-cached-yet', 1, $new, $new], // orphan, recent: stays
] as $row) {
    $obs->execute($row);
}

$checks = 0;
function op_check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "bsky-observations-prune-smoke: FAIL: {$message}\n");
        exit(1);
    }
    $GLOBALS['checks']++;
}

$dry = ap_bsky_posts_prune($cutoff, true);
op_check(($dry['observations'] ?? -1) === 2, 'dry run counts the two old orphans before the post prune');
op_check((int) $db->query('SELECT COUNT(*) FROM bsky_post_observations')->fetchColumn() === 5, 'dry run deletes nothing');

$res = ap_bsky_posts_prune($cutoff, false);
op_check(($res['posts'] ?? -1) === 1, 'old post pruned');
op_check(($res['observations'] ?? -1) === 3, 'three orphan observations pruned');
$left = $db->query('SELECT bsky_uri FROM bsky_post_observations ORDER BY bsky_uri')->fetchAll(PDO::FETCH_COLUMN);
op_check($left === ['at://kept-post', 'at://not-cached-yet'], 'kept rows: ' . implode(',', $left));

echo "bsky-observations-prune-smoke: PASS ({$checks} checks)\n";
