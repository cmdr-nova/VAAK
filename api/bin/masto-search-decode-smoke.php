<?php
declare(strict_types=1);
/**
 * Ice Cubes decodes a search reply as a whole: one post whose author has a
 * null header/created_at/locked/bot fails every result (endless spinner).
 * Also: the Relationship follow maps are reused from Redis, keyed by the
 * follow lists, so a follow change makes a fresh key.
 */
require __DIR__ . '/migration-reference-functions.php';
$api = dirname(__DIR__);
$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $GLOBALS['checks']++;
}
reference_load($api . '/ap-masto-entities.php', [
    'ap_masto_search_fill_account', 'ap_masto_search_sanitize_statuses', 'ap_masto_search_sanitize_accounts',
    'ap_masto_relationship_maps',
]);

$thin = ['id' => '5', 'username' => 'al', 'acct' => 'al@x.example', 'avatar' => 'https://x.example/a.png',
    'header' => null, 'created_at' => null, 'locked' => null, 'bot' => null];
$out = ap_masto_search_sanitize_statuses([[
    'id' => '1', 'uri' => 'https://x.example/1', 'account' => $thin,
    'quote' => ['quoted_status' => ['id' => '2', 'account' => $thin]],
]]);
$a = $out[0]['account'];
check(is_string($a['header']) && str_starts_with($a['header'], 'https://'), 'author header filled');
check(is_string($a['created_at']) && $a['created_at'] !== '', 'author created_at filled');
check($a['locked'] === false && $a['bot'] === false, 'author locked/bot are booleans');
check($a['avatar'] === 'https://x.example/a.png', 'real avatar kept');
check($out[0]['quote']['quoted_status']['account']['bot'] === false, 'quoted author filled too');
$acc = ap_masto_search_sanitize_accounts([$thin + ['bot' => 1]]);
check($acc[0]['bot'] === false || $acc[0]['bot'] === true, 'account bot is boolean');

// Relationship maps: built once, then read from Redis until the lists change.
$GLOBALS['redis'] = []; $GLOBALS['builds'] = 0; $GLOBALS['following'] = [['actor_id' => 'https://x.example/users/al']];
function ap_db_masto_owner_user_id(): int { return 1; }
function ap_following_list(): array { return $GLOBALS['following']; }
function ap_followers_list(): array { return [['actor_id' => 'https://y.example/users/bo']]; }
function ap_masto_remote_account_id(string $a): string { $GLOBALS['builds']++; return (string) (crc32($a) % 1000000); }
function ap_redis_json_get(string $k): mixed { return isset($GLOBALS['redis'][$k]) ? json_decode($GLOBALS['redis'][$k], true) : null; }
function ap_redis_json_set(string $k, mixed $v, int $ttl): void { $GLOBALS['redis'][$k] = json_encode($v); }
$m1 = ap_masto_relationship_maps();
$m2 = ap_masto_relationship_maps();
check($GLOBALS['builds'] === 1, 'second call reads the cached maps');
check(isset($m2['following']['https://x.example/users/al']) && isset($m2['followers']['https://y.example/users/bo']), 'cached maps keep the sets');
$id = ap_masto_remote_account_id('https://x.example/users/al');
check(isset($m2['by_id'][$id]), 'cached by_id still answers a string id lookup');
$GLOBALS['following'][] = ['actor_id' => 'https://z.example/users/cy'];
$m3 = ap_masto_relationship_maps();
check(isset($m3['following']['https://z.example/users/cy']), 'a new follow is seen at once (new key)');
echo "masto-search-decode-smoke ok ($checks checks)\n";
