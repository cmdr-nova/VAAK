<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude: a plan is advisory. Keep signing, media and deletion in the existing
// account-aware PHP path. Never send post text, signing keys or media to Rust.
function ap_local_post_page(PDO $db, array $keys, int $now): array
{
    if (count($keys) > 32) throw new InvalidArgumentException('Oversized retention page');
    foreach ($keys as $key) {
        if (!is_string($key) || !preg_match('/^[a-z0-9_]+$/D', $key)) throw new InvalidArgumentException('Invalid actor key');
    }
    $plan = array_fill_keys($keys, []);
    if ($keys && !$db->inTransaction() && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:') && getenv('VAAK_RUST_LOCAL_POST_PLAN') !== '0') {
        $id = $db->query("SELECT pg_backend_pid(), 'masto_statuses'::regclass::oid, 'actor_profile'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $result = ap_rust_worker_exchange('local-post-plan', [
            '--backend', (string)$id[0], '--table', (string)$id[1], '--profiles', (string)$id[2], '--now', (string)$now,
        ], static fn ($msg) => $msg === ['op'=>'actors'] ? json_encode(array_values($keys), JSON_THROW_ON_ERROR)
            : throw new RuntimeException('Invalid planner operation'));
        if ($result !== null) {
            if (!is_array($result['rows'] ?? null)) throw new RuntimeException('Missing retention rows');
            foreach ($result['rows'] as $row) {
                if (!is_array($row) || !is_string($row[0] ?? null) || !isset($plan[$row[0]])
                    || !is_int($row[1] ?? null) || $row[1] < 1 || count($plan[$row[0]]) >= 50
                    || in_array($row[1], $plan[$row[0]], true)) throw new RuntimeException('Invalid retention row');
                $plan[$row[0]][] = $row[1];
            }
            return ['rust', $plan];
        }
    }
    $st = $db->prepare('SELECT local_id FROM masto_statuses
        WHERE substr(note_id,1,length(?)) = ? AND published < ?
        AND EXISTS (SELECT 1 FROM actor_profile WHERE actor_key=? AND auto_delete_posts_7d=1)
        ORDER BY published, local_id LIMIT 50');
    foreach ($keys as $key) {
        $prefix = "https://mkultra.monster/users/$key/notes/";
        $st->execute([$prefix, $prefix, gmdate('c', $now - 604800), $key]);
        $plan[$key] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }
    return ['pdo', $plan];
}

function ap_local_post_candidates(PDO $db, int $now): Generator
{
    $st = $db->prepare('SELECT actor_key FROM actor_profile WHERE auto_delete_posts_7d=1
        AND actor_key > ? ORDER BY actor_key LIMIT 32');
    $after = '';
    do {
        $st->execute([$after]);
        $page = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$page) break;
        $after = end($page);
        // Never normalize another profile into a canonical owner's namespace.
        $keys = preg_grep('/^[a-z0-9_]+$/D', $page);
        if (!$keys) continue;
        [, $plan] = ap_local_post_page($db, array_values($keys), $now);
        foreach ($keys as $key) {
            if ($plan[$key]) yield $key => $plan[$key];
        }
    } while (count($page) === 32);
}

function ap_local_post_still_due(PDO $db, string $key, int $id, int $now): bool
{
    if (!preg_match('/^[a-z0-9_]+$/D', $key)) return false;
    // Fail closed on an orphaned profile before the cross-post delete helper
    // could fall back to the operator's Bluesky account.
    $actor = "https://mkultra.monster/users/$key";
    $st = $db->prepare('SELECT s.note_id, s.published FROM masto_statuses s
        JOIN actor_profile p ON p.actor_key=? AND p.auto_delete_posts_7d=1
        JOIN ap_users u ON u.actor_key=p.actor_key AND u.actor_id IN (?, ?) AND u.disabled_at IS NULL
        WHERE s.local_id=? AND s.published < ?');
    $st->execute([$key, $actor, $actor . '/', $id, gmdate('c', $now - 604800)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $prefix = "https://mkultra.monster/users/$key/notes/";
    if (!$row || !str_starts_with($row['note_id'], $prefix) || $row['note_id'] === $prefix) return false;
    // A lexical comparison alone can expire malformed or offset dates early.
    $stamp = (string)$row['published'];
    if (!preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?$/D', $stamp)) return false;
    try {
        $when = new DateTimeImmutable($stamp, new DateTimeZone('UTC'));
    } catch (Exception $e) {
        return false;
    }
    $errors = DateTimeImmutable::getLastErrors();
    return empty($errors['warning_count']) && $when->getTimestamp() < $now - 604800;
}

// Keep the active signing identity scoped even when delivery throws. Do not
// hold a transaction or profile lock across a network call.
function ap_local_post_apply(PDO $db, string $actorKey, array $oldRows, int $retentionNow,
    array &$stats, callable $log, callable $delete): void
{
    $previousActor = ap_request_actor_get()['key'] ?? null;
    try {
        ap_request_actor_set($actorKey);
        foreach ($oldRows as $localId) {
            $mediaRows = [];
            try {
                $mediaSt = $db->prepare('SELECT local_id, s3_key FROM masto_media WHERE status_local_id = ?');
                $mediaSt->execute([$localId]);
                $mediaRows = $mediaSt->fetchAll() ?: [];
            } catch (Throwable $e) {
                $mediaRows = [];
            }
            if (!ap_local_post_still_due($db, $actorKey, $localId, $retentionNow)) continue;
            $res = $delete($localId);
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
    } finally {
        ap_request_actor_set($previousActor);
    }
}
