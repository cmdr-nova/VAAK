<?php
declare(strict_types=1);

// Scheduled work only. ap-maintain loads each backing library at its existing
// call site so vacuum-only and dry runs do not pull in extra dependencies.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

/**
 * Rebuild the cache-only handle → DID map used by relationship checks.
 * This intentionally reads only durable graph/profile caches; it never calls
 * the Bluesky network from a maintenance run.
 */
function ap_bsky_followed_handle_map_warm(int $ownerUserId): int
{
    if ($ownerUserId < 1 || !function_exists('ap_bsky_graph_sync_list')) {
        return 0;
    }
    $map = [];
    foreach (ap_bsky_graph_sync_list($ownerUserId, 'follow') as $row) {
        $did = trim((string) ($row['target_did'] ?? ''));
        if (!str_starts_with($did, 'did:') || !function_exists('ap_bsky_actor_profile_cache_get')) {
            continue;
        }
        $cached = ap_bsky_actor_profile_cache_get($did, $ownerUserId);
        $handle = strtolower(trim((string) (($cached['profile']['handle'] ?? '') ?: '')));
        if ($handle !== '' && !str_starts_with($handle, 'did:')) {
            $map[$handle] = $did;
        }
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set('vaak:bsky:followed-handles:' . $ownerUserId, $map, 300);
    }
    return count($map);
}

function ap_bsky_posts_prune(string $cutoffIso, bool $dryRun = false): array
{
    ap_bsky_posts_migrate();
    ap_bsky_post_links_migrate();
    $posts = 0;
    $links = 0;
    try {
        $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_posts WHERE seen_at < ?');
        $st->execute([$cutoffIso]);
        $posts = (int) $st->fetchColumn();
        if ($posts > 0 && !$dryRun) {
            $del = ap_db()->prepare('DELETE FROM bsky_posts WHERE seen_at < ?');
            $del->execute([$cutoffIso]);
            $posts = $del->rowCount();
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] posts_prune: ' . $e->getMessage());
        $posts = 0;
    }
    // Orphan link rows: not in posts and not a local crosspost map.
    try {
        $sql = 'SELECT COUNT(*) FROM bsky_post_links l
                WHERE NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = l.bsky_uri)
                  AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri = l.bsky_uri)
                  AND l.seen_at < ?';
        $st = ap_db()->prepare($sql);
        $st->execute([$cutoffIso]);
        $links = (int) $st->fetchColumn();
        if ($links > 0 && !$dryRun) {
            $del = ap_db()->prepare(
                'DELETE FROM bsky_post_links
                 WHERE bsky_uri IN (
                   SELECT l.bsky_uri FROM bsky_post_links l
                   WHERE NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = l.bsky_uri)
                     AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri = l.bsky_uri)
                     AND l.seen_at < ?
                 )'
            );
            // Fallback simpler delete for SQLite
            try {
                $del->execute([$cutoffIso]);
                $links = $del->rowCount();
            } catch (Throwable $e) {
                $del2 = ap_db()->prepare(
                    'DELETE FROM bsky_post_links WHERE seen_at < ?
                     AND bsky_uri NOT IN (SELECT bsky_uri FROM bsky_posts)
                     AND bsky_uri NOT IN (SELECT bsky_uri FROM bsky_crossposts WHERE bsky_uri IS NOT NULL)'
                );
                $del2->execute([$cutoffIso]);
                $links = $del2->rowCount();
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_links orphan prune: ' . $e->getMessage());
        $links = 0;
    }
    // Orphan observation rows: every reader joins them to bsky_posts, so a row
    // whose post is gone does nothing. Nothing else removed them, and they had
    // grown to about 3x the post cache.
    $observations = 0;
    try {
        ap_bsky_post_observations_migrate();
        $orphanWhere = 'o.last_seen_at < ? AND NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = o.bsky_uri)';
        if ($dryRun) {
            $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_post_observations o WHERE ' . $orphanWhere);
            $st->execute([$cutoffIso]);
            $observations = (int) $st->fetchColumn();
        } else {
            $del = ap_db()->prepare('DELETE FROM bsky_post_observations AS o WHERE ' . $orphanWhere);
            $del->execute([$cutoffIso]);
            $observations = $del->rowCount();
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_observations orphan prune: ' . $e->getMessage());
        $observations = 0;
    }
    // Remembered deletes and sweep stamps age out with the post cache.
    $gone = 0;
    try {
        ap_bsky_post_gone_migrate();
        if ($dryRun) {
            $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_post_gone WHERE deleted_at < ?');
            $st->execute([$cutoffIso]);
            $gone = (int) $st->fetchColumn();
        } else {
            $del = ap_db()->prepare('DELETE FROM bsky_post_gone WHERE deleted_at < ?');
            $del->execute([$cutoffIso]);
            $gone = $del->rowCount();
            ap_db()->prepare(
                'DELETE FROM bsky_post_gone_checks AS c
                 WHERE c.checked_at < ?
                    OR NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = c.bsky_uri)'
            )->execute([gmdate('c', time() - AP_BSKY_GONE_SWEEP_WINDOW - 86400)]);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post gone prune: ' . $e->getMessage());
        $gone = 0;
    }
    return ['posts' => $posts, 'links' => $links, 'observations' => $observations, 'gone' => $gone];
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
