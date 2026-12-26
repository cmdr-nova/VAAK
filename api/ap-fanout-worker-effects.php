<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// CLI fallback only. Keep inbound recovery, host admission and probe
// enqueueing in ap-fanout-host.php for live requests.
/** HTTP status when the peer answered with a live rejection, otherwise null. */
function ap_fanout_live_rejection_status(string $error): ?int
{
    if (preg_match('/\bHTTP\s+(401|403|429|500)\b/', $error, $match) === 1) {
        return (int) $match[1];
    }
    return null;
}

/**
 * True when a terminal error is evidence the host is unreachable.
 * Live rejections, local signing problems, and an open circuit are not.
 */
function ap_fanout_counts_as_dead_failure(string $error): bool
{
    if (ap_fanout_live_rejection_status($error) !== null) {
        return false;
    }
    $lower = strtolower(trim($error));
    if ($lower === '') {
        return false;
    }
    foreach ([
        'circuit is open',
        'suspended remote host',
        'lease expired',
        'signing key',
        'activity signature',
        'activity json',
        'curl is required',
        'invalid https inbox',
        'bluesky activity',
    ] as $needle) {
        if (str_contains($lower, $needle)) {
            return false;
        }
    }
    return true;
}

function ap_fanout_terminal_attempt_limit(bool $suspended): int
{
    return $suspended ? 1 : 12;
}

/**
 * @param array{last_success_at:?int,streak_started_at:?int,consecutive:int,last_live_at:?int,last_live_status?:?int} $row
 * @return array{last_success_at:?int,streak_started_at:?int,consecutive:int,last_live_at:?int,last_live_status:?int,suspended:bool,counted:bool}
 */
function ap_fanout_host_after_terminal_failure(array $row, string $error, int $now, ?int $deadDays = null, ?int $deadFailures = null): array
{
    $success = $row['last_success_at'] ?? null;
    $streak = $row['streak_started_at'] ?? null;
    $consecutive = (int) ($row['consecutive'] ?? 0);
    $liveAt = $row['last_live_at'] ?? null;
    $liveStatus = isset($row['last_live_status']) ? (int) $row['last_live_status'] : null;
    $currentLive = ap_fanout_live_rejection_status($error);
    $counted = ap_fanout_counts_as_dead_failure($error);
    if ($counted) {
        if ($consecutive <= 0 || $streak === null) {
            $streak = $now;
        }
        $consecutive++;
    } elseif ($currentLive !== null) {
        $liveAt = $now;
        $liveStatus = $currentLive;
    }
    return [
        'last_success_at' => $success,
        'streak_started_at' => $streak,
        'consecutive' => $consecutive,
        'last_live_at' => $liveAt,
        'last_live_status' => $liveStatus,
        'counted' => $counted,
        'suspended' => ap_fanout_host_suspended($success, $streak, $consecutive, $liveAt, $now, $deadDays, $deadFailures),
    ];
}

/** Status code of a delivery error ("HTTP 410 ..."), or null for a transport failure. */
function ap_fanout_error_http_status(string $error): ?int
{
    return preg_match('/^\s*HTTP (\d{3})(?!\d)/', $error, $m) ? (int) $m[1] : null;
}

/**
 * The host answered with a 4xx about one inbox or activity (deleted account,
 * stale key record, rejected activity). The host is up, so this must not open
 * its circuit and hold back every other delivery to it. 408 and 429 still count.
 */
function ap_fanout_host_answered(string $error): bool
{
    $s = ap_fanout_error_http_status($error);
    return $s !== null && $s >= 400 && $s < 500 && $s !== 408 && $s !== 429;
}

/** 404 or 410: the inbox is gone, retrying cannot help. */
function ap_fanout_inbox_gone(string $error): bool
{
    return in_array(ap_fanout_error_http_status($error), [404, 410], true);
}

/** Retry delay; an open circuit waits until it closes but never shortens the backoff. */
function ap_fanout_retry_delay(int $circuitUntil, int $now, int $attempts): int
{
    $backoff = min(3600, 15 * (2 ** min(8, max(0, $attempts - 1))));
    if ($circuitUntil > $now) {
        return max(60, $circuitUntil - $now, $backoff);
    }
    return $backoff;
}

/**
 * @return array{try_http:bool,status:string,terminal:bool,record_terminal:bool}
 */
function ap_fanout_worker_outcome(bool $suspended, bool $probe, bool $circuitOpen, bool $httpOk, int $attempts): array
{
    if ($suspended && !$probe) {
        return ['try_http' => false, 'status' => 'failed', 'terminal' => true, 'record_terminal' => false];
    }
    $tryHttp = !($circuitOpen && !$probe);
    if (!$tryHttp) {
        $next = $attempts + 1;
        $terminal = $next >= ap_fanout_terminal_attempt_limit(false);
        return ['try_http' => false, 'status' => $terminal ? 'failed' : 'pending', 'terminal' => $terminal, 'record_terminal' => $terminal];
    }
    if ($httpOk) {
        return ['try_http' => true, 'status' => 'succeeded', 'terminal' => false, 'record_terminal' => false];
    }
    $next = $attempts + 1;
    $limit = ap_fanout_terminal_attempt_limit($suspended);
    $terminal = $next >= $limit;
    return ['try_http' => true, 'status' => $terminal ? 'failed' : 'pending', 'terminal' => $terminal, 'record_terminal' => $terminal];
}

/**
 * Walk queue rows in chronological order. Success ends the streak. Live
 * rejections do not. The streak that remains is the current one.
 *
 * @param list<array<string,mixed>> $rows
 * @return array{consecutive:int,streak_started_at:?string,last_success_at:?string,last_live_at:?string,last_live_status:?int,last_failure_at:?string,last_error:?string}
 */
function ap_fanout_host_state_from_history(array $rows): array
{
    $streak = 0;
    $streakStart = null;
    $lastSuccess = null;
    $lastLiveAt = null;
    $lastLiveStatus = null;
    $lastFailureAt = null;
    $lastError = null;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $at = (string) ($row['updated_at'] ?? '');
        $status = (string) ($row['status'] ?? '');
        if ($status === 'succeeded') {
            $lastSuccess = $at !== '' ? $at : $lastSuccess;
            $streak = 0;
            $streakStart = null;
            continue;
        }
        if ($status !== 'failed') {
            continue;
        }
        $error = (string) ($row['last_error'] ?? '');
        $live = ap_fanout_live_rejection_status($error);
        if (!ap_fanout_counts_as_dead_failure($error)) {
            if ($live !== null) {
                $lastLiveStatus = $live;
                $lastLiveAt = $at !== '' ? $at : $lastLiveAt;
            }
            $lastFailureAt = $at !== '' ? $at : $lastFailureAt;
            $lastError = $error;
            continue;
        }
        if ($streak === 0) {
            $streakStart = $at !== '' ? $at : $streakStart;
        }
        $streak++;
        $lastFailureAt = $at !== '' ? $at : $lastFailureAt;
        $lastError = $error;
    }
    return [
        'consecutive' => $streak,
        'streak_started_at' => $streakStart,
        'last_success_at' => $lastSuccess,
        'last_live_at' => $lastLiveAt,
        'last_live_status' => $lastLiveStatus,
        'last_failure_at' => $lastFailureAt,
        'last_error' => $lastError,
    ];
}

function ap_fanout_host_note_terminal(string $host, string $error): void
{
    try {
        $host = ap_fanout_host_normalize($host);
        if ($host === '' || ap_fanout_host_is_bluesky_host($host)) {
            return;
        }
        if (!ap_fanout_host_table_ready()) {
            return;
        }
        $db = ap_db();
        $existing = $db->prepare(
            'SELECT last_success_at, streak_started_at, consecutive_terminal_failures, last_live_status, last_live_at, last_probe_at
             FROM ap_fanout_host_health WHERE host = ?'
        );
        $existing->execute([$host]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        $prior = is_array($row) ? [
            'last_success_at' => isset($row['last_success_at']) ? (string) $row['last_success_at'] : null,
            'streak_started_at' => isset($row['streak_started_at']) ? (string) $row['streak_started_at'] : null,
            'consecutive' => (int) ($row['consecutive_terminal_failures'] ?? 0),
            'last_live_status' => isset($row['last_live_status']) ? (int) $row['last_live_status'] : null,
            'last_live_at' => isset($row['last_live_at']) ? (string) $row['last_live_at'] : null,
            'last_probe_at' => isset($row['last_probe_at']) ? (string) $row['last_probe_at'] : null,
        ] : [
            'last_success_at' => null,
            'streak_started_at' => null,
            'consecutive' => 0,
            'last_live_status' => null,
            'last_live_at' => null,
            'last_probe_at' => null,
        ];
        $cache = ap_fanout_host_cache();
        $now = ap_fanout_host_now();
        $next = ap_fanout_host_after_terminal_failure([
            'last_success_at' => ap_fanout_host_unix($prior['last_success_at']),
            'streak_started_at' => ap_fanout_host_unix($prior['streak_started_at']),
            'consecutive' => (int) $prior['consecutive'],
            'last_live_at' => ap_fanout_host_unix($prior['last_live_at']),
            'last_live_status' => $prior['last_live_status'],
        ], $error, $now);
        $iso = gmdate('c', $now);
        $successIso = $next['last_success_at'] !== null ? gmdate('c', (int) $next['last_success_at']) : $prior['last_success_at'];
        $streakIso = $next['streak_started_at'] !== null ? gmdate('c', (int) $next['streak_started_at']) : null;
        $liveIso = $next['last_live_at'] !== null ? gmdate('c', (int) $next['last_live_at']) : null;
        $db->prepare(
            'INSERT INTO ap_fanout_host_health
                (host, last_success_at, streak_started_at, consecutive_terminal_failures, last_failure_at, last_error, last_live_status, last_live_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON CONFLICT(host) DO UPDATE SET
                last_success_at = excluded.last_success_at,
                streak_started_at = excluded.streak_started_at,
                consecutive_terminal_failures = excluded.consecutive_terminal_failures,
                last_failure_at = excluded.last_failure_at,
                last_error = excluded.last_error,
                last_live_status = excluded.last_live_status,
                last_live_at = excluded.last_live_at,
                updated_at = excluded.updated_at'
        )->execute([
            $host,
            $successIso,
            $streakIso,
            (int) $next['consecutive'],
            $iso,
            substr($error, 0, 500),
            $next['last_live_status'],
            $liveIso,
            $iso,
        ]);
        if ((int) $next['consecutive'] > 0) {
            $cache[$host] = [
                'last_success_at' => $successIso,
                'streak_started_at' => $streakIso,
                'consecutive' => (int) $next['consecutive'],
                'last_live_at' => $liveIso,
                'last_probe_at' => $prior['last_probe_at'] ?? null,
            ];
        } else {
            unset($cache[$host]);
        }
        $GLOBALS['ap_fanout_host_cache'] = $cache;
        $GLOBALS['ap_fanout_host_cache_at'] = $now;
    } catch (Throwable $e) {
        error_log('[ap-fanout-host] terminal ' . $e->getMessage());
    }
}

function ap_fanout_host_backfill(?PDO $db = null): void
{
    try {
        $db ??= ap_db();
        if (!ap_fanout_host_table_ready($db)) {
            return;
        }
        $marker = $db->prepare('SELECT 1 FROM ap_fanout_host_health WHERE host = ?');
        $marker->execute([ap_fanout_host_marker()]);
        if ($marker->fetchColumn()) {
            return;
        }
        $rows = [];
        try {
            $rows = $db->query(
                "SELECT inbox_url, status, updated_at, last_error FROM ap_fanout_delivery_queue
                 WHERE status IN ('failed','succeeded')
                 ORDER BY updated_at DESC, id DESC LIMIT 5000"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $rows = array_reverse($rows);
        } catch (Throwable $e) {
            if (!str_contains($e->getMessage(), 'ap_fanout_delivery_queue')) {
                return;
            }
        }
        $byHost = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $host = ap_fanout_host_normalize((string) ($row['inbox_url'] ?? ''));
            if ($host === '' || ap_fanout_host_is_bluesky_host($host)) {
                continue;
            }
            $byHost[$host][] = $row;
        }
        $nowIso = gmdate('c', ap_fanout_host_now());
        $insert = $db->prepare(
            'INSERT INTO ap_fanout_host_health
                (host, last_success_at, streak_started_at, consecutive_terminal_failures, last_failure_at, last_error, last_live_status, last_live_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON CONFLICT(host) DO NOTHING'
        );
        foreach ($byHost as $host => $hostRows) {
            $state = ap_fanout_host_state_from_history($hostRows);
            if ($state['consecutive'] === 0 && $state['last_success_at'] === null && $state['last_live_at'] === null) {
                continue;
            }
            $insert->execute([
                $host,
                $state['last_success_at'],
                $state['streak_started_at'],
                $state['consecutive'],
                $state['last_failure_at'],
                $state['last_error'] !== null ? substr($state['last_error'], 0, 500) : null,
                $state['last_live_status'],
                $state['last_live_at'],
                $nowIso,
            ]);
        }
        $insert->execute([ap_fanout_host_marker(), null, null, 0, null, null, null, null, $nowIso]);
        ap_fanout_host_cache_reset();
    } catch (Throwable $e) {
        error_log('[ap-fanout-host] backfill ' . $e->getMessage());
    }
}

function ap_fanout_host_requeue_probe(?PDO $db = null): bool
{
    try {
        $db ??= ap_db();
        if (!ap_fanout_host_table_ready($db)) {
            return false;
        }
        $now = ap_fanout_host_now();
        $candidates = [];
        foreach (ap_fanout_host_cache($db) as $host => $row) {
            if (!ap_fanout_host_is_suspended_host($host)) {
                continue;
            }
            if (!ap_fanout_probe_due(ap_fanout_host_unix($row['last_probe_at']), $now)) {
                continue;
            }
            $candidates[] = [$row['last_probe_at'] ?? '', $host];
        }
        usort($candidates, static fn(array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        foreach ($candidates as [, $host]) {
            $st = $db->prepare('SELECT probe_inbox_url, probe_activity_json, probe_key_id, probe_priv_path FROM ap_fanout_host_health WHERE host = ?');
            $st->execute([$host]);
            $stored = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($stored)) {
                continue;
            }
            $inbox = (string) ($stored['probe_inbox_url'] ?? '');
            $json = (string) ($stored['probe_activity_json'] ?? '');
            $keyId = (string) ($stored['probe_key_id'] ?? '');
            $priv = (string) ($stored['probe_priv_path'] ?? '');
            if ($inbox === '' || $json === '' || $keyId === '' || $priv === '') {
                continue;
            }
            if (ap_fanout_host_enqueue_probe($db, $host, $inbox, $json, $keyId, $priv, $now, false)) {
                return true;
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-fanout-host] probe ' . $e->getMessage());
    }
    return false;
}

// Claude handoff: match fanout_delivery/lease.rs. During heartbeat
// failover another engine may have already rescheduled a selected row.
function ap_fanout_claim(PDO $db, int $id, string $inbox): ?array
{
    $now = gmdate('c');
    $lease = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
    $claim = $db->prepare("UPDATE ap_fanout_delivery_queue SET status='processing', claimed_at=?, updated_at=?
        WHERE id=? AND status='pending' AND next_attempt_at <= ? AND inbox_url=?
        RETURNING id, inbox_url, activity_json, key_id, priv_path, attempts, last_error, claimed_at");
    $claim->execute([$lease, $now, $id, $now, $inbox]);
    return $claim->fetch(PDO::FETCH_ASSOC) ?: null;
}

function ap_fanout_finish(PDO $db, array $row, string $status, ?string $next, ?string $error): bool
{
    $finish = $db->prepare("UPDATE ap_fanout_delivery_queue SET status=?, attempts=attempts+?,
        next_attempt_at=COALESCE(?,next_attempt_at), claimed_at=NULL, last_error=?, updated_at=?
        WHERE id=? AND status='processing' AND claimed_at=?");
    $finish->execute([$status, $status === 'succeeded' ? 0 : 1, $next, $error, gmdate('c'), $row['id'], $row['claimed_at']]);
    return $finish->rowCount() === 1;
}
