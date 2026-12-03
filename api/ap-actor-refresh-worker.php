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
    $stats = ap_bsky_actor_refresh_worker_run($limit);
    $cpu = [];
    foreach ((array) ($stats['cpu_ms'] ?? []) as $kind => $ms) {
        $cpu[] = $kind . ':' . (int) $ms;
    }
    fwrite(STDOUT, sprintf(
        "[%s] actor_refresh claimed=%d succeeded=%d retried=%d failed=%d%s%s\n",
        gmdate('c'), $stats['claimed'], $stats['succeeded'], $stats['retried'], $stats['failed'],
        !empty($stats['busy']) ? ' busy=1' : '',
        $cpu !== [] ? ' cpu_ms=' . implode(',', $cpu) : ''
    ));
} catch (Throwable $e) {
    error_log('[ap-actor-refresh-worker] ' . $e->getMessage());
    fwrite(STDERR, sprintf("[%s] actor_refresh worker failed\n", gmdate('c')));
    exit(1);
}
