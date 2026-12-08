<?php
declare(strict_types=1);
/**
 * The classic HTML profile and post pages are retired for every account.
 * Browser requests to /users/{key}, its /outbox, /followers, /following and
 * /collections/{id} lists go to the in-app profile; /notes/{id} (and its
 * /replies, and /creates/{id}) go to the VAAK permalink /vaak/@{key}/{id}.
 * ActivityPub JSON on the same URLs, feeds and the Jekyll download are
 * unchanged. The old renderers are gone. Source-level checks; no database.
 */
$api = getenv('VAAK_CLASSIC_PROFILE_API') ?: dirname(__DIR__);
$checks = 0;
function classic_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}
/** Top-level code only: drop function bodies so helper definitions don't count. */
function classic_dispatch(string $file): string
{
    $out = '';
    $depth = 0;
    $inFn = false;
    $fnDepth = 0;
    $tokens = token_get_all((string) file_get_contents($file));
    foreach ($tokens as $i => $t) {
        if (is_array($t) && $t[0] === T_FUNCTION && $depth === 0) {
            $inFn = true;
            $fnDepth = 0;
        }
        $text = is_array($t) ? $t[1] : $t;
        if ($text === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        }
        if ($text === '}') {
            $depth--;
            if ($inFn && $depth === 0) {
                $inFn = false;
                continue;
            }
        }
        if (!$inFn) {
            $out .= $text;
        }
    }
    return $out;
}

$user = classic_dispatch($api . '/ap-user.php');
$cmdr = classic_dispatch($api . '/ap-cmdr-nova.php');
$userFull = (string) file_get_contents($api . '/ap-user.php');
$cmdrFull = (string) file_get_contents($api . '/ap-cmdr-nova.php');
foreach (['ap_user_profile_html(', 'ap_user_serve_collection_html(', 'ap_user_note_html(', 'ap_user_html_shell_start('] as $gone) {
    classic_check(!str_contains($userFull, $gone), "ap-user.php no longer has {$gone}");
}
foreach (['ap_cmdr_html(', 'ap_cmdr_outbox_html(', 'ap_cmdr_collection_pack_html(', 'ap_cmdr_note_html(', 'ap_cmdr_shell_start(', 'ap_cmdr_handle_profile_owner_post('] as $gone) {
    classic_check(!str_contains($cmdrFull, $gone), "ap-cmdr-nova.php no longer has {$gone}");
}
classic_check(substr_count($user, 'ap_vaak_redirect_classic_profile(') === 3, 'ap-user.php sends profile, lists and collections to the in-app profile');
classic_check(substr_count($cmdr, "ap_vaak_redirect_classic_profile('cmdr_nova')") === 3, 'ap-cmdr-nova.php sends profile, lists and collections to the in-app profile');
classic_check(substr_count($user, 'ap_vaak_redirect_classic_note(') === 3, 'ap-user.php sends notes, replies and creates to the permalink');
classic_check(substr_count($cmdr, "ap_vaak_redirect_classic_note('cmdr_nova',") === 3, 'ap-cmdr-nova.php sends notes, replies and creates to the permalink');
foreach (['ap-user.php' => $user, 'ap-cmdr-nova.php' => $cmdr] as $name => $src) {
    // The browser branch runs before the ActivityPub branch can be skipped.
    $notePos = strpos($src, "if (!\$wantsAp && \$kind === 'notes')");
    $emitPos = strpos($src, 'ap_public_doc_emit($note,');
    classic_check($notePos !== false && $emitPos !== false && $notePos < $emitPos, "{$name} redirects browsers before the Note JSON");
    classic_check(str_contains($src, 'ap_public_doc_respond_if_cached('), "{$name} keeps cached ActivityPub documents");
    classic_check(!preg_match('/<h1>|<p class="back">/', $src), "{$name} paints no HTML pages");
}
classic_check(str_contains($cmdr, "=== 'jekyll'"), 'Jekyll download stays');

require $api . '/ap-vaak-profile-route.php';
classic_check(ap_vaak_pretty_profile_path('Juno') === '/vaak/users/juno', 'redirect target is the in-app profile');
classic_check(
    ap_vaak_local_note_hex_for('https://mkultra.monster/users/juno', 'https://mkultra.monster/users/juno/notes/3b96b4b69e5b29b7') === '3b96b4b69e5b29b7',
    'a Create row maps to its note id'
);
classic_check(
    ap_vaak_local_note_hex_for('https://mkultra.monster/users/juno/', 'https://mkultra.monster/users/juno/notes/abc/') === 'abc',
    'trailing slashes are ignored'
);
classic_check(
    ap_vaak_local_note_hex_for('https://mkultra.monster/users/juno', 'https://mkultra.monster/users/shana_flux/notes/abc') === null,
    'another account\'s note is not mapped'
);
classic_check(
    ap_vaak_local_note_hex_for('https://mkultra.monster/users/juno', 'https://mkultra.monster/users/juno/notes/a/b') === null,
    'a nested path is not a note id'
);
classic_check(ap_vaak_local_note_hex_for('', 'https://x/notes/abc') === null, 'an empty actor maps nothing');
require $api . '/ap-vaak-status-route.php';
$parts = ap_vaak_local_note_parts('https://mkultra.monster/vaak/@juno/3b96b4b69e5b29b7');
classic_check(
    is_array($parts) && $parts['object'] === 'https://mkultra.monster/users/juno/notes/3b96b4b69e5b29b7',
    'the redirect target resolves back to the same note id'
);

echo "classic-profile-redirect-smoke: {$checks} checks passed\n";
