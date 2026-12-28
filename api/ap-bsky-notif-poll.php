<?php
/**
 * CLI: poll connected Bluesky accounts and ingest mentions/quotes/reposts/likes
 * into VAAK notifications (mentions table → Ice Cubes /api/v1/notifications).
 *
 * Usage:
 *   php ap-bsky-notif-poll.php
 *   php ap-bsky-notif-poll.php --limit=30
 *   php ap-bsky-notif-poll.php --user=1
 *
 * Cron (every minute):
 *   AP_DB_DSN=pgsql:dbname=novalandia
 *   VAAK_FEATURE_BLUESKY_TAB=1
 *   * * * * * www-data /usr/bin/php /srv/mkultra/html/api/ap-bsky-notif-poll.php >> /var/log/mkultra/ap-bsky-notifs.log 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$limit = 50;
$userId = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(100, (int) $m[1]));
    }
    if (preg_match('/^--user=(\d+)$/', $arg, $m)) {
        $userId = max(0, (int) $m[1]);
    }
}

// A normal run takes seconds. A run past this is hung, and while it holds the
// lock every cron run only logs "busy", so no Bluesky notification gets in.
const BSKY_NOTIF_POLL_MAX_SECONDS = 600;

// Lock with the shared hung-holder reaper (ap-worker-lock.php): a holder
// past the cap is killed when its command line is this poller.
require_once __DIR__ . '/ap-worker-lock.php';
$taken = ap_worker_lock_take('/tmp/ap-bsky-notif-poll.lock', BSKY_NOTIF_POLL_MAX_SECONDS, 'ap-bsky-notif-poll');
$lockFh = $taken['lock'];
if (!$lockFh) {
    fwrite(STDOUT, sprintf("[%s] bsky_notif_poll busy %s\n", gmdate('c'), $taken['busy']));
    exit(0);
}
if ($taken['reaped']) {
    fwrite(STDOUT, sprintf("[%s] bsky_notif_poll reaped a hung run\n", gmdate('c')));
}
// Backstop inside the run itself. Each XRPC call has its own timeout, so the
// alarm fires within one call's length of the cap.
ap_worker_lock_alarm(BSKY_NOTIF_POLL_MAX_SECONDS, 'bsky_notif_poll');

try {
    if (!defined('AP_INBOX_LIB_ONLY')) {
        define('AP_INBOX_LIB_ONLY', true);
    }
    require_once __DIR__ . '/ap-db.php';
    require_once __DIR__ . '/ap-r2.php';
    require_once __DIR__ . '/ap-bsky.php';
    // Soft-load for type mapping + webpush (ingest uses these when pushing).
    if (is_file(__DIR__ . '/ap-masto-entities.php')) {
        require_once __DIR__ . '/ap-masto-entities.php';
    }
    if (is_file(__DIR__ . '/ap-webpush.php')) {
        require_once __DIR__ . '/ap-webpush.php';
    }

    if (!ap_bsky_tab_enabled()) {
        fwrite(STDOUT, sprintf("[%s] bsky_notif_poll skipped (bluesky_tab off)\n", gmdate('c')));
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        exit(0);
    }

    require_once __DIR__ . '/ap-bsky-notif-cli.php';
    ap_bsky_migrate();
    ap_bsky_notif_run(ap_db(), $userId, $limit);
} catch (Throwable $e) {
    fwrite(STDERR, sprintf("[%s] bsky_notif_poll error %s\n", gmdate('c'), $e->getMessage()));
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    exit(1);
}

flock($lockFh, LOCK_UN);
fclose($lockFh);
exit(0);
