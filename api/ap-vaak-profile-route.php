<?php
/**
 * Pretty local profile routing for on-VAAK surfaces.
 *
 * Canonical app path:  /vaak/users/{key} on mkultra.monster.
 * vaak.monster redirects to that host. /users/{key} and /@{key} on
 * mkultra.monster stay the actor profile a browser gets when Mastodon
 * opens "View profile".
 * Federation JSON:     same /users/{key} URL when Accept prefers
 *                      activity+json or ld+json. Callers check Accept
 *                      before booting. Notes, inbox, and feeds stay put.
 */
declare(strict_types=1);

function ap_vaak_request_host(): string
{
    return strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
}

function ap_vaak_is_vaak_host(): bool
{
    $host = ap_vaak_request_host();
    return $host === 'vaak.monster' || $host === 'www.vaak.monster';
}

function ap_vaak_is_mkultra_host(): bool
{
    $host = ap_vaak_request_host();
    return $host === 'mkultra.monster' || $host === 'www.mkultra.monster';
}

/** Normalize a local actor_key or empty string. */
function ap_vaak_normalize_actor_key(string $raw): string
{
    return preg_replace('/[^a-z0-9_]/', '', strtolower($raw)) ?? '';
}

/**
 * True for a browser navigation that should see the on-VAAK profile.
 * Writes and the Jekyll export stay on the legacy profile handlers.
 */
function ap_vaak_browser_profile_navigation(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return false;
    }
    return strtolower((string) ($_GET['format'] ?? '')) !== 'jekyll';
}

/**
 * If this request is a bare local profile page, return the actor_key.
 * Notes/inbox/feeds/subpaths return null so AP/HTML handlers keep them.
 */
function ap_vaak_pretty_profile_key_from_request(): ?string
{
    $fromQuery = ap_vaak_normalize_actor_key((string) ($_GET['local_key'] ?? $_GET['vaak_local_key'] ?? ''));
    if ($fromQuery !== '') {
        return $fromQuery;
    }
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
    if (preg_match('#^/vaak/users/([A-Za-z0-9_]+)/?$#', $path, $m)) {
        return strtolower($m[1]);
    }
    if (!preg_match('#^/(?:users/|@)([A-Za-z0-9_]+)/?$#', $path, $m)) {
        return null;
    }
    $key = strtolower($m[1]);
    // vaak.monster /users/{key} is the domain-mask alias for every method.
    if (ap_vaak_is_vaak_host() && str_starts_with($path, '/users/')) {
        return $key;
    }
    // mkultra /users/{key} and /@{key} are the links Mastodon opens.
    // A browser gets the on-VAAK guest view. Subpaths never match here.
    if (!ap_vaak_browser_profile_navigation()) {
        return null;
    }
    return $key;
}

/**
 * Pretty profile path for local accounts. Always the /vaak/ app path.
 *
 * @param array<string, scalar|null> $query
 */
function ap_vaak_pretty_profile_path(string $actorKey, array $query = []): string
{
    $actorKey = ap_vaak_normalize_actor_key($actorKey);
    if ($actorKey === '') {
        return '/vaak/?view=home';
    }
    $path = '/vaak/users/' . rawurlencode($actorKey);
    $q = [];
    foreach ($query as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $q[(string) $key] = $value;
    }
    return $q === [] ? $path : ($path . '?' . http_build_query($q));
}

/**
 * Safe post-login return path (same-origin relative only).
 * Accepts /users/{key}, /vaak/users/{key}, and /vaak/?… app URLs.
 */
function ap_vaak_safe_next_path(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '' || strlen($raw) > 512 || str_contains($raw, "\n") || str_contains($raw, "\r")) {
        return null;
    }
    if (!str_starts_with($raw, '/')) {
        return null;
    }
    if (str_starts_with($raw, '//') || str_contains($raw, '://')) {
        return null;
    }
    $path = parse_url($raw, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return null;
    }
    if (preg_match('#^/users/[A-Za-z0-9_]+/?$#', $path)) {
        return $raw;
    }
    if (preg_match('#^/vaak/users/[A-Za-z0-9_]+/?$#', $path)) {
        return $raw;
    }
    if ($path === '/vaak' || $path === '/vaak/' || str_starts_with($path, '/vaak/')) {
        return $raw;
    }
    return null;
}

/**
 * The classic HTML profile pages (profile shell and its outbox / followers /
 * following lists) are deprecated. Browsers that still reach them (query
 * variants, subpaths) are sent to the in-app profile instead. Does not return.
 */
function ap_vaak_redirect_classic_profile(string $actorKey): void
{
    header('Location: ' . ap_vaak_pretty_profile_path($actorKey), true, 302);
    header('Cache-Control: no-store');
    header('Vary: Accept');
    exit;
}

/**
 * The classic HTML post page (/users/{key}/notes/{id}) is retired as well.
 * A browser opening a local note id goes to its VAAK permalink
 * /vaak/@{key}/{id}; that page applies the post's audience rules. The same
 * URL keeps serving ActivityPub JSON, which callers check first. Does not
 * return.
 */
function ap_vaak_redirect_classic_note(string $actorKey, string $noteId): void
{
    $actorKey = ap_vaak_normalize_actor_key($actorKey);
    if ($actorKey === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $noteId)) {
        ap_vaak_classic_not_found();
    }
    header('Location: /vaak/@' . $actorKey . '/' . $noteId, true, 302);
    header('Cache-Control: no-store');
    header('Vary: Accept');
    exit;
}

/**
 * Note id segment of a local note owned by $actorId, or null.
 * Used to send a browser on a Create id to the note it wraps.
 */
function ap_vaak_local_note_hex_for(string $actorId, string $noteId): ?string
{
    $prefix = rtrim($actorId, '/') . '/notes/';
    $noteId = rtrim($noteId, '/');
    if ($prefix === '/notes/' || !str_starts_with($noteId, $prefix)) {
        return null;
    }
    $hex = substr($noteId, strlen($prefix));
    return preg_match('/^[A-Za-z0-9_-]+$/', $hex) ? $hex : null;
}

/**
 * Plain 404 for a browser on a retired classic page with nothing to show.
 * Does not return.
 */
function ap_vaak_classic_not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('Vary: Accept');
    echo "Not found\n";
    exit;
}

/**
 * Boot on-VAAK remote_profile for a local actor (logged-in or guest).
 * Does not return on success.
 */
function ap_vaak_boot_pretty_profile(string $actorKey): void
{
    $actorKey = ap_vaak_normalize_actor_key($actorKey);
    if ($actorKey === '') {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Profile not found';
        exit;
    }
    if (!function_exists('ap_local_user_by_username') && is_file(__DIR__ . '/ap-db.php')) {
        require_once __DIR__ . '/ap-db.php';
    }
    $userRow = function_exists('ap_local_user_by_username')
        ? ap_local_user_by_username($actorKey)
        : null;
    if (!is_array($userRow) && $actorKey !== 'cmdr_nova' && function_exists('ap_local_banned_user_by_username')) {
        $bannedRow = ap_local_banned_user_by_username($actorKey);
        if (is_array($bannedRow)) {
            require_once __DIR__ . '/ap-banned-account.php';
            ap_user_serve_banned($bannedRow, '');
            exit;
        }
    }
    if (!is_array($userRow) && $actorKey !== 'cmdr_nova') {
        // cmdr_nova is always local even if lookup shape differs
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Profile not found';
        exit;
    }

    require_once __DIR__ . '/ap-auth.php';
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ap_auth_bootstrap();
        if (function_exists('ap_auth_start_session')) {
            ap_auth_start_session();
        }
    }

    $_GET['view'] = 'remote_profile';
    $_GET['actor'] = 'https://mkultra.monster/users/' . $actorKey;
    if (!isset($_GET['from']) || trim((string) $_GET['from']) === '') {
        $_GET['from'] = 'home';
    }

    $sessionUser = ap_auth_current_user();
    if (!is_array($sessionUser)) {
        $GLOBALS['vaak_guest_profile'] = true;
    }

    require __DIR__ . '/ap-admin.php';
    exit;
}

/*
 * Pretty remote profiles: /vaak/@{ref}
 *
 *   /vaak/@user@host        ActivityPub account (looked up in remote_actors,
 *                           WebFinger on a miss for a signed-in user)
 *   /vaak/@handle.tld       Bluesky handle  -> https://bsky.app/profile/{handle}
 *   /vaak/@did:plc:…        Bluesky DID     -> https://bsky.app/profile/{did}
 *   /vaak/@key, @key@mkultra.monster  local -> 302 /vaak/users/{key}
 *
 * One path segment only, so it never collides with /vaak/@{key}/{id} posts.
 * Production Caddy needs a rewrite next to the local status one:
 *
 *   @vaak_profile_ref path_regexp vaakprofile ^/vaak/@([A-Za-z0-9_.:@-]+)/?$
 *   rewrite @vaak_profile_ref /vaak/index.php?vaak_profile_ref={re.vaakprofile.1}&{http.request.uri.query}
 *
 * The app still talks in ?view=remote_profile&actor={id}. These paths are what
 * the address bar shows: a hard load of the old form 302s here, and soft-nav
 * pushes the path the shell answer names in X-VAAK-Profile-Href.
 */

/** Hosts whose accounts are local and use /vaak/users/{key}. */
function ap_vaak_profile_ref_local_host(string $host): bool
{
    $host = strtolower($host);
    return $host === 'mkultra.monster' || $host === 'www.mkultra.monster'
        || $host === 'vaak.monster' || $host === 'www.vaak.monster';
}

/**
 * What a /vaak/@{ref} names, or null when the ref is not one of the shapes.
 *
 * @return array{kind:'local',key:string}|array{kind:'acct',acct:string,user:string,host:string}|array{kind:'bsky',ref:string,actor:string}|null
 */
function ap_vaak_profile_ref_target(string $raw): ?array
{
    $ref = trim($raw);
    if (str_starts_with($ref, '@')) {
        $ref = substr($ref, 1);
    }
    if ($ref === '' || strlen($ref) > 300) {
        return null;
    }
    if (preg_match('/^did:(?:plc|web):[A-Za-z0-9._:\-]+$/', $ref)) {
        return ['kind' => 'bsky', 'ref' => $ref, 'actor' => 'https://bsky.app/profile/' . $ref];
    }
    if (preg_match('/^([A-Za-z0-9_.\-]+)@([A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)+)$/', $ref, $m)) {
        $user = $m[1];
        $host = strtolower($m[2]);
        if (ap_vaak_profile_ref_local_host($host)) {
            $key = ap_vaak_normalize_actor_key($user);
            return ($key !== '' && $key === strtolower($user)) ? ['kind' => 'local', 'key' => $key] : null;
        }
        return ['kind' => 'acct', 'acct' => $user . '@' . $host, 'user' => $user, 'host' => $host];
    }
    if (preg_match('/^[A-Za-z0-9_]+$/', $ref)) {
        return ['kind' => 'local', 'key' => strtolower($ref)];
    }
    if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)+$/', $ref)) {
        $handle = strtolower($ref);
        return ['kind' => 'bsky', 'ref' => $handle, 'actor' => 'https://bsky.app/profile/' . $handle];
    }
    return null;
}

/** The ref this request carries, from the path or the Caddy rewrite. */
function ap_vaak_profile_ref_from_request(): ?string
{
    $raw = $_GET['vaak_profile_ref'] ?? null;
    if (is_string($raw) && $raw !== '') {
        return $raw;
    }
    $path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''));
    if (preg_match('#^/vaak/@([^/]+)/?$#', $path, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Turn a /vaak/@{ref} request into ?view=remote_profile before the app boots.
 * Local refs 302 to /vaak/users/{key}. An ActivityPub acct is resolved inside
 * ap-admin.php (signed-in only), so this file needs no database.
 * Does not return when it redirects.
 */
function ap_vaak_apply_remote_profile_request(): void
{
    $raw = ap_vaak_profile_ref_from_request();
    unset($_GET['vaak_profile_ref']);
    if ($raw === null) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isRead = $method === 'GET' || $method === 'HEAD';
    $explicit = strtolower(preg_replace('/[^a-z_]/', '', (string) ($_GET['view'] ?? '')) ?? '');
    $hasActor = trim((string) ($_GET['actor'] ?? '')) !== '';
    // "?view=home" and other app links resolved onto this path by browsers
    // that ignore <base>. Same rule as the local profile and post paths.
    if ($explicit !== '' && $explicit !== 'remote_profile') {
        if ($isRead) {
            $location = '/vaak/';
            if ($_GET !== []) {
                $location .= '?' . http_build_query($_GET);
            }
            header('Cache-Control: private, no-store');
            header('Location: ' . $location, true, 302);
            exit;
        }
        return;
    }
    if ($hasActor) {
        // An explicit actor (profile tabs, scroll partials) wins over the path.
        $_GET['view'] = 'remote_profile';
        return;
    }
    $target = ap_vaak_profile_ref_target($raw);
    if ($target === null) {
        if ($isRead) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo 'Profile not found';
            exit;
        }
        return;
    }
    if ($target['kind'] === 'local') {
        if ($isRead) {
            $q = $_GET;
            unset($q['view'], $q['actor']);
            if (($q['from'] ?? '') === 'home') {
                unset($q['from']);
            }
            header('Cache-Control: private, no-store');
            header('Location: ' . ap_vaak_pretty_profile_path($target['key'], $q), true, 302);
            exit;
        }
        $_GET['view'] = 'remote_profile';
        $_GET['actor'] = 'https://mkultra.monster/users/' . $target['key'];
        return;
    }
    $_GET['view'] = 'remote_profile';
    if ($target['kind'] === 'bsky') {
        $_GET['actor'] = $target['actor'];
    } else {
        $_GET['vaak_profile_acct'] = $target['acct'];
    }
    if (!isset($_GET['from']) || trim((string) $_GET['from']) === '') {
        $_GET['from'] = 'home';
    }
    // Signed-out visitors get the login page. Bring them back here after.
    if ($isRead && trim((string) ($_GET['next_path'] ?? '')) === '') {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '');
        if (str_starts_with($path, '/vaak/@')) {
            $_GET['next_path'] = $path;
        }
    }
}

/**
 * ActivityPub actor id for user@host: the acct cache, then remote_actors,
 * then WebFinger when $allowFetch (signed-in viewers only).
 */
function ap_vaak_remote_profile_actor_for_acct(string $acct, bool $allowFetch): ?string
{
    $target = ap_vaak_profile_ref_target($acct);
    if ($target === null || $target['kind'] !== 'acct') {
        return null;
    }
    $id = function_exists('ap_remote_actor_acct_get') ? ap_remote_actor_acct_get($target['acct']) : null;
    if ($id === null && function_exists('ap_remote_actor_id_by_acct')) {
        $id = ap_remote_actor_id_by_acct($target['user'], $target['host']);
    }
    if ($id === null && $allowFetch) {
        if (!function_exists('ap_resolve_actor_ref') && is_file(__DIR__ . '/ap-inbox.php')) {
            if (!defined('AP_INBOX_LIB_ONLY')) {
                define('AP_INBOX_LIB_ONLY', true);
            }
            require_once __DIR__ . '/ap-inbox.php';
        }
        $resolved = function_exists('ap_resolve_actor_ref') ? ap_resolve_actor_ref('@' . $target['acct']) : null;
        if (is_string($resolved) && str_starts_with($resolved, 'https://')) {
            $id = rtrim($resolved, '/');
            if (function_exists('ap_remote_actor_acct_put')) {
                ap_remote_actor_acct_put($target['acct'], $id);
            }
        }
    }
    if ($id === null || !str_starts_with($id, 'https://')) {
        return null;
    }
    return rtrim($id, '/');
}

/**
 * The @ref a remote actor's pretty path uses, or null to keep the query form.
 * ActivityPub refs come from remote_actors and must resolve back to the same
 * actor (two rows can share an acct after a move), so the path always opens
 * the profile it was made from.
 */
function ap_vaak_remote_profile_ref_for_actor(string $actorId): ?string
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return null;
    }
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)$~i', $actorId, $m)) {
        $target = ap_vaak_profile_ref_target(rawurldecode($m[1]));
        return ($target !== null && $target['kind'] === 'bsky') ? $target['ref'] : null;
    }
    $host = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?? ''));
    if ($host === '' || ap_vaak_profile_ref_local_host($host) || !function_exists('ap_db')) {
        return null;
    }
    static $memo = [];
    if (array_key_exists($actorId, $memo)) {
        return $memo[$actorId];
    }
    $ref = null;
    try {
        $st = ap_db()->prepare('SELECT username, host FROM remote_actors WHERE actor_id = ? OR actor_id = ? LIMIT 1');
        $st->execute([$actorId, $actorId . '/']);
        $row = $st->fetch();
        if (is_array($row)) {
            $user = ltrim(trim((string) ($row['username'] ?? '')), '@');
            $rowHost = strtolower(trim((string) ($row['host'] ?? '')));
            $placeholder = function_exists('ap_remote_actor_username_is_placeholder')
                && ap_remote_actor_username_is_placeholder($user);
            $target = (!$placeholder && $user !== '' && $rowHost !== '')
                ? ap_vaak_profile_ref_target($user . '@' . $rowHost)
                : null;
            if ($target !== null && $target['kind'] === 'acct' && function_exists('ap_remote_actor_id_by_acct')) {
                $back = ap_remote_actor_id_by_acct($target['user'], $target['host']);
                if ($back !== null && strcasecmp(rtrim($back, '/'), $actorId) === 0) {
                    $ref = $target['acct'];
                }
            }
        }
    } catch (Throwable $e) {
        $ref = null;
    }
    $memo[$actorId] = $ref;
    return $ref;
}

/**
 * Address-bar path for a remote profile, or null to keep ?view=remote_profile.
 *
 * @param array<string, scalar|null> $query tab, post, from, refresh, composer params
 */
function ap_vaak_remote_profile_pretty_path(string $actorId, array $query = []): ?string
{
    $ref = ap_vaak_remote_profile_ref_for_actor($actorId);
    if ($ref === null) {
        return null;
    }
    $q = [];
    foreach ($query as $key => $value) {
        if ($value === null || $value === '' || $key === 'view' || $key === 'actor') {
            continue;
        }
        if ($key === 'from' && $value === 'home') {
            continue;
        }
        $q[(string) $key] = $value;
    }
    $path = '/vaak/@' . $ref;
    return $q === [] ? $path : ($path . '?' . http_build_query($q));
}

/*
 * Short paths for remote and Bluesky posts: /vaak/@{ref}/{id}
 *
 *   /vaak/@user@host/{id}     ActivityPub post. {id} is the last segment of
 *                             the object id; the author's Create event (or
 *                             Mastodon's {actor}/statuses/{id}) maps it back.
 *   /vaak/@handle.tld/{rkey}  Bluesky post (DID when no handle is cached)
 *
 * The ref always holds ".", ":" or "@", so these never collide with local
 * /vaak/@{key}/{id} permalinks. Caddy needs its own rewrite (docs/DEPLOY.md).
 * A post gets a short path only when the path maps back to the same object.
 */

/** @return array{ref:string,id:string}|null */
function ap_vaak_remote_status_ref_from_request(): ?array
{
    $ref = $_GET['vaak_rstatus_ref'] ?? null;
    $id = $_GET['vaak_rstatus_id'] ?? null;
    if (is_string($ref) && $ref !== '' && is_string($id) && $id !== '') {
        return ap_vaak_remote_status_ref_shape($ref, $id);
    }
    $path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''));
    if (!preg_match('#^/vaak/@([^/]+)/([^/]+)/?$#', $path, $m)) {
        return null;
    }
    return ap_vaak_remote_status_ref_shape($m[1], $m[2]);
}

/** @return array{ref:string,id:string}|null */
function ap_vaak_remote_status_ref_shape(string $ref, string $id): ?array
{
    $ref = ltrim(trim($ref), '@');
    if (!preg_match('/^[A-Za-z0-9_\-]*[.:@][A-Za-z0-9_.:@\-]*$/', $ref)
        || !preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $id)) {
        return null;
    }
    return ['ref' => $ref, 'id' => $id];
}

/**
 * Turn /vaak/@{ref}/{id} into ?view=status before the app boots. Bluesky
 * refs become the object here; an ActivityPub acct is resolved in ap-admin.
 * Does not return when it redirects.
 */
function ap_vaak_apply_remote_status_request(): void
{
    $short = ap_vaak_remote_status_ref_from_request();
    unset($_GET['vaak_rstatus_ref'], $_GET['vaak_rstatus_id']);
    if ($short === null) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isRead = $method === 'GET' || $method === 'HEAD';
    $explicit = strtolower(preg_replace('/[^a-z_]/', '', (string) ($_GET['view'] ?? '')) ?? '');
    if ($explicit !== '' && $explicit !== 'status') {
        if ($isRead) {
            $location = '/vaak/';
            if ($_GET !== []) {
                $location .= '?' . http_build_query($_GET);
            }
            header('Cache-Control: private, no-store');
            header('Location: ' . $location, true, 302);
            exit;
        }
        return;
    }
    $_GET['view'] = 'status';
    if (!isset($_GET['from']) || trim((string) $_GET['from']) === '') {
        $_GET['from'] = 'home';
    }
    if (trim((string) ($_GET['object'] ?? '')) !== '') {
        return;
    }
    $target = ap_vaak_profile_ref_target($short['ref']);
    if ($target === null) {
        return;
    }
    if ($target['kind'] === 'local') {
        if ($isRead) {
            header('Cache-Control: private, no-store');
            header('Location: /vaak/@' . rawurlencode($target['key']) . '/' . rawurlencode($short['id']), true, 302);
            exit;
        }
        $_GET['object'] = 'https://mkultra.monster/users/' . $target['key'] . '/notes/' . $short['id'];
        return;
    }
    if ($target['kind'] === 'bsky') {
        $_GET['vaak_status_bsky'] = $target['ref'];
    } else {
        $_GET['vaak_status_acct'] = $target['acct'];
    }
    $_GET['vaak_status_post_id'] = $short['id'];
    if ($isRead && trim((string) ($_GET['next_path'] ?? '')) === '') {
        $_GET['next_path'] = '/vaak/@' . $short['ref'] . '/' . $short['id'];
    }
}

/** First matching row of a one-column query, or null. */
function ap_vaak_route_db_value(string $sql, array $params): ?string
{
    if (!function_exists('ap_db')) {
        return null;
    }
    try {
        $st = ap_db()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? null : (string) $v;
    } catch (Throwable $e) {
        return null;
    }
}

/** Cached DID for a Bluesky handle, or null. */
function ap_vaak_bsky_did_for_handle(string $handle): ?string
{
    $handle = strtolower($handle);
    $did = ap_vaak_route_db_value(
        'SELECT did FROM bsky_actor_profiles WHERE actor_ref IN (?, ?) AND did IS NOT NULL LIMIT 1',
        [$handle, 'https://bsky.app/profile/' . $handle]
    );
    return ($did !== null && str_starts_with($did, 'did:')) ? $did : null;
}

/** Cached handle for a DID, only when that handle maps back to the DID. */
function ap_vaak_bsky_handle_for_did(string $did): ?string
{
    $json = ap_vaak_route_db_value('SELECT profile_json FROM bsky_actor_profiles WHERE did = ? LIMIT 1', [$did]);
    $profile = $json !== null ? json_decode($json, true) : null;
    $handle = is_array($profile) ? strtolower(trim((string) ($profile['handle'] ?? ''))) : '';
    $target = $handle !== '' ? ap_vaak_profile_ref_target($handle) : null;
    if ($target === null || $target['kind'] !== 'bsky' || str_starts_with($handle, 'did:')) {
        return null;
    }
    return ap_vaak_bsky_did_for_handle($handle) === $did ? $handle : null;
}

/**
 * Object id for /vaak/@user@host/{id}: the author's Create event whose object
 * ends in /{id} (one match only), else Mastodon's {actor}/statuses/{id}.
 */
function ap_vaak_remote_status_object_for(string $actorId, string $id): ?string
{
    $actorId = rtrim($actorId, '/');
    if ($actorId === '' || !preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $id) || !function_exists('ap_db')) {
        return null;
    }
    try {
        $like = '%/' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $id);
        $st = ap_db()->prepare(
            "SELECT DISTINCT object_id FROM events
             WHERE actor_id = ? AND type = 'Create' AND object_id LIKE ? ESCAPE '\\'
             LIMIT 2"
        );
        $st->execute([$actorId, $like]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        $rows = array_values(array_unique(array_map(static fn ($v) => rtrim((string) $v, '/'), is_array($rows) ? $rows : [])));
        if (count($rows) === 1 && str_starts_with($rows[0], 'https://')) {
            return $rows[0];
        }
        if (count($rows) > 1) {
            return null;
        }
    } catch (Throwable $e) {
        // fall through to the Mastodon shape
    }
    return $actorId . '/statuses/' . $id;
}

/**
 * Fill ?object= from the short-path hints ap_vaak_apply_remote_status_request
 * left. Runs inside ap-admin.php (signed-in: may WebFinger an unknown acct).
 */
function ap_vaak_resolve_remote_status_hints(bool $allowFetch): void
{
    $id = (string) ($_GET['vaak_status_post_id'] ?? '');
    $acct = (string) ($_GET['vaak_status_acct'] ?? '');
    $bsky = (string) ($_GET['vaak_status_bsky'] ?? '');
    unset($_GET['vaak_status_post_id'], $_GET['vaak_status_acct'], $_GET['vaak_status_bsky']);
    if ($id === '' || trim((string) ($_GET['object'] ?? '')) !== '') {
        return;
    }
    if ($bsky !== '') {
        $did = str_starts_with($bsky, 'did:') ? $bsky : ap_vaak_bsky_did_for_handle($bsky);
        $_GET['object'] = 'https://bsky.app/profile/' . ($did ?? $bsky) . '/post/' . $id;
        return;
    }
    if ($acct !== '') {
        $actor = ap_vaak_remote_profile_actor_for_acct($acct, $allowFetch);
        $object = $actor !== null ? ap_vaak_remote_status_object_for($actor, $id) : null;
        if ($object !== null) {
            $_GET['object'] = $object;
        }
    }
}

/**
 * Address-bar path for a remote or Bluesky post, or null to keep
 * ?view=status&object=. Only when the path maps back to the same object.
 *
 * @param array<string, scalar|null> $query
 */
function ap_vaak_remote_status_pretty_path(string $objectUrl, array $query = []): ?string
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if (str_starts_with($objectUrl, 'at://')
        && preg_match('~^at://(did:[a-z]+:[A-Za-z0-9._:\-]+)/app\.bsky\.feed\.post/([A-Za-z0-9_\-]+)$~', $objectUrl, $at)) {
        $objectUrl = 'https://bsky.app/profile/' . $at[1] . '/post/' . $at[2];
    }
    $path = null;
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)/post/([A-Za-z0-9_\-]+)$~i', $objectUrl, $m)) {
        $ident = rawurldecode($m[1]);
        $target = ap_vaak_profile_ref_target($ident);
        if ($target !== null && $target['kind'] === 'bsky') {
            $ref = $target['ref'];
            if (str_starts_with($ref, 'did:')) {
                $ref = ap_vaak_bsky_handle_for_did($ref) ?? $ref;
            }
            $path = '/vaak/@' . $ref . '/' . $m[2];
        }
    } elseif (str_starts_with($objectUrl, 'https://')
        && preg_match('~/([A-Za-z0-9_\-]{1,128})$~', $objectUrl, $m)) {
        $host = strtolower((string) (parse_url($objectUrl, PHP_URL_HOST) ?? ''));
        if ($host !== '' && !ap_vaak_profile_ref_local_host($host)) {
            $author = ap_vaak_route_db_value(
                "SELECT actor_id FROM events WHERE object_id IN (?, ?) AND type = 'Create' LIMIT 1",
                [$objectUrl, $objectUrl . '/']
            );
            if ($author === null && preg_match('~^(https://.+)/statuses/[A-Za-z0-9_\-]+$~', $objectUrl, $ms)) {
                $author = $ms[1];
            }
            $ref = $author !== null ? ap_vaak_remote_profile_ref_for_actor(rtrim($author, '/')) : null;
            if ($ref !== null && ap_vaak_remote_status_object_for(rtrim((string) $author, '/'), $m[1]) === $objectUrl) {
                $path = '/vaak/@' . $ref . '/' . $m[1];
            }
        }
    }
    if ($path === null) {
        return null;
    }
    $q = [];
    foreach ($query as $key => $value) {
        if ($value === null || $value === '' || in_array($key, ['view', 'object'], true)) {
            continue;
        }
        if ($key === 'from' && $value === 'home') {
            continue;
        }
        $q[(string) $key] = $value;
    }
    return $q === [] ? $path : ($path . '?' . http_build_query($q));
}

/*
 * Short paths for Bluesky feeds and DM threads.
 *
 *   /vaak/feed/@creator/{rkey}   ?view=bluesky&feed=at://{did}/app.bsky.feed.generator/{rkey}
 *   /vaak/list/@creator/{rkey}   ?view=bluesky&feed=at://{did}/app.bsky.graph.list/{rkey}
 *   /vaak/dms/@user@host         ?view=dms&peer={actor id} (and /vaak/dms/@key for local)
 *
 * Caddy (one handle block, see docs/DEPLOY.md):
 *   @vaak_pretty_app path_regexp vaakapp ^/vaak/(dms|feed|list)/@([A-Za-z0-9_.:@-]+)(?:/([A-Za-z0-9_.~:-]+))?/?$
 *   rewrite * /vaak/index.php?vaak_app_kind={re.vaakapp.1}&vaak_app_ref={re.vaakapp.2}&vaak_app_id={re.vaakapp.3}&{query}
 */

/** @return array{kind:string,ref:string,id:string}|null */
function ap_vaak_pretty_app_from_request(): ?array
{
    $kind = $_GET['vaak_app_kind'] ?? null;
    if (is_string($kind) && $kind !== '') {
        $ref = (string) ($_GET['vaak_app_ref'] ?? '');
        $id = (string) ($_GET['vaak_app_id'] ?? '');
    } else {
        $path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: ''));
        if (!preg_match('#^/vaak/(dms|feed|list)/@([^/]+)(?:/([^/]+))?/?$#', $path, $m)) {
            return null;
        }
        [$kind, $ref, $id] = [$m[1], $m[2], $m[3] ?? ''];
    }
    if (!in_array($kind, ['dms', 'feed', 'list'], true) || !preg_match('/^[A-Za-z0-9_.:@\-]{1,300}$/', $ref)) {
        return null;
    }
    if ($kind === 'dms' ? $id !== '' : !preg_match('/^[A-Za-z0-9_.~:\-]{1,128}$/', $id)) {
        return null;
    }
    return ['kind' => $kind, 'ref' => $ref, 'id' => $id];
}

/**
 * Turn /vaak/feed|list|dms/@… into the app's query before it boots.
 * Lookups that need the database happen in ap-admin.php. Does not return
 * when it redirects or refuses.
 */
function ap_vaak_apply_pretty_app_request(): void
{
    $short = ap_vaak_pretty_app_from_request();
    unset($_GET['vaak_app_kind'], $_GET['vaak_app_ref'], $_GET['vaak_app_id']);
    if ($short === null) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isRead = $method === 'GET' || $method === 'HEAD';
    $want = $short['kind'] === 'dms' ? 'dms' : 'bluesky';
    $explicit = strtolower(preg_replace('/[^a-z_]/', '', (string) ($_GET['view'] ?? '')) ?? '');
    if ($explicit !== '' && $explicit !== $want) {
        if ($isRead) {
            $location = '/vaak/';
            if ($_GET !== []) {
                $location .= '?' . http_build_query($_GET);
            }
            header('Cache-Control: private, no-store');
            header('Location: ' . $location, true, 302);
            exit;
        }
        return;
    }
    $_GET['view'] = $want;
    $target = ap_vaak_profile_ref_target($short['ref']);
    $ok = false;
    if ($want === 'dms') {
        if (trim((string) ($_GET['peer'] ?? '')) !== '' || trim((string) ($_GET['bsky'] ?? '')) !== '') {
            $ok = true;
        } elseif ($target !== null && $target['kind'] === 'local') {
            $_GET['peer'] = 'https://mkultra.monster/users/' . $target['key'];
            $ok = true;
        } elseif ($target !== null && $target['kind'] === 'acct') {
            $_GET['vaak_dm_acct'] = $target['acct'];
            $ok = true;
        }
    } else {
        if (trim((string) ($_GET['feed'] ?? '')) !== '') {
            $ok = true;
        } elseif ($target !== null && $target['kind'] === 'bsky') {
            $_GET['vaak_feed_ref'] = $target['ref'];
            $_GET['vaak_feed_rkey'] = $short['id'];
            $_GET['vaak_feed_list'] = $short['kind'] === 'list' ? '1' : '0';
            $ok = true;
        }
    }
    if (!$ok && $isRead) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Not found';
        exit;
    }
    if ($isRead && trim((string) ($_GET['next_path'] ?? '')) === '') {
        $_GET['next_path'] = '/vaak/' . $short['kind'] . '/@' . $short['ref'] . ($short['id'] !== '' ? '/' . $short['id'] : '');
    }
}

/** Fill ?peer= / ?feed= from the hints above. Signed-in app only. */
function ap_vaak_resolve_pretty_app_hints(int $ownerUserId): void
{
    $acct = (string) ($_GET['vaak_dm_acct'] ?? '');
    $feedRef = (string) ($_GET['vaak_feed_ref'] ?? '');
    $rkey = (string) ($_GET['vaak_feed_rkey'] ?? '');
    $isList = ($_GET['vaak_feed_list'] ?? '') === '1';
    unset($_GET['vaak_dm_acct'], $_GET['vaak_feed_ref'], $_GET['vaak_feed_rkey'], $_GET['vaak_feed_list']);
    if ($acct !== '' && trim((string) ($_GET['peer'] ?? '')) === '') {
        $peer = ap_vaak_remote_profile_actor_for_acct($acct, true);
        if ($peer !== null) {
            $_GET['peer'] = $peer;
        }
    }
    if ($feedRef !== '' && $rkey !== '' && trim((string) ($_GET['feed'] ?? '')) === '') {
        $did = str_starts_with($feedRef, 'did:') ? $feedRef : ap_vaak_bsky_did_for_handle($feedRef);
        if ($did === null && function_exists('ap_bsky_resolve_handle_did')) {
            $did = ap_bsky_resolve_handle_did($feedRef, $ownerUserId);
        }
        if (is_string($did) && str_starts_with($did, 'did:')) {
            $_GET['feed'] = 'at://' . $did . '/' . ($isList ? 'app.bsky.graph.list' : 'app.bsky.feed.generator') . '/' . $rkey;
        }
    }
}

/** Address-bar path for a Bluesky custom feed or list, or null. */
function ap_vaak_pretty_feed_path(string $feed): ?string
{
    if (!preg_match('#^at://(did:[a-z]+:[A-Za-z0-9._:\-]+)/app\.bsky\.(feed\.generator|graph\.list)/([A-Za-z0-9_.~:\-]{1,128})$#', trim($feed), $m)) {
        return null;
    }
    $ref = ap_vaak_bsky_handle_for_did($m[1]) ?? $m[1];
    return '/vaak/' . ($m[2] === 'graph.list' ? 'list' : 'feed') . '/@' . $ref . '/' . $m[3];
}

/** Address-bar path for a DM thread with an ActivityPub or local peer, or null. */
function ap_vaak_pretty_dm_path(string $peer): ?string
{
    $peer = rtrim(trim($peer), '/');
    if (preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', $peer, $m)) {
        return '/vaak/dms/@' . strtolower($m[1]);
    }
    $ref = ap_vaak_remote_profile_ref_for_actor($peer);
    if ($ref === null || !str_contains($ref, '@')) {
        return null;
    }
    return '/vaak/dms/@' . $ref;
}
