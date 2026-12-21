<?php
declare(strict_types=1);
/**
 * Bluesky profile pin of a split VAAK post must point at the FIRST segment,
 * never the tip (often just the trailing hashtags). Also checks the pin list
 * is scoped to the owner. SQLite in memory, no XRPC.
 *
 * php api/bin/bsky-pin-split-root-smoke.php
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_mirror_root_strong_ref', 'ap_bsky_pinned_strong_ref_from_vaak', 'ap_bsky_crosspost_by_note_id',
]);

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_crossposts_migrate(): void {}
function ap_bsky_post_links_migrate(): void {}
function ap_bsky_resolve_strong_ref(string $u, int $o = 0): ?array { return ['uri' => $u, 'cid' => 'resolved']; }
function ap_bsky_post_link_by_fedi(string $f): ?array {
    $st = ap_db()->prepare('SELECT * FROM bsky_post_links WHERE fediverse_id = ? ORDER BY seen_at ASC LIMIT 1');
    $st->execute([$f]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}
function ap_db_owner_actor_id_for_user_id(int $o): string { return $o === 1 ? 'https://mkultra.monster/users/val' : 'https://mkultra.monster/users/other'; }
$GLOBALS['pin_keys'] = [];
function ap_masto_pinned_statuses(int $limit = 5, ?string $key = null): array {
    $GLOBALS['pin_keys'][] = $key;
    return $key === 'val' ? [['note_id' => 'https://mkultra.monster/users/val/notes/1']] : [];
}

$db = ap_db();
$db->exec('CREATE TABLE outbox_notes (id TEXT, raw_create_json TEXT)');
$db->exec('CREATE TABLE bsky_crossposts (note_id TEXT, bsky_uri TEXT, bsky_cid TEXT, owner_user_id INT)');
$db->exec('CREATE TABLE bsky_post_links (bsky_uri TEXT, bsky_cid TEXT, fediverse_id TEXT, ap_object_id TEXT, seen_at TEXT)');
$db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT, reply_root TEXT)');

$fails = 0;
function check(string $name, bool $ok): void { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }

$note = 'https://mkultra.monster/users/val/notes/1';
$root = 'at://did:plc:me/app.bsky.feed.post/root';
$tip = 'at://did:plc:me/app.bsky.feed.post/tags';
$db->prepare('INSERT INTO bsky_crossposts VALUES (?,?,?,1)')->execute([$note, $tip, 'cidtip']);
$db->prepare('INSERT INTO bsky_post_links VALUES (?,?,?,?,?)')->execute([$tip, 'cidtip', $note, $note, '2026-01-01']);
$db->prepare('INSERT INTO bsky_post_links VALUES (?,?,?,?,?)')->execute([$root, 'cidroot', $note, $note, '2026-01-02']);

// No Note.blueskyUri: the tip map points at the hashtag tail; its reply root is segment 0.
$db->prepare('INSERT INTO bsky_posts VALUES (?,?)')->execute([$tip, $root]);
$r = ap_bsky_mirror_root_strong_ref($note, 1);
check('tip reply_root walk picks first segment', ($r['uri'] ?? '') === $root);

// Note.blueskyUri wins outright.
$db->prepare('INSERT INTO outbox_notes VALUES (?,?)')->execute([$note, json_encode(['object' => ['blueskyUri' => $root, 'blueskyCid' => 'cidroot']])]);
$r = ap_bsky_mirror_root_strong_ref($note, 1);
check('Note.blueskyUri picks first segment with cid', $r === ['uri' => $root, 'cid' => 'cidroot']);

// A foreign thread root (reply to someone else) is never taken as our segment 0.
$note2 = 'https://mkultra.monster/users/val/notes/2';
$mine = 'at://did:plc:me/app.bsky.feed.post/reply';
$db->prepare('INSERT INTO bsky_crossposts VALUES (?,?,?,1)')->execute([$note2, $mine, 'cidreply']);
$db->prepare('INSERT INTO bsky_posts VALUES (?,?)')->execute([$mine, 'at://did:plc:else/app.bsky.feed.post/x']);
$r = ap_bsky_mirror_root_strong_ref($note2, 1);
check('reply to another account keeps own post', $r === ['uri' => $mine, 'cid' => 'cidreply']);

$r = ap_bsky_pinned_strong_ref_from_vaak(1);
check('pin ref for owner uses first segment', ($r['uri'] ?? '') === $root);
check('pin list scoped to owner actor', $GLOBALS['pin_keys'] === ['val']);
check('other owner gets no foreign pin', ap_bsky_pinned_strong_ref_from_vaak(2) === null);

exit($fails ? 1 : 0);
