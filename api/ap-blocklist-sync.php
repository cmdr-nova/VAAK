<?php
/**
 * Server block-list subscriptions (Admin > Block lists).
 *
 * An admin subscribes VAAK to a shared domain block list (a Mastodon CSV
 * export, as Oliphant / Garden Fence / FediSeer publish, or one domain per
 * line). The Rust worker fetches and reads it (rust/vaak-worker/src/
 * blocklist.rs, /internal/blocklist/fetch); this file applies it through the
 * normal server-block path (ap_block_upsert / ap_block_remove), so follows
 * are severed and mentions hidden exactly as for a block made by hand.
 *
 * Rules:
 * - blocklist_subscription_entries records what each list added. A sync or
 *   an unsubscribe removes only those, and only when no other list still has
 *   the domain. A block an admin made by hand is never changed or removed.
 * - A list that suddenly lost more than half its entries (or came back
 *   empty) is held, not applied: that is far more often a broken download
 *   than a real change. "Sync now" with force applies it anyway.
 * - At most 300 new blocks per run (each one severs follows); the rest come
 *   on the next run.
 * - Lists are checked every 6 hours (job "blocklist-sync" in api/ap-jobs.php,
 *   on when listed in VAAK_JOB_SCHEDULE).
 */

declare(strict_types=1);

require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-blog.php';

const AP_BLOCKLIST_MAX_ADDS = 300;
const AP_BLOCKLIST_EVERY_SECS = 21600;

/** @return list<array<string,mixed>> */
function ap_blocklist_subscriptions(): array
{
    try {
        return ap_db()->query('SELECT id, url, apply_as, enabled, created_at, last_synced_at, last_status, last_count
                               FROM blocklist_subscriptions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function ap_blocklist_apply_as(string $v): string
{
    return in_array($v, ['list', 'block', 'mute'], true) ? $v : 'list';
}

/** @return array{ok:bool,id?:int,error?:string} */
function ap_blocklist_subscribe(string $url, string $applyAs): array
{
    $url = trim($url);
    $parts = parse_url($url);
    if (!str_starts_with($url, 'https://') || strlen($url) > 2000 || !is_array($parts) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'error' => 'Use the https:// address of the list file.'];
    }
    try {
        $guard = ap_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? ' WHERE pg_try_advisory_xact_lock(174302, hashtext(blocklist_subscriptions.id::text))' : '';
        $st = ap_db()->prepare('INSERT INTO blocklist_subscriptions (url, apply_as, enabled, created_at, last_count)
                                VALUES (?, ?, 1, ?, 0) ON CONFLICT (url) DO UPDATE SET apply_as = excluded.apply_as, enabled = 1
                                ' . $guard . ' RETURNING id');
        $st->execute([$url, ap_blocklist_apply_as($applyAs), ap_db_now()]);
        $id = (int)$st->fetchColumn();
        return $id ? ['ok'=>true, 'id'=>$id] : ['ok'=>false, 'error'=>'List is syncing. Please retry.'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save the list.'];
    }
}

// The fetch runs outside this lock. Serialize only writers for one list.
// Rust reads through a separate connection and must not acquire this lock.
function ap_blocklist_exclusive(int $id, callable $operation): array
{
    $db = ap_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') return $operation();
    $lock = $db->prepare('SELECT pg_try_advisory_lock(174302, hashtext(?))');
    $lock->execute([(string)$id]);
    if (!$lock->fetchColumn()) return ['ok'=>false, 'status'=>'List is busy. Please retry.', 'removed'=>0];
    try {
        return $operation();
    } finally {
        $db->prepare('SELECT pg_advisory_unlock(174302, hashtext(?))')->execute([(string)$id]);
    }
}

/**
 * Remove a subscription and the blocks only it added.
 *
 * @return array{ok:bool,removed:int}
 */
function ap_blocklist_unsubscribe(int $id): array
{
    return ap_blocklist_exclusive($id, static fn () => ap_blocklist_unsubscribe_locked($id));
}

function ap_blocklist_unsubscribe_locked(int $id): array
{
    $removed = 0;
    $db = ap_db();
    $st = $db->prepare('SELECT domain FROM blocklist_subscription_entries WHERE subscription_id = ?');
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $domain) {
        $removed += ap_blocklist_drop_entry($id, (string) $domain) ? 1 : 0;
    }
    $db->prepare('DELETE FROM blocklist_subscriptions WHERE id = ?')->execute([$id]);
    return ['ok' => true, 'removed' => $removed];
}

/** Forget one list's entry; lift the block when no other list has the domain. */
function ap_blocklist_drop_entry(int $subId, string $domain): bool
{
    $result = ap_domain_control_write($domain, static function (PDO $db) use ($subId, $domain): array {
        $delete = $db->prepare('DELETE FROM blocklist_subscription_entries WHERE subscription_id=? AND domain=?');
        $delete->execute([$subId, $domain]);
        if ($delete->rowCount() !== 1) return ['ok'=>false];
        $row = $db->prepare("SELECT id, scope, value, kind FROM ap_blocks WHERE scope='domain' AND value=?
            AND NOT EXISTS (SELECT 1 FROM blocklist_subscription_entries WHERE domain=?)");
        $row->execute([$domain, $domain]);
        $block = $row->fetch(PDO::FETCH_ASSOC);
        return $block ? ap_block_delete_row((int)$block['id'], $block) : ['ok'=>false];
    });
    return $result['ok'];
}

// Treat both Rust and PDO plans as hints. Another list may have added the
// domain, or a manual replacement or lift may have won since comparison.
function ap_blocklist_put(int $id, string $domain, string $kind, string $action, string $reason): bool
{
    if (ap_block_normalize_domain($domain) !== $domain || !in_array($kind, ['block','mute','suspend'], true)) return false;
    $result = ap_domain_control_write($domain, static function (PDO $db) use ($id,$domain,$kind,$action,$reason): array {
        $state = $db->prepare("SELECT
            (SELECT kind FROM ap_blocks WHERE scope='domain' AND value=?) AS current_kind,
            (SELECT kind FROM blocklist_subscription_entries WHERE subscription_id=? AND domain=?) AS ours,
            EXISTS(SELECT 1 FROM blocklist_subscription_entries WHERE domain=?) AS listed");
        $state->execute([$domain,$id,$domain,$domain]);
        $live = $state->fetch(PDO::FETCH_ASSOC);
        $current = $live['current_kind'];
        $result = ['ok'=>false];
        if ($live['ours'] !== null) {
            if ($action !== 'change' || $current === null || $live['ours'] === $kind) return $result;
        } elseif ($current !== null) {
            if (!$live['listed'] || $action === 'change') return $result;
            $kind = $current;
        } elseif ($action !== 'add' || $live['listed']) {
            // A missing block with a remaining list entry is a manual lift,
            // including when a different list has just proposed an addition.
            return $result;
        }
        if ($current === null || $action === 'change') {
            $result = ap_block_store_normalized('domain', $domain, $kind, $reason);
        }
        $db->prepare('INSERT INTO blocklist_subscription_entries (subscription_id, domain, kind, added_at)
            VALUES (?, ?, ?, ?) ON CONFLICT (subscription_id, domain) DO UPDATE SET kind=excluded.kind')
            ->execute([$id,$domain,$kind,ap_db_now()]);
        return $result;
    });
    return $result['ok'];
}

/**
 * The list, read by the worker.
 *
 * @return array{ok:bool,entries?:list<array{domain:string,severity:string,comment:string}>,format?:string,skipped?:int,reason?:string}
 */
function ap_blocklist_fetch(string $url): array
{
    $secret = (string) getenv('VAAK_ADMIN_READ_SECRET');
    if (strlen($secret) < 32 || !function_exists('curl_init')) {
        return ['ok' => false, 'reason' => 'worker_unavailable'];
    }
    $endpoint = (string) (getenv('VAAK_BLOCKLIST_FETCH_URL') ?: 'http://127.0.0.1:8787/internal/blocklist/fetch');
    if (function_exists('ap_admin_native_url_allowed') && !ap_admin_native_url_allowed($endpoint, '/internal/blocklist/fetch')) {
        return ['ok' => false, 'reason' => 'worker_unavailable'];
    }
    try {
        $body = ap_blog_worker_post($endpoint, json_encode(['protocol_version' => 1, 'url' => $url], JSON_THROW_ON_ERROR), $secret, 16 * 1024 * 1024, 40000);
        $reply = $body === null ? null : json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $reply = null;
    }
    if (!is_array($reply) || ($reply['protocol_version'] ?? null) !== 1) {
        return ['ok' => false, 'reason' => 'worker_unavailable'];
    }
    if (empty($reply['ok'])) {
        return ['ok' => false, 'reason' => preg_replace('/[^a-z_]/', '', (string) ($reply['reason'] ?? 'failed')) ?: 'failed'];
    }
    $entries = [];
    foreach (is_array($reply['entries'] ?? null) ? $reply['entries'] : [] as $e) {
        if (!is_array($e) || !is_string($e['domain'] ?? null)) {
            continue;
        }
        $entries[] = [
            'domain' => (string) $e['domain'],
            'severity' => ($e['severity'] ?? '') === 'silence' ? 'silence' : 'suspend',
            'comment' => is_string($e['comment'] ?? null) ? $e['comment'] : '',
        ];
    }
    return ['ok' => true, 'entries' => $entries, 'format' => (string) ($reply['format'] ?? ''), 'skipped' => (int) ($reply['skipped'] ?? 0)];
}

/**
 * The ap_blocks kind each listed domain should get.
 *
 * @param list<array{domain:string,severity:string,comment:string}> $entries
 * @return array<string,array{kind:string,comment:string}>
 */
function ap_blocklist_desired(array $entries, string $applyAs): array
{
    $out = [];
    foreach ($entries as $e) {
        $domain = ap_block_normalize_domain($e['domain']);
        if ($domain === null) {
            continue; // our own domain, or not a domain
        }
        $kind = match ($applyAs) {
            'block' => 'block',
            'mute' => 'mute',
            default => $e['severity'] === 'silence' ? 'mute' : 'block',
        };
        $out[$domain] = ['kind' => $kind, 'comment' => $e['comment']];
    }
    return $out;
}

// These safety holds run before either comparison engine reads moderation rows.
function ap_blocklist_initial_plan(array $desired, int $lastCount, bool $force): array
{
    $plan = ['add' => [], 'adopt' => [], 'change' => [], 'drop' => [], 'held' => null];
    if (!$force && $lastCount > 0) {
        if ($desired === []) {
            $plan['held'] = 'The list came back empty; nothing changed. Use Sync now to apply it anyway.';
            return $plan;
        }
        if ($lastCount >= 20 && count($desired) * 2 < $lastCount) {
            $plan['held'] = sprintf('The list shrank from %d to %d domains; nothing changed. Use Sync now to apply it anyway.', $lastCount, count($desired));
            return $plan;
        }
    }
    return $plan;
}

/**
 * Decide what a sync changes. Pure, so the smoke can check it.
 *
 * @param array<string,array{kind:string,comment:string}> $desired
 * @param array<string,string> $ours     domain => kind this list added
 * @param array<string,array{kind:string,listed:bool}> $existing ap_blocks domain rows: kind, and whether any list owns it
 * @return array{add:array<string,array{kind:string,comment:string}>,adopt:array<string,string>,change:array<string,string>,drop:list<string>,held:?string}
 */
function ap_blocklist_plan(array $desired, array $ours, array $existing, int $lastCount, bool $force): array
{
    $plan = ap_blocklist_initial_plan($desired, $lastCount, $force);
    if ($plan['held'] !== null) return $plan;
    foreach ($desired as $domain => $want) {
        if (isset($ours[$domain])) {
            if ($ours[$domain] !== $want['kind'] && isset($existing[$domain])) {
                $plan['change'][$domain] = $want['kind'];
            }
            continue;
        }
        if (isset($existing[$domain])) {
            // Another list's block is shared; a hand-made block is left alone.
            if ($existing[$domain]['listed']) {
                $plan['adopt'][$domain] = $existing[$domain]['kind'];
            }
            continue;
        }
        $plan['add'][$domain] = $want;
    }
    foreach (array_keys($ours) as $domain) {
        if (!isset($desired[$domain])) {
            $plan['drop'][] = (string) $domain;
        }
    }
    return $plan;
}

function ap_blocklist_compare(PDO $db, int $id, array $desired, int $lastCount, bool $force, bool $scheduled): array
{
    $plan = ap_blocklist_initial_plan($desired, $lastCount, $force);
    if ($plan['held'] !== null) return $plan;
    if ($scheduled && PHP_SAPI === 'cli') {
        require_once __DIR__ . '/ap-blocklist-plan-cli.php';
        $native = ap_blocklist_native_plan($db, $id, $desired);
        if ($native !== null) return $native;
    }
    $ours = [];
    $e = $db->prepare('SELECT domain, kind FROM blocklist_subscription_entries WHERE subscription_id = ?');
    $e->execute([$id]);
    foreach ($e->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $ours[(string) $r['domain']] = (string) $r['kind'];
    }
    $existing = [];
    $rows = $db->query("SELECT b.value, b.kind, EXISTS (SELECT 1 FROM blocklist_subscription_entries e WHERE e.domain = b.value) AS listed
                        FROM ap_blocks b WHERE b.scope = 'domain'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $r) {
        $existing[(string) $r['value']] = ['kind' => (string) $r['kind'], 'listed' => (bool) $r['listed']];
    }

    return ap_blocklist_plan($desired, $ours, $existing, $lastCount, $force);
}

/** @return array{ok:bool,status:string,added?:int,removed?:int,changed?:int,count?:int} */
function ap_blocklist_sync(int $id, bool $force = false, bool $scheduled = false): array
{
    $db = ap_db();
    $revision = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ', xmin::text AS revision' : '';
    $st = $db->prepare("SELECT *$revision FROM blocklist_subscriptions WHERE id = ?");
    $st->execute([$id]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sub)) {
        return ['ok' => false, 'status' => 'Unknown list.'];
    }
    if ($scheduled && !ap_blocklist_due($sub)) return ['ok'=>false, 'status'=>'Subscription no longer due.'];
    $save = static function (string $status, ?int $count = null) use ($db, $id, $sub): void {
        $sql = 'UPDATE blocklist_subscriptions SET last_synced_at = ?, last_status = ?, last_count = COALESCE(?, last_count) WHERE id = ?';
        $args = [ap_db_now(), mb_substr($status, 0, 300), $count, $id];
        if (isset($sub['revision'])) {
            $sql .= ' AND xmin::text = ?';
            $args[] = $sub['revision'];
        }
        $db->prepare($sql)->execute($args);
    };
    $fetched = ap_blocklist_fetch((string) $sub['url']);
    return ap_blocklist_exclusive($id, static function () use ($st,$id,$sub,$save,$fetched,$force,$scheduled,$db): array {
        $st->execute([$id]);
        if ($st->fetch(PDO::FETCH_ASSOC) !== $sub) return ['ok'=>false, 'status'=>'Subscription changed.'];
        return ap_blocklist_apply($db,$id,$sub,$save,$fetched,$force,$scheduled);
    });
}

function ap_blocklist_apply(PDO $db, int $id, array $sub, callable $save, array $fetched, bool $force, bool $scheduled): array
{
    if (empty($fetched['ok'])) {
        $status = 'Could not read the list (' . ($fetched['reason'] ?? 'failed') . ').';
        $save($status);
        return ['ok' => false, 'status' => $status];
    }
    $host = (string) (parse_url((string) $sub['url'], PHP_URL_HOST) ?: 'block list');
    $desired = ap_blocklist_desired($fetched['entries'] ?? [], ap_blocklist_apply_as((string) $sub['apply_as']));

    try {
        $plan = ap_blocklist_compare($db, $id, $desired, (int)$sub['last_count'], $force, $scheduled);
    } catch (Throwable $error) {
        if (!$scheduled) throw $error;
        // A failed plan remains due. Do not replay it or starve later subscriptions.
        error_log('[blocklist-sync] comparison failed for list ' . $id . ': ' . get_class($error));
        return ['ok'=>false, 'status'=>'Comparison failed.'];
    }
    if ($plan['held'] !== null) {
        $save($plan['held']);
        return ['ok' => false, 'status' => $plan['held']];
    }
    $added = 0;
    $left = 0;
    foreach ($plan['add'] as $domain => $want) {
        if ($added >= AP_BLOCKLIST_MAX_ADDS) {
            $left++;
            continue;
        }
        $reason = 'Block list ' . $host . ($want['comment'] !== '' ? ': ' . $want['comment'] : '');
        if (ap_blocklist_put($id, $domain, $want['kind'], 'add', $reason)) $added++;
    }
    foreach ($plan['adopt'] as $domain => $kind) {
        ap_blocklist_put($id, $domain, $kind, 'adopt', '');
    }
    $changed = 0;
    foreach ($plan['change'] as $domain => $kind) {
        if (ap_blocklist_put($id, $domain, $kind, 'change', 'Block list ' . $host)) $changed++;
    }
    $removed = 0;
    foreach ($plan['drop'] as $domain) {
        $removed += ap_blocklist_drop_entry($id, $domain) ? 1 : 0;
    }
    $status = sprintf('%d domains: %d added, %d changed, %d lifted', count($desired), $added, $changed, $removed)
        . ($left > 0 ? sprintf(', %d more next run', $left) : '') . '.';
    $save($status, count($desired));
    return ['ok' => true, 'status' => $status, 'added' => $added, 'removed' => $removed, 'changed' => $changed, 'count' => count($desired)];
}

function ap_blocklist_due(array $sub): bool
{
    $last = strtotime((string)($sub['last_synced_at'] ?? '')) ?: 0;
    return !empty($sub['enabled']) && time() - $last >= AP_BLOCKLIST_EVERY_SECS;
}

/** Sync each enabled list whose last sync is older than 6 hours. */
function ap_blocklist_sync_due(): int
{
    $n = 0;
    foreach (ap_blocklist_subscriptions() as $sub) {
        if (!ap_blocklist_due($sub)) continue;
        ap_blocklist_sync((int)$sub['id'], false, true);
        $n++;
    }
    return $n;
}
