<?php
declare(strict_types=1);
/**
 * The Bluesky follow sync rewrites viewer rows only for DIDs that can change
 * (followed now or before, still marked followed, or missing a row) instead
 * of every cached profile. SQLite in memory, no network.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_follow_sync_viewer_targets', 'ap_bsky_sql_text_in', 'ap_bsky_pg_text_array']);
function ap_db_driver(?PDO $db = null): string { return 'sqlite'; }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE bsky_actor_profiles (actor_ref TEXT PRIMARY KEY, did TEXT, profile_json TEXT NOT NULL, updated_at TEXT NOT NULL)');
$db->exec('CREATE TABLE bsky_actor_viewers (owner_user_id INTEGER NOT NULL, actor_ref TEXT NOT NULL, following_uri TEXT, followed_by INTEGER NOT NULL DEFAULT 0, updated_at TEXT NOT NULL, PRIMARY KEY (owner_user_id, actor_ref))');
$p = $db->prepare("INSERT INTO bsky_actor_profiles VALUES (?, ?, '{}', 'now')");
$v = $db->prepare("INSERT INTO bsky_actor_viewers VALUES (?, ?, ?, 0, 'now')");
$url = static fn (string $did): string => 'https://bsky.app/profile/' . rawurlencode($did);
$settled = static function (string $did, ?string $uri, int $owner = 1, array $aliases = []) use ($p, $v, $url): void {
    $p->execute([$did, $did]);
    $v->execute([$owner, $did, $uri]);
    $v->execute([$owner, $url($did), $uri]);
    foreach ($aliases as $alias) {
        $p->execute([$alias, $did]);
        $v->execute([$owner, $alias, $uri]);
    }
};

$settled('did:plc:quiet', null, 1, ['quiet.bsky.social']);          // up to date, not followed: skipped
$settled('did:plc:kept', 'at://me/follow/kept');                   // still followed: rewritten (cheap, keeps URI fresh)
$settled('did:plc:dropped', 'at://me/follow/old');                 // unfollowed since last sync
$settled('did:plc:aliasstale', null, 1, ['alias.bsky.social']);     // only the alias row still says followed
$db->prepare("UPDATE bsky_actor_viewers SET following_uri = 'at://me/follow/x' WHERE actor_ref = 'alias.bsky.social'")->execute();
$settled('did:plc:urlstale', null);                                  // only the URL-form row still says followed
$db->prepare('UPDATE bsky_actor_viewers SET following_uri = ? WHERE actor_ref = ?')->execute(['at://me/follow/y', $url('did:plc:urlstale')]);
$p->execute(['did:plc:fresh', 'did:plc:fresh']);                    // cached profile with no viewer row yet
$settled('did:plc:newalias', null);                                  // new handle alias without a viewer row
$p->execute(['newalias.bsky.social', 'did:plc:newalias']);
$settled('did:plc:otherowner', 'at://other/follow/z', 2);           // another owner's follow: not ours
$v->execute([1, 'did:plc:otherowner', null]);
$v->execute([1, $url('did:plc:otherowner'), null]);

$follows = ['did:plc:kept' => 'at://me/follow/kept', 'did:plc:nocache' => 'at://me/follow/nc'];
$got = ap_bsky_follow_sync_viewer_targets($db, 1, $follows, ['did:plc:kept', 'did:plc:dropped']);
ksort($got);
$want = [
    'did:plc:aliasstale' => null,
    'did:plc:dropped' => null,
    'did:plc:fresh' => null,
    'did:plc:kept' => 'at://me/follow/kept',
    'did:plc:newalias' => null,
    'did:plc:urlstale' => null,
];
if ($got !== $want) {
    fwrite(STDERR, "viewer targets mismatch\nwant " . json_encode($want) . "\n got " . json_encode($got) . "\n");
    exit(1);
}
echo "bsky-follow-sync-viewer-targets-smoke: ok\n";
