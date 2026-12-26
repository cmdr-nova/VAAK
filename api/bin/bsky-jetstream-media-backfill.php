#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair for Bluesky posts that arrived through Jetstream before
 * blob-built embeds, so Home shows their images, video and link thumbnails.
 * Rewrites only bsky_posts rows with no embed_json. No network calls; the
 * thin-media warm worker later swaps in the AppView view and its labels.
 *
 * Not installed as cron and not run by deploy. Run --dry-run first.
 *
 *   php api/bin/bsky-jetstream-media-backfill.php --days=3 --dry-run
 *   php api/bin/bsky-jetstream-media-backfill.php --days=3
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$days = 3;
$limit = 5000;
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = max(1, min(90, (int) $m[1]));
        continue;
    }
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(50000, (int) $m[1]));
        continue;
    }
    fwrite(STDERR, "Usage: bsky-jetstream-media-backfill.php [--days=3] [--limit=5000] [--dry-run]\n");
    exit(1);
}

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-db.php';
require_once dirname(__DIR__) . '/ap-auth.php';
require_once dirname(__DIR__) . '/ap-bsky.php';

$r = ap_bsky_jetstream_media_backfill($days, $limit, $dryRun);
fwrite(STDOUT, sprintf(
    "bsky-jetstream-media-backfill days=%d dry_run=%d scanned=%d repaired=%d no_media=%d\n",
    $days,
    $dryRun ? 1 : 0,
    $r['scanned'],
    $r['repaired'],
    $r['no_media']
));
foreach ($r['sample'] as $uri) {
    fwrite(STDOUT, "  {$uri}\n");
}

/**
 * Give Jetstream rows stored before blob-built embeds their media URLs.
 * Those rows have no embed_json, so Home painted the text alone (or a
 * "Bluesky post" link card when the post was media only). Opt-in only:
 * api/bin/bsky-jetstream-media-backfill.php.
 *
 * @return array{scanned:int,repaired:int,no_media:int,dry_run:bool,sample:list<string>}
 */
function ap_bsky_jetstream_media_backfill(int $days, int $limit, bool $dryRun): array
{
    $out = ['scanned' => 0, 'repaired' => 0, 'no_media' => 0, 'dry_run' => $dryRun, 'sample' => []];
    ap_bsky_posts_migrate();
    $st = ap_db()->prepare(
        "SELECT bsky_uri, author_did, raw_json FROM bsky_posts
         WHERE embed_json IS NULL AND indexed_at >= ? AND raw_json LIKE '%\"embed\":{%'
         ORDER BY indexed_at DESC LIMIT ?"
    );
    $st->bindValue(1, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(2, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $upd = ap_db()->prepare('UPDATE bsky_posts SET embed_json = ?, raw_json = ? WHERE bsky_uri = ? AND embed_json IS NULL');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out['scanned']++;
        $raw = json_decode((string) ($row['raw_json'] ?? ''), true);
        $synth = is_array($raw)
            ? ap_bsky_record_embed_synth_compact($raw['record']['embed'] ?? null, (string) ($row['author_did'] ?? ''))
            : null;
        if ($synth === null) {
            $out['no_media']++;
            continue;
        }
        $out['repaired']++;
        if (count($out['sample']) < 10) {
            $out['sample'][] = (string) $row['bsky_uri'];
        }
        if ($dryRun) {
            continue;
        }
        $raw['embed'] = $synth;
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $upd->execute([json_encode($synth, $flags), json_encode($raw, $flags), (string) $row['bsky_uri']]);
    }
    return $out;
}
