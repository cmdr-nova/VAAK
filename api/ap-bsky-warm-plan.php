<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/ap-rust-worker-bridge.php';

function ap_bsky_warm_owners_sql(): string
{
    static $sql;
    return $sql ??= file_get_contents(__DIR__ . '/sql/bsky-warm-owners.sql');
}

// Claude: this is a cron planner only. Finish selection and release the
// snapshot before any token refresh, AppView request, sleep or cache write.
function ap_bsky_warm_plan(PDO $db, int $limit, int $tick): array
{
    if ($limit < 1 || $limit > 50 || $tick < 0) throw new InvalidArgumentException('Invalid warm plan');
    $pg = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    if ($pg && !$db->inTransaction() && str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:')
        && getenv('VAAK_RUST_BSKY_WARM_PLAN') !== '0') {
        $id = $db->query("SELECT pg_backend_pid(), 'bsky_sessions'::regclass::oid, 'ap_users'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $result = ap_rust_worker_exchange('bsky-warm-plan', [
            '--backend',(string)$id[0], '--table',(string)$id[1], '--users',(string)$id[2],
            '--limit',(string)$limit, '--tick',(string)$tick,
        ], static fn () => throw new RuntimeException('Unexpected warm planner operation'));
        if ($result !== null) {
            $ids = $result['ids'] ?? null;
            $total = $result['total'] ?? null;
            $offset = $result['offset'] ?? null;
            if (!is_int($total) || $total < 0 || !is_int($offset) || $offset < 0 || $offset >= max(1,$total)
                || !is_array($ids) || !array_is_list($ids) || count($ids) !== min($limit,$total)
                || array_filter($ids, static fn ($id) => !is_int($id) || $id < 1)
                || count(array_unique($ids)) !== count($ids)) {
                throw new RuntimeException('Invalid warm planner output');
            }
            return ['rust', $ids, $offset, $total];
        }
    }

    $sql = ap_bsky_warm_owners_sql();
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        if ($pg && $own) $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $total = (int)$db->query("SELECT COUNT(*) FROM ($sql) eligible")->fetchColumn();
        $offset = $total > $limit ? (($tick % $total) * $limit) % $total : 0;
        $ids = [];
        foreach ([$offset,0] as $start) {
            $take = min($total,$limit) - count($ids);
            if (!$take) break;
            $rows = $db->query("$sql ORDER BY s.owner_user_id LIMIT $take OFFSET $start")->fetchAll(PDO::FETCH_COLUMN);
            array_push($ids, ...array_map('intval',$rows));
        }
        if ($own) $db->commit();
        return ['pdo', $ids, $offset, $total];
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function ap_bsky_warm_targets(PDO $db, int $user, int $limit, int $tick): Generator
{
    if ($user > 0) {
        yield $user;
        return;
    }
    if ($limit > 0) {
        [, $ids, $offset, $total] = ap_bsky_warm_plan($db, $limit, $tick);
        if ($total > $limit) {
            fwrite(STDOUT, sprintf("[%s] bsky_tl_warm rotate tick=%d offset=%d slice=%d\n", gmdate('c'), $tick, $offset, count($ids)));
        }
        yield from $ids;
        return;
    }
    // Explicit --max-users=0 keeps the all-owners mode without loading
    // every session or keeping a database cursor open during remote work.
    yield from ap_bsky_active_owners($db, ap_bsky_owner_ceiling($db));
}

function ap_bsky_owner_ceiling(PDO $db): int
{
    return (int)$db->query('SELECT MAX(owner_user_id) FROM bsky_sessions')->fetchColumn();
}

// Claude: a page is only a work list. Recheck the live identity immediately
// before each account. No worker, cursor or transaction spans network calls.
function ap_bsky_owner_page(PDO $db, int $after, int $through, bool $native = true): array
{
    if ($after < 0 || $through < $after) throw new InvalidArgumentException('Invalid owner range');
    $result = null;
    if ($native && !$db->inTransaction() && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        && str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:') && getenv('VAAK_RUST_BSKY_OWNER_PAGE') !== '0') {
        $id = $db->query("SELECT pg_backend_pid(), 'bsky_sessions'::regclass::oid, 'ap_users'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $result = ap_rust_worker_exchange('bsky-owner-page', [
            '--backend',(string)$id[0], '--table',(string)$id[1], '--users',(string)$id[2],
            '--after',(string)$after, '--through',(string)$through,
        ], static fn () => throw new RuntimeException('Unexpected owner page operation'));
    }
    if ($result === null) {
        $sql = ap_bsky_warm_owners_sql();
        $rows = $db->query("$sql AND s.owner_user_id > $after AND s.owner_user_id <= $through
            ORDER BY s.owner_user_id LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
        return ['pdo', array_map('intval', $rows)];
    }
    $ids = $result['ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > 50) throw new RuntimeException('Invalid owner page');
    foreach ($ids as $uid) {
        if (!is_int($uid) || $uid <= $after || $uid > $through) throw new RuntimeException('Invalid owner order');
        $after = $uid;
    }
    return ['rust', $ids];
}

function ap_bsky_active_owners(PDO $db, int $through, bool $native = true): Generator
{
    $after = 0;
    while ($after < $through) {
        [, $ids] = ap_bsky_owner_page($db, $after, $through, $native);
        foreach ($ids as $id) {
            $after = $id;
            yield $id;
        }
        if (count($ids) < 50) break;
    }
}

// The head cache is keyed by local owner. Discard a stale response if that
// owner has disconnected, changed DIDs or been disabled during the fetch.
function ap_bsky_warm_identity(PDO $db, int $owner): ?string
{
    $st = $db->prepare("SELECT s.did FROM bsky_sessions s JOIN ap_users u ON u.id=s.owner_user_id
        WHERE s.owner_user_id=? AND u.disabled_at IS NULL AND s.did LIKE 'did:_%'");
    $st->execute([$owner]);
    return $st->fetchColumn() ?: null;
}
