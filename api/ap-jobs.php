<?php
/**
 * Shared job registry and enqueue path.
 * Claude: ap-db.php loads this on web requests. Keep process management,
 * retries and scheduling in ap-job-runner.php, loaded only by the CLI.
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
