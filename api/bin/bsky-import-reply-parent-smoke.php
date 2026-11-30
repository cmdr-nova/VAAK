<?php
declare(strict_types=1);
/**
 * A reply made on the Bluesky app to someone else's post is imported with
 * that post as its parent (bsky.app permalink, DID form), a reply to our own
 * post links to the local twin, the repair fills only blank in_reply_to on
 * vaakOrigin=bluesky notes, and the Status page walker paints a Bluesky
 * parent above the import. SQLite in memory; no network.
 */
$api = getenv('VAAK_BSKY_REPLY_PARENT_API') ?: dirname(__DIR__);
require __DIR__ . '/migration-reference-functions.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['pdo']->exec('CREATE TABLE outbox_notes (id TEXT PRIMARY KEY, in_reply_to TEXT, raw_create_json TEXT, create_id TEXT)');
$GLOBALS['pdo']->exec('CREATE TABLE masto_statuses (note_id TEXT, local_id INTEGER, in_reply_to_local_id INTEGER)');
$GLOBALS['pdo']->exec('CREATE TABLE mentions (object_id TEXT, in_reply_to TEXT, deleted_at TEXT)');

const ME = 'https://mkultra.monster/users/example';
const MY_DID = 'did:plc:me';
const THEIR_DID = 'did:plc:them';
$GLOBALS['twins'] = [];      // at:// => local note
$GLOBALS['cache'] = [];      // at:// => PostView
$GLOBALS['imported'] = [];
$GLOBALS['invalidated'] = 0;

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_bsky_at_uri_from_https(string $url): ?string
{
    return preg_match('~^https://bsky\.app/profile/(did:[^/]+)/post/([^/?#]+)~', $url, $m)
        ? 'at://' . $m[1] . '/app.bsky.feed.post/' . rawurldecode($m[2]) : null;
}
function ap_bsky_local_note_id_for_at_uri(string $uri, int $owner = 0, bool $fetch = true): ?string
{
    if (str_starts_with($uri, 'https://')) {
        $uri = (string) ap_bsky_at_uri_from_https($uri);
    }
    return $GLOBALS['twins'][$uri] ?? null;
}
function ap_bsky_post_item_by_uri(string $uri): ?array
{
    return isset($GLOBALS['cache'][$uri]) ? ['post' => $GLOBALS['cache'][$uri]] : null;
}
function ap_bsky_feed_item_from_any_url(string $url, int $owner = 0, bool $fetch = false): ?array
{
    return ap_bsky_post_item_by_uri((string) ap_bsky_at_uri_from_https($url));
}
function ap_bsky_import_own_post_as_local(int $owner, array $post, int $depth = 0): array
{
    if (($post['author']['did'] ?? '') !== MY_DID) {
        return ['ok' => true, 'skipped' => true];
    }
    $note = ME . '/notes/imp-' . substr(md5((string) $post['uri']), 0, 6);
    $GLOBALS['imported'][] = $post['uri'];
    $GLOBALS['twins'][$post['uri']] = $note;
    return ['ok' => true, 'note_id' => $note, 'created' => true];
}
function ap_bsky_https_url_from_at_uri(string $uri, ?string $h): string
{
    preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/(.+)$~', $uri, $m);
    return 'https://bsky.app/profile/' . $m[1] . '/post/' . $m[2];
}
function ap_normalize_from_bsky_post(array $item): ?array
{
    $p = $item['post'];
    return ['uri' => $p['uri'], 'content' => $p['record']['text'], 'bsky_post' => $p];
}
function ap_masto_status_by_note_id(string $note): ?array
{
    $st = ap_db()->prepare('SELECT * FROM masto_statuses WHERE note_id = ?');
    $st->execute([$note]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}
function ap_masto_status_from_row(array $row): array { return ['uri' => $row['note_id'], 'content' => 'local ' . $row['note_id']]; }
function ap_event_by_object_id(string $id): ?array { return null; }
function ap_timeline_cache_invalidate_owner(int $owner): void { $GLOBALS['invalidated']++; }

reference_load($api . '/ap-bsky.php', ['ap_bsky_import_reply_parent_target', 'ap_bsky_repair_imported_note_reply']);
reference_load($api . '/ap-masto-entities.php', ['ap_masto_context_ancestors_from_object_url']);

$checks = 0;
function rp_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $checks++;
}
function rp_post(string $did, string $rkey, string $text, ?string $parent = null): array
{
    $record = ['text' => $text, 'createdAt' => '2026-11-30T19:00:00Z'];
    if ($parent !== null) {
        $record['reply'] = ['root' => ['uri' => $parent], 'parent' => ['uri' => $parent]];
    }
    return ['uri' => 'at://' . $did . '/app.bsky.feed.post/' . $rkey, 'author' => ['did' => $did], 'record' => $record];
}

$theirs = rp_post(THEIR_DID, 'p1', 'Not playing GTA6');
$theirUrl = 'https://bsky.app/profile/' . THEIR_DID . '/post/p1';
$mine = rp_post(MY_DID, 'r1', 'Judge all you want', $theirs['uri']);

// Someone else's parent: link to its permalink, never import it.
rp_check(ap_bsky_import_reply_parent_target(1, $mine['record']) === $theirUrl, 'reply to another account links the bsky.app permalink');
$GLOBALS['cache'][$theirs['uri']] = $theirs;
rp_check(ap_bsky_import_reply_parent_target(1, $mine['record']) === $theirUrl && $GLOBALS['imported'] === [], 'cached third-party parent is not imported as ours');
rp_check(ap_bsky_import_reply_parent_target(1, ['text' => 'top level']) === null, 'top-level post has no parent');
rp_check(ap_bsky_import_reply_parent_target(1, ['reply' => ['parent' => ['uri' => 'https://evil.example/x']]]) === null, 'non at:// parent ref is ignored');

// Our own parent: local twin, or import it first from cache.
$ownParent = rp_post(MY_DID, 'o1', 'first');
$selfReply = rp_post(MY_DID, 'o2', 'second', $ownParent['uri']);
$GLOBALS['cache'][$ownParent['uri']] = $ownParent;
$t = ap_bsky_import_reply_parent_target(1, $selfReply['record']);
rp_check($GLOBALS['imported'] === [$ownParent['uri']] && $t === $GLOBALS['twins'][$ownParent['uri']], 'cached own parent is imported and linked locally');
rp_check(ap_bsky_import_reply_parent_target(1, $selfReply['record']) === $t && count($GLOBALS['imported']) === 1, 'existing twin is reused');

// Repair: fills blank in_reply_to on imports only.
$pdo = $GLOBALS['pdo'];
$ins = $pdo->prepare('INSERT INTO outbox_notes VALUES (?, ?, ?, ?)');
$imp = ME . '/notes/gta';
$vaak = ME . '/notes/vaak';
$linked = ME . '/notes/linked';
$ins->execute([$imp, null, json_encode(['object' => ['vaakOrigin' => 'bluesky']]), $imp . '/activity']);
$ins->execute([$vaak, null, json_encode(['object' => ['content' => 'x']]), $vaak . '/activity']);
$ins->execute([$linked, ME . '/notes/other', json_encode(['object' => ['vaakOrigin' => 'bluesky']]), null]);
$GLOBALS['twins'][$mine['uri']] = $imp;

$dry = ap_bsky_repair_imported_note_reply($imp, $mine, 1, true);
rp_check(!empty($dry['updated']) && $pdo->query("SELECT in_reply_to FROM outbox_notes WHERE id = '{$imp}'")->fetchColumn() === null, 'dry run reports without writing');
$r = ap_bsky_repair_imported_note_reply($imp, $mine, 1);
$row = $pdo->query("SELECT in_reply_to, raw_create_json FROM outbox_notes WHERE id = '{$imp}'")->fetch();
rp_check(!empty($r['updated']) && $row['in_reply_to'] === $theirUrl, 'repair stores the Bluesky parent');
rp_check(json_decode($row['raw_create_json'], true)['object']['inReplyTo'] === $theirUrl, 'repair updates the stored Create object');
rp_check($GLOBALS['invalidated'] === 1, 'repair clears the owner timeline cache');
rp_check(empty(ap_bsky_repair_imported_note_reply($imp, $mine, 1)['updated']), 'second repair is a no-op');
rp_check(empty(ap_bsky_repair_imported_note_reply($vaak, $mine, 1)['updated']), 'VAAK-authored notes are never touched');
rp_check(empty(ap_bsky_repair_imported_note_reply($linked, $mine, 1)['updated']), 'an existing parent is never replaced');
rp_check(empty(ap_bsky_repair_imported_note_reply($imp, rp_post(MY_DID, 'r1', 'x'), 1)['updated']), 'post without a reply ref is skipped');

// Local parent also threads masto_statuses.
$selfImp = ME . '/notes/self';
$ins->execute([$selfImp, null, json_encode(['object' => ['vaakOrigin' => 'bluesky']]), null]);
$pdo->exec("INSERT INTO masto_statuses VALUES ('{$t}', 7, NULL), ('{$selfImp}', 8, NULL)");
ap_bsky_repair_imported_note_reply($selfImp, $selfReply, 1);
rp_check((int) $pdo->query("SELECT in_reply_to_local_id FROM masto_statuses WHERE note_id = '{$selfImp}'")->fetchColumn() === 7, 'local parent sets in_reply_to_local_id');

// Status page walker: Bluesky parent painted only when asked, and its own
// parent followed (grandparent here is our local twin).
$grand = rp_post(MY_DID, 'g1', 'grandparent');
$GLOBALS['twins'][$grand['uri']] = ME . '/notes/grand';
$pdo->exec("INSERT INTO masto_statuses VALUES ('" . ME . "/notes/grand', 9, NULL)");
$GLOBALS['cache'][$theirs['uri']] = rp_post(THEIR_DID, 'p1', 'Not playing GTA6', $grand['uri']);
rp_check(ap_masto_context_ancestors_from_object_url($theirUrl, 12, false) === [], 'walker leaves Bluesky URLs alone by default');
$anc = ap_masto_context_ancestors_from_object_url($theirUrl, 12, false, true);
rp_check(count($anc) === 2 && $anc[1]['content'] === 'Not playing GTA6', 'walker paints the Bluesky parent');
rp_check(($anc[0]['uri'] ?? '') === ME . '/notes/grand', 'walker follows the parent reply ref to a local twin');
unset($GLOBALS['cache'][$theirs['uri']]);
rp_check(ap_masto_context_ancestors_from_object_url($theirUrl, 12, false, true) === [], 'uncached parent without fetch paints nothing');

echo "bsky-import-reply-parent-smoke: {$checks} checks ok\n";
