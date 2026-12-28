<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Keep revision reconciliation, network effects and cache invalidation CLI-only.
/** @return array{host:?string,code:?int} */
function ap_action_queue_error_context(array $row, array $payload, string $error): array
{
    $host = null;
    foreach ([(string) ($payload['uri'] ?? ''), (string) ($payload['object_id'] ?? ''), (string) ($row['target_key'] ?? '')] as $candidate) {
        $parsed = parse_url($candidate, PHP_URL_HOST);
        if (is_string($parsed) && $parsed !== '') {
            $host = strtolower($parsed);
            break;
        }
    }
    $code = null;
    if (preg_match('~\b(?:http|status|code)[ _:=/-]*([45]\d{2})\b~i', $error, $m)) {
        $code = (int) $m[1];
    }
    return ['host' => $host, 'code' => $code];
}

function ap_action_queue_backoff(int $attempt): int
{
    return min(3600, 15 * (2 ** max(0, min(8, $attempt - 1))));
}

function ap_action_queue_remote_state_already_applied(string $error, bool $desired): bool
{
    $e = strtolower($error);
    return $desired
        ? (str_contains($e, 'already exists') || str_contains($e, 'already bookmarked') || str_contains($e, 'duplicate'))
        : (str_contains($e, 'not found') || str_contains($e, 'does not exist') || str_contains($e, 'already removed'));
}

function ap_action_queue_clear_caches(int $ownerUserId, string $platform): void
{
    if (function_exists('ap_masto_suggestions_cache_clear')) {
        ap_masto_suggestions_cache_clear($ownerUserId);
    }
    if ($platform === 'bsky' && function_exists('ap_bsky_tl_cache_clear_owner')) {
        ap_bsky_tl_cache_clear_owner($ownerUserId);
    }
    // Mirror the admin's short-lived ranked timeline cache location without
    // loading the web controller in the CLI worker.
    foreach (['/var/lib/mkultra/ap/admin-tl-cache', sys_get_temp_dir()] as $dir) {
        if (!is_dir($dir) || !is_writable($dir)) continue;
        foreach (glob(rtrim($dir, '/') . '/tl_*.json') ?: [] as $path) {
            if (is_file($path) && is_writable($path)) @unlink($path);
        }
        if ($dir === '/var/lib/mkultra/ap/admin-tl-cache') break;
    }
}

/** Worker-safe equivalent of the admin UI's own-actor URL test. */
function ap_action_queue_is_own_object(string $objectId): bool
{
    $objectId = rtrim(trim($objectId), '/');
    $actorId = rtrim(ap_local_actor_id(), '/');
    return $objectId !== '' && $actorId !== ''
        && ($objectId === $actorId || str_starts_with($objectId, $actorId . '/'));
}

// Claude: the local graph change already committed. Never call a helper that
// deletes follows here. Recheck the lease and any refollow after actor lookup.
function ap_action_moderation_undo(array $row, array $payload): array
{
    if (!function_exists('ap_identity_for_local_actor')) require_once __DIR__ . '/ap-inbox.php';
    $local = ap_local_actor_id();
    $target = $row['target_key'];
    if ($payload['moderation_undo'] !== $local || !str_starts_with($target, 'https://')
        || str_starts_with($target, 'https://mkultra.monster/users/')) {
        return ['ok'=>false,'error'=>'Invalid moderation Undo identity.'];
    }
    $live = ap_db()->prepare("SELECT 1 FROM ap_action_queue q JOIN ap_users u ON u.id=q.owner_user_id
        WHERE q.id=? AND q.revision=? AND q.status='processing' AND q.claimed_at=?
        AND u.actor_id=? AND u.disabled_at IS NULL AND NOT EXISTS (
            SELECT 1 FROM following WHERE owner_actor_id=? AND actor_id IN (?,?))");
    $eligible = static function () use ($live,$row,$local,$target): bool {
        $live->execute([$row['id'],$row['revision'],$row['claimed_at'],$local,$local,$target,$target.'/']);
        return (bool)$live->fetchColumn();
    };
    if (!$eligible()) return ['ok'=>true];
    $ident = ap_identity_for_local_actor($local);
    if (($ident['id'] ?? null) !== $local) return ['ok'=>false,'error'=>'Undo signer unavailable.'];
    $doc = ap_fetch_actor_doc($target);
    if (!is_array($doc) || rtrim((string)($doc['id'] ?? ''),'/') !== $target) {
        return ['ok'=>false,'error'=>'Undo actor unavailable.'];
    }
    $inbox = ap_resolve_personal_inbox_from_actor_doc($doc) ?: ap_resolve_inbox_from_actor_doc($doc);
    if (!$inbox || !str_starts_with($inbox,'https://')) return ['ok'=>false,'error'=>'Undo inbox unavailable.'];
    $suffix = 'moderation-' . (int)$row['id'] . '-' . (int)$row['revision'];
    $follow = (string)($payload['follow_id'] ?? '');
    if (!str_starts_with($follow,$local.'/follows/')) $follow = $local.'/follows/'.$suffix;
    $undo = [
        '@context'=>'https://www.w3.org/ns/activitystreams', 'type'=>'Undo',
        'id'=>$local.'/undos/'.$suffix, 'actor'=>$local, 'to'=>[$target],
        'object'=>['type'=>'Follow','id'=>$follow,'actor'=>$local,'object'=>$target],
    ];
    if (!$eligible()) return ['ok'=>true];
    return ap_deliver_signed_json($inbox,$undo,$ident['key_id'],$ident['priv'],5.0)
        ? ['ok'=>true] : ['ok'=>false,'error'=>'Moderation Undo delivery failed.'];
}

/** @return array{ok:bool,error?:string,receipt?:array} */
function ap_action_queue_execute(array $row, array $payload, array $receipt): array
{
    $owner = (int) ($row['owner_user_id'] ?? 0);
    if (!ap_action_queue_bind_owner($owner)) return ['ok' => false, 'error' => 'Action account is unavailable.'];
    $platform = (string) $row['platform'];
    $kind = (string) $row['action_kind'];
    $want = !empty($row['desired_state']);
    $target = (string) $row['target_key'];

    try {
        if ($platform === 'fedi' && $kind === 'follow' && !$want && isset($payload['moderation_undo'])) {
            return ap_action_moderation_undo($row, $payload);
        }
        if ($platform === 'bsky') {
            require_once __DIR__ . '/ap-bsky.php';
            if ($kind === 'like' || $kind === 'boost') {
                $collection = $kind === 'like' ? 'app.bsky.feed.like' : 'app.bsky.feed.repost';
                $recordUri = trim((string) ($receipt['record_uri'] ?? $payload['record_uri'] ?? ''));
                if ($want) {
                    $rkey = (string) ($payload['record_key'] ?? '');
                    if (!preg_match('/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/', $rkey)) {
                        return ['ok' => false, 'error' => 'Missing valid Bluesky record key for retry.'];
                    }
                    $session = ap_bsky_session_row($owner);
                    if (is_array($session) && !empty($session['did'])) {
                        $receipt = ['record_uri' => 'at://' . (string) $session['did'] . '/' . $collection . '/' . $rkey, 'collection' => $collection];
                    }
                    $res = $kind === 'like'
                        ? ap_bsky_create_like($owner, ['uri' => (string) ($payload['uri'] ?? $target), 'cid' => (string) ($payload['cid'] ?? '')], $rkey)
                        : ap_bsky_create_repost($owner, ['uri' => (string) ($payload['uri'] ?? $target), 'cid' => (string) ($payload['cid'] ?? '')], $rkey);
                    if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Bluesky action failed.'), 'receipt' => $receipt];
                    if ($kind === 'like' && function_exists('ap_masto_favourite_add')) {
                        $likeSid = (string) ($payload['status_id'] ?? '');
                        $likeOid = (string) ($payload['object_id'] ?? $payload['uri'] ?? $target);
                        if ($likeSid === '' && $likeOid !== '' && function_exists('ap_masto_canonical_interaction_keys')) {
                            $likeKeys = ap_masto_canonical_interaction_keys('', $likeOid);
                            $likeSid = $likeKeys['status_id'];
                            $likeOid = $likeKeys['object_id'];
                        }
                        if ($likeSid !== '') {
                            ap_masto_favourite_add($likeSid, $likeOid !== '' ? $likeOid : $likeSid, null, null, $owner);
                        }
                        if (function_exists('ap_bsky_favourite_cache_clear')) {
                            ap_bsky_favourite_cache_clear($owner, (string) ($payload['uri'] ?? $target));
                        }
                    }
                    if ($kind === 'boost') {
                        ap_bsky_own_repost_profile_sync($owner, (string) ($payload['uri'] ?? $target), true);
                    }
                    return ['ok' => true, 'receipt' => ['record_uri' => (string) ($res['uri'] ?? $receipt['record_uri'] ?? ''), 'collection' => $collection]];
                }
                if ($recordUri === '' && $kind === 'boost') {
                    $res = ap_bsky_unrepost_object($owner, (string) ($payload['uri'] ?? $target));
                    if (!empty($res['ok']) && function_exists('ap_masto_reblog_remove_by_object_id')) {
                        ap_masto_reblog_remove_by_object_id((string) ($payload['object_id'] ?? $target), $owner);
                    }
                    if (!empty($res['ok'])) {
                        ap_bsky_own_repost_profile_sync($owner, (string) ($payload['uri'] ?? $target), false);
                    }
                    return !empty($res['ok']) ? ['ok' => true, 'receipt' => []]
                        : ['ok' => false, 'error' => (string) ($res['error'] ?? 'Bluesky repost removal failed.')];
                }
                if ($recordUri === '') return ['ok' => true, 'receipt' => []];
                $res = ap_bsky_delete_record_uri($owner, $recordUri);
                $err = (string) ($res['error'] ?? 'Bluesky undo failed.');
                $alreadyGone = ap_action_queue_remote_state_already_applied($err, false);
                if ((!empty($res['ok']) || $alreadyGone) && $kind === 'boost' && function_exists('ap_masto_reblog_remove_by_object_id')) {
                    ap_masto_reblog_remove_by_object_id((string) ($payload['object_id'] ?? $target), $owner);
                    ap_bsky_own_repost_profile_sync($owner, (string) ($payload['uri'] ?? $target), false);
                }
                if ((!empty($res['ok']) || $alreadyGone) && $kind === 'like' && function_exists('ap_masto_favourite_remove')) {
                    $unlikeSid = (string) ($payload['status_id'] ?? '');
                    $unlikeOid = (string) ($payload['object_id'] ?? $payload['uri'] ?? $target);
                    ap_masto_favourite_remove($unlikeSid, $owner, $unlikeOid !== '' ? $unlikeOid : null);
                    if (function_exists('ap_bsky_favourite_cache_clear')) {
                        ap_bsky_favourite_cache_clear($owner, (string) ($payload['uri'] ?? $target));
                    }
                }
                return !empty($res['ok']) || $alreadyGone
                    ? ['ok' => true, 'receipt' => []] : ['ok' => false, 'error' => $err];
            }
            if ($kind === 'bookmark') {
                $res = $want
                    ? ap_bsky_create_bookmark($owner, ['uri' => (string) ($payload['uri'] ?? $target), 'cid' => (string) ($payload['cid'] ?? '')])
                    : ap_bsky_delete_bookmark($owner, $target);
                if (empty($res['ok'])) {
                    $err = (string) ($res['error'] ?? 'Bluesky bookmark failed.');
                    if (ap_action_queue_remote_state_already_applied($err, $want)) $res['ok'] = true;
                    if (empty($res['ok'])) return ['ok' => false, 'error' => $err];
                }
                if (function_exists('ap_bsky_tl_cache_clear_owner')) ap_bsky_tl_cache_clear_owner($owner);
                $statusId = (string) ($payload['status_id'] ?? '');
                $bmOid = (string) ($payload['object_id'] ?? $target);
                if ($statusId === '' && $bmOid !== '' && function_exists('ap_masto_canonical_interaction_keys')) {
                    $bmKeys = ap_masto_canonical_interaction_keys('', $bmOid);
                    $statusId = $bmKeys['status_id'];
                    $bmOid = $bmKeys['object_id'];
                }
                if ($statusId !== '' || $bmOid !== '') {
                    if ($want) ap_masto_bookmark_add($statusId !== '' ? $statusId : $bmOid, $bmOid !== '' ? $bmOid : $statusId, $owner);
                    else ap_masto_bookmark_remove($statusId, $owner, $bmOid !== '' ? $bmOid : null);
                }
                return ['ok' => true, 'receipt' => []];
            }
            if ($kind === 'follow') {
                $res = $want ? ap_bsky_follow_actor($owner, $target, (string) ($payload['record_key'] ?? '')) : ap_bsky_unfollow_actor($owner, $target);
                return !empty($res['ok']) ? ['ok' => true, 'receipt' => ['record_uri' => (string) ($res['uri'] ?? $receipt['record_uri'] ?? '')]]
                    : ['ok' => false, 'error' => (string) ($res['error'] ?? 'Bluesky follow failed.')];
            }
        } else {
            require_once __DIR__ . '/ap-masto-entities.php';
            if ($kind === 'bite') {
                // One-shot Wafrn Bite: actor fetch + signed deliveries happen
                // here instead of on the click request.
                require_once __DIR__ . '/ap-inbox.php';
                require_once __DIR__ . '/ap-bites.php';
                $res = ap_bite_send((string) ($payload['target'] ?? ''), (string) ($payload['bite_kind'] ?? 'auto'));
                return !empty($res['ok'])
                    ? ['ok' => true, 'receipt' => ['activity_id' => (string) ($res['activity_id'] ?? ''), 'delivered' => (int) ($res['delivered'] ?? 0)]]
                    : ['ok' => false, 'error' => (string) ($res['error'] ?? 'Bite delivery failed.')];
            }
            if ($kind === 'like') {
                require_once __DIR__ . '/ap-inbox.php';
                $sid = (string) ($payload['status_id'] ?? '');
                $obj = (string) ($payload['object_id'] ?? $target);
                $actor = (string) ($payload['target_actor'] ?? '');
                if (!preg_match('/^\d+$/', $sid)) return ['ok' => false, 'error' => 'Invalid Fediverse status reference.'];
                if ($want) {
                    require_once __DIR__ . '/ap-reactions.php';
                    // '' is a plain like; an emoji makes it a reaction.
                    $emoji = ap_reaction_emoji_normalize($payload['emoji'] ?? null) ?? '';
                    $prev = ap_masto_favourite_row($sid, $owner);
                    $prevLike = is_array($prev) ? (string) ($prev['like_activity_id'] ?? '') : '';
                    $prevEmoji = ap_masto_favourite_emoji($owner, $sid);
                    $likeId = null;
                    if ($actor !== '' && $obj !== '' && !ap_action_queue_is_own_object($obj)) {
                        $localActor = rtrim(ap_local_actor_id(), '/');
                        // Changing the emoji takes the old reaction back first,
                        // as Misskey and Akkoma allow one reaction per post.
                        if ($prevLike !== '' && $prevEmoji !== $emoji) {
                            $undo = ap_cmdr_send_undo_like($prevLike, $obj, $actor,
                                $localActor . '/undos/queue-react-' . (int) $row['id'] . '-' . (int) $row['revision']);
                            if (empty($undo['ok'])) return ['ok' => false, 'error' => (string) ($undo['error'] ?? 'Fediverse reaction change failed.')];
                        }
                        $stableLikeId = $localActor . '/likes/queue-' . (int) $row['id'] . '-' . (int) $row['revision'];
                        $sent = ap_cmdr_send_like($obj, $actor, $stableLikeId, $emoji !== '' ? $emoji : null);
                        if (empty($sent['ok'])) return ['ok' => false, 'error' => (string) ($sent['error'] ?? 'Fediverse like delivery failed.')];
                        $likeId = $sent['like_id'] ?? null;
                    }
                    ap_masto_favourite_add($sid, $obj, $actor !== '' ? $actor : null, is_string($likeId) ? $likeId : null, $owner);
                    ap_masto_favourite_set_emoji($owner, $sid, $obj, $emoji);
                    return ['ok' => true, 'receipt' => ['like_activity_id' => (string) ($likeId ?? ''), 'object_id' => $obj, 'target_actor' => $actor, 'emoji' => $emoji]];
                }
                $prev = ap_masto_favourite_remove($sid, $owner, $obj !== '' ? $obj : null);
                require_once __DIR__ . '/ap-reactions.php';
                ap_masto_favourite_set_emoji($owner, $sid, $obj, '');
                $likeId = (string) ($prev['like_activity_id'] ?? $receipt['like_activity_id'] ?? '');
                if ($likeId !== '' && $obj !== '' && $actor !== '') {
                    $localActor = rtrim(ap_local_actor_id(), '/');
                    $stableUndoId = $localActor . '/undos/queue-like-' . (int) $row['id'] . '-' . (int) $row['revision'];
                    $undo = ap_cmdr_send_undo_like($likeId, $obj, $actor, $stableUndoId);
                    if (empty($undo['ok'])) return ['ok' => false, 'error' => (string) ($undo['error'] ?? 'Fediverse unlike delivery failed.')];
                }
                return ['ok' => true, 'receipt' => []];
            }
            if ($kind === 'bookmark') {
                $sid = (string) ($payload['status_id'] ?? $target);
                $bmOid = (string) ($payload['object_id'] ?? $target);
                if ($want) ap_masto_bookmark_add($sid, $bmOid !== '' ? $bmOid : null, $owner);
                else ap_masto_bookmark_remove($sid, $owner, $bmOid !== '' ? $bmOid : null);
                return ['ok' => true, 'receipt' => []];
            }
            if ($kind === 'follow') {
                require_once __DIR__ . '/ap-inbox.php';
                $localActor = rtrim(ap_local_actor_id(), '/');
                $stableFollowId = $localActor . '/follows/queue-' . (int) $row['id'] . '-' . (int) $row['revision'];
                $res = $want
                    ? ap_follow_remote_actor($target, true, $stableFollowId)
                    : ap_unfollow_remote_actor($target, (string) ($receipt['follow_id'] ?? ''), $localActor . '/undos/queue-follow-' . (int) $row['id'] . '-' . (int) $row['revision']);
                return !empty($res['ok']) ? ['ok' => true, 'receipt' => $want
                    ? ['follow_id' => (string) ($res['follow_id'] ?? $stableFollowId)] : []]
                    : ['ok' => false, 'error' => (string) ($res['error'] ?? 'Fediverse follow failed.')];
            }
            if ($kind === 'boost') {
                require_once __DIR__ . '/ap-inbox.php';
                $resolved = ap_masto_resolve_boost_target((int) ($payload['status_id'] ?? 0),
                    (string) ($payload['object_id'] ?? $target));
                if (!$resolved) return ['ok' => false, 'error' => 'Fediverse status is no longer available.'];
                $localActor = rtrim(ap_local_actor_id(), '/');
                $res = ap_masto_reblog_perform($resolved, !$want,
                    $localActor . '/announces/queue-' . (int) $row['id'] . '-' . (int) $row['revision'],
                    $localActor . '/undos/queue-boost-' . (int) $row['id'] . '-' . (int) $row['revision'], true);
                require_once __DIR__ . '/ap-bsky.php';
                $boostObject = (string) ($resolved['object_id'] ?? '');
                if (!empty($res['ok']) && $want && ap_bsky_is_local_note_id($boostObject)) {
                    // A Bluesky repost row stored before this boost would now duplicate it.
                    ap_bsky_drop_shadow_reposts_for_note($owner, $boostObject);
                }
                if (!empty($res['ok']) && function_exists('ap_bsky_resolve_strong_ref')) {
                    $ref = ap_bsky_resolve_strong_ref((string) ($resolved['object_id'] ?? ''), $owner);
                    if (is_array($ref) && !empty($ref['uri']) && !empty($ref['cid'])) {
                        ap_action_queue_enqueue($owner, 'bsky', 'boost', (string) $ref['uri'], $want,
                            ['uri' => (string) $ref['uri'], 'cid' => (string) $ref['cid'], 'object_id' => (string) ($resolved['object_id'] ?? '')]);
                    }
                }
                return !empty($res['ok']) ? ['ok' => true, 'receipt' => []]
                    : ['ok' => false, 'error' => (string) ($res['error'] ?? 'Fediverse boost failed.')];
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-action-queue] execute: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The network action could not be completed.'];
    }
    return ['ok' => false, 'error' => 'Unsupported queued action.'];
}

// A normal run takes seconds. Matches the 600 s claim lease below, so a
// reaped run's rows are already eligible for recovery.
const AP_ACTION_QUEUE_MAX_SECONDS = 600;

function ap_action_queue_lock_path(): string
{
    return sys_get_temp_dir() . '/vaak-action-queue.lock';
}

// Claude handoff: keep the receipt update and execution in this process.
// A disconnect after commit must not leave a completed action processing.
function ap_action_queue_apply_claim(PDO $db, int $id, int $revision, string $lease, bool $terminal, int $delay): string
{
    $guard = "id = ? AND revision = ? AND status = 'processing' AND claimed_at = ?";
    $claim = [$id, $revision, $lease];
    $fresh = $db->prepare("SELECT * FROM ap_action_queue WHERE $guard");
    $fresh->execute($claim);
    $row = $fresh->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'superseded';
    $row['desired_state'] = (int) $row['desired_state'];
    $payload = json_decode($row['payload_json'], true);
    $receipt = json_decode($row['receipt_json'] ?? '{}', true);
    if (!is_array($payload) || !is_array($receipt)) {
        $result = ['ok'=>false, 'error'=>'Invalid action payload or receipt.'];
        $payload = [];
    } else {
        $result = ap_action_queue_execute($row, $payload, $receipt);
    }
    $ok = !empty($result['ok']);
    $newReceipt = is_array($result['receipt'] ?? null)
        ? json_encode($result['receipt'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        : $row['receipt_json'];
    $now = gmdate('c');
    if ($ok) {
        $update = $db->prepare("UPDATE ap_action_queue SET status='succeeded', confirmed_state=?, attempts=0,
            next_attempt_at=?, claimed_at=NULL, last_error=NULL, last_error_host=NULL, last_error_code=NULL,
            result_json=?, receipt_json=?, updated_at=? WHERE $guard");
        $update->execute([$row['desired_state'], $now, '{"ok":true}', $newReceipt, $now, ...$claim]);
        $outcome = 'succeeded';
    } else {
        $error = mb_strcut(str_replace(chr(0), '', (string) ($result['error'] ?? 'Action failed.')), 0, 400, 'UTF-8');
        $context = ap_action_queue_error_context($row, $payload, $error);
        $update = $db->prepare("UPDATE ap_action_queue SET status=?, attempts=attempts+1, next_attempt_at=?,
            claimed_at=NULL, last_error=?, last_error_host=?, last_error_code=?, receipt_json=?, updated_at=?
            WHERE $guard");
        $update->execute([$terminal ? 'failed' : 'pending', gmdate('c', time() + $delay), $error,
            $context['host'], $context['code'], $newReceipt, $now, ...$claim]);
        $outcome = $terminal ? 'failed' : 'retried';
    }
    if ($update->rowCount() !== 1) {
        // A newer click can need the old action's receipt for Undo. Only
        // merge into a pristine pending revision that inherited our receipt.
        // Never reclaim another lease or reset the new intent's retry state.
        $merge = $db->prepare("UPDATE ap_action_queue SET receipt_json=?, confirmed_state=COALESCE(?,confirmed_state)
            WHERE id=? AND owner_user_id=? AND revision>? AND status='pending' AND claimed_at IS NULL
              AND attempts=0 AND COALESCE(receipt_json,'')=?");
        $merge->execute([$newReceipt, $ok ? $row['desired_state'] : null, $id, $row['owner_user_id'],
            $revision, $row['receipt_json'] ?? '']);
        $outcome = 'superseded';
    }
    // Server moderation invalidated local caches at commit, once per block.
    if ($ok && !isset($payload['moderation_undo'])) ap_action_queue_clear_caches((int) $row['owner_user_id'], (string) $row['platform']);
    return $outcome;
}

function ap_action_queue_rust_run(PDO $db, int $limit): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || getenv('VAAK_RUST_ACTION_DRAIN') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_action_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
    return ap_rust_worker_exchange('action-drain', [
        '--backpressure',
        '--backend', (string) $identity[0], '--table', (string) $identity[1], '--limit', (string) $limit,
    ], static function (array $job) use ($db): string {
        if ($job['op'] !== 'action') throw new RuntimeException('Invalid action operation');
        return json_encode(ap_action_queue_apply_claim($db, $job['id'], $job['revision'], $job['lease'],
            $job['terminal'], $job['delay']), JSON_THROW_ON_ERROR);
    });
}

/** Single-worker bounded batch; network calls happen outside DB transactions. */
function ap_action_queue_worker_run(int $limit = 20): array
{
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'superseded' => 0];
    require_once __DIR__ . '/ap-worker-lock.php';
    // A hung holder used to keep likes, boosts and follows queued forever.
    $taken = ap_worker_lock_take(ap_action_queue_lock_path(), AP_ACTION_QUEUE_MAX_SECONDS, 'ap-action-queue-worker');
    $lock = $taken['lock'];
    if (!$lock) return $stats + ['busy' => 1, 'busy_reason' => $taken['busy']];
    if ($taken['reaped']) $stats['reaped'] = 1;
    try {
        $db = ap_db();
        $limit = max(1, min(50, $limit));
        $rust = ap_action_queue_rust_run($db, $limit);
        if ($rust !== null) return $rust + ['engine'=>'rust'] + $stats;
        // Claude: only the fallback sizes its own batch. Rust counts before recovery.
        $pending = (int) $db->query("SELECT COUNT(*) FROM (SELECT 1 FROM ap_action_queue WHERE status = 'pending' LIMIT 5000) backlog")->fetchColumn();
        if (function_exists('ap_worker_backpressure_limit')) {
            $limit = ap_worker_backpressure_limit('actions', $limit, $pending);
        }
        $stats['engine'] = 'php';
        $now = gmdate('c');
        // Recover work abandoned by a killed worker after its lease expired.
        $stale = gmdate('c', time() - 600);
        $recover = $db->prepare("UPDATE ap_action_queue SET status = 'pending', claimed_at = NULL, updated_at = ? WHERE status = 'processing' AND (claimed_at IS NULL OR claimed_at < ?)");
        $recover->execute([$now, $stale]);
        $st = $db->prepare("SELECT id, revision, attempts, max_attempts FROM ap_action_queue WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY next_attempt_at, id LIMIT ?");
        $st->bindValue(1, $now);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll() as $row) {
            $lease = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
            $claim = $db->prepare("UPDATE ap_action_queue SET status='processing', claimed_at=?, updated_at=?
                WHERE id=? AND revision=? AND status='pending' AND next_attempt_at <= ?");
            $claim->execute([$lease, gmdate('c'), $row['id'], $row['revision'], $now]);
            if ($claim->rowCount() !== 1) continue;
            $stats['claimed']++;
            $attempt = (int) $row['attempts'] + 1;
            $key = ap_action_queue_apply_claim($db, (int) $row['id'], (int) $row['revision'], $lease,
                $attempt >= max(1, (int) $row['max_attempts']), ap_action_queue_backoff($attempt));
            $stats[$key]++;
        }
    } finally {
        ap_worker_lock_release($lock);
    }
    return $stats;
}
