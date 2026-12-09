<?php
declare(strict_types=1);
/**
 * Search no longer indexes new posts before it runs: one request every few
 * seconds (shared Redis lock) does that after its response is sent.
 * VAAK_SEARCH_INDEX_INLINE=1 keeps the old inline run.
 */
// Only this one function is loaded, so the index runner can be stubbed.
$source = (string) file_get_contents(dirname(__DIR__) . '/ap-search-native.php');
if (!preg_match('/^function ap_search_native_prepare_index\(\): void\n\{.*?^\}\n/ms', $source, $match)) {
    fwrite(STDERR, "ap_search_native_prepare_index not found\n");
    exit(1);
}
eval($match[0]);

$GLOBALS['ran'] = 0;
$GLOBALS['locks'] = [];
function ap_search_native_prepare_index_now(): void
{
    $GLOBALS['ran']++;
}
function ap_redis_lock(string $key, int $ttl = 30): bool
{
    if (isset($GLOBALS['locks'][$key])) {
        return false;
    }
    $GLOBALS['locks'][$key] = $ttl;
    return true;
}

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

putenv('VAAK_SEARCH_INDEX_INLINE');
ap_search_native_prepare_index();
check($GLOBALS['ran'] === 0, 'nothing is indexed before the search runs');
check(($GLOBALS['locks']['search-index-prepare:v1'] ?? 0) === 5, 'takes the shared 5 s lock');
ap_search_native_prepare_index();
check(count($GLOBALS['locks']) === 1 && $GLOBALS['ran'] === 0, 'a second call in the same request does nothing');

register_shutdown_function(static function () use (&$checks): void {
    if ($GLOBALS['ran'] !== 1) {
        fwrite(STDERR, "deferred index run did not happen once after the response\n");
        exit(1);
    }
    echo "search-index-deferred-smoke ok (" . ($GLOBALS['checks'] + 1) . " checks)\n";
});
