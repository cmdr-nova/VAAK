<?php
declare(strict_types=1);

// Only the full grid sync imports lineage. Web profiles read the mirror.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/ap-phyrian-bridge.php';

const AP_PHYRIAN_BRIDGE_LINEAGE_MAX = 5000;

// Only a refused connection or a known pre-dispatch rejection permits a
// second writer. A lost response may mean the transaction already committed.
function ap_phyrian_lineage_worker_result(int $http, int $errno, string|false $raw): ?array
{
    if ($errno === CURLE_COULDNT_CONNECT || in_array($http, [400, 404, 409], true)) {
        return null;
    }
    $result = is_string($raw) ? json_decode($raw, true) : null;
    if ($errno === 0 && $http === 200 && ($result['ok'] ?? false) === true
        && is_int($result['rows'] ?? null) && $result['rows'] >= 0
        && $result['rows'] <= AP_PHYRIAN_BRIDGE_LINEAGE_MAX && is_bool($result['worlds'] ?? null)) {
        return $result;
    }
    return ['ok' => false, 'error' => 'Rust lineage sync unavailable or incomplete (HTTP ' . $http . ')'];
}

/**
 * Pure normalizer for the grid's vaak_lineage_export response. Rows with a
 * bad UUID are dropped; a bad parent becomes no parent. Timestamps are kept
 * only when they carry an explicit offset, so a naive grid clock can never
 * be read in the wrong timezone (see docs/10.11-phyrian-resonance-audit.md).
 *
 * @param array<string,mixed> $data
 * @return list<array{avatar_uuid:string,avatar_name:string,parent_uuid:?string,strain:string,generation:int,imprinted_at:?string}>
 */
function ap_phyrian_bridge_normalize_lineage(array $data): array
{
    $players = $data['players'] ?? null;
    if (!is_array($players)) {
        return [];
    }
    $out = [];
    foreach ($players as $p) {
        if (!is_array($p) || count($out) >= AP_PHYRIAN_BRIDGE_LINEAGE_MAX) {
            continue;
        }
        $uuid = strtolower(trim((string) ($p['avatar_uuid'] ?? '')));
        if (!ap_phyrian_bridge_valid_uuid($uuid) || isset($out[$uuid])) {
            continue;
        }
        $parent = strtolower(trim((string) ($p['parent_uuid'] ?? '')));
        if (!ap_phyrian_bridge_valid_uuid($parent) || $parent === $uuid) {
            $parent = null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($p['avatar_name'] ?? ''))) ?? '');
        $name = preg_replace("/[\\x00-\\x1F\\x7F]/", '', $name) ?? '';
        $strain = trim(preg_replace("/[\\x00-\\x1F\\x7F]/", '', strip_tags((string) ($p['strain'] ?? ''))) ?? '');
        $at = trim((string) ($p['imprinted_at'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}(:?\d{2})?)$/', $at)) {
            $at = null;
        }
        $out[$uuid] = [
            'avatar_uuid' => $uuid,
            'avatar_name' => mb_substr($name, 0, 80),
            'parent_uuid' => $parent,
            'strain' => mb_substr($strain, 0, 60),
            'generation' => max(1, min(
                defined('AP_PHYRIAN_MAX_GENERATION') ? (int) AP_PHYRIAN_MAX_GENERATION : 10,
                (int) ($p['generation'] ?? 1)
            )),
            'imprinted_at' => $at,
            'world' => ap_phyrian_bridge_lineage_world((string) ($p['world'] ?? ''), $name),
        ];
    }
    return array_values($out);
}

/**
 * World tag for a mirrored carrier. Older grid exports send no world, so a
 * hypergrid-style name ("First Last @grid.host") still reads as hypergrid.
 */
function ap_phyrian_bridge_lineage_world(string $world, string $name): string
{
    $world = strtolower(trim($world));
    if (in_array($world, ['hypergrid', 'sl', 'both'], true)) {
        return $world;
    }
    // Local grid accounts never carry an @, hypergrid visitors always do.
    return str_contains($name, '@') ? 'hypergrid' : 'opensim';
}

/**
 * Mirror the grid's lineage into phyrian_grid_lineage for the family tree.
 * Read-only toward the grid and never touches player stats. Until the grid
 * has the export action this returns its error and changes nothing.
 *
 * @param callable(string,array<string,mixed>):array<string,mixed>|null $call
 * @return array{ok:bool,error?:string,rows?:int}
 */
function ap_phyrian_bridge_lineage_sync(?PDO $db = null, ?callable $call = null): array
{
    $db ??= ap_db();
    if ($call === null && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        && getenv('VAAK_PHYRIAN_RUST_LINEAGE') !== '0') {
        $rust = ap_phyrian_rust_mutation('bridge_lineage_sync', []);
        if ($rust !== null) {
            return $rust;
        }
    }
    $call ??= static fn (string $action, array $body): array => ap_phyrian_bridge_strains_call($action, $body);
    $res = $call('vaak_lineage_export', []);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'lineage export failed')];
    }
    $data = is_array($res['data'] ?? null) ? $res['data'] : [];
    if (!is_array($data['players'] ?? null) || !array_is_list($data['players'])) {
        return ['ok' => false, 'error' => 'lineage export had no players list'];
    }
    $rows = ap_phyrian_bridge_normalize_lineage($data);
    if ($data['players'] !== [] && $rows === []) {
        return ['ok' => false, 'error' => 'lineage export had no valid players'];
    }
    try {
        $db->beginTransaction();
        $db->exec('DELETE FROM phyrian_grid_lineage');
        $ins = $db->prepare(
            'INSERT INTO phyrian_grid_lineage (avatar_uuid, avatar_name, parent_uuid, strain, generation, imprinted_at, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        );
        foreach ($rows as $r) {
            $ins->execute([$r['avatar_uuid'], $r['avatar_name'], $r['parent_uuid'], $r['strain'], $r['generation'], $r['imprinted_at']]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => 'lineage store failed: ' . $e->getMessage()];
    }
    $worlds = ap_phyrian_bridge_lineage_worlds_store($db, $rows);
    return ['ok' => true, 'rows' => count($rows), 'worlds' => $worlds];
}

/**
 * Replace phyrian_grid_lineage_worlds with each mirrored avatar's world.
 * Separate from the lineage store so a release that runs before its
 * migration still keeps the tree; the badges then fall back to names.
 *
 * @param list<array<string,mixed>> $rows
 */
function ap_phyrian_bridge_lineage_worlds_store(PDO $db, array $rows): bool
{
    try {
        $db->beginTransaction();
        $db->exec('DELETE FROM phyrian_grid_lineage_worlds');
        $ins = $db->prepare('INSERT INTO phyrian_grid_lineage_worlds (avatar_uuid, world) VALUES (?, ?)');
        foreach ($rows as $r) {
            $ins->execute([$r['avatar_uuid'], $r['world']]);
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return false;
    }
}
