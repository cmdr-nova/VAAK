<?php
/** Consume durable Jetstream JSONL segments into the shared Bluesky cache. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$stateDir = getenv('VAAK_JETSTREAM_STATE') ?: '/var/lib/mkultra/ap/jetstream';
$incoming = $stateDir . '/incoming';
$processing = $stateDir . '/processing';
if (!is_dir($incoming)) mkdir($incoming, 0750, true);
if (!is_dir($processing)) mkdir($processing, 0750, true);
$lock = fopen($stateDir . '/worker.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
$files = array_merge(glob($processing . '/*.jsonl') ?: [], glob($incoming . '/*.jsonl') ?: []);
// Jetstream only carries followed and own accounts. Once a minute the same
// run asks AppView about cached posts by everyone else (ap_bsky_gone_sweep).
// VAAK_BSKY_GONE_SWEEP=0 turns that off.
$sweepStamp = $stateDir . '/gone-sweep.stamp';
$sweepAge = is_file($sweepStamp) ? time() - (int) @filemtime($sweepStamp) : PHP_INT_MAX;
$sweepDue = getenv('VAAK_BSKY_GONE_SWEEP') !== '0' && ($sweepAge < 0 || $sweepAge >= 60);
// The timer fires every 5 seconds. Most runs find nothing, so check the spool
// before compiling the Bluesky libraries (about 0.1 s of CPU per run).
if ($files === [] && !$sweepDue) { flock($lock, LOCK_UN); fclose($lock); exit(0); }
if (!defined('AP_INBOX_LIB_ONLY')) define('AP_INBOX_LIB_ONLY', true);
require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-auth.php';
require_once __DIR__ . '/ap-bsky.php';
require_once __DIR__ . '/ap-rust-worker-bridge.php';
require_once __DIR__ . '/ap-bsky-jetstream-effects.php';
$rust = $files === [] ? null : ap_rust_worker_exchange('jetstream-ingest', [], static function (array $message): string {
    $line = base64_decode($message['event'], true);
    $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    try {
        $result = ap_bsky_jetstream_ingest_event($event, $message['op']);
        if (!empty($result['ok'])) return 'ok';
        if (!empty($result['ignored'])) return 'ignored';
    } catch (Throwable $e) {
        error_log('[ap-bsky-jetstream-worker] ' . $message['op'] . ' failed: ' . get_class($e));
    }
    return 'failed';
});
if ($rust !== null) {
    $done = $rust['processed'];
    $ignored = $rust['ignored'];
    $failed = $rust['failed'];
} else {
    // glob already sorts each list. Recover processing before incoming to avoid overwriting namesakes.
    $failedDir = $stateDir . '/failed';
    $done = 0; $ignored = 0; $failed = 0;
    foreach ($files as $file) {
        $name = basename($file);
        $active = $processing . '/' . $name;
        if (dirname($file) !== $processing && (file_exists($active) || !rename($file, $active))) { $failed++; continue; }
        $fh = fopen($active, 'rb');
        if (!$fh) { $failed++; continue; }
        // One event that cannot be ingested is set aside in failed/ and the rest
        // of the segment carries on. Putting the whole segment back blocked every
        // later segment behind the same bad event.
        while (($line = fgets($fh)) !== false) {
            $event = json_decode($line, true);
            if (!is_array($event)) continue;
            try {
                $result = ap_bsky_jetstream_ingest_event($event);
                if (!empty($result['ok'])) { $done++; continue; }
                if (!empty($result['ignored'])) { $ignored++; continue; }
                throw new RuntimeException((string) ($result['error'] ?? 'ingest failed'));
            } catch (Throwable $e) {
                error_log('[ap-bsky-jetstream-worker] ' . $name . ': ' . $e->getMessage());
                $failed++;
                if (!is_dir($failedDir)) @mkdir($failedDir, 0750, true);
                if (file_put_contents($failedDir . '/' . $name, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                    throw new RuntimeException('Jetstream quarantine unavailable, retaining segment');
                }
            }
        }
        fclose($fh);
        unlink($active);
    }
}
if ($sweepDue) {
    @touch($sweepStamp);
    try {
        require_once __DIR__ . '/ap-bsky-gone-sweep.php';
        $sweep = ap_bsky_gone_sweep();
        if ($sweep['checked'] > 0 || $sweep['failed'] > 0) {
            fwrite(STDOUT, sprintf("gone-sweep checked=%d removed=%d failed=%d\n", $sweep['checked'], $sweep['removed'], $sweep['failed']));
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky-jetstream-worker] gone sweep: ' . $e->getMessage());
    }
}
flock($lock, LOCK_UN); fclose($lock);
fwrite(STDOUT, sprintf("jetstream processed=%d ignored=%d failed=%d engine=%s\n", $done, $ignored, $failed, $rust !== null ? 'rust' : 'php'));
if ($failed > 0) exit(1);
