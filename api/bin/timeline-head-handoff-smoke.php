<?php
declare(strict_types=1);

/**
 * Home page two must not start at the time of the last card on page one.
 * The ranked head is not in time order (RSS rows carry no time; nudged rows
 * sit above newer ones), so pages inside it go by offset with a `*` handoff
 * at the head's floor, and the keyset starts at that floor afterwards.
 */
require_once dirname(__DIR__) . '/ap-timeline-older.php';

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$now = 1_766_239_000;
$ranked = [
    ['k' => 'event', 'id' => '10', 'sort' => $now - 60],
    ['k' => 'bsky', 'id' => 'at://did:plc:x/app.bsky.feed.post/1', 'sort' => $now - 600],
    // Queued RSS item: no sort, published 14 h ago.
    ['k' => 'rss', 'id' => '7', 's' => 'rss'],
    ['k' => 'event', 'id' => '11', 'sort' => $now - 3600],
    ['k' => 'event', 'id' => '12', 'sort' => $now - 6 * 3600],
];

$token = admin_tl_cursor_after_paint($ranked, 3);
$expect = 'v1|' . gmdate('c', $now - 6 * 3600) . '|*|*';
if ($token !== $expect) {
    fail('cursor after a page must be the head floor handoff, got ' . $token);
}
if (admin_tl_cursor_after_paint($ranked, 5) !== $expect) {
    fail('cursor after the whole head must be the same floor handoff');
}
if (admin_tl_cursor_after_paint([], 3) !== '' || admin_tl_cursor_after_paint($ranked, 0) !== '') {
    fail('no rows painted means no cursor');
}

$cursor = vaak_tl_cursor_unpack($token);
if (!admin_tl_cursor_in_ranked_head($cursor, $ranked, 3)) {
    fail('handoff with an offset inside the head must keep paging the head');
}
if (admin_tl_cursor_in_ranked_head($cursor, $ranked, 5)) {
    fail('offset past the head must keyset');
}
if (admin_tl_cursor_in_ranked_head($cursor, $ranked, 0)) {
    fail('offset 0 is the first page, not a head continuation');
}
$row = vaak_tl_cursor_unpack('v1|2026-12-20T00:00:00+00:00|event|11');
if (admin_tl_cursor_in_ranked_head($row, $ranked, 3)) {
    fail('a row cursor is a keyset page');
}

echo "timeline-head-handoff-smoke: ok\n";
