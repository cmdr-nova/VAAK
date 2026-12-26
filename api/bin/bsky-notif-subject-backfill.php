#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair for Bluesky like / repost notifications whose post never
 * reached the bsky_posts cache (rows stored before ingest warmed subjects).
 * Fetches the missing posts, imports the owner's own appview-only posts,
 * fills the placeholder text, and clears the owner's notification cache.
 *
 * Not installed as cron and not run by deploy. Run --dry-run first.
 *
 *   php api/bin/bsky-notif-subject-backfill.php --user=cmdr_nova --days=7 --dry-run
 *   php api/bin/bsky-notif-subject-backfill.php --user=cmdr_nova --days=7
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$user = '';
$days = 7;
$limit = 200;
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (preg_match('/^--user=([A-Za-z][A-Za-z0-9_]{1,29})$/', $arg, $m)) {
        $user = $m[1];
        continue;
    }
    if (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = max(1, min(90, (int) $m[1]));
        continue;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(500, (int) $m[1]));
        continue;
    }
    fwrite(STDERR, "Unknown argument: {$arg}\n");
    exit(1);
}
if ($user === '') {
    fwrite(STDERR, "Usage: bsky-notif-subject-backfill.php --user=NAME [--days=7] [--limit=200] [--dry-run]\n");
    exit(1);
}

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-bsky.php';

$owner = ap_local_user_by_username($user);
if (!is_array($owner) || (int) ($owner['id'] ?? 0) < 1) {
    fwrite(STDERR, "No active user {$user}\n");
    exit(1);
}
if (ap_bsky_session_row((int) $owner['id']) === null) {
    fwrite(STDERR, "{$user} has no Bluesky session\n");
    exit(1);
}

$r = ap_bsky_notification_subjects_backfill((int) $owner['id'], $days, $limit, $dryRun);
fwrite(STDOUT, sprintf(
    "bsky-notif-subject-backfill user=%s days=%d dry_run=%d rows=%d subjects=%d cached_before=%d fetched=%d text_updated=%d non_post=%d still_missing=%s\n",
    $user,
    $days,
    $dryRun ? 1 : 0,
    $r['rows'],
    $r['subjects'],
    $r['cached_before'],
    $r['fetched'],
    $r['text_updated'],
    $r['non_post'],
    $r['still_missing'] === [] ? 'none' : implode(',', $r['still_missing'])
));

/**
 * Repair Bluesky like / repost notifications stored before subjects were
 * warmed at ingest. The poller only re-reads the newest page, so an older row
 * whose subject never reached bsky_posts keeps painting "Bluesky post" (or
 * nothing). Opt-in only: api/bin/bsky-notif-subject-backfill.php.
 *
 * @return array{rows:int,subjects:int,cached_before:int,fetched:int,text_updated:int,still_missing:list<int>,dry_run:bool}
 */
function ap_bsky_notification_subjects_backfill(int $ownerUserId, int $days, int $limit, bool $dryRun): array
{
    $out = ['rows' => 0, 'subjects' => 0, 'cached_before' => 0, 'fetched' => 0,
        'text_updated' => 0, 'non_post' => 0, 'still_missing' => [], 'dry_run' => $dryRun];
    if ($ownerUserId < 1) {
        return $out;
    }
    ap_bsky_posts_migrate();
    $st = ap_db()->prepare(
        "SELECT id, object_id, activity_id, activity_type, content FROM mentions
         WHERE owner_user_id = ? AND deleted_at IS NULL AND created_at >= ?
           AND activity_type IN ('Like', 'Announce') AND object_id LIKE 'https://bsky.app/profile/%'
         ORDER BY id DESC LIMIT ?"
    );
    $st->bindValue(1, $ownerUserId, PDO::PARAM_INT);
    $st->bindValue(2, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(3, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    $want = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $url = preg_replace('~#(like|reblog)-[a-z0-9]+$~i', '', (string) ($row['object_id'] ?? ''));
        $at = ap_bsky_at_uri_from_any_url((string) $url);
        if (!is_string($at) || !str_starts_with($at, 'at://')) {
            // A like / repost of a custom feed (or list, starter pack) was
            // stored with a bare profile link before ingest knew those.
            if (ap_bsky_notification_non_post_backfill_row($ownerUserId, $row, $dryRun)) {
                $out['non_post']++;
            } else {
                $out['still_missing'][] = (int) $row['id'];
            }
            continue;
        }
        $rows[] = ['id' => (int) $row['id'], 'at' => $at, 'content' => (string) ($row['content'] ?? '')];
        $want[$at] = (string) ($row['activity_type'] ?? '') === 'Announce' ? 'repost' : 'like';
    }
    $out['rows'] = count($rows) + count($out['still_missing']) + $out['non_post'];
    $out['subjects'] = count($want);
    if ($want === []) {
        if ($out['non_post'] > 0 && !$dryRun) {
            ap_notification_projection_invalidate_owner($ownerUserId);
        }
        return $out;
    }
    $uris = array_keys($want);
    $ph = implode(',', array_fill(0, count($uris), '?'));
    $cached = ap_db()->prepare("SELECT bsky_uri FROM bsky_posts WHERE bsky_uri IN ($ph)");
    $cached->execute($uris);
    $out['cached_before'] = count($cached->fetchAll(PDO::FETCH_COLUMN) ?: []);
    if ($dryRun) {
        return $out;
    }
    // The warm helper fetches at most 50 subjects per call; feed it in pages.
    foreach (array_chunk($uris, 50) as $chunk) {
        $notifs = [];
        foreach ($chunk as $at) {
            $notifs[] = ['reason' => $want[$at], 'reasonSubject' => $at];
        }
        $out['fetched'] += ap_bsky_notification_subjects_warm($ownerUserId, $notifs);
    }
    $upd = ap_db()->prepare('UPDATE mentions SET content = ? WHERE id = ? AND owner_user_id = ?');
    foreach ($rows as $row) {
        $preview = ap_bsky_subject_post_preview_text($row['at'], $ownerUserId);
        if ($preview === '') {
            $out['still_missing'][] = $row['id'];
            continue;
        }
        if (in_array($row['content'], ['liked your Bluesky post', 'boosted your Bluesky post', ''], true)) {
            $upd->execute([$preview, $row['id'], $ownerUserId]);
            $out['text_updated']++;
        }
    }
    // Cached notification pages still hold the empty paint.
    ap_notification_projection_invalidate_owner($ownerUserId);
    sort($out['still_missing']);
    return $out;
}

/**
 * One stored like / repost row whose object_id is a bare profile link: read
 * the like / repost record from the liker's PDS to learn its subject. When
 * that subject is a feed, list, starter pack or labeler, point the row at
 * its bsky.app page and give it a label body. False for anything else.
 *
 * @param array<string,mixed> $row id, object_id, activity_id, content
 */
function ap_bsky_notification_non_post_backfill_row(int $ownerUserId, array $row, bool $dryRun): bool
{
    $objectId = (string) ($row['object_id'] ?? '');
    if (!preg_match('~^https://bsky\.app/profile/[^/#?]+(#(?:like|reblog)-[a-z0-9]+)?$~i', $objectId, $om)) {
        return false;
    }
    $activity = trim((string) ($row['activity_id'] ?? ''));
    if (!preg_match('~^at://did:[^/]+/app\.bsky\.feed\.(like|repost)/[^/\s]+$~', $activity)) {
        return false;
    }
    $rec = ap_bsky_get_record_direct($activity);
    $subject = trim((string) ($rec['value']['subject']['uri'] ?? ''));
    $label = $subject !== '' ? ap_bsky_notification_non_post_subject_label($subject) : '';
    if (empty($rec['ok']) || $label === '') {
        return false;
    }
    if ($dryRun) {
        return true;
    }
    $newObject = ap_bsky_https_url_from_at_uri($subject, null) . ($om[1] ?? '');
    $content = (string) ($row['content'] ?? '');
    $newContent = in_array($content, ['liked your Bluesky post', 'boosted your Bluesky post', ''], true) ? $label : $content;
    ap_db()->prepare('UPDATE mentions SET object_id = ?, content = ? WHERE id = ? AND owner_user_id = ?')
        ->execute([$newObject, $newContent, (int) $row['id'], $ownerUserId]);
    return true;
}
