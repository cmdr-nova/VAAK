<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Claude: never follow this with a broad DELETE. Each page owns both writes.
// Only the fixed maintenance plan supplies identifiers, statuses and clocks.
function ap_maintain_move_archive(PDO $db, string $table, int $now, int $days, bool $dryRun): array
{
    $events = $table === 'events';
    $plan = array_column(ap_maintain_queue_retention_plan(), null, 'table');
    if (!$events && !isset($plan[$table])) throw new InvalidArgumentException('Unknown archive source');
    if ($now <= 0 || $now > time() || $days < ($events ? 3 : 1) || $days > 90) {
        throw new InvalidArgumentException('Invalid archive cutoff');
    }
    $clock = $events ? 'created_at' : $plan[$table]['time'];
    $eligible = $events ? "COALESCE(actor_id, '') NOT LIKE 'https://mkultra.monster/users/%'"
        : "status IN ('" . implode("','", $plan[$table]['states']) . "')";
    $where = "$clock < ? AND $eligible";
    $cutoff = gmdate('c', $now - $days * 86400);
    if ($dryRun) {
        $count = $db->prepare("SELECT COUNT(*) FROM $table WHERE $where");
        $count->execute([$cutoff]);
        return ['deleted'=>(int)$count->fetchColumn(), 'conflicts'=>0];
    }
    $pg = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    if ($db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
        throw new RuntimeException('Archive move requires database exceptions');
    }
    if ($pg) {
        // Never remove durable rows into a temporary or unlogged archive, even
        // on the PDO path. Check the exact relations visible to this session.
        $id = $db->query("SELECT pg_backend_pid(), '$table'::regclass::oid, 'ap_cold_archive'::regclass::oid
            WHERE (SELECT count(*) FROM pg_class WHERE relpersistence='p' AND relkind='r'
                   AND oid IN ('$table'::regclass, 'ap_cold_archive'::regclass)) = 2")->fetch(PDO::FETCH_NUM);
        if (!$id) throw new RuntimeException('Permanent archive relations required');
    }
    if ($pg && !$db->inTransaction() && str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:')
        && getenv('VAAK_RUST_ARCHIVE_MOVE') !== '0') {
        require_once __DIR__ . '/ap-rust-worker-bridge.php';
        $result = ap_rust_worker_exchange('archive-move', [
            '--source', $table, '--backend', (string)$id[0], '--table', (string)$id[1],
            '--archive', (string)$id[2], '--now', (string)$now, '--days', (string)$days,
        ], static fn () => throw new RuntimeException('Unexpected archive operation'));
        if ($result !== null) {
            foreach (['deleted', 'conflicts'] as $key) {
                if (!is_int($result[$key] ?? null) || $result[$key] < 0) throw new RuntimeException('Invalid archive count');
            }
            return ['deleted'=>$result['deleted'], 'conflicts'=>$result['conflicts']];
        }
    }

    // SQLite diagnostics, explicit rollback, caller transactions or no handshake.
    // Page by the real key so a conflicting older copy cannot starve later rows.
    $composite = $table === 'bsky_actor_refresh_queue';
    $columns = $composite ? ['owner_user_id','actor_ref'] : ['id'];
    $keys = implode(',', $columns);
    $params = $composite ? '?,?' : '?';
    $high = $db->query("SELECT $keys FROM $table ORDER BY " . implode(' DESC,', $columns) . ' DESC LIMIT 1')
        ->fetch(PDO::FETCH_NUM);
    $deleted = $conflicts = 0;
    if (!$high) return compact('deleted','conflicts');
    $cursor = [];
    $caller = $db->inTransaction();
    $insert = $db->prepare('INSERT INTO ap_cold_archive (source_table,source_id,occurred_at,payload_json,archived_at)
        VALUES (?,?,?,?,?) ON CONFLICT (source_table,source_id) DO NOTHING');
    $existing = $db->prepare('SELECT occurred_at, payload_json FROM ap_cold_archive WHERE source_table=? AND source_id=?'
        . ($pg ? ' FOR SHARE' : ''));
    $remove = $db->prepare("DELETE FROM $table WHERE ($keys)=($params) AND $where");
    do {
        if ($caller) $db->exec('SAVEPOINT vaak_archive_page');
        else $db->beginTransaction();
        try {
            if ($pg) {
                $db->exec("LOCK TABLE $table, ap_cold_archive IN ROW EXCLUSIVE MODE");
                $current = $db->query("SELECT '$table'::regclass::oid, 'ap_cold_archive'::regclass::oid")->fetch(PDO::FETCH_NUM);
                if ($current !== [$id[1], $id[2]]) throw new RuntimeException('Archive relation changed');
            }
            $after = $cursor ? " AND ($keys)>($params)" : '';
            $select = $db->prepare("SELECT * FROM $table WHERE $where AND ($keys)<=($params)$after
                ORDER BY $keys LIMIT 250" . ($pg ? ' FOR UPDATE SKIP LOCKED' : ''));
            $select->execute([$cutoff, ...$high, ...$cursor]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cursor = $composite ? [$row['owner_user_id'], $row['actor_ref']] : [$row['id']];
                if ($events || in_array($row['status'], $plan[$table]['archive'], true)) {
                    $sid = implode(':', $cursor);
                    $payload = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $insert->execute([$table, $sid, $row[$clock], $payload, gmdate('c')]);
                    $inserted = $insert->rowCount() === 1;
                    $existing->execute([$table, $sid]);
                    $saved = $existing->fetch(PDO::FETCH_ASSOC);
                    $existing->closeCursor();
                    if (!$saved) throw new RuntimeException('Missing archive copy');
                    $copy = json_decode($saved['payload_json'], true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($copy)) throw new RuntimeException('Invalid archive copy');
                    ksort($copy);
                    ksort($row);
                    if ($saved['occurred_at'] !== $row[$clock] || $copy !== $row) {
                        if ($inserted) throw new RuntimeException('Archive payload changed');
                        $conflicts++;
                        continue;
                    }
                }
                $remove->execute([...$cursor, $cutoff]);
                if ($remove->rowCount() !== 1) throw new RuntimeException('Archive source changed');
                $deleted++;
            }
            if ($caller) $db->exec('RELEASE SAVEPOINT vaak_archive_page');
            else $db->commit();
        } catch (Throwable $e) {
            if ($caller) {
                $db->exec('ROLLBACK TO SAVEPOINT vaak_archive_page');
                $db->exec('RELEASE SAVEPOINT vaak_archive_page');
            } elseif ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    } while (count($rows) === 250);
    return compact('deleted','conflicts');
}
