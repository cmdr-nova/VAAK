<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/** @return array{claimed:int,succeeded:int,retried:int,failed:int} */
function ap_bsky_actor_refresh_worker_run(int $limit = 3): array
{
    if (!ap_bsky_actor_refresh_migrate()) return ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0];
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'cpu_ms' => []];
    // CPU (user+sys) per job kind, for the cron log line: this worker used
    // about a quarter of a core on prod (2026-12-03) and the queue alone
    // did not show which jobs cost it.
    $cpuNow = static function (): float {
        $u = getrusage();
        return ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) * 1000.0
            + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1000.0;
    };
    $cpuMark = $cpuNow();
    $db = ap_db();
    $limit = max(1, min(15, $limit));
    $now = gmdate('c');
    // Claude: the same Rust process schedules the three periodic collections
    // before claiming. Older binaries decline --sync-sources before any write.
    $stats['cpu_ms']['setup'] = (int) round($cpuNow() - $cpuMark);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && getenv('VAAK_RUST_ACTOR_REFRESH') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'bsky_actor_refresh_queue'::regclass::oid,
            to_regclass('bsky_sessions')::oid, to_regclass('ap_users')::oid")->fetch(PDO::FETCH_NUM);
        $args = ['--backpressure', '--limit', (string)$limit, '--backend', (string)$identity[0], '--table', (string)$identity[1]];
        if ($identity[2] && $identity[3]) {
            $args[] = '--sync-sources';
            $args[] = $identity[2] . ',' . $identity[3];
        }
        $rust = ap_rust_worker_exchange('actor-refresh', $args, static function (array $job) use (&$stats, $cpuNow): string {
            try {
                ap_bsky_actor_refresh_apply($job['owner'], $job['reference'], $job['op'], $stats, $cpuNow);
                return 'ok';
            } catch (Throwable $e) {
                error_log('[ap-bsky] actor refresh ' . $job['op'] . ' failed: ' . get_class($e));
                return 'failed';
            }
        });
        if ($rust !== null) {
            if (!isset($rust['scheduled'])) error_log('[ap-bsky] periodic schedule deferred');
            return $rust + ['cpu_ms' => $stats['cpu_ms'], 'rust' => true];
        }
    }
    // Claude: only the fallback sizes its own batch. Rust counts before recovery.
    $pending = (int) $db->query("SELECT COUNT(*) FROM (SELECT 1 FROM bsky_actor_refresh_queue WHERE status = 'pending' LIMIT 5000) backlog")->fetchColumn();
    if (function_exists('ap_worker_backpressure_limit')) {
        $limit = ap_worker_backpressure_limit('bsky-refresh', $limit, $pending);
    }
    // Rollback path for a disabled or unavailable binary and SQLite diagnostics.
    try {
        require_once __DIR__ . '/ap-bsky-warm-plan.php';
        foreach (ap_bsky_active_owners($db, ap_bsky_owner_ceiling($db), false) as $uid) {
            ap_bsky_background_sync_enqueue($uid, 'reposts');
            ap_bsky_background_sync_enqueue($uid, 'lists', false, 900);
            ap_bsky_follow_sync_enqueue($uid, $db);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] periodic schedule deferred ' . get_class($e));
    }
    $stats['cpu_ms']['setup'] = (int) round($cpuNow() - $cpuMark);
    $stale = gmdate('c', time() - 600);
    $staleJobs = $db->prepare("SELECT owner_user_id, actor_ref, attempts FROM bsky_actor_refresh_queue WHERE status = 'processing' AND locked_at < ?");
    $staleJobs->execute([$stale]);
    foreach ($staleJobs->fetchAll() ?: [] as $staleJob) {
        $owner = (int) $staleJob['owner_user_id'];
        $actorRef = (string) $staleJob['actor_ref'];
        $attempt = (int) $staleJob['attempts'] + 1;
        $dead = $attempt >= 8;
        $delay = min(3600, 30 * (2 ** min(7, max(0, $attempt - 1))));
        $db->prepare("UPDATE bsky_actor_refresh_queue SET status = ?, attempts = ?, next_attempt_at = ?, locked_at = NULL, last_error = 'Worker lease expired' WHERE owner_user_id = ? AND actor_ref = ? AND status = 'processing'")
            ->execute([$dead ? 'failed' : 'pending', $attempt, gmdate('c', time() + $delay), $owner, $actorRef]);
    }
    $st = $db->prepare("SELECT owner_user_id, actor_ref FROM bsky_actor_refresh_queue WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY CASE WHEN actor_ref LIKE '!_!_vaak!_sync!_!_:%' ESCAPE '!' THEN 0 ELSE 1 END, queued_at LIMIT ?");
    $st->bindValue(1, $now);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    // Hard wall clock so one stuck Bluesky sync cannot burn a CPU core for
    // 15+ minutes and starve interactive VAAK PHP-FPM workers.
    $refreshDeadline = microtime(true) + 45.0;
    foreach ($st->fetchAll() ?: [] as $job) {
        if (microtime(true) >= $refreshDeadline) {
            $stats['busy'] = 1;
            break;
        }
        $owner = (int) ($job['owner_user_id'] ?? 0);
        $actorRef = (string) ($job['actor_ref'] ?? '');
        $claim = $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'processing', locked_at = ? WHERE owner_user_id = ? AND actor_ref = ? AND status = 'pending'");
        $claim->execute([gmdate('c'), $owner, $actorRef]);
        if ($claim->rowCount() !== 1) continue;
        $stats['claimed']++;
        try {
            ap_bsky_actor_refresh_apply($owner, $actorRef, null, $stats, $cpuNow);
            $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'succeeded', attempts = 0, locked_at = NULL, last_error = NULL WHERE owner_user_id = ? AND actor_ref = ?")->execute([$owner, $actorRef]);
            $stats['succeeded']++;
        } catch (Throwable $e) {
            $cur = $db->prepare('SELECT attempts FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ?');
            $cur->execute([$owner, $actorRef]);
            $attempt = (int) $cur->fetchColumn() + 1;
            $failed = $attempt >= 8;
            $delay = min(3600, 30 * (2 ** min(7, max(0, $attempt - 1))));
            $db->prepare('UPDATE bsky_actor_refresh_queue SET status = ?, attempts = ?, next_attempt_at = ?, locked_at = NULL, last_error = ? WHERE owner_user_id = ? AND actor_ref = ?')
                ->execute([$failed ? 'failed' : 'pending', $attempt, gmdate('c', time() + $delay), substr($e->getMessage(), 0, 300), $owner, $actorRef]);
            $stats[$failed ? 'failed' : 'retried']++;
        }
    }
    return $stats;
}

/** Authenticated calls and local cache effects stay in this one PHP process. */
function ap_bsky_actor_refresh_apply(int $owner, string $actorRef, ?string $route, array &$stats, callable $cpuNow): void
{
    $route ??= match (true) {
        str_starts_with($actorRef, '__vaak_profile_counts__:') => 'counts',
        str_starts_with($actorRef, '__vaak_own_posts__:') => 'own_posts',
        str_starts_with($actorRef, '__vaak_sync__:') => 'sync',
        default => 'profile',
    };
    $jobKind = str_starts_with($actorRef, '__vaak_')
        ? preg_replace('/[^a-z_:]/', '', implode(':', array_slice(explode(':', $actorRef), 0, 2))) ?: 'vaak'
        : 'actor';
    $jobCpu = $cpuNow();
    try {
        if ($route === 'counts') {
            $handle = substr($actorRef, strlen('__vaak_profile_counts__:'));
            $result = function_exists('ap_bsky_public_profile_counts')
                ? ap_bsky_public_profile_counts($handle, 120, true)
                : ['ok' => false, 'error' => 'Counts helper missing'];
            if (empty($result['ok'])) {
                throw new RuntimeException((string) ($result['error'] ?? 'Bluesky profile counts refresh failed'));
            }
            return;
        }
        if ($route === 'own_posts') {
            $parsed = ap_bsky_own_posts_backfill_parse($actorRef);
            $did = $parsed['did'];
            $cursor = $parsed['cursor'];
            if ($did === '') {
                throw new RuntimeException('Invalid Bluesky author for post backfill');
            }
            // A continuation queued before a relink belongs to the former DID.
            $session = ap_bsky_session_row($owner);
            if ($session === null) {
                throw new RuntimeException('Bluesky session unavailable');
            }
            if (ap_bsky_session_did($session) !== $did) return;
            // Keep migration work deliberately incremental: one small page
            // per queue lease, with a short pause before the continuation.
            $result = ap_bsky_get_author_feed($owner, 25, $cursor);
            if (empty($result['ok'])) {
                throw new RuntimeException((string) ($result['error'] ?? 'Bluesky author feed backfill failed'));
            }
            $feed = is_array($result['feed'] ?? null) ? $result['feed'] : [];
            // getAuthorFeed indexes the durable cache; this import creates
            // local Your Posts entries only for posts owned by this user.
            ap_bsky_import_own_feed_as_local($owner, $feed);
            $nextCursor = trim((string) ($result['cursor'] ?? ''));
            if ($nextCursor !== '') {
                ap_bsky_own_posts_backfill_enqueue($owner, $did, $nextCursor, 10);
            }
            return;
        }
        if ($route === 'sync') {
            $kind = substr($actorRef, strlen('__vaak_sync__:'));
            $result = ['ok' => false, 'error' => 'Unknown collection sync'];
            if ($kind === 'lists') {
                require_once __DIR__ . '/ap-lists.php';
                $result = function_exists('ap_lists_sync_bsky')
                    ? ap_lists_sync_bsky($owner, true)
                    : ['ok' => false, 'error' => 'List sync unavailable'];
            } elseif ($kind === 'starter_packs') {
                $result = ap_bsky_starter_packs_refresh_worker($owner);
            } elseif ($kind === 'favourites' && function_exists('ap_bsky_get_favourites')) {
                $result = ap_bsky_get_favourites($owner, 200, true);
            } elseif ($kind === 'favourites') {
                $result = ['ok' => false, 'error' => 'Favourites sync unavailable'];
            } elseif ($kind === 'bookmarks' && function_exists('ap_bsky_get_bookmarks')) {
                $result = ap_bsky_get_bookmarks($owner, 200, true);
            } elseif ($kind === 'bookmarks') {
                $result = ['ok' => true, 'skipped' => true];
            } elseif ($kind === 'timeline') {
                // Refresh only the durable head. Page requests consume the
                // previous head and never wait on this network call.
                $result = ap_bsky_get_timeline($owner, 40, null);
                if (!empty($result['ok']) && is_array($result['feed'] ?? null)) {
                    $feed = ap_bsky_filter_hidden_authors($owner, $result['feed']);
                    ap_bsky_index_feed_items($feed, $owner, 15);
                    ap_bsky_tl_cache_put(
                        ap_bsky_tl_cache_key($owner, 'following', null, false),
                        $feed,
                        isset($result['cursor']) && is_string($result['cursor']) ? $result['cursor'] : null,
                        (string) ($result['source'] ?? 'home')
                    );
                    if (function_exists('ap_bsky_reconcile_deleted_crossposts')) {
                        ap_bsky_reconcile_deleted_crossposts($owner, 12);
                    }
                    if ($feed !== [] && function_exists('ap_bsky_reconcile_timeline_cache_deletes')) {
                        ap_bsky_reconcile_timeline_cache_deletes($owner, $feed);
                    }
                }
            } elseif ($kind === 'follows') {
                $result = function_exists('ap_bsky_follow_sync_worker')
                    ? ap_bsky_follow_sync_worker($owner)
                    : ['ok' => true, 'skipped' => true];
            } elseif ($kind === 'reposts') {
                $result = ap_bsky_reconcile_own_reposts($owner);
            }
            if (empty($result['ok'])) {
                throw new RuntimeException((string) ($result['error'] ?? ($kind . ' synchronization failed')));
            }
            return;
        }
        $result = ap_bsky_get_profile($owner, $actorRef);
        if (empty($result['ok']) || !is_array($result['profile'] ?? null)) {
            throw new RuntimeException((string) ($result['error'] ?? 'Profile fetch failed'));
        }
        ap_bsky_actor_profile_cache_upsert($actorRef, $owner, $result['profile']);
        // Refresh recent posts + tombstone deletes in that window.
        $feedActor = trim((string) ($result['profile']['did'] ?? $actorRef));
        if ($feedActor === '') {
            $feedActor = $actorRef;
        }
        // Bank the profile half so the log tells profile and feed CPU apart.
        $stats['cpu_ms']['actor'] = (int) (($stats['cpu_ms']['actor'] ?? 0) + round($cpuNow() - $jobCpu));
        $jobCpu = $cpuNow();
        $jobKind = 'actor_feed';
        $feedRes = ap_bsky_get_author_feed($owner, 40, null, $feedActor);
        if (empty($feedRes['ok'])) {
            // Profile succeeded; feed refresh is best-effort (private/blocked authors).
            error_log('[ap-bsky] author feed refresh soft-fail owner=' . $owner . ' actor=' . $feedActor . ' err=' . (string) ($feedRes['error'] ?? 'fail'));
        }
    } finally {
        $stats['cpu_ms'][$jobKind] = (int) (($stats['cpu_ms'][$jobKind] ?? 0) + round($cpuNow() - $jobCpu));
    }
}
