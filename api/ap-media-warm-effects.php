<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude handoff: the launcher already holds flock. The Rust child owns
// claims and retries for the whole drain, never the guarded R2 writes.
function ap_media_warm_rust_run(PDO $db, int $limit, int $budget): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql'
        || getenv('VAAK_RUST_MEDIA_WARM') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_media_warm_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
    return ap_rust_worker_exchange('media-warm-queue', [
        '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--limit', (string) $limit, '--budget', (string) $budget,
    ], static function (array $job): string {
        if ($job['op'] !== 'warm') throw new RuntimeException('Invalid media operation');
        return json_encode(ap_media_warm_apply($job), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    });
}

function ap_media_warm_apply(array $row): array
{
    $ok = false;
    $error = '';
    try {
        $target = trim((string) ($row['target_key'] ?? ''));
        if ($target === '' || !str_starts_with($target, 'https://')) {
            throw new RuntimeException('Invalid media target.');
        }
        if ((string) ($row['job_type'] ?? '') === 'post_media') {
            $ok = ap_remote_post_media_ensure($target) !== null;
            if (!$ok && trim((string) ($GLOBALS['ap_media_last_error'] ?? '')) !== '') {
                $error = (string) $GLOBALS['ap_media_last_error'];
            }
        } else {
            $actor = rtrim($target, '/');
            $forceMedia = (string) ($row['media_kind'] ?? '') === AP_MEDIA_WARM_FORCE_KIND;
            if ($forceMedia) $GLOBALS['ap_remote_actor_force_refresh'] = true;
            try {
                if (function_exists('ap_remote_actor_ensure')) ap_remote_actor_ensure($actor, true);
            } finally {
                if ($forceMedia) unset($GLOBALS['ap_remote_actor_force_refresh']);
            }
            $avatar = ap_remote_media_ensure($actor, 'avatar', $forceMedia);
            $header = ap_remote_media_ensure($actor, 'header', $forceMedia);
            // An actor may legitimately publish neither image. Treat a
            // completed lookup as success so it is not retried forever.
            $ok = true;
            if (!$avatar && !$header) $error = 'Actor has no cached avatar/header.';
        }
    } catch (Throwable $e) {
        $error = substr($e->getMessage(), 0, 400);
    }
    return ['ok' => $ok, 'error' => str_replace(chr(0), '', $error)];
}

/** Run a bounded batch of durable remote actor-media jobs. */
function ap_media_warm_worker_run(int $limit = 3): array
{
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'superseded' => 0];
    $limit = max(1, min(10, $limit));
    // The CLI entry holds this lock with flock(1) before any of this file is
    // loaded. Take it here only for an in-process caller that did not.
    $lock = null;
    if (getenv('VAAK_MEDIA_WARM_LOCKED') !== '1') {
        $lock = @fopen(ap_media_warm_lock_path(), 'c+');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return $stats + ['busy' => 1];
        }
    }
    try {
        $db = ap_db();
        $now = gmdate('c');
        $stale = gmdate('c', time() - 900);
        $db->prepare("UPDATE ap_media_warm_queue SET status = 'pending', claimed_at = NULL, updated_at = ?
                      WHERE status = 'processing' AND (claimed_at IS NULL OR claimed_at < ?)")->execute([$now, $stale]);
        $st = $db->prepare("SELECT * FROM ap_media_warm_queue
                            WHERE status = 'pending' AND next_attempt_at <= ?
                            ORDER BY next_attempt_at, id LIMIT ?");
        $st->bindValue(1, $now);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll() ?: [] as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) continue;
            $claimedAt = gmdate('c');
            $claim = $db->prepare("UPDATE ap_media_warm_queue SET status = 'processing', claimed_at = ?, updated_at = ?
                                   WHERE id = ? AND status = 'pending'");
            $claim->execute([$claimedAt, $claimedAt, $id]);
            if ($claim->rowCount() !== 1) continue;
            $stats['claimed']++;
            ['ok' => $ok, 'error' => $error] = ap_media_warm_apply($row);
            // Busy slot from ap_remote_post_media_ensure: retry soon without
            // spending one of the job's attempts.
            if (!$ok && $error === 'Download slot busy') {
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = 'pending', next_attempt_at = ?,
                                   claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ? AND status = 'processing' AND claimed_at = ?");
                $u->execute([gmdate('c', time() + 20), $error, gmdate('c'), $id, $claimedAt]);
                $stats[$u->rowCount() ? 'retried' : 'superseded']++;
                continue;
            }
            $attempt = (int) ($row['attempts'] ?? 0) + 1;
            $max = max(1, (int) ($row['max_attempts'] ?? 8));
            if ($ok) {
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = 'succeeded', attempts = 0,
                                   claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ? AND status = 'processing' AND claimed_at = ?");
                $u->execute([$error !== '' ? $error : null, gmdate('c'), $id, $claimedAt]);
                $stats[$u->rowCount() ? 'succeeded' : 'superseded']++;
            } else {
                $dead = $attempt >= $max;
                $status = $dead ? 'failed' : 'pending';
                $delay = min(3600, 30 * (2 ** max(0, min(7, $attempt - 1))));
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = ?, attempts = ?,
                                   next_attempt_at = ?, claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ? AND status = 'processing' AND claimed_at = ?");
                $u->execute([$status, $attempt, gmdate('c', time() + ($dead ? 0 : $delay)), $error !== '' ? $error : 'Media warm failed.', gmdate('c'), $id, $claimedAt]);
                $stats[$u->rowCount() ? ($dead ? 'failed' : 'retried') : 'superseded']++;
            }
        }
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
    return $stats;
}
