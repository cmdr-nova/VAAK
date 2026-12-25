#!/usr/bin/env php
<?php
/**
 * Local parity reference only. Releases ship vaak-worker masto-route-report.
 * Mastodon API route report: slowest routes, routes the request deadline cut,
 * routes VAAK does not answer (the `[]` catch-all or a 404), and routes
 * that went over a rate limit.
 *
 *   sudo -u www-data php api/bin/masto-route-report.php [--days=7] [--top=15]
 *
 * Reads vaak:masto:routes:v1:{Ymd} (written by api/ap-masto-request.php).
 * Routes the Rust worker answers before PHP (Home and notifications when
 * Caddy sends them there) are not in it.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$api = dirname(__DIR__);
require_once $api . '/ap-redis.php';
require_once $api . '/ap-masto-request.php';
require_once __DIR__ . '/masto-route-stats-reference.php';

$opts = getopt('', ['days::', 'top::']);
$days = max(1, min(15, (int) ($opts['days'] ?? 7)));
$top = max(1, min(100, (int) ($opts['top'] ?? 15)));

$redis = ap_redis_client('cache');
if (!$redis) {
    fwrite(STDERR, "Redis is not reachable\n");
    exit(1);
}

$hashes = [];
for ($i = 0; $i < $days; $i++) {
    $key = ap_masto_route_stats_key(time() - $i * 86400);
    $hash = $redis->hGetAll($key);
    if (is_array($hash) && $hash !== []) {
        $hashes[$key] = $hash;
    }
}
$rows = ap_masto_route_stats_merge($hashes);
if ($rows === []) {
    echo "No Mastodon API counters for the last {$days} day(s).\n";
    exit(0);
}

$total = array_sum(array_column($rows, 'n'));
$over10 = 0;
foreach ($rows as $r) {
    if ($r['max'] >= 10000) {
        $over10++;
    }
}
printf("Mastodon API, last %d day(s): %d requests on %d routes; %d route(s) had a request of 10 s or more.\n\n", $days, $total, count($rows), $over10);

$print = static function (string $title, array $list, int $top): void {
    echo $title . "\n";
    if ($list === []) {
        echo "  (none)\n\n";
        return;
    }
    printf("  %-58s %7s %7s %8s %6s %5s %7s %7s\n", 'route', 'n', 'avg ms', 'max ms', 'slow', 'cut', 'unknown', 'limited');
    foreach (array_slice($list, 0, $top, true) as $route => $r) {
        printf(
            "  %-58s %7d %7d %8d %6d %5d %7d %7d\n",
            substr($route, 0, 58),
            $r['n'],
            $r['n'] > 0 ? intdiv($r['ms'], $r['n']) : 0,
            $r['max'],
            $r['slow'],
            $r['cut'],
            $r['unknown'],
            $r['limited']
        );
    }
    echo "\n";
};

$slow = array_filter($rows, static fn(array $r): bool => $r['slow'] > 0);
uasort($slow, static fn(array $a, array $b): int => [$b['slow'], $b['max']] <=> [$a['slow'], $a['max']]);
$print('Slow routes (most slow requests first)', $slow, $top);

$cut = array_filter($rows, static fn(array $r): bool => $r['cut'] > 0);
uasort($cut, static fn(array $a, array $b): int => $b['cut'] <=> $a['cut']);
$print('Routes where the deadline cut a remote fetch', $cut, $top);

$unknown = array_filter($rows, static fn(array $r): bool => $r['unknown'] > 0);
uasort($unknown, static fn(array $a, array $b): int => $b['unknown'] <=> $a['unknown']);
$print('Routes VAAK does not answer (catch-all [] or 404)', $unknown, $top);

$limited = array_filter($rows, static fn(array $r): bool => $r['limited'] > 0);
uasort($limited, static fn(array $a, array $b): int => $b['limited'] <=> $a['limited']);
$print('Routes over a rate limit', $limited, $top);

$recent = $redis->lRange(AP_MASTO_SLOW_RECENT_KEY, 0, max(1, $top) * 2 - 1);
echo "\nNewest slow requests (query key names and VAAK stage headers)\n";
if (!is_array($recent) || $recent === []) {
    echo "  (none)\n";
} else {
    foreach ($recent as $line) {
        echo '  ' . $line . "\n";
    }
}
