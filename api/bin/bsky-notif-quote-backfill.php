#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair for Bluesky reply / mention notifications that quote a post
 * (often the author's own) but were stored before ingest kept the quote.
 * Re-reads those posts from the public AppView, appends the quote line,
 * caches the quoted post, and clears the owner's notification cache.
 *
 * Not installed as cron and not run by deploy. Run --dry-run first.
 *
 *   php api/bin/bsky-notif-quote-backfill.php --user=cmdr_nova --days=7 --dry-run
 *   php api/bin/bsky-notif-quote-backfill.php --user=cmdr_nova --days=7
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
    fwrite(STDERR, "Usage: bsky-notif-quote-backfill.php --user=NAME [--days=7] [--limit=200] [--dry-run]\n");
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

$r = ap_bsky_notification_quotes_backfill((int) $owner['id'], $days, $limit, $dryRun);
fwrite(STDOUT, sprintf(
    "bsky-notif-quote-backfill user=%s days=%d dry_run=%d rows=%d fetched=%d quoting=%d updated=%d ids=%s\n",
    $user,
    $days,
    $dryRun ? 1 : 0,
    $r['rows'],
    $r['fetched'],
    $r['quoting'],
    $r['updated'],
    $r['ids'] === [] ? 'none' : implode(',', $r['ids'])
));

/**
 * Repair Bluesky reply / mention notifications stored before ingest kept the
 * post they quote. Re-reads those posts from the public AppView, appends the
 * "↪ QT <url>" line and caches the quoted post so the card paints it.
 * Opt-in only: api/bin/bsky-notif-quote-backfill.php.
 *
 * @return array{rows:int,fetched:int,quoting:int,updated:int,dry_run:bool,ids:list<int>}
 */
function ap_bsky_notification_quotes_backfill(int $ownerUserId, int $days, int $limit, bool $dryRun): array
{
    $out = ['rows' => 0, 'fetched' => 0, 'quoting' => 0, 'updated' => 0, 'dry_run' => $dryRun, 'ids' => []];
    if ($ownerUserId < 1) {
        return $out;
    }
    $st = ap_db()->prepare(
        "SELECT id, activity_id, content FROM mentions
         WHERE owner_user_id = ? AND deleted_at IS NULL AND created_at >= ?
           AND activity_type = 'Create' AND activity_id LIKE 'at://%/app.bsky.feed.post/%'
           AND content NOT LIKE '%↪ QT%'
         ORDER BY id DESC LIMIT ?"
    );
    $st->bindValue(1, $ownerUserId, PDO::PARAM_INT);
    $st->bindValue(2, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(3, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $at = trim((string) ($row['activity_id'] ?? ''));
        if (preg_match('~^at://did:[^/\s]+/app\.bsky\.feed\.post/[A-Za-z0-9._:\~-]+$~D', $at)) {
            $rows[$at][] = ['id' => (int) $row['id'], 'content' => (string) ($row['content'] ?? '')];
        }
    }
    $out['rows'] = array_sum(array_map('count', $rows));
    $notifs = [];
    $upd = ap_db()->prepare('UPDATE mentions SET content = ? WHERE id = ? AND owner_user_id = ?');
    foreach (array_chunk(array_keys($rows), 25) as $chunk) {
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', ['uris' => implode(',', $chunk)], null, null, 8);
        if (empty($got['ok']) || !is_array($got['json']['posts'] ?? null)) {
            continue;
        }
        foreach ($got['json']['posts'] as $post) {
            $uri = is_array($post) ? (string) ($post['uri'] ?? '') : '';
            if (!isset($rows[$uri]) || !is_array($post['record'] ?? null)) {
                continue;
            }
            $out['fetched']++;
            $quoted = ap_bsky_record_quoted_post_uri($post['record']);
            if ($quoted === null) {
                continue;
            }
            $out['quoting']++;
            $notifs[] = ['reason' => 'reply', 'record' => $post['record']];
            $line = '↪ QT ' . ap_bsky_https_url_from_at_uri($quoted, null);
            foreach ($rows[$uri] as $row) {
                $out['ids'][] = $row['id'];
                if ($dryRun) {
                    continue;
                }
                $text = trim($row['content']);
                $upd->execute([$text !== '' ? ($text . "\n\n" . $line) : $line, $row['id'], $ownerUserId]);
                $out['updated']++;
            }
        }
    }
    if (!$dryRun && $notifs !== []) {
        foreach (array_chunk($notifs, 50) as $chunk) {
            ap_bsky_notification_subjects_warm($ownerUserId, $chunk);
        }
        ap_notification_projection_invalidate_owner($ownerUserId);
    }
    sort($out['ids']);
    return $out;
}
