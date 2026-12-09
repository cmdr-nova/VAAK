<?php
declare(strict_types=1);
/**
 * Scroll pages (max_id) of the Mastodon API timelines are cached briefly and
 * a repeat request waits for the build already running. Ice Cubes restarts
 * its "Load" request whenever that row is redrawn, and every restart used to
 * build the same slow page again. Head pages are never cached here.
 * No Redis or database: Redis calls are stubbed in memory.
 */
ob_start(); // the code under test sends headers
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-mastodon.php', [
    'ap_masto_timeline_page_cache_secs',
    'ap_masto_timeline_page_cache_key',
    'ap_masto_timeline_page_cache_get',
    'ap_masto_timeline_page_respond',
]);

$GLOBALS['redis'] = [];
$GLOBALS['locks'] = [];
$GLOBALS['sent'] = [];
function ap_db_masto_owner_user_id(): int { return (int) ($GLOBALS['owner'] ?? 1); }
function ap_redis_client(string $purpose = 'cache'): ?object { return new stdClass(); }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['redis'][$key] ?? null; }
function ap_redis_json_set(string $key, array $value, int $ttl): bool { $GLOBALS['redis'][$key] = $value; return true; }
function ap_redis_lock(string $key, int $ttl = 30): bool
{
    if (isset($GLOBALS['locks'][$key])) return false;
    $GLOBALS['locks'][$key] = true;
    return true;
}
function ap_redis_unlock(string $key): void { unset($GLOBALS['locks'][$key]); }
function ap_redis_stampede_wait(callable $fetch, int $ms = 200)
{
    // The other request finishes while this one waits.
    ($GLOBALS['finish_other'] ?? static function (): void {})();
    return $fetch();
}
function ap_masto_json_timeline(array $statuses, string $path, int $limit, array $extra = []): void
{
    $GLOBALS['sent'][] = $statuses;
}

$fails = 0;
$check = static function (bool $ok, string $label) use (&$fails): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fails++;
};
$builds = 0;
$build = static function () use (&$builds): array {
    $builds++;
    return [['id' => (string) (100 + $builds)]];
};

ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, null, [], $build);
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, null, [], $build);
$check($builds === 2 && $GLOBALS['redis'] === [], 'head pages build every time and are not stored');

$builds = 0;
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '555', [], $build);
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 1, 'the same scroll page builds once');
$check(end($GLOBALS['sent']) === [['id' => '101']], 'the repeat gets the stored page');
$check($GLOBALS['locks'] === [], 'the build lock is released');

ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '556', [], $build);
$check($builds === 2, 'another max_id is its own page');
ap_masto_timeline_page_respond('/api/v1/timelines/public', 40, '555', ['local' => 'false'], $build);
$check($builds === 3, 'Federated and Home pages do not share entries');
$GLOBALS['owner'] = 2;
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 4, 'another account never gets this account\'s page');
$GLOBALS['owner'] = 1;

// A request that arrives while the same page is being built waits for it.
$builds = 0;
$key = ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '777', []);
$GLOBALS['locks']['tl-page-build:' . $key] = true;
$GLOBALS['finish_other'] = static function () use ($key): void {
    $GLOBALS['redis'][$key] = ['created_at' => time(), 'body' => json_encode([['id' => 'built-by-other']])];
};
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '777', [], $build);
$check($builds === 0 && end($GLOBALS['sent']) === [['id' => 'built-by-other']], 'a concurrent repeat waits for the running build');

// The wait ends without a result: build here rather than fail.
$GLOBALS['finish_other'] = null;
$key = ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '778', []);
$GLOBALS['locks']['tl-page-build:' . $key] = true;
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '778', [], $build);
$check($builds === 1, 'a wait that times out still answers');

putenv('VAAK_TL_PAGE_CACHE_SECS=0');
$builds = 0;
ap_masto_timeline_page_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 1, 'VAAK_TL_PAGE_CACHE_SECS=0 turns the cache off');

if ($fails > 0) {
    fwrite(STDERR, "masto-timeline-page-cache-smoke: {$fails} failed\n");
    exit(1);
}
echo "masto-timeline-page-cache-smoke: ok\n";
