<?php
/**
 * Durable health for ActivityPub fan-out peers.
 *
 * A host is suspended only after a long streak of terminal transport failures
 * and no recent success. HTTP 401, 403, 429 and 500 are live answers: they
 * do not count as a dead streak, and a recent one keeps the host unsuspended.
 * (429 is a busy server asking us to slow down, not a missing one.)
 * Bluesky hosts and Bluesky activities are never probed. The only new outbound
 * request is at most one ActivityPub delivery per suspended host per day.
 */
declare(strict_types=1);

function ap_fanout_host_marker(): string
{
    return '*';
}

function ap_fanout_config_int(string $env, int $default, int $min, int $max): int
{
    $raw = getenv($env);
    if ($raw === false || trim((string) $raw) === '') {
        $config = $GLOBALS['ap_fanout_host_config'][$env] ?? null;
        if ($config === null || $config === '') {
            return $default;
        }
        $raw = (string) $config;
    }
    $raw = trim((string) $raw);
    if (!preg_match('/^\d+$/', $raw)) {
        return $default;
    }
    return max($min, min($max, (int) $raw));
}

function ap_fanout_dead_days(): int
{
    return ap_fanout_config_int('VAAK_FANOUT_DEAD_DAYS', 7, 1, 90);
}

function ap_fanout_dead_failures(): int
{
    return ap_fanout_config_int('VAAK_FANOUT_DEAD_FAILURES', 20, 1, 100000);
}

function ap_fanout_host_now(): int
{
    return (int) ($GLOBALS['ap_fanout_host_now'] ?? time());
}

function ap_fanout_host_unix(?string $iso): ?int
{
    if ($iso === null || $iso === '') {
        return null;
    }
    $unix = strtotime($iso);
    return $unix === false ? null : $unix;
}

function ap_fanout_host_normalize(string $hostOrInbox): string
{
    $raw = trim($hostOrInbox);
    if ($raw === '' || $raw === ap_fanout_host_marker()) {
        return '';
    }
    if (str_contains($raw, '://')) {
        $host = parse_url($raw, PHP_URL_HOST);
        $raw = is_string($host) ? $host : '';
    }
    $raw = strtolower(rtrim($raw, '.'));
    if ($raw === '' || !preg_match('/^[a-z0-9.-]+$/', $raw) || !str_contains($raw, '.')) {
        return '';
    }
    return $raw;
}

function ap_fanout_host_is_bluesky_host(string $host): bool
{
    $host = ap_fanout_host_normalize($host);
    if ($host === '') {
        return false;
    }
    return $host === 'bsky.app' || str_ends_with($host, '.bsky.app')
        || $host === 'bsky.social' || str_ends_with($host, '.bsky.social');
}

function ap_fanout_activity_is_bluesky(string $activityJson): bool
{
    $doc = json_decode($activityJson, true);
    if (!is_array($doc)) {
        return false;
    }
    $actor = is_string($doc['actor'] ?? null) ? $doc['actor'] : '';
    if ($actor === '' && is_array($doc['actor'] ?? null)) {
        $actor = is_string($doc['actor']['id'] ?? null) ? $doc['actor']['id'] : '';
    }
    if (str_starts_with($actor, 'did:') || str_contains($actor, 'bsky.app/') || str_contains($actor, 'bsky.social/')) {
        return true;
    }
    $host = ap_fanout_host_normalize($actor);
    return $host !== '' && ap_fanout_host_is_bluesky_host($host);
}

/**
 * Suspended when the dead streak is old enough and long enough, and the host
 * has neither succeeded nor answered 401/403/429/500 inside the same window.
 */
function ap_fanout_host_suspended(?int $lastSuccessUnix, ?int $streakStartedUnix, int $consecutive, ?int $lastLiveUnix, int $now, ?int $deadDays = null, ?int $deadFailures = null): bool
{
    $days = $deadDays ?? ap_fanout_dead_days();
    $need = $deadFailures ?? ap_fanout_dead_failures();
    if ($consecutive < $need || $streakStartedUnix === null) {
        return false;
    }
    $cutoff = $now - ($days * 86400);
    if ($streakStartedUnix > $cutoff) {
        return false;
    }
    if ($lastSuccessUnix !== null && $lastSuccessUnix > $cutoff) {
        return false;
    }
    if ($lastLiveUnix !== null && $lastLiveUnix > $cutoff) {
        return false;
    }
    return true;
}

function ap_fanout_probe_due(?int $lastProbeUnix, int $now): bool
{
    if ($lastProbeUnix === null) {
        return true;
    }
    return ($now - $lastProbeUnix) >= 86400;
}

function ap_fanout_host_sqlite_ddl(): string
{
    return <<<'SQL'
CREATE TABLE IF NOT EXISTS ap_fanout_host_health (
    host TEXT PRIMARY KEY,
    last_success_at TEXT,
    streak_started_at TEXT,
    consecutive_terminal_failures INTEGER NOT NULL DEFAULT 0,
    last_failure_at TEXT,
    last_error TEXT,
    last_live_status INTEGER,
    last_live_at TEXT,
    last_probe_at TEXT,
    probe_inbox_url TEXT,
    probe_activity_json TEXT,
    probe_key_id TEXT,
    probe_priv_path TEXT,
    updated_at TEXT NOT NULL
)
SQL;
}

function ap_fanout_host_ensure_sqlite(PDO $db): void
{
    if (strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql') {
        return;
    }
    $db->exec(ap_fanout_host_sqlite_ddl());
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ap_fanout_host_health_failures ON ap_fanout_host_health (consecutive_terminal_failures, last_probe_at)');
    unset($GLOBALS['ap_fanout_host_table_ready']);
}

function ap_fanout_host_cache_reset(): void
{
    unset($GLOBALS['ap_fanout_host_cache'], $GLOBALS['ap_fanout_host_cache_at'], $GLOBALS['ap_fanout_host_table_ready']);
}

function ap_fanout_host_table_ready(?PDO $db = null): bool
{
    if (array_key_exists('ap_fanout_host_table_ready', $GLOBALS) && is_bool($GLOBALS['ap_fanout_host_table_ready'])) {
        return $GLOBALS['ap_fanout_host_table_ready'];
    }
    $ok = false;
    try {
        $db ??= ap_db();
        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $name = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='ap_fanout_host_health'")->fetchColumn();
            $ok = $name === 'ap_fanout_host_health';
        } else {
            $name = $db->query("SELECT to_regclass('public.ap_fanout_host_health')")->fetchColumn();
            $ok = is_string($name) && $name !== '';
        }
    } catch (Throwable $e) {
        $ok = false;
    }
    $GLOBALS['ap_fanout_host_table_ready'] = $ok;
    return $ok;
}

/** @return array<string,array{last_success_at:?string,streak_started_at:?string,consecutive:int,last_live_at:?string,last_probe_at:?string}> */
function ap_fanout_host_cache(?PDO $db = null): array
{
    $now = ap_fanout_host_now();
    $cached = $GLOBALS['ap_fanout_host_cache'] ?? null;
    $at = (int) ($GLOBALS['ap_fanout_host_cache_at'] ?? 0);
    if (is_array($cached) && ($now - $at) < 60 && ($now - $at) >= 0) {
        return $cached;
    }
    $map = [];
    try {
        if (!ap_fanout_host_table_ready($db)) {
            $GLOBALS['ap_fanout_host_cache'] = [];
            $GLOBALS['ap_fanout_host_cache_at'] = $now;
            return [];
        }
        $db ??= ap_db();
        $st = $db->prepare(
            'SELECT host, last_success_at, streak_started_at, consecutive_terminal_failures, last_live_at, last_probe_at
             FROM ap_fanout_host_health
             WHERE host <> ? AND consecutive_terminal_failures > 0'
        );
        $st->execute([ap_fanout_host_marker()]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $host = ap_fanout_host_normalize((string) ($row['host'] ?? ''));
            if ($host === '') {
                continue;
            }
            $map[$host] = [
                'last_success_at' => isset($row['last_success_at']) ? (string) $row['last_success_at'] : null,
                'streak_started_at' => isset($row['streak_started_at']) ? (string) $row['streak_started_at'] : null,
                'consecutive' => (int) ($row['consecutive_terminal_failures'] ?? 0),
                'last_live_at' => isset($row['last_live_at']) ? (string) $row['last_live_at'] : null,
                'last_probe_at' => isset($row['last_probe_at']) ? (string) $row['last_probe_at'] : null,
            ];
        }
    } catch (Throwable $e) {
        $map = [];
    }
    $GLOBALS['ap_fanout_host_cache'] = $map;
    $GLOBALS['ap_fanout_host_cache_at'] = $now;
    return $map;
}

function ap_fanout_host_is_suspended_host(string $host): bool
{
    $host = ap_fanout_host_normalize($host);
    if ($host === '' || ap_fanout_host_is_bluesky_host($host)) {
        return false;
    }
    $cache = ap_fanout_host_cache();
    if (!isset($cache[$host])) {
        return false;
    }
    $row = $cache[$host];
    return ap_fanout_host_suspended(
        ap_fanout_host_unix($row['last_success_at']),
        ap_fanout_host_unix($row['streak_started_at']),
        (int) $row['consecutive'],
        ap_fanout_host_unix($row['last_live_at']),
        ap_fanout_host_now()
    );
}

function ap_fanout_host_note_success(string $host): void
{
    try {
        $host = ap_fanout_host_normalize($host);
        if ($host === '' || ap_fanout_host_is_bluesky_host($host)) {
            return;
        }
        $cache = ap_fanout_host_cache();
        if (!isset($cache[$host])) {
            return;
        }
        $now = ap_fanout_host_now();
        $iso = gmdate('c', $now);
        $db = ap_db();
        $db->prepare(
            'UPDATE ap_fanout_host_health
             SET last_success_at = ?, streak_started_at = NULL, consecutive_terminal_failures = 0, updated_at = ?
             WHERE host = ?'
        )->execute([$iso, $iso, $host]);
        unset($cache[$host]);
        $GLOBALS['ap_fanout_host_cache'] = $cache;
    } catch (Throwable $e) {
        error_log('[ap-fanout-host] success ' . $e->getMessage());
    }
}

function ap_fanout_host_note_inbound(string $host): void
{
    ap_fanout_host_note_success($host);
}

function ap_fanout_host_kick_worker(): void
{
    if (getenv('VAAK_FANOUT_HOST_NO_KICK') === '1' || !empty($GLOBALS['ap_fanout_host_no_kick'])) {
        return;
    }
    if (function_exists('ap_fanout_rust_worker_active') && ap_fanout_rust_worker_active()) {
        return;
    }
    $worker = __DIR__ . '/ap-fanout-delivery-worker.php';
    if (!is_file($worker) || !function_exists('ap_php_cli_binary')) {
        return;
    }
    $running = trim((string) @shell_exec("pgrep -fc 'ap-fanout-delivery-worker.php' 2>/dev/null"));
    if ((int) $running > 0) {
        return;
    }
    $php = ap_php_cli_binary();
    @exec('nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' --limit=40 >/dev/null 2>&1 </dev/null &');
}

function ap_fanout_host_enqueue_probe(PDO $db, string $host, string $inboxUrl, string $activityJson, string $keyId, string $privPath, int $now, bool $kick): bool
{
    if (ap_fanout_activity_is_bluesky($activityJson) || ap_fanout_host_is_bluesky_host($host)) {
        return false;
    }
    $doc = json_decode($activityJson, true);
    if (!is_array($doc)) {
        return false;
    }
    $cache = ap_fanout_host_cache($db);
    $prev = $cache[$host]['last_probe_at'] ?? null;
    $iso = gmdate('c', $now);
    $claim = $db->prepare(
        'UPDATE ap_fanout_host_health
         SET last_probe_at = ?, probe_inbox_url = ?, probe_activity_json = ?, probe_key_id = ?, probe_priv_path = ?, updated_at = ?
         WHERE host = ? AND (last_probe_at IS NULL OR last_probe_at = ?)'
    );
    $claim->execute([$iso, $inboxUrl, $activityJson, $keyId, $privPath, $iso, $host, $prev]);
    if ($claim->rowCount() !== 1) {
        return false;
    }
    $cache[$host]['last_probe_at'] = $iso;
    $GLOBALS['ap_fanout_host_cache'] = $cache;
    $GLOBALS['ap_fanout_host_cache_at'] = $now;

    $activityKey = is_string($doc['id'] ?? null) && $doc['id'] !== ''
        ? (string) $doc['id']
        : 'sha256:' . hash('sha256', $activityJson);
    // Reuse a queued ActivityPub payload for this inbox. A Bluesky activity
    // on the same inbox stays where it is and is not turned into the probe.
    $picked = $db->prepare(
        "SELECT id, activity_json FROM ap_fanout_delivery_queue
         WHERE inbox_url = ? AND status <> 'processing'
         ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'failed' THEN 1 ELSE 2 END, id DESC
         LIMIT 20"
    );
    $picked->execute([$inboxUrl]);
    $reuseId = 0;
    foreach ($picked->fetchAll(PDO::FETCH_ASSOC) ?: [] as $candidate) {
        if (!is_array($candidate) || ap_fanout_activity_is_bluesky((string) ($candidate['activity_json'] ?? ''))) {
            continue;
        }
        $reuseId = (int) ($candidate['id'] ?? 0);
        if ($reuseId > 0) {
            break;
        }
    }
    $reused = false;
    if ($reuseId > 0) {
        $update = $db->prepare(
            "UPDATE ap_fanout_delivery_queue
             SET status = 'pending', attempts = 0, next_attempt_at = ?, claimed_at = NULL, last_error = 'host-probe', updated_at = ?
             WHERE id = ? AND status <> 'processing'"
        );
        $update->execute([$iso, $iso, $reuseId]);
        $reused = $update->rowCount() === 1;
    }
    if (!$reused) {
        $insert = $db->prepare(
            'INSERT INTO ap_fanout_delivery_queue
                (activity_key,inbox_url,activity_json,key_id,priv_path,status,priority,attempts,next_attempt_at,last_error,created_at,updated_at)
             VALUES (?,?,?,?,?,\'pending\',1,0,?,\'host-probe\',?,?)
             ON CONFLICT(activity_key,inbox_url) DO NOTHING'
        );
        $insert->execute([$activityKey, $inboxUrl, $activityJson, $keyId, $privPath, $iso, $iso, $iso]);
    }
    if ($kick) {
        ap_fanout_host_kick_worker();
    }
    return true;
}

/**
 * Sync fan-out helper. A suspended host is not contacted here. A due probe is
 * queued instead and this returns false so the request does not wait on it.
 */
function ap_fanout_deliver_or_hold(string $inbox, array $activity, string $keyId, string $priv, float $timeout): bool
{
    if (ap_fanout_host_admit($inbox, $activity, $keyId, $priv) !== 'send') {
        return false;
    }
    if (!function_exists('ap_deliver_signed_json')) {
        return false;
    }
    return ap_deliver_signed_json($inbox, $activity, $keyId, $priv, $timeout);
}

/** @return 'send'|'probe'|'skip' */
function ap_fanout_host_admit(string $inboxUrl, array $activity, string $keyId, string $privPath): string
{
    try {
        $host = ap_fanout_host_normalize($inboxUrl);
        if ($host === '' || ap_fanout_host_is_bluesky_host($host)) {
            return 'send';
        }
        if (!ap_fanout_host_is_suspended_host($host)) {
            return 'send';
        }
        $json = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '' || ap_fanout_activity_is_bluesky($json)) {
            return 'skip';
        }
        $now = ap_fanout_host_now();
        $cache = ap_fanout_host_cache();
        $prev = ap_fanout_host_unix($cache[$host]['last_probe_at'] ?? null);
        if (!ap_fanout_probe_due($prev, $now)) {
            return 'skip';
        }
        if (!ap_fanout_host_enqueue_probe(ap_db(), $host, $inboxUrl, $json, $keyId, $privPath, $now, true)) {
            return 'skip';
        }
        return 'probe';
    } catch (Throwable $e) {
        error_log('[ap-fanout-host] admit ' . $e->getMessage());
        return 'send';
    }
}

/** @return array{healthy:int,suspended:int} */
function ap_fanout_terminal_failure_counts(?PDO $db = null): array
{
    $healthy = 0;
    $suspended = 0;
    try {
        $db ??= ap_db();
        $suspendedHosts = [];
        if (ap_fanout_host_table_ready($db)) {
            foreach (ap_fanout_host_cache($db) as $host => $_row) {
                if (ap_fanout_host_is_suspended_host($host)) {
                    $suspendedHosts[$host] = true;
                }
            }
        }
        $rows = $db->query("SELECT inbox_url FROM ap_fanout_delivery_queue WHERE status = 'failed'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $host = ap_fanout_host_normalize((string) ($row['inbox_url'] ?? ''));
            if ($host !== '' && isset($suspendedHosts[$host])) {
                $suspended++;
            } else {
                $healthy++;
            }
        }
    } catch (Throwable $e) {
        return ['healthy' => 0, 'suspended' => 0];
    }
    return ['healthy' => $healthy, 'suspended' => $suspended];
}
