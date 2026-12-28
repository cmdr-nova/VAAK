<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

/** @return list<int> */
function ap_phyrian_sync_owners(PDO $db, int $owner, int $limit, bool $force = false): array
{
    if ($owner < 0) throw new InvalidArgumentException('Invalid mirror owner');
    $limit = max(1, min(2000, $limit));
    $bypass = $force && $owner > 0;
    $plan = null;
    if (!$db->inTransaction() && getenv('VAAK_RUST_PHYRIAN_SYNC_PLAN') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'phyrian_bridge_links'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $plan = ap_rust_worker_exchange('phyrian-sync-plan', [
            '--backend', (string)$identity[0], '--table', (string)$identity[1],
            '--owner', (string)$owner, '--limit', (string)$limit,
            ...($bypass ? ['--force'] : []),
        ], static fn() => throw new RuntimeException('Unexpected mirror operation'));
    }
    if ($plan === null) {
        // Claude: same ordering on rollback, and PDO can see its own uncommitted links.
        $sql = file_get_contents(__DIR__ . '/sql/phyrian-sync-plan.sql');
        if (!$sql) throw new RuntimeException('Missing Phyrian mirror SQL');
        $st = $db->prepare(strtr($sql, ['$1'=>':owner', '$2'=>':batch', '$3'=>':bypass']));
        $st->execute(['owner'=>$owner, 'batch'=>$limit, 'bypass'=>$bypass ? 'true' : 'false']);
        $plan = ['ids' => array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))];
    }
    $ids = $plan['ids'] ?? null;
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > $limit) {
        throw new RuntimeException('Invalid mirror batch');
    }
    $seen = [];
    foreach ($ids as $id) {
        if (!is_int($id) || $id <= 0 || ($owner !== 0 && $owner !== $id) || isset($seen[$id])) {
            throw new RuntimeException('Invalid mirror owner');
        }
        $seen[$id] = true;
    }
    return $ids;
}

// Claude: use the snapshot taken before grid I/O. A concurrent success,
// replacement link or another recorded failure invalidates this attempt.
function ap_phyrian_sync_failure(PDO $db, array $attempt): bool
{
    $st = $db->prepare("UPDATE phyrian_bridge_links SET
        sync_failed_at = statement_timestamp(),
        sync_failures = CASE
            WHEN sync_failed_at IS NULL OR last_synced_at >= sync_failed_at THEN 1
            ELSE LEAST(5, COALESCE(sync_failures, 0) + 1) END
        WHERE owner_user_id = ? AND avatar_uuid = ? AND verified_at = ?
          AND status = 'verified' AND unlinked_at IS NULL
          AND last_synced_at IS NOT DISTINCT FROM ?
          AND sync_failed_at IS NOT DISTINCT FROM ?");
    $st->execute([$attempt['owner_user_id'], $attempt['avatar_uuid'], $attempt['verified_at'],
        $attempt['last_synced_at'], $attempt['sync_failed_at']]);
    return $st->rowCount() === 1;
}

function ap_phyrian_sync_attempt(PDO $db, int $ownerId, bool $force): array
{
    $attempt = null;
    try {
        $result = ap_phyrian_bridge_sync_from_opensim($ownerId, $force, $attempt);
    } catch (Exception $e) {
        // A single failed pull must not interrupt the rest of the batch.
        $result = ['ok' => false, 'error' => 'Mirror pull failed'];
    }
    if ($attempt !== null && empty($result['ok']) && empty($result['skipped'])) {
        ap_phyrian_sync_failure($db, $attempt);
    }
    return $result;
}
