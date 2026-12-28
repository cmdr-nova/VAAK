<?php
declare(strict_types=1);

// Claude: hash stable identities, never handles, previews or OAuth data.
function ap_bsky_chat_push_key(string $own, string $peer, string $conversation, string $message): string
{
    return hash('sha256', json_encode([$own,$peer,$conversation,$message],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** Coalesce a burst to the latest confirmed unread message. Never alert for history,
 * a reaction, a request, an outgoing message or a partial/group membership view. */
function ap_bsky_chat_push_candidate(string $own, string $conversation, array $convo, array $incoming): ?array
{
    if (!$incoming || !str_starts_with($own, 'did:') || ($convo['id'] ?? '') !== $conversation
        || ap_bsky_chat_is_group($convo) || ($convo['status'] ?? '') !== 'accepted'
        || ($convo['muted'] ?? true) !== false || (int) ($convo['unreadCount'] ?? 0) < 1) return null;
    $last = $convo['lastMessage'] ?? [];
    $id = (string) ($last['id'] ?? '');
    $peer = (string) ($last['sender']['did'] ?? '');
    $at = (string) ($last['sentAt'] ?? '');
    if ($id === '' || !str_starts_with($peer,'did:') || $peer === $own || ($incoming[$id] ?? '') !== $peer
        || !str_ends_with((string) ($last['$type'] ?? ''), '#messageView')
        || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,9})?(?:Z|[+-]\d\d:\d\d)$/D',$at)
        || abs(time() - (int) strtotime($at)) > 86400 || strtotime($at) > time()+300) return null;
    $members = $convo['members'] ?? [];
    if (!is_array($members) || count($members)!==2 || !in_array($own,array_column($members,'did'),true)) return null;
    foreach ($members as $member) {
        if (($member['did'] ?? '') !== $peer || !empty($member['chatDisabled'])
            || !empty($member['viewer']['blockedBy']) || !empty($member['viewer']['blocking'])
            || !empty($member['viewer']['muted'])) continue;
        return [$at,ap_bsky_chat_push_key($own,$peer,$conversation,$id)];
    }
    return null;
}

/** getLog may be replayed up to this commit. No XRPC calls inside the transaction. */
function ap_bsky_chat_commit_sync(int $owner, array $state, array $alerts): void
{
    if (!$alerts) {
        ap_bsky_chat_save_state($owner,$state);
        return;
    }
    $db = ap_db();
    $db->beginTransaction();
    try {
        $check = $db->prepare('SELECT 1 FROM bsky_sessions WHERE owner_user_id=? AND did=? FOR SHARE');
        $check->execute([$owner,$state['did']]);
        if (!$check->fetchColumn()) throw new RuntimeException('Bluesky connection changed');
        $sql = str_replace(['$1','$2','$3','$4','$5','$6','$7'], '?', file_get_contents(__DIR__.'/sql/inbox-push.sql'));
        $insert = $db->prepare($sql);
        foreach ($alerts as [$at,$key]) {
            $insert->execute([0,$owner,'bsky_dm',hexdec(substr($key,0,15)),$at,$key,'dm']);
        }
        ap_bsky_chat_save_state($owner,$state);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw new RuntimeException('Bluesky DM delivery checkpoint deferred');
    }
}
