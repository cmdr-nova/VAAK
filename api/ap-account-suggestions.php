<?php
declare(strict_types=1);

// Claude: match global_weight in account_suggestions.rs. Public volume
// alone stays below one fresh favourite. Keep the low-volume curve intact.
function ap_account_global_weight(int $count): float
{
    $root = sqrt(max(0, $count));
    return $root <= 2.0 ? $root : 3.0 - 1.0 / ($root - 1.0);
}

/** Reference ranker for shadow comparison and worker/cache outages. */
function ap_account_suggestion_php_scores(int $ownerUserId, int $now): array
{
    /** @var array<string,array{score:float,sources:array<string,true>}> $scores */
    $scores = [];
    $bump = static function (string $actorId, float $w, string $source) use (&$scores): void {
        $actorId = rtrim($actorId, '/');
        if (!str_starts_with($actorId, 'https://')) {
            return;
        }
        if (!isset($scores[$actorId])) {
            $scores[$actorId] = ['score' => 0.0, 'sources' => []];
        }
        $scores[$actorId]['score'] += $w;
        $scores[$actorId]['sources'][$source] = true;
    };

    // Preserve the existing source multipliers. Decay before selecting
    // the top 80 so old volume cannot lock newer interests out of the list.
    require_once __DIR__ . '/ap-signals.php';
    foreach (['favourite' => 3.0, 'boost' => 4.0, 'mention' => 2.0] as $source => $multiplier) {
        try {
            $history = ap_interest_actor_weights(ap_db(), $ownerUserId, $source, $now);
        } catch (Throwable $e) {
            // Keep the other sources available on older schemas.
            continue;
        }
        foreach ($history as $actor => $weight) {
            $bump((string) $actor, $multiplier * $weight, 'past_interactions');
        }
    }

    // Global: frequent authors in the recent public firehose
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id AS a, COUNT(*) AS c FROM events
             WHERE type IN ('Create','Announce') AND visibility = 'public'
               AND COALESCE(action_taken,'') NOT IN ('deleted','blocked','rejected')
               AND actor_id IS NOT NULL AND actor_id != ''
               AND created_at >= ?
             GROUP BY actor_id
             ORDER BY c DESC, actor_id
             LIMIT 120"
        );
        $st->execute([gmdate('c', $now - 14 * 86400)]);
        // Combine trailing-slash aliases within the existing 120-row pool.
        $counts = [];
        foreach ($st as $row) {
            $actor = rtrim((string) $row['a'], '/');
            $counts[$actor] = ($counts[$actor] ?? 0) + (int) $row['c'];
        }
        foreach ($counts as $actor => $count) {
            $bump((string) $actor, ap_account_global_weight($count), 'global');
        }
    } catch (Throwable $e) {
    }

    // Apply fatigue after all candidate sources. An impression must never
    // introduce an account or label a global suggestion as an interaction.
    try {
        foreach (ap_signal_suggestion_scores(ap_db(), $ownerUserId, $now) as $actor => $delta) {
            if ($delta > 0) {
                $bump((string) $actor, $delta, 'recent_interactions');
                if (isset($scores[$actor])) {
                    // Preserve the existing source preference over global.
                    $scores[$actor]['sources'] = ['recent_interactions' => true] + $scores[$actor]['sources'];
                }
            } elseif (isset($scores[$actor])) {
                $scores[$actor]['score'] += max(-3.0, $delta);
                if ($scores[$actor]['score'] <= 0) unset($scores[$actor]);
            }
        }
    } catch (Throwable $e) {
        // Older installations may not have the signal table yet.
    }

    ksort($scores, SORT_STRING); // Match Rust on equal scores.
    uasort($scores, static function (array $a, array $b): int {
        return $b['score'] <=> $a['score'];
    });

    return $scores;
}

/** Only called during a card-cache rebuild. No synchronous worker/RPC call.
 * See docs/12.25-account-suggestions.md for cutover and rollback.
 */
function ap_account_suggestion_scores(int $owner, string $gen): array
{
    if ($owner < 1) return [];
    $mode = getenv('VAAK_ACCOUNT_SUGGESTIONS') ?: 'php';
    $now = time();
    $native = null;
    if (in_array($mode, ['shadow', 'rust'], true) && preg_match('/^[0-9]+:[0-9]+$/D', $gen)
        && function_exists('ap_redis_json_get')) {
        try {
            $data = ap_redis_json_get("vaak:recommend:v1:candidates:$owner:$gen");
            $native = ap_account_suggestion_decode($data, $owner, $gen, $now);
        } catch (Throwable $e) {
            // The SQL reference path remains available during Redis outages.
        }
    }
    if ($mode === 'rust' && $native !== null) return $native;
    $php = ap_account_suggestion_php_scores($owner, $now);
    if ($mode === 'shadow') {
        // Compare before viewer filtering. Never log actor IDs or signal data.
        if ($native === null) {
            error_log('[suggestions] shadow miss');
        } else {
            $top = array_slice(array_keys($php), 0, 80);
            $other = array_slice(array_keys($native), 0, 80);
            $matches = count(array_intersect($top, $other));
            $same = $top === $other ? 1 : 0;
            error_log("[suggestions] shadow php=" . count($top) . " rust=" . count($other)
                . " overlap=$matches same_order=$same");
        }
    }
    return $php;
}

/** Treat malformed, truncated or obsolete generations as misses. */
function ap_account_suggestion_decode(?array $data, int $owner, string $gen, int $now): ?array
{
    if (($data['owner'] ?? null) !== $owner || ($data['gen'] ?? null) !== $gen
        || !is_int($data['created_at'] ?? null) || $data['created_at'] > $now
        || $now - $data['created_at'] >= 600) return null;
    $rows = $data['candidates'] ?? null;
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 2360) return null;
    $scores = [];
    $last = INF;
    foreach ($rows as $row) {
        $actor = $row['actor'] ?? null;
        $score = $row['score'] ?? null;
        $sources = $row['sources'] ?? null;
        if (!is_string($actor) || !str_starts_with($actor, 'https://') || isset($scores[$actor])
            || !(is_float($score) || is_int($score)) || !is_finite($score) || $score <= 0 || $score > $last
            || !is_array($sources) || !array_is_list($sources) || !$sources || count($sources) > 3) return null;
        $labels = [];
        foreach ($sources as $source) {
            if (!in_array($source, ['recent_interactions','past_interactions','global'], true)
                || isset($labels[$source])) return null;
            $labels[$source] = true;
        }
        $scores[$actor] = ['score'=>$score, 'sources'=>$labels];
        $last = $score;
    }
    return $scores;
}
