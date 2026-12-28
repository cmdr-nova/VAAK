<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-inbox-follow-progress.php';
require_once __DIR__ . '/ap-inbox-effects.php';
require_once __DIR__ . '/ap-inbox-push.php';

// Claude: a delayed worker must never finish or requeue a newer attempt.
// Check the claim in the UPDATE itself, without another round trip.
function ap_inbox_drain_statements(PDO $db): array
{
    $claim = $db->prepare(
        "UPDATE ap_inbox_spool SET state = 'processing', claimed_at = now(), attempts = attempts + 1
         WHERE id = (
             SELECT id FROM ap_inbox_spool
             WHERE state = 'pending' AND next_attempt_at <= now()
             ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED
         )
         RETURNING id, client_ip, key_id, request_path, signature_path, activity_type, body, attempts, claimed_at"
    );
    $finish = $db->prepare("UPDATE ap_inbox_spool SET state = ?, result = ?, finished_at = now() WHERE id = ? AND state = 'processing' AND attempts = ? AND claimed_at = ?");
    $retry = $db->prepare(
        "UPDATE ap_inbox_spool SET state = ?, result = ?, claimed_at = NULL,
            next_attempt_at = now() + make_interval(secs => ?), finished_at = CASE WHEN ? = 'failed' THEN now() END
         WHERE id = ? AND state = 'processing' AND attempts = ? AND claimed_at = ?"
    );
    return [$claim, $finish, $retry];
}

function ap_inbox_recover_page(PDO $db): array
{
    $id = $db->query("SELECT pg_backend_pid(), 'ap_inbox_spool'::regclass::oid
        WHERE EXISTS (SELECT 1 FROM ap_inbox_spool WHERE state = 'processing'
            AND claimed_at < now() - interval '10 minutes')")->fetch(PDO::FETCH_NUM);
    if (!$id) return ['idle', 0];
    if (!$db->inTransaction() && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')) {
        require_once __DIR__ . '/ap-rust-worker-bridge.php';
        $args = ['--backend', (string) $id[0], '--table', (string) $id[1]];
        $result = ap_rust_worker_exchange('inbox-recover', $args, static fn () => throw new RuntimeException('Unexpected recovery operation'));
        if ($result !== null) {
            $count = $result['recovered'] ?? null;
            if (!is_int($count) || $count < 0 || $count > 500) throw new RuntimeException('Invalid recovery count');
            return ['rust', $count];
        }
    }
    $sql = file_get_contents(__DIR__ . '/sql/inbox-recover.sql');
    if (!$sql) throw new RuntimeException('Missing recovery query');
    return ['pdo', $db->exec($sql)];
}

// Claude: only the background drain calls this, once per housekeeping tick.
// Never pass activity bodies, identifiers or client addresses over the pipe.
// Return the execution path for the isolated real-worker parity fixture.
function ap_inbox_retention_page(PDO $db, string $target): array
{
    static $queries = [];
    // Closed list only. The table and key are interpolated in the fallback.
    [$table, $key, $file, $limit] = match ($target) {
        'push' => ['ap_inbox_push', 'id', 'inbox-push-retention.sql', 500],
        'shadow' => ['ap_inbox_route_shadow', 'spool_id', 'inbox-shadow-retention.sql', 5000],
        'spool' => ['ap_inbox_spool', 'id', 'inbox-spool-retention.sql', 5000],
    };
    if ($target !== 'spool' && !$db->query("SELECT to_regclass('$table')")->fetchColumn()) {
        return ['absent', 0];
    }
    $sql = $queries[$table] ??= file_get_contents(__DIR__ . '/sql/' . $file);
    if (!$sql) throw new RuntimeException('Missing inbox retention query');
    $id = $db->query("SELECT pg_backend_pid(), '$table'::regclass::oid WHERE EXISTS ($sql)")->fetch(PDO::FETCH_NUM);
    if (!$id) return ['idle', 0];

    if (!$db->inTransaction() && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')) {
        require_once __DIR__ . '/ap-rust-worker-bridge.php';
        $args = ['--backend', (string) $id[0], '--table', (string) $id[1]];
        if ($target !== 'spool') $args[] = '--' . $target;
        $result = ap_rust_worker_exchange('inbox-prune', $args, static fn () => throw new RuntimeException('Unexpected inbox operation'));
        if ($result !== null) {
            $count = $result['deleted'] ?? null;
            if (!is_int($count) || $count < 0 || $count > $limit) throw new RuntimeException('Invalid inbox retention count');
            return ['rust', $count];
        }
    }
    // Only before acknowledgement. A busy retry stays for a future pass.
    $count = $db->exec("WITH stale AS MATERIALIZED ($sql FOR UPDATE SKIP LOCKED)
        DELETE FROM $table t USING stale s WHERE t.$key=s.$key");
    return ['pdo', $count];
}

function ap_inbox_retention_tick(PDO $db): void
{
    try {
        ap_inbox_recover_page($db);
    } catch (Throwable $e) {
        // After acknowledgement only the next tick may retry.
        error_log('[inbox-drain] recovery deferred (' . get_class($e) . ')');
    }
    foreach (['spool', 'shadow', 'push'] as $label) {
        try {
            ap_inbox_retention_page($db, $label);
        } catch (Throwable $e) {
            // Never interrupt pending deliveries or log row details on cleanup failure.
            error_log("[inbox-drain] $label retention deferred (" . get_class($e) . ')');
        }
    }
}
