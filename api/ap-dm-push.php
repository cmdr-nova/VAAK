<?php
declare(strict_types=1);

// The long-running drain cannot use request-local consent or follow memos.
// Check one owner and peer, including explicit declines, without scanning the inbox.
function ap_dm_push_gate(int $owner, string $local, string $peer): string
{
    $st = ap_db()->prepare("SELECT r.state,
        EXISTS (SELECT 1 FROM direct_messages d WHERE d.owner_user_id=u.id
            AND d.peer_actor_id IN (?,?) AND d.direction='out' AND d.deleted_at IS NULL
            AND (r.state IS DISTINCT FROM 'declined' OR d.created_at > r.updated_at)) AS outbound,
        EXISTS (SELECT 1 FROM following f WHERE f.owner_actor_id IN (u.actor_id,u.actor_id || '/')
            AND f.actor_id IN (?,?) AND COALESCE(f.follow_state,'') <> 'rejected') AS follows,
        EXISTS (SELECT 1 FROM ap_users p WHERE p.actor_id=? AND p.disabled_at IS NULL) AS local_peer
        FROM ap_users u LEFT JOIN dm_peer_requests r ON r.owner_user_id=u.id AND r.peer_actor_id=?
        WHERE u.id=? AND u.actor_id=? AND u.disabled_at IS NULL");
    $st->execute([$peer,$peer.'/',$peer,$peer.'/',$peer,$peer,$owner,$local]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'invalid';
    // An intentional reply reopens the thread. Earlier messages cannot
    // override a later decline. Both timestamps are local UTC writes.
    if ($row['state'] === 'declined' && !$row['outbound']) return 'declined';
    if (!ap_dm_requests_enabled() || $row['state'] === 'accepted' || $row['outbound'] || $row['follows'] || $row['local_peer']) {
        return 'open';
    }
    return 'request';
}

// No peer or private object URI in the outbox. Bind the receipt to the original pair.
function ap_dm_push_reference(string $local, string $peer, string $object): string
{
    return hash('sha256', json_encode([$local,$peer,$object], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function ap_dm_store_inbound_pg(array $params, bool $update): array
{
    // published comes from the sender. Never copy arbitrary text into source_created.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:?\d{2})$/D', $params[2])
        || strtotime($params[2]) === false) {
        $params[2] = ap_db_now();
    }
    [$owner,$local,,,$object,$peer,$content,,$media,$read,$attachments] = $params;
    $effects = $GLOBALS['ap_inbox_effects'] ?? null;
    $reference = ap_dm_push_reference($local,$peer,$object);
    $write = static function () use ($params,$owner,$local,$peer,$object,$content,$media,$attachments,$read,$effects,$reference,$update): int {
        $gate = ap_dm_push_gate($owner,$local,$peer);
        if ($gate === 'invalid') throw new RuntimeException('Invalid DM recipient');
        $values = $params;
        if ($gate === 'declined' && $read === null) $values[9] = $params[2];
        static $sql;
        $sql ??= preg_replace('/\$[0-9]+/', '?', file_get_contents(__DIR__ . '/sql/dm-inbound.sql'));
        $st = ap_db()->prepare($sql);
        $st->execute([...$values, $effects?->spoolId() ?? 0, $reference, (int) ($gate === 'open' && !$update)]);
        $id = $st->fetchColumn();
        if ($id !== false) return (int) $id;

        // Preserve later reads, edits and deletes on redelivery. An Update must
        // belong to the same inbound peer. Never modify another sender's row.
        $where = " WHERE owner_user_id=? AND owner_actor_id=? AND object_id=? AND peer_actor_id=? AND direction='in'";
        $identity = [$owner,$local,$object,$peer];
        if ($update) {
            ap_db()->prepare('UPDATE direct_messages SET content=COALESCE(?,content),
                media_urls=COALESCE(?,media_urls), attachments_json=COALESCE(?,attachments_json)'
                . $where . ' AND deleted_at IS NULL')->execute([$content,$media,$attachments,...$identity]);
        }
        $lookup = ap_db()->prepare('SELECT id FROM direct_messages' . $where);
        $lookup->execute($identity);
        $existing = $lookup->fetchColumn();
        if (!$existing) throw new DomainException('DM identity mismatch');
        return (int) $existing;
    };
    try {
        $id = $effects ? $effects->write(ApInboxEffects::key('dm',$owner,$reference), $write)[0] : $write();
        return ['ok'=>true,'id'=>$id];
    } catch (DomainException $e) {
        return ['ok'=>false,'error'=>'DM identity mismatch'];
    } catch (Throwable $e) {
        // Do not put SQL details or private fields in spool results or errors.
        if ($effects) throw new RuntimeException('DM storage deferred');
        return ['ok'=>false,'error'=>'DM storage failed'];
    }
}
