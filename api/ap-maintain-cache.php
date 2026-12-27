<?php
declare(strict_types=1);

// Scheduled work only. ap-maintain loads each backing library at its existing
// call site so vacuum-only and dry runs do not pull in extra dependencies.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

// Claude: cron only. No worker on web cache misses. PHP owns the single
// Redis publish so a failed or incomplete native result cannot replace a map.
function ap_bsky_followed_handle_map_native(PDO $db, int $owner): ?array
{
    if ($owner < 1 || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_BSKY_FOLLOWED_CACHE') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), to_regclass('bsky_graph_sync')::oid,
        to_regclass('bsky_actor_profiles')::oid")->fetch(PDO::FETCH_NUM);
    if (empty($identity[1]) || empty($identity[2])) return null;
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $result = ap_rust_worker_exchange('bsky-followed-cache', [
        '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--profiles', (string) $identity[2], '--owner', (string) $owner,
    ], static fn () => throw new RuntimeException('Unexpected follow cache operation'));
    if ($result === null) return null;
    $map = $result['map'] ?? null;
    if (($result['owner'] ?? null) !== $owner || !is_array($map) || ($result['count'] ?? null) !== count($map)) {
        throw new RuntimeException('Invalid follow cache result');
    }
    foreach ($map as $handle => $did) {
        if ($handle === '' || !is_string($did) || !str_starts_with($did, 'did:')) {
            throw new RuntimeException('Invalid follow cache entry');
        }
    }
    return $map;
}

/**
 * Rebuild the cache-only handle → DID map used by relationship checks.
 * This intentionally reads only durable graph/profile caches; it never calls
 * the Bluesky network from a maintenance run.
 */
function ap_bsky_followed_handle_map_warm(int $ownerUserId): int
{
    if ($ownerUserId < 1) return 0;
    $map = ap_bsky_followed_handle_map_native(ap_db(), $ownerUserId);
    if ($map === null) {
        if (!function_exists('ap_bsky_followed_handle_map')) require_once __DIR__ . '/ap-bsky.php';
        $map = ap_bsky_followed_handle_map($ownerUserId);
    }
    if ($map === null) return 0;
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set('vaak:bsky:followed-handles:' . $ownerUserId, $map, 300);
    }
    return count($map);
}

// Apply budgets only. A dry run still gives the full pre-cleanup counts.
function ap_bsky_prune_budget(): array
{
    $batch = (int) getenv('VAAK_BSKY_PRUNE_BATCH_SIZE');
    $passes = (int) getenv('VAAK_BSKY_PRUNE_MAX_BATCHES');
    return [$batch > 0 ? min($batch, 2000) : 500, $passes > 0 ? min($passes, 50) : 20];
}

// Claude: scheduled retention only. Validate every relation before any native
// deletion. A failure after acknowledgement must reach the maintenance log,
// never a PHP retry that could commit a partial pass.
function ap_bsky_posts_prune_native(PDO $db, string $cutoffIso, bool $dryRun, ?array &$progress = null): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_BSKY_CACHE_PRUNE') === '0') return null;
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $identity = $db->query("SELECT pg_backend_pid(), 'bsky_posts'::regclass::oid,
        concat_ws(',', 'bsky_post_links'::regclass::oid, 'bsky_crossposts'::regclass::oid,
            'bsky_post_observations'::regclass::oid, 'bsky_post_gone'::regclass::oid,
            'bsky_post_gone_checks'::regclass::oid),
        (SELECT relpersistence FROM pg_class WHERE oid='bsky_posts'::regclass)")->fetch(PDO::FETCH_NUM);
    // A private posts table would fail the bridge's first identity check and
    // fall back before acknowledgement. Never infer orphans from that table.
    if (($identity[3] ?? 't') === 't') {
        throw new RuntimeException('Private Bluesky post table cannot drive scheduled retention');
    }
    [$batch, $passes] = ap_bsky_prune_budget();
    $args = ['--batch', (string) $batch, '--passes', (string) $passes, '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--sources', (string) $identity[2], '--cutoff', $cutoffIso,
        '--sweep', gmdate('c', time() - AP_BSKY_GONE_SWEEP_WINDOW - 86400)];
    if (!$dryRun) $args[] = '--apply';
    $result = ap_rust_worker_exchange('bsky-cache-prune', $args,
        static fn () => throw new RuntimeException('Unexpected Bluesky cache operation'));
    if ($result === null) return null;
    $counts = [];
    foreach (['posts', 'links', 'observations', 'gone'] as $field) {
        if (!is_int($result[$field] ?? null) || $result[$field] < 0) {
            throw new RuntimeException('Invalid Bluesky retention count');
        }
        $counts[$field] = $result[$field];
    }
    if (!is_int($result['rounds'] ?? null) || $result['rounds'] < 1 || $result['rounds'] > $passes
        || !is_bool($result['limited'] ?? null) || !is_int($result['checks'] ?? null) || $result['checks'] < 0) {
        throw new RuntimeException('Invalid Bluesky retention progress');
    }
    $progress = ['rounds'=>$result['rounds'], 'limited'=>$result['limited'], 'checks'=>$result['checks']];
    return $counts;
}

function ap_bsky_posts_prune(string $cutoffIso, bool $dryRun = false, ?array &$progress = null): array
{
    ap_bsky_posts_migrate();
    ap_bsky_post_links_migrate();
    $native = ap_bsky_posts_prune_native(ap_db(), $cutoffIso, $dryRun, $progress);
    return $native ?? ap_bsky_posts_prune_php($cutoffIso, $dryRun, $progress);
}

// Claude: keep fallback bounded even with an older binary or a disabled bridge.
// Never commit a caller's transaction. In that case allow just one batch.
function ap_bsky_posts_prune_php(string $cutoffIso, bool $dryRun, ?array &$progress = null): array
{
    ap_bsky_post_observations_migrate();
    ap_bsky_post_gone_migrate();
    $db = ap_db();
    $pg = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    $own = !$dryRun && !$db->inTransaction();
    [$batch, $passes] = ap_bsky_prune_budget();
    if (!$own) $passes = 1;
    $sweep = gmdate('c', time() - AP_BSKY_GONE_SWEEP_WINDOW - 86400);
    $orphan = 'NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri=x.bsky_uri)';
    $targets = [
        'posts' => ['bsky_posts', 'x.seen_at < ?'],
        'links' => ['bsky_post_links', "x.seen_at < ? AND $orphan
            AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri=x.bsky_uri)"],
        'observations' => ['bsky_post_observations', "x.last_seen_at < ? AND $orphan"],
        'gone' => ['bsky_post_gone', 'x.deleted_at < ?'],
        'checks' => ['bsky_post_gone_checks', "x.checked_at < ? OR $orphan"],
    ];
    $totals = array_fill_keys(array_keys($targets), 0);
    $full = array_fill_keys(array_keys($targets), true);
    $started = hrtime(true);
    $rounds = 0;
    do {
        if ($rounds) usleep(25000);
        if ($own) $db->beginTransaction();
        try {
            if ($own && $pg) $db->exec("SET LOCAL lock_timeout='500ms'; SET LOCAL statement_timeout='10s'");
            $counts = array_fill_keys(array_keys($targets), 0);
            foreach ($targets as $name => [$table, $where]) {
                if ($dryRun && $name === 'checks') continue;
                if (!$full[$name] && !($counts['posts'] && in_array($name, ['links','observations','checks'], true))) continue;
                $sql = "SELECT COUNT(*) FROM $table x WHERE $where";
                if (!$dryRun) {
                    $keys = $name === 'observations' ? 'bsky_uri,owner_user_id' : 'bsky_uri';
                    $lock = $pg ? ' FOR UPDATE OF x SKIP LOCKED' : '';
                    $sql = "DELETE FROM $table WHERE ($keys) IN
                        (SELECT $keys FROM $table x WHERE $where LIMIT $batch$lock)";
                }
                $st = $db->prepare($sql);
                $st->execute([$name === 'checks' ? $sweep : $cutoffIso]);
                $counts[$name] = $dryRun ? (int) $st->fetchColumn() : $st->rowCount();
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $rounds++;
        foreach ($counts as $name => $count) {
            $totals[$name] += $count;
            $full[$name] = !$dryRun && $count === $batch;
        }
        $limited = in_array(true, $full, true);
    } while ($limited && $rounds < $passes && hrtime(true) - $started < 8000000000);
    $progress = ['rounds'=>$rounds, 'limited'=>$limited, 'checks'=>$totals['checks']];
    unset($totals['checks']);
    return $totals;
}

// Claude: never rewind event_index_id for historical repair. Only Rust owns
// event_gap_before. Missing workers skip this optional pass without a PHP scan.
function ap_search_fts_gaps(PDO $db, bool $dryRun, int $batch = 5000): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_SEARCH_GAPS') === '0') {
        return null;
    }
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_search_docs'::regclass::oid,
        concat_ws(',', 'events'::regclass::oid, 'ap_search_meta'::regclass::oid,
            'outbox_notes'::regclass::oid, 'masto_statuses'::regclass::oid, 'mentions'::regclass::oid)")
        ->fetch(PDO::FETCH_NUM);
    $args = ['--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--sources', (string) $identity[2], '--batch', (string) max(1, min(5000, $batch))];
    if (!$dryRun) $args[] = '--apply';
    return ap_rust_worker_exchange('search-gaps', $args,
        static fn () => throw new RuntimeException('Unexpected Search gap operation'));
}

// Claude: only the maintenance timer dispatches this command. A failed batch
// returns the count already committed. Never replay in PHP after acknowledgement.
function ap_search_fts_index_native(PDO $db, int $batch, int $passes): ?int
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_SEARCH_INDEX') === '0') {
        return null;
    }
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_search_docs'::regclass::oid,
        concat_ws(',', 'events'::regclass::oid, 'ap_search_meta'::regclass::oid)")->fetch(PDO::FETCH_NUM);
    $result = ap_rust_worker_exchange('search-index', [
        '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--sources', (string) $identity[2], '--batch', (string) $batch, '--passes', (string) $passes,
    ], static fn () => throw new RuntimeException('Unexpected Search indexing operation'));
    if ($result === null) return null;
    if (!is_int($result['indexed'] ?? null) || $result['indexed'] < 0 || !is_bool($result['failed'] ?? null)) {
        throw new RuntimeException('Invalid Search indexing result');
    }
    if ($result['failed']) error_log('[ap-search-fts] retry failed batch on next maintenance run');
    return $result['indexed'];
}

/** Strict fallback. The live ingestion helpers intentionally swallow DB errors. */
function ap_search_fts_index_php_batch(PDO $db, int $batch): int
{
    $outer = $db->inTransaction();
    if ($outer) $db->exec('SAVEPOINT search_event_batch');
    else $db->beginTransaction();
    try {
        $db->exec("INSERT INTO ap_search_meta(key,value) VALUES ('event_index_id','0') ON CONFLICT(key) DO NOTHING");
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
        $stored = $db->query("SELECT value FROM ap_search_meta WHERE key='event_index_id'" . $lock)->fetchColumn();
        if ($stored === false) throw new RuntimeException('Missing Search cursor');
        $cursor = max(0, (int) $stored);
        if ((string) $cursor !== $stored) $cursor = 0;
        $st = $db->prepare(
            "SELECT id, summary, spoiler_text, object_id, created_at FROM events
             WHERE id > ?
               AND type IN ('Create', 'Announce', 'Update', 'Quote', 'QuotePost')
               AND action_taken IN ('log', 'local_observe', 'compose', 'local_fav_update')
               AND summary IS NOT NULL AND summary <> ''
             ORDER BY id ASC LIMIT ?"
        );
        $st->execute([$cursor, $batch]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $delete = $db->prepare("DELETE FROM ap_search_docs WHERE source='event' AND source_pk=?");
        $write = $db->prepare("INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body)
            VALUES ('event',?,?,?,?) ON CONFLICT(source,source_pk) DO UPDATE SET
            object_id=excluded.object_id, created_at=excluded.created_at, body=excluded.body");
        foreach ($rows as $row) {
            $cursor = (int) $row['id'];
            $body = trim(ap_search_fts_normalize_body((string) $row['summary'], (string) $row['spoiler_text']));
            if ($body === '') {
                if (!$delete->execute([$cursor])) throw new RuntimeException('Search delete failed');
                continue;
            }
            $object = (string) $row['object_id'];
            $created = (string) $row['created_at'];
            if (!$write->execute([$cursor, $object === '' ? null : rtrim($object, '/'),
                $created === '' ? gmdate('c') : $created, $body]) || $write->rowCount() !== 1) {
                throw new RuntimeException('Incomplete Search document write');
            }
        }
        if ($stored !== (string) $cursor) {
            $save = $db->prepare("UPDATE ap_search_meta SET value=? WHERE key='event_index_id'");
            if (!$save->execute([(string) $cursor]) || $save->rowCount() !== 1) {
                throw new RuntimeException('Search cursor write failed');
            }
        }
        if ($outer) $db->exec('RELEASE SAVEPOINT search_event_batch');
        else $db->commit();
        return count($rows);
    } catch (Throwable $e) {
        if ($outer) {
            $db->exec('ROLLBACK TO SAVEPOINT search_event_batch');
            $db->exec('RELEASE SAVEPOINT search_event_batch');
        } elseif ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function ap_search_fts_catch_up_events(int $batch = 1000, int $maxBatches = 20): int
{
    if (!ap_search_fts_available()) return 0;
    $batch = max(100, min(5000, $batch));
    $maxBatches = max(1, min(400, $maxBatches));
    $indexed = 0;
    try {
        $db = ap_db();
        $native = ap_search_fts_index_native($db, $batch, $maxBatches);
        if ($native !== null) return $native;
        for ($i = 0; $i < $maxBatches; $i++) {
            $n = ap_search_fts_index_php_batch($db, $batch);
            $indexed += $n;
            if ($n < $batch) break;
        }
    } catch (Throwable $e) {
        error_log('[ap-search-fts] catch up events failed: ' . get_class($e));
    }
    return $indexed;
}

// Claude: use the caller's connection for transactions and diagnostic DBs.
// After acknowledgement a failure must never start a second cleanup in PHP.
function ap_search_fts_prune_native(PDO $db): ?int
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_SEARCH_PRUNE') === '0') {
        return null;
    }
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_search_docs'::regclass::oid,
        concat_ws(',', 'events'::regclass::oid, 'mentions'::regclass::oid,
                  'masto_statuses'::regclass::oid, 'bsky_posts'::regclass::oid)")->fetch(PDO::FETCH_NUM);
    $result = ap_rust_worker_exchange('search-prune', [
        '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--sources', (string) $identity[2],
    ], static fn () => throw new RuntimeException('Unexpected Search cleanup operation'));
    if ($result === null) return null;
    if (!is_int($result['dropped'] ?? null) || $result['dropped'] < 0) {
        throw new RuntimeException('Invalid Search cleanup result');
    }
    return $result['dropped'];
}

/**
 * Drop index rows whose posts are gone. Retention deletes the post first.
 */
function ap_search_fts_forget_missing(): int
{
    if (!ap_search_fts_available()) {
        return 0;
    }
    $dropped = 0;
    try {
        $db = ap_db();
        $native = ap_search_fts_prune_native($db);
        if ($native !== null) return $native;
        foreach ([
            "DELETE FROM ap_search_docs AS d
             WHERE d.source = 'event'
               AND NOT EXISTS (SELECT 1 FROM events e WHERE e.id = d.source_pk)",
            "DELETE FROM ap_search_docs AS d
             WHERE d.source = 'mention'
               AND NOT EXISTS (
                    SELECT 1 FROM mentions m
                    WHERE m.id = d.source_pk AND m.deleted_at IS NULL
               )",
            "DELETE FROM ap_search_docs AS d
             WHERE d.source = 'status'
               AND NOT EXISTS (SELECT 1 FROM masto_statuses s WHERE s.local_id = d.source_pk)",
            "DELETE FROM ap_search_docs AS d
             WHERE d.source = 'bsky_post'
               AND NOT EXISTS (SELECT 1 FROM bsky_posts b WHERE b.bsky_uri = d.object_id)",
        ] as $sql) {
            $n = $db->exec($sql);
            if (is_int($n) && $n > 0) {
                $dropped += $n;
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-search-fts] forget missing: ' . $e->getMessage());
    }
    return $dropped;
}

// Claude: the timer owns a single UTC cutoff. Only a pre-dispatch failure
// permits fallback. Never replay committed pages after a worker interruption.
// All identifiers below come from this fixed list. Projection ownership is
// (owner_user_id, notification_id), even when two accounts see the same event.
function ap_maintain_cache_prune_spec(string $command): array
{
    return match ($command) {
        'masto-status-key-prune' => ['masto_status_keys', 'expires_at',
            'owner_user_id, key_hash', 0, 'VAAK_RUST_MASTO_STATUS_KEY_PRUNE'],
        'oauth-revoked-prune' => ['oauth_tokens', 'revoked_at', 'id', null, 'VAAK_RUST_OAUTH_PRUNE'],
        'oauth-expired-prune' => ['oauth_tokens', 'expires_at', 'id', 0, 'VAAK_RUST_OAUTH_PRUNE'],
        'deleted-mentions-prune' => ['mentions', 'deleted_at', 'id', null, 'VAAK_RUST_SOFT_DELETE_PRUNE'],
        'deleted-dms-prune' => ['direct_messages', 'deleted_at', 'id', null, 'VAAK_RUST_SOFT_DELETE_PRUNE'],
        'cold-archive-prune' => ['ap_cold_archive', 'archived_at', 'id', null, 'VAAK_RUST_COLD_ARCHIVE_PRUNE'],
        'home-exempt-prune' => ['ap_home_suppression', 'owner_user_id, actor_id',
            'owner_user_id, actor_id', 0, 'VAAK_RUST_HOME_SUPPRESSION_PRUNE'],
        'home-suppression-prune' => ['ap_home_suppression', 'suppressed_until',
            'owner_user_id, actor_id', 0, 'VAAK_RUST_HOME_SUPPRESSION_PRUNE'],
        'ask-prune' => ['ap_asks', 'created_at', 'id', 2, 'VAAK_RUST_ASK_PRUNE'],
        'signal-prune' => ['ap_user_signals', 'created_at', 'id', 90, 'VAAK_RUST_SIGNAL_PRUNE'],
        'preview-prune' => ['link_preview_cards', 'expires_at', 'url', 0, 'VAAK_RUST_PREVIEW_PRUNE'],
        'notification-projection-prune' => ['ap_notification_projection', 'updated_at',
            'owner_user_id, notification_id', 30, 'VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE'],
        default => throw new InvalidArgumentException('Unknown cache prune command'),
    };
}

// Only ID-based history drains through the starting high-water mark.
function ap_maintain_prune_history(string $command): bool
{
    return in_array($command, ['signal-prune', 'ask-prune', 'cold-archive-prune',
        'deleted-mentions-prune', 'deleted-dms-prune', 'oauth-revoked-prune', 'oauth-expired-prune'], true);
}

function ap_maintain_retention_days(string $command, ?int $days): int
{
    [$min, $max] = match ($command) {
        'cold-archive-prune' => [30, 1825],
        'deleted-mentions-prune', 'deleted-dms-prune', 'oauth-revoked-prune' => [7, 180],
        default => throw new InvalidArgumentException('Unexpected retention command'),
    };
    if ($days === null || $days < $min || $days > $max) {
        if ($command === 'oauth-revoked-prune') throw new InvalidArgumentException('Invalid OAuth retention');
        throw new InvalidArgumentException($command === 'cold-archive-prune'
            ? 'Invalid archive retention' : 'Invalid soft-delete retention');
    }
    return $days;
}

function ap_maintain_cache_prune_native(PDO $db, int $now, string $command, ?int $retentionDays = null): ?int
{
    [$table, , , $days, $flag] = ap_maintain_cache_prune_spec($command);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv($flag) === '0') return null;
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $id = $db->query("SELECT pg_backend_pid(), '$table'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $args = [
        '--backend', (string) $id[0], '--table', (string) $id[1], '--now', (string) $now,
    ];
    if ($days === null) {
        $args[] = '--days';
        $args[] = (string) ap_maintain_retention_days($command, $retentionDays);
    }
    $result = ap_rust_worker_exchange($command, $args, static fn () => throw new RuntimeException('Unexpected cache operation'));
    if ($result === null) return null;
    $deleted = $result['deleted'] ?? null;
    if (!is_int($deleted) || $deleted < 0 || (!ap_maintain_prune_history($command) && $deleted > 10000)) {
        throw new RuntimeException('Invalid cache prune count');
    }
    return $deleted;
}

function ap_maintain_cache_prune(PDO $db, int $now, bool $dryRun, string $command, ?int $retentionDays = null): int
{
    if ($now <= 0 || $now > time()) throw new InvalidArgumentException('Invalid maintenance cutoff');
    [, , , $days] = ap_maintain_cache_prune_spec($command);
    if ($days === null) $days = ap_maintain_retention_days($command, $retentionDays);
    if (!$dryRun) {
        $native = ap_maintain_cache_prune_native($db, $now, $command, $retentionDays);
        if ($native !== null) return $native;
    }
    // Status reservations use Unix seconds and expire at equality, exactly
    // like the claim path. The other timers compare canonical UTC strings.
    $stamp = $command === 'masto-status-key-prune' ? $now : gmdate('c', $now - $days * 86400);
    return ap_maintain_cache_prune_pdo($db, $command, $stamp, $dryRun);
}

function ap_maintain_cache_prune_pdo(PDO $db, string $target, string|int $stamp, bool $dryRun): int
{
    require_once __DIR__ . '/ap-retention.php';
    if ($target === 'oauth-expired-prune' || $target === 'oauth-revoked-prune') {
        return ap_oauth_retention_pages($db, $target, (string) $stamp, $dryRun);
    }
    [$table, $clock, $keys] = match ($target) {
        'emoji' => ['remote_custom_emojis', 'updated_at', 'host, shortcode'],
        'emoji-meta' => ['remote_emoji_host_meta', 'fetched_at', 'host'],
        default => ap_maintain_cache_prune_spec($target),
    };
    $expired = $target === 'masto-status-key-prune' ? "$clock <= ?" : "$clock < ?";
    if ($target === 'ask-prune') $expired = "answered = 0 AND $expired";
    $params = [$stamp];
    if ($target === 'home-exempt-prune') {
        // No time predicate. Preserve the original URL policy and literal underscore.
        $params = [];
        $expired = "(lower(actor_id) LIKE 'https://mkultra.monster/users/%'
            OR lower(actor_id) LIKE 'https://mkultra.monster/@%'
            OR lower(actor_id) ~ '/(users/|@)cmdr_nova/?$')";
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $expired = "(lower(actor_id) GLOB 'https://mkultra.monster/users/*'
                OR lower(actor_id) GLOB 'https://mkultra.monster/@*'
                OR lower(actor_id) GLOB '*/users/cmdr_nova' OR lower(actor_id) GLOB '*/users/cmdr_nova/'
                OR lower(actor_id) GLOB '*/@cmdr_nova' OR lower(actor_id) GLOB '*/@cmdr_nova/')";
        }
    }
    return ap_retention_pages($db, $table, $clock, $keys, $expired, $params, $dryRun, ap_maintain_prune_history($target));
}

// Claude: cron only. Both connections must see the same emoji and host tables.
// Once acknowledged, a worker failure must not replay earlier committed pages.
function ap_maintain_emoji_prune_native(PDO $db, int $now, int $days): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_EMOJI_PRUNE') === '0') return null;
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $id = $db->query("SELECT pg_backend_pid(), 'remote_custom_emojis'::regclass::oid,
        'remote_emoji_host_meta'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $result = ap_rust_worker_exchange('emoji-prune', [
        '--backend', (string) $id[0], '--table', (string) $id[1], '--meta', (string) $id[2],
        '--now', (string) $now, '--days', (string) $days,
    ], static fn () => throw new RuntimeException('Unexpected emoji operation'));
    if ($result === null) return null;
    foreach (['emoji','meta'] as $key) {
        if (!is_int($result[$key] ?? null) || $result[$key] < 0 || $result[$key] > 10000) {
            throw new RuntimeException('Invalid emoji prune count');
        }
    }
    return [$result['emoji'], $result['meta']];
}

/** @return array{int,int} Emoji rows and host metadata rows, respectively. */
function ap_maintain_emoji_prune(PDO $db, int $now, int $days, bool $dryRun): array
{
    if ($now <= 0 || $now > time() || $days < 7 || $days > 180) {
        throw new InvalidArgumentException('Invalid emoji retention');
    }
    if (!$dryRun) {
        $native = ap_maintain_emoji_prune_native($db, $now, $days);
        if ($native !== null) return $native;
    }

    $stamp = gmdate('c', $now - $days * 86400);
    return [
        ap_maintain_cache_prune_pdo($db, 'emoji', $stamp, $dryRun),
        ap_maintain_cache_prune_pdo($db, 'emoji-meta', $stamp, $dryRun),
    ];
}
