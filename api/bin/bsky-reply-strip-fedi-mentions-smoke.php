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

// Local @user mentions of Bluesky-linked accounts become their Bluesky handle.
$twins = ['cmdr_nova' => 'valerie.bsky.mkultra.monster', 'shana_flux' => 'shana-flux.bsky.mkultra.monster'];
$local = [
    '@cmdr_nova hi' => '@valerie.bsky.mkultra.monster hi',
    'hi @cmdr_nova.' => 'hi @valerie.bsky.mkultra.monster.',
    '@cmdr_nova@mkultra.monster hi' => '@valerie.bsky.mkultra.monster hi',
    '@CMDR_NOVA, yes' => '@valerie.bsky.mkultra.monster, yes',
    '@cmdr_nova@remote.example hi' => '@cmdr_nova@remote.example hi',
    '@nobody hi' => '@nobody hi',
    'mail cmdr_nova@mkultra.monster' => 'mail cmdr_nova@mkultra.monster',
    'https://mkultra.monster/@cmdr_nova' => 'https://mkultra.monster/@cmdr_nova',
    '@shana_flux and @cmdr_nova' => '@shana-flux.bsky.mkultra.monster and @valerie.bsky.mkultra.monster',
    '@alice.bsky.social hi' => '@alice.bsky.social hi',
];
foreach ($local as $in => $want) {
    $got = ap_bsky_local_mentions_to_handles($in, $twins);
    $ok = $got === $want;
    echo ($ok ? 'ok   ' : 'FAIL ') . json_encode($in) . ' -> ' . json_encode($got) . "\n";
    if (!$ok) {
        $fail++;
    }
}

// A reply's leading @handle of the parent author goes; others stay.
$dids = ['valerie.bsky.mkultra.monster' => 'did:plc:val', 'alice.bsky.social' => 'did:plc:alice'];
$resolve = static fn (string $h): ?string => $dids[$h] ?? null;
$parent = [
    '@valerie.bsky.mkultra.monster hi' => 'hi',
    '@Valerie.bsky.mkultra.monster: hi' => 'hi',
    '@alice.bsky.social hi' => '@alice.bsky.social hi',
    '@valerie.bsky.mkultra.monster @alice.bsky.social hi' => '@alice.bsky.social hi',
    'hi @valerie.bsky.mkultra.monster' => 'hi @valerie.bsky.mkultra.monster',
];
foreach ($parent as $in => $want) {
    $got = ap_bsky_strip_leading_parent_mention($in, 'did:plc:val', $resolve);
    $ok = $got === $want;
    echo ($ok ? 'ok   ' : 'FAIL ') . json_encode($in) . ' -> ' . json_encode($got) . "\n";
    if (!$ok) {
        $fail++;
    }
}
if (ap_bsky_strip_leading_parent_mention('@valerie.bsky.mkultra.monster hi', '', $resolve) !== '@valerie.bsky.mkultra.monster hi') {
    echo "FAIL no parent DID keeps the text\n";
    $fail++;
}
if (ap_bsky_reply_parent_did(['parent' => ['uri' => 'at://did:plc:val/app.bsky.feed.post/3abc']]) !== 'did:plc:val'
    || ap_bsky_reply_parent_did(null) !== '') {
    echo "FAIL reply parent DID\n";
    $fail++;
}
if ($fail > 0) {
    fwrite(STDERR, "$fail failed\n");
    exit(1);
}
echo "bsky-reply-strip-fedi-mentions-smoke: ok\n";
