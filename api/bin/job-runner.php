#!/usr/bin/env php
<?php
/**
 * VAAK background job runner (see api/ap-jobs.php).
 *
 *   php api/bin/job-runner.php            run (systemd: vaak-job-runner.service)
 *   php api/bin/job-runner.php --status   queue lengths, today's counts, last dead jobs
 *
 * VAAK_JOB_SLOTS (default 2) jobs at once; VAAK_JOB_LOG for job output
 * (default /var/log/mkultra/vaak-jobs.log); VAAK_JOB_SCHEDULE lists the
 * scheduled types this runner starts (default none; see ap-jobs.php).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
$api = dirname(__DIR__);
require_once $api . '/ap-redis.php';
require_once $api . '/ap-job-runner.php';
if (is_file($api . '/ap-db.php')) {
    // ap_php_cli_binary() and the same environment the old spawns had.
    require_once $api . '/ap-db.php';
}

if (in_array('--status', $argv, true)) {
    $redis = ap_jobs_redis();
    if (!$redis) {
        fwrite(STDERR, "Redis queue database is not reachable\n");
        exit(1);
    }
    $beat = $redis->get(AP_JOBS_PREFIX . 'heartbeat');
    echo 'runner: ' . (is_string($beat) ? 'live ' . $beat : 'NOT RUNNING (kicks use the old nohup path)') . "\n";
    foreach (AP_JOBS_QUEUES as $q) {
        printf("queue %-8s %d waiting\n", $q, (int) $redis->lLen(AP_JOBS_PREFIX . 'q:' . $q));
    }
    printf("delayed %d, dead %d\n\n", (int) $redis->zCard(AP_JOBS_PREFIX . 'delayed'), (int) $redis->lLen(AP_JOBS_PREFIX . 'dead'));
    $stats = $redis->hGetAll(AP_JOBS_PREFIX . 'stats:' . gmdate('Ymd'));
    $rows = [];
    foreach (is_array($stats) ? $stats : [] as $f => $v) {
        [$type, $stat] = array_pad(explode('|', (string) $f, 2), 2, '');
        $rows[$type][$stat] = (int) $v;
    }
    ksort($rows);
    printf("%-21s %6s %6s %7s %6s %5s %5s %8s %8s\n", 'today (UTC)', 'ok', 'fail', 'timeout', 'retry', 'dead', 'busy', 'avg ms', 'max ms');
    foreach ($rows as $type => $r) {
        $n = ($r['ok'] ?? 0) + ($r['fail'] ?? 0) + ($r['timeout'] ?? 0);
        printf("%-21s %6d %6d %7d %6d %5d %5d %8d %8d\n", $type, $r['ok'] ?? 0, $r['fail'] ?? 0, $r['timeout'] ?? 0,
            $r['retry'] ?? 0, $r['dead'] ?? 0, $r['busy'] ?? 0, $n > 0 ? intdiv($r['ms'] ?? 0, $n) : 0, $r['max'] ?? 0);
    }

    // Schedules: on/off as the live runner reported it in its heartbeat
    // (it reads VAAK_JOB_SCHEDULE from its unit and /etc/mkultra/vaak.env).
    $reg = ap_jobs_registry();
    $hb = is_string($beat) ? json_decode($beat, true) : null;
    $on = is_array($hb) && is_array($hb['schedule'] ?? null) ? array_map('strval', $hb['schedule']) : [];
    $last = $redis->hGetAll(AP_JOBS_PREFIX . 'sched:last');
    $ok = $redis->hGetAll(AP_JOBS_PREFIX . 'sched:ok');
    $ago = static fn($ts): string => is_numeric($ts) ? (time() - (int) $ts) . 's ago' : '-';
    echo "\nschedules" . (is_array($hb) ? '' : ' (runner not running, so none are on)') . ":\n";
    printf("  %-21s %-4s %-12s %-12s %-12s\n", 'type', 'on', 'runs', 'last queued', 'last ok');
    foreach ($reg as $type => $def) {
        if (!ap_jobs_is_scheduled($def)) {
            continue;
        }
        $when = isset($def['every']) ? 'every ' . $def['every'] . 's' : 'at ' . $def['at'];
        printf("  %-21s %-4s %-12s %-12s %-12s\n", $type, in_array($type, $on, true) ? 'yes' : 'no', $when,
            $ago($last[$type] ?? null), $ago($ok[$type] ?? null));
    }
    $dead = $redis->lRange(AP_JOBS_PREFIX . 'dead', 0, 9);
    if (is_array($dead) && $dead !== []) {
        echo "\nlast dead jobs:\n";
        foreach ($dead as $raw) {
            $j = json_decode((string) $raw, true);
            if (is_array($j)) {
                printf("  %s %s %s (%s)\n", gmdate('Y-m-d H:i', (int) ($j['failed_at'] ?? 0)), $j['type'] ?? '?',
                    substr(implode(' ', (array) ($j['args'] ?? [])), 0, 80), $j['last_error'] ?? '');
            }
        }
    }
    exit(0);
}

try {
    $counts = ap_jobs_run_loop();
    fwrite(STDOUT, sprintf("[%s] job runner stopped ok=%d fail=%d timeout=%d\n", gmdate('c'), $counts['ok'], $counts['fail'], $counts['timeout']));
} catch (Throwable $e) {
    fwrite(STDERR, '[' . gmdate('c') . '] job runner: ' . $e->getMessage() . "\n");
    exit(1);
}
