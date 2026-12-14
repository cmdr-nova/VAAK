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
    'ap_masto_timeline_page_send',
    'ap_masto_timeline_page_respond',
    'ap_masto_timeline_page_cache_put',
    'ap_masto_timeline_link',
    'ap_masto_timeline_base_url',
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
    $GLOBALS['sent'][] = json_encode($statuses, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
/** Cached pages are echoed: collect what was printed. */
function smoke_respond(string $path, int $limit, ?string $maxId, array $extra, callable $build): void
{
    ob_start();
    ap_masto_timeline_page_respond($path, $limit, $maxId, $extra, $build);
    $out = (string) ob_get_clean();
    if ($out !== '') {
        $GLOBALS['sent'][] = $out;
    }
}

$fails = 0;
$check = static function (bool $ok, string $label) use (&$fails): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) $fails++;
};
$builds = 0;
// Media meta is an empty JSON object: a decode/encode round trip would
// turn it into [] and Ice Cubes could not read the repeated page.
$build = static function () use (&$builds): array {
    $builds++;
    return [['id' => (string) (100 + $builds), 'media_attachments' => [['id' => '9', 'meta' => new stdClass()]]]];
};

smoke_respond('/api/v1/timelines/home', 40, null, [], $build);
smoke_respond('/api/v1/timelines/home', 40, null, [], $build);
$check($builds === 2 && $GLOBALS['redis'] === [], 'head pages build every time and are not stored');

$builds = 0;
smoke_respond('/api/v1/timelines/home', 40, '555', [], $build);
smoke_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 1, 'the same scroll page builds once');
$sentPages = $GLOBALS['sent'];
$check(count($sentPages) >= 2 && end($sentPages) === $sentPages[count($sentPages) - 2], 'the repeat sends the same bytes as the first answer');
$check(str_contains((string) end($sentPages), '"meta":{}'), 'empty media meta stays a JSON object on the repeat');
$check($GLOBALS['locks'] === [], 'the build lock is released');

smoke_respond('/api/v1/timelines/home', 40, '556', [], $build);
$check($builds === 2, 'another max_id is its own page');
smoke_respond('/api/v1/timelines/public', 40, '555', ['local' => 'false'], $build);
$check($builds === 3, 'Federated and Home pages do not share entries');
$GLOBALS['owner'] = 2;
smoke_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 4, 'another account never gets this account\'s page');
$GLOBALS['owner'] = 1;

// A request that arrives while the same page is being built waits for it.
$builds = 0;
$key = ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '777', []);
$GLOBALS['locks']['tl-page-build:' . $key] = true;
$GLOBALS['finish_other'] = static function () use ($key): void {
    $GLOBALS['redis'][$key] = ['v' => 2, 'created_at' => time(), 'body' => json_encode([['id' => 'built-by-other']]), 'first' => 'built-by-other', 'last' => 'built-by-other'];
};
smoke_respond('/api/v1/timelines/home', 40, '777', [], $build);
$check($builds === 0 && end($GLOBALS['sent']) === '[{"id":"built-by-other"}]', 'a concurrent repeat waits for the running build');

// The wait ends without a result: build here rather than fail.
$GLOBALS['finish_other'] = null;
$key = ap_masto_timeline_page_cache_key('/api/v1/timelines/home', 40, '778', []);
$GLOBALS['locks']['tl-page-build:' . $key] = true;
smoke_respond('/api/v1/timelines/home', 40, '778', [], $build);
$check($builds === 1, 'a wait that times out still answers');

putenv('VAAK_TL_PAGE_CACHE_SECS=0');
$builds = 0;
smoke_respond('/api/v1/timelines/home', 40, '555', [], $build);
$check($builds === 1, 'VAAK_TL_PAGE_CACHE_SECS=0 turns the cache off');

if ($fails > 0) {
    fwrite(STDERR, "masto-timeline-page-cache-smoke: {$fails} failed\n");
    exit(1);
}
echo "masto-timeline-page-cache-smoke: ok\n";
