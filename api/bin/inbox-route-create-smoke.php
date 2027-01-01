<?php
/**
 * Rust Create routing (Create switch step 1) against Postgres, Redis and a
 * worker started with VAAK_INBOX_RUST_ACCEPT=1 VAAK_INBOX_ROUTE_CREATE=1.
 *
 * Like inbox-route-boost-smoke.php: each case runs once through the worker
 * and once through PHP (ap_inbox_spool_process) with fresh ids. The events
 * row and the timeline fan-out jobs must end the same; after the drain runs
 * the queued post jobs, the search document and the quote targets must match
 * too. Shapes the gate leaves to PHP stay pending for the drain.
 */
declare(strict_types=1);

putenv('VAAK_INBOX_RUST_ACCEPT=1');
define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-search-fts.php';

$rust = rtrim((string) getenv('VAAK_INBOX_RUST_URL'), '/');
if ($rust === '') {
    fwrite(STDERR, "inbox-route-create: set VAAK_INBOX_RUST_URL\n");
    exit(2);
}
$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "inbox-route-create: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

function rc_post(string $url, string $path, string $body, string $keyId, string $priv): int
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

$author = 'https://create.test/users/kit';
ap_inbox_rust_key_mirror($author . '#main-key', $pem);
$redis = ap_redis_client();
$queue = ap_redis_client('queue');
$redis->del('vaak:inbox_rust:stats:v1');
$queue->del('vaak:queue:timeline_fanout', 'vaak:queue:inbox_create_post');
$public = 'https://www.w3.org/ns/activitystreams#Public';

$run = static function (string $side, string $body) use ($rust, $author, $priv, $db, $check): array {
    $keyId = $author . '#main-key';
    if ($side === 'rust') {
        $check(rc_post($rust, '/inbox', $body, $keyId, $priv) === 202, 'worker answers 202');
        $st = $db->prepare('SELECT state, result FROM ap_inbox_spool WHERE body = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$body]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [(string) ($row['state'] ?? ''), (string) ($row['result'] ?? '')];
    }
    $out = ap_inbox_spool_process(['id' => 0, 'client_ip' => '', 'key_id' => $keyId, 'request_path' => '/inbox', 'body' => $body]);
    return [(string) $out['state'], (string) $out['result']];
};
$strip = static fn(?string $v, string $side): ?string => $v === null ? null : str_replace($side, 'SIDE', $v);
$events = static function (string $objectId, string $side) use ($db, $strip): array {
    $st = $db->prepare("SELECT id, created_at, actor_id, object_id, target_actor, host, action_taken, summary, media_urls, in_reply_to,
                               spoiler_text, sensitive, visibility FROM events WHERE type = 'Create' AND object_id = ? ORDER BY id");
    $st->execute([$objectId]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $ev['created_ok'] = (bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', (string) $ev['created_at']);
        unset($ev['created_at']);
        foreach (['object_id', 'summary', 'media_urls', 'in_reply_to'] as $k) {
            $ev[$k] = $strip($ev[$k] !== null ? (string) $ev[$k] : null, $side);
        }
        $ev['sensitive'] = (int) $ev['sensitive'];
        $rows[] = $ev;
    }
    return $rows;
};
$searchDoc = static function (array $eventRows, string $side) use ($db, $strip): ?string {
    if ($eventRows === []) {
        return null;
    }
    $st = $db->prepare("SELECT body FROM ap_search_docs WHERE source = 'event' AND source_pk = ?");
    $st->execute([(int) $eventRows[0]['id']]);
    $b = $st->fetchColumn();
    return is_string($b) ? $strip($b, $side) : null;
};
$quoteTargets = static function (array $eventRows, string $side) use ($db, $strip): array {
    if ($eventRows === []) {
        return [];
    }
    $st = $db->prepare('SELECT quote_target FROM event_quote_targets WHERE event_id = ? ORDER BY quote_target');
    $st->execute([(int) $eventRows[0]['id']]);
    return array_map(static fn($t) => $strip((string) $t, $side), $st->fetchAll(PDO::FETCH_COLUMN));
};
$fanout = static function (int $before) use ($queue): array {
    $len = (int) $queue->lLen('vaak:queue:timeline_fanout');
    $jobs = [];
    foreach (array_slice($queue->lRange('vaak:queue:timeline_fanout', 0, -1) ?: [], 0, max(0, $len - $before)) as $raw) {
        $j = json_decode((string) $raw, true) ?: [];
        $ok = ctype_digit((string) ($j['id'] ?? '')) && (int) ($j['ts'] ?? 0) > 0;
        unset($j['id'], $j['ts']);
        $j['ids_ok'] = $ok;
        ksort($j);
        $jobs[] = $j;
    }
    usort($jobs, static fn($a, $b) => strcmp((string) $a['op'], (string) $b['op']));
    return $jobs;
};
$drain = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/inbox-spool-drain.php') . ' --once 2>&1';

$cases = [
    // [label, object fields, activity to/cc]
    ['public text post', ['content' => '<p>hello <b>world</b></p><p>two &amp; three</p>', 'attachment' => [], 'quote' => null, 'tag' => []],
        ['to' => [$public], 'cc' => [$author . '/followers']]],
    ['public post with a CW, a reply and media', ['content' => '<p>look at this</p>', 'summary' => 'spoilers <i>ahead</i>',
        'inReplyTo' => 'https://elsewhere.test/notes/9/', 'sensitive' => false, 'attachment' => [
            ['type' => 'Document', 'mediaType' => 'image/jpeg', 'url' => 'https://files.create.test/m/SIDE-a.jpg', 'name' => 'alt'],
            ['type' => 'Document', 'mediaType' => 'video/mp4', 'url' => 'https://files.create.test/m/SIDE-b.mp4'],
        ]], ['to' => [$public]]],
    ['unlisted post linking a status', ['content' => '<p>see https://other.test/@pal/112233 and https://youtu.be/x</p>'],
        ['to' => [$author . '/followers'], 'cc' => [$public]]],
];
foreach ($cases as $i => [$label, $fields, $aud]) {
    $out = [];
    foreach (['rust', 'php'] as $side) {
        $note = $author . '/statuses/' . $side . '-' . $i;
        $obj = ['id' => $note, 'type' => 'Note', 'attributedTo' => $author];
        foreach ($fields as $k => $v) {
            $obj[$k] = is_string($v) ? str_replace('SIDE', $side, $v) : json_decode(str_replace('SIDE', $side, json_encode($v, JSON_UNESCAPED_SLASHES)), true);
        }
        $obj = array_merge($obj, $aud);
        $body = json_encode(array_merge(['id' => $note . '/activity', 'type' => 'Create', 'actor' => $author, 'object' => $obj], $aud), JSON_UNESCAPED_SLASHES);
        $jobsBefore = (int) $queue->lLen('vaak:queue:timeline_fanout');
        $postJobs = (int) $queue->lLen('vaak:queue:inbox_create_post');
        [$state, $result] = $run($side, $body);
        $out[$side] = [
            'state' => $state,
            'result' => $result,
            'fanout' => $fanout($jobsBefore),
            'post_jobs' => (int) $queue->lLen('vaak:queue:inbox_create_post') - $postJobs,
            'note' => $note,
        ];
    }
    // The drain runs the PHP half (search index, quote targets) Rust queued.
    shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $drain);
    foreach (['rust', 'php'] as $side) {
        $rows = $events($out[$side]['note'], $side);
        $out[$side]['search'] = $searchDoc($rows, $side);
        $out[$side]['quotes'] = $quoteTargets($rows, $side);
        foreach ($rows as &$r) {
            unset($r['id']);
        }
        unset($r);
        $out[$side]['events'] = $rows;
        unset($out[$side]['note']);
    }
    $dump = "\n" . json_encode($out, JSON_UNESCAPED_SLASHES);
    [$r, $p] = [$out['rust'], $out['php']];
    $check($r['state'] === 'done' && $r['result'] === 'log', "{$label}: Rust routes it itself{$dump}");
    $check($p['result'] === 'log', "{$label}: PHP logs it too{$dump}");
    $check(count($r['events']) === 1 && $r['events'] == $p['events'] && $r['events'][0]['created_ok'], "{$label}: events rows match{$dump}");
    $check($r['fanout'] == $p['fanout'] && in_array('home_followers', array_column($r['fanout'], 'op'), true)
        && !in_array(false, array_column($r['fanout'], 'ids_ok'), true), "{$label}: timeline fan-out jobs match{$dump}");
    $check($r['post_jobs'] === 1 && $p['post_jobs'] === 0, "{$label}: Rust hands search and quotes to PHP{$dump}");
    $check($r['search'] !== null && $r['search'] === $p['search'], "{$label}: search documents match{$dump}");
    $check($r['quotes'] === $p['quotes'], "{$label}: quote targets match{$dump}");
}
$check($out['rust']['quotes'] === ['https://other.test/@pal/112233'], 'the linked status is a quote target');
$check((int) $queue->lLen('vaak:queue:inbox_create_post') === 0, 'the drain runs every queued post job');

// A second copy of a post Rust already stored goes to PHP, which keeps one row.
$again = $author . '/statuses/rust-0';
$againBody = json_encode(['id' => $again . '/activity-2', 'type' => 'Create', 'actor' => $author, 'to' => [$public],
    'object' => ['id' => $again, 'type' => 'Note', 'attributedTo' => $author, 'content' => '<p>hello again</p>', 'to' => [$public]]], JSON_UNESCAPED_SLASHES);
[$state] = $run('rust', $againBody);
$check($state === 'pending', "existing row: left to the PHP drain (state={$state})");
shell_exec('VAAK_FPM_POOL_CONF=/nonexistent ' . $drain);
$check(count($events($again, 'rust')) === 1, 'existing row: still one Create row');

// Shapes the gate leaves to PHP: spooled for the drain.
$deferred = [
    'emoji' => ['content' => '<p>party :blob:</p>', 'tag' => [['type' => 'Emoji', 'name' => ':blob:',
        'icon' => ['type' => 'Image', 'url' => 'https://files.create.test/e/blob.png']]]],
    'bsky_link' => ['content' => '<p>bridged</p>', 'url' => [['type' => 'Link', 'href' => 'at://did:plc:abc/app.bsky.feed.post/1']]],
    'local_ref' => ['content' => '<p>read https://mkultra.monster/blog/x</p>'],
    'not_log' => ['content' => '<p>hi @cmdr_nova</p>', 'tag' => [['type' => 'Mention', 'href' => LOCAL_ACTOR, 'name' => '@cmdr_nova@mkultra.monster']]],
    'object_host' => null,
    // Link card slice: stored only with VAAK_INBOX_ROUTE_CREATE_LINKS=1.
    'link_card' => ['content' => '<p>read</p>', 'attachment' => [['type' => 'Link', 'href' => 'https://news.create.test/story']]],
];
foreach ($deferred as $why => $fields) {
    $note = $why === 'object_host' ? 'https://elsewhere.test/notes/' . $why : $author . '/statuses/deferred-' . $why;
    $obj = array_merge(['id' => $note, 'type' => 'Note', 'attributedTo' => $author, 'content' => '<p>x</p>', 'to' => [$public]], $fields ?? []);
    $body = json_encode(['id' => $author . '/statuses/deferred-' . $why . '/activity', 'type' => 'Create', 'actor' => $author,
        'to' => [$public], 'object' => $obj], JSON_UNESCAPED_SLASHES);
    [$state] = $run('rust', $body);
    $check($state === 'pending', "{$why}: left to the PHP drain (state={$state})");
}

$stats = $redis->hGetAll('vaak:inbox_rust:stats:v1');
$check((int) ($stats['routed_create_log'] ?? 0) === 3 && (int) ($stats['route_defer_create_existing_row'] ?? 0) === 1
    && (int) ($stats['route_defer_create_emoji'] ?? 0) === 1 && (int) ($stats['route_defer_create_bsky_link'] ?? 0) === 1
    && (int) ($stats['route_defer_create_local_ref'] ?? 0) === 1 && (int) ($stats['route_defer_create_not_log'] ?? 0) === 1
    && (int) ($stats['route_defer_create_object_host'] ?? 0) === 1 && (int) ($stats['route_defer_create_link_card'] ?? 0) === 1,
    'stats count what Rust routed and deferred ' . json_encode($stats));


// Relay switch (VAAK_INBOX_ROUTE_CREATE_RELAYED=1): a relay-forwarded Create
// is stored only from Rust's own origin copy. create.test does not resolve,
// so there is no copy and the delivery stays PHP's; a relay that is no
// longer accepted is left to PHP before any fetch.
$db->exec("INSERT INTO ap_relays (inbox_url, state, created_at, updated_at) VALUES ('https://relay.create.test/inbox', 'accepted', '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')");
$relayKey = 'https://relay.create.test/actor#main-key';
// Mirrored as a relay key directly: PHP memoizes the relay list for 30 s.
$redis->setEx(ap_inbox_rust_key_mirror_key($relayKey), 3600, json_encode(['pem' => $pem, 'owner' => null, 'relay' => true], JSON_UNESCAPED_SLASHES));
$relayBody = static fn (string $tag): string => json_encode(['id' => $author . '/statuses/relayed-' . $tag . '/activity', 'type' => 'Create', 'actor' => $author,
    'to' => [$public], 'object' => ['id' => $author . '/statuses/relayed-' . $tag, 'type' => 'Note', 'attributedTo' => $author,
    'content' => '<p>relayed</p>', 'to' => [$public]]], JSON_UNESCAPED_SLASHES);
foreach (['no_copy' => 'accepted', 'not_accepted' => 'idle'] as $tag => $relayState) {
    $db->exec("UPDATE ap_relays SET state = " . $db->quote($relayState) . " WHERE inbox_url = 'https://relay.create.test/inbox'");
    $body = $relayBody($tag);
    $check(rc_post($rust, '/inbox', $body, $relayKey, $priv) === 202, "relayed {$tag}: worker answers 202");
    $st = $db->prepare('SELECT state FROM ap_inbox_spool WHERE body = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$body]);
    $check($st->fetchColumn() === 'pending', "relayed {$tag}: left to the PHP drain");
    $check(count($events($author . '/statuses/relayed-' . $tag, 'rust')) === 0, "relayed {$tag}: Rust stores no row");
}
$stats = $redis->hGetAll('vaak:inbox_rust:stats:v1');
$check((int) ($stats['route_defer_relay_create_no_copy'] ?? 0) === 1 && (int) ($stats['route_defer_relay_create_not_accepted'] ?? 0) === 1
    && !isset($stats['routed_create_relayed']) && (int) ($stats['routed_create_log'] ?? 0) === 3,
    'stats count the relayed deferrals ' . json_encode($stats));

echo "inbox-route-create: {$n} checks passed\n";
