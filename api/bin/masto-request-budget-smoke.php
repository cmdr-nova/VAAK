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
    }
}

echo "masto_request_budget_smoke_ok checks={$checks}" . ($redisChecked ? ' redis=1' : ' redis=0') . "\n";
