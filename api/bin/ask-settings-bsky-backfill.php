#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Write each Bluesky-connected account's net.wafrn.feed.askSettings record
 * (or remove it when the account has Asks turned off), so Wafrn knows who
 * may send it Asks on Bluesky. Saves keep the record current after this;
 * the backfill only covers accounts that have not saved since the change.
 *
 * Dry run by default. --apply writes to Bluesky. Every connected account
 * unless --owner=N is given.
 *
 *   php api/bin/ask-settings-bsky-backfill.php
 *   php api/bin/ask-settings-bsky-backfill.php --apply
 *   php api/bin/ask-settings-bsky-backfill.php --owner=3 --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$apply = false;
$owner = 0;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif (preg_match('/^--owner=(\d+)$/', $arg, $m)) {
        $owner = (int) $m[1];
    } else {
        fwrite(STDERR, "Usage: ask-settings-bsky-backfill.php [--owner=N] [--apply]\n");
        exit(1);
    }
}

if (getenv('AP_DB_DSN') === false || getenv('AP_DB_DSN') === '') {
    putenv('AP_DB_DSN=pgsql:dbname=novalandia');
    $_ENV['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
    $_SERVER['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
}
if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-db.php';
require_once dirname(__DIR__) . '/ap-bsky.php';
require_once dirname(__DIR__) . '/ap-asks.php';

ap_asks_migrate();
$sql = 'SELECT DISTINCT s.owner_user_id, u.actor_key FROM bsky_sessions s JOIN ap_users u ON u.id = s.owner_user_id WHERE u.disabled_at IS NULL';
$params = [];
if ($owner > 0) {
    $sql .= ' AND s.owner_user_id = ?';
    $params[] = $owner;
}
$st = ap_db()->prepare($sql . ' ORDER BY s.owner_user_id');
$st->execute($params);
$failed = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
    $id = (int) $row['owner_user_id'];
    $key = (string) $row['actor_key'];
    $wanted = ap_ask_owner_accepts_asks($key) ? ap_ask_allow_from($id) : 'off';
    if (!$apply) {
        fwrite(STDOUT, sprintf("owner=%d @%s askSettings=%s (dry run)\n", $id, $key, $wanted));
        continue;
    }
    $res = ap_ask_bsky_settings_sync($id, true);
    if (empty($res['ok'])) $failed++;
    fwrite(STDOUT, sprintf("owner=%d @%s askSettings=%s %s\n", $id, $key, $wanted,
        !empty($res['ok']) ? 'ok' : ('failed: ' . (string) ($res['error'] ?? ''))));
}
exit($failed > 0 ? 1 : 0);
