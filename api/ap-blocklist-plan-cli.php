<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude: scheduled comparisons only. Keep comments, list URLs and all writes
// on the parent side. A failed acknowledged plan aborts before any changes.
function ap_blocklist_native_plan(PDO $db, int $id, array $desired): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || !str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:')
        || getenv('VAAK_RUST_BLOCKLIST_PLAN') === '0') return null;
    $ids = $db->query("SELECT pg_backend_pid(), 'blocklist_subscription_entries'::regclass::oid,
        'ap_blocks'::regclass::oid")->fetch(PDO::FETCH_NUM);
    $sent = false;
    $result = ap_rust_worker_exchange('blocklist-plan', [
        '--backend',(string)$ids[0], '--table',(string)$ids[1], '--blocks',(string)$ids[2], '--subscription',(string)$id,
    ], static function (array $msg) use ($desired, &$sent): string {
        if ($sent || $msg['op'] !== 'desired') throw new RuntimeException('Unexpected block list operation');
        $sent = true;
        $pairs = [];
        foreach ($desired as $domain => $want) $pairs[] = [$domain, $want['kind']];
        return json_encode($pairs, JSON_THROW_ON_ERROR);
    });
    if ($result === null) return null;
    $actions = $result['actions'] ?? null;
    $drops = $result['drop'] ?? null;
    if (!$sent || !is_array($actions) || !array_is_list($actions) || count($actions) !== count($desired)
        || !is_array($drops) || !array_is_list($drops)) throw new RuntimeException('Incomplete block list comparison');
    $plan = ['add'=>[], 'adopt'=>[], 'change'=>[], 'drop'=>$drops, 'held'=>null];
    $i = 0;
    foreach ($desired as $domain => $want) {
        $action = $actions[$i++];
        match ($action) {
            'keep' => null,
            'add' => $plan['add'][$domain] = $want,
            'change' => $plan['change'][$domain] = $want['kind'],
            'block', 'mute', 'suspend' => $plan['adopt'][$domain] = $action,
            default => throw new RuntimeException('Unknown block list decision'),
        };
    }
    foreach ($drops as $domain) {
        if (!is_string($domain) || isset($desired[$domain]) || ap_block_normalize_domain($domain) !== $domain) {
            throw new RuntimeException('Invalid block list removal');
        }
    }
    return $plan;
}
