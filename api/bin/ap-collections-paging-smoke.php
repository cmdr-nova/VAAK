#!/usr/bin/env php
<?php
/**
 * Federation fixes from the 2026-12-08 Mastodon gap pass: paged outbox
 * (posts + boosts) and follower collections for every account, Like/boost
 * totals on served Notes, inbound Block ends follows both ways, WebFinger
 * subscribe template.
 */
declare(strict_types=1);

require __DIR__ . '/migration-reference-functions.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$api = dirname(__DIR__);
reference_load($api . '/ap-db.php', ['ap_actor_collection_doc', 'ap_note_with_interaction_counts', 'ap_note_with_poll_tally', 'ap_note_addressed_public', 'ap_note_with_replies_collection']);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE ap_users (id INTEGER PRIMARY KEY, actor_key TEXT)');
$pdo->exec("INSERT INTO ap_users VALUES (7, 'tester')");
function ap_db(): PDO
{
    return $GLOBALS['pdo'];
}
// 60 posts on even minutes, 30 boosts on odd minutes.
function ap_outbox_shared_list_page(string $k, int $limit, int $offset): array
{
    $rows = [];
    for ($i = 0; $i < 60; $i++) {
        $at = sprintf('2026-12-01T%02d:%02d:00Z', intdiv(200 - 2 * $i, 60), (200 - 2 * $i) % 60);
        $rows[] = ['published' => $at, 'raw_create_json' => json_encode(['type' => 'Create', 'id' => "c$i", 'published' => $at])];
    }
    return array_slice($rows, $offset, $limit);
}
function ap_outbox_shared_count(string $k): int
{
    return 60;
}
function ap_masto_reblog_count_for_html_profile(int $uid): int
{
    return $uid === 7 ? 30 : 0;
}
function ap_masto_reblog_rows_for_html_profile(int $uid, int $limit, int $offset): array
{
    $rows = [];
    for ($i = 0; $i < 30; $i++) {
        $rows[] = ['created_at' => sprintf('2026-12-01T%02d:%02d:00Z', intdiv(199 - 2 * $i, 60), (199 - 2 * $i) % 60), 'n' => $i];
    }
    return array_slice($rows, $offset, $limit);
}
function ap_masto_announce_activity_from_row(array $r): ?array
{
    return ['type' => 'Announce', 'id' => 'a' . $r['n'], 'published' => $r['created_at']];
}
function ap_create_finalize(array $c): array
{
    return $c;
}
function ap_quote_ld_context(): array
{
    return ['quote' => 'https://w3id.org/fep/044f#quote'];
}
function ap_followers_list(string $owner): array
{
    $rows = [];
    for ($i = 0; $i < 95; $i++) {
        $rows[] = ['actor_id' => "https://example.com/users/f$i/"];
    }
    return $rows;
}
function ap_following_list(string $owner): array
{
    return [['actor_id' => 'https://example.com/users/x']];
}
function ap_local_note_engagement_counts(string $noteId): array
{
    return ['favourites' => 4, 'reblogs' => 2];
}

$actor = 'https://mkultra.monster/users/tester';
$root = ap_actor_collection_doc('tester', $actor, 'outbox', 1);
check($root['type'] === 'OrderedCollection' && $root['totalItems'] === 90, 'outbox root counts posts + boosts');
check(count($root['orderedItems']) === 50 && $root['next'] === "$actor/outbox?page=2", 'outbox page one + next');
check($root['orderedItems'][0]['id'] === 'c0' && $root['orderedItems'][1]['id'] === 'a0', 'posts and boosts interleave newest first');
$p2 = ap_actor_collection_doc('tester', $actor, 'outbox', 2);
check($p2['type'] === 'OrderedCollectionPage' && count($p2['orderedItems']) === 40 && !isset($p2['next']), 'outbox last page');
check($p2['partOf'] === "$actor/outbox" && $p2['prev'] === "$actor/outbox?page=1", 'outbox page links');
check($p2['orderedItems'][0]['id'] === 'c25', 'page two continues where page one stopped');

$fr = ap_actor_collection_doc('tester', $actor, 'followers', 0);
check($fr['totalItems'] === 95 && !isset($fr['orderedItems']) && $fr['first'] === "$actor/followers?page=1", 'followers root has no id list');
$f3 = ap_actor_collection_doc('tester', $actor, 'followers', 3);
check(count($f3['orderedItems']) === 15 && !isset($f3['next']) && $f3['orderedItems'][0] === 'https://example.com/users/f80', 'followers last page, slash trimmed');
check(ap_actor_collection_doc('tester', $actor, 'following', 1)['orderedItems'] === ['https://example.com/users/x'], 'following page');

$note = ap_note_with_interaction_counts(['id' => "$actor/notes/abc", 'type' => 'Note']);
check($note['likes']['totalItems'] === 4 && $note['shares']['totalItems'] === 2, 'note carries like and boost totals');
check(!isset(ap_note_with_interaction_counts(['id' => 'x', 'type' => 'Person'])['likes']), 'non-posts untouched');

// Both actor routes use the shared builder.
foreach (['ap-user.php', 'ap-cmdr-nova.php'] as $file) {
    $src = (string) file_get_contents($api . '/' . $file);
    check(str_contains($src, 'ap_actor_collection_doc('), $file . ' uses paged collections');
    check(str_contains($src, 'ap_note_with_interaction_counts($note)'), $file . ' adds note counts');
}

$inbox = (string) file_get_contents($api . '/ap-inbox.php');
$at = strpos($inbox, "if (\$type === 'Block' && is_string(\$actorId)");
check($at !== false, 'inbound Block handled');
$branch = substr($inbox, (int) $at, 1500);
check(str_contains($branch, 'ap_follower_remove($actorId, $localOwner)') && str_contains($branch, 'ap_following_remove($actorId, $localOwner)'), 'Block ends follows both ways');

$wf = (string) file_get_contents($api . '/ap-webfinger.php');
check(str_contains($wf, "'http://ostatus.org/schema/1.0/subscribe'") && str_contains($wf, 'authorize_interaction?uri={uri}'), 'WebFinger subscribe template');

echo "ap-collections-paging-smoke ok ({$checks} checks)\n";
