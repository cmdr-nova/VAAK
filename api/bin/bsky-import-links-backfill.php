#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair: posts made directly on Bluesky and imported as local notes
 * (vaakOrigin=bluesky) were stored with ap_plain_text_to_html, which ignored
 * the record's richtext facets. Shortened link text ("example.com/pa...")
 * stayed dead and mentions/tags were plain. This re-reads each post (bsky_posts
 * cache first, then the public AppView in batches of 25), rebuilds the HTML
 * from text + facets and clears the owner's timeline caches.
 *
 * It also repairs media: imports never wrote masto_media rows, so status
 * pages, notifications, link cards and Mastodon clients showed an image post
 * as its text alone (often just hashtags). Each import with attachments gets
 * CDN-pointing rows (no storage key) plus its alt text back. Posts AppView no
 * longer serves are repaired from the stored attachments, without alt text.
 *
 * And reply parents: a reply made on the Bluesky app to someone else's post
 * was imported with no in_reply_to, so it painted as a standalone post. Each
 * import whose record has a reply ref and a blank in_reply_to now gets its
 * parent (local twin, else the parent's bsky.app permalink).
 *
 * Not installed as cron and not run by deploy. Run --dry-run first.
 *
 *   php api/bin/bsky-import-links-backfill.php --user=cmdr_nova --dry-run
 *   php api/bin/bsky-import-links-backfill.php --user=cmdr_nova
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$user = '';
$limit = 10000;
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
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(20000, (int) $m[1]));
        continue;
    }
    fwrite(STDERR, "Unknown argument: {$arg}\n");
    exit(1);
}
if ($user === '') {
    fwrite(STDERR, "Usage: bsky-import-links-backfill.php --user=NAME [--limit=10000] [--dry-run]\n");
    exit(1);
}

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-bsky.php';
require_once dirname(__DIR__) . '/ap-masto-entities.php';

$owner = ap_local_user_by_username($user);
$ownerId = is_array($owner) ? (int) ($owner['id'] ?? 0) : 0;
if ($ownerId < 1) {
    fwrite(STDERR, "No active user {$user}\n");
    exit(1);
}
$actorId = ap_db_owner_actor_id_for_user_id($ownerId);
if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
    fwrite(STDERR, "No local actor for {$user}\n");
    exit(1);
}

$st = ap_db()->prepare(
    "SELECT id, raw_create_json FROM outbox_notes
     WHERE id LIKE ? ESCAPE '!' AND raw_create_json LIKE '%\"vaakOrigin\":\"bluesky\"%'
     ORDER BY published DESC LIMIT " . $limit
);
$st->execute([ap_outbox_prefix_pattern(rtrim($actorId, '/') . '/notes/')]);
$byUri = [];
$rows = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $rows++;
    $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
    $uri = is_array($create) ? trim((string) ($create['object']['blueskyUri'] ?? '')) : '';
    if (str_starts_with($uri, 'at://')) {
        $byUri[$uri] = (string) $row['id'];
    }
}

$posts = [];
$missing = [];
foreach (array_keys($byUri) as $uri) {
    $item = ap_bsky_post_item_by_uri($uri);
    if (is_array($item['post'] ?? null) && is_array($item['post']['record'] ?? null)) {
        $posts[$uri] = $item['post'];
    } else {
        $missing[] = $uri;
    }
}
$fetched = 0;
$failedBatches = 0;
$firstError = '';
foreach (array_chunk($missing, 25) as $chunk) {
    // getPosts wants repeated uris= params. A comma-joined value (or
    // http_build_query's uris[0]=) is rejected, which fetched nothing.
    $qs = implode('&', array_map(static fn(string $u): string => 'uris=' . rawurlencode($u), $chunk));
    $ch = curl_init(rtrim(AP_BSKY_PUBLIC_API, '/') . '/xrpc/app.bsky.feed.getPosts?' . $qs);
    if ($ch === false) {
        $failedBatches++;
        continue;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: ' . vaak_user_agent('Bluesky')],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($json['posts'] ?? null)) {
        $failedBatches++;
        if ($firstError === '') {
            $firstError = 'HTTP ' . $status . ' ' . ($curlError !== '' ? $curlError : substr(is_string($body) ? $body : '', 0, 200));
        }
        continue;
    }
    foreach ($json['posts'] as $post) {
        $uri = is_array($post) ? trim((string) ($post['uri'] ?? '')) : '';
        if ($uri !== '' && isset($byUri[$uri])) {
            $posts[$uri] = $post;
            $fetched++;
        }
    }
    usleep(200000);
}

$updated = [];
$mediaUpdated = [];
$replyUpdated = [];
$errors = 0;
foreach ($posts as $uri => $post) {
    $r = ap_bsky_repair_imported_note_reply($byUri[$uri], $post, $ownerId, $dryRun);
    if (empty($r['ok'])) {
        $errors++;
        continue;
    }
    if (!empty($r['updated'])) {
        $replyUpdated[] = $byUri[$uri] . ' -> ' . (string) ($r['in_reply_to'] ?? '');
    }
}
foreach ($posts as $uri => $post) {
    $r = ap_bsky_repair_imported_note_content($byUri[$uri], $post, $dryRun);
    if (empty($r['ok'])) {
        $errors++;
        continue;
    }
    if (!empty($r['updated'])) {
        $updated[] = $byUri[$uri];
    }
}
foreach ($byUri as $uri => $noteId) {
    $r = ap_bsky_repair_imported_note_media($noteId, $posts[$uri] ?? null, $ownerId, $dryRun);
    if (empty($r['ok'])) {
        $errors++;
        continue;
    }
    if (!empty($r['updated'])) {
        $mediaUpdated[] = $noteId;
    }
}
if (!$dryRun && ($updated !== [] || $mediaUpdated !== [] || $replyUpdated !== [])) {
    ap_timeline_cache_invalidate_owner($ownerId);
    if (function_exists('admin_tl_cache_clear')) {
        admin_tl_cache_clear();
    }
}

fwrite(STDOUT, sprintf(
    "bsky-import-links-backfill user=%s dry_run=%d imported_rows=%d with_uri=%d found=%d appview_fetched=%d failed_batches=%d %s=%d media_%s=%d reply_%s=%d errors=%d\n",
    $user,
    $dryRun ? 1 : 0,
    $rows,
    count($byUri),
    count($posts),
    $fetched,
    $failedBatches,
    $dryRun ? 'would_update' : 'updated',
    count($updated),
    $dryRun ? 'would_update' : 'updated',
    count($mediaUpdated),
    $dryRun ? 'would_update' : 'updated',
    count($replyUpdated),
    $errors
));
if ($firstError !== '') {
    fwrite(STDOUT, "  first AppView error: {$firstError}\n");
}
foreach (array_slice($updated, 0, 20) as $id) {
    fwrite(STDOUT, "  {$id}\n");
}
foreach (array_slice($mediaUpdated, 0, 20) as $id) {
    fwrite(STDOUT, "  media {$id}\n");
}
foreach (array_slice($replyUpdated, 0, 20) as $line) {
    fwrite(STDOUT, "  reply {$line}\n");
}
