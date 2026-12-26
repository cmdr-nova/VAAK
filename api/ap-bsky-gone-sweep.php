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

function ap_bsky_sweep_post_uri(string $uri): bool
{
    return preg_match('~^at://did:[^/\s]+/app\.bsky\.feed\.post/[^/\s]+$~uD', $uri) === 1;
}

// Reference selection for rollback, unavailable workers and local diagnostics.
function ap_bsky_gone_plan(int $batch, int $now): array
{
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
        if (!ap_bsky_sweep_post_uri($uri) || !str_starts_with($uri, 'at://' . $row[3] . '/app.bsky.feed.post/')) {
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

// Claude: keep the full AppView response check and local tombstone effects
// together. The child can request a check but cannot instruct PHP to delete.
function ap_bsky_sweep_confirm(array $chunk): array
{
    $found = ap_bsky_confirm_post_batch($chunk, 6);
    if ($found === null) return ['status' => 'failed'];
    $removed = 0;
    foreach ($chunk as $uri) {
        if (!isset($found[$uri]) && ap_bsky_tombstone_uri($uri)) $removed++;
    }
    return ['status' => 'checked', 'found' => array_keys($found), 'removed' => $removed];
}

function ap_bsky_gone_sweep_rust(int $batch, int $now, float $deadline): ?array
{
    $db = ap_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || getenv('VAAK_RUST_BSKY_GONE_PLAN') === '0') return null;
    $id = $db->query("SELECT pg_backend_pid(), 'bsky_posts'::regclass::oid,
        concat_ws(',', 'bsky_graph_sync'::regclass::oid, 'bsky_sessions'::regclass::oid,
                  'bsky_post_gone_checks'::regclass::oid)")->fetch(PDO::FETCH_NUM);
    $seen = [];
    $result = ap_rust_worker_exchange('bsky-gone-plan', [
        '--backend', (string) $id[0], '--table', (string) $id[1], '--sweep-sources', $id[2],
        '--now', (string) $now, '--limit', (string) $batch,
    ], static function (array $message) use ($batch, $deadline, &$seen): string {
        $chunk = $message['uris'] ?? null;
        if ($message['op'] !== 'confirm' || !is_array($chunk) || !array_is_list($chunk)
            || !$chunk || count($chunk) > 25 || count($seen) + count($chunk) > $batch) {
            throw new RuntimeException('Invalid sweep batch');
        }
        foreach ($chunk as $uri) {
            if (!is_string($uri) || isset($seen[$uri])
                || !ap_bsky_sweep_post_uri($uri)) {
                throw new RuntimeException('Invalid sweep URI');
            }
            $seen[$uri] = true;
        }
        if (microtime(true) > $deadline) return '{"status":"stop"}';
        return json_encode(ap_bsky_sweep_confirm($chunk), JSON_THROW_ON_ERROR);
    });
    if ($result === null) return null;
    foreach (['checked', 'removed', 'failed'] as $key) {
        if (!is_int($result[$key] ?? null) || $result[$key] < 0) throw new RuntimeException('Invalid sweep count');
    }
    return ['checked' => $result['checked'], 'removed' => $result['removed'], 'failed' => $result['failed']];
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
    $batch = max(1, min(100, $batch));
    $native = ap_bsky_gone_sweep_rust($batch, $now, $started + $budgetSec);
    if ($native !== null) return $native;
    $due = ap_bsky_gone_plan($batch, $now);
    if ($due === []) {
        return $out;
    }
    $stamp = gmdate('c', $now);
    foreach (array_chunk($due, 25) as $chunk) {
        if (microtime(true) - $started > $budgetSec) {
            break;
        }
        $reply = ap_bsky_sweep_confirm($chunk);
        if ($reply['status'] === 'failed') {
            $out['failed'] += count($chunk);
            continue;
        }
        $out['checked'] += count($chunk);
        $out['removed'] += $reply['removed'];
        foreach ($chunk as $uri) {
            try {
                if (in_array($uri, $reply['found'], true)) {
                    ap_db()->prepare(
                        'INSERT INTO bsky_post_gone_checks (bsky_uri, checked_at) VALUES (?, ?)
                         ON CONFLICT (bsky_uri) DO UPDATE SET checked_at = excluded.checked_at
                         WHERE bsky_post_gone_checks.checked_at < excluded.checked_at'
                    )->execute([$uri, $stamp]);
                } else {
                    ap_db()->prepare('DELETE FROM bsky_post_gone_checks WHERE bsky_uri = ? AND checked_at <= ?')
                        ->execute([$uri, $stamp]);
                }
            } catch (Throwable $e) {
                // The next sweep asks again.
            }
        }
    }
    return $out;
}
