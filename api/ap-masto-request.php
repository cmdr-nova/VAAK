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
 * api/bin/masto-route-report.php prints them.
 *
 * Switches (www.conf env):
 *   VAAK_MASTO_DEADLINE_MS       GET budget, default 8000; 0 turns it off
 *   VAAK_MASTO_DEADLINE_CLAMP_MS end window where fetches are cut, default 4000
 *   VAAK_MASTO_SLOW_MS           slow-log threshold, default 2000
 *   VAAK_MASTO_ROUTE_STATS       0 turns the counters off (the slow log stays)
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
    register_shutdown_function('ap_masto_request_finish');
}

/** The `[]` catch-all and the final 404 mark the request as unanswered. */
function ap_masto_note_unknown_route(): void
{
    if (isset($GLOBALS['ap_masto_req']) && is_array($GLOBALS['ap_masto_req'])) {
        $GLOBALS['ap_masto_req']['unknown'] = true;
    }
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
    $cut = ap_req_deadline_was_cut();
    $unknown = !empty($req['unknown']);
    $field = $req['method'] . ' ' . ap_masto_route_template((string) $req['path']);

    if ($slow) {
        error_log(sprintf(
            '[masto-slow] %s %dms status=%d deadline_cut=%d',
            $field,
            $ms,
            $status,
            $cut ? 1 : 0
        ));
    }
    if (ap_masto_env_int('VAAK_MASTO_ROUTE_STATS', 1) === 0) {
        return;
    }
    // The answer is already out; don't hold the app for a counter.
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    ap_masto_route_stats_add($field, $ms, $slow, $cut, $unknown);
}

function ap_masto_route_stats_key(?int $ts = null): string
{
    return 'vaak:masto:routes:v1:' . gmdate('Ymd', $ts ?? time());
}

function ap_masto_route_stats_add(string $field, int $ms, bool $slow, bool $cut, bool $unknown): void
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
 * @return array<string,array{n:int,ms:int,max:int,slow:int,cut:int,unknown:int}>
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
            if (!in_array($stat, ['n', 'ms', 'max', 'slow', 'cut', 'unknown'], true)) {
                continue;
            }
            $rows[$route] ??= ['n' => 0, 'ms' => 0, 'max' => 0, 'slow' => 0, 'cut' => 0, 'unknown' => 0];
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
