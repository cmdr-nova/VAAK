<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/** Claude: Redis only wakes this drain. One lease per notification, no locks over HTTP. */
final class ApInboxPush
{
    private const LEASE = "id = ? AND attempts = ? AND due_at = ? AND due_at > now()";
    private array $lease;

    private function __construct(private PDO $db, private array $row)
    {
        $this->lease = [$row['id'], $row['attempts'], $row['due_at']];
    }

    public static function claim(PDO $db): ?self
    {
        $row = $db->query("UPDATE ap_inbox_push SET attempts=attempts+1, due_at=now()+interval '10 minutes'
            WHERE id = (SELECT p.id FROM ap_inbox_push p LEFT JOIN ap_inbox_spool s ON s.id=p.spool_id
                WHERE p.due_at <= now() AND (s.state='done' OR (p.spool_id=0 AND p.source_kind IN ('dm','bsky_dm') AND p.push_type='dm'))
                ORDER BY p.due_at,p.id LIMIT 1 FOR UPDATE OF p SKIP LOCKED)
            RETURNING *")->fetch(PDO::FETCH_ASSOC);
        return $row ? new self($db, $row) : null;
    }

    public function receipts(): array
    {
        $read = $this->db->prepare('SELECT sent FROM ap_inbox_push WHERE ' . self::LEASE);
        $read->execute($this->lease);
        $raw = $read->fetchColumn();
        if (!$raw) throw new RuntimeException('Expired push lease');
        return json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    }

    public function record(array $entries): void
    {
        $save = $this->db->prepare('UPDATE ap_inbox_push SET sent=sent || CAST(? AS jsonb) WHERE ' . self::LEASE);
        $save->execute([json_encode($entries, JSON_THROW_ON_ERROR), ...$this->lease]);
        if (!$save->rowCount()) throw new RuntimeException('Expired push lease');
    }

    public function browserOnly(): bool
    {
        return $this->row['source_kind'] === 'bsky_dm';
    }

    public function eligible(array $sub): bool
    {
        // Never send old notifications to a device paired after the original job.
        $created = strtotime((string) ($sub['created_at'] ?? ''));
        $queued = strtotime($this->row['queued_at']);
        $policy = $sub['policy'] ?? 'all';
        if ($created === false || $created > $queued || $policy === 'none') return false;
        if ($this->row['source_kind'] !== 'dm' && !$this->browserOnly()) return true;
        // A token can be re-paired to a different endpoint without changing created_at.
        $updated = strtotime((string) ($sub['updated_at'] ?? $sub['created_at']));
        if ($updated === false || $updated > $queued) return false;
        if ($policy === 'all') return true;
        if ($this->browserOnly()) return false;
        $relation = match ($policy) {
            'followed' => "following f WHERE COALESCE(f.follow_state,'') <> 'rejected' AND",
            'follower' => 'followers f WHERE',
            default => null,
        };
        if (!$relation) return false;
        $check = $this->db->prepare("SELECT 1 FROM direct_messages d WHERE d.id=? AND d.owner_user_id=?
            AND EXISTS (SELECT 1 FROM $relation f.owner_actor_id=d.owner_actor_id
                AND f.actor_id IN (d.peer_actor_id, d.peer_actor_id || '/'))");
        $check->execute([$this->row['source_id'], $this->row['owner_user_id']]);
        return (bool) $check->fetchColumn();
    }

    private function privateNotification(): ?array
    {
        require_once __DIR__ . '/ap-dm-push.php';
        $r = $this->row;
        $owner = (int) $r['owner_user_id'];
        $st = $this->db->prepare("SELECT owner_actor_id,peer_actor_id,object_id,created_at
            FROM direct_messages WHERE id=? AND owner_user_id=? AND created_at=?
            AND direction='in' AND read_at IS NULL AND deleted_at IS NULL");
        $st->execute([$r['source_id'], $owner, $r['source_created']]);
        $message = $st->fetch(PDO::FETCH_ASSOC);
        if (!$message) return null;
        $local = $message['owner_actor_id'];
        $peer = $message['peer_actor_id'];
        if ($r['actor_id'] !== ap_dm_push_reference($local, $peer, $message['object_id'])
            || ap_dm_push_gate($owner, $local, $peer) !== 'open') return null;

        if (!$this->visibleToOwner($owner, [$peer])) return null;
        require_once __DIR__ . '/ap-r2.php';
        require_once __DIR__ . '/ap-masto-entities.php';
        $id = ap_masto_notification_id_for_dm((int) $r['source_id'], $message['created_at']);
        return ['dm', '', $id, null, $owner, $this];
    }

    private function visibleToOwner(int $owner, array $peers): bool
    {
        // Moderation can change in another process while this drain stays alive.
        // Populate the existing alias-aware checks from fresh rows, without flushing Redis.
        $server = $this->db->query('SELECT * FROM ap_blocks')->fetchAll(PDO::FETCH_ASSOC);
        ap_actor_moderation_aliases(null, true);
        ap_block_list_cached(false, $server);
        ap_server_blocked_actors_set(false, $server);
        $blocks = $this->db->prepare('SELECT * FROM ap_user_blocks WHERE owner_user_id=?');
        $blocks->execute([$owner]);
        $rows = $blocks->fetchAll(PDO::FETCH_ASSOC);
        ap_user_blocks_list_cached($owner, false, $rows);
        ap_blocks_actor_id_set($owner, $rows);
        ap_mutes_set_cached($owner, false, ap_mutes_list($owner));
        // Older schemas have no list_kind. Only active moderation lists apply.
        $listed = $this->db->prepare("SELECT a.actor_id FROM masto_lists l
            JOIN masto_list_accounts a ON a.list_id=l.id WHERE l.owner_user_id=?
            AND to_jsonb(l)->>'list_kind'='moderation'
            AND to_jsonb(l)->>'bsky_moderation_action' IN ('block','mute')");
        $listed->execute([$owner]);
        foreach ($listed->fetchAll(PDO::FETCH_COLUMN) as $member) {
            foreach ($peers as $peer) {
                if (ap_actor_moderation_refs_match($peer, (string) $member)) return false;
            }
        }
        unset($GLOBALS['ap_moderation_list_cache'][$owner]);
        foreach ($peers as $peer) {
            if (ap_search_actor_hidden($peer, $owner)) return false;
        }
        return true;
    }

    // Re-resolve the current latest message by owner and indexed timestamp.
    // No remote calls, message text, token or synthetic Mastodon status.
    private function blueskyNotification(): ?array
    {
        require_once __DIR__ . '/ap-bsky-chat.php';
        require_once __DIR__ . '/ap-bsky-chat-push.php';
        if (!ap_bsky_chat_enabled()) return null;
        $owner = (int) $this->row['owner_user_id'];
        $st = $this->db->prepare("SELECT s.did,c.convo_id,c.peer_did,c.peer_handle,c.last_message_id
            FROM bsky_chat_convos c
            JOIN ap_users u ON u.id=c.owner_user_id AND u.disabled_at IS NULL
            JOIN bsky_sessions s ON s.owner_user_id=u.id
            JOIN bsky_chat_state t ON t.owner_user_id=u.id AND t.did=s.did AND t.scope_ok=1
            JOIN bsky_chat_messages m ON m.owner_user_id=u.id AND m.convo_id=c.convo_id
                AND m.message_id=c.last_message_id AND m.sender_did=c.peer_did AND m.deleted=0
            WHERE c.owner_user_id=? AND c.last_at=? AND c.unread_count>0 AND c.status='accepted'
                AND c.muted=0 AND c.peer_chat_disabled=0 AND c.last_sender_did=c.peer_did AND c.peer_did<>s.did
                AND NOT EXISTS (SELECT 1 FROM bsky_hide_dids h WHERE h.owner_user_id=u.id AND h.did=c.peer_did)");
        $st->execute([$owner, $this->row['source_created']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $peer = $row['peer_did'];
            $key = ap_bsky_chat_push_key($row['did'],$peer,$row['convo_id'],$row['last_message_id']);
            if ($key !== $this->row['actor_id']) continue;
            $refs = [$peer,'https://bsky.app/profile/'.$peer];
            if ($row['peer_handle'] !== '') $refs[] = 'https://bsky.app/profile/'.$row['peer_handle'];
            if (!$this->visibleToOwner($owner,$refs)) return null;
            // Cache-only veto. Never warm an identity as a side effect of a retry.
            try {
                if (ap_bsky_chat_peer_status($row) !== '') return null;
                ap_bsky_chat_load_statuses([$row], '', false);
                if (ap_bsky_chat_peer_status($row) !== '') return null;
            } finally {
                unset($GLOBALS['vaak_dm_repo'][$peer]);
            }
            return ['dm', '', 'private-'.$this->row['id'], null, $owner, $this];
        }
        return null;
    }

    public function notification(): ?array
    {
        $r = $this->row;
        $owner = (int) $r['owner_user_id'];
        if ($this->browserOnly()) return $r['push_type'] === 'dm' ? $this->blueskyNotification() : null;
        if ($r['source_kind'] === 'dm' || $r['push_type'] === 'dm') {
            return $r['source_kind'] === 'dm' && $r['push_type'] === 'dm' ? $this->privateNotification() : null;
        }
        $follow = $r['source_kind'] === 'event';
        $sql = $follow
            ? "SELECT e.created_at, NULL AS content FROM events e JOIN ap_users u ON u.actor_id=e.target_actor
               WHERE e.id=? AND e.actor_id=? AND e.created_at=? AND u.id=? AND u.disabled_at IS NULL
               AND e.type='Follow' AND e.action_taken='local_accept_followback'"
            : "SELECT m.created_at, m.content FROM mentions m JOIN ap_users u ON u.id=m.owner_user_id
               WHERE m.id=? AND m.actor_id=? AND m.created_at=? AND u.id=? AND u.disabled_at IS NULL
               AND m.deleted_at IS NULL AND m.owner_actor_id=u.actor_id";
        $st = $this->db->prepare($sql);
        $st->execute([$r['source_id'], $r['actor_id'], $r['source_created'], $owner]);
        $source = $st->fetch(PDO::FETCH_ASSOC);
        if (!$source || ap_search_actor_hidden($r['actor_id'], $owner)) return null;
        require_once __DIR__ . '/ap-r2.php';
        require_once __DIR__ . '/ap-masto-entities.php';
        $id = $follow
            ? ap_masto_notification_id_for_follow_event((int) $r['source_id'], $source['created_at'])
            : ap_masto_notification_id_for_mention((int) $r['source_id'], $source['created_at']);
        return [$r['push_type'], $r['actor_id'], $id, $source['content'], $owner, $this];
    }

    public function deliver(callable $notify): void
    {
        $attempt = (int) $this->row['attempts'];
        $outcome = 'failed';
        if ($attempt <= 5 && strtotime($this->row['queued_at']) > time() - 86400) {
            try {
                // Avoid remote profile work for owners with no eligible subscriptions.
                // Dispatch checks again after building the payload in case of revocation.
                $args = ap_webpush_active_subscriptions((int) $this->row['owner_user_id'], $this->row['push_type'], $this)
                    ? $this->notification() : null;
                $outcome = !$args ? 'skipped' : ($notify(...$args) ? 'done' : 'retry');
            } catch (Throwable $e) {
                error_log('[inbox-push] delivery deferred ' . get_class($e));
                $outcome = 'retry';
            }
        }
        if ($outcome === 'retry' && $attempt >= 5) $outcome = 'failed';
        $finish = $this->db->prepare("UPDATE ap_inbox_push SET outcome=?,
            due_at=CASE WHEN ?='retry' THEN now()+make_interval(secs=>?) END WHERE " . self::LEASE);
        $finish->execute([$outcome, $outcome, 30 * $attempt * $attempt, ...$this->lease]);
    }
}

function ap_inbox_push_tick(PDO $db, bool $once): void
{
    try {
        $limit = $once ? 20 : 2;
        for ($i = 0; $i < $limit; $i++) {
            $job = ApInboxPush::claim($db);
            if (!$job) break;
            require_once __DIR__ . '/ap-webpush.php';
            $job->deliver('ap_webpush_notify_event');
        }
    } catch (Throwable $e) {
        error_log('[inbox-push] drain deferred ' . get_class($e));
    }
}
