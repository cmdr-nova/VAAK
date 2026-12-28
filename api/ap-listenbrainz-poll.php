<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/ap-rust-worker-bridge.php';

function ap_listenbrainz_clip(mixed $value): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($value, 'UTF-8')) ?? '');
    if (mb_strlen($value, 'UTF-8') > AP_LISTENBRAINZ_TEXT_MAX) {
        $value = rtrim(mb_substr($value, 0, AP_LISTENBRAINZ_TEXT_MAX - 1, 'UTF-8')) . '…';
    }
    return $value;
}

function ap_listenbrainz_uuid(mixed $value): string
{
    $value = is_string($value) ? strtolower(trim($value)) : '';
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1 ? $value : '';
}

/**
 * Pull track, artist, album, cover and time out of one ListenBrainz listen.
 *
 * @param mixed $listen one element of payload.listens
 * @return array{track:string,artist:string,release:string,cover:string,listened_at:int}|null
 */
function ap_listenbrainz_parse_listen(mixed $listen): ?array
{
    if (!is_array($listen) || !is_array($listen['track_metadata'] ?? null)) {
        return null;
    }
    $meta = $listen['track_metadata'];
    $track = ap_listenbrainz_clip($meta['track_name'] ?? '');
    if ($track === '') {
        return null;
    }
    $mapping = is_array($meta['mbid_mapping'] ?? null) ? $meta['mbid_mapping'] : [];
    $info = is_array($meta['additional_info'] ?? null) ? $meta['additional_info'] : [];
    $cover = '';
    $caaRelease = ap_listenbrainz_uuid($mapping['caa_release_mbid'] ?? '');
    $caaId = $mapping['caa_id'] ?? null;
    if ($caaRelease !== '' && (is_int($caaId) || (is_string($caaId) && ctype_digit($caaId))) && (string) $caaId !== '' && strlen((string) $caaId) <= 20) {
        $cover = 'https://coverartarchive.org/release/' . $caaRelease . '/' . $caaId . '-250.jpg';
    } else {
        $release = ap_listenbrainz_uuid($mapping['release_mbid'] ?? '') ?: ap_listenbrainz_uuid($info['release_mbid'] ?? '');
        if ($release !== '') {
            $cover = 'https://coverartarchive.org/release/' . $release . '/front-250';
        }
    }
    return [
        'track' => $track,
        'artist' => ap_listenbrainz_clip($meta['artist_name'] ?? ''),
        'release' => ap_listenbrainz_clip($meta['release_name'] ?? ''),
        'cover' => $cover,
        'listened_at' => max(0, (int) ($listen['listened_at'] ?? 0)),
    ];
}

/**
 * GET one ListenBrainz API path through the outbound guard.
 * Returns status, decoded JSON (or null) and the X-RateLimit-Reset-In hint.
 *
 * @return array{status:int,json:mixed,reset_in:int,error:string}
 */
function ap_listenbrainz_http_get(string $path): array
{
    if (!function_exists('ap_net_curl_exec')) {
        require_once __DIR__ . '/ap-net-guard.php';
    }
    $url = AP_LISTENBRAINZ_API . $path;
    $ch = curl_init();
    if ($ch === false) {
        return ['status' => 0, 'json' => null, 'reset_in' => 0, 'error' => 'curl unavailable'];
    }
    $resetIn = 0;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_MAXFILESIZE => 262144,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => vaak_user_agent('ListenBrainz'),
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$resetIn): int {
            if (stripos($line, 'x-ratelimit-reset-in:') === 0) {
                $resetIn = max(0, min(3600, (int) trim(substr($line, 21))));
            }
            return strlen($line);
        },
    ]);
    $body = ap_net_curl_exec($ch, $url, 0);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = $body === false ? (ap_net_last_refusal() ?: curl_error($ch) ?: 'request failed') : '';
    curl_close($ch);
    $json = is_string($body) && $body !== '' ? json_decode($body, true) : null;
    return ['status' => $status, 'json' => $json, 'reset_in' => $resetIn, 'error' => $error];
}

/**
 * When to look again, in seconds. Someone mid-song gets a minute; recent
 * listeners two; idle accounts ten minutes.
 */
function ap_listenbrainz_next_delay(bool $playing, int $lastListenedAt, int $now): int
{
    if ($playing) {
        return 60;
    }
    if ($lastListenedAt > 0 && $lastListenedAt >= $now - 3600) {
        return 120;
    }
    return 600;
}

function ap_listenbrainz_failure_delay(int $failures): int
{
    return min(3600, 60 * (2 ** max(0, min(6, $failures - 1))));
}

/**
 * One poll for one stored row. $get(path) returns ap_listenbrainz_http_get()'s
 * shape; $pause() runs between the two calls so the worker stays at or under
 * ListenBrainz's one call per second. No database work here.
 *
 * While a song is playing only playing-now is fetched; the last listen is
 * refreshed once nothing is playing.
 *
 * @param array<string,mixed> $row
 * @param callable(string):array{status:int,json:mixed,reset_in:int,error:string} $get
 * @param callable():void $pause
 * @return array{rate_limited:int,update:array<string,int|string>}
 */
function ap_listenbrainz_poll(array $row, int $now, callable $get, callable $pause): array
{
    $name = trim((string) ($row['lb_username'] ?? ''));
    $base = '/1/user/' . rawurlencode($name);
    $failures = max(0, (int) ($row['failures'] ?? 0));
    $fail = static function (string $error, int $delay) use ($now, $failures): array {
        return ['rate_limited' => 0, 'update' => [
            'playing_track' => '', 'playing_artist' => '', 'playing_release' => '', 'playing_cover' => '',
            'failures' => $failures + 1, 'last_error' => substr($error, 0, 200), 'next_fetch_at' => $now + $delay,
        ]];
    };
    if ($name === '') {
        return $fail('no username', 3600);
    }
    $playing = null;
    $res = $get($base . '/playing-now');
    if ($res['status'] === 429) {
        return ['rate_limited' => max(1, (int) $res['reset_in']), 'update' => []];
    }
    if ($res['status'] === 404) {
        return $fail('ListenBrainz user not found', 3600);
    }
    if ($res['status'] !== 200 || !is_array($res['json']) || !is_array($res['json']['payload'] ?? null)) {
        return $fail($res['error'] !== '' ? $res['error'] : ('playing-now HTTP ' . $res['status']), ap_listenbrainz_failure_delay($failures + 1));
    }
    $payload = $res['json']['payload'];
    $listens = is_array($payload['listens'] ?? null) ? $payload['listens'] : [];
    if ($listens !== []) {
        $playing = ap_listenbrainz_parse_listen($listens[0]);
    }
    $update = [
        'playing_track' => $playing['track'] ?? '',
        'playing_artist' => $playing['artist'] ?? '',
        'playing_release' => $playing['release'] ?? '',
        'playing_cover' => $playing['cover'] ?? '',
        'fetched_at' => $now,
        'failures' => 0,
        'last_error' => '',
    ];
    $lastAt = max(0, (int) ($row['last_listened_at'] ?? 0));
    if ($playing === null) {
        $pause();
        $res = $get($base . '/listens?count=1');
        if ($res['status'] === 429) {
            $update['next_fetch_at'] = $now + max(60, (int) $res['reset_in']);
            return ['rate_limited' => max(1, (int) $res['reset_in']), 'update' => $update];
        }
        if ($res['status'] !== 200 || !is_array($res['json']) || !is_array($res['json']['payload'] ?? null)) {
            return $fail($res['error'] !== '' ? $res['error'] : ('listens HTTP ' . $res['status']), ap_listenbrainz_failure_delay($failures + 1));
        }
        $recent = is_array($res['json']['payload']['listens'] ?? null) ? $res['json']['payload']['listens'] : [];
        $last = $recent !== [] ? ap_listenbrainz_parse_listen($recent[0]) : null;
        if ($last !== null) {
            $update += [
                'last_track' => $last['track'],
                'last_artist' => $last['artist'],
                'last_release' => $last['release'],
                'last_cover' => $last['cover'],
                'last_listened_at' => $last['listened_at'],
            ];
            $lastAt = $last['listened_at'];
        }
    }
    $update['next_fetch_at'] = $now + ap_listenbrainz_next_delay($playing !== null, $lastAt, $now);
    return ['rate_limited' => 0, 'update' => $update];
}

/** @param array<string,int|string> $update */
function ap_listenbrainz_store_poll(PDO $db, int $userId, string $username, array $update, ?string $revision = null): void
{
    if ($update === []) {
        return;
    }
    $allowed = ['playing_track', 'playing_artist', 'playing_release', 'playing_cover', 'last_track', 'last_artist',
        'last_release', 'last_cover', 'last_listened_at', 'fetched_at', 'next_fetch_at', 'failures', 'last_error'];
    $sets = [];
    $args = [];
    foreach ($allowed as $column) {
        if (array_key_exists($column, $update)) {
            $sets[] = $column . ' = ?';
            $args[] = $update[$column];
        }
    }
    $sets[] = 'updated_at = ?';
    $args[] = gmdate('c');
    $args[] = $userId;
    $args[] = $username;
    $guard = '';
    if ($revision !== null) {
        $guard = ' AND ' . ap_listenbrainz_revision($db, 'ap_listenbrainz_links') . ' = ?
            AND EXISTS (SELECT 1 FROM ap_users u WHERE u.id=ap_listenbrainz_links.owner_user_id AND u.disabled_at IS NULL)';
        $args[] = $revision;
    }
    $db->prepare('UPDATE ap_listenbrainz_links SET ' . implode(', ', $sets) . ' WHERE owner_user_id = ? AND lb_username = ?' . $guard)
        ->execute($args);
}

// Claude: xmin is a short-lived compare-and-swap token for one cron batch.
// Settings can unlink and relink the same username within a single second.
function ap_listenbrainz_revision(PDO $db, string $alias): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? "$alias.xmin::text" : "$alias.updated_at";
}

function ap_listenbrainz_run_due(PDO $db, int $limit, int $now, callable $get, callable $store, callable $pause): string
{
    $limit = max(1, min(100, $limit));
    $version = ap_listenbrainz_revision($db, 'l');
    $eligible = " FROM ap_listenbrainz_links l JOIN ap_users u ON u.id=l.owner_user_id
        WHERE l.next_fetch_at <= ? AND u.disabled_at IS NULL AND l.owner_user_id > 0";
    $read = $db->prepare("SELECT l.owner_user_id, l.lb_username, l.failures, l.last_listened_at, $version AS revision
        $eligible AND l.owner_user_id=? AND $version=?");
    $load = static function (array $candidate) use ($read, $now): ?array {
        $read->execute([$now, $candidate['owner'], $candidate['version']]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    };
    // Recheck after pacing, including the optional recent-listens request.
    $cancelled = false;
    $save = static function (array $row, array $result) use ($store, &$cancelled): void {
        // A skipped HTTP operation is neither a provider failure nor a retry.
        if (!$cancelled) $store($row, $result);
        $cancelled = false;
    };
    $fetch = static function (string $path, array $row) use ($pause, $load, $get, &$cancelled): array {
        $pause();
        $live = $load(['owner'=>$row['owner_user_id'], 'version'=>$row['revision']]);
        if (!$live || $live['lb_username'] !== $row['lb_username']) {
            $cancelled = true;
            return ['status'=>0, 'json'=>null, 'reset_in'=>0, 'error'=>'link changed'];
        }
        return $get($path);
    };
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && !$db->inTransaction()
        && str_starts_with((string)getenv('AP_DB_DSN'), 'pgsql:') && getenv('VAAK_RUST_LISTENBRAINZ') !== '0') {
        $ids = $db->query("SELECT pg_backend_pid(), 'ap_listenbrainz_links'::regclass::oid, 'ap_users'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $args = ['--backend',(string)$ids[0],'--table',(string)$ids[1],'--users',(string)$ids[2],
            '--now',(string)$now,'--limit',(string)$limit];
        if (ap_listenbrainz_rust_batch([], $fetch, $save, 'time', $load, $args) !== null) return 'rust';
    }
    $plan = $db->prepare("SELECT l.owner_user_id AS owner, $version AS version $eligible
        ORDER BY l.next_fetch_at,l.owner_user_id LIMIT $limit");
    $plan->execute([$now]);
    foreach ($plan->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
        $row = $load($candidate);
        if (!$row) continue;
        $result = ap_listenbrainz_poll($row, time(), static fn ($path) => $fetch($path, $row), static fn () => null);
        $save($row, $result);
        if ($result['rate_limited'] > 0) break;
    }
    return 'pdo';
}

// The offline parity adapter supplies rows directly. The timer resolves
// each candidate locally so Rust never receives a username or provider URL.
function ap_listenbrainz_rust_batch(array $rows, callable $get, callable $store, callable $clock,
    ?callable $load = null, array $args = []): ?array
{
    $row = null;
    $i = 0;
    $phase = 'next';
    return ap_rust_worker_exchange($load ? 'listenbrainz-due' : 'listenbrainz-poll', $args, static function (array $msg) use (
        $rows, $get, $store, $clock, $load, &$row, &$i, &$phase
    ): string {
        $op = $msg['op'];
        if ($op === 'next' && $phase === 'next') {
            $row = $load ? $load($msg) : ($rows[$i] ?? null);
        }
        if ($op === 'next' && $phase === 'next' && $row === null) return 'null';
        if ($op !== $phase || $row === null) throw new RuntimeException('Unexpected ListenBrainz poll step');
        $name = trim((string) $row['lb_username']);
        if ($op === 'next') {
            $phase = $name === '' ? 'store' : 'playing-now';
            return json_encode([
                'now' => $clock(), 'blank' => $name === '',
                'failures' => (int) $row['failures'], 'last' => (int) $row['last_listened_at'],
            ], JSON_THROW_ON_ERROR);
        }
        if ($op === 'store') {
            $result = $msg['result'];
            $store($row, $result);
            $i++;
            $phase = $result['rate_limited'] > 0 ? 'stop' : 'next';
            return 'true';
        }
        $path = $op === 'playing-now' ? '/playing-now' : '/listens?count=1';
        $url = '/1/user/' . rawurlencode($name) . $path;
        $res = $load ? $get($url, $row) : $get($url);
        $payload = $res['json']['payload'] ?? null;
        $valid = is_array($payload);
        $song = $valid ? ap_listenbrainz_parse_listen($payload['listens'][0] ?? null) : null;
        $phase = $op === 'playing-now' && $res['status'] === 200 && $valid && $song === null
            ? 'listens' : 'store';
        return json_encode([
            'status' => $res['status'], 'reset' => $res['reset_in'], 'valid' => $valid,
            'song' => $song, 'error' => mb_strcut($res['error'], 0, 200, 'UTF-8'),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    });
}
