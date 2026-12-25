<?php
declare(strict_types=1);
/**
 * Replies inside Bluesky threads never federate (skip_fedi), so they stay out
 * of the shared ActivityPub outbox and RSS/Atom rows too. Otherwise outbox
 * crawlers pick them up with an at:// inReplyTo their server cannot open.
 * SQLite in memory; no network.
 */
$root = dirname(__DIR__, 2);
require __DIR__ . '/migration-reference-functions.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['pdo']->exec('CREATE TABLE outbox_notes (id TEXT PRIMARY KEY, in_reply_to TEXT, visibility TEXT, raw_create_json TEXT, published TEXT)');
function ap_db(): PDO { return $GLOBALS['pdo']; }

reference_load($root . '/api/ap-db.php', [
    'ap_outbox_prefix_pattern',
    'ap_outbox_not_bsky_thread_sql',
    'ap_outbox_parent_in_bluesky_thread',
    'ap_outbox_drop_bluesky_thread_rows',
    'ap_outbox_shared_list_page',
    'ap_outbox_shared_count',
    'ap_outbox_cached_count',
]);

$n = 'https://mkultra.monster/users/tester/notes/';
$rows = [
    // id, in_reply_to, raw object extras, expected in outbox
    ['top', null, [], true],
    ['fedi-reply', 'https://example.social/users/alice/statuses/1', [], true],
    ['own-thread', $n . 'top', [], true],
    ['bridgy-reply', 'https://bsky.brid.gy/convert/ap/at://did:plc:x/app.bsky.feed.post/1', [], true],
    ['bsky-at', 'at://did:plc:abc/app.bsky.feed.post/3k', [], false],
    ['bsky-web', 'https://bsky.app/profile/someone.bsky.social/post/3k', [], false],
    ['bsky-chain', $n . 'bsky-at', [], false],
    ['bsky-chain-2', $n . 'bsky-chain', [], false],
    ['imported', null, ['vaakOrigin' => 'bluesky'], true],
    ['under-import', $n . 'imported', [], false],
];
$ins = $GLOBALS['pdo']->prepare('INSERT INTO outbox_notes VALUES (?, ?, ?, ?, ?)');
$i = 0;
foreach ($rows as [$id, $parent, $extra, $_]) {
    $raw = json_encode(['type' => 'Create', 'object' => ['id' => $n . $id] + $extra]);
    $ins->execute([$n . $id, $parent, 'public', $raw, sprintf('2026-12-15T10:%02d:00Z', $i++)]);
}

$fail = 0;
$check = static function (bool $ok, string $msg) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $msg . "\n";
    if (!$ok) $fail++;
};

$got = array_map(static fn ($r) => substr((string) $r['id'], strlen($n)), ap_outbox_shared_list_page('tester', 50, 0));
foreach ($rows as [$id, , , $want]) {
    $check(in_array($id, $got, true) === $want, ($want ? 'keeps ' : 'drops ') . $id);
}
$check(ap_outbox_shared_count('tester') === 8, 'count drops direct Bluesky replies (chains are dropped from pages only)');

exit($fail > 0 ? 1 : 0);
