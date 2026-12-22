<?php
/**
 * Emoji reactions that arrived before emoji reactions were kept (#611) were
 * stored as plain likes: the emoji was dropped and the row's content holds
 * the liked post's text. The only copy of the emoji left is the raw delivery
 * in ap_inbox_spool, which inbox-spool-drain.php keeps for 7 days.
 *
 * This reads those deliveries (Like or EmojiReact carrying content or
 * _misskey_reaction), and for each notification row with the same activity
 * id that is still a like, stores it the way the inbox does now:
 * activity_type EmojiReact, content = the emoji. Custom :shortcode: pictures
 * are cached from the activity's own tags (no network). Rows that were
 * undone (deleted_at) are left alone. Each touched owner's notification
 * projection is rebuilt.
 *
 * Dry run by default. Run as www-data from the app dir:
 *   php api/bin/emoji-reaction-backfill.php            # count only
 *   php api/bin/emoji-reaction-backfill.php --apply    # write
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/ap-db.php';
require_once dirname(__DIR__) . '/ap-reactions.php';

/**
 * The reaction a spooled delivery carries, or null.
 *
 * @return array{activity_id:string,actor:string,emoji:string,activity:array<string,mixed>}|null
 */
function emoji_backfill_parse(string $body): ?array
{
    $doc = json_decode($body, true);
    if (!is_array($doc)) {
        return null;
    }
    $type = (string) ($doc['type'] ?? '');
    if ($type !== 'Like' && $type !== 'EmojiReact') {
        return null;
    }
    $id = $doc['id'] ?? null;
    $actor = $doc['actor'] ?? null;
    if (is_array($actor)) {
        $actor = $actor['id'] ?? null;
    }
    if (!is_string($id) || $id === '' || !is_string($actor) || $actor === '') {
        return null;
    }
    $emoji = ap_reaction_from_activity($doc);
    if ($emoji === null) {
        return null;
    }
    return ['activity_id' => $id, 'actor' => $actor, 'emoji' => $emoji, 'activity' => $doc];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== realpath(__FILE__)) {
    return; // loaded by a smoke for emoji_backfill_parse()
}

$apply = in_array('--apply', $argv, true);
$db = ap_db();

$spool = $db->query(
    "SELECT body FROM ap_inbox_spool
     WHERE activity_type IN ('Like', 'EmojiReact')
       AND (body LIKE '%_misskey_reaction%' OR body LIKE '%\"content\"%')
     ORDER BY id"
);
$find = $db->prepare(
    "SELECT id, owner_user_id, activity_type, content FROM mentions
     WHERE activity_id = ? AND deleted_at IS NULL"
);
$fix = $db->prepare("UPDATE mentions SET activity_type = 'EmojiReact', content = ? WHERE id = ?");

$seen = 0;
$withEmoji = 0;
$matched = 0;
$already = 0;
$updated = 0;
$customs = 0;
$owners = [];
$byEmoji = [];
while (($row = $spool->fetch()) !== false) {
    $seen++;
    $r = emoji_backfill_parse((string) ($row['body'] ?? ''));
    if ($r === null) {
        continue;
    }
    $withEmoji++;
    $find->execute([$r['activity_id']]);
    foreach ($find->fetchAll() as $m) {
        $type = (string) ($m['activity_type'] ?? '');
        if ($type !== 'Like' && $type !== 'EmojiReact') {
            continue;
        }
        $matched++;
        if ($type === 'EmojiReact' && (string) ($m['content'] ?? '') === $r['emoji']) {
            $already++;
            continue;
        }
        $byEmoji[$r['emoji']] = ($byEmoji[$r['emoji']] ?? 0) + 1;
        if ($apply) {
            $fix->execute([$r['emoji'], (int) $m['id']]);
            $owners[(int) ($m['owner_user_id'] ?? 0)] = true;
            if (str_starts_with($r['emoji'], ':')) {
                try {
                    $customs += ap_remote_emoji_ingest_actor_doc($r['actor'], $r['activity']) > 0 ? 1 : 0;
                } catch (Throwable $e) {
                    // No picture: the :shortcode: shows as text.
                }
            }
        }
        $updated++;
    }
}
if ($apply) {
    foreach (array_keys($owners) as $owner) {
        ap_notification_projection_invalidate_owner($owner);
    }
}
arsort($byEmoji);
printf(
    "%s: deliveries=%d with_emoji=%d notification_rows=%d already_done=%d %s=%d custom_pictures=%d owners=%d\n",
    $apply ? 'applied' : 'dry run (add --apply to write)',
    $seen,
    $withEmoji,
    $matched,
    $already,
    $apply ? 'updated' : 'would_update',
    $updated,
    $customs,
    count($owners)
);
foreach (array_slice($byEmoji, 0, 12, true) as $emoji => $n) {
    echo "  $emoji $n\n";
}
