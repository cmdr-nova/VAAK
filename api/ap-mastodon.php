<?php
/**
 * Mastodon-compatible API shim for Ice Cubes / Tusky (multi-user; token-bound actor).
 * Routes: /api/v1/*, /api/v2/*, /oauth/*
 *
 * Define AP_MASTO_LIB_ONLY before require to load helpers without HTTP dispatch
 * (used by bin/home-timeline-warm.php and similar CLI warmers).
 */
declare(strict_types=1);

if (!defined('AP_MASTO_LIB_ONLY')) {
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
}

require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-shadow-http.php';
require_once __DIR__ . '/ap-auth.php';
require_once __DIR__ . '/ap-r2.php';
require_once __DIR__ . '/ap-masto-entities.php';
require_once __DIR__ . '/ap-lists.php';
require_once __DIR__ . '/ap-visibility.php';
require_once __DIR__ . '/ap-masto-gaps.php';
require_once __DIR__ . '/ap-masto-request.php';
require_once __DIR__ . '/ap-masto-account-statuses.php';

if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once __DIR__ . '/ap-inbox.php';

// CLI / worker includes can load helpers without dispatching HTTP.
if (!defined('AP_MASTO_LIB_ONLY')) {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    $path = rtrim($path, '/') ?: '/';

    // CORS for mobile apps (preflight)
    if ($method === 'OPTIONS') {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key');
        http_response_code(204);
        exit;
    }
    header('Access-Control-Allow-Origin: *');

    // Deadline for remote fetches + slow/unknown route counters.
    ap_masto_request_begin($method, $path);
    // Mastodon's rate limits (300 per 5 min per token and per IP, media and
    // deletes 30 per 30 min); answers 429 and exits when over.
    ap_masto_rate_limit($method, $path, ap_masto_bearer_raw(), ap_client_ip());

    try {
        ap_masto_dispatch($method, $path);
    } catch (Throwable $e) {
        error_log('[ap-mastodon] ' . $e->getMessage());
        ap_masto_json(['error' => 'Internal server error'], 500);
    }
}

function ap_masto_dispatch(string $method, string $path): void
{
    // ----- OAuth -----
    if ($path === '/oauth/authorize') {
        ap_masto_oauth_authorize($method);
        return;
    }
    if ($path === '/oauth/token' && $method === 'POST') {
        ap_masto_oauth_token();
        return;
    }
    if ($path === '/oauth/revoke' && $method === 'POST') {
        ap_masto_oauth_revoke();
        return;
    }

    // ----- Instance (public) -----
    if ($path === '/api/v1/instance' && ($method === 'GET' || $method === 'HEAD')) {
        ap_masto_json(ap_masto_instance_v1());
        return;
    }
    if ($path === '/api/v2/instance' && ($method === 'GET' || $method === 'HEAD')) {
        ap_masto_json(ap_masto_instance_v2());
        return;
    }
    if ($path === '/api/v1/instance/peers' && ($method === 'GET' || $method === 'HEAD')) {
        ap_masto_json(ap_masto_instance_peers());
        return;
    }

    // ----- App registration (public) -----
    if ($path === '/api/v1/apps' && $method === 'POST') {
        ap_masto_apps_create();
        return;
    }
    if ($path === '/api/v1/apps/verify_credentials' && $method === 'GET') {
        $token = ap_masto_require_token(null); // any token / or client credentials later
        $app = ap_oauth_app_by_client_id((string) $token['client_id']);
        require_once __DIR__ . '/ap-webpush.php';
        ap_masto_json([
            'name' => $app['client_name'] ?? 'app',
            'website' => $app['website'] ?? null,
            'vapid_key' => ap_webpush_vapid_public_key(),
            // Mastodon 4.3+: what this token may actually do, so a client
            // can see a missing write scope before a post is refused.
            'scopes' => array_values(array_filter(preg_split('/\s+/', trim((string) ($token['scopes'] ?? ''))) ?: [], 'strlen')),
        ]);
        return;
    }

    // ----- Authenticated API -----
    if (str_starts_with($path, '/api/v1/') || str_starts_with($path, '/api/v2/')) {
        ap_masto_api($method, $path);
        return;
    }

    ap_masto_json(['error' => 'Not found'], 404);
}

/**
 * Parse Mastodon notification type filters from query string.
 * Supports types[]=… / types=a,b and exclude_types[]=… / exclude_types=a,b.
 *
 * IMPORTANT: grouped_types[] is NOT a filter. In Mastodon v2 it only says which
 * types may be collapsed into groups (favourite/follow/reblog). Ice Cubes always
 * sends grouped_types[]=favourite&follow&reblog — treating that as `types` was
 * hiding mentions/quotes/polls from the notifications tab.
 *
 * @return array{0:list<string>,1:list<string>} [types, exclude]
 */
function ap_masto_parse_notification_type_filters(): array
{
    $parse = static function (string $key, string $altKey): array {
        $out = [];
        if (isset($_GET[$key]) && is_array($_GET[$key])) {
            foreach ($_GET[$key] as $t) {
                if (is_string($t) && $t !== '') {
                    $out[] = $t;
                }
            }
        } elseif (isset($_GET[$altKey]) && is_array($_GET[$altKey])) {
            foreach ($_GET[$altKey] as $t) {
                if (is_string($t) && $t !== '') {
                    $out[] = $t;
                }
            }
        } elseif (isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== '') {
            foreach (explode(',', $_GET[$key]) as $t) {
                $t = trim($t);
                if ($t !== '') {
                    $out[] = $t;
                }
            }
        }
        return array_values(array_unique($out));
    };
    return [$parse('types', 'types[]'), $parse('exclude_types', 'exclude_types[]')];
}

/** Default accept-everything notification policy (Mastodon 4.3+ / Ice Cubes). */
function ap_masto_notification_policy(): array
{
    return [
        'for_not_following' => 'accept',
        'for_not_followers' => 'accept',
        'for_new_accounts' => 'accept',
        'for_private_mentions' => 'accept',
        'for_limited_accounts' => 'accept',
        // Legacy boolean fields some clients still read
        'filter_not_following' => false,
        'filter_not_followers' => false,
        'filter_new_accounts' => false,
        'filter_private_mentions' => false,
        'summary' => [
            'pending_requests_count' => 0,
            'pending_notifications_count' => 0,
        ],
    ];
}

/**
 * Actor id of the VAAK account named by the first bare @name in a private
 * mention ("@juno_flux hi"), or null. @user@host mentions are handled by the
 * caller; disabled accounts are skipped.
 */
function ap_masto_dm_local_mention_peer(string $status): ?string
{
    if (!preg_match_all('/(?<![A-Za-z0-9_@\/.])@([A-Za-z0-9_]{1,64})(?![A-Za-z0-9_@])/', $status, $mm)) {
        return null;
    }
    foreach ($mm[1] as $name) {
        try {
            $st = ap_db()->prepare('SELECT actor_id FROM ap_users WHERE LOWER(actor_key) = ? AND disabled_at IS NULL LIMIT 1');
            $st->execute([strtolower($name)]);
            $actor = (string) ($st->fetchColumn() ?: '');
        } catch (Throwable $e) {
            error_log('[ap-masto] dm local mention: ' . $e->getMessage());
            return null;
        }
        if ($actor !== '') {
            return rtrim($actor, '/');
        }
    }
    return null;
}

/**
 * Follow/unfollow of a Bluesky account from a Mastodon app: queue it on the
 * signed-in account's Bluesky (ap_bsky_masto_api_follow). handled=false means
 * the ActivityPub path should run instead.
 *
 * @return array{handled:bool,ok?:bool,error?:string}
 */
function ap_masto_bsky_follow_route(string $actor, bool $want): array
{
    if (!function_exists('ap_bsky_masto_api_follow')) {
        require_once __DIR__ . '/ap-bsky.php';
    }
    $ownerId = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    return ap_bsky_masto_api_follow($ownerId, $actor, $want);
}

function ap_masto_json(mixed $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    // Remote polls carry the viewer's vote, so they join the response here
    // instead of inside status builders whose output can be cached.
    if ($code === 200 && function_exists('ap_masto_attach_remote_polls')) {
        $data = ap_masto_attach_remote_polls($data);
    }
    // INVALID_UTF8_SUBSTITUTE: never emit an empty body (Ice Cubes →
    // "The data couldn't be read because it isn't in the correct format").
    $json = json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($json === false) {
        error_log('[ap-masto] json_encode failed: ' . json_last_error_msg());
        http_response_code(500);
        echo '{"error":"JSON encode failed"}';
        exit;
    }
    echo $json;
    exit;
}

/** Build pagination URLs on the host the Mastodon client connected to. */
function ap_masto_timeline_base_url(string $path): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'vaak.monster');
    // HTTP_HOST may include a port for local/dev clients; keep it, but never
    // allow arbitrary URL text to enter a generated Link header.
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', $host) ?: 'vaak.monster';
    return 'https://' . $host . $path;
}

/**
 * Mastodon-style Link pagination for timeline arrays (Ice Cubes uses these).
 *
 * @param list<array<string,mixed>> $statuses
 * @param array<string,scalar|null> $extraQuery
 */
/**
 * Link header for a timeline page. next is max_id of the last id and prev is
 * min_id of the first id. since_id is never written here. The limit is the
 * requested limit, including a value the list itself will clamp.
 *
 * @param list<array<string,mixed>> $statuses
 * @param array<string,scalar|null> $extraQuery
 */
function ap_masto_timeline_link(array $statuses, string $path, int $limit, array $extraQuery = []): string
{
    if (!$statuses) {
        return '';
    }
    $first = (string) ($statuses[0]['id'] ?? '');
    $last = (string) ($statuses[count($statuses) - 1]['id'] ?? '');
    $base = ap_masto_timeline_base_url($path);
    $parts = [];
    if ($last !== '') {
        $q = array_merge(['limit' => $limit, 'max_id' => $last], $extraQuery);
        $parts[] = '<' . $base . '?' . http_build_query($q) . '>; rel="next"';
    }
    if ($first !== '') {
        $q = array_merge(['limit' => $limit, 'min_id' => $first], $extraQuery);
        $parts[] = '<' . $base . '?' . http_build_query($q) . '>; rel="prev"';
    }
    return $parts ? implode(', ', $parts) : '';
}

/**
 * Favourites and bookmarks read limit and max_id only. since_id and min_id
 * on those requests do not move the page.
 *
 * @param array<string,mixed> $query
 * @return array{limit:int,max_id:?string}
 */
function ap_masto_library_list_request(array $query): array
{
    return [
        'limit' => isset($query['limit']) ? (int) $query['limit'] : 40,
        'max_id' => array_key_exists('max_id', $query) ? (string) $query['max_id'] : null,
    ];
}

function ap_masto_json_timeline(array $statuses, string $path, int $limit, array $extraQuery = []): void
{
    if ($path === '/api/v1/timelines/home') {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    $link = ap_masto_timeline_link($statuses, $path, $limit, $extraQuery);
    if ($link !== '') {
        header('Link: ' . $link);
    }
    ap_masto_json($statuses);
}

/** Short-lived timeline JSON cache dir (Ice Cubes polls aggressively). */
function ap_masto_timeline_cache_dir(): string
{
    $dir = '/var/lib/mkultra/ap/timeline-json-cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
}

function ap_masto_timeline_cache_key(string $path, int $limit, ?string $sinceId, array $extraQuery = []): string
{
    $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
    return 'vaak:timeline:v1:' . hash('sha256', json_encode([
        'u' => $owner, 'p' => $path, 'l' => $limit, 's' => $sinceId, 'x' => $extraQuery,
    ], JSON_UNESCAPED_SLASHES) ?: '');
}

/**
 * Drop Bluesky posts deleted after a cached timeline body was written.
 *
 * Every Bluesky card in a timeline body was built from a bsky_posts row, and
 * a Bluesky delete removes that row (ap_bsky_tombstone_uri), so a card whose
 * row is gone is a deleted post. Quoted posts are left alone: an uncached
 * quote target is normal. Returns the body unchanged when nothing is gone.
 */
function ap_masto_timeline_body_drop_deleted_bsky(string $body): string
{
    if (!str_contains($body, 'app.bsky.feed.post')) {
        return $body;
    }
    $items = json_decode($body);
    if (!is_array($items)) {
        return $body;
    }
    $isPost = static fn($status): string => (is_object($status) && is_string($status->uri ?? null)
        && str_starts_with($status->uri, 'at://') && str_contains($status->uri, '/app.bsky.feed.post/'))
        ? $status->uri : '';
    $uris = [];
    foreach ($items as $status) {
        foreach ([$status, is_object($status) ? ($status->reblog ?? null) : null] as $candidate) {
            $uri = $isPost($candidate);
            if ($uri !== '') {
                $uris[$uri] = true;
            }
        }
    }
    if ($uris === []) {
        return $body;
    }
    try {
        $list = array_keys($uris);
        $st = ap_db()->prepare('SELECT bsky_uri FROM bsky_posts WHERE bsky_uri IN (' . implode(',', array_fill(0, count($list), '?')) . ')');
        $st->execute($list);
        $live = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
    } catch (Throwable $e) {
        return $body;
    }
    if (count($live) >= count($uris)) {
        return $body;
    }
    $kept = [];
    foreach ($items as $status) {
        foreach ([$status, is_object($status) ? ($status->reblog ?? null) : null] as $candidate) {
            $uri = $isPost($candidate);
            if ($uri !== '' && !isset($live[$uri])) {
                continue 2;
            }
        }
        $kept[] = $status;
    }
    $out = json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($out) ? $out : $body;
}

/**
 * Serve a cached timeline JSON body when fresh. Returns true if responded.
 *
 * @param array<string,scalar|null> $extraQuery
 */
function ap_masto_timeline_cache_try(string $path, int $limit, ?string $maxId, ?string $sinceId, array $extraQuery = [], int $ttlSec = 45, int $staleSec = 0, ?callable $onStale = null): bool
{
    // Home settings must be checked even when the Rust path misses.
    if ($path === '/api/v1/timelines/home' && $extraQuery !== []) {
        $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        $extraQuery['algorithm_enabled'] = ap_masto_home_algorithm_enabled($owner);
    }
    // Only cache "head" polls (no max_id scroll pages) — those are Ice Cubes' frequent refresh.
    if ($maxId !== null && $maxId !== '') {
        return false;
    }
    $redisKey = ap_masto_timeline_cache_key($path, $limit, $sinceId, $extraQuery);
    $redisCached = function_exists('ap_redis_json_get') ? ap_redis_json_get($redisKey) : null;
    if ($path === '/api/v1/timelines/home' && is_array($redisCached)) {
        $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        if (($redisCached['algorithm_enabled'] ?? null) !== ap_masto_home_algorithm_enabled($owner)) $redisCached = null;
    }
    if (is_array($redisCached) && isset($redisCached['created_at'], $redisCached['body'])) {
        $age = time() - (int) $redisCached['created_at'];
        // Past the fresh window but inside the stale one: answer now and let
        // the caller rebuild after the response (stale-while-revalidate).
        $stale = $staleSec > $ttlSec && $age >= $ttlSec && $age < $staleSec;
        if ($age >= 0 && ($age < $ttlSec || $stale) && is_string($redisCached['body']) && $redisCached['body'] !== '') {
            if ($stale && $onStale !== null) {
                $onStale();
            }
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            if ($path === '/api/v1/timelines/home') {
                header('Cache-Control: no-store, no-cache, must-revalidate');
                header('Pragma: no-cache');
                header('Expires: 0');
            }
            header('X-VAAK-TL-Cache: ' . ($stale ? 'stale' : 'redis'));
            header('X-VAAK-TL-Age: ' . $age);
            if (!empty($redisCached['link'])) header('Link: ' . (string) $redisCached['link']);
            echo ap_masto_timeline_body_drop_deleted_bsky($redisCached['body']);
            exit;
        }
    }
    $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
    $key = hash('sha256', json_encode([
        'u' => $owner,
        'p' => $path,
        'l' => $limit,
        's' => $sinceId,
        'x' => $extraQuery,
    ], JSON_UNESCAPED_SLASHES) ?: '');
    $file = ap_masto_timeline_cache_dir() . '/tl_' . $key . '.json';
    if (!is_file($file)) {
        return false;
    }
    if ($path === '/api/v1/timelines/home' && trim((string) @file_get_contents($file . '.algorithm')) !== (ap_masto_home_algorithm_enabled($owner) ? 'on' : 'off')) return false;
    $age = time() - (int) @filemtime($file);
    if ($age < 0 || $age >= $ttlSec) {
        return false;
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return false;
    }
    $metaFile = $file . '.link';
    $link = is_file($metaFile) ? trim((string) @file_get_contents($metaFile)) : '';
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    if ($path === '/api/v1/timelines/home') {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    header('X-VAAK-TL-Cache: hit');
    if ($link !== '') {
        header('Link: ' . $link);
    }
    echo ap_masto_timeline_body_drop_deleted_bsky($raw);
    exit;
}

/**
 * Home Axum-primary (Mentions M5 twin): try localhost shadow `/api/v1/timelines/home`
 * before PHP Redis/file hydrate. Head polls only (no max_id). On 200, echo body +
 * Link and exit. Miss/error → false so caller falls through.
 *
 * Flag: VAAK_HOME_AXUM_PRIMARY (default on). Rollback: set 0.
 * Base: VAAK_SHADOW_HTTP (loopback only; default http://127.0.0.1:8787).
 */
function ap_masto_timeline_home_axum_try(int $limit, ?string $maxId, ?string $sinceId, int $ownerUserId = 0): bool
{
    $enabled = getenv('VAAK_HOME_AXUM_PRIMARY');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled) {
        return false;
    }
    // Head-only — scroll pages are not in hydrate Redis (same as cache_try / Axum).
    if ($maxId !== null && $maxId !== '') {
        return false;
    }
    if ($ownerUserId < 1) {
        $ownerUserId = function_exists('ap_db_masto_owner_user_id')
            ? (int) ap_db_masto_owner_user_id()
            : (int) (function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0);
    }
    if ($ownerUserId < 1) {
        return false;
    }
    $limit = max(1, min(80, $limit));
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return false;
    }
    $query = [
        'owner_id' => $ownerUserId,
        'limit' => $limit,
    ];
    if ($sinceId !== null && $sinceId !== '') {
        $query['since_id'] = $sinceId;
    }
    $url = $base . '/api/v1/timelines/home?' . http_build_query($query);
    $body = null;
    $code = 0;
    $link = '';
    $started = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 120,
            CURLOPT_TIMEOUT_MS => 350,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Connection: close'], ap_shadow_http_auth_headers()),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$link): int {
                if (stripos($headerLine, 'Link:') === 0) {
                    $link = trim(substr($headerLine, 5));
                }
                return strlen($headerLine);
            },
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_string($raw)) {
            $body = $raw;
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 0.35,
                'header' => "Accept: application/json\r\nConnection: close\r\n" . ap_shadow_http_auth_header_text(),
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if (is_string($raw)) {
            $body = $raw;
        }
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hline) {
                $hline = (string) $hline;
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $hline, $m)) {
                    $code = (int) $m[1];
                } elseif (stripos($hline, 'Link:') === 0) {
                    $link = trim(substr($hline, 5));
                }
            }
        }
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('timelines.home.axum_fetch', (float) $ms);
    }
    if ($code !== 200 || !is_string($body) || $body === '') {
        return false;
    }
    // Must be a JSON array (Mastodon timeline shape); refuse error objects.
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        return false;
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('X-VAAK-TL-Cache: axum-shadow');
    if ($link !== '') {
        header('Link: ' . $link);
    }
    echo $body;
    exit;
}

// HTML Home Axum assist helpers live in ap-masto-entities.php
// (ap_masto_timeline_home_axum_fetch / ap_masto_timeline_home_hydrate_warm_async)
// so ap-admin soft-nav can call them without AP_MASTO_LIB_ONLY.

/**
 * @param list<array<string,mixed>> $statuses
 * @param array<string,scalar|null> $extraQuery
 */
function ap_masto_timeline_cache_store(array $statuses, string $path, int $limit, ?string $maxId, ?string $sinceId, array $extraQuery = []): void
{
    if ($maxId !== null && $maxId !== '') {
        return;
    }
    $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
    if ($path === '/api/v1/timelines/home' && $extraQuery !== []) { $extraQuery['algorithm_enabled'] = ap_masto_home_algorithm_enabled($owner); }
    $key = hash('sha256', json_encode([
        'u' => $owner,
        'p' => $path,
        'l' => $limit,
        's' => $sinceId,
        'x' => $extraQuery,
    ], JSON_UNESCAPED_SLASHES) ?: '');
    $file = ap_masto_timeline_cache_dir() . '/tl_' . $key . '.json';
    $json = json_encode(
        $statuses,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($json) || $json === '') {
        return;
    }
    // Persist Link header bits for cache hits.
    $link = '';
    if ($statuses) {
        $first = (string) ($statuses[0]['id'] ?? '');
        $last = (string) ($statuses[count($statuses) - 1]['id'] ?? '');
        $base = ap_masto_timeline_base_url($path);
        $parts = [];
        if ($last !== '') {
            $q = array_merge(['limit' => $limit, 'max_id' => $last], $extraQuery);
            $parts[] = '<' . $base . '?' . http_build_query($q) . '>; rel="next"';
        }
        if ($first !== '') {
            $q = array_merge(['limit' => $limit, 'min_id' => $first], $extraQuery);
            $parts[] = '<' . $base . '?' . http_build_query($q) . '>; rel="prev"';
        }
        $link = implode(', ', $parts);
    }
    if (function_exists('ap_redis_json_set')) {
        // Home hydrate must outlive ranked-warm (~70s) so Axum HTML assist can hit
        // across hard-refresh; Ice Cubes freshness still uses created_at vs 45s in cache_try.
        $redisTtl = ($path === '/api/v1/timelines/home') ? max(300, ap_masto_home_stale_secs()) : 45;
        ap_redis_json_set(ap_masto_timeline_cache_key($path, $limit, $sinceId, $extraQuery), [
            'created_at' => time(), 'body' => $json, 'link' => $link,
            'algorithm_enabled' => $path === '/api/v1/timelines/home' ? ap_masto_home_algorithm_enabled($owner) : null,
        ], max(5, min(3600, $redisTtl)));
    }
    @file_put_contents($file, $json, LOCK_EX);
    @file_put_contents($file . '.link', $link, LOCK_EX);
    if ($path === '/api/v1/timelines/home') @file_put_contents($file . '.algorithm', ap_masto_home_algorithm_enabled($owner) ? 'on' : 'off', LOCK_EX);
}

/**
 * Mastodon API Home (Ice Cubes) cost 3-14 s per page on prod (route report
 * 2026-12-13): a launch sends the head page and the next scroll page at
 * once, often twice, and each one was built from scratch side by side.
 * Head pages now serve the last head page while it is younger than this
 * (and rebuild after the response), concurrent head builds share one
 * build, and every built page warms the page after it in the background.
 * VAAK_MASTO_HOME_STALE_SECS (default 600, 0 = off).
 */
function ap_masto_home_stale_secs(): int
{
    $raw = getenv('VAAK_MASTO_HOME_STALE_SECS');
    if ($raw === false || trim((string) $raw) === '') {
        return 600;
    }
    return max(0, min(3600, (int) $raw));
}

/** Scroll pages warmed ahead stay this long (VAAK_MASTO_HOME_AHEAD_SECS, default 600, 0 = no warming). */
function ap_masto_home_ahead_secs(): int
{
    $raw = getenv('VAAK_MASTO_HOME_AHEAD_SECS');
    if ($raw === false || trim((string) $raw) === '') {
        return 600;
    }
    return max(0, min(3600, (int) $raw));
}

/**
 * Build one Mastodon API Home page (and store a head page in the head cache).
 *
 * @param array<string,scalar|null> $chronoExtra
 * @return list<array<string,mixed>>
 */
function ap_masto_home_api_build(int $limit, ?string $maxId, ?string $sinceId, array $chronoExtra): array
{
    $homeStatuses = ap_visibility_filter_statuses(
        ap_masto_timeline_home_merged($limit, $maxId, $sinceId, true),
        (int) ap_db_masto_owner_user_id()
    );
    ap_masto_timeline_cache_store($homeStatuses, '/api/v1/timelines/home', $limit, $maxId, $sinceId, $chronoExtra);
    return $homeStatuses;
}

function ap_masto_home_head_lock_key(int $limit): string
{
    return 'tl-home-head:' . (int) ap_db_masto_owner_user_id() . ':' . $limit;
}

/**
 * Head page body from the head cache when it was written at or after $since.
 *
 * @param array<string,scalar|null> $chronoExtra
 * @return list<array<string,mixed>>|null
 */
function ap_masto_home_head_cached_since(int $limit, array $chronoExtra, int $since): ?array
{
    $owner = (int) ap_db_masto_owner_user_id();
    $chronoExtra['algorithm_enabled'] = ap_masto_home_algorithm_enabled($owner);
    $env = function_exists('ap_redis_json_get')
        ? ap_redis_json_get(ap_masto_timeline_cache_key('/api/v1/timelines/home', $limit, null, $chronoExtra))
        : null;
    if (!is_array($env) || (int) ($env['created_at'] ?? 0) < $since || !is_string($env['body'] ?? null)) {
        return null;
    }
    $statuses = json_decode($env['body'], true);
    return is_array($statuses) && array_is_list($statuses) ? $statuses : null;
}

/**
 * Build the head page, or wait for the build another request already runs.
 *
 * @param array<string,scalar|null> $chronoExtra
 * @param callable():list<array<string,mixed>> $build
 * @return list<array<string,mixed>>
 */
function ap_masto_home_head_build_once(int $limit, array $chronoExtra, callable $build): array
{
    $canLock = function_exists('ap_redis_lock') && function_exists('ap_redis_client') && ap_redis_client('queue') !== null;
    if (!$canLock) {
        return $build();
    }
    $lock = ap_masto_home_head_lock_key($limit);
    $since = time();
    if (!ap_redis_lock($lock, 30)) {
        $waited = function_exists('ap_redis_stampede_wait')
            ? ap_redis_stampede_wait(static fn () => ap_masto_home_head_cached_since($limit, $chronoExtra, $since - 1), 8000)
            : null;
        if (is_array($waited)) {
            if (!headers_sent()) {
                header('X-VAAK-TL-Cache: head-shared');
            }
            return $waited;
        }
        return $build();
    }
    try {
        return $build();
    } finally {
        if (function_exists('ap_redis_unlock')) {
            ap_redis_unlock($lock);
        }
    }
}

/** Finish the response, then give background work its own time and deadline. */
function ap_masto_home_background_begin(): void
{
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    @set_time_limit(60);
    if (function_exists('ap_req_deadline_start')) {
        ap_req_deadline_start(15000);
    }
}

/**
 * Shutdown hook after a stale head page went out: rebuild the head page
 * once (lock shared with head builds) and warm the page after it.
 *
 * @param array<string,scalar|null> $chronoExtra
 */
function ap_masto_home_refresh_after_response(int $limit, array $chronoExtra): void
{
    if (!function_exists('ap_redis_lock') || !ap_redis_lock(ap_masto_home_head_lock_key($limit), 30)) {
        return;
    }
    try {
        ap_masto_home_background_begin();
        $page = ap_masto_home_api_build($limit, null, null, $chronoExtra);
    } catch (Throwable $e) {
        error_log('[masto-home] head refresh failed: ' . $e->getMessage());
        return;
    } finally {
        if (function_exists('ap_redis_unlock')) {
            ap_redis_unlock(ap_masto_home_head_lock_key($limit));
        }
    }
    ap_masto_home_warm_next($limit, $page);
}

/** @param list<array<string,mixed>> $page */
function ap_masto_home_warm_next_after_response(int $limit, array $page): void
{
    if (ap_masto_home_ahead_secs() < 1 || count($page) < $limit) {
        return;
    }
    register_shutdown_function('ap_masto_home_warm_next', $limit, $page);
}

/**
 * Build the scroll page that follows $page into the page cache, unless it
 * is cached or being built. Runs after the response.
 *
 * @param list<array<string,mixed>> $page
 */
function ap_masto_home_warm_next(int $limit, array $page): void
{
    $secs = ap_masto_home_ahead_secs();
    $last = $page !== [] ? (string) ($page[count($page) - 1]['id'] ?? '') : '';
    if ($secs < 1 || count($page) < $limit || $last === '' || !ctype_digit($last) || !function_exists('ap_redis_json_set')) {
        return;
    }
    $path = '/api/v1/timelines/home';
    $key = ap_masto_timeline_page_cache_key($path, $limit, $last, []);
    if (ap_masto_timeline_page_cache_get($key) !== null) {
        return;
    }
    if (!function_exists('ap_redis_lock') || !ap_redis_lock('tl-page-build:' . $key, 30)) {
        return;
    }
    try {
        ap_masto_home_background_begin();
        $next = ap_masto_home_api_build($limit, $last, null, []);
        ap_masto_timeline_page_cache_put($key, $next, max($secs, ap_masto_timeline_page_cache_secs()));
    } catch (Throwable $e) {
        error_log('[masto-home] warm next failed: ' . $e->getMessage());
    } finally {
        if (function_exists('ap_redis_unlock')) {
            ap_redis_unlock('tl-page-build:' . $key);
        }
    }
}

/**
 * Scroll pages (max_id) of the Mastodon API timelines are built from scratch
 * and can take seconds. Ice Cubes' "Load" row restarts its request whenever
 * the row is redrawn, so one slow page turned into several identical builds
 * running side by side, each slower for the others. Cache each scroll page
 * briefly per owner and let a repeat request wait for the build in flight.
 * VAAK_TL_PAGE_CACHE_SECS (default 90, 0 = off).
 */
function ap_masto_timeline_page_cache_secs(): int
{
    $raw = getenv('VAAK_TL_PAGE_CACHE_SECS');
    if ($raw === false || trim((string) $raw) === '') {
        return 90;
    }
    return max(0, min(600, (int) $raw));
}

/** @param array<string,scalar|null> $extraQuery */
function ap_masto_timeline_page_cache_key(string $path, int $limit, string $maxId, array $extraQuery = []): string
{
    $owner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
    return 'vaak:timeline:page:v1:' . hash('sha256', json_encode([
        'u' => $owner, 'p' => $path, 'l' => $limit, 'm' => $maxId, 'x' => $extraQuery,
    ], JSON_UNESCAPED_SLASHES) ?: '');
}

/**
 * The stored page exactly as it was sent: the JSON body plus the first and
 * last status ids for the Link header. The body is never decoded and
 * re-encoded: a PHP array round trip turns empty JSON objects such as media
 * `"meta":{}` into `[]`, which Ice Cubes cannot decode, so a repeated page
 * failed with Retry.
 *
 * @return array{body:string,first:string,last:string}|null
 */
function ap_masto_timeline_page_cache_get(string $key): ?array
{
    $env = function_exists('ap_redis_json_get') ? ap_redis_json_get($key) : null;
    if (!is_array($env) || !is_string($env['body'] ?? null) || ($env['v'] ?? 0) !== 2) {
        return null;
    }
    $body = $env['body'];
    if ($body === '' || $body[0] !== '[') {
        return null;
    }
    return ['body' => $body, 'first' => (string) ($env['first'] ?? ''), 'last' => (string) ($env['last'] ?? '')];
}

/** @param array{body:string,first:string,last:string} $page */
function ap_masto_timeline_page_send(array $page, string $path, int $limit, array $extraQuery): void
{
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    if ($path === '/api/v1/timelines/home') {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    header('X-VAAK-TL-Cache: page');
    $ids = $page['first'] !== '' ? [['id' => $page['first']], ['id' => $page['last']]] : [];
    $link = ap_masto_timeline_link($ids, $path, $limit, $extraQuery);
    if ($link !== '') {
        header('Link: ' . $link);
    }
    echo $page['body'];
}

/**
 * Answer a timeline request: head pages build directly, scroll pages go
 * through the short page cache with a build lock.
 *
 * @param array<string,scalar|null> $extraQuery Link header query (and cache key)
 * @param callable():list<array<string,mixed>> $build
 */
function ap_masto_timeline_page_respond(string $path, int $limit, ?string $maxId, array $extraQuery, callable $build, ?callable $after = null): void
{
    $respond = static function (array $statuses) use ($path, $limit, $extraQuery, $after): void {
        if ($after !== null) {
            $after($statuses);
        }
        ap_masto_json_timeline($statuses, $path, $limit, $extraQuery);
    };
    $secs = ap_masto_timeline_page_cache_secs();
    if ($maxId === null || $maxId === '' || $secs < 1 || !function_exists('ap_redis_json_set')) {
        $respond($build());
        return;
    }
    $key = ap_masto_timeline_page_cache_key($path, $limit, $maxId, $extraQuery);
    $cached = ap_masto_timeline_page_cache_get($key);
    $canLock = function_exists('ap_redis_lock') && function_exists('ap_redis_client') && ap_redis_client('queue') !== null;
    if ($cached === null && $canLock && !ap_redis_lock('tl-page-build:' . $key, 30)) {
        // Same page is being built by an earlier request: wait for it.
        $cached = function_exists('ap_redis_stampede_wait')
            ? ap_redis_stampede_wait(static fn () => ap_masto_timeline_page_cache_get($key), 8000)
            : null;
    } elseif ($cached === null) {
        try {
            $statuses = $build();
            ap_masto_timeline_page_cache_put($key, $statuses, $secs);
        } finally {
            if (function_exists('ap_redis_unlock')) {
                ap_redis_unlock('tl-page-build:' . $key);
            }
        }
        $respond($statuses);
        return;
    }
    if (is_array($cached)) {
        if ($after !== null) {
            $decoded = json_decode($cached['body'], true);
            $after(is_array($decoded) && array_is_list($decoded) ? $decoded : []);
        }
        ap_masto_timeline_page_send($cached, $path, $limit, $extraQuery);
        return;
    }
    // Waited out without a result: build it here.
    $respond($build());
}

/**
 * Store a scroll page in the page cache. Stores what ap_masto_json would
 * send (it adds the viewer's poll votes); the cache is per owner.
 *
 * @param list<array<string,mixed>> $statuses
 */
function ap_masto_timeline_page_cache_put(string $key, array $statuses, int $secs): void
{
    if (!function_exists('ap_redis_json_set') || $secs < 1) {
        return;
    }
    $sent = function_exists('ap_masto_attach_remote_polls') ? ap_masto_attach_remote_polls($statuses) : $statuses;
    $json = json_encode($sent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json) || $json === '' || !is_array($sent)) {
        return;
    }
    $sent = array_values($sent);
    ap_redis_json_set($key, [
        'v' => 2,
        'created_at' => time(),
        'body' => $json,
        'first' => (string) ($sent[0]['id'] ?? ''),
        'last' => (string) ($sent[count($sent) - 1]['id'] ?? ''),
    ], $secs);
}

function ap_masto_input(): array
{
    $ct = strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    if (str_contains($ct, 'application/json')) {
        $raw = file_get_contents('php://input') ?: '';
        $j = json_decode($raw, true);
        return is_array($j) ? $j : [];
    }
    return array_merge($_GET, $_POST);
}

/** Raw Bearer access token from Authorization header (plaintext). */
function ap_masto_bearer_raw(): string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($auth) || $auth === '') {
        return '';
    }
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Extra scopes in $orScopes are alternatives: the token passes if it covers
 * $needScope OR any of them (Mastodon lets "profile" read verify_credentials).
 */
function ap_masto_require_token(?string $needScope, string ...$orScopes): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $token = ap_oauth_token_lookup(is_string($auth) ? $auth : null);
    if (!$token) {
        ap_masto_json(['error' => 'The access token is invalid'], 401);
    }
    $scopes = (string) ($token['scopes'] ?? '');
    // Refuse legacy/app-only tokens from ever acting as the user
    if ($needScope !== null && (str_starts_with($scopes, 'app:') || $scopes === '')) {
        ap_masto_json(['error' => 'This method requires an authenticated user'], 403);
    }
    if ($needScope !== null && !ap_oauth_scopes_allow($scopes, $needScope)) {
        $allowed = false;
        foreach ($orScopes as $alt) {
            if (ap_oauth_scopes_allow($scopes, $alt)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            ap_masto_json(['error' => 'This action is outside the authorized scopes'], 403);
        }
    }
    // Bind request to the token's ap_users row.
    // Legacy NULL user_id tokens are cmdr_nova-only (pre-multi-user Ice Cubes).
    $userId = (int) ($token['user_id'] ?? 0);
    if ($userId < 1) {
        $userId = ap_db_cmdr_nova_user_id();
    }
    $user = ap_auth_user_by_id($userId);
    if (!$user || !empty($user['disabled_at'])) {
        // Never leave the request unbound (would tempt cmdr fallbacks elsewhere).
        ap_masto_json(['error' => 'The access token is invalid'], 401);
    }
    $GLOBALS['vaak_user'] = $user;
    $GLOBALS['vaak_owner_id'] = (int) $user['id'];
    $GLOBALS['vaak_actor_key'] = (string) $user['actor_key'];
    $GLOBALS['vaak_actor_id'] = rtrim((string) $user['actor_id'], '/');
    if (function_exists('ap_request_actor_set')) {
        ap_request_actor_set((string) $user['actor_key']);
    }
    return $token;
}

/** OAuth authorize brute-force guard (per IP, file-backed). */
function ap_masto_oauth_rate_path(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $dir = '/tmp/ap-oauth-rate';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . '/' . hash('sha256', $ip) . '.json';
}

/** @return bool true if attempts are still allowed */
function ap_masto_oauth_rate_ok(bool $clear = false): bool
{
    $path = ap_masto_oauth_rate_path();
    if ($clear) {
        @unlink($path);
        return true;
    }
    if (!is_file($path)) {
        return true;
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        @unlink($path);
        return true;
    }
    $fails = (int) ($data['fails'] ?? 0);
    $first = (int) ($data['first'] ?? 0);
    $window = 900; // 15 minutes
    if ($first > 0 && (time() - $first) > $window) {
        @unlink($path);
        return true;
    }
    return $fails < 8;
}

function ap_masto_oauth_rate_fail(): void
{
    $path = ap_masto_oauth_rate_path();
    $fails = 0;
    $first = time();
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $fails = (int) ($data['fails'] ?? 0);
            $first = (int) ($data['first'] ?? time());
            if ((time() - $first) > 900) {
                $fails = 0;
                $first = time();
            }
        }
    }
    $fails++;
    @file_put_contents($path, json_encode(['fails' => $fails, 'first' => $first]), LOCK_EX);
    @chmod($path, 0600);
}

function ap_masto_apps_create(): void
{
    // Light per-IP cap so anonymous app registration cannot flood the DB
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $dir = '/tmp/ap-apps-rate';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $path = $dir . '/' . hash('sha256', $ip) . '.json';
    $count = 0;
    $first = time();
    if (is_file($path)) {
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            $count = (int) ($data['count'] ?? 0);
            $first = (int) ($data['first'] ?? time());
            if ((time() - $first) > 3600) {
                $count = 0;
                $first = time();
            }
        }
    }
    if ($count >= 20) {
        ap_masto_json(['error' => 'Too many apps created from this IP. Try again later.'], 429);
    }

    $in = ap_masto_input();
    $name = (string) ($in['client_name'] ?? '');
    $redirect = (string) ($in['redirect_uris'] ?? $in['redirect_uri'] ?? '');
    $scopes = (string) ($in['scopes'] ?? 'read');
    $website = isset($in['website']) ? (string) $in['website'] : null;
    $res = ap_oauth_app_create($name, $redirect, $scopes, $website);
    if (empty($res['ok'])) {
        ap_masto_json(['error' => $res['error'] ?? 'Could not create app'], 400);
    }
    @file_put_contents($path, json_encode(['count' => $count + 1, 'first' => $first]), LOCK_EX);
    @chmod($path, 0600);
    ap_masto_json([
        'id' => (string) $res['id'],
        'name' => $name,
        'website' => $website,
        'redirect_uri' => $redirect,
        'client_id' => $res['client_id'],
        'client_secret' => $res['client_secret'],
        'vapid_key' => (static function (): string {
            require_once __DIR__ . '/ap-webpush.php';
            return ap_webpush_vapid_public_key();
        })(),
    ]);
}

/** Prefer POST body on authorize submit so hidden fields win over query string. */
function ap_masto_oauth_param(string $key, string $default = ''): string
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && array_key_exists($key, $_POST)) {
        return (string) $_POST[$key];
    }
    return (string) ($_GET[$key] ?? $_POST[$key] ?? $default);
}

/**
 * OAuth authorize with two-factor: after the password step the pending
 * sign-in lives in the PHP session, bound to the exact client, redirect,
 * scope, state and PKCE values, and expires like the web 2FA step.
 */
function ap_masto_oauth_2fa_binding(string $clientId, string $redirectUri, string $scope, string $state, string $challenge, string $challengeMethod): string
{
    return hash('sha256', (string) json_encode([$clientId, $redirectUri, $scope, $state, $challenge, strtoupper(trim($challengeMethod))]));
}

function ap_masto_oauth_2fa_begin(string $binding, int $userId): void
{
    ap_auth_start_session();
    $_SESSION['vaak_oauth_2fa'] = ['user_id' => $userId, 'at' => time(), 'fails' => 0, 'binding' => $binding];
}

/**
 * One code attempt for a pending OAuth sign-in, with the same limits as
 * the web login. keep=true means the code form should be shown again.
 *
 * @return array{user?:array,error?:string,keep:bool}
 */
function ap_masto_oauth_2fa_step(string $binding, string $code): array
{
    ap_auth_start_session();
    $pending = $_SESSION['vaak_oauth_2fa'] ?? null;
    $userId = is_array($pending) ? (int) ($pending['user_id'] ?? 0) : 0;
    $started = is_array($pending) ? (int) ($pending['at'] ?? 0) : 0;
    if ($userId < 1 || $started < 1 || time() - $started > 600
        || !hash_equals((string) ($pending['binding'] ?? ''), $binding)
    ) {
        unset($_SESSION['vaak_oauth_2fa']);
        return ['error' => 'Two-factor sign-in expired. Please sign in again.', 'keep' => false];
    }
    $attempt = ap_auth_2fa_pending_attempt($userId, $code, (int) ($pending['fails'] ?? 0));
    if ($attempt['status'] === 'invalid') {
        $_SESSION['vaak_oauth_2fa']['fails'] = $attempt['fails'];
        return ['error' => $attempt['error'], 'keep' => true];
    }
    unset($_SESSION['vaak_oauth_2fa']);
    if ($attempt['status'] !== 'ok') {
        return ['error' => $attempt['error'], 'keep' => false];
    }
    $user = ap_auth_user_by_id($userId);
    if (!is_array($user)) {
        return ['error' => 'Account is no longer available.', 'keep' => false];
    }
    return ['user' => $user, 'keep' => false];
}

function ap_masto_oauth_authorize(string $method): void
{
    // The password form must never be framed (clickjacking): frame-ancestors
    // 'none' and X-Frame-Options: DENY are enforced on every response here.
    require_once __DIR__ . '/ap-csp.php';
    ap_csp_send_headers('oauth');
    $clientId = ap_masto_oauth_param('client_id');
    $redirectUri = ap_masto_oauth_param('redirect_uri');
    $scope = ap_oauth_normalize_scopes(ap_masto_oauth_param('scope', 'read'));
    $state = ap_masto_oauth_param('state');
    $challenge = ap_masto_oauth_param('code_challenge');
    $challengeMethod = ap_masto_oauth_param('code_challenge_method');
    $responseType = ap_masto_oauth_param('response_type', 'code');

    $app = ap_oauth_app_by_client_id($clientId);
    $error = null;
    $challengeMethodNorm = strtoupper(trim($challengeMethod));
    $loginAvailable = false;
    try {
        $loginAvailable = (int) ap_db()->query(
            'SELECT COUNT(*) FROM ap_users WHERE disabled_at IS NULL'
        )->fetchColumn() > 0;
    } catch (Throwable $e) {
        $loginAvailable = false;
    }
    if (!$loginAvailable) {
        $loginAvailable = ap_app_password_is_set();
    }
    if ($responseType !== 'code') {
        $error = 'Unsupported response_type';
    } elseif (!$app) {
        $error = 'Unknown client_id';
    } elseif (!ap_oauth_redirect_allowed($app, $redirectUri)) {
        $error = 'redirect_uri mismatch';
    } elseif (!$loginAvailable) {
        $error = 'No accounts available. Create a user or set an app password in /admin → Security first.';
    } elseif ($challengeMethodNorm === 'PLAIN') {
        $error = 'PKCE method "plain" is not allowed; use S256.';
    } elseif ($challenge !== '') {
        // Optional PKCE (Ice Cubes sends none). When present, S256 only.
        if ($challengeMethodNorm !== 'S256') {
            $error = 'Only PKCE S256 is supported (or omit code_challenge).';
        }
    } elseif ($challengeMethodNorm !== '' && $challengeMethodNorm !== 'S256') {
        $error = 'Only PKCE S256 is supported.';
    }

    // Client/redirect/PKCE must be valid to show the login form (not auth failures).
    $configOk = ($error === null);
    $show2fa = false;

    if ($method === 'POST' && $configOk) {
        $binding = ap_masto_oauth_2fa_binding($clientId, $redirectUri, $scope, $state, $challenge, $challengeMethod);
        $user = null;
        if (!ap_masto_oauth_rate_ok()) {
            $error = 'Too many attempts. Try again in a few minutes.';
        } elseif ((string) ($_POST['oauth_step'] ?? '') === '2fa') {
            $step = ap_masto_oauth_2fa_step($binding, (string) ($_POST['code'] ?? ''));
            $user = $step['user'] ?? null;
            if (!is_array($user)) {
                $error = $step['error'] ?? 'Two-factor verification failed.';
                $show2fa = !empty($step['keep']);
            }
        } else {
            $username = (string) ($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            $limited = false;
            $verified = ap_auth_verify_credentials_limited($username, $password, $limited);
            if ($limited) {
                $error = 'Too many attempts. Try again in a few minutes.';
            } elseif ($verified === null) {
                ap_masto_oauth_rate_fail();
                $error = 'Invalid username or password';
            } else {
                ap_masto_oauth_rate_ok(true); // clear fail counter on success
                if (ap_auth_2fa_enabled((int) $verified['id'])) {
                    // No code is issued until the second factor passes.
                    ap_masto_oauth_2fa_begin($binding, (int) $verified['id']);
                    $show2fa = true;
                } else {
                    $user = $verified;
                }
            }
        }
        if (is_array($user)) {
            $granted = ap_oauth_normalize_scopes($scope);
            // Intersect with app's registered scopes
            $appScopes = ap_oauth_normalize_scopes((string) $app['scopes']);
            $parts = [];
            foreach (preg_split('/\s+/', $granted) ?: [] as $s) {
                if (ap_oauth_scopes_allow($appScopes, $s) || ap_oauth_scopes_allow($appScopes, explode(':', $s)[0])) {
                    $parts[] = $s;
                }
            }
            if (!$parts) {
                $error = 'Requested scopes do not overlap this app’s registered scopes.';
                ap_masto_oauth_rate_fail();
                // fall through to re-render authorize form with error
            } else {
                $code = ap_oauth_code_create(
                    $clientId,
                    implode(' ', $parts),
                    $redirectUri,
                    $challenge !== '' ? $challenge : null,
                    $challenge !== '' ? 'S256' : null,
                    (int) $user['id']
                );
                if ($redirectUri === 'urn:ietf:wg:oauth:2.0:oob') {
                    header('Content-Type: text/html; charset=utf-8');
                    echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">'
                        . '<body style="font:16px/1.4 system-ui;background:#111;color:#eee;padding:2rem">'
                        . '<h1>Authorization code</h1><p>Paste this back into the app:</p>'
                        . '<code style="font-size:1.2rem;word-break:break-all">' . htmlspecialchars($code) . '</code></body>';
                    exit;
                }
                $sep = str_contains($redirectUri, '?') ? '&' : '?';
                $loc = $redirectUri . $sep . 'code=' . rawurlencode($code);
                if ($state !== '') {
                    $loc .= '&state=' . rawurlencode($state);
                }
                // Custom-scheme clients (Ice Cubes: icecubesapp://) — WKWebView often
                // drops bare 302 Location to non-http(s) schemes and leaves the user
                // on the authorize form while /oauth/token gets a bad/missing code.
                // Serve an interstitial that also JS-navigates to the app callback.
                $isCustomScheme = !str_starts_with($redirectUri, 'https://')
                    && !str_starts_with($redirectUri, 'http://')
                    && $redirectUri !== 'urn:ietf:wg:oauth:2.0:oob';
                if ($isCustomScheme) {
                    // 200 (not 302): WKWebView often ignores Location: to custom schemes.
                    // Rendering this page lets meta-refresh / JS / tap open Ice Cubes.
                    http_response_code(200);
                    header('Content-Type: text/html; charset=utf-8');
                    $safeLoc = htmlspecialchars($loc, ENT_QUOTES, 'UTF-8');
                    $jsLoc = json_encode($loc, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
                    echo '<!doctype html><html><head><meta charset="utf-8">'
                        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                        . '<meta http-equiv="refresh" content="0;url=' . $safeLoc . '">'
                        . '<title>Returning to app…</title>'
                        . '<style>body{font:16px/1.45 system-ui,sans-serif;background:#0b0c0f;color:#e8e8e8;margin:0;padding:2rem}'
                        . 'a{color:#8bf}</style></head><body>'
                        . '<p>Authorized. Returning to Ice Cubes…</p>'
                        . '<p><a id="go" href="' . $safeLoc . '">Tap here if the app doesn’t open</a></p>'
                        . '<script>location.replace(' . $jsLoc . ');</script>'
                        . '</body></html>';
                    exit;
                }
                header('Location: ' . $loc, true, 302);
                exit;
            }
        }
    }

    $appName = htmlspecialchars((string) ($app['client_name'] ?? 'Unknown app'), ENT_QUOTES, 'UTF-8');
    $errHtml = $error ? '<p style="color:#f88">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</p>' : '';
    // Hard fail UX: never render a password form when client/redirect is invalid
    // (avoids phishing-style pages that look legit but can't succeed anyway).
    $canAuth = $configOk;
    $postedUser = htmlspecialchars((string) ($_POST['username'] ?? ''), ENT_QUOTES, 'UTF-8');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Authorize · mkultra.monster</title>'
        . '<style>body{font:16px/1.45 system-ui,sans-serif;background:#0b0c0f;color:#e8e8e8;margin:0;padding:2rem}'
        . '.card{max-width:420px;margin:0 auto;background:#16181d;border:1px solid #2a2e37;border-radius:14px;padding:1.5rem}'
        . 'h1{font-size:1.25rem;margin:0 0 .5rem}p{color:#9aa}label{display:block;margin-top:.6rem;color:#ccc;font-size:.9rem}'
        . 'input,button{width:100%;box-sizing:border-box;margin:.4rem 0;padding:.75rem;border-radius:10px;border:1px solid #333;background:#0c0c0c;color:#fff;font:inherit}'
        . 'button{background:#8bf;color:#000;border:0;font-weight:600;cursor:pointer;margin-top:.75rem}button:hover{filter:brightness(1.05)}</style></head><body><div class="card">'
        . '<h1>Authorize ' . $appName . '</h1>'
        . '<p>Sign in with your <strong>mkultra.monster</strong> account to allow this app to use it.</p>'
        . '<p>Scopes: <code>' . htmlspecialchars($scope, ENT_QUOTES, 'UTF-8') . '</code></p>'
        . ($canAuth ? '<p>Redirect: <code style="word-break:break-all">' . htmlspecialchars($redirectUri, ENT_QUOTES, 'UTF-8') . '</code></p>' : '')
        . $errHtml;
    if ($canAuth) {
        echo '<form method="post">'
            . '<input type="hidden" name="client_id" value="' . htmlspecialchars($clientId, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="redirect_uri" value="' . htmlspecialchars($redirectUri, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="scope" value="' . htmlspecialchars($scope, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="state" value="' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="response_type" value="code">'
            . ($challenge !== '' ? '<input type="hidden" name="code_challenge" value="' . htmlspecialchars($challenge, ENT_QUOTES, 'UTF-8') . '">' : '')
            . ($challengeMethod !== '' ? '<input type="hidden" name="code_challenge_method" value="' . htmlspecialchars($challengeMethod, ENT_QUOTES, 'UTF-8') . '">' : '')
            . ($show2fa
                ? '<input type="hidden" name="oauth_step" value="2fa">'
                    . '<label>Two-factor code<br><input type="text" name="code" required autocomplete="one-time-code" inputmode="numeric" placeholder="6-digit code or recovery code" autofocus></label>'
                    . '<button type="submit">Verify and authorize</button>'
                : '<label>Username<br><input type="text" name="username" required autocomplete="username" placeholder="username or email" value="' . $postedUser . '"></label>'
                    . '<label>Password<br><input type="password" name="password" required autocomplete="current-password" placeholder="Account password (admins may use app password)"></label>'
                    . '<button type="submit">Authorize</button>')
            . '</form>';
    } else {
        echo '<p style="margin-top:1rem">Fix the client configuration and try again from the app.</p>';
    }
    echo '</div></body></html>';
    exit;
}

function ap_masto_oauth_token(): void
{
    $in = ap_masto_input();
    // Accept camelCase too (defensive; Ice Cubes normally snake_cases JSON)
    foreach (
        [
            'grant_type' => 'grantType',
            'client_id' => 'clientId',
            'client_secret' => 'clientSecret',
            'redirect_uri' => 'redirectUri',
            'code_verifier' => 'codeVerifier',
            'refresh_token' => 'refreshToken',
        ] as $snake => $camel
    ) {
        if ((!isset($in[$snake]) || $in[$snake] === '') && isset($in[$camel])) {
            $in[$snake] = $in[$camel];
        }
    }
    $grant = (string) ($in['grant_type'] ?? '');
    $clientId = (string) ($in['client_id'] ?? '');
    $clientSecret = (string) ($in['client_secret'] ?? '');
    // HTTP Basic client auth (Mastodon-compatible)
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (($clientId === '' || $clientSecret === '') && is_string($auth) && preg_match('/^Basic\s+(\S+)$/i', $auth, $bm)) {
        $decoded = base64_decode($bm[1], true);
        if (is_string($decoded) && str_contains($decoded, ':')) {
            [$basicId, $basicSecret] = explode(':', $decoded, 2);
            if ($clientId === '') {
                $clientId = $basicId;
            }
            if ($clientSecret === '') {
                $clientSecret = $basicSecret;
            }
        }
    }
    $app = ap_oauth_app_by_client_id($clientId);
    if (!$app || !ap_oauth_app_check_secret($app, $clientSecret)) {
        ap_masto_json(['error' => 'invalid_client'], 401);
    }

    if ($grant === 'authorization_code') {
        $code = (string) ($in['code'] ?? '');
        $redirect = (string) ($in['redirect_uri'] ?? '');
        $verifier = isset($in['code_verifier']) ? (string) $in['code_verifier'] : null;
        $row = ap_oauth_code_consume($code, $clientId, $redirect, $verifier);
        if (!$row) {
            $why = ap_oauth_code_consume_debug($code, $clientId, $redirect, $verifier);
            try {
                file_put_contents(
                    '/tmp/oauth-token-debug.jsonl',
                    json_encode([
                        't' => gmdate('c'),
                        'event' => 'invalid_grant',
                        'why' => $why,
                        'client_prefix' => substr($clientId, 0, 12),
                        'redirect_uri' => $redirect,
                        'code_len' => strlen($code),
                    ], JSON_UNESCAPED_SLASHES) . "\n",
                    FILE_APPEND | LOCK_EX
                );
            } catch (Throwable $e) {
            }
            ap_masto_json([
                'error' => 'invalid_grant',
                'error_description' => $why,
            ], 400);
        }
        $tok = ap_oauth_token_create(
            $clientId,
            (string) $row['scopes'],
            isset($row['user_id']) ? (int) $row['user_id'] : null
        );
        ap_masto_json($tok);
    }

    if ($grant === 'refresh_token') {
        $refresh = (string) ($in['refresh_token'] ?? '');
        $tok = ap_oauth_token_refresh($clientId, $refresh);
        if (!$tok) {
            ap_masto_json(['error' => 'invalid_grant'], 400);
        }
        ap_masto_json($tok);
    }

    if ($grant === 'client_credentials') {
        // Do not mint tokens that can act as @cmdr_nova. Ice Cubes uses
        // authorization_code after the app-password gate.
        ap_masto_json([
            'error' => 'unsupported_grant_type',
            'error_description' => 'Use authorization_code with user consent',
        ], 400);
    }

    ap_masto_json(['error' => 'unsupported_grant_type'], 400);
}

function ap_masto_oauth_revoke(): void
{
    $in = ap_masto_input();
    $token = (string) ($in['token'] ?? '');
    if ($token !== '') {
        ap_oauth_token_revoke($token);
    }
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{}';
    exit;
}

/**
 * Query integer that never casts an array. Out-of-range numbers clamp.
 * Non-numeric values, including limit[]=1, keep $default.
 */
function ap_masto_bounded_int(mixed $raw, int $default, int $min, int $max): int
{
    if (is_int($raw)) {
        $n = $raw;
    } elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
        $n = (int) trim($raw);
    } else {
        return $default;
    }
    if ($n < $min) {
        return $min;
    }
    if ($n > $max) {
        return $max;
    }
    return $n;
}

/** @return list<string> */
function ap_masto_filter_contexts(): array
{
    return ['home', 'notifications', 'public', 'thread', 'account'];
}

function ap_masto_is_filters_path(string $path): bool
{
    return (bool) preg_match('#^/api/v[12]/filters(?:/\d+(?:/(?:keywords|statuses)(?:/\d+)?)?)?$#', $path);
}

function ap_masto_is_lists_path(string $path): bool
{
    return $path === '/api/v1/lists'
        || (bool) preg_match('#^/api/v1/lists/\d+$#', $path)
        || (bool) preg_match('#^/api/v1/lists/\d+/accounts$#', $path)
        || (bool) preg_match('#^/api/v1/accounts/\d+/lists$#', $path)
        || (bool) preg_match('#^/api/v1/timelines/list/\d+$#', $path);
}

/**
 * Account refresh reads the lists collection and the filter collection.
 * Both must be real routes: a 404 on either is the Pachli "lists and filters may be incomplete" dialog.
 */
function ap_masto_account_refresh_route(string $method, string $path): ?string
{
    if ($method === 'GET' && $path === '/api/v1/lists') {
        return 'lists';
    }
    if ($method === 'GET' && ($path === '/api/v1/filters' || $path === '/api/v2/filters')) {
        return 'filters';
    }
    return null;
}

function ap_masto_filter_phrase_from_input(array $in): string
{
    $phrase = trim((string) ($in['phrase'] ?? ''));
    if ($phrase === '') {
        $phrase = trim((string) ($in['title'] ?? ''));
    }
    if ($phrase === '') {
        $phrase = trim((string) ($in['keyword'] ?? ''));
    }
    if ($phrase === '') {
        $attrs = $in['keywords_attributes'] ?? $in['keyword_attributes'] ?? null;
        if (is_array($attrs)) {
            foreach ($attrs as $attr) {
                if (is_array($attr)) {
                    $candidate = trim((string) ($attr['keyword'] ?? $attr['phrase'] ?? ''));
                } else {
                    $candidate = trim((string) $attr);
                }
                if ($candidate !== '') {
                    $phrase = $candidate;
                    break;
                }
            }
        }
    }
    return $phrase;
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function ap_masto_filter_keyword(array $row): array
{
    return [
        'id' => (string) (int) ($row['id'] ?? 0),
        'keyword' => (string) ($row['phrase'] ?? ''),
        'whole_word' => false,
    ];
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function ap_masto_filter_v1(array $row): array
{
    return [
        'id' => (string) (int) ($row['id'] ?? 0),
        'phrase' => (string) ($row['phrase'] ?? ''),
        'context' => ap_masto_filter_contexts(),
        'expires_at' => null,
        'irreversible' => true,
        'whole_word' => false,
    ];
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function ap_masto_filter_v2(array $row): array
{
    return [
        'id' => (string) (int) ($row['id'] ?? 0),
        'title' => (string) ($row['phrase'] ?? ''),
        'context' => ap_masto_filter_contexts(),
        'expires_at' => null,
        'filter_action' => 'hide',
        'keywords' => [ap_masto_filter_keyword($row)],
        'statuses' => [],
    ];
}

/**
 * @return array<string,mixed>|null
 */
function ap_masto_filter_owned_row(int $id, int $ownerUserId): ?array
{
    if ($id < 1 || $ownerUserId < 1) {
        return null;
    }
    foreach (ap_muted_words_list($ownerUserId) as $row) {
        if ((int) ($row['id'] ?? 0) === $id) {
            return $row;
        }
    }
    return null;
}

function ap_masto_filters_dispatch(string $method, string $path): void
{
    if (!preg_match('#^/api/v(1|2)/filters(?:/(\d+)(?:/(keywords|statuses)(?:/(\d+))?)?)?$#', $path, $m)) {
        ap_masto_json(['error' => 'Record not found'], 404);
    }
    $version = $m[1];
    $id = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
    $sub = $m[3] ?? '';
    $subId = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 0;
    $read = $method === 'GET' || $method === 'HEAD';
    $token = ap_masto_require_token($read ? 'read:filters' : 'write:filters');
    unset($token);
    $owner = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
    $present = static function (array $row) use ($version): array {
        return $version === '1' ? ap_masto_filter_v1($row) : ap_masto_filter_v2($row);
    };
    if ($id === 0) {
        if ($method === 'GET' || $method === 'HEAD') {
            $out = [];
            foreach (ap_muted_words_list($owner) as $row) {
                $out[] = $present($row);
            }
            ap_masto_json($out);
        }
        if ($method === 'POST') {
            $phrase = ap_masto_filter_phrase_from_input(ap_masto_input());
            $res = ap_muted_word_add($phrase, '', $owner);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Could not save filter'], 422);
            }
            $row = ap_masto_filter_owned_row((int) ($res['id'] ?? 0), $owner);
            if ($row === null) {
                foreach (ap_muted_words_list($owner) as $candidate) {
                    if (mb_strtolower((string) ($candidate['phrase'] ?? ''), 'UTF-8') === mb_strtolower($phrase, 'UTF-8')) {
                        $row = $candidate;
                        break;
                    }
                }
            }
            if ($row === null) {
                ap_masto_json(['error' => 'Could not save filter'], 422);
            }
            ap_masto_json($present($row));
        }
        ap_masto_json(['error' => 'Record not found'], 404);
    }
    $row = ap_masto_filter_owned_row($id, $owner);
    if ($row === null) {
        ap_masto_json(['error' => 'Record not found'], 404);
    }
    if ($sub === 'statuses') {
        if ($method === 'GET') {
            ap_masto_json([]);
        }
        ap_masto_json(['error' => 'Status filters are not available'], 422);
    }
    if ($sub === 'keywords') {
        if ($version !== '2') {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        if ($method === 'POST' && $subId === 0) {
            $in = ap_masto_input();
            $keyword = trim((string) ($in['keyword'] ?? ''));
            if ($keyword === '') {
                ap_masto_json(['error' => 'keyword is required'], 422);
            }
            $res = ap_muted_word_update($id, $keyword, $owner);
            if (empty($res['ok'])) {
                $code = (($res['error'] ?? '') === 'Phrase not found.') ? 404 : 422;
                ap_masto_json(['error' => $res['error'] ?? 'Could not save keyword'], $code);
            }
            $updated = ap_masto_filter_owned_row($id, $owner) ?? $row;
            $updated['phrase'] = (string) ($res['phrase'] ?? $keyword);
            ap_masto_json(ap_masto_filter_keyword($updated));
        }
        if ($method === 'DELETE' && $subId > 0) {
            if ($subId !== $id) {
                ap_masto_json(['error' => 'Record not found'], 404);
            }
            $res = ap_muted_word_remove($id, $owner);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => 'Record not found'], 404);
            }
            http_response_code(200);
            header('Content-Type: application/json');
            echo '{}';
            exit;
        }
        ap_masto_json(['error' => 'Record not found'], 404);
    }
    if ($method === 'GET' || $method === 'HEAD') {
        ap_masto_json($present($row));
    }
    if ($method === 'PUT' || $method === 'PATCH') {
        $phrase = ap_masto_filter_phrase_from_input(ap_masto_input());
        if ($phrase === '') {
            $phrase = (string) ($row['phrase'] ?? '');
        }
        $res = ap_muted_word_update($id, $phrase, $owner);
        if (empty($res['ok'])) {
            $code = (($res['error'] ?? '') === 'Phrase not found.') ? 404 : 422;
            ap_masto_json(['error' => $res['error'] ?? 'Could not update filter'], $code);
        }
        $updated = ap_masto_filter_owned_row($id, $owner) ?? $row;
        $updated['phrase'] = (string) ($res['phrase'] ?? $phrase);
        ap_masto_json($present($updated));
    }
    if ($method === 'DELETE') {
        $res = ap_muted_word_remove($id, $owner);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        http_response_code(200);
        header('Content-Type: application/json');
        echo '{}';
        exit;
    }
    ap_masto_json(['error' => 'Record not found'], 404);
}

function ap_masto_trends_viewer_user_id(): int
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($auth) || trim($auth) === '') return 0;
    $token = ap_oauth_token_lookup($auth);
    if (!is_array($token) || str_starts_with((string) ($token['scopes'] ?? ''), 'app:')) return 0;
    // Never use the legacy NULL-token/default-operator fallback for a public route.
    $id = (int) ($token['user_id'] ?? 0);
    if ($id < 1) return 0;
    $user = ap_auth_user_by_id($id);
    return is_array($user) && empty($user['disabled_at']) ? (int) $user['id'] : 0;
}

function ap_masto_api(string $method, string $path): void
{
    // Public-ish stubs that Ice Cubes hits before/without caring much
    if ($method === 'GET' && in_array($path, [
        '/api/v1/custom_emojis',
        '/api/v1/announcements',
    ], true)) {
        ap_masto_json([]);
        return;
    }

    // Pachli account refresh. A missing collection is "Not found: GET /api/v2/filters".
    if (ap_masto_account_refresh_route($method, $path) === 'filters' || ap_masto_is_filters_path($path)) {
        ap_masto_filters_dispatch($method, $path);
        return;
    }

    // ----- Lists (private follow subsets; Library → Lists) -----
    if (ap_masto_account_refresh_route($method, $path) === 'lists') {
        ap_masto_require_token('read:lists');
        $out = [];
        foreach (ap_lists_all() as $row) {
            $out[] = ap_list_to_masto($row);
        }
        ap_masto_json($out);
        return;
    }
    if ($path === '/api/v1/lists' && $method === 'POST') {
        ap_masto_require_token('write:lists');
        $in = ap_masto_input();
        $title = (string) ($in['title'] ?? $_POST['title'] ?? '');
        $policy = (string) ($in['replies_policy'] ?? $_POST['replies_policy'] ?? 'list');
        $exclusive = false;
        if (array_key_exists('exclusive', $in)) {
            $exclusive = !empty($in['exclusive']) && !in_array((string) $in['exclusive'], ['0', 'false', ''], true);
        } elseif (isset($_POST['exclusive'])) {
            $exclusive = !in_array((string) $_POST['exclusive'], ['0', 'false', ''], true);
        }
        $res = ap_list_create($title, $policy, $exclusive);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not create list'], 422);
            return;
        }
        ap_masto_json(ap_list_to_masto($res['list'] ?? ap_list_by_id((int) ($res['id'] ?? 0)) ?? []));
        return;
    }
    if (preg_match('#^/api/v1/lists/(\d+)$#', $path, $lm)) {
        $listId = (int) $lm[1];
        if ($method === 'GET') {
            ap_masto_require_token('read:lists');
            $row = ap_list_by_id($listId);
            if (!$row) {
                ap_masto_json(['error' => 'Record not found'], 404);
                return;
            }
            ap_masto_json(ap_list_to_masto($row));
            return;
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            ap_masto_require_token('write:lists');
            $in = ap_masto_input();
            $fields = [];
            if (array_key_exists('title', $in) || isset($_POST['title'])) {
                $fields['title'] = (string) ($in['title'] ?? $_POST['title'] ?? '');
            }
            if (array_key_exists('replies_policy', $in) || isset($_POST['replies_policy'])) {
                $fields['replies_policy'] = (string) ($in['replies_policy'] ?? $_POST['replies_policy'] ?? 'list');
            }
            if (array_key_exists('exclusive', $in) || isset($_POST['exclusive'])) {
                $raw = $in['exclusive'] ?? $_POST['exclusive'] ?? false;
                $fields['exclusive'] = !empty($raw) && !in_array((string) $raw, ['0', 'false', ''], true);
            }
            $res = ap_list_update($listId, $fields);
            if (empty($res['ok'])) {
                $code = (($res['error'] ?? '') === 'Record not found') ? 404 : 422;
                ap_masto_json(['error' => $res['error'] ?? 'Could not update list'], $code);
                return;
            }
            ap_masto_json(ap_list_to_masto($res['list'] ?? []));
            return;
        }
        if ($method === 'DELETE') {
            ap_masto_require_token('write:lists');
            $res = ap_list_delete($listId);
            if (empty($res['ok'])) {
                $code = (($res['error'] ?? '') === 'Record not found') ? 404 : 422;
                ap_masto_json(['error' => $res['error'] ?? 'Could not delete list'], $code);
                return;
            }
            http_response_code(200);
            header('Content-Type: application/json');
            echo '{}';
            exit;
        }
    }
    if (preg_match('#^/api/v1/lists/(\d+)/accounts$#', $path, $la)) {
        $listId = (int) $la[1];
        if ($method === 'GET') {
            ap_masto_require_token('read:lists');
            if (!ap_list_by_id($listId)) {
                ap_masto_json(['error' => 'Record not found'], 404);
                return;
            }
            $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
            $out = [];
            foreach (array_slice(ap_list_accounts($listId), 0, $limit) as $row) {
                $aid = (string) ($row['actor_id'] ?? '');
                if ($aid === '') {
                    continue;
                }
                $out[] = ap_masto_remote_account($aid);
            }
            ap_masto_json($out);
            return;
        }
        if ($method === 'POST' || $method === 'DELETE') {
            ap_masto_require_token('write:lists');
            if (!ap_list_by_id($listId)) {
                ap_masto_json(['error' => 'Record not found'], 404);
                return;
            }
            $in = ap_masto_input();
            $accountIds = $in['account_ids'] ?? $_POST['account_ids'] ?? [];
            if (!is_array($accountIds)) {
                $accountIds = [$accountIds];
            }
            // Flatten account_ids[] style
            if (isset($_POST['account_ids']) && is_array($_POST['account_ids'])) {
                $accountIds = $_POST['account_ids'];
            }
            $errors = [];
            foreach ($accountIds as $accId) {
                $accId = (string) $accId;
                $actor = ap_masto_actor_id_from_account_id($accId);
                if (!$actor) {
                    $errors[] = 'Unknown account ' . $accId;
                    continue;
                }
                if ($method === 'POST') {
                    $res = ap_list_add_account($listId, $actor, false);
                    if (empty($res['ok'])) {
                        $errors[] = $res['error'] ?? ('Could not add ' . $accId);
                    }
                } else {
                    $res = ap_list_remove_account($listId, $actor);
                    if (empty($res['ok'])) {
                        $errors[] = $res['error'] ?? ('Could not remove ' . $accId);
                    }
                }
            }
            if ($errors) {
                ap_masto_json(['error' => implode('; ', array_slice($errors, 0, 3))], 422);
                return;
            }
            http_response_code(200);
            header('Content-Type: application/json');
            echo '{}';
            exit;
        }
    }
    if (preg_match('#^/api/v1/accounts/(\d+)/lists$#', $path, $al) && $method === 'GET') {
        ap_masto_require_token('read:lists');
        $actor = ap_masto_actor_id_from_account_id($al[1]);
        if (!$actor) {
            ap_masto_json([]);
            return;
        }
        $out = [];
        foreach (ap_lists_for_actor($actor) as $row) {
            $out[] = ap_list_to_masto($row);
        }
        ap_masto_json($out);
        return;
    }
    if (preg_match('#^/api/v1/timelines/list/(\d+)$#', $path, $tl) && $method === 'GET') {
        ap_masto_require_token('read:lists');
        $listId = (int) $tl[1];
        if (!ap_list_by_id($listId)) {
            ap_masto_json(['error' => 'Record not found'], 404);
            return;
        }
        $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        ap_masto_json_timeline(
            ap_masto_timeline_list($listId, $limit, $maxId, $sinceId),
            '/api/v1/timelines/list/' . $listId,
            $limit
        );
        return;
    }

    // Trending hashtags (Ice Cubes Explore)
    if ($method === 'GET' && ($path === '/api/v1/trends/tags' || $path === '/api/v1/trends')) {
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 10;
        $limit = max(1, min(30, $limit));
        $owner = ap_masto_trends_viewer_user_id();
        ap_trends_replay_json('tags', $owner, $limit);
        $items = ap_masto_trends_tags($owner > 0 ? 30 : $limit, $owner);
        ap_trends_emit_json('tags', $owner, $limit, ap_masto_trends_filter_for_owner($items, $owner, $limit));
        return;
    }

    // Trending links (Ice Cubes Explore → News)
    if ($method === 'GET' && $path === '/api/v1/trends/links') {
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 10;
        $limit = max(1, min(20, $limit));
        $owner=ap_masto_trends_viewer_user_id();
        ap_trends_replay_json('links', $owner, $limit);
        ap_trends_emit_json('links', $owner, $limit, ap_masto_trends_links($limit,$owner));
        return;
    }

    // Trending statuses (Ice Cubes Explore → Posts). Never 500: bad rows and
    // bad limit/offset become an empty list.
    if ($method === 'GET' && $path === '/api/v1/trends/statuses') {
        try {
            $limit = ap_masto_bounded_int($_GET['limit'] ?? null, 10, 1, 20);
            $offset = ap_masto_bounded_int($_GET['offset'] ?? null, 0, 0, 40);
            $owner = ap_masto_trends_viewer_user_id();
            if ($offset === 0) {
                ap_trends_replay_json('statuses', $owner, $limit);
            }
            $fetch = $owner > 0 ? 20 : $limit;
            $items = ap_masto_trends_statuses($fetch);
            $window = $offset > 0 ? 20 : $limit;
            $filtered = ap_masto_trends_filter_for_owner(is_array($items) ? $items : [], $owner, $window);
            if ($offset > 0) {
                $filtered = array_values(array_slice($filtered, $offset, $limit));
            }
            ap_trends_emit_json('statuses', $owner, $limit, $filtered);
        } catch (Throwable $e) {
            error_log('[ap-mastodon] trends/statuses: ' . $e->getMessage());
            ap_masto_json([]);
        }
        return;
    }

    // Explore → For You (official apps): follow suggestions, not a post feed
    if ($method === 'GET' && $path === '/api/v2/suggestions') {
        ap_masto_require_token('read');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $limit = max(1, min(80, $limit));
        ap_masto_json(ap_masto_suggestions_v2($limit));
        return;
    }
    if ($method === 'GET' && $path === '/api/v1/suggestions') {
        ap_masto_require_token('read');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $limit = max(1, min(80, $limit));
        ap_masto_json(ap_masto_suggestions_v1($limit));
        return;
    }
    if (preg_match('#^/api/v1/suggestions/([^/]+)$#', $path, $sm) && $method === 'DELETE') {
        ap_masto_require_token('read');
        $raw = rawurldecode($sm[1]);
        // Clients pass account id (numeric snowflake or our remote id). Resolve to actor URL when possible.
        $actorId = $raw;
        if (ctype_digit($raw) || preg_match('/^\d+$/', $raw)) {
            $acct = ap_masto_account_by_id($raw);
            if (is_array($acct) && !empty($acct['url'])) {
                $actorId = (string) $acct['url'];
            } elseif (is_array($acct) && !empty($acct['uri'])) {
                $actorId = (string) $acct['uri'];
            }
        }
        ap_masto_suggestion_dismiss($actorId);
        ap_masto_json([]);
        return;
    }

    if ($path === '/api/v1/accounts/verify_credentials' && $method === 'GET') {
        // Login-only apps ask for "profile" (Mastodon 4.3+) or "read:accounts".
        ap_masto_require_token('read:accounts', 'profile');
        ap_masto_json(ap_masto_account());
        return;
    }

    if (preg_match('#^/api/v1/accounts/(\d+)$#', $path, $m) && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        $acct = ap_masto_account_by_id($m[1]);
        if (!$acct) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json($acct);
        return;
    }

    // Profile Followers / Following tabs (was catch-all [] → "No accounts found")
    if (preg_match('#^/api/v1/accounts/(\d+)/(followers|following)$#', $path, $fm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $localUser = function_exists('ap_masto_local_user_by_account_id')
            ? ap_masto_local_user_by_account_id($fm[1])
            : null;
        if (!is_array($localUser)) {
            // Remote / unknown: no local follow graph mirrored yet
            ap_masto_json([]);
            return;
        }
        $ownerActor = rtrim((string) ($localUser['actor_id'] ?? ''), '/');
        if ($ownerActor === '') {
            $key = (string) ($localUser['actor_key'] ?? '');
            $ownerActor = $key !== '' ? ('https://mkultra.monster/users/' . $key) : '';
        }
        ap_masto_json(ap_masto_account_follow_list($fm[2], $limit, $ownerActor !== '' ? $ownerActor : null));
        return;
    }

    if ($path === '/api/v1/accounts/relationships' && $method === 'GET') {
        ap_masto_require_token('read', 'read:follows');
        $ids = ap_masto_parse_id_list_param();
        $out = [];
        foreach (array_unique($ids) as $id) {
            if ($id === '') {
                continue;
            }
            // Ice Cubes SearchResultsView only renders accounts that have a relationship
            // row — include self so local account search hits are visible.
            $out[] = ap_masto_relationship_for_account_id($id);
        }
        ap_masto_stage('rel_other');
        ap_masto_json($out);
        return;
    }

    // Follow / unfollow from Ice Cubes search + profile (returns Relationship).
    if (preg_match('#^/api/v1/accounts/(\d+)/follow$#', $path, $fm) && $method === 'POST') {
        ap_masto_require_token('write:follows');
        $accountId = $fm[1];
        $selfId = function_exists('ap_masto_session_account_id') ? ap_masto_session_account_id() : '1';
        if ($accountId === $selfId) {
            ap_masto_json(['error' => 'Cannot follow yourself'], 422);
            return;
        }
        $actor = ap_masto_actor_id_from_account_id($accountId);
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
            return;
        }
        $bskyFollow = ap_masto_bsky_follow_route($actor, true);
        if ($bskyFollow['handled']) {
            if (empty($bskyFollow['ok'])) {
                ap_masto_json(['error' => $bskyFollow['error'] ?? 'Follow failed'], 422);
                return;
            }
            // Queued: answer with the state the queue is heading to.
            ap_masto_json(['following' => true, 'showing_reblogs' => true] + ap_masto_relationship_for_account_id($accountId));
            return;
        }
        if (!function_exists('ap_follow_remote_actor')) {
            if (!defined('AP_INBOX_LIB_ONLY')) {
                define('AP_INBOX_LIB_ONLY', true);
            }
            require_once __DIR__ . '/ap-inbox.php';
        }
        $res = ap_follow_remote_actor($actor, true);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Follow failed'], 422);
            return;
        }
        // notify/reblogs query flags are accepted but we always show reblogs for now
        ap_masto_json(ap_masto_relationship_for_account_id($accountId));
        return;
    }
    if (preg_match('#^/api/v1/accounts/(\d+)/unfollow$#', $path, $fm) && $method === 'POST') {
        ap_masto_require_token('write:follows');
        $accountId = $fm[1];
        $selfId = function_exists('ap_masto_session_account_id') ? ap_masto_session_account_id() : '1';
        if ($accountId === $selfId) {
            ap_masto_json(ap_masto_relationship_for_account_id($selfId));
            return;
        }
        $actor = ap_masto_actor_id_from_account_id($accountId);
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
            return;
        }
        $bskyUnfollow = ap_masto_bsky_follow_route($actor, false);
        if ($bskyUnfollow['handled']) {
            if (empty($bskyUnfollow['ok'])) {
                ap_masto_json(['error' => $bskyUnfollow['error'] ?? 'Unfollow failed'], 422);
                return;
            }
            ap_masto_json(['following' => false, 'showing_reblogs' => false, 'notifying' => false]
                + ap_masto_relationship_for_account_id($accountId));
            return;
        }
        if (!function_exists('ap_unfollow_remote_actor')) {
            if (!defined('AP_INBOX_LIB_ONLY')) {
                define('AP_INBOX_LIB_ONLY', true);
            }
            require_once __DIR__ . '/ap-inbox.php';
        }
        // Unfollow every alias IRI we might have stored under this account id
        $targets = [$actor];
        if (function_exists('ap_masto_actor_id_aliases')) {
            foreach (ap_masto_actor_id_aliases($actor) as $al) {
                $al = rtrim((string) $al, '/');
                if ($al !== '') {
                    $targets[] = $al;
                }
            }
        }
        $targets = array_values(array_unique($targets));
        $err = null;
        foreach ($targets as $t) {
            $res = ap_unfollow_remote_actor($t);
            if (empty($res['ok'])) {
                $err = $res['error'] ?? 'Unfollow failed';
            }
        }
        if ($err !== null) {
            // Still return relationship so the UI can refresh; only hard-fail if still following
            $rel = ap_masto_relationship_for_account_id($accountId);
            if (!empty($rel['following'])) {
                ap_masto_json(['error' => $err], 422);
                return;
            }
        }
        ap_masto_json(ap_masto_relationship_for_account_id($accountId));
        return;
    }

    // Mute / unmute (Ice Cubes account menu) — local only, not federated.
    // Scope write (parent) satisfies write:mutes via ap_oauth_scopes_allow.
    // Scoped to the OAuth token's ap_users row via ap_db_masto_owner_user_id().
    if (preg_match('#^/api/v1/accounts/(\d+)/(mute|unmute)$#', $path, $mm) && $method === 'POST') {
        ap_masto_require_token('write:mutes');
        $ownerId = ap_db_masto_owner_user_id();
        $actor = ap_masto_actor_id_from_account_id($mm[1]);
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
            return;
        }
        if ($mm[2] === 'mute') {
            $notifications = true;
            $in = ap_masto_input();
            if (array_key_exists('notifications', $in)) {
                $notifications = !empty($in['notifications']);
            } elseif (isset($_POST['notifications'])) {
                $notifications = !in_array((string) $_POST['notifications'], ['0', 'false', ''], true);
            }
            $res = ap_mute_upsert($actor, $notifications, $ownerId);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Mute failed'], 422);
                return;
            }
        } else {
            $res = ap_unmute($actor, $ownerId);
            if (empty($res['ok']) && ($res['error'] ?? '') !== 'Not muted.') {
                ap_masto_json(['error' => $res['error'] ?? 'Unmute failed'], 422);
                return;
            }
        }
        $acct = ap_masto_account_by_id($mm[1]) ?: ap_masto_remote_account($actor);
        ap_masto_json($acct);
        return;
    }

    if ($path === '/api/v1/mutes' && $method === 'GET') {
        ap_masto_require_token('read:mutes');
        // Scoped to the OAuth token's ap_users row.
        $ownerId = ap_db_masto_owner_user_id();
        $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
        $out = [];
        foreach (array_slice(ap_mutes_list($ownerId), 0, $limit) as $row) {
            $aid = (string) ($row['actor_id'] ?? '');
            if ($aid === '') {
                continue;
            }
            $out[] = ap_masto_remote_account($aid);
        }
        ap_masto_json($out);
        return;
    }

    // Personal blocks (Ice Cubes / Mastodon-compatible API). Local timeline hide
    // plus federated Block/Undo (needed for Bridgy Fed opt-out).
    if (preg_match('#^/api/v1/accounts/(\d+)/(block|unblock)$#', $path, $bm) && $method === 'POST') {
        ap_masto_require_token('write:blocks');
        $ownerId = ap_db_masto_owner_user_id();
        $accountId = (string) $bm[1];
        $actor = ap_masto_actor_id_from_account_id($accountId);
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
            return;
        }
        if ($bm[2] === 'block') {
            $res = ap_user_block_add($ownerId, 'actor', $actor, 'block');
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Block failed'], 422);
                return;
            }
        } else {
            $row = ap_user_block_find($actor, null, $ownerId);
            if (is_array($row)) {
                $res = ap_user_block_remove($ownerId, (int) ($row['id'] ?? 0));
                if (empty($res['ok'])) {
                    ap_masto_json(['error' => $res['error'] ?? 'Unblock failed'], 422);
                    return;
                }
            }
        }
        ap_masto_json(ap_masto_relationship_for_account_id($accountId));
        return;
    }

    if ($path === '/api/v1/blocks' && $method === 'GET') {
        ap_masto_require_token('read:blocks');
        $ownerId = ap_db_masto_owner_user_id();
        $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
        $out = [];
        foreach (array_slice(ap_user_blocks_list($ownerId), 0, $limit) as $row) {
            if (!is_array($row) || (string) ($row['scope'] ?? '') !== 'actor') {
                continue;
            }
            $actor = rtrim((string) ($row['value'] ?? ''), '/');
            if ($actor !== '') {
                $out[] = ap_masto_remote_account($actor);
            }
        }
        ap_masto_json($out);
        return;
    }

    if ($path === '/api/v1/preferences' && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        ap_masto_json([
            'posting:default:visibility' => 'public',
            'posting:default:sensitive' => false,
            'posting:default:language' => null,
            'reading:expand:media' => 'default',
            'reading:expand:spoilers' => false,
        ]);
        return;
    }

    if ($path === '/api/v1/markers') {
        if ($method === 'GET') {
            ap_masto_require_token('read', 'read:statuses');
            ap_masto_json(ap_masto_markers_get());
            return;
        }
        if ($method === 'POST') {
            ap_masto_require_token('write', 'write:statuses');
            $in = ap_masto_input();
            // Merge form-style nested keys from $_POST
            $in = array_merge($in, $_POST);
            ap_masto_json(ap_masto_markers_set($in));
            return;
        }
    }

    // Ice Cubes badge / unread count
    if ($path === '/api/v1/notifications/unread_count' && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        ap_masto_json(['count' => ap_masto_notifications_unread_count(80)]);
        return;
    }

    if ($path === '/api/v1/notifications' && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        if (($sinceId === null || $sinceId === '') && isset($_GET['min_id'])) {
            $sinceId = (string) $_GET['min_id'];
        }
        [$types, $exclude] = ap_masto_parse_notification_type_filters();
        $GLOBALS['ap_notif_list_link'] = '';
        $GLOBALS['ap_notif_list_has_more'] = false;
        $GLOBALS['ap_notif_list_next_cursor'] = '';
        $visible = ap_masto_notifications_fetch_visible($limit, $maxId, $sinceId, $types, $exclude);
        ap_masto_stage('fetch');
        $list = ap_masto_notifications_api_list($visible);
        ap_masto_stage('list');
        $rustLink = trim((string) ($GLOBALS['ap_notif_list_link'] ?? ''));
        if ($rustLink !== '' && function_exists('ap_masto_notifications_rewrite_link_host')) {
            $link = ap_masto_notifications_rewrite_link_host($rustLink);
        } elseif (function_exists('ap_masto_notifications_link')) {
            $link = ap_masto_notifications_link(
                $list,
                $limit,
                (bool) ($GLOBALS['ap_notif_list_has_more'] ?? false),
                (string) ($GLOBALS['ap_notif_list_next_cursor'] ?? ''),
                $types,
                $exclude
            );
        } else {
            $link = '';
        }
        if ($link !== '') {
            header('Link: ' . $link);
        }
        ap_masto_json($list);
        return;
    }

    if (preg_match('#^/api/v1/notifications/(\d+)$#', $path, $nm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        $n = ap_masto_notification_by_id($nm[1]);
        $clean = is_array($n) ? ap_masto_api_notification($n) : null;
        if ($clean === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json($clean);
        return;
    }

    if ($path === '/api/v1/notifications/clear' && $method === 'POST') {
        ap_masto_require_token('write', 'write:notifications');
        // Soft-clear mention-backed notifications for this account + mark read
        $ownerUserId = function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0;
        if ($ownerUserId > 0) {
            try {
                ap_db()->prepare(
                    'UPDATE mentions SET deleted_at = ? WHERE owner_user_id = ? AND deleted_at IS NULL'
                )->execute([ap_db_now(), $ownerUserId]);
            } catch (Throwable $e) {
                // ignore
            }
        }
        $latest = ap_masto_notifications_fetch(1);
        $last = $latest[0]['id'] ?? '0';
        ap_masto_markers_set(['notifications' => ['last_read_id' => (string) $last]]);
        ap_masto_json(new stdClass());
        return;
    }

    if (preg_match('#^/api/v1/notifications/(\d+)/dismiss$#', $path, $nm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:notifications');
        if (function_exists('ap_masto_notification_dismiss')) {
            ap_masto_notification_dismiss((string) $nm[1]);
        }
        ap_masto_json(new stdClass());
        return;
    }

    // Notification policy — Ice Cubes always fetches this after /api/v2/notifications.
    // Without it the Notifications tab shows a generic error/retry loop.
    if ($path === '/api/v2/notifications/policy' || $path === '/api/v1/notifications/policy') {
        if ($method === 'GET') {
            ap_masto_require_token('read', 'read:notifications');
            ap_masto_json(ap_masto_notification_policy());
            return;
        }
        if ($method === 'PUT' || $method === 'PATCH' || $method === 'POST') {
            ap_masto_require_token('write', 'write:follows');
            // Accept updates but we don't persist filters yet — always return accept-all.
            ap_masto_json(ap_masto_notification_policy());
            return;
        }
    }

    // Filtered notification requests inbox (empty — we accept everything).
    if ($path === '/api/v1/notifications/requests' && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        ap_masto_json([]);
        return;
    }

    // Grouped notifications (Mastodon 4.3+ / Ice Cubes) — real payload, not an empty stub.
    // Instance advertises api_versions.mastodon=7 so clients prefer this over v1.
    if ($path === '/api/v2/notifications' && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        if (($sinceId === null || $sinceId === '') && isset($_GET['min_id'])) {
            $sinceId = (string) $_GET['min_id'];
        }
        [$types, $exclude] = ap_masto_parse_notification_type_filters();
        $expand = isset($_GET['expand_accounts']) ? (string) $_GET['expand_accounts'] : 'full';
        $visible = ap_masto_notifications_fetch_visible($limit, $maxId, $sinceId, $types, $exclude);
        ap_masto_stage('fetch');
        $grouped = ap_masto_notifications_grouped_from_items(is_array($visible) ? $visible : [], $expand);
        ap_masto_stage('group');
        ap_masto_json($grouped);
        return;
    }

    if ($path === '/api/v2/notifications/unread_count' && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        $markers = ap_masto_markers_get();
        $lastRead = '0';
        $nMark = $markers->notifications ?? null;
        if (is_array($nMark) && isset($nMark['last_read_id'])) {
            $lastRead = (string) $nMark['last_read_id'];
        } elseif (is_object($nMark) && isset($nMark->last_read_id)) {
            $lastRead = (string) $nMark->last_read_id;
        }
        [$types, $exclude] = ap_masto_parse_notification_type_filters();
        $all = ap_masto_notifications_fetch_visible(80, null, null, $types, $exclude);
        $count = 0;
        foreach ($all as $n) {
            if ((int) ($n['id'] ?? 0) > (int) $lastRead) {
                $count++;
            }
        }
        ap_masto_json(['count' => $count]);
        return;
    }

    // Single grouped notification — only ungrouped-{id} / numeric ids (not "policy").
    if (preg_match('#^/api/v2/notifications/([A-Za-z0-9_-]+)$#', $path, $gm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:notifications');
        $key = $gm[1];
        $nid = null;
        if (preg_match('/^ungrouped-(\d+)$/', $key, $um)) {
            $nid = $um[1];
        } elseif (ctype_digit($key)) {
            $nid = $key;
        }
        $expand = isset($_GET['expand_accounts']) ? (string) $_GET['expand_accounts'] : 'full';
        if ($nid !== null) {
            $n = ap_masto_notification_by_id($nid);
            if (is_array($n)) {
                $payload = ap_masto_notifications_grouped_from_items([$n], $expand);
                if (($payload['notification_groups'] ?? []) !== []) {
                    ap_masto_json($payload);
                }
            }
        }
        if ($key !== '') {
            $slice = ap_masto_notifications_grouped_slice(ap_masto_notifications_grouped_fetch(80, null, null, [], [], $expand), $key);
            if ($slice !== null) {
                ap_masto_json($slice);
            }
        }
        ap_masto_json(['error' => 'Record not found'], 404);
        return;
    }

    if ($path === '/api/v1/timelines/home' && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        // iPhanpy 1.5.x currently repeats the head request without following
        // rel="next". Give that client one normal Mastodon-sized page extra
        // runway while retaining requested limits for other clients.
        if (str_contains(strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 'iphanpy')) {
            $limit = max($limit, 40);
        }
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        // Ice Cubes pull-to-refresh often uses min_id (same exclusive lower bound as since_id)
        if (($sinceId === null || $sinceId === '') && isset($_GET['min_id'])) {
            $sinceId = (string) $_GET['min_id'];
        }
        // Mastodon clients (Ice Cubes, etc.) always get chronological Home:
        // follows + own posts. Ranked Axum hydrate mixes bsky:/rss: ids that
        // break Decodable + Link max_id pagination; VAAK web keeps algorithm
        // via HTML/Axum separately. Cache under mode=chrono so we never
        // overwrite the shared ranked hydrate Redis key used by web paint.
        if ($maxId !== null && $maxId !== '' && !ctype_digit($maxId)) {
            $maxId = null;
        }
        if ($sinceId !== null && $sinceId !== '' && !ctype_digit($sinceId)) {
            $sinceId = null;
        }
        // Version the mobile feed namespace when its composition changes so
        // stale pre-fix pages cannot mask restored follow/tag/Bluesky rows.
        // Bump after mobile-feed composition changes so cached RSS wrappers
        // from the previous compatibility page cannot be served again.
        $chronoExtra = ['mode' => 'chrono-v3'];
        // A plain head page (app launch: no max_id, no since_id) may be
        // answered from the last head page for VAAK_MASTO_HOME_STALE_SECS and
        // rebuilt after the response. Pull-to-refresh sends since_id and is
        // always built fresh.
        $plainHead = ($maxId === null || $maxId === '') && ($sinceId === null || $sinceId === '');
        if (ap_masto_timeline_cache_try(
            '/api/v1/timelines/home', $limit, $maxId, $sinceId, $chronoExtra, 45,
            $plainHead ? ap_masto_home_stale_secs() : 0,
            static function () use ($limit, $chronoExtra): void {
                register_shutdown_function('ap_masto_home_refresh_after_response', $limit, $chronoExtra);
            }
        )) {
            return;
        }
        // Home = people you follow + your own posts (never DMs)
        $build = static fn (): array => ap_masto_home_api_build($limit, $maxId, $sinceId, $chronoExtra);
        if ($plainHead) {
            $homeStatuses = ap_masto_home_head_build_once($limit, $chronoExtra, $build);
            if (function_exists('ap_masto_remote_skipped') && ap_masto_remote_skipped() > 0) {
                // Built cache-only with something missing (a quote, an actor):
                // build it again after the response with fetches allowed. That
                // fills the caches and replaces the head page; it also warms
                // the next page.
                register_shutdown_function('ap_masto_home_refresh_after_response', $limit, $chronoExtra);
            } else {
                ap_masto_home_warm_next_after_response($limit, $homeStatuses);
            }
            ap_masto_json_timeline($homeStatuses, '/api/v1/timelines/home', $limit, []);
            return;
        }
        ap_masto_timeline_page_respond('/api/v1/timelines/home', $limit, $maxId, [], $build,
            static fn (array $page) => ap_masto_home_warm_next_after_response($limit, $page));
        return;
    }

    if ($path === '/api/v1/timelines/direct' && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        ap_masto_json(ap_masto_direct_timeline($limit, $maxId));
        return;
    }

    if ($path === '/api/v1/conversations' && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        ap_masto_json(ap_masto_conversations_list($limit));
        return;
    }

    if (preg_match('#^/api/v1/conversations/(\d+)$#', $path, $cm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $peer = ap_dm_peer_from_conversation_id($cm[1]);
        if ($peer === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        // Opening a conversation marks it read (Ice Cubes / Mastodon clients)
        try {
            ap_dm_mark_peer_read($peer);
        } catch (Throwable $e) {
            error_log('[ap-masto] dm mark read (conversation): ' . $e->getMessage());
        }
        $thread = ap_dm_thread($peer, 1);
        $last = $thread ? $thread[count($thread) - 1] : null;
        // Prefer conversation list entry
        foreach (ap_dm_conversations(80) as $c) {
            if ($c['peer_actor_id'] === $peer) {
                $last = $c['last'];
                ap_masto_json([
                    'id' => ap_dm_conversation_id($peer),
                    'unread' => false,
                    'accounts' => [ap_masto_remote_account($peer)],
                    'last_status' => ap_masto_status_from_dm($last),
                ]);
            }
        }
        ap_masto_json(['error' => 'Record not found'], 404);
        return;
    }

    if (preg_match('#^/api/v1/conversations/(\d+)/read$#', $path, $cm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:conversations');
        $peer = ap_dm_peer_from_conversation_id($cm[1]);
        if ($peer === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_dm_mark_peer_read($peer);
        foreach (ap_dm_conversations(80) as $c) {
            if ($c['peer_actor_id'] === $peer) {
                ap_masto_json([
                    'id' => ap_dm_conversation_id($peer),
                    'unread' => false,
                    'accounts' => [ap_masto_remote_account($peer)],
                    'last_status' => ap_masto_status_from_dm($c['last']),
                ]);
            }
        }
        ap_masto_json(new stdClass());
        return;
    }

    // Hashtag timeline (Ice Cubes tag page) — must be a status array, not the catch-all []
    if (preg_match('#^/api/v1/timelines/tag/([^/]+)$#', $path, $tm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $tag = rawurldecode($tm[1]);
        $limit = max(1, min(40, isset($_GET['limit']) ? (int) $_GET['limit'] : 20));
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        if (($sinceId === null || $sinceId === '') && isset($_GET['min_id'])) {
            $sinceId = (string) $_GET['min_id'];
        }
        $tagStatuses = ap_visibility_filter_statuses(
            ap_masto_timeline_hashtag($tag, $limit, $maxId, $sinceId),
            (int) ap_db_masto_owner_user_id()
        );
        ap_masto_json_timeline($tagStatuses, '/api/v1/timelines/tag/' . rawurlencode($tag), $limit);
        return;
    }

    // Tag metadata — Ice Cubes expects a Tag *object* (catch-all [] caused blank/retry)
    if (preg_match('#^/api/v1/tags/([^/]+)$#', $path, $tm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:follows');
        $tag = rawurldecode($tm[1]);
        $name = ap_masto_normalize_tag_name($tag);
        if ($name === '') {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json(ap_masto_tag_entity($name));
        return;
    }
    if (preg_match('#^/api/v1/tags/([^/]+)/follow$#', $path, $tm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:follows');
        $res = ap_masto_tag_follow(rawurldecode($tm[1]));
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not follow tag'], 422);
        }
        ap_masto_json($res['tag']);
        return;
    }
    if (preg_match('#^/api/v1/tags/([^/]+)/unfollow$#', $path, $tm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:follows');
        $res = ap_masto_tag_unfollow(rawurldecode($tm[1]));
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not unfollow tag'], 422);
        }
        ap_masto_json($res['tag']);
        return;
    }
    if ($path === '/api/v1/followed_tags' && $method === 'GET') {
        ap_masto_require_token('read', 'read:follows');
        // Default: return all (no artificial small cap). Client may still pass limit=.
        $limit = array_key_exists('limit', $_GET) ? (int) $_GET['limit'] : 0;
        ap_masto_json(ap_masto_followed_tags($limit));
        return;
    }

    if ($path === '/api/v1/timelines/public' && $method === 'GET') {
        // Single-user shim: require auth even for "public" timelines (Ice Cubes always sends a token).
        ap_masto_require_token('read', 'read:statuses');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 40;
        if (str_contains(strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 'iphanpy')) {
            $limit = max($limit, 40);
        }
        $maxId = isset($_GET['max_id']) ? (string) $_GET['max_id'] : null;
        $sinceId = isset($_GET['since_id']) ? (string) $_GET['since_id'] : null;
        if (($sinceId === null || $sinceId === '') && isset($_GET['min_id'])) {
            $sinceId = (string) $_GET['min_id'];
        }
        $onlyMedia = isset($_GET['only_media']) && ($_GET['only_media'] === '1' || $_GET['only_media'] === 'true');
        $local = isset($_GET['local']) && ($_GET['local'] === '1' || $_GET['local'] === 'true');

        if ($local) {
            // Local timeline = this instance's own posts. The cursor goes
            // into SQL and thin windows (non-public posts, moderation) read
            // the next older window. The old head-only fetch capped Local at
            // the newest 80 rows, and Ice Cubes reads a short page as the end.
            $limit = max(1, min(80, $limit > 0 ? $limit : 40));
            $before = ($maxId !== null && $maxId !== '') ? ap_masto_status_created_at_by_id((int) $maxId) : null;
            $after = ($sinceId !== null && $sinceId !== '') ? ap_masto_status_created_at_by_id((int) $sinceId) : null;
            $localOwner = (int) ap_db_masto_owner_user_id();
            $windowSize = 80;
            $out = [];
            $seenLocal = [];
            $cursor = $before;
            for ($window = 0; $window < 5; $window++) {
                $rows = ap_masto_statuses_recent($windowSize, $cursor, $after, null, true);
                $batch = [];
                foreach ($rows as $r) {
                    $status = ap_masto_status_from_row($r);
                    if (!ap_visibility_public_status($status)) {
                        continue;
                    }
                    if ($onlyMedia && empty($status['media_attachments'])) {
                        continue;
                    }
                    $batch[] = $status;
                }
                foreach (ap_visibility_filter_statuses($batch, $localOwner) as $status) {
                    $sid = (string) ($status['id'] ?? '');
                    if ($sid !== '' && isset($seenLocal[$sid])) {
                        continue;
                    }
                    $seenLocal[$sid] = true;
                    $out[] = $status;
                    if (count($out) >= $limit) {
                        break 2;
                    }
                }
                if (count($rows) < $windowSize) {
                    break;
                }
                $nextCursor = (string) ($rows[count($rows) - 1]['published'] ?? '');
                if ($nextCursor === '' || $nextCursor === $cursor) {
                    break;
                }
                $cursor = $nextCursor;
            }
            ap_masto_json_timeline($out, '/api/v1/timelines/public', $limit, ['local' => 'true']);
            return;
        }

        // Federated/public = remote firehose + our own public posts (single-user
        // shim: Ice Cubes Local/Federated should still show admin/Ice Cubes composes).
        $extraQ = ['local' => 'false'];
        if ($onlyMedia) {
            $extraQ['only_media'] = 'true';
        }
        if (ap_masto_timeline_cache_try('/api/v1/timelines/public', $limit, $maxId, $sinceId, $extraQ)) {
            return;
        }
        // Stampede lock for cold Federated head polls — Ice Cubes refreshes can
        // pile up while hydrate is still ~a few seconds.
        $fedLockKey = '';
        $fedGotLock = true;
        if (($maxId === null || $maxId === '') && function_exists('ap_redis_lock')) {
            $fedLockKey = 'vaak:tl:public:build:' . ap_masto_timeline_cache_key(
                '/api/v1/timelines/public',
                $limit,
                $sinceId,
                $extraQ
            );
            $fedGotLock = ap_redis_lock($fedLockKey, 20);
            if (!$fedGotLock && function_exists('ap_redis_stampede_wait')) {
                $waited = ap_redis_stampede_wait(static function () use ($limit, $maxId, $sinceId, $extraQ) {
                    return ap_masto_timeline_cache_try(
                        '/api/v1/timelines/public',
                        $limit,
                        $maxId,
                        $sinceId,
                        $extraQ
                    ) ? true : null;
                }, 8000);
                if ($waited) {
                    return;
                }
            }
        }
        try {
            ap_masto_timeline_page_respond('/api/v1/timelines/public', $limit, $maxId, $extraQ, static function () use ($limit, $maxId, $sinceId, $onlyMedia, $extraQ, $fedGotLock, $fedLockKey): array {
                $fedStatuses = ap_visibility_filter_statuses(
                    ap_masto_timeline_public_merged($limit, $maxId, $sinceId, $onlyMedia),
                    (int) ap_db_masto_owner_user_id()
                );
                ap_masto_timeline_cache_store($fedStatuses, '/api/v1/timelines/public', $limit, $maxId, $sinceId, $extraQ);
                // ap_masto_json exits, so the head build lock is released here.
                if ($fedGotLock && $fedLockKey !== '' && function_exists('ap_redis_unlock')) {
                    ap_redis_unlock($fedLockKey);
                }
                return $fedStatuses;
            });
        } finally {
            if ($fedGotLock && $fedLockKey !== '' && function_exists('ap_redis_unlock')) {
                ap_redis_unlock($fedLockKey);
            }
        }
        return;
    }

    if (preg_match('#^/api/v1/accounts/(\d+)/statuses$#', $path, $am) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        // api/ap-masto-account-statuses.php
        $req = ap_masto_account_statuses_request($_GET);
        $viewerUserId = (int) ap_db_masto_owner_user_id();
        $localUser = function_exists('ap_masto_local_user_by_account_id')
            ? ap_masto_local_user_by_account_id($am[1])
            : ($am[1] === '1' ? ['actor_key' => 'cmdr_nova', 'id' => 1] : null);
        $actorKey = '';
        $ownerUserId = 0;
        $actor = null;
        if (is_array($localUser)) {
            $actorKey = strtolower(trim((string) ($localUser['actor_key'] ?? '')));
            $ownerUserId = (int) ($localUser['id'] ?? 0);
            if ($actorKey === 'cmdr_nova') {
                // Stable Mastodon id "1" even if ap_users.id differs
                $ownerUserId = function_exists('ap_db_cmdr_nova_user_id') ? ap_db_cmdr_nova_user_id() : $ownerUserId;
            }
        } else {
            $actor = ap_masto_actor_id_from_account_id($am[1]);
        }
        // Ice Cubes loads ?pinned=true first for every profile. Anything returned
        // here is shown as pinned, so only real pins (local) or [] (remote).
        if ($req['pinned']) {
            $out = [];
            if (is_array($localUser)) {
                foreach (ap_masto_pinned_statuses(5, $actorKey !== '' ? $actorKey : null) as $r) {
                    $status = ap_masto_status_from_row($r);
                    if (is_array($status) && ap_masto_account_statuses_allowed($status, $viewerUserId)) {
                        $out[] = $status;
                    }
                }
            }
            ap_masto_json($out);
            return;
        }
        if (!is_array($localUser) && ($actor === null || $req['only_reblogs'])) {
            // Unknown account, or the boosts of a remote account (not stored).
            ap_masto_json([]);
            return;
        }
        ap_masto_timeline_page_respond(
            '/api/v1/accounts/' . $am[1] . '/statuses',
            (int) $req['limit'],
            $req['max_id'],
            ap_masto_account_statuses_link_query($req),
            static function () use ($localUser, $actorKey, $ownerUserId, $actor, $req, $viewerUserId): array {
                return is_array($localUser)
                    ? ap_masto_account_statuses_local($actorKey, $ownerUserId, $req, $viewerUserId)
                    : ap_masto_account_statuses_remote((string) $actor, $req, $viewerUserId);
            }
        );
        return;
    }

    if (preg_match('#^/api/v1/statuses/(\d+)/context$#', $path, $cm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        // Must be an object — Ice Cubes crashes/retries on []
        ap_masto_json(ap_masto_status_context((int) $cm[1]));
        return;
    }

    // Ice Cubes uses /api/v2/media; treat v1 + v2 the same (sync process, return URL).
    if (($path === '/api/v1/media' || $path === '/api/v2/media') && $method === 'POST') {
        ap_masto_require_token('write', 'write:media');
        if (empty($_FILES['file'])) {
            // Distinguish PHP size rejects from missing field
            if (!empty($_SERVER['CONTENT_LENGTH']) && (int) $_SERVER['CONTENT_LENGTH'] > 0 && empty($_POST) && empty($_FILES)) {
                ap_masto_json(['error' => 'Upload too large for server limits'], 413);
            }
            ap_masto_json(['error' => 'file is required'], 400);
        }
        $err = (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_OK);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            ap_masto_json(['error' => 'File too large (server upload limit)'], 413);
        }
        $desc = isset($_POST['description']) ? (string) $_POST['description'] : null;
        $res = ap_media_ingest_upload($_FILES['file'], $desc);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Upload failed'], 422);
        }
        // v2 async would return 202 without url; we process sync and return 200 with url
        ap_masto_json($res['attachment'], 200);
        return;
    }

    if (preg_match('#^/api/v[12]/media/(\d+)$#', $path, $mm) && $method === 'GET') {
        ap_masto_require_token('read', 'write:media');
        $row = ap_media_by_local_id((int) $mm[1]);
        if (!$row) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json(ap_masto_media_entity($row));
        return;
    }

    if (preg_match('#^/api/v1/media/(\d+)$#', $path, $mm) && ($method === 'PUT' || $method === 'POST')) {
        ap_masto_require_token('write', 'write:media');
        $row = ap_media_by_local_id((int) $mm[1]);
        if (!$row) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $in = ap_masto_input();
        if (array_key_exists('description', $in)) {
            $desc = mb_substr(trim(ap_fix_utf8((string) $in['description'])), 0, 1500);
            ap_db()->prepare('UPDATE masto_media SET description = ? WHERE local_id = ?')
                ->execute([$desc !== '' ? $desc : null, (int) $mm[1]]);
            $row = ap_media_by_local_id((int) $mm[1]);
        }
        ap_masto_json(ap_masto_media_entity($row));
        return;
    }

    // Blog posts for token apps (ap_blog_api in api/ap-blog.php).
    if (preg_match('#^/api/v1/vaak/blog(?:/([A-Za-z0-9-]{1,120}))?$#', $path, $bm) && in_array($method, ['GET', 'POST', 'DELETE'], true)) {
        ap_masto_require_token(...($method === 'GET' ? ['read', 'read:statuses'] : ['write', 'write:statuses']));
        require_once __DIR__ . '/ap-blog.php';
        $reply = ap_blog_api($method, (string) ($bm[1] ?? ''), (array) ($GLOBALS['vaak_user'] ?? []), $method === 'POST' ? ap_masto_input() : []);
        ap_masto_json($reply['body'], $reply['status']);
        return;
    }
    // Nostr crosspost for token apps that sign on their own machine
    // (ap_nostr_api_action in api/ap-nostr.php).
    if (preg_match('#^/api/v1/vaak/nostr/(prepare|publish)$#', $path, $nm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:statuses');
        require_once __DIR__ . '/ap-nostr.php';
        $reply = ap_nostr_api_action($nm[1], (array) ($GLOBALS['vaak_user'] ?? []), ap_masto_input());
        ap_masto_json($reply['body'], $reply['status']);
        return;
    }
    if ($path === '/api/v1/statuses' && $method === 'POST') {
        ap_masto_require_token('write', 'write:statuses');
        $in = ap_masto_input();
        $status = trim((string) ($in['status'] ?? ''));
        $visibility = strtolower(trim((string) ($in['visibility'] ?? 'public')));
        $replyId = isset($in['in_reply_to_id']) && $in['in_reply_to_id'] !== '' && $in['in_reply_to_id'] !== null
            ? (int) $in['in_reply_to_id'] : null;
        $inReplyTo = null;
        $dmPeer = null;
        if ($replyId) {
            // Ice Cubes sends public snowflake ids — resolve local/event/mention/DM
            $parentRow = ap_masto_local_row_from_public_id($replyId)
                ?? (($replyId < 2000000) ? ap_masto_status_by_local_id($replyId) : null);
            if ($parentRow) {
                $inReplyTo = (string) $parentRow['note_id'];
            } else {
                $resolved = ap_masto_resolve_status_interaction($replyId);
                if ($resolved !== null && ($resolved['object_id'] ?? '') !== '') {
                    $inReplyTo = (string) $resolved['object_id'];
                    if (!empty($resolved['status']['reblog']['uri'])) {
                        $inReplyTo = (string) $resolved['status']['reblog']['uri'];
                    }
                    $inReplyTo = preg_replace('/#announce-\d+$/', '', $inReplyTo) ?? $inReplyTo;
                } else {
                    $dmId = ap_masto_dm_id_from_status_id($replyId);
                    if ($dmId !== null) {
                        $dmParent = ap_dm_by_id($dmId);
                        if ($dmParent) {
                            $inReplyTo = (string) $dmParent['object_id'];
                            $dmPeer = (string) $dmParent['peer_actor_id'];
                            $visibility = 'direct';
                        }
                    }
                }
            }
        }
        $mediaIds = [];
        if (isset($in['media_ids']) && is_array($in['media_ids'])) {
            foreach ($in['media_ids'] as $mid) {
                $mediaIds[] = (int) $mid;
            }
        }
        // form-style media_ids[]=
        if (isset($_POST['media_ids']) && is_array($_POST['media_ids'])) {
            foreach ($_POST['media_ids'] as $mid) {
                $mediaIds[] = (int) $mid;
            }
        }
        $mediaIds = array_values(array_unique(array_filter($mediaIds)));
        if (count($mediaIds) > 4) {
            ap_masto_json(['error' => 'Too many media attachments (max 4)'], 422);
        }

        // Poll: poll[options][] + poll[expires_in] + poll[multiple]
        $poll = null;
        $pollIn = $in['poll'] ?? null;
        if (is_array($pollIn)) {
            $opts = $pollIn['options'] ?? [];
            if (!is_array($opts) && isset($_POST['poll']['options']) && is_array($_POST['poll']['options'])) {
                $opts = $_POST['poll']['options'];
            }
            $poll = [
                'options' => is_array($opts) ? $opts : [],
                'expires_in' => (int) ($pollIn['expires_in'] ?? ($_POST['poll']['expires_in'] ?? 86400)),
                'multiple' => !empty($pollIn['multiple']) || !empty($_POST['poll']['multiple']),
            ];
        }

        if ($visibility === 'direct') {
            // Resolve recipient: explicit reply peer, or @user@host in text
            if ($dmPeer === null) {
                if (preg_match('/@([A-Za-z0-9_]+)@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $status, $mm)) {
                    $dmPeer = '@' . $mm[1] . '@' . $mm[2];
                } else {
                    // Apps write a local account as a bare @name (its acct has
                    // no host). A private mention to one is a local DM.
                    $dmPeer = ap_masto_dm_local_mention_peer($status);
                }
            }
            if ($dmPeer === null || $dmPeer === '') {
                ap_masto_json(['error' => 'Direct messages need a recipient (@user@host or reply to a DM)'], 422);
            }
            if ($poll !== null) {
                ap_masto_json(['error' => 'Polls are not supported in DMs'], 422);
            }
            $dmSpoiler = isset($in['spoiler_text']) ? (string) $in['spoiler_text'] : '';
            $dmSensitive = null;
            if (array_key_exists('sensitive', $in)) {
                $rawDmSens = $in['sensitive'];
                $dmSensitive = $rawDmSens === true || $rawDmSens === 1 || $rawDmSens === '1' || $rawDmSens === 'true';
            }
            $res = ap_dm_send($status, $dmPeer, $inReplyTo, $mediaIds, $dmSpoiler, $dmSensitive);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Could not send DM'], 422);
            }
            $dm = ap_dm_by_id((int) $res['id']);
            if (!$dm) {
                ap_masto_json(['error' => 'Sent but DM missing'], 500);
            }
            ap_masto_json(ap_masto_status_from_dm($dm));
            return;
        }

        $spoiler = isset($in['spoiler_text']) ? (string) $in['spoiler_text'] : '';
        $sensitive = null;
        if (array_key_exists('sensitive', $in)) {
            $rawSens = $in['sensitive'];
            $sensitive = $rawSens === true || $rawSens === 1 || $rawSens === '1' || $rawSens === 'true';
        }
        // Ice Cubes quote-boost: quoted_status_id → AS Note.quote
        $quoteObjectId = null;
        $quotedStatusId = $in['quoted_status_id'] ?? $in['quote_id'] ?? null;
        if ($quotedStatusId !== null && $quotedStatusId !== '') {
            $qResolved = ap_masto_resolve_status_interaction((int) $quotedStatusId);
            if ($qResolved === null || ($qResolved['object_id'] ?? '') === '') {
                ap_masto_json(['error' => 'Quoted status not found'], 404);
            }
            $quoteObjectId = (string) $qResolved['object_id'];
            if (!empty($qResolved['status']['reblog']['uri'])) {
                $quoteObjectId = (string) $qResolved['status']['reblog']['uri'];
            }
            $quoteObjectId = preg_replace('/#announce-\d+$/', '', $quoteObjectId) ?? $quoteObjectId;
        }
        // Visibility must reach publish (Ice Cubes sends public|unlisted|private|direct;
        // VAAK web/API clients may also use local for instance-only posts).
        // direct is handled above via ap_dm_send — never treat public/unlisted/private mentions as DMs.
        $visibility = function_exists('ap_normalize_visibility')
            ? ap_normalize_visibility($visibility)
            : (in_array($visibility, ['public', 'unlisted', 'private', 'local'], true) ? $visibility : 'public');
        // Mastodon 4.5 quote_approval_policy (public | followers | nobody).
        // Clients send "public" by default, so only a narrower choice
        // overrides the account setting.
        require_once __DIR__ . '/ap-post-policy.php';
        $quoteApproval = ap_post_policy_normalize($in['quote_approval_policy'] ?? null);
        ap_post_policy_pending_set(['quote' => $quoteApproval !== 'anyone' ? $quoteApproval : null]);
        try {
            $res = ap_publish_status_text(
                $status,
                $inReplyTo,
                null,
                $mediaIds,
                $spoiler,
                $sensitive,
                $quoteObjectId,
                $poll,
                $visibility
            );
        } finally {
            ap_post_policy_pending_set(null);
        }
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not post'], 422);
        }
        $row = ap_masto_status_by_local_id((int) $res['local_id']);
        if (!$row) {
            ap_masto_json(['error' => 'Posted but status missing'], 500);
        }
        ap_masto_json(ap_masto_status_from_row($row));
        return;
    }

    // Edit status (Ice Cubes / Mastodon)
    if (preg_match('#^/api/v1/statuses/(\d+)$#', $path, $em) && ($method === 'PUT' || $method === 'PATCH')) {
        ap_masto_require_token('write', 'write:statuses');
        $sid = (int) $em[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if (!$row) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $in = ap_masto_input();
        $statusText = array_key_exists('status', $in) ? trim((string) $in['status']) : (string) ($row['content_text'] ?? '');
        $spoiler = array_key_exists('spoiler_text', $in) ? (string) $in['spoiler_text'] : (string) ($row['spoiler_text'] ?? '');
        $sensitive = null;
        if (array_key_exists('sensitive', $in)) {
            $rawSens = $in['sensitive'];
            $sensitive = $rawSens === true || $rawSens === 1 || $rawSens === '1' || $rawSens === 'true';
        }
        $mediaIds = null;
        if (isset($in['media_ids']) && is_array($in['media_ids'])) {
            $mediaIds = [];
            foreach ($in['media_ids'] as $mid) {
                $mediaIds[] = (int) $mid;
            }
            $mediaIds = array_values(array_unique(array_filter($mediaIds)));
        }
        if (!function_exists('ap_update_local_status')) {
            if (!defined('AP_INBOX_LIB_ONLY')) {
                define('AP_INBOX_LIB_ONLY', true);
            }
            require_once __DIR__ . '/ap-inbox.php';
        }
        $res = ap_update_local_status((int) $row['local_id'], $statusText, $spoiler, $sensitive, $mediaIds);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not edit'], 422);
        }
        $fresh = ap_masto_status_by_local_id((int) $row['local_id']);
        if (!$fresh) {
            ap_masto_json(['error' => 'Edited but status missing'], 500);
        }
        ap_masto_json(ap_masto_status_from_row($fresh));
        return;
    }

    // Edit history (Ice Cubes). We keep current snapshot only for now.
    if (preg_match('#^/api/v1/statuses/(\d+)/history$#', $path, $hm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $sid = (int) $hm[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        $status = $row ? ap_masto_status_from_row($row) : null;
        if (!$row || !ap_masto_viewer_can_see_status($status, (int) ap_db_masto_owner_user_id())) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        // Mastodon returns an array of StatusEdit objects; current-only is enough for Ice Cubes.
        ap_masto_json([[
            'content' => (string) ($status['content'] ?? ''),
            'spoiler_text' => (string) ($status['spoiler_text'] ?? ''),
            'sensitive' => !empty($status['sensitive']),
            'created_at' => (string) ($status['edited_at'] ?? $status['created_at'] ?? gmdate('c')),
            'account' => $status['account'] ?? ap_masto_account(),
            'media_attachments' => $status['media_attachments'] ?? [],
            'emojis' => $status['emojis'] ?? [],
            'poll' => $status['poll'] ?? null,
        ]]);
        return;
    }

    // Poll vote
    if (preg_match('#^/api/v1/polls/(\d+)/votes$#', $path, $pm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:statuses');
        $in = ap_masto_input();
        $choices = $in['choices'] ?? [];
        if (!is_array($choices) && isset($_POST['choices']) && is_array($_POST['choices'])) {
            $choices = $_POST['choices'];
        }
        if (!is_array($choices)) {
            $choices = [];
        }
        $voterActor = function_exists('ap_masto_session_actor_id')
            ? ap_masto_session_actor_id()
            : rtrim((string) ($GLOBALS['vaak_actor_id'] ?? 'https://mkultra.monster/users/cmdr_nova'), '/');
        if (ap_remote_poll_row_id((int) $pm[1]) > 0) {
            // Remote poll: record locally, federate the ballot to the author.
            if (!function_exists('ap_remote_poll_vote')) {
                if (!defined('AP_INBOX_LIB_ONLY')) {
                    define('AP_INBOX_LIB_ONLY', true);
                }
                require_once __DIR__ . '/ap-inbox.php';
            }
            $res = ap_remote_poll_vote((int) $pm[1], $voterActor, $choices);
            if (empty($res['ok'])) {
                $code = ($res['error'] ?? '') === 'Poll not found' ? 404 : 422;
                ap_masto_json(['error' => $res['error'] ?? 'Vote failed'], $code);
            }
            $row = ap_remote_poll_find((int) $pm[1]);
            ap_masto_json(is_array($row) ? ap_masto_remote_poll_entity($row, $res['own_votes'] ?? []) : null);
            return;
        }
        $res = ap_masto_poll_vote((int) $pm[1], $voterActor, $choices);
        if (empty($res['ok'])) {
            $code = ($res['error'] ?? '') === 'Poll not found' ? 404 : 422;
            ap_masto_json(['error' => $res['error'] ?? 'Vote failed'], $code);
        }
        $poll = $res['poll'];
        if (is_array($poll) && isset($res['own_votes'])) {
            $poll['voted'] = true;
            $poll['own_votes'] = $res['own_votes'];
        }
        ap_masto_json($poll);
        return;
    }

    if (preg_match('#^/api/v1/polls/(\d+)$#', $path, $pm) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        if (ap_remote_poll_row_id((int) $pm[1]) > 0) {
            $row = ap_remote_poll_find((int) $pm[1]);
            $entity = is_array($row)
                ? ap_masto_remote_poll_entity($row, ap_remote_poll_own_votes((string) $row['note_id'], ap_masto_session_actor_id()))
                : null;
            if ($entity === null) {
                ap_masto_json(['error' => 'Record not found'], 404);
            }
            ap_masto_json($entity);
            return;
        }
        $st = ap_db()->prepare('SELECT * FROM masto_polls WHERE local_id = ?');
        $st->execute([(int) $pm[1]]);
        $row = $st->fetch();
        if (!is_array($row)) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json(ap_masto_poll_entity($row));
        return;
    }

    if (preg_match('#^/api/v1/statuses/(\d+)$#', $path, $m) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $sid = (int) $m[1];
        $ownerId = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        $hideBlockedStatus = static function (?array $status) use ($ownerId): bool {
            if (!is_array($status) || !function_exists('ap_actor_is_content_blocked') || $ownerId < 1) {
                return false;
            }
            $uri = rtrim((string) (($status['account']['uri'] ?? null) ?: ($status['account']['url'] ?? '')), '/');
            return $uri !== '' && ap_actor_is_content_blocked($uri, null, $ownerId);
        };
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if ($row) {
            // Detail view may sync-fetch a missing quote target; timelines never do.
            $status = ap_masto_status_from_row($row, true, true);
            if ($hideBlockedStatus(is_array($status) ? $status : null)
                || !ap_masto_viewer_can_see_status(is_array($status) ? $status : null, $ownerId)) {
                ap_masto_json(['error' => 'Record not found'], 404);
                return;
            }
            ap_masto_json($status);
            return;
        }
        // Remote mention statuses
        $mentionId = ap_masto_mention_id_from_status_id($sid);
        if ($mentionId !== null) {
            $st = ap_db()->prepare('SELECT * FROM mentions WHERE id = ? AND owner_user_id = ? AND deleted_at IS NULL');
            $st->execute([$mentionId, $ownerId]);
            $mrow = $st->fetch();
            if (is_array($mrow)) {
                $status = ap_masto_status_from_mention($mrow);
                if ($hideBlockedStatus(is_array($status) ? $status : null)) {
                    ap_masto_json(['error' => 'Record not found'], 404);
                    return;
                }
                ap_masto_json($status);
                return;
            }
        }
        // Federated/home event statuses use synthetic ids 3000000+
        $eventId = ap_masto_event_id_from_status_id($sid);
        if ($eventId !== null) {
            $st = ap_db()->prepare('SELECT * FROM events WHERE id = ?');
            $st->execute([$eventId]);
            $erow = $st->fetch();
            if (is_array($erow)) {
                if (function_exists('ap_actor_is_content_blocked') && $ownerId > 0
                    && ap_actor_is_content_blocked((string) ($erow['actor_id'] ?? ''), $erow['host'] ?? null, $ownerId)) {
                    ap_masto_json(['error' => 'Record not found'], 404);
                    return;
                }
                // Detail view: fetch missing reply parent so in_reply_to_id + mentions work
                $erow['_fetch_reply_parent'] = true;
                $status = ap_masto_status_from_event($erow);
                if ($status) {
                    ap_masto_json($status);
                    return;
                }
            }
            // Legacy boost-inner phantoms (type=1 + crc32) looked like missing events
            $inner = ap_masto_resolve_announce_inner_interaction($sid);
            if ($inner !== null) {
                ap_masto_json($inner['status']);
                return;
            }
        }
        // Boosted Note with no local Create (type-8 announce_inner snowflake)
        $parsedSid = ap_masto_parse_public_status_id($sid);
        if ($parsedSid && ($parsedSid['type'] ?? '') === 'announce_inner') {
            $inner = ap_masto_resolve_announce_inner_interaction($sid);
            if ($inner !== null) {
                ap_masto_json($inner['status']);
                return;
            }
        }
        // Direct messages use synthetic ids 4000000+
        $dmId = ap_masto_dm_id_from_status_id($sid);
        if ($dmId !== null) {
            $dm = ap_dm_by_id($dmId);
            if ($dm) {
                $peer = (string) ($dm['peer_actor_id'] ?? '');
                if ($peer !== '' && function_exists('ap_dm_mark_peer_read')) {
                    try {
                        ap_dm_mark_peer_read($peer);
                    } catch (Throwable $e) {
                        error_log('[ap-masto] dm mark read (status): ' . $e->getMessage());
                    }
                }
                ap_masto_json(ap_masto_status_from_dm($dm));
                return;
            }
        }
        // Our boost wrappers (snowflake type 4 / boost_status_id)
        $boostRow = ap_masto_reblog_row_by_boost_id((string) $sid);
        if ($boostRow === null) {
            $parsed = ap_masto_parse_public_status_id($sid);
            if ($parsed && $parsed['type'] === 'reblog' && $parsed['db_id'] > 0) {
                try {
                    $st = ap_db()->prepare('SELECT * FROM masto_reblogs WHERE id = ?');
                    $st->execute([$parsed['db_id']]);
                    $cand = $st->fetch();
                    if (is_array($cand)) {
                        $boostRow = $cand;
                    }
                } catch (Throwable $e) {
                    $boostRow = null;
                }
            }
        }
        if (is_array($boostRow)) {
            $original = null;
            $origSid = (int) ($boostRow['status_id'] ?? 0);
            if ($origSid > 0) {
                $resolved = ap_masto_resolve_status_interaction($origSid);
                if ($resolved !== null) {
                    $original = $resolved['status'];
                }
            }
            if ($original === null) {
                // Fall through to list builder stub path
                foreach (ap_masto_own_reblogs_as_statuses(80, null) as $b) {
                    if ((string) ($b['id'] ?? '') === (string) ($boostRow['boost_status_id'] ?? '')
                        || (string) ($b['id'] ?? '') === (string) $sid) {
                        ap_masto_json($b);
                        return;
                    }
                }
            } else {
                ap_masto_json(ap_masto_status_from_reblog($boostRow, $original));
                return;
            }
        }
        ap_masto_json(['error' => 'Record not found'], 404);
        return;
    }

    // Boost / unboost (Ice Cubes + admin)
    if (preg_match('#^/api/v1/statuses/(\d+)/(reblog|unreblog)$#', $path, $rm) && $method === 'POST') {
        ap_masto_require_token('write', 'write:statuses');
        $sid = (int) $rm[1];
        $undo = $rm[2] === 'unreblog';
        $resolved = ap_masto_resolve_status_interaction($sid);
        if ($resolved === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
        $res = ap_masto_reblog_perform($resolved, $undo);
        if (empty($res['ok']) || empty($res['status'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not boost'], 422);
        }
        ap_masto_json($res['status']);
        return;
    }
    if (preg_match('#^/api/v1/statuses/\d+/(reblog|unreblog)$#', $path)) {
        ap_masto_json(['error' => 'Method not allowed'], 405);
    }

    // Favourites / bookmarks (Ice Cubes + admin)
    if (preg_match('#^/api/v1/statuses/(\d+)/(favourite|unfavourite|bookmark|unbookmark)$#', $path, $im) && $method === 'POST') {
        ap_masto_require_token('write', str_contains($im[2], 'bookmark') ? 'write:bookmarks' : 'write:favourites');
        $sid = (int) $im[1];
        $action = $im[2];
        $resolved = ap_masto_resolve_status_interaction($sid);
        if ($resolved === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $status = $resolved['status'];
        $statusId = (string) ($status['id'] ?? (string) $sid);
        $objectId = (string) ($resolved['object_id'] ?? '');
        // Prefer underlying Note URI when favouriting a boost wrapper
        if (!empty($status['reblog']) && is_array($status['reblog']) && !empty($status['reblog']['uri'])) {
            $objectId = (string) $status['reblog']['uri'];
        } elseif ($objectId === '' && !empty($status['uri'])) {
            $objectId = (string) $status['uri'];
        }
        $objectId = preg_replace('/#announce-\d+$/', '', $objectId) ?? $objectId;
        $targetActor = $resolved['target_actor'];
        if (!empty($status['reblog']['account']['url']) && is_string($status['reblog']['account']['url'])) {
            $targetActor = (string) $status['reblog']['account']['url'];
        } elseif (!empty($status['account']['url']) && is_string($status['account']['url']) && empty($resolved['is_ours'])) {
            $targetActor = (string) $status['account']['url'];
        }

        if ($action === 'favourite') {
            $likeId = null;
            $isBskyObject = function_exists('ap_quote_target_is_bluesky') && ap_quote_target_is_bluesky($objectId);
            if ($isBskyObject) {
                require_once __DIR__ . '/ap-bsky.php';
            }
            if ($isBskyObject && function_exists('ap_bsky_like_object')) {
                $ownerId = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
                $bskyLike = ap_bsky_like_object($ownerId, $objectId);
                if (!empty($bskyLike['ok']) && empty($bskyLike['skipped']) && !empty($bskyLike['uri'])) {
                    $likeId = (string) $bskyLike['uri'];
                }
            } elseif (empty($resolved['is_ours']) && $objectId !== '' && is_string($targetActor) && $targetActor !== '') {
                if (!defined('AP_INBOX_LIB_ONLY')) {
                    define('AP_INBOX_LIB_ONLY', true);
                }
                require_once __DIR__ . '/ap-inbox.php';
                $fan = ap_cmdr_send_like($objectId, $targetActor);
                $likeId = $fan['like_id'] ?? null;
            }
            ap_masto_favourite_add($statusId, $objectId, is_string($targetActor) ? $targetActor : null, is_string($likeId) ? $likeId : null);
            $status['favourited'] = true;
            $status['favourites_count'] = max(1, (int) ($status['favourites_count'] ?? 0));
            ap_masto_json($status);
            return;
        }
        if ($action === 'unfavourite') {
            $prev = ap_masto_favourite_remove($statusId, null, $objectId !== '' ? $objectId : null);
            if ($prev && !empty($prev['like_activity_id']) && str_starts_with((string) $prev['like_activity_id'], 'at://')) {
                require_once __DIR__ . '/ap-bsky.php';
                $ownerId = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
                if (function_exists('ap_bsky_delete_record_uri')) {
                    ap_bsky_delete_record_uri($ownerId, (string) $prev['like_activity_id']);
                }
            } elseif ($prev && !empty($prev['like_activity_id']) && !empty($prev['object_id']) && !empty($prev['target_actor'])) {
                if (!defined('AP_INBOX_LIB_ONLY')) {
                    define('AP_INBOX_LIB_ONLY', true);
                }
                require_once __DIR__ . '/ap-inbox.php';
                ap_cmdr_send_undo_like(
                    (string) $prev['like_activity_id'],
                    (string) $prev['object_id'],
                    (string) $prev['target_actor']
                );
            }
            $status['favourited'] = false;
            ap_masto_json($status);
            return;
        }
        if ($action === 'bookmark') {
            ap_masto_bookmark_add($statusId, $objectId !== '' ? $objectId : null);
            $status['bookmarked'] = true;
            ap_masto_json($status);
            return;
        }
        // unbookmark
        ap_masto_bookmark_remove($statusId, null, $objectId !== '' ? $objectId : null);
        $status['bookmarked'] = false;
        ap_masto_json($status);
        return;
    }
    if (preg_match('#^/api/v1/statuses/\d+/(favourite|unfavourite|bookmark|unbookmark)$#', $path)) {
        ap_masto_json(['error' => 'Method not allowed'], 405);
    }

    if ($path === '/api/v1/favourites' && $method === 'GET') {
        ap_masto_require_token('read', 'read:favourites');
        $libraryPage = ap_masto_library_list_request($_GET);
        ap_masto_json_timeline(ap_masto_favourites_list($libraryPage['limit'], $libraryPage['max_id']), '/api/v1/favourites', $libraryPage['limit']);
        return;
    }
    if ($path === '/api/v1/bookmarks' && $method === 'GET') {
        ap_masto_require_token('read', 'read:bookmarks');
        $libraryPage = ap_masto_library_list_request($_GET);
        ap_masto_json_timeline(ap_masto_bookmarks_list($libraryPage['limit'], $libraryPage['max_id']), '/api/v1/bookmarks', $libraryPage['limit']);
        return;
    }

    // Pin / unpin own public statuses (Ice Cubes profile pins)
    if (preg_match('#^/api/v1/statuses/(\d+)/pin$#', $path, $m) && $method === 'POST') {
        ap_masto_require_token('write', 'write:accounts');
        $sid = (int) $m[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if (!$row) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $res = ap_masto_status_pin((int) $row['local_id']);
        if (!empty($res['ok']) && function_exists('ap_bsky_sync_pin_to_bluesky')) {
            require_once __DIR__ . '/ap-bsky.php';
            $owner = function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0;
            if ($owner > 0) {
                ap_bsky_sync_pin_to_bluesky($owner, false);
            }
        }
        if (empty($res['ok'])) {
            ap_masto_json(['error' => $res['error'] ?? 'Could not pin'], 422);
        }
        ap_masto_json(ap_masto_status_from_row(ap_masto_status_by_local_id((int) $row['local_id']) ?: $row));
        return;
    }
    if (preg_match('#^/api/v1/statuses/(\d+)/unpin$#', $path, $m) && $method === 'POST') {
        ap_masto_require_token('write', 'write:accounts');
        $sid = (int) $m[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if (!$row) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_status_unpin((int) $row['local_id']);
        if (function_exists('ap_bsky_sync_pin_to_bluesky')) {
            require_once __DIR__ . '/ap-bsky.php';
            $owner = function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0;
            if ($owner > 0) {
                ap_bsky_sync_pin_to_bluesky($owner, true);
            }
        }
        ap_masto_json(ap_masto_status_from_row(ap_masto_status_by_local_id((int) $row['local_id']) ?: $row));
        return;
    }

    // Ice Cubes delete: DELETE /api/v1/statuses/:id
    if (preg_match('#^/api/v1/statuses/(\d+)$#', $path, $m) && $method === 'DELETE') {
        ap_masto_require_token('write', 'write:statuses');
        $sid = (int) $m[1];

        // Own local compose/public posts (legacy small ids or snowflake)
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if ($row) {
            $entity = ap_masto_status_from_row($row);
            $res = ap_delete_local_status((int) $row['local_id']);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Could not delete'], 422);
            }
            // Mastodon returns the deleted status payload
            ap_masto_json($entity);
            return;
        }

        // Own DMs (synthetic 4000000+)
        $dmId = ap_masto_dm_id_from_status_id($sid);
        if ($dmId !== null) {
            $dm = ap_dm_by_id($dmId);
            if (!$dm) {
                ap_masto_json(['error' => 'Record not found'], 404);
            }
            $entity = ap_masto_status_from_dm($dm);
            $res = ap_delete_local_dm($dmId);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => $res['error'] ?? 'Could not delete'], 422);
            }
            ap_masto_json($entity);
            return;
        }

        // Remote/federated/mention statuses are not ours to delete
        if (
            ap_masto_mention_id_from_status_id($sid) !== null
            || ap_masto_event_id_from_status_id($sid) !== null
        ) {
            ap_masto_json(['error' => 'Cannot delete a remote status'], 403);
        }
        ap_masto_json(['error' => 'Record not found'], 404);
        return;
    }

    // Routes apps call that VAAK added in the 2026-12-08 Mastodon gap pass.
    if (ap_masto_gap_routes($method, $path)) {
        return;
    }

    // Streaming — not implemented; return empty SSE so clients don't spin hard
    if (str_starts_with($path, '/api/v1/streaming')) {
        ap_masto_require_token('read', 'read:statuses', 'read:notifications');
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        echo ": ok\n\n";
        exit;
    }

    // Pin/unpin are POST-only (avoid catch-all returning [] on GET probes)
    if (preg_match('#^/api/v1/statuses/\d+/(pin|unpin)$#', $path)) {
        ap_masto_json(['error' => 'Method not allowed'], 405);
    }

    // Ice Cubes / clients: account autocomplete
    if ($path === '/api/v1/accounts/search' && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        $q = (string) ($_GET['q'] ?? '');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
        $resolve = isset($_GET['resolve']) && ($_GET['resolve'] === '1' || $_GET['resolve'] === 'true');
        $followingOnly = isset($_GET['following']) && ($_GET['following'] === '1' || $_GET['following'] === 'true');
        if ($resolve && !defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
            require_once __DIR__ . '/ap-inbox.php';
        }
        $want = max(1, min(40, $limit));
        $fetch = min(80, max($want, $want * 4));
        $accounts = ap_masto_search_limited(
            static fn(): array => ap_masto_search_accounts($q, $resolve, $fetch)
        );
        if ($followingOnly) {
            $accounts = ap_masto_filter_accounts_following($accounts);
        }
        // Account search is not stored per viewer. Hide mutes and blocks after the read.
        $ownerId = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        if (function_exists('ap_search_filter_accounts')) {
            $accounts = ap_search_filter_accounts($accounts, $ownerId, $want);
        } else {
            $accounts = array_slice($accounts, 0, $want);
        }
        ap_masto_json($accounts);
        return;
    }

    // Ice Cubes Explore / search: accounts + hashtags (+ light local statuses)
    if (($path === '/api/v2/search' || $path === '/api/v1/search') && $method === 'GET') {
        ap_masto_require_token('read', 'read:search');
        $q = (string) ($_GET['q'] ?? '');
        $type = isset($_GET['type']) ? (string) $_GET['type'] : null;
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
        $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;
        $resolve = isset($_GET['resolve']) && ($_GET['resolve'] === '1' || $_GET['resolve'] === 'true');
        $followingOnly = isset($_GET['following']) && ($_GET['following'] === '1' || $_GET['following'] === 'true');
        if ($resolve && !defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
            require_once __DIR__ . '/ap-inbox.php';
        }
        $want = max(1, min(40, $limit));
        // Index new posts after the response (one request every few seconds
        // does it), as web Search does since #536. This used to run inline on
        // every Ice Cubes keystroke.
        require_once __DIR__ . '/ap-search-native.php';
        ap_search_native_prepare_index();
        $result = ap_masto_search_limited(
            static fn(): array => ap_masto_search($q, $type, $resolve, $want, $offset)
        );
        if ($followingOnly && !empty($result['accounts']) && is_array($result['accounts'])) {
            $result['accounts'] = array_values(ap_masto_filter_accounts_following($result['accounts']));
        }
        if ($path === '/api/v1/search') {
            // v1 returned hashtags as strings
            $result['hashtags'] = array_map(
                static fn($t) => (string) ($t['name'] ?? ''),
                $result['hashtags']
            );
        }
        ap_masto_json($result);
        return;
    }

    // ----- Web Push subscriptions (Ice Cubes → icecubesrelay.fly.dev) -----
    if ($path === '/api/v1/push/subscription') {
        require_once __DIR__ . '/ap-webpush.php';
        if ($method === 'POST') {
            // Prefer push scope; accept write (some clients omit push in older auth)
            $token = ap_masto_require_token(null);
            $scopes = (string) ($token['scopes'] ?? '');
            if (!ap_oauth_scopes_allow($scopes, 'push') && !ap_oauth_scopes_allow($scopes, 'write')) {
                ap_masto_json(['error' => 'This action is outside the authorized scopes'], 403);
            }
            $plain = ap_masto_bearer_raw();
            if ($plain === '') {
                ap_masto_json(['error' => 'Missing bearer token'], 401);
            }
            $in = ap_masto_input();
            // Ice Cubes sends query-string style fields; merge $_GET too
            $in = array_merge($_GET, $in);
            try {
                ap_masto_json(ap_webpush_subscription_upsert($token, $plain, $in));
            } catch (InvalidArgumentException $e) {
                ap_masto_json(['error' => $e->getMessage()], 422);
            } catch (Throwable $e) {
                error_log('[ap-webpush] subscribe: ' . $e->getMessage());
                ap_masto_json(['error' => 'Could not save push subscription'], 500);
            }
            return;
        }
        if ($method === 'GET') {
            $token = ap_masto_require_token(null);
            $row = ap_webpush_subscription_by_token_id((int) ($token['id'] ?? 0));
            if ($row === null) {
                ap_masto_json(['error' => 'Not found'], 404);
            }
            ap_masto_json(ap_webpush_subscription_entity($row));
            return;
        }
        if ($method === 'PUT') {
            $token = ap_masto_require_token(null);
            $in = array_merge($_GET, ap_masto_input());
            $ent = ap_webpush_subscription_update_alerts((int) ($token['id'] ?? 0), $in);
            if ($ent === null) {
                ap_masto_json(['error' => 'Not found'], 404);
            }
            ap_masto_json($ent);
            return;
        }
        if ($method === 'DELETE') {
            $token = ap_masto_require_token(null);
            ap_webpush_subscription_delete((int) ($token['id'] ?? 0));
            ap_masto_json(new stdClass());
            return;
        }
    }

    // Catch-all empty arrays for many read endpoints Ice Cubes probes.
    // Counted per route (api/bin/masto-route-report.php) so missing
    // features show up instead of looking like empty lists.
    if ($method === 'GET' && preg_match('#^/api/v1/#', $path)) {
        ap_masto_require_token('read', 'read:statuses', 'read:accounts', 'read:notifications');
        ap_masto_note_unknown_route();
        ap_masto_json([]);
        return;
    }

    ap_masto_note_unknown_route();
    ap_masto_json(['error' => 'Not found', 'path' => $path], 404);
}

function ap_masto_home_algorithm_enabled(int $owner): bool
{
    $st = ap_db()->prepare('SELECT COALESCE(p.algorithm_enabled,1) FROM ap_users u LEFT JOIN actor_profile p ON p.actor_key=u.actor_key WHERE u.id=?');
    $st->execute([$owner]);
    $value = $st->fetchColumn();
    return $value === false || (int) $value !== 0;
}
