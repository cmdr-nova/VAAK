<?php
/** Refresh the DID filter consumed by the shared Jetstream spooler. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude: the launcher is the only publisher. Never replace the live file
// before a successful worker exit. The spooler reads without taking this lock.
function ap_jetstream_wanted_refresh(PDO $db, string $dir): void
{
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('state directory');
    $lock = fopen($dir . '/wanted.lock', 'c');
    if (!$lock) throw new RuntimeException('filter lock');
    $stage = bin2hex(random_bytes(16));
    $tmp = "$dir/.wanted-$stage.tmp";
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
            if (!$busy) throw new RuntimeException('filter lock');
            echo "wanted-dids busy\n";
            return;
        }
        $result = null;
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && !$db->inTransaction()
            && str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:') && getenv('VAAK_RUST_JETSTREAM_WANTED') !== '0') {
            $identity = $db->query("SELECT pg_backend_pid(), 'bsky_sessions'::regclass::oid,
                concat_ws(',', 'ap_users'::regclass::oid, 'bsky_graph_sync'::regclass::oid)")->fetch(PDO::FETCH_NUM);
            $result = ap_rust_worker_exchange('jetstream-wanted', [
                '--backend', (string)$identity[0], '--table', (string)$identity[1],
                '--sources', (string)$identity[2], '--stage', $stage,
            ], static fn () => throw new RuntimeException('Unexpected filter operation'));
        }
        $engine = $result === null ? 'pdo' : 'rust';
        $result ??= ap_jetstream_wanted_fallback($db, $tmp);
        $count = $result['count'] ?? null;
        $bytes = $result['bytes'] ?? null;
        if (!is_int($count) || $count < 0 || !is_int($bytes) || $bytes < 3 || !is_file($tmp)
            || is_link($tmp) || filesize($tmp) !== $bytes || !rename($tmp, "$dir/wanted-dids.json")) {
            throw new RuntimeException('filter publication');
        }
        echo "wanted-dids=$count engine=$engine\n";
    } finally {
        if (is_file($tmp)) @unlink($tmp);
        fclose($lock);
    }
}

// SQLite diagnostics and pre-handshake rollback. Stream sorted rows to
// disk, retaining only the previous valid DID for deduplication.
function ap_jetstream_wanted_fallback(PDO $db, string $tmp): array
{
    require_once __DIR__ . '/ap-bsky.php';
    $sql = file_get_contents(__DIR__ . '/sql/jetstream-observers.sql');
    $order = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? '"C"' : 'BINARY';
    $st = $db->query("SELECT owner_did, did FROM ($sql) edges ORDER BY did COLLATE $order");
    $out = fopen($tmp, 'xb');
    if (!$out) throw new RuntimeException('filter staging');
    try {
        if (!chmod($tmp, 0600) || fwrite($out, '[') !== 1) throw new RuntimeException('filter start');
        $count = 0;
        $previous = null;
        while ($row = $st->fetch(PDO::FETCH_NUM)) {
            [$owner, $did] = $row;
            if ($previous === $did || !ap_bsky_jetstream_valid_did($owner) || !ap_bsky_jetstream_valid_did($did)) continue;
            $chunk = ($count ? ',' : '') . json_encode($did, JSON_THROW_ON_ERROR);
            if (fwrite($out, $chunk) !== strlen($chunk)) throw new RuntimeException('filter write');
            $previous = $did;
            $count++;
        }
        if (fwrite($out, "]\n") !== 2 || !fflush($out) || !fsync($out)) throw new RuntimeException('filter flush');
        return ['count'=>$count, 'bytes'=>ftell($out)];
    } finally {
        fclose($out);
    }
}

try {
    ap_jetstream_wanted_refresh(ap_db(), getenv('VAAK_JETSTREAM_STATE') ?: '/var/lib/mkultra/ap/jetstream');
} catch (Throwable $e) {
    fwrite(STDERR, 'wanted-dids refresh failed: ' . get_class($e) . "\n");
    exit(1);
}
