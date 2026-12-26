<?php
declare(strict_types=1);
/**
 * VAAK accounts with Bluesky connected follow, on Bluesky, the local
 * accounts they follow on VAAK that have a Bluesky account, and unfollow
 * them again when the VAAK follow goes. Manual Bluesky follows/unfollows are
 * left alone. No network; SQLite in memory; a small stand-in action queue.
 */
$api = getenv('VAAK_BSKY_FOLLOW_MIRROR_API') ?: dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_session_row(int $owner): ?array
{
    $st = ap_db()->prepare('SELECT * FROM bsky_sessions WHERE owner_user_id = ?');
    $st->execute([$owner]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}
function ap_bsky_resolve_target_did(string $ref, int $owner): ?string
{
    return preg_match('~^https://bsky\.app/profile/(did:[a-z0-9:]+)$~', $ref, $m) ? $m[1] : null;
}
function ap_db_owner_user_id_for_actor(?string $actor): int
{
    $st = ap_db()->prepare('SELECT id FROM ap_users WHERE actor_id = ?');
    $st->execute([rtrim((string) $actor, '/')]);
    return (int) ($st->fetchColumn() ?: 0);
}
$GLOBALS['enqueued'] = [];
function ap_action_queue_enqueue(int $owner, string $platform, string $kind, string $target, bool $desired, array $payload): array
{
    $db = ap_db();
    $st = $db->prepare('SELECT desired_state FROM ap_action_queue WHERE owner_user_id = ? AND platform = ? AND action_kind = ? AND target_key = ?');
    $st->execute([$owner, $platform, $kind, $target]);
    $old = $st->fetchColumn();
    if ($old !== false && (int) $old === (int) $desired) return ['ok' => true, 'coalesced' => true];
    $db->prepare('DELETE FROM ap_action_queue WHERE owner_user_id = ? AND platform = ? AND action_kind = ? AND target_key = ?')
        ->execute([$owner, $platform, $kind, $target]);
    $db->prepare('INSERT INTO ap_action_queue (owner_user_id, platform, action_kind, target_key, desired_state, payload_json) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$owner, $platform, $kind, $target, (int) $desired, json_encode($payload)]);
    $GLOBALS['enqueued'][] = [$owner, $target, $desired];
    return ['ok' => true, 'coalesced' => false];
}

require_once $api . '/ap-bsky-urls.php';
reference_load($api . '/ap-bsky.php', ['ap_bsky_follow_carry_enabled', 'ap_bsky_follow_carry_set', 'ap_bsky_follow_mirror_reconcile',
    'ap_bsky_follow_mirror_after_local_change', 'ap_bsky_masto_api_follow', 'ap_bsky_is_profile_ref']);

reference_load($api . '/ap-action-queue-worker.php', ['ap_bsky_follow_mirror_reconcile_all']);

$checks = 0;
function mirror_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

$db = ap_db();
$db->exec('CREATE TABLE ap_users (id INTEGER PRIMARY KEY, actor_id TEXT NOT NULL, disabled_at TEXT)');
$db->exec("CREATE TABLE following (owner_actor_id TEXT, actor_id TEXT, follow_state TEXT NOT NULL DEFAULT 'unknown')");
$db->exec('CREATE TABLE bsky_sessions (owner_user_id BIGINT PRIMARY KEY, handle TEXT NOT NULL, did TEXT NOT NULL)');
$db->exec('CREATE TABLE ap_action_queue (owner_user_id BIGINT, platform TEXT, action_kind TEXT, target_key TEXT, desired_state INT, payload_json TEXT)');

$u = static fn (string $k): string => 'https://mkultra.monster/users/' . $k;
foreach ([1 => 'cmdr_nova', 2 => 'no_bsky', 3 => 'luna', 4 => 'disabled', 17 => 'shana_flux', 18 => 'other'] as $id => $key) {
    $db->prepare('INSERT INTO ap_users (id, actor_id, disabled_at) VALUES (?, ?, ?)')->execute([$id, $u($key), $id === 4 ? '2026-10-01' : null]);
}
foreach ([1 => 'did:plc:val', 3 => 'did:plc:luna', 4 => 'did:plc:gone', 17 => 'did:plc:shana', 18 => 'did:plc:other'] as $id => $did) {
    $db->prepare('INSERT INTO bsky_sessions (owner_user_id, handle, did) VALUES (?, ?, ?)')->execute([$id, 'u' . $id, $did]);
}
$follow = static function (string $from, string $to, string $state = 'accepted') use ($db, $u): void {
    $db->prepare('INSERT INTO following (owner_actor_id, actor_id, follow_state) VALUES (?, ?, ?)')->execute([$u($from), $to, $state]);
};
// shana_flux follows: cmdr_nova (Bluesky), no_bsky (none), disabled (Bluesky, disabled),
// a remote account, a pending local request to luna, and her own account (never).
$follow('shana_flux', $u('cmdr_nova') . '/');
$follow('shana_flux', $u('no_bsky'));
$follow('shana_flux', $u('disabled'));
$follow('shana_flux', 'https://mastodon.social/users/someone');
$follow('shana_flux', $u('luna'), 'pending');
$follow('other', $u('cmdr_nova'));

$db->exec((string) preg_replace('/GRANT[^;]*;/', '', (string) file_get_contents($api . '/migrations/20261221_bsky_follow_mirror_optout_postgres.sql')));
ap_bsky_follow_carry_set(17, false);
mirror_check(ap_bsky_follow_mirror_reconcile(17) === ['follow' => 0, 'unfollow' => 0], 'an account that switched it off is left alone');
mirror_check($GLOBALS['enqueued'] === [], 'nothing queued while off');

ap_bsky_follow_carry_set(17, true);
mirror_check(ap_bsky_follow_mirror_reconcile(17) === ['follow' => 1, 'unfollow' => 0], 'on (the default) backfills existing follows');
mirror_check($GLOBALS['enqueued'] === [[17, 'did:plc:val', true]], 'only the accepted, active, Bluesky-linked local follow is mirrored');
mirror_check(ap_bsky_follow_mirror_reconcile(17) === ['follow' => 0, 'unfollow' => 0], 'a second pass changes nothing');

// The luna request is accepted: the live hook mirrors it.
$db->exec("UPDATE following SET follow_state = 'accepted' WHERE actor_id = '" . $u('luna') . "'");
ap_bsky_follow_mirror_after_local_change($u('shana_flux'), $u('luna'));
mirror_check(end($GLOBALS['enqueued']) === [17, 'did:plc:luna', true], 'accepted local follow mirrors right away');
$n = count($GLOBALS['enqueued']);
ap_bsky_follow_mirror_after_local_change($u('shana_flux'), 'https://mastodon.social/users/someone');
mirror_check(count($GLOBALS['enqueued']) === $n, 'remote follows do not run the mirror');

// She unfollows cmdr_nova on VAAK: the mirrored Bluesky follow goes too.
$db->exec("DELETE FROM following WHERE actor_id = '" . $u('cmdr_nova') . "/'");
ap_bsky_follow_mirror_after_local_change($u('shana_flux'), $u('cmdr_nova'));
mirror_check(end($GLOBALS['enqueued']) === [17, 'did:plc:val', false], 'VAAK unfollow undoes the mirrored follow');

// A follow she made by hand on Bluesky is never undone; a manual Bluesky
// unfollow of someone she still follows on VAAK is respected.
ap_action_queue_enqueue(17, 'bsky', 'follow', 'did:plc:handmade', true, ['actor' => 'did:plc:handmade']);
$db->exec("DELETE FROM ap_action_queue WHERE target_key = 'did:plc:luna'");
ap_action_queue_enqueue(17, 'bsky', 'follow', 'did:plc:luna', false, ['actor' => 'did:plc:luna']);
$n = count($GLOBALS['enqueued']);
mirror_check(ap_bsky_follow_mirror_reconcile(17) === ['follow' => 0, 'unfollow' => 0], 'manual Bluesky choices are left alone');
mirror_check(count($GLOBALS['enqueued']) === $n, 'no queue writes for manual choices');

// The periodic pass covers every connected, active account by default.
$follow('cmdr_nova', $u('shana_flux'));
$follow('luna', $u('shana_flux'));
ap_bsky_follow_carry_set(3, false);
$all = ap_bsky_follow_mirror_reconcile_all();
mirror_check($all['owners'] === 4 && $all['follow'] === 2, 'periodic pass covers every account: cmdr_nova -> shana_flux and other -> cmdr_nova, luna switched off');
mirror_check(in_array([1, 'did:plc:shana', true], $GLOBALS['enqueued'], true) && in_array([18, 'did:plc:val', true], $GLOBALS['enqueued'], true), 'cmdr_nova queues the Shana follow, other queues cmdr_nova');

// Opting out stops the mirror; follows already made stay.
ap_bsky_follow_carry_set(17, false);
$db->exec("DELETE FROM following WHERE owner_actor_id = '" . $u('shana_flux') . "'");
$n = count($GLOBALS['enqueued']);
mirror_check(ap_bsky_follow_mirror_reconcile(17) === ['follow' => 0, 'unfollow' => 0] && count($GLOBALS['enqueued']) === $n, 'opted out: nothing is undone');

// Mastodon app API (Ice Cubes, bots): Bluesky accounts follow on Bluesky.
mirror_check(ap_bsky_masto_api_follow(17, 'https://mastodon.social/users/someone', true) === ['handled' => false], 'fediverse accounts keep the ActivityPub path');
mirror_check(ap_bsky_masto_api_follow(2, 'https://bsky.brid.gy/ap/did:plc:bridged', true) === ['handled' => false], 'Bridgy actor without Bluesky connected keeps the ActivityPub path');
$r = ap_bsky_masto_api_follow(2, 'https://bsky.app/profile/did:plc:x', true);
mirror_check($r['handled'] === true && $r['ok'] === false, 'Bluesky account without Bluesky connected is refused, not sent over ActivityPub');
$r = ap_bsky_masto_api_follow(17, 'https://bsky.app/profile/did:plc:apifollow', true);
mirror_check($r === ['handled' => true, 'ok' => true] && end($GLOBALS['enqueued']) === [17, 'did:plc:apifollow', true], 'API follow queues a Bluesky follow of the DID');
ap_bsky_masto_api_follow(17, 'https://bsky.app/profile/did:plc:apifollow', false);
mirror_check(end($GLOBALS['enqueued']) === [17, 'did:plc:apifollow', false], 'API unfollow queues the undo');
$masto = (string) file_get_contents($api . '/ap-mastodon.php');
mirror_check(str_contains($masto, '$bskyFollow = ap_masto_bsky_follow_route($actor, true);')
    && str_contains($masto, '$bskyUnfollow = ap_masto_bsky_follow_route($actor, false);'), 'API follow and unfollow routes take the Bluesky path');

$dbSrc = (string) file_get_contents($api . '/ap-db.php');
mirror_check(substr_count($dbSrc, 'ap_following_bsky_mirror($owner, $actorId);') === 2, 'following upsert and remove both run the mirror hook');
$worker = (string) file_get_contents($api . '/ap-action-queue-worker.php');
mirror_check(str_contains($worker, 'ap_bsky_follow_mirror_reconcile_all()'), 'action queue worker runs the periodic pass');
$admin = (string) file_get_contents($api . '/ap-admin.php');
mirror_check(str_contains($admin, 'ap_bsky_follow_mirror_reconcile($vaakOwnerId)'), 'switching it on on ATmosphere backfills');

fwrite(STDOUT, "bsky-follow-mirror-smoke ok checks={$checks}\n");
