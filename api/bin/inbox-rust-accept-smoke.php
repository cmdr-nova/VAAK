<?php
/**
 * Rust inbox front door (cutover F2) against Postgres, Redis and a worker
 * started with VAAK_INBOX_RUST_ACCEPT=1. A delivery signed with a key PHP
 * mirrored is spooled and drained through PHP routing; a missing key, a
 * blocked host and an actor/key mismatch are forwarded unchanged to the PHP
 * stand-in (inbox-forward-stub-fixture.php). Keys are generated in-process.
 */
declare(strict_types=1);

putenv('VAAK_INBOX_RUST_ACCEPT=1');
define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';

$rust = rtrim((string) getenv('VAAK_INBOX_RUST_URL'), '/');
if ($rust === '') {
    fwrite(STDERR, "inbox-rust-accept: set VAAK_INBOX_RUST_URL\n");
    exit(2);
}
$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "inbox-rust-accept: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

$db = ap_db();
$db->exec("INSERT INTO ap_blocks (created_at, updated_at, scope, value, kind) VALUES ('2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z', 'domain', 'blocked.test', 'block')");
ap_block_list_cached(true);
// Before anything reads the relay list, which PHP memoizes for 30 seconds.
$db->exec("INSERT INTO ap_relays (inbox_url, state, created_at, updated_at) VALUES ('https://relay.test/inbox', 'accepted', '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");

$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($res, $priv);
$pem = openssl_pkey_get_details($res)['key'];

function smoke_post(string $url, string $path, string $body, string $keyId, string $priv, ?string $signedPath = null): array
{
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $signing = '(request-target): post ' . ($signedPath ?? $path) . "\nhost: mkultra.monster\ndate: {$date}\ndigest: {$digest}";
    openssl_sign($signing, $raw, $priv, OPENSSL_ALGO_SHA256);
    $sig = 'keyId="' . $keyId . '",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="' . base64_encode($raw) . '"';
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'ignore_errors' => true,
        'timeout' => 20,
        'header' => implode("\r\n", [
            'Host: mkultra.monster',
            'Content-Type: application/activity+json',
            'Date: ' . $date,
            'Digest: ' . $digest,
            'Signature: ' . $sig,
            'X-Forwarded-For: 203.0.113.7',
        ]),
        'content' => $body,
    ]]);
    $out = @file_get_contents($url . $path, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, is_string($out) ? (json_decode($out, true) ?: []) : []];
}

function smoke_like(string $actor, string $n): string
{
    return json_encode([
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $actor . '#likes/' . $n,
        'type' => 'Like',
        'actor' => $actor,
        'object' => 'https://vaak.test/users/ci_owner/statuses/' . $n,
    ], JSON_UNESCAPED_SLASHES);
}

$alice = 'https://remote.test/users/alice';
$aliceKey = $alice . '#main-key';
ap_inbox_rust_key_mirror($aliceKey, $pem);
$redis = ap_redis_client();
$check($redis && is_string($redis->get(ap_inbox_rust_key_mirror_key($aliceKey))), 'PHP mirrors a verified key for the Rust inbox');

// Fast path: spooled, answered 202, then routed by PHP.
$like = smoke_like($alice, '1');
[$status, $json] = smoke_post($rust, '/inbox', $like, $aliceKey, $priv);
$check($status === 202 && ($json['action'] ?? '') === 'spooled', 'signed delivery with a mirrored key is spooled (got ' . $status . ')');
$row = $db->query("SELECT * FROM ap_inbox_spool WHERE key_id = " . $db->quote($aliceKey) . " ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$check(is_array($row) && $row['body'] === $like && $row['state'] === 'pending' && $row['activity_type'] === 'Like', 'spool row keeps the exact body');
$check(($row['client_ip'] ?? '') === '203.0.113.7' && ($row['signature_path'] ?? '') === '/inbox', 'spool row records client address and signed path');
$out = ap_inbox_spool_process($row);
$check($out['state'] === 'done' && $out['result'] !== '', 'spooled Like routes through PHP (' . $out['result'] . ')');
$blockedObject = json_encode(['id' => $alice . '#announce-blocked', 'type' => 'Announce', 'actor' => $alice, 'object' => 'https://blocked.test/notes/1']);
$out = ap_inbox_spool_process(['id' => 0, 'client_ip' => '', 'key_id' => $aliceKey, 'request_path' => '/inbox', 'body' => $blockedObject]);
$check($out['state'] === 'dropped' && $out['result'] === 'rejected: Object instance blocked', 'a delivery routing rejects is dropped, not a process exit');

// Personal inbox path, drained by the CLI worker.
$like2 = smoke_like($alice, '2');
[$status] = smoke_post($rust, '/users/ci_owner/inbox', $like2, $aliceKey, $priv);
$check($status === 202, 'personal inbox delivery is spooled');
// A row whose run died mid-processing, already at the attempt limit.
$db->exec("INSERT INTO ap_inbox_spool (key_id, request_path, signature_path, activity_type, body, state, attempts, claimed_at)
           VALUES ('https://stale.test/users/x#main-key', '/inbox', '/inbox', 'Like', '{}', 'processing', 5, now() - interval '11 minutes')");
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/inbox-spool-drain.php') . ' --once 2>&1';
$drain = (string) shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$state = $db->query("SELECT state FROM ap_inbox_spool WHERE body = " . $db->quote($like2))->fetchColumn();
$check($state === 'done', 'drain worker processes the pending row (' . trim($drain) . ')');
$stale = $db->query("SELECT state FROM ap_inbox_spool WHERE key_id = 'https://stale.test/users/x#main-key'")->fetchColumn();
$check($stale === 'failed', 'a row stuck in processing at the attempt limit is failed, not requeued');

// Fallbacks reach PHP byte for byte.
$bob = 'https://other.test/users/bob';
[$status, $json] = smoke_post($rust, '/inbox', smoke_like($bob, '3'), $bob . '#main-key', $priv);
$check($status === 418 && ($json['forwarded'] ?? false) === true, 'unknown key is forwarded to PHP');
$check(($json['host'] ?? '') === 'mkultra.monster' && ($json['uri'] ?? '') === '/inbox', 'forward keeps Host and path');

// Rust key fetch (VAAK_INBOX_RUST_KEY_FETCH=1): a key PHP already found dead
// is not fetched again, a blocked host is never fetched, and PHP honours a
// dead key Rust recorded.
$carolKey = 'https://other.test/users/carol#main-key';
ap_key_neg_cache_set($carolKey, 'http_410', 410);
[$status] = smoke_post($rust, '/inbox', smoke_like('https://other.test/users/carol', '11'), $carolKey, $priv);
$check($status === 418, 'a key in the shared negative cache is left to PHP without a fetch');
[$status] = smoke_post($rust, '/users/ci_owner/inbox', smoke_like('https://other.test/users/carol', '13'), $carolKey, $priv);
$check($status === 418, 'on a personal inbox too (the fetch would sign as that account)');
[$status] = smoke_post($rust, '/users/nobody_here/inbox', smoke_like('https://other.test/users/frank', '14'), 'https://other.test/users/frank#main-key', $priv);
$check($status === 418, 'an unknown key on an unknown personal inbox stays PHP\'s');
[$status] = smoke_post($rust, '/inbox', smoke_like('https://blocked.test/users/dan', '12'), 'https://blocked.test/users/dan#main-key', $priv);
$check($status === 418, 'an unknown key on a blocked host is not fetched');
$erinKey = 'https://other.test/users/erin#main-key';
$redis->setEx(ap_key_neg_cache_shared_key($erinKey), 900, json_encode(['reason' => 'http_404', 'http' => 404, 'at' => time(), 'via' => 'rust']));
$neg = ap_key_neg_cache_get($erinKey);
$check(($neg['http'] ?? 0) === 404 && ap_fetch_actor_pubkey($erinKey) === null, 'PHP skips the fetch for a dead key Rust recorded');
$check(($json['body_sha256'] ?? '') === hash('sha256', smoke_like($bob, '3')) && str_contains((string) ($json['xff'] ?? ''), '203.0.113.7'), 'forward keeps body and client address');

$evil = 'https://blocked.test/users/eve';
ap_inbox_rust_key_mirror($evil . '#main-key', $pem);
[$status] = smoke_post($rust, '/inbox', smoke_like($evil, '4'), $evil . '#main-key', $priv);
$check($status === 418, 'blocked key host is forwarded, not spooled');

$mallory = 'https://remote.test/users/mallory';
$mismatched = smoke_like($mallory, '5');
[$status] = smoke_post($rust, '/inbox', $mismatched, $aliceKey, $priv);
$check($status === 202, 'verified signer who is not the actor is spooled for the drain to decide');

[$status] = smoke_post($rust, '/inbox', smoke_like($alice, '6'), $aliceKey, $priv, '/outbox');
$check($status === 418, 'bad signature is forwarded');

[$status] = smoke_post($rust, '/users/nobody_here/inbox', smoke_like($alice, '7'), $aliceKey, $priv);
$check($status === 418, 'personal inbox of an unknown user is forwarded (PHP answers 404)');

// An accepted relay forwards someone else's Announce: spooled and routed.
$relayKey = 'https://relay.test/actor#main-key';
ap_inbox_rust_key_mirror($relayKey, $pem);
$mirror = json_decode((string) $redis->get(ap_inbox_rust_key_mirror_key($relayKey)), true);
$check(($mirror['relay'] ?? null) === true && $redis->ttl(ap_inbox_rust_key_mirror_key($relayKey)) > 3600, 'relay keys are mirrored, marked, for a day');
$announce = json_encode(['id' => $alice . '#announces/8', 'type' => 'Announce', 'actor' => $alice, 'object' => 'https://vaak.test/users/ci_owner/statuses/8'], JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $announce, $relayKey, $priv);
$check($status === 202, 'relay-forwarded Announce is spooled (got ' . $status . ')');
$row = $db->query("SELECT * FROM ap_inbox_spool WHERE key_id = " . $db->quote($relayKey))->fetch(PDO::FETCH_ASSOC);
$out = is_array($row) ? ap_inbox_spool_process($row) : ['state' => 'missing'];
$check($out['state'] === 'done', 'spooled relay Announce routes through PHP (' . ($out['result'] ?? '') . ')');
$delete = json_encode(['id' => $alice . '#delete/9', 'type' => 'Delete', 'actor' => $alice, 'object' => $alice . '/statuses/9'], JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $delete, $relayKey, $priv);
$check($status === 202, 'relay-signed Delete for another actor is spooled too');
$announce2 = str_replace('announces/8', 'announces/10', $announce);
[$status] = smoke_post($rust, '/inbox', $announce2, $relayKey, $priv);
$check($status === 202, 'second relay Announce is spooled');
$db->exec("UPDATE ap_relays SET state = 'idle'");
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$late = $db->query("SELECT state, result FROM ap_inbox_spool WHERE body = " . $db->quote($announce2))->fetch(PDO::FETCH_ASSOC);
$check(($late['state'] ?? '') === 'dropped' && ($late['result'] ?? '') === 'actor_mismatch', 'the drain re-checks that the relay is still accepted');
// Neither is a forward PHP takes, and origin recovery finds nothing: dropped
// where PHP answered 401.
foreach (['mismatched Like' => $mismatched, 'relay-signed Delete' => $delete] as $label => $body) {
    $r = $db->query("SELECT state, result FROM ap_inbox_spool WHERE body = " . $db->quote($body))->fetch(PDO::FETCH_ASSOC);
    $check(($r['state'] ?? '') === 'dropped' && ($r['result'] ?? '') === 'actor_mismatch', "unrecoverable {$label} is dropped by the drain");
}

$spooled = (int) $db->query("SELECT count(*) FROM ap_inbox_spool WHERE key_id <> 'https://stale.test/users/x#main-key'")->fetchColumn();
$check($spooled === 6, 'only the six signed deliveries were spooled');
$stats = $redis->hGetAll('vaak:inbox_rust:stats:v1');
$check((int) ($stats['spooled'] ?? 0) === 4 && (int) ($stats['spooled_mismatch'] ?? 0) === 2 && (int) ($stats['fwd_key_not_public'] ?? 0) === 1
    && (int) ($stats['fwd_key_negative'] ?? 0) === 2 && (int) ($stats['fwd_blocked'] ?? 0) === 2 && !isset($stats['fwd_actor_mismatch']) && (int) ($stats['fwd_signature'] ?? 0) === 1 && (int) ($stats['fwd_unknown_user'] ?? 0) === 1, 'stats count each outcome ' . json_encode($stats));

// Cutover F3 shadow (the worker runs with VAAK_INBOX_ROUTE_SHADOW=1): each
// spooled Delete carries the result Rust predicts, and the drain agrees.
$db->prepare("INSERT INTO events (created_at, type, actor_id, object_id, action_taken) VALUES (?, 'Create', ?, ?, 'log')")
    ->execute([gmdate('c'), $alice, $alice . '/statuses/20']);
$deletes = [
    'local_status_delete' => ['id' => $alice . '#delete/20', 'type' => 'Delete', 'actor' => $alice,
        'object' => ['type' => 'Tombstone', 'id' => $alice . '/statuses/20']],
    'delete_noop' => ['id' => $alice . '#delete/21', 'type' => 'Delete', 'actor' => $alice, 'object' => $alice . '/statuses/21'],
    'delete_noop foreign' => ['id' => $alice . '#delete/22', 'type' => 'Delete', 'actor' => $alice, 'object' => 'https://other.test/notes/22'],
];
$redis->del('vaak:inbox_route_shadow:stats:v1');
foreach ($deletes as $label => $doc) {
    $body = json_encode($doc, JSON_UNESCAPED_SLASHES);
    [$status] = smoke_post($rust, '/inbox', $body, $aliceKey, $priv);
    $check($status === 202, "F3: {$label} Delete is spooled");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body))->fetchColumn();
    $check($predicted === explode(' ', $label)[0], "F3: Rust predicts {$label} (got " . var_export($predicted, true) . ')');
}
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
foreach ($deletes as $label => $doc) {
    $result = $db->query("SELECT result FROM ap_inbox_spool WHERE body = " . $db->quote(json_encode($doc, JSON_UNESCAPED_SLASHES)))->fetchColumn();
    $check($result === explode(' ', $label)[0], "F3: PHP routes {$label} the same (got " . var_export($result, true) . ')');
}
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree'] ?? 0) === 3 && !isset($shadow['disagree']), 'F3: the drain counts three agreements');
$likeShadow = (int) $db->query("SELECT count(*) FROM ap_inbox_route_shadow r JOIN ap_inbox_spool s ON s.id = r.spool_id WHERE s.activity_type <> 'Delete'")->fetchColumn();
$check($likeShadow === 0, 'F3: likes of remote posts get no prediction');

// Cutover F5 shadow: likes and boosts of local notes. Rust predicts the
// result and the notification row; PHP still writes it; the drain agrees.
$db->exec("INSERT INTO ap_users (username, email, password_hash, actor_key, actor_id, is_admin, created_at, updated_at)
           VALUES ('f5_owner', 'f5@vaak.test', 'unused', 'f5_owner', 'https://mkultra.monster/users/f5_owner', 0,
                   '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");
$f5 = (int) $db->query("SELECT id FROM ap_users WHERE username = 'f5_owner'")->fetchColumn();
$cmdrNote = 'https://mkultra.monster/users/cmdr_nova/notes/f5a';
$f5Note = 'https://mkultra.monster/users/f5_owner/notes/f5b';
$f5Private = 'https://mkultra.monster/users/f5_owner/notes/f5c';
$db->prepare("INSERT INTO outbox_notes (id, create_id, published, content, raw_create_json, visibility) VALUES (?, ?, ?, '', '{}', 'private')")
    ->execute([$f5Private, $f5Private . '/activity', gmdate('c')]);
$stable = static fn (string $target, string $kind): string => ap_mention_interaction_object_id($target, $alice, $kind);
$public = ['https://www.w3.org/ns/activitystreams#Public'];
$f5Cases = [
    // [label, inbox path, activity, predicted result]
    ['shared-inbox like of a cmdr_nova note', '/inbox',
        ['id' => $alice . '#likes/f5-1', 'type' => 'Like', 'actor' => $alice, 'object' => $cmdrNote],
        'local_observe 1 ' . $stable($cmdrNote, 'like')],
    ['personal-inbox like', '/users/f5_owner/inbox',
        ['id' => $alice . '#likes/f5-2', 'type' => 'Like', 'actor' => $alice, 'object' => $f5Note],
        "local_observe {$f5} " . $stable($f5Note, 'like')],
    ['emoji reaction after a like of the same note (once read as private)', '/users/f5_owner/inbox',
        ['id' => $alice . '#react/f5-3', 'type' => 'EmojiReact', 'actor' => $alice, 'object' => $f5Note, 'content' => ':blobcat:'],
        "local_observe {$f5} " . $stable($f5Note, 'like')],
    ['public boost addressed to its author', '/inbox',
        ['id' => $alice . '#boost/f5-4', 'type' => 'Announce', 'actor' => $alice, 'object' => $f5Note,
            'to' => $public, 'cc' => [$alice . '/followers', 'https://mkultra.monster/users/f5_owner']],
        "local_observe {$f5} " . $stable($f5Note, 'reblog')],
    ['shared-inbox like of another account\'s note', '/inbox',
        ['id' => $alice . '#likes/f5-5', 'type' => 'Like', 'actor' => $alice, 'object' => $f5Note . '/'],
        'local_observe 1'],
    // One boost delivered to two local inboxes: only the note's owner is
    // notified, and the shared-inbox copy must not count that row against
    // its own recipient.
    ['fan-in boost, owner\'s inbox', '/users/f5_owner/inbox',
        ['id' => $alice . '#boost/f5-8', 'type' => 'Announce', 'actor' => $alice, 'object' => $f5Note, 'to' => $public],
        "local_observe {$f5} " . $stable($f5Note, 'reblog')],
    ['fan-in boost, shared inbox', '/inbox',
        ['id' => $alice . '#boost/f5-8', 'type' => 'Announce', 'actor' => $alice, 'object' => $f5Note, 'to' => $public],
        'local_observe 1'],
    ['like of a private note', '/users/f5_owner/inbox',
        ['id' => $alice . '#likes/f5-6', 'type' => 'Like', 'actor' => $alice, 'object' => $f5Private],
        'local_private_interaction_skipped'],
];
$redis->del('vaak:inbox_route_shadow:stats:v1');
foreach ($f5Cases as [$label, $path, $doc, $want]) {
    $body = json_encode($doc, JSON_UNESCAPED_SLASHES);
    [$status] = smoke_post($rust, $path, $body, $aliceKey, $priv);
    $check($status === 202, "F5: {$label} is spooled (got {$status})");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body) . ' AND s.request_path = ' . $db->quote($path))->fetchColumn();
    $check($predicted === $want, "F5: Rust predicts the {$label} (got " . var_export($predicted, true) . ')');
}
// A wrong prediction must be caught: this one names a row PHP never writes.
$wrong = json_encode(['id' => $alice . '#likes/f5-7', 'type' => 'Like', 'actor' => $alice, 'object' => $cmdrNote . '7'], JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $wrong, $aliceKey, $priv);
$db->exec("UPDATE ap_inbox_route_shadow SET rust_result = 'local_observe 1 https://mkultra.monster/users/cmdr_nova/notes/none#like-000000000000'
           WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = " . $db->quote($wrong) . ")");
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
foreach ($f5Cases as [$label, $path, $doc, $want]) {
    $result = $db->query("SELECT result FROM ap_inbox_spool WHERE body = " . $db->quote(json_encode($doc, JSON_UNESCAPED_SLASHES))
        . ' AND request_path = ' . $db->quote($path))->fetchColumn();
    $check($result === explode(' ', $want)[0], "F5: PHP routes the {$label} the same (got " . var_export($result, true) . ')');
}
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree'] ?? 0) === count($f5Cases) && !isset($shadow['skipped']),
    'F5: the drain agrees on every result and notification row (' . json_encode($shadow) . ')');
$check((int) ($shadow['agree:local_observe+mention'] ?? 0) === 5, 'F5: five of them are notifications');
$check((int) ($shadow['disagree'] ?? 0) === 1 && (int) ($shadow['disagree:local_observe+mention'] ?? 0) === 1,
    'F5: a prediction naming a missing notification row is a disagreement');

// Cutover F6 shadow: follows of local accounts. Rust predicts the result
// and the owner; PHP still records the follow (the actor document comes from
// the Redis cache, the Accept delivery fails offline); the drain agrees.
$db->exec("INSERT INTO ap_users (username, email, password_hash, actor_key, actor_id, is_admin, created_at, updated_at)
           VALUES ('f6_private', 'f6@vaak.test', 'unused', 'f6_private', 'https://mkultra.monster/users/f6_private', 0,
                   '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");
$f6 = (int) $db->query("SELECT id FROM ap_users WHERE username = 'f6_private'")->fetchColumn();
$db->exec("INSERT INTO actor_profile (actor_key, name, summary, attachment_json, manually_approves, discoverable, updated_at)
           VALUES ('f6_private', 'F6', '', '[]', 1, 0, '2026-01-01T00:00:00Z')");
$aliceDoc = ['id' => $alice, 'type' => 'Person', 'inbox' => $alice . '/inbox', 'preferredUsername' => 'alice'];
$seedAlice = static function () use ($alice, $aliceDoc): void {
    foreach (ap_key_fetch_candidates($alice) as $url) {
        ap_redis_json_set('vaak:actor-doc:' . hash('sha256', rtrim($url, '/')), $aliceDoc, 300);
    }
};
$seedAlice();
$f6Cases = [
    // [label, inbox path, activity, predicted result or null (no prediction)]
    ['follow of an open account', '/inbox',
        ['id' => $alice . '#follows/f6-1', 'type' => 'Follow', 'actor' => $alice, 'object' => 'https://mkultra.monster/users/f5_owner'],
        "local_accept_followback {$f5}"],
    ['follow of a private account (one-element list)', '/users/f6_private/inbox',
        ['id' => $alice . '#follows/f6-2', 'type' => 'Follow', 'actor' => $alice, 'object' => ['https://mkultra.monster/users/f6_private/']],
        "local_follow_pending {$f6}"],
    ['follow of an unknown local account', '/inbox',
        ['id' => $alice . '#follows/f6-3', 'type' => 'Follow', 'actor' => $alice, 'object' => 'https://mkultra.monster/users/nobody_here'],
        null],
];
$redis->del('vaak:inbox_route_shadow:stats:v1');
foreach ($f6Cases as [$label, $path, $doc, $want]) {
    $body = json_encode($doc, JSON_UNESCAPED_SLASHES);
    [$status] = smoke_post($rust, $path, $body, $aliceKey, $priv);
    $check($status === 202, "F6: {$label} is spooled (got {$status})");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body))->fetchColumn();
    $check($predicted === ($want ?? false), "F6: Rust predicts the {$label} (got " . var_export($predicted, true) . ')');
}
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
foreach ($f6Cases as [$label, $path, $doc, $want]) {
    if ($want === null) {
        continue;
    }
    $result = $db->query("SELECT result FROM ap_inbox_spool WHERE body = " . $db->quote(json_encode($doc, JSON_UNESCAPED_SLASHES)))->fetchColumn();
    $check($result === explode(' ', $want)[0], "F6: PHP routes the {$label} the same (got " . var_export($result, true) . ')');
}
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree:local_accept_followback'] ?? 0) === 1 && (int) ($shadow['agree:local_follow_pending'] ?? 0) === 1
    && !isset($shadow['disagree']), 'F6: the drain agrees on the result and the follower/request row (' . json_encode($shadow) . ')');
// When PHP cannot fetch the follower, it is a disagreement the soak shows.
foreach (ap_key_fetch_candidates($alice) as $url) {
    $redis->del('vaak:actor-doc:' . hash('sha256', rtrim($url, '/')));
}
$db->prepare('DELETE FROM followers WHERE actor_id = ?')->execute([$alice]);
$failBody = json_encode(['id' => $alice . '#follows/f6-4', 'type' => 'Follow', 'actor' => $alice, 'object' => 'https://mkultra.monster/users/f5_owner'], JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $failBody, $aliceKey, $priv);
$redis->del('vaak:inbox_route_shadow:stats:v1');
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['disagree:local_accept_followback'] ?? 0) === 1,
    'F6: a follow PHP could not complete is a disagreement (' . json_encode($shadow) . ')');
$seedAlice();

// Cutover F7 shadow: Accept and Reject of what we sent. Rust predicts the
// branch PHP takes (quote, relay, outbound follow, ack, or none of them) and
// the row it writes; the drain agrees on each.
$f5Actor = 'https://mkultra.monster/users/f5_owner';
$db->exec("INSERT INTO ap_relays (inbox_url, state, follow_activity_id, created_at, updated_at)
           VALUES ('https://relay-f7.test/inbox', 'pending', 'https://mkultra.monster/relay-follows/f7', '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");
$relayId = (int) $db->query("SELECT id FROM ap_relays WHERE inbox_url = 'https://relay-f7.test/inbox'")->fetchColumn();
$carol = 'https://remote.test/users/carol';
$db->prepare("INSERT INTO following (owner_actor_id, actor_id, followed_at, host, follow_state, follow_activity_id, state_at)
              VALUES (?, ?, '2026-01-01T00:00:00Z', 'remote.test', 'pending', 'https://mkultra.monster/follows/f7-2', '2026-01-01T00:00:00Z')")
    ->execute([$f5Actor, $carol]);
$f7Cases = [
    // [label, activity, predicted result]
    ['Accept of our follow (embedded)',
        ['id' => $alice . '#accepts/f7-1', 'type' => 'Accept', 'actor' => $alice,
         'object' => ['id' => 'https://mkultra.monster/follows/f7-1', 'type' => 'Follow', 'actor' => $f5Actor, 'object' => $alice]],
        "follow_accepted {$f5Actor} {$alice}"],
    ['Reject of our follow by id (same host signer)',
        ['id' => $alice . '#rejects/f7-2', 'type' => 'Reject', 'actor' => $alice, 'object' => 'https://mkultra.monster/follows/f7-2/'],
        "follow_rejected {$f5Actor} {$carol}"],
    ['Accept of our relay follow',
        ['id' => $alice . '#accepts/f7-3', 'type' => 'Accept', 'actor' => $alice,
         'object' => ['id' => 'https://mkultra.monster/relay-follows/f7', 'type' => 'Follow', 'actor' => $f5Actor,
                      'object' => 'https://www.w3.org/ns/activitystreams#Public']],
        "relay_accepted {$relayId}"],
    ['Accept of a follow of us (ack)',
        ['id' => $alice . '#accepts/f7-4', 'type' => 'Accept', 'actor' => $alice,
         'object' => ['id' => $alice . '#follows/f7-4', 'type' => 'Follow', 'actor' => $alice, 'object' => $f5Actor]],
        'follow_accept_ack'],
    ['Reject of something unknown',
        ['id' => $alice . '#rejects/f7-5', 'type' => 'Reject', 'actor' => $alice, 'object' => 'https://remote.test/nothing/f7-5'],
        'response_none'],
    ['Accept of a quote request',
        ['id' => $alice . '#accepts/f7-6', 'type' => 'Accept', 'actor' => $alice,
         'object' => ['id' => $f5Actor . '/notes/f7-missing/quote', 'type' => 'QuoteRequest', 'actor' => $f5Actor,
                      'object' => $alice . '/notes/1', 'instrument' => $f5Actor . '/notes/f7-missing']],
        'quote'],
];
$redis->del('vaak:inbox_route_shadow:stats:v1');
foreach ($f7Cases as [$label, $doc, $want]) {
    $body = json_encode($doc, JSON_UNESCAPED_SLASHES);
    [$status] = smoke_post($rust, '/inbox', $body, $aliceKey, $priv);
    $check($status === 202, "F7: {$label} is spooled (got {$status})");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body))->fetchColumn();
    $check($predicted === $want, "F7: Rust predicts the {$label} (got " . var_export($predicted, true) . ')');
}
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree'] ?? 0) === count($f7Cases) && !isset($shadow['disagree']) && !isset($shadow['skipped']),
    'F7: the drain agrees on every Accept/Reject and the row it wrote (' . json_encode($shadow) . ')');
$state = $db->query("SELECT follow_state FROM following WHERE actor_id = " . $db->quote($carol))->fetchColumn();
$check($state === 'rejected', 'F7: PHP marked the rejected follow');
// A prediction naming the wrong row is caught.
$db->exec("UPDATE ap_relays SET state = 'pending' WHERE id = {$relayId}");
$again = json_encode(['id' => $alice . '#accepts/f7-7', 'type' => 'Reject', 'actor' => $alice, 'object' => 'https://mkultra.monster/relay-follows/f7'], JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $again, $aliceKey, $priv);
$db->exec("UPDATE ap_inbox_route_shadow SET rust_result = 'relay_rejected 999999'
           WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = " . $db->quote($again) . ")");
$redis->del('vaak:inbox_route_shadow:stats:v1');
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['disagree:relay_rejected'] ?? 0) === 1,
    'F7: a prediction naming a row PHP did not write is a disagreement (' . json_encode($shadow) . ')');

// Cutover F8 shadow: Creates. Rust predicts the generic tail's result for
// public firehose posts, public posts touching a local account and plain
// private notes; the drain agrees on the result and the events row.
$pub = 'https://www.w3.org/ns/activitystreams#Public';
$f8Cases = [
    // [label, activity, predicted result or null]
    ['public post', ['id' => $alice . '/statuses/f8-1/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
        'object' => ['id' => $alice . '/statuses/f8-1', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>hello <b>firehose</b></p><p>two &amp; three</p>',
                     'to' => [$pub], 'summary' => 'cw <i>here</i>', 'inReplyTo' => 'https://elsewhere.test/n/9/',
                     'attachment' => [], 'quote' => null, 'sensitive' => false, 'tag' => []]],
        'log'],
    ['public reply to a local account', ['id' => $alice . '/statuses/f8-2/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
        'cc' => ['https://mkultra.monster/users/f5_owner'],
        'object' => ['id' => $alice . '/statuses/f8-2', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>hi there</p>',
                     'to' => [$pub], 'cc' => ['https://mkultra.monster/users/f5_owner'],
                     'tag' => [['type' => 'Mention', 'href' => 'https://mkultra.monster/users/f5_owner', 'name' => '@f5_owner@mkultra.monster']]]],
        'local_observe'],
    ['followers-only post', ['id' => $alice . '/statuses/f8-3/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$alice . '/followers'],
        'object' => ['id' => $alice . '/statuses/f8-3', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>quiet</p>', 'to' => [$alice . '/followers']]],
        'private_firehose_skipped'],
    ['followers-only post with media', ['id' => $alice . '/statuses/f8-4/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$alice . '/followers'],
        'object' => ['id' => $alice . '/statuses/f8-4', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>pic</p>', 'to' => [$alice . '/followers'],
                     'attachment' => [['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://remote.test/a.png']]]],
        null],
    ['public post with media', ['id' => $alice . '/statuses/f8-8/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
        'object' => ['id' => $alice . '/statuses/f8-8', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>two files</p>', 'to' => [$pub],
                     'sensitive' => true, 'attachment' => [
                         ['type' => 'Document', 'mediaType' => 'image/jpeg', 'url' => 'https://files.remote.test/media/a.jpg', 'name' => 'alt'],
                         ['type' => 'Document', 'mediaType' => 'video/mp4', 'url' => 'https://files.remote.test/media/b.mp4', 'name' => null],
                     ]]],
        'log'],
    // Link card slice: PHP adds the card's URL to the summary.
    ['public post with a link card', ['id' => $alice . '/statuses/f8-10/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
        'object' => ['id' => $alice . '/statuses/f8-10', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>read this</p>', 'to' => [$pub],
                     'attachment' => [['type' => 'Link', 'mediaType' => 'text/html', 'href' => 'https://news.remote.test/story?a=1&b=2']]]],
        'log'],
    // Switch step 0: a post the first write switch leaves to PHP (emoji ingest).
    ['public post with custom emoji', ['id' => $alice . '/statuses/f8-9/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
        'object' => ['id' => $alice . '/statuses/f8-9', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>party :blob:</p>', 'to' => [$pub],
                     'tag' => [['type' => 'Emoji', 'name' => ':blob:', 'icon' => ['type' => 'Image', 'url' => 'https://files.remote.test/e/blob.png']]]]],
        'log'],
];
$f8Gate = ['public post' => 'ok', 'public post with media' => 'ok', 'public post with a link card' => 'ok', 'public post with custom emoji' => 'emoji'];
// A local post reaching another local inbox: ap_metrics_record keeps its
// own compose row instead of writing a local_observe one.
$composed = 'https://mkultra.monster/users/f6_private/notes/f8-local';
$db->prepare("INSERT INTO events (created_at, type, actor_id, object_id, target_actor, host, bytes, action_taken, spoiler_text, sensitive, visibility)
              VALUES ('2026-01-01T00:00:00Z', 'Create', 'https://mkultra.monster/users/f6_private', ?, NULL, 'mkultra.monster', 0, 'compose', '', 0, 'public')")
    ->execute([$composed]);
$f8Cases[] = ['local post already composed', ['id' => $composed . '/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
    'object' => ['id' => $composed, 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>mine</p>', 'to' => [$pub]]],
    'local_observe'];
$redis->del('vaak:inbox_route_shadow:stats:v1');
foreach ($f8Cases as [$label, $doc, $want]) {
    $body = json_encode($doc, JSON_UNESCAPED_SLASHES);
    [$status] = smoke_post($rust, '/inbox', $body, $aliceKey, $priv);
    $check($status === 202, "F8: {$label} is spooled (got {$status})");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body))->fetchColumn();
    $predictedResult = is_string($predicted) ? explode(' ', $predicted, 2)[0] : $predicted;
    $check($predictedResult === ($want ?? false), "F8: Rust predicts the {$label} (got " . var_export($predicted, true) . ')');
    if (in_array($want, ['log', 'local_observe'], true)) {
        $check(is_string($predicted) && is_array(json_decode(explode(' ', $predicted, 2)[1] ?? '', true)),
            "F8: Rust predicts the row fields of the {$label}");
    }
    if (isset($f8Gate[$label])) {
        $gate = json_decode(explode(' ', (string) $predicted, 2)[1] ?? '', true)['e'] ?? null;
        $check($gate === $f8Gate[$label], "F8: the switch gate for the {$label} is {$f8Gate[$label]} (got " . var_export($gate, true) . ')');
    }
}
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
foreach ($f8Cases as [$label, $doc, $want]) {
    if ($want === null) {
        continue;
    }
    $result = $db->query("SELECT result FROM ap_inbox_spool WHERE body = " . $db->quote(json_encode($doc, JSON_UNESCAPED_SLASHES)))->fetchColumn();
    $check($result === $want, "F8: PHP routes the {$label} the same (got " . var_export($result, true) . ')');
}
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree'] ?? 0) === 7 && !isset($shadow['disagree']) && !isset($shadow['skipped']),
    'F8: the drain agrees on every Create and its events row (' . json_encode($shadow) . ')');
// Slice 2: the stored summary, reply, CW, sensitive and visibility match
// (slice 3: and the media URLs of the post with files);
// the composed local post's row is not one Rust would write.
$check((int) ($shadow['fields_agree:create_log'] ?? 0) === 4
    && (int) ($shadow['fields_agree:create_local_observe'] ?? 0) === 1
    && (int) ($shadow['fields_skipped:create_local_observe'] ?? 0) === 1
    && !isset($shadow['fields_disagree:create_log']) && !isset($shadow['fields_disagree:create_local_observe']),
    'F8: the drain agrees on the events row fields (' . json_encode($shadow) . ')');
// Switch step 0: the two posts the switch would take, and what PHP stored for them.
$check((int) ($shadow['gate:create_ok'] ?? 0) === 3
    && (int) ($shadow['gate_ok:fields_agree'] ?? 0) === 3
    && (int) ($shadow['gate:create_emoji'] ?? 0) === 1
    && count(array_filter(array_keys($shadow), static fn ($k) => str_starts_with((string) $k, 'gate_ok:'))) === 1,
    'F8: the drain counts the switch gate (' . json_encode($shadow) . ')');
// A wrong field is caught and named.
$fieldsDoc = ['id' => $alice . '/statuses/f8-6/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
    'object' => ['id' => $alice . '/statuses/f8-6', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>fields</p>', 'to' => [$pub]]];
$fieldsBody = json_encode($fieldsDoc, JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $fieldsBody, $aliceKey, $priv);
$db->exec("UPDATE ap_inbox_route_shadow SET rust_result = 'log {\"s\":\"0000000000000000\",\"r\":null,\"cw\":null,\"sen\":false,\"v\":\"public\",\"m\":null}'
           WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = " . $db->quote($fieldsBody) . ")");
$redis->del('vaak:inbox_route_shadow:stats:v1');
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree:create_log'] ?? 0) === 1
    && (int) ($shadow['fields_disagree:create_log'] ?? 0) === 1
    && (int) ($shadow['fields_diff:create_summary'] ?? 0) === 1
    && !isset($shadow['fields_diff:create_visibility']),
    'F8: a wrong row field is a field disagreement (' . json_encode($shadow) . ')');
// A post edited by an Update before this delivery: the row is not the Create's
// own any more, so the fields are skipped, not counted as a disagreement.
$editedDoc = ['id' => $alice . '/statuses/f8-7/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
    'object' => ['id' => $alice . '/statuses/f8-7', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>edited later</p>', 'to' => [$pub]]];
$editedBody = json_encode($editedDoc, JSON_UNESCAPED_SLASHES);
$db->prepare("INSERT INTO events (created_at, type, actor_id, object_id, target_actor, host, bytes, action_taken, spoiler_text, sensitive, visibility)
              VALUES (now(), 'Update', ?, ?, NULL, 'remote.test', 0, 'log', '', 0, 'public')")
    ->execute([$alice, $alice . '/statuses/f8-7']);
[$status] = smoke_post($rust, '/inbox', $editedBody, $aliceKey, $priv);
$db->exec("UPDATE ap_inbox_route_shadow SET rust_result = 'log {\"s\":\"0000000000000000\",\"r\":null,\"cw\":null,\"sen\":false,\"v\":\"public\",\"m\":null}'
           WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = " . $db->quote($editedBody) . ")");
$redis->del('vaak:inbox_route_shadow:stats:v1');
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['agree:create_log'] ?? 0) === 1
    && (int) ($shadow['fields_skipped:create_log'] ?? 0) === 1
    && !isset($shadow['fields_disagree:create_log']),
    'F8: an edited post skips the field comparison (' . json_encode($shadow) . ')');
// A prediction PHP does not match is caught.
$wrongDoc = ['id' => $alice . '/statuses/f8-5/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
    'object' => ['id' => $alice . '/statuses/f8-5', 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>again</p>', 'to' => [$pub]]];
$wrong = json_encode($wrongDoc, JSON_UNESCAPED_SLASHES);
[$status] = smoke_post($rust, '/inbox', $wrong, $aliceKey, $priv);
$db->exec("UPDATE ap_inbox_route_shadow SET rust_result = 'private_firehose_skipped'
           WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = " . $db->quote($wrong) . ")");
$redis->del('vaak:inbox_route_shadow:stats:v1');
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['disagree:create_private_firehose_skipped'] ?? 0) === 1,
    'F8: a wrong Create prediction is a disagreement (' . json_encode($shadow) . ')');


// Cutover F8 relay shadow (the worker runs with VAAK_INBOX_ROUTE_RELAY_SHADOW=100):
// Rust refetches a relay-forwarded Create from its origin before spooling it.
// remote.test does not resolve, so Rust and PHP both drop it.
$db->exec("UPDATE ap_relays SET state = 'accepted' WHERE inbox_url = 'https://relay.test/inbox'");
$relayCreate = static fn (string $n): string => json_encode(['id' => $alice . '/statuses/' . $n . '/activity', 'type' => 'Create', 'actor' => $alice, 'to' => [$pub],
    'object' => ['id' => $alice . '/statuses/' . $n, 'type' => 'Note', 'attributedTo' => $alice, 'content' => '<p>relayed</p>', 'to' => [$pub]]], JSON_UNESCAPED_SLASHES);
$redis->del('vaak:inbox_route_shadow:stats:v1');
$before = (int) ($redis->hGet('vaak:inbox_rust:stats:v1', 'relay_shadow_refetch') ?: 0);
$relayed = [];
foreach (['r1' => null, 'r2' => 'origin log {"s":"0000000000000000","r":null,"cw":null,"sen":false,"v":"public","m":null,"e":"ok"}', 'r3' => 'origin unknown_timeout'] as $tag => $forced) {
    $body = $relayCreate('f8-' . $tag);
    [$status] = smoke_post($rust, '/inbox', $body, $relayKey, $priv);
    $check($status === 202, "relay shadow: relayed Create {$tag} is spooled (got {$status})");
    $predicted = $db->query("SELECT r.rust_result FROM ap_inbox_spool s JOIN ap_inbox_route_shadow r ON r.spool_id = s.id
                             WHERE s.body = " . $db->quote($body))->fetchColumn();
    $check($predicted === 'origin forward_dropped', "relay shadow: Rust finds no origin copy for {$tag} (got " . var_export($predicted, true) . ')');
    if ($forced !== null) {
        $db->prepare("UPDATE ap_inbox_route_shadow SET rust_result = ? WHERE spool_id = (SELECT id FROM ap_inbox_spool WHERE body = ?)")->execute([$forced, $body]);
    }
    $relayed[] = $body;
}
$check((int) $redis->hGet('vaak:inbox_rust:stats:v1', 'relay_shadow_refetch') === $before + 3, 'relay shadow: each refetch is counted');
// Earlier failed fetches opened remote.test's circuit; an open circuit makes
// PHP's miss say nothing about the fetch, so close it for the compare.
@unlink(ap_remote_fetch_circuit_path('remote.test'));
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
foreach ($relayed as $body) {
    $r = $db->query("SELECT state, result FROM ap_inbox_spool WHERE body = " . $db->quote($body))->fetch(PDO::FETCH_ASSOC);
    $check(($r['state'] ?? '') === 'dropped' && ($r['result'] ?? '') === 'forward_dropped', 'relay shadow: PHP drops the relayed Create it cannot refetch');
}
$shadow = $redis->hGetAll('vaak:inbox_route_shadow:stats:v1');
$check((int) ($shadow['origin_agree:create_forward_dropped'] ?? 0) === 1
    && (int) ($shadow['origin_disagree:create_log'] ?? 0) === 1
    && (int) ($shadow['origin_skipped:create_unknown_timeout'] ?? 0) === 1
    && (int) ($shadow['origin_gate:create_ok'] ?? 0) === 1
    && !isset($shadow['agree']) && !isset($shadow['disagree']) && !isset($shadow['skipped']),
    'relay shadow: the drain compares origin predictions apart (' . json_encode($shadow) . ')');

echo "inbox-rust-accept: {$n} checks passed\n";
