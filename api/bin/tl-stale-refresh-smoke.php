<?php
declare(strict_types=1);
/**
 * A stale ranked timeline index is served at once and refreshed in the
 * background: Home through the native owner_rewarm job, Local/Federated (or
 * Home with the queue down) through the PHP warm after the response. One
 * refresh per owner and view while the lock is held.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', ['admin_tl_refresh_stale_ranked', 'admin_tl_stale_serve_secs']);

$GLOBALS['locks'] = [];
$GLOBALS['jobs'] = [];
$GLOBALS['warms'] = [];
$GLOBALS['queue_up'] = true;
function admin_owner_user_id(): int { return 7; }
function ap_redis_lock(string $key, int $ttl = 30): bool
{
    if (isset($GLOBALS['locks'][$key])) {
        return false;
    }
    $GLOBALS['locks'][$key] = $ttl;
    return true;
}
function ap_timeline_fanout_enqueue(array $job): bool
{
    if (!$GLOBALS['queue_up']) {
        return false;
    }
    $GLOBALS['jobs'][] = $job;
    return true;
}
function admin_tl_schedule_ranked_warm(string $view, array $following, string $cacheKey, string $lockKey): void
{
    $GLOBALS['warms'][] = [$view, $cacheKey, $lockKey];
}

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

check(admin_tl_stale_serve_secs() > 300, 'stale window is longer than the fresh window');

admin_tl_refresh_stale_ranked('home', [], 'v13_home_u7_a1_x');
check($GLOBALS['jobs'] === [['op' => 'owner_rewarm', 'owner' => 7]], 'home queues the native rebuild');
check($GLOBALS['warms'] === [], 'home does not also run the PHP warm');

admin_tl_refresh_stale_ranked('home', [], 'v13_home_u7_a1_x');
check(count($GLOBALS['jobs']) === 1, 'second stale hit inside the lock window queues nothing');

admin_tl_refresh_stale_ranked('local', [], 'v13_local_u7_ana_x');
check(count($GLOBALS['warms']) === 1 && $GLOBALS['warms'][0][0] === 'local', 'local uses the PHP warm after the response');
check(str_starts_with($GLOBALS['warms'][0][2], 'tl-rebuild:7:local:'), 'local warm shares the rebuild lock name');

$GLOBALS['locks'] = [];
$GLOBALS['queue_up'] = false;
admin_tl_refresh_stale_ranked('home', [], 'v13_home_u7_a1_x');
check(count($GLOBALS['warms']) === 2 && $GLOBALS['warms'][1][0] === 'home', 'home falls back to the PHP warm when the queue is down');

$GLOBALS['locks'] = [];
admin_tl_refresh_stale_ranked('home', [], '');
check(count($GLOBALS['warms']) === 2, 'no cache key, no refresh');

echo "tl-stale-refresh-smoke ok ({$checks} checks)\n";
