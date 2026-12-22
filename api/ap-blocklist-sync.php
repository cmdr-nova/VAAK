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
        $st = ap_db()->prepare('INSERT INTO blocklist_subscriptions (url, apply_as, enabled, created_at, last_count)
                                VALUES (?, ?, 1, ?, 0) ON CONFLICT (url) DO UPDATE SET apply_as = excluded.apply_as, enabled = 1
                                RETURNING id');
        $st->execute([$url, ap_blocklist_apply_as($applyAs), ap_db_now()]);
        return ['ok' => true, 'id' => (int) $st->fetchColumn()];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save the list.'];
    }
}

/**
 * Remove a subscription and the blocks only it added.
 *
 * @return array{ok:bool,removed:int}
 */
function ap_blocklist_unsubscribe(int $id): array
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
    $db = ap_db();
    $db->prepare('DELETE FROM blocklist_subscription_entries WHERE subscription_id = ? AND domain = ?')->execute([$subId, $domain]);
    $other = $db->prepare('SELECT 1 FROM blocklist_subscription_entries WHERE domain = ? LIMIT 1');
    $other->execute([$domain]);
    if ($other->fetchColumn()) {
        return false;
    }
    $row = $db->prepare("SELECT id FROM ap_blocks WHERE scope = 'domain' AND value = ?");
    $row->execute([$domain]);
    $blockId = (int) $row->fetchColumn();
    if ($blockId < 1) {
        return false;
    }
    return !empty(ap_block_remove($blockId)['ok']);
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

/** @return array{ok:bool,status:string,added?:int,removed?:int,changed?:int,count?:int} */
function ap_blocklist_sync(int $id, bool $force = false): array
{
    $db = ap_db();
    $st = $db->prepare('SELECT * FROM blocklist_subscriptions WHERE id = ?');
    $st->execute([$id]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sub)) {
        return ['ok' => false, 'status' => 'Unknown list.'];
    }
    $save = static function (string $status, ?int $count = null) use ($db, $id): void {
        $db->prepare('UPDATE blocklist_subscriptions SET last_synced_at = ?, last_status = ?, last_count = COALESCE(?, last_count) WHERE id = ?')
            ->execute([ap_db_now(), mb_substr($status, 0, 300), $count, $id]);
    };
    $fetched = ap_blocklist_fetch((string) $sub['url']);
    if (empty($fetched['ok'])) {
        $status = 'Could not read the list (' . ($fetched['reason'] ?? 'failed') . ').';
        $save($status);
        return ['ok' => false, 'status' => $status];
    }
    $host = (string) (parse_url((string) $sub['url'], PHP_URL_HOST) ?: 'block list');
    $desired = ap_blocklist_desired($fetched['entries'] ?? [], ap_blocklist_apply_as((string) $sub['apply_as']));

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

    $plan = ap_blocklist_plan($desired, $ours, $existing, (int) $sub['last_count'], $force);
    if ($plan['held'] !== null) {
        $save($plan['held']);
        return ['ok' => false, 'status' => $plan['held']];
    }
    $now = ap_db_now();
    $record = $db->prepare('INSERT INTO blocklist_subscription_entries (subscription_id, domain, kind, added_at) VALUES (?, ?, ?, ?)
                            ON CONFLICT (subscription_id, domain) DO UPDATE SET kind = excluded.kind');
    $added = 0;
    $left = 0;
    foreach ($plan['add'] as $domain => $want) {
        if ($added >= AP_BLOCKLIST_MAX_ADDS) {
            $left++;
            continue;
        }
        $reason = 'Block list ' . $host . ($want['comment'] !== '' ? ': ' . $want['comment'] : '');
        $res = ap_block_upsert('domain', $domain, $want['kind'], $reason);
        if (!empty($res['ok'])) {
            $record->execute([$id, $domain, $want['kind'], $now]);
            $added++;
        }
    }
    foreach ($plan['adopt'] as $domain => $kind) {
        $record->execute([$id, $domain, $kind, $now]);
    }
    $changed = 0;
    foreach ($plan['change'] as $domain => $kind) {
        $res = ap_block_upsert('domain', $domain, $kind, 'Block list ' . $host);
        if (!empty($res['ok'])) {
            $record->execute([$id, $domain, $kind, $now]);
            $changed++;
        }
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

/** Sync each enabled list whose last sync is older than 6 hours. */
function ap_blocklist_sync_due(): int
{
    $n = 0;
    foreach (ap_blocklist_subscriptions() as $sub) {
        if (empty($sub['enabled'])) {
            continue;
        }
        $last = strtotime((string) ($sub['last_synced_at'] ?? '')) ?: 0;
        if (time() - $last < AP_BLOCKLIST_EVERY_SECS) {
            continue;
        }
        ap_blocklist_sync((int) $sub['id']);
        $n++;
    }
    return $n;
}
