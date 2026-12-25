<?php
/** Low-cost interaction signals used by background recommendation jobs. */
declare(strict_types=1);

/** Shared with ranked Home and vaak-types. See docs/12.25-passive-scoring.md. */
function ap_signal_multiplier(string $kind): float
{
    static $kindWeight = [
        'like' => 1.4,
        'boost' => 1.2,
        'reply' => 1.0,
        'bookmark' => 1.1,
        'follow' => 0.6,
        // Passive behavior stays intentionally weaker than an explicit
        // action. Impressions add tiny fatigue; clicks and sustained dwell
        // can recover and modestly strengthen an author/feed preference.
        'impression' => -0.03,
        'click' => 0.30,
        'dwell' => 0.12,
    ];
    return $kindWeight[$kind] ?? 0.5;
}

/** Historical actor affinity. Keep in sync with ranked_warm.rs and the
 * shared decay fixtures. Existing Home signal and ML curves are separate.
 */
const AP_INTEREST_HALF_LIFE_SECONDS = 14 * 86400;

function ap_interest_retention(int $ageSeconds): float
{
    return 0.5 ** (max(0, $ageSeconds) / AP_INTEREST_HALF_LIFE_SECONDS);
}

/** Aggregate in the database before the top-actor cutoff. The owner/time
 * range and input cap bound the scoring work on cold suggestion rebuilds.
 * No interaction history is rewritten. See docs/12.25-interest-decay.md.
 */
function ap_interest_actor_weights(PDO $db, int $owner, string $source, int $now, int $limit = 80): array
{
    if ($owner < 1) return [];
    [$table, $actor, $live] = match ($source) {
        'favourite' => ['masto_favourites', 'target_actor', ''],
        'boost' => ['masto_reblogs', 'target_actor', ''],
        'mention' => ['mentions', 'actor_id', 'AND deleted_at IS NULL'],
    };
    $limit = max(1, min(80, $limit));
    $halfLife = AP_INTEREST_HALF_LIFE_SECONDS;
    $pgsql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    $valid = $pgsql
        ? "pg_input_is_valid(created_at::text, 'timestamptz')"
        : "strftime('%s', created_at) IS NOT NULL";
    $age = $pgsql
        ? 'GREATEST(0.0, CAST(? AS double precision) - EXTRACT(EPOCH FROM created_at::timestamptz)::double precision)'
        : "MAX(0.0, CAST(? AS REAL) - CAST(strftime('%s', created_at) AS REAL))";
    $stmt = $db->prepare(
        "SELECT actor, SUM(POWER(0.5, $age / $halfLife.0)) AS score
         FROM (
             SELECT rtrim(trim($actor), '/') AS actor, created_at FROM $table
             WHERE owner_user_id = ? AND created_at >= ? AND $actor IS NOT NULL AND $actor <> '' $live
             ORDER BY created_at DESC, id DESC LIMIT 2000
         ) recent
         WHERE $valid
         GROUP BY actor ORDER BY score DESC, actor LIMIT $limit"
    );
    $stmt->execute([$now, $owner, gmdate('c', $now - 10 * $halfLife)]);
    $weights = [];
    foreach ($stmt as $row) {
        if ($row['actor'] !== '' && $row['score'] > 0) $weights[$row['actor']] = (float) $row['score'];
    }
    return $weights;
}

/** Only called on an account suggestion rebuild. Keep the 2,000-row ceiling
 * and one database round trip. Separate windows protect explicit actions
 * from a burst of passive events. Both use the owner/time index.
 */
function ap_signal_suggestion_scores(PDO $db, int $owner, int $now): array
{
    if ($owner < 1) return [];
    $stmt = $db->prepare(
        "SELECT * FROM (
            SELECT signal_type, weight, metadata_json, created_at FROM ap_user_signals
            WHERE owner_user_id = ? AND created_at >= ?
              AND signal_type NOT IN ('impression','click','dwell')
            ORDER BY created_at DESC, id DESC LIMIT 1800
        ) explicit_rows
        UNION ALL SELECT * FROM (
            SELECT signal_type, weight, metadata_json, created_at FROM ap_user_signals
            WHERE owner_user_id = ? AND created_at >= ?
              AND signal_type IN ('impression','click','dwell')
            ORDER BY created_at DESC, id DESC LIMIT 200
        ) passive_rows"
    );
    $stmt->execute([$owner, gmdate('c', $now - 90 * 86400), $owner, gmdate('c', $now - 14 * 86400)]);
    $scores = [];
    foreach ($stmt as $row) {
        $base = (float) $row['weight'];
        if ($base <= 0) continue;
        $meta = json_decode((string) $row['metadata_json'], true);
        $actor = is_array($meta) ? ap_signal_meta_actor($meta) : '';
        if ($actor === '') continue;
        $delta = $base * ap_signal_multiplier(strtolower((string) $row['signal_type']));
        $created = strtotime((string) $row['created_at']);
        if ($created === false) continue;
        $scores[$actor] = ($scores[$actor] ?? 0.0) + min(8.0, $delta) * ap_interest_retention($now - $created);
    }
    return $scores;
}

/** Author DID of an at://did:.../collection/rkey URI, or '' for anything else. */
function ap_signal_did_from_at_uri(string $uri): string
{
    return preg_match('#^at://(did:(?:plc|web):[A-Za-z0-9._:%-]+)/#', trim($uri), $m) ? $m[1] : '';
}

/**
 * Actor key a signal row's metadata points at: target_actor, author_did,
 * author_handle, then the author DID inside a Bluesky AT-URI (older
 * like/repost/bookmark rows stored only the URI). '' when none.
 */
function ap_signal_meta_actor(array $meta): string
{
    $actor = rtrim(trim((string) ($meta['target_actor'] ?? '')), '/');
    if ($actor === '') $actor = rtrim(trim((string) ($meta['author_did'] ?? '')), '/');
    if ($actor === '') {
        $handle = ltrim(trim((string) ($meta['author_handle'] ?? '')), '@');
        if ($handle !== '') $actor = 'https://bsky.app/profile/' . rawurlencode($handle);
    }
    if ($actor === '') $actor = ap_signal_did_from_at_uri((string) ($meta['uri'] ?? ''));
    return $actor;
}

/** Record an interaction after its desired state has been queued. */
function ap_signal_record(int $ownerUserId, string $platform, string $kind, string $targetKey, bool $desired, array $payload = []): void
{
    if ($ownerUserId < 1 || $targetKey === '' || !in_array($platform, ['fedi', 'bsky'], true)) {
        return;
    }
    try {
        $metadata = [
            'target_actor' => trim((string) ($payload['target_actor'] ?? '')),
            'author_did' => trim((string) ($payload['author_did'] ?? '')),
            'author_handle' => trim((string) ($payload['author_handle'] ?? '')),
            'object_id' => trim((string) ($payload['object_id'] ?? '')),
            'uri' => trim((string) ($payload['uri'] ?? '')),
        ];
        if ($metadata['target_actor'] === '' && $metadata['author_did'] === '') {
            // Bluesky like/repost/bookmark payloads only carry the post
            // AT-URI. Its authority is the author DID, which is what the
            // Home rankers key Bluesky authors by.
            $metadata['author_did'] = ap_signal_did_from_at_uri($metadata['uri'] !== '' ? $metadata['uri'] : $targetKey);
        }
        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ap_db()->prepare(
            'INSERT INTO ap_user_signals
             (owner_user_id, platform, signal_type, target_key, weight, metadata_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $ownerUserId,
            $platform,
            $kind,
            substr($targetKey, 0, 2048),
            $desired ? 1.0 : -1.0,
            is_string($json) ? $json : '{}',
            ap_db_now(),
        ]);
        if (function_exists('ap_redis_delete')) {
            ap_redis_delete(
                'vaak:recommend:v1:signals:' . $ownerUserId,
                'vaak:recommend:v1:favourite-actors:' . $ownerUserId,
                'vaak:recommend:v1:favourite-tags:' . $ownerUserId
            );
        }
    } catch (Throwable $e) {
        // Signals are advisory. A schema/lock problem must never fail a user action.
        error_log('[ap-signals] record: ' . $e->getMessage());
    }
}

/**
 * Record a bounded passive Home signal. The browser may emit the same event
 * more than once across reloads/tabs, so enforce a per-user/target cooldown in
 * the database before inserting. No raw navigation URL or scroll position is
 * stored; target_key is the same post identifier used by explicit actions.
 */
function ap_signal_record_passive(
    int $ownerUserId,
    string $platform,
    string $kind,
    string $targetKey,
    string $targetActor,
    int $dwellSeconds = 0
): bool {
    if ($ownerUserId < 1
        || !in_array($platform, ['fedi', 'bsky', 'rss'], true)
        || !in_array($kind, ['impression', 'click', 'dwell'], true)
        || $targetKey === ''
        || $targetActor === ''
    ) {
        return false;
    }
    $targetKey = mb_substr($targetKey, 0, 2048);
    $targetActor = mb_substr($targetActor, 0, 2048);
    $cooldown = [
        'impression' => 6 * 3600,
        'click' => 20 * 60,
        'dwell' => 2 * 3600,
    ][$kind];
    $weight = 1.0;
    if ($kind === 'dwell') {
        $dwellSeconds = max(0, min(300, $dwellSeconds));
        if ($dwellSeconds < 6) return false;
        $weight = $dwellSeconds >= 90 ? 4.0 : ($dwellSeconds >= 45 ? 3.0 : ($dwellSeconds >= 20 ? 2.0 : 1.0));
    }
    try {
        $db = ap_db();
        $recent = $db->prepare(
            'SELECT created_at FROM ap_user_signals
             WHERE owner_user_id = ? AND platform = ? AND signal_type = ? AND target_key = ?
             ORDER BY id DESC LIMIT 1'
        );
        $recent->execute([$ownerUserId, $platform, $kind, $targetKey]);
        $lastAt = strtotime((string) ($recent->fetchColumn() ?: '')) ?: 0;
        if ($lastAt > 0 && (time() - $lastAt) < $cooldown) {
            return false;
        }
        $metadata = [
            'target_actor' => $targetActor,
            'object_id' => $platform === 'fedi' ? $targetKey : '',
            'uri' => $platform === 'bsky' ? $targetKey : '',
            'dwell_bucket' => $kind === 'dwell' ? (int) $weight : 0,
        ];
        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $db->prepare(
            'INSERT INTO ap_user_signals
             (owner_user_id, platform, signal_type, target_key, weight, metadata_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $ownerUserId,
            $platform,
            $kind,
            $targetKey,
            $weight,
            is_string($json) ? $json : '{}',
            ap_db_now(),
        ]);
        if (function_exists('ap_redis_delete')) {
            ap_redis_delete('vaak:recommend:v1:signals:' . $ownerUserId);
        }
        return true;
    } catch (Throwable $e) {
        // Passive learning must never affect feed availability or navigation.
        error_log('[ap-signals] passive record: ' . $e->getMessage());
        return false;
    }
}

/**
 * One passive measurement the browser is allowed to send.
 * Post text, scroll position, and the page URL are not accepted.
 *
 * @return array{platform:string,kind:string,target_key:string,target_actor:string,dwell_seconds:int}|null
 */
function ap_signal_passive_normalize_event(
    string $platform,
    string $kind,
    string $targetKey,
    string $targetActor,
    int $dwellSeconds
): ?array {
    $platform = strtolower(trim($platform));
    $kind = strtolower(trim($kind));
    $targetKey = trim($targetKey);
    $targetActor = trim($targetActor);
    $dwellSeconds = max(0, min(300, $dwellSeconds));
    $validActor = ($platform === 'fedi' && str_starts_with($targetActor, 'https://'))
        || ($platform === 'bsky' && (str_starts_with($targetActor, 'did:') || str_starts_with($targetActor, 'https://bsky.app/profile/')))
        || ($platform === 'rss' && preg_match('/^rss:feed:[1-9][0-9]*$/', $targetActor) === 1);
    if (!in_array($kind, ['impression', 'click', 'dwell'], true)
        || $targetKey === ''
        || strlen($targetKey) > 2048
        || strlen($targetActor) > 2048
        || !$validActor
    ) {
        return null;
    }
    return [
        'platform' => $platform,
        'kind' => $kind,
        'target_key' => $targetKey,
        'target_actor' => $targetActor,
        'dwell_seconds' => $kind === 'dwell' ? $dwellSeconds : 0,
    ];
}

/**
 * Cap a batch of passive measurements. Invalid rows are dropped.
 * The cap is the whole request: the client flushes at this size so a fast
 * scroll cannot turn into a large write.
 *
 * @param mixed $raw
 * @return list<array{platform:string,kind:string,target_key:string,target_actor:string,dwell_seconds:int}>
 */
function ap_signal_passive_normalize_batch(mixed $raw, int $limit = 8): array
{
    $limit = max(1, min(8, $limit));
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $event) {
        if (count($out) >= $limit) {
            break;
        }
        if (!is_array($event)) {
            continue;
        }
        $norm = ap_signal_passive_normalize_event(
            (string) ($event['platform'] ?? ''),
            (string) ($event['kind'] ?? ''),
            (string) ($event['target_key'] ?? ''),
            (string) ($event['target_actor'] ?? ''),
            (int) ($event['dwell_seconds'] ?? 0)
        );
        if ($norm !== null) {
            $out[] = $norm;
        }
    }
    return $out;
}
