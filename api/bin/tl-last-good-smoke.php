<?php
declare(strict_types=1);
/**
 * "Last good" ranked index: every ranked write also fills one slot per owner,
 * view and algorithm mode, outside the follow-set hash and the server-wide
 * generation, so a follow change or a global clear still has a list to paint
 * while the exact key rebuilds. Key format is pinned to vaak-worker
 * redis_util::last_good_key (test last_good_key_matches_php).
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', [
    'admin_tl_last_good_secs',
    'admin_tl_last_good_key',
    'admin_tl_last_good_put',
    'admin_tl_last_good_get',
    'admin_tl_ranked_rows',
]);
reference_load(dirname(__DIR__) . '/ap-redis.php', ['ap_timeline_last_good_drop']);

$GLOBALS['redis'] = [];
function ap_redis_json_set(string $key, array $value, int $ttl): bool
{
    $GLOBALS['redis'][$key] = ['v' => $value, 'ttl' => $ttl];
    return true;
}
function ap_redis_json_get(string $key): ?array
{
    return $GLOBALS['redis'][$key]['v'] ?? null;
}
function ap_redis_delete(string ...$keys): void
{
    foreach ($keys as $key) {
        unset($GLOBALS['redis'][$key]);
    }
}

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

putenv('VAAK_TL_LAST_GOOD_SECS');
check(admin_tl_last_good_secs() === 604800, 'last good window defaults to a week');
putenv('VAAK_TL_LAST_GOOD_SECS=0');
admin_tl_last_good_put('v13_home_u5_aon_x', ['ts' => time(), 'ranked' => [['k' => 'outbox', 'id' => 'a']]]);
check(!isset($GLOBALS['redis']['vaak:timeline:last-good:v1:5:home:aon']) && admin_tl_last_good_get('v13_home_u5_aon_x') === null, '0 turns it off');
putenv('VAAK_TL_LAST_GOOD_SECS');

check(admin_tl_last_good_key('v13_home_u1_aon_73c8dea2') === 'vaak:timeline:last-good:v1:1:home:aon', 'home key');
check(admin_tl_last_good_key('v13_local_u12_ana_e3b0c442') === 'vaak:timeline:last-good:v1:12:local:ana', 'local key');
check(admin_tl_last_good_key('v13_feed_u3_aoff_x') === 'vaak:timeline:last-good:v1:3:feed:aoff', 'feed key');
foreach (['', 'v13_home_u0_aon_x', 'v13_home_u1_aon', 'v13_bsky_u1_aon_x', 'v13_home_u1_a1_x'] as $bad) {
    check(admin_tl_last_good_key($bad) === '', 'no slot for ' . $bad);
}

$rows = [['k' => 'outbox', 'id' => 'https://mkultra.monster/users/a/notes/1', 's' => 'outbox'], ['k' => '', 'id' => 'x']];
admin_tl_last_good_put('v13_home_u7_aon_oldfollows', ['ts' => time(), 'ranked' => $rows]);
$slot = $GLOBALS['redis']['vaak:timeline:last-good:v1:7:home:aon'] ?? null;
check(is_array($slot) && $slot['ttl'] === admin_tl_last_good_secs(), 'put writes the slot with the window as TTL');
check(($slot['v']['logical'] ?? '') === 'v13_home_u7_aon_oldfollows', 'slot names the list it copied');

$got = admin_tl_last_good_get('v13_home_u7_aon_newfollows');
check($got === [['k' => 'outbox', 'id' => 'https://mkultra.monster/users/a/notes/1', 't' => 0, 's' => 'outbox']], 'a new follow set reads the previous list, cleaned');
check(admin_tl_last_good_get('v13_home_u7_aoff_newfollows') === null, 'algorithm off never reads the ranked slot');
check(admin_tl_last_good_get('v13_home_u8_aon_newfollows') === null, 'another owner reads nothing');

$GLOBALS['redis']['vaak:timeline:last-good:v1:7:home:aon']['v']['ts'] = time() - admin_tl_last_good_secs() - 5;
check(admin_tl_last_good_get('v13_home_u7_aon_newfollows') === null, 'too old is a miss');

admin_tl_last_good_put('v13_home_u7_aon_x', ['ts' => time(), 'ranked' => $rows]);
admin_tl_last_good_put('v13_local_u7_ana_x', ['ts' => time(), 'ranked' => $rows]);
admin_tl_last_good_put('v13_home_u9_aon_x', ['ts' => time(), 'ranked' => $rows]);
ap_timeline_last_good_drop(7);
check(admin_tl_last_good_get('v13_home_u7_aon_x') === null && admin_tl_last_good_get('v13_local_u7_ana_x') === null, 'drop clears every view of the owner');
check(admin_tl_last_good_get('v13_home_u9_aon_x') !== null, 'drop leaves other owners alone');

echo "tl-last-good-smoke ok ({$checks} checks)\n";
