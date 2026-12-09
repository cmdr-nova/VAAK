<?php
declare(strict_types=1);
/**
 * A cold ranked index on a full Home/Local/Federated load no longer rebuilds
 * before paint: the page paints, one background warm is scheduled, and the
 * client fills (Mastodon answers 206 and polls the same way).
 * VAAK_TL_FULL_PAGE_INLINE_REBUILD=1 restores the inline rebuild.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', ['admin_tl_full_page_lean_seed', 'admin_tl_full_page_inline_rebuild']);

$GLOBALS['inline'] = 0;
$GLOBALS['scheduled'] = [];
$GLOBALS['unlocked'] = [];
function admin_tl_lean_ranked_warm(string $view, array $following, string $key): void
{
    $GLOBALS['inline']++;
    $GLOBALS['seed'] = [['k' => 'outbox', 'id' => 'a']];
}
function admin_tl_cache_get(string $key, int $ttl = 300): ?array
{
    return $GLOBALS['seed'] ?? null;
}
function admin_tl_schedule_ranked_warm(string $view, array $following, string $key, string $lock): void
{
    $GLOBALS['scheduled'][] = [$view, $key, $lock];
}
function ap_redis_unlock(string $key): void
{
    $GLOBALS['unlocked'][] = $key;
}

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}
function reset_page(): void
{
    $GLOBALS['isPartial'] = false;
    $GLOBALS['view'] = 'home';
    $GLOBALS['adminTlCacheKey'] = 'v13_home_u7_aon_x';
    $GLOBALS['adminTlStampedeLock'] = 'tl-rebuild:7:home:abc';
    $GLOBALS['following'] = [];
    $GLOBALS['adminTlRankedCached'] = null;
    $GLOBALS['adminTlFromCache'] = true;
    $GLOBALS['adminTlCachedHasMore'] = false;
    $GLOBALS['tlLimit'] = 20;
    $GLOBALS['adminTlFullPageDefer'] = false;
    $GLOBALS['vaakOwnerId'] = 7;
    $GLOBALS['inline'] = 0;
    $GLOBALS['scheduled'] = [];
    $GLOBALS['unlocked'] = [];
    unset($GLOBALS['seed']);
}

putenv('VAAK_TL_FULL_PAGE_INLINE_REBUILD');
reset_page();
admin_tl_full_page_lean_seed(false);
check($GLOBALS['inline'] === 0, 'no rebuild before paint by default');
check($GLOBALS['adminTlFullPageDefer'] === true && $GLOBALS['adminTlRankedCached'] === [], 'page paints empty and asks the client to fill');
check(count($GLOBALS['scheduled']) === 1 && $GLOBALS['scheduled'][0][2] === 'tl-rebuild:7:home:abc', 'one background warm under the held lock name');
check($GLOBALS['unlocked'] === ['tl-rebuild:7:home:abc'], 'request lock released');

reset_page();
admin_tl_full_page_lean_seed(true);
check($GLOBALS['inline'] === 0 && $GLOBALS['scheduled'] === [], 'cache hit does nothing');

putenv('VAAK_TL_FULL_PAGE_INLINE_REBUILD=1');
reset_page();
admin_tl_full_page_lean_seed(false);
check($GLOBALS['inline'] === 1, 'switch brings back the inline rebuild');
check($GLOBALS['adminTlFullPageDefer'] === false && $GLOBALS['adminTlRankedCached'] !== [], 'rebuilt list paints');
check($GLOBALS['scheduled'] === [], 'no extra warm after a good rebuild');
putenv('VAAK_TL_FULL_PAGE_INLINE_REBUILD');

echo "tl-full-page-no-inline-rebuild-smoke ok ({$checks} checks)\n";
