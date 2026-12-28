<?php
/** CLI worker for durable reversible Fediverse / Bluesky actions. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$limit = 20;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) $limit = max(1, min(50, (int) $m[1]));
}

try {
    if (!defined('AP_INBOX_LIB_ONLY')) define('AP_INBOX_LIB_ONLY', true);
    require_once __DIR__ . '/ap-db.php';
    require_once __DIR__ . '/ap-auth.php';
    require_once __DIR__ . '/ap-r2.php';
    require_once __DIR__ . '/ap-bsky.php';
    require_once __DIR__ . '/ap-action-queue.php';
    require_once __DIR__ . '/ap-action-queue-effects.php';
    require_once __DIR__ . '/ap-worker-lock.php';
    ap_worker_lock_alarm(AP_ACTION_QUEUE_MAX_SECONDS, 'action_queue');
    $stats = ap_action_queue_worker_run($limit);
    // At most every 15 minutes: catch VAAK follows of local Bluesky-linked
    // accounts that changed outside the live hooks (every account that has not switched it off).
    $mirrorStamp = sys_get_temp_dir() . '/vaak-bsky-follow-mirror.stamp';
    if (empty($stats['busy'])
        && (int) @filemtime($mirrorStamp) < time() - 900 && @touch($mirrorStamp)) {
        $mirror = ap_bsky_follow_mirror_reconcile_all();
        if ($mirror['follow'] > 0 || $mirror['unfollow'] > 0) {
            fwrite(STDOUT, sprintf("[%s] bsky_follow_mirror owners=%d follow=%d unfollow=%d\n",
                gmdate('c'), $mirror['owners'], $mirror['follow'], $mirror['unfollow']));
        }
    }
    fwrite(STDOUT, sprintf("[%s] action_queue claimed=%d succeeded=%d retried=%d failed=%d%s%s engine=%s superseded=%d\n",
        gmdate('c'), $stats['claimed'], $stats['succeeded'], $stats['retried'], $stats['failed'],
        !empty($stats['reaped']) ? ' reaped_hung=1' : '',
        !empty($stats['busy']) ? ' busy=1 (' . ($stats['busy_reason'] ?? '') . ')' : '', $stats['engine'] ?? 'idle', $stats['superseded']));
} catch (Throwable $e) {
    error_log('[ap-action-queue-worker] ' . $e->getMessage());
    fwrite(STDERR, sprintf("[%s] action_queue worker failed\n", gmdate('c')));
    exit(1);
}

/** Run the follow mirror for every active account with Bluesky connected (opted-out ones return at once). */
function ap_bsky_follow_mirror_reconcile_all(): array
{
    $out = ['owners' => 0, 'follow' => 0, 'unfollow' => 0];
    require_once __DIR__ . '/ap-bsky-warm-plan.php';
    $db = ap_db();
    try {
        foreach (ap_bsky_active_owners($db, ap_bsky_owner_ceiling($db)) as $id) {
            // Only discovery moves to Rust. Keep opt-out and manual choices
            // authoritative in the same reconciliation path used by settings.
            if (ap_bsky_warm_identity($db, $id) === null) continue;
            $r = ap_bsky_follow_mirror_reconcile($id);
            $out['owners']++;
            $out['follow'] += $r['follow'];
            $out['unfollow'] += $r['unfollow'];
        }
    } catch (Throwable $e) {
        error_log('[bsky_follow_mirror] scan deferred ' . get_class($e));
    }
    return $out;
}
