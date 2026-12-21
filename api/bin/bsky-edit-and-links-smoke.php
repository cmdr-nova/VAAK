<?php
declare(strict_types=1);
/**
 * Bluesky post edits (one edit, 5-minute window, same links/mentions/tags,
 * alt text) and Bluesky profile links from VAAK profile fields. SQLite in
 * memory, XRPC recorded.
 *
 * php api/bin/bsky-edit-and-links-smoke.php
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_mirror_text', 'ap_bsky_edit_sync_enabled', 'ap_bsky_post_edits_migrate',
    'ap_bsky_facet_feature_keys', 'ap_bsky_embed_with_alt_text', 'ap_bsky_edit_mirror',
    'ap_bsky_build_facets', 'ap_bsky_split_thread_text', 'ap_bsky_grapheme_length',
    'ap_bsky_strip_leading_fedi_mentions', 'ap_bsky_media_rows_have_model', 'ap_bsky_session_did',
    'ap_bsky_reply_parent_did', 'ap_bsky_local_twin_handles', 'ap_bsky_local_mentions_to_handles', 'ap_bsky_strip_leading_parent_mention',
    'ap_bsky_profile_links_enabled', 'ap_bsky_profile_links_migrate', 'ap_bsky_profile_links_from_fields',
    'ap_bsky_profile_links_sync', 'ap_bsky_profile_links_delete_stale',
]);
const AP_BSKY_DEFAULT_PDS = 'https://pds.test';
const AP_BSKY_CROSSPOST_BUDGET_CLI = 60;
const AP_BSKY_CROSSPOST_BUDGET_WEB = 8;
const AP_BSKY_POST_GRAPHEME_LIMIT = 300;
const AP_BSKY_EDIT_WINDOW_SEC = 300;
const AP_BSKY_EDIT_WINDOW_MARGIN_SEC = 15;
const AP_BSKY_EDIT_MIN_ACCOUNT_AGE_SEC = 7 * 86400;
const AP_BSKY_PROFILE_LINKS_MAX = 10;
const DID = 'did:plc:me';

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_fix_utf8(string $s): string { return $s; }
function ap_bsky_session_row(int $owner): ?array { return $owner === 1 ? ['did' => DID, 'pds_host' => 'https://pds.test'] : null; }
function ap_bsky_access_token(int $owner, bool $force, int $t = 0): array { return ['ok' => true, 'access' => 'tok']; }
function ap_bsky_budget_begin(int $s): void {}
function ap_bsky_budget_clear(): void {}
function ap_bsky_budget_exceeded(): bool { return false; }
function ap_bsky_post_links_migrate(): void {}
function ap_bsky_text_with_model_link(string $t, string $u): string { return $t . "\n\nView the 3D model on VAAK: " . $u; }
function ap_ask_answer_for_note(string $n): ?array { return null; }
$GLOBALS['upserts'] = [];
function ap_bsky_post_link_upsert(string $u, ?string $c = null, ?string $f = null, ?string $a = null): ?array { $GLOBALS['upserts'][] = [$u, $c]; return null; }
function ap_bsky_crosspost_save(string $n, string $u, ?string $c = null, ?int $o = null): ?array { $GLOBALS['upserts'][] = [$u, $c]; return null; }

// Fake PDS: posts and link records by URI.
$GLOBALS['repo'] = [];
$GLOBALS['calls'] = [];
$GLOBALS['joined'] = gmdate('c', time() - 30 * 86400);
$GLOBALS['tid'] = 0;
function ap_bsky_xrpc(string $host, string $nsid, string $method = 'GET', ?array $query = null, ?array $body = null, ?string $tok = null, int $timeout = 10): array
{
    $GLOBALS['calls'][] = $nsid;
    $repo = &$GLOBALS['repo'];
    if ($nsid === 'com.atproto.repo.getRecord') {
        $u = 'at://' . $query['repo'] . '/' . $query['collection'] . '/' . $query['rkey'];
        return isset($repo[$u]) ? ['ok' => true, 'json' => ['uri' => $u, 'cid' => $repo[$u]['cid'], 'value' => $repo[$u]['value']]] : ['ok' => false, 'status' => 400, 'error' => 'RecordNotFound'];
    }
    if ($nsid === 'app.bsky.actor.getProfile') {
        return ['ok' => true, 'json' => ['did' => DID, 'createdAt' => $GLOBALS['joined']]];
    }
    if ($nsid === 'com.atproto.repo.putRecord') {
        $u = 'at://' . $body['repo'] . '/' . $body['collection'] . '/' . $body['rkey'];
        if (isset($body['swapRecord']) && ($repo[$u]['cid'] ?? null) !== $body['swapRecord']) {
            return ['ok' => false, 'status' => 400, 'error' => 'InvalidSwap'];
        }
        $cid = 'cid' . (++$GLOBALS['tid']);
        $repo[$u] = ['cid' => $cid, 'value' => $body['record']];
        return ['ok' => true, 'json' => ['uri' => $u, 'cid' => $cid]];
    }
    if ($nsid === 'com.atproto.repo.createRecord') {
        $n = ++$GLOBALS['tid'];
        $u = 'at://' . $body['repo'] . '/' . $body['collection'] . '/3tid' . $n;
        $repo[$u] = ['cid' => 'cid' . $n, 'value' => $body['record']];
        return ['ok' => true, 'json' => ['uri' => $u, 'cid' => 'cid' . $n]];
    }
    if ($nsid === 'com.atproto.repo.listRecords') {
        $out = [];
        foreach ($repo as $u => $r) {
            if (str_contains($u, '/' . $query['collection'] . '/')) {
                $out[] = ['uri' => $u, 'cid' => $r['cid'], 'value' => $r['value']];
            }
        }
        return ['ok' => true, 'json' => ['records' => $out]];
    }
    if ($nsid === 'com.atproto.repo.deleteRecord') {
        unset($repo['at://' . $body['repo'] . '/' . $body['collection'] . '/' . $body['rkey']]);
        return ['ok' => true, 'json' => []];
    }
    return ['ok' => false, 'error' => 'unexpected ' . $nsid];
}

$fail = [];
$check = static function (bool $ok, string $what) use (&$fail): void { if (!$ok) { $fail[] = $what; } };

$db = ap_db();
$db->exec('CREATE TABLE bsky_post_links (bsky_uri TEXT PRIMARY KEY, bsky_cid TEXT, fediverse_id TEXT, ap_object_id TEXT, seen_at TEXT)');
$db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, bsky_cid TEXT)');

$mirror = static function (string $rkey, string $note, string $text, int $ageSec, array $extra = []) use ($db): string {
    $u = 'at://' . DID . '/app.bsky.feed.post/' . $rkey;
    $value = ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => gmdate('c', time() - $ageSec), 'langs' => ['en']] + $extra;
    $f = ap_bsky_build_facets($text);
    if ($f !== []) {
        $value['facets'] = $f;
    }
    $GLOBALS['repo'][$u] = ['cid' => 'orig-' . $rkey, 'value' => $value];
    $db->prepare('INSERT INTO bsky_post_links VALUES (?, ?, ?, ?, ?)')->execute([$u, 'orig-' . $rkey, $note, $note, gmdate('c')]);
    return $u;
};

// 1. Fresh post: text edit lands, keeps langs, swaps on the old CID.
$u = $mirror('a1', 'https://v.test/notes/1', 'helo world', 60);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/1', 'hello world');
$check(!empty($r['ok']) && empty($r['skipped']), 'fresh edit sent: ' . json_encode($r));
$check(($GLOBALS['repo'][$u]['value']['text'] ?? '') === 'hello world', 'text updated');
$check(($GLOBALS['repo'][$u]['value']['langs'] ?? null) === ['en'], 'langs kept');
$check(in_array([$u, $r['cid'] ?? ''], $GLOBALS['upserts'], true), 'new cid stored');

// 2. Second edit refused: Bluesky allows one.
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/1', 'hello world!');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], 'one edit'), 'second edit skipped');
$check(($GLOBALS['repo'][$u]['value']['text'] ?? '') === 'hello world', 'second edit not written');

// 3. Past the 5-minute window.
$u = $mirror('a2', 'https://v.test/notes/2', 'old post', 400);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/2', 'old post edited');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], '5-minute'), 'late edit skipped');
$check($GLOBALS['repo'][$u]['value']['text'] === 'old post', 'late edit not written');

// 4. Link added: AppView would reject it, so VAAK doesn't send it.
$u = $mirror('a3', 'https://v.test/notes/3', 'see this', 30);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/3', 'see this https://example.com');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], 'links'), 'facet change skipped');

// 5. Same link, text moved around: allowed, facets re-indexed.
$u = $mirror('a4', 'https://v.test/notes/4', 'look https://example.com', 30);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/4', 'please look at https://example.com');
$check(!empty($r['ok']) && empty($r['skipped']), 'same-link edit sent');
$fs = $GLOBALS['repo'][$u]['value']['facets'][0]['index']['byteStart'] ?? -1;
$check($fs === strlen('please look at '), 'facet re-indexed');

// 6. Long post mirrored as a thread: skipped.
$mirror('a5', 'https://v.test/notes/5', 'part one', 30);
$mirror('a6', 'https://v.test/notes/5', 'part two', 30);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/5', 'part one edited');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], 'thread'), 'thread mirror skipped');

// 7. Alt text on images, CW kept as "CW:" prefix.
$img = ['$type' => 'app.bsky.embed.images', 'images' => [['alt' => 'old', 'image' => ['$type' => 'blob']]]];
$u = $mirror('a7', 'https://v.test/notes/7', "CW: spoilers\n\nhi", 30, ['embed' => $img]);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/7', 'hi there', 'spoilers', [['mime' => 'image/png', 'description' => 'a cat']]);
$check(!empty($r['ok']) && empty($r['skipped']), 'alt edit sent');
$check(($GLOBALS['repo'][$u]['value']['embed']['images'][0]['alt'] ?? '') === 'a cat', 'alt updated');
$check(($GLOBALS['repo'][$u]['value']['text'] ?? '') === "CW: spoilers\n\nhi there", 'CW prefix kept');

// 8. Young account and kill switch.
$GLOBALS['joined'] = gmdate('c', time() - 86400);
$mirror('a8', 'https://v.test/notes/8', 'new here', 30);
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/8', 'new here!');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], '7 days'), 'young account skipped');
$GLOBALS['joined'] = gmdate('c', time() - 30 * 86400);
putenv('VAAK_BSKY_EDIT_SYNC=0');
$r = ap_bsky_edit_mirror(1, 'https://v.test/notes/8', 'new here!');
$check(!empty($r['skipped']) && str_contains((string) $r['error'], 'turned off'), 'kill switch');
putenv('VAAK_BSKY_EDIT_SYNC');
$r = ap_bsky_edit_mirror(2, 'https://v.test/notes/8', 'x');
$check(!empty($r['skipped']), 'other owner without session skipped');

// Profile links from fields.
$fields = [
    ['type' => 'PropertyValue', 'name' => 'Website', 'value' => '<a href="https://mkultra.monster/" rel="me">mkultra.monster</a>'],
    ['type' => 'PropertyValue', 'name' => 'Pronouns', 'value' => 'she/her'],
    ['type' => 'PropertyValue', 'name' => 'Code', 'value' => 'github.com/cmdr-nova'],
    ['type' => 'PropertyValue', 'name' => 'Insecure', 'value' => '<a href="http://example.com">x</a>'],
    ['type' => 'PropertyValue', 'name' => 'Dup', 'value' => 'https://mkultra.monster/'],
    ['type' => 'PropertyValue', 'name' => str_repeat('L', 50), 'value' => 'https://long.test/'],
];
$wanted = ap_bsky_profile_links_from_fields($fields);
$check(count($wanted) === 3, 'three links from fields: ' . json_encode($wanted));
$check(($wanted[0] ?? null) === ['url' => 'https://mkultra.monster/', 'title' => 'Website'], 'href link');
$check(($wanted[1]['url'] ?? '') === 'https://github.com/cmdr-nova', 'bare domain gets https');
$check(mb_strlen($wanted[2]['title'] ?? '') === 40, 'title cut to 40');

// A link she added on Bluesky itself.
$GLOBALS['repo']['at://' . DID . '/app.bsky.actor.link/3own'] = ['cid' => 'cown', 'value' => ['$type' => 'app.bsky.actor.link', 'url' => 'https://bsky-only.test/', 'createdAt' => gmdate('c')]];
$current = [['uri' => 'at://' . DID . '/app.bsky.actor.link/3own', 'cid' => 'cown']];
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted, $current);
$check(count($res['links'] ?? []) === 4, 'VAAK 3 + Bluesky 1');
$check(($res['links'][3]['uri'] ?? '') === 'at://' . DID . '/app.bsky.actor.link/3own', 'Bluesky-only link kept last');
$firstSync = $res['links'];

// Same fields again: no new records.
$before = count($GLOBALS['repo']);
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted, $firstSync);
$check(count($GLOBALS['repo']) === $before, 'resync makes no new records');
$check($res['links'] === $firstSync && $res['stale'] === [], 'resync same order');

// Rename one, drop one.
$wanted2 = [['url' => 'https://mkultra.monster/', 'title' => 'Home']];
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted2, $firstSync);
$check(count($res['links']) === 2, 'one VAAK link + Bluesky-only link');
$check(count($res['stale']) === 2, 'two VAAK links stale');
$check(($GLOBALS['repo'][$res['links'][0]['uri']]['value']['title'] ?? '') === 'Home', 'title updated in place');
ap_bsky_profile_links_delete_stale(1, 'https://pds.test', DID, 'tok', $res['stale']);
foreach ($res['stale'] as $s) {
    $check(!isset($GLOBALS['repo'][$s]), 'stale deleted ' . $s);
}
$check(isset($GLOBALS['repo']['at://' . DID . '/app.bsky.actor.link/3own']), 'Bluesky-only link never deleted');

// No VAAK links ever, for another owner: links left untouched.
$res = ap_bsky_profile_links_sync(3, 'https://pds.test', DID, 'tok', [], $current);
$check($res['links'] === null, 'no VAAK links: profile links untouched');

if ($fail) {
    fwrite(STDERR, "FAIL\n - " . implode("\n - ", $fail) . "\n");
    exit(1);
}
echo "ok bsky-edit-and-links-smoke\n";
