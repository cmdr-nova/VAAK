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
reference_load(dirname(__DIR__) . '/ap-action-queue.php', ['ap_action_queue_make_tid']);
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_profile_cid', 'ap_bsky_profile_link_cid', 'ap_bsky_blob_cid',
    'ap_bsky_mirror_text', 'ap_bsky_edit_sync_enabled', 'ap_bsky_post_edits_migrate',
    'ap_bsky_facet_feature_keys', 'ap_bsky_embed_with_alt_text', 'ap_bsky_edit_mirror',
    'ap_bsky_build_facets', 'ap_bsky_split_thread_text', 'ap_bsky_grapheme_length',
    'ap_bsky_strip_leading_fedi_mentions', 'ap_bsky_media_rows_have_model', 'ap_bsky_session_did',
    'ap_bsky_reply_parent_did', 'ap_bsky_local_twin_handles', 'ap_bsky_local_mentions_to_handles', 'ap_bsky_strip_leading_parent_mention',
    'ap_bsky_profile_links_enabled', 'ap_bsky_profile_links_migrate', 'ap_bsky_profile_links_from_fields',
    'ap_bsky_profile_links_sync', 'ap_bsky_profile_links_delete_stale',
    'ap_bsky_sync_profile_from_vaak', 'ap_bsky_profile_read_for_update', 'ap_bsky_profile_write',
    'ap_bsky_bio_from_vaak_summary',
]);
const AP_BSKY_BIO_MAX = 256;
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
function ap_bsky_access_token(int $owner, bool $force, int $t = 0): array { return ['ok' => true, 'access' => $force ? 'fresh' : 'tok']; }
function ap_bsky_pinned_strong_ref_from_vaak(int $owner): ?array { return null; }
function ap_bsky_fetch_image_bytes(string $url): array {
    $GLOBALS['images'][] = $url;
    return ['ok' => !empty($GLOBALS['uploads']), 'bytes' => $GLOBALS['sameImage'] ?? $url, 'mime' => 'image/png'];
}
function ap_bsky_upload_blob(string $host, string $token, string $bytes, string $mime): array {
    $GLOBALS['uploadTokens'][] = $token;
    return array_shift($GLOBALS['uploads']);
}
function ap_profile_defaults(string $key): array { return ['actor_key' => $key, 'name' => $key, 'summary' => '', 'attachment' => []]; }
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
    if ($nsid === 'com.atproto.sync.getLatestCommit') {
        return $GLOBALS['headResult'] ?? ['ok' => true, 'json' => ['cid' => 'head']];
    }
    if ($nsid === 'com.atproto.repo.applyWrites') {
        $GLOBALS['batches'][] = $body;
        if (!empty($GLOBALS['batchResults'])) return array_shift($GLOBALS['batchResults']);
        if (($body['swapCommit'] ?? '') !== 'head') throw new RuntimeException('Missing commit guard');
        $next = $repo;
        $results = [];
        foreach ($body['writes'] as $op) {
            $uri = 'at://' . $body['repo'] . '/' . $op['collection'] . '/' . $op['rkey'];
            $kind = isset($next[$uri]) ? 'update' : 'create';
            if ($op['$type'] !== 'com.atproto.repo.applyWrites#' . $kind) throw new RuntimeException('Wrong operation');
            $cid = $op['collection'] === 'app.bsky.actor.link' ? ap_bsky_profile_link_cid($op['value']) : 'updated';
            $next[$uri] = ['cid' => $cid, 'value' => $op['value']];
            $results[] = ['uri' => $uri, 'cid' => $cid];
        }
        $repo = $next;
        return ['ok' => true, 'json' => ['results' => $results]];
    }
    if (($query['collection'] ?? $body['collection'] ?? '') === 'app.bsky.actor.profile') {
        if ($method === 'GET' && isset($GLOBALS['readResult'])) return $GLOBALS['readResult'];
        if ($method === 'POST') {
            $GLOBALS['writes'][] = [$nsid, $body, $tok];
            if (!empty($GLOBALS['writeResults'])) return array_shift($GLOBALS['writeResults']);
        }
    }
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
        $u = 'at://' . $body['repo'] . '/' . $body['collection'] . '/' . ($body['rkey'] ?? '3tid' . $n);
        if (isset($repo[$u])) return ['ok' => false, 'error' => 'Already exists'];
        $repo[$u] = ['cid' => 'cid' . $n, 'value' => $body['record']];
        return ['ok' => true, 'json' => ['uri' => $u, 'cid' => 'cid' . $n]];
    }
    if ($nsid === 'com.atproto.repo.listRecords') {
        if (isset($GLOBALS['listResult'])) return $GLOBALS['listResult'];
        $out = [];
        foreach ($repo as $u => $r) {
            if (str_contains($u, '/' . $query['collection'] . '/')) {
                $out[] = ['uri' => $u, 'cid' => $r['cid'], 'value' => $r['value']];
            }
        }
        return ['ok' => true, 'json' => ['records' => $out]];
    }
    if ($nsid === 'com.atproto.repo.deleteRecord') {
        $u = 'at://' . $body['repo'] . '/' . $body['collection'] . '/' . $body['rkey'];
        if (($body['swapRecord'] ?? null) !== ($repo[$u]['cid'] ?? null)) return ['ok' => false, 'error' => 'InvalidSwap'];
        unset($repo[$u]);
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
// Independent fixtures generated with Python cbor2 canonical encoding and base64.b32encode.
$check(ap_bsky_profile_cid('image', 0x55) === 'bafkreidbaxlmy5vpiabsl2knlcgoken6lp63w45ug7ofd3fehel5pjb6hu', 'raw blob CID');
$check(ap_bsky_profile_link_cid(['$type' => 'app.bsky.actor.link', 'url' => 'https://example.test/' . str_repeat('a', 300),
    'title' => 'Hi 🦊', 'createdAt' => '2026-12-25T12:00:00+00:00']) === 'bafyreieltekooammi77nfvepgv2h4c2qtgpxnjxdofikc2kkk52gmizjk4',
    'canonical link CID handles UTF-8 and large fields');
$GLOBALS['repo']['at://' . DID . '/app.bsky.actor.link/3own'] = ['cid' => 'cown', 'value' => ['$type' => 'app.bsky.actor.link', 'url' => 'https://bsky-only.test/', 'createdAt' => gmdate('c')]];
$current = [['uri' => 'at://' . DID . '/app.bsky.actor.link/3own', 'cid' => 'cown']];
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted, $current);
$check(count($res['links'] ?? []) === 4, 'VAAK 3 + Bluesky 1');
$check(($res['links'][3]['uri'] ?? '') === 'at://' . DID . '/app.bsky.actor.link/3own', 'Bluesky-only link kept last');
$firstSync = $res['links'];
$access = 'tok';
$check(!isset($repo[$firstSync[0]['uri']]), 'planning never publishes a link');
$initial = ['$type' => 'app.bsky.actor.profile', 'links' => $firstSync];
$check(ap_bsky_profile_write(1, 'https://pds.test', DID, $access, $initial, null, $res['creates'], 'head')['ok'],
    'new profile commits with links');

// Same fields again: no new records.
$before = count($GLOBALS['repo']);
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted, $firstSync);
$check(count($GLOBALS['repo']) === $before, 'resync makes no new records');
$check($res['links'] === $firstSync && $res['stale'] === [], 'resync same order');

// Rename one, drop one.
$wanted2 = [['url' => 'https://mkultra.monster/', 'title' => 'Home']];
$res = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted2, $firstSync);
$check(count($res['links']) === 2, 'one VAAK link + Bluesky-only link');
$check(count($res['stale']) === 3, 'two dropped and one renamed link pending cleanup');
$check($res['creates'][0]['value']['title'] === 'Home' && !isset($repo[$res['links'][0]['uri']]), 'rename only staged locally');
$check($GLOBALS['repo'][$firstSync[0]['uri']]['value']['title'] === 'Website', 'old title still usable before profile commit');
$initial['links'] = $res['links'];
$check(ap_bsky_profile_write(1, 'https://pds.test', DID, $access, $initial, 'updated', $res['creates'], 'head')['ok'],
    'profile and renamed link updated together');
$changed = $firstSync[1]['uri'];
$GLOBALS['repo'][$changed]['cid'] = 'concurrent';
ap_bsky_profile_links_delete_stale(1, 'https://pds.test', DID, 'tok', $res['stale']);
foreach ($res['stale'] as $s => $cid) {
    $check(isset($GLOBALS['repo'][$s]) === ($s === $changed), 'cleanup preserves concurrent edits ' . $s);
}
$check(isset($GLOBALS['repo']['at://' . DID . '/app.bsky.actor.link/3own']), 'Bluesky-only link never deleted');

$many = [];
for ($n = 0; $n < AP_BSKY_PROFILE_LINKS_MAX; $n++) {
    $many[] = ['url' => "https://example.test/{$n}", 'title' => 'Site'];
}
$calls = [];
$overflow = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $many, $current);
$check($overflow['links'] === null && !$overflow['stale'] && $calls === ['com.atproto.repo.listRecords'],
    'link limit cannot evict native links or stage unused records');
$staleRefs = $current;
$staleRefs[0]['cid'] = 'older';
$changedList = ap_bsky_profile_links_sync(1, 'https://pds.test', DID, 'tok', $wanted, $staleRefs);
$check($changedList['links'] === null && !$changedList['stale'], 'changed link version suppresses link replacement');

// No VAAK links ever, for another owner: links left untouched.
$res = ap_bsky_profile_links_sync(3, 'https://pds.test', DID, 'tok', [], $current);
$check($res['links'] === null, 'no VAAK links: profile links untouched');

// Full editor and account-connect paths use the same conditional profile writer.
putenv('VAAK_BSKY_PROFILE_LINKS=1');
ap_db()->exec("CREATE TABLE ap_users (id INTEGER, actor_key TEXT, username TEXT);
    INSERT INTO ap_users VALUES (1, 'alice', 'alice');
    CREATE TABLE actor_profile (actor_key TEXT, name TEXT, summary TEXT, attachment_json TEXT, icon_url TEXT, image_url TEXT);
    INSERT INTO actor_profile VALUES ('alice', 'Alice', '<p>Bio</p>', '[]', 'https://img.test/a', 'https://img.test/b')");
$profileUri = 'at://' . DID . '/app.bsky.actor.profile/self';
$profile = ['$type' => 'app.bsky.actor.profile', 'displayName' => 'Old', 'links' => $current,
    'pinnedPost' => ['uri' => 'at://' . DID . '/app.bsky.feed.post/x', 'cid' => 'pin'],
    'avatar' => ['old' => 1], 'banner' => ['old' => 2], 'custom' => ['preserve' => true]];
$repo[$profileUri] = ['cid' => 'profile1', 'value' => $profile];
$writes = $images = $calls = [];
$check(!ap_bsky_sync_profile_from_vaak(1, 'bob')['ok'] && !$calls, 'owner mismatch stops before PDS access');
foreach ([
    ['ok' => false, 'status' => 503],
    ['ok' => false, 'status' => 404],
    ['ok' => true, 'json' => ['value' => $profile, 'uri' => $profileUri]],
    ['ok' => true, 'json' => ['value' => [], 'cid' => 'bad', 'uri' => $profileUri]],
    ['ok' => true, 'json' => ['value' => $profile, 'cid' => 'v1']],
    ['ok' => true, 'json' => ['value' => $profile, 'cid' => 'v1', 'uri' => 'at://did:plc:other/app.bsky.actor.profile/self']],
] as $readResult) {
    $calls = [];
    $check(!ap_bsky_sync_profile_from_vaak(1)['ok'] && $calls === ['com.atproto.repo.getRecord']
        && !$images && !$writes, 'unsafe profile read stops before images, links and profile writes');
}
unset($readResult);
$calls = [];
$writeResults = [['ok' => false, 'status' => 400, 'json' => ['error' => 'InvalidSwap']]];
$sync = ap_bsky_sync_profile_from_vaak(1);
$check(!$sync['ok'] && count($writes) === 1 && $writes[0][1]['swapRecord'] === 'profile1'
    && !in_array('com.atproto.repo.deleteRecord', $calls, true), 'conflict never retries or deletes stale links');
$writeResults = [['ok' => true, 'json' => []]];
$check(!ap_bsky_sync_profile_from_vaak(1)['ok'] && !in_array('com.atproto.repo.deleteRecord', $calls, true),
    'ambiguous write acknowledgement suppresses cleanup');
$writes = [];
$writeResults = [['ok' => false, 'status' => 401]];
$sync = ap_bsky_sync_profile_from_vaak(1, 'alice');
$check($sync['ok'] && $sync['partial'] && count($writes) === 2 && $writes[0][1] === $writes[1][1]
    && $writes[1][2] === 'fresh', 'token refresh retains version guard and reports image failures');
$expected = array_replace($profile, ['displayName' => 'Alice', 'description' => 'Bio']);
$check($repo[$profileUri]['value'] === $expected, 'preserve native links, media, pin and unknown fields');
$check(in_array('com.atproto.repo.deleteRecord', $calls, true), 'confirmed write allows guarded cleanup');

$replacement = ['ref' => ['$link' => ap_bsky_profile_cid('https://img.test/b', 0x55)]];
$uploads = [
    ['ok' => false, 'status' => 503],
    ['ok' => false, 'status' => 401],
    ['ok' => true, 'blob' => $replacement],
];
$sync = ap_bsky_sync_profile_from_vaak(1);
$check($sync['partial'] && $uploadTokens === ['tok', 'tok', 'fresh']
    && $repo[$profileUri]['value']['avatar'] === $profile['avatar']
    && $repo[$profileUri]['value']['banner'] === $replacement,
    'failed avatar upload leaves it intact and banner can refresh once');

$sameImage = 'image';
$uploads = [['ok' => true, 'blob' => ['ref' => ['$link' => ap_bsky_profile_cid('image', 0x55)]]], ['ok' => false]];
$uploadTokens = [];
$check(ap_bsky_sync_profile_from_vaak(1)['ok'] && count($uploadTokens) === 1, 'one upload for identical bytes in both fields');
$check(ap_bsky_sync_profile_from_vaak(1)['ok'] && count($uploadTokens) === 1, 'existing attached bytes need no upload');
unset($sameImage);
$badBlob = ['ok' => true, 'blob' => ['ref' => ['$link' => 'wrongblobcid']]];
$uploads = [$badBlob, $badBlob];
$old = $repo[$profileUri]['value'];
$check(ap_bsky_sync_profile_from_vaak(1)['partial'] && $repo[$profileUri]['value'] === $old,
    'mismatched upload bytes cannot replace either profile image');
ap_db()->exec("UPDATE actor_profile SET attachment_json = '[{\"name\":\"Site\",\"value\":\"https://example.test\"}]', icon_url = NULL, image_url = NULL");
foreach ([['records' => [], 'cursor' => 'more'], [], ['records' => []]] as $page) {
    $listResult = ['ok' => true, 'json' => $page];
    $calls = [];
    $sync = ap_bsky_sync_profile_from_vaak(1);
    $check($sync['ok'] && $sync['partial'] && $repo[$profileUri]['value']['links'] === $current
        && !in_array('com.atproto.repo.createRecord', $calls, true), 'incomplete list leaves existing link references alone');
}
unset($listResult);
$beforeRepo = $repo;
$calls = $batches = [];
$batchResults = [['ok' => false, 'status' => 400, 'json' => ['error' => 'InvalidSwap']]];
$sync = ap_bsky_sync_profile_from_vaak(1);
$check(!$sync['ok'] && $beforeRepo === $repo && count($batches) === 1
    && $calls === ['com.atproto.sync.getLatestCommit', 'com.atproto.repo.getRecord', 'com.atproto.repo.listRecords', 'com.atproto.repo.applyWrites'],
    'conflict cannot leave new links, bypass the guard or trigger cleanup');
$headResult = ['ok' => false];
$sync = ap_bsky_sync_profile_from_vaak(1);
$check($sync['partial'] && count($batches) === 1 && $repo[$profileUri]['value']['links'] === $current,
    'missing commit retains remote links');
unset($headResult);
$batchResults = [['ok' => true, 'json' => ['results' => []]]];
$calls = [];
$ownedBefore = ap_db()->query('SELECT COUNT(*) FROM bsky_profile_links')->fetchColumn();
$sync = ap_bsky_sync_profile_from_vaak(1);
$check(!$sync['ok'] && !in_array('com.atproto.repo.deleteRecord', $calls, true)
    && !in_array('com.atproto.repo.createRecord', $calls, true)
    && ap_db()->query('SELECT COUNT(*) FROM bsky_profile_links')->fetchColumn() === $ownedBefore,
    'unconfirmed batch never retries separately, claims links or deletes records');
$batches = [];
$batchResults = [['ok' => false, 'status' => 401]];
$sync = ap_bsky_sync_profile_from_vaak(1);
$check($sync['ok'] && count($batches) === 2 && $batches[0] === $batches[1], 'token refresh repeats identical guarded batch');
$link = $repo[$profileUri]['value']['links'][0];
$check($repo[$link['uri']]['cid'] === $link['cid'], 'committed profile references the exact new link');
$check(ap_bsky_sync_profile_from_vaak(1)['ok'] && count($batches) === 2, 'retry reuses attached link');
$writes = [];
foreach (['invalid', '{}', '[null]'] as $invalid) {
    ap_db()->prepare('UPDATE actor_profile SET attachment_json = ?')->execute([$invalid]);
    $check(!ap_bsky_sync_profile_from_vaak(1)['ok'] && !$writes, 'malformed local fields cannot clear links');
}
ap_db()->exec('DELETE FROM actor_profile');
$check(!ap_bsky_sync_profile_from_vaak(1)['ok'] && !$writes, 'defaults cannot replace an existing profile');
unset($repo[$profileUri]);
$readResult = ['ok' => false, 'status' => 400, 'json' => ['error' => 'RecordNotFound']];
$check(ap_bsky_sync_profile_from_vaak(1)['ok'] && $writes[0][0] === 'com.atproto.repo.createRecord'
    && $writes[0][1]['rkey'] === 'self' && !isset($writes[0][1]['swapRecord']), 'first account profile uses create-only');
$check(!ap_bsky_sync_profile_from_vaak(1)['ok'] && count($writes) === 2, 'concurrent creation cannot turn into replacement');

if ($fail) {
    fwrite(STDERR, "FAIL\n - " . implode("\n - ", $fail) . "\n");
    exit(1);
}
echo "ok bsky-edit-and-links-smoke\n";
