<?php
declare(strict_types=1);
/**
 * Ice Cubes thread opens (GET /api/v1/statuses/:id/context) waited ~2 s on
 * two AS2 fetches of a bsky.app post page, which is HTML and never an AS2
 * document. ap_masto_ensure_remote_note_event now answers those from what is
 * stored. No database needed.
 */
$checks = 0;
function no_as2_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    $GLOBALS['checks']++;
}

$src = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
foreach (['ap_masto_url_has_no_as2'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}/ms', $src, $m)) {
        throw new RuntimeException('missing ' . $name);
    }
    eval($m[0]);
}

no_as2_check(ap_masto_url_has_no_as2('https://bsky.app/profile/did:plc:abc/post/3kxyz'), 'bsky.app post page has no AS2');
no_as2_check(ap_masto_url_has_no_as2('https://BSKY.app/profile/alice.bsky.social/post/3k'), 'host match ignores case');
no_as2_check(ap_masto_url_has_no_as2('https://njump.me/note1abc'), 'njump.me has no AS2');
no_as2_check(!ap_masto_url_has_no_as2('https://mastodon.social/users/alice/statuses/1'), 'Mastodon post is fetched');
no_as2_check(!ap_masto_url_has_no_as2('https://bsky.brid.gy/convert/ap/at://did:plc:abc/app.bsky.feed.post/3k'), 'Bridgy Fed serves AS2');
no_as2_check(!ap_masto_url_has_no_as2('https://notbsky.app/x'), 'look-alike host is fetched');

// The guard sits in ensure before the AS2 fetch.
preg_match('/^function ap_masto_ensure_remote_note_event\(.*?^}/ms', $src, $fn);
$body = $fn[0] ?? '';
$guard = strpos($body, 'ap_masto_url_has_no_as2($objectUrl)');
$fetch = strpos($body, 'ap_fetch_as2_object($objectUrl)');
no_as2_check($guard !== false && $fetch !== false && $guard < $fetch, 'ensure checks the host before fetching');

echo "masto-context-no-as2: {$checks} checks ok\n";
