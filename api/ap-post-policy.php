<?php
/**
 * Per-post reply and quote controls.
 *
 * The composer (and the Mastodon API's quote_approval_policy) can narrow or
 * widen who may reply to or quote one post, instead of the account-wide
 * setting under Settings > Profile. The choice:
 *  - goes out in the Note's interactionPolicy (GoToSocial / FEP-044f, which
 *    Mastodon 4.5+ reads for quotes),
 *  - is checked when a QuoteRequest arrives (ap_handle_quote_request),
 *  - and is mirrored to Bluesky as a threadgate (replies) and a postgate
 *    (quotes) when the post is crossposted.
 * A post without a row follows the account setting, as before.
 */

declare(strict_types=1);

const AP_POST_POLICIES = ['anyone', 'followers', 'nobody'];

/** 'anyone' | 'followers' | 'nobody', or null for "use the account setting". */
function ap_post_policy_normalize(mixed $raw): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $v = strtolower(trim($raw));
    // Mastodon's quote_approval_policy names.
    $v = match ($v) {
        'public' => 'anyone',
        'followers' => 'followers',
        'nobody' => 'nobody',
        default => $v,
    };
    return in_array($v, AP_POST_POLICIES, true) ? $v : null;
}

/**
 * The choice for the post being published in this request. Set by the
 * composer and the Mastodon API right before ap_publish_status_text, and
 * cleared after it.
 *
 * @param array{reply?:?string,quote?:?string}|null $choice
 */
function ap_post_policy_pending_set(?array $choice): void
{
    if ($choice === null) {
        unset($GLOBALS['ap_post_policy_pending']);
        return;
    }
    $reply = ap_post_policy_normalize($choice['reply'] ?? null);
    $quote = ap_post_policy_normalize($choice['quote'] ?? null);
    if ($reply === null && $quote === null) {
        unset($GLOBALS['ap_post_policy_pending']);
        return;
    }
    $GLOBALS['ap_post_policy_pending'] = ['reply' => $reply, 'quote' => $quote];
}

/** @return array{reply:?string,quote:?string}|null */
function ap_post_policy_pending(): ?array
{
    $p = $GLOBALS['ap_post_policy_pending'] ?? null;
    return is_array($p) ? $p : null;
}

/** AS2 audience list for one policy value. */
function ap_post_policy_audience(string $policy): array
{
    return match ($policy) {
        'followers' => ['https://www.w3.org/ns/activitystreams#Followers'],
        'nobody' => [],
        default => ['https://www.w3.org/ns/activitystreams#Public'],
    };
}

/**
 * interactionPolicy for a new Note: the pending per-post choice over the
 * account setting.
 *
 * @param array{reply_policy?:string,quote_policy?:string} $account
 */
function ap_post_policy_interaction_doc(array $account, ?array $pending): array
{
    $reply = $pending['reply'] ?? null;
    $quote = $pending['quote'] ?? null;
    $reply = $reply ?? (ap_post_policy_normalize($account['reply_policy'] ?? null) ?? 'anyone');
    $quote = $quote ?? (ap_post_policy_normalize($account['quote_policy'] ?? null) ?? 'anyone');
    return [
        'canReply' => ['automaticApproval' => ap_post_policy_audience($reply)],
        'canQuote' => ['automaticApproval' => ap_post_policy_audience($quote)],
    ];
}

/** Store the per-post choice for a published note (account setting filled in). */
function ap_post_policy_save(string $noteId, string $ownerActorId, array $pending, array $account): void
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '' || !str_starts_with($noteId, 'https://')) {
        return;
    }
    $reply = ap_post_policy_normalize($pending['reply'] ?? null)
        ?? ap_post_policy_normalize($account['reply_policy'] ?? null) ?? 'anyone';
    $quote = ap_post_policy_normalize($pending['quote'] ?? null)
        ?? ap_post_policy_normalize($account['quote_policy'] ?? null) ?? 'anyone';
    try {
        ap_db()->prepare(
            'INSERT INTO post_interaction_policies (note_id, owner_actor_id, reply_policy, quote_policy, created_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (note_id) DO UPDATE SET reply_policy = excluded.reply_policy, quote_policy = excluded.quote_policy'
        )->execute([$noteId, rtrim($ownerActorId, '/'), $reply, $quote, gmdate('c')]);
    } catch (Throwable $e) {
        // Before the migration: the Note still carries the policy.
        error_log('[ap-post-policy] save: ' . $e->getMessage());
    }
}

/** @return array{reply:string,quote:string}|null the post's own choice, if it has one */
function ap_post_policy_for_note(string $noteId): ?array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return null;
    }
    try {
        $st = ap_db()->prepare('SELECT reply_policy, quote_policy FROM post_interaction_policies WHERE note_id = ?');
        $st->execute([$noteId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    return [
        'reply' => ap_post_policy_normalize($row['reply_policy'] ?? null) ?? 'anyone',
        'quote' => ap_post_policy_normalize($row['quote_policy'] ?? null) ?? 'anyone',
    ];
}

/** Read the choice at publish time, including account defaults frozen in the Note. */
function ap_post_policy_for_mirror(string $noteId): array
{
    $noteId = rtrim($noteId, '/');
    $policy = ap_post_policy_for_note($noteId);
    if ($policy !== null) {
        return $policy;
    }
    $st = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id IN (?, ?) LIMIT 1');
    $st->execute([$noteId, $noteId . '/']);
    $create = json_decode((string) $st->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($create['object'] ?? null)) {
        throw new RuntimeException('Missing outbox Note');
    }
    $doc = $create['object']['interactionPolicy'] ?? [];
    $policy = [];
    foreach (['reply' => 'canReply', 'quote' => 'canQuote'] as $action => $field) {
        if (!isset($doc[$field])) {
            $policy[$action] = 'anyone'; // Legacy Notes omit one or both controls.
            continue;
        }
        $policy[$action] = match ($doc[$field]['automaticApproval'] ?? null) {
            ap_post_policy_audience('anyone') => 'anyone',
            ap_post_policy_audience('followers') => 'followers',
            [] => 'nobody',
            default => throw new RuntimeException('Unsupported interaction audience'),
        };
    }
    return $policy;
}

/**
 * Bluesky records that carry the choice for one segment:
 * a threadgate for replies, a postgate for quotes. Bluesky has no
 * "followers can quote", so followers-only quoting turns quotes off there.
 *
 * @return list<array{collection:string,record:array<string,mixed>}>
 */
function ap_post_policy_bsky_records(string $atUri, array $policy, bool $isReply): array
{
    if (!preg_match('#^at://did:[^/]+/app\.bsky\.feed\.post/[A-Za-z0-9._:~-]+$#', $atUri)) {
        return [];
    }
    $now = gmdate('Y-m-d\TH:i:s.000\Z');
    $out = [];
    $reply = (string) ($policy['reply'] ?? 'anyone');
    // A threadgate only works on a thread's root post.
    if (!$isReply && $reply !== 'anyone') {
        $out[] = ['collection' => 'app.bsky.feed.threadgate', 'record' => [
            '$type' => 'app.bsky.feed.threadgate',
            'post' => $atUri,
            'allow' => $reply === 'followers' ? [['$type' => 'app.bsky.feed.threadgate#followerRule']] : [],
            'createdAt' => $now,
        ]];
    }
    if ((string) ($policy['quote'] ?? 'anyone') !== 'anyone') {
        $out[] = ['collection' => 'app.bsky.feed.postgate', 'record' => [
            '$type' => 'app.bsky.feed.postgate',
            'post' => $atUri,
            'embeddingRules' => [['$type' => 'app.bsky.feed.postgate#disableRule']],
            'createdAt' => $now,
        ]];
    }
    return $out;
}
