<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/ap-follow-state.php';
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(__DIR__ . '/repair-silent-follows.php', ['ap_follow_repair_pick']);

$n = 0;
function check(bool $ok, string $why): void
{
    if (!$ok) {
        fwrite(STDERR, "follow-repair: {$why}\n");
        exit(1);
    }
    $GLOBALS['n']++;
}

$now = 2_000_000_000;
$day = 86400;
$rows = [
    ['actor_id' => 'https://a.example/users/never', 'follow_state' => 'unknown', 'state_at' => 0, 'last_post' => 0],
    ['actor_id' => 'https://b.example/users/active/', 'follow_state' => 'unknown', 'state_at' => 0, 'last_post' => $now - 2 * $day],
    ['actor_id' => 'https://c.example/users/old', 'follow_state' => 'accepted', 'state_at' => $now - 90 * $day, 'last_post' => $now - 60 * $day],
    ['actor_id' => 'https://d.example/users/rejected', 'follow_state' => 'rejected', 'state_at' => 0, 'last_post' => 0],
    ['actor_id' => 'https://e.example/users/justsent', 'follow_state' => 'pending', 'state_at' => $now - 2 * $day, 'last_post' => 0],
    ['actor_id' => 'https://f.example/users/stale', 'follow_state' => 'pending', 'state_at' => $now - 40 * $day, 'last_post' => 0],
    ['actor_id' => 'https://mkultra.monster/users/local', 'follow_state' => 'unknown', 'state_at' => 0, 'last_post' => 0],
    ['actor_id' => 'https://bsky.app/profile/did:plc:x', 'follow_state' => 'unknown', 'state_at' => 0, 'last_post' => 0],
    ['actor_id' => 'not a url', 'follow_state' => 'unknown', 'state_at' => 0, 'last_post' => 0],
];
$picked = array_column(ap_follow_repair_pick($rows, $now, 30 * $day, 14 * $day, 50), 'actor_id');
check(in_array('https://a.example/users/never', $picked, true), 'never-delivered follow is resent');
check(!in_array('https://b.example/users/active', $picked, true), 'active follow is left alone');
check(in_array('https://c.example/users/old', $picked, true), 'accepted but silent 60 d is resent');
check(!in_array('https://d.example/users/rejected', $picked, true), 'rejected follow is left alone');
check(!in_array('https://e.example/users/justsent', $picked, true), 'recent resend waits for its answer');
check(in_array('https://f.example/users/stale', $picked, true), 'unanswered resend is retried after the window');
check(count(array_filter($picked, static fn ($a) => str_contains($a, 'mkultra.monster') || str_contains($a, 'bsky.app'))) === 0, 'local and Bluesky follows skipped');
check(!in_array('not a url', $picked, true), 'junk rows skipped');
check($picked[0] === 'https://a.example/users/never', 'never-tried follows go first');
check(count(ap_follow_repair_pick($rows, $now, 30 * $day, 14 * $day, 2)) === 2, 'limit holds');
check(ap_follow_repair_pick($rows, $now, 30 * $day, 14 * $day, 0) === [], 'zero limit picks nothing');

echo "follow-repair: {$n} checks ok\n";
