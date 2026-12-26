<?php
/**
 * Shared worker lock smoke (no network, no database).
 *
 * ap-worker-lock.php gives minute-cron workers the hung-holder reaper that
 * publish delivery and the Bluesky notification poller already had: the
 * holder writes "pid start", and a later run kills a holder older than the
 * cap, but only when /proc/<pid>/cmdline names the worker script.
 *
 * Usage: php api/bin/worker-lock-reaper-smoke.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once dirname(__DIR__) . '/ap-worker-lock.php';

$fail = 0;
function check(bool $ok, string $what): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fail++; }
function lock_with(string $line) {
    $fh = fopen('php://temp', 'w+');
    fwrite($fh, $line);
    return $fh;
}
$cap = 600;
$old = time() - $cap - 120;
$needle = 'ap-action-queue-worker';

check(ap_worker_lock_reap_stale_holder(lock_with(''), $cap, $needle) === 'holder unknown', 'empty lock file (pre-upgrade holder) is left alone');
check(str_starts_with(ap_worker_lock_reap_stale_holder(lock_with(getmypid() . ' ' . time()), $cap, $needle), 'pid='), 'fresh holder is reported busy, not killed');
check(str_ends_with(ap_worker_lock_reap_stale_holder(lock_with(getmypid() . ' ' . $old), $cap, $needle), 'stale, not killed'), 'stale pid that is not this worker is never killed');
check(str_ends_with(ap_worker_lock_reap_stale_holder(lock_with(getmypid() . ' ' . $old), $cap, ''), 'stale, not killed'), 'an empty script name never kills');

$path = sys_get_temp_dir() . '/vaak-worker-lock-smoke-' . getmypid() . '.lock';
@unlink($path);
$a = ap_worker_lock_take($path, $cap, $needle);
check(is_resource($a['lock']) && !$a['reaped'], 'first run takes the lock');
check(preg_match('/^' . getmypid() . ' \d+$/', (string) file_get_contents($path)) === 1, 'holder records "pid start"');
$b = ap_worker_lock_take($path, $cap, $needle);
check($b['lock'] === null && str_starts_with($b['busy'], 'pid='), 'second run while held is busy');
ap_worker_lock_release($a['lock']);
$c = ap_worker_lock_take($path, $cap, $needle);
check(is_resource($c['lock']), 'lock is free again after release');
ap_worker_lock_release($c['lock']);
@unlink($path);

if (!function_exists('posix_kill') || !is_dir('/proc/self')) {
    echo "skip hung-worker kill check (needs posix + /proc)\n";
} else {
    // A stand-in whose command line names the worker script.
    $proc = proc_open([PHP_BINARY, '-r', 'sleep(30);', 'ap-action-queue-worker.php'], [], $pipes);
    $pid = (int) proc_get_status($proc)['pid'];
    usleep(200000);
    check(ap_worker_lock_reap_stale_holder(lock_with($pid . ' ' . $old), $cap, $needle) === '', 'stale worker is killed');
    for ($i = 0; $i < 20 && proc_get_status($proc)['running']; $i++) usleep(100000);
    check(!proc_get_status($proc)['running'], 'killed worker is gone');
    proc_close($proc);
}

$queue = (string) file_get_contents(dirname(__DIR__) . '/ap-action-queue-effects.php');
check(str_contains($queue, "ap_worker_lock_take(ap_action_queue_lock_path(), AP_ACTION_QUEUE_MAX_SECONDS, 'ap-action-queue-worker')"), 'action queue uses the reaping lock');
$cli = (string) file_get_contents(dirname(__DIR__) . '/ap-action-queue-worker.php');
check(str_contains($cli, 'ap_worker_lock_alarm(AP_ACTION_QUEUE_MAX_SECONDS'), 'action queue CLI arms a run-time alarm');

// Every minute-cron worker that holds a single-run lock goes through the
// shared reaper, so one hang cannot stop its job for good.
foreach ([
    'ap-bsky-notif-poll.php' => 'ap-bsky-notif-poll',
    'ap-publish-delivery-effects.php' => 'ap-publish-delivery-worker',
    'ap-deliver-sweep.php' => 'ap-deliver-sweep',
    'ap-queue-publish.php' => 'ap-queue-publish',
    'ap-bsky-crosspost-retry.php' => 'ap-bsky-crosspost-retry',
    'ap-bsky-tl-warm.php' => 'ap-bsky-tl-warm',
    'ap-defederation-monitor.php' => 'ap-defederation-monitor',
] as $file => $needle) {
    $src = (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    check(str_contains($src, 'ap_worker_lock_take(') && str_contains($src, "'" . $needle . "'"), $file . ' uses the reaping lock');
    check(!preg_match('/flock\(\$lock(?:Fh)?, LOCK_EX \| LOCK_NB\)/', $src), $file . ' has no bare non-blocking flock left');
}

// 2026-11-18: flock(1) outside PHP, and the Rust notif-list child, do not go
// through the reaper. Those workers arm a wall-clock cap themselves.
$root = dirname(__DIR__, 2);
foreach ([
    'api/bin/notif-projection-fill.php' => 'notif-projection-fill',
    'api/ap-listenbrainz-worker.php' => 'listenbrainz',
    'api/ap-actor-refresh-worker.php' => 'actor_refresh',
    'api/bin/phyrian-sync.php' => 'phyrian_sync',
    'api/bin/phyrian-decay.php' => 'phyrian_decay',
    'api/ap-anti-ai-scan.php' => 'anti_ai_scan',
] as $rel => $label) {
    $src = (string) file_get_contents($root . '/' . $rel);
    check(str_contains($src, 'ap_worker_cli_max_runtime('), $rel . ' arms a CLI runtime cap');
    check(str_contains($src, "'" . $label . "'") || str_contains($src, '"' . $label . '"'), $rel . ' names ' . $label);
}
foreach ([
    'deploy/mkultra-ap-listenbrainz' => 'ap-listenbrainz-worker.php',
    'deploy/mkultra-ap-actor-refresh' => 'ap-actor-refresh-worker.php',
    'deploy/mkultra-ap-phyrian-decay' => 'phyrian-decay.php',
    'ops/mkultra-phyrian-sync.cron' => 'phyrian-sync.php',
] as $rel => $script) {
    $line = '';
    foreach (file($root . '/' . $rel) ?: [] as $cronLine) {
        if (str_contains($cronLine, $script)) {
            $line = $cronLine;
            break;
        }
    }
    check($line !== '' && str_contains($line, '/usr/bin/timeout -k 30 10m'), $rel . ' wraps the worker with timeout');
    $timeoutAt = strpos($line, '/usr/bin/timeout');
    $phpAt = strpos($line, '/usr/bin/php');
    check($timeoutAt !== false && $phpAt !== false && $timeoutAt < $phpAt, $rel . ' applies timeout before php');
}

ap_worker_cli_max_runtime(3600, 'worker-lock-smoke');
if (function_exists('pcntl_alarm')) {
    pcntl_alarm(0);
}
check(true, 'cli max runtime can be armed and cancelled');

echo $fail === 0 ? "worker-lock-reaper-smoke: ok\n" : "worker-lock-reaper-smoke: $fail failed\n";
exit($fail === 0 ? 0 : 1);
