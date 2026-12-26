<?php
declare(strict_types=1);
/**
 * ap_bsky_posts_prune also drops bsky_post_observations rows whose post left
 * the cache, once they are older than the cutoff. Observations for cached
 * posts, and recent orphans (the post may still be on its way in), stay.
 * Temporary tables only. No Bluesky requests.
 */
// Temporary tables are private to PDO. The separate Rust fixture uses a fresh database.
putenv('VAAK_RUST_BSKY_CACHE_PRUNE=0');
putenv('VAAK_BSKY_PRUNE_BATCH_SIZE');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES');
$api = dirname(__DIR__);
require_once __DIR__ . '/maintenance-cache-fixture.php';
require_once $api . '/ap-maintain-cache.php';
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

$db = maintenance_fixture_db();
$db->exec('CREATE TEMP TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, seen_at TEXT NOT NULL)');
$db->exec('CREATE TEMP TABLE bsky_post_links (bsky_uri TEXT PRIMARY KEY, seen_at TEXT NOT NULL)');
$db->exec('CREATE TEMP TABLE bsky_crossposts (bsky_uri TEXT)');
$db->exec('CREATE TEMP TABLE bsky_post_observations (bsky_uri TEXT NOT NULL, owner_user_id INTEGER NOT NULL,
    first_seen_at TEXT NOT NULL, last_seen_at TEXT NOT NULL, PRIMARY KEY (bsky_uri, owner_user_id))');

function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_posts_migrate(): void {}
function ap_bsky_post_links_migrate(): void {}
function ap_bsky_post_observations_migrate(?PDO $db = null): void {}

function ap_bsky_post_gone_migrate(?PDO $db = null): void {}
const AP_BSKY_GONE_SWEEP_WINDOW = 172800;
$db->exec('CREATE TEMP TABLE bsky_post_gone (bsky_uri TEXT PRIMARY KEY, deleted_at TEXT NOT NULL)');
$db->exec('CREATE TEMP TABLE bsky_post_gone_checks (bsky_uri TEXT PRIMARY KEY, checked_at TEXT NOT NULL)');

$old = '2026-10-01T00:00:00+00:00';
$cutoff = '2026-11-01T00:00:00+00:00';
$new = '2026-11-20T00:00:00+00:00';
$db->exec("INSERT INTO bsky_posts VALUES ('at://old-post', '{$old}'), ('at://kept-post', '{$new}')");
$db->exec("INSERT INTO bsky_crossposts VALUES ('at://mapped')");
$db->exec("INSERT INTO bsky_post_links VALUES ('at://mapped', '$old'), ('at://orphan', '$old'),
    ('at://kept-post', '$old'), ('at://recent', '$new')");
$db->exec("INSERT INTO bsky_post_gone VALUES ('at://old', '$old'), ('at://boundary', '$cutoff')");
$db->exec("INSERT INTO bsky_post_gone_checks VALUES ('at://kept-post', '2999-01-01'), ('at://orphan', '2999-01-01')");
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

op_check($dry === ['posts' => 1, 'links' => 1, 'observations' => 2, 'gone' => 1], 'dry run reports all four counts');
op_check((int) $db->query('SELECT COUNT(*) FROM bsky_post_gone_checks')->fetchColumn() === 2, 'dry run keeps sweep stamps');
$res = ap_bsky_posts_prune($cutoff, false);
op_check(($res['posts'] ?? -1) === 1, 'old post pruned');
op_check(($res['observations'] ?? -1) === 3, 'three orphan observations pruned');
$left = $db->query('SELECT bsky_uri FROM bsky_post_observations ORDER BY bsky_uri')->fetchAll(PDO::FETCH_COLUMN);
op_check($left === ['at://kept-post', 'at://not-cached-yet'], 'kept rows: ' . implode(',', $left));

op_check($res['links'] === 1 && $db->query('SELECT bsky_uri FROM bsky_post_links ORDER BY bsky_uri')->fetchAll(PDO::FETCH_COLUMN)
    === ['at://kept-post', 'at://mapped', 'at://recent'], 'protect crosspost mappings and cached or recent links');
op_check($res['gone'] === 1 && $db->query('SELECT bsky_uri FROM bsky_post_gone')->fetchColumn() === 'at://boundary', 'keep tombstones at cutoff');
op_check($db->query('SELECT bsky_uri FROM bsky_post_gone_checks')->fetchAll(PDO::FETCH_COLUMN) === ['at://kept-post'], 'keep active sweep stamps');
op_check(array_sum(ap_bsky_posts_prune($cutoff)) === 0, 'repeat prune has nothing to delete');

op_check(ap_bsky_prune_budget() === [500,20], 'default apply budget');
putenv('VAAK_BSKY_PRUNE_BATCH_SIZE=2');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES=2');
for ($owner=1; $owner<=5; $owner++) $obs->execute(['at://shared', $owner, $old, $old]);
$obs->execute(['at://shared', 6, $new, $new]);
$db->beginTransaction();
$caller = ap_bsky_posts_prune($cutoff, false, $progress);
op_check($caller['observations'] === 2 && $progress['rounds'] === 1 && $db->inTransaction(),
    'caller transaction limited to one batch and left open');
$db->rollBack();
op_check(ap_bsky_posts_prune($cutoff,true)['observations'] === 5, 'preview counts every eligible row after rollback');
op_check(ap_bsky_posts_prune($cutoff,false,$progress)['observations'] === 4
    && $progress['limited'] && $progress['rounds'] === 2, 'bounded fallback work');
op_check(ap_bsky_posts_prune($cutoff,false,$progress)['observations'] === 1
    && !$progress['limited'] && (int)$db->query("SELECT owner_user_id FROM bsky_post_observations WHERE bsky_uri='at://shared'")->fetchColumn()===6,
    'remainder drains without deleting the fresh observation');

echo "bsky-observations-prune-smoke: PASS ({$checks} checks)\n";
