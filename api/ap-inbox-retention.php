<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Claude: only the background drain calls this, once per housekeeping tick.
// Never pass activity bodies, identifiers or client addresses over the pipe.
// Return the execution path for the isolated real-worker parity fixture.
function ap_inbox_retention_page(PDO $db, bool $shadow): array
{
    static $queries = [];
    [$table, $key, $file] = $shadow
        ? ['ap_inbox_route_shadow', 'spool_id', 'inbox-shadow-retention.sql']
        : ['ap_inbox_spool', 'id', 'inbox-spool-retention.sql'];
    if ($shadow && !$db->query("SELECT to_regclass('ap_inbox_route_shadow')")->fetchColumn()) {
        return ['absent', 0];
    }
    $sql = $queries[$table] ??= file_get_contents(__DIR__ . '/sql/' . $file);
    if (!$sql) throw new RuntimeException('Missing inbox retention query');
    $id = $db->query("SELECT pg_backend_pid(), '$table'::regclass::oid WHERE EXISTS ($sql)")->fetch(PDO::FETCH_NUM);
    if (!$id) return ['idle', 0];

    if (!$db->inTransaction() && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')) {
        require_once __DIR__ . '/ap-rust-worker-bridge.php';
        $args = ['--backend', (string) $id[0], '--table', (string) $id[1]];
        if ($shadow) $args[] = '--shadow';
        $result = ap_rust_worker_exchange('inbox-prune', $args, static fn () => throw new RuntimeException('Unexpected inbox operation'));
        if ($result !== null) {
            $count = $result['deleted'] ?? null;
            if (!is_int($count) || $count < 0 || $count > 5000) throw new RuntimeException('Invalid inbox retention count');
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
    foreach (['spool'=>false, 'shadow'=>true] as $label => $shadow) {
        try {
            ap_inbox_retention_page($db, $shadow);
        } catch (Throwable $e) {
            // Never interrupt pending deliveries or log row details on cleanup failure.
            error_log("[inbox-drain] $label retention deferred (" . get_class($e) . ')');
        }
    }
}
