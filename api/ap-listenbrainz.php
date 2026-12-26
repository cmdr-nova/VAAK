<?php
/**
 * Opt-in ListenBrainz "now playing" for local VAAK profiles.
 *
 * A user enters their ListenBrainz username in Settings > Profile. The cron
 * worker api/ap-listenbrainz-worker.php polls ListenBrainz and stores one
 * snapshot row per user in ap_listenbrainz_links. Profile pages only read that
 * row (one primary-key join); a page view never contacts ListenBrainz.
 *
 * The table comes from api/migrations/20261027_listenbrainz_links_postgres.sql
 * (applied by deploy/remote/migrate.php). Until it exists every helper here
 * returns nothing, so profiles look exactly as before.
 *
 * Markup parity: ap_listenbrainz_display() and ap_listenbrainz_profile_html()
 * are ported to rust/vaak-worker/src/listenbrainz.rs. Both sides are checked
 * against api/fixtures/listenbrainz-now-playing.json.
 *
 * Loading this file runs nothing and needs no database.
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-version.php';

const AP_LISTENBRAINZ_API = 'https://api.listenbrainz.org';
/** A playing-now snapshot older than this (seconds) is shown as "Last played". */
const AP_LISTENBRAINZ_PLAYING_FRESH = 600;
/** Longest stored track, artist, or album text (characters). */
const AP_LISTENBRAINZ_TEXT_MAX = 200;

function ap_listenbrainz_sqlite_ddl(): string
{
    return <<<'SQL'
CREATE TABLE IF NOT EXISTS ap_listenbrainz_links (
    owner_user_id INTEGER PRIMARY KEY,
    lb_username TEXT NOT NULL,
    playing_track TEXT NOT NULL DEFAULT '',
    playing_artist TEXT NOT NULL DEFAULT '',
    playing_release TEXT NOT NULL DEFAULT '',
    playing_cover TEXT NOT NULL DEFAULT '',
    last_track TEXT NOT NULL DEFAULT '',
    last_artist TEXT NOT NULL DEFAULT '',
    last_release TEXT NOT NULL DEFAULT '',
    last_cover TEXT NOT NULL DEFAULT '',
    last_listened_at INTEGER NOT NULL DEFAULT 0,
    fetched_at INTEGER NOT NULL DEFAULT 0,
    next_fetch_at INTEGER NOT NULL DEFAULT 0,
    failures INTEGER NOT NULL DEFAULT 0,
    last_error TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL;
}

/** True when ap_listenbrainz_links exists. SQLite (tests, dev) creates it on demand. */
function ap_listenbrainz_table_ready(?PDO $db = null): bool
{
    if (array_key_exists('ap_listenbrainz_table_ready', $GLOBALS) && is_bool($GLOBALS['ap_listenbrainz_table_ready'])) {
        return $GLOBALS['ap_listenbrainz_table_ready'];
    }
    $ok = false;
    try {
        $db ??= ap_db();
        if (strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite') {
            $db->exec(ap_listenbrainz_sqlite_ddl());
            $ok = true;
        } else {
            $name = $db->query("SELECT to_regclass('public.ap_listenbrainz_links')")->fetchColumn();
            $ok = is_string($name) && $name !== '';
        }
    } catch (Throwable $e) {
        $ok = false;
    }
    $GLOBALS['ap_listenbrainz_table_ready'] = $ok;
    return $ok;
}

/**
 * ListenBrainz uses MusicBrainz account names. Allow what those allow in
 * practice (letters, digits, space, . _ -), 1 to 64 characters. Returns the
 * trimmed name, '' for "turn it off", or null when the input is not valid.
 */
function ap_listenbrainz_normalize_username(string $raw): ?string
{
    $name = trim($raw);
    if ($name === '') {
        return '';
    }
    if (str_starts_with($name, '@')) {
        $name = substr($name, 1);
    }
    if (preg_match('~^https?://(?:www\.)?listenbrainz\.org/user/([^/?#]+)/?(?:[?#].*)?$~i', $name, $m)) {
        $name = rawurldecode($m[1]);
    }
    if (!preg_match('/^[\p{L}\p{N}_.\- ]{1,64}$/u', $name) || trim($name) !== $name) {
        return null;
    }
    return $name;
}

/** @return array<string,mixed>|null */
function ap_listenbrainz_link_for_user(int $userId, ?PDO $db = null): ?array
{
    if ($userId <= 0) {
        return null;
    }
    try {
        $db ??= ap_db();
        if (!ap_listenbrainz_table_ready($db)) {
            return null;
        }
        $st = $db->prepare('SELECT * FROM ap_listenbrainz_links WHERE owner_user_id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** One indexed join; profile headers call this instead of anything that fetches. */
function ap_listenbrainz_link_for_actor_key(string $actorKey, ?PDO $db = null): ?array
{
    $actorKey = strtolower(preg_replace('/[^a-z0-9_]/i', '', $actorKey) ?? '');
    if ($actorKey === '') {
        return null;
    }
    try {
        $db ??= ap_db();
        if (!ap_listenbrainz_table_ready($db)) {
            return null;
        }
        $st = $db->prepare(
            'SELECT l.* FROM ap_listenbrainz_links l
             INNER JOIN ap_users u ON u.id = l.owner_user_id
             WHERE u.actor_key = ? AND u.disabled_at IS NULL
             LIMIT 1'
        );
        $st->execute([$actorKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Save, change, or clear (empty name) the user's ListenBrainz username.
 * A new or changed name drops the old snapshot and is fetched on the next
 * worker run.
 *
 * @return array{ok:bool,error?:string,username?:string}
 */
function ap_listenbrainz_save_username(int $userId, string $raw, ?PDO $db = null): array
{
    if ($userId <= 0) {
        return ['ok' => false, 'error' => 'Sign in again to change this.'];
    }
    $name = ap_listenbrainz_normalize_username($raw);
    if ($name === null) {
        return ['ok' => false, 'error' => 'That does not look like a ListenBrainz username.'];
    }
    try {
        $db ??= ap_db();
        if (!ap_listenbrainz_table_ready($db)) {
            return ['ok' => false, 'error' => 'ListenBrainz is not set up on this server yet.'];
        }
        if ($name === '') {
            $db->prepare('DELETE FROM ap_listenbrainz_links WHERE owner_user_id = ?')->execute([$userId]);
            return ['ok' => true, 'username' => ''];
        }
        $existing = ap_listenbrainz_link_for_user($userId, $db);
        $now = gmdate('c');
        if (is_array($existing)) {
            if ((string) ($existing['lb_username'] ?? '') === $name) {
                return ['ok' => true, 'username' => $name];
            }
            $db->prepare(
                "UPDATE ap_listenbrainz_links SET lb_username = ?, playing_track = '', playing_artist = '',
                 playing_release = '', playing_cover = '', last_track = '', last_artist = '', last_release = '',
                 last_cover = '', last_listened_at = 0, fetched_at = 0, next_fetch_at = 0, failures = 0,
                 last_error = '', updated_at = ? WHERE owner_user_id = ?"
            )->execute([$name, $now, $userId]);
        } else {
            $db->prepare(
                'INSERT INTO ap_listenbrainz_links (owner_user_id, lb_username, created_at, updated_at) VALUES (?, ?, ?, ?)'
            )->execute([$userId, $name, $now, $now]);
        }
        return ['ok' => true, 'username' => $name];
    } catch (Throwable $e) {
        error_log('[listenbrainz] save failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not save your ListenBrainz username.'];
    }
}

/**
 * What a profile shows for one stored row at time $now, or null for nothing.
 * Fresh playing-now wins; otherwise the last scrobbled listen ("Last played").
 *
 * @param array<string,mixed>|null $row
 * @return array{label:string,track:string,artist:string,release:string,cover:string,url:string}|null
 */
function ap_listenbrainz_display(?array $row, int $now): ?array
{
    if (!is_array($row)) {
        return null;
    }
    $name = trim((string) ($row['lb_username'] ?? ''));
    if ($name === '') {
        return null;
    }
    $fetched = (int) ($row['fetched_at'] ?? 0);
    $prefix = '';
    $label = '';
    if (trim((string) ($row['playing_track'] ?? '')) !== '' && $fetched >= $now - AP_LISTENBRAINZ_PLAYING_FRESH) {
        $prefix = 'playing_';
        $label = 'Now playing';
    } elseif (trim((string) ($row['last_track'] ?? '')) !== '') {
        $prefix = 'last_';
        $label = 'Last played';
    } else {
        return null;
    }
    $cover = trim((string) ($row[$prefix . 'cover'] ?? ''));
    return [
        'label' => $label,
        'track' => trim((string) ($row[$prefix . 'track'] ?? '')),
        'artist' => trim((string) ($row[$prefix . 'artist'] ?? '')),
        'release' => trim((string) ($row[$prefix . 'release'] ?? '')),
        'cover' => ap_listenbrainz_cover_ok($cover) ? $cover : '',
        'url' => 'https://listenbrainz.org/user/' . rawurlencode($name) . '/',
    ];
}

function ap_listenbrainz_cover_ok(string $url): bool
{
    return preg_match('~^https://coverartarchive\.org/release/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/(?:front|[0-9]{1,20})-250(?:\.jpg)?$~', $url) === 1;
}

/**
 * Profile header block. One line, no whitespace between tags, so PHP and the
 * Rust painters can print the same bytes. '' when there is nothing to show.
 *
 * @param array<string,mixed>|null $display from ap_listenbrainz_display()
 */
function ap_listenbrainz_profile_html(?array $display): string
{
    if (!is_array($display) || trim((string) ($display['track'] ?? '')) === '') {
        return '';
    }
    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $label = (string) ($display['label'] ?? '') === 'Now playing' ? 'Now playing' : 'Last played';
    $url = (string) ($display['url'] ?? '');
    if (!str_starts_with($url, 'https://listenbrainz.org/user/')) {
        return '';
    }
    $track = (string) $display['track'];
    $artist = trim((string) ($display['artist'] ?? ''));
    $release = trim((string) ($display['release'] ?? ''));
    $cover = (string) ($display['cover'] ?? '');
    $by = $artist;
    if ($release !== '' && $release !== $track) {
        $by = $by === '' ? $release : ($by . ' · ' . $release);
    }
    $html = '<div class="profile-now-playing" data-state="' . ($label === 'Now playing' ? 'playing' : 'last') . '">'
        . '<a href="' . $e($url) . '" target="_blank" rel="noopener noreferrer" title="' . $e($label . ' on ListenBrainz') . '">';
    if ($cover !== '' && ap_listenbrainz_cover_ok($cover)) {
        $html .= '<img class="profile-now-playing-cover" src="' . $e($cover) . '" alt="" width="44" height="44" loading="lazy" decoding="async" referrerpolicy="no-referrer" onerror="this.remove()">';
    } else {
        $html .= '<span class="profile-now-playing-cover" aria-hidden="true">♪</span>';
    }
    $html .= '<span class="profile-now-playing-text">'
        . '<span class="profile-now-playing-label">' . $e($label) . '</span>'
        . '<span class="profile-now-playing-track">' . $e($track) . '</span>';
    if ($by !== '') {
        $html .= '<span class="profile-now-playing-by">' . $e($by) . '</span>';
    }
    return $html . '</span></a></div>';
}
