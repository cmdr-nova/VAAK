<?php
declare(strict_types=1);

// No application bootstrap, network, Redis or worker. Exercise the real queue INSERT.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-inbox.php', [
    'ap_profile_refresh_inbox', 'ap_publish_profile_update', 'ap_deliver_fanout_background',
]);
reference_load(dirname(__DIR__) . '/ap-db.php', [
    'ap_db_owner_actor_id_for_user_id', 'ap_request_actor_set', 'ap_request_actor_get',
]);

const OWNER = 'https://mkultra.monster/users/alice';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_fanout_rust_worker_active(): bool { return true; }
function ap_fanout_host_is_suspended_host(string $host): bool { return $host === 'down.example'; }
function ap_fanout_host_is_bluesky_host(string $host): bool { return $host === 'bsky.app'; }
function ap_fanout_host_admit(): string { return $GLOBALS['decision']; }
function ap_log(string $line): void {}
function ap_short(string $s): string { return $s; }
function ap_actor_key_paths(string $key): array { return ['public' => __FILE__, 'private' => "fixture-$key"]; }
function ap_actor_as2_document(string $key, string $pem): array {
    return ['type' => 'Person', 'id' => OWNER, 'preferredUsername' => $key, 'movedTo' => 'https://new.example/users/a'];
}
function ap_outbound_identity(): array { return ap_request_actor_get(); }
function ap_rate_limit(string $bucket, int $max, int $window): bool {
    return $bucket === 'profile_refresh_7' && $max === 6 && $window === 600 && $GLOBALS['allowed'];
}
function ap_actor_is_content_blocked(?string $actor, string $host, int $owner): bool {
    return $owner !== 7 || $host === 'blocked.example' || $actor === 'https://bad.example/u';
}
function ap_is_muted_actor(string $actor, int $owner): bool { return $actor === 'https://mute.example/u'; }
function ap_is_globally_muted_actor(?string $actor, string $host): bool { return $host === 'quiet.example'; }
function ap_is_blocked_inbox(string $url): bool { return $url === 'https://deny.example/inbox'; }
function ap_wafrn_friend_inboxes(int $limit): array { return ['https://friend.example/fediverse/sharedInbox']; }
function ap_followers_list(): array {
    if (empty($GLOBALS['broad'])) throw new RuntimeException('Unexpected broadcast');
    return [['shared_inbox' => 'https://social.example/inbox']];
}
function ap_known_shared_inboxes(): array { return ['https://second.example/inbox']; }
function ap_delivery_targets_filtered(array $followers, array $extra): array {
    return array_merge(array_column($followers, 'shared_inbox'), $extra);
}
function ap_metrics_record(): void {}
function ap_deliver_inline_then_queue(): array { throw new RuntimeException('Unexpected inline delivery'); }
function verify_refresh(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}

$checks = 0;
$allowed = true;
$decision = 'send';
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE followers(owner_actor_id, host, actor_id, shared_inbox, followed_at);
    CREATE TABLE ap_users(id INTEGER, actor_id);
    CREATE TABLE ap_fanout_delivery_queue(activity_key, inbox_url, activity_json, key_id, priv_path,
        status, priority, attempts, next_attempt_at, created_at, updated_at, UNIQUE(activity_key, inbox_url))');
$db->prepare('INSERT INTO ap_users VALUES(7, ?)')->execute([OWNER]);
$insert = $db->prepare('INSERT INTO followers VALUES(?, ?, ?, ?, 1)');
foreach (['social.example','blocked.example','bad.example','mute.example','quiet.example','deny.example',
          '127.0.0.1','mkultra.monster','vaak.monster','box.local','other.example','down.example','bsky.app'] as $host) {
    $insert->execute([$host === 'other.example' ? OWNER . '2' : OWNER, $host, "https://$host/u", "https://$host/inbox"]);
}
foreach (['https://spoof.example.evil.org/inbox', 'https://spoof.example@evil.org/inbox',
          'http://spoof.example/inbox','https://spoof.example:999/inbox','https://spoof.example/inbox?x',
          'https://spoof.example/../private', null] as $url) {
    $insert->execute([OWNER, 'spoof.example', 'https://spoof.example/u', $url]);
}
ap_request_actor_set('bob');
foreach (['', 'unknown.example','social.example:443','social.example/path','https://social.example',
          'social.example,friend.example','other.example','blocked.example','bad.example','quiet.example',
          'deny.example','mute.example','spoof.example','127.0.0.1','mkultra.monster','vaak.monster','box.local',
          'down.example','bsky.app'] as $host) {
    verify_refresh(!ap_publish_profile_update('alice', true, $host, 7)['ok'], "rejected $host");
}
foreach ([['alice', 9], ['bob', 7], ['', 7], ['ali-ce', 7]] as [$key, $id]) {
    verify_refresh(!ap_publish_profile_update($key, true, 'social.example', $id)['ok'], 'ownership');
}
$allowed = false;
verify_refresh(!ap_publish_profile_update('alice', true, 'social.example', 7)['ok'], 'rate cap');
$allowed = true;
$decision = 'skip';
verify_refresh(!ap_publish_profile_update('alice', true, 'social.example', 7)['ok'], 'host skip');
$decision = 'probe';
verify_refresh(!ap_publish_profile_update('alice', true, 'social.example', 7)['ok'], 'unrelated health probe');
$decision = 'send';
$result = ap_publish_profile_update('alice', false, ' Social.Example ', 7);
verify_refresh($result['ok'] && $result['queued'] === 1 && $result['delivered'] === 0, 'queued only');
$rows = $db->query('SELECT * FROM ap_fanout_delivery_queue')->fetchAll(PDO::FETCH_ASSOC);
verify_refresh(count($rows) === 1 && $rows[0]['inbox_url'] === 'https://social.example/inbox', 'exact target');
$row = $rows[0];
$update = json_decode($row['activity_json'], true, 512, JSON_THROW_ON_ERROR);
verify_refresh($row['key_id'] === OWNER . '#main-key' && $row['priv_path'] === 'fixture-alice', 'signer');
verify_refresh($update['type'] === 'Update' && $update['actor'] === OWNER && $update['object']['id'] === OWNER
    && $update['object']['preferredUsername'] === 'alice' && $update['object']['movedTo'] === 'https://new.example/users/a', 'identity');
verify_refresh($update['to'] === ['https://www.w3.org/ns/activitystreams#Public'], 'no follower collection');
verify_refresh(ap_publish_profile_update('alice', true, 'friend.example', 7)['ok']
    && $db->query('SELECT inbox_url FROM ap_fanout_delivery_queue ORDER BY rowid DESC LIMIT 1')->fetchColumn()
        === 'https://friend.example/fediverse/sharedInbox', 'Wafrn endpoint');
$broad = true;
$normal = ap_publish_profile_update('alice', true);
$json = $db->query('SELECT activity_json FROM ap_fanout_delivery_queue ORDER BY rowid DESC LIMIT 1')->fetchColumn();
verify_refresh($normal['queued'] === 2 && in_array(OWNER . '/followers', json_decode($json, true)['to'], true), 'ordinary profile save');
$broad = false;
$db->exec('DROP TABLE ap_fanout_delivery_queue');
verify_refresh(!ap_publish_profile_update('alice', true, 'social.example', 7)['ok'], 'no ephemeral fallback');
verify_refresh(ap_request_actor_get()['key'] === 'bob', 'restore previous actor');
echo "profile-instance-refresh: $checks checks passed\n";
