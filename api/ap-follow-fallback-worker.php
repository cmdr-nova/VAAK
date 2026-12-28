<?php
declare(strict_types=1);
// Claude: timer-only helpers. Keep ap-follow-state.php free of worker code.
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-follow-state.php';
require_once __DIR__ . '/ap-rust-worker-bridge.php';

/** HTTP validator safe to store and send back. Drops control characters. */
function ap_follow_fallback_validator(?string $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if ($value === '' || strlen($value) > 200 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
        return null;
    }
    return $value;
}

function ap_follow_fallback_flag_on(array $env, string $key, bool $default): bool
{
    if (!array_key_exists($key, $env)) {
        return $default;
    }
    $raw = strtolower(trim((string) $env[$key]));
    if ($raw === '') {
        return $default;
    }
    return !in_array($raw, ['0', 'false', 'off', 'no'], true);
}

function ap_follow_fallback_int(array $env, string $key, int $default, int $min, int $max): int
{
    if (!array_key_exists($key, $env) || trim((string) $env[$key]) === '' || !is_numeric($env[$key])) {
        return $default;
    }
    return max($min, min($max, (int) $env[$key]));
}

/** @param array<string,mixed> $env @return array<string,mixed> */
function ap_follow_fallback_config(array $env): array
{
    $hosts = [];
    $rawHosts = array_key_exists('VAAK_FOLLOW_FALLBACK_HOSTS', $env)
        ? (string) $env['VAAK_FOLLOW_FALLBACK_HOSTS']
        : 'misskey.io';
    foreach (preg_split('/[\s,]+/', $rawHosts) ?: [] as $part) {
        $host = ap_follow_fallback_host((string) $part);
        if ($host !== '') {
            $hosts[$host] = true;
        }
    }
    $silenceHours = ap_follow_fallback_int($env, 'VAAK_FOLLOW_FALLBACK_SILENCE_HOURS', 24, 1, 168);
    $pendingHours = ap_follow_fallback_int($env, 'VAAK_FOLLOW_FALLBACK_PENDING_HOURS', 6, 1, 168);
    $minMinutes = ap_follow_fallback_int($env, 'VAAK_FOLLOW_FALLBACK_MIN_INTERVAL_MINUTES', 15, 15, 30);
    return [
        'enabled' => ap_follow_fallback_flag_on($env, 'VAAK_FOLLOW_FALLBACK', true),
        'hosts' => array_keys($hosts),
        'silence_seconds' => $silenceHours * 3600,
        'pending_seconds' => $pendingHours * 3600,
        'page_limit' => ap_follow_fallback_int($env, 'VAAK_FOLLOW_FALLBACK_PAGE_LIMIT', 5, 1, 8),
        'max_accounts' => ap_follow_fallback_int($env, 'VAAK_FOLLOW_FALLBACK_MAX_ACCOUNTS', 8, 1, 20),
        'min_interval_seconds' => $minMinutes * 60,
        'featured_limit' => 3,
        'request_budget' => 3,
    ];
}

function ap_follow_fallback_due(int $lastRun, int $now, int $minSeconds): bool
{
    if ($minSeconds < 1 || $lastRun <= 0) {
        return true;
    }
    return ($now - $lastRun) >= $minSeconds;
}

function ap_follow_fallback_backoff_seconds(int $failCount, int $status): int
{
    $failCount = max(1, $failCount);
    $shift = min(6, $failCount - 1);
    $delay = 15 * 60 * (2 ** $shift);
    if ($status === 429) {
        return min(6 * 3600, $delay);
    }
    if ($status >= 500 || $status === 0) {
        return min(2 * 3600, $delay);
    }
    return 6 * 3600;
}

/**
 * @param array<string,mixed> $config
 * @param list<array<string,mixed>> $accounts
 * @param array<string,int> $hostSeen
 * @return list<string>
 */
function ap_follow_fallback_plan(array $config, array $accounts, array $hostSeen, int $now): array
{
    if (empty($config['enabled'])) {
        return [];
    }
    $force = [];
    foreach ($config['hosts'] ?? [] as $host) {
        $host = ap_follow_fallback_host((string) $host);
        if ($host !== '') {
            $force[$host] = true;
        }
    }
    $pendingAfter = (int) ($config['pending_seconds'] ?? 21600);
    $silenceAfter = (int) ($config['silence_seconds'] ?? 86400);
    $ranked = [];
    foreach ($accounts as $account) {
        if (!is_array($account)) {
            continue;
        }
        $actor = rtrim(trim((string) ($account['actor_id'] ?? '')), '/');
        $host = ap_follow_fallback_host((string) ($account['host'] ?? ''));
        $state = ap_follow_state_normalize((string) ($account['follow_state'] ?? ''));
        $stateAt = (int) ($account['state_at'] ?? 0);
        $backoff = (int) ($account['backoff_until'] ?? 0);
        if ($actor === '' || $host === '' || $state === 'rejected' || $backoff > $now) {
            continue;
        }
        $reason = '';
        $seenAt = 0;
        if (isset($force[$host])) {
            $reason = 'force';
        } elseif ($state === 'pending' && $stateAt > 0 && ($now - $stateAt) >= $pendingAfter) {
            $reason = 'pending';
        } elseif (isset($hostSeen[$host]) && ($now - (int) $hostSeen[$host]) >= $silenceAfter) {
            $reason = 'silent';
            $seenAt = (int) $hostSeen[$host];
        }
        if ($reason === '') {
            continue;
        }
        $ranked[] = [
            'actor_id' => $actor,
            'reason' => $reason,
            'state_at' => $stateAt,
            'seen_at' => $seenAt,
        ];
    }
    $rank = ['force' => 0, 'pending' => 1, 'silent' => 2];
    usort($ranked, static function (array $a, array $b) use ($rank): int {
        $cmp = ($rank[$a['reason']] ?? 9) <=> ($rank[$b['reason']] ?? 9);
        if ($cmp !== 0) {
            return $cmp;
        }
        if ($a['reason'] === 'pending' && $a['state_at'] !== $b['state_at']) {
            return $a['state_at'] <=> $b['state_at'];
        }
        if ($a['reason'] === 'silent' && $a['seen_at'] !== $b['seen_at']) {
            return $a['seen_at'] <=> $b['seen_at'];
        }
        return strcmp($a['actor_id'], $b['actor_id']);
    });
    $out = [];
    $seenActor = [];
    $cap = max(1, (int) ($config['max_accounts'] ?? 8));
    foreach ($ranked as $row) {
        if (isset($seenActor[$row['actor_id']])) {
            continue;
        }
        $seenActor[$row['actor_id']] = true;
        $out[] = $row['actor_id'];
        if (count($out) >= $cap) {
            break;
        }
    }
    return $out;
}

/**
 * @param list<string> $objectIds
 * @param list<string> $seen
 * @return array{ids:list<string>,stopped:bool}
 */
function ap_follow_fallback_select_new(array $objectIds, array $seen, int $limit, bool $stopAtSeen = true): array
{
    $known = [];
    foreach ($seen as $id) {
        $id = rtrim(trim((string) $id), '/');
        if ($id !== '') {
            $known[$id] = true;
        }
    }
    $ids = [];
    $stopped = false;
    if ($limit < 1) {
        return ['ids' => [], 'stopped' => false];
    }
    foreach ($objectIds as $id) {
        $id = rtrim(trim((string) $id), '/');
        if ($id === '' || !str_starts_with($id, 'https://')) {
            continue;
        }
        if (isset($known[$id])) {
            if ($stopAtSeen) {
                $stopped = true;
                break;
            }
            continue;
        }
        $ids[] = $id;
        if (count($ids) >= $limit) {
            break;
        }
    }
    return ['ids' => $ids, 'stopped' => $stopped];
}

/**
 * One outbox or featured page. Bare URLs are not fetched.
 *
 * @param array<string,mixed> $doc
 * @return array{items:list<array{object_id:string,activity:array<string,mixed>}>,next:string}
 */
function ap_follow_fallback_page(array $doc, string $actorId): array
{
    $actorId = rtrim(trim($actorId), '/');
    $rawItems = [];
    if (isset($doc['orderedItems']) && is_array($doc['orderedItems'])) {
        $rawItems = $doc['orderedItems'];
    } elseif (isset($doc['items']) && is_array($doc['items'])) {
        $rawItems = $doc['items'];
    }
    $items = [];
    foreach ($rawItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        $type = is_string($item['type'] ?? null) ? (string) $item['type'] : '';
        if ($type === 'Announce') {
            continue;
        }
        if ($type === 'Create') {
            $actActor = ap_follow_state_id($item['actor'] ?? null);
            if ($actActor === '' || $actActor !== $actorId) {
                continue;
            }
            $object = $item['object'] ?? null;
            if (!is_array($object)) {
                continue;
            }
            $objectId = ap_follow_state_id($object['id'] ?? null);
            if ($objectId === '') {
                continue;
            }
            $items[] = ['object_id' => $objectId, 'activity' => $item];
            continue;
        }
        if (!in_array($type, ['Note', 'Article', 'Question', 'Page'], true)) {
            continue;
        }
        $attributed = ap_follow_state_id($item['attributedTo'] ?? ($item['actor'] ?? null));
        if ($attributed !== '' && $attributed !== $actorId) {
            continue;
        }
        $objectId = ap_follow_state_id($item['id'] ?? null);
        if ($objectId === '' || $actorId === '') {
            continue;
        }
        $to = isset($item['to']) && is_array($item['to']) ? array_values($item['to']) : ['https://www.w3.org/ns/activitystreams#Public'];
        $cc = isset($item['cc']) && is_array($item['cc']) ? array_values($item['cc']) : [];
        $items[] = [
            'object_id' => $objectId,
            'activity' => [
                'type' => 'Create',
                'actor' => $actorId,
                'to' => $to,
                'cc' => $cc,
                'object' => $item,
            ],
        ];
    }
    $next = '';
    if ($items === []) {
        $first = $doc['first'] ?? null;
        if (is_string($first) && str_starts_with($first, 'https://')) {
            $next = $first;
        } elseif (is_array($first)) {
            $next = ap_follow_state_id($first['id'] ?? null);
        }
    }
    return ['items' => $items, 'next' => $next];
}

function ap_follow_fallback_groups(array $loaded): array
{
    $hosts = $byActor = $accounts = [];
    foreach ($loaded as $row) {
        $actor = rtrim(trim((string) ($row['actor_id'] ?? '')), '/');
        $host = ap_follow_fallback_host((string) ($row['host'] ?? ''));
        $state = ap_follow_state_normalize((string) ($row['follow_state'] ?? ''));
        if ($actor === '' || $host === '' || $state === 'rejected') continue;
        $hosts[$host] = true;
        $byActor[$actor] = $row;
        $accounts[] = [
            'actor_id' => $actor,
            'host' => $host,
            'follow_state' => $state,
            'state_at' => strtotime((string) ($row['state_at'] ?? '')) ?: strtotime((string) ($row['followed_at'] ?? '')) ?: 0,
        ];
    }
    return [$hosts, $byActor, $accounts];
}

function ap_follow_fallback_check_rows(mixed $rows, array $hosts, int $limit): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > count($hosts)*$limit + 50) {
        throw new RuntimeException('Invalid follow batch');
    }
    foreach ($rows as $row) {
        if (!is_string($row['actor_id'] ?? null) || !is_string($row['owner_actor_id'] ?? null)
            || !is_string($row['follow_state'] ?? null)) throw new RuntimeException('Invalid follow row');
    }
    return $rows;
}

/** CLI only. Pass host filters over the private pipe, never process arguments. */
function ap_follow_fallback_native_rows(PDO $db, array $hosts, string $before, int $limit, ?array &$batch = null): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || $db->inTransaction()
        || getenv('VAAK_RUST_FOLLOW_FALLBACK') === '0' || getenv('VAAK_RUST_FOLLOW_ROWS') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'following'::regclass::oid,
        current_schema()::text, to_regclass('ap_inbox_host_seen')::oid,
        to_regclass('ap_follow_fallback_state')::oid, pg_my_temp_schema()::oid")->fetch(PDO::FETCH_NUM);
    if (str_starts_with((string)$identity[2], 'pg_temp') || (int)$identity[5] !== 0) return null;
    $request = ['hosts'=>$hosts, 'per_host'=>$limit, 'pending_before'=>$before];
    if ($batch !== null && $identity[3] && $identity[4]) {
        $request['timing_tables'] = [(int)$identity[3], (int)$identity[4]];
    }
    $rows = $groups = null;
    $plan = ap_rust_worker_exchange('follow-fallback-rows', [
        '--backend', (string)$identity[0], '--table', (string)$identity[1],
    ], static function (array $message) use ($request, &$rows, &$groups): string {
        if ($message === ['op'=>'hosts']) return json_encode($request, JSON_THROW_ON_ERROR);
        if (($message['op'] ?? '') !== 'timing_keys' || !isset($request['timing_tables']) || $rows !== null) {
            throw new RuntimeException('Unexpected follow read operation');
        }
        $rows = ap_follow_fallback_check_rows($message['rows'] ?? null, $request['hosts'], $request['per_host']);
        $groups = ap_follow_fallback_groups($rows);
        return json_encode(['hosts'=>array_keys($groups[0]), 'actors'=>array_map('strval', array_keys($groups[1]))],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    });
    if ($plan === null) return null;
    // Claude: older binaries return rows directly. Keep their PDO timing reads
    // and the live per-actor 429 recheck before dispatch in either mode.
    if ($rows === null) return ap_follow_fallback_check_rows($plan['rows'] ?? null, $hosts, $limit);
    $times = $plan['times'] ?? null;
    if (!is_array($times) || !array_is_list($times) || count($times) > count($groups[0])+count($groups[1])) {
        throw new RuntimeException('Invalid follow timing batch');
    }
    $batch = ['groups'=>$groups, 'hosts'=>[], 'actors'=>[]];
    foreach ($times as $entry) {
        if (!is_bool($entry[0] ?? null) || !is_string($entry[1] ?? null) || !is_string($entry[2] ?? null)
            || !isset($groups[$entry[0] ? 0 : 1][$entry[1]])) {
            throw new RuntimeException('Invalid follow timing key');
        }
        $at = strtotime($entry[2]);
        if ($at !== false) $batch[$entry[0] ? 'hosts' : 'actors'][$entry[1]] = $at;
    }
    return $rows;
}

/**
 * Indexed lookups only: following by host, pending by state, never bsky_posts.
 *
 * @param list<string> $hosts
 * @return list<array<string,mixed>>
 */
function ap_follow_fallback_load_rows(PDO $db, array $hosts, string $pendingBefore, int $perHost = 50, ?array &$batch = null): array
{
    if ($batch !== null) $batch = [];
    if (!ap_following_has_state($db)) {
        return [];
    }
    $perHost = max(1, min(50, $perHost));
    $rows = [];
    $seen = [];
    // Distinct followed hosts come from the small follow-graph index, not from
    // events or bsky_posts. The planner then keeps only silent, pending, or
    // forced hosts.
    try {
        $distinct = $db->query(
            "SELECT host FROM following WHERE host IS NOT NULL AND host <> '' GROUP BY host LIMIT 64"
        );
        foreach ($distinct->fetchAll() ?: [] as $row) {
            if (is_array($row) && isset($row['host'])) {
                $hosts[] = (string) $row['host'];
            }
        }
    } catch (Throwable $e) {
        // The caller still has the explicit force list.
    }
    // Preserve the existing 64-slot budget, including repeated forced hosts.
    $window = [];
    foreach ($hosts as $host) {
        $host = ap_follow_fallback_host((string)$host);
        if ($host !== '') $window[] = $host;
        if (count($window) === 64) break;
    }
    $window = array_values(array_unique($window));
    $native = ap_follow_fallback_native_rows($db, $window, $pendingBefore, $perHost, $batch);
    if ($native !== null) return $native;
    $pull = static function (array $row) use (&$rows, &$seen): void {
        $key = rtrim((string) ($row['owner_actor_id'] ?? ''), '/') . "\0" . rtrim((string) ($row['actor_id'] ?? ''), '/');
        if ($key === "\0" || isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $rows[] = $row;
    };
    $byHost = $db->prepare(
        'SELECT owner_actor_id, actor_id, host, follow_state, state_at, followed_at
         FROM following WHERE host = ? ORDER BY follow_state, owner_actor_id, actor_id LIMIT ' . $perHost
    );
    foreach ($window as $host) {
        $byHost->execute([$host]);
        foreach ($byHost->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (is_array($row)) {
                $pull($row);
            }
        }
    }
    if ($pendingBefore !== '') {
        $pending = $db->prepare(
            'SELECT owner_actor_id, actor_id, host, follow_state, state_at, followed_at
             FROM following
             WHERE follow_state = \'pending\' AND state_at IS NOT NULL AND state_at <= ?
             ORDER BY state_at, owner_actor_id, actor_id LIMIT 50'
        );
        $pending->execute([$pendingBefore]);
        foreach ($pending->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (is_array($row)) {
                $pull($row);
            }
        }
    }
    return $rows;
}

/** Point lookup on events.object_id. Does not read bsky_posts. */
function ap_follow_object_known(PDO $db, string $objectId): bool
{
    $objectId = rtrim(trim($objectId), '/');
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return false;
    }
    try {
        $st = $db->prepare('SELECT 1 FROM events WHERE object_id = ? OR object_id = ? LIMIT 1');
        $st->execute([$objectId, $objectId . '/']);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** @return array<string,mixed>|null */
function ap_follow_fallback_state_get(PDO $db, string $actorId): ?array
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '') {
        return null;
    }
    // A failed read cannot establish that the actor is clear of backoff.
    $st = $db->prepare('SELECT * FROM ap_follow_fallback_state WHERE actor_id = ? LIMIT 1');
    $st->execute([$actorId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** @param array<string,mixed> $row */
function ap_follow_fallback_state_put(PDO $db, array $row): void
{
    $actor = rtrim(trim((string) ($row['actor_id'] ?? '')), '/');
    $host = ap_follow_fallback_host((string) ($row['host'] ?? ''));
    if ($actor === '' || $host === '') {
        return;
    }
    $db->prepare(
        'INSERT INTO ap_follow_fallback_state
           (actor_id, host, outbox_url, featured_url, etag, last_modified, featured_etag, featured_last_modified,
            next_attempt_at, fail_count, last_status, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(actor_id) DO UPDATE SET
           host = excluded.host,
           outbox_url = COALESCE(excluded.outbox_url, ap_follow_fallback_state.outbox_url),
           featured_url = COALESCE(excluded.featured_url, ap_follow_fallback_state.featured_url),
           etag = excluded.etag,
           last_modified = excluded.last_modified,
           featured_etag = excluded.featured_etag,
           featured_last_modified = excluded.featured_last_modified,
           next_attempt_at = excluded.next_attempt_at,
           fail_count = excluded.fail_count,
           last_status = excluded.last_status,
           updated_at = excluded.updated_at'
    )->execute([
        $actor,
        $host,
        $row['outbox_url'] ?? null,
        $row['featured_url'] ?? null,
        ap_follow_fallback_validator(is_string($row['etag'] ?? null) ? (string) $row['etag'] : null),
        ap_follow_fallback_validator(is_string($row['last_modified'] ?? null) ? (string) $row['last_modified'] : null),
        ap_follow_fallback_validator(is_string($row['featured_etag'] ?? null) ? (string) $row['featured_etag'] : null),
        ap_follow_fallback_validator(is_string($row['featured_last_modified'] ?? null) ? (string) $row['featured_last_modified'] : null),
        $row['next_attempt_at'] ?? null,
        (int) ($row['fail_count'] ?? 0),
        isset($row['last_status']) ? (int) $row['last_status'] : null,
        (string) ($row['updated_at'] ?? gmdate('c')),
    ]);
}

/**
 * Batch timestamp reads by indexed host and actor keys during planning.
 * Keep full validators and URLs in PHP and load them only for selected actors.
 */
function ap_follow_fallback_times(PDO $db, array $keys, bool $hosts): array
{
    $times = [];
    $sql = $hosts
        ? 'SELECT host,last_seen_at FROM ap_inbox_host_seen WHERE host IN ('
        : 'SELECT actor_id,next_attempt_at FROM ap_follow_fallback_state WHERE actor_id IN (';
    foreach (array_chunk($keys, 400) as $chunk) {
        $read = $db->prepare($sql . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $read->execute($chunk);
        foreach ($read->fetchAll(PDO::FETCH_NUM) as [$key, $stamp]) {
            if (!is_string($stamp) || $stamp === '') continue;
            $at = strtotime($stamp);
            if ($at !== false) $times[$key] = $at;
        }
    }
    return $times;
}

function ap_follow_fallback_pick(array $config, array $accounts, array $hostSeen, int $now): array
{
    if (!$accounts || !$config['enabled']) return ['actors'=>[], 'engine'=>'idle'];
    $data = ['config'=>$config, 'accounts'=>$accounts, 'host_seen'=>(object) $hostSeen, 'now'=>$now];
    $result = ap_rust_worker_exchange('follow-fallback-plan', [], static function (array $message) use ($data): string {
        if ($message !== ['op'=>'candidates']) throw new RuntimeException('Unexpected follow planner operation');
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    });
    if ($result === null) {
        return ['actors'=>ap_follow_fallback_plan($config, $accounts, $hostSeen, $now), 'engine'=>'php'];
    }
    $actors = $result['actors'] ?? null;
    if (!is_array($actors) || !array_is_list($actors) || count($actors) > $config['max_accounts']) {
        throw new RuntimeException('Invalid follow plan size');
    }
    // No worker response may introduce an actor, bypass backoff or repeat a fetch.
    $eligible = [];
    foreach ($accounts as $account) {
        if ($account['follow_state'] !== 'rejected' && $account['backoff_until'] <= $now) {
            $eligible[$account['actor_id']] = true;
        }
    }
    foreach ($actors as $actor) {
        if (!is_string($actor) || !isset($eligible[$actor])) throw new RuntimeException('Invalid follow plan actor');
        unset($eligible[$actor]);
    }
    return ['actors'=>$actors, 'engine'=>'rust'];
}

/**
 * One fallback pass. $fetch, $ingest, $known, and $actorUrls are injected so
 * the scheduler can run this without a network in tests.
 *
 * @param array<string,mixed> $env
 * @return array<string,mixed>
 */
function ap_follow_fallback_execute(
    PDO $db,
    array $env,
    int $now,
    callable $fetch,
    callable $ingest,
    callable $known,
    ?callable $actorUrls = null
): array {
    $config = ap_follow_fallback_config($env);
    $result = [
        'ok' => true,
        'disabled' => !$config['enabled'],
        'accounts' => 0,
        'requests' => 0,
        'imported' => 0,
        'not_modified' => 0,
        'errors' => 0,
    ];
    if (!$config['enabled']) {
        return $result;
    }
    if (!ap_following_has_state($db)) {
        $result['ok'] = false;
        $result['errors'] = 1;
        return $result;
    }
    $pendingBefore = gmdate('c', $now - (int) $config['pending_seconds']);
    $batch = [];
    $loaded = ap_follow_fallback_load_rows($db, $config['hosts'], $pendingBefore, 50, $batch);
    [$hosts, $byActor, $accounts] = $batch['groups'] ?? ap_follow_fallback_groups($loaded);
    $hostSeen = $batch['hosts'] ?? ap_follow_fallback_times($db, array_keys($hosts), true);
    $backoffs = $batch['actors'] ?? ap_follow_fallback_times($db, array_keys($byActor), false);
    foreach ($accounts as $i => $account) {
        $accounts[$i]['backoff_until'] = $backoffs[$account['actor_id']] ?? 0;
    }
    $plan = ap_follow_fallback_pick($config, $accounts, $hostSeen, $now);
    $result['engine'] = $plan['engine'];
    foreach ($plan['actors'] as $actor) {
        $row = $byActor[$actor];
        $saved = ap_follow_fallback_state_get($db, $actor) ?? [];
        // Another pass may have received a 429 while this one was planning.
        if ((strtotime((string) ($saved['next_attempt_at'] ?? '')) ?: 0) > $now) continue;
        $result['accounts']++;
        $budget = (int) $config['request_budget'];
        $outbox = is_string($saved['outbox_url'] ?? null) ? (string) $saved['outbox_url'] : '';
        $featured = is_string($saved['featured_url'] ?? null) ? (string) $saved['featured_url'] : '';
        $failCount = (int) ($saved['fail_count'] ?? 0);
        if ($outbox === '' && $actorUrls !== null && $budget > 0) {
            $urls = $actorUrls($actor);
            $result['requests']++;
            $budget--;
            if (is_array($urls)) {
                $outbox = ap_follow_state_id($urls['outbox'] ?? null);
                $featured = ap_follow_state_id($urls['featured'] ?? null);
            }
        }
        $store = [
            'actor_id' => $actor,
            'host' => (string) ($row['host'] ?? ''),
            'outbox_url' => $outbox !== '' ? $outbox : null,
            'featured_url' => $featured !== '' ? $featured : null,
            'etag' => $saved['etag'] ?? null,
            'last_modified' => $saved['last_modified'] ?? null,
            'featured_etag' => $saved['featured_etag'] ?? null,
            'featured_last_modified' => $saved['featured_last_modified'] ?? null,
            'next_attempt_at' => null,
            'fail_count' => 0,
            'last_status' => 0,
            'updated_at' => gmdate('c', $now),
        ];
        if ($outbox === '' || $budget <= 0) {
            $result['errors']++;
            $failCount++;
            $store['fail_count'] = $failCount;
            $store['next_attempt_at'] = gmdate('c', $now + ap_follow_fallback_backoff_seconds($failCount, 0));
            ap_follow_fallback_state_put($db, $store);
            continue;
        }
        $page = ap_follow_fallback_fetch_page(
            $fetch,
            $outbox,
            is_string($saved['etag'] ?? null) ? (string) $saved['etag'] : null,
            is_string($saved['last_modified'] ?? null) ? (string) $saved['last_modified'] : null,
            $actor,
            $result
        );
        $budget--;
        $store['last_status'] = (int) ($page['status'] ?? 0);
        if (!empty($page['etag'])) {
            $store['etag'] = $page['etag'];
        }
        if (!empty($page['last_modified'])) {
            $store['last_modified'] = $page['last_modified'];
        }
        if (($page['status'] ?? 0) === 304) {
            $result['not_modified']++;
            ap_follow_fallback_state_put($db, $store);
            continue;
        }
        if (empty($page['ok'])) {
            $result['errors']++;
            $failCount++;
            $store['fail_count'] = $failCount;
            $store['next_attempt_at'] = gmdate('c', $now + ap_follow_fallback_backoff_seconds($failCount, (int) $store['last_status']));
            ap_follow_fallback_state_put($db, $store);
            continue;
        }
        $doc = is_array($page['doc'] ?? null) ? $page['doc'] : [];
        if (($page['items'] ?? []) === [] && ($page['next'] ?? '') !== '' && $budget > 0) {
            $next = ap_follow_fallback_fetch_page($fetch, (string) $page['next'], null, null, $actor, $result);
            $budget--;
            if (!empty($next['ok'])) {
                $doc = is_array($next['doc'] ?? null) ? $next['doc'] : $doc;
                $page['items'] = $next['items'] ?? [];
            }
        }
        $imported = ap_follow_fallback_ingest_items(
            is_array($page['items'] ?? null) ? $page['items'] : [],
            (int) $config['page_limit'],
            true,
            $known,
            $ingest
        );
        $result['imported'] += $imported;
        if ($featured !== '' && $budget > 0) {
            $pins = ap_follow_fallback_fetch_page(
                $fetch,
                $featured,
                is_string($saved['featured_etag'] ?? null) ? (string) $saved['featured_etag'] : null,
                is_string($saved['featured_last_modified'] ?? null) ? (string) $saved['featured_last_modified'] : null,
                $actor,
                $result
            );
            if (!empty($pins['etag'])) {
                $store['featured_etag'] = $pins['etag'];
            }
            if (!empty($pins['last_modified'])) {
                $store['featured_last_modified'] = $pins['last_modified'];
            }
            if (!empty($pins['ok']) && (int) ($pins['status'] ?? 0) !== 304) {
                $result['imported'] += ap_follow_fallback_ingest_items(
                    is_array($pins['items'] ?? null) ? $pins['items'] : [],
                    (int) $config['featured_limit'],
                    false,
                    $known,
                    $ingest
                );
            }
        }
        ap_follow_fallback_state_put($db, $store);
    }
    return $result;
}

/**
 * @param array<string,mixed> $result
 * @return array<string,mixed>
 */
function ap_follow_fallback_fetch_page(callable $fetch, string $url, ?string $etag, ?string $lastModified, string $actorId, array &$result): array
{
    $response = $fetch($url, $etag, $lastModified);
    if (!is_array($response)) {
        $response = [];
    }
    $result['requests'] += max(1, (int) ($response['requests'] ?? 1));
    $status = (int) ($response['status'] ?? 0);
    $out = [
        'ok' => $status === 304 || ($status >= 200 && $status < 300),
        'status' => $status,
        'etag' => ap_follow_fallback_validator(is_string($response['etag'] ?? null) ? (string) $response['etag'] : null) ?? '',
        'last_modified' => ap_follow_fallback_validator(is_string($response['last_modified'] ?? null) ? (string) $response['last_modified'] : null) ?? '',
        'items' => [],
        'next' => '',
        'doc' => null,
    ];
    if ($status === 304 || $status < 200 || $status >= 300) {
        return $out;
    }
    $decoded = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($decoded)) {
        $out['ok'] = false;
        return $out;
    }
    $page = ap_follow_fallback_page($decoded, $actorId);
    $out['doc'] = $decoded;
    $out['items'] = $page['items'];
    $out['next'] = $page['next'];
    return $out;
}

/**
 * @param list<array{object_id:string,activity:array<string,mixed>}> $items
 */
function ap_follow_fallback_ingest_items(array $items, int $limit, bool $stopAtSeen, callable $known, callable $ingest): int
{
    $ids = [];
    $byId = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = rtrim((string) ($item['object_id'] ?? ''), '/');
        if ($id === '') {
            continue;
        }
        $ids[] = $id;
        $byId[$id] = $item['activity'] ?? null;
    }
    $seen = [];
    $fresh = 0;
    foreach ($ids as $id) {
        if ($known($id)) {
            $seen[] = $id;
            if ($stopAtSeen) {
                break;
            }
            continue;
        }
        $fresh++;
        if ($fresh >= $limit) {
            break;
        }
    }
    $picked = ap_follow_fallback_select_new($ids, $seen, $limit, $stopAtSeen);
    $imported = 0;
    foreach ($picked['ids'] as $id) {
        $activity = $byId[$id] ?? null;
        if (!is_array($activity)) {
            continue;
        }
        if ($ingest($activity)) {
            $imported++;
        }
    }
    return $imported;
}
