<?php
/**
 * Emoji reactions.
 *
 * Sending: VAAK reacts the way Misskey does, with a Like that carries the
 * emoji in `content` and `_misskey_reaction`. Misskey, Sharkey, Pleroma,
 * Akkoma and Wafrn show the emoji; Mastodon, which ignores those fields,
 * shows a plain like. So a reaction is a like with an emoji on it: the
 * account's own emoji sits in masto_favourites.emoji ('' = plain like).
 *
 * Receiving: an EmojiReact, or a Like carrying an emoji, is stored as a
 * `mentions` row with activity_type 'EmojiReact' and the emoji as content
 * (custom :shortcode: emoji are cached under the reactor's host). The Rust
 * notification painters show it as "reacted 🔥 to your post".
 */

declare(strict_types=1);

/**
 * One Unicode emoji (with skin tones, ZWJ sequences, flags and keycaps),
 * or null. Text, HTML and long strings are refused.
 */
function ap_reaction_emoji_normalize(mixed $raw): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $s = trim($raw);
    if ($s === '' || strlen($s) > 48 || !mb_check_encoding($s, 'UTF-8')) {
        return null;
    }
    $ok = preg_match(
        '/^(?:\p{Regional_Indicator}{2}|[#*0-9]\x{FE0F}?\x{20E3}|\p{Extended_Pictographic}[\x{FE0F}\x{1F3FB}-\x{1F3FF}]*(?:\x{200D}\p{Extended_Pictographic}[\x{FE0F}\x{1F3FB}-\x{1F3FF}]*)*)$/u',
        $s
    );
    return $ok === 1 ? $s : null;
}

/** A remote custom emoji name (:blobcat: or blobcat@host), or null. */
function ap_reaction_shortcode_normalize(mixed $raw): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $s = trim($raw);
    if (preg_match('/^:([A-Za-z0-9_+\-]{1,64})(?:@[A-Za-z0-9.\-]{1,253})?:$/', $s, $m) === 1) {
        return ':' . $m[1] . ':';
    }
    return null;
}

/**
 * The emoji an incoming Like / EmojiReact carries, or null for a plain like.
 * Misskey puts it in `_misskey_reaction` (and `content`), Pleroma/Akkoma and
 * Wafrn in `content` of an EmojiReact.
 */
function ap_reaction_from_activity(array $activity): ?string
{
    foreach (['content', '_misskey_reaction'] as $key) {
        $raw = $activity[$key] ?? null;
        if (!is_string($raw)) {
            continue;
        }
        $raw = trim(strip_tags($raw));
        $emoji = ap_reaction_emoji_normalize($raw) ?? ap_reaction_shortcode_normalize($raw);
        if ($emoji !== null) {
            return $emoji;
        }
    }
    return null;
}

/**
 * Record the account's own reaction on a liked post ('' = plain like, which
 * drops the row). Rows live in masto_favourite_reactions, beside the
 * masto_favourites row for the same post.
 */
function ap_masto_favourite_set_emoji(int $ownerUserId, string $statusId, string $objectId, string $emoji): void
{
    if ($ownerUserId < 1 || $statusId === '') {
        return;
    }
    if (function_exists('ap_masto_canonical_interaction_keys')) {
        $keys = ap_masto_canonical_interaction_keys($statusId, $objectId);
        $statusId = $keys['status_id'] !== '' ? $keys['status_id'] : $statusId;
        $objectId = $keys['object_id'];
    }
    try {
        if ($emoji === '') {
            ap_db()->prepare('DELETE FROM masto_favourite_reactions WHERE owner_user_id = ? AND status_id = ?')
                ->execute([$ownerUserId, $statusId]);
            return;
        }
        ap_db()->prepare(
            'INSERT INTO masto_favourite_reactions (owner_user_id, status_id, object_id, emoji, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (owner_user_id, status_id) DO UPDATE SET
               object_id = excluded.object_id, emoji = excluded.emoji, updated_at = excluded.updated_at'
        )->execute([$ownerUserId, $statusId, $objectId, $emoji, gmdate('c')]);
    } catch (Throwable $e) {
        // Before the migration runs: the reaction still federates, VAAK just
        // shows a heart for it.
        error_log('[ap-reactions] set emoji: ' . $e->getMessage());
    }
}

/** The account's own reaction on a post, '' for a plain like or none. */
function ap_masto_favourite_emoji(int $ownerUserId, string $statusId): string
{
    if ($ownerUserId < 1 || $statusId === '') {
        return '';
    }
    try {
        $st = ap_db()->prepare('SELECT emoji FROM masto_favourite_reactions WHERE owner_user_id = ? AND status_id = ?');
        $st->execute([$ownerUserId, $statusId]);
        $v = $st->fetchColumn();
        return is_string($v) ? $v : '';
    } catch (Throwable $e) {
        return '';
    }
}
