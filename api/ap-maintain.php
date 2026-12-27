<?php
/**
 * Lightweight ActivityPub maintenance for mkultra.monster.
 *
 * Usage:
 *   php ap-maintain.php                  # daily: prune events, soft-deleted mentions and DMs,
 *                                        # expired oauth rows, tmp caches, stale remote
 *                                        # emoji/actors/link-previews; ANALYZE
 *   php ap-maintain.php --dry-run
 *   php ap-maintain.php --search-gaps-only --dry-run  # preview one historical window
 *   php ap-maintain.php --search-gaps-only            # repair one window
 *   php ap-maintain.php --events-days=30
 *   php ap-maintain.php --mention-gone-days=30 # soft-deleted mentions and DMs (7–180 days)
 *   php ap-maintain.php --vacuum         # also VACUUM (weekly; locks DB briefly)
 *   php ap-maintain.php --vacuum-only    # VACUUM + ANALYZE only
 *   php ap-maintain.php --archive-days=90 # ap_cold_archive retention (default 90)
 *
 * Cron (recommended):
 *   45 4 * * * www-data php /srv/mkultra/html/api/ap-maintain.php --events-days=30 >> /var/log/mkultra/ap-maintain.log 2>&1
 *   15 5 * * 0 www-data php /srv/mkultra/html/api/ap-maintain.php --vacuum-only >> /var/log/mkultra/ap-maintain.log 2>&1
 *
 * Related (separate cron): ap-media-cleanup.php purges unused R2 avatar/header blobs (30d).
 * Local post retention is opt-in per profile and disabled by default.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('AP_MAINTAIN_LIB_ONLY')) {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

require_once __DIR__ . '/ap-db.php';
if (PHP_SAPI === 'cli') require_once __DIR__ . '/ap-maintain-archive.php';

if (defined('AP_MAINTAIN_LIB_ONLY')) {
    return;
}

require_once __DIR__ . '/ap-maintain-cache.php';

$dryRun = false;
$vacuum = false;
$vacuumOnly = false;
$eventsDays = 30;
$mentionGoneDays = 30;
$oauthGoneDays = 7; // revoked / fully-expired OAuth tokens
$sessionGuestDays = 2; // visitor sessions with no sign-in
$emojiDays = 30;
$actorDays = 60;
$queueDays = 7;
$archiveDays = 90;

foreach ($argv as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    }
    if ($arg === '--vacuum') {
        $vacuum = true;
    }
    if ($arg === '--vacuum-only') {
        $vacuumOnly = true;
        $vacuum = true;
    }
    if (preg_match('/^--events-days=(\d+)$/', $arg, $m)) {
        $eventsDays = max(3, min(90, (int) $m[1]));
    }
    if (preg_match('/^--mention-gone-days=(\d+)$/', $arg, $m)) {
        $mentionGoneDays = max(7, min(180, (int) $m[1]));
    }
    if (preg_match('/^--oauth-gone-days=(\d+)$/', $arg, $m)) {
        $oauthGoneDays = max(7, min(180, (int) $m[1]));
    }
    if (preg_match('/^--emoji-days=(\d+)$/', $arg, $m)) {
        $emojiDays = max(7, min(180, (int) $m[1]));
    }
    if (preg_match('/^--actor-days=(\d+)$/', $arg, $m)) {
        $actorDays = max(14, min(365, (int) $m[1]));
    }
    if (preg_match('/^--queue-days=(\d+)$/', $arg, $m)) {
        $queueDays = max(1, min(90, (int) $m[1]));
    }
    if (preg_match('/^--archive-days=(\d+)$/', $arg, $m)) {
        $archiveDays = max(30, min(1825, (int) $m[1]));
    }
}

// Do not run the migration helper's observation writes during previews.
define('AP_MAINTAIN_BSKY_REFRESH', !$dryRun && !$vacuumOnly && !in_array('--search-gaps-only', $argv, true));

$lockPath = '/tmp/ap-maintain.lock';
$lockFh = @fopen($lockPath, 'c+');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, sprintf("[%s] maintain busy\n", gmdate('c')));
    exit(0);
}

$stats = [
    'events_deleted' => 0,
    'mentions_deleted' => 0,
    'direct_messages_deleted' => 0,
    'notification_projection_deleted' => 0,
    'oauth_deleted' => 0,
    'tmp_deleted' => 0,
    'sessions_deleted' => 0,
    'emoji_deleted' => 0,
    'emoji_meta_deleted' => 0,
    'actors_deleted' => 0,
    'retention_deleted' => 0,
    'retention_errors' => 0,
    'link_previews_deleted' => 0,
    'bsky_posts_deleted' => 0,
    'bsky_post_links_deleted' => 0,
    'queue_rows_deleted' => 0,
    'cold_archive_deleted' => 0,
    'archive_conflicts' => 0,
    'signal_rows_deleted' => 0,
    'downrank_suppression_deleted' => 0,
    'asks_deleted' => 0,
    'relationship_sets_warmed' => 0,
    'analyzed' => 0,
    'vacuumed' => 0,
    'errors' => 0,
];

$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$log = static function (string $msg) use ($dryRun): void {
    fwrite(STDOUT, sprintf("[%s]%s %s\n", gmdate('c'), $dryRun ? ' dry-run' : '', $msg));
};

/** Keep pruned federation/queue records in a compact cold tier. */
function ap_maintain_ensure_cold_archive(PDO $db, bool $isPostgres): void
{
    $db->exec($isPostgres ? <<<'SQL'
CREATE TABLE IF NOT EXISTS ap_cold_archive (
    id BIGSERIAL PRIMARY KEY,
    source_table TEXT NOT NULL,
    source_id TEXT NOT NULL,
    occurred_at TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    archived_at TEXT NOT NULL,
    UNIQUE(source_table, source_id)
)
SQL : <<<'SQL'
CREATE TABLE IF NOT EXISTS ap_cold_archive (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_table TEXT NOT NULL,
    source_id TEXT NOT NULL,
    occurred_at TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    archived_at TEXT NOT NULL,
    UNIQUE(source_table, source_id)
)
SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ap_cold_archive_time ON ap_cold_archive(occurred_at DESC)');
}

/**
 * Terminal queue rows deleted after --queue-days. Only `archive` states are
 * copied to ap_cold_archive first: failed rows stay reviewable, while a
 * succeeded delivery or cache warm is a receipt nobody reads (those copies
 * were most of the cold tier).
 *
 * @return list<array{table:string,time:string,states:list<string>,archive:list<string>}>
 */
function ap_maintain_queue_retention_plan(): array
{
    return [
        ['table' => 'ap_publish_delivery_queue', 'time' => 'updated_at', 'states' => ['succeeded', 'failed'], 'archive' => ['failed']],
        // 'resolved' rows were closed by hand; nothing ever pruned them.
        ['table' => 'ap_fanout_delivery_queue', 'time' => 'updated_at', 'states' => ['succeeded', 'failed', 'resolved'], 'archive' => ['failed']],
        ['table' => 'ap_media_warm_queue', 'time' => 'updated_at', 'states' => ['succeeded', 'failed'], 'archive' => ['failed']],
        ['table' => 'bsky_actor_refresh_queue', 'time' => 'queued_at', 'states' => ['succeeded', 'failed'], 'archive' => ['failed']],
    ];
}

// Claude: keep the guest allowlist paired with session_prune.rs. A valid
// prefix is insufficient. Unknown fields and serializers wait for full TTL.
function ap_maintain_guest_session(string $raw): bool
{
    $field = '~\\G(?:_vaak_(?:cookie_touched|last_seen)\\|i:[0-9]+;|(?:_vaak_csrf|draft|vaak_flash_ok|vaak_flash_err)\\|s:([0-9]{1,5}):"([^"]*)";)~';
    $offset = 0;
    while ($offset < strlen($raw)) {
        if (preg_match($field, $raw, $matches, 0, $offset) !== 1) return false;
        if (isset($matches[1]) && $matches[1] !== (string) strlen($matches[2])) return false;
        $offset += strlen($matches[0]);
    }
    return true;
}

/** @return array{deleted:int,kept:int,busy:int,errors:int} */
function ap_maintain_prune_sessions(string $dir, int $now, int $ttl, int $guestMaxAge, bool $dryRun): array
{
    $out = ['deleted'=>0, 'kept'=>0, 'busy'=>0, 'errors'=>0];
    // Only the dedicated save path and the known policy can reach Rust.
    // A TTL change needs an explicit policy review before native cutover.
    if ($dir === '/var/lib/mkultra/ap/sessions' && $ttl === 90 * 86400 && $guestMaxAge === 2 * 86400) {
        require_once __DIR__ . '/ap-rust-worker-bridge.php';
        $args = ['--now', (string) $now];
        if ($dryRun) $args[] = '--dry-run';
        $result = ap_rust_worker_exchange('session-prune', $args, static fn () => throw new RuntimeException('Unexpected session operation'));
        if ($result !== null) {
            foreach ($out as $key => $_) {
                if (!is_int($result[$key] ?? null) || $result[$key] < 0) throw new RuntimeException('Invalid session counts');
                $out[$key] = $result[$key];
            }
            return $out;
        }
    }
    clearstatcache(true, $dir);
    $root = @lstat($dir);
    if (!$root) return $out;
    if (($root['mode'] & 0170022) !== 0040000 || !function_exists('posix_geteuid')
        || $root['uid'] !== posix_geteuid()) throw new RuntimeException('Unsafe session directory');
    foreach (new DirectoryIterator($dir) as $file) {
        if (!preg_match('/^sess_[A-Za-z0-9,_-]+$/D', $file->getFilename())) continue;
        $path = $file->getPathname();
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$before) continue;
        if (($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1
            || $before['uid'] !== $root['uid'] || $now - $before['mtime'] <= $guestMaxAge) {
            $out['kept']++;
            continue;
        }
        $fh = @fopen($path, 'rb');
        if (!$fh) { $out['errors']++; continue; }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) { $out['busy']++; continue; }
            $held = fstat($fh);
            if (!$held || $held['ino'] !== $before['ino'] || $held['dev'] !== $before['dev']
                || $held['nlink'] !== 1 || $now - $held['mtime'] <= $guestMaxAge) {
                $out['kept']++;
                continue;
            }
            if ($now - $held['mtime'] <= $ttl) {
                $raw = $held['size'] <= 65536 ? stream_get_contents($fh, 65537) : false;
                if ($raw === false || strlen($raw) !== $held['size'] || !ap_maintain_guest_session($raw)) {
                    $out['kept']++;
                    continue;
                }
            }
            clearstatcache(true, $path);
            $current = @lstat($path);
            $parent = @lstat($dir);
            if (!$current || !$parent || $parent['ino'] !== $root['ino'] || $parent['dev'] !== $root['dev']
                || $current['ino'] !== $held['ino'] || $current['dev'] !== $held['dev']
                || $current['mtime'] !== $held['mtime'] || $current['nlink'] !== 1) {
                $out['kept']++;
                continue;
            }
            if ($dryRun || @unlink($path)) $out['deleted']++;
            else $out['errors']++;
        } finally {
            fclose($fh);
        }
    }
    return $out;
}

function ap_maintain_search_gaps(PDO $db, bool $dryRun, callable $log): bool
{
    $result = ap_search_fts_gaps($db, $dryRun);
    if ($result === null) {
        $log('search gaps skipped (disabled or unavailable)');
        return false;
    }
    $log(sprintf('search gaps scanned=%d missing=%d repaired=%d complete=%d',
        $result['scanned'], $result['missing'], $result['repaired'], $result['complete']));
    return true;
}

try {
    if (in_array('--search-gaps-only', $argv, true)) {
        // Avoid the general application schema bootstrap in standalone previews.
        $dsn = ap_db_postgres_dsn() ?? throw new RuntimeException('Search repair needs PostgreSQL');
        $db = ap_db_postgres_connect($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null, false);
        $db->exec("SET statement_timeout='3s'; SET default_transaction_read_only=on");
        exit(ap_maintain_search_gaps($db, $dryRun, $log) ? 0 : 1);
    }
    $db = ap_db();
    $isPostgres = ap_db_driver() === 'pgsql';

    // Warm the owner-scoped relationship sets outside web requests. Redis is
    // only a read-through accelerator; these helpers rebuild from PostgreSQL
    // when a set is absent, so an empty/unavailable cache remains safe.
    if (!$dryRun && function_exists('ap_db_default_owner_user_id')) {
        $warmOwner = (int) ap_db_default_owner_user_id();
        if ($warmOwner > 0) {
            try {
                ap_following_id_set(null, $warmOwner, true);
                ap_followers_id_set(null, $warmOwner, true);
                ap_blocks_actor_id_set($warmOwner);
                $stats['relationship_sets_warmed'] = 3;
                ap_bsky_followed_handle_map_warm($warmOwner);
                $stats['relationship_sets_warmed']++;
            } catch (Throwable $e) {
                error_log('[ap-maintain] relationship set warm: ' . $e->getMessage());
            }
        }
    }

    if (!$vacuumOnly) {
        // Key expiry is enforced on writes even when maintenance is delayed.
        try {
            $expired = ap_maintain_cache_prune($db, time(), $dryRun, 'masto-status-key-prune');
            $stats['masto_status_keys_expired'] = $expired;
            if (!$dryRun && $expired === 10000) $log('masto_status_keys cap_reached=1');
        } catch (Throwable $e) {
            $log('Status key cleanup skipped: ' . $e->getCode());
        }

        // Unanswered Asks are intentionally temporary. They are private inbox
        // requests, not permanent posts, and expire 48 hours after receipt.
        try {
            $askCutoff = $nowUtc->modify('-48 hours')->format('c');
            $n = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, 'ask-prune');
            if ($dryRun) {
                $log("would_delete expired unanswered Asks count={$n} older_than={$askCutoff}");
            } elseif ($n > 0) {
                $stats['asks_deleted'] = $n;
                $log("deleted expired unanswered Asks count={$n} older_than={$askCutoff}");
            } else {
                $log("unanswered Ask cleanup: nothing older than {$askCutoff}");
            }
        } catch (Throwable $e) {
            // Older installations may not have the optional Ask table yet.
            $log('Ask cleanup skipped: ' . $e->getMessage());
        }

        try {
            ap_maintain_ensure_cold_archive($db, $isPostgres);
            $stats['cold_archive_deleted'] = ap_maintain_cache_prune(
                $db, $nowUtc->getTimestamp(), $dryRun, 'cold-archive-prune', $archiveDays
            );
        } catch (Throwable $e) {
            $log('cold archive unavailable: ' . $e->getMessage());
        }
        // --- Durable worker queue retention ---
        // Delivery and cache-warming rows are operational history, not user
        // content. Keep a short terminal history so the tables stay small and
        // due-job scans remain fast. User action rows are retained longer for
        // troubleshooting and are deliberately handled separately below.
        $queueCutoff = $nowUtc->modify('-' . $queueDays . ' days')->format('c');
        foreach (ap_maintain_queue_retention_plan() as $queuePrune) {
            $table = $queuePrune['table'];
            try {
                if ($isPostgres && !$db->query("SELECT to_regclass('$table')")->fetchColumn()) continue;
                $result = ap_maintain_move_archive($db, $table, $nowUtc->getTimestamp(), $queueDays, $dryRun);
                $stats['queue_rows_deleted'] += $result['deleted'];
                $stats['archive_conflicts'] += $result['conflicts'];
                if ($dryRun) $log("would_delete queue_rows table={$table} count={$result['deleted']} older_than={$queueCutoff}");
                if ($result['conflicts']) $log("archive conflicts retained table={$table} count={$result['conflicts']}");
            } catch (Throwable $e) {
                $stats['errors']++;
                $log("queue retention stopped table={$table} code=" . $e->getCode());
            }
        }

        // The scoring windows and decay stay independent of scheduled retention.
        try {
            $n = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, 'signal-prune');
            $stats['signal_rows_deleted'] += $n;
            $log(($dryRun ? 'would_delete' : 'deleted') . " ap_user_signals count=$n older_than_days=90");
        } catch (Throwable $e) {
            $log('signal retention skipped: ' . $e->getCode());
        }

        // --- Optional per-account local post retention ---
        // This is deliberately opt-in. Only notes under the enabled local
        // actor's own /users/{key}/notes/ namespace are eligible.
        try {
            $profiles = $db->query(
                "SELECT actor_key FROM actor_profile
                 WHERE COALESCE(auto_delete_posts_7d, 0) = 1"
            )->fetchAll() ?: [];
            if ($profiles) {
                require_once __DIR__ . '/ap-inbox.php';
            }
            $retentionCutoff = $nowUtc->modify('-7 days')->format('c');
            foreach ($profiles as $profileRow) {
                $actorKey = strtolower(trim((string) ($profileRow['actor_key'] ?? '')));
                if ($actorKey === '' || !preg_match('/^[a-z0-9_]+$/', $actorKey)) {
                    continue;
                }
                $actorId = 'https://mkultra.monster/users/' . $actorKey;
                $stOld = $db->prepare(
                    'SELECT local_id, note_id FROM masto_statuses
                     WHERE substr(note_id,1,length(?)) = ? AND published < ?
                     ORDER BY published ASC, local_id ASC LIMIT 50'
                );
                $stOld->execute([$actorId . '/notes/', $actorId . '/notes/', $retentionCutoff]);
                $oldRows = $stOld->fetchAll() ?: [];
                if (!$oldRows) {
                    continue;
                }
                if ($dryRun) {
                    $log("would_delete local_posts actor=$actorKey count=" . count($oldRows) . " older_than=$retentionCutoff");
                    continue;
                }
                // Bind signing/delivery to the account being retained, not the
                // default operator account, before federating Delete activities.
                if (function_exists('ap_request_actor_set')) {
                    ap_request_actor_set($actorKey);
                }
                foreach ($oldRows as $oldRow) {
                    $mediaRows = [];
                    try {
                        $mediaSt = $db->prepare('SELECT local_id, s3_key FROM masto_media WHERE status_local_id = ?');
                        $mediaSt->execute([(int) ($oldRow['local_id'] ?? 0)]);
                        $mediaRows = $mediaSt->fetchAll() ?: [];
                    } catch (Throwable $e) {
                        $mediaRows = [];
                    }
                    $res = function_exists('ap_delete_local_status')
                        ? ap_delete_local_status((int) ($oldRow['local_id'] ?? 0))
                        : ['ok' => false, 'error' => 'Delete helper unavailable'];
                    if (!empty($res['ok'])) {
                        $stats['retention_deleted']++;
                        foreach ($mediaRows as $mediaRow) {
                            $mediaKey = (string) ($mediaRow['s3_key'] ?? '');
                            if ($mediaKey !== '' && function_exists('ap_r2_delete_object')) {
                                ap_r2_delete_object($mediaKey, true);
                                // Video posters use the same key with a
                                // -preview.jpg suffix and are safe to remove
                                // only within the local-media prefix too.
                                if (preg_match('/\.[a-z0-9]+$/i', $mediaKey)) {
                                    $posterKey = preg_replace('/\.[a-z0-9]+$/i', '-preview.jpg', $mediaKey);
                                    if (is_string($posterKey)) {
                                        ap_r2_delete_object($posterKey, true);
                                    }
                                }
                            }
                            try {
                                $db->prepare('DELETE FROM masto_media WHERE local_id = ?')->execute([(int) ($mediaRow['local_id'] ?? 0)]);
                            } catch (Throwable $e) {
                                $stats['retention_errors']++;
                            }
                        }
                    } else {
                        $stats['retention_errors']++;
                        $log('local retention error actor=' . $actorKey . ': ' . (string) ($res['error'] ?? 'delete failed'));
                    }
                }
                if (function_exists('ap_request_actor_set')) {
                    ap_request_actor_set(null);
                }
            }
            if ($profiles) {
                $log('local post retention deleted=' . $stats['retention_deleted'] . ' errors=' . $stats['retention_errors']);
            }
        } catch (Throwable $e) {
            $stats['retention_errors']++;
            $log('local post retention error: ' . $e->getMessage());
        }

        // --- Firehose / Home events retention ---
        $eventsCutoff = $nowUtc->modify('-' . $eventsDays . ' days')->format('c');
        // Remote content only. Rows written by local accounts (their boosts,
        // likes, follows) are their own history: the profile Boosts tab and
        // other surfaces read them long after the remote cache expires.
        try {
            $result = ap_maintain_move_archive($db, 'events', $nowUtc->getTimestamp(), $eventsDays, $dryRun);
            $stats['archive_conflicts'] += $result['conflicts'];
            if (!$dryRun) $stats['events_deleted'] = $result['deleted'];
            $log(($dryRun ? 'would_delete' : 'deleted') . " events older_than=$eventsCutoff count={$result['deleted']}");
            if ($result['conflicts']) $log("archive conflicts retained table=events count={$result['conflicts']}");
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('events retention stopped code=' . $e->getCode());
        }

        // --- Bluesky durable post cache (same retention window as events) ---
        try {
            if (is_file(__DIR__ . '/ap-bsky.php')) {
                require_once __DIR__ . '/ap-bsky.php';
                $bskyPrune = ap_bsky_posts_prune($eventsCutoff, $dryRun, $pruneProgress);
                $stats['bsky_posts_deleted'] = (int) ($bskyPrune['posts'] ?? 0);
                $stats['bsky_post_links_deleted'] = (int) ($bskyPrune['links'] ?? 0);
                $stats['bsky_post_observations_deleted'] = (int) ($bskyPrune['observations'] ?? 0);
                $stats['bsky_post_gone_deleted'] = (int) ($bskyPrune['gone'] ?? 0);
                $stats['bsky_prune_batches'] = $pruneProgress['rounds'];
                $stats['bsky_prune_limited'] = $pruneProgress['limited'];
                $stats['bsky_gone_checks_deleted'] = $pruneProgress['checks'];
                $log(
                    ($dryRun ? 'would_delete' : 'deleted')
                    . " bsky_posts older_than=$eventsCutoff count={$bskyPrune['posts']}"
                    . " orphan_links={$bskyPrune['links']} orphan_observations={$bskyPrune['observations']}"
                    . " gone={$bskyPrune['gone']}"
                    . ($dryRun ? '' : " sweep_checks={$pruneProgress['checks']} batches={$pruneProgress['rounds']}")
                    . ($pruneProgress['limited'] ? ' budget_reached=1' : '')
                );
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('bsky_posts prune error: ' . $e->getMessage());
        }

        if (!$dryRun) {
            try {
                require_once __DIR__ . '/ap-search-fts.php';
                $dropped = ap_search_fts_forget_missing();
                $caught = ap_search_fts_catch_up_events(1500, 40);
                $log('search index dropped_missing=' . $dropped . ' indexed_events=' . $caught);
            } catch (Throwable $e) {
                $log('search index maintain error: ' . $e->getMessage());
            }
        }

        if ($isPostgres && getenv('VAAK_RUST_SEARCH_GAPS') !== '0') {
            try {
                ap_maintain_search_gaps($db, $dryRun, $log);
            } catch (Throwable $e) {
                $stats['errors']++;
                $log('search gap pass failed: ' . get_class($e));
            }
        }

        // Claude: both use --mention-gone-days and the same UTC start time.
        // Only the daily CLI invokes these. Never purge by actor, object or creation time.
        $mentionCutoff = $nowUtc->modify('-' . $mentionGoneDays . ' days')->format('c');
        foreach ([
            'deleted-mentions-prune' => ['mentions_deleted', 'mentions'],
            'deleted-dms-prune' => ['direct_messages_deleted', 'DMs'],
        ] as $command => [$counter, $label]) {
            try {
                $n = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, $command, $mentionGoneDays);
                if (!$dryRun) $stats[$counter] = $n;
                $log(($dryRun ? 'would_delete' : 'deleted') . " soft-deleted $label older_than=$mentionCutoff count=$n");
            } catch (Throwable $e) {
                if ($command === 'deleted-dms-prune' && $e instanceof PDOException
                    && ((string)$e->getCode() === '42P01' || (!$isPostgres && str_contains($e->getMessage(), 'no such table: direct_messages')))) {
                    $log('DM cleanup skipped: optional table missing');
                    continue;
                }
                $stats['errors']++;
                $log("$label purge failed: " . get_class($e) . ' code=' . $e->getCode());
            }
        }

        // --- Notification projection retention ---
        // The projection is rebuildable and must stay bounded; authoritative
        // mentions/events retention and privacy checks remain independent.
        try {
            $projectionCutoff = $nowUtc->modify('-30 days')->format('c');
            $n = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, 'notification-projection-prune');
            if (!$dryRun) $stats['notification_projection_deleted'] = $n;
            if ($n === 0) {
                $log('notification projection prune: no eligible rows');
            } elseif ($dryRun) {
                $log("would_delete notification_projection older_than=$projectionCutoff count=$n");
            } else {
                $log("deleted notification_projection count=$n" . ($n === 10000 ? ' cap_reached=1' : ''));
            }
        } catch (Throwable $e) {
            // Older installations may not have the optional projection yet.
            $log('notification projection prune skipped: ' . $e->getMessage());
        }

        // --- OAuth: drop revoked + fully expired tokens; keep app registrations ---
        try {
            $now = $nowUtc->getTimestamp();
            $revoked = ap_maintain_cache_prune($db, $now, $dryRun, 'oauth-revoked-prune', $oauthGoneDays);
            if (!$dryRun) $stats['oauth_deleted'] = $revoked;
            $expired = ap_maintain_cache_prune($db, $now, $dryRun, 'oauth-expired-prune');
            if ($dryRun) {
                $log('would_delete oauth_tokens count=' . ($revoked + $expired) . " after_days=$oauthGoneDays");
            } else {
                $stats['oauth_deleted'] += $expired;
                $log("deleted oauth_tokens revoked=$revoked expired=$expired apps=0 after_days=$oauthGoneDays");
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('oauth purge error: ' . get_class($e));
        }

        // --- Tmp key + rate caches (+ short Bluesky head cache files) ---
        require_once __DIR__ . '/ap-tmp-retention.php';
        try {
            [$engine, $count, $errors] = ap_tmp_cache_prune(time(), $dryRun);
            $stats['tmp_deleted'] += $count;
            $stats['errors'] += $errors;
            $log(($dryRun ? 'would_delete' : 'deleted') . " tmp cache files count=$count max_age_h=48 errors=$errors engine=$engine");
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('tmp cache cleanup deferred (' . get_class($e) . ')');
        }

        // --- PHP login sessions (VAAK's own save path; PHP GC never runs) ---
        try {
            $sessionTtl = defined('AP_AUTH_SESSION_TTL') ? (int) AP_AUTH_SESSION_TTL : 7776000;
            $sess = ap_maintain_prune_sessions('/var/lib/mkultra/ap/sessions', time(), $sessionTtl, $sessionGuestDays * 86400, $dryRun);
            $stats['sessions_deleted'] = $sess['deleted'];
            $stats['errors'] += $sess['errors'];
            $log(($dryRun ? 'would_delete' : 'deleted') . " sessions count={$sess['deleted']} kept={$sess['kept']} busy={$sess['busy']} errors={$sess['errors']} guest_days=$sessionGuestDays");
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('session prune error: ' . get_class($e));
        }

        // --- Remote custom emoji cache (re-fetched on demand) ---
        try {
            $emojiCutoff = $nowUtc->modify('-' . $emojiDays . ' days')->format('c');
            [$nEmoji, $nMeta] = ap_maintain_emoji_prune($db, $nowUtc->getTimestamp(), $emojiDays, $dryRun);
            if (!$dryRun) {
                $stats['emoji_deleted'] = $nEmoji;
                $stats['emoji_meta_deleted'] = $nMeta;
            }
            $log(($dryRun ? 'would_delete' : 'deleted')
                . " remote_custom_emojis count=$nEmoji host_meta=$nMeta older_than=$emojiCutoff"
                . (!$dryRun && max($nEmoji, $nMeta) === 10000 ? ' cap_reached=1' : ''));
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('emoji purge error: ' . $e->getMessage());
        }

        // --- Stale remote_actors (keep anyone we follow / who follows us) ---
        try {
            $actorCutoff = $nowUtc->modify('-' . $actorDays . ' days')->format('c');
            require_once __DIR__ . '/ap-actor-retention.php';
            $actors = ap_maintain_actor_prune($db, $nowUtc->getTimestamp(), $actorDays, $dryRun);
            if (!$dryRun) $stats['actors_deleted'] = $actors['deleted'];
            $log(($dryRun ? 'would_delete' : 'deleted') . " remote_actors count={$actors['deleted']} older_than=$actorCutoff"
                . " engine={$actors['engine']} deferred=" . (int) $actors['deferred']);
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('remote_actors purge error: ' . $e->getCode());
        }

        // --- Expired link preview cards ---
        try {
            $cards = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, 'preview-prune');
            if ($dryRun) {
                $log("would_delete link_preview_cards expired count=$cards");
            } else {
                $stats['link_previews_deleted'] = $cards;
                $log("deleted link_preview_cards count=$cards" . ($cards === 10000 ? ' cap_reached=1' : ''));
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('link_preview purge error: ' . $e->getMessage());
        }

        // --- Expired temporary Home downranking signals ---
        // Claude: only cron deletes stale and exempt signals. Keep each pass
        // independent so an interrupted expiry page is never replayed here.
        foreach ([
            'home-suppression-prune' => ['downrank_suppression_deleted', 'expired'],
            'home-exempt-prune' => ['downrank_local_deleted', 'local/admin'],
        ] as $command => [$counter, $kind]) {
            try {
                $n = ap_maintain_cache_prune($db, $nowUtc->getTimestamp(), $dryRun, $command);
                if (!$dryRun) $stats[$counter] = $n;
                $log(($dryRun ? 'would_delete' : 'deleted') . " $kind home downranking signals count=" . $n
                    . (!$dryRun && $n === 10000 ? ' cap_reached=1' : ''));
            } catch (Throwable $e) {
                // Older installations may not have this optional table.
                if ($e instanceof PDOException && ((string)$e->getCode() === '42P01'
                    || (!$isPostgres && str_contains($e->getMessage(), 'no such table: ap_home_suppression')))) {
                    $log('downranking cleanup skipped: optional table missing');
                    break;
                }
                $stats['errors']++;
                $log("downranking $kind cleanup failed: " . $e->getMessage());
            }
        }
    }

    // --- Planner statistics (cheap) ---
    if (!$dryRun) {
        $db->exec('ANALYZE');
        $stats['analyzed'] = 1;
        $log('ANALYZE ok');
    } else {
        $log('would ANALYZE');
    }

    // --- VACUUM (weekly; exclusive on SQLite) ---
    if ($vacuum) {
        if ($dryRun) {
            $log('would VACUUM');
        } else {
            if (!$isPostgres) {
                // Ensure no long-lived WAL buildup before SQLite VACUUM.
                $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            }
            $db->exec('VACUUM');
            $stats['vacuumed'] = 1;
            $log('VACUUM ok');
        }
    }

    if ($isPostgres) {
        $mb = round(((int) $db->query('SELECT pg_database_size(current_database())')->fetchColumn()) / 1048576, 2);
    } else {
        $pageCount = (int) $db->query('PRAGMA page_count')->fetchColumn();
        $pageSize = (int) $db->query('PRAGMA page_size')->fetchColumn();
        $mb = round(($pageCount * $pageSize) / 1048576, 2);
    }
    $eventsLeft = (int) $db->query('SELECT COUNT(*) FROM events')->fetchColumn();
    $log("done db_mb=$mb events=$eventsLeft " . json_encode($stats, JSON_UNESCAPED_SLASHES));
} catch (Throwable $e) {
    $stats['errors']++;
    fwrite(STDERR, sprintf("[%s] maintain fatal: %s\n", gmdate('c'), $e->getMessage()));
}

flock($lockFh, LOCK_UN);
fclose($lockFh);
@unlink($lockPath);
exit($stats['errors'] > 0 ? 2 : 0);
