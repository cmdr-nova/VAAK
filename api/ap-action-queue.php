<?php
declare(strict_types=1);

require_once __DIR__ . '/ap-signals.php';

/** Durable desired-state queue for account-scoped reversible interactions. */
function ap_action_queue_make_tid(int $rowId): string
{
    $alphabet = '234567abcdefghijklmnopqrstuvwxyz';
    $micros = (int) floor(microtime(true) * 1000000);
    $value = ($micros * 1024) + ($rowId & 1023);
    $tid = '';
    for ($i = 0; $i < 13; $i++) {
        $tid = $alphabet[$value % 32] . $tid;
        $value = intdiv($value, 32);
    }
    return $tid;
}

function ap_action_queue_enqueue(
    int $ownerUserId,
    string $platform,
    string $kind,
    string $targetKey,
    bool $desired,
    array $payload,
    array $receipt = [],
    int $raceRetry = 1
): array {
    if ($ownerUserId < 1 || !in_array($platform, ['fedi', 'bsky'], true)
        || !in_array($kind, ['like', 'boost', 'bookmark', 'follow', 'bite'], true)
        || ($kind === 'bite' && $platform !== 'fedi')
        || $targetKey === '' || strlen($targetKey) > 2048) {
        return ['ok' => false, 'error' => 'Invalid queued action.'];
    }
    $now = gmdate('c');
    $db = ap_db();
    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $receiptJson = $receipt ? json_encode($receipt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    if (!is_string($payloadJson) || strlen($payloadJson) > 12000) {
        return ['ok' => false, 'error' => 'Action details are too large.'];
    }
    try {
        $db->beginTransaction();
        $selectSql = 'SELECT * FROM ap_action_queue WHERE owner_user_id = ? AND platform = ? AND action_kind = ? AND target_key = ?';
        if (ap_db_driver($db) === 'pgsql') $selectSql .= ' FOR UPDATE';
        $st = $db->prepare($selectSql);
        $st->execute([$ownerUserId, $platform, $kind, $targetKey]);
        $old = $st->fetch();
        if (is_array($old)) {
            if ($platform === 'bsky' && in_array($kind, ['like', 'boost', 'follow'], true)) {
                $oldPayload = json_decode((string) ($old['payload_json'] ?? '{}'), true) ?: [];
                $payload['record_key'] = (string) ($oldPayload['record_key'] ?? ap_action_queue_make_tid((int) $old['id']));
                $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $oldStatus = (string) ($old['status'] ?? '');
            $sameDesiredInFlight = (int) $old['desired_state'] === (int) $desired
                && in_array($oldStatus, ['pending', 'processing'], true);
            $sameConfirmed = $old['confirmed_state'] !== null
                && (int) $old['confirmed_state'] === (int) $desired
                && in_array($oldStatus, ['succeeded', 'pending'], true);
            // A like that changes its reaction emoji is new work, not a repeat.
            $emojiChanged = false;
            if ($platform === 'fedi' && $kind === 'like' && $desired) {
                $oldPayload = json_decode((string) ($old['payload_json'] ?? '{}'), true) ?: [];
                $emojiChanged = (string) ($oldPayload['emoji'] ?? '') !== (string) ($payload['emoji'] ?? '');
            }
            if (!$emojiChanged && ($sameDesiredInFlight || ($sameConfirmed && (int) $old['desired_state'] === (int) $desired))) {
                $db->commit();
                return ['ok' => true, 'id' => (int) $old['id'], 'revision' => (int) $old['revision'],
                    'status' => (string) $old['status'], 'coalesced' => true,
                    'confirmed_state' => (int) $old['confirmed_state'], 'receipt' => json_decode((string) ($old['receipt_json'] ?? '{}'), true) ?: []];
            }
            $newReceipt = $receiptJson !== null ? $receiptJson : ($old['receipt_json'] ?? null);
            $u = $db->prepare("UPDATE ap_action_queue SET desired_state = ?, revision = revision + 1,
                payload_json = ?, receipt_json = ?, status = 'pending', attempts = 0,
                next_attempt_at = ?, claimed_at = NULL, last_error = NULL, last_error_host = NULL,
                last_error_code = NULL, result_json = NULL, updated_at = ? WHERE id = ?");
            $u->execute([(int) $desired, $payloadJson, $newReceipt, $now, $now, (int) $old['id']]);
            $id = (int) $old['id'];
            $revision = (int) $old['revision'] + 1;
            $status = 'pending';
        } else {
            $ins = $db->prepare("INSERT INTO ap_action_queue
                (owner_user_id, platform, action_kind, target_key, desired_state, confirmed_state, revision,
                 payload_json, status, attempts, max_attempts, next_attempt_at, claimed_at, last_error,
                 last_error_host, last_error_code, result_json, receipt_json, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, NULL, 1, ?, 'pending', 0, 12, ?, NULL, NULL, NULL, NULL, NULL, ?, ?, ?)");
            $ins->execute([$ownerUserId, $platform, $kind, $targetKey, (int) $desired, $payloadJson, $now, $receiptJson, $now, $now]);
            $id = ap_db_last_insert_id('ap_action_queue', 'id', $db);
            if ($platform === 'bsky' && in_array($kind, ['like', 'boost', 'follow'], true)) {
                $payload['record_key'] = ap_action_queue_make_tid($id);
                $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $db->prepare('UPDATE ap_action_queue SET payload_json = ? WHERE id = ?')->execute([$payloadJson, $id]);
            }
            $revision = 1;
            $status = 'pending';
        }
        $db->commit();
        if (function_exists('ap_redis_queue_push')) {
            ap_redis_queue_push('actions', $id);
        }
        if ($kind === 'follow' && function_exists('ap_masto_suggestions_cache_clear')) {
            // Queued follows are excluded from suggestions right away.
            ap_masto_suggestions_cache_clear($ownerUserId);
        }
        if ($kind !== 'bite') {
            // Bite rows are one-shot (nonce target keys), not ranking signals.
            ap_signal_record($ownerUserId, $platform, $kind, $targetKey, $desired, $payload);
        }
        return ['ok' => true, 'id' => $id, 'revision' => $revision, 'status' => $status, 'coalesced' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($raceRetry > 0 && ($e instanceof PDOException)
            && (in_array((string) $e->getCode(), ['23000', '23505'], true) || str_contains(strtolower($e->getMessage()), 'unique constraint'))) {
            return ap_action_queue_enqueue($ownerUserId, $platform, $kind, $targetKey, $desired, $payload, $receipt, $raceRetry - 1);
        }
        error_log('[ap-action-queue] enqueue: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not save action to the queue.'];
    }
}

function ap_action_queue_status(int $ownerUserId, int $id): ?array
{
    if ($ownerUserId < 1 || $id < 1) return null;
    try {
        $st = ap_db()->prepare('SELECT id, platform, action_kind, target_key, desired_state, confirmed_state, revision, status, last_error, last_error_host, last_error_code, updated_at FROM ap_action_queue WHERE id = ? AND owner_user_id = ?');
        $st->execute([$id, $ownerUserId]);
        $row = $st->fetch();
        if (!is_array($row)) return null;
        if ((string) ($row['status'] ?? '') === 'failed') {
            $row['last_error'] = 'The action could not be completed after retries. Check the connected account and try again.';
        } else {
            $row['last_error'] = null;
        }
        return $row;
    } catch (Throwable $e) {
        return null;
    }
}

/** Bind worker execution to the row owner; never use the legacy default actor. */
function ap_action_queue_bind_owner(int $ownerUserId): bool
{
    if (!function_exists('ap_actor_key_paths')) {
        if (!defined('AP_INBOX_LIB_ONLY')) define('AP_INBOX_LIB_ONLY', true);
        require_once __DIR__ . '/ap-inbox.php';
    }
    $st = ap_db()->prepare('SELECT * FROM ap_users WHERE id = ? AND disabled_at IS NULL LIMIT 1');
    $st->execute([$ownerUserId]);
    $user = $st->fetch();
    if (!is_array($user) || empty($user['actor_key'])) return false;
    $GLOBALS['vaak_owner_id'] = $ownerUserId;
    $GLOBALS['vaak_user'] = $user;
    $GLOBALS['vaak_actor_key'] = (string) $user['actor_key'];
    $GLOBALS['vaak_actor_id'] = (string) ($user['actor_id'] ?? '');
    ap_request_actor_set((string) $user['actor_key']);
    return true;
}

/**
 * Other copy of one post: the fediverse Note and its Bluesky record, linked in
 * bsky_post_links by the record's fediverseId (Wafrn and other dual
 * publishers). An at:// key returns the fediverse id; an https key returns
 * the at:// URI. Cache only, never fetches.
 *
 * @return list<string>
 */
function ap_interaction_twin_keys(string $key): array
{
    $key = rtrim(trim($key), '/');
    if (str_starts_with($key, 'bsky:at://')) {
        $key = substr($key, 5);
    }
    $key = preg_replace('/#announce-\d+$/', '', $key) ?? $key;
    if ($key === '' || str_starts_with($key, 'https://bsky.app/')) {
        return [];
    }
    if (!function_exists('ap_bsky_post_link_by_uri')) {
        require_once __DIR__ . '/ap-bsky.php';
    }
    $out = [];
    try {
        if (str_starts_with($key, 'at://')) {
            $link = ap_bsky_post_link_by_uri($key);
            $fedi = rtrim(trim((string) ($link['fediverse_id'] ?? '')), '/');
            if (str_starts_with($fedi, 'https://')) {
                $out[] = $fedi;
            }
        } elseif (str_starts_with($key, 'https://')) {
            $tries = [$key];
            if (!function_exists('ap_wafrn_post_identity') && is_file(__DIR__ . '/ap-wafrn-crosspost.php')) {
                require_once __DIR__ . '/ap-wafrn-crosspost.php';
            }
            if (function_exists('ap_wafrn_post_identity')) {
                $canon = ap_wafrn_post_identity($key);
                if ($canon !== '' && $canon !== $key) {
                    $tries[] = $canon;
                }
            }
            foreach ($tries as $try) {
                $link = ap_bsky_post_link_by_fedi($try);
                $uri = trim((string) ($link['bsky_uri'] ?? ''));
                if (str_starts_with($uri, 'at://')) {
                    $out[] = $uri;
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    return array_values(array_unique($out));
}

/**
 * Undoing a like, boost or bookmark on one copy of a post also undoes it on
 * the other copy, because both cards show the shared state. Only touches a
 * twin this account actually has the action on.
 *
 * @param string $kind like|boost|bookmark
 * @param string $key  the acted copy's object id or at:// URI
 * @return list<string> twin keys (for the client's live sync)
 */
function ap_interaction_twin_undo(int $ownerUserId, string $kind, string $key): array
{
    $twins = ap_interaction_twin_keys($key);
    if ($ownerUserId < 1 || $twins === []) {
        return $twins;
    }
    try {
        $db = ap_db();
        foreach ($twins as $twin) {
            $variants = [$twin, $twin . '/'];
            if (str_starts_with($twin, 'at://')) {
                $hash = 'bsky:' . substr(hash('sha256', $twin), 0, 32);
                $https = function_exists('ap_bsky_https_url_from_at_uri') ? ap_bsky_https_url_from_at_uri($twin, null) : null;
                if (is_string($https) && $https !== '') {
                    $variants[] = $https;
                }
                $ph = implode(',', array_fill(0, count($variants), '?'));
                if ($kind === 'like') {
                    $st = $db->prepare("SELECT status_id, object_id FROM masto_favourites WHERE owner_user_id = ? AND (status_id = ? OR object_id IN ($ph)) LIMIT 1");
                    $st->execute(array_merge([$ownerUserId, $hash], $variants));
                    $row = $st->fetch();
                    if (!is_array($row)) continue;
                    ap_action_queue_enqueue($ownerUserId, 'bsky', 'like', $twin, false, [
                        'uri' => $twin, 'cid' => '', 'record_uri' => '',
                        'status_id' => (string) $row['status_id'], 'object_id' => (string) $row['object_id'],
                    ]);
                    // The Bluesky worker only clears the local row when it knows the record.
                    ap_masto_favourite_remove((string) $row['status_id'], $ownerUserId, (string) $row['object_id']);
                } elseif ($kind === 'bookmark') {
                    $st = $db->prepare("SELECT status_id, object_id FROM masto_bookmarks WHERE owner_user_id = ? AND (status_id = ? OR object_id IN ($ph)) LIMIT 1");
                    $st->execute(array_merge([$ownerUserId, $hash], $variants));
                    $row = $st->fetch();
                    if (!is_array($row)) continue;
                    ap_action_queue_enqueue($ownerUserId, 'bsky', 'bookmark', $twin, false, [
                        'uri' => $twin, 'status_id' => (string) $row['status_id'], 'object_id' => (string) $row['object_id'],
                    ]);
                    ap_masto_bookmark_remove((string) $row['status_id'], $ownerUserId, (string) $row['object_id']);
                }
                // Boosts: a fediverse unboost already undoes the Bluesky twin
                // (ap_masto_reblog_perform -> ap_bsky_unrepost_object).
                continue;
            }
            $ph = implode(',', array_fill(0, count($variants), '?'));
            if ($kind === 'like') {
                $st = $db->prepare("SELECT status_id, object_id, target_actor FROM masto_favourites WHERE owner_user_id = ? AND object_id IN ($ph) LIMIT 1");
                $st->execute(array_merge([$ownerUserId], $variants));
                $row = $st->fetch();
                if (!is_array($row) || !preg_match('/^\d+$/', (string) $row['status_id'])) continue;
                // The fediverse worker removes the row and sends Undo(Like).
                ap_action_queue_enqueue($ownerUserId, 'fedi', 'like', (string) $row['object_id'], false, [
                    'status_id' => (string) $row['status_id'], 'object_id' => (string) $row['object_id'],
                    'target_actor' => (string) ($row['target_actor'] ?? ''),
                ]);
            } elseif ($kind === 'bookmark') {
                $st = $db->prepare("SELECT status_id, object_id FROM masto_bookmarks WHERE owner_user_id = ? AND object_id IN ($ph) LIMIT 1");
                $st->execute(array_merge([$ownerUserId], $variants));
                $row = $st->fetch();
                if (!is_array($row)) continue;
                ap_masto_bookmark_remove((string) $row['status_id'], $ownerUserId, (string) $row['object_id']);
            } elseif ($kind === 'boost') {
                $st = $db->prepare("SELECT status_id, object_id FROM masto_reblogs WHERE owner_user_id = ? AND object_id IN ($ph) LIMIT 1");
                $st->execute(array_merge([$ownerUserId], $variants));
                $row = $st->fetch();
                if (!is_array($row) || !preg_match('/^\d+$/', (string) $row['status_id'])) continue;
                ap_action_queue_enqueue($ownerUserId, 'fedi', 'boost', (string) $row['object_id'], false, [
                    'status_id' => (int) $row['status_id'], 'object_id' => (string) $row['object_id'],
                ]);
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-action-queue] twin undo: ' . $e->getMessage());
    }
    return $twins;
}
