#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair for Wafrn 3D model posts stored before VAAK kept .glb
 * attachments (before PR #519). Those rows show Wafrn's "View this post on
 * app.wafrn.net to see the 3D model" line and no model. This refetches each
 * one once; the fresh copy keeps the .glb and drops the notice line.
 * Opening such a post repairs it too; this catches the ones nobody opened
 * (for example the ones only shown as quotes).
 *
 * Not installed as cron and not run by deploy. --dry-run lists, no network.
 *
 *   php api/bin/model-notice-backfill.php --days=14 --dry-run
 *   php api/bin/model-notice-backfill.php --days=14
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$days = 14;
$limit = 200;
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
        $limit = max(1, min(2000, (int) $m[1]));
        continue;
    }
    fwrite(STDERR, "Usage: model-notice-backfill.php [--days=14] [--limit=200] [--dry-run]\n");
    exit(1);
}

// Production Postgres; CLI runs do not inherit PHP-FPM's env.
if (getenv('AP_DB_DSN') === false || getenv('AP_DB_DSN') === '') {
    putenv('AP_DB_DSN=pgsql:dbname=novalandia');
    $_ENV['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
    $_SERVER['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
}

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-db.php';
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-masto-entities.php';

$cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400);
$st = ap_db()->prepare(
    "SELECT id, object_id, summary, media_urls
       FROM events
      WHERE created_at >= ?
        AND type IN ('Create', 'Update')
        AND summary LIKE '%to see the 3D model%'
      ORDER BY id DESC
      LIMIT " . $limit
);
$st->execute([$cutoff]);

$seen = [];
$found = 0;
$fixed = 0;
$failed = 0;
while ($row = $st->fetch()) {
    $object = rtrim((string) ($row['object_id'] ?? ''), '/');
    if ($object === '' || isset($seen[$object]) || !ap_masto_event_needs_model_backfill($row)) {
        continue;
    }
    $seen[$object] = true;
    $found++;
    if ($dryRun) {
        echo "would refetch {$object}\n";
        continue;
    }
    $after = ap_masto_ensure_remote_note_event($object);
    if (is_array($after) && !ap_masto_event_needs_model_backfill($after)) {
        $fixed++;
        echo "fixed {$object}\n";
    } else {
        $failed++;
        echo "still missing the model {$object}\n";
    }
}
echo "model-notice-backfill: found={$found} fixed={$fixed} failed={$failed}" . ($dryRun ? ' (dry run)' : '') . "\n";
