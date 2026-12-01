#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Replies mirrored to Bluesky drop the leading fediverse @user@host seed
 * (Bluesky threads them by reply ref). Bluesky handles, bare local @user and
 * handles later in the text stay. No network, no database.
 *
 *   php api/bin/bsky-reply-strip-fedi-mentions-smoke.php
 */

require_once dirname(__DIR__) . '/ap-bsky.php';

$fail = 0;
$cases = [
    '@ada@remote.example hello' => 'hello',
    '@ada@remote.example @bea@other.example hello there' => 'hello there',
    "@ada@remote.example\nline two" => 'line two',
    '@ada@remote.example, agreed' => 'agreed',
    '@alice.bsky.social@bsky.brid.gy hi' => 'hi',
    '@alice.bsky.social hi' => '@alice.bsky.social hi',
    '@alice.bsky.social@bsky.app hi' => '@alice.bsky.social@bsky.app hi',
    '@shana_flux hi' => '@shana_flux hi',
    'hi @ada@remote.example' => 'hi @ada@remote.example',
    '@ada@remote.example @alice.bsky.social hi' => '@alice.bsky.social hi',
    'mail me at ada@remote.example' => 'mail me at ada@remote.example',
    '@ada@remote.example' => '',
    '' => '',
];
foreach ($cases as $in => $want) {
    $got = ap_bsky_strip_leading_fedi_mentions($in);
    $ok = $got === $want;
    echo ($ok ? 'ok   ' : 'FAIL ') . json_encode($in) . ' -> ' . json_encode($got) . "\n";
    if (!$ok) {
        $fail++;
    }
}
if ($fail > 0) {
    fwrite(STDERR, "$fail failed\n");
    exit(1);
}
echo "bsky-reply-strip-fedi-mentions-smoke: ok\n";
