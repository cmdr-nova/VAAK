<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

/**
 * True when a delete check for a post published at $published is due: the
 * newest check point it has passed came after its last check.
 */
function ap_bsky_gone_check_due(int $published, ?int $checkedAt, int $now): bool
{
    $age = $now - $published;
    if ($age < 0 || $age > AP_BSKY_GONE_SWEEP_WINDOW) {
        return false;
    }
    $due = null;
    foreach (AP_BSKY_GONE_CHECK_POINTS as $point) {
        if ($age >= $point) {
            $due = $point;
        }
    }
    if ($due === null) {
        return false;
    }
    return $checkedAt === null || $checkedAt < $published + $due;
}

// A plan is read-only. On child failure after startup the timer retries
// next minute. Never treat a missing plan as a negative AppView result.
function ap_bsky_gone_plan(int $batch, int $now): array
{
    $db = ap_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && getenv('VAAK_RUST_BSKY_GONE_PLAN') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'bsky_posts'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $plan = ap_rust_worker_exchange('bsky-gone-plan', [
            '--backend', (string) $identity[0], '--table', (string) $identity[1],
            '--now', (string) $now, '--limit', (string) $batch,
        ], static fn () => throw new RuntimeException('Unexpected sweep operation'));
        if ($plan !== null) {
            if (!is_array($plan['due'] ?? null) || count($plan['due']) > $batch) {
                throw new RuntimeException('Invalid sweep plan');
            }
            return $plan['due'];
        }
    }
    $since = gmdate('c', $now - AP_BSKY_GONE_SWEEP_WINDOW - 86400);
    try {
        $st = ap_db()->prepare(
            "SELECT p.bsky_uri, COALESCE(p.published_at, p.indexed_at, ''), c.checked_at, p.author_did
             FROM bsky_posts p
             LEFT JOIN bsky_post_gone_checks c ON c.bsky_uri = p.bsky_uri
             WHERE p.seen_at >= ?
               AND NOT EXISTS (SELECT 1 FROM bsky_sessions s WHERE s.did = p.author_did)
               AND NOT EXISTS (
                 SELECT 1 FROM bsky_graph_sync g
                 WHERE g.kind = 'follow' AND g.target_did = p.author_did
               )
             ORDER BY p.seen_at DESC, p.bsky_uri
             LIMIT 3000"
        );
        $st->execute([$since]);
        $rows = $st->fetchAll(PDO::FETCH_NUM) ?: [];
    } catch (Throwable $e) {
        error_log('[ap-bsky] gone sweep select: ' . $e->getMessage());
        return [];
    }
    $due = [];
    foreach ($rows as $row) {
        $uri = (string) ($row[0] ?? '');
        if (!str_starts_with((string) $row[3], 'did:') || !str_starts_with($uri, 'at://' . $row[3] . '/app.bsky.feed.post/')) {
            continue;
        }
        $published = strtotime((string) ($row[1] ?? ''));
        if ($published === false) {
            continue;
        }
        $checked = isset($row[2]) && $row[2] !== null ? strtotime((string) $row[2]) : null;
        if (ap_bsky_gone_check_due($published, $checked === false ? null : $checked, $now)) {
            $due[] = $uri;
            if (count($due) >= max(1, $batch)) {
                break;
            }
        }
    }
    return $due;
}

/**
 * Delete sweep for cached posts by accounts that no VAAK user follows.
 *
 * Jetstream only carries commits from followed DIDs and VAAK's own accounts
 * (wanted-dids.json), so a stranger's post that reached Home as a
 * recommendation, a followed hashtag, a quote or a reply parent stayed
 * cached after its author deleted it. This asks AppView about those posts
 * at fixed ages (AP_BSKY_GONE_CHECK_POINTS) and removes the ones it no longer
 * returns. Only a successful getPosts answer counts: a failed call checks
 * nothing and removes nothing.
 *
 * @return array{checked:int,removed:int,failed:int}
 */
function ap_bsky_gone_sweep(int $batch = AP_BSKY_GONE_SWEEP_BATCH, float $budgetSec = 8.0, ?int $now = null): array
{
    $out = ['checked' => 0, 'removed' => 0, 'failed' => 0];
    $now ??= time();
    $started = microtime(true);
    ap_bsky_posts_migrate();
    ap_bsky_post_gone_migrate();
    $due = ap_bsky_gone_plan(max(1, min(100, $batch)), $now);
    if ($due === []) {
        return $out;
    }
    $stamp = gmdate('c', $now);
    foreach (array_chunk($due, 25) as $chunk) {
        if (microtime(true) - $started > $budgetSec) {
            break;
        }
        $found = ap_bsky_confirm_post_batch($chunk, 6);
        if ($found === null) {
            $out['failed'] += count($chunk);
            continue;
        }
        foreach ($chunk as $uri) {
            $out['checked']++;
            if (isset($found[$uri])) {
                try {
                    ap_db()->prepare(
                        'INSERT INTO bsky_post_gone_checks (bsky_uri, checked_at) VALUES (?, ?)
                         ON CONFLICT (bsky_uri) DO UPDATE SET checked_at = excluded.checked_at'
                    )->execute([$uri, $stamp]);
                } catch (Throwable $e) {
                    // The next sweep asks again.
                }
                continue;
            }
            if (ap_bsky_tombstone_uri($uri)) {
                $out['removed']++;
            }
            try {
                ap_db()->prepare('DELETE FROM bsky_post_gone_checks WHERE bsky_uri = ?')->execute([$uri]);
            } catch (Throwable $e) {
                // Pruned with the post cache.
            }
        }
    }
    return $out;
}
