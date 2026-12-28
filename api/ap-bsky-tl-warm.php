<?php
/**
 * CLI: warm durable Bluesky post cache (bsky_posts) from each connected session's
 * home timeline (and author feed when home is empty). Each owner also gets
 * one saved custom feed sampled at most every 15 min (round-robin, 8 posts,
 * Redis-cached) so Home recommendations see feeds nobody opened. Turn that
 * off with --no-feed-sample or VAAK_BSKY_FEED_SAMPLE=0.
 *
 * Usage:
 *   php ap-bsky-tl-warm.php
 *   php ap-bsky-tl-warm.php --limit=40
 *   php ap-bsky-tl-warm.php --user=1
 *   php ap-bsky-tl-warm.php --max-users=2 --sleep-ms=750 --dry-run
 *
 * Cron (every 5 minutes) — see /etc/cron.d/mkultra-ap-bsky-tl-warm
 * Prefer rotating a small user slice each tick so AppView/XRPC load stays
 * off the interactive request path:
 *   php ap-bsky-tl-warm.php --max-users=2 --sleep-ms=750
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$limit = 40;
$userId = 0;
$sleepMs = 750;
$maxUsers = 2;
$dryRun = false;
$feedSample = true;
foreach ($argv as $arg) {
    if ($arg === '--no-feed-sample') {
        $feedSample = false;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(5, min(50, (int) $m[1]));
    }
    if (preg_match('/^--user=(\d+)$/', $arg, $m)) {
        $userId = max(0, (int) $m[1]);
    }
    if (preg_match('/^--sleep-ms=(\d+)$/', $arg, $m)) {
        $sleepMs = max(0, min(5000, (int) $m[1]));
    }
    if (preg_match('/^--max-users=(\d+)$/', $arg, $m)) {
        $maxUsers = max(0, min(50, (int) $m[1]));
    }
    if ($arg === '--dry-run') {
        $dryRun = true;
    }
}

// Shared hung-holder reaper (ap-worker-lock.php): a run older than the cap
// is killed by the next one instead of leaving every later run "busy".
require_once __DIR__ . '/ap-worker-lock.php';
$vaakLock = ap_worker_lock_take('/tmp/ap-bsky-tl-warm.lock', 900, 'ap-bsky-tl-warm');
$lockFh = $vaakLock['lock'];
if (!$lockFh) {
    fwrite(STDOUT, sprintf("[%s] bsky_tl_warm busy (%s)\n", gmdate('c'), $vaakLock['busy']));
    exit(0);
}
ap_worker_lock_alarm(900, 'bsky_tl_warm');

try {
    if (!defined('AP_INBOX_LIB_ONLY')) {
        define('AP_INBOX_LIB_ONLY', true);
    }
    require_once __DIR__ . '/ap-db.php';
    require_once __DIR__ . '/ap-bsky.php';

    if (!ap_bsky_tab_enabled()) {
        fwrite(STDOUT, sprintf("[%s] bsky_tl_warm skipped (bluesky_tab off)\n", gmdate('c')));
        flock($lockFh, LOCK_UN);
        fclose($lockFh);
        exit(0);
    }

    ap_bsky_posts_migrate();

    require_once __DIR__ . '/ap-bsky-warm-plan.php';
    $db = ap_db();
    $owners = ap_bsky_warm_targets($db, $userId, $maxUsers, intdiv(time(), 300));

    $users = 0;
    $upserted = 0;
    $errors = 0;

    foreach ($owners as $uid) {
        $did = ap_bsky_warm_identity($db, $uid);
        if ($did === null) continue;
        $users++;
        try {
            $tl = ap_bsky_get_timeline($uid, $limit, null);
            if (empty($tl['ok'])) {
                fwrite(STDOUT, sprintf(
                    "[%s] bsky_tl_warm user=%d timeline_fail err=%s\n",
                    gmdate('c'),
                    $uid,
                    (string) ($tl['error'] ?? 'fail')
                ));
                $errors++;
                continue;
            }
            if (ap_bsky_warm_identity($db, $uid) !== $did) continue;
            $feed = is_array($tl['feed'] ?? null) ? $tl['feed'] : [];
            $source = (string) ($tl['source'] ?? 'home');
            // ap_bsky_get_timeline already tried the author feed on an
            // empty head. Do not repeat that XRPC call for empty accounts.
            // One saved feed per owner per 15 min (gate in Redis), so Home's
            // Bluesky recommendations also draw on feeds nobody opened.
            $feedExtra = 0;
            $feedPicks = 0;
            $savedUris = [];
            if ($feedSample) {
                $sample = ap_bsky_feed_sample_tick($uid, $dryRun);
                if (!empty($sample['feed'])) {
                    $savedUris[] = (string) $sample['feed'];
                }
                $feedExtra = (int) ($sample['posts'] ?? 0);
                $feedPicks = (int) ($sample['picks'] ?? 0);
                if (($sample['reason'] ?? '') !== '' && ($sample['reason'] ?? '') !== 'recent') {
                    fwrite(STDOUT, sprintf(
                        "[%s] bsky_tl_warm user=%d feed_sample %s%s\n",
                        gmdate('c'),
                        $uid,
                        (string) $sample['reason'],
                        !empty($sample['feed']) ? ' feed=' . (string) $sample['feed'] : ''
                    ));
                }
            }
            $n = 0;
            if (!$dryRun) {
                if ($feedSample && ap_bsky_warm_identity($db, $uid) !== $did) continue;
                foreach ($feed as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    ap_bsky_index_feed_item($item, $uid);
                    $n++;
                }
                // Refresh short head file cache for snappy next paint.
                if (ap_bsky_warm_identity($db, $uid) !== $did) continue;
                $cacheKey = ap_bsky_tl_cache_key($uid, 'following', null, false);
                ap_bsky_tl_cache_put(
                    $cacheKey,
                    $feed,
                    isset($tl['cursor']) && is_string($tl['cursor']) ? $tl['cursor'] : null,
                    $source
                );
                ap_bsky_schedule_hide_refresh($uid);
                // Do not wipe Home ranked cache here — that forced a slow full
                // rebuild on the next paint. Fresh Bluesky rows land via scroll
                // extend / cache TTL (bsky_posts is already updated above).
            } else {
                $n = count($feed);
            }
            $upserted += $n + $feedExtra;
            fwrite(STDOUT, sprintf(
                "[%s] bsky_tl_warm user=%d source=%s following=%d feeds=%d saved_feeds=%d%s%s\n",
                gmdate('c'),
                $uid,
                $source,
                $n,
                $feedExtra,
                count($savedUris),
                $feedPicks > 0 ? ' home_picks=' . $feedPicks : '',
                $dryRun ? ' dry-run' : ''
            ));
        } catch (Throwable $e) {
            $errors++;
            fwrite(STDERR, sprintf("[%s] bsky_tl_warm user=%d error %s\n", gmdate('c'), $uid, $e->getMessage()));
        } finally {
            // Keep pacing even on an upstream error or a changed link.
            if ($sleepMs > 0) usleep($sleepMs * 1000);
        }
    }

    fwrite(STDOUT, sprintf(
        "[%s] bsky_tl_warm done users=%d upserted=%d errors=%d%s\n",
        gmdate('c'),
        $users,
        $upserted,
        $errors,
        $dryRun ? ' dry-run' : ''
    ));
} catch (Throwable $e) {
    fwrite(STDERR, sprintf("[%s] bsky_tl_warm fatal %s\n", gmdate('c'), $e->getMessage()));
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
    exit(1);
}

flock($lockFh, LOCK_UN);
fclose($lockFh);
exit(0);
