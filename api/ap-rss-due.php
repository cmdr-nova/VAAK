<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude: the same eligibility check protects both the fallback and the
// per-feed read after earlier feeds have spent time in HTTP and pacing.
const AP_RSS_POLL_DUE = "enabled = TRUE AND (
    last_fetched_at IS NULL
    OR (COALESCE(last_error, '') <> '' AND last_fetched_at < NOW() - make_interval(mins => ?))
    OR (COALESCE(last_error, '') = '' AND last_fetched_at < NOW() - make_interval(mins => ?))
)";

function ap_rss_poll_due_row(int $id, int $age): ?array
{
    $age = max(1, min(180, $age));
    $st = ap_db()->prepare('SELECT * FROM rss_feeds WHERE id = ? AND ' . AP_RSS_POLL_DUE);
    $st->execute([$id, min(5, $age), $age]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return list<int> */
function ap_rss_poll_ids(int $limit, int $age): array
{
    $limit = max(1, min(50, $limit));
    $age = max(1, min(180, $age));
    $db = ap_db();
    $plan = null;
    if (!$db->inTransaction() && getenv('VAAK_RUST_RSS_DUE') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'rss_feeds'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $plan = ap_rust_worker_exchange('rss-due', [
            '--backend', (string)$identity[0], '--table', (string)$identity[1],
            '--limit', (string)$limit, '--min-age', (string)$age,
        ], static fn() => throw new RuntimeException('Unexpected RSS operation'));
    }
    if ($plan !== null) {
        $ids = $plan['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $limit) {
            throw new RuntimeException('Invalid RSS batch');
        }
        $seen = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) throw new RuntimeException('Invalid RSS ID');
            $seen[$id] = true;
        }
        return $ids;
    }
    $st = $db->prepare("SELECT id FROM rss_feeds WHERE " . AP_RSS_POLL_DUE . "
        ORDER BY CASE WHEN last_fetched_at IS NULL THEN 0
                      WHEN COALESCE(last_error, '') <> '' THEN 1 ELSE 2 END,
                 last_fetched_at NULLS FIRST, id ASC LIMIT {$limit}");
    $st->execute([min(5, $age), $age]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
