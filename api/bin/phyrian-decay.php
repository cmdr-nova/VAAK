#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Batch Phyrian resonance decay for imprinted players.
 *
 * Lazy decay also runs on page load; this cron keeps offline players honest.
 *
 * Usage:
 *   sudo -u www-data env AP_DB_DSN='pgsql:dbname=novalandia' \
 *     php api/bin/phyrian-decay.php
 *   php api/bin/phyrian-decay.php --limit=500
 */

if (PHP_SAPI !== 'cli') exit(1);

$opts = getopt('', ['limit:', 'help']);
if (isset($opts['help'])) {
    fwrite(STDOUT, "phyrian-decay.php [--limit=500]\n");
    exit(0);
}
$limit = isset($opts['limit']) ? max(1, min(2000, (int) $opts['limit'])) : 500;

if (getenv('AP_DB_DSN') === false || getenv('AP_DB_DSN') === '') {
    putenv('AP_DB_DSN=pgsql:dbname=novalandia');
    $_ENV['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
    $_SERVER['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
}

$apiDir = dirname(__DIR__);
require_once $apiDir . '/ap-worker-lock.php';
ap_worker_cli_max_runtime(
    ap_worker_cli_seconds_from_env('VAAK_PHYRIAN_DECAY_MAX_SECONDS', 540, 60, 3600),
    'phyrian_decay'
);
require $apiDir . '/ap-db.php';
require_once $apiDir . '/ap-phyrian.php';

require_once $apiDir . '/ap-rust-worker-bridge.php';

$started = microtime(true);
ap_phyrian_migrate();
$db = ap_db();
// Claude: verified OpenSim links are authoritative. A missing link table
// must fail the timer, never imply that the entire grid is unlinked.
$identity = $db->query("SELECT pg_backend_pid(), 'phyrian_players'::regclass::oid,
    'phyrian_bridge_links'::regclass::oid")->fetch(PDO::FETCH_NUM);
$result = ap_rust_worker_exchange('phyrian-decay', [
    '--backend', (string)$identity[0], '--table', (string)$identity[1],
    '--links', (string)$identity[2], '--limit', (string)$limit,
], static fn() => throw new RuntimeException('Unexpected decay operation'));
if ($result === null) {
    // Older or disabled binary. Match Rust's atomic transaction and row locks.
    $sql = file_get_contents($apiDir . '/sql/phyrian-decay.sql');
    if (!$sql) throw new RuntimeException('Missing Phyrian decay SQL');
    $query = $db->prepare(strtr($sql, ['$1'=>'?', '$2'=>'?', '$3'=>'?']));
    $query->execute([$limit, AP_PHYRIAN_DECAY_GRACE_SECONDS, AP_PHYRIAN_DAILY_DECAY]);
    $result = $query->fetch(PDO::FETCH_ASSOC);
}
$ms = (int) round((microtime(true) - $started) * 1000);
fwrite(
    STDOUT,
    sprintf(
        "phyrian-decay scanned=%d changed=%d ms=%d daily=%d\n",
        (int) ($result['scanned'] ?? 0),
        (int) ($result['changed'] ?? 0),
        $ms,
        defined('AP_PHYRIAN_DAILY_DECAY') ? (int) AP_PHYRIAN_DAILY_DECAY : 5
    )
);
exit(0);
