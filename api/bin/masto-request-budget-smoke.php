#!/usr/bin/env php
<?php
/**
 * Mastodon API request budget (api/ap-masto-request.php + the deadline in
 * api/ap-net-guard.php): route templates, GET-only budget, clamp/refuse at
 * the end of the budget, failure caches skip deadline cuts, counters merge.
 * With a reachable Redis it also runs the counter script once.
 */
declare(strict_types=1);

$api = dirname(__DIR__);
require_once $api . '/ap-masto-request.php';
require_once __DIR__ . '/masto-route-stats-reference.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

// Route templates.
$cases = [
    '/api/v1/statuses/112233445566778899/context' => '/api/v1/statuses/:id/context',
    '/api/v1/accounts/42/statuses' => '/api/v1/accounts/:id/statuses',
    '/api/v1/accounts/lookup' => '/api/v1/accounts/lookup',
    '/api/v1/timelines/tag/caturday' => '/api/v1/timelines/tag/:name',
    '/api/v1/tags/caturday/follow' => '/api/v1/tags/:name/follow',
    '/api/v2/notifications/abcdefghijklmnopqrstuvwxyz/accounts' => '/api/v2/notifications/:id/accounts',
    '/api/v2/search' => '/api/v2/search',
    '/api/v1/statuses/9/quotes' => '/api/v1/statuses/:id/quotes',
];
foreach ($cases as $in => $want) {
    check(ap_masto_route_template($in) === $want, "template {$in} -> " . ap_masto_route_template($in));
}
check(strlen(ap_masto_route_template('/api/v1/' . str_repeat('a/', 200))) <= 120, 'template length cap');

// Budget: GETs only, streaming never, env override and off switch.
putenv('VAAK_MASTO_DEADLINE_MS');
check(ap_masto_deadline_budget_ms('GET', '/api/v2/search') === 8000, 'default GET budget');
check(ap_masto_deadline_budget_ms('POST', '/api/v1/statuses') === 0, 'POST has no budget');
check(ap_masto_deadline_budget_ms('GET', '/api/v1/streaming/user') === 0, 'streaming has no budget');
putenv('VAAK_MASTO_DEADLINE_MS=3000');
check(ap_masto_deadline_budget_ms('GET', '/api/v1/statuses/1/context') === 3000, 'budget from env');
putenv('VAAK_MASTO_DEADLINE_MS=0');
check(ap_masto_deadline_budget_ms('GET', '/api/v2/search') === 0, 'budget off');
putenv('VAAK_MASTO_DEADLINE_MS');

// No deadline: handle untouched, nothing cut.
$ch = curl_init();
ap_req_deadline_start(0);
check(ap_req_deadline_left_ms() === null, 'no deadline -> null left');
check(ap_req_deadline_clamp($ch) === true, 'no deadline -> clamp ok');
check(!ap_req_deadline_was_cut(), 'no deadline -> not cut');

// Plenty of time: allowed, not cut.
ap_req_deadline_start(60000);
check(ap_req_deadline_clamp($ch) === true, 'long budget -> ok');
check(!ap_req_deadline_was_cut(), 'long budget -> not cut');

// Inside the end window: allowed, but marked cut (timeout shortened).
ap_req_deadline_start(3000);
check(ap_req_deadline_clamp($ch) === true, 'end window -> still fetches');
check(ap_req_deadline_was_cut(), 'end window -> cut');

// Out of time: refused before DNS, with a clear refusal.
ap_req_deadline_start(1);
usleep(5000);
check(ap_req_deadline_clamp($ch) === false, 'exhausted -> clamp refuses');
check(ap_net_curl_pin($ch, 'https://example.invalid/x') === false, 'exhausted -> pin refuses');
check(ap_net_last_refusal() === 'request deadline reached', 'refusal reason: ' . ap_net_last_refusal());
$GLOBALS['ap_net_last_refusal'] = '';
check(ap_net_curl_exec($ch, 'https://example.invalid/x') === false, 'exhausted -> exec refuses');
check(ap_net_last_refusal() === 'request deadline reached', 'exec keeps deadline reason: ' . ap_net_last_refusal());
ap_req_deadline_start(0);

// Failure caches return early when the deadline cut a fetch.
$guard = "if (function_exists('ap_req_deadline_was_cut') && ap_req_deadline_was_cut()) {";
$guarded = [
    'ap-inbox.php' => ['ap_webfinger_note_failure', 'ap_remote_fetch_circuit_failure'],
    'ap-redis.php' => ['ap_provider_circuit_failure'],
    'ap-db.php' => ['ap_remote_actor_icon_miss_set'],
];
foreach ($guarded as $file => $fns) {
    $src = (string) file_get_contents($api . '/' . $file);
    foreach ($fns as $fn) {
        $at = strpos($src, 'function ' . $fn . '(');
        check($at !== false, "{$fn} exists");
        $body = substr($src, (int) $at, 600);
        check(str_contains($body, $guard), "{$fn} skips deadline cuts");
    }
}

// The catch-all and final 404 count the route as unknown.
$masto = (string) file_get_contents($api . '/ap-mastodon.php');
check(substr_count($masto, 'ap_masto_note_unknown_route();') >= 2, 'unknown routes counted');
check(str_contains($masto, 'ap_masto_request_begin($method, $path);'), 'dispatch starts the budget');

// Merge of daily hashes.
$rows = ap_masto_route_stats_merge([
    'd1' => ['GET /api/v2/search|n' => '3', 'GET /api/v2/search|ms' => '9000', 'GET /api/v2/search|max' => '6000', 'GET /api/v2/search|slow' => '2', 'junk' => '1'],
    'd2' => ['GET /api/v2/search|n' => '1', 'GET /api/v2/search|ms' => '100', 'GET /api/v2/search|max' => '100', 'GET /api/v1/x|unknown' => '4', 'GET /api/v1/x|bad' => '9'],
]);
check($rows['GET /api/v2/search']['n'] === 4, 'merge sums n');
check($rows['GET /api/v2/search']['ms'] === 9100, 'merge sums ms');
check($rows['GET /api/v2/search']['max'] === 6000, 'merge keeps max');
check($rows['GET /api/v2/search']['slow'] === 2, 'merge sums slow');
check($rows['GET /api/v1/x']['unknown'] === 4, 'merge unknown');
check(!isset($rows['junk']), 'merge skips junk');

// Rate limit buckets per request kind.
putenv('VAAK_MASTO_RATE_ALL');
putenv('VAAK_MASTO_RATE_MEDIA');
putenv('VAAK_MASTO_RATE_DELETE');
$names = static fn(array $bs): array => array_column($bs, 'name');
check($names(ap_masto_rate_buckets('GET', '/api/v1/timelines/home', 'tok', '203.0.113.5')) === ['ip', 'token'], 'GET: ip + token');
check($names(ap_masto_rate_buckets('GET', '/api/v1/instance', '', '203.0.113.5')) === ['ip'], 'no token: ip only');
check($names(ap_masto_rate_buckets('POST', '/api/v2/media', 'tok', '203.0.113.5')) === ['ip', 'token', 'media'], 'media upload');
check($names(ap_masto_rate_buckets('DELETE', '/api/v1/statuses/123', 'tok', '203.0.113.5')) === ['ip', 'token', 'delete'], 'status delete');
check($names(ap_masto_rate_buckets('POST', '/api/v1/statuses/123/unreblog', 'tok', '203.0.113.5')) === ['ip', 'token', 'delete'], 'unreblog');
check($names(ap_masto_rate_buckets('DELETE', '/api/v1/media/5', 'tok', '203.0.113.5')) === ['ip', 'token'], 'media delete is not a status delete');
$mb = ap_masto_rate_buckets('POST', '/api/v1/media', 'tok', '203.0.113.5')[2];
check($mb['limit'] === 30 && $mb['window'] === 1800, 'media 30 per 30 min');
check(!str_contains(json_encode(ap_masto_rate_buckets('GET', '/x', 'secret-token', '1.2.3.4')), 'secret-token'), 'raw token never in a key');
putenv('VAAK_MASTO_RATE_MEDIA=0');
check($names(ap_masto_rate_buckets('POST', '/api/v1/media', 'tok', '1.2.3.4')) === ['ip', 'token'], 'media limit off');
putenv('VAAK_MASTO_RATE_MEDIA');

// Verdict: closest bucket reported, over-limit bucket wins.
$bs = ap_masto_rate_buckets('POST', '/api/v1/media', 'tok', '1.2.3.4');
$v = ap_masto_rate_verdict($bs, [10, 200, 10, 200, 5, 1500]);
check($v['over'] === null && $v['limit'] === 30 && $v['remaining'] === 25 && $v['reset_in'] === 1500, 'closest bucket reported');
$v = ap_masto_rate_verdict($bs, [301, 120, 10, 200, 31, 1500]);
check($v['over'] === 'ip' && $v['remaining'] === 0 && $v['reset_in'] === 120, 'first over bucket wins headers');

// Internal callers.
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
check(ap_masto_rate_is_internal(), 'loopback without XFF is internal');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
check(!ap_masto_rate_is_internal(), 'forwarded client is not internal');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
check(!ap_masto_rate_is_internal(), 'remote client is not internal');
check(ap_masto_rate_mode() === 'on', 'rate limit on by default');
putenv('VAAK_MASTO_RATE_LIMIT=log');
check(ap_masto_rate_mode() === 'log', 'log mode');
putenv('VAAK_MASTO_RATE_LIMIT=off');
check(ap_masto_rate_mode() === 'off', 'off');
putenv('VAAK_MASTO_RATE_LIMIT');
check(str_contains($masto, 'ap_masto_rate_limit($method, $path, ap_masto_bearer_raw(), ap_client_ip());'), 'dispatch applies rate limits');

// Stage timer: deltas add up per name; the summary is safe text.
$GLOBALS['ap_masto_req'] = ['t0' => hrtime(true) - 5000000];
ap_masto_stage('fetch');
usleep(2000);
ap_masto_stage('group');
ap_masto_stage('group');
$st = $GLOBALS['ap_masto_req']['stages'];
check(array_keys($st) === ['fetch', 'group'], 'stages keep first-seen order and merge names');
check($st['fetch'] >= 5000000 && $st['group'] >= 2000000, 'stage times are deltas since the last mark');
$sum = ap_masto_stage_summary(['fetch' => 12_400_000, 'Bad Name!' => 3_000_000, '' => 1]);
check($sum === ' stages=fetch:12,badname:3', 'stage summary: ' . $sum);
for ($i = 0; $i < 20; $i++) {
    ap_masto_stage('s' . $i);
}
check(count($GLOBALS['ap_masto_req']['stages']) <= 17 && isset($GLOBALS['ap_masto_req']['stages']['other']), 'stage names capped, rest go to other');
unset($GLOBALS['ap_masto_req']);
ap_masto_stage('nothing');
check(!isset($GLOBALS['ap_masto_req']), 'no request, no stages');

// Counter script against a live Redis, when there is one.
$redisChecked = false;
if (class_exists('Redis') && is_file($api . '/ap-redis.php')) {
    require_once $api . '/ap-redis.php';
    $redis = @ap_redis_client('cache');
    if ($redis) {
        $key = ap_masto_route_stats_key();
        $field = 'GET /api/v1/__smoke__/' . bin2hex(random_bytes(4));
        ap_masto_route_stats_add($field, 2500, true, false, true);
        ap_masto_route_stats_add($field, 700, false, true, false);
        $merged = ap_masto_route_stats_merge([$key => $redis->hGetAll($key)]);
        $r = $merged[$field] ?? null;
        check(is_array($r) && $r['n'] === 2 && $r['ms'] === 3200 && $r['max'] === 2500, 'redis counters n/ms/max');
        check($r['slow'] === 1 && $r['cut'] === 1 && $r['unknown'] === 1, 'redis counters flags');
        check($redis->ttl($key) > 0, 'redis key has a TTL');
        foreach (['n', 'ms', 'max', 'slow', 'cut', 'unknown'] as $s) {
            $redis->hDel($key, $field . '|' . $s);
        }
        $redisChecked = true;

        // Newest slow lines kept in Redis for vaak-worker masto-route-report.
        $marker = 'GET /api/v1/__smoke__/' . bin2hex(random_bytes(4)) . ' 2500ms';
        ap_masto_slow_recent_add($marker);
        $head = $redis->lRange(AP_MASTO_SLOW_RECENT_KEY, 0, 0);
        check(is_array($head) && ($head[0] ?? '') === $marker, 'slow line is newest in redis');
        check($redis->lLen(AP_MASTO_SLOW_RECENT_KEY) <= AP_MASTO_SLOW_RECENT_MAX, 'slow list is capped');
        check($redis->ttl(AP_MASTO_SLOW_RECENT_KEY) > 0, 'slow list has a TTL');
        $redis->lRem(AP_MASTO_SLOW_RECENT_KEY, $marker, 0);

        // Over the limit: 429 body and exit, in a child process.
        $ip = '198.51.100.' . random_int(1, 254);
        $code = 'require ' . var_export($api . '/ap-redis.php', true) . '; require ' . var_export($api . '/ap-masto-request.php', true) . ';'
            . '$_SERVER["REMOTE_ADDR"] = ' . var_export($ip, true) . ';'
            . 'ap_masto_rate_limit("GET", "/api/v1/instance", "", ' . var_export($ip, true) . '); echo "PASSED";';
        $outs = [];
        for ($i = 0; $i < 4; $i++) {
            $outs[] = (string) shell_exec('VAAK_MASTO_RATE_ALL=3 ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
        }
        check($outs[0] === 'PASSED' && $outs[2] === 'PASSED', 'under the limit passes');
        check(str_contains($outs[3], 'Too many requests') && !str_contains($outs[3], 'PASSED'), '4th of 3 refused: ' . $outs[3]);
        $outLog = (string) shell_exec('VAAK_MASTO_RATE_ALL=3 VAAK_MASTO_RATE_LIMIT=log ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
        check($outLog === 'PASSED', 'log mode never refuses');
        $redis->del('vaak:masto:rate:v1:ip:' . $ip . ':300');
    }
}

// Slow-log detail: query key names only (no values, no access_token), and
// VAAK stage headers with unsafe characters squashed.
$detail = ap_masto_slow_log_detail(
    ['max_id' => '123', 'access_token' => 'secret', 'limit' => '40', 'Bad Key' => '1'],
    ['Content-Type: application/json', 'X-VAAK-TL-Cache: page', "X-TL-Home-Stages: sql=10 hydrate=900\x01"]
);
check(str_contains($detail, ' q=max_id,limit '), 'slow detail names query keys: ' . $detail);
check(!str_contains($detail, 'secret') && !str_contains($detail, 'access_token') && !str_contains($detail, '123'), 'slow detail has no values or token');
check(str_contains($detail, 'X-VAAK-TL-Cache=page') && str_contains($detail, 'X-TL-Home-Stages=sql=10_hydrate=900_'), 'slow detail keeps stage headers');
check(!str_contains($detail, 'Content-Type'), 'slow detail skips other headers');
check(ap_masto_slow_log_detail([], []) === '', 'slow detail empty');

// Cache-only routes: Home and notifications GETs start no remote fetch; the
// refusal is counted with its caller and host, makes failure caches skip,
// and is not reported as a deadline cut.
putenv('VAAK_MASTO_CACHE_ONLY');
check(ap_masto_cache_only_routes() === ['/api/v1/timelines/home', '/api/v1/notifications', '/api/v2/notifications'], 'cache-only default routes');
putenv('VAAK_MASTO_CACHE_ONLY=off');
check(ap_masto_cache_only_routes() === [], 'cache-only off');
putenv('VAAK_MASTO_CACHE_ONLY=/api/v1/timelines/home, /api/v1/timelines/public');
check(ap_masto_cache_only_routes() === ['/api/v1/timelines/home', '/api/v1/timelines/public'], 'cache-only list from env');
putenv('VAAK_MASTO_CACHE_ONLY');
$GLOBALS['ap_req_net'] = null;
unset($GLOBALS['ap_masto_req']);
ap_masto_request_begin('GET', '/api/v1/timelines/home');
check(!empty($GLOBALS['ap_req_remote_off']), 'Home GET is cache-only');
function smoke_hydrate_quote(CurlHandle $ch): bool
{
    return ap_net_curl_pin($ch, 'https://quote.example/notes/1?secret=1');
}
check(smoke_hydrate_quote($ch) === false, 'cache-only refuses the fetch');
check(ap_net_last_refusal() === 'request answers from cache only', 'cache-only refusal reason: ' . ap_net_last_refusal());
check(ap_masto_remote_skipped() === 1, 'skipped fetch counted');
check(ap_req_deadline_was_cut(), 'skipped fetch makes failure caches skip');
check(empty($GLOBALS['ap_req_deadline_cut']), 'skipped fetch is not a deadline cut');
$net = ap_req_net_summary();
check($net === ' net=fetched:0,skipped:1 net_by=skip:smoke_hydrate_quote@quote.example', 'net summary: ' . $net);
check(!str_contains($net, 'secret') && !str_contains($net, '/notes'), 'net summary keeps host only');
// Background work after the response gets a new budget and may fetch.
ap_req_deadline_start(15000);
check(empty($GLOBALS['ap_req_remote_off']), 'new budget turns cache-only off');
$GLOBALS['ap_masto_req']['done'] = true;
$GLOBALS['ap_req_net'] = null;
unset($GLOBALS['ap_masto_req']);
ap_masto_request_begin('GET', '/api/v1/accounts/5/statuses');
check(empty($GLOBALS['ap_req_remote_off']), 'other routes may fetch');
ap_masto_request_begin('POST', '/api/v1/notifications');
check(empty($GLOBALS['ap_req_remote_off']), 'POST is never cache-only');
$GLOBALS['ap_masto_req']['done'] = true;
unset($GLOBALS['ap_masto_req']);
$GLOBALS['ap_req_net'] = null;
check(ap_req_net_summary() === '', 'no fetches, no net summary');
ap_req_deadline_start(0);
$mastoSrc = (string) file_get_contents($api . '/ap-mastodon.php');
check(str_contains($mastoSrc, "ap_masto_remote_skipped() > 0") && str_contains($mastoSrc, "register_shutdown_function('ap_masto_home_refresh_after_response', \$limit, \$chronoExtra);\n            } else {"), 'Home head rebuilds with fetches after a cache-only miss');

echo "masto_request_budget_smoke_ok checks={$checks}" . ($redisChecked ? ' redis=1' : ' redis=0') . "\n";
