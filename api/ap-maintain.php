<?php
/**
 * Lightweight ActivityPub maintenance for mkultra.monster.
 *
 * Usage:
 *   php ap-maintain.php                  # daily: prune events, soft-deleted mentions,
 *                                        # expired oauth rows, tmp caches, stale remote
 *                                        # emoji/actors/link-previews; ANALYZE
 *   php ap-maintain.php --dry-run
 *   php ap-maintain.php --search-gaps-only --dry-run  # preview one historical window
 *   php ap-maintain.php --search-gaps-only            # repair one window
 *   php ap-maintain.php --events-days=30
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
$tmpMaxAgeHours = 48;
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

$lockPath = '/tmp/ap-maintain.lock';
$lockFh = @fopen($lockPath, 'c+');
if ($lockFh === false || !flock($lockFh, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, sprintf("[%s] maintain busy\n", gmdate('c')));
    exit(0);
}

$stats = [
    'events_deleted' => 0,
    'mentions_deleted' => 0,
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

/**
 * Prune PHP session files in VAAK's own save path. Debian/Ubuntu PHP leaves
 * session.gc_probability at 0 and its sessionclean cron only sweeps the
 * default /var/lib/php/sessions, so nothing ever cleaned this folder.
 *  - any file untouched for longer than the session TTL is expired;
 *  - a file untouched for $guestMaxAge seconds that holds no sign-in, account
 *    list or pending two-factor state is a visitor/bot session and goes.
 * A file whose lock is held (a request using it right now) is skipped.
 *
 * @return array{deleted:int,kept:int,busy:int}
 */
function ap_maintain_prune_sessions(string $dir, int $now, int $ttl, int $guestMaxAge, bool $dryRun): array
{
    $out = ['deleted' => 0, 'kept' => 0, 'busy' => 0];
    if (!is_dir($dir)) {
        return $out;
    }
    $signedIn = ['vaak_user_id|', 'vaak_account_ids|', 'vaak_2fa_pending_user_id|', 'vaak_oauth_2fa|', 'vaak_authorize_uri|'];
    foreach (new DirectoryIterator($dir) as $file) {
        $name = $file->getFilename();
        if (!$file->isFile() || !str_starts_with($name, 'sess_')) {
            continue;
        }
        $age = $now - (int) $file->getMTime();
        if ($age <= $guestMaxAge) {
            $out['kept']++;
            continue;
        }
        $path = $file->getPathname();
        if ($age <= $ttl) {
            $raw = (string) @file_get_contents($path, false, null, 0, 65536);
            $holdsLogin = false;
            foreach ($signedIn as $key) {
                if (str_starts_with($raw, $key) || str_contains($raw, ';' . $key) || str_contains($raw, '}' . $key)) {
                    $holdsLogin = true;
                    break;
                }
            }
            if ($holdsLogin) {
                $out['kept']++;
                continue;
            }
        }
        $fh = @fopen($path, 'r');
        if ($fh === false) {
            continue;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            $out['busy']++;
            continue;
        }
        if ($dryRun || @unlink($path)) {
            $out['deleted']++;
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $out;
}

/** @param list<string> $states */
function ap_maintain_archive_expired(PDO $db, string $table, string $timeColumn, array $states, string $cutoff, bool $isPostgres, string $keepSql = ''): int
{
    $allowed = [
        'ap_publish_delivery_queue', 'ap_fanout_delivery_queue',
        'ap_media_warm_queue', 'bsky_actor_refresh_queue', 'events',
    ];
    if (!in_array($table, $allowed, true)) return 0;
    // Bind status first, then the age cutoff. The same order is used by the
    // DELETE that follows, so the cold archive cannot keep a different set.
    $params = [$cutoff];
    $where = "{$timeColumn} < ?";
    if ($states !== []) {
        $where = 'status IN (' . implode(',', array_fill(0, count($states), '?')) . ') AND ' . $where;
        $params = array_merge($states, [$cutoff]);
    }
    // Static SQL only (no binds): rows the caller's DELETE also keeps.
    if ($keepSql !== '') {
        $where .= ' AND ' . $keepSql;
    }
    $rows = $db->prepare("SELECT * FROM {$table} WHERE {$where}");
    $rows->execute($params);
    $insert = $db->prepare(
        'INSERT INTO ap_cold_archive (source_table, source_id, occurred_at, payload_json, archived_at)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT (source_table, source_id) DO NOTHING'
    );
    $count = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '') {
            $owner = (string) ($row['owner_user_id'] ?? '');
            $actor = (string) ($row['actor_ref'] ?? '');
            if ($owner !== '' && $actor !== '') {
                $id = $owner . ':' . $actor;
            }
        }
        if ($id === '') continue;
        $payload = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) continue;
        $insert->execute([$table, $id, (string) ($row[$timeColumn] ?? $cutoff), $payload, gmdate('c')]);
        $count++;
    }
    return $count;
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
                $bskyLib = __DIR__ . '/ap-bsky.php';
                if (is_file($bskyLib)) {
                    require_once $bskyLib;
                    ap_bsky_followed_handle_map_warm($warmOwner);
                    $stats['relationship_sets_warmed']++;
                }
            } catch (Throwable $e) {
                error_log('[ap-maintain] relationship set warm: ' . $e->getMessage());
            }
        }
    }

    if (!$vacuumOnly) {
        // Key expiry is enforced on writes even when maintenance is delayed.
        try {
            $sql = $dryRun ? 'SELECT COUNT(*) FROM masto_status_keys' : 'DELETE FROM masto_status_keys';
            $st = $db->prepare($sql . ' WHERE expires_at <= ?');
            $st->execute([time()]);
            $stats['masto_status_keys_expired'] = $dryRun ? (int)$st->fetchColumn() : $st->rowCount();
        } catch (Throwable $e) {
            $log('Status key cleanup skipped: ' . $e->getMessage());
        }

        // Unanswered Asks are intentionally temporary. They are private inbox
        // requests, not permanent posts, and expire 48 hours after receipt.
        try {
            $askCutoff = $nowUtc->modify('-48 hours')->format('c');
            $st = $db->prepare('SELECT COUNT(*) FROM ap_asks WHERE answered = 0 AND created_at < ?');
            $st->execute([$askCutoff]);
            $n = (int) $st->fetchColumn();
            if ($dryRun) {
                $log("would_delete expired unanswered Asks count={$n} older_than={$askCutoff}");
            } elseif ($n > 0) {
                $del = $db->prepare('DELETE FROM ap_asks WHERE answered = 0 AND created_at < ?');
                $del->execute([$askCutoff]);
                $stats['asks_deleted'] = $del->rowCount();
                $log("deleted expired unanswered Asks count={$stats['asks_deleted']} older_than={$askCutoff}");
            } else {
                $log("unanswered Ask cleanup: nothing older than {$askCutoff}");
            }
        } catch (Throwable $e) {
            // Older installations may not have the optional Ask table yet.
            $log('Ask cleanup skipped: ' . $e->getMessage());
        }

        try {
            ap_maintain_ensure_cold_archive($db, $isPostgres);
            $archiveCutoff = $nowUtc->modify('-' . $archiveDays . ' days')->format('c');
            if ($dryRun) {
                $st = $db->prepare('SELECT COUNT(*) FROM ap_cold_archive WHERE archived_at < ?');
                $st->execute([$archiveCutoff]);
                $stats['cold_archive_deleted'] = (int) $st->fetchColumn();
            } else {
                $st = $db->prepare('DELETE FROM ap_cold_archive WHERE archived_at < ?');
                $st->execute([$archiveCutoff]);
                $stats['cold_archive_deleted'] = $st->rowCount();
            }
        } catch (Throwable $e) {
            $log('cold archive unavailable: ' . $e->getMessage());
        }
        // --- Durable worker queue retention ---
        // Delivery and cache-warming rows are operational history, not user
        // content. Keep a short terminal history so the tables stay small and
        // due-job scans remain fast. User action rows are retained longer for
        // troubleshooting and are deliberately handled separately below.
        $queueCutoff = $nowUtc->modify('-' . $queueDays . ' days')->format('c');
        $queuePrunes = ap_maintain_queue_retention_plan();
        foreach ($queuePrunes as $queuePrune) {
            try {
                $stateSql = implode(',', array_fill(0, count($queuePrune['states']), '?'));
                $sql = "DELETE FROM {$queuePrune['table']} WHERE status IN ({$stateSql}) AND {$queuePrune['time']} < ?";
                $params = array_merge($queuePrune['states'], [$queueCutoff]);
                if ($dryRun) {
                    $countSt = $db->prepare("SELECT COUNT(*) AS c FROM {$queuePrune['table']} WHERE status IN ({$stateSql}) AND {$queuePrune['time']} < ?");
                    $countSt->execute($params);
                    $n = (int) (($countSt->fetch()['c'] ?? 0));
                    $stats['queue_rows_deleted'] += $n;
                    $log("would_delete queue_rows table={$queuePrune['table']} count={$n} older_than={$queueCutoff}");
                    continue;
                }
                try {
                    ap_maintain_archive_expired(
                        $db,
                        $queuePrune['table'],
                        $queuePrune['time'],
                        $queuePrune['archive'],
                        $queueCutoff,
                        $isPostgres
                    );
                } catch (Throwable $e) {
                    $log('queue cold archive skipped table=' . $queuePrune['table'] . ': ' . $e->getMessage());
                }
                $st = $db->prepare($sql);
                $st->execute($params);
                $stats['queue_rows_deleted'] += $st->rowCount();
            } catch (Throwable $e) {
                // Older installations may not have every optional queue yet.
                $log('queue retention skipped table=' . $queuePrune['table'] . ': ' . $e->getMessage());
            }
        }

        // Signals are only useful for recent personalization. Keep this bounded
        // so long-lived instances do not accumulate an unindexed event log.
        try {
            $signalCutoff = $nowUtc->modify('-90 days')->format('c');
            if ($dryRun) {
                $st = $db->prepare('SELECT COUNT(*) FROM ap_user_signals WHERE created_at < ?');
                $st->execute([$signalCutoff]);
                $stats['signal_rows_deleted'] += (int) $st->fetchColumn();
            } else {
                $st = $db->prepare('DELETE FROM ap_user_signals WHERE created_at < ?');
                $st->execute([$signalCutoff]);
                $stats['signal_rows_deleted'] += $st->rowCount();
            }
        } catch (Throwable $e) {
            $log('signal retention skipped: ' . $e->getMessage());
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
        $eventsKeepLocal = "COALESCE(actor_id, '') NOT LIKE 'https://mkultra.monster/users/%'";
        $st = $db->prepare('SELECT COUNT(*) FROM events WHERE created_at < ? AND ' . $eventsKeepLocal);
        $st->execute([$eventsCutoff]);
        $n = (int) $st->fetchColumn();
        if ($n > 0) {
            if ($dryRun) {
                $log("would_delete events older_than=$eventsCutoff count=$n");
            } else {
                try {
                    ap_maintain_archive_expired($db, 'events', 'created_at', [], $eventsCutoff, $isPostgres, $eventsKeepLocal);
                } catch (Throwable $e) {
                    $log('events cold archive skipped: ' . $e->getMessage());
                }
                $del = $db->prepare('DELETE FROM events WHERE created_at < ? AND ' . $eventsKeepLocal);
                $del->execute([$eventsCutoff]);
                $stats['events_deleted'] = $del->rowCount();
                $log("deleted events older_than=$eventsCutoff count={$stats['events_deleted']}");
            }
        } else {
            $log("events prune: nothing older than $eventsCutoff");
        }

        // --- Bluesky durable post cache (same retention window as events) ---
        try {
            if (is_file(__DIR__ . '/ap-bsky.php')) {
                require_once __DIR__ . '/ap-bsky.php';
                $bskyPrune = ap_bsky_posts_prune($eventsCutoff, $dryRun);
                $stats['bsky_posts_deleted'] = (int) ($bskyPrune['posts'] ?? 0);
                $stats['bsky_post_links_deleted'] = (int) ($bskyPrune['links'] ?? 0);
                $stats['bsky_post_observations_deleted'] = (int) ($bskyPrune['observations'] ?? 0);
                $stats['bsky_post_gone_deleted'] = (int) ($bskyPrune['gone'] ?? 0);
                if ($stats['bsky_posts_deleted'] > 0 || $stats['bsky_post_links_deleted'] > 0
                    || $stats['bsky_post_observations_deleted'] > 0) {
                    $log(
                        ($dryRun ? 'would_delete' : 'deleted')
                        . " bsky_posts older_than=$eventsCutoff count={$stats['bsky_posts_deleted']}"
                        . " orphan_links={$stats['bsky_post_links_deleted']}"
                        . " orphan_observations={$stats['bsky_post_observations_deleted']}"
                    );
                } else {
                    $log("bsky_posts prune: nothing older than $eventsCutoff");
                }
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

        // --- Soft-deleted mentions (keep live notification history) ---
        $mentionCutoff = $nowUtc->modify('-' . $mentionGoneDays . ' days')->format('c');
        try {
            $st = $db->prepare('SELECT COUNT(*) FROM mentions WHERE deleted_at IS NOT NULL AND deleted_at < ?');
            $st->execute([$mentionCutoff]);
            $n = (int) $st->fetchColumn();
            if ($n > 0) {
                if ($dryRun) {
                    $log("would_delete soft-deleted mentions older_than=$mentionCutoff count=$n");
                } else {
                    $del = $db->prepare('DELETE FROM mentions WHERE deleted_at IS NOT NULL AND deleted_at < ?');
                    $del->execute([$mentionCutoff]);
                    $stats['mentions_deleted'] = $del->rowCount();
                    $log("deleted soft-deleted mentions count={$stats['mentions_deleted']}");
                }
            } else {
                $log('mentions purge: nothing to remove');
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('mentions purge error: ' . $e->getMessage());
        }

        // --- Notification projection retention ---
        // The projection is rebuildable and must stay bounded; authoritative
        // mentions/events retention and privacy checks remain independent.
        try {
            $projectionCutoff = $nowUtc->modify('-30 days')->format('c');
            $st = $db->prepare('SELECT COUNT(*) FROM ap_notification_projection WHERE updated_at < ?');
            $st->execute([$projectionCutoff]);
            $n = (int) $st->fetchColumn();
            if ($n > 0) {
                if ($dryRun) {
                    $log("would_delete notification_projection older_than=$projectionCutoff count=$n");
                } else {
                    $del = $db->prepare('DELETE FROM ap_notification_projection WHERE updated_at < ?');
                    $del->execute([$projectionCutoff]);
                    $stats['notification_projection_deleted'] = $del->rowCount();
                    $log("deleted notification_projection count={$stats['notification_projection_deleted']}");
                }
            } else {
                $log('notification projection prune: nothing stale');
            }
        } catch (Throwable $e) {
            // Older installations may not have the optional projection yet.
            $log('notification projection prune skipped: ' . $e->getMessage());
        }

        // --- Soft-deleted DMs ---
        try {
            $st = $db->prepare('SELECT COUNT(*) FROM direct_messages WHERE deleted_at IS NOT NULL AND deleted_at < ?');
            $st->execute([$mentionCutoff]);
            $n = (int) $st->fetchColumn();
            if ($n > 0 && !$dryRun) {
                $del = $db->prepare('DELETE FROM direct_messages WHERE deleted_at IS NOT NULL AND deleted_at < ?');
                $del->execute([$mentionCutoff]);
                $log('deleted soft-deleted DMs count=' . $del->rowCount());
            } elseif ($n > 0) {
                $log("would_delete soft-deleted DMs count=$n");
            }
        } catch (Throwable $e) {
            // table may be absent
        }

        // --- OAuth: drop revoked + fully expired tokens; keep app registrations ---
        try {
            if ($dryRun) {
                $oauthCutoff = $nowUtc->modify('-' . $oauthGoneDays . ' days')->format('c');
                $nowIso = $nowUtc->format('c');
                $st = $db->prepare(
                    "SELECT COUNT(*) FROM oauth_tokens WHERE
                      (revoked_at IS NOT NULL AND revoked_at < ?)
                      OR (
                        expires_at IS NOT NULL AND expires_at < ?
                        AND (refresh_expires_at IS NULL OR refresh_expires_at < ?)
                        AND revoked_at IS NULL
                      )"
                );
                $st->execute([$oauthCutoff, $nowIso, $nowIso]);
                $log('would_delete oauth_tokens count=' . (int) $st->fetchColumn() . " after_days=$oauthGoneDays");
            } else {
                $purge = ap_oauth_tokens_purge_stale($oauthGoneDays, false);
                $stats['oauth_deleted'] = (int) ($purge['revoked_deleted'] ?? 0) + (int) ($purge['expired_deleted'] ?? 0);
                $log(
                    "deleted oauth_tokens revoked={$purge['revoked_deleted']} expired={$purge['expired_deleted']}"
                    . " apps={$purge['apps_deleted']} after_days=$oauthGoneDays"
                );
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('oauth purge error: ' . $e->getMessage());
        }

        // --- Tmp key + rate caches (+ short Bluesky head cache files) ---
        foreach ([
            '/tmp/ap-inbox-keys',
            '/tmp/ap-inbox-rate',
            '/var/lib/mkultra/ap/bsky-tl-cache',
            sys_get_temp_dir() . '/vaak-bsky-tl-cache',
        ] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $cutoffTs = time() - ($tmpMaxAgeHours * 3600);
            $dh = opendir($dir);
            if ($dh === false) {
                continue;
            }
            while (($name = readdir($dh)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $dir . '/' . $name;
                if (!is_file($path)) {
                    continue;
                }
                $mtime = filemtime($path);
                if ($mtime === false || $mtime > $cutoffTs) {
                    continue;
                }
                if ($dryRun) {
                    $stats['tmp_deleted']++;
                    continue;
                }
                if (@unlink($path)) {
                    $stats['tmp_deleted']++;
                } else {
                    $stats['errors']++;
                }
            }
            closedir($dh);
        }
        $log("tmp cache files purged count={$stats['tmp_deleted']} max_age_h=$tmpMaxAgeHours");

        // --- PHP login sessions (VAAK's own save path; PHP GC never runs) ---
        try {
            $sessionTtl = defined('AP_AUTH_SESSION_TTL') ? (int) AP_AUTH_SESSION_TTL : 7776000;
            $sess = ap_maintain_prune_sessions('/var/lib/mkultra/ap/sessions', time(), $sessionTtl, $sessionGuestDays * 86400, $dryRun);
            $stats['sessions_deleted'] = $sess['deleted'];
            $log(($dryRun ? 'would_delete' : 'deleted') . " sessions count={$sess['deleted']} kept={$sess['kept']} busy={$sess['busy']} guest_days=$sessionGuestDays");
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('session prune error: ' . $e->getMessage());
        }

        // --- Remote custom emoji cache (re-fetched on demand) ---
        try {
            $emojiCutoff = $nowUtc->modify('-' . $emojiDays . ' days')->format('c');
            if ($dryRun) {
                $st = $db->prepare('SELECT COUNT(*) FROM remote_custom_emojis WHERE updated_at < ?');
                $st->execute([$emojiCutoff]);
                $nEmoji = (int) $st->fetchColumn();
                $st = $db->prepare('SELECT COUNT(*) FROM remote_emoji_host_meta WHERE fetched_at < ?');
                $st->execute([$emojiCutoff]);
                $nMeta = (int) $st->fetchColumn();
                $log("would_delete remote_custom_emojis count=$nEmoji host_meta=$nMeta older_than=$emojiCutoff");
            } else {
                $del = $db->prepare('DELETE FROM remote_custom_emojis WHERE updated_at < ?');
                $del->execute([$emojiCutoff]);
                $stats['emoji_deleted'] = $del->rowCount();
                $del2 = $db->prepare('DELETE FROM remote_emoji_host_meta WHERE fetched_at < ?');
                $del2->execute([$emojiCutoff]);
                $stats['emoji_meta_deleted'] = $del2->rowCount();
                $log("deleted remote_custom_emojis count={$stats['emoji_deleted']} host_meta={$stats['emoji_meta_deleted']} older_than=$emojiCutoff");
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('emoji purge error: ' . $e->getMessage());
        }

        // --- Stale remote_actors (keep anyone we follow / who follows us) ---
        try {
            $actorCutoff = $nowUtc->modify('-' . $actorDays . ' days')->format('c');
            $sqlCount = "SELECT COUNT(*) FROM remote_actors ra
                WHERE ra.updated_at < ?
                  AND NOT EXISTS (
                    SELECT 1 FROM following f
                    WHERE rtrim(f.actor_id, '/') = rtrim(ra.actor_id, '/')
                  )
                  AND NOT EXISTS (
                    SELECT 1 FROM followers fo
                    WHERE rtrim(fo.actor_id, '/') = rtrim(ra.actor_id, '/')
                  )";
            $st = $db->prepare($sqlCount);
            $st->execute([$actorCutoff]);
            $n = (int) $st->fetchColumn();
            if ($n > 0) {
                if ($dryRun) {
                    $log("would_delete remote_actors stale_not_followed count=$n older_than=$actorCutoff");
                } else {
                    $del = $db->prepare(
                        "DELETE FROM remote_actors
                         WHERE updated_at < ?
                           AND NOT EXISTS (
                             SELECT 1 FROM following f
                             WHERE rtrim(f.actor_id, '/') = rtrim(remote_actors.actor_id, '/')
                           )
                           AND NOT EXISTS (
                             SELECT 1 FROM followers fo
                             WHERE rtrim(fo.actor_id, '/') = rtrim(remote_actors.actor_id, '/')
                           )"
                    );
                    $del->execute([$actorCutoff]);
                    $stats['actors_deleted'] = $del->rowCount();
                    // Drop orphaned account-id map rows for deleted actors
                    try {
                        $db->exec(
                            "DELETE FROM masto_account_actors
                             WHERE NOT EXISTS (
                               SELECT 1 FROM remote_actors ra
                               WHERE ra.actor_id = masto_account_actors.actor_id
                                  OR ra.actor_id = rtrim(masto_account_actors.actor_id, '/')
                             )
                             AND NOT EXISTS (
                               SELECT 1 FROM following f
                               WHERE f.actor_id = masto_account_actors.actor_id
                                  OR f.actor_id = rtrim(masto_account_actors.actor_id, '/')
                             )
                             AND NOT EXISTS (
                               SELECT 1 FROM followers fo
                               WHERE fo.actor_id = masto_account_actors.actor_id
                                  OR fo.actor_id = rtrim(masto_account_actors.actor_id, '/')
                             )"
                        );
                    } catch (Throwable $e) {
                        // non-fatal
                    }
                    $log("deleted remote_actors count={$stats['actors_deleted']} older_than=$actorCutoff");
                }
            } else {
                $log("remote_actors prune: nothing stale beyond $actorCutoff (excluding follows)");
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('remote_actors purge error: ' . $e->getMessage());
        }

        // --- Expired link preview cards ---
        try {
            $nowIso = $nowUtc->format('c');
            if ($dryRun) {
                $st = $db->prepare('SELECT COUNT(*) FROM link_preview_cards WHERE expires_at < ?');
                $st->execute([$nowIso]);
                $log('would_delete link_preview_cards expired count=' . (int) $st->fetchColumn());
            } else {
                $del = $db->prepare('DELETE FROM link_preview_cards WHERE expires_at < ?');
                $del->execute([$nowIso]);
                $stats['link_previews_deleted'] = $del->rowCount();
                $log("deleted link_preview_cards count={$stats['link_previews_deleted']}");
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            $log('link_preview purge error: ' . $e->getMessage());
        }

        // --- Expired temporary Home downranking signals ---
        try {
            $nowIso = $nowUtc->format('c');
            $st = $db->prepare('SELECT COUNT(*) FROM ap_home_suppression WHERE suppressed_until < ?');
            $st->execute([$nowIso]);
            $n = (int) $st->fetchColumn();
            if ($n > 0 && !$dryRun) {
                $del = $db->prepare('DELETE FROM ap_home_suppression WHERE suppressed_until < ?');
                $del->execute([$nowIso]);
                $stats['downrank_suppression_deleted'] = $del->rowCount();
                $log('deleted expired home downranking signals count=' . $stats['downrank_suppression_deleted']);
            } else {
                $log(($dryRun ? 'would_delete' : 'downranking cleanup') . ' expired home downranking signals count=' . $n);
            }
            // Local accounts (and admin cmdr_nova) are never valid suppression targets.
            $localSql = "DELETE FROM ap_home_suppression
                WHERE lower(actor_id) LIKE 'https://mkultra.monster/users/%'
                   OR lower(actor_id) LIKE 'https://mkultra.monster/@%'
                   OR lower(actor_id) ~ '/(users/|@)cmdr_nova/?$'";
            if ($dryRun) {
                $stLocal = $db->query("SELECT COUNT(*) FROM ap_home_suppression
                    WHERE lower(actor_id) LIKE 'https://mkultra.monster/users/%'
                       OR lower(actor_id) LIKE 'https://mkultra.monster/@%'
                       OR lower(actor_id) ~ '/(users/|@)cmdr_nova/?$'");
                $log('would_delete local/admin home downranking signals count=' . (int) $stLocal->fetchColumn());
            } else {
                $stats['downrank_local_deleted'] = (int) $db->exec($localSql);
                if (($stats['downrank_local_deleted'] ?? 0) > 0) {
                    $log('deleted local/admin home downranking signals count=' . $stats['downrank_local_deleted']);
                }
            }
        } catch (Throwable $e) {
            // Older installations may not have the optional table yet.
            $log('downranking cleanup skipped: ' . $e->getMessage());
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
