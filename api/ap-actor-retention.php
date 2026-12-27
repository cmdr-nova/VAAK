<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Claude: preserve durable Mastodon IDs even without a cache row. Require
// every protection source, including pending incoming requests, on both paths.
function ap_maintain_actor_prune(PDO $db, int $now, int $days, bool $dry): array
{
    if ($now <= 0 || $now > time() || $days < 14 || $days > 365) throw new InvalidArgumentException('Invalid actor retention');
    $pg = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    if ($db->inTransaction()) throw new RuntimeException('Actor cleanup needs its own transaction');
    if ($pg) {
        $identity = $db->query("SELECT pg_backend_pid(), 'remote_actors'::regclass::oid,
            concat_ws(',', 'following'::regclass::oid, 'followers'::regclass::oid,
                'ap_follow_requests'::regclass::oid, 'masto_account_actors'::regclass::oid),
            (SELECT count(*) FROM pg_class WHERE relnamespace=current_schema()::regnamespace
                AND relkind='r' AND relpersistence='p' AND oid IN ('remote_actors'::regclass,
                'following'::regclass,'followers'::regclass,'ap_follow_requests'::regclass,
                'masto_account_actors'::regclass))")->fetch(PDO::FETCH_NUM);
        if ((int) $identity[3] !== 5) throw new RuntimeException('Unsafe actor retention relations');
        if (!$dry && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')) {
            require_once __DIR__ . '/ap-rust-worker-bridge.php';
            $args = ['--backend',(string) $identity[0],'--table',(string) $identity[1],
                '--sources',$identity[2],'--now',(string) $now,'--days',(string) $days];
            $out = ap_rust_worker_exchange('actor-prune', $args, static fn () => throw new RuntimeException('Unexpected actor operation'));
            if ($out !== null) {
                if (!is_int($out['deleted'] ?? null) || $out['deleted'] < 0 || $out['deleted'] > 5000
                    || !is_bool($out['deferred'] ?? null)) throw new RuntimeException('Invalid actor retention result');
                return ['engine'=>'rust','deleted'=>$out['deleted'],'deferred'=>$out['deferred']];
            }
        }
    }
    $filter = file_get_contents(__DIR__ . '/sql/remote-actor-retention.sql');
    if (!$filter) throw new RuntimeException('Missing actor retention policy');
    $cutoff = gmdate('c', $now - $days * 86400);
    $result = ['engine'=>'pdo','deleted'=>0,'deferred'=>false];
    if ($dry) {
        $st = $db->prepare("SELECT count(*) FROM (SELECT 1 FROM remote_actors ra WHERE $filter LIMIT 5000) candidates");
        $st->execute([$cutoff]);
        $result['deleted'] = (int) $st->fetchColumn();
        return $result;
    }
    $cursor = ['', ''];
    $select = $db->prepare("SELECT ra.updated_at, ra.actor_id FROM remote_actors ra
        WHERE (ra.updated_at, ra.actor_id) > (?, ?) AND $filter
        ORDER BY ra.updated_at, ra.actor_id LIMIT 100" . ($pg ? ' FOR UPDATE OF ra SKIP LOCKED' : ''));
    for ($pass = 0; $pass < 50; $pass++) {
        $db->beginTransaction();
        try {
            if ($pg) $db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
                SET LOCAL lock_timeout='100ms'; SET LOCAL statement_timeout='2s';
                SET LOCAL idle_in_transaction_session_timeout='1s'");
            $select->execute([$cursor[0], $cursor[1], $cutoff]);
            $rows = $select->fetchAll(PDO::FETCH_NUM);
            if ($rows) {
                $cursor = end($rows);
                $ids = array_column($rows, 1);
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $delete = $db->prepare("DELETE FROM remote_actors AS ra WHERE ra.actor_id IN ($marks) AND $filter");
                if ($pg) $db->exec("SET LOCAL statement_timeout='100ms';
                    LOCK TABLE following, followers, ap_follow_requests, masto_account_actors IN SHARE MODE NOWAIT");
                $delete->execute([...$ids, $cutoff]);
                $result['deleted'] += $delete->rowCount();
            }
            $db->commit();
            if (count($rows) < 100) break;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($pg && $e->getCode() === '55P03') {
                $result['deferred'] = true;
                break;
            }
            throw $e;
        }
    }
    return $result;
}
