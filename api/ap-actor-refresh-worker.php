<?php
/** CLI worker for background Bluesky actor/profile and relationship hydration. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$limit = 12;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(30, (int) $m[1]));
    }
}

require_once __DIR__ . '/ap-worker-lock.php';
ap_worker_cli_max_runtime(
    ap_worker_cli_seconds_from_env('VAAK_ACTOR_REFRESH_MAX_SECONDS', 540, 60, 3600),
    'actor_refresh'
);

try {
    if (!defined('AP_INBOX_LIB_ONLY')) define('AP_INBOX_LIB_ONLY', true);
    require_once __DIR__ . '/ap-db.php';
    require_once __DIR__ . '/ap-auth.php';
    require_once __DIR__ . '/ap-r2.php';
    require_once __DIR__ . '/ap-bsky.php';
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    require_once __DIR__ . '/ap-bsky-actor-effects.php';
    $stats = ap_bsky_actor_refresh_worker_run($limit);
    $cpu = [];
    foreach ((array) ($stats['cpu_ms'] ?? []) as $kind => $ms) {
        $cpu[] = $kind . ':' . (int) $ms;
    }
    fwrite(STDOUT, sprintf(
        "[%s] actor_refresh claimed=%d succeeded=%d retried=%d failed=%d%s%s\n",
        gmdate('c'), $stats['claimed'], $stats['succeeded'], $stats['retried'], $stats['failed'],
        (!empty($stats['busy']) ? ' busy=1' : '') . (!empty($stats['rust']) ? ' engine=rust' : ' engine=php'),
        (isset($stats['scheduled']) ? ' scheduled=' . (int)$stats['scheduled'] : '')
            . ($cpu !== [] ? ' cpu_ms=' . implode(',', $cpu) : '')
    ));
    // Poll tallies held back by the 3-minute gap, and final counts for polls
    // that just closed, ride this every-minute cron (no new timer to install).
    try {
        require_once __DIR__ . '/ap-inbox.php';
        require_once __DIR__ . '/ap-poll-tally-worker.php';
        $tally = ap_poll_tally_flush(10);
        if ($tally['dirty'] + $tally['closed'] > 0) {
            fwrite(STDOUT, sprintf("[%s] poll_tally dirty=%d closed=%d\n", gmdate('c'), $tally['dirty'], $tally['closed']));
        }
    } catch (Throwable $e) {
        error_log('[ap-actor-refresh-worker] poll tally: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('[ap-actor-refresh-worker] ' . $e->getMessage());
    fwrite(STDERR, sprintf("[%s] actor_refresh worker failed\n", gmdate('c')));
    exit(1);
}
