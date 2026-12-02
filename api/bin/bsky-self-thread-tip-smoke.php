<?php
declare(strict_types=1);
/**
 * A reply to one of our own Bluesky posts nests under the tip of our own
 * self-reply chain below that post (split segments, self-continuations), but
 * never under our replies on other branches of the same thread. Before this,
 * replying to your own OP after replying to someone else under it attached
 * the new reply to that other conversation.
 * SQLite in memory; no network.
 */
$api = getenv('VAAK_BSKY_SELF_TIP_API') ?: dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

const ME = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';
const ALICE = 'did:plc:bbbbbbbbbbbbbbbbbbbbbbbb';

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['pdo']->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, bsky_cid TEXT, author_did TEXT,
    reply_parent TEXT, reply_root TEXT, published_at TEXT, indexed_at TEXT, updated_at TEXT)');

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_bsky_session_row(int $owner): ?array { return ['did' => ME]; }
function ap_bsky_resolve_strong_ref(string $ref, int $owner = 0): ?array
{
    return ['uri' => $ref, 'cid' => 'resolved-' . basename($ref)];
}

reference_load($api . '/ap-bsky.php', ['ap_bsky_self_thread_tip_ref']);

$checks = 0;
function st_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}
function st_uri(string $did, string $rkey): string
{
    return 'at://' . $did . '/app.bsky.feed.post/' . $rkey;
}
function st_post(string $did, string $rkey, ?string $parent, ?string $root, string $at, ?string $cid = null): void
{
    $st = ap_db()->prepare('INSERT INTO bsky_posts VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([st_uri($did, $rkey), $cid ?? 'cid-' . $rkey, $did, $parent, $root, $at, $at, $at]);
}
function st_tip(string $did, string $rkey): string
{
    return ap_bsky_self_thread_tip_ref(['uri' => st_uri($did, $rkey), 'cid' => 'cid-' . $rkey], 1)['uri'];
}

$op = st_uri(ME, 'op');
// OP split into two segments: op -> seg2.
st_post(ME, 'op', null, null, '2026-12-01T10:00:00Z');
st_post(ME, 'seg2', $op, $op, '2026-12-01T10:00:02Z');
// Alice replies to the OP; we answer her later (newest own post in the thread).
st_post(ALICE, 'alice', $op, $op, '2026-12-01T11:00:00Z');
st_post(ME, 'toalice', st_uri(ALICE, 'alice'), $op, '2026-12-01T12:00:00Z');

st_check(st_tip(ME, 'op') === st_uri(ME, 'seg2'), 'reply to own OP nests under its split tail');
st_check(st_tip(ME, 'seg2') === st_uri(ME, 'seg2'), 'tip of the chain stays put');
st_check(st_tip(ME, 'toalice') === st_uri(ME, 'toalice'), 'own reply on another branch stays its own parent');
st_check(st_tip(ALICE, 'alice') === st_uri(ALICE, 'alice'), "other people's posts are left alone");

// A self-continuation of the chain extends the walk; forks take the newest child.
st_post(ME, 'cont1', st_uri(ME, 'seg2'), $op, '2026-12-01T13:00:00Z');
st_post(ME, 'cont2', st_uri(ME, 'seg2'), $op, '2026-12-01T14:00:00Z');
st_check(st_tip(ME, 'op') === st_uri(ME, 'cont2'), 'walks the self chain, newest child at a fork');

// Missing cid on the tip is resolved; the parent's thread root is untouched.
st_post(ME, 'nocid', st_uri(ME, 'cont2'), $op, '2026-12-01T15:00:00Z', '');
$ref = ap_bsky_self_thread_tip_ref(['uri' => $op, 'cid' => 'cid-op'], 1);
st_check($ref === ['uri' => st_uri(ME, 'nocid'), 'cid' => 'resolved-nocid'], 'tip without cid is resolved');

echo "bsky-self-thread-tip-smoke: {$checks} checks ok\n";
