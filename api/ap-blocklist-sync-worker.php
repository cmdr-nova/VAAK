<?php
/**
 * Sync server block-list subscriptions that are due (every 6 hours).
 *
 *   php ap-blocklist-sync-worker.php
 *
 * Job "blocklist-sync" in api/ap-jobs.php (hourly check, on when listed in
 * VAAK_JOB_SCHEDULE). Kill switch: VAAK_BLOCKLIST_SYNC=0. Rules and safety
 * holds: api/ap-blocklist-sync.php.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/ap-worker-lock.php';
ap_worker_cli_max_runtime(
    ap_worker_cli_seconds_from_env('VAAK_BLOCKLIST_SYNC_MAX_SECONDS', 900, 60, 3600),
    'blocklist-sync'
);
require_once __DIR__ . '/ap-blocklist-sync.php';

if (getenv('VAAK_BLOCKLIST_SYNC') === '0') {
    exit(0);
}
$n = ap_blocklist_sync_due();
if ($n > 0) {
    echo "blocklist-sync: attempted {$n} list(s)\n";
}
