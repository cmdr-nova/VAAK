<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Claude: only the maintenance timer opts into a separate connection. Keep
// ingestion, caller transactions and private SQLite fixtures on their own PDO.
function ap_bsky_observations_native(PDO $db, int $batch, int $passes, int $now): ?int
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_BSKY_OBSERVATIONS') === '0') return null;
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $identity = $db->query("SELECT pg_backend_pid(), 'bsky_post_observations'::regclass::oid,
        'bsky_posts'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $result = ap_rust_worker_exchange('bsky-observation-refresh', [
        '--backend', (string) $identity[0], '--table', (string) $identity[1],
        '--posts', (string) $identity[2], '--now', (string) $now,
        '--batch', (string) $batch, '--passes', (string) $passes,
    ], static fn () => throw new RuntimeException('Unexpected observation operation'));
    if ($result === null) return null;
    $written = $result['written'] ?? null;
    if (!is_int($written) || $written < 0 || $written > $batch * $passes) {
        throw new RuntimeException('Invalid observation refresh count');
    }
    return $written;
}

/**
 * One batch of the owned-post observation sync.
 *
 * Only posts seen inside the fresh window are candidates. Rows whose
 * last_seen_at is still inside that window are left alone. The conflict
 * WHERE drops a write that lost the race and became fresh.
 *
 * @return array{written:int,scanned:int,cursor:string}
 */
function ap_bsky_post_observations_refresh_batch(PDO $db, string $afterUri, int $limit, ?int $nowUnix = null): array
{
    $nowUnix ??= time();
    $limit = max(1, min(500, $limit));
    $now = ap_bsky_observation_stamp($nowUnix);
    $cutoff = ap_bsky_observation_stamp($nowUnix - ap_bsky_observation_fresh_seconds());
    $sql = 'INSERT INTO bsky_post_observations (bsky_uri, owner_user_id, first_seen_at, last_seen_at)
        SELECT p.bsky_uri, p.owner_user_id, COALESCE(p.seen_at, ?), COALESCE(p.seen_at, ?)
        FROM bsky_posts p
        WHERE p.owner_user_id IS NOT NULL
          AND p.seen_at >= ?
          AND p.bsky_uri > ?
          AND NOT EXISTS (
            SELECT 1 FROM bsky_post_observations o
            WHERE o.bsky_uri = p.bsky_uri
              AND o.owner_user_id = p.owner_user_id
              AND o.last_seen_at >= ?
          )
        ORDER BY p.bsky_uri
        LIMIT ?
        ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE
        SET last_seen_at = excluded.last_seen_at
        WHERE bsky_post_observations.last_seen_at < excluded.last_seen_at
          AND bsky_post_observations.last_seen_at < ?
        RETURNING bsky_uri';
    $st = $db->prepare($sql);
    $st->bindValue(1, $now);
    $st->bindValue(2, $now);
    $st->bindValue(3, $cutoff);
    $st->bindValue(4, $afterUri);
    $st->bindValue(5, $cutoff);
    $st->bindValue(6, $limit, PDO::PARAM_INT);
    $st->bindValue(7, $cutoff);
    $st->execute();
    $uris = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) {
        $uri = (string) $uri;
        if ($uri !== '') {
            $uris[] = $uri;
        }
    }
    if ($uris === []) {
        return ['written' => 0, 'scanned' => 0, 'cursor' => $afterUri];
    }
    sort($uris, SORT_STRING);
    return [
        'written' => count($uris),
        'scanned' => count($uris),
        'cursor' => $uris[count($uris) - 1],
    ];
}

/**
 * Walk recent owned posts in batches. Stops when a batch is short, so a quiet
 * database is one small statement instead of a rewrite of every owned post.
 */
function ap_bsky_post_observations_refresh(?PDO $db = null, int $batchSize = 200, int $maxBatches = 5, ?int $nowUnix = null): int
{
    $db ??= ap_db();
    $batchSize = max(1, min(500, $batchSize));
    $maxBatches = max(1, min(20, $maxBatches));
    $nowUnix ??= time();
    if (defined('AP_MAINTAIN_BSKY_REFRESH') && AP_MAINTAIN_BSKY_REFRESH) {
        $native = ap_bsky_observations_native($db, $batchSize, $maxBatches, $nowUnix);
        if ($native !== null) return $native;
    }
    $written = 0;
    $cursor = '';
    for ($i = 0; $i < $maxBatches; $i++) {
        $step = ap_bsky_post_observations_refresh_batch($db, $cursor, $batchSize, $nowUnix);
        $written += (int) $step['written'];
        if ($step['scanned'] < $batchSize || $step['cursor'] === $cursor) {
            break;
        }
        $cursor = (string) $step['cursor'];
    }
    return $written;
}
