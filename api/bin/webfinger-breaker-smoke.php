<?php
declare(strict_types=1);
/**
 * WebFinger misses and dead hosts are remembered for a while, so one slow or
 * dead server cannot hold Search (or a follow) for 16 s on every try.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-inbox.php', [
    'ap_webfinger_miss_secs',
    'ap_webfinger_host_trip',
    'ap_webfinger_host_open_secs',
    'ap_webfinger_miss_key',
    'ap_webfinger_host_key',
    'ap_webfinger_should_skip',
    'ap_webfinger_note_failure',
    'ap_webfinger_note_success',
]);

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

putenv('VAAK_WEBFINGER_MISS_SECS');
check(ap_webfinger_miss_secs() === 300, 'miss window defaults to 5 minutes');
check(!ap_webfinger_should_skip('a@slow.example', 'slow.example'), 'nothing remembered yet');

ap_webfinger_note_failure('a@ok.example', 'ok.example', false);
check(ap_webfinger_should_skip('a@ok.example', 'ok.example'), 'a handle that just failed is skipped');
check(!ap_webfinger_should_skip('b@ok.example', 'ok.example'), 'an HTTP answer (404) never opens the host breaker');
check(($GLOBALS['redis'][ap_webfinger_miss_key('A@OK.example')]['ttl'] ?? 0) === 300, 'miss key ignores case and lasts the window');

ap_webfinger_note_failure('a@slow.example', 'slow.example', true);
check(!ap_webfinger_should_skip('b@slow.example', 'slow.example'), 'one network failure does not open the breaker');
ap_webfinger_note_failure('c@slow.example', 'slow.example', true);
check(ap_webfinger_should_skip('b@slow.example', 'slow.example'), 'two network failures open it for every handle on that host');
check(($GLOBALS['redis'][ap_webfinger_host_key('slow.example')]['ttl'] ?? 0) === 600, 'breaker stays open 10 minutes');

ap_webfinger_note_success('a@slow.example', 'slow.example');
check(!ap_webfinger_should_skip('a@slow.example', 'slow.example'), 'a success clears the handle and the host');

putenv('VAAK_WEBFINGER_MISS_SECS=0');
check(!ap_webfinger_should_skip('a@ok.example', 'ok.example'), '0 turns it off');
$before = count($GLOBALS['redis']);
ap_webfinger_note_failure('z@ok.example', 'ok.example', true);
check(count($GLOBALS['redis']) === $before, 'off writes nothing');
putenv('VAAK_WEBFINGER_MISS_SECS');

echo "webfinger-breaker-smoke ok ({$checks} checks)\n";
