<?php
/**
 * Rust follow routing (cutover F6 switch) against Postgres, Redis and a worker
 * started with VAAK_INBOX_RUST_ACCEPT=1 VAAK_INBOX_ROUTE_FOLLOW=1.
 *
 * Like inbox-route-like-smoke.php: the follow of an open account runs once
 * through the worker and once through PHP (ap_inbox_spool_process) from two
 * followers whose names have the same length. The followers row, the events
 * row and the cache clears must end the same. Rust queues the Accept on
 * ap_fanout_delivery_queue (PHP sends it inline, which fails offline) and
 * hands the phone push to PHP. Every other shape stays spooled for the drain.
 */
declare(strict_types=1);

putenv('VAAK_INBOX_RUST_ACCEPT=1');
define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';

$rust = rtrim((string) getenv('VAAK_INBOX_RUST_URL'), '/');
if ($rust === '') {
    fwrite(STDERR, "inbox-route-follow: set VAAK_INBOX_RUST_URL\n");
    exit(2);
}
$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "inbox-route-follow: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

function rf_post(string $url, string $path, string $body, string $keyId, string $priv): int
{
    $date = gmdate('D, d M Y H:i:s') . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $signing = "(request-target): post {$path}\nhost: mkultra.monster\ndate: {$date}\ndigest: {$digest}";
    openssl_sign($signing, $sig, $priv, OPENSSL_ALGO_SHA256);
    $header = sprintf('keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="%s"', $keyId, base64_encode($sig));
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", [
            'Host: mkultra.monster', 'Date: ' . $date, 'Digest: ' . $digest, 'Signature: ' . $header,
            'Content-Type: application/activity+json', 'X-Forwarded-For: 203.0.113.13',
        ]),
        'content' => $body,
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    @file_get_contents($url . $path, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return $status;
}

$db = ap_db();
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($res, $priv);
$pem = openssl_pkey_get_details($res)['key'];
$redis = ap_redis_client();
$queue = ap_redis_client('queue');
$redis->del('vaak:inbox_rust:stats:v1');
$queue->del('vaak:queue:inbox_webpush', 'vaak:queue:fanout-delivery');

$follower = static fn(string $who): string => 'https://follow.test/users/' . $who;
$seedDoc = static function (string $who) use ($follower): void {
    $id = $follower($who);
    $doc = ['id' => $id, 'type' => 'Person', 'inbox' => $id . '/inbox', 'endpoints' => ['sharedInbox' => 'https://follow.test/inbox'],
        'preferredUsername' => $who];
    foreach (ap_key_fetch_candidates($id) as $url) {
        ap_redis_json_set('vaak:actor-doc:' . hash('sha256', rtrim($url, '/')), $doc, 300);
    }
};
foreach (['rust', 'phpx', 'mo', 'nodoc'] as $who) {
    ap_inbox_rust_key_mirror($follower($who) . '#main-key', $pem);
    if ($who !== 'nodoc') {
        $seedDoc($who);
    }
}

$account = static function (string $key, int $manual, int $back) use ($db): int {
    $id = (int) $db->query('SELECT id FROM ap_users WHERE username = ' . $db->quote($key))->fetchColumn();
    if ($id < 1) {
        $db->prepare("INSERT INTO ap_users (username, email, password_hash, actor_key, actor_id, is_admin, created_at, updated_at)
                      VALUES (?, ?, 'unused', ?, ?, 0, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')")
            ->execute([$key, $key . '@vaak.test', $key, 'https://mkultra.monster/users/' . $key]);
        $id = (int) $db->query('SELECT id FROM ap_users WHERE username = ' . $db->quote($key))->fetchColumn();
        $db->prepare("INSERT INTO actor_profile (actor_key, name, summary, attachment_json, manually_approves, auto_follow_back, discoverable, updated_at)
                      VALUES (?, ?, '', '[]', ?, ?, 0, '2026-01-01T00:00:00Z')")
            ->execute([$key, $key, $manual, $back]);
    }
    return $id;
};
$open = $account('follow_open', 0, 0);
$account('follow_locked', 1, 0);
$account('follow_backer', 0, 1);
$local = static fn(string $key): string => 'https://mkultra.monster/users/' . $key;
$beat = static fn() => $redis->set('vaak:fanout_delivery:rust_actions:v1', (string) time());
$beat();

$run = static function (string $side, string $who, string $path, string $body) use ($rust, $follower, $priv, $db, $check): array {
    $keyId = $follower($who) . '#main-key';
    if ($side === 'rust') {
        $check(rf_post($rust, $path, $body, $keyId, $priv) === 202, 'worker answers 202');
        $st = $db->prepare('SELECT state, result FROM ap_inbox_spool WHERE body = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$body]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [(string) ($row['state'] ?? ''), (string) ($row['result'] ?? '')];
    }
    $out = ap_inbox_spool_process(['id' => 0, 'client_ip' => '', 'key_id' => $keyId, 'request_path' => $path, 'body' => $body]);
    return [(string) $out['state'], (string) $out['result']];
};
$followDoc = static fn(string $who, string $target, string $tag): array =>
    ['id' => $follower($who) . '#follows/' . $tag, 'type' => 'Follow', 'actor' => $follower($who), 'object' => $target];

// The open account, through each side.
$out = [];
foreach (['rust' => 'rust', 'php' => 'phpx'] as $side => $who) {
    $body = json_encode($followDoc($who, $local('follow_open'), 'open'), JSON_UNESCAPED_SLASHES);
    $redis->set("vaak:notifications:v4:{$open}:smoke-{$side}", 'x');
    $epoch = (int) $redis->get("vaak:notifications:epoch:v1:{$open}");
    $unread = (int) $redis->get("vaak:notifications:unread-epoch:v1:{$open}");
    $pushes = (int) $queue->lLen('vaak:queue:inbox_webpush');
    [$state, $result] = $run($side, $who, '/users/follow_open/inbox', $body);
    $f = $db->prepare('SELECT owner_actor_id, actor_id, inbox, shared_inbox, username, host FROM followers WHERE actor_id = ?');
    $f->execute([$follower($who)]);
    $fr = $f->fetch(PDO::FETCH_ASSOC) ?: [];
    $e = $db->prepare("SELECT id, created_at, actor_id, object_id, target_actor, host, bytes, action_taken, summary, media_urls, in_reply_to, spoiler_text, sensitive, visibility
                       FROM events WHERE type = 'Follow' AND actor_id = ?");
    $e->execute([$follower($who)]);
    $er = $e->fetchAll(PDO::FETCH_ASSOC);
    $out[$side] = [
        'state' => $state, 'result' => $result, 'body' => $body,
        'followers' => $fr === [] ? [] : array_merge($fr, ['actor_id' => 'X', 'inbox' => str_replace($who, 'X', (string) $fr['inbox']), 'username' => 'X']),
        'events' => array_map(static fn($r) => array_merge($r, ['id' => 0, 'created_at' => 'T', 'actor_id' => 'X']), $er),
        'event_ids' => array_column($er, 'id'),
        'caches_gone' => (int) $redis->get("vaak:notifications:epoch:v1:{$open}") > $epoch
            && (int) $redis->get("vaak:notifications:unread-epoch:v1:{$open}") > $unread,
        'push_jobs' => (int) $queue->lLen('vaak:queue:inbox_webpush') - $pushes,
    ];
}
$dump = "\n" . json_encode($out, JSON_UNESCAPED_SLASHES);
$r = $out['rust'];
$p = $out['php'];
$check($r['state'] === 'done' && $r['result'] === 'local_accept_followback', "Rust routes the follow itself{$dump}");
$check($p['result'] === 'local_accept_followback', "PHP returns local_accept_followback{$dump}");
$check($r['followers'] !== [] && $r['followers'] == $p['followers'], "followers rows match{$dump}");
$check(count($r['events']) === 1 && $r['events'] == $p['events'], "events rows match{$dump}");
$check((int) $r['events'][0]['bytes'] === strlen($r['body']), 'the events row counts the body bytes');
$check($r['caches_gone'] && $p['caches_gone'], "both clear the account's notification caches{$dump}");
$check($r['push_jobs'] === 1 && $p['push_jobs'] === 0, "Rust hands the phone push to PHP{$dump}");
$job = json_decode((string) $queue->lIndex('vaak:queue:inbox_webpush', 0), true) ?: [];
$check(($job['type'] ?? '') === 'wake', 'Redis carries only a wake signal');
$notice = $db->prepare("SELECT p.push_type AS type,p.owner_user_id,p.actor_id AS actor,p.source_id AS event_id,m.object_id
    FROM ap_inbox_push p LEFT JOIN mentions m ON p.source_kind='mention' AND m.id=p.source_id
    WHERE p.spool_id=?");
$notice->execute([$job['spool_id']]);
$job = $notice->fetch(PDO::FETCH_ASSOC);
$check(($job['type'] ?? '') === 'follow' && (int) ($job['owner_user_id'] ?? 0) === $open
    && (string) ($job['event_id'] ?? '') === (string) $r['event_ids'][0], 'the push job names the follow event and its owner');

$q = $db->prepare('SELECT activity_key, inbox_url, activity_json, key_id, priv_path, status, priority FROM ap_fanout_delivery_queue WHERE inbox_url = ?');
$q->execute([$follower('rust') . '/inbox']);
$rows = $q->fetchAll(PDO::FETCH_ASSOC);
$check(count($rows) === 1, 'one Accept is queued for the follower ' . json_encode($rows));
$acc = json_decode((string) $rows[0]['activity_json'], true) ?: [];
$check($rows[0]['status'] === 'pending' && (int) $rows[0]['priority'] === 3
    && $rows[0]['key_id'] === $local('follow_open') . '#main-key' && str_ends_with((string) $rows[0]['priv_path'], '/follow_open_private.pem'),
    'the Accept is signed as the followed account at action priority');
$check(($acc['type'] ?? '') === 'Accept' && ($acc['actor'] ?? '') === $local('follow_open') && $rows[0]['activity_key'] === ($acc['id'] ?? '')
    && str_starts_with((string) ($acc['id'] ?? ''), $local('follow_open') . '/accepts/')
    && ($acc['object'] ?? null) == ['id' => $follower('rust') . '#follows/open', 'type' => 'Follow', 'actor' => $follower('rust'), 'object' => $local('follow_open')]
    && ($acc['to'] ?? null) === [$follower('rust')], 'the Accept has PHP\'s shape ' . json_encode($acc));
$check((string) $queue->lIndex('vaak:queue:fanout-delivery', 0) === (string) ($acc['id'] ?? ''), 'the delivery loop is woken');

// Shapes Rust leaves to PHP: spooled for the drain, with the shadow prediction.
$deferred = [
    'repeat' => ['rust', $followDoc('rust', $local('follow_open'), 'again')],
    'manual' => ['mo', $followDoc('mo', $local('follow_locked'), 'locked')],
    'follow_back' => ['mo', $followDoc('mo', $local('follow_backer'), 'back')],
    'actor_doc' => ['nodoc', $followDoc('nodoc', $local('follow_open'), 'nodoc')],
];
foreach ($deferred as $why => [$who, $doc]) {
    [$state] = $run('rust', $who, '/inbox', json_encode($doc, JSON_UNESCAPED_SLASHES));
    $check($state === 'pending', "{$why}: left to the PHP drain (state={$state})");
}
$redis->del('vaak:fanout_delivery:rust_actions:v1');
[$state] = $run('rust', 'mo', '/inbox', json_encode($followDoc('mo', $local('follow_open'), 'nobeat'), JSON_UNESCAPED_SLASHES));
$check($state === 'pending', "delivery_off: left to the PHP drain without a delivery heartbeat (state={$state})");
$beat();

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/inbox-spool-drain.php') . ' --once 2>&1';
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $cmd);
$check((int) $queue->lLen('vaak:queue:inbox_webpush') === 0, 'the drain sends every queued push');

$stats = $redis->hGetAll('vaak:inbox_rust:stats:v1');
$want = ['routed_local_accept_followback' => 1, 'route_defer_repeat' => 1, 'route_defer_manual' => 1, 'route_defer_follow_back' => 1,
    'route_defer_actor_doc' => 1, 'route_defer_delivery_off' => 1];
$ok = true;
foreach ($want as $field => $count) {
    $ok = $ok && (int) ($stats[$field] ?? 0) === $count;
}
$check($ok, 'stats count what Rust routed and deferred ' . json_encode($stats));

echo "inbox-route-follow: {$n} checks passed\n";
