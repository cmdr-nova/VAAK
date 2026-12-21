<?php
declare(strict_types=1);
/**
 * Mastodon API Home (api/ap-mastodon.php): a plain head page is answered
 * from the last head page while it is inside VAAK_MASTO_HOME_STALE_SECS and
 * rebuilt after the response; concurrent head builds share one build; a
 * full page warms the page after it into the page cache.
 * No Redis or database: Redis calls are stubbed in memory.
 */

require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-mastodon.php', [
    'ap_masto_timeline_cache_try',
    'ap_masto_timeline_body_drop_deleted_bsky',
    'ap_masto_timeline_cache_key',
    'ap_masto_timeline_cache_dir',
    'ap_masto_timeline_page_cache_secs',
    'ap_masto_timeline_page_cache_key',
    'ap_masto_timeline_page_cache_get',
    'ap_masto_timeline_page_cache_put',
    'ap_masto_home_stale_secs',
    'ap_masto_home_ahead_secs',
    'ap_masto_home_head_lock_key',
    'ap_masto_home_head_cached_since',
    'ap_masto_home_head_build_once',
    'ap_masto_home_background_begin',
    'ap_masto_home_refresh_after_response',
    'ap_masto_home_warm_next_after_response',
    'ap_masto_home_warm_next',
]);

$GLOBALS['redis'] = [];
$GLOBALS['locks'] = [];
$GLOBALS['builds'] = [];
function ap_db_masto_owner_user_id(): int { return 1; }
function ap_masto_home_algorithm_enabled(int $owner): bool { return false; }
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
    ($GLOBALS['finish_other'] ?? static function (): void {})();
    return $fetch();
}
function ap_req_deadline_start(int $ms): void { $GLOBALS['deadline'] = $ms; }
/** Fake page: $limit statuses, ids counting down from the cursor. */
function smoke_page(int $limit, ?string $maxId): array
{
    $top = $maxId === null ? 1000 : (int) $maxId - 1;
    $out = [];
    for ($i = 0; $i < $limit; $i++) {
        $out[] = ['id' => (string) ($top - $i), 'created_at' => '2026-12-13T00:00:00.000Z'];
    }
    return $out;
}
function ap_masto_home_api_build(int $limit, ?string $maxId, ?string $sinceId, array $chronoExtra): array
{
    $GLOBALS['builds'][] = $maxId ?? 'head';
    $page = smoke_page($limit, $maxId);
    if ($maxId === null) {
        $chronoExtra['algorithm_enabled'] = false;
        ap_redis_json_set(ap_masto_timeline_cache_key('/api/v1/timelines/home', $limit, null, $chronoExtra), [
            'created_at' => time(), 'body' => json_encode($page), 'link' => '', 'algorithm_enabled' => false,
        ], 600);
    }
    return $page;
}

$fails = 0;
$check = static function (bool $ok, string $label) use (&$fails): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fails++;
};
$extra = ['mode' => 'chrono-v3'];
$headKey = ap_masto_timeline_cache_key('/api/v1/timelines/home', 40, null, $extra + ['algorithm_enabled' => false]);

// Defaults and switches.
putenv('VAAK_MASTO_HOME_STALE_SECS');
putenv('VAAK_MASTO_HOME_AHEAD_SECS');
$check(ap_masto_home_stale_secs() === 600 && ap_masto_home_ahead_secs() === 600, 'defaults 600 s');
putenv('VAAK_MASTO_HOME_STALE_SECS=0');
$check(ap_masto_home_stale_secs() === 0, 'stale window off');
putenv('VAAK_MASTO_HOME_STALE_SECS=99999');
$check(ap_masto_home_stale_secs() === 3600, 'stale window capped at an hour');
putenv('VAAK_MASTO_HOME_STALE_SECS');

// cache_try: a fresh head entry is served; a stale one only inside the stale window, with the hook.
$GLOBALS['redis'][$headKey] = ['created_at' => time() - 10, 'body' => '[{"id":"5"}]', 'link' => '', 'algorithm_enabled' => false];
$code = 'return ap_masto_timeline_cache_try("/api/v1/timelines/home", 40, null, null, ' . var_export($extra, true) . ', 45, 600, static function () { echo "HOOK"; });';
$runTry = static function (array $entry) use ($code, $headKey): string {
    // cache_try exits after answering: run it in a child PHP process.
    $script = '<?php ob_start(); require ' . var_export(__DIR__ . '/migration-reference-functions.php', true) . ';'
        . 'reference_load(' . var_export(dirname(__DIR__) . '/ap-mastodon.php', true) . ', ["ap_masto_timeline_cache_try","ap_masto_timeline_body_drop_deleted_bsky","ap_masto_timeline_cache_key","ap_masto_timeline_cache_dir"]);'
        . 'function ap_db_masto_owner_user_id(): int { return 1; }'
        . 'function ap_masto_home_algorithm_enabled(int $o): bool { return false; }'
        . '$GLOBALS["e"] = ' . var_export([$headKey => $entry], true) . ';'
        . 'function ap_redis_json_get(string $k): ?array { return $GLOBALS["e"][$k] ?? null; }'
        . '$r = (function () { ' . $code . ' })(); $o = ob_get_clean(); echo $o . ($r ? "" : "MISS");';
    $f = tempnam(sys_get_temp_dir(), 'swr');
    file_put_contents($f, $script);
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($f) . ' 2>&1');
    unlink($f);
    return $out;
};
$out = $runTry(['created_at' => time() - 10, 'body' => '[{"id":"5"}]', 'link' => '', 'algorithm_enabled' => false]);
$check(str_contains($out, '[{"id":"5"}]') && !str_contains($out, 'HOOK'), 'fresh head is served without a rebuild: ' . trim($out));
$out = $runTry(['created_at' => time() - 300, 'body' => '[{"id":"6"}]', 'link' => '', 'algorithm_enabled' => false]);
$check(str_starts_with($out, 'HOOK') && str_contains($out, '[{"id":"6"}]'), 'stale head is served and the rebuild hook runs: ' . trim($out));
$out = $runTry(['created_at' => time() - 700, 'body' => '[{"id":"7"}]', 'link' => '', 'algorithm_enabled' => false]);
$check(trim($out) === 'MISS', 'head older than the stale window misses: ' . trim($out));

// Head builds: one build; a concurrent request waits for it.
$GLOBALS['redis'] = [];
$GLOBALS['builds'] = [];
$build = static fn (): array => ap_masto_home_api_build(40, null, null, $extra);
$page = ap_masto_home_head_build_once(40, $extra, $build);
$check(count($page) === 40 && $GLOBALS['builds'] === ['head'], 'head build runs once');
$check($GLOBALS['locks'] === [], 'head lock released');
$GLOBALS['builds'] = [];
$GLOBALS['redis'] = [];
$GLOBALS['locks'][ap_masto_home_head_lock_key(40)] = true; // another request is building
$GLOBALS['finish_other'] = static function () use ($extra): void {
    ap_masto_home_api_build(40, null, null, $extra);
    $GLOBALS['finish_other'] = null;
};
$shared = ap_masto_home_head_build_once(40, $extra, static function (): array {
    $GLOBALS['builds'][] = 'second';
    return [];
});
$check(count($shared) === 40 && $GLOBALS['builds'] === ['head'], 'concurrent head request uses the running build');
unset($GLOBALS['locks'][ap_masto_home_head_lock_key(40)]);

// Warm next: a full page builds the following page into the page cache once.
$GLOBALS['builds'] = [];
$GLOBALS['redis'] = [];
ap_masto_home_warm_next(40, smoke_page(40, null));
$nextKey = ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '961', []);
$cached = ap_masto_timeline_page_cache_get($nextKey);
$check($GLOBALS['builds'] === ['961'] && is_array($cached) && $cached['first'] === '960' && $cached['last'] === '921', 'next page warmed into the page cache');
$check(($GLOBALS['deadline'] ?? 0) === 15000, 'background work gets its own deadline');
ap_masto_home_warm_next(40, smoke_page(40, null));
$check($GLOBALS['builds'] === ['961'], 'an already warmed page is not built again');
$GLOBALS['builds'] = [];
ap_masto_home_warm_next(40, smoke_page(12, null));
$check($GLOBALS['builds'] === [], 'a short page (end of Home) warms nothing');
putenv('VAAK_MASTO_HOME_AHEAD_SECS=0');
ap_masto_home_warm_next(40, smoke_page(40, '500'));
$check($GLOBALS['builds'] === [], 'VAAK_MASTO_HOME_AHEAD_SECS=0 turns warming off');
putenv('VAAK_MASTO_HOME_AHEAD_SECS');
$GLOBALS['locks']['tl-page-build:' . ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '461', [])] = true;
ap_masto_home_warm_next(40, smoke_page(40, '501'));
$check($GLOBALS['builds'] === [], 'a page another request is building is left alone');

// Stale refresh: rebuilds the head once and warms the page after it.
$GLOBALS['builds'] = [];
$GLOBALS['redis'] = [];
$GLOBALS['locks'] = [];
ap_masto_home_refresh_after_response(40, $extra);
$check($GLOBALS['builds'] === ['head', '961'], 'stale refresh rebuilds head and warms page 2');
$GLOBALS['builds'] = [];
$GLOBALS['locks'][ap_masto_home_head_lock_key(40)] = true;
ap_masto_home_refresh_after_response(40, $extra);
$check($GLOBALS['builds'] === [], 'stale refresh skips while a head build runs');


echo $fails === 0 ? "masto-home-swr-smoke: ok\n" : "masto-home-swr-smoke: {$fails} failed\n";
exit($fails === 0 ? 0 : 1);
