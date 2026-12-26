<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';
require_once __DIR__ . '/ap-publish-delivery.php';

// Claude: this is the compose queue, distinct from delivery of stored posts.
// Never hand post content to the planner or claim a whole batch up front.
function ap_queue_due_plan(PDO $db, bool $enabled, int $limit): array
{
    $limit = max(1, min(20, $limit));
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && !$db->inTransaction()
        && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        && getenv('VAAK_RUST_SCHEDULED_POSTS') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'ap_post_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $args = ['--backend', (string) $identity[0], '--table', (string) $identity[1], '--limit', (string) $limit];
        if ($enabled) $args[] = '--enabled';
        $plan = ap_rust_worker_exchange('scheduled-posts', $args,
            static fn () => throw new RuntimeException('Unexpected scheduled post operation'));
        if ($plan !== null) return $plan + ['rust' => true];
    }
    $out = ['ids'=>[], 'pruned'=>0, 'reclaimed'=>0, 'rust'=>false];
    try {
        $out['pruned'] = ap_queue_prune_history();
    } catch (Throwable $e) {
        error_log('[scheduled-posts] history cleanup failed');
    }
    if (!$enabled) return $out;
    $now = time();
    $stale = $db->prepare("UPDATE ap_post_queue SET state='pending', claimed_at=NULL, updated_at=?
        WHERE state='publishing' AND published_note_id IS NULL AND claimed_at < ?");
    $stale->execute([gmdate('c', $now), gmdate('c', $now - 600)]);
    $out['reclaimed'] = $stale->rowCount();
    $due = $db->prepare("SELECT id FROM ap_post_queue WHERE state='pending' AND published_note_id IS NULL AND scheduled_at <= ?
        ORDER BY scheduled_at, position, id LIMIT ?");
    $due->execute([gmdate('c', $now), $limit]);
    $out['ids'] = array_map('intval', $due->fetchAll(PDO::FETCH_COLUMN));
    return $out;
}

/** Delete published/cancelled queue rows older than N hours (keeps the table small). */
function ap_queue_prune_history(int $maxAgeHours = 72): int
{
    $maxAgeHours = max(1, min(720, $maxAgeHours));
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->modify('-' . $maxAgeHours . ' hours')
        ->format('c');
    $st = ap_db()->prepare(
        "DELETE FROM ap_post_queue
         WHERE state IN ('published', 'cancelled')
           AND COALESCE(published_at, updated_at, created_at) < ?"
    );
    $st->execute([$cutoff]);
    return $st->rowCount();
}

final class ScheduledPostClaimLost extends RuntimeException {}

/**
 * Claude: consume the lease in the SAME transaction as the outbox, status,
 * media and delivery job. A crash rolls all of them back or leaves a terminal
 * published row. Do not hold this transaction around network or fan-out work.
 */
function ap_queue_store_claim(array $row, string $noteId, array $payload, callable $store): int
{
    return ap_scheduled_store((int) $row['owner_user_id'], rtrim((string) $row['owner_actor_id'], '/'),
        $noteId, $payload, $store, static fn (): bool =>
            ap_queue_finish_claim($row, ['ok'=>true, 'note_id'=>$noteId]));
}

function ap_scheduled_store(int $owner, string $actor, string $noteId, array $payload, callable $store, callable $finish, ?callable $afterStore = null): int
{
    $db = ap_db();
    if ($db->inTransaction() || $owner < 1 || $owner !== ap_db_session_owner_user_id()
        || $actor !== ap_local_actor_id() || !str_starts_with($noteId, $actor . '/notes/')) {
        throw new RuntimeException('Invalid scheduled publication context');
    }
    $db->beginTransaction();
    try {
        if (!$finish()) {
            throw new ScheduledPostClaimLost('Scheduled post no longer claimed');
        }
        $localId = $store();
        $verify = $db->prepare("SELECT 1 FROM outbox_notes o
            JOIN masto_statuses s ON s.note_id=o.id AND s.create_id=o.create_id
            WHERE o.id=? AND s.local_id=? AND o.visibility=? AND s.visibility=o.visibility");
        $verify->execute([$noteId, $localId, $payload['visibility']]);
        if ($localId < 1 || !$verify->fetchColumn()) {
            throw new RuntimeException('Incomplete scheduled post storage');
        }
        // Local-only effects that need the verified status ID share this commit.
        if ($afterStore !== null) $payload = $afterStore($localId, $payload);
        $payload['local_id'] = $localId;
        if (!ap_publish_delivery_insert($owner, $noteId, $payload)) {
            throw new RuntimeException('Scheduled delivery conflict');
        }
        $db->commit();
        return $localId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** The row owner must match an active local account before any media lookup. */
function ap_queue_publish_row(array $row): array
{
    $mediaIds = json_decode((string) ($row['media_ids_json'] ?? '[]'), true);
    if (!is_array($mediaIds)) {
        $mediaIds = [];
    }
    $mediaIds = array_values(array_filter(array_map('intval', $mediaIds), static fn($i) => $i > 0));

    $owner = (int) $row['owner_user_id'];
    $actor = rtrim((string) $row['owner_actor_id'], '/');
    return ap_scheduled_as_owner($owner, $actor, static function () use ($row, $mediaIds): array {
        if (!in_array($row['visibility'], ['public','unlisted','private','local'], true)) {
            return ['ok'=>false, 'terminal'=>true, 'error'=>'Unsupported scheduled post visibility'];
        }
        return ap_publish_status_text(
            (string) ($row['content'] ?? ''),
            !empty($row['in_reply_to']) ? (string) $row['in_reply_to'] : null,
            !empty($row['to_actor']) ? (string) $row['to_actor'] : null,
            $mediaIds,
            (string) ($row['spoiler_text'] ?? ''),
            !empty($row['sensitive']),
            !empty($row['quote_object']) ? (string) $row['quote_object'] : null,
            null,
            $row['visibility'],
            null,
            static fn (string $id, array $payload, callable $store): int =>
                ap_queue_store_claim($row, $id, $payload, $store)
        );
    });
}

function ap_scheduled_as_owner(int $owner, string $actor, callable $publish): array
{
    $previous = ap_request_actor_get();
    $saved = array_intersect_key($GLOBALS, array_flip(['vaak_owner_id','vaak_user','vaak_actor_key','vaak_actor_id']));
    try {
        if ($owner < 1 || !ap_action_queue_bind_owner($owner)
            || $actor === '' || $actor !== rtrim((string) $GLOBALS['vaak_actor_id'], '/')
            || $actor !== (ap_request_actor_get()['id'] ?? null)) {
            return ['ok'=>false, 'terminal'=>true, 'error'=>'Scheduled post owner unavailable or mismatched'];
        }
        return $publish();
    } finally {
        unset($GLOBALS['vaak_owner_id'], $GLOBALS['vaak_user'], $GLOBALS['vaak_actor_key'], $GLOBALS['vaak_actor_id']);
        foreach ($saved as $name => $value) $GLOBALS[$name] = $value;
        ap_request_actor_set($previous['key'] ?? null);
    }
}

/** Guard both completion and the retry deadline with the same claim. */
function ap_queue_finish_claim(array $row, array $result): bool
{
    $now = time();
    $stamp = gmdate('c', $now);
    $attempts = (int) $row['attempts'];
    $guard = " WHERE id=? AND state='publishing' AND claimed_at=? AND attempts=? AND owner_user_id=?
        AND COALESCE(owner_actor_id,'')=? AND published_note_id IS NULL";
    if (!empty($result['ok'])) {
        $sql = "UPDATE ap_post_queue SET state='published', published_note_id=?, published_at=?,
            updated_at=?, claimed_at=NULL, last_error=NULL";
        $params = [(string) ($result['note_id'] ?? ''), $stamp, $stamp];
    } else {
        $failed = $attempts >= 5 || !empty($result['terminal']);
        $when = $failed ? $row['scheduled_at'] : gmdate('c', $now + 60 * (2 ** min(4, $attempts)));
        $sql = "UPDATE ap_post_queue SET state=?, last_error=?, scheduled_at=?, updated_at=?, claimed_at=NULL";
        $params = [$failed ? 'failed' : 'pending', mb_substr((string) ($result['error'] ?? 'Publish failed'), 0, 500), $when, $stamp];
    }
    $finish = ap_db()->prepare($sql . $guard);
    $finish->execute([...$params, $row['id'], $row['claimed_at'], $attempts, $row['owner_user_id'], (string) $row['owner_actor_id']]);
    return $finish->rowCount() === 1;
}

function ap_queue_worker_run(int $limit = 5): array
{
    $db = ap_db();
    // A missing settings row means enabled. A database error must stop this
    // pass instead of using the web settings helper's default on failure.
    $settings = $db->query('SELECT enabled FROM ap_queue_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $plan = ap_queue_due_plan($db, !$settings || !empty($settings['enabled']), $limit);
    $out = ['claimed'=>0, 'published'=>0, 'failed'=>0, 'lost'=>0,
        'reclaimed'=>$plan['reclaimed'], 'pruned'=>$plan['pruned'], 'rust'=>$plan['rust']];
    if (!$plan['ids']) return $out;
    // A prior post can take long enough for the next one to be cancelled
    // or moved. Recheck the deadline and return the row actually claimed.
    $claim = $db->prepare("UPDATE ap_post_queue SET state='publishing', claimed_at=?, attempts=attempts+1, updated_at=?
        WHERE id=? AND state='pending' AND published_note_id IS NULL AND scheduled_at<=? RETURNING *");
    foreach ($plan['ids'] as $id) {
        $now = ap_db_now();
        $claim->execute([$now, $now, $id, $now]);
        $row = $claim->fetch(PDO::FETCH_ASSOC);
        $claim->closeCursor();
        if (!$row) continue;
        $out['claimed']++;
        try {
            $result = ap_queue_publish_row($row);
            if (!empty($result['ok'])) {
                // Successful completion already committed in ap_queue_store_claim.
                $out['published']++;
            } elseif (ap_queue_finish_claim($row, $result)) {
                $out['failed']++;
            } else {
                $out['lost']++;
            }
        } catch (ScheduledPostClaimLost $e) {
            $out['lost']++;
        }
    }
    return $out;
}
