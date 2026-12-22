<?php
/**
 * Background job queue and runner (Mastodon's Sidekiq model, in PHP).
 *
 * Web requests used to start background work with `nohup php worker.php &`
 * plus a `pgrep` to guess whether one was already running: one fork per
 * kick, no time limit, no retry, no record. Two multi-day stalls came from
 * workers that hung while holding their lock.
 *
 * Now a kick site calls ap_jobs_enqueue('type', [args]). While the runner
 * (api/bin/job-runner.php, systemd unit vaak-job-runner) has a fresh
 * heartbeat, the job goes to Redis and the call returns true; the site
 * then skips its old nohup path. With no runner (not installed, stopped,
 * VAAK_JOB_RUNNER=0) enqueue returns false and the old path runs as before.
 *
 * The runner keeps up to VAAK_JOB_SLOTS (default 2) jobs running, takes
 * queues in priority order (default, push, ingress, pull; Mastodon's
 * order), runs each job as its own `php script` process in a new session,
 * kills the whole process group at the job's time limit, retries failures
 * with backoff and keeps the last 200 dead jobs. Each job type is a fixed
 * script from the registry below; arguments are checked against a pattern
 * and passed as an argv array (no shell).
 *
 * Redis (queue database), all under vaak:jobs:v1:
 *   q:{queue}        list, LPUSH by enqueue, BRPOP by the runner
 *   uniq:{type}:{h}  one pending copy per type + args (dropped at start)
 *   delayed          sorted set of retries / capped jobs by run time
 *   dead             list of failed jobs (last 200)
 *   heartbeat        runner liveness, 30 s TTL
 *   stats:{Ymd}      hash "{type}|ok|fail|timeout|retry|dead|busy|ms|max", 15 days
 *   sched:{type}:{slot}  one scheduled run per interval (SET NX, expires)
 *   sched:last / sched:ok  hash type => last queued / last clean finish
 *
 * Schedules. A registry entry with `every` (seconds) or `at` ("HH:MM",
 * once a day in PHP's time zone) can replace a cron line or systemd
 * timer. Every schedule is OFF until its type is listed in the runner's
 * VAAK_JOB_SCHEDULE (comma list, or "all"), read from the runner's own
 * environment (/etc/mkultra/vaak.env), so nothing changes until a move is
 * turned on and the runner restarted. Scheduled runs go to the
 * `scheduler` queue, taken after every other queue. A run is skipped, not
 * queued up, while the last one is still waiting or running, and a run
 * missed while the runner was down is not made up (an `at` job still runs
 * if the runner is back within 15 minutes). `lock` runs the job under
 * `flock -n` on the same path the cron line uses, so the cron and the
 * runner can both be on for a cutover without ever running it twice; a
 * run that finds the lock held counts as "busy", not as a failure.
 */
declare(strict_types=1);

const AP_JOBS_PREFIX = 'vaak:jobs:v1:';
const AP_JOBS_QUEUES = ['default', 'push', 'ingress', 'pull', 'scheduler'];
const AP_JOBS_HEARTBEAT_TTL = 30;
const AP_JOBS_STATS_TTL = 15 * 86400;
const AP_JOBS_DEAD_KEEP = 200;
/** flock's exit code when the lock is held (`flock -E`). */
const AP_JOBS_LOCK_BUSY_EXIT = 75;
/** An `at` job still runs this long after its time (runner restarts). */
const AP_JOBS_AT_GRACE = 900;

/**
 * Job types. script: file in api/; args: fixed leading args; arg: regex
 * each caller argument must match (none allowed when absent); queue;
 * timeout: seconds before the process group is killed; max_running: copies
 * of this type at once; attempts: tries before the job is dead.
 * Scheduled types (see the header): every / at; lock: flock path, the
 * cron line's own; nice: niceness, as the cron line had.
 *
 * @return array<string,array{script:string,args?:list<string>,arg?:string,queue:string,timeout:int,max_running:int,attempts:int,env?:array<string,string>,every?:int,at?:string,lock?:string,nice?:int}>
 */
function ap_jobs_registry(): array
{
    $reg = [
        // Durable DB queues: the worker claims rows itself; a job is a drain.
        'publish-delivery' => [
            'script' => 'ap-publish-delivery-worker.php', 'args' => ['--limit=20'],
            'queue' => 'push', 'timeout' => 660, 'max_running' => 1, 'attempts' => 2,
        ],
        'action-queue' => [
            'script' => 'ap-action-queue-worker.php', 'args' => ['--limit=20'],
            'queue' => 'default', 'timeout' => 660, 'max_running' => 1, 'attempts' => 2,
        ],
        'media-warm' => [
            'script' => 'ap-media-warm-worker.php', 'args' => ['--limit=3'],
            'queue' => 'pull', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
        // One URL each.
        'link-preview-warm' => [
            'script' => 'ap-link-preview-warm.php', 'arg' => '#^https://[^\s]{1,2000}$#',
            'queue' => 'pull', 'timeout' => 90, 'max_running' => 2, 'attempts' => 1,
        ],
        'quote-target-warm' => [
            'script' => 'ap-quote-target-warm.php', 'arg' => '#^https://[^\s]{1,2000}$#',
            'queue' => 'pull', 'timeout' => 120, 'max_running' => 2, 'attempts' => 1,
        ],

        // Scheduled: the crons and timers below, each OFF until listed in
        // VAAK_JOB_SCHEDULE. Same script, arguments, interval, time limit
        // and lock as the line it replaces (named after each entry). When
        // turning one on, take its cron line or timer out in the same go;
        // entries with a lock are safe to overlap with their cron meanwhile.
        // deploy/mkultra-ap-actor-refresh
        'actor-refresh' => [
            'script' => 'ap-actor-refresh-worker.php', 'args' => ['--limit=12'], 'every' => 60,
            'lock' => '/tmp/vaak-ap-actor-refresh.lock',
            'queue' => 'scheduler', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
        // deploy/mkultra-ap-listenbrainz
        'listenbrainz' => [
            'script' => 'ap-listenbrainz-worker.php', 'args' => ['--limit=20'], 'every' => 60,
            'lock' => '/tmp/vaak-ap-listenbrainz.lock', 'nice' => 10,
            'queue' => 'scheduler', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
        // deploy/mkultra-ap-phyrian-decay (04:20 daily)
        'phyrian-decay' => [
            'script' => 'bin/phyrian-decay.php', 'args' => ['--limit=500'], 'at' => '04:20',
            'lock' => '/tmp/vaak-phyrian-decay.lock',
            'queue' => 'scheduler', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
        // ops/mkultra-phyrian-sync.cron (the script takes its own lock)
        'phyrian-sync' => [
            'script' => 'bin/phyrian-sync.php', 'every' => 300,
            'queue' => 'scheduler', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
        // Cron lines in the scripts' own headers; these take their own locks.
        'queue-publish' => [
            'script' => 'ap-queue-publish.php', 'every' => 60,
            'queue' => 'scheduler', 'timeout' => 900, 'max_running' => 1, 'attempts' => 1,
        ],
        'deliver-sweep' => [
            'script' => 'ap-deliver-sweep.php', 'every' => 60,
            'queue' => 'scheduler', 'timeout' => 900, 'max_running' => 1, 'attempts' => 1,
        ],
        'bsky-crosspost-retry' => [
            'script' => 'ap-bsky-crosspost-retry.php', 'every' => 60,
            'queue' => 'scheduler', 'timeout' => 900, 'max_running' => 1, 'attempts' => 1,
        ],
        'bsky-notif-poll' => [
            'script' => 'ap-bsky-notif-poll.php', 'every' => 60,
            'queue' => 'scheduler', 'timeout' => 660, 'max_running' => 1, 'attempts' => 1,
        ],
        // Server block-list subscriptions (Admin > Block lists); new, no cron to replace.
        'blocklist-sync' => [
            'script' => 'ap-blocklist-sync-worker.php', 'every' => 3600,
            'lock' => '/tmp/vaak-blocklist-sync.lock',
            'queue' => 'scheduler', 'timeout' => 960, 'max_running' => 1, 'attempts' => 1,
        ],
        // systemd timers: disable the timer when turning one of these on.
        // deploy/ap-bsky-jetstream-wanted.timer
        'bsky-jetstream-wanted' => [
            'script' => 'ap-bsky-jetstream-wanted.php', 'every' => 60,
            'queue' => 'scheduler', 'timeout' => 300, 'max_running' => 1, 'attempts' => 1,
        ],
        // deploy/ap-follow-fallback.timer
        'follow-fallback' => [
            'script' => 'ap-follow-fallback.php', 'every' => 1200,
            'queue' => 'scheduler', 'timeout' => 1140, 'max_running' => 1, 'attempts' => 1,
        ],
        // deploy/ap-wafrn-friend-refresh.timer
        'wafrn-friend-refresh' => [
            'script' => 'ap-wafrn-friend-refresh.php', 'every' => 86400,
            'queue' => 'scheduler', 'timeout' => 600, 'max_running' => 1, 'attempts' => 1,
        ],
    ];
    // Smoke tests add their own types; never set outside the CLI.
    if (PHP_SAPI === 'cli' && isset($GLOBALS['ap_jobs_registry_extra']) && is_array($GLOBALS['ap_jobs_registry_extra'])) {
        $reg = array_merge($reg, $GLOBALS['ap_jobs_registry_extra']);
    }
    return $reg;
}

function ap_jobs_redis(): ?Redis
{
    if (!function_exists('ap_redis_client')) {
        require_once __DIR__ . '/ap-redis.php';
    }
    return ap_redis_client('queue');
}

/** VAAK_JOB_RUNNER=0 sends every kick back to the old nohup path. */
function ap_jobs_enabled(): bool
{
    $raw = strtolower(trim((string) getenv('VAAK_JOB_RUNNER')));
    return !in_array($raw, ['0', 'off', 'false', 'no'], true);
}

/**
 * True while a runner has written its heartbeat in the last 30 s. Cached
 * for 5 s, so a web request asks Redis once and a long-lived CLI loop
 * notices a stopped runner quickly.
 */
function ap_jobs_runner_live(): bool
{
    $memo = $GLOBALS['ap_jobs_live_memo'] ?? null;
    if (is_array($memo) && microtime(true) - (float) $memo[1] < 5.0) {
        return (bool) $memo[0];
    }
    $live = false;
    if (ap_jobs_enabled()) {
        $redis = ap_jobs_redis();
        if ($redis) {
            try {
                $live = (bool) $redis->exists(AP_JOBS_PREFIX . 'heartbeat');
            } catch (Throwable $e) {
                $live = false;
            }
        }
    }
    $GLOBALS['ap_jobs_live_memo'] = [$live, microtime(true)];
    return $live;
}

/**
 * Hand a job to the runner. True: queued (or an identical one is already
 * pending), the caller is done. False: no runner or a bad job, the caller
 * keeps its old path.
 *
 * @param list<string> $args
 */
function ap_jobs_enqueue(string $type, array $args = []): bool
{
    $reg = ap_jobs_registry();
    $def = $reg[$type] ?? null;
    if ($def === null || !ap_jobs_args_ok($def, $args) || !ap_jobs_runner_live()) {
        return false;
    }
    $redis = ap_jobs_redis();
    if (!$redis) {
        return false;
    }
    try {
        $uniq = ap_jobs_uniq_key($type, $args);
        // An identical job already waiting covers this kick.
        if (!$redis->set($uniq, '1', ['nx', 'ex' => max(60, (int) $def['timeout'] * 2)])) {
            return true;
        }
        $job = [
            'id' => bin2hex(random_bytes(8)),
            'type' => $type,
            'args' => array_values(array_map('strval', $args)),
            'attempt' => 0,
            'enqueued_at' => time(),
        ];
        $redis->lPush(AP_JOBS_PREFIX . 'q:' . $def['queue'], (string) json_encode($job, JSON_UNESCAPED_SLASHES));
        return true;
    } catch (Throwable $e) {
        if (function_exists('ap_redis_fail')) {
            ap_redis_fail('queue', $e, 'job enqueue');
        }
        return false;
    }
}

/** @param list<string> $args */
function ap_jobs_args_ok(array $def, array $args): bool
{
    $pattern = $def['arg'] ?? null;
    if ($pattern === null) {
        return $args === [];
    }
    if (count($args) !== 1) {
        return false;
    }
    $a = (string) $args[0];
    // Never something a script could read as an option.
    return !str_starts_with($a, '-') && preg_match($pattern, $a) === 1;
}

/** @param list<string> $args */
function ap_jobs_uniq_key(string $type, array $args): string
{
    return AP_JOBS_PREFIX . 'uniq:' . $type . ':' . substr(hash('sha256', implode("\0", $args)), 0, 32);
}

function ap_jobs_stats_add(Redis $redis, string $type, string $outcome, int $ms): void
{
    try {
        $key = AP_JOBS_PREFIX . 'stats:' . gmdate('Ymd');
        $redis->hIncrBy($key, $type . '|' . $outcome, 1);
        if ($ms > 0) {
            $redis->hIncrBy($key, $type . '|ms', $ms);
            $max = (int) $redis->hGet($key, $type . '|max');
            if ($ms > $max) {
                $redis->hSet($key, $type . '|max', (string) $ms);
            }
        }
        if ($redis->ttl($key) < 0) {
            $redis->expire($key, AP_JOBS_STATS_TTL);
        }
    } catch (Throwable $e) {
        // Counters never stop a job.
    }
}

function ap_jobs_php_binary(): string
{
    $php = function_exists('ap_php_cli_binary') ? (string) ap_php_cli_binary() : '';
    if ($php === '' || str_contains($php, 'php-fpm')) {
        $php = is_executable('/usr/bin/php8.3') ? '/usr/bin/php8.3' : (PHP_BINARY !== '' ? PHP_BINARY : '/usr/bin/php');
    }
    return $php;
}

/**
 * Start one job as `setsid php script args...` (own process group, so the
 * time limit can kill any children the script starts too).
 *
 * @return array{proc:resource,pid:int,job:array,def:array,start:float,term_at:?float}|null
 */
function ap_jobs_start(array $job, array $def, string $log): ?array
{
    $script = __DIR__ . '/' . $def['script'];
    if (!is_file($script)) {
        return null;
    }
    $cmd = [];
    if (is_executable('/usr/bin/setsid')) {
        $cmd[] = '/usr/bin/setsid';
    }
    $nice = (int) ($def['nice'] ?? 0);
    if ($nice > 0 && $nice <= 19 && is_executable('/usr/bin/nice')) {
        array_push($cmd, '/usr/bin/nice', '-n', (string) $nice);
    }
    $lock = (string) ($def['lock'] ?? '');
    if ($lock !== '') {
        // Same lock as the cron line, so the two never overlap.
        if (!preg_match('#^/[A-Za-z0-9._/-]+$#', $lock) || str_contains($lock, '..') || !is_executable('/usr/bin/flock')) {
            return null;
        }
        array_push($cmd, '/usr/bin/flock', '-n', '-E', (string) AP_JOBS_LOCK_BUSY_EXIT, $lock);
    }
    $cmd[] = ap_jobs_php_binary();
    $cmd[] = $script;
    foreach ($def['args'] ?? [] as $a) {
        $cmd[] = (string) $a;
    }
    foreach ($job['args'] ?? [] as $a) {
        $cmd[] = (string) $a;
    }
    $env = getenv();
    foreach ($def['env'] ?? [] as $k => $v) {
        $env[$k] = $v;
    }
    $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    $proc = @proc_open($cmd, $spec, $pipes, __DIR__, $env);
    if (!is_resource($proc)) {
        return null;
    }
    $st = proc_get_status($proc);
    return [
        'proc' => $proc,
        'pid' => (int) ($st['pid'] ?? 0),
        'job' => $job,
        'def' => $def,
        'start' => microtime(true),
        'term_at' => null,
    ];
}

/** Kill a job's process group (or the process when it has none). */
function ap_jobs_signal(array $run, int $sig): void
{
    $pid = (int) $run['pid'];
    if ($pid <= 0 || !function_exists('posix_kill')) {
        @proc_terminate($run['proc'], $sig);
        return;
    }
    if (!@posix_kill(-$pid, $sig)) {
        @posix_kill($pid, $sig);
    }
}

/** Retry with backoff, or move to the dead list. */
function ap_jobs_fail(Redis $redis, array $job, array $def, string $why): void
{
    $job['attempt'] = (int) ($job['attempt'] ?? 0) + 1;
    $job['last_error'] = $why;
    $job['failed_at'] = time();
    $type = (string) $job['type'];
    try {
        if ($job['attempt'] < max(1, (int) $def['attempts'])) {
            $delay = 30 * (2 ** ($job['attempt'] - 1));
            $redis->zAdd(AP_JOBS_PREFIX . 'delayed', time() + $delay, (string) json_encode($job, JSON_UNESCAPED_SLASHES));
            ap_jobs_stats_add($redis, $type, 'retry', 0);
            return;
        }
        $redis->lPush(AP_JOBS_PREFIX . 'dead', (string) json_encode($job, JSON_UNESCAPED_SLASHES));
        $redis->lTrim(AP_JOBS_PREFIX . 'dead', 0, AP_JOBS_DEAD_KEEP - 1);
        ap_jobs_stats_add($redis, $type, 'dead', 0);
    } catch (Throwable $e) {
        error_log('[vaak-jobs] could not record failed ' . $type . ': ' . $e->getMessage());
    }
}

/** Move due delayed jobs back onto their queues. */
function ap_jobs_promote_delayed(Redis $redis, array $reg): void
{
    $due = $redis->zRangeByScore(AP_JOBS_PREFIX . 'delayed', '-inf', (string) time(), ['limit' => [0, 50]]);
    foreach (is_array($due) ? $due : [] as $raw) {
        if ($redis->zRem(AP_JOBS_PREFIX . 'delayed', $raw) < 1) {
            continue; // another runner took it
        }
        $job = json_decode((string) $raw, true);
        $def = is_array($job) ? ($reg[(string) ($job['type'] ?? '')] ?? null) : null;
        if ($def !== null) {
            $redis->rPush(AP_JOBS_PREFIX . 'q:' . $def['queue'], (string) $raw);
        }
    }
}

/**
 * The runner loop. Options: once (exit when idle; tests), slots, log,
 * max_seconds (stop after; tests), schedule (queue scheduled runs; on
 * unless once).
 *
 * @param array{once?:bool,slots?:int,log?:string,max_seconds?:int,schedule?:bool} $opts
 * @return array<string,int> outcome counts
 */
function ap_jobs_run_loop(array $opts = []): array
{
    $redis = ap_jobs_redis();
    if (!$redis) {
        throw new RuntimeException('Redis queue database is not reachable');
    }
    $once = !empty($opts['once']);
    $schedule = (bool) ($opts['schedule'] ?? !$once);
    $slots = max(1, min(8, (int) ($opts['slots'] ?? ap_jobs_env_int('VAAK_JOB_SLOTS', 2))));
    $log = (string) ($opts['log'] ?? (getenv('VAAK_JOB_LOG') ?: '/var/log/mkultra/vaak-jobs.log'));
    if (!@touch($log) || !is_writable($log)) {
        $log = '/dev/null';
    }
    $deadline = isset($opts['max_seconds']) ? microtime(true) + (int) $opts['max_seconds'] : null;
    $reg = ap_jobs_registry();
    $queueKeys = array_map(static fn(string $q): string => AP_JOBS_PREFIX . 'q:' . $q, AP_JOBS_QUEUES);
    $running = [];
    $counts = ['ok' => 0, 'fail' => 0, 'timeout' => 0, 'skipped' => 0, 'busy' => 0];
    $stopping = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $stop = static function () use (&$stopping): void { $stopping = true; };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }
    $lastBeat = 0;
    $lastPromote = 0;
    $lastTick = 0;
    $stopAt = null;

    while (true) {
        try {
            $now = microtime(true);
            if ($now - $lastBeat >= 10 && !$stopping) {
                $redis->set(AP_JOBS_PREFIX . 'heartbeat', (string) json_encode([
                    'pid' => getmypid(), 'ts' => time(), 'slots' => $slots, 'running' => count($running),
                    'schedule' => $schedule ? ap_jobs_schedule_enabled($reg) : [],
                ]), ['ex' => AP_JOBS_HEARTBEAT_TTL]);
                $lastBeat = $now;
            }
            if ($now - $lastPromote >= 2) {
                ap_jobs_promote_delayed($redis, $reg);
                $lastPromote = $now;
            }
            if ($schedule && !$stopping && $now - $lastTick >= 1) {
                $busy = array_map(static fn(array $r): string => (string) $r['job']['type'], $running);
                ap_jobs_schedule_tick($redis, $reg, $busy, time());
                $lastTick = $now;
            }

            // Reap finished jobs and enforce time limits.
            foreach ($running as $i => $run) {
                $st = proc_get_status($run['proc']);
                $elapsed = microtime(true) - $run['start'];
                $type = (string) $run['job']['type'];
                if (!$st['running']) {
                    $code = (int) $st['exitcode'];
                    proc_close($run['proc']);
                    unset($running[$i]);
                    $ms = (int) round($elapsed * 1000);
                    if ($run['term_at'] !== null) {
                        $counts['timeout']++;
                        ap_jobs_stats_add($redis, $type, 'timeout', $ms);
                        error_log(sprintf('[vaak-jobs] %s killed after %ds (limit %ds)', $type, (int) $elapsed, (int) $run['def']['timeout']));
                        ap_jobs_fail($redis, $run['job'], $run['def'], 'timeout');
                    } elseif ($code === 0) {
                        $counts['ok']++;
                        ap_jobs_stats_add($redis, $type, 'ok', $ms);
                        if (ap_jobs_is_scheduled($run['def'])) {
                            $redis->hSet(AP_JOBS_PREFIX . 'sched:ok', $type, (string) time());
                        }
                    } elseif ($code === AP_JOBS_LOCK_BUSY_EXIT && !empty($run['def']['lock'])) {
                        // The cron copy holds the lock: it is doing this run.
                        $counts['busy']++;
                        ap_jobs_stats_add($redis, $type, 'busy', 0);
                    } else {
                        $counts['fail']++;
                        ap_jobs_stats_add($redis, $type, 'fail', $ms);
                        ap_jobs_fail($redis, $run['job'], $run['def'], 'exit ' . $code);
                    }
                    continue;
                }
                if ($run['term_at'] === null && $elapsed > (int) $run['def']['timeout']) {
                    ap_jobs_signal($run, SIGTERM);
                    $running[$i]['term_at'] = microtime(true);
                } elseif ($run['term_at'] !== null && microtime(true) - $run['term_at'] > 10) {
                    ap_jobs_signal($run, SIGKILL);
                }
            }

            if ($stopping) {
                $stopAt ??= microtime(true);
                // Running jobs are in their own sessions; past 20 s they are
                // left to finish on their own (each worker holds its own lock).
                if ($running === [] || microtime(true) - $stopAt > 20) {
                    break;
                }
                usleep(200000);
                continue;
            }
            if ($deadline !== null && microtime(true) > $deadline) {
                $stopping = true;
                continue;
            }

            if (count($running) >= $slots) {
                usleep(200000);
                continue;
            }
            // BRPOP takes the keys in order, so the first queue with work wins.
            // With jobs running, don't block: their limits still need checking.
            $popped = null;
            if ($running === []) {
                // The read timeout has to cover the block (see ap_redis_queue_pop_any).
                if (function_exists('ap_redis_apply_read_timeout')) {
                    ap_redis_apply_read_timeout($redis, 3.0);
                }
                $res = $redis->brPop($queueKeys, 1);
                if (function_exists('ap_redis_apply_read_timeout')) {
                    ap_redis_apply_read_timeout($redis, ap_redis_read_timeout());
                }
                if (is_array($res) && count($res) >= 2) {
                    $popped = [(string) $res[0], (string) $res[1]];
                }
            } else {
                foreach ($queueKeys as $k) {
                    $raw = $redis->rPop($k);
                    if (is_string($raw)) {
                        $popped = [$k, $raw];
                        break;
                    }
                }
            }
            if ($popped === null) {
                if ($once && $running === [] && (int) $redis->zCard(AP_JOBS_PREFIX . 'delayed') === 0) {
                    break;
                }
                if ($running !== []) {
                    usleep(200000);
                }
                continue;
            }
            $job = json_decode((string) $popped[1], true);
            $def = is_array($job) ? ($reg[(string) ($job['type'] ?? '')] ?? null) : null;
            if ($def === null || !ap_jobs_args_ok($def, (array) ($job['args'] ?? []))) {
                $counts['skipped']++;
                error_log('[vaak-jobs] dropped unknown or malformed job');
                continue;
            }
            $type = (string) $job['type'];
            $same = count(array_filter($running, static fn(array $r): bool => $r['job']['type'] === $type));
            if ($same >= (int) $def['max_running']) {
                // This type is busy; try again in a few seconds.
                $redis->zAdd(AP_JOBS_PREFIX . 'delayed', time() + 3, (string) $popped[1]);
                continue;
            }
            // From here a new kick may queue another copy.
            $redis->del(ap_jobs_uniq_key($type, (array) ($job['args'] ?? [])));
            $run = ap_jobs_start($job, $def, $log);
            if ($run === null) {
                $counts['fail']++;
                ap_jobs_stats_add($redis, $type, 'fail', 0);
                ap_jobs_fail($redis, $job, $def, 'could not start');
                continue;
            }
            $running[] = $run;
        } catch (Throwable $e) {
            // A Redis hiccup must not kill the runner (or orphan the jobs it
            // is timing). Drop the socket, wait, dial again.
            error_log('[vaak-jobs] runner: ' . $e->getMessage());
            if (function_exists('ap_redis_discard_client')) {
                ap_redis_discard_client('queue');
            }
            sleep(2);
            $fresh = ap_jobs_redis();
            if ($fresh) {
                $redis = $fresh;
            }
        }
    }
    if (!$once) {
        $redis->del(AP_JOBS_PREFIX . 'heartbeat');
    }
    return $counts;
}

function ap_jobs_env_int(string $name, int $default): int
{
    $raw = trim((string) getenv($name));
    return $raw !== '' && preg_match('/^\d+$/', $raw) ? (int) $raw : $default;
}

/** True for a registry entry with a schedule. */
function ap_jobs_is_scheduled(array $def): bool
{
    return isset($def['every']) || isset($def['at']);
}

/**
 * Scheduled types switched on by VAAK_JOB_SCHEDULE: a comma list of
 * types, or "all". Empty, "off" or "0": none (the default).
 *
 * @return list<string>
 */
function ap_jobs_schedule_enabled(array $reg): array
{
    $raw = strtolower(trim((string) getenv('VAAK_JOB_SCHEDULE')));
    if ($raw === '' || in_array($raw, ['0', 'off', 'false', 'no', 'none'], true)) {
        return [];
    }
    $scheduled = array_keys(array_filter($reg, 'ap_jobs_is_scheduled'));
    if ($raw === 'all') {
        return $scheduled;
    }
    $want = array_filter(array_map('trim', explode(',', $raw)), static fn(string $t): bool => $t !== '');
    return array_values(array_intersect($scheduled, $want));
}

/**
 * The run slot a scheduled type is due for at $now, or null when none is
 * due (an `at` job outside its window). Slots are counted from the epoch,
 * so every runner agrees on them.
 */
function ap_jobs_schedule_slot(array $def, int $now): ?string
{
    if (isset($def['every'])) {
        $every = max(1, (int) $def['every']);
        return (string) intdiv($now, $every);
    }
    if (isset($def['at']) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $def['at'], $m)) {
        $at = mktime((int) $m[1], (int) $m[2], 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($now >= $at && $now < $at + AP_JOBS_AT_GRACE) {
            return date('Ymd', $now);
        }
    }
    return null;
}

/**
 * Queue each switched-on scheduled type once per slot. A type that is
 * running here or already waiting skips this slot (missed runs are not
 * made up). Returns the types queued.
 *
 * @param list<string> $runningTypes
 * @return list<string>
 */
function ap_jobs_schedule_tick(Redis $redis, array $reg, array $runningTypes, int $now): array
{
    $queued = [];
    foreach (ap_jobs_schedule_enabled($reg) as $type) {
        $def = $reg[$type];
        $slot = ap_jobs_schedule_slot($def, $now);
        if ($slot === null || in_array($type, $runningTypes, true)) {
            continue;
        }
        $ttl = isset($def['every']) ? max(120, 2 * (int) $def['every']) : 2 * 86400;
        // One runner, one copy per slot.
        if (!$redis->set(AP_JOBS_PREFIX . 'sched:' . $type . ':' . $slot, '1', ['nx', 'ex' => $ttl])) {
            continue;
        }
        $uniq = ap_jobs_uniq_key($type, []);
        if (!$redis->set($uniq, '1', ['nx', 'ex' => max(60, (int) $def['timeout'] * 2)])) {
            continue; // last slot's copy still waiting
        }
        $job = [
            'id' => bin2hex(random_bytes(8)),
            'type' => $type,
            'args' => [],
            'attempt' => 0,
            'enqueued_at' => $now,
            'slot' => $slot,
        ];
        $redis->lPush(AP_JOBS_PREFIX . 'q:' . $def['queue'], (string) json_encode($job, JSON_UNESCAPED_SLASHES));
        $redis->hSet(AP_JOBS_PREFIX . 'sched:last', $type, (string) $now);
        $queued[] = $type;
    }
    return $queued;
}
