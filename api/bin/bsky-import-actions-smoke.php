<?php
declare(strict_types=1);
/**
 * Bluesky-native posts a local account makes (vaakOrigin=bluesky imports,
 * e.g. Luna's Steam job) paint the Bluesky action row on signed-in cards:
 * reply, quote, boost, like, bookmark and an overflow with Open on Bluesky.
 * Guests keep the plain Open on Bluesky link. Pure: the helper is lifted
 * out of ap-admin.php and its cache lookups are stubbed. No database.
 */
$src = (string) file_get_contents(dirname(__DIR__) . '/ap-admin.php');
$start = strpos($src, 'function admin_bsky_import_action_bar(');
$end = strpos($src, "\nfunction admin_render_outbox_card(", (int) $start);
if ($start === false || $end === false) {
    throw new RuntimeException('admin_bsky_import_action_bar not found');
}
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function ap_bsky_https_url_from_at_uri(string $uri, ?string $h = null): string
{
    return preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/([^/]+)$~', $uri, $m)
        ? 'https://bsky.app/profile/' . $m[1] . '/post/' . $m[2] : '';
}
function ap_bsky_post_item_by_uri(string $uri): ?array
{
    return $GLOBALS['fixture_post'] === null ? null : ['post' => $GLOBALS['fixture_post']];
}
function ap_bsky_viewer_for_owner(array $viewer, int $owner, string $uri = ''): array { return $viewer; }
function admin_bsky_bookmark_keys(string $uri, int $owner = 0): array { return ['status_id' => 'bsky:1', 'object_id' => $uri]; }
function ap_masto_status_is_favourited(string $sid, $x, string $oid): bool { return false; }
function ap_masto_status_is_bookmarked(string $sid, $x, string $oid): bool { return false; }
function admin_delete_post_button(string $note, string $view = 'home'): string { return str_contains($note, '/users/luna_naloc/') ? '<form data-delete="' . $note . '"></form>' : ''; }
function admin_format_compact_count(int $n): string { return $n > 0 ? (string) $n : ''; }
function admin_action_count_html(int $n): string { return $n > 0 ? '<span class="action-count" aria-hidden="true">' . $n . '</span>' : ''; }
eval(substr($src, (int) $start, $end - (int) $start));

$checks = 0;
$check = static function (bool $ok, string $msg) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($msg);
    }
    $checks++;
};
$uri = 'at://did:plc:abc/app.bsky.feed.post/xyz';
$GLOBALS['vaak_owner_id'] = 1;
$GLOBALS['fixture_post'] = ['uri' => $uri, 'cid' => 'bafycached', 'likeCount' => 3, 'repostCount' => 1,
    'viewer' => ['like' => 'at://did:plc:me/app.bsky.feed.like/1']];
$html = admin_bsky_import_action_bar($uri, 'bafystored', 'local');
foreach (['data-bsky-action="repost"', 'data-bsky-action="like"', 'data-bsky-action="bookmark"',
    'reply_to=https%3A%2F%2Fbsky.app%2Fprofile%2Fdid%3Aplc%3Aabc%2Fpost%2Fxyz', 'quote_object=',
    'data-cid="bafycached"', 'ph-fill ph-heart', 'data-eng-count="3"', '>Open on Bluesky</a>', 'data-return-view="local"'] as $needle) {
    $check(str_contains($html, $needle), "signed-in import card misses {$needle}: {$html}");
}
$check(!str_contains($html, 'btn btn-ghost'), 'signed-in import keeps the bare Open on Bluesky button');

$check(!str_contains($html, 'data-delete'), 'no note id, no Delete');
$own = admin_bsky_import_action_bar($uri, 'bafystored', 'local', 'https://mkultra.monster/users/luna_naloc/notes/steam');
$check(str_contains($own, 'data-delete="https://mkultra.monster/users/luna_naloc/notes/steam"'), 'own import gets Delete');

// No cached PostView: the stored blueskyCid still lets boost/bookmark work.
$GLOBALS['fixture_post'] = null;
$html = admin_bsky_import_action_bar($uri, 'bafystored', 'local');
$check(str_contains($html, 'data-cid="bafystored"') && str_contains($html, 'ph ph-heart'), 'uncached import uses the stored cid');

// Guests (logged-out profiles) stay read-only.
$GLOBALS['vaak_guest_profile'] = true;
$html = admin_bsky_import_action_bar($uri, 'bafystored', 'profile');
$check(str_contains($html, 'btn btn-ghost') && !str_contains($html, 'bsky-action'), 'guest import card must stay read-only');
unset($GLOBALS['vaak_guest_profile']);
$check(admin_bsky_import_action_bar('', '', 'local') === '', 'no AT record paints nothing');

echo "bsky-import-actions-smoke ok ({$checks} checks)\n";
