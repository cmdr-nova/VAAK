<?php
declare(strict_types=1);
/**
 * Cheaper Ice Cubes Home and notification polls (api/ap-masto-entities.php):
 * - followed-tag event rows are kept in Redis per owner for
 *   VAAK_MASTO_HOME_TAG_CACHE_SECS (default 180, 0 = off);
 * - an empty Rust answer to a since_id poll is trusted
 *   (VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY=0 turns that off), and the code
 *   path returns [] before the PHP rebuild;
 * - merged Home reads a few spare own posts/boosts, not 4x the cap.
 * No Redis or database: Redis is stubbed in memory.
 */

require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', [
    'ap_masto_followed_tag_event_rows_cached',
    'ap_masto_notifications_trust_axum_empty_since',
]);

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$GLOBALS['redis'] = [];
$GLOBALS['tag_reads'] = 0;
function ap_db_masto_owner_user_id(): int { return (int) ($GLOBALS['owner'] ?? 1); }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['redis'][$key] ?? null; }
function ap_redis_json_set(string $key, array $value, int $ttl): bool { $GLOBALS['redis'][$key] = $value; return true; }
function ap_masto_followed_tag_event_rows(int $limit = 80, ?int $ownerUserId = null): array
{
    $GLOBALS['tag_reads']++;
    return [['id' => 7, 'summary' => '#caturday', 'owner' => ap_db_masto_owner_user_id()]];
}

putenv('VAAK_MASTO_HOME_TAG_CACHE_SECS');
$a = ap_masto_followed_tag_event_rows_cached(10);
$b = ap_masto_followed_tag_event_rows_cached(10);
check($a === $b && $GLOBALS['tag_reads'] === 1, 'second Home build reuses the tag rows');
check(isset($GLOBALS['redis']['vaak:masto:home-tag-rows:v1:1:10']), 'cache key is per owner and cap');
$GLOBALS['owner'] = 2;
$c = ap_masto_followed_tag_event_rows_cached(10);
check($GLOBALS['tag_reads'] === 2 && $c[0]['owner'] === 2, 'another owner never gets these rows');
$GLOBALS['owner'] = 1;
$GLOBALS['redis']['vaak:masto:home-tag-rows:v1:1:10']['ts'] = time() - 181;
ap_masto_followed_tag_event_rows_cached(10);
check($GLOBALS['tag_reads'] === 3, 'old rows are read again');
putenv('VAAK_MASTO_HOME_TAG_CACHE_SECS=0');
ap_masto_followed_tag_event_rows_cached(10);
check($GLOBALS['tag_reads'] === 4, 'cache off reads every time');
putenv('VAAK_MASTO_HOME_TAG_CACHE_SECS');

putenv('VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY');
check(ap_masto_notifications_trust_axum_empty_since(), 'trust empty since poll by default');
putenv('VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY=0');
check(!ap_masto_notifications_trust_axum_empty_since(), 'rollback switch');
putenv('VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY');

$src = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
$fetch = substr($src, strpos($src, 'function ap_masto_notifications_fetch('));
$fetch = substr($fetch, 0, strpos($fetch, "\nfunction "));
$empty = strpos($fetch, "'axum-notif-api-empty'");
$db = strpos($fetch, 'ap_masto_notifications_db_page(');
check($empty !== false && $db !== false && $empty < $db, 'empty since poll returns before the PHP rebuild');
check(str_contains($fetch, "\$axumItems === [] && \$sinceId !== null && \$sinceId !== ''")
    && str_contains($fetch, "(\$maxId === null || \$maxId === '')"), 'only since polls, never head or scroll pages');
$merged = substr($src, strpos($src, 'function ap_masto_timeline_home_merged('));
$merged = substr($merged, 0, strpos($merged, "\nfunction "));
check(str_contains($merged, '$ownFetch = max($ownCap + 3, 6);') && !str_contains($merged, 'max($ownCap * 3, 12)'), 'Home reads a few spare own posts');
check(str_contains($merged, 'ap_masto_followed_tag_event_rows_cached($tagEventCap)'), 'Home uses the cached tag rows');

echo "masto_home_side_reads_smoke_ok checks={$checks}\n";
