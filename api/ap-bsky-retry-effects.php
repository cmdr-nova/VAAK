<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

/** @return list<int>|null Null only before dispatch. An empty native batch is final. */
function ap_bsky_retry_native_ids(int $limit): ?array
{
    $db = ap_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()) return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'bsky_crosspost_retries'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $plan = ap_rust_worker_exchange('bsky-retry-plan', [
        '--backend', (string)$identity[0], '--table', (string)$identity[1], '--limit', (string)$limit,
    ], static fn() => throw new RuntimeException('Unexpected retry operation'));
    if ($plan === null) return null;
    $ids = $plan['ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > $limit) {
        throw new RuntimeException('Invalid Bluesky retry batch');
    }
    foreach ($ids as $id) {
        if (!is_int($id) || $id < 1) throw new RuntimeException('Invalid retry ID');
    }
    return $ids;
}

/** Compatibility path for SQLite diagnostics, older binaries and explicit rollback. */
function ap_bsky_retry_php_ids(int $limit): array
{
    $pending = 0;
    try {
        $pending = (int) ap_db()->query("SELECT COUNT(*) FROM (SELECT 1 FROM bsky_crosspost_retries WHERE status = 'pending' LIMIT 5000) backlog")->fetchColumn();
    } catch (Throwable $e) {
        // Keep the safe caller-provided default when queue statistics fail.
    }
    if (function_exists('ap_worker_backpressure_limit')) {
        $limit = ap_worker_backpressure_limit('bsky-crosspost', $limit, $pending);
    }
    $now = gmdate('c');
    $staleAt = gmdate('c', time() - 600);
    ap_db()->prepare(
        "UPDATE bsky_crosspost_retries
         SET status = 'pending', claimed_at = NULL, next_attempt_at = ?,
             last_error = 'Worker lease expired', updated_at = ?
         WHERE status = 'processing' AND claimed_at < ? AND id IN (
             SELECT id FROM bsky_crosspost_retries WHERE status = 'processing' AND claimed_at < ?
             ORDER BY claimed_at, id LIMIT 100
         )"
    )->execute([$now, $now, $staleAt, $staleAt]);
    $st = ap_db()->prepare(
        "SELECT id FROM bsky_crosspost_retries WHERE status = 'pending' AND next_attempt_at <= ?
           AND rtrim(note_id, '/') <> '' AND note_id NOT LIKE '%//'
           AND (SELECT other.id FROM bsky_crosspost_retries other
                WHERE other.note_id = CASE WHEN bsky_crosspost_retries.note_id LIKE '%/'
                    THEN rtrim(bsky_crosspost_retries.note_id, '/')
                    ELSE bsky_crosspost_retries.note_id || '/' END) IS NULL
         ORDER BY next_attempt_at, id LIMIT ?"
    );
    $st->execute([$now, $limit]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Process due Bluesky crosspost retries.
 *
 * @return array{claimed:int,ok:int,failed:int,skipped:int,dead:int}
 */
function ap_bsky_crosspost_retry_worker_run(int $limit = 5): array
{
    $stats = ['claimed' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'dead' => 0];
    ap_bsky_crosspost_retries_migrate();
    $limit = max(1, min(20, $limit));
    $ids = ap_bsky_retry_native_ids($limit) ?? ap_bsky_retry_php_ids($limit);
    if (!$ids) return $stats;

    // Claude: an earlier 429 may have paused the owner's entire queue since
    // planning. Claim one still-due row and read its current attempt budget.
    // Existing completion helpers address both slash spellings, so fail
    // closed if a legacy duplicate would make that write ambiguous.
    $claim = ap_db()->prepare(
        "UPDATE bsky_crosspost_retries SET status = 'processing', claimed_at = ?, updated_at = ?
         WHERE id = ? AND status = 'pending' AND next_attempt_at <= ?
           AND rtrim(note_id, '/') <> ''
           AND NOT EXISTS (
               SELECT 1 FROM bsky_crosspost_retries other
               WHERE other.id <> bsky_crosspost_retries.id
                 AND other.note_id IN (rtrim(bsky_crosspost_retries.note_id, '/'),
                                       rtrim(bsky_crosspost_retries.note_id, '/') || '/')
           )
         RETURNING *"
    );
    foreach ($ids as $id) {
        $claimedAt = gmdate('c');
        $claim->execute([$claimedAt, $claimedAt, $id, $claimedAt]);
        $row = $claim->fetch(PDO::FETCH_ASSOC);
        $claim->closeCursor();
        if (!$row) continue;
        $noteId = rtrim($row['note_id'], '/');
        $stats['claimed']++;
        $attempts = (int) ($row['attempts'] ?? 0) + 1;
        $maxAttempts = max(1, (int) ($row['max_attempts'] ?? 8));
        try {
            $res = ap_bsky_crosspost_retry_one($row);
        } catch (Throwable $e) {
            $res = ['ok'=>false, 'error'=>'Bluesky retry storage unavailable'];
        }

        if (!empty($res['ok']) && empty($res['skipped'])) {
            $stats['ok']++;
            continue;
        }
        if (!empty($res['ok']) && !empty($res['skipped']) && !ap_bsky_crosspost_should_retry($res)) {
            // Permanent skip or already mirrored.
            ap_bsky_crosspost_retry_mark_done($noteId);
            $stats['skipped']++;
            continue;
        }

        $err = (string) ($res['error'] ?? 'retry failed');
        $ownerId = (int) ($row['owner_user_id'] ?? 0);

        // Rate limits: wait for the window reset and do NOT burn attempt budget.
        if (ap_bsky_result_is_rate_limited($res)) {
            $delay = ap_bsky_result_retry_after_sec($res, 300);
            $next = gmdate('c', time() + $delay);
            try {
                $u = ap_db()->prepare(
                    "UPDATE bsky_crosspost_retries
                     SET next_attempt_at = ?, last_error = ?, status = 'pending', claimed_at = NULL, updated_at = ?
                     WHERE note_id = ? OR note_id = ?"
                );
                $u->execute([
                    $next,
                    mb_substr('Rate limit exceeded; retry in ' . $delay . 's', 0, 500),
                    gmdate('c'),
                    $noteId,
                    $noteId . '/',
                ]);
            } catch (Throwable $e) {
                // ignore
            }
            if ($ownerId > 0) {
                ap_bsky_crosspost_retry_pause_owner(
                    $ownerId,
                    $delay,
                    'Rate limit exceeded; paused owner queue'
                );
            }
            $stats['failed']++;
            continue;
        }

        if ($attempts >= $maxAttempts || !ap_bsky_crosspost_should_retry($res)) {
            try {
                $u = ap_db()->prepare(
                    "UPDATE bsky_crosspost_retries
                     SET status = 'dead', attempts = ?, last_error = ?, claimed_at = NULL, updated_at = ?
                     WHERE note_id = ? OR note_id = ?"
                );
                $u->execute([$attempts, mb_substr($err, 0, 500), gmdate('c'), $noteId, $noteId . '/']);
            } catch (Throwable $e) {
                // ignore
            }
            $stats['dead']++;
            continue;
        }

        $next = gmdate('c', time() + ap_bsky_crosspost_retry_backoff_sec($attempts));
        try {
            $u = ap_db()->prepare(
                "UPDATE bsky_crosspost_retries
                 SET attempts = ?, next_attempt_at = ?, last_error = ?, status = 'pending', claimed_at = NULL, updated_at = ?
                 WHERE note_id = ? OR note_id = ?"
            );
            $u->execute([$attempts, $next, mb_substr($err, 0, 500), gmdate('c'), $noteId, $noteId . '/']);
        } catch (Throwable $e) {
            // ignore
        }
        $stats['failed']++;
    }

    return $stats;
}
