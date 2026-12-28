<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

/** @return list<string>|null Null permits rollback before dispatch. */
function warm_batch_native(int $events, string $cutoff): ?array
{
    $db = ap_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || getenv('VAAK_RUST_MEDIA_BATCH') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'events'::regclass::oid,
        'remote_actors'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $plan = ap_rust_worker_exchange('media-batch-plan', [
        '--backend', (string)$identity[0], '--table', (string)$identity[1], '--actors', (string)$identity[2],
        '--events', (string)$events, '--cutoff', $cutoff,
    ], static fn() => throw new RuntimeException('Unexpected media operation'));
    if ($plan === null) return null;
    $ids = $plan['actors'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > $events + 280) {
        throw new RuntimeException('Invalid media batch');
    }
    foreach ($ids as $id) {
        if (!is_string($id)) throw new RuntimeException('Invalid media actor');
    }
    return $ids;
}

/**
 * @return list<string>
 */
function warm_batch_collect_actors(int $eventsScan, int $staleDays): array
{
    $seen = [];
    $out = [];
    $add = static function (string $actorId) use (&$seen, &$out): void {
        $actorId = rtrim(trim($actorId), '/');
        if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
            return;
        }
        if (str_contains($actorId, 'mkultra.monster')) {
            return;
        }
        if (isset($seen[$actorId])) {
            return;
        }
        $seen[$actorId] = true;
        $out[] = $actorId;
    };

    // Claude: retain the scoped follow helper and its active-state checks.
    // Never replace this priority tier with a scan of every owner's follows.
    foreach (ap_following_list() as $f) {
        $add((string) ($f['actor_id'] ?? ''));
    }

    $eventsScan = max(20, min(500, $eventsScan));
    $cutoff = gmdate('c', time() - max(1, $staleDays) * 86400);
    $ids = warm_batch_native($eventsScan, $cutoff) ?? warm_batch_php($eventsScan, $cutoff);
    foreach ($ids as $id) $add($id);
    return $out;
}

/** Compatibility path for diagnostic databases and older worker binaries. */
function warm_batch_php(int $lim, string $cutoff): array
{
    $lim = max(20, min(500, $lim));
    $out = [];
    $st = ap_db()->query(
        "SELECT actor_id FROM events
         WHERE type IN ('Create', 'Announce') AND actor_id IS NOT NULL AND actor_id != ''
         GROUP BY actor_id
         ORDER BY MAX(id) DESC
         LIMIT {$lim}"
    );
    foreach ($st->fetchAll() as $r) {
        $out[] = (string) ($r['actor_id'] ?? '');
    }

    // Actors with no icon metadata yet (cheap fill)
    foreach (ap_db()->query(
        "SELECT actor_id FROM remote_actors
         WHERE (icon_source_url IS NULL OR icon_source_url = '')
         ORDER BY updated_at DESC, actor_id LIMIT 80"
    ) as $r) {
        $out[] = (string) ($r['actor_id'] ?? '');
    }

    // Refresh older profile metadata too, even when its media blob is still
    // present. This keeps names, handles, and changed avatar/header URLs from
    // going stale indefinitely.
    $stale = ap_db()->prepare(
        'SELECT actor_id FROM remote_actors WHERE updated_at < ? ORDER BY updated_at ASC, actor_id LIMIT 200'
    );
    $stale->execute([$cutoff]);
    foreach ($stale->fetchAll() as $r) {
        $out[] = (string) ($r['actor_id'] ?? '');
    }

    return $out;
}
