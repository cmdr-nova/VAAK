<?php
/**
 * Mastodon API request bookkeeping: the per-request deadline, slow-route log
 * and per-route counters (including routes VAAK does not answer).
 *
 * Counters live in one Redis hash per UTC day,
 * vaak:masto:routes:v1:{Ymd}, kept 15 days. Fields are
 * "{METHOD} {route template}|{stat}" with stat one of:
 *   n        requests
 *   ms       total milliseconds
 *   max      slowest request (ms)
 *   slow     requests at or over VAAK_MASTO_SLOW_MS
 *   cut      requests where the deadline refused or shortened a remote fetch
 *   unknown  requests no route answered (the `[]` catch-all or a 404)
 *   limited  requests over a rate limit (refused, or logged in log mode)
 * api/bin/masto-route-report.php prints them.
 *
 * Switches (www.conf env):
 *   VAAK_MASTO_DEADLINE_MS       GET budget, default 8000; 0 turns it off
 *   VAAK_MASTO_DEADLINE_CLAMP_MS end window where fetches are cut, default 4000
 *   VAAK_MASTO_SLOW_MS           slow-log threshold, default 2000
 *   VAAK_MASTO_ROUTE_STATS       0 turns the counters off (the slow log stays)
 *   VAAK_MASTO_CACHE_ONLY        GET routes built with no remote fetch, comma
 *                                list of route templates; default Home and
 *                                v1/v2 notifications; "off" turns it off
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-net-guard.php';

const AP_MASTO_ROUTE_STATS_TTL = 15 * 86400;

/** Adds n/ms/slow/cut/unknown and keeps max, in one round trip. */
const AP_MASTO_ROUTE_STATS_LUA = "local k = KEYS[1]\n"
    . "local f = ARGV[1]\n"
    . "local ms = tonumber(ARGV[2])\n"
    . "redis.call('HINCRBY', k, f .. '|n', 1)\n"
    . "redis.call('HINCRBY', k, f .. '|ms', ms)\n"
    . "local cur = tonumber(redis.call('HGET', k, f .. '|max') or '0')\n"
    . "if ms > cur then redis.call('HSET', k, f .. '|max', ms) end\n"
    . "if ARGV[3] == '1' then redis.call('HINCRBY', k, f .. '|slow', 1) end\n"
    . "if ARGV[4] == '1' then redis.call('HINCRBY', k, f .. '|cut', 1) end\n"
    . "if ARGV[5] == '1' then redis.call('HINCRBY', k, f .. '|unknown', 1) end\n"
    . "if ARGV[7] == '1' then redis.call('HINCRBY', k, f .. '|limited', 1) end\n"
    . "if redis.call('TTL', k) < 0 then redis.call('EXPIRE', k, ARGV[6]) end\n"
    . "return 1";

function ap_masto_env_int(string $name, int $default): int
{
    $raw = trim((string) getenv($name));
    return $raw !== '' && preg_match('/^\d+$/', $raw) ? (int) $raw : $default;
}

/** GET budget in ms. Writes get none: posting still delivers inline. */
function ap_masto_deadline_budget_ms(string $method, string $path): int
{
    if ($method !== 'GET' || str_starts_with($path, '/api/v1/streaming')) {
        return 0;
    }
    return ap_masto_env_int('VAAK_MASTO_DEADLINE_MS', 8000);
}

/**
 * Route template for counting: ids, group keys and tag names become
 * placeholders so /api/v1/statuses/123/context and .../456/context share a row.
 */
function ap_masto_route_template(string $path): string
{
    $parts = explode('/', trim($path, '/'));
    $out = [];
    $prev = '';
    foreach ($parts as $i => $seg) {
        if ($i < 3) {
            // "api", "v1"/"v2", first resource name stay as they are.
            $out[] = $seg;
        } elseif ($prev === 'tags' || $prev === 'tag') {
            $out[] = ':name';
        } elseif (preg_match('/\d/', $seg) || strlen($seg) >= 20) {
            $out[] = ':id';
        } else {
            $out[] = $seg;
        }
        $prev = $seg;
    }
    $tmpl = '/' . implode('/', $out);
    $tmpl = preg_replace('/[^A-Za-z0-9_:\/.-]/', '_', $tmpl) ?? '';
    return substr($tmpl, 0, 120);
}

/** Called once at the top of the HTTP dispatch. */
function ap_masto_request_begin(string $method, string $path): void
{
    $GLOBALS['ap_masto_req'] = [
        't0' => hrtime(true),
        'method' => $method,
        'path' => $path,
        'unknown' => false,
    ];
    ap_req_deadline_start(ap_masto_deadline_budget_ms($method, $path));
    if ($method === 'GET' && in_array(ap_masto_route_template($path), ap_masto_cache_only_routes(), true)) {
        ap_req_remote_off(true);
    }
    register_shutdown_function('ap_masto_request_finish');
}

/**
 * Route templates answered with no remote fetch (see ap_req_remote_off()).
 * Home and notifications are what Ice Cubes opens on launch; Mastodon
 * builds both from its own database.
 *
 * @return list<string>
 */
function ap_masto_cache_only_routes(): array
{
    $raw = getenv('VAAK_MASTO_CACHE_ONLY');
    $raw = $raw === false ? '' : strtolower(trim((string) $raw));
    if ($raw === '') {
        return ['/api/v1/timelines/home', '/api/v1/notifications', '/api/v2/notifications'];
    }
    if (in_array($raw, ['0', 'off', 'false', 'no', 'none'], true)) {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $route) {
        $route = trim($route);
        if ($route !== '') {
            $out[] = $route;
        }
    }
    return $out;
}

/** Remote fetches this request refused as cache-only. */
function ap_masto_remote_skipped(): int
{
    return (int) (($GLOBALS['ap_req_net']['skipped'] ?? 0));
}

/** The `[]` catch-all and the final 404 mark the request as unanswered. */
function ap_masto_note_unknown_route(): void
{
    if (isset($GLOBALS['ap_masto_req']) && is_array($GLOBALS['ap_masto_req'])) {
        $GLOBALS['ap_masto_req']['unknown'] = true;
    }
}

/**
 * Time one stage of a Mastodon API request: the time since the previous
 * mark (or the request start) is added to $name. A slow line lists the
 * stages as stages=name:ms,... so the route report shows where a slow
 * request spent its time. Same-name marks add up (one per account in
 * relationships, say). Cheap: no output unless the request is slow.
 */
function ap_masto_stage(string $name): void
{
    if (!isset($GLOBALS['ap_masto_req']) || !is_array($GLOBALS['ap_masto_req'])) {
        return;
    }
    $now = hrtime(true);
    $prev = (int) ($GLOBALS['ap_masto_req']['stage_at'] ?? $GLOBALS['ap_masto_req']['t0'] ?? $now);
    $GLOBALS['ap_masto_req']['stage_at'] = $now;
    $stages = &$GLOBALS['ap_masto_req']['stages'];
    if (!is_array($stages)) {
        $stages = [];
    }
    if (!isset($stages[$name]) && count($stages) >= 16) {
        $name = 'other';
    }
    $stages[$name] = ($stages[$name] ?? 0) + max(0, $now - $prev);
}

/** @param array<string,int> $stages name => ns */
function ap_masto_stage_summary(array $stages): string
{
    $parts = [];
    foreach ($stages as $name => $ns) {
        $name = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $name)) ?? '';
        if ($name !== '') {
            $parts[] = $name . ':' . intdiv((int) $ns, 1000000);
        }
    }
    return $parts !== [] ? ' stages=' . implode(',', $parts) : '';
}

/**
 * Extra context for a [masto-slow] line: which query keys were sent (names
 * only, never values, and never access_token) and VAAK's own stage/source
 * response headers (X-VAAK-*, X-TL-*), so a slow route can be split into
 * head vs scroll page and cache vs build without a second request.
 *
 * @param array<string,mixed> $query
 * @param list<string> $headers headers_list()
 */
function ap_masto_slow_log_detail(array $query, array $headers): string
{
    $keys = [];
    foreach (array_keys($query) as $k) {
        $k = (string) $k;
        if ($k === 'access_token' || !preg_match('/^[a-z_\[\]]{1,32}$/', $k)) {
            continue;
        }
        $keys[] = $k;
    }
    $out = $keys !== [] ? ' q=' . implode(',', array_slice($keys, 0, 12)) : '';
    $n = 0;
    foreach ($headers as $h) {
        if (!preg_match('/^(X-VAAK-[A-Za-z0-9-]+|X-TL-[A-Za-z0-9-]+):\s*(.*)$/i', (string) $h, $m)) {
            continue;
        }
        $v = preg_replace('/[^\x21-\x7e]+/', '_', substr(trim($m[2]), 0, 120)) ?? '';
        $out .= ' ' . $m[1] . '=' . $v;
        if (++$n >= 8) {
            break;
        }
    }
    return $out;
}

function ap_masto_request_finish(): void
{
    $req = $GLOBALS['ap_masto_req'] ?? null;
    if (!is_array($req) || !empty($req['done'])) {
        return;
    }
    $GLOBALS['ap_masto_req']['done'] = true;
    $ms = intdiv(hrtime(true) - (int) $req['t0'], 1000000);
    $status = (int) http_response_code();
    $slowMs = ap_masto_env_int('VAAK_MASTO_SLOW_MS', 2000);
    $slow = $slowMs > 0 && $ms >= $slowMs;
    // Only a real deadline cut counts here; cache-only refusals are listed
    // under net= in the slow line.
    $cut = !empty($GLOBALS['ap_req_deadline_cut']);
    $unknown = !empty($req['unknown']);
    $field = $req['method'] . ' ' . ap_masto_route_template((string) $req['path']);

    $slowLine = '';
    if ($slow) {
        $slowLine = sprintf(
            '%s %dms status=%d deadline_cut=%d%s',
            $field,
            $ms,
            $status,
            $cut ? 1 : 0,
            ap_masto_slow_log_detail($_GET, function_exists('headers_list') ? headers_list() : [])
                . ap_masto_stage_summary(is_array($req['stages'] ?? null) ? $req['stages'] : [])
                . ap_req_net_summary()
        );
        error_log('[masto-slow] ' . $slowLine);
    }
    if (ap_masto_env_int('VAAK_MASTO_ROUTE_STATS', 1) === 0) {
        return;
    }
    // The answer is already out; don't hold the app for a counter.
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    ap_masto_route_stats_add($field, $ms, $slow, $cut, $unknown, !empty($req['limited']));
    if ($slowLine !== '') {
        ap_masto_slow_recent_add(gmdate('Y-m-d\TH:i:s\Z') . ' ' . $slowLine);
    }
}

const AP_MASTO_SLOW_RECENT_KEY = 'vaak:masto:slow:v1';
const AP_MASTO_SLOW_RECENT_MAX = 200;

/**
 * Keep the newest slow-request lines in Redis as well as error_log: on
 * prod the FPM pool's error_log did not end up anywhere the [masto-slow]
 * lines could be found (2026-12-11), while the counters worked.
 * masto-route-report.php prints them.
 */
function ap_masto_slow_recent_add(string $line): void
{
    if (!function_exists('ap_redis_client')) {
        return;
    }
    $redis = ap_redis_client('cache');
    if (!$redis) {
        return;
    }
    try {
        $redis->multi(Redis::PIPELINE)
            ->lPush(AP_MASTO_SLOW_RECENT_KEY, substr($line, 0, 1500))
            ->lTrim(AP_MASTO_SLOW_RECENT_KEY, 0, AP_MASTO_SLOW_RECENT_MAX - 1)
            ->expire(AP_MASTO_SLOW_RECENT_KEY, AP_MASTO_ROUTE_STATS_TTL)
            ->exec();
    } catch (Throwable $e) {
        if (function_exists('ap_redis_fail')) {
            ap_redis_fail('cache', $e, 'masto slow recent');
        }
    }
}

function ap_masto_route_stats_key(?int $ts = null): string
{
    return 'vaak:masto:routes:v1:' . gmdate('Ymd', $ts ?? time());
}

function ap_masto_route_stats_add(string $field, int $ms, bool $slow, bool $cut, bool $unknown, bool $limited = false): void
{
    if (!function_exists('ap_redis_client')) {
        return;
    }
    $redis = ap_redis_client('cache');
    if (!$redis) {
        return;
    }
    try {
        $redis->eval(AP_MASTO_ROUTE_STATS_LUA, [
            ap_masto_route_stats_key(),
            $field,
            (string) max(0, $ms),
            $slow ? '1' : '0',
            $cut ? '1' : '0',
            $unknown ? '1' : '0',
            (string) AP_MASTO_ROUTE_STATS_TTL,
            $limited ? '1' : '0',
        ], 1);
    } catch (Throwable $e) {
        if (function_exists('ap_redis_fail')) {
            ap_redis_fail('cache', $e, 'masto route stats');
        }
    }
}

/**
 * Merge the daily hashes for the last $days days into per-route rows.
 *
 * @param array<string,array<string,string>> $hashes day key => hash
 * @return array<string,array{n:int,ms:int,max:int,slow:int,cut:int,unknown:int,limited:int}>
 */
function ap_masto_route_stats_merge(array $hashes): array
{
    $rows = [];
    foreach ($hashes as $hash) {
        foreach ($hash as $f => $v) {
            $bar = strrpos((string) $f, '|');
            if ($bar === false) {
                continue;
            }
            $route = substr((string) $f, 0, $bar);
            $stat = substr((string) $f, $bar + 1);
            if (!in_array($stat, ['n', 'ms', 'max', 'slow', 'cut', 'unknown', 'limited'], true)) {
                continue;
            }
            $rows[$route] ??= ['n' => 0, 'ms' => 0, 'max' => 0, 'slow' => 0, 'cut' => 0, 'unknown' => 0, 'limited' => 0];
            $val = (int) $v;
            if ($stat === 'max') {
                $rows[$route]['max'] = max($rows[$route]['max'], $val);
            } else {
                $rows[$route][$stat] += $val;
            }
        }
    }
    return $rows;
}

/*
 * Rate limits, Mastodon's defaults (docs.joinmastodon.org/api/rate-limits):
 *   every request   300 per 5 min per token and per client IP
 *   media upload     30 per 30 min per token (IP when there is none)
 *   delete/unreblog  30 per 30 min per token (IP when there is none)
 * Fixed windows in Redis (one Lua call per request); Redis down = allowed.
 * Every answer carries X-RateLimit-Limit/-Remaining/-Reset for the limit
 * closest to running out; over it the app gets 429 with Retry-After.
 * Calls from loopback with no forwarded client (VAAK's own workers) are not
 * limited.
 *
 * Switches: VAAK_MASTO_RATE_LIMIT = on (default) | log (headers, never 429)
 * | off; VAAK_MASTO_RATE_ALL / _MEDIA / _DELETE change the three numbers.
 */

/** For each key: INCR, set TTL on first hit (or repair a missing one), return count, ttl. */
const AP_MASTO_RATE_LUA = "local out = {}\n"
    . "for i, k in ipairs(KEYS) do\n"
    . "  local c = redis.call('INCR', k)\n"
    . "  local t = redis.call('TTL', k)\n"
    . "  if c == 1 or t < 0 then redis.call('EXPIRE', k, ARGV[i]); t = tonumber(ARGV[i]) end\n"
    . "  out[#out + 1] = c\n"
    . "  out[#out + 1] = t\n"
    . "end\n"
    . "return out";

function ap_masto_rate_mode(): string
{
    $raw = strtolower(trim((string) getenv('VAAK_MASTO_RATE_LIMIT')));
    if (in_array($raw, ['0', 'off', 'false', 'no'], true)) {
        return 'off';
    }
    return $raw === 'log' ? 'log' : 'on';
}

/**
 * The limits that apply to one request.
 *
 * @return list<array{name:string,bucket:string,limit:int,window:int}>
 */
function ap_masto_rate_buckets(string $method, string $path, string $token, string $ip): array
{
    $all = ap_masto_env_int('VAAK_MASTO_RATE_ALL', 300);
    $media = ap_masto_env_int('VAAK_MASTO_RATE_MEDIA', 30);
    $delete = ap_masto_env_int('VAAK_MASTO_RATE_DELETE', 30);
    $who = $token !== '' ? 'tok:' . hash('sha256', $token) : 'ip:' . $ip;
    $out = [];
    if ($all > 0 && $ip !== '') {
        $out[] = ['name' => 'ip', 'bucket' => 'ip:' . $ip, 'limit' => $all, 'window' => 300];
    }
    if ($all > 0 && $token !== '') {
        $out[] = ['name' => 'token', 'bucket' => 'tok:' . hash('sha256', $token), 'limit' => $all, 'window' => 300];
    }
    $isMedia = $method === 'POST' && ($path === '/api/v1/media' || $path === '/api/v2/media');
    if ($media > 0 && $isMedia) {
        $out[] = ['name' => 'media', 'bucket' => 'media:' . $who, 'limit' => $media, 'window' => 1800];
    }
    $isDelete = ($method === 'DELETE' && preg_match('#^/api/v1/statuses/[^/]+$#', $path))
        || ($method === 'POST' && preg_match('#^/api/v1/statuses/[^/]+/unreblog$#', $path));
    if ($delete > 0 && $isDelete) {
        $out[] = ['name' => 'delete', 'bucket' => 'delete:' . $who, 'limit' => $delete, 'window' => 1800];
    }
    return $out;
}

/**
 * Pick what to report and whether to refuse.
 *
 * @param list<array{name:string,bucket:string,limit:int,window:int}> $buckets
 * @param list<int> $counts count, ttl pairs in bucket order
 * @return array{limit:int,remaining:int,reset_in:int,over:?string}
 */
function ap_masto_rate_verdict(array $buckets, array $counts): array
{
    $best = null;
    $over = null;
    foreach ($buckets as $i => $b) {
        $count = (int) ($counts[$i * 2] ?? 0);
        $ttl = max(1, (int) ($counts[$i * 2 + 1] ?? $b['window']));
        $remaining = max(0, $b['limit'] - $count);
        if ($count > $b['limit'] && $over === null) {
            $over = $b['name'];
        }
        $row = ['limit' => $b['limit'], 'remaining' => $remaining, 'reset_in' => $ttl, 'count' => $count];
        if ($best === null || $remaining < $best['remaining']) {
            $best = $row;
        }
    }
    if ($best === null) {
        return ['limit' => 0, 'remaining' => 0, 'reset_in' => 0, 'over' => null];
    }
    // An over-limit bucket wins the headers so Retry-After matches them.
    if ($over !== null) {
        foreach ($buckets as $i => $b) {
            if ($b['name'] === $over) {
                $best = [
                    'limit' => $b['limit'],
                    'remaining' => 0,
                    'reset_in' => max(1, (int) ($counts[$i * 2 + 1] ?? $b['window'])),
                ];
                break;
            }
        }
    }
    return ['limit' => $best['limit'], 'remaining' => $best['remaining'], 'reset_in' => $best['reset_in'], 'over' => $over];
}

/** True when the caller is VAAK itself (loopback, nothing forwarded). */
function ap_masto_rate_is_internal(): bool
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    return $xff === '' && ($remote === '127.0.0.1' || $remote === '::1');
}

/**
 * Count this request; send the headers; answer 429 and exit when over.
 * Called by ap-mastodon.php right after ap_masto_request_begin().
 */
function ap_masto_rate_limit(string $method, string $path, string $token, string $ip): void
{
    $mode = ap_masto_rate_mode();
    if ($mode === 'off' || $method === 'OPTIONS' || ap_masto_rate_is_internal()) {
        return;
    }
    if (!function_exists('ap_redis_client')) {
        return;
    }
    $buckets = ap_masto_rate_buckets($method, $path, $token, $ip);
    if ($buckets === []) {
        return;
    }
    $redis = ap_redis_client('cache');
    if (!$redis) {
        return;
    }
    $keys = [];
    $argv = [];
    foreach ($buckets as $b) {
        $keys[] = 'vaak:masto:rate:v1:' . $b['bucket'] . ':' . $b['window'];
        $argv[] = (string) $b['window'];
    }
    try {
        $res = $redis->eval(AP_MASTO_RATE_LUA, array_merge($keys, $argv), count($keys));
    } catch (Throwable $e) {
        if (function_exists('ap_redis_fail')) {
            ap_redis_fail('cache', $e, 'masto rate limit');
        }
        return;
    }
    if (!is_array($res)) {
        return;
    }
    $v = ap_masto_rate_verdict($buckets, array_map('intval', $res));
    if ($v['limit'] < 1) {
        return;
    }
    header('X-RateLimit-Limit: ' . $v['limit']);
    header('X-RateLimit-Remaining: ' . $v['remaining']);
    header('X-RateLimit-Reset: ' . gmdate('Y-m-d\TH:i:s.000\Z', time() + $v['reset_in']));
    if ($v['over'] === null) {
        return;
    }
    $GLOBALS['ap_masto_req']['limited'] = $v['over'];
    error_log(sprintf(
        '[masto-rate] %s %s over %s limit (%s)%s',
        $method,
        ap_masto_route_template($path),
        $v['over'],
        $token !== '' ? 'token ' . substr(hash('sha256', $token), 0, 8) : 'ip ' . $ip,
        $mode === 'log' ? ' log-only' : ''
    ));
    if ($mode === 'log') {
        return;
    }
    header('Retry-After: ' . $v['reset_in']);
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":"Too many requests"}';
    exit;
}
