#!/usr/bin/env php
<?php
/**
 * Job runner (api/ap-jobs.php): enqueue falls back without a runner,
 * dedupes, refuses bad args; the loop runs jobs, retries then buries
 * failures, kills a whole process group at the time limit, holds a busy
 * type back; every migrated kick site asks the runner first; schedules
 * stay off until named, fire once per slot, and a held cron lock counts
 * as busy. Needs Redis (skips the live part without it).
 */
declare(strict_types=1);

$api = dirname(__DIR__);
require_once $api . '/ap-redis.php';
require_once $api . '/ap-jobs.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

// The request side must enqueue without loading the execution loop.
check(function_exists('ap_jobs_enqueue'), 'enqueue is available to web callers');
check(!function_exists('ap_jobs_run_loop') && !function_exists('ap_jobs_start')
    && !function_exists('ap_jobs_schedule_tick'), 'request bootstrap excludes runner code');
require_once $api . '/ap-job-runner.php';

// Kick sites ask the runner first and keep their old path as fallback.
$sites = [
    'ap-publish-delivery.php' => "ap_jobs_enqueue('publish-delivery')",
    'ap-r2.php' => "ap_jobs_enqueue('media-warm')",
    'ap-link-preview.php' => "ap_jobs_enqueue('link-preview-warm', [\$url])",
    'ap-masto-entities.php' => "ap_jobs_enqueue('quote-target-warm', [\$objectUrl])",
    'ap-redis-queue-worker.php' => 'ap_jobs_enqueue($jobType)',
];
foreach ($sites as $file => $needle) {
    check(str_contains((string) file_get_contents($api . '/' . $file), $needle), "{$file} enqueues");
}
check(str_contains((string) file_get_contents($api . '/ap-db.php'), "require_once __DIR__ . '/ap-jobs.php';"), 'ap-db loads ap-jobs');

// Registry: every script exists; args checked.
foreach (ap_jobs_registry() as $type => $def) {
    check(is_file($api . '/' . $def['script']), "{$type} script exists");
    check(in_array($def['queue'], AP_JOBS_QUEUES, true), "{$type} queue known");
}
$reg = ap_jobs_registry();
check(ap_jobs_args_ok($reg['publish-delivery'], []), 'drain takes no args');
check(!ap_jobs_args_ok($reg['publish-delivery'], ['x']), 'drain refuses args');
check(ap_jobs_args_ok($reg['link-preview-warm'], ['https://example.com/a?b=c']), 'url ok');
check(!ap_jobs_args_ok($reg['link-preview-warm'], ['http://example.com/']), 'http refused');
check(!ap_jobs_args_ok($reg['link-preview-warm'], ['https://a b']), 'space refused');
check(!ap_jobs_args_ok($reg['link-preview-warm'], ['--limit=999']), 'option refused');
check(!ap_jobs_args_ok($reg['link-preview-warm'], ['https://a', 'https://b']), 'one arg only');

// Schedules: all off by default; same shape as the cron lines.
putenv('VAAK_JOB_SCHEDULE');
check(ap_jobs_schedule_enabled($reg) === [], 'no schedule on by default');
$scheduled = array_keys(array_filter($reg, 'ap_jobs_is_scheduled'));
check(count($scheduled) === 12, 'twelve scheduled types: ' . count($scheduled));
foreach ($scheduled as $type) {
    $def = $reg[$type];
    check($def['queue'] === 'scheduler' && (int) $def['max_running'] === 1 && (int) $def['attempts'] === 1, "{$type} scheduler shape");
    check(!isset($def['arg']), "{$type} takes no caller args");
    check(!isset($def['lock']) || preg_match('#^/tmp/vaak-[a-z-]+\.lock$#', $def['lock']) === 1, "{$type} lock path");
}
foreach (['off', '0', ' ', 'none'] as $v) {
    putenv('VAAK_JOB_SCHEDULE=' . $v);
    check(ap_jobs_schedule_enabled($reg) === [], "'{$v}' is off");
}
putenv('VAAK_JOB_SCHEDULE=all');
check(ap_jobs_schedule_enabled($reg) === $scheduled, 'all = every scheduled type');
putenv('VAAK_JOB_SCHEDULE=listenbrainz, publish-delivery,nope');
check(ap_jobs_schedule_enabled($reg) === ['listenbrainz'], 'list: scheduled types only');
putenv('VAAK_JOB_SCHEDULE');
check(ap_jobs_schedule_slot(['every' => 60], 120) === ap_jobs_schedule_slot(['every' => 60], 179), 'same minute, same slot');
check(ap_jobs_schedule_slot(['every' => 60], 179) !== ap_jobs_schedule_slot(['every' => 60], 180), 'next minute, next slot');
$day = (int) mktime(0, 0, 0, 6, 1, 2026);
check(ap_jobs_schedule_slot(['at' => '04:20'], $day + 4 * 3600 + 19 * 60) === null, 'at: not yet');
check(ap_jobs_schedule_slot(['at' => '04:20'], $day + 4 * 3600 + 20 * 60) === date('Ymd', $day), 'at: due');
check(ap_jobs_schedule_slot(['at' => '04:20'], $day + 4 * 3600 + 20 * 60 + AP_JOBS_AT_GRACE) === null, 'at: missed, not made up');
check(ap_jobs_schedule_slot(['at' => '4:20'], $day + 5 * 3600) === null, 'at: bad time never due');

$redis = @ap_jobs_redis();
if (!$redis) {
    echo "job_runner_smoke_ok checks={$checks} redis=0\n";
    exit(0);
}

// Never touch a Redis where a real runner is live.
if ($redis->exists(AP_JOBS_PREFIX . 'heartbeat')) {
    echo "job_runner_smoke_ok checks={$checks} redis=skipped (a runner is live here)\n";
    exit(0);
}

$GLOBALS['ap_jobs_registry_extra'] = [
    'smoke' => ['script' => 'bin/job-runner-smoke-job.php', 'arg' => '#^(ok|fail|sleep):[a-z0-9]+$#',
        'queue' => 'pull', 'timeout' => 60, 'max_running' => 1, 'attempts' => 2],
    'smoke-slow' => ['script' => 'bin/job-runner-smoke-job.php', 'arg' => '#^sleep:[a-z0-9]+$#',
        'queue' => 'default', 'timeout' => 1, 'max_running' => 1, 'attempts' => 1],
    'smoke-sched' => ['script' => 'bin/job-runner-smoke-job.php', 'args' => ['ok:s'], 'every' => 60,
        'queue' => 'scheduler', 'timeout' => 60, 'max_running' => 1, 'attempts' => 1],
];
$dir = sys_get_temp_dir() . '/job-runner-smoke-' . bin2hex(random_bytes(4));
mkdir($dir);
putenv('JOB_SMOKE_DIR=' . $dir);
$log = $dir . '/jobs.log';
$clean = static function () use ($redis): void {
    foreach ($redis->keys(AP_JOBS_PREFIX . '*') ?: [] as $k) {
        $redis->del($k);
    }
    unset($GLOBALS['ap_jobs_live_memo']);
};
$clean();

// No runner: callers keep their old path.
check(!ap_jobs_enqueue('smoke', ['ok:a']), 'no runner -> false');
putenv('VAAK_JOB_RUNNER=0');
$redis->set(AP_JOBS_PREFIX . 'heartbeat', '{}', ['ex' => 30]);
unset($GLOBALS['ap_jobs_live_memo']);
check(!ap_jobs_enqueue('smoke', ['ok:a']), 'switch off -> false');
putenv('VAAK_JOB_RUNNER');
unset($GLOBALS['ap_jobs_live_memo']);

// Live: queued once however often it is kicked.
check(ap_jobs_enqueue('smoke', ['ok:a']), 'live -> queued');
check(ap_jobs_enqueue('smoke', ['ok:a']), 'duplicate kick -> true');
check((int) $redis->lLen(AP_JOBS_PREFIX . 'q:pull') === 1, 'one copy queued');
check(!ap_jobs_enqueue('smoke', ['--evil']), 'bad arg refused');
check(!ap_jobs_enqueue('nope', []), 'unknown type refused');

// Runs, and a busy type waits for its turn (max_running 1).
check(ap_jobs_enqueue('smoke', ['ok:b']), 'second job queued');
$t = microtime(true);
$c = ap_jobs_run_loop(['once' => true, 'slots' => 2, 'log' => $log]);
check($c['ok'] === 2, 'two jobs ok: ' . json_encode($c));
check(is_file($dir . '/a.done') && is_file($dir . '/b.done'), 'both ran');
check(!$redis->exists(ap_jobs_uniq_key('smoke', ['ok:a'])), 'uniq key dropped at start');
$stats = $redis->hGetAll(AP_JOBS_PREFIX . 'stats:' . gmdate('Ymd'));
check((int) ($stats['smoke|ok'] ?? 0) === 2, 'stats ok');

// Failure: retried with backoff, then dead.
check(ap_jobs_enqueue('smoke', ['fail:c']), 'fail job queued');
$redis->set(AP_JOBS_PREFIX . 'heartbeat', '{}', ['ex' => 30]);
$redis->zAdd(AP_JOBS_PREFIX . 'delayed', time() + 3600, 'placeholder'); // keeps once-mode from waiting
$c = ap_jobs_run_loop(['once' => true, 'max_seconds' => 5, 'log' => $log]);
$redis->zRem(AP_JOBS_PREFIX . 'delayed', 'placeholder');
check($c['fail'] === 1, 'first failure counted');
$delayed = $redis->zRange(AP_JOBS_PREFIX . 'delayed', 0, -1);
check(count($delayed) === 1 && json_decode($delayed[0], true)['attempt'] === 1, 'retry scheduled');
$redis->zAdd(AP_JOBS_PREFIX . 'delayed', time() - 1, $delayed[0]);
$c = ap_jobs_run_loop(['once' => true, 'log' => $log]);
check($c['fail'] === 1 && (int) $redis->lLen(AP_JOBS_PREFIX . 'dead') === 1, 'second failure -> dead');
check(json_decode((string) $redis->lIndex(AP_JOBS_PREFIX . 'dead', 0), true)['last_error'] === 'exit 1', 'dead job keeps its error');

// Time limit kills the job and its child.
check(ap_jobs_enqueue('smoke-slow', ['sleep:d']), 'slow job queued');
$t = microtime(true);
$c = ap_jobs_run_loop(['once' => true, 'log' => $log]);
$took = microtime(true) - $t;
check($c['timeout'] === 1, 'timeout counted: ' . json_encode($c));
check($took < 15, 'killed promptly (' . round($took, 1) . ' s)');
check(!is_file($dir . '/d.done'), 'job did not finish');
usleep(300000);
$child = (int) @file_get_contents($dir . '/d.child');
if (function_exists('posix_kill')) {
    check($child > 0 && !posix_kill($child, 0), 'grandchild killed with the group');
}
check(json_decode((string) $redis->lIndex(AP_JOBS_PREFIX . 'dead', 0), true)['last_error'] === 'timeout', 'timeout -> dead (1 attempt)');

// Schedule: nothing until named; once per slot; skipped while waiting or running.
$reg = ap_jobs_registry();
$now = 1800000000;
check(ap_jobs_schedule_tick($redis, $reg, [], $now) === [], 'tick: all off -> nothing queued');
putenv('VAAK_JOB_SCHEDULE=smoke-sched');
check(ap_jobs_schedule_tick($redis, $reg, ['smoke-sched'], $now) === [], 'tick: running -> skipped');
check(ap_jobs_schedule_tick($redis, $reg, [], $now + 1) === ['smoke-sched'], 'tick: queued');
check(ap_jobs_schedule_tick($redis, $reg, [], $now + 2) === [], 'tick: same slot -> once');
check(ap_jobs_schedule_tick($redis, $reg, [], $now + 61) === [], 'tick: last copy still waiting -> skipped');
check((int) $redis->lLen(AP_JOBS_PREFIX . 'q:scheduler') === 1, 'one scheduled copy');
$c = ap_jobs_run_loop(['once' => true, 'schedule' => false, 'log' => $log]);
check($c['ok'] === 1 && is_file($dir . '/s.done'), 'scheduled job ran: ' . json_encode($c));
check((int) $redis->hGet(AP_JOBS_PREFIX . 'sched:ok', 'smoke-sched') > 0, 'last ok recorded');
check(ap_jobs_schedule_tick($redis, $reg, [], $now + 121) === ['smoke-sched'], 'tick: next slot queues again');
putenv('VAAK_JOB_SCHEDULE');
foreach ($redis->lRange(AP_JOBS_PREFIX . 'q:scheduler', 0, -1) ?: [] as $raw) {
    $redis->lRem(AP_JOBS_PREFIX . 'q:scheduler', $raw, 0);
}
$redis->del(ap_jobs_uniq_key('smoke-sched', []));

// Lock: while the cron copy holds it, the runner's copy is busy, not failed.
if (is_executable('/usr/bin/flock')) {
    $lockPath = $dir . '/smoke.lock';
    $GLOBALS['ap_jobs_registry_extra']['smoke-locked'] = ['script' => 'bin/job-runner-smoke-job.php', 'args' => ['ok:l'],
        'lock' => $lockPath, 'queue' => 'default', 'timeout' => 60, 'max_running' => 1, 'attempts' => 1];
    $redis->set(AP_JOBS_PREFIX . 'heartbeat', '{}', ['ex' => 30]);
    unset($GLOBALS['ap_jobs_live_memo']);
    $deadBefore = (int) $redis->lLen(AP_JOBS_PREFIX . 'dead');
    $held = fopen($lockPath, 'c');
    check($held !== false && flock($held, LOCK_EX | LOCK_NB), 'test holds the lock');
    check(ap_jobs_enqueue('smoke-locked'), 'locked job queued');
    $c = ap_jobs_run_loop(['once' => true, 'log' => $log]);
    check($c['busy'] === 1 && $c['fail'] === 0 && !is_file($dir . '/l.done'), 'held lock -> busy: ' . json_encode($c));
    check((int) $redis->lLen(AP_JOBS_PREFIX . 'dead') === $deadBefore, 'busy is not dead');
    flock($held, LOCK_UN);
    fclose($held);
    check(ap_jobs_enqueue('smoke-locked'), 'locked job queued again');
    $c = ap_jobs_run_loop(['once' => true, 'log' => $log]);
    check($c['ok'] === 1 && is_file($dir . '/l.done'), 'free lock -> runs: ' . json_encode($c));
}

$clean();
putenv('JOB_SMOKE_DIR');
array_map('unlink', glob($dir . '/*') ?: []);
rmdir($dir);
echo "job_runner_smoke_ok checks={$checks} redis=1\n";
