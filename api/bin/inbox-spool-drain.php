<?php
/**
 * Drain ap_inbox_spool: inbox deliveries the Rust worker accepted (Rust
 * cutover F2). Each row is claimed once (FOR UPDATE SKIP LOCKED), routed by
 * ap_inbox_spool_process(), and marked done, dropped, or retried with
 * backoff. Rows stuck in "processing" (a crashed run) go back to pending.
 *
 * Runs with the PHP-FPM pool's env[] lines (VAAK_FPM_POOL_CONF, default
 * /etc/php/8.3/fpm/pool.d/www.conf), so routing sees the same flags as the
 * inbox did. The systemd unit restarts it after each budget so per-process
 * caches stay fresh.
 *
 *   php api/bin/inbox-spool-drain.php [--budget=300] [--once]
 *
 * --once processes what is pending now and exits (tests, manual runs).
 */
declare(strict_types=1);

$opts = getopt('', ['budget::', 'once']);
$budget = max(10, (int) ($opts['budget'] ?? 300));
$once = isset($opts['once']);

/** Copy `env[NAME] = value` lines from the FPM pool into this process. */
function inbox_drain_load_pool_env(string $path): int
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return 0;
    }
    $n = 0;
    foreach ($lines as $line) {
        if (!preg_match('/^\s*env\[([A-Za-z_][A-Za-z0-9_]*)\]\s*=\s*(.*?)\s*$/', $line, $m)) {
            continue;
        }
        $value = $m[2];
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (getenv($m[1]) === false) {
            putenv($m[1] . '=' . $value);
            $n++;
        }
    }
    return $n;
}

/** The Rust prediction stored with this spool row (cutover F3), if any. */
function inbox_drain_route_shadow_result(PDO $db, int $id): ?string
{
    static $st = null;
    static $missing = false;
    if ($missing) {
        return null;
    }
    try {
        $st ??= $db->prepare('SELECT rust_result FROM ap_inbox_route_shadow WHERE spool_id = ?');
        $st->execute([$id]);
        $v = $st->fetchColumn();
        return is_string($v) && $v !== '' ? $v : null;
    } catch (Throwable $e) {
        // Release without the migration: stop asking.
        $missing = true;
        $st = null;
        return null;
    }
}

/**
 * Cutover F3 shadow: compare the result the Rust front door predicted for a
 * Delete/Tombstone with the router's. PHP outcomes outside the Delete branch
 * (a block found while routing, a drain-level drop) count as skipped.
 */
function inbox_drain_route_shadow_note(int $id, string $rust, string $php): void
{
    $field = in_array($php, ['delete_noop', 'local_mention_delete', 'local_status_delete'], true)
        ? ($php === $rust ? 'agree' : 'disagree')
        : 'skipped';
    if ($field === 'disagree') {
        ap_log(sprintf('route_shadow_disagree id=%d rust=%s php=%s', $id, $rust, $php));
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field, 1);
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field . ':' . $rust, 1);
        $redis->expire('vaak:inbox_route_shadow:stats:v1', 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Cutover F5 shadow: a like or boost of a local note. Rust predicted
 * "local_observe {owner}" (no notification for this recipient),
 * "local_observe {owner} {object_id}" (a notification row) or
 * "local_private_interaction_skipped". Agree needs the same result and, for
 * a notification, that live mentions row; with no notification predicted,
 * no live row of that recipient may carry this activity's id. Rows of other
 * accounts are not this delivery's: one activity delivered to several local
 * inboxes notifies only the note's owner. A bare "local_observe" (a worker
 * from before the owner was sent) only compares the result. Other PHP
 * outcomes count as skipped.
 */
function inbox_drain_interaction_shadow_note(PDO $db, int $id, string $rust, string $php, string $body): void
{
    $parts = explode(' ', $rust, 3);
    $rustResult = $parts[0];
    $owner = isset($parts[1]) ? (int) $parts[1] : 0;
    $mentionId = $parts[2] ?? '';
    $label = $rustResult . ($mentionId !== '' ? '+mention' : '');
    $field = 'skipped';
    if (in_array($php, ['local_observe', 'local_private_interaction_skipped', 'log'], true)) {
        $field = $php === $rustResult ? 'agree' : 'disagree';
        $why = $field === 'disagree' ? 'result' : '';
        if ($field === 'agree' && $php === 'local_observe') {
            try {
                if ($mentionId !== '') {
                    $st = $db->prepare('SELECT 1 FROM mentions WHERE owner_user_id = ? AND object_id = ? AND deleted_at IS NULL LIMIT 1');
                    $st->execute([$owner, $mentionId]);
                    if ($st->fetchColumn() === false) {
                        $field = 'disagree';
                        $why = 'mention_missing';
                    }
                } else {
                    $doc = json_decode($body, true);
                    $activityId = is_array($doc) ? ap_as_id($doc['id'] ?? null) : null;
                    if (is_string($activityId) && $activityId !== '' && $owner > 0) {
                        $st = $db->prepare('SELECT 1 FROM mentions WHERE activity_id = ? AND owner_user_id = ? AND deleted_at IS NULL LIMIT 1');
                        $st->execute([$activityId, $owner]);
                        if ($st->fetchColumn() !== false) {
                            $field = 'disagree';
                            $why = 'mention_unexpected';
                        }
                    }
                }
            } catch (Throwable $e) {
                $field = 'skipped';
            }
        }
        if ($field === 'disagree') {
            ap_log(sprintf('route_shadow_disagree id=%d rust=%s php=%s why=%s', $id, $label, $php, $why));
        }
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field, 1);
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field . ':' . $label, 1);
        $redis->expire('vaak:inbox_route_shadow:stats:v1', 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Cutover F6 shadow: a Follow of a local account. Rust predicted
 * "local_accept_followback {owner}" or "local_follow_pending {owner}". Agree
 * needs the same result and that owner's followers row for the actor (a
 * pending follow: a pending ap_follow_requests row). PHP's other Follow
 * result, local_follow_fail (the follower's actor document or inbox could not
 * be fetched), is a disagreement; anything else counts as skipped.
 */
function inbox_drain_follow_shadow_note(PDO $db, int $id, string $rust, string $php, string $body): void
{
    $parts = explode(' ', $rust, 2);
    $rustResult = $parts[0];
    $owner = isset($parts[1]) ? (int) $parts[1] : 0;
    $field = 'skipped';
    if (in_array($php, ['local_accept_followback', 'local_follow_pending', 'local_follow_fail'], true)) {
        $field = $php === $rustResult ? 'agree' : 'disagree';
        $why = $field === 'disagree' ? 'result' : '';
        if ($field === 'agree') {
            try {
                $doc = json_decode($body, true);
                $actor = is_array($doc) ? rtrim((string) (ap_as_id($doc['actor'] ?? null) ?? ''), '/') : '';
                $ownerActor = (string) ($db->query('SELECT actor_id FROM ap_users WHERE id = ' . (int) $owner)->fetchColumn() ?: '');
                $ownerActor = rtrim($ownerActor, '/');
                if ($php === 'local_follow_pending') {
                    $st = $db->prepare("SELECT 1 FROM ap_follow_requests WHERE owner_actor_id = ? AND actor_id = ? AND status = 'pending' LIMIT 1");
                } else {
                    $st = $db->prepare('SELECT 1 FROM followers WHERE owner_actor_id = ? AND actor_id = ? LIMIT 1');
                }
                $st->execute([$ownerActor, $actor]);
                if ($actor === '' || $ownerActor === '' || $st->fetchColumn() === false) {
                    // The actor document can name a canonical id (Bridgy): worth a look.
                    $field = 'disagree';
                    $why = $php === 'local_follow_pending' ? 'request_missing' : 'follower_missing';
                }
            } catch (Throwable $e) {
                $field = 'skipped';
            }
        }
        if ($field === 'disagree') {
            ap_log(sprintf('route_shadow_disagree id=%d rust=%s php=%s why=%s', $id, $rustResult, $php, $why));
        }
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field, 1);
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field . ':' . $rustResult, 1);
        $redis->expire('vaak:inbox_route_shadow:stats:v1', 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Cutover F8 shadow: an incoming Create. Rust stored the result it predicts
 * ("log", "local_observe", "private_firehose_skipped"), for a public text-only
 * Note followed by the events row fields as JSON (slice 2,
 * rust/vaak-worker/src/inbox_route_create.rs row_fields). Agree needs the same
 * result and an events row; the fields are counted on their own
 * (fields_agree / fields_disagree / fields_skipped). PHP outcomes from before
 * the router (blocked, forward_dropped) count as skipped. Field compares
 * of relay-signed deliveries (PHP refetches them from origin) allow the
 * origin's link card URL appended to the summary.
 */
function inbox_drain_create_shadow_note(PDO $db, int $id, string $rustStored, string $state, string $php, string $body, string $keyId = ''): void
{
    if (str_starts_with($rustStored, 'origin ')) {
        inbox_drain_create_origin_note($db, $id, substr($rustStored, 7), $state, $php, $body);
        return;
    }
    $parts = explode(' ', $rustStored, 2);
    $rust = $parts[0];
    $fields = isset($parts[1]) ? json_decode($parts[1], true) : null;
    $field = 'skipped';
    $fieldsField = null;
    $diff = [];
    // Switch step 0: "e" is Rust's verdict on whether the Create write switch
    // would take this delivery ("ok") or why it would leave it to PHP.
    $gate = is_array($fields) && is_string($fields['e'] ?? null)
        ? (preg_replace('/[^a-z_]/', '', $fields['e']) ?: 'bad') : null;
    if ($state === 'done') {
        $field = $php === $rust ? 'agree' : 'disagree';
        $why = $field === 'disagree' ? 'result' : '';
        if ($field === 'agree') {
            try {
                $doc = json_decode($body, true);
                $objectId = is_array($doc) ? ap_as_id($doc['object'] ?? null) : null;
                // ap_metrics_record skips a log/local_observe Create when any
                // Create row of the object exists (a local post arriving at
                // another local inbox keeps its own "compose" row).
                if ($rust === 'private_firehose_skipped') {
                    $st = $db->prepare("SELECT 1 FROM events WHERE type = 'Create' AND object_id = ? AND action_taken = 'private_firehose_skipped' LIMIT 1");
                } else {
                    $st = $db->prepare("SELECT 1 FROM events WHERE type = 'Create' AND object_id = ? LIMIT 1");
                }
                $st->execute([(string) $objectId]);
                if (!is_string($objectId) || $objectId === '' || $st->fetchColumn() === false) {
                    $field = 'disagree';
                    $why = 'event_missing';
                } elseif (is_array($fields) && $keyId !== ''
                    && !ap_inbox_actor_matches_key($keyId, ap_as_id($doc['actor'] ?? null))) {
                    // A relay (or other third party) signed it: PHP routed a
                    // fresh copy refetched from the origin. Mastodon's origin
                    // copy carries the preview card as a Link attachment the
                    // relayed body lacks, and ap_as2_text_summary appends its
                    // URL to the summary; allow exactly that difference.
                    [$fieldsField, $diff] = inbox_drain_create_fields_compare($db, $objectId, $fields, true);
                    // Any other miss here is the origin's newer copy (moved
                    // media host, reply parent gone, edited text), not Rust:
                    // count it apart so direct deliveries stay readable.
                    if ($fieldsField === 'fields_disagree') {
                        $fieldsField = 'fields_disagree_relayed';
                    }
                } elseif (is_array($fields)) {
                    [$fieldsField, $diff] = inbox_drain_create_fields_compare($db, $objectId, $fields);
                }
            } catch (Throwable $e) {
                $field = 'skipped';
            }
        }
        if ($field === 'disagree') {
            ap_log(sprintf('route_shadow_disagree id=%d rust=%s php=%s why=%s', $id, $rust, $php, $why));
        }
        if ($fieldsField === 'fields_disagree' || $fieldsField === 'fields_disagree_relayed') {
            ap_log(sprintf('route_shadow_fields_disagree id=%d rust=%s fields=%s%s%s', $id, $rust, implode(',', $diff),
                $fieldsField === 'fields_disagree_relayed' ? ' relayed=1' : '', $gate === 'ok' ? ' gate=ok' : ''));
        }
        if ($gate === 'ok' && $field !== 'agree') {
            ap_log(sprintf('route_shadow_gate_miss id=%d rust=%s php=%s', $id, $rust, $php));
        }
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $key = 'vaak:inbox_route_shadow:stats:v1';
        $redis->hIncrBy($key, $field, 1);
        $redis->hIncrBy($key, $field . ':create_' . $rust, 1);
        if ($fieldsField !== null) {
            $redis->hIncrBy($key, $fieldsField . ':create_' . $rust, 1);
            foreach ($diff as $name) {
                $redis->hIncrBy($key, ($fieldsField === 'fields_disagree_relayed' ? 'fields_diff_relayed:create_' : 'fields_diff:create_') . $name, 1);
            }
        }
        if ($gate !== null) {
            $redis->hIncrBy($key, 'gate:create_' . $gate, 1);
            if ($gate === 'ok') {
                // What PHP did with the deliveries the switch would take.
                $redis->hIncrBy($key, 'gate_ok:' . ($field === 'agree' && $fieldsField !== null ? $fieldsField : $field), 1);
            }
        }
        $redis->expire($key, 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Cutover F8 relay shadow (VAAK_INBOX_ROUTE_RELAY_SHADOW, see
 * rust/vaak-worker/src/inbox_route_relay.rs): Rust refetched a relay-forwarded
 * Create from its origin before spooling it, as
 * ap_inbox_refetch_forwarded_create does here, and predicted the result for
 * that copy: forward_dropped, or log / local_observe /
 * private_firehose_skipped (a log with row fields carries the switch gate
 * verdict). The origin copy is what PHP routed too, so the row fields are
 * compared without the relayed-body allowances. unknown_* (a slow origin) and
 * unpredicted carry no prediction. A post PHP could not fetch while its host
 * circuit was open, and drops for other reasons (a blocked actor, a relay no
 * longer accepted), count as skipped. Stats: origin_agree / origin_disagree /
 * origin_skipped (each also per result), origin_fields_*, origin_gate:*.
 */
function inbox_drain_create_origin_note(PDO $db, int $id, string $rustStored, string $state, string $php, string $body): void
{
    $parts = explode(' ', $rustStored, 2);
    $rust = preg_replace('/[^a-z_]/', '', $parts[0]) ?: 'bad';
    $fields = isset($parts[1]) ? json_decode($parts[1], true) : null;
    $gate = is_array($fields) && is_string($fields['e'] ?? null)
        ? (preg_replace('/[^a-z_]/', '', $fields['e']) ?: 'bad') : null;
    $field = 'skipped';
    $fieldsField = null;
    $diff = [];
    $why = '';
    $doc = json_decode($body, true);
    $objectId = is_array($doc) ? ap_as_id($doc['object'] ?? null) : null;
    try {
        if ($rust === 'forward_dropped') {
            if ($state === 'dropped' && $php === 'forward_dropped') {
                $field = 'agree';
            } elseif ($state === 'done') {
                $field = 'disagree';
                $why = 'php_routed';
            }
        } elseif (in_array($rust, ['log', 'local_observe', 'private_firehose_skipped'], true)) {
            if ($state === 'done' && $php !== $rust) {
                $field = 'disagree';
                $why = 'result';
            } elseif ($state === 'done') {
                $st = $rust === 'private_firehose_skipped'
                    ? $db->prepare("SELECT 1 FROM events WHERE type = 'Create' AND object_id = ? AND action_taken = 'private_firehose_skipped' LIMIT 1")
                    : $db->prepare("SELECT 1 FROM events WHERE type = 'Create' AND object_id = ? LIMIT 1");
                $st->execute([(string) $objectId]);
                if (!is_string($objectId) || $objectId === '' || $st->fetchColumn() === false) {
                    $field = 'disagree';
                    $why = 'event_missing';
                } else {
                    $field = 'agree';
                    if (is_array($fields)) {
                        [$fieldsField, $diff] = inbox_drain_create_fields_compare($db, $objectId, $fields);
                    }
                }
            } elseif ($state === 'dropped' && $php === 'forward_dropped') {
                // Rust got a copy and PHP did not. An open circuit on the
                // host refuses PHP's fetch without trying; anything else is a
                // real difference in the fetch.
                $host = strtolower((string) parse_url((string) $objectId, PHP_URL_HOST));
                if ($host === '' || ap_remote_fetch_circuit_open($host) <= time()) {
                    $field = 'disagree';
                    $why = 'php_fetch';
                }
            }
        }
    } catch (Throwable $e) {
        $field = 'skipped';
    }
    if ($field === 'disagree') {
        ap_log(sprintf('route_shadow_origin_disagree id=%d rust=%s php=%s why=%s', $id, $rust, $php, $why));
    }
    if ($fieldsField === 'fields_disagree') {
        ap_log(sprintf('route_shadow_origin_fields_disagree id=%d rust=%s fields=%s%s', $id, $rust, implode(',', $diff), $gate === 'ok' ? ' gate=ok' : ''));
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $key = 'vaak:inbox_route_shadow:stats:v1';
        $redis->hIncrBy($key, 'origin_' . $field, 1);
        $redis->hIncrBy($key, 'origin_' . $field . ':create_' . $rust, 1);
        if ($fieldsField !== null) {
            $redis->hIncrBy($key, 'origin_' . $fieldsField . ':create_' . $rust, 1);
            foreach ($diff as $name) {
                $redis->hIncrBy($key, 'origin_fields_diff:create_' . $name, 1);
            }
        }
        if ($gate !== null) {
            $redis->hIncrBy($key, 'origin_gate:create_' . $gate, 1);
            if ($gate === 'ok') {
                $redis->hIncrBy($key, 'origin_gate_ok:' . ($field === 'agree' && $fieldsField !== null ? $fieldsField : $field), 1);
            }
        }
        $redis->expire($key, 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Compare the predicted events row fields (s summary hash, r in_reply_to,
 * cw spoiler hash, sen sensitive, v visibility, m media) with the stored
 * Create row. A row some other path wrote (a local "compose" row) or one an
 * Update of the post has rewritten is skipped.
 *
 * @return array{0: string, 1: list<string>} [fields_agree|fields_disagree|fields_skipped, differing names]
 */
function inbox_drain_create_fields_compare(PDO $db, string $objectId, array $want, bool $relayed = false): array
{
    $st = $db->prepare("SELECT action_taken, summary, in_reply_to, spoiler_text, sensitive, visibility, media_urls
        FROM events WHERE type = 'Create' AND object_id = ? ORDER BY id LIMIT 1");
    $st->execute([$objectId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !in_array((string) $row['action_taken'], ['log', 'local_observe'], true)) {
        return ['fields_skipped', []];
    }
    // An Update of the post rewrites the row (ap_events_refresh_create_from_update,
    // e.g. a link preview Link attachment appended to the summary); a repeat
    // delivery of the Create then sees the edited row. Nothing to compare.
    $ed = $db->prepare("SELECT 1 FROM events WHERE type = 'Update' AND object_id = ? LIMIT 1");
    $ed->execute([$objectId]);
    if ($ed->fetchColumn() !== false) {
        return ['fields_skipped', []];
    }
    $hash = static fn (?string $v): ?string => ($v === null || $v === '') ? null : substr(hash('sha256', $v), 0, 16);
    $media = trim((string) ($row['media_urls'] ?? ''));
    $sen = $row['sensitive'];
    $have = [
        's' => $hash($row['summary'] !== null ? (string) $row['summary'] : null),
        'r' => ($row['in_reply_to'] ?? '') === '' ? null : (string) $row['in_reply_to'],
        'cw' => $hash($row['spoiler_text'] !== null ? (string) $row['spoiler_text'] : null),
        'sen' => $sen === true || $sen === 1 || $sen === '1' || $sen === 't' || $sen === 'true',
        'v' => ap_normalize_visibility($row['visibility'] ?? 'public'),
        // Slice 3: Rust sends the URL list; compare decoded, not as JSON text.
        'm' => ($media === '' || $media === '[]' || $media === 'null') ? null : json_decode($media, true),
    ];
    $names = ['s' => 'summary', 'r' => 'in_reply_to', 'cw' => 'spoiler', 'sen' => 'sensitive', 'v' => 'visibility', 'm' => 'media'];
    // Relayed Creates: the origin copy's Link card appends "\n\n<url>" to
    // the stored summary. Strip one trailing bare-URL paragraph and retry.
    if ($relayed && array_key_exists('s', $want) && $want['s'] !== $have['s'] && is_string($row['summary'] ?? null)
        && preg_match('/^(.*)\n\nhttps:\/\/\S+$/su', (string) $row['summary'], $cm)) {
        $have['s'] = $hash($cm[1]);
    }
    $diff = [];
    foreach ($names as $k => $name) {
        if (array_key_exists($k, $want) && $want[$k] !== $have[$k]) {
            $diff[] = $name;
        }
    }
    return [$diff === [] ? 'fields_agree' : 'fields_disagree', $diff];
}

/**
 * Cutover F7 shadow: an Accept or Reject. Rust predicted "quote" (agrees with
 * any quote_* result), "relay_accepted|relay_rejected {relay_id}",
 * "follow_accepted|follow_rejected {owner} {followed}", "follow_accept_ack" or
 * "response_none" (none of those branches: agrees with any other result).
 * Agree on a relay or follow result also needs the row PHP wrote: that
 * ap_relays state, or that following row's follow_state. PHP outcomes from
 * before the router (a block, a drain-level drop) count as skipped.
 */
function inbox_drain_response_shadow_note(PDO $db, int $id, string $rust, string $php): void
{
    $parts = explode(' ', $rust, 3);
    $rustResult = $parts[0];
    $branch = ['relay_accepted', 'relay_rejected', 'follow_accepted', 'follow_rejected', 'follow_accept_ack'];
    $field = 'agree';
    $why = '';
    if ($php === 'blocked' || $php === 'actor_mismatch' || $php === 'forward_dropped' || $php === 'bad_json'
        || $php === 'bad_key' || str_starts_with($php, 'rejected:')) {
        $field = 'skipped';
    } elseif ($rustResult === 'quote') {
        if (!str_starts_with($php, 'quote_')) {
            $field = 'disagree';
            $why = 'result';
        }
    } elseif ($rustResult === 'response_none') {
        if (str_starts_with($php, 'quote_') || in_array($php, $branch, true)) {
            $field = 'disagree';
            $why = 'result';
        }
    } elseif ($php !== $rustResult) {
        $field = 'disagree';
        $why = 'result';
    } else {
        try {
            if (str_starts_with($rustResult, 'relay_')) {
                $st = $db->prepare('SELECT state FROM ap_relays WHERE id = ?');
                $st->execute([(int) ($parts[1] ?? 0)]);
                $want = $rustResult === 'relay_accepted' ? 'accepted' : 'rejected';
                if ($st->fetchColumn() !== $want) {
                    $field = 'disagree';
                    $why = 'relay_state';
                }
            } elseif ($rustResult !== 'follow_accept_ack') {
                $st = $db->prepare('SELECT follow_state FROM following WHERE owner_actor_id = ? AND actor_id = ? LIMIT 1');
                $st->execute([(string) ($parts[1] ?? ''), (string) ($parts[2] ?? '')]);
                $want = $rustResult === 'follow_accepted' ? 'accepted' : 'rejected';
                if ($st->fetchColumn() !== $want) {
                    $field = 'disagree';
                    $why = 'following_state';
                }
            }
        } catch (Throwable $e) {
            $field = 'skipped';
        }
    }
    if ($field === 'disagree') {
        ap_log(sprintf('route_shadow_disagree id=%d rust=%s php=%s why=%s', $id, $rustResult, $php, $why));
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client() : null;
    if (!$redis) {
        return;
    }
    try {
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field, 1);
        $redis->hIncrBy('vaak:inbox_route_shadow:stats:v1', $field . ':' . $rustResult, 1);
        $redis->expire('vaak:inbox_route_shadow:stats:v1', 14 * 86400);
    } catch (Throwable $e) {
        // Shadow stats only.
    }
}

/**
 * Legacy F5/F5b/F6: old Rust workers left direct push jobs
 * on vaak:queue:inbox_webpush (rust/vaak-worker/src/inbox_route_like.rs). Same
 * call ap_local_observe makes after storing the mention row.
 */
function inbox_drain_webpush_job(PDO $db, string $raw): void
{
    $job = json_decode($raw, true);
    if (!is_array($job)) {
        return;
    }
    $type = (string) ($job['type'] ?? '');
    if ($type === 'wake') return; // Current Rust. Below handles legacy Redis jobs during rollout.
    $actor = (string) ($job['actor'] ?? '');
    $objectId = (string) ($job['object_id'] ?? '');
    $owner = (int) ($job['owner_user_id'] ?? 0);
    if ($type === 'follow') {
        // Cutover F6: the Follow branch's push, with the events row Rust wrote.
        $eventId = (int) ($job['event_id'] ?? 0);
        if ($actor === '' || $eventId < 1 || $owner < 1) {
            return;
        }
        try {
            require_once dirname(__DIR__) . '/ap-webpush.php';
            if (!function_exists('ap_masto_notification_id_for_follow_event')) {
                require_once dirname(__DIR__) . '/ap-r2.php';
                require_once dirname(__DIR__) . '/ap-masto-entities.php';
            }
            $nid = function_exists('ap_masto_notification_id_for_follow_event')
                ? ap_masto_notification_id_for_follow_event($eventId, isset($job['created_at']) ? (string) $job['created_at'] : null)
                : null;
            ap_webpush_notify_event('follow', $actor, $nid, null, $owner);
        } catch (Throwable $e) {
            error_log('[ap-webpush] rust follow hook: ' . $e->getMessage());
        }
        return;
    }
    if (!in_array($type, ['favourite', 'reblog'], true) || $actor === '' || $objectId === '' || $owner < 1) {
        return;
    }
    try {
        require_once dirname(__DIR__) . '/ap-webpush.php';
        if (!function_exists('ap_masto_notification_id_for_mention')) {
            require_once dirname(__DIR__) . '/ap-r2.php';
            require_once dirname(__DIR__) . '/ap-masto-entities.php';
        }
        $nid = null;
        $st = $db->prepare('SELECT id, created_at FROM mentions WHERE owner_user_id = ? AND object_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$owner, $objectId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && function_exists('ap_masto_notification_id_for_mention')) {
            $nid = ap_masto_notification_id_for_mention((int) $row['id'], isset($row['created_at']) ? (string) $row['created_at'] : null);
        }
        ap_webpush_notify_event($type, $actor, $nid, null, $owner);
    } catch (Throwable $e) {
        error_log('[ap-webpush] rust like/boost hook: ' . $e->getMessage());
    }
}

/**
 * Create switch step 1: a public Create Rust stored itself
 * (rust/vaak-worker/src/inbox_route_create.rs) leaves the search index and
 * the quote targets to PHP, as ap_metrics_record does them after its insert.
 */
function inbox_drain_create_post_job(PDO $db, string $raw): void
{
    $job = json_decode($raw, true);
    $eventId = is_array($job) ? (int) ($job['event_id'] ?? 0) : 0;
    if ($eventId < 1) {
        return;
    }
    try {
        $st = $db->prepare("SELECT id, type, action_taken, summary, spoiler_text, object_id, created_at FROM events WHERE id = ? AND type = 'Create'");
        $st->execute([$eventId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        if (!function_exists('ap_search_fts_index_event_row') && is_file(dirname(__DIR__) . '/ap-search-fts.php')) {
            require_once dirname(__DIR__) . '/ap-search-fts.php';
        }
        if (function_exists('ap_search_fts_index_event_row')) {
            ap_search_fts_index_event_row($row);
        }
        ap_events_store_quote_targets($eventId, 'Create', (string) ($row['object_id'] ?? ''), $row['summary'] !== null ? (string) $row['summary'] : null);
    } catch (Throwable $e) {
        error_log('[ap-inbox] rust create post job: ' . $e->getMessage());
    }
}

/** Send the queued Web Push and Create jobs (at most $max of each per call). */
function inbox_drain_webpush_jobs($queue, PDO $db, int $max = 20): void
{
    if (!$queue) {
        return;
    }
    foreach (['vaak:queue:inbox_webpush' => 'inbox_drain_webpush_job', 'vaak:queue:inbox_create_post' => 'inbox_drain_create_post_job'] as $list => $run) {
        for ($i = 0; $i < $max; $i++) {
            try {
                $raw = $queue->rPop($list);
            } catch (Throwable $e) {
                return;
            }
            if (!is_string($raw) || $raw === '') {
                break;
            }
            $run($db, $raw);
        }
    }
}

$poolConf = getenv('VAAK_FPM_POOL_CONF') ?: '/etc/php/8.3/fpm/pool.d/www.conf';
inbox_drain_load_pool_env($poolConf);

define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-worker-lock.php';

// Hard wall-clock cap. The loop exits on its own at the budget, but on
// 2026-11-18 a dead Redis socket left one run polling for 18 hours while
// 21k deliveries waited. The alarm ends the process so systemd restarts it.
// A row caught mid-process goes back to pending after 10 minutes.
if (!$once) {
    $hardCap = ap_worker_cli_seconds_from_env('VAAK_INBOX_DRAIN_MAX_SECONDS', $budget + 300, $budget + 60, 86400);
    ap_worker_cli_max_runtime($hardCap, 'inbox-spool-drain');
}

$db = ap_db();
if (ap_db_driver($db) !== 'pgsql') {
    fwrite(STDERR, "inbox-spool-drain: needs PostgreSQL (AP_DB_DSN)\n");
    exit(2);
}

require_once dirname(__DIR__) . '/ap-inbox-retention.php';
[$claim, $finish, $retry] = ap_inbox_drain_statements($db);

$deadline = time() + $budget;
$lastHousekeeping = 0;
$done = 0;
$queue = function_exists('ap_redis_client') ? ap_redis_client('queue') : null;

while (time() < $deadline) {
    $housekeeping = time() - $lastHousekeeping >= 60;
    if ($housekeeping) {
        $lastHousekeeping = time();
        ap_block_list_cached(true);
        ap_inbox_retention_tick($db);
    }
    inbox_drain_webpush_jobs($queue, $db);
    ap_inbox_push_tick($db, $once);
    $claim->execute();
    $row = $claim->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        if ($once) {
            break;
        }
        try {
            if ($queue) {
                // A push job wakes the loop too; send it right away.
                $woke = $queue->brPop(['vaak:queue:inbox_spool', 'vaak:queue:inbox_webpush', 'vaak:queue:inbox_create_post'], 5);
                if (is_array($woke) && ($woke[0] ?? '') === 'vaak:queue:inbox_webpush' && is_string($woke[1] ?? null)) {
                    inbox_drain_webpush_job($db, $woke[1]);
                } elseif (is_array($woke) && ($woke[0] ?? '') === 'vaak:queue:inbox_create_post' && is_string($woke[1] ?? null)) {
                    inbox_drain_create_post_job($db, $woke[1]);
                }
            } else {
                sleep(2);
            }
        } catch (Throwable $e) {
            $queue = null;
            sleep(2);
        }
        continue;
    }
    $id = (int) $row['id'];
    try {
        $out = (new ApInboxEffects($db, $row))->run(
            static fn () => ap_inbox_spool_process($row, new ApInboxFollowProgress($db, $row))
        );
        $finish->execute([$out['state'], $out['result'], $id, $row['attempts'], $row['claimed_at']]);
        if (!$finish->rowCount()) continue;
        $done++;
        $shadowType = strtolower((string) $row['activity_type']);
        if (in_array($shadowType, ['delete', 'tombstone'], true)) {
            $rust = inbox_drain_route_shadow_result($db, $id);
            if ($rust !== null) {
                inbox_drain_route_shadow_note($id, $rust, (string) $out['result']);
            }
        } elseif (in_array($shadowType, ['like', 'emojireact', 'announce'], true)) {
            $rust = inbox_drain_route_shadow_result($db, $id);
            if ($rust !== null) {
                inbox_drain_interaction_shadow_note($db, $id, $rust, (string) $out['result'], (string) $row['body']);
            }
        } elseif ($shadowType === 'follow') {
            $rust = inbox_drain_route_shadow_result($db, $id);
            if ($rust !== null) {
                inbox_drain_follow_shadow_note($db, $id, $rust, (string) $out['result'], (string) $row['body']);
            }
        } elseif ($shadowType === 'create') {
            $rust = inbox_drain_route_shadow_result($db, $id);
            if ($rust !== null) {
                inbox_drain_create_shadow_note($db, $id, $rust, (string) $out['state'], (string) $out['result'], (string) $row['body'], (string) ($row['key_id'] ?? ''));
            }
        } elseif ($shadowType === 'accept' || $shadowType === 'reject') {
            $rust = inbox_drain_route_shadow_result($db, $id);
            if ($rust !== null) {
                inbox_drain_response_shadow_note($db, $id, $rust, (string) $out['result']);
            }
        }
    } catch (Throwable $e) {
        $attempts = (int) $row['attempts'];
        $state = $attempts >= 5 ? 'failed' : 'pending';
        $message = substr(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 200);
        $retry->execute([$state, 'error: ' . $message, min(3600, 30 * $attempts * $attempts), $state, $id, $attempts, $row['claimed_at']]);
        if (!$retry->rowCount()) continue;
        ap_log(sprintf('spool_error id=%d attempt=%d state=%s msg=%s', $id, $attempts, $state, $message));
    }
}

if ($once) {
    echo "inbox-spool-drain: processed {$done}\n";
}
