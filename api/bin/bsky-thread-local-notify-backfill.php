#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * List local replies since 2026-10-18 in Bluesky-origin threads that never
 * wrote a mentions row for the local parent or a locally mentioned user.
 *
 * Dry-run unless --apply is passed. Not installed as cron and not run by deploy.
 *
 *   php api/bin/bsky-thread-local-notify-backfill.php
 *   php api/bin/bsky-thread-local-notify-backfill.php --since=2026-10-18T00:00:00Z --limit=500
 *   php api/bin/bsky-thread-local-notify-backfill.php --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$apply = false;
$since = '2026-10-18T00:00:00Z';
$limit = 500;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
        continue;
    }
    if ($arg === '--dry-run') {
        $apply = false;
        continue;
    }
    if (preg_match('/^--since=(\d{4}-\d{2}-\d{2}(?:T[0-9:.+-]+)?)$/', $arg, $m)) {
        $since = $m[1];
        continue;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(2000, (int) $m[1]));
        continue;
    }
    fwrite(STDERR, "Unknown argument: {$arg}\n");
    exit(1);
}

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-inbox.php';

$report = ap_bsky_thread_local_notify_backfill($apply, $since, $limit);
fwrite(STDOUT, sprintf(
    "bsky-thread-local-notify-backfill since=%s dry_run=%d scanned=%d missing=%d applied=%d\n",
    $report['since'],
    $apply ? 0 : 1,
    $report['scanned'],
    count($report['missing']),
    $report['applied']
));
foreach ($report['missing'] as $row) {
    fwrite(STDOUT, sprintf(
        "%s actor=%s in_reply_to=%s recipients=%s\n",
        $row['note_id'],
        $row['actor'],
        $row['in_reply_to'],
        implode(',', $row['recipients'])
    ));
}

/**
 * Replies since $since whose Bluesky-side parent never produced a local
 * mentions row. Dry-run listing for api/bin/bsky-thread-local-notify-backfill.php.
 *
 * @return array{since:string,scanned:int,missing:list<array{note_id:string,actor:string,in_reply_to:string,recipients:list<string>}>,applied:int}
 */
function ap_bsky_thread_local_notify_backfill(bool $apply = false, string $since = '2026-10-18T00:00:00Z', int $limit = 500): array
{
    $since = trim($since) !== '' ? trim($since) : '2026-10-18T00:00:00Z';
    $limit = max(1, min(2000, $limit));
    $missing = [];
    $scanned = 0;
    $applied = 0;
    try {
        $st = ap_db()->prepare(
            'SELECT id, in_reply_to, raw_create_json, published FROM outbox_notes
             WHERE in_reply_to IS NOT NULL AND in_reply_to != \'\'
               AND published >= ?
             ORDER BY published ASC
             LIMIT ?'
        );
        $st->execute([$since, $limit]);
        $rows = $st->fetchAll() ?: [];
    } catch (Throwable $e) {
        return ['since' => $since, 'scanned' => 0, 'missing' => [], 'applied' => 0];
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $scanned++;
        $noteId = rtrim((string) ($row['id'] ?? ''), '/');
        $inReplyTo = trim((string) ($row['in_reply_to'] ?? ''));
        if ($noteId === '' || $inReplyTo === '' || !ap_reply_parent_is_bluesky_side($inReplyTo)) {
            continue;
        }
        $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
        if (!is_array($create)) {
            $create = [];
        }
        $object = is_array($create['object'] ?? null) ? $create['object'] : [];
        $actor = rtrim((string) ($create['actor'] ?? ''), '/');
        if ($actor === '' && preg_match('#^(https://mkultra\.monster/users/[A-Za-z0-9_]+)/notes/#', $noteId, $am)) {
            $actor = $am[1];
        }
        $tags = [];
        foreach ((array) ($object['tag'] ?? []) as $tag) {
            if (is_array($tag) && strcasecmp((string) ($tag['type'] ?? ''), 'Mention') === 0) {
                $tags[] = $tag;
            }
        }
        $content = (string) ($object['content'] ?? '');
        if ($content !== '' && preg_match_all('#https://mkultra\.monster/users/([A-Za-z0-9_]+)(?!/notes/)#', $content, $found)) {
            foreach ($found[1] as $key) {
                $href = 'https://mkultra.monster/users/' . $key;
                $tags[] = ['type' => 'Mention', 'href' => $href, 'name' => '@' . $key];
            }
        }
        $recipients = ap_publish_local_reply_recipient_actors($actor, $inReplyTo, $tags);
        $need = [];
        foreach ($recipients as $recipient) {
            $user = function_exists('ap_local_user_by_actor_id') ? ap_local_user_by_actor_id($recipient) : null;
            $uid = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
            if ($uid < 1) {
                continue;
            }
            try {
                $have = ap_db()->prepare(
                    'SELECT 1 FROM mentions WHERE owner_user_id = ? AND (object_id = ? OR object_id = ?) AND deleted_at IS NULL LIMIT 1'
                );
                $have->execute([$uid, $noteId, $noteId . '/']);
                if ($have->fetchColumn()) {
                    continue;
                }
            } catch (Throwable $e) {
                continue;
            }
            $need[] = $recipient;
        }
        if ($need === []) {
            continue;
        }
        $missing[] = [
            'note_id' => $noteId,
            'actor' => $actor,
            'in_reply_to' => $inReplyTo,
            'recipients' => $need,
        ];
        if ($apply && $create !== []) {
            $only = [];
            foreach ($tags as $tag) {
                $href = rtrim((string) ($tag['href'] ?? ''), '/');
                if (in_array($href, $need, true) || ap_publish_local_actor_from_note($inReplyTo) === $href) {
                    $only[] = $tag;
                }
            }
            // Parent author is resolved from inReplyTo, not from tags.
            ap_publish_notify_local_reply_participants($create, $actor, $inReplyTo, $only);
            $applied++;
        }
    }
    return ['since' => $since, 'scanned' => $scanned, 'missing' => $missing, 'applied' => $applied];
}
