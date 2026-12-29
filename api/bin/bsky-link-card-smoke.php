<?php
declare(strict_types=1);
/**
 * Bluesky mirrors get an app.bsky.embed.external link card for the post's
 * own link when no media or quote takes the one embed slot. Reply-fallback,
 * quote and bsky.app links never get a card, CW posts get no thumb, and big
 * thumbs are shrunk under Bluesky's 1,000,000-byte limit.
 *
 * php api/bin/bsky-link-card-smoke.php
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-link-preview.php', [
    'ap_link_preview_extract_all_urls', 'ap_link_preview_normalize_url', 'ap_link_preview_canonicalize_url',
]);
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_link_card_url', 'ap_bsky_link_card_thumb_fit', 'ap_bsky_link_card_embed', 'ap_bsky_build_segment',
]);
reference_load(dirname(__DIR__) . '/ap-bsky-mirror.php', ['ap_bsky_site_blog_mirror_text', 'ap_bsky_note_is_site_blog_share']);
const AP_BSKY_LINK_CARD_THUMB_MAX_BYTES = 1000000;

function ap_fix_utf8(string $s): string { return $s; }
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_build_facets(string $t): array { return []; }
function ap_bsky_budget_exceeded(): bool { return false; }
function ap_bsky_access_token(int $o, bool $f = false, int $t = 0): array { return ['ok' => false]; }
$GLOBALS['cards'] = [];
$GLOBALS['uploads'] = [];
$GLOBALS['image'] = '';
function ap_link_preview_for_url(string $url, bool $allowFetch = true): ?array { return $GLOBALS['cards'][$url] ?? null; }
function ap_bsky_fetch_image_bytes(string $url): array { return ['ok' => true, 'bytes' => $GLOBALS['image'], 'mime' => 'image/png']; }
function ap_bsky_upload_blob(string $p, string $a, string $bytes, string $mime): array {
    $GLOBALS['uploads'][] = [strlen($bytes), $mime];
    return ['ok' => true, 'blob' => ['$type' => 'blob', 'ref' => ['$link' => 'bafy'], 'mimeType' => $mime, 'size' => strlen($bytes)]];
}

$fail = 0;
$check = static function (bool $ok, string $label) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fail++;
};

$blog = "Today on NovaLandia: The Real Blackwall\n\nhttps://mkultra.monster/llms/2026/12/25/the-real-blackwall/\n\n#llms #ai";
$blogUrl = 'https://mkultra.monster/llms/2026/12/25/the-real-blackwall';
$GLOBALS['cards'][$blogUrl] = [
    'url' => $blogUrl . '/', 'title' => 'The Real Blackwall', 'description' => 'How social media got so hostile.',
    'image' => 'https://mkultra.monster/img/cover.png', 'status' => 'ok',
];
$check(ap_bsky_link_card_url($blog) === $blogUrl, 'blog teaser link picked');
$check(ap_bsky_link_card_url("↩ re: https://mastodon.social/@a/1\n\nhi", ['https://mastodon.social/@a/1']) === null,
    'reply fallback link skipped');
$check(ap_bsky_link_card_url('look https://bsky.app/profile/x/post/abc') === null, 'bsky.app link skipped');
$check(ap_bsky_link_card_url('https://mkultra.monster/users/cmdr_nova/notes/abc') === null, 'own note link skipped');

// Small PNG thumb goes up as is.
$im = imagecreatetruecolor(40, 20);
ob_start(); imagepng($im); $GLOBALS['image'] = (string) ob_get_clean();
$access = 'tok';
$embed = ap_bsky_link_card_embed($blog, [], true, true, 'https://pds', $access, 1);
$check(($embed['$type'] ?? '') === 'app.bsky.embed.external', 'external embed built');
$check(($embed['external']['uri'] ?? '') === $blogUrl . '/' && ($embed['external']['title'] ?? '') === 'The Real Blackwall',
    'card uri + title');
$check(isset($embed['external']['thumb']) && $GLOBALS['uploads'][0][1] === 'image/png', 'thumb uploaded');

// CW: card without picture.
$GLOBALS['uploads'] = [];
$cw = ap_bsky_link_card_embed($blog, [], true, false, 'https://pds', $access, 1);
$check(is_array($cw) && !isset($cw['external']['thumb']) && $GLOBALS['uploads'] === [], 'CW card has no thumb');

// Unknown page: no card.
$check(ap_bsky_link_card_embed('see https://example.org/x', [], true, true, 'https://pds', $access, 1) === null,
    'no cached card -> no embed');

// Oversized thumb is shrunk to JPEG under the limit.
$big = imagecreatetruecolor(2400, 1600);
for ($i = 0; $i < 60000; $i++) imagesetpixel($big, random_int(0, 2399), random_int(0, 1599), random_int(0, 0xFFFFFF));
ob_start(); imagepng($big, null, 0); $bigBytes = (string) ob_get_clean();
$fit = ap_bsky_link_card_thumb_fit($bigBytes, 'image/png');
$check(strlen($bigBytes) > 1000000 && is_array($fit) && $fit['mime'] === 'image/jpeg'
    && strlen($fit['bytes']) <= 1000000, 'big thumb shrunk under 1 MB');

// One embed slot: images or a quote win over the card.
$rec = ap_bsky_build_segment('hi', null, [], null, null, null, null, [], $embed);
$check(($rec['embed']['$type'] ?? '') === 'app.bsky.embed.external', 'segment carries card');
$rec = ap_bsky_build_segment('hi', null, [['alt' => '', 'blob' => ['x' => 1]]], null, null, null, null, [], $embed);
$check(($rec['embed']['$type'] ?? '') === 'app.bsky.embed.images', 'images beat card');
$rec = ap_bsky_build_segment('hi', null, [], null, null, ['uri' => 'at://did:plc:x/app.bsky.feed.post/1', 'cid' => 'c'], null, [], $embed);
$check(($rec['embed']['$type'] ?? '') === 'app.bsky.embed.record', 'quote beats card');

// Site blog shares mirror as one post: title, link, then the tags that fit.
$gallon = [
    'summary' => 'Last Gallon',
    'url' => 'https://mkultra.monster/games/2026/12/29/the-last-gallon/',
    'tag' => [
        ['type' => 'Hashtag', 'name' => '#gaming'], ['type' => 'Hashtag', 'name' => '#indiedev'],
        ['type' => 'Hashtag', 'name' => '#survival'],
    ],
];
$mt = ap_bsky_site_blog_mirror_text($gallon);
$check($mt === "Today on NovaLandia: Last Gallon\n\nhttps://mkultra.monster/games/2026/12/29/the-last-gallon/\n\n#gaming #indiedev #survival",
    'blog share mirror text is title + link + tags');
$check(ap_bsky_link_card_url((string) $mt) === 'https://mkultra.monster/games/2026/12/29/the-last-gallon',
    'card goes to the blog link');
$long = $gallon;
$long['summary'] = str_repeat('Very long title ', 40);
$long['tag'] = array_fill(0, 30, ['type' => 'Hashtag', 'name' => '#somewhatlongtag']);
$lt = (string) ap_bsky_site_blog_mirror_text($long);
$check(mb_strlen($lt) <= 300 && str_contains($lt, $gallon['url']) && str_contains($lt, '…'),
    'long title is shortened, link kept, under 300');
$check(ap_bsky_site_blog_mirror_text(['summary' => '', 'url' => $gallon['url']]) === null, 'no title -> keep text');
$check(ap_bsky_site_blog_mirror_text(['summary' => 'T', 'url' => 'http://x']) === null, 'non-https url -> keep text');

// Only site shares get the short form; a missing table means "not one".
$check(ap_bsky_note_is_site_blog_share('https://mkultra.monster/users/cmdr_nova/notes/a') === false, 'no table -> not a site share');
ap_db()->exec('CREATE TABLE site_syndications (url TEXT, note_id TEXT, create_id TEXT, kind TEXT, title TEXT, published_at TEXT)');
ap_db()->exec("INSERT INTO site_syndications VALUES ('u1','https://mkultra.monster/users/cmdr_nova/notes/a','c','post','T','p'), ('u2','https://mkultra.monster/users/cmdr_nova/notes/b','c','note','T','p')");
$check(ap_bsky_note_is_site_blog_share('https://mkultra.monster/users/cmdr_nova/notes/a'), 'site blog share found');
$check(!ap_bsky_note_is_site_blog_share('https://mkultra.monster/users/cmdr_nova/notes/b'), 'site note share keeps its text');
$check(!ap_bsky_note_is_site_blog_share('https://mkultra.monster/users/cmdr_nova/notes/c'), 'composer teaser keeps its text');

exit($fail === 0 ? 0 : 1);
