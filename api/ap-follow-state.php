<?php
/**
 * Shared follow state, delivery logging and inbox host timestamps.
 * Keep scheduled recovery helpers in the CLI-only ap-follow-fallback-worker.php.
 */
declare(strict_types=1);

function ap_follow_state_normalize(string $state): string
{
    $state = strtolower(trim($state));
    return in_array($state, ['pending', 'accepted', 'rejected', 'unknown'], true) ? $state : 'unknown';
}

/** send → pending, accept → accepted, reject → rejected. */
function ap_follow_state_apply(string $current, string $event): string
{
    $event = strtolower(trim($event));
    if ($event === 'send') {
        return 'pending';
    }
    if ($event === 'accept') {
        return 'accepted';
    }
    if ($event === 'reject') {
        return 'rejected';
    }
    return ap_follow_state_normalize($current);
}

function ap_follow_state_id(mixed $value): string
{
    if (is_string($value)) {
        $value = trim($value);
        return str_starts_with($value, 'https://') ? rtrim($value, '/') : '';
    }
    if (is_array($value) && array_key_exists('id', $value)) {
        return ap_follow_state_id($value['id']);
    }
    return '';
}

function ap_follow_actor_is_local(string $actorId, string $localActor): bool
{
    $actorId = rtrim(trim($actorId), '/');
    $localActor = rtrim(trim($localActor), '/');
    if ($actorId === '' || $localActor === '' || !str_starts_with($actorId, 'https://')) {
        return false;
    }
    if ($actorId === $localActor) {
        return true;
    }
    $localHost = strtolower((string) (parse_url($localActor, PHP_URL_HOST) ?: ''));
    $actorHost = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?: ''));
    $path = (string) (parse_url($actorId, PHP_URL_PATH) ?: '');
    return $localHost !== ''
        && $actorHost === $localHost
        && preg_match('#^/users/[A-Za-z0-9_]+$#', $path) === 1;
}

/**
 * Classify an incoming Accept/Reject of a Follow.
 *
 * @param array<string,mixed> $activity
 * @return array{kind:string,state:string,remote_actor:string,local_actor:string,follow_id:string,target_actor:string}|null
 */
function ap_follow_response_classify(array $activity, string $localActor): ?array
{
    $type = is_string($activity['type'] ?? null) ? strtolower(trim($activity['type'])) : '';
    if ($type !== 'accept' && $type !== 'reject') {
        return null;
    }
    $state = $type === 'accept' ? 'accepted' : 'rejected';
    $activityActor = ap_follow_state_id($activity['actor'] ?? null);
    $object = $activity['object'] ?? null;
    if (is_array($object) && strcasecmp((string) ($object['type'] ?? ''), 'Follow') === 0) {
        $innerActor = ap_follow_state_id($object['actor'] ?? null);
        $innerObject = ap_follow_state_id($object['object'] ?? null);
        $followId = ap_follow_state_id($object['id'] ?? null);
        if ($innerActor !== '' && ap_follow_actor_is_local($innerActor, $localActor)) {
            return [
                'kind' => 'outbound',
                'state' => $state,
                'remote_actor' => $activityActor,
                'local_actor' => $innerActor,
                'follow_id' => $followId,
                'target_actor' => $innerObject,
            ];
        }
        if ($innerObject !== '' && ap_follow_actor_is_local($innerObject, $localActor)) {
            return [
                'kind' => 'ack',
                'state' => $state,
                'remote_actor' => $innerActor,
                'local_actor' => $innerObject,
                'follow_id' => $followId,
                'target_actor' => $innerObject,
            ];
        }
        return null;
    }
    if (is_string($object) && str_starts_with(trim($object), 'https://')) {
        return [
            'kind' => 'by_id',
            'state' => $state,
            'remote_actor' => $activityActor,
            'local_actor' => '',
            'follow_id' => rtrim(trim($object), '/'),
            'target_actor' => '',
        ];
    }
    return null;
}

function ap_follow_response_actor_matches(string $activityActor, string $followedActor): bool
{
    $activityActor = rtrim(trim($activityActor), '/');
    $followedActor = rtrim(trim($followedActor), '/');
    if ($activityActor === '' || $followedActor === '' || !str_starts_with($activityActor, 'https://')) {
        return false;
    }
    if ($activityActor === $followedActor) {
        return true;
    }
    $left = strtolower((string) (parse_url($activityActor, PHP_URL_HOST) ?: ''));
    $right = strtolower((string) (parse_url($followedActor, PHP_URL_HOST) ?: ''));
    return $left !== '' && $left === $right;
}

/**
 * Record Accept/Reject of a follow we sent. Returns the inbox action name, or
 * null when the activity is not one of ours.
 *
 * @param array<string,mixed> $activity
 */
function ap_follow_response_apply(array $activity, string $localActor): ?string
{
    $class = ap_follow_response_classify($activity, $localActor);
    if ($class === null) {
        return null;
    }
    $rejected = $class['state'] === 'rejected';
    if ($class['kind'] === 'ack') {
        return $rejected ? null : 'follow_accept_ack';
    }
    $next = $rejected ? 'rejected' : 'accepted';
    $followId = $class['follow_id'] !== '' ? $class['follow_id'] : null;
    if ($class['kind'] === 'outbound') {
        $remote = $class['target_actor'];
        $owner = $class['local_actor'];
        $signer = ap_follow_state_id($activity['actor'] ?? null);
        if ($remote === '' || $owner === '' || !ap_follow_response_actor_matches($signer, $remote)) {
            return null;
        }
        if (function_exists('ap_following_upsert')) {
            ap_following_upsert($remote, $owner, $next, $followId);
        }
        return $rejected ? 'follow_rejected' : 'follow_accepted';
    }
    if ($class['kind'] === 'by_id' && function_exists('ap_db') && function_exists('ap_following_row_by_activity')) {
        try {
            $row = ap_following_row_by_activity(ap_db(), $class['follow_id']);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }
        $followed = rtrim((string) ($row['actor_id'] ?? ''), '/');
        $owner = rtrim((string) ($row['owner_actor_id'] ?? ''), '/');
        if ($followed === '' || $owner === '' || !ap_follow_response_actor_matches($class['remote_actor'], $followed)) {
            return null;
        }
        if (function_exists('ap_following_upsert')) {
            ap_following_upsert($followed, $owner, $next, $followId);
        }
        return $rejected ? 'follow_rejected' : 'follow_accepted';
    }
    return null;
}

function ap_delivery_is_follow_event(string $type): bool
{
    return in_array(strtolower(trim($type)), ['follow', 'accept', 'reject'], true);
}

function ap_delivery_should_log(bool $ok, string $type): bool
{
    return !$ok || ap_delivery_is_follow_event($type);
}

function ap_delivery_scrub(string $text, int $limit = 120): string
{
    $text = preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s', '', $text) ?? '';
    foreach ([
        '/signature="[^"]*"/i',
        '/keyid="[^"]*"/i',
        '/authorization:\s*\S+/i',
        '/bearer\s+\S+/i',
        '/digest:\s*sha-256=\S+/i',
        '/\b(?:signature|digest|keyid)\s*[:=]\s*\S+/i',
    ] as $pattern) {
        $text = preg_replace($pattern, '', $text) ?? '';
    }
    if (stripos($text, 'PRIVATE KEY') !== false) {
        return '';
    }
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
    if ($limit > 0 && strlen($text) > $limit) {
        $text = substr($text, 0, $limit);
    }
    return $text;
}

function ap_follow_fallback_host(string $raw): string
{
    $raw = strtolower(trim($raw));
    if ($raw === '') {
        return '';
    }
    if (str_contains($raw, '://')) {
        $host = parse_url($raw, PHP_URL_HOST);
        $raw = is_string($host) ? strtolower($host) : '';
    }
    $raw = explode('/', $raw)[0];
    $raw = preg_replace('/:\d+$/', '', rtrim($raw, '.')) ?? '';
    if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $raw) !== 1) {
        return '';
    }
    return $raw;
}

function ap_delivery_log_line(string $host, string $type, int $status, bool $ok, string $body = '', string $path = ''): string
{
    $host = ap_follow_fallback_host($host);
    if ($host === '') {
        $host = '-';
    }
    $type = preg_replace('/[^A-Za-z]/', '', $type) ?? '';
    if ($type === '' || strlen($type) > 32) {
        $type = 'Activity';
    }
    $path = explode('?', $path, 2)[0];
    if (preg_match('#^/[A-Za-z0-9._~%!$&\'()*+,;=:@/-]{0,80}$#', $path) !== 1) {
        $path = '';
    }
    $line = 'deliver host=' . $host . ' type=' . $type . ' status=' . $status . ' ok=' . ($ok ? '1' : '0');
    if ($path !== '') {
        $line .= ' path=' . $path;
    }
    if (!$ok) {
        $snippet = ap_delivery_scrub($body, 120);
        if ($snippet !== '') {
            $line .= ' body=' . $snippet;
        }
    }
    return $line;
}

function ap_delivery_log_path(): string
{
    $base = defined('AP_INBOX_LOG') ? (string) AP_INBOX_LOG : sys_get_temp_dir() . '/ap-inbox.log';
    return dirname($base) . '/ap-delivery.log';
}

function ap_delivery_should_rotate(int $size, int $cap): bool
{
    return $cap > 0 && $size >= $cap;
}

function ap_delivery_log_append(string $path, string $line, int $cap = 262144): void
{
    $line = rtrim($line, "\r\n");
    if ($path === '' || $line === '') {
        return;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return;
    }
    $size = is_file($path) ? (int) @filesize($path) : 0;
    if (ap_delivery_should_rotate($size, $cap)) {
        @unlink($path . '.1');
        @rename($path, $path . '.1');
    }
    $entry = '[' . gmdate('c') . '] ' . $line . "\n";
    @file_put_contents($path, $entry, FILE_APPEND | LOCK_EX);
}

function ap_delivery_log_result(
    string $host,
    string $type,
    int $status,
    bool $ok,
    string $body = '',
    string $path = '',
    ?string $logPath = null
): ?string {
    if (!ap_delivery_should_log($ok, $type)) {
        return null;
    }
    $line = ap_delivery_log_line($host, $type, $status, $ok, $body, $path);
    if (!$ok && !ap_delivery_is_follow_event($type)) {
        $key = ap_follow_fallback_host($host) . '|' . $status;
        $now = time();
        $recent = $GLOBALS['ap_delivery_log_recent'] ?? [];
        if (is_array($recent) && isset($recent[$key]) && ($now - (int) $recent[$key]) < 60) {
            return null;
        }
        $recent[$key] = $now;
        $GLOBALS['ap_delivery_log_recent'] = $recent;
    }
    ap_delivery_log_append($logPath ?? ap_delivery_log_path(), $line, 262144);
    return $line;
}

function ap_delivery_observe(string $inboxUrl, array $activity, int $status, bool $ok, string $body = ''): void
{
    $type = is_string($activity['type'] ?? null) ? (string) $activity['type'] : '';
    $host = strtolower((string) (parse_url($inboxUrl, PHP_URL_HOST) ?: ''));
    $path = (string) (parse_url($inboxUrl, PHP_URL_PATH) ?: '');
    ap_delivery_log_result($host, $type, $status, $ok, $body, $path);
}

/** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
function ap_following_rows_active(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (strtolower((string) ($row['follow_state'] ?? '')) === 'rejected') {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

function ap_following_has_state(PDO $db): bool
{
    static $cache = [];
    $key = spl_object_id($db);
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        if (function_exists('ap_schema_has_column') && function_exists('ap_db') && ap_db() === $db) {
            return $cache[$key] = ap_schema_has_column($db, 'following', 'follow_state');
        }
        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'pgsql') {
            $st = $db->prepare(
                'SELECT 1 FROM information_schema.columns
                 WHERE table_schema = current_schema() AND table_name = ? AND column_name = ? LIMIT 1'
            );
            $st->execute(['following', 'follow_state']);
            return $cache[$key] = (bool) $st->fetchColumn();
        }
        $names = array_column($db->query('PRAGMA table_info(following)')->fetchAll(), 'name');
        return $cache[$key] = in_array('follow_state', $names, true);
    } catch (Throwable $e) {
        return $cache[$key] = false;
    }
}

function ap_following_state_write(
    PDO $db,
    string $owner,
    string $actorId,
    ?string $host,
    string $now,
    ?string $followState,
    ?string $followActivityId
): bool {
    $owner = rtrim(trim($owner), '/');
    $actorId = rtrim(trim($actorId), '/');
    if ($owner === '' || $actorId === '') {
        return false;
    }
    $host = is_string($host) && $host !== '' ? strtolower($host) : null;
    $legacy = 'INSERT INTO following (owner_actor_id, actor_id, followed_at, host) VALUES (?, ?, ?, ?)
        ON CONFLICT(owner_actor_id, actor_id) DO NOTHING';
    if (!ap_following_has_state($db) || $followState === null) {
        if (!ap_following_has_state($db)) {
            $db->prepare($legacy)->execute([$owner, $actorId, $now, $host]);
            return true;
        }
        $db->prepare(
            'INSERT INTO following (owner_actor_id, actor_id, followed_at, host, follow_state, follow_activity_id, state_at)
             VALUES (?, ?, ?, ?, \'unknown\', NULL, NULL)
             ON CONFLICT(owner_actor_id, actor_id) DO NOTHING'
        )->execute([$owner, $actorId, $now, $host]);
        return true;
    }
    $state = ap_follow_state_normalize($followState);
    $followActivityId = is_string($followActivityId) && $followActivityId !== '' ? $followActivityId : null;
    $db->prepare(
        'INSERT INTO following (owner_actor_id, actor_id, followed_at, host, follow_state, follow_activity_id, state_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(owner_actor_id, actor_id) DO UPDATE SET
           follow_state = excluded.follow_state,
           follow_activity_id = COALESCE(excluded.follow_activity_id, following.follow_activity_id),
           state_at = excluded.state_at,
           host = COALESCE(excluded.host, following.host)'
    )->execute([$owner, $actorId, $now, $host, $state, $followActivityId, $now]);
    return true;
}

/** @return array<string,mixed>|null */
function ap_following_row_by_activity(PDO $db, string $followId): ?array
{
    $followId = rtrim(trim($followId), '/');
    if ($followId === '' || !ap_following_has_state($db)) {
        return null;
    }
    $st = $db->prepare(
        'SELECT owner_actor_id, actor_id, host, follow_state, follow_activity_id
         FROM following WHERE follow_activity_id = ? LIMIT 1'
    );
    $st->execute([$followId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function ap_inbox_host_seen_touch(PDO $db, string $host, string $type, int $nowUnix, int $minSeconds = 300): void
{
    $host = ap_follow_fallback_host($host);
    if ($host === '') {
        return;
    }
    $type = preg_replace('/[^A-Za-z]/', '', $type) ?? '';
    if ($type === '' || strlen($type) > 32) {
        $type = 'Activity';
    }
    $now = gmdate('c', $nowUnix);
    $cutoff = gmdate('c', $nowUnix - max(0, $minSeconds));
    $db->prepare(
        'INSERT INTO ap_inbox_host_seen (host, last_seen_at, last_type) VALUES (?, ?, ?)
         ON CONFLICT(host) DO UPDATE SET last_seen_at = excluded.last_seen_at, last_type = excluded.last_type
         WHERE ap_inbox_host_seen.last_seen_at <= ?'
    )->execute([$host, $now, $type, $cutoff]);
}

function ap_inbox_host_seen_note(string $host, string $type): void
{
    if (!function_exists('ap_db')) {
        return;
    }
    $local = function_exists('ap_local_actor_id') ? (string) ap_local_actor_id() : '';
    $localHost = strtolower((string) (parse_url($local, PHP_URL_HOST) ?: ''));
    if ($localHost !== '' && strtolower(trim($host)) === $localHost) {
        return;
    }
    try {
        ap_inbox_host_seen_touch(ap_db(), $host, $type, time(), 300);
    } catch (Throwable $e) {
        error_log('[ap-follow] inbox host seen skipped: ' . $e->getMessage());
    }
}
