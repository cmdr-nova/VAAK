#!/usr/bin/env php
<?php
/**
 * Served local polls carry live vote counts, tally Updates go out without a
 * new `updated` time, and public notes serve a `replies` collection.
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
reference_load($api . '/ap-db.php', [
    'ap_note_with_poll_tally', 'ap_note_addressed_public', 'ap_note_direct_reply_ids',
    'ap_note_with_replies_collection', 'ap_note_replies_collection_doc',
]);
reference_load($api . '/ap-inbox.php', ['ap_poll_tally_update_activity', 'ap_poll_tally_after_vote']);
const AP_POLL_TALLY_GAP_SECS = 180;

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE masto_polls (local_id INTEGER PRIMARY KEY, note_id TEXT, expires_at TEXT, options_json TEXT, voters_json TEXT, votes_count INTEGER, voters_count INTEGER, status_local_id INTEGER)');
$pdo->exec("CREATE TABLE masto_statuses (local_id INTEGER PRIMARY KEY, note_id TEXT, visibility TEXT)");
$pdo->exec('CREATE TABLE outbox_notes (id TEXT PRIMARY KEY, published TEXT, in_reply_to TEXT, to_json TEXT, cc_json TEXT, raw_create_json TEXT)');
$pdo->exec("CREATE TABLE events (id INTEGER PRIMARY KEY, type TEXT, object_id TEXT, actor_id TEXT, in_reply_to TEXT, created_at TEXT, visibility TEXT, action_taken TEXT)");
function ap_db(): PDO
{
    return $GLOBALS['pdo'];
}
function ap_is_blocked_host(?string $h): bool
{
    return $h === 'blocked.example';
}
function ap_is_blocked_actor(?string $a): bool
{
    return $a === 'https://ok.example/users/troll';
}
function ap_as2_ensure_top_context(array $d): array
{
    return ['@context' => 'https://www.w3.org/ns/activitystreams'] + $d;
}
$published = [];
function ap_poll_tally_publish(int $id, string $why): bool
{
    $GLOBALS['published'][] = $id . ':' . $why;
    return true;
}

$actor = 'https://mkultra.monster/users/tester';
$poll = $actor . '/notes/p1';
$pub = ['https://www.w3.org/ns/activitystreams#Public'];
$question = [
    'id' => $poll, 'type' => 'Question', 'attributedTo' => $actor, 'content' => '<p>Tea?</p>',
    'to' => $pub, 'cc' => [$actor . '/followers'], 'published' => '2026-12-01T00:00:00Z',
    'oneOf' => [['type' => 'Note', 'name' => 'Yes'], ['type' => 'Note', 'name' => 'No']],
    'endTime' => '2030-01-01T00:00:00Z',
];
$pdo->prepare('INSERT INTO masto_polls VALUES (1, ?, ?, ?, ?, 3, 3, 42)')->execute([
    $poll, '2030-01-01T00:00:00Z',
    json_encode([['title' => 'Yes', 'votes_count' => 2], ['title' => 'No', 'votes_count' => 1]]),
    json_encode(['https://a.example/users/x', 'https://b.example/users/y', $actor . '2']),
]);
$pdo->prepare("INSERT INTO masto_statuses VALUES (42, ?, 'public')")->execute([$poll]);
$pdo->prepare('INSERT INTO outbox_notes VALUES (?, ?, NULL, ?, ?, ?)')->execute([
    $poll, '2026-12-01T00:00:00Z', json_encode($pub), json_encode([$actor . '/followers']),
    json_encode(['type' => 'Create', 'actor' => $actor, 'object' => $question]),
]);

$served = ap_note_with_poll_tally($question);
check($served['oneOf'][0]['replies']['totalItems'] === 2 && $served['oneOf'][1]['replies']['totalItems'] === 1, 'per-choice counts');
check($served['votersCount'] === 3 && !isset($served['closed']), 'voters, still open');
$pdo->exec("UPDATE masto_polls SET expires_at = '2020-01-01T00:00:00Z'");
check((ap_note_with_poll_tally($question)['closed'] ?? '') === '2020-01-01T00:00:00Z', 'closed time once expired');
check(ap_note_with_poll_tally(['id' => $poll, 'type' => 'Note']) === ['id' => $poll, 'type' => 'Note'], 'plain notes untouched');

$update = ap_poll_tally_update_activity(1);
check(is_array($update) && $update['type'] === 'Update' && $update['actor'] === $actor, 'Update from the poll author');
check($update['object']['type'] === 'Question' && !isset($update['object']['updated']), 'no updated time, so not shown as an edit');
check($update['object']['oneOf'][0]['replies']['totalItems'] === 2 && $update['to'] === $pub, 'tally in the Update, public addressing');
check(ap_poll_tally_update_activity(99) === null, 'unknown poll');

putenv('VAAK_REDIS_ENABLED=0');
function ap_redis_client(string $p = 'cache'): ?Redis
{
    return null;
}
ap_poll_tally_after_vote(1);
check($published === ['1:vote'], 'without Redis each vote sends');
putenv('VAAK_POLL_TALLY_UPDATES=0');
ap_poll_tally_after_vote(1);
check(count($published) === 1, 'switch off sends nothing');
putenv('VAAK_POLL_TALLY_UPDATES');

// Replies collection
$note = $actor . '/notes/n1';
$ins = $pdo->prepare('INSERT INTO outbox_notes VALUES (?, ?, ?, ?, ?, ?)');
$ins->execute([$actor . '/notes/r1', '2026-12-02T00:00:00Z', $note, json_encode($pub), '[]', '{}']);
$ins->execute([$actor . '/notes/r2', '2026-12-02T01:00:00Z', $note, json_encode([$actor . '/followers']), '[]', '{}']);
$ev = $pdo->prepare('INSERT INTO events (type, object_id, actor_id, in_reply_to, created_at, visibility, action_taken) VALUES (?, ?, ?, ?, ?, ?, ?)');
$ev->execute(['Create', 'https://ok.example/notes/1', 'https://ok.example/users/a', $note . '/', '2026-12-01T12:00:00Z', 'public', null]);
$ev->execute(['Create', 'https://ok.example/notes/2', 'https://ok.example/users/a', $note, '2026-12-01T13:00:00Z', 'private', null]);
$ev->execute(['Create', 'https://ok.example/notes/3', 'https://ok.example/users/a', $note, '2026-12-01T14:00:00Z', 'public', 'deleted']);
$ev->execute(['Create', 'https://blocked.example/notes/4', 'https://blocked.example/users/b', $note, '2026-12-01T15:00:00Z', 'public', null]);
$ev->execute(['Create', 'https://ok.example/notes/5', 'https://ok.example/users/troll', $note, '2026-12-01T16:00:00Z', 'public', null]);
$ev->execute(['Like', 'https://ok.example/notes/6', 'https://ok.example/users/a', $note, '2026-12-01T17:00:00Z', 'public', null]);

$ids = ap_note_direct_reply_ids($note);
check($ids['items'] === ['https://ok.example/notes/1', $actor . '/notes/r1'] && $ids['total'] === 2, 'public direct replies only, oldest first');
$withReplies = ap_note_with_replies_collection(['id' => $note, 'type' => 'Note', 'to' => $pub]);
check($withReplies['replies']['type'] === 'Collection' && $withReplies['replies']['totalItems'] === 2, 'replies collection on a public note');
check($withReplies['replies']['first']['items'][0] === 'https://ok.example/notes/1' && $withReplies['replies']['first']['partOf'] === $note . '/replies', 'first page embedded');
check(!isset(ap_note_with_replies_collection(['id' => $note, 'type' => 'Note', 'to' => [$actor . '/followers']])['replies']), 'no replies on non-public notes');
$page = ap_note_replies_collection_doc($note, 1);
check($page['type'] === 'CollectionPage' && $page['id'] === $note . '/replies?page=1' && !isset($page['next']), 'page doc');

$user = (string) file_get_contents($api . '/ap-user.php');
$cmdr = (string) file_get_contents($api . '/ap-cmdr-nova.php');
check(str_contains($user, "notes/([a-f0-9]+)/replies") && str_contains($cmdr, 'cmdr_nova/notes/([a-f0-9]+)/replies'), 'replies routes for every account');
$worker = (string) file_get_contents($api . '/ap-actor-refresh-worker.php');
check(str_contains($worker, 'ap_poll_tally_flush('), 'cron flushes held tallies');

echo "ap-poll-replies-smoke: {$checks} checks ok\n";
