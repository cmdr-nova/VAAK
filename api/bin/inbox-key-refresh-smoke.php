<?php
declare(strict_types=1);
// Isolate the production PHP helpers from the host inbox and Redis.
require __DIR__ . '/migration-reference-functions.php';
require dirname(__DIR__) . '/ap-tmp-retention.php';
define('AP_INBOX_KEY_CACHE_DIR', sys_get_temp_dir() . '/vaak-key-' . bin2hex(random_bytes(8)));
const AP_INBOX_KEY_NEG_CACHE_TTL = 900;
function ap_key_neg_cache_shared(string $op, string $id, string $payload): void {}
function ap_key_neg_cache_shared_get(string $id): ?array { return null; }
reference_load(dirname(__DIR__) . '/ap-inbox.php', [
    'ap_inbox_key_cache_lock', 'ap_inbox_key_cache_publish', 'ap_inbox_key_cache_remove',
    'ap_key_neg_cache_path', 'ap_key_neg_cache_get', 'ap_key_neg_cache_set',
]);
function key_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$dir = AP_INBOX_KEY_CACHE_DIR;
key_check(mkdir($dir, 0700), 'isolated cache');
$cutoff = time() - 48 * 3600;
$pattern = ap_tmp_cache_targets()['/tmp/ap-inbox-keys'];
$sweep = static fn () => ap_tmp_cache_rollback($dir, $pattern, $cutoff, false);
foreach (['pem','neg','owner'] as $ext) {
    $path = "$dir/" . str_repeat('c',64) . ".$ext";
    key_check(ap_inbox_key_cache_publish($path, 'old'), 'create');
    touch($path, $cutoff);
    $writer = ap_inbox_key_cache_lock($path);
    key_check($writer && $sweep() === [0,0], 'PHP cleanup skips refresh');
    key_check(!ap_inbox_key_cache_publish($path, 'contender') && file_get_contents($path) === 'old', 'contention never truncates');
    fclose($writer);

    $reader = fopen($path, 'rb');
    key_check(ap_inbox_key_cache_publish($path, 'new'), 'replace');
    key_check(stream_get_contents($reader) === 'old' && file_get_contents($path) === 'new', 'complete snapshots');
    fclose($reader);
    key_check($sweep() === [0,0], 'refreshed entry survives');

    touch($path, $cutoff);
    $cleaner = fopen($path, 'rb');
    key_check(flock($cleaner, LOCK_EX) && unlink($path), 'cleanup wins');
    key_check(ap_inbox_key_cache_publish($path, 'recreated'), 'publish after unlink');
    fclose($cleaner);
    key_check(file_get_contents($path) === 'recreated', 'new file survives closing detached inode');
    ap_inbox_key_cache_remove($path);
}
$id = 'https://example.invalid/actor#key';
$path = ap_key_neg_cache_path($id);
ap_key_neg_cache_set($id, 'old', 404);
touch($path, $cutoff);
ap_key_neg_cache_set($id, 'new', 410);
ap_inbox_key_cache_remove($path, $cutoff);
key_check(ap_key_neg_cache_get($id)['http'] === 410, 'stale expiry decision cannot remove a refreshed negative');
touch($path, $cutoff);
key_check(ap_key_neg_cache_get($id) === null && !file_exists($path), 'expired negative removed');
touch("$dir/.vaak-key-refresh-Abc123", $cutoff);
key_check($sweep() === [1,0], 'orphaned staging file');
key_check(rmdir($dir), 'no staging or lock files left');
echo "Inbox key refresh PASS\n";
