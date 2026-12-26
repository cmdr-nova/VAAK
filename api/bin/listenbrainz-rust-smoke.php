<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/ap-listenbrainz.php';
if (function_exists('ap_listenbrainz_poll')) throw new RuntimeException('Web library loaded worker');
require_once dirname(__DIR__) . '/ap-listenbrainz-poll.php';
$bin = getenv('VAAK_WORKER_BIN');
if (!$bin || !is_executable($bin)) throw new RuntimeException('Set VAAK_WORKER_BIN to the compiled worker');
$now = 1800000000;
$song = ['track_metadata' => ['track_name' => "Écho\t🌸", 'artist_name' => 'A'], 'listened_at' => $now - 3600];
$response = static fn ($status, $listens = [], $reset = 0) => [
    'status' => $status, 'json' => ['payload' => ['listens' => $listens]], 'reset_in' => $reset, 'error' => '',
];
$idle = $response(200);
$active = $response(200, [$song]);
$cases = [
    [[], [$active]],
    [[], [$idle, $active]],
    [[], [$idle, $idle]],
    [['last_listened_at' => $now-25], [$response(200, [['track_metadata' => []]]), $idle]],
    [['lb_username' => ''], []],
    [[], [$response(404)]],
    [['failures' => 2], [$response(500)]],
    [['failures' => 10], [$idle, $response(503)]],
    [[], [array_replace($idle, ['json' => null])]],
    [[], [$idle, array_replace($idle, ['status' => 0, 'error' => 'timeout'])]],
];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
foreach ([[], [$response(429)], [$idle, $response(429, [], 12)], [$idle, $response(429, [], 300)]] as $limit) {
    $batch = $limit ? [[[], $limit], ...$cases] : $cases;
    $rows = $expected = $calls = $answers = [];
    foreach ($batch as $i => [$params, $responses]) {
        $row = $params + ['owner_user_id'=>$i+1,'lb_username'=>"User $i",'failures'=>0,'last_listened_at'=>0];
        $rows[] = $row;
        if ($limit && $i > 0) continue;
        array_push($answers, ...$responses);
        $get = static function ($path) use (&$calls, &$responses) {
            $calls[] = $path;
            return array_shift($responses);
        };
        $expected[$i+1] = ap_listenbrainz_poll($row, $now, $get, static fn () => null);
    }
    $actual = $paths = [];
    $fetch = static function ($path) use (&$answers, &$paths) {
        $paths[] = $path;
        return array_shift($answers);
    };
    $store = static function ($row, $result) use (&$actual) { $actual[$row['owner_user_id']] = $result; };
    $stats = ap_listenbrainz_rust_batch($rows, $fetch, $store, static fn () => $now);
    $check(($stats['polled'] ?? 0) === count($expected), 'batch length or rate limit');
    $check($paths === $calls && !$answers, 'request order');
    foreach ($expected as $owner => $result) {
        $got = $actual[$owner];
        ksort($got['update']);
        ksort($result['update']);
        $check($got['update'] === $result['update'] && $got['rate_limited'] === $result['rate_limited'], "owner $owner");
    }
}
$never = static function () { throw new RuntimeException('unexpected effect'); };
putenv('VAAK_RUST_LISTENBRAINZ=0');
$check(ap_listenbrainz_rust_batch($rows, $never, $never, $never) === null, 'opt out');
putenv('VAAK_RUST_LISTENBRAINZ=1');
putenv('VAAK_WORKER_BIN=/usr/bin/false');
$check(ap_listenbrainz_rust_batch($rows, $never, $never, $never) === null, 'old binary');
putenv('VAAK_WORKER_BIN=' . $bin);
if ($dsn = getenv('LISTENBRAINZ_TEST_PG_DSN')) {
    $db = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TEMP TABLE ap_listenbrainz_links(owner_user_id bigint primary key, lb_username text, playing_track text, playing_artist text, playing_release text, playing_cover text, fetched_at bigint, next_fetch_at bigint, failures integer, last_error text, updated_at text)");
    $db->exec("INSERT INTO ap_listenbrainz_links VALUES (1,'User 0'),(2,'renamed')");
    $save = static function ($row, $result) use ($db) {
        ap_listenbrainz_store_poll($db, $row['owner_user_id'], $row['lb_username'], $result['update']);
    };
    $result = ap_listenbrainz_rust_batch(array_slice($rows, 0, 2), static fn () => $active, $save, static fn () => $now);
    $check($result['polled'] === 2, 'postgres batch');
    $check($db->query('SELECT playing_track FROM ap_listenbrainz_links WHERE owner_user_id=1')->fetchColumn() === 'Écho 🌸', 'stored');
    $check($db->query('SELECT playing_track FROM ap_listenbrainz_links WHERE owner_user_id=2')->fetchColumn() === null, 'rename race');
}
echo "ListenBrainz Rust PASS ($checks checks)\n";
