#!/usr/bin/env php
<?php
/**
 * Edits, deletes and undos reach the hosts that hold the post (likes, boosts,
 * replies, quotes) instead of the 40 busiest hosts; profile Updates keep
 * the busy hosts.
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
reference_load($api . '/ap-db.php', ['ap_object_reach_hosts', 'ap_activity_target_object_id', 'ap_known_shared_inboxes']);

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, type TEXT, object_id TEXT, in_reply_to TEXT, quote_object TEXT, host TEXT)');
$note = 'https://mkultra.monster/users/tester/notes/abc';
$ins = $pdo->prepare('INSERT INTO events (type, object_id, in_reply_to, quote_object, host) VALUES (?, ?, ?, ?, ?)');
$ins->execute(['Like', $note, null, null, 'mastodon.social']);
$ins->execute(['Announce', $note . '/', null, null, 'Hachyderm.io']);
$ins->execute(['Create', 'https://gts.example/statuses/1', $note, null, 'gts.example']);
$ins->execute(['Create', 'https://misskey.example/notes/9', null, $note, 'misskey.example']);
$ins->execute(['Like', 'https://mkultra.monster/users/tester/notes/other', null, null, 'unrelated.example']);
function ap_db(): PDO
{
    return $GLOBALS['pdo'];
}
function ap_known_federating_hosts(): array
{
    return [['host' => 'busy.example']];
}
function ap_wafrn_friend_inboxes(int $n): array
{
    return [];
}

$hosts = ap_object_reach_hosts($note);
sort($hosts);
check($hosts === ['gts.example', 'hachyderm.io', 'mastodon.social', 'misskey.example'], 'likers, boosters, repliers and quoters only');
check(ap_object_reach_hosts('not-a-url') === [], 'bad id gives nothing');

$inboxes = ap_known_shared_inboxes(80, $hosts);
check(in_array('https://mastodon.social/inbox', $inboxes, true) && !in_array('https://busy.example/inbox', $inboxes, true), 'reach hosts map to shared inboxes, no busy spray');
check(ap_known_shared_inboxes(40) === ['https://busy.example/inbox'], 'default still the busy hosts');

check(ap_activity_target_object_id(['type' => 'Delete', 'object' => ['type' => 'Tombstone', 'id' => $note . '/']]) === $note, 'Delete tombstone id');
check(ap_activity_target_object_id(['type' => 'Update', 'object' => ['id' => $note]]) === $note, 'Update object id');
check(ap_activity_target_object_id(['type' => 'Undo', 'object' => ['type' => 'Announce', 'object' => $note]]) === $note, 'Undo reaches the undone object');

$inbox = (string) file_get_contents($api . '/ap-inbox.php');
check(str_contains($inbox, "ap_known_shared_inboxes(80, ap_object_reach_hosts(\$targetObject))"), 'public delivery uses reach hosts for edits');
check(str_contains($inbox, "getenv('VAAK_KNOWN_HOSTS_EDITS') !== '1'"), 'switch back to the old spray');

echo "ap-edit-reach-smoke ok ({$checks} checks)\n";
