<?php
/**
 * Mastodon API entity builders (multi-user; token/session-bound actor).
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-link-preview.php';
require_once __DIR__ . '/ap-shadow-http.php';
require_once __DIR__ . '/ap-asks.php';
require_once __DIR__ . '/ap-normalize.php';
require_once __DIR__ . '/ap-visibility.php';

/** Drop a boost wrapper fragment so links name the original post. */
function ap_masto_strip_announce_fragment(string $value): string
{
    $value = trim($value);
    $stripped = preg_replace('/#announce-\d+$/', '', $value);
    if (!is_string($stripped) || $stripped === $value) {
        return $value;
    }
    return rtrim($stripped, '/');
}

/** True when this status is an empty boost/announce wrapper around reblog. */
function ap_masto_status_is_boost_wrapper(array $status): bool
{
    if (!is_array($status['reblog'] ?? null)) {
        return false;
    }
    $plain = trim(html_entity_decode(strip_tags((string) ($status['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $uri = (string) ($status['uri'] ?? $status['url'] ?? '');
    return $plain === '' || preg_match('/#announce-\d+$/', trim($uri)) === 1;
}

/**
 * In-memory display form of a quoted status.
 * Boost wrappers unwrap to the original post (at most four levels) so its
 * media and id are the ones the quote card and post view already have.
 * Wrapper media is carried onto an empty inner; parent media is not.
 *
 * @param array<string,mixed> $quoted
 * @return array<string,mixed>
 */
function ap_masto_quoted_display_status(array $quoted): array
{
    for ($depth = 0; $depth < 4; $depth++) {
        if (!ap_masto_status_is_boost_wrapper($quoted)) {
            break;
        }
        $reblog = $quoted['reblog'];
        if (!is_array($reblog)) {
            break;
        }
        $innerMedia = $reblog['media_attachments'] ?? null;
        $innerEmpty = !is_array($innerMedia) || $innerMedia === [];
        $outerMedia = $quoted['media_attachments'] ?? null;
        if ($innerEmpty && is_array($outerMedia) && $outerMedia !== []) {
            $reblog['media_attachments'] = $outerMedia;
        }
        $quoted = $reblog;
    }
    foreach (['uri', 'url', 'id'] as $key) {
        if (!isset($quoted[$key]) || !is_string($quoted[$key])) {
            continue;
        }
        $stripped = ap_masto_strip_announce_fragment($quoted[$key]);
        if ($stripped !== $quoted[$key]) {
            $quoted[$key] = $stripped;
        }
    }
    return $quoted;
}

/**
 * HTTPS asset identities for one attachment.
 * `url` is what we paint; `remote_url` is the original before a CDN rewrite.
 * Preview thumbnails are not identities.
 *
 * @param mixed $attachment
 * @return list<string>
 */
function ap_masto_attachment_asset_urls(mixed $attachment): array
{
    if (!is_array($attachment)) {
        return [];
    }
    $urls = [];
    foreach (['url', 'remote_url'] as $key) {
        $url = $attachment[$key] ?? null;
        if (is_string($url) && str_starts_with($url, 'https://') && !isset($urls[$url])) {
            $urls[$url] = true;
        }
    }
    return array_keys($urls);
}

/** Remove quoted-asset copies from a parent's flattened media list. */
function ap_masto_outer_media_without_quote_duplicates(array $status): array
{
    $outer = is_array($status['media_attachments'] ?? null) ? $status['media_attachments'] : [];
    $envelope = is_array($status['quote'] ?? null) ? $status['quote'] : null;
    if ($envelope === null || !is_array($envelope['quoted_status'] ?? null)) {
        return $outer;
    }
    $quoted = ap_masto_quoted_display_status($envelope['quoted_status']);
    $media = is_array($quoted['media_attachments'] ?? null) ? $quoted['media_attachments'] : [];
    $quotedUrls = [];
    foreach ($media as $attachment) {
        foreach (ap_masto_attachment_asset_urls($attachment) as $url) {
            $quotedUrls[$url] = true;
        }
    }
    return array_values(array_filter($outer, static function ($attachment) use ($quotedUrls): bool {
        $ids = ap_masto_attachment_asset_urls($attachment);
        if ($ids === []) {
            return true;
        }
        foreach ($ids as $url) {
            if (isset($quotedUrls[$url])) {
                return false;
            }
        }
        return true;
    }));
}

/**
 * A loaded quoted status owns its attachment list, even when that list is empty.
 * Summary stubs do not: ingestion used to flatten the quoted file onto the parent.
 */
function ap_masto_quoted_media_is_authoritative(array $quoted): bool
{
    if (($quoted['source'] ?? '') === 'quote-summary') {
        return false;
    }
    return array_key_exists('media_attachments', $quoted);
}

/**
 * Put flattened quoted attachments back on the quote and drop those copies
 * from the parent. A resolved quote with its own attachment list is left
 * alone except for exact url/remote_url duplicates.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_masto_rehome_flattened_quote_media(array $status): array
{
    $quote = is_array($status['quote'] ?? null) ? $status['quote'] : null;
    if ($quote === null && is_array($status['vaak_quote_preview'] ?? null)) {
        $quote = ['state' => 'accepted', 'quoted_status' => null];
    }
    if ($quote === null) {
        return $status;
    }
    $quoted = is_array($quote['quoted_status'] ?? null) ? $quote['quoted_status'] : null;
    if (is_array($quoted)) {
        $quoted = ap_masto_quoted_display_status($quoted);
    }
    $childUrls = [];
    if (is_array($quoted)) {
        $childMedia = is_array($quoted['media_attachments'] ?? null) ? $quoted['media_attachments'] : [];
        foreach ($childMedia as $attachment) {
            foreach (ap_masto_attachment_asset_urls($attachment) as $url) {
                $childUrls[$url] = true;
            }
        }
    }
    $parent = is_array($status['media_attachments'] ?? null) ? $status['media_attachments'] : [];
    // A loaded status owns its attachment list, including an empty one.
    // Only a summary stub, or a quote that has not resolved to a status at
    // all, may take files that ingestion flattened onto the parent.
    $summary = is_array($quoted) && ($quoted['source'] ?? '') === 'quote-summary';
    $missing = !is_array($quoted);
    $loaded = is_array($quoted) && ap_masto_quoted_media_is_authoritative($quoted);
    if (!$loaded && ($summary || $missing) && $childUrls === [] && $parent !== []) {
        if (!is_array($quoted)) {
            $preview = is_array($status['vaak_quote_preview'] ?? null) ? $status['vaak_quote_preview'] : [];
            $text = trim((string) ($preview['text'] ?? ''));
            $acct = ltrim(trim((string) ($preview['acct'] ?? '')), '@');
            $url = trim((string) ($preview['url'] ?? ($status['quote_url'] ?? '')));
            $display = trim((string) ($preview['display_name'] ?? $preview['display'] ?? ''));
            if ($display === '') {
                $display = $acct !== '' ? $acct : 'Quoted post';
            }
            $quoted = [
                'source' => 'quote-summary',
                'id' => $url !== '' ? $url : 'quote:summary',
                'uri' => $url,
                'url' => $url,
                'content' => $text,
                'account' => [
                    'acct' => $acct,
                    'display_name' => $display,
                    'url' => $url,
                ],
                'media_attachments' => $parent,
                'sensitive' => !empty($preview['sensitive']),
                'spoiler_text' => trim((string) ($preview['spoiler_text'] ?? '')),
            ];
        } else {
            $quoted['media_attachments'] = $parent;
            $quoted['source'] = 'quote-summary';
        }
        $quote['state'] = 'accepted';
        $quote['quoted_status'] = $quoted;
        if (!isset($quote['quoted_status_id']) || $quote['quoted_status_id'] === null || $quote['quoted_status_id'] === '') {
            $quote['quoted_status_id'] = (string) ($quoted['id'] ?? '');
        }
    } elseif (is_array($quoted)) {
        $quote['quoted_status'] = $quoted;
    }
    $status['quote'] = $quote;
    $status['media_attachments'] = ap_masto_outer_media_without_quote_duplicates($status);
    return $status;
}

/**
 * Mastodon account id for the token/session-bound local user.
 * cmdr_nova stays stable as "1"; other locals use ap_users.id.
 * Unbound session → '' (never invent cmdr / "1").
 */
function ap_masto_session_account_id(): string
{
    $vaakKey = strtolower(trim((string) ($GLOBALS['vaak_actor_key'] ?? '')));
    $uid = (int) ($GLOBALS['vaak_owner_id'] ?? $GLOBALS['vaak_user']['id'] ?? 0);
    if ($vaakKey === 'cmdr_nova') {
        return '1';
    }
    if ($vaakKey !== '' && preg_match('/^[a-z0-9_]+$/', $vaakKey)) {
        if ($uid < 1 && function_exists('ap_db_owner_user_id_for_actor')) {
            $actorId = rtrim((string) ($GLOBALS['vaak_actor_id'] ?? ('https://mkultra.monster/users/' . $vaakKey)), '/');
            $uid = ap_db_owner_user_id_for_actor($actorId);
        }
        return $uid > 0 ? (string) $uid : '';
    }
    // No actor key bound — do not pretend we are cmdr_nova.
    return $uid > 0 ? (string) $uid : '';
}

/**
 * Actor IRI for the authenticated Ice Cubes / VAAK session.
 * Unbound → '' (never invent cmdr_nova).
 */
function ap_masto_session_actor_id(): string
{
    if (!empty($GLOBALS['vaak_trend_selected_mapper_cache_only'])) return '';
    // Prefer OAuth/token-bound globals first so poll/etc. never leak across users
    // when ap_request_actor still points at a different inbox actor.
    $g = rtrim((string) ($GLOBALS['vaak_actor_id'] ?? ''), '/');
    if ($g !== '' && str_starts_with($g, 'https://')) {
        return $g;
    }
    $key = strtolower(trim((string) ($GLOBALS['vaak_actor_key'] ?? '')));
    if ($key !== '' && preg_match('/^[a-z0-9_]+$/', $key)) {
        return 'https://mkultra.monster/users/' . $key;
    }
    if (!empty($GLOBALS['vaak_user']['actor_id'])) {
        $u = rtrim((string) $GLOBALS['vaak_user']['actor_id'], '/');
        if ($u !== '' && str_starts_with($u, 'https://')) {
            return $u;
        }
    }
    // No bound VAAK/OAuth actor — never invent cmdr_nova (hijack risk).
    return '';
}

/** True for https://mkultra.monster/users/{localKey}. */
function ap_masto_is_local_actor_url(string $actorId): bool
{
    return (bool) preg_match(
        '#^https://mkultra\.monster/users/[A-Za-z0-9_]+$#',
        rtrim(trim($actorId), '/')
    );
}

/**
 * Mastodon API acct for a local account: the bare username.
 * Remote accounts stay user@domain. Null leaves the caller's acct alone
 * (placeholders, Bluesky handles, and web @user@host rendering).
 */
function ap_masto_local_api_acct(string $username, string $host, string $actorId): ?string
{
    $username = ltrim(trim($username), '@');
    if (str_contains($username, '@')) {
        $username = explode('@', $username, 2)[0];
    }
    $username = trim($username);
    $host = strtolower(trim($host));
    $actorId = rtrim(trim($actorId), '/');
    $localHost = in_array($host, ['mkultra.monster', 'www.mkultra.monster', 'vaak.monster', 'www.vaak.monster'], true);
    $localUrl = (bool) preg_match(
        '#^https://(?:www\.)?(?:mkultra|vaak)\.monster/users/[A-Za-z0-9_]+(?:/|$)#',
        $actorId
    );
    if (!$localHost && !$localUrl) {
        return null;
    }
    // Path snowflakes and "user" stay off the acct field. Do not invent a
    // handle from the actor URL.
    if ($username === '' || $username === 'user') {
        return null;
    }
    if (str_starts_with(strtolower($username), 'did:') || preg_match('/^did%3a/i', $username) === 1) {
        return null;
    }
    if (preg_match('/^\d{6,}$/', $username) === 1) {
        return null;
    }
    return $username;
}

/**
 * If $url is a local note, return its actor IRI; else null.
 * e.g. .../users/test_account/notes/abc → .../users/test_account
 */
function ap_masto_local_note_actor_id(string $url): ?string
{
    if (preg_match('#^(https://mkultra\.monster/users/[A-Za-z0-9_]+)/notes/#', rtrim(trim($url), '/'), $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Resolve a local ap_users row from a Mastodon account id ("1" = cmdr_nova).
 *
 * @return array<string,mixed>|null
 */
function ap_masto_local_user_by_account_id(string $accountId): ?array
{
    $accountId = trim($accountId);
    if ($accountId === '' || !ctype_digit($accountId)) {
        return null;
    }
    try {
        if ($accountId === '1') {
            $st = ap_db()->prepare(
                "SELECT * FROM ap_users WHERE actor_key = 'cmdr_nova' AND disabled_at IS NULL LIMIT 1"
            );
            $st->execute();
            $row = $st->fetch();
            return is_array($row) ? $row : null;
        }
        $st = ap_db()->prepare(
            'SELECT * FROM ap_users WHERE id = ? AND disabled_at IS NULL LIMIT 1'
        );
        $st->execute([(int) $accountId]);
        $row = $st->fetch();
        if (is_array($row)) {
            return $row;
        }
        // Older Ice Cubes sessions retain the CRC-style account id that was
        // issued before local users received their ap_users id. Resolve the
        // persisted account-id → actor mapping directly. Do not call
        // ap_masto_actor_id_from_account_id() here: that reverse resolver
        // intentionally calls this helper first, so doing so would recurse
        // until PHP exhausts its memory during timeline requests.
        $map = ap_db()->prepare('SELECT actor_id FROM masto_account_actors WHERE account_id = ? LIMIT 1');
        $map->execute([$accountId]);
        $mappedActor = $map->fetchColumn();
        if (is_string($mappedActor)
            && preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', rtrim($mappedActor, '/'), $m)) {
            $st = ap_db()->prepare(
                'SELECT * FROM ap_users WHERE lower(actor_key) = ? AND disabled_at IS NULL LIMIT 1'
            );
            $st->execute([strtolower($m[1])]);
            $mapped = $st->fetch();
            return is_array($mapped) ? $mapped : null;
        }
        return null;
    } catch (Throwable $e) {
        return null;
    }
}


/**
 * statuses_count for a local account entity. Every Mastodon API account
 * payload (timelines, notifications, verify_credentials) asked Postgres
 * again: a COUNT over outbox_notes for cmdr_nova (~19 ms, 1.1M calls) and
 * 200 full outbox rows for everyone else (~11 ms, 1.3M calls). Kept per
 * request and in Redis for 60 s, so a new post shows up in the count within
 * a minute.
 */
function ap_masto_local_statuses_count(string $actorKey): int
{
    static $memo = [];
    $actorKey = strtolower(trim($actorKey));
    if (isset($memo[$actorKey])) {
        return $memo[$actorKey];
    }
    $cacheKey = 'vaak:masto:statuses_count:v2:' . sha1($actorKey);
    if (function_exists('ap_redis_json_get')) {
        $hit = ap_redis_json_get($cacheKey);
        if (is_array($hit) && isset($hit['n']) && is_int($hit['n'])) {
            return $memo[$actorKey] = $hit['n'];
        }
    }
    if ($actorKey === 'cmdr_nova') {
        $n = ap_public_post_count();
    } elseif (function_exists('ap_outbox_count_for_actor')) {
        // Real public post count, same as the profile badge. It used to stop
        // at 200 for every account except cmdr_nova.
        $n = ap_outbox_count_for_actor($actorKey);
    } else {
        $n = function_exists('ap_outbox_list') ? count(ap_outbox_list(200, $actorKey)) : 0;
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($cacheKey, ['n' => $n], 60);
    }
    return $memo[$actorKey] = $n;
}

function ap_masto_account(): array
{
    // Require a bound session/token actor — never default the whole account to cmdr_nova.
    $vaakKey = strtolower(trim((string) ($GLOBALS['vaak_actor_key'] ?? '')));
    if ($vaakKey === '' || !preg_match('/^[a-z0-9_]+$/', $vaakKey)) {
        $vaakKey = '';
        if (!empty($GLOBALS['vaak_user']['actor_key'])) {
            $vaakKey = strtolower(trim((string) $GLOBALS['vaak_user']['actor_key']));
        }
    }
    if ($vaakKey === '' || !preg_match('/^[a-z0-9_]+$/', $vaakKey)) {
        // Last resort for legacy callers with no bind: empty shell (API auth should have bound).
        $actorKey = '';
        $actorId = function_exists('ap_masto_session_actor_id') ? ap_masto_session_actor_id() : '';
        $accountId = function_exists('ap_masto_session_account_id') ? ap_masto_session_account_id() : '';
        $username = '';
        if ($actorId === '' || $accountId === '') {
            return [
                'id' => '',
                'username' => '',
                'acct' => '',
                'display_name' => '',
                'locked' => false,
                'bot' => false,
                'discoverable' => false,
                'group' => false,
                'created_at' => gmdate('Y-m-d\\TH:i:s.000\\Z'),
                'note' => '',
                'url' => '',
                'avatar' => 'https://mkultra.monster/img/avatar/local-default.webp',
                'avatar_static' => 'https://mkultra.monster/img/avatar/local-default.webp',
                'header' => 'https://mkultra.monster/img/gifs/waves.gif',
                'header_static' => 'https://mkultra.monster/img/gifs/waves.gif',
                'followers_count' => 0,
                'following_count' => 0,
                'statuses_count' => 0,
                'last_status_at' => null,
                'emojis' => [],
                'fields' => [],
            ];
        }
        if (preg_match('#/users/([A-Za-z0-9_]+)$#', $actorId, $m)) {
            $actorKey = strtolower($m[1]);
            $username = $actorKey;
            $vaakKey = $actorKey;
        }
    }
    $actorKey = $vaakKey;
    $actorId = rtrim((string) ($GLOBALS['vaak_actor_id'] ?? ('https://mkultra.monster/users/' . $actorKey)), '/');
    $username = (string) ($GLOBALS['vaak_user']['username'] ?? $actorKey);
    if ($actorKey === 'cmdr_nova') {
        $accountId = '1';
    } else {
        $uid = (int) ($GLOBALS['vaak_owner_id'] ?? $GLOBALS['vaak_user']['id'] ?? 0);
        if ($uid < 1 && function_exists('ap_db_owner_user_id_for_actor')) {
            $uid = ap_db_owner_user_id_for_actor($actorId);
        }
        // Stable id from DB only — never fall through to cmdr "1".
        $accountId = $uid > 0 ? (string) $uid : '';
    }

    $p = ap_profile_get($actorKey);
    $followers = count(ap_followers_list($actorId));
    $following = count(ap_following_list($actorId));
    $statuses = ap_masto_local_statuses_count($actorKey);
    $note = (string) ($p['summary'] ?? '');
    $avatar = function_exists('ap_local_avatar_url')
        ? ap_local_avatar_url($p['icon_url'] ?? null)
        : ((string) ($p['icon_url'] ?? '') ?: 'https://mkultra.monster/img/avatar/local-default.webp');
    if (function_exists('ap_masto_https_media_url')) {
        $avatar = ap_masto_https_media_url($avatar, 'https://mkultra.monster/img/avatar/local-default.webp')
            ?? 'https://mkultra.monster/img/avatar/local-default.webp';
        $header = ap_masto_https_media_url($p['image_url'] ?? null, 'https://mkultra.monster/img/gifs/waves.gif')
            ?? 'https://mkultra.monster/img/gifs/waves.gif';
    } else {
        $header = $p['image_url'] ?: 'https://mkultra.monster/img/gifs/waves.gif';
    }
    $created = '2018-01-01T00:00:00.000Z';
    if (!empty($GLOBALS['vaak_user']['created_at']) && is_string($GLOBALS['vaak_user']['created_at'])) {
        try {
            $created = (new DateTimeImmutable((string) $GLOBALS['vaak_user']['created_at']))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\\TH:i:s.000\\Z');
        } catch (Throwable $e) {
            // keep default
        }
    }
    $fields = function_exists('ap_profile_masto_fields') ? ap_profile_masto_fields(false, $actorKey) : [];
    $sourceFields = function_exists('ap_profile_masto_fields') ? ap_profile_masto_fields(true, $actorKey) : [];
    $displayName = function_exists('ap_profile_display_name')
        ? ap_profile_display_name($actorKey, true)
        : ((string) ($p['name'] ?? '') ?: $username);
    $profileUrl = 'https://vaak.monster/users/' . rawurlencode($actorKey);
    return [
        'id' => $accountId,
        'username' => $username,
        'acct' => $username,
        'display_name' => $displayName,
        'locked' => !empty($p['manually_approves']),
        'bot' => !empty($p['automated']),
        'discoverable' => !empty($p['discoverable']),
        'indexable' => array_key_exists('indexable', $p) ? !empty($p['indexable']) : true,
        'group' => false,
        'created_at' => $created,
        'note' => $note,
        // Keep the ActivityPub actor IRI in `uri`, but point Mastodon's
        // human-facing “View on instance” link at the canonical VAAK profile.
        'url' => $profileUrl,
        'uri' => $actorId,
        'avatar' => $avatar,
        'avatar_static' => $avatar,
        'header' => $header,
        'header_static' => $header,
        'followers_count' => $followers,
        'following_count' => $following,
        'statuses_count' => $statuses,
        'last_status_at' => null,
        'emojis' => [],
        'fields' => $fields,
        'source' => [
            'privacy' => 'public',
            'sensitive' => false,
            'language' => 'en',
            'note' => strip_tags($note),
            'fields' => $sourceFields,
        ],
    ];
}

/**
 * Mastodon account entity for any local ap_users row (search / lookups).
 *
 * @param array<string,mixed> $user
 * @return array<string,mixed>
 */
function ap_masto_account_from_user(array $user): array
{
    $actorKey = strtolower(trim((string) ($user['actor_key'] ?? $user['username'] ?? '')));
    if ($actorKey === '') {
        return ap_masto_account();
    }
    $actorId = rtrim((string) ($user['actor_id'] ?? ('https://mkultra.monster/users/' . $actorKey)), '/');
    $username = (string) ($user['username'] ?? $actorKey);
    $uid = (int) ($user['id'] ?? 0);
    $accountId = ($actorKey === 'cmdr_nova') ? '1' : ($uid > 0 ? (string) $uid : '1');
    $p = ap_profile_get($actorKey);
    $note = (string) ($p['summary'] ?? '');
    $avatar = function_exists('ap_local_avatar_url')
        ? ap_local_avatar_url($p['icon_url'] ?? null)
        : ((string) ($p['icon_url'] ?? '') ?: 'https://mkultra.monster/img/avatar/local-default.webp');
    if (function_exists('ap_masto_https_media_url')) {
        $avatar = ap_masto_https_media_url($avatar, 'https://mkultra.monster/img/avatar/local-default.webp')
            ?? 'https://mkultra.monster/img/avatar/local-default.webp';
        $header = ap_masto_https_media_url($p['image_url'] ?? null, 'https://mkultra.monster/img/gifs/waves.gif')
            ?? 'https://mkultra.monster/img/gifs/waves.gif';
    } else {
        $header = $p['image_url'] ?: 'https://mkultra.monster/img/gifs/waves.gif';
    }
    $displayName = function_exists('ap_profile_display_name')
        ? ap_profile_display_name($actorKey, true)
        : ((string) ($p['name'] ?? '') ?: $username);
    $fields = function_exists('ap_profile_masto_fields') ? ap_profile_masto_fields(false, $actorKey) : [];
    $profileUrl = 'https://vaak.monster/users/' . rawurlencode($actorKey);
    return [
        'id' => $accountId,
        'username' => $username,
        'acct' => $username,
        'display_name' => $displayName,
        'locked' => !empty($p['manually_approves']),
        'bot' => !empty($p['automated']),
        'discoverable' => !empty($p['discoverable']),
        'indexable' => array_key_exists('indexable', $p) ? !empty($p['indexable']) : true,
        'group' => false,
        'created_at' => '2018-01-01T00:00:00.000Z',
        'note' => $note,
        'url' => $profileUrl,
        'uri' => $actorId,
        'avatar' => $avatar,
        'avatar_static' => $avatar,
        'header' => $header,
        'header_static' => $header,
        'followers_count' => count(ap_followers_list($actorId)),
        'following_count' => count(ap_following_list($actorId)),
        'statuses_count' => ap_masto_local_statuses_count($actorKey),
        'last_status_at' => null,
        'emojis' => [],
        'fields' => $fields,
    ];
}

/**
 * Time-ordered public status ids so Ice Cubes (which assumes Mastodon snowflake
 * ordering) does not pin tiny local ids above newer federated posts.
 * type: 0=local, 1=event, 2=mention-status, 3=dm, 4=reblog-wrapper,
 *       5=notif(mention-row), 6=notif(follow), 7=notif(poll),
 *       8=announce_inner (boosted Note with no local Create row)
 *
 * v2 (2026-08): sec * 1e9 + type * 1e8 + dbId (full id up to 1e8-1).
 * Fixes home/federated taps opening the wrong post — v1 used dbId%10000 and
 * PDO/SQLite string binds broke modulo disambiguation, so event 15519 decoded
 * as 5519.
 */
function ap_masto_snowflake_id(string $iso, int $dbId, int $type = 0): string
{
    $t = strtotime($iso);
    if ($t === false) {
        $t = time();
    }
    // Keep within signed 64-bit: sec(~2e9) * 1e9 = ~2e18
    return (string) (((int) $t) * 1000000000 + (($type % 10) * 100000000) + ($dbId % 100000000));
}

/**
 * Stable snowflake for an Announce's inner Note when no Create event exists.
 * db slot = crc32(object_id) % 1e8; type 8 so it never collides with real events.
 */
function ap_masto_announce_inner_synth_id(string $createdAt, string $objectId): string
{
    $objectId = rtrim($objectId, '/');
    return ap_masto_snowflake_id(
        $createdAt !== '' ? $createdAt : gmdate('c'),
        abs(crc32($objectId)) % 100000000,
        8
    );
}

/**
 * @return array{type:string,db_id:int,ver?:int,ms?:int,sec?:int}|null
 */
function ap_masto_parse_public_status_id(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    // Legacy namespaces (pre-snowflake)
    if ($id < 2000000) {
        return ['type' => 'local', 'db_id' => $id, 'ver' => 0];
    }
    if ($id < 3000000) {
        return ['type' => 'mention', 'db_id' => $id - 2000000, 'ver' => 0];
    }
    if ($id < 4000000) {
        return ['type' => 'event', 'db_id' => $id - 3000000, 'ver' => 0];
    }
    if ($id < 5000000) {
        return ['type' => 'dm', 'db_id' => $id - 4000000, 'ver' => 0];
    }

    $typeMap = static function (int $typeNum): string {
        return match ($typeNum) {
            1 => 'event',
            2 => 'mention',
            3 => 'dm',
            4 => 'reblog',
            8 => 'announce_inner',
            default => 'local',
        };
    };

    // v2 snowflake: sec * 1e9 + …  (≥ 1e18 for dates from ~2001)
    if ($id >= 1000000000000000000) {
        $dbId = $id % 100000000;
        $typeNum = (int) floor(($id % 1000000000) / 100000000);
        $sec = (int) floor($id / 1000000000);
        return [
            'type' => $typeMap($typeNum),
            'db_id' => $dbId,
            'ver' => 2,
            'sec' => $sec,
        ];
    }

    // v1 snowflake: ms * 1e5 + type * 1e4 + dbId%1e4 (collision-prone; kept for cached client ids)
    $dbId = $id % 10000;
    $typeNum = (int) floor(($id % 100000) / 10000);
    $ms = (int) floor($id / 100000);
    return [
        'type' => $typeMap($typeNum),
        'db_id' => $dbId,
        'ver' => 1,
        'ms' => $ms,
    ];
}

/**
 * Resolve a truncated (v1) db id against a table using timestamp proximity.
 * Inlines integers — PDO SQLite binds parameters as strings, which breaks
 * `id % N = ?` comparisons (only `id = ?` matched, causing wrong-post opens).
 *
 * @param 'events'|'mentions'|'direct_messages' $table
 */
function ap_masto_disambiguate_mod_id(
    string $table,
    int $dbMod,
    int $timeMs,
    string $timeCol = 'created_at',
    bool $requireDeletedNull = false,
    int $mod = 10000
): ?int {
    $allowed = ['events' => true, 'mentions' => true, 'direct_messages' => true];
    if (!isset($allowed[$table])) {
        return null;
    }
    $dbMod = (int) $dbMod;
    $mod = max(1, (int) $mod);
    $extra = $requireDeletedNull ? ' AND deleted_at IS NULL' : '';
    // phpcs:ignore — table/column whitelisted above; ids inlined as ints
    $sql = "SELECT id, {$timeCol} AS ts FROM {$table}
            WHERE (id = {$dbMod} OR (id % {$mod}) = {$dbMod}){$extra}
            ORDER BY id DESC LIMIT 40";
    try {
        $rows = ap_db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
    $best = null;
    $bestDelta = PHP_INT_MAX;
    foreach ($rows as $row) {
        $t = strtotime((string) ($row['ts'] ?? ''));
        if ($t === false) {
            continue;
        }
        $delta = abs(((int) $t * 1000) - $timeMs);
        if ($delta < $bestDelta) {
            $bestDelta = $delta;
            $best = (int) $row['id'];
        }
    }
    return $best;
}

/** Fill favourited/bookmarked/reblogged from local masto_* tables (status id + object URL). */
function ap_masto_apply_interaction_flags(array $status): array
{
    if (!empty($GLOBALS['vaak_trend_selected_mapper_cache_only'])) return ap_masto_trend_status_world_metadata($status);
    $id = (string) ($status['id'] ?? '');
    $objectId = (string) ($status['uri'] ?? $status['url'] ?? '');
    if ($id !== '' || $objectId !== '') {
        $status['favourited'] = ap_masto_status_is_favourited($id, null, $objectId !== '' ? $objectId : null);
        $status['bookmarked'] = ap_masto_status_is_bookmarked($id, null, $objectId !== '' ? $objectId : null);
        $status['reblogged'] = $id !== '' && ap_masto_status_is_reblogged($id);
    }
    if (isset($status['reblog']) && is_array($status['reblog'])) {
        $status['reblog'] = ap_masto_apply_interaction_flags($status['reblog']);
    }
    return $status;
}

/**
 * @param array<string,mixed> $row
 * @param bool $attachQuote When false, skip nested Status.quote (used while embedding a quote target)
 */
/**
 * Local actor key from a mkultra note/actor URL, or null.
 */
function ap_masto_local_actor_key_from_url(?string $url): ?string
{
    $url = rtrim((string) $url, '/');
    if ($url !== '' && preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)(?:/|$)#', $url, $m)) {
        return strtolower($m[1]);
    }
    return null;
}

/**
 * Account entity for a local actor URL (does not use the VAAK session identity).
 *
 * @return array<string,mixed>
 */
function ap_masto_account_for_local_url(?string $url): array
{
    $key = ap_masto_local_actor_key_from_url($url);
    if ($key === null) {
        return ap_masto_account();
    }
    try {
        $st = ap_db()->prepare(
            'SELECT * FROM ap_users WHERE lower(actor_key) = lower(?) AND disabled_at IS NULL LIMIT 1'
        );
        $st->execute([$key]);
        $user = $st->fetch();
        if (is_array($user) && function_exists('ap_masto_account_from_user')) {
            return ap_masto_account_from_user($user);
        }
    } catch (Throwable $e) {
        // fall through
    }
    // Profile-only local (no ap_users row) — build a minimal account without clobbering session
    $prevKey = $GLOBALS['vaak_actor_key'] ?? null;
    $prevId = $GLOBALS['vaak_actor_id'] ?? null;
    $prevUser = $GLOBALS['vaak_user'] ?? null;
    $GLOBALS['vaak_actor_key'] = $key;
    $GLOBALS['vaak_actor_id'] = 'https://mkultra.monster/users/' . $key;
    unset($GLOBALS['vaak_user']);
    try {
        return ap_masto_account();
    } finally {
        if ($prevKey !== null) {
            $GLOBALS['vaak_actor_key'] = $prevKey;
        } else {
            unset($GLOBALS['vaak_actor_key']);
        }
        if ($prevId !== null) {
            $GLOBALS['vaak_actor_id'] = $prevId;
        } else {
            unset($GLOBALS['vaak_actor_id']);
        }
        if ($prevUser !== null) {
            $GLOBALS['vaak_user'] = $prevUser;
        }
    }
}

function ap_masto_status_from_row(array $row, bool $attachQuote = true, bool $allowQuoteFetch = false): array
{
    // Author must come from the note URL — never the logged-in VAAK session
    $noteIdForAcct = (string) ($row['note_id'] ?? '');
    $account = $noteIdForAcct !== ''
        ? ap_masto_account_for_local_url($noteIdForAcct)
        : ap_masto_account();
    $text = (string) ($row['content_text'] ?? '');
    // Placeholder used when quote/media/poll-only posts have no commentary
    if ($text === '(quote)' || $text === '(media)' || $text === '(poll)') {
        $text = '';
    }
    $html = $text !== ''
        ? (function_exists('ap_plain_text_to_html')
            ? ap_plain_text_to_html($text)
            : '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>')
        : '';
    // Prefer live outbox HTML when present
    $noteId = (string) ($row['note_id'] ?? '');
    $quoteObjectUrl = null;
    $quoteAuthorized = false;
    if ($noteId !== '') {
        $st = ap_db()->prepare('SELECT content, raw_create_json FROM outbox_notes WHERE id = ?');
        $st->execute([$noteId]);
        $ob = $st->fetch();
        if (is_array($ob)) {
            if (!empty($ob['content']) && trim(strip_tags((string) $ob['content'])) !== '') {
                $html = (string) $ob['content'];
                // Drop legacy </p><br><p> spacers — they double-gap in Ice Cubes/Mastodon.
                if (function_exists('ap_normalize_status_html')) {
                    $html = ap_normalize_status_html($html);
                }
            } elseif ($text === '') {
                $html = '';
            }
            if ($attachQuote) {
                $quoteObjectUrl = ap_masto_quote_url_from_create_json(
                    isset($ob['raw_create_json']) ? (string) $ob['raw_create_json'] : null
                );
                $rawCreate = json_decode((string) ($ob['raw_create_json'] ?? ''), true);
                $quoteNote = is_array($rawCreate) && is_array($rawCreate['object'] ?? null)
                    ? $rawCreate['object'] : [];
                $quoteActor = rtrim((string) ($quoteNote['attributedTo'] ?? ''), '/');
                $quoteAuthorized = !empty($quoteNote['quoteAuthorization'])
                    || ($quoteActor !== '' && $quoteObjectUrl !== null
                        && str_starts_with(rtrim($quoteObjectUrl, '/') . '/', $quoteActor . '/notes/'));
                // Bluesky quotes never use FEP-044f stamps.
                if (!$quoteAuthorized && $quoteObjectUrl !== null && function_exists('ap_quote_target_is_bluesky')
                    && ap_quote_target_is_bluesky($quoteObjectUrl)) {
                    $quoteAuthorized = true;
                }
                // Remotes with canQuote automaticApproval:Public — show as accepted
                // even if Accept stamp was missed (common when QuoteRequest was dropped).
                if (!$quoteAuthorized && $quoteObjectUrl !== null && function_exists('ap_quote_target_allows_automatic')
                    && ap_quote_target_allows_automatic($quoteObjectUrl)) {
                    $quoteAuthorized = true;
                }
                // Authorized-fetch walls can block QuoteRequest entirely; if we already
                // have the quoted post locally, don't leave the UI stuck on "pending".
                if (!$quoteAuthorized && $quoteObjectUrl !== null && function_exists('ap_quote_target_locally_known')
                    && ap_quote_target_locally_known($quoteObjectUrl)) {
                    $quoteAuthorized = true;
                }
            }
        }
    }
    $published = (string) ($row['published'] ?? gmdate('c'));
    try {
        $dt = new DateTimeImmutable($published);
        $published = $dt->format('Y-m-d\TH:i:s.000\Z');
    } catch (Throwable $e) {
        $published = gmdate('Y-m-d\TH:i:s.000\Z');
    }
    $localId = (int) ($row['local_id'] ?? 0);
    $id = ap_masto_snowflake_id($published, $localId, 0);
    $url = $noteId !== '' ? $noteId : ap_masto_session_actor_id();
    $replyPublicId = null;
    $replyAccountId = null;
    $replyParentActor = null;
    $outboxInReplyTo = null;
    if (isset($row['in_reply_to_local_id']) && $row['in_reply_to_local_id'] !== null) {
        $parent = ap_masto_status_by_local_id((int) $row['in_reply_to_local_id']);
        if ($parent) {
            $replyPublicId = ap_masto_snowflake_id((string) ($parent['published'] ?? $published), (int) $parent['local_id'], 0);
            $parentNote = (string) ($parent['note_id'] ?? '');
            $parentAcct = $parentNote !== '' ? ap_masto_account_for_local_url($parentNote) : ap_masto_account();
            $replyAccountId = (string) ($parentAcct['id'] ?? '1');
            $replyParentActor = rtrim((string) ($parentAcct['url'] ?? $parentAcct['uri'] ?? 'https://mkultra.monster/users/cmdr_nova'), '/');
        }
    }
    // Remote reply parent: resolve from outbox_notes.in_reply_to when local parent missing
    if ($replyPublicId === null && $noteId !== '') {
        try {
            $stIr = ap_db()->prepare('SELECT in_reply_to FROM outbox_notes WHERE id = ?');
            $stIr->execute([$noteId]);
            $irRow = $stIr->fetch();
            $outboxInReplyTo = is_array($irRow) ? rtrim((string) ($irRow['in_reply_to'] ?? ''), '/') : '';
            if ($outboxInReplyTo !== '' && str_starts_with($outboxInReplyTo, 'https://')) {
                // Prefer event/mention snowflake if we already know the parent object
                $parentStatus = function_exists('ap_masto_lookup_status_by_object_url')
                    ? ap_masto_lookup_status_by_object_url($outboxInReplyTo, 0, false)
                    : null;
                if (is_array($parentStatus) && !empty($parentStatus['id'])) {
                    $replyPublicId = (string) $parentStatus['id'];
                    if (!empty($parentStatus['account']['id'])) {
                        $replyAccountId = (string) $parentStatus['account']['id'];
                    }
                    if (!empty($parentStatus['account']['url'])) {
                        $replyParentActor = rtrim((string) $parentStatus['account']['url'], '/');
                    }
                }
                if ($replyParentActor === null) {
                    $replyParentActor = ap_masto_actor_url_from_object_url($outboxInReplyTo);
                }
                if ($replyAccountId === null && is_string($replyParentActor) && $replyParentActor !== '') {
                    $replyAccountId = ap_masto_remote_account_id($replyParentActor);
                    ap_masto_account_actor_remember($replyAccountId, $replyParentActor);
                }
                // Synthetic fallback id so Ice Cubes still threads the reply UI
                if ($replyPublicId === null) {
                    $replyPublicId = (string) (900000000 + (abs(crc32($outboxInReplyTo)) % 99999999));
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }
    $status = [
        'id' => $id,
        'created_at' => $published,
        'in_reply_to_id' => $replyPublicId,
        'in_reply_to_account_id' => $replyAccountId,
        'sensitive' => !empty($row['sensitive']),
        'spoiler_text' => (string) ($row['spoiler_text'] ?? ''),
        // Mastodon clients do not define a local-only enum. Keep VAAK's
        // internal value in web/local data, but expose it as unlisted through
        // the compatibility API rather than returning an invalid enum.
        'visibility' => function_exists('ap_masto_api_visibility')
            ? ap_masto_api_visibility($row['visibility'] ?? 'public')
            : ((($row['visibility'] ?? 'public') === 'local') ? 'unlisted' : (string) ($row['visibility'] ?? 'public')),
        'language' => 'en',
        'uri' => $url,
        'url' => $url,
        'replies_count' => 0,
        'reblogs_count' => 0,
        'favourites_count' => 0,
        'quotes_count' => 0,
        'edited_at' => !empty($row['edited_at'])
            ? ap_masto_format_time((string) $row['edited_at'])
            : null,
        'favourited' => false,
        'reblogged' => false,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => ap_masto_status_is_pinned($localId),
        'content' => $html !== '' ? $html : '<p></p>',
        'reblog' => null,
        'application' => ['name' => 'mkultra.monster', 'website' => 'https://mkultra.monster'],
        'account' => $account,
        'media_attachments' => ap_masto_status_media_attachments((int) ($row['local_id'] ?? 0)),
        'mentions' => [],
        'tags' => [],
        'emojis' => [],
        'card' => null,
        'poll' => ap_masto_poll_entity_for_status($localId),
        'quote_approval' => [
            'automatic' => ['public'],
            'manual' => [],
            'current_user' => 'automatic',
        ],
    ];
    // Mentions + hashtags for Ice Cubes (clickable @ / # — @ must be inside the <a>)
    $plainForEntities = $text !== ''
        ? $text
        : trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $extraActors = [];
    if (is_string($replyParentActor) && $replyParentActor !== '') {
        $extraActors[] = $replyParentActor;
    }
    $hasMentionMarkup = str_contains($html, 'class="u-url mention"')
        || str_contains($html, "class='u-url mention'")
        || str_contains($html, 'class="mention"')
        // Imported Bluesky posts: facet links hold URLs the plain text shortens.
        || str_contains($html, 'data-vaak-facet=');
    if ($plainForEntities !== '' && (str_contains($plainForEntities, '@') || str_contains($plainForEntities, '#'))) {
        $packLocal = ap_masto_content_with_mentions($plainForEntities, $extraActors);
        $status['mentions'] = $packLocal['mentions'] ?? [];
        $status['tags'] = $packLocal['tags'] ?? [];
        // Prefer mention-aware HTML so Ice Cubes links "@" + username together.
        // Older outbox rows used ap_plain_text_to_html (no h-card) — rebuild those.
        if (!$hasMentionMarkup && !empty($packLocal['content'])) {
            $status['content'] = $packLocal['content'];
        } elseif ($html !== '' && str_contains($html, '<')) {
            $htag = ap_masto_linkify_hashtags_in_html($html);
            $status['content'] = $htag['html'];
            if (!empty($htag['tags'])) {
                $status['tags'] = $htag['tags'];
            }
        } elseif (!empty($packLocal['content'])) {
            $status['content'] = $packLocal['content'];
        }
    } elseif ($html !== '' && str_contains($html, '#')) {
        $htag = ap_masto_linkify_hashtags_in_html($html);
        $status['content'] = $htag['html'];
        $status['tags'] = $htag['tags'];
    }
    // Link preview card from cache only (no sync HTTP here — avoids slow/flaky
    // notification + timeline renders under SQLite write load). Compose/homepage warm the cache.
    $hasMedia = is_array($status['media_attachments']) && count($status['media_attachments']) > 0;
    if (!$hasMedia && function_exists('ap_link_preview_card_for_status_text')) {
        $cardSource = $text !== '' ? $text : $html;
        $card = ap_link_preview_card_for_status_text($cardSource, false, false);
        if ($card !== null) {
            $status['card'] = $card;
        }
    }
    if ($attachQuote) {
        // Timelines: cache-only quotes (no sync HTTP). Detail views may pass allowQuoteFetch.
        if ($allowQuoteFetch && function_exists('ap_feature_enabled')) {
            $allowQuoteFetch = ap_feature_enabled('detail_quote_hydration', true);
        }
        $quote = ap_masto_quote_entity($quoteObjectUrl, 0, $allowQuoteFetch, $quoteAuthorized);
        if ($quote !== null) {
            $status['quote'] = $quote;
        }
    }
    $status = ap_masto_apply_interaction_flags($status);
    return function_exists('ap_normalize_status')
        ? ap_normalize_status($status)
        : $status;
}

/**
 * Mastodon Poll entity for a local status, or null.
 *
 * @return array<string,mixed>|null
 */
function ap_masto_poll_entity_for_status(int $statusLocalId): ?array
{
    if ($statusLocalId <= 0) {
        return null;
    }
    $st = ap_db()->prepare('SELECT * FROM masto_polls WHERE status_local_id = ?');
    $st->execute([$statusLocalId]);
    $row = $st->fetch();
    return is_array($row) ? ap_masto_poll_entity($row) : null;
}

/**
 * @param array<string,mixed> $row masto_polls row
 * @return array<string,mixed>
 */
function ap_masto_poll_entity(array $row): array
{
    $options = json_decode((string) ($row['options_json'] ?? '[]'), true);
    if (!is_array($options)) {
        $options = [];
    }
    $optsOut = [];
    foreach ($options as $opt) {
        if (!is_array($opt)) {
            continue;
        }
        $optsOut[] = [
            'title' => (string) ($opt['title'] ?? ''),
            'votes_count' => (int) ($opt['votes_count'] ?? 0),
        ];
    }
    $expiresAt = (string) ($row['expires_at'] ?? '');
    $expired = false;
    try {
        if ($expiresAt !== '') {
            $expired = (new DateTimeImmutable($expiresAt)) <= new DateTimeImmutable('now');
        }
    } catch (Throwable $e) {
        $expired = false;
    }
    $voters = json_decode((string) ($row['voters_json'] ?? '[]'), true);
    if (!is_array($voters)) {
        $voters = [];
    }
    $me = ap_masto_session_actor_id();
    $voted = in_array($me, $voters, true)
        || in_array($me . '/', $voters, true);

    return [
        'id' => (string) (int) ($row['local_id'] ?? 0),
        'expires_at' => $expiresAt !== '' ? ap_masto_format_time($expiresAt) : null,
        'expired' => $expired,
        'multiple' => !empty($row['multiple']),
        'votes_count' => (int) ($row['votes_count'] ?? 0),
        'voters_count' => (int) ($row['voters_count'] ?? 0),
        'voted' => $voted,
        'own_votes' => $voted ? [] : null, // detailed own_votes filled by vote endpoint
        'options' => $optsOut,
    ];
}

/**
 * Mastodon Poll entity for a remote_polls row. voted / own_votes come from
 * remote_poll_votes for the viewer; null when the row has no numeric id yet.
 *
 * @param array<string,mixed> $row remote_polls row
 * @param list<int>|null $ownVotes the viewer's choices, null when not voted
 * @return array<string,mixed>|null
 */
function ap_masto_remote_poll_entity(array $row, ?array $ownVotes): ?array
{
    $publicId = ap_remote_poll_public_id((int) ($row['id'] ?? 0));
    if ($publicId < 1) {
        return null;
    }
    $options = json_decode((string) ($row['options_json'] ?? '[]'), true);
    $optsOut = [];
    foreach (is_array($options) ? $options : [] as $opt) {
        if (is_array($opt)) {
            $optsOut[] = ['title' => (string) ($opt['title'] ?? ''), 'votes_count' => (int) ($opt['votes_count'] ?? 0)];
        }
    }
    $expiresAt = (string) ($row['expires_at'] ?? '');
    return [
        'id' => (string) $publicId,
        'expires_at' => $expiresAt !== '' ? ap_masto_format_time($expiresAt) : null,
        'expired' => ap_remote_poll_is_expired($row),
        'multiple' => !empty($row['multiple']),
        'votes_count' => (int) ($row['votes_count'] ?? 0),
        'voters_count' => (int) ($row['voters_count'] ?? 0),
        'voted' => $ownVotes !== null,
        'own_votes' => $ownVotes ?? [],
        'options' => $optsOut,
        'emojis' => [],
    ];
}

/**
 * Fill `poll` on remote statuses (and their reblog / quote) from remote_polls
 * right before a response is written. Status builders and warm envelopes
 * emit `poll: null` for remote posts; attaching here keeps the viewer's vote
 * out of any shared cache. Accepts a status, a list of statuses or
 * notifications, a context ({ancestors, descendants}) or search results.
 */
function ap_masto_attach_remote_polls(mixed $data): mixed
{
    if (!is_array($data) || $data === []) {
        return $data;
    }
    $uris = [];
    $collect = static function (array $st, int $depth = 0) use (&$collect, &$uris): void {
        if ($depth > 3) {
            return;
        }
        $uri = rtrim((string) ($st['uri'] ?? ''), '/');
        // remote_polls never holds local notes (ap_remote_poll_store refuses them).
        if (array_key_exists('poll', $st) && $st['poll'] === null && str_starts_with($uri, 'https://')) {
            $uris[$uri] = true;
        }
        foreach (['reblog', 'quote', 'quoted_status'] as $k) {
            if (is_array($st[$k] ?? null)) {
                $collect(is_array($st[$k]['quoted_status'] ?? null) ? $st[$k]['quoted_status'] : $st[$k], $depth + 1);
            }
        }
    };
    $isStatus = static fn($v): bool => is_array($v) && isset($v['uri']) && array_key_exists('account', $v);
    $lists = [];
    if ($isStatus($data)) {
        $collect($data);
    } else {
        foreach (array_is_list($data) ? [$data] : [$data['ancestors'] ?? [], $data['descendants'] ?? [], $data['statuses'] ?? []] as $list) {
            foreach (is_array($list) ? $list : [] as $item) {
                if ($isStatus($item)) {
                    $collect($item);
                } elseif (is_array($item) && $isStatus($item['status'] ?? null)) {
                    $collect($item['status']);
                }
            }
        }
    }
    if ($uris === []) {
        return $data;
    }
    $viewer = ap_masto_session_actor_id();
    $polls = [];
    try {
        ap_remote_polls_migrate();
        $keys = array_keys($uris);
        $marks = implode(',', array_fill(0, count($keys), '?'));
        $st = ap_db()->prepare("SELECT * FROM remote_polls WHERE note_id IN ($marks)");
        $st->execute($keys);
        $rows = $st->fetchAll();
        $own = [];
        if ($viewer !== '' && $rows) {
            $vst = ap_db()->prepare("SELECT note_id, choices_json FROM remote_poll_votes WHERE voter_actor = ? AND note_id IN ($marks)");
            $vst->execute(array_merge([$viewer], $keys));
            foreach ($vst->fetchAll() as $v) {
                $choices = json_decode((string) $v['choices_json'], true);
                $own[(string) $v['note_id']] = is_array($choices) ? array_values(array_map('intval', $choices)) : [];
            }
        }
        foreach ($rows as $row) {
            $nid = rtrim((string) $row['note_id'], '/');
            $entity = ap_masto_remote_poll_entity($row, $own[$nid] ?? null);
            if ($entity !== null) {
                $polls[$nid] = $entity;
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-masto] remote polls attach: ' . $e->getMessage());
        return $data;
    }
    if ($polls === []) {
        return $data;
    }
    $apply = static function (array $st, int $depth = 0) use (&$apply, $polls): array {
        if ($depth > 3) {
            return $st;
        }
        $uri = rtrim((string) ($st['uri'] ?? ''), '/');
        if (array_key_exists('poll', $st) && $st['poll'] === null && isset($polls[$uri])) {
            $st['poll'] = $polls[$uri];
        }
        foreach (['reblog', 'quoted_status'] as $k) {
            if (is_array($st[$k] ?? null)) {
                $st[$k] = $apply($st[$k], $depth + 1);
            }
        }
        if (is_array($st['quote']['quoted_status'] ?? null)) {
            $st['quote']['quoted_status'] = $apply($st['quote']['quoted_status'], $depth + 1);
        }
        return $st;
    };
    if ($isStatus($data)) {
        return $apply($data);
    }
    $applyList = static function (array $list) use ($apply, $isStatus): array {
        foreach ($list as $i => $item) {
            if ($isStatus($item)) {
                $list[$i] = $apply($item);
            } elseif (is_array($item) && $isStatus($item['status'] ?? null)) {
                $list[$i]['status'] = $apply($item['status']);
            }
        }
        return $list;
    };
    if (array_is_list($data)) {
        return $applyList($data);
    }
    foreach (['ancestors', 'descendants', 'statuses'] as $k) {
        if (is_array($data[$k] ?? null)) {
            $data[$k] = $applyList($data[$k]);
        }
    }
    return $data;
}

/**
 * Convert Bluesky quote-preview media items ({url,mediaType,preview_url}) into
 * Mastodon media_attachments so shared cards / Ice Cubes paint nested media.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function ap_masto_bsky_preview_media_as_attachments(array $items, string $statusId): array
{
    $out = [];
    $n = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $url = trim((string) ($item['url'] ?? $item['preview_url'] ?? ''));
        if (!str_starts_with($url, 'https://')) {
            continue;
        }
        $preview = trim((string) ($item['preview_url'] ?? ''));
        $mt = strtolower(trim((string) ($item['mediaType'] ?? $item['type'] ?? '')));
        $type = 'image';
        if (str_contains($mt, 'video') || str_contains($mt, 'mpegurl') || preg_match('/\.m3u8(?:$|[?#])/i', $url)) {
            $type = 'video';
        } elseif (str_contains($mt, 'audio')) {
            $type = 'audio';
        } elseif (in_array($mt, ['video', 'gifv', 'audio'], true)) {
            $type = $mt === 'gifv' ? 'gifv' : $mt;
        }
        $out[] = [
            'id' => $statusId . '#media-' . (++$n),
            'type' => $type,
            'url' => $url,
            'preview_url' => str_starts_with($preview, 'https://') ? $preview : $url,
            'remote_url' => $url,
            'text_url' => $url,
            'description' => (string) ($item['alt'] ?? $item['description'] ?? ''),
            'meta' => null,
            'blurhash' => null,
            'mediaType' => $mt !== '' ? $mt : null,
        ];
        if (count($out) >= 4) {
            break;
        }
    }
    return $out;
}

/**
 * True when a URL looks like a cacheable ActivityPub / Bluesky status object.
 * Rejects ordinary web links that often appear inside quoted text (YouTube,
 * Wikipedia, blog columns) so quote cards do not warm forever as "not cached".
 */
function ap_url_looks_like_status_object(string $url): bool
{
    $url = rtrim(trim($url), '/');
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return false;
    }
    if (function_exists('ap_quote_target_is_bluesky') && ap_quote_target_is_bluesky($url)) {
        return true;
    }
    if (str_starts_with($url, 'at://')) {
        return true;
    }
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
    $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
    if ($host === '' || $path === '' || $path === '/') {
        return false;
    }
    // Bluesky web permalinks (works even when ap-inbox helpers are not loaded).
    if (($host === 'bsky.app' || str_ends_with($host, '.bsky.app'))
        && preg_match('#/profile/[^/]+/post/[A-Za-z0-9_-]+#', $path)) {
        return true;
    }
    // Common non-status destinations that show up in QT bodies / link posts.
    if (preg_match(
        '#(?:^|\.)(youtu\.be|youtube\.com|wikipedia\.org|bloomberg\.com|twitter\.com|x\.com|tiktok\.com|instagram\.com|facebook\.com|reddit\.com|twitch\.tv)$#',
        $host
    )) {
        return false;
    }
    if (preg_match('#\.(?:jpe?g|png|gif|webp|mp4|webm|mp3|pdf|svg)(?:$|\?)#i', $path)) {
        return false;
    }
    if (preg_match('#/(?:statuses|posts|notes|objects|notice|activity|videos/watch|w)/[A-Za-z0-9_-]+#i', $path)) {
        return true;
    }
    // Mastodon / Pixelfed web: /@user/123456789
    if (preg_match('#/@[^/]+/[0-9A-Za-z_-]+$#', $path)) {
        return true;
    }
    // Lemmy / PieFed style
    if (preg_match('#/post/[0-9]+#', $path)) {
        return true;
    }
    // Threads AP posts
    if (str_contains($host, 'threads.net') && str_contains($path, '/post/')) {
        return true;
    }
    return false;
}

/**
 * Recent warm miss / Delete marker for a quote or boost target.
 * Used to show "unavailable" instead of perpetual "not cached yet".
 */
function ap_object_target_unavailable_reason(string $objectUrl): ?string
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    $missPath = sys_get_temp_dir() . '/vaak-quote-warm-miss-' . hash('sha256', $objectUrl);
    if (is_file($missPath)) {
        $age = time() - (int) @filemtime($missPath);
        if ($age >= 0 && $age < 1800) {
            $raw = trim((string) @file_get_contents($missPath));
            if ($raw === 'deleted' || $raw === 'tombstone') {
                return 'deleted';
            }
            return 'miss';
        }
    }
    try {
        $cands = function_exists('ap_object_url_lookup_candidates')
            ? ap_object_url_lookup_candidates($objectUrl)
            : [$objectUrl, $objectUrl . '/'];
        if ($cands === []) {
            $cands = [$objectUrl];
        }
        $ors = [];
        $params = [];
        foreach ($cands as $c) {
            $ors[] = 'object_id = ? OR object_id = ?';
            $params[] = $c;
            $params[] = rtrim((string) $c, '/') . '/';
        }
        $st = ap_db()->prepare(
            "SELECT 1 FROM events
             WHERE type = 'Delete'
               AND (" . implode(' OR ', $ors) . ")
             LIMIT 1"
        );
        $st->execute($params);
        if ($st->fetchColumn()) {
            return 'deleted';
        }
        $st2 = ap_db()->prepare(
            "SELECT 1 FROM events
             WHERE type IN ('Create', 'Update')
               AND COALESCE(action_taken, '') = 'deleted'
               AND (" . implode(' OR ', $ors) . ")
             LIMIT 1"
        );
        $st2->execute($params);
        if ($st2->fetchColumn()) {
            return 'deleted';
        }
    } catch (Throwable $e) {
        // ignore
    }
    return null;
}

/** Record a quote/boost target warm miss so the UI can stop saying "not cached yet". */
function ap_object_target_mark_warm_miss(string $objectUrl, string $reason = 'miss'): void
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return;
    }
    $reason = in_array($reason, ['miss', 'deleted', 'tombstone'], true) ? $reason : 'miss';
    // A plain miss after this request's deadline cut a fetch proves nothing.
    if ($reason === 'miss' && function_exists('ap_req_deadline_was_cut') && ap_req_deadline_was_cut()) {
        return;
    }
    $path = sys_get_temp_dir() . '/vaak-quote-warm-miss-' . hash('sha256', $objectUrl);
    @file_put_contents($path, $reason, LOCK_EX);
}

/**
 * Extract a quote-target URL from an inbound event summary (↪ QT / RE: forms).
 * Prefers ActivityPub/Bluesky status URLs over ordinary links inside quoted text.
 */
function ap_masto_quote_url_from_event_summary(string $summary): ?string
{
    $summary = trim($summary);
    if ($summary === '') {
        return null;
    }
    /** @var list<array{url:string,pri:int}> $candidates */
    $candidates = [];
    $push = static function (string $url, int $pri) use (&$candidates): void {
        $url = rtrim(trim($url), '.,);]');
        // Older notification rows were flattened with no paragraph breaks, so
        // a quote's "RE: <link>" ran into the reply ("…/notes/22a7c4d4*hoo").
        // Status ids are plain [A-Za-z0-9_-]; anything else right after the
        // id is not part of the URL.
        if (preg_match(
            '~^(https://[^/\s]+/(?:(?:ap/)?users/[^/\s]+/(?:statuses|posts|notes)|notes|objects|@[^/\s]+)/[A-Za-z0-9_-]+)[^A-Za-z0-9_\-/?#]~',
            $url,
            $gm
        )) {
            $url = $gm[1];
        }
        $url = rtrim($url, '/');
        if ($url === '' || !str_starts_with($url, 'https://')) {
            return;
        }
        $candidates[] = ['url' => $url, 'pri' => $pri];
    };
    // Bridgy / Fedibird quote-inline and Misskey blockquotes cite the target
    // inside markup, so the URL is not always flush against "RE:".
    if (preg_match_all(
        '#<(?:span|p|div)\b[^>]*class="[^"]*\bquote-inline\b[^"]*"[^>]*>([\s\S]*?)</(?:span|p|div)>#iu',
        $summary,
        $blocks
    )) {
        foreach ($blocks[1] as $inner) {
            if (preg_match_all('#https://[^\s"\'<>]+#', (string) $inner, $um)) {
                foreach ($um[0] as $u) {
                    $push(html_entity_decode((string) $u, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 45);
                }
            }
        }
    }
    if (preg_match_all('#<blockquote\b[^>]*>[\s\S]*?RE:\s*[\s\S]*?</blockquote>#iu', $summary, $blocks)) {
        foreach ($blocks[0] as $block) {
            if (preg_match_all('#https://[^\s"\'<>]+#', (string) $block, $um)) {
                foreach ($um[0] as $u) {
                    $push(html_entity_decode((string) $u, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 42);
                }
            }
        }
    }
    // RE: prefix — usually the real object id for quote-boosts / boosts.
    if (preg_match_all('/(?:^|\n)RE:\s*(https:\/\/[^\s<>]+)/u', $summary, $mm)) {
        foreach ($mm[1] as $u) {
            $push((string) $u, 40);
        }
    }
    // Leading permalink line before the QT block (common Mastodon/Wafrn enrich).
    if (preg_match('/^(https:\/\/[^\s<>]+)\s*(?:\n|$)/u', $summary, $m)) {
        $push((string) $m[1], 35);
    }
    // Explicit "↪ QT: https://…" (URL is the target).
    if (preg_match_all('/↪\s*QT:\s*(https:\/\/[^\s<>]+)/u', $summary, $mm)) {
        foreach ($mm[1] as $u) {
            $push((string) $u, 30);
        }
    }
    // Bluesky Mentions store "↪ QT https://…" (no colon after QT).
    if (preg_match_all('/↪\s*QT\s+(https:\/\/[^\s<>]+)/u', $summary, $mm)) {
        foreach ($mm[1] as $u) {
            $push((string) $u, 28);
        }
    }
    // Other URLs on the QT line / block — often blog/YouTube links inside text.
    if (preg_match_all('/↪\s*QT[^\n]*?(https:\/\/[^\s<>]+)/u', $summary, $mm)) {
        foreach ($mm[1] as $u) {
            $push((string) $u, 10);
        }
    }
    if ($candidates === []) {
        if (str_contains($summary, '↪ QT') || str_contains($summary, '↪QT')) {
            return null;
        }
        return null;
    }
    $best = null;
    $bestScore = -1;
    foreach ($candidates as $c) {
        $looks = function_exists('ap_url_looks_like_status_object')
            ? ap_url_looks_like_status_object($c['url'])
            : true;
        $score = $c['pri'] + ($looks ? 100 : 0);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $c['url'];
        }
    }
    if ($best !== null && function_exists('ap_url_looks_like_status_object')
        && ap_url_looks_like_status_object($best)) {
        return $best;
    }
    // Never return a non-status web link as a quote target (causes endless warm misses).
    return null;
}

/** Pull FEP-044f / Misskey quote target URL from a stored Create activity JSON. */
function ap_masto_quote_url_from_create_json(?string $rawCreateJson): ?string
{
    if ($rawCreateJson === null || $rawCreateJson === '') {
        return null;
    }
    $doc = json_decode($rawCreateJson, true);
    if (!is_array($doc)) {
        return null;
    }
    $obj = $doc['object'] ?? null;
    if (!is_array($obj)) {
        return null;
    }
    if (function_exists('ap_quote_target_url')) {
        $u = ap_quote_target_url($obj);
        if (is_string($u) && str_starts_with($u, 'https://')) {
            return rtrim($u, '/');
        }
    }
    foreach (['quote', 'quoteUri', 'quoteUrl', '_misskey_quote'] as $key) {
        $v = $obj[$key] ?? null;
        if (is_string($v) && str_starts_with($v, 'https://')) {
            return rtrim($v, '/');
        }
        if (is_array($v)) {
            $id = $v['id'] ?? $v['url'] ?? $v['href'] ?? null;
            if (is_string($id) && str_starts_with($id, 'https://')) {
                return rtrim($id, '/');
            }
        }
    }
    return null;
}

/**
 * Mastodon 4.4+/4.5 Quote entity for Ice Cubes (needs state=accepted + quoted_status).
 *
 * @return array{state:string,quoted_status:?array<string,mixed>,quoted_status_id:?string}|null
 */
function ap_masto_quote_entity(?string $quoteObjectUrl, int $depth = 0, bool $allowFetch = false, bool $authorized = true): ?array
{
    if ($quoteObjectUrl === null || $quoteObjectUrl === '' || !str_starts_with($quoteObjectUrl, 'https://')) {
        return null;
    }
    $quoteObjectUrl = rtrim($quoteObjectUrl, '/');
    if (!$authorized) {
        return [
            'state' => 'pending',
            'quoted_status' => null,
            'quoted_status_id' => null,
        ];
    }
    // Avoid deep nesting / recursion
    if ($depth > 1) {
        return [
            'state' => 'accepted',
            'quoted_status' => null,
            'quoted_status_id' => null,
        ];
    }

    // allowHiddenActor: quote embeds of people you've blocked/hidden should still
    // resolve when *you* quoted them (otherwise VAAK shows endless "pending").
    $quoted = ap_masto_lookup_status_by_object_url($quoteObjectUrl, $depth + 1, $allowFetch, true);
    $isBskyQuote = (function_exists('ap_quote_target_is_bluesky') && ap_quote_target_is_bluesky($quoteObjectUrl))
        || str_starts_with($quoteObjectUrl, 'https://bsky.app/')
        || str_starts_with($quoteObjectUrl, 'at://')
        || str_contains($quoteObjectUrl, 'bsky.brid.gy');
    if ($quoted === null && $isBskyQuote) {
        // Mentions / thin API paths may not have loaded ap-bsky yet.
        if (!function_exists('ap_bsky_post_preview_from_url') && is_file(__DIR__ . '/ap-bsky.php')) {
            require_once __DIR__ . '/ap-bsky.php';
        }
    }
    if ($quoted === null
        && $isBskyQuote
        && function_exists('ap_bsky_post_preview_from_url')) {
        // Bluesky quotes are not AS2 — synthesize a minimal status from AppView/cache
        // so Status/Home masto cards aren't stuck on "pending".
        $ownerForBsky = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
        if ($ownerForBsky < 1) {
            $ownerForBsky = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
        }
        // Timeline/list paints pass allowFetch=false; status detail may fetch.
        $prev = ap_bsky_post_preview_from_url($quoteObjectUrl, $ownerForBsky, $allowFetch);
        if ($prev === null && !$allowFetch && function_exists('ap_bsky_post_preview_warm_enqueue')) {
            ap_bsky_post_preview_warm_enqueue($quoteObjectUrl, $ownerForBsky);
        }
        if (is_array($prev) && (trim((string) ($prev['text'] ?? '')) !== '' || trim((string) ($prev['handle'] ?? '')) !== '')) {
            $handle = ltrim((string) ($prev['handle'] ?? ''), '@');
            $display = trim((string) ($prev['display'] ?? ''));
            if ($display === '') {
                $display = $handle !== '' ? $handle : 'Bluesky';
            }
            $webUrl = (string) ($prev['url'] ?? $quoteObjectUrl);
            if (function_exists('ap_bsky_normalize_web_url')) {
                $webUrl = ap_bsky_normalize_web_url($webUrl);
            }
            $text = trim((string) ($prev['text'] ?? ''));
            $html = $text !== ''
                ? (function_exists('ap_plain_text_to_html')
                    ? ap_plain_text_to_html($text)
                    : ('<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'))
                : '';
            $acct = $handle !== '' ? $handle : 'bsky.app';
            $synthId = 'bsky:' . md5((string) ($prev['uri'] ?? $webUrl));
            $quoted = [
                'id' => $synthId,
                'uri' => $webUrl,
                'url' => $webUrl,
                'content' => $html,
                'account' => [
                    'id' => 'bsky:' . md5($acct),
                    'acct' => $acct,
                    'username' => $acct,
                    'display_name' => $display,
                    'url' => $handle !== ''
                        ? (function_exists('ap_bsky_actor_profile_url')
                            ? ap_bsky_actor_profile_url($handle)
                            : ('https://bsky.app/profile/' . rawurlencode($handle)))
                        : 'https://bsky.app/',
                ],
                'created_at' => (string) ($prev['created_at'] ?? ''),
                // Quote cards + Ice Cubes need nested media (images/video on the quoted post).
                'media_attachments' => function_exists('ap_masto_bsky_preview_media_as_attachments')
                    ? ap_masto_bsky_preview_media_as_attachments(
                        is_array($prev['media'] ?? null) ? $prev['media'] : [],
                        $synthId
                    )
                    : [],
                'source' => 'bluesky',
            ];
            // Cached author avatar from the preview already loaded above.
            // A connected local owner still replaces this below.
            $cachedAvatar = trim((string) ($prev['avatar'] ?? ''));
            if ($cachedAvatar !== '' && str_starts_with($cachedAvatar, 'https://')) {
                $quoted['account']['avatar'] = $cachedAvatar;
                $quoted['account']['avatar_static'] = $cachedAvatar;
            }
            // A quote of a connected Bluesky copy uses the owner's saved avatar.
            // Keep the Bluesky account/status IDs and URLs intact.
            $linkedOwner = ap_masto_notif_bsky_owner_user_id($quoteObjectUrl);
            if ($linkedOwner < 1 && $handle !== '') {
                $linkedOwner = ap_masto_notif_bsky_owner_user_id($handle);
            }
            if ($linkedOwner > 0) {
                $localAccount = ap_masto_account_for_local_url(ap_db_owner_actor_id_for_user_id($linkedOwner));
                foreach (['avatar', 'avatar_static', 'display_name'] as $field) {
                    if (isset($localAccount[$field])) {
                        $quoted['account'][$field] = $localAccount[$field];
                    }
                }
            }
            if (is_array($prev['card'] ?? null)) {
                $quoted['card'] = $prev['card'];
            }
        }
    }
    if ($quoted === null) {
        // Still advertise the quote so clients know one exists (pending until cached)
        return [
            'state' => 'pending',
            'quoted_status' => null,
            'quoted_status_id' => null,
        ];
    }

    return [
        'state' => 'accepted',
        'quoted_status' => $quoted,
        'quoted_status_id' => (string) ($quoted['id'] ?? ''),
    ];
}

/**
 * Find a Create/Update event when only the host + status snowflake are reliable
 * (GoToSocial @handle/id web URLs vs /ap/users/{numeric}/statuses/{id} storage).
 *
 * @return array<string,mixed>|null
 */
function ap_masto_event_row_by_host_status_id(string $objectUrl): ?array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    $host = parse_url($objectUrl, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return null;
    }
    $statusId = '';
    if (preg_match('#/@[^/]+/([A-Za-z0-9_-]+)$#', $objectUrl, $m)) {
        $statusId = $m[1];
    } elseif (preg_match('#/(?:statuses|posts|notes)/([A-Za-z0-9_-]+)$#', $objectUrl, $m)) {
        $statusId = $m[1];
    }
    if ($statusId === '' || !preg_match('/^[0-9]+$/', $statusId)) {
        // Only numeric snowflakes — opaque Misskey ids need exact URL forms.
        return null;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT * FROM events
             WHERE type IN ('Create', 'Update')
               AND object_id LIKE ?
               AND (
                    object_id LIKE ?
                 OR object_id LIKE ?
                 OR object_id LIKE ?
               )
               AND COALESCE(action_taken, '') != 'deleted'
             ORDER BY CASE type WHEN 'Update' THEN 0 ELSE 1 END, id DESC
             LIMIT 1"
        );
        $st->execute([
            'https://' . $host . '/%',
            '%/statuses/' . $statusId,
            '%/posts/' . $statusId,
            '%/notes/' . $statusId,
        ]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Alternate forms of a status/object URL for cache hits without HTTP.
 * Prefers shared ap_object_url_lookup_candidates() from ap-inbox.php when loaded.
 *
 * @return list<string>
 */
function ap_masto_object_url_lookup_candidates(string $objectUrl): array
{
    if (function_exists('ap_object_url_lookup_candidates')) {
        return ap_object_url_lookup_candidates($objectUrl);
    }
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return [];
    }
    $cands = [$objectUrl];
    if (preg_match('#^(https://[^/]+)/@([^/]+)/([A-Za-z0-9_-]+)$#', $objectUrl, $m)) {
        $host = $m[1];
        $user = rawurlencode($m[2]);
        $id = $m[3];
        $cands[] = $host . '/users/' . $user . '/statuses/' . $id;
        $cands[] = $host . '/users/' . $user . '/posts/' . $id;
        $cands[] = $host . '/users/' . $user . '/notes/' . $id;
        $cands[] = $host . '/notes/' . $id;
    }
    if (preg_match('#^(https://[^/]+)/(?:ap/)?users/([^/]+)/(statuses|posts|notes)/([A-Za-z0-9_-]+)$#', $objectUrl, $m)) {
        $host = $m[1];
        $user = rawurldecode($m[2]);
        $id = $m[4];
        $cands[] = $host . '/@' . $user . '/' . $id;
        $cands[] = $host . '/users/' . $m[2] . '/statuses/' . $id;
        $cands[] = $host . '/users/' . $m[2] . '/posts/' . $id;
        $cands[] = $host . '/users/' . $m[2] . '/notes/' . $id;
        $cands[] = $host . '/notes/' . $id;
    }
    if (preg_match('#^(https://[^/]+)/notes/([A-Za-z0-9_-]+)$#', $objectUrl, $m)) {
        $cands[] = $m[1] . '/notes/' . $m[2];
    }
    return array_values(array_unique($cands));
}

/**
 * Resolve an ActivityPub object URL to a Mastodon Status entity (local, event, or live fetch).
 *
 * @return array<string,mixed>|null
 */
function ap_masto_lookup_status_by_object_url(string $objectUrl, int $quoteDepth = 1, bool $allowFetch = false, bool $allowHiddenActor = false): ?array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }

    $candidates = ap_masto_object_url_lookup_candidates($objectUrl);
    if ($candidates === []) {
        $candidates = [$objectUrl];
    }

    foreach ($candidates as $cand) {
        // Local note
        $local = ap_masto_status_by_note_id($cand);
        if (is_array($local)) {
            // Nested embeds skip further quote attachment
            return ap_masto_status_from_row($local, false);
        }

        // Ask answers need the mention projection's preserved question/answer
        // fields. The firehose event row only retains a flattened summary and
        // would otherwise erase that distinction in standalone status views.
        $askMention = ap_db()->prepare(
            'SELECT * FROM mentions WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL AND ask_question <> \'\' ORDER BY id DESC LIMIT 1'
        );
        $askMention->execute([$cand, $cand . '/']);
        $askRow = $askMention->fetch();
        if (is_array($askRow) && function_exists('ap_masto_status_from_mention')) {
            $askStatus = ap_masto_status_from_mention($askRow);
            if (is_array($askStatus)) {
                unset($askStatus['quote']);
                return $askStatus;
            }
        }

        // Inbound event (federated Create/etc.)
        $st = ap_db()->prepare(
            'SELECT * FROM events WHERE object_id = ? OR object_id = ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$cand, $cand . '/']);
        $erow = $st->fetch();
        if (is_array($erow)) {
            // Outbound quotes of blocked/hidden actors should still resolve —
            // you intentionally quoted them; hide lists must not blank the card.
            if ($allowHiddenActor) {
                $erow['_allow_hidden_actor'] = true;
            }
            $status = ap_masto_status_from_event($erow);
            if (is_array($status)) {
                // Prefer the inner reblog payload when the event was an Announce
                if (!empty($status['reblog']) && is_array($status['reblog'])) {
                    $status = $status['reblog'];
                }
                unset($status['quote']);
                return $status;
            }
        }

        // Mentions table
        $st = ap_db()->prepare(
            'SELECT * FROM mentions WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$cand, $cand . '/']);
        $mrow = $st->fetch();
        if (is_array($mrow) && function_exists('ap_masto_status_from_mention')) {
            $status = ap_masto_status_from_mention($mrow);
            if (is_array($status)) {
                unset($status['quote']);
                return $status;
            }
        }
    }

    // GTS/Akkoma gap: web form https://host/@handle/123456 never matches stored
    // https://host/ap/users/{numeric}/statuses/123456. Fall back to host+status-id.
    $erow = ap_masto_event_row_by_host_status_id($objectUrl);
    if (is_array($erow)) {
        if ($allowHiddenActor) {
            $erow['_allow_hidden_actor'] = true;
        }
        $status = ap_masto_status_from_event($erow);
        if (is_array($status)) {
            if (!empty($status['reblog']) && is_array($status['reblog'])) {
                $status = $status['reblog'];
            }
            unset($status['quote']);
            return $status;
        }
    }

    // Live fetch only when explicitly allowed (status detail) — never on timelines.
    if (!$allowFetch) {
        return null;
    }
    if (!function_exists('ap_fetch_as2_object')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    $doc = null;
    $fetchedAs = $objectUrl;
    foreach ($candidates as $cand) {
        $doc = ap_fetch_as2_object($cand);
        if (is_array($doc)) {
            $fetchedAs = $cand;
            break;
        }
    }
    if (!is_array($doc)) {
        return null;
    }
    // Unwrap Create
    if (($doc['type'] ?? '') === 'Create' && isset($doc['object']) && is_array($doc['object'])) {
        $doc = $doc['object'];
    }
    return ap_masto_status_from_as2_note($doc, $fetchedAs);
}

/**
 * Best-effort Status entity from a remote/local AS2 Note (for quote embeds).
 *
 * @param array<string,mixed> $note
 * @return array<string,mixed>|null
 */
function ap_masto_status_from_as2_note(array $note, string $fallbackUrl): ?array
{
    $objectUrl = '';
    if (function_exists('ap_as_id')) {
        $objectUrl = (string) (ap_as_id($note['id'] ?? null) ?: '');
    }
    if ($objectUrl === '') {
        $objectUrl = is_string($note['id'] ?? null) ? (string) $note['id'] : $fallbackUrl;
    }
    $objectUrl = rtrim($objectUrl, '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        $objectUrl = rtrim($fallbackUrl, '/');
    }

    $actorId = '';
    if (function_exists('ap_as_id')) {
        $actorId = (string) (ap_as_id($note['attributedTo'] ?? null) ?: ap_as_id($note['actor'] ?? null) ?: '');
    }
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return null;
    }

    $contentHtml = '';
    if (isset($note['content']) && is_string($note['content'])) {
        $contentHtml = $note['content'];
    } elseif (isset($note['source']['content']) && is_string($note['source']['content'])) {
        $plain = $note['source']['content'];
        $contentHtml = function_exists('ap_plain_text_to_html')
            ? ap_plain_text_to_html($plain)
            : '<p>' . htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    }
    $textPlain = trim(html_entity_decode(strip_tags($contentHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

    $media = [];
    $atts = $note['attachment'] ?? [];
    if (is_array($atts)) {
        if (isset($atts['type']) || isset($atts['url'])) {
            $atts = [$atts];
        }
        $i = 0;
        foreach ($atts as $att) {
            if (!is_array($att)) {
                continue;
            }
            $u = null;
            foreach (['url', 'href'] as $k) {
                if (isset($att[$k]) && is_string($att[$k]) && str_starts_with($att[$k], 'https://')) {
                    $u = $att[$k];
                    break;
                }
                if (isset($att[$k]) && is_array($att[$k]) && isset($att[$k]['href']) && is_string($att[$k]['href'])) {
                    $u = $att[$k]['href'];
                    break;
                }
            }
            $u = is_string($u) ? ap_profile_sanitize_https_url($u) : null;
            if ($u === null) {
                continue;
            }
            $i++;
            $mt = strtolower((string) ($att['mediaType'] ?? ''));
            $isModel = function_exists('ap_media_is_model') && ap_media_is_model($u, $mt);
            $type = $isModel ? 'unknown' : (str_starts_with($mt, 'video/')
                ? 'video'
                : (str_starts_with($mt, 'audio/') ? 'audio' : 'image'));
            $media[] = [
                'id' => ap_masto_synthetic_object_status_id($objectUrl) . $i,
                'type' => $type,
                'mediaType' => $mt !== '' ? $mt : null,
                'url' => $u,
                'preview_url' => $isModel ? null : $u,
                'remote_url' => $u,
                'preview_remote_url' => null,
                'text_url' => null,
                'meta' => null,
                'description' => isset($att['name']) && is_string($att['name']) ? $att['name'] : null,
                'blurhash' => null,
            ];
            if ($i >= 4) {
                break;
            }
        }
    }

    if ($textPlain === '' && !$media) {
        // Still allow empty notes as quote targets (rare)
        $contentHtml = '<p></p>';
    }

    $published = is_string($note['published'] ?? null) ? (string) $note['published'] : gmdate('c');
    $spoiler = is_string($note['summary'] ?? null) ? (string) $note['summary'] : '';
    $sensitive = !empty($note['sensitive']) || $spoiler !== '';

    $isLocal = ap_masto_local_actor_key_from_url($actorId) !== null
        || ap_masto_local_actor_key_from_url($objectUrl) !== null;
    $account = $isLocal
        ? ap_masto_account_for_local_url($actorId !== '' ? $actorId : $objectUrl)
        : ap_masto_remote_account($actorId);

    $mentions = [];
    $tags = [];
    $contentOut = $contentHtml !== '' ? $contentHtml : '<p></p>';
    if ($textPlain !== '' && (str_contains($textPlain, '@') || str_contains($textPlain, '#'))) {
        $packSyn = ap_masto_content_with_mentions($textPlain, $actorId !== '' ? [$actorId] : []);
        $mentions = $packSyn['mentions'] ?? [];
        $tags = $packSyn['tags'] ?? [];
        if ($contentHtml !== '' && str_contains($contentHtml, '<')) {
            $htag = ap_masto_linkify_hashtags_in_html($contentHtml);
            $contentOut = $htag['html'];
            if (!empty($htag['tags'])) {
                $tags = $htag['tags'];
            }
        } elseif (!empty($packSyn['content'])) {
            $contentOut = $packSyn['content'];
        }
    } elseif ($contentHtml !== '' && str_contains($contentHtml, '#')) {
        $htag = ap_masto_linkify_hashtags_in_html($contentHtml);
        $contentOut = $htag['html'];
        $tags = $htag['tags'];
    }
    if (function_exists('ap_wafrn_remote_ask_html')) {
        $askHtml = ap_wafrn_remote_ask_html($contentHtml !== '' ? $contentHtml : $textPlain);
        if ($askHtml !== null) {
            $contentOut = $askHtml;
        }
    }

    return [
        'id' => ap_masto_synthetic_object_status_id($objectUrl),
        'created_at' => ap_masto_format_time($published),
        'in_reply_to_id' => null,
        'in_reply_to_account_id' => null,
        'sensitive' => $sensitive,
        'spoiler_text' => $spoiler,
        'visibility' => 'public',
        'language' => 'en',
        'uri' => $objectUrl,
        'url' => $objectUrl,
        'replies_count' => 0,
        'reblogs_count' => 0,
        'favourites_count' => 0,
        'quotes_count' => 0,
        'edited_at' => null,
        'favourited' => false,
        'reblogged' => false,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => false,
        'content' => $contentOut,
        'reblog' => null,
        'application' => null,
        'account' => $account,
        'media_attachments' => $media,
        'mentions' => $mentions,
        'tags' => $tags,
        // The note's own Emoji tags (painters merge these over the host cache).
        'emojis' => function_exists('ap_as2_emoji_items')
            ? array_map(static fn (array $e): array => $e + ['visible_in_picker' => false], ap_as2_emoji_items($note))
            : [],
        'card' => null,
        'poll' => null,
        // Explicit null prevents clients from carrying a stale native quote
        // card across status updates when this remote post has no quote.
        'quote' => null,
        'quote_approval' => [
            'automatic' => ['public'],
            'manual' => [],
            'current_user' => 'automatic',
        ],
    ];
    return function_exists('ap_normalize_status')
        ? ap_normalize_status($status)
        : $status;
}

/** Stable public status id for a remote/local object URL (quote embeds). */
function ap_masto_synthetic_object_status_id(string $objectUrl): string
{
    $n = (int) sprintf('%u', crc32(rtrim($objectUrl, '/')));
    // Distinct from local snowflakes / event ids
    return (string) (700000000000000000 + ($n % 99999999999999));
}

function ap_masto_status_media_attachments(int $statusLocalId): array
{
    if ($statusLocalId <= 0) {
        return [];
    }
    // Media entity helper lives in ap-r2.php; notifications/timeline paths may
    // not have loaded it yet. Without this, media-only posts render as empty.
    if (!function_exists('ap_masto_media_entity')) {
        $r2 = __DIR__ . '/ap-r2.php';
        if (is_file($r2)) {
            require_once $r2;
        }
    }
    if (!function_exists('ap_masto_media_entity')) {
        return [];
    }
    if (isset($GLOBALS['ap_notification_media_rows'][$statusLocalId])
        && is_array($GLOBALS['ap_notification_media_rows'][$statusLocalId])) {
        $out = [];
        foreach ($GLOBALS['ap_notification_media_rows'][$statusLocalId] as $row) {
            if (is_array($row)) {
                $out[] = ap_masto_media_entity($row);
            }
        }
        // Prefetch can be empty while masto_media already has rows (race / partial
        // warm). Fall through to SQL when the cache produced nothing.
        if ($out !== []) {
            return $out;
        }
    }
    $st = ap_db()->prepare('SELECT * FROM masto_media WHERE status_local_id = ? ORDER BY local_id ASC');
    $st->execute([$statusLocalId]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[] = ap_masto_media_entity($row);
    }
    return $out;
}

/**
 * GET /api/v1/instance/peers: domains this server has seen, like Mastodon's
 * public peers list (crawlers and fediverse directories read it).
 *
 * Union of hosts from remote_actors, inbox senders, followers and following,
 * minus the local host and server-blocked domains (a block also hides its
 * subdomains, as ap_is_blocked_host does). Muted domains stay listed.
 * Cached in Redis for an hour and per process. VAAK_INSTANCE_PEERS=0 serves
 * an empty list.
 *
 * @return list<string>
 */
function ap_masto_instance_peers(): array
{
    static $memo = null;
    if (is_array($memo)) {
        return $memo;
    }
    if (getenv('VAAK_INSTANCE_PEERS') === '0') {
        return $memo = [];
    }
    $key = 'vaak:instance_peers:v1';
    if (function_exists('ap_redis_json_get')) {
        $cached = ap_redis_json_get($key);
        if (is_array($cached) && isset($cached['peers']) && is_array($cached['peers'])) {
            return $memo = array_values(array_filter($cached['peers'], 'is_string'));
        }
    }
    $hosts = [];
    $sources = [
        "SELECT DISTINCT lower(COALESCE(host, '')) AS h FROM remote_actors",
        'SELECT host AS h FROM ap_inbox_host_seen',
        'SELECT DISTINCT host AS h FROM followers',
        'SELECT DISTINCT host AS h FROM following',
    ];
    foreach ($sources as $sql) {
        try {
            foreach (ap_db()->query($sql)->fetchAll() as $row) {
                $h = strtolower(trim((string) ($row['h'] ?? '')));
                if ($h !== '') {
                    $hosts[$h] = true;
                }
            }
        } catch (Throwable $e) {
            // A missing table on an older install only shrinks the list.
        }
    }
    $blocked = [];
    if (function_exists('ap_block_list_cached')) {
        foreach (ap_block_list_cached() as $b) {
            if (($b['scope'] ?? '') === 'domain' && ($b['kind'] ?? 'block') !== 'mute') {
                $v = strtolower(trim((string) ($b['value'] ?? '')));
                if ($v !== '') {
                    $blocked[$v] = true;
                }
            }
        }
    }
    $local = strtolower((string) (parse_url(function_exists('ap_local_actor_id') ? ap_local_actor_id() : '', PHP_URL_HOST) ?: 'mkultra.monster'));
    $peers = [];
    foreach (array_keys($hosts) as $h) {
        if ($h === $local || !preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}[a-z0-9]$/', $h)) {
            continue;
        }
        // The host itself or any parent domain on the block list hides it.
        $isBlocked = false;
        for ($d = $h; ; $d = substr($d, $dot + 1)) {
            if (isset($blocked[$d])) {
                $isBlocked = true;
                break;
            }
            $dot = strpos($d, '.');
            if ($dot === false) {
                break;
            }
        }
        if (!$isBlocked) {
            $peers[] = $h;
        }
    }
    sort($peers, SORT_STRING);
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($key, ['peers' => $peers], 3600);
    }
    return $memo = $peers;
}

function ap_masto_instance_v1(): array
{
    if (!function_exists('ap_registration_approvals_enabled')) {
        require_once __DIR__ . '/ap-registration-approvals.php';
    }
    $registrationAccepting = ap_registration_accepting();
    $applicationsOpen = ap_registration_approvals_enabled() && $registrationAccepting;
    $description = !$registrationAccepting ? 'ActivityPub / Mastodon-compatible instance (NovaLandia). Registration is closed.' : ($applicationsOpen
        ? 'ActivityPub / Mastodon-compatible instance (NovaLandia). Account applications require administrator approval.'
        : 'Invite-only ActivityPub / Mastodon-compatible instance (NovaLandia).');
    // Admin contact stays cmdr_nova regardless of any request session/token.
    $contactUser = null;
    try {
        $st = ap_db()->prepare(
            "SELECT * FROM ap_users WHERE actor_key = 'cmdr_nova' AND disabled_at IS NULL LIMIT 1"
        );
        $st->execute();
        $row = $st->fetch();
        if (is_array($row)) {
            $contactUser = $row;
        }
    } catch (Throwable $e) {
        $contactUser = null;
    }
    $account = $contactUser !== null
        ? ap_masto_account_from_user($contactUser)
        : ap_masto_account_by_id('1') ?? ap_masto_account();
    $userCount = function_exists('ap_db_enabled_user_count') ? ap_db_enabled_user_count() : 1;
    if (!defined('VAAK_VERSION')) {
        require_once __DIR__ . '/ap-version.php';
    }
    return [
        'uri' => 'mkultra.monster',
        'title' => 'NovaLandia',
        'short_description' => $description,
        'description' => $description,
        'email' => 'cmdr-nova@mkultra.monster',
        // 4.5 + api_versions.mastodon≥7 → Ice Cubes uses native quote cards (Status.quote)
        'version' => '4.5.0 (compatible; VAAK ' . VAAK_VERSION . ')',
        'urls' => (object) [
            'privacy_policy' => 'https://mkultra.monster/vaak/privacy/',
        ],
        'stats' => [
            'user_count' => $userCount,
            'status_count' => (int) $account['statuses_count'],
            'domain_count' => 1,
        ],
        'thumbnail' => $account['avatar'],
        'languages' => ['en'],
        'registrations' => $applicationsOpen,
        'approval_required' => ap_registration_approvals_enabled(),
        'invites_enabled' => $registrationAccepting && !ap_registration_approvals_enabled(),
        'configuration' => [
            'statuses' => [
                'max_characters' => 2000,
                'max_media_attachments' => 4,
                'characters_reserved_per_url' => 23,
            ],
            'media_attachments' => [
                'supported_mime_types' => [
                    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                    'video/mp4', 'video/webm', 'video/quicktime',
                ],
                'image_size_limit' => 10485760,
                'image_matrix_limit' => 16777216,
                'video_size_limit' => 104857600,
                'video_frame_rate_limit' => 60,
                'video_matrix_limit' => 8300032,
            ],
            'polls' => [
                'max_options' => 4,
                'max_characters_per_option' => 50,
                'min_expiration' => 300,
                'max_expiration' => 604800,
            ],
        ],
        'contact_account' => $account,
        'rules' => (static function (): array {
            if (!function_exists('ap_instance_rules_list')) {
                require_once __DIR__ . '/ap-instance-docs.php';
            }
            return ap_instance_rules_list();
        })(),
    ];
}

function ap_masto_instance_v2(): array
{
    $v1 = ap_masto_instance_v1();
    $userCount = (int) ($v1['stats']['user_count'] ?? 1);
    return [
        'domain' => 'mkultra.monster',
        'title' => $v1['title'],
        'version' => $v1['version'],
        // Mastodon API version 7 = quote posts (Status.quote / quoted_status_id)
        'api_versions' => [
            'mastodon' => 7,
        ],
        'source_url' => 'https://mkultra.monster',
        'description' => $v1['description'],
        'usage' => [
            'users' => ['active_month' => $userCount],
        ],
        'thumbnail' => [
            'url' => $v1['thumbnail'],
        ],
        'languages' => ['en'],
        'configuration' => $v1['configuration'] + [
            // Mastodon clients show "Translate" only when this is on. Each
            // account translates with its own AI settings (api/ap-translate.php).
            'translation' => ['enabled' => getenv('VAAK_TRANSLATE') !== '0'],
            'urls' => [
                'streaming' => 'wss://mkultra.monster',
                'status' => null,
                'about' => 'https://mkultra.monster/users/cmdr_nova',
                'privacy_policy' => 'https://mkultra.monster/vaak/privacy/',
                'terms_of_service' => 'https://mkultra.monster/vaak/conduct/',
            ],
            'vapid' => [
                'public_key' => (static function (): string {
                    if (!function_exists('ap_webpush_vapid_public_key')) {
                        require_once __DIR__ . '/ap-webpush.php';
                    }
                    return ap_webpush_vapid_public_key();
                })(),
            ],
        ],
        'registrations' => [
            'enabled' => $v1['registrations'],
            'approval_required' => $v1['approval_required'],
            'message' => null,
        ] + ($v1['registrations'] ? [
            'reason_required' => false,
            'url' => 'https://mkultra.monster/vaak/?mode=register',
        ] : []),
        'contact' => [
            'email' => 'cmdr-nova@mkultra.monster',
            'account' => $v1['contact_account'],
        ],
        'rules' => $v1['rules'],
    ];
}

/* ----------------- Notifications / remote accounts ----------------- */

/**
 * Parse Mastodon-style id / id[] query params (Ice Cubes sends id[]=…).
 *
 * @return list<string>
 */
function ap_masto_parse_id_list_param(): array
{
    $ids = [];
    if (isset($_GET['id']) && is_array($_GET['id'])) {
        foreach ($_GET['id'] as $id) {
            $ids[] = (string) $id;
        }
    } elseif (isset($_GET['id'])) {
        $ids[] = (string) $_GET['id'];
    }
    if (isset($_GET['id[]']) && is_array($_GET['id[]'])) {
        foreach ($_GET['id[]'] as $id) {
            $ids[] = (string) $id;
        }
    }
    // Fallback: raw query when PHP/Caddy leaves id[] unparsed
    if ($ids === [] && !empty($_SERVER['QUERY_STRING'])) {
        parse_str((string) $_SERVER['QUERY_STRING'], $qs);
        if (isset($qs['id']) && is_array($qs['id'])) {
            foreach ($qs['id'] as $id) {
                $ids[] = (string) $id;
            }
        } elseif (isset($qs['id'])) {
            $ids[] = (string) $qs['id'];
        }
        if (isset($qs['id[]']) && is_array($qs['id[]'])) {
            foreach ($qs['id[]'] as $id) {
                $ids[] = (string) $id;
            }
        }
    }
    return $ids;
}

/**
 * Mastodon Relationship entity for a remote/local account id.
 * Matches follows by account id (username@host keyed) and actor IRI aliases,
 * so Ice Cubes search Follow buttons stay in sync after dual-IRI unification.
 *
 * @return array<string,mixed>
 */
/**
 * Follow maps behind every Relationship: account id -> followed actor,
 * followed actor URLs (AP + Bluesky DID and handle forms) and follower URLs.
 *
 * Building them costs an account-id lookup per followed actor and a profile
 * cache read per Bluesky follow: 5-10 s for cmdr_nova, paid on every
 * /accounts/relationships call because PHP-FPM drops statics between
 * requests (Ice Cubes calls it after every search and per post row). The
 * result is kept in Redis, keyed by the follow lists themselves, so any
 * follow or unfollow makes a new key at once.
 *
 * @return array{by_id:array<string,string>,following:array<string,bool>,followers:array<string,bool>}
 */
function ap_masto_relationship_maps(): array
{
    $ownerId = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    $following = ap_following_list();
    $followers = ap_followers_list();
    $bskyFollows = ($ownerId > 0 && function_exists('ap_bsky_graph_sync_list'))
        ? ap_bsky_graph_sync_list($ownerId, 'follow')
        : [];
    $fingerprint = hash('sha256', (string) json_encode([
        $ownerId,
        array_map(static fn($f) => rtrim((string) ($f['actor_id'] ?? ''), '/'), $following),
        array_map(static fn($f) => rtrim((string) ($f['actor_id'] ?? ''), '/'), $followers),
        array_map(static fn($r) => (string) ($r['target_did'] ?? ''), $bskyFollows),
    ]));
    $redisKey = 'vaak:masto-rel-maps:v1:' . $fingerprint;
    if (function_exists('ap_redis_json_get')) {
        $cached = ap_redis_json_get($redisKey);
        if (is_array($cached) && is_array($cached['by_id'] ?? null)
            && is_array($cached['following'] ?? null) && is_array($cached['followers'] ?? null)) {
            return $cached;
        }
    }
    $followById = [];
    $followActors = [];
    $followerActors = [];
    foreach ($following as $f) {
        $a = rtrim((string) ($f['actor_id'] ?? ''), '/');
        if ($a === '') {
            continue;
        }
        $followActors[$a] = true;
        $followById[ap_masto_remote_account_id($a)] = $a;
    }
    // Bluesky follows are durable in bsky_graph_sync, not the AP following table.
    foreach ($bskyFollows as $row) {
        $did = trim((string) ($row['target_did'] ?? ''));
        if (!str_starts_with($did, 'did:')) {
            continue;
        }
        $urls = [
            'https://bsky.app/profile/' . $did,
            'https://bsky.app/profile/' . rawurlencode($did),
        ];
        $handle = '';
        if (function_exists('ap_bsky_actor_profile_cache_get')) {
            $cached = ap_bsky_actor_profile_cache_get($did, $ownerId);
            $handle = strtolower(trim((string) (($cached['profile']['handle'] ?? '') ?: '')));
        }
        if ($handle !== '' && !str_starts_with($handle, 'did:')) {
            $urls[] = 'https://bsky.app/profile/' . $handle;
            $urls[] = 'https://bsky.app/profile/' . rawurlencode($handle);
        }
        foreach ($urls as $u) {
            $u = rtrim($u, '/');
            $followActors[$u] = true;
            $followById[ap_masto_remote_account_id($u)] = $u;
        }
    }
    foreach ($followers as $f) {
        $a = rtrim((string) ($f['actor_id'] ?? ''), '/');
        if ($a !== '') {
            $followerActors[$a] = true;
        }
    }
    $maps = ['by_id' => $followById, 'following' => $followActors, 'followers' => $followerActors];
    if (function_exists('ap_redis_json_set')) {
        // Handles can change without a follow change; an hour is the most a
        // renamed Bluesky handle reads as not followed.
        ap_redis_json_set($redisKey, $maps, 3600);
    }
    return $maps;
}

function ap_masto_relationship_for_account_id(string $accountId): array
{
    $accountId = trim($accountId);
    $empty = static function (string $id): array {
        return [
            'id' => $id,
            'following' => false,
            'showing_reblogs' => false,
            'notifying' => false,
            'followed_by' => false,
            'blocking' => false,
            'blocked_by' => false,
            'muting' => false,
            'muting_notifications' => false,
            'requested' => false,
            'domain_blocking' => false,
            'endorsed' => false,
            'note' => '',
        ];
    };
    $selfId = function_exists('ap_masto_session_account_id') ? ap_masto_session_account_id() : '1';
    if ($accountId === '' || $accountId === $selfId) {
        return $empty($accountId === '' ? $selfId : $accountId);
    }

    static $followById = null;
    static $followActors = null;
    static $followerActors = null;
    static $cacheAt = 0;
    if ($followById === null || (time() - $cacheAt) >= 30) {
        ['by_id' => $followById, 'following' => $followActors, 'followers' => $followerActors]
            = ap_masto_relationship_maps();
        $cacheAt = time();
    }
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('rel_maps');
    }

    $actor = ap_masto_actor_id_from_account_id($accountId);
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('rel_actor');
    }

    $following = isset($followById[$accountId]);
    $followedBy = false;
    $blocking = false;
    $muting = false;

    if ($actor) {
        $root = rtrim($actor, '/');
        if (!$following && isset($followActors[$root])) {
            $following = true;
        }
        if (!$following) {
            foreach (ap_masto_actor_id_aliases($actor) as $al) {
                $al = rtrim((string) $al, '/');
                if ($al !== '' && isset($followActors[$al])) {
                    $following = true;
                    break;
                }
            }
        }
        if (isset($followerActors[$root])) {
            $followedBy = true;
        } else {
            foreach (ap_masto_actor_id_aliases($actor) as $al) {
                $al = rtrim((string) $al, '/');
                if ($al !== '' && isset($followerActors[$al])) {
                    $followedBy = true;
                    break;
                }
            }
        }
        // Mastodon clients expect this relationship flag to reflect the
        // authenticated user's personal block, not a server-wide block.
        $ownerId = ap_db_masto_owner_user_id();
        $blocking = function_exists('ap_user_is_blocked')
            ? ap_user_is_blocked($actor, null, $ownerId)
            : false;
        $muting = function_exists('ap_is_muted_actor') && ap_is_muted_actor($actor, ap_db_masto_owner_user_id());
    }
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('rel_block_mute');
    }

    $requested = false;
    if (!$following && is_string($actor) && $actor !== ''
        && function_exists('ap_follow_request_pending')
        && function_exists('ap_masto_session_actor_id')) {
        $sessionActor = ap_masto_session_actor_id();
        if ($sessionActor !== '') {
            $requested = ap_follow_request_pending($actor, $sessionActor);
        }
    }
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('rel_requested');
    }

    return [
        'id' => $accountId,
        'following' => $following,
        'showing_reblogs' => $following,
        'notifying' => false,
        'followed_by' => $followedBy,
        'blocking' => $blocking,
        'blocked_by' => false,
        'muting' => $muting,
        'muting_notifications' => $muting,
        'requested' => $requested,
        'domain_blocking' => false,
        'endorsed' => false,
        'note' => '',
    ];
}

/**
 * Stable acct key (username@host) for a remote actor, when known.
 * Mastodon often exposes the same person as /users/name and /ap/users/{snowflake};
 * keying Mastodon account ids on actor URL CRC made Ice Cubes show duplicates.
 */
function ap_masto_remote_account_acct_key(string $actorId): ?string
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return null;
    }
    $host = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?? ''));
    $uname = '';
    try {
        $st = ap_db()->prepare(
            'SELECT username, host FROM remote_actors WHERE actor_id = ? OR actor_id = ? LIMIT 1'
        );
        $st->execute([$actorId, $actorId . '/']);
        $row = $st->fetch();
        if (is_array($row)) {
            $uname = trim((string) ($row['username'] ?? ''));
            $h = strtolower(trim((string) ($row['host'] ?? '')));
            if ($h !== '') {
                $host = $h;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    if ($uname === '' && preg_match('#/(?:users|@)([^/]+)/?$#i', $actorId, $m)) {
        $pathUname = rawurldecode((string) $m[1]);
        // Skip Mastodon AP snowflake paths (/ap/users/1168…) — those are not handles.
        if ($pathUname !== '' && !ctype_digit($pathUname)
            && !(function_exists('ap_remote_actor_username_is_placeholder')
                && ap_remote_actor_username_is_placeholder($pathUname))) {
            $uname = $pathUname;
        }
    }
    if ($uname === '' || $host === '' || $host === 'unknown') {
        return null;
    }
    if (function_exists('ap_remote_actor_username_is_placeholder')
        && ap_remote_actor_username_is_placeholder($uname)) {
        return null;
    }
    return mb_strtolower($uname) . '@' . $host;
}

/** Stable numeric-ish account id (string for Mastodon clients). Prefer username@host over actor IRI. */
function ap_masto_remote_account_id(string $actorId): string
{
    $actorId = rtrim(trim($actorId), '/');
    $key = ap_masto_remote_account_acct_key($actorId);
    // Snowflake-only IRIs: resolve via alias set (other IRI may already have a username).
    if ($key === null) {
        foreach (ap_masto_actor_id_aliases($actorId) as $alias) {
            $alias = rtrim($alias, '/');
            if ($alias === '' || $alias === $actorId) {
                continue;
            }
            $key = ap_masto_remote_account_acct_key($alias);
            if ($key !== null) {
                break;
            }
        }
    }
    $seed = $key !== null ? ('acct:' . $key) : $actorId;
    $n = (int) sprintf('%u', crc32($seed));
    // Keep out of local id "1" and synthetic status ranges
    return (string) (300000000 + ($n % 699999999));
}

/** Persist account_id → actor_id so profile taps survive beyond the recent-events scan. */
function ap_masto_account_actor_remember(string $accountId, string $actorId): void
{
    $accountId = trim($accountId);
    $actorId = rtrim(trim($actorId), '/');
    if ($accountId === '' || $actorId === '') {
        return;
    }
    // Every account card calls this; the mapping almost never changes. It was
    // a DELETE per alias plus an upsert for every account on every timeline
    // page. Write once, then only again when the pair changes (or a day on).
    // Lookups later in this request must see the pair before the deferred
    // write lands, or ap_masto_actor_id_from_account_id falls back to
    // scanning every remote actor (Home merge took 15-38 s, 2026-12-23).
    $GLOBALS['ap_masto_acct_actor_pending'][$accountId] = $actorId;
    static $done = [];
    $pairKey = $accountId . "\n" . $actorId;
    if (isset($done[$pairKey])) {
        return;
    }
    $done[$pairKey] = true;
    // Inside a Mastodon API request the write waits until the answer is out:
    // a cold Home head spent 18% of its time here (2026-12-20). The pair only
    // feeds later id lookups, never the card being built.
    if (isset($GLOBALS['ap_masto_req']) && is_array($GLOBALS['ap_masto_req']) && empty($GLOBALS['ap_masto_req']['done'])) {
        static $deferred = [];
        if ($deferred === []) {
            register_shutdown_function(static function () use (&$deferred): void {
                foreach ($deferred as [$a, $b]) {
                    ap_masto_account_actor_remember_now($a, $b);
                }
                $deferred = [];
            });
        }
        $deferred[] = [$accountId, $actorId];
        return;
    }
    ap_masto_account_actor_remember_now($accountId, $actorId);
}

/** The write behind ap_masto_account_actor_remember (once per pair per day). */
function ap_masto_account_actor_remember_now(string $accountId, string $actorId): void
{
    $pairKey = $accountId . "\n" . $actorId;
    if (function_exists('ap_redis_client') && ap_redis_client('queue') !== null && function_exists('ap_redis_lock')
        && !ap_redis_lock('acct-actor:v1:' . hash('sha256', $pairKey), 86400)) {
        return;
    }
    // Local accounts resolve via ap_users — never overwrite with remote IRIs.
    if (function_exists('ap_masto_local_user_by_account_id') && ap_masto_local_user_by_account_id($accountId)) {
        return;
    }
    // Prefer the IRI that actually holds Creates (Mastodon /ap/users/id over /users/name).
    $aliases = ap_masto_actor_id_aliases($actorId);
    if (!empty($aliases[0])) {
        $actorId = rtrim((string) $aliases[0], '/');
    }
    try {
        $db = ap_db();
        // Drop stale duplicate rows for the same person (old URL-CRC ids + other alias IRIs).
        $aliasRoots = [];
        foreach ($aliases as $a) {
            $a = rtrim((string) $a, '/');
            if ($a !== '' && str_starts_with($a, 'https://')) {
                $aliasRoots[$a] = true;
            }
        }
        $aliasRoots[$actorId] = true;
        foreach (array_keys($aliasRoots) as $a) {
            $del = $db->prepare(
                'DELETE FROM masto_account_actors
                 WHERE (actor_id = ? OR actor_id = ?) AND account_id != ?'
            );
            $del->execute([$a, $a . '/', $accountId]);
        }
        $st = $db->prepare(
            'INSERT INTO masto_account_actors (account_id, actor_id, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(account_id) DO UPDATE SET actor_id = excluded.actor_id, updated_at = excluded.updated_at'
        );
        $st->execute([$accountId, $actorId, ap_db_now()]);
    } catch (Throwable $e) {
        // table may not exist yet on first request before migrate; UNIQUE(actor_id) races
        try {
            $st = ap_db()->prepare(
                'DELETE FROM masto_account_actors WHERE actor_id = ? OR actor_id = ? OR account_id = ?'
            );
            $st->execute([$actorId, $actorId . '/', $accountId]);
            $st = ap_db()->prepare(
                'INSERT INTO masto_account_actors (account_id, actor_id, updated_at) VALUES (?, ?, ?)'
            );
            $st->execute([$accountId, $actorId, ap_db_now()]);
        } catch (Throwable $e2) {
            // ignore
        }
    }
}

/**
 * Same person, different actor IRIs (common on Mastodon: /users/name vs /ap/users/snowflake).
 * Ordered with the IRI that has the most local Create events first.
 *
 * @return list<string>
 */
function ap_masto_actor_id_aliases(string $actorId, bool $refresh = false, bool $strict = false): array
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return $actorId !== '' ? [$actorId] : [];
    }
    static $memo = [];
    if ($refresh) unset($memo[$actorId]);
    if (isset($memo[$actorId])) {
        return $memo[$actorId];
    }
    $host = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?? ''));
    if ($host === '') {
        return $memo[$actorId] = [$actorId, $actorId . '/'];
    }
    // Every remote account card asks for this, and the answer counts the
    // actor's Create events: tens of ms per account, every timeline page.
    // Aliases change about never, so share the answer across requests.
    $redisKey = 'vaak:actor-aliases:v1:' . hash('sha256', $actorId);
    if (!$refresh && !$strict && function_exists('ap_redis_json_get')) {
        $hit = ap_redis_json_get($redisKey);
        $list = is_array($hit) ? ($hit['a'] ?? null) : null;
        if (is_array($list) && $list !== [] && array_is_list($list)) {
            $list = array_values(array_filter($list, 'is_string'));
            if ($list !== []) {
                return $memo[$actorId] = $list;
            }
        }
    }

    $pathUname = '';
    // Include /@user web profiles — suggestions and boosts often store that form,
    // while remote_actors is keyed on /users/user.
    if (preg_match('#/(?:users|ap/users|@)([^/]+)/?$#i', $actorId, $m)) {
        $pathUname = ltrim(rawurldecode($m[1]), '@');
    }

    $uname = '';
    try {
        $st = ap_db()->prepare('SELECT username, host FROM remote_actors WHERE actor_id = ? OR actor_id = ? LIMIT 1');
        $st->execute([$actorId, $actorId . '/']);
        $row = $st->fetch();
        if (is_array($row)) {
            $uname = trim((string) ($row['username'] ?? ''));
            $h = strtolower(trim((string) ($row['host'] ?? '')));
            if ($h !== '') {
                $host = $h;
            }
        }
    } catch (Throwable $e) {
        if ($strict) throw $e;
        // ignore
    }
    if ($uname === '' && $pathUname !== '' && !ctype_digit($pathUname)) {
        $uname = $pathUname;
    }

    $candidates = [$actorId];
    if ($uname !== '') {
        $candidates[] = 'https://' . $host . '/users/' . rawurlencode($uname);
        $candidates[] = 'https://' . $host . '/@' . rawurlencode($uname);
        try {
            $st = ap_db()->prepare(
                'SELECT actor_id FROM remote_actors
                 WHERE lower(COALESCE(host,\'\')) = ? AND lower(COALESCE(username,\'\')) = ?'
            );
            $st->execute([$host, mb_strtolower($uname)]);
            foreach ($st->fetchAll() ?: [] as $r) {
                $aid = rtrim((string) ($r['actor_id'] ?? ''), '/');
                if ($aid !== '') {
                    $candidates[] = $aid;
                }
            }
        } catch (Throwable $e) {
        if ($strict) throw $e;
            // ignore
        }
        try {
            $st = ap_db()->prepare(
                'SELECT actor_id FROM following WHERE lower(COALESCE(host,\'\')) = ?'
            );
            $st->execute([$host]);
            $want = mb_strtolower($uname);
            foreach ($st->fetchAll() ?: [] as $r) {
                $aid = rtrim((string) ($r['actor_id'] ?? ''), '/');
                if ($aid === '') {
                    continue;
                }
                if (preg_match('#/(?:users|@)([^/]+)/?$#i', $aid, $mm)
                    && mb_strtolower(rawurldecode($mm[1])) === $want) {
                    $candidates[] = $aid;
                }
            }
        } catch (Throwable $e) {
        if ($strict) throw $e;
            // ignore
        }
    }

    $scored = [];
    foreach ($candidates as $a) {
        $a = rtrim($a, '/');
        if ($a !== '' && str_starts_with($a, 'https://')) {
            $scored[$a] = 0;
        }
    }
    if (count($scored) > 1) {
        try {
            $ors = [];
            $bind = [];
            foreach (array_keys($scored) as $a) {
                $ors[] = 'actor_id = ? OR actor_id = ?';
                $bind[] = $a;
                $bind[] = $a . '/';
            }
            $st = ap_db()->prepare(
                'SELECT rtrim(actor_id, \'/\') AS aid, COUNT(*) AS c FROM events
                 WHERE type = \'Create\' AND (' . implode(' OR ', $ors) . ')
                 GROUP BY rtrim(actor_id, \'/\')'
            );
            $st->execute($bind);
            foreach ($st->fetchAll() ?: [] as $r) {
                $aid = rtrim((string) ($r['aid'] ?? ''), '/');
                if (isset($scored[$aid])) {
                    $scored[$aid] = (int) ($r['c'] ?? 0);
                }
            }
        } catch (Throwable $e) {
        if ($strict) throw $e;
            // ignore
        }
        arsort($scored, SORT_NUMERIC);
    }

    $ordered = [];
    foreach (array_keys($scored) as $a) {
        $ordered[] = $a;
        $ordered[] = $a . '/';
    }
    $ordered = array_values(array_unique($ordered));
    // Memo under every alias root so /users/name and /ap/users/id share one result.
    foreach ($ordered as $a) {
        $root = rtrim($a, '/');
        if ($root !== '') {
            $memo[$root] = $ordered;
        }
    }
    if (!$strict && function_exists('ap_redis_json_set')) {
        // VAAK_ACTOR_ALIASES_CACHE_SECS (default 6 h).
        $ttl = getenv('VAAK_ACTOR_ALIASES_CACHE_SECS');
        $ttl = ($ttl === false || trim((string) $ttl) === '') ? 21600 : max(1, min(604800, (int) $ttl));
        ap_redis_json_set($redisKey, ['a' => $ordered], $ttl);
    }
    return $memo[$actorId] = $ordered;
}

/** Resolve a Mastodon account id back to an actor URL (best-effort scan). */
function ap_masto_actor_id_from_account_id(string $accountId): ?string
{
    $local = function_exists('ap_masto_local_user_by_account_id')
        ? ap_masto_local_user_by_account_id($accountId)
        : null;
    if (is_array($local)) {
        $aid = rtrim((string) ($local['actor_id'] ?? ''), '/');
        if ($aid !== '') {
            return $aid;
        }
        $key = strtolower(trim((string) ($local['actor_key'] ?? '')));
        if ($key !== '') {
            return 'https://mkultra.monster/users/' . $key;
        }
    }
    $pending = $GLOBALS['ap_masto_acct_actor_pending'][$accountId] ?? '';
    if ($pending !== '') {
        $aliases = ap_masto_actor_id_aliases($pending);
        return $aliases[0] ?? $pending;
    }
    // One answer per id per Mastodon API request (cards ask again and again).
    // Long-running CLI workers skip the memo so they never hold stale misses.
    static $memo = [];
    $useMemo = isset($GLOBALS['ap_masto_req']) && is_array($GLOBALS['ap_masto_req']);
    if ($useMemo && array_key_exists($accountId, $memo)) {
        return $memo[$accountId];
    }
    if (!$useMemo) {
        $memo = [];
    }
    try {
        $st = ap_db()->prepare('SELECT actor_id FROM masto_account_actors WHERE account_id = ?');
        $st->execute([$accountId]);
        $row = $st->fetch();
        if (is_array($row) && !empty($row['actor_id'])) {
            $aid = rtrim((string) $row['actor_id'], '/');
            // Prefer the alias that actually holds Creates (Mastodon /users/name vs /ap/users/id)
            $aliases = ap_masto_actor_id_aliases($aid);
            return $memo[$accountId] = ($aliases[0] ?? $aid);
        }
    } catch (Throwable $e) {
        // fall through
    }
    // The scan below reads every remote actor. An id it could not resolve
    // stays unresolved for a while instead of rescanning on every card.
    $missKey = 'vaak:masto:acct-actor-miss:v1:' . $accountId;
    if (function_exists('ap_redis_json_get') && ((ap_redis_json_get($missKey) ?? [])['miss'] ?? 0) === 1) {
        return $memo[$accountId] = null;
    }
    $candidates = [];
    foreach (ap_db()->query('SELECT actor_id FROM remote_actors')->fetchAll() as $r) {
        $candidates[] = (string) $r['actor_id'];
    }
    foreach (ap_following_list() as $r) {
        $candidates[] = (string) ($r['actor_id'] ?? '');
    }
    foreach (ap_followers_list() as $r) {
        $candidates[] = (string) ($r['actor_id'] ?? '');
    }
    foreach (ap_dm_conversations(100) as $c) {
        $candidates[] = (string) $c['peer_actor_id'];
    }
    // Do not scan/group the entire events table here. This resolver is used
    // while serializing mobile timeline cards, and an unresolved remote ID
    // would otherwise turn every Home request into a multi-second full-table
    // scan. Persisted account mappings, remote actors, follows, and DMs cover
    // the normal cases; unresolved IDs can safely remain unresolved for the
    // API response and be hydrated later.
    $seen = [];
    foreach ($candidates as $a) {
        $a = rtrim(trim($a), '/');
        if ($a === '' || isset($seen[$a])) {
            continue;
        }
        $seen[$a] = true;
        if (ap_masto_remote_account_id($a) === $accountId) {
            ap_masto_account_actor_remember($accountId, $a);
            return $memo[$accountId] = $a;
        }
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($missKey, ['miss' => 1], ap_masto_acct_actor_miss_secs());
    }
    return $memo[$accountId] = null;
}

/** How long an account id the actor scan could not resolve skips the scan. */
function ap_masto_acct_actor_miss_secs(): int
{
    $v = getenv('VAAK_MASTO_ACCT_ACTOR_MISS_SECS');
    return ($v !== false && $v !== '' && is_numeric($v)) ? max(0, (int) $v) : 600;
}

/**
 * Guess an actor URL from a status/object URL (for reply mention metadata).
 */
function ap_masto_actor_url_from_object_url(string $objectUrl): ?string
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    if (preg_match('#^(https://[^/]+)/users/([^/]+)/(?:statuses|notes|objects)/#i', $objectUrl, $m)) {
        return $m[1] . '/users/' . rawurlencode(rawurldecode($m[2]));
    }
    if (preg_match('#^(https://[^/]+)/@([^/]+)/(?:statuses/)?[A-Za-z0-9_-]+#i', $objectUrl, $m)) {
        return $m[1] . '/users/' . rawurlencode(rawurldecode($m[2]));
    }
    // GoToSocial / some Akkoma: /ap/users/{id}/statuses/{id}
    if (preg_match('#^(https://[^/]+)/ap/users/([^/]+)/(?:statuses|notes)/#i', $objectUrl, $m)) {
        return $m[1] . '/ap/users/' . rawurlencode(rawurldecode($m[2]));
    }
    // Pleroma-style /objects/… — cannot guess actor from URL alone
    if (preg_match('#^(https://[^/]+)/notice/[A-Za-z0-9_-]+#i', $objectUrl, $m)) {
        return null;
    }
    if (preg_match('#^(https://[^/]+)/notes/[A-Za-z0-9_-]+#i', $objectUrl, $m)) {
        // Misskey-style note without username in path — unknown actor
        return null;
    }
    return null;
}

/**
 * Resolve a Bluesky-style handle (alice.bsky.social / custom.domain) to a Bridgy
 * ActivityPub actor URL via remote_actors cache. Does not invent fake AP URLs.
 */
function ap_masto_resolve_bsky_handle_actor(string $handle): ?string
{
    $handle = strtolower(ltrim(trim($handle), '@'));
    if ($handle === '' || !str_contains($handle, '.') || str_ends_with($handle, '.brid.gy')) {
        return null;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id FROM remote_actors
             WHERE lower(username) = ?
               AND (host LIKE '%.brid.gy' OR host = 'brid.gy' OR actor_id LIKE 'https://bsky.brid.gy/%')
             ORDER BY updated_at DESC LIMIT 1"
        );
        $st->execute([$handle]);
        $aid = rtrim((string) ($st->fetchColumn() ?: ''), '/');
        if ($aid !== '' && str_starts_with($aid, 'https://')) {
            return $aid;
        }
        // Also accept any cached actor with that preferredUsername (non-Bridgy rare)
        $st2 = ap_db()->prepare(
            'SELECT actor_id FROM remote_actors WHERE lower(username) = ? ORDER BY updated_at DESC LIMIT 1'
        );
        $st2->execute([$handle]);
        $aid2 = rtrim((string) ($st2->fetchColumn() ?: ''), '/');
        if ($aid2 !== '' && str_starts_with($aid2, 'https://')) {
            return $aid2;
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

/**
 * Mastodon Mention entity for an actor URL.
 *
 * @return array{id:string,username:string,url:string,acct:string}
 */
function ap_masto_mention_from_actor(string $actorId): array
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === 'https://mkultra.monster/users/cmdr_nova'
        || str_starts_with($actorId, 'https://mkultra.monster/users/cmdr_nova/')) {
        return [
            'id' => '1',
            'username' => 'cmdr_nova',
            'url' => 'https://mkultra.monster/users/cmdr_nova',
            'acct' => 'cmdr_nova',
        ];
    }
    $acct = ap_masto_remote_account($actorId, false, true);
    // Prefer ActivityPub actor IRI for mention.url (VAAK remote_profile / follow).
    // account.url may be a Bluesky web profile for Bridgy — that must not replace the AP id.
    $mentionUrl = (string) ($acct['uri'] ?? $actorId);
    if ($mentionUrl === '' || !str_starts_with($mentionUrl, 'https://')) {
        $mentionUrl = $actorId !== '' ? $actorId : (string) ($acct['url'] ?? '');
    }
    return [
        'id' => (string) ($acct['id'] ?? ap_masto_remote_account_id($actorId)),
        'username' => (string) ($acct['username'] ?? 'user'),
        'url' => $mentionUrl,
        'acct' => (string) ($acct['acct'] ?? 'user'),
    ];
}

/**
 * Mastodon Tag entity URL for Ice Cubes / clients (opens /api/v1/timelines/tag/:name).
 */
function ap_masto_tag_url(string $name): string
{
    $name = function_exists('ap_masto_normalize_tag_name')
        ? ap_masto_normalize_tag_name($name)
        : mb_strtolower(ltrim(trim($name), '#'));
    return 'https://mkultra.monster/tags/' . rawurlencode($name);
}

/**
 * Linkify #hashtags in already-escaped plain text (no HTML tags yet).
 * Returns [escapedHtmlFragment, tags[]].
 *
 * @return array{0:string,1:list<array{name:string,url:string}>}
 */
function ap_masto_linkify_hashtags_escaped(string $escaped): array
{
    /** @var array<string,array{name:string,url:string}> $byName */
    $byName = [];
    $out = preg_replace_callback(
        '/(^|[^A-Za-z0-9_&\/%])#([\p{L}\p{N}_]{1,100})/u',
        static function (array $m) use (&$byName): string {
            $raw = $m[2];
            // Mastodon only links a tag with at least one letter, so "#842" stays text.
            // A /tags/842 link makes Ice Cubes embed GET /api/v1/statuses/842 as a quote.
            if (preg_match('/\p{L}/u', $raw) !== 1) {
                return $m[0];
            }
            $norm = function_exists('ap_masto_normalize_tag_name')
                ? ap_masto_normalize_tag_name($raw)
                : mb_strtolower($raw);
            if ($norm === '') {
                return $m[0];
            }
            $url = ap_masto_tag_url($norm);
            $byName[$norm] = ['name' => $norm, 'url' => $url];
            // Mastodon-shaped markup so Ice Cubes treats it as a tag, not a normal link
            $link = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
                . '" class="mention hashtag" rel="tag">#<span>'
                . htmlspecialchars($raw, ENT_QUOTES, 'UTF-8') . '</span></a>';
            return $m[1] . $link;
        },
        $escaped
    );
    return [is_string($out) ? $out : $escaped, array_values($byName)];
}

/**
 * Linkify #hashtags inside existing HTML (protects <a>…</a>). Also returns tags[].
 *
 * @return array{html:string,tags:list<array{name:string,url:string}>}
 */
function ap_masto_linkify_hashtags_in_html(string $html): array
{
    if ($html === '' || !str_contains($html, '#')) {
        return ['html' => $html, 'tags' => []];
    }
    // Already has Mastodon hashtag links — just harvest tags[] from them / plain text
    if (str_contains($html, 'class="mention hashtag"') || str_contains($html, "class='mention hashtag'")) {
        // Older stored HTML may still link digit-only tags; unwrap them back to text.
        $html = preg_replace_callback(
            '#<a\b[^>]*\bhref=["\']https://mkultra\.monster/tags/[0-9_]+["\'][^>]*>(.*?)</a>#isu',
            static fn(array $m): string => strip_tags($m[1]),
            $html
        ) ?? $html;
        $tags = [];
        if (preg_match_all('#https://mkultra\.monster/tags/([^"\s]+)#i', $html, $tm)) {
            foreach ($tm[1] as $t) {
                $n = ap_masto_normalize_tag_name(rawurldecode((string) $t));
                if ($n !== '' && preg_match('/\p{L}/u', $n) === 1) {
                    $tags[$n] = ['name' => $n, 'url' => ap_masto_tag_url($n)];
                }
            }
        }
        if (!$tags) {
            $plain = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', $plain, $pm)) {
                foreach ($pm[1] as $t) {
                    $n = ap_masto_normalize_tag_name((string) $t);
                    if ($n !== '' && preg_match('/\p{L}/u', $n) === 1) {
                        $tags[$n] = ['name' => $n, 'url' => ap_masto_tag_url($n)];
                    }
                }
            }
        }
        return ['html' => $html, 'tags' => array_values($tags)];
    }

    $placeholders = [];
    $protected = preg_replace_callback(
        '#<a\b[^>]*>.*?</a>#isu',
        static function (array $m) use (&$placeholders): string {
            $key = "\x01A" . count($placeholders) . "\x01";
            $placeholders[$key] = $m[0];
            return $key;
        },
        $html
    );
    if (!is_string($protected)) {
        $protected = $html;
    }
    // Also protect bare URLs so #fragments aren't treated as tags
    $protected = preg_replace_callback(
        '#https?://[^\s<]+#iu',
        static function (array $m) use (&$placeholders): string {
            $key = "\x01U" . count($placeholders) . "\x01";
            $placeholders[$key] = $m[0];
            return $key;
        },
        $protected
    ) ?? $protected;

    [$linked, $tags] = ap_masto_linkify_hashtags_escaped($protected);
    if ($placeholders) {
        $keys = array_keys($placeholders);
        usort($keys, static fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($keys as $key) {
            $linked = str_replace($key, $placeholders[$key], $linked);
        }
    }
    return ['html' => $linked, 'tags' => $tags];
}

/**
 * Build Mastodon-style HTML content + mentions[] + tags[] (Ice Cubes needs these for
 * clickable @handles / #hashtags and “replying to @user”).
 *
 * @param list<string> $extraActorIds Actor URLs to always include (e.g. reply parent author)
 * @return array{content:string,mentions:list<array{id:string,username:string,url:string,acct:string}>,tags:list<array{name:string,url:string}>}
 */
/**
 * Repair corrupted "@#tag@host" plain text produced when hashtag links were
 * mistaken for user mentions during HTML→plain conversion.
 */
function ap_masto_repair_at_hash_tags(string $text): string
{
    if ($text === '' || !str_contains($text, '@#')) {
        return $text;
    }
    // @#gaming@mastodon.social → #gaming
    $text = preg_replace('/@#([\p{L}\p{N}_]+)@(?:[a-z0-9.-]+\.[a-z]{2,})/iu', '#$1', $text) ?? $text;
    // @#gaming → #gaming
    $text = preg_replace('/@#([\p{L}\p{N}_]+)/u', '#$1', $text) ?? $text;
    return $text;
}

function ap_masto_content_with_mentions(string $plainText, array $extraActorIds = []): array
{
    $plainText = html_entity_decode($plainText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (function_exists('ap_normalize_bridgy_plain_mentions')) {
        $plainText = ap_normalize_bridgy_plain_mentions($plainText);
    }
    $plainText = ap_masto_repair_at_hash_tags($plainText);
    /** @var array<string,array{id:string,username:string,url:string,acct:string}> $byAcct */
    $byAcct = [];

    foreach ($extraActorIds as $actorId) {
        if (!is_string($actorId) || $actorId === '') {
            continue;
        }
        $m = ap_masto_mention_from_actor($actorId);
        $key = strtolower($m['acct']);
        $byAcct[$key] = $m;
    }

    // Heal legacy unglue damage: "@user@infosec.exchang e" → "@user@infosec.exchange"
    // (old regex treated trailing TLD letters as a glued word).
    for ($i = 0; $i < 8; $i++) {
        $healed = preg_replace(
            '/(@[\w]+@(?:[a-z0-9-]+\.)+[a-z]{2,})\s([a-z])(?=\s|@|$|[^\w])/u',
            '$1$2',
            $plainText
        );
        if (!is_string($healed) || $healed === $plainText) {
            break;
        }
        $plainText = $healed;
    }

    // Unglue "@userHello" using known reply-parent usernames before parsing
    $knownUsers = [];
    foreach ($byAcct as $m) {
        $knownUsers[] = (string) $m['username'];
    }
    if (function_exists('ap_plain_unglue_mentions')) {
        $plainText = ap_plain_unglue_mentions($plainText, $knownUsers);
    }
    // Wafrn glues the next word onto @user@mkultra.monster — split before host parse.
    $plainText = ap_masto_unglue_host_mentions($plainText);
    // Opportunistic split of glued bare @handles via known actors ("@ElizafoxIf")
    $plainText = ap_masto_unglue_bare_handles($plainText);

    // @user@host in the body
    if (preg_match_all('/(^|[^A-Za-z0-9_])@([A-Za-z0-9_]+)@([a-z0-9.-]+\.[a-z]{2,})/u', $plainText, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $hit) {
            $user = $hit[2];
            $host = strtolower($hit[3]);
            $acctFull = $user . '@' . $host;
            $acctKey = strtolower($acctFull);
            if (isset($byAcct[$acctKey])) {
                continue;
            }
            $actor = 'https://' . $host . '/users/' . rawurlencode($user);
            $resolved = ap_masto_mention_from_actor($actor);
            // Keep the written @user@host as acct so linkify wraps the whole
            // handle. Local actors otherwise collapse to bare username and leave
            // "@mkultra.monster" sitting outside the link.
            $resolved['acct'] = $acctFull;
            $resolved['username'] = $user;
            $byAcct[$acctKey] = $resolved;
        }
    }

    // Bluesky-style @handle.domain (Bridgy / ATProto). The lookahead rejects a
    // partial handle ("@kevinr.free" out of "@kevinr.free-dissociation.com")
    // but still allows a sentence-ending period.
    if (preg_match_all('/(^|[^A-Za-z0-9_@])@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})(?![A-Za-z0-9@-]|\.[A-Za-z0-9])/u', $plainText, $bb, PREG_SET_ORDER)) {
        foreach ($bb as $hit) {
            $handle = strtolower($hit[2]);
            if (isset($byAcct[$handle])) {
                continue;
            }
            $covered = false;
            foreach ($byAcct as $m) {
                if (strtolower((string) $m['username']) === $handle || strtolower((string) $m['acct']) === $handle) {
                    $covered = true;
                    break;
                }
            }
            if ($covered) {
                continue;
            }
            $actor = ap_masto_resolve_bsky_handle_actor($handle);
            if ($actor !== null) {
                $byAcct[$handle] = ap_masto_mention_from_actor($actor);
            }
        }
    }

    // Bare @user at start / after whitespace — resolve via known actors or recent events.
    // Never treat the first label of a dotted Bluesky handle as a bare username:
    // "@kevinr.free-dissociation.com" must not resolve to some fediverse @kevinr.
    if (preg_match_all('/(^|[^A-Za-z0-9_@])@([A-Za-z0-9_]{2,32})(?![A-Za-z0-9_@-]|\.[A-Za-z0-9])/u', $plainText, $bm, PREG_SET_ORDER)) {
        foreach ($bm as $hit) {
            $user = $hit[2];
            $userKey = strtolower($user);
            // Already covered as user@host?
            $covered = false;
            foreach ($byAcct as $m) {
                if (strtolower((string) $m['username']) === $userKey) {
                    $covered = true;
                    break;
                }
            }
            if ($covered) {
                continue;
            }
            $resolved = ap_masto_resolve_bare_username($user);
            if ($resolved !== null) {
                $byAcct[strtolower($resolved['acct'])] = $resolved;
            }
        }
    }

    $mentions = array_values($byAcct);
    $placeholders = [];

    // Escape then re-inject mention links
    $escaped = htmlspecialchars($plainText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($mentions) {
        // Longer accts first so @user@host beats partials
        usort($mentions, static fn ($a, $b) => strlen($b['acct']) <=> strlen($a['acct']));
        // Pass 1: full @user@host only — never bare str_replace (nests inside full handles).
        foreach ($mentions as $m) {
            $acct = (string) $m['acct'];
            if (!str_contains($acct, '@')) {
                continue;
            }
            $user = (string) $m['username'];
            $url = htmlspecialchars((string) $m['url'], ENT_QUOTES, 'UTF-8');
            $needleFull = '@' . htmlspecialchars($acct, ENT_QUOTES, 'UTF-8');
            $acctParts = explode('@', $acct, 2);
            $labelUser = htmlspecialchars((string) ($acctParts[0] !== '' ? $acctParts[0] : $user), ENT_QUOTES, 'UTF-8');
            $labelHost = htmlspecialchars((string) ($acctParts[1] ?? ''), ENT_QUOTES, 'UTF-8');
            $link = '<span class="h-card"><a href="' . $url . '" class="u-url mention">@<span>'
                . $labelUser . '</span>@<span>' . $labelHost . '</span></a></span>';
            $escaped = str_replace($needleFull, $link, $escaped);
        }

        // Protect already-built mention cards / hrefs so bare @user replace
        // cannot nest HTML inside https://host/@user URLs (Ice Cubes then shows raw tags).
        $placeholders = [];
        $escaped = preg_replace_callback(
            '#<span class="h-card">.*?</span>#su',
            static function (array $m) use (&$placeholders): string {
                $key = "\x01M" . count($placeholders) . "\x01";
                $placeholders[$key] = $m[0];
                return $key;
            },
            $escaped
        ) ?? $escaped;

        // Bare @user when it matches a known mention username uniquely
        $byUser = [];
        foreach ($mentions as $m) {
            $u = strtolower((string) $m['username']);
            if (!isset($byUser[$u])) {
                $byUser[$u] = $m;
            } elseif (is_array($byUser[$u]) && str_contains((string) $byUser[$u]['acct'], '@') && !str_contains((string) $m['acct'], '@')) {
                $byUser[$u] = $m;
            } elseif (is_array($byUser[$u]) && (string) $byUser[$u]['url'] !== (string) $m['url']) {
                $byUser[$u] = false; // ambiguous
            }
        }
        foreach ($byUser as $u => $m) {
            if (!is_array($m)) {
                continue;
            }
            $url = htmlspecialchars((string) $m['url'], ENT_QUOTES, 'UTF-8');
            $uname = htmlspecialchars((string) $m['username'], ENT_QUOTES, 'UTF-8');
            $link = '<span class="h-card"><a href="' . $url . '" class="u-url mention">@<span>'
                . $uname . '</span></a></span>';
            // Don't match @user inside URLs (…/@user), emails, or @user@host
            $escaped = preg_replace(
                '/(^|[^A-Za-z0-9_\/])@' . preg_quote($uname, '/') . '(?![A-Za-z0-9_.@])/u',
                '$1' . $link,
                $escaped
            ) ?? $escaped;
        }

        // Re-protect mention cards (incl. bare-@ pass) while we linkify URLs/hashtags,
        // so we never rewrite https:// inside existing href="..." attributes.
        $escaped = preg_replace_callback(
            '#<span class="h-card">.*?</span>#su',
            static function (array $m) use (&$placeholders): string {
                $key = "\x01M" . count($placeholders) . "\x01";
                $placeholders[$key] = $m[0];
                return $key;
            },
            $escaped
        ) ?? $escaped;
    }

    // Protect remaining HTML tags (safety) then turn bare URLs into <a href>.
    $tagHold = [];
    $escaped = preg_replace_callback(
        '/<[^>]+>/u',
        static function (array $m) use (&$tagHold): string {
            $key = "\x01T" . count($tagHold) . "\x01";
            $tagHold[$key] = $m[0];
            return $key;
        },
        $escaped
    ) ?? $escaped;

    $urlHold = [];
    $escaped = preg_replace_callback(
        '#https?://[^\s<]+#iu',
        static function (array $m) use (&$urlHold): string {
            $raw = $m[0];
            // Trailing punctuation often sits after the URL in prose.
            $trimmed = rtrim($raw, '.,);]!?\'"');
            $trail = substr($raw, strlen($trimmed));
            $url = html_entity_decode($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $key = "\x01U" . count($urlHold) . "\x01";
            $urlHold[$key] = '<a href="' . $href . '" target="_blank" rel="nofollow noopener noreferrer">'
                . $trimmed . '</a>' . $trail;
            return $key;
        },
        $escaped
    ) ?? $escaped;
    [$escaped, $tags] = ap_masto_linkify_hashtags_escaped($escaped);
    if ($urlHold) {
        $escaped = str_replace(array_keys($urlHold), array_values($urlHold), $escaped);
    }
    if ($tagHold) {
        $escaped = str_replace(array_keys($tagHold), array_values($tagHold), $escaped);
    }
    if (!empty($placeholders)) {
        $escaped = str_replace(array_keys($placeholders), array_values($placeholders), $escaped);
    }

    // Mastodon-style: blank lines → separate <p>; single newlines → <br>.
    // Never wrap the whole post in one <p> with <br><br> — remotes render that as huge gaps.
    $escaped = str_replace(["\r\n", "\r"], "\n", $escaped);
    $parts = preg_split("/\n{2,}/", $escaped);
    if (!is_array($parts) || $parts === []) {
        $parts = [$escaped];
    }
    $blocks = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $blocks[] = '<p>' . nl2br($part, false) . '</p>';
    }
    $html = $blocks !== [] ? implode("\n", $blocks) : '<p></p>';
    if (function_exists('ap_normalize_status_html')) {
        $html = ap_normalize_status_html($html);
    }

    return [
        'content' => $html,
        'mentions' => array_values($byAcct),
        'tags' => $tags,
    ];
}

/**
 * Split glued bare handles when a known username is a prefix ("@ElizafoxIf" → "@Elizafox If").
 * Won't touch real camelCase usernames that resolve as a whole ("@CactuarJoe").
 */
function ap_masto_unglue_bare_handles(string $text): string
{
    if ($text === '' || !str_contains($text, '@')) {
        return $text;
    }
    // Only bare @user tokens — never touch @user@host (negative lookahead for @)
    // or Bluesky-style @handle.domain (negative lookahead for '.').
    // Without the @ lookahead, "@aliceamour@beige.party" was split into
    // "@alice amour@…" whenever a shorter bare username like "alice" existed
    // in the actor cache. Without the '.' lookahead, "@jackvalinsky.com" was
    // matched as "@jackvalinsky" and then prefix-split on "jac" (social.lol).
    return preg_replace_callback(
        '/(^|[^\w@])@([A-Za-z][\w]{1,40})(?![@\w.])/u',
        static function (array $m): string {
            $token = $m[2];
            // Real camelCase / multi-cap handles that exist as-is
            if (ap_masto_resolve_bare_username($token) !== null) {
                return $m[0];
            }
            // Longest prefix that resolves, with a glued remainder
            $len = mb_strlen($token);
            for ($n = $len - 1; $n >= 2; $n--) {
                $prefix = mb_substr($token, 0, $n);
                $rest = mb_substr($token, $n);
                if ($rest === '' || !preg_match('/^[\p{L}\p{N}]/u', $rest)) {
                    continue;
                }
                // Don't invent splits that leave a host-looking remainder ("amour@beige.party")
                if (str_contains($rest, '@')) {
                    continue;
                }
                // Don't invent splits that look like a domain was glued on.
                if (str_contains($rest, '.')) {
                    continue;
                }
                // Underscores belong to handles, never to a glued prose word:
                // "@shana_flux" must not become "@sha na_flux".
                if (str_contains($rest, '_') || str_ends_with($prefix, '_')) {
                    continue;
                }
                if (ap_masto_resolve_bare_username($prefix) !== null) {
                    return $m[1] . '@' . $prefix . ' ' . $rest;
                }
            }
            return $m[0];
        },
        $text
    ) ?? $text;
}

/**
 * Wafrn (and some other writers) glue the next word onto a full @user@host
 * mention: "@cmdr_nova@mkultra.monsterone more" / "@user@hostaudio posts".
 * Split known hosts back out so linkify can wrap the whole real handle.
 *
 * @param list<string> $extraHosts Optional extra hosts to protect (lowercase).
 */
function ap_masto_unglue_host_mentions(string $text, array $extraHosts = []): string
{
    if ($text === '' || !str_contains($text, '@')) {
        return $text;
    }
    $hosts = [];
    foreach ($extraHosts as $h) {
        $h = strtolower(trim((string) $h));
        if ($h !== '' && str_contains($h, '.')) {
            $hosts[$h] = true;
        }
    }
    $actorId = '';
    if (function_exists('ap_masto_session_actor_id')) {
        $actorId = (string) ap_masto_session_actor_id();
    }
    if ($actorId === '' && !empty($GLOBALS['vaak_actor_id'])) {
        $actorId = (string) $GLOBALS['vaak_actor_id'];
    }
    if ($actorId === '' && function_exists('ap_db_cmdr_nova_user_id') && function_exists('ap_db_owner_actor_id_for_user_id')) {
        $actorId = (string) ap_db_owner_actor_id_for_user_id(ap_db_cmdr_nova_user_id());
    }
    $localHost = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?? ''));
    if ($localHost !== '') {
        $hosts[$localHost] = true;
    }
    // Always protect this instance host even if session actor is unset.
    $hosts['mkultra.monster'] = true;

    // Longest hosts first so mkultra.monster beats mkultra.mon
    $hostList = array_keys($hosts);
    usort($hostList, static fn ($a, $b) => strlen($b) <=> strlen($a));
    foreach ($hostList as $host) {
        $text = preg_replace(
            '/(^|[^A-Za-z0-9_])(@[A-Za-z0-9_]+@' . preg_quote($host, '/') . ')([\p{L}\p{N}][\p{L}\p{N}_-]*)(?=[\s[:punct:]]|$)/u',
            '$1$2 $3',
            $text
        ) ?? $text;
    }
    return $text;
}

/**
 * Best-effort resolve @user (no host) to a Mention via reply context / recent actors.
 *
 * @return array{id:string,username:string,url:string,acct:string}|null
 */
function ap_masto_resolve_bare_username(string $username): ?array
{
    static $cache = [];
    $username = trim($username);
    if ($username === '') {
        return null;
    }
    $needle = strtolower($username);
    if (array_key_exists($needle, $cache)) {
        return $cache[$needle];
    }
    if ($needle === 'cmdr_nova') {
        return $cache[$needle] = ap_masto_mention_from_actor('https://mkultra.monster/users/cmdr_nova');
    }
    try {
        // A bare @user written on VAAK names the local account first. Checking
        // remote_actors first sent @radio to some other server's "radio".
        if (preg_match('/^[A-Za-z0-9_]{2,32}$/', $username)
            && function_exists('ap_local_user_by_username')) {
            $local = ap_local_user_by_username($username);
            if (is_array($local) && !empty($local['actor_id'])) {
                return $cache[$needle] = ap_masto_mention_from_actor((string) $local['actor_id']);
            }
        }
        // Then remote_actors exact username (indexed). Never LIKE-scan events —
        // that was a multi-second seq scan on every unknown @bare handle in timelines.
        $st = ap_db()->prepare(
            'SELECT actor_id FROM remote_actors WHERE lower(username) = ? ORDER BY updated_at DESC LIMIT 3'
        );
        $st->execute([$needle]);
        $rows = $st->fetchAll();
        if (count($rows) >= 1) {
            // If multiple hosts share the username, still use the most recently updated
            return $cache[$needle] = ap_masto_mention_from_actor((string) $rows[0]['actor_id']);
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $cache[$needle] = null;
}

function ap_masto_account_by_id(string $accountId): ?array
{
    if ($accountId === '1') {
        // Stable id for cmdr_nova — not "whoever is logged into VAAK"
        try {
            $st = ap_db()->prepare(
                "SELECT * FROM ap_users WHERE actor_key = 'cmdr_nova' AND disabled_at IS NULL LIMIT 1"
            );
            $st->execute();
            $row = $st->fetch();
            if (is_array($row)) {
                return ap_masto_account_from_user($row);
            }
        } catch (Throwable $e) {
            // fall through
        }
        $prevKey = $GLOBALS['vaak_actor_key'] ?? null;
        $GLOBALS['vaak_actor_key'] = 'cmdr_nova';
        $GLOBALS['vaak_actor_id'] = 'https://mkultra.monster/users/cmdr_nova';
        $acct = ap_masto_account();
        if ($prevKey === null) {
            unset($GLOBALS['vaak_actor_key'], $GLOBALS['vaak_actor_id']);
        } else {
            $GLOBALS['vaak_actor_key'] = $prevKey;
        }
        return $acct;
    }
    // Local VAAK user by ap_users.id
    if (ctype_digit($accountId) && (int) $accountId > 1) {
        try {
            $st = ap_db()->prepare(
                'SELECT * FROM ap_users WHERE id = ? AND disabled_at IS NULL LIMIT 1'
            );
            $st->execute([(int) $accountId]);
            $row = $st->fetch();
            if (is_array($row)) {
                return ap_masto_account_from_user($row);
            }
        } catch (Throwable $e) {
            // fall through to remote
        }
    }
    $actor = ap_masto_actor_id_from_account_id($accountId);
    if ($actor === null) {
        return null;
    }
    if (preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', rtrim($actor, '/'), $m)) {
        try {
            $st = ap_db()->prepare(
                'SELECT * FROM ap_users WHERE lower(actor_key) = ? AND disabled_at IS NULL LIMIT 1'
            );
            $st->execute([strtolower($m[1])]);
            $row = $st->fetch();
            if (is_array($row)) {
                return ap_masto_account_from_user($row);
            }
        } catch (Throwable $e) {
            // fall through
        }
    }
    return ap_masto_remote_account($actor);
}

/**
 * Background-warm a quote target so timeline quote cards can show full text,
 * media, and link previews without blocking compose/paint.
 */
function ap_quote_target_warm_async(string $objectUrl): void
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return;
    }
    // Skip ordinary web links that were mis-extracted from QT bodies.
    if (function_exists('ap_url_looks_like_status_object')
        && !ap_url_looks_like_status_object($objectUrl)) {
        return;
    }
    // Already known missing/deleted — don't respawn warm workers.
    if (function_exists('ap_object_target_unavailable_reason')
        && ap_object_target_unavailable_reason($objectUrl) !== null) {
        return;
    }
    if (function_exists('ap_bsky_at_uri_from_any_url') && ap_bsky_at_uri_from_any_url($objectUrl) !== null) {
        if (function_exists('ap_bsky_post_preview_warm_enqueue')) {
            $owner = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
            ap_bsky_post_preview_warm_enqueue($objectUrl, $owner);
        }
        return;
    }
    $lockPath = sys_get_temp_dir() . '/vaak-quote-warm-' . hash('sha256', $objectUrl) . '.lock';
    $lock = @fopen($lockPath, 'c+');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return;
    }
    // Cooldown: skip re-spawn if we already kicked a warm in the last 90s
    // (worker may still be fetching; Home paints this URL on every scroll).
    $prev = 0;
    $lockStat = @fstat($lock);
    if (is_array($lockStat) && isset($lockStat['size']) && (int) $lockStat['size'] > 0) {
        rewind($lock);
        $prev = (int) trim((string) @stream_get_contents($lock));
    }
    $now = time();
    if ($prev > 0 && ($now - $prev) < 90) {
        flock($lock, LOCK_UN);
        fclose($lock);
        return;
    }
    ftruncate($lock, 0);
    rewind($lock);
    @fwrite($lock, (string) $now);
    fflush($lock);
    // The job runner, when it is up, replaces the nohup below.
    if (function_exists('ap_jobs_enqueue') && ap_jobs_enqueue('quote-target-warm', [$objectUrl])) {
        flock($lock, LOCK_UN);
        fclose($lock);
        return;
    }
    $php = function_exists('ap_php_cli_binary') ? ap_php_cli_binary() : '/usr/bin/php';
    // Belt-and-suspenders: never hand a worker to php-fpm (prints Usage, no work).
    if ($php === '' || str_contains($php, 'php-fpm')) {
        $php = is_executable('/usr/bin/php8.3') ? '/usr/bin/php8.3'
            : (is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php');
    }
    $worker = __DIR__ . '/ap-quote-target-warm.php';
    if (!is_file($worker) || !is_string($php) || $php === '') {
        flock($lock, LOCK_UN);
        fclose($lock);
        return;
    }
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($worker)
        . ' ' . escapeshellarg($objectUrl)
        . ' >>/tmp/vaak-quote-warm.log 2>&1 </dev/null &';
    @exec($cmd);
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * Fetch a remote Note (if missing) and cache it as an events row for threading.
 *
 * @return array<string,mixed>|null events row
 */
/**
 * True for a stored remote Create that still shows Wafrn's 3D model notice but
 * has no .glb in media_urls (ingested before VAAK kept model attachments).
 */
function ap_masto_event_needs_model_backfill(array $row): bool
{
    $summary = (string) ($row['summary'] ?? '');
    if (!preg_match('/View this post on \S+ to see the 3D model/i', $summary)) {
        return false;
    }
    $media = (string) ($row['media_urls'] ?? '');
    return !preg_match('/\.(glb|gltf)(?:["?#]|$)/i', $media);
}

/**
 * Post URLs that never serve an ActivityPub document: the Bluesky app's
 * pages (a Bluesky parent is read from the AppView, ap-bsky.php) and Nostr
 * gateways (njump.me).
 */
function ap_masto_url_has_no_as2(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return in_array($host, ['bsky.app', 'www.bsky.app', 'njump.me'], true);
}

function ap_masto_ensure_remote_note_event(string $objectUrl): ?array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    // Never treat local notes as remote events
    if (ap_masto_local_note_actor_id($objectUrl) !== null
        || preg_match('#^https://mkultra\.monster/users/[A-Za-z0-9_]+/#', $objectUrl)) {
        return null;
    }
    $existing = function_exists('ap_event_by_object_id') ? ap_event_by_object_id($objectUrl) : null;
    // PeerTube also emits View events for the same video URL. A generic latest
    // lookup can therefore hide the older authoritative Create/Update row.
    $isPeerTubeObject = (bool) preg_match('#/(?:videos/watch|w)/[^/]+$#i', $objectUrl);
    if ($isPeerTubeObject) {
        try {
            $pst = ap_db()->prepare(
                "SELECT * FROM events
                 WHERE (object_id = ? OR object_id = ?)
                   AND type IN ('Create', 'Update')
                   AND action_taken IN ('log', 'local_observe')
                 ORDER BY CASE type WHEN 'Create' THEN 0 ELSE 1 END, id DESC
                 LIMIT 1"
            );
            $pst->execute([$objectUrl, $objectUrl . '/']);
            $peerTubeExisting = $pst->fetch();
            if (is_array($peerTubeExisting)) {
                $existing = $peerTubeExisting;
            }
        } catch (Throwable $e) {
            // Keep the generic lookup fallback.
        }
    }
    $existingType = is_array($existing) ? strtolower((string) ($existing['type'] ?? '')) : '';
    $isNoteRow = in_array($existingType, ['create', 'update'], true);
    // PeerTube Video objects are top-level publications, not reply Notes; an
    // empty in_reply_to must not force a network fetch on every Open.
    $needsReplyBackfill = $isNoteRow && !$isPeerTubeObject && empty($existing['in_reply_to']);
    $existingMedia = is_array($existing) ? (string) ($existing['media_urls'] ?? '') : '';
    $needsPeerTubeMediaBackfill = $isNoteRow
        && $isPeerTubeObject
        && ($existingMedia === '' || str_contains($existingMedia, '/static/web-videos/'));
    // Empty Create/Update shells (Announce-only cache, authorized-fetch peers that
    // arrived without content): signed GET can fill summary/media even when
    // in_reply_to is already set. Without this, ensure early-returns forever.
    $existingSummary = is_array($existing) ? trim((string) ($existing['summary'] ?? '')) : '';
    $mediaEmpty = ($existingMedia === '' || $existingMedia === '[]' || $existingMedia === 'null');
    $needsContentBackfill = $isNoteRow && $existingSummary === '' && $mediaEmpty;
    // Wafrn 3D model posts stored before VAAK kept .glb attachments: the row
    // has Wafrn's "View this post … to see the 3D model" notice and no model.
    // Fetch once more; ap_as2_text_summary drops the notice this time.
    if ($isNoteRow && is_array($existing) && ap_masto_event_needs_model_backfill($existing)) {
        $needsContentBackfill = true;
    }
    // Announce/Like stubs are not enough — fetch the real Note when missing.
    if ($isNoteRow && !$needsReplyBackfill && !$needsPeerTubeMediaBackfill && !$needsContentBackfill) {
        return $existing;
    }

    // bsky.app and njump.me post pages are HTML for people, never an AS2
    // document: fetching one only burned ~1 s per try (twice per Ice Cubes
    // thread open). Answer from what is stored.
    if (ap_masto_url_has_no_as2($objectUrl)) {
        return $isNoteRow ? $existing : null;
    }

    if (!function_exists('ap_fetch_as2_object')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    if (!function_exists('ap_fetch_as2_object') || !function_exists('ap_metrics_record')) {
        return null;
    }

    $doc = ap_fetch_as2_object($objectUrl);
    if (!is_array($doc)) {
        // Some Mastodon instances require authorized fetch for ActivityPub
        // objects, while still exposing public statuses through their REST API.
        // This is a bounded fallback for canonical Mastodon status URLs only;
        // it keeps an inaccessible peer from stalling the timeline and stores
        // the same public fields we need for the boost card.
        $statusId = ap_masto_remote_status_id_from_object_url($objectUrl);
        $host = strtolower((string) (parse_url($objectUrl, PHP_URL_HOST) ?: ''));
        if ($statusId !== null && $host !== '' && function_exists('ap_host_resolves_public')
            && ap_host_resolves_public($host)) {
            if (!function_exists('ap_http_curl_get_ex')) {
                if (!defined('AP_INBOX_LIB_ONLY')) {
                    define('AP_INBOX_LIB_ONLY', true);
                }
                require_once __DIR__ . '/ap-inbox.php';
            }
            if (function_exists('ap_http_curl_get_ex')) {
                $apiUrl = 'https://' . $host . '/api/v1/statuses/' . rawurlencode($statusId);
                $response = ap_http_curl_get_ex(
                    $apiUrl,
                    ['Accept: application/json'],
                    5,
                    524288
                );
                if (is_string($response['body'] ?? null) && $response['body'] !== '') {
                    $status = json_decode($response['body'], true);
                    $statusUri = is_array($status) ? rtrim((string) ($status['uri'] ?? ''), '/') : '';
                    $accountUrl = is_array($status) && is_array($status['account'] ?? null)
                        ? rtrim((string) ($status['account']['url'] ?? ''), '/')
                        : '';
                    // Do not cache a response for a different ID/account, or
                    // content from a private endpoint that escaped the boost.
                    $visibility = strtolower((string) ($status['visibility'] ?? ''));
                    if (is_array($status)
                        && $statusUri === $objectUrl
                        && $accountUrl !== ''
                        && str_starts_with($accountUrl, 'https://')
                        && in_array($visibility, ['public', 'unlisted'], true)) {
                        $attachments = [];
                        $statusAttachments = is_array($status['media_attachments'] ?? null)
                            ? $status['media_attachments']
                            : [];
                        foreach ($statusAttachments as $attachment) {
                            if (!is_array($attachment)) {
                                continue;
                            }
                            $mediaUrl = (string) ($attachment['url'] ?? $attachment['remote_url'] ?? '');
                            if ($mediaUrl === '') {
                                continue;
                            }
                            $mime = (string) ($attachment['type'] ?? '');
                            $mediaType = match ($mime) {
                                'image' => 'Image',
                                'video', 'gifv' => 'Video',
                                'audio' => 'Audio',
                                default => 'Document',
                            };
                            $attachments[] = [
                                'type' => $mediaType,
                                'mediaType' => (string) ($attachment['mime_type'] ?? ''),
                                'url' => $mediaUrl,
                                'name' => (string) ($attachment['description'] ?? ''),
                            ];
                        }
                        $doc = [
                            'type' => 'Note',
                            'id' => $statusUri,
                            'attributedTo' => $accountUrl,
                            'content' => (string) ($status['content'] ?? ''),
                            'summary' => (string) ($status['spoiler_text'] ?? ''),
                            'sensitive' => !empty($status['sensitive']),
                            'published' => (string) ($status['created_at'] ?? ''),
                            'attachment' => $attachments,
                        ];
                        $restVisibility = $visibility;
                    }
                }
            }
        }
    }
    if (!is_array($doc)) {
        // A slow/unavailable remote must not erase an otherwise usable cached
        // focus post. PeerTube transcoding endpoints can be particularly slow.
        return $isNoteRow ? $existing : null;
    }
    // An instance-signed GET can return a restricted object. Its availability
    // does not make its audience public; preserve the same to/cc classification
    // used by inbox ingestion, including recipients on a Create envelope.
    $fetchedVisibility = function_exists('ap_visibility_from_activity')
        ? ap_visibility_from_activity($doc)
        : 'private';
    // This global observation helper has no caller/recipient capability, and
    // events cannot retain a direct object's full recipients. Do not turn a
    // successful authorized fetch into follower access to restricted content.
    if (!isset($restVisibility) && !in_array($fetchedVisibility, ['public', 'unlisted'], true)) {
        return null;
    }
    if (($doc['type'] ?? '') === 'Create' && isset($doc['object']) && is_array($doc['object'])) {
        $doc = $doc['object'];
    }
    $type = (string) ($doc['type'] ?? 'Note');
    if (!in_array($type, ['Note', 'Article', 'Page', 'Question', 'Video', 'Image', 'Audio'], true)) {
        // Still try if it has content / attachments
        if (empty($doc['content']) && empty($doc['attachment']) && empty($doc['summary'])) {
            return null;
        }
    }

    $actorId = null;
    if (function_exists('ap_as_id')) {
        $actorId = ap_as_id($doc['attributedTo'] ?? null) ?: ap_as_id($doc['actor'] ?? null);
        // PeerTube attributes Videos to both an account and a channel.
        if ((!is_string($actorId) || $actorId === '') && is_array($doc['attributedTo'] ?? null)) {
            foreach ($doc['attributedTo'] as $attributed) {
                $candidateActor = ap_as_id($attributed);
                if (is_string($candidateActor) && str_starts_with($candidateActor, 'https://')) {
                    $actorId = $candidateActor;
                    break;
                }
            }
        }
    }
    if (!is_string($actorId) || !str_starts_with($actorId, 'https://')) {
        return null;
    }
    if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($actorId)) {
        return null;
    }

    $summary = function_exists('ap_as2_text_summary')
        ? ap_as2_text_summary($doc)
        : null;
    if ($summary === null && !empty($doc['content']) && is_string($doc['content'])) {
        $summary = $doc['content'];
    } elseif ($summary === null && !empty($doc['summary']) && is_string($doc['summary'])) {
        $summary = $doc['summary'];
    } elseif ($summary === null && !empty($doc['name']) && is_string($doc['name'])) {
        $summary = $doc['name'];
    }
    if (($summary === null || trim(strip_tags((string) $summary)) === '')) {
        $summary = '(attachment)';
    }

    $media = function_exists('ap_extract_media_urls') ? ap_extract_media_urls($doc) : [];
    $inReplyTo = function_exists('ap_as_id') ? ap_as_id($doc['inReplyTo'] ?? null) : null;
    if (is_string($inReplyTo) && str_starts_with($inReplyTo, 'https://')) {
        $inReplyTo = rtrim($inReplyTo, '/');
    } else {
        $inReplyTo = null;
    }
    $published = (!empty($doc['published']) && is_string($doc['published'])) ? $doc['published'] : null;
    $oid = function_exists('ap_as_id') ? (ap_as_id($doc['id'] ?? null) ?: $objectUrl) : $objectUrl;
    $oid = rtrim((string) $oid, '/');

    $spoilerText = is_string($doc['summary'] ?? null) ? (string) $doc['summary'] : '';
    $sensitive = !empty($doc['sensitive']);
    $visibility = isset($restVisibility) && is_string($restVisibility)
        ? $restVisibility
        : $fetchedVisibility;

    // Repair older PeerTube rows that cached the first advertised web-video
    // MP4, which may be explicitly audio-only. The extractor now selects an
    // audio+video rendition nested under the HLS master link.
    // Also refresh empty Create/Update shells once signed fetch returned body.
    if (
        ($needsPeerTubeMediaBackfill || $needsContentBackfill)
        && function_exists('ap_events_refresh_create_from_update')
    ) {
        ap_events_refresh_create_from_update(
            $oid,
            is_string($summary) ? $summary : null,
            is_array($media) ? $media : null,
            $inReplyTo,
            $spoilerText,
            $sensitive,
            $visibility
        );
        $refreshed = function_exists('ap_event_by_object_id') ? ap_event_by_object_id($oid) : $existing;
        if ($needsPeerTubeMediaBackfill && is_array($refreshed)) {
            return $refreshed;
        }
        if ($needsContentBackfill && is_array($refreshed)) {
            $filledSum = trim((string) ($refreshed['summary'] ?? ''));
            $filledMedia = trim((string) ($refreshed['media_urls'] ?? ''));
            $filledMediaEmpty = ($filledMedia === '' || $filledMedia === '[]' || $filledMedia === 'null');
            if ($filledSum !== '' || !$filledMediaEmpty) {
                return $refreshed;
            }
            // Fall through to ap_metrics_record — refresh may miss rows with
            // action_taken like private_firehose_skipped.
        }
    }

    ap_metrics_record(
        'Create',
        $actorId,
        $oid,
        null,
        0,
        'local_observe',
        is_string($summary) ? $summary : null,
        is_array($media) ? $media : null,
        $published,
        $inReplyTo,
        $spoilerText,
        $sensitive,
        $visibility
    );

    return function_exists('ap_event_by_object_id') ? ap_event_by_object_id($oid) : null;
}

/**
 * Map an ActivityPub object URL to a Mastodon status id (+ account id) when we have it locally.
 *
 * @return array{status_id:string,account_id:?string}|null
 */
function ap_masto_resolve_object_url_to_status_ref(string $objectUrl): ?array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }

    $local = ap_masto_status_by_note_id($objectUrl);
    if (is_array($local)) {
        return [
            'status_id' => ap_masto_snowflake_id(
                (string) ($local['published'] ?? gmdate('c')),
                (int) $local['local_id'],
                0
            ),
            'account_id' => '1',
        ];
    }

    if (function_exists('ap_event_by_object_id')) {
        $erow = ap_event_by_object_id($objectUrl);
        if (is_array($erow)) {
            $eid = (int) ($erow['id'] ?? 0);
            if ($eid > 0) {
                $actor = (string) ($erow['actor_id'] ?? '');
                return [
                    'status_id' => ap_masto_event_status_id(
                        $eid,
                        isset($erow['created_at']) ? (string) $erow['created_at'] : null
                    ),
                    'account_id' => $actor !== '' ? ap_masto_remote_account_id($actor) : null,
                ];
            }
        }
    }

    $st = ap_db()->prepare(
        'SELECT id, created_at, actor_id FROM mentions WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL LIMIT 1'
    );
    $st->execute([$objectUrl, $objectUrl . '/']);
    $mrow = $st->fetch();
    if (is_array($mrow)) {
        $actor = (string) ($mrow['actor_id'] ?? '');
        return [
            'status_id' => ap_masto_mention_status_id(
                (int) $mrow['id'],
                isset($mrow['created_at']) ? (string) $mrow['created_at'] : null
            ),
            'account_id' => $actor !== '' ? ap_masto_remote_account_id($actor) : null,
        ];
    }

    return null;
}

/**
 * Status context for Ice Cubes threads / DM views.
 *
 * @return array{ancestors:list,descendants:list}
 */
/**
 * @param array{allow_fetch?:bool,max_ancestor_depth?:int} $opts
 *   allow_fetch: live AS2 parent fetches (default true for Mastodon API)
 *   max_ancestor_depth: walk depth (default 20)
 * @return array{ancestors:list<array<string,mixed>>,descendants:list<array<string,mixed>>}
 */
function ap_masto_status_context(int $statusId, array $opts = []): array
{
    $allowFetch = !array_key_exists('allow_fetch', $opts) || !empty($opts['allow_fetch']);
    $maxDepth = isset($opts['max_ancestor_depth']) ? max(0, (int) $opts['max_ancestor_depth']) : 20;
    $ancestors = [];
    $descendants = [];

    // DM thread
    $dmId = ap_masto_dm_id_from_status_id($statusId);
    if ($dmId !== null) {
        $dm = ap_dm_by_id($dmId);
        if ($dm) {
            $peer = (string) ($dm['peer_actor_id'] ?? '');
            // Opening a DM in Ice Cubes loads context — treat as read
            if ($peer !== '' && function_exists('ap_dm_mark_peer_read')) {
                try {
                    ap_dm_mark_peer_read($peer);
                } catch (Throwable $e) {
                    error_log('[ap-masto] dm mark read (context): ' . $e->getMessage());
                }
            }
            $thread = ap_dm_thread($peer, 200);
            $before = true;
            foreach ($thread as $row) {
                $sid = (int) ap_masto_dm_status_id((int) $row['id'], isset($row['created_at']) ? (string) $row['created_at'] : null);
                if ($sid === $statusId) {
                    $before = false;
                    continue;
                }
                $ent = ap_masto_status_from_dm($row);
                if ($before) {
                    $ancestors[] = $ent;
                } else {
                    $descendants[] = $ent;
                }
            }
        }
        return ['ancestors' => $ancestors, 'descendants' => $descendants];
    }

    // Local public reply chain (best-effort via in_reply_to_local_id)
    $row = ap_masto_local_row_from_public_id($statusId)
        ?? (($statusId < 2000000) ? ap_masto_status_by_local_id($statusId) : null);
    if ($row && !ap_masto_viewer_can_see_status(ap_masto_status_from_row($row), ap_db_masto_owner_user_id())) {
        return ['ancestors' => [], 'descendants' => []];
    }
    if ($row) {
        $localId = (int) ($row['local_id'] ?? 0);
        $noteId = rtrim((string) ($row['note_id'] ?? ''), '/');
        $cur = $row;
        $guard = 0;
        while (!empty($cur['in_reply_to_local_id']) && $guard++ < $maxDepth) {
            $parent = ap_masto_status_by_local_id((int) $cur['in_reply_to_local_id']);
            if (!$parent) {
                break;
            }
            array_unshift($ancestors, ap_masto_status_from_row($parent));
            $cur = $parent;
        }
        // Remote parent (we replied to someone else's Note)
        $remoteParentUrl = '';
        if ($noteId !== '') {
            try {
                $ob = ap_db()->prepare('SELECT in_reply_to FROM outbox_notes WHERE id = ?');
                $ob->execute([$noteId]);
                $obRow = $ob->fetch();
                if (is_array($obRow) && !empty($obRow['in_reply_to'])) {
                    $remoteParentUrl = rtrim((string) $obRow['in_reply_to'], '/');
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
        if ($remoteParentUrl !== '' && str_starts_with($remoteParentUrl, 'https://')
            && ap_masto_local_note_actor_id($remoteParentUrl) === null
            && !preg_match('#^https://mkultra\.monster/users/[A-Za-z0-9_]+/#', $remoteParentUrl)) {
            $ancestors = array_merge(
                ap_masto_context_ancestors_from_object_url(
                    $remoteParentUrl,
                    $maxDepth,
                    $allowFetch,
                    !empty($opts['bluesky_ancestors'])
                ),
                $ancestors
            );
        }
        if ($localId > 0) {
            $st = ap_db()->prepare('SELECT * FROM masto_statuses WHERE in_reply_to_local_id = ? ORDER BY local_id ASC LIMIT 50');
            $st->execute([$localId]);
            foreach ($st->fetchAll() as $child) {
                $descendants[] = ap_masto_status_from_row($child);
            }
        }
        if ($noteId !== '') {
            foreach (ap_masto_mention_replies_to_object($noteId, 80) as $ment) {
                $descendants[] = $ment;
            }
        }
        return [
            'ancestors' => $ancestors,
            'descendants' => ap_masto_context_dedupe_statuses($descendants),
        ];
    }

    // Mention statuses (inbound)
    $mentionId = ap_masto_mention_id_from_status_id($statusId);
    if ($mentionId !== null) {
        $st = ap_db()->prepare('SELECT * FROM mentions WHERE id = ? AND owner_user_id = ? AND deleted_at IS NULL');
        $st->execute([$mentionId, ap_db_masto_owner_user_id()]);
        $mrow = $st->fetch();
        if (is_array($mrow)) {
            $parentUrl = rtrim((string) ($mrow['in_reply_to'] ?? ''), '/');
            if ($parentUrl !== '' && str_starts_with($parentUrl, 'https://')) {
                $ancestors = ap_masto_context_ancestors_from_object_url($parentUrl, $maxDepth, $allowFetch);
            }
            $objectUrl = rtrim((string) ($mrow['object_id'] ?? ''), '/');
            if ($objectUrl !== '') {
                $descendants = array_merge(
                    $descendants,
                    ap_masto_context_descendants_for_object_url($objectUrl)
                );
                foreach (ap_masto_mention_replies_to_object($objectUrl, 40) as $ment) {
                    $descendants[] = $ment;
                }
            }
            return [
                'ancestors' => $ancestors,
                'descendants' => ap_masto_context_dedupe_statuses($descendants),
            ];
        }
    }

    // Remote firehose event (Home / Federated) — walk in_reply_to URLs (fetch missing parents)
    $eventId = ap_masto_event_id_from_status_id($statusId);
    if ($eventId !== null) {
        $st = ap_db()->prepare('SELECT * FROM events WHERE id = ?');
        $st->execute([$eventId]);
        $erow = $st->fetch();
        if (is_array($erow)) {
            $parentUrl = rtrim((string) ($erow['in_reply_to'] ?? ''), '/');
            if ($parentUrl !== '' && str_starts_with($parentUrl, 'https://')) {
                // Ensure immediate parent is cached before walking (Ice Cubes loads status+context in parallel)
                if (
                    $allowFetch
                    && !str_starts_with($parentUrl, 'https://njump.me/')
                    && function_exists('ap_event_by_object_id')
                    && !is_array(ap_event_by_object_id($parentUrl))
                ) {
                    ap_masto_ensure_remote_note_event($parentUrl);
                }
                $ancestors = ap_masto_context_ancestors_from_object_url($parentUrl, $maxDepth, $allowFetch);
            }
            $objectUrl = rtrim((string) ($erow['object_id'] ?? ''), '/');
            if ($objectUrl !== '') {
                $descendants = ap_masto_context_descendants_for_object_url($objectUrl);
                foreach (ap_masto_mention_replies_to_object($objectUrl, 40) as $ment) {
                    $descendants[] = $ment;
                }
            }
        }
    }

    return [
        'ancestors' => $ancestors,
        'descendants' => ap_masto_context_dedupe_statuses($descendants),
    ];
}

/**
 * Walk parent chain for a Note URL, optionally fetching+caching missing remote parents.
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_context_ancestors_from_object_url(
    string $objectUrl,
    int $maxDepth = 20,
    bool $allowFetch = true,
    bool $bluesky = false
): array {
    $ancestors = [];
    $curUrl = rtrim($objectUrl, '/');
    $seenUrl = [];
    $depth = 0;
    while ($curUrl !== '' && str_starts_with($curUrl, 'https://') && $depth++ < $maxDepth) {
        if (isset($seenUrl[$curUrl])) {
            break;
        }
        $seenUrl[$curUrl] = true;

        // A Bluesky parent (a reply made on the Bluesky app and imported, or
        // one composed in VAAK) has no AS2 document. Use its local twin when
        // there is one, else the cached / AppView post, then follow its own
        // reply ref. Opt-in: only the in-app Status page paints these cards.
        if ($bluesky && str_starts_with($curUrl, 'https://bsky.app/profile/')) {
            if (!function_exists('ap_bsky_feed_item_from_any_url')) {
                require_once __DIR__ . '/ap-bsky.php';
            }
            $twin = ap_bsky_local_note_id_for_at_uri($curUrl, 0, false);
            $twin = is_string($twin) ? rtrim($twin, '/') : '';
            if ($twin !== '' && str_starts_with($twin, 'https://') && !isset($seenUrl[$twin])) {
                $curUrl = $twin;
                $depth--;
                continue;
            }
            $item = ap_bsky_feed_item_from_any_url($curUrl, 0, $allowFetch);
            $post = is_array($item['post'] ?? null) ? $item['post'] : null;
            $card = is_array($post) && function_exists('ap_normalize_from_bsky_post')
                ? ap_normalize_from_bsky_post($item) : null;
            if (!is_array($card)) {
                break;
            }
            array_unshift($ancestors, $card);
            $next = trim((string) ($post['record']['reply']['parent']['uri'] ?? ''));
            $curUrl = str_starts_with($next, 'at://') ? rtrim(ap_bsky_https_url_from_at_uri($next, null), '/') : '';
            continue;
        }

        // A Nostr parent (https://njump.me/note1…) that is a crosspost of a
        // local post: walk on from that post. Other Nostr notes have no AS2
        // document to fetch; only a stored mention row can stand in.
        $isNostr = str_starts_with($curUrl, 'https://njump.me/');
        if ($isNostr) {
            if (!function_exists('ap_nostr_proxied_local_note')) {
                require_once __DIR__ . '/ap-nostr.php';
            }
            $proxied = ap_nostr_proxied_local_note($curUrl);
            if ($proxied !== '' && !isset($seenUrl[$proxied])) {
                $curUrl = $proxied;
                $seenUrl[$curUrl] = true;
                $isNostr = false;
            }
        }

        // Local note
        $local = ap_masto_status_by_note_id($curUrl);
        if (is_array($local)) {
            array_unshift($ancestors, ap_masto_status_from_row($local));
            // Continue via outbox in_reply_to if present
            try {
                $ob = ap_db()->prepare('SELECT in_reply_to FROM outbox_notes WHERE id = ?');
                $ob->execute([(string) ($local['note_id'] ?? $curUrl)]);
                $obRow = $ob->fetch();
                $next = is_array($obRow) ? rtrim((string) ($obRow['in_reply_to'] ?? ''), '/') : '';
                $curUrl = ($next !== '' && str_starts_with($next, 'https://')) ? $next : '';
            } catch (Throwable $e) {
                $curUrl = '';
            }
            continue;
        }

        $event = function_exists('ap_event_by_object_id') ? ap_event_by_object_id($curUrl) : null;
        if (!is_array($event) && $allowFetch && !$isNostr) {
            $event = ap_masto_ensure_remote_note_event($curUrl);
        }
        if (!is_array($event)) {
            // Mention fallback
            $st = ap_db()->prepare(
                'SELECT * FROM mentions WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL LIMIT 1'
            );
            $st->execute([$curUrl, $curUrl . '/']);
            $mrow = $st->fetch();
            if (is_array($mrow)) {
                array_unshift($ancestors, ap_masto_status_from_mention($mrow));
                $next = rtrim((string) ($mrow['in_reply_to'] ?? ''), '/');
                $curUrl = ($next !== '' && str_starts_with($next, 'https://')) ? $next : '';
                continue;
            }
            break;
        }

        $event['_allow_empty_for_context'] = true;
        $ent = ap_masto_status_from_event($event);
        if (is_array($ent)) {
            if (!empty($ent['reblog']) && is_array($ent['reblog'])) {
                array_unshift($ancestors, $ent['reblog']);
            } else {
                array_unshift($ancestors, $ent);
            }
        }
        $next = rtrim((string) ($event['in_reply_to'] ?? ''), '/');
        // If cached event lacks in_reply_to, try live doc once
        if ($next === '' && $allowFetch && !$isNostr) {
            $fetched = ap_masto_ensure_remote_note_event($curUrl);
            if (is_array($fetched) && !empty($fetched['in_reply_to'])) {
                $next = rtrim((string) $fetched['in_reply_to'], '/');
            }
        }
        $curUrl = ($next !== '' && str_starts_with($next, 'https://')) ? $next : '';
    }
    return $ancestors;
}

/**
 * Best-effort Mastodon status snowflake from a common object URL.
 * e.g. https://host/users/name/statuses/123 → "123"
 */
function ap_masto_remote_status_id_from_object_url(string $objectUrl): ?string
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    // Mastodon snowflakes are digits; GoToSocial uses ULID/base32 ids in the same path.
    if (preg_match('#/statuses/([A-Za-z0-9]+)(?:/|$)#', $objectUrl, $m)) {
        return $m[1];
    }
    if (preg_match('#/@[^/]+/([A-Za-z0-9]+)(?:/|$)#', $objectUrl, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Fetch remote Mastodon-compatible /api/v1/statuses/:id/context and cache Notes.
 * Returns URIs of ancestors + descendants discovered (may be empty on failure).
 *
 * Caps how many Notes we sync-ensure so mega-threads (years of replies) cannot
 * blank the Status page / PHP-FPM worker.
 *
 * @return array{ancestors:list<string>,descendants:list<string>}|null
 */
/**
 * @param array{ensure_cap?:int,poll?:bool,timeout_sec?:int} $opts
 */
function ap_masto_fetch_remote_context_uris(string $objectUrl, int $ensureCap = 40, array $opts = []): ?array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    $sid = ap_masto_remote_status_id_from_object_url($objectUrl);
    $host = strtolower((string) (parse_url($objectUrl, PHP_URL_HOST) ?: ''));
    if ($sid === null || $host === '' || $host === 'mkultra.monster') {
        return null;
    }
    $poll = !empty($opts['poll']);
    if (isset($opts['ensure_cap'])) {
        $ensureCap = (int) $opts['ensure_cap'];
    }
    // Live polls: tiny ensure budget so leaving the thread doesn't pin a PHP worker.
    $ensureCap = $poll
        ? max(0, min(8, $ensureCap > 0 ? $ensureCap : 5))
        : max(5, min(120, $ensureCap));
    $timeoutSec = isset($opts['timeout_sec'])
        ? max(2, min(15, (int) $opts['timeout_sec']))
        : ($poll ? 4 : 8);
    $ctxUrl = 'https://' . $host . '/api/v1/statuses/' . rawurlencode($sid) . '/context';
    if (!function_exists('ap_unsigned_get')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    if (!function_exists('ap_unsigned_get')) {
        return null;
    }
    // Drop work early if the browser navigated away (Home click, etc.).
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(false);
    }
    if (connection_aborted()) {
        return null;
    }
    $body = ap_unsigned_get($ctxUrl, $timeoutSec);
    if (!is_string($body) || $body === '') {
        return null;
    }
    if (connection_aborted()) {
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return null;
    }
    $out = ['ancestors' => [], 'descendants' => []];
    $ensured = 0;
    foreach (['ancestors', 'descendants'] as $bucket) {
        $list = $data[$bucket] ?? null;
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $st) {
            if (connection_aborted()) {
                break 2;
            }
            if (!is_array($st)) {
                continue;
            }
            // Unwrap reblogs to the original Note URI
            if (isset($st['reblog']) && is_array($st['reblog'])) {
                $st = $st['reblog'];
            }
            $uri = '';
            foreach (['uri', 'url', 'id'] as $field) {
                $v = isset($st[$field]) ? rtrim((string) $st[$field], '/') : '';
                if ($v !== '' && str_starts_with($v, 'https://')) {
                    $uri = $v;
                    break;
                }
            }
            if ($uri === '') {
                continue;
            }
            $out[$bucket][] = $uri;
            if ($ensured >= $ensureCap || !function_exists('ap_masto_ensure_remote_note_event')) {
                continue;
            }
            // Poll: only fetch Notes we do not already have (skip cache hits / backfills).
            if ($poll && function_exists('ap_event_by_object_id')) {
                $ex = ap_event_by_object_id($uri);
                $exType = is_array($ex) ? strtolower((string) ($ex['type'] ?? '')) : '';
                if (in_array($exType, ['create', 'update'], true)) {
                    continue;
                }
            }
            ap_masto_ensure_remote_note_event($uri);
            $ensured++;
        }
    }
    $out['ancestors'] = array_values(array_unique($out['ancestors']));
    $out['descendants'] = array_values(array_unique($out['descendants']));
    return $out;
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_context_descendants_for_object_url(string $objectUrl): array
{
    $objectUrl = rtrim($objectUrl, '/');
    $descendants = [];
    if ($objectUrl === '') {
        return $descendants;
    }
    // Local outbox replies to this Note (e.g. you replied from Notifications).
    // These never appear in events.in_reply_to for our own Creates, so thread
    // views were showing "No replies found yet" despite the reply existing.
    try {
        $ost = ap_db()->prepare(
            "SELECT id FROM outbox_notes
             WHERE (in_reply_to = ? OR in_reply_to = ?)
             ORDER BY published ASC
             LIMIT 80"
        );
        $ost->execute([$objectUrl, $objectUrl . '/']);
        foreach ($ost->fetchAll() as $orow) {
            $nid = rtrim((string) ($orow['id'] ?? ''), '/');
            if ($nid === '' || !function_exists('ap_masto_status_by_note_id')) {
                continue;
            }
            $local = ap_masto_status_by_note_id($nid);
            if (is_array($local)) {
                $descendants[] = ap_masto_status_from_row($local, true, true);
            }
        }
    } catch (Throwable $e) {
        // ignore — still collect remote/event replies
    }
    $dst = ap_db()->prepare(
        "SELECT * FROM events
         WHERE type = 'Create'
           AND (in_reply_to = ? OR in_reply_to = ?)
         ORDER BY id ASC
         LIMIT 80"
    );
    $dst->execute([$objectUrl, $objectUrl . '/']);
    $childUrls = [];
    foreach ($dst->fetchAll() as $child) {
        $child['_allow_empty_for_context'] = true;
        $cent = ap_masto_status_from_event($child);
        if (!is_array($cent)) {
            continue;
        }
        if (!empty($cent['reblog']) && is_array($cent['reblog'])) {
            $cent = $cent['reblog'];
        }
        $descendants[] = $cent;
        $cuid = rtrim((string) ($child['object_id'] ?? ''), '/');
        if ($cuid !== '') {
            $childUrls[] = $cuid;
        }
    }
    foreach ($childUrls as $cuid) {
        $nst = ap_db()->prepare(
            "SELECT * FROM events
             WHERE type = 'Create'
               AND (in_reply_to = ? OR in_reply_to = ?)
             ORDER BY id ASC
             LIMIT 40"
        );
        $nst->execute([$cuid, $cuid . '/']);
        foreach ($nst->fetchAll() as $nchild) {
            $nchild['_allow_empty_for_context'] = true;
            $nent = ap_masto_status_from_event($nchild);
            if (!is_array($nent)) {
                continue;
            }
            if (!empty($nent['reblog']) && is_array($nent['reblog'])) {
                $nent = $nent['reblog'];
            }
            $descendants[] = $nent;
        }
        // Nested local replies to a remote child URL
        try {
            $ost2 = ap_db()->prepare(
                "SELECT id FROM outbox_notes
                 WHERE (in_reply_to = ? OR in_reply_to = ?)
                 ORDER BY published ASC
                 LIMIT 40"
            );
            $ost2->execute([$cuid, $cuid . '/']);
            foreach ($ost2->fetchAll() as $orow) {
                $nid = rtrim((string) ($orow['id'] ?? ''), '/');
                if ($nid === '' || !function_exists('ap_masto_status_by_note_id')) {
                    continue;
                }
                $local = ap_masto_status_by_note_id($nid);
                if (is_array($local)) {
                    $descendants[] = ap_masto_status_from_row($local, true, true);
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }
    return $descendants;
}

/**
 * Drop duplicate statuses in a thread context (same uri/url/id).
 * Prefer the first occurrence (usually the richer local outbox card).
 *
 * @param list<array<string,mixed>> $statuses
 * @return list<array<string,mixed>>
 */
function ap_masto_context_dedupe_statuses(array $statuses): array
{
    $out = [];
    $seen = [];
    $localNotes = [];
    foreach ($statuses as $st) {
        foreach (['uri', 'url'] as $field) {
            $v = is_array($st) && isset($st[$field]) ? rtrim((string) $st[$field], '/') : '';
            if (str_starts_with($v, 'https://mkultra.monster/users/') && str_contains($v, '/notes/')) {
                $localNotes[$v] = true;
            }
        }
    }
    foreach ($statuses as $st) {
        if (!is_array($st)) {
            continue;
        }
        if ($localNotes !== [] && ap_masto_context_status_is_mirror_of($st, $localNotes)) {
            continue;
        }
        $keys = [];
        foreach (['uri', 'url', 'id'] as $field) {
            $v = isset($st[$field]) ? rtrim((string) $st[$field], '/') : '';
            if ($v !== '') {
                $keys[] = $v;
            }
        }
        $dup = false;
        foreach ($keys as $k) {
            if (isset($seen[$k])) {
                $dup = true;
                break;
            }
        }
        if ($dup) {
            continue;
        }
        foreach ($keys as $k) {
            $seen[$k] = true;
        }
        $out[] = $st;
    }
    return $out;
}

/**
 * True when a Bluesky status is the VAAK mirror of a local note (any local
 * account) that is already in the same thread context. The fediverse note is
 * canonical; a mirror whose note is absent stays as the only copy. Cache/DB only.
 *
 * @param array<string,mixed> $status
 * @param array<string,true> $localNotes
 */
function ap_masto_context_status_is_mirror_of(array $status, array $localNotes): bool
{
    foreach (['uri', 'url'] as $field) {
        $v = trim((string) ($status[$field] ?? ''));
        if (!str_starts_with($v, 'at://') && !str_starts_with($v, 'https://bsky.app/')) {
            continue;
        }
        if (!function_exists('ap_bsky_own_mirror_note_id_for_uri') && is_file(__DIR__ . '/ap-bsky.php')) {
            require_once __DIR__ . '/ap-bsky.php';
        }
        if (!function_exists('ap_bsky_cached_at_uri_for_web_url') || !function_exists('ap_bsky_own_mirror_note_id_for_uri')) {
            return false;
        }
        $at = ap_bsky_cached_at_uri_for_web_url($v);
        if ($at === null) {
            continue;
        }
        $note = ap_bsky_own_mirror_note_id_for_uri($at);
        if ($note !== null && isset($localNotes[rtrim($note, '/')])) {
            return true;
        }
    }
    return false;
}

/**
 * Mentions (and nested replies) that reply to a given object URL — for blog comments / context.
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_mention_replies_to_object(string $objectUrl, int $limit = 80): array
{
    $objectUrl = rtrim(trim($objectUrl), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $ourPrefix = ap_masto_session_actor_id();

    $st = ap_db()->prepare(
        'SELECT * FROM mentions
         WHERE deleted_at IS NULL
           AND (in_reply_to = ? OR in_reply_to = ?)
           AND object_id IS NOT NULL
           AND object_id != ?
           AND object_id != ?
         ORDER BY id ASC
         LIMIT ' . (int) $limit
    );
    $st->execute([$objectUrl, $objectUrl . '/', $objectUrl, $objectUrl . '/']);
    $rows = $st->fetchAll();
    $out = [];
    $seenObject = [$objectUrl => true, $objectUrl . '/' => true];
    $queueUrls = [];

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        // Skip our own loopback Creates — local outbox / masto_statuses already own the thread.
        $rowActor = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if ($rowActor === $ourPrefix) {
            continue;
        }
        $oid = rtrim((string) ($row['object_id'] ?? ''), '/');
        if ($oid !== '' && str_starts_with($oid, $ourPrefix . '/notes/')) {
            continue;
        }
        $content = trim(html_entity_decode(strip_tags((string) ($row['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $hasMedia = !empty($row['media_urls']) && $row['media_urls'] !== '[]';
        if ($content === '' && !$hasMedia) {
            continue; // Likes / empty stamps
        }
        if ($oid !== '') {
            $seenObject[$oid] = true;
            $seenObject[$oid . '/'] = true;
            $queueUrls[] = $oid;
        }
        $out[] = ap_masto_status_from_mention($row);
    }

    // One level of nested replies to those mention objects
    $nested = 0;
    foreach ($queueUrls as $parentUrl) {
        if ($nested >= $limit) {
            break;
        }
        $nst = ap_db()->prepare(
            'SELECT * FROM mentions
             WHERE deleted_at IS NULL
               AND (in_reply_to = ? OR in_reply_to = ?)
             ORDER BY id ASC
             LIMIT 40'
        );
        $nst->execute([$parentUrl, $parentUrl . '/']);
        foreach ($nst->fetchAll() as $nrow) {
            if (!is_array($nrow)) {
                continue;
            }
            $noid = rtrim((string) ($nrow['object_id'] ?? ''), '/');
            if ($noid === '' || isset($seenObject[$noid])) {
                continue;
            }
            $content = trim(html_entity_decode(strip_tags((string) ($nrow['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $hasMedia = !empty($nrow['media_urls']) && $nrow['media_urls'] !== '[]';
            if ($content === '' && !$hasMedia) {
                continue;
            }
            $seenObject[$noid] = true;
            $out[] = ap_masto_status_from_mention($nrow);
            $nested++;
            if (count($out) >= $limit) {
                break 2;
            }
        }
    }

    return $out;
}

/**
 * Resolve a blog/note page URL to its syndicated cmdr_nova Note + Mastodon status id.
 *
 * @return array{ok:bool,error?:string,url?:string,note_id?:string,status_id?:string,title?:string,kind?:string}|null
 */
function ap_masto_site_syndication_for_url(string $pageUrl): ?array
{
    $pageUrl = trim($pageUrl);
    if ($pageUrl === '' || !str_starts_with($pageUrl, 'https://mkultra.monster/')) {
        return null;
    }
    // Normalize trailing slash variants
    $candidates = array_values(array_unique([
        $pageUrl,
        rtrim($pageUrl, '/') . '/',
        rtrim($pageUrl, '/'),
    ]));
    $st = ap_db()->prepare('SELECT url, note_id, create_id, kind, title, published_at FROM site_syndications WHERE url = ?');
    $row = null;
    foreach ($candidates as $cand) {
        $st->execute([$cand]);
        $row = $st->fetch();
        if (is_array($row)) {
            break;
        }
    }
    if (!is_array($row)) {
        return null;
    }
    $noteId = (string) ($row['note_id'] ?? '');
    if ($noteId === '') {
        return null;
    }
    $local = ap_masto_status_by_note_id($noteId);
    $statusId = null;
    if (is_array($local)) {
        $statusId = ap_masto_snowflake_id(
            (string) ($local['published'] ?? gmdate('c')),
            (int) $local['local_id'],
            0
        );
    }
    return [
        'ok' => true,
        'url' => (string) $row['url'],
        'note_id' => $noteId,
        'status_id' => $statusId,
        'title' => (string) ($row['title'] ?? ''),
        'kind' => (string) ($row['kind'] ?? ''),
    ];
}

/**
 * Best-effort remote Account entity from an ActivityPub actor id.
 */
/**
 * A cached actor document describes an automated account: AS2 type Service
 * or Application (string or array form), or Misskey's `isBot`. Same rule as
 * the Rust painters (home_hydrate_ranked::actor_doc_is_bot).
 */
function ap_actor_doc_is_bot(mixed $profileJson): bool
{
    if (!is_string($profileJson) || $profileJson === '' || $profileJson[0] !== '{') {
        return false;
    }
    $doc = json_decode($profileJson, true);
    if (!is_array($doc)) {
        return false;
    }
    if (($doc['isBot'] ?? null) === true) {
        return true;
    }
    $types = $doc['type'] ?? null;
    foreach (is_array($types) ? $types : [$types] as $type) {
        if (is_string($type) && in_array(strtolower($type), ['service', 'application'], true)) {
            return true;
        }
    }
    return false;
}

function ap_masto_remote_account(string $actorId, bool $allowFetch = false, bool $light = false): array
{
    $actorId = rtrim(trim($actorId), '/');
    static $memo = [];
    $memoKey = $actorId . ':' . ($allowFetch ? '1' : '0');
    // A full entity built earlier in the request serves a light caller too.
    if ($light && isset($memo[$memoKey]) && ($memo[$memoKey]['username'] ?? '') !== 'user') {
        return $memo[$memoKey];
    }
    if ($light) {
        $memoKey .= ':light';
    }
    // 'user' is the unresolved placeholder: rebuild it, the row may be real now.
    if (isset($memo[$memoKey]) && ($memo[$memoKey]['username'] ?? '') !== 'user') {
        if (!empty($GLOBALS['vaak_search_collect_account_sources'])) $GLOBALS['vaak_search_account_sources'][hash('sha256',json_encode($memo[$memoKey],JSON_THROW_ON_ERROR))]??=$actorId;
        return $memo[$memoKey];
    }
    // Local actors reach here from mention/event/thread rows. Their remote_actors
    // copy is stale (old avatar, no display name) and the hashed id splits them
    // from the real account, so answer with the local account entity.
    if (function_exists('ap_masto_is_local_actor_url') && function_exists('ap_masto_account_from_user')
        && ap_masto_is_local_actor_url($actorId)) {
        $localUser = null;
        try {
            $st = ap_db()->prepare(
                'SELECT * FROM ap_users WHERE lower(actor_key) = lower(?) AND disabled_at IS NULL LIMIT 1'
            );
            $st->execute([basename($actorId)]);
            $localUser = $st->fetch();
        } catch (Throwable $e) {
            $localUser = null;
        }
        if (is_array($localUser)) {
            $account = ap_masto_account_from_user($localUser);
            if (!empty($GLOBALS['vaak_search_collect_account_sources'])) $GLOBALS['vaak_search_account_sources'][hash('sha256',json_encode($account,JSON_THROW_ON_ERROR))]??=$actorId;
            return $memo[$memoKey] = $account;
        }
    }
    $fallback = defined('AP_REMOTE_AVATAR_FALLBACK')
        ? AP_REMOTE_AVATAR_FALLBACK
        : 'https://mkultra.monster/img/avatar/default.jpg';

    // Timelines must not sync-fetch AS2 (Ice Cubes hammers home/public/notifs together).
    // Cron/media-warm + follow Accept backfill keep remote_actors fresh.
    if (function_exists('ap_remote_actor_label')) {
        $label = ap_remote_actor_label($actorId, $allowFetch);
        $username = $label['username'];
        $display = $label['display_name'];
        $host = $label['host'] !== '' ? $label['host'] : 'unknown';
        $acct = $label['acct'];
    } else {
        $host = parse_url($actorId, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : 'unknown';
        $path = trim((string) (parse_url($actorId, PHP_URL_PATH) ?? ''), '/');
        $seg = $path !== '' ? (basename($path) ?: 'user') : 'user';
        $username = function_exists('ap_remote_actor_normalize_username')
            ? (ap_remote_actor_normalize_username($seg) ?? 'user')
            : ltrim($seg, '@');
        $display = $username;
        $ra = function_exists('ap_remote_actor_get') ? ap_remote_actor_get($actorId) : null;
        if (is_array($ra)) {
            if (!empty($ra['username'])) {
                $ru = function_exists('ap_remote_actor_normalize_username')
                    ? ap_remote_actor_normalize_username((string) $ra['username'])
                    : ltrim((string) $ra['username'], '@');
                if (is_string($ru) && $ru !== '') {
                    $username = $ru;
                }
            }
            if (!empty($ra['display_name'])) {
                $display = (string) $ra['display_name'];
            } else {
                $display = $username;
            }
            if (!empty($ra['host'])) {
                $host = strtolower((string) $ra['host']);
            }
        }
        $username = function_exists('ap_remote_actor_normalize_username')
            ? (ap_remote_actor_normalize_username($username) ?? $username)
            : ltrim($username, '@');
        $acct = $host !== '' ? ($username . '@' . $host) : $username;
    }

    // Prefer R2-cached avatar/header; may sync-fetch once on cache miss.
    $avatar = $fallback;
    $header = $fallback;
    // Notification peers (Wafrn approvals, etc.) use a fixed local avatar.
    if (function_exists('ap_peer_avatar_override')) {
        $ov = ap_peer_avatar_override($actorId);
        if (is_string($ov) && $ov !== '') {
            $avatar = $ov;
            $header = $ov;
        }
    }
    // Light (mentions): only id, username, acct and url are used, so skip the
    // avatar/header lookups, which were a sixth of a cold Ice Cubes Home build.
    if (!$light && $avatar === $fallback && function_exists('ap_remote_media_account_urls')) {
        try {
            $urls = ap_remote_media_account_urls($actorId);
            $avatar = $urls['avatar'] ?: $fallback;
            $header = $urls['header'] ?: $avatar;
        } catch (Throwable $e) {
            error_log('[ap-masto] remote media: ' . $e->getMessage());
        }
    }

    // Collapse Mastodon dual IRIs (/users/name vs /ap/users/snowflake) to one account id.
    $canonicalActor = $actorId;
    $aliases = ap_masto_actor_id_aliases($actorId);
    if (!empty($aliases[0])) {
        $canonicalActor = rtrim((string) $aliases[0], '/');
    }
    if (!$light && $canonicalActor !== $actorId && function_exists('ap_remote_media_account_urls')) {
        try {
            $urls = ap_remote_media_account_urls($canonicalActor);
            if (!empty($urls['avatar'])) {
                $avatar = $urls['avatar'];
            }
            if (!empty($urls['header'])) {
                $header = $urls['header'];
            } elseif ($avatar !== $fallback) {
                $header = $avatar;
            }
        } catch (Throwable $e) {
            // keep prior avatar/header
        }
    }
    $id = ap_masto_remote_account_id($actorId);
    ap_masto_account_actor_remember($id, $canonicalActor);
    // Prefer Mastodon web profile URL when we have a username (nicer in Ice Cubes / browsers).
    // Bridgy Bluesky actors must NOT use https://bsky.brid.gy/@alice.bsky.social (JSON/404) —
    // point at the real Bluesky profile instead. Threads /ap/users/{id} → threads.com/@user.
    $webUrl = $canonicalActor;
    $bridgyBsky = function_exists('ap_bridgy_bsky_profile_web_url')
        ? ap_bridgy_bsky_profile_web_url($canonicalActor, $username)
        : null;
    $threadsWeb = function_exists('ap_threads_profile_web_url')
        ? ap_threads_profile_web_url($canonicalActor, $username)
        : null;
    if (is_string($bridgyBsky) && $bridgyBsky !== '') {
        $webUrl = $bridgyBsky;
        // Display acct as the Bluesky handle (alice.bsky.social), not alice.bsky.social@bsky.brid.gy
        if ($username !== '' && str_contains($username, '.') && !str_starts_with(strtolower($username), 'did:')) {
            $acct = $username;
        }
    } elseif ($host === 'bsky.app' && $username !== ''
        && !str_starts_with(strtolower($username), 'did:')
        && !(function_exists('ap_remote_actor_username_is_placeholder') && ap_remote_actor_username_is_placeholder($username))) {
        // Native Bluesky profile IRIs — show the handle, not handle@bsky.app
        $acct = $username;
        $webUrl = 'https://bsky.app/profile/' . rawurlencode($username);
    } elseif (is_string($threadsWeb) && $threadsWeb !== '') {
        $webUrl = $threadsWeb;
    } elseif ($host !== '' && $username !== '' && $username !== 'user'
        && !(function_exists('ap_remote_actor_username_is_placeholder') && ap_remote_actor_username_is_placeholder($username))) {
        $webUrl = 'https://' . $host . '/@' . rawurlencode($username);
    }
    if (function_exists('ap_masto_https_media_url')) {
        $avatar = ap_masto_https_media_url($avatar, $fallback) ?? $fallback;
        $header = ap_masto_https_media_url($header, $avatar) ?? $avatar;
    }
    // Mastodon: local acct is the bare username. url and uri stay as built.
    // Mention linkify re-stamps written @user@host after this returns.
    $localApiAcct = ap_masto_local_api_acct($username, is_string($host) ? $host : '', $canonicalActor);
    if (is_string($localApiAcct) && $localApiAcct !== '') {
        $acct = $localApiAcct;
    }
    $account = [
        'id' => $id,
        'username' => $username,
        'acct' => $acct,
        'display_name' => $display,
        'locked' => false,
        'bot' => false,
        'discoverable' => true,
        'group' => false,
        'created_at' => '2020-01-01T00:00:00.000Z',
        'note' => '',
        'url' => $webUrl,
        'uri' => $canonicalActor,
        'avatar' => $avatar,
        'avatar_static' => $avatar,
        'header' => $header,
        'header_static' => $header,
        'followers_count' => 0,
        'following_count' => 0,
        'statuses_count' => 0,
        'last_status_at' => null,
        'emojis' => [],
        'fields' => [],
    ];
    if (!empty($GLOBALS['vaak_search_collect_account_sources'])) $GLOBALS['vaak_search_account_sources'][hash('sha256',json_encode($account,JSON_THROW_ON_ERROR))]??=$actorId;
    return $memo[$memoKey] = $account;
}

function ap_masto_format_time(?string $iso): string
{
    $iso = $iso ?: gmdate('c');
    try {
        return (new DateTimeImmutable($iso))->format('Y-m-d\TH:i:s.000\Z');
    } catch (Throwable $e) {
        return gmdate('Y-m-d\TH:i:s.000\Z');
    }
}

/** Synthetic status id for a remote mention row. */
function ap_masto_mention_status_id(int $mentionId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        return (string) (2000000 + $mentionId); // legacy fallback
    }
    return ap_masto_snowflake_id($createdAt, $mentionId, 2);
}

function ap_masto_mention_id_from_status_id(int $statusId): ?int
{
    $p = ap_masto_parse_public_status_id($statusId);
    if (!$p || $p['type'] !== 'mention') {
        return null;
    }
    if ($statusId >= 2000000 && $statusId < 3000000) {
        return $statusId - 2000000;
    }
    $ver = (int) ($p['ver'] ?? 1);
    if ($ver === 2) {
        return (int) $p['db_id'];
    }
    return ap_masto_disambiguate_mod_id(
        'mentions',
        (int) $p['db_id'],
        (int) ($p['ms'] ?? 0),
        'created_at',
        true
    );
}

/**
 * Strip noisy "RE: https://…" / glued URL prefixes from quote/reply bodies
 * so notifications and timelines show readable commentary only.
 *
 * Mastodon-compatible quotes often prefix the body with RE:<url> with the URL glued
 * directly onto the commentary (no space). Bridgy quote-inline does the same mid-body:
 *   "that's my mutualRE: https://bsky.app/profile/…/post/…"
 */
function ap_masto_clean_mention_text(string $text): string
{
    // Bridgy / Fedibird quote-inline is a machine fallback (quoted excerpt + RE: url).
    // Drop the element before strip_tags so the excerpt does not become reply text.
    $text = preg_replace(
        '#<(?:span|p|div)\b[^>]*class="[^"]*\bquote-inline\b[^"]*"[^>]*>[\s\S]*?</(?:span|p|div)>#iu',
        '',
        $text
    ) ?? $text;
    // Misskey/Fedibird blockquote that exists only to cite RE: <status url>.
    if (stripos($text, '<blockquote') !== false && preg_match('/RE:\s*https?:\/\//iu', $text)) {
        $text = preg_replace(
            '#<blockquote\b[^>]*>[\s\S]*?RE:\s*https?://[\s\S]*?</blockquote>#iu',
            '',
            $text
        ) ?? $text;
    }
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(strip_tags($text));
    // Bluesky mirror prefix ("↩ re: https://…"). An authored "↩ …" line stays.
    $text = preg_replace('/^↩\s*re:\s*https?:\/\/\S+\s*/iu', '', $text) ?? $text;
    // Trailing quote fallback after real commentary:
    // "commentary\n\nRE: https://…/notes/abc\nquoted excerpt"
    $text = preg_replace(
        '/(?<=\S)\R{2,}RE:\s*https?:\/\/\S+[^\S\r\n]*(?:\R[^\r\n]*)*$/iu',
        '',
        $text
    ) ?? $text;
    // Leading RE: <local-note-or-status-id>… (stop before following commentary word)
    $text = preg_replace(
        '#^RE:\s*https?://\S+?(?:/notes/[a-f0-9]+(?![a-f0-9])|/\d+(?!\d))#iu',
        '',
        $text
    ) ?? $text;
    // Bridgy / generic: strip any "RE: https://…" chunk (including glued to prior word)
    $text = preg_replace('#RE:\s*https?://\S+#iu', '', $text) ?? $text;
    // Do not discard a leading URL unless it was explicitly marked as an RE:
    // URL-only posts are valid (and commonly used for video/link shares).
    // Drop leftover QT machine markers from enriched summaries (keep block for splitters)
    $text = preg_replace('#^↪ QT(?:\s+@\S+:)?\s*#u', '', $text) ?? $text;
    // Collapse whitespace left by mid-string RE: removal
    $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    return trim($text);
}

/**
 * Plain text that becomes Mastodon status content for a reply.
 *
 * $parentPreview is the replied-to excerpt (Ice Cubes already has it via
 * in_reply_to_id). It is never concatenated onto the reply. A body that is
 * exactly the legacy "↩ {preview}\n\n{reply}" bake of this same preview is
 * unwrapped back to the reply; any other authored "↩" text is kept.
 */
function ap_masto_reply_api_text(string $replyText, string $parentPreview = ''): string
{
    $text = ap_masto_clean_mention_text($replyText);
    $preview = trim(html_entity_decode($parentPreview, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $preview = preg_replace('/\s+/u', ' ', $preview) ?? $preview;
    if ($preview !== '' && function_exists('mb_substr')) {
        $preview = mb_substr($preview, 0, 140);
    } elseif ($preview !== '') {
        $preview = substr($preview, 0, 140);
    }
    $prefix = '↩ ' . $preview;
    if ($preview !== '' && str_starts_with($text, $prefix)) {
        $rest = substr($text, strlen($prefix));
        $rest = preg_replace('/^\R{2,}/u', '', $rest) ?? $rest;
        if (trim($rest) !== '') {
            return trim($rest);
        }
    }
    return $text;
}

/**
 * True when a Mastodon status is a reply (parent ids belong on the status,
 * not inside content).
 *
 * @param array<string,mixed> $status
 */
function ap_masto_status_is_reply(array $status): bool
{
    foreach (['in_reply_to_id', 'in_reply_to_account_id', 'in_reply_to', 'vaak_in_reply_to_url'] as $key) {
        $value = $status[$key] ?? null;
        if (is_string($value) && trim($value) !== '') {
            return true;
        }
        if (is_int($value) && $value > 0) {
            return true;
        }
    }
    return false;
}

/**
 * Drop machine reply-context from an already-built Mastodon status.
 *
 * Removes the legacy VAAK "↩ parent preview" paragraph (only on replies, and
 * only when the authored reply follows), a Bluesky "↩ re: https://…" prefix,
 * quote-inline fallbacks, and Misskey/Fedibird RE: blockquotes. in_reply_to_*
 * and quote fields are left in place. A post that is only an authored "↩"
 * line, or a non-reply, keeps that text.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_masto_api_strip_reply_context(array $status): array
{
    $content = (string) ($status['content'] ?? '');
    if ($content === '') {
        return $status;
    }
    $next = $content;
    $next = preg_replace(
        '#<(?:span|p|div)\b[^>]*class="[^"]*\bquote-inline\b[^"]*"[^>]*>[\s\S]*?</(?:span|p|div)>#iu',
        '',
        $next
    ) ?? $next;
    if (stripos($next, '<blockquote') !== false && preg_match('/RE:\s*https?:\/\//iu', $next)) {
        $next = preg_replace(
            '#<blockquote\b[^>]*>[\s\S]*?RE:\s*https?://[\s\S]*?</blockquote>#iu',
            '',
            $next
        ) ?? $next;
    }
    $next = ap_masto_drop_leading_machine_paragraph(
        $next,
        '/^↩\s*re:\s*https?:\/\/\S+\s*$/iu'
    );
    if (ap_masto_status_is_reply($status)) {
        $next = ap_masto_drop_leading_reply_bake_paragraph($next);
    }
    if ($next !== $content) {
        $status['content'] = trim($next);
    }
    return $status;
}

/**
 * Drop the first <p> when its plain text matches $plainPattern and a reply remains.
 */
function ap_masto_drop_leading_machine_paragraph(string $content, string $plainPattern): string
{
    if (!preg_match('/^\s*<p\b[^>]*>[\s\S]*?<\/p>\s*/iu', $content, $m)) {
        return $content;
    }
    $firstPlain = trim(html_entity_decode(strip_tags($m[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (!preg_match($plainPattern, $firstPlain)) {
        return $content;
    }
    return ltrim(substr($content, strlen($m[0])));
}

/**
 * Drop a leading "↩ {≤140 chars}" paragraph when another paragraph follows.
 * A reply whose entire body is one authored "↩" line is kept.
 */
function ap_masto_drop_leading_reply_bake_paragraph(string $content): string
{
    if (!preg_match('/^\s*<p\b[^>]*>[\s\S]*?<\/p>\s*/iu', $content, $m)) {
        return $content;
    }
    $firstPlain = trim(html_entity_decode(strip_tags($m[0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (!preg_match('/^↩\s+(\S.*)$/us', $firstPlain, $pm)) {
        return $content;
    }
    $preview = trim((string) $pm[1]);
    if ($preview === '' || str_contains($preview, "\n")) {
        return $content;
    }
    $previewLen = function_exists('mb_strlen') ? mb_strlen($preview) : strlen($preview);
    if ($previewLen > 140) {
        return $content;
    }
    $rest = ltrim(substr($content, strlen($m[0])));
    if ($rest === '') {
        return $content;
    }
    return $rest;
}

/** Cached link card for remote text, with a background warm on cache miss. */
function ap_masto_remote_link_card(string $text, bool $hasMedia = false): ?array
{
    if ($hasMedia || !function_exists('ap_link_preview_card_for_status_text')) {
        return null;
    }
    $card = ap_link_preview_card_for_status_text($text, false, false);
    if ($card !== null) {
        return $card;
    }
    if (function_exists('ap_link_preview_extract_url') && function_exists('ap_link_preview_warm_async')) {
        $url = ap_link_preview_extract_url($text);
        if ($url !== null) {
            ap_link_preview_warm_async($url);
        }
    }
    return null;
}

/** Single-paragraph API reply teaser; authored reply text is never modified. */
function ap_masto_reply_parent_preview(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $single = preg_replace('/\s+/u', ' ', trim($text));
    if (!is_string($single)) $single = preg_replace('/[\r\n\t\v\f ]+/', ' ', trim($text)) ?? '';
    $single = function_exists('mb_substr') ? mb_substr($single, 0, 140) : substr($single, 0, 140);
    // Protect this normalized teaser from the formatter's subsequent entity decode.
    return htmlspecialchars($single, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Status entity built from a mentions-table row (remote note / reply / mention).
 */
function ap_masto_status_from_mention(array $row): array
{
    $mentionId = (int) ($row['id'] ?? 0);
    $actorId = (string) ($row['actor_id'] ?? '');
    $account = $actorId !== '' ? ap_masto_remote_account($actorId) : ap_masto_account();
    // Reply text only. Parent excerpt stays on in_reply_to_id, not in content.
    $text = ap_masto_reply_api_text((string) ($row['content'] ?? ''));
    $objectId = (string) ($row['object_id'] ?? '');
    // Strip interaction hash suffixes (#like-… / #reblog-… / #quote-…) for the public URL.
    $urlBase = ap_masto_mention_target_object_id($objectId);
    if (str_starts_with($urlBase, 'at://') && function_exists('ap_bsky_https_url_from_at_uri')) {
        $urlBase = ap_bsky_https_url_from_at_uri($urlBase, null);
    } elseif (str_starts_with($urlBase, 'bsky:') && function_exists('ap_bsky_https_url_from_at_uri')) {
        $urlBase = ap_bsky_https_url_from_at_uri(substr($urlBase, 5), null);
    }
    $url = $urlBase !== '' ? $urlBase : $actorId;
    $media = [];
    $mediaUrlList = [];
    if (!empty($row['media_urls'])) {
        $decoded = json_decode((string) $row['media_urls'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $u) {
                $clean = is_string($u) ? ap_profile_sanitize_https_url($u) : null;
                if ($clean !== null) {
                    $mediaUrlList[] = $clean;
                }
            }
        }
    }
    // Older Bluesky mention/reply/quote rows often stored empty media_urls (GIF
    // embeds lived only on the AT record). Hydrate from durable cache / AppView.
    if ($mediaUrlList === [] && function_exists('ap_masto_mention_is_bluesky') && ap_masto_mention_is_bluesky($row)) {
        $bskyLib = __DIR__ . '/ap-bsky.php';
        if (!function_exists('ap_bsky_notification_media_urls') && is_file($bskyLib)) {
            require_once $bskyLib;
        }
        $activityId = trim((string) ($row['activity_id'] ?? ''));
        $objectIdForMedia = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
        $atUri = '';
        if (str_starts_with($activityId, 'at://')) {
            $atUri = $activityId;
        } elseif (function_exists('ap_bsky_at_uri_from_any_url')) {
            $resolved = ap_bsky_at_uri_from_any_url($objectIdForMedia !== '' ? $objectIdForMedia : $activityId);
            if (is_string($resolved) && str_starts_with($resolved, 'at://')) {
                $atUri = $resolved;
            }
        }
        if ($atUri !== '' && function_exists('ap_bsky_notification_media_urls')) {
            // Prefer cache. Request path may AppView a few misses; list-warm (M4)
            // stays cache-only and enqueues thin-media so the worker tick stays cheap.
            static $bskyNotifMediaFetchBudget = 3;
            $listWarm = !empty($GLOBALS['vaak_trend_selected_mapper_cache_only'])
                || (function_exists('ap_masto_notifications_list_warm_mode')
                    && ap_masto_notifications_list_warm_mode());
            $allowFetch = !$listWarm && $bskyNotifMediaFetchBudget > 0;
            if ($allowFetch) {
                $bskyNotifMediaFetchBudget--;
            }
            $hydrated = ap_bsky_notification_media_urls(
                ['uri' => $atUri, 'record' => []],
                (int) ($row['owner_user_id'] ?? 0),
                $allowFetch
            );
            foreach ($hydrated as $u) {
                $clean = is_string($u) ? ap_profile_sanitize_https_url($u) : null;
                if ($clean !== null) {
                    $mediaUrlList[] = $clean;
                }
            }
            if ($mediaUrlList === [] && $listWarm && function_exists('ap_bsky_post_preview_warm_enqueue')) {
                ap_bsky_post_preview_warm_enqueue($atUri, (int) ($row['owner_user_id'] ?? 0));
            }
            // Persist so the next poll/Ice Cubes open is instant.
            if ($mediaUrlList !== [] && !empty($row['id'])) {
                try {
                    $upd = ap_db()->prepare(
                        'UPDATE mentions SET media_urls = ? WHERE id = ? AND (media_urls IS NULL OR media_urls = \'\' OR media_urls = \'[]\')'
                    );
                    $upd->execute([
                        json_encode(array_slice($mediaUrlList, 0, 4), JSON_UNESCAPED_SLASHES),
                        (int) $row['id'],
                    ]);
                } catch (Throwable $e) {
                    // best-effort
                }
            }
        }
    }
    $i = 0;
    foreach (array_slice($mediaUrlList, 0, 4) as $clean) {
        $i++;
        if (function_exists('ap_media_is_model') && ap_media_is_model($clean)) {
            $media[] = [
                'id' => (string) (2000000 + $mentionId) . $i,
                'type' => 'unknown',
                'url' => $clean,
                'preview_url' => null,
                'remote_url' => $clean,
                'preview_remote_url' => null,
                'text_url' => null,
                'meta' => null,
                'description' => null,
                'blurhash' => null,
                'mediaType' => 'model/gltf-binary',
            ];
            continue;
        }
        $anim = function_exists('ap_masto_animated_media_from_url')
            ? ap_masto_animated_media_from_url($clean, $clean)
            : ['url' => $clean, 'preview_url' => $clean, 'type' => 'image', 'mediaType' => null];
        $isGif = ($anim['type'] ?? '') === 'gifv'
            || (bool) preg_match('/\.gif(\?|#|$)/i', $clean)
            || str_contains(strtolower($clean), 'tenor.com')
            || str_contains(strtolower($clean), 'giphy.com')
            || str_contains(strtolower($clean), 'klipy.com');
        $attType = ($anim['type'] ?? 'image') === 'gifv' || $isGif ? 'gifv' : (string) ($anim['type'] ?? 'image');
        $media[] = [
            'id' => (string) (2000000 + $mentionId) . $i,
            'type' => $attType,
            'url' => (string) ($anim['url'] ?? $clean),
            'preview_url' => (string) ($anim['preview_url'] ?? $clean),
            'remote_url' => $clean,
            'preview_remote_url' => null,
            'text_url' => null,
            'meta' => null,
            'description' => $isGif || $attType === 'gifv' ? 'GIF' : null,
            'blurhash' => null,
            'mediaType' => $anim['mediaType'] ?? ($attType === 'gifv' ? 'image/gif' : null),
        ];
    }
    $inReplyTo = (string) ($row['in_reply_to'] ?? '');
    if ($inReplyTo === '' && is_string($row['content'] ?? null)) {
        // Some remotes omit inReplyTo but prefix body with RE: <local-note-url>
        if (preg_match('#https://mkultra\.monster/users/[A-Za-z0-9_]+/notes/[a-f0-9]+#i', (string) $row['content'], $mm)) {
            $inReplyTo = $mm[0];
        }
    }
    if ($inReplyTo !== '' && (str_starts_with($inReplyTo, 'https://bsky.app/') || str_starts_with($inReplyTo, 'at://'))
        && function_exists('ap_bsky_local_note_id_for_at_uri')) {
        $twinParent = ap_bsky_local_note_id_for_at_uri($inReplyTo, (int) ($row['owner_user_id'] ?? 0), false);
        if (is_string($twinParent) && str_starts_with($twinParent, 'https://')) {
            $inReplyTo = rtrim($twinParent, '/');
        }
    }
    $replyPublicId = null;
    $replyAccountId = null;
    $replyParentActor = null;
    if ($inReplyTo !== '') {
        $inReplyTo = rtrim($inReplyTo, '/');
        $localParentActor = ap_masto_local_note_actor_id($inReplyTo);
        if ($localParentActor !== null) {
            $parent = ap_masto_status_by_note_id($inReplyTo);
            if ($parent) {
                $replyPublicId = ap_masto_snowflake_id(
                    (string) ($parent['published'] ?? gmdate('c')),
                    (int) $parent['local_id'],
                    0
                );
                $parentAcct = ap_masto_account_for_local_url($inReplyTo);
                $replyAccountId = (string) ($parentAcct['id'] ?? '');
                $replyParentActor = $localParentActor;
            }
        } else {
            $parentPack = ap_masto_resolve_object_url_to_status_ref($inReplyTo);
            if ($parentPack !== null) {
                $replyPublicId = $parentPack['status_id'];
                $replyAccountId = $parentPack['account_id'];
            } else {
                // Nested reply to another inbound mention
                $pst = ap_db()->prepare(
                    'SELECT id, created_at, actor_id FROM mentions WHERE (object_id = ? OR object_id = ?) AND deleted_at IS NULL LIMIT 1'
                );
                $pst->execute([$inReplyTo, $inReplyTo . '/']);
                $prow = $pst->fetch();
                if (is_array($prow)) {
                    $replyPublicId = ap_masto_mention_status_id(
                        (int) $prow['id'],
                        isset($prow['created_at']) ? (string) $prow['created_at'] : null
                    );
                    if (!empty($prow['actor_id'])) {
                        $replyParentActor = rtrim((string) $prow['actor_id'], '/');
                        $replyAccountId = ap_masto_remote_account_id($replyParentActor);
                    }
                }
            }
            if ($replyParentActor === null) {
                $replyParentActor = ap_masto_actor_url_from_object_url($inReplyTo);
                if ($replyAccountId === null && $replyParentActor !== null) {
                    $replyAccountId = ap_masto_remote_account_id($replyParentActor);
                }
            }
        }
    }
    // in_reply_to_id / in_reply_to_account_id carry the parent. Do not prepend
    // "↩ {parent preview}" into content — Ice Cubes renders content as the reply.
    $extraActors = [];
    if (is_string($replyParentActor) && $replyParentActor !== '') {
        $extraActors[] = $replyParentActor;
    }
    // Session actor for "@you" mention parsing (not hard-coded cmdr_nova)
    $extraActors[] = ap_masto_session_actor_id();
    $pack = ap_masto_content_with_mentions($text, $extraActors);
    // Asks: prefer structured mention columns, else parse Wafrn compact Note text.
    // Both paths use ap_ask_card_html so VAAK + Mastodon clients share one card.
    if (trim((string) ($row['ask_question'] ?? '')) !== '' && function_exists('ap_ask_card_html')) {
        $pack['content'] = ap_ask_card_html([
            'question' => (string) $row['ask_question'],
            'asker_actor' => (string) ($row['ask_actor'] ?? ''),
            'answer' => (string) ($row['ask_answer'] ?? ''),
        ]);
    } elseif (function_exists('ap_wafrn_remote_ask_html')) {
        $askHtml = ap_wafrn_remote_ask_html((string) ($row['content'] ?? $text));
        if ($askHtml !== null) {
            $pack['content'] = $askHtml;
        }
    }
    if ($replyAccountId !== null && $replyParentActor !== null && ap_masto_is_local_actor_url($replyParentActor)) {
        $parentAcct = ap_masto_account_for_local_url($replyParentActor);
        $localMention = [
            'id' => (string) ($parentAcct['id'] ?? $replyAccountId),
            'username' => (string) ($parentAcct['username'] ?? ''),
            'url' => (string) ($parentAcct['url'] ?? $replyParentActor),
            'acct' => (string) ($parentAcct['acct'] ?? ''),
        ];
        if ($localMention['username'] === '' && preg_match('#/users/([A-Za-z0-9_]+)$#', $replyParentActor, $um)) {
            $localMention['username'] = $um[1];
            $localMention['acct'] = $um[1];
        }
        $has = false;
        foreach ($pack['mentions'] as $m) {
            if ((string) ($m['id'] ?? '') === (string) $localMention['id']) {
                $has = true;
                break;
            }
        }
        if (!$has) {
            array_unshift($pack['mentions'], $localMention);
        }
    } elseif ($replyAccountId !== null && $replyParentActor) {
        $has = false;
        foreach ($pack['mentions'] as $m) {
            if ((string) ($m['id'] ?? '') === (string) $replyAccountId) {
                $has = true;
                break;
            }
        }
        if (!$has) {
            array_unshift($pack['mentions'], ap_masto_mention_from_actor($replyParentActor));
        }
    }
    $spoilerText = trim((string) ($row['spoiler_text'] ?? ''));
    $isSensitive = !empty($row['sensitive']) || $spoilerText !== '';
    // Quote Mentions (Bluesky + Fedi) often only carry the target as "↪ QT …"
    // in content. Attach a structured quote so Mentions paint the same nested
    // card as timelines, then strip the raw QT block from the body.
    $quoteEnt = null;
    $quoteObjectUrl = null;
    $rawContentForQuote = (string) ($row['content'] ?? '');
    $quoteFallback = str_contains($rawContentForQuote, '↪ QT') || str_contains($rawContentForQuote, '↪QT')
        || str_contains($text, '↪ QT') || str_contains($text, '↪QT')
        || stripos($rawContentForQuote, 'quote-inline') !== false
        || str_contains($rawContentForQuote, '_misskey_quote')
        || preg_match('/(?:^|\n)\s*RE:\s*https?:\/\//u', $rawContentForQuote) === 1
        || preg_match('/(?:^|\n)\s*RE:\s*https?:\/\//u', $text) === 1;
    if (function_exists('ap_masto_quote_entity') && $quoteFallback) {
        $quoteObjectUrl = ap_masto_quote_url_from_event_summary($rawContentForQuote);
        if (($quoteObjectUrl === null || $quoteObjectUrl === '') && $text !== $rawContentForQuote) {
            $quoteObjectUrl = ap_masto_quote_url_from_event_summary($text);
        }
        if (is_string($quoteObjectUrl) && str_starts_with($quoteObjectUrl, 'https://')) {
            // Mentions paint: treat as authorized so Bluesky/local twins resolve.
            $quoteEnt = ap_masto_quote_entity($quoteObjectUrl, 0, false, true);
        }
    }
    $bodyContent = $pack['content'];
    if (is_array($quoteEnt)) {
        $plainBody = trim(html_entity_decode(strip_tags((string) $bodyContent), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($plainBody !== '' && (str_contains($plainBody, '↪ QT') || str_contains($plainBody, '↪QT'))) {
            $commentary = $plainBody;
            if (preg_match('/^(.*?)(?:\n\n|\n)↪\s*QT.*$/us', $plainBody, $cm)) {
                $commentary = trim((string) ($cm[1] ?? ''));
            } elseif (preg_match('/^↪\s*QT/u', $plainBody)) {
                $commentary = '';
            }
            $commentary = preg_replace('/(?:^|\n)RE:\s*https:\/\/[^\s<>]+/u', '', $commentary) ?? $commentary;
            $commentary = trim($commentary);
            if ($commentary === '') {
                $bodyContent = '';
            } else {
                $escaped = htmlspecialchars($commentary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $bodyContent = '<p>' . nl2br($escaped) . '</p>';
            }
        }
    }
    // Skip link-preview cards when a structured quote owns the QT URL, or when
    // outer media (incl. animated GIF) already fills the attachment slot.
    $cardSource = is_array($quoteEnt) ? $bodyContent : (string) ($row['content'] ?? '');
    $status = [
        'id' => ap_masto_mention_status_id($mentionId, isset($row['created_at']) ? (string) $row['created_at'] : null),
        'created_at' => ap_masto_format_time(isset($row['created_at']) ? (string) $row['created_at'] : null),
        'in_reply_to_id' => $replyPublicId,
        'in_reply_to_account_id' => $replyAccountId,
        'in_reply_to' => $inReplyTo !== '' ? $inReplyTo : null,
        'sensitive' => $isSensitive,
        'spoiler_text' => $spoilerText,
        'visibility' => 'public',
        'language' => 'en',
        'uri' => $url,
        'url' => $url,
        'replies_count' => 0,
        'reblogs_count' => 0,
        'favourites_count' => 0,
        'edited_at' => null,
        'favourited' => false,
        'reblogged' => false,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => false,
        'content' => $bodyContent,
        'reblog' => null,
        'application' => null,
        'account' => $account,
        'media_attachments' => $media,
        'mentions' => $pack['mentions'],
        'tags' => $pack['tags'] ?? [],
        'emojis' => [],
        'card' => ap_masto_remote_link_card($cardSource, count($media) > 0 || is_array($quoteEnt)),
        'poll' => null,
        // Explicit null prevents clients from carrying a stale native quote
        // card across status updates when this remote post has no quote.
        'quote' => is_array($quoteEnt) ? $quoteEnt : null,
        'quote_approval' => [
            'automatic' => ['public'],
            'manual' => [],
            'current_user' => 'automatic',
        ],
    ];
    if (is_array($quoteEnt) && is_string($quoteObjectUrl) && $quoteObjectUrl !== '') {
        $status['quote_url'] = $quoteObjectUrl;
    }
    $status = ap_masto_apply_interaction_flags($status);
    return function_exists('ap_normalize_status')
        ? ap_normalize_status($status)
        : $status;
}

/**
 * Map a mentions row to Mastodon notification type, or null if not notifiable.
 */
/** Strip #like-… / #reblog-… / #update-… / #quote-… suffixes used to uniquify mention object_ids. */
function ap_masto_mention_target_object_id(string $objectId): string
{
    $objectId = rtrim($objectId, '/');
    if (preg_match('/^(https:\/\/.+?)#(like|reblog|update|quote|bite|webmention|zap)-[a-z0-9]+$/i', $objectId, $m)) {
        return rtrim($m[1], '/');
    }
    return ap_masto_strip_announce_fragment($objectId);
}

/**
 * True when a URL looks like a remote/local status/post permalink (not a bare profile).
 */
function ap_masto_url_looks_like_status(string $url): bool
{
    $url = rtrim(trim($url), '/');
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return false;
    }
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    if ($path === '' || $path === '/') {
        return false;
    }
    // Profiles only: /@user or /users/user — not a post
    if (preg_match('#^/(@|users/)[^/]+/?$#i', $path)) {
        return false;
    }
    return (bool) preg_match(
        '#/(?:statuses|notes|objects|notice|post|posts|p)/|/@(?:[^/]+)/[A-Za-z0-9_-]+#i',
        $path
    );
}

/**
 * Resolve a pasted post URL to a canonical object id (fetch AS2 when needed).
 * Accepts Mastodon web forms like https://host/@user/123456789.
 */
function ap_masto_resolve_pasted_status_url(string $url): ?string
{
    $url = ap_masto_mention_target_object_id(trim($url));
    if ($url === '' || !str_starts_with($url, 'https://') || !ap_masto_url_looks_like_status($url)) {
        return null;
    }
    // Already in local store?
    if (function_exists('ap_event_by_object_id')) {
        $ex = ap_event_by_object_id($url);
        if (is_array($ex) && !empty($ex['object_id'])) {
            return rtrim((string) $ex['object_id'], '/');
        }
    }
    if (function_exists('ap_masto_status_by_note_id')) {
        $local = ap_masto_status_by_note_id($url);
        if (is_array($local) && !empty($local['note_id'])) {
            return rtrim((string) $local['note_id'], '/');
        }
    }
    // Live fetch → prefer Note id from AS2
    if (!function_exists('ap_fetch_as2_object')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    if (function_exists('ap_fetch_as2_object')) {
        $doc = ap_fetch_as2_object($url);
        if (is_array($doc)) {
            if (($doc['type'] ?? '') === 'Create' && isset($doc['object']) && is_array($doc['object'])) {
                $doc = $doc['object'];
            }
            $oid = '';
            if (function_exists('ap_as_id')) {
                $oid = (string) (ap_as_id($doc['id'] ?? null) ?: '');
            } elseif (!empty($doc['id']) && is_string($doc['id'])) {
                $oid = $doc['id'];
            }
            $oid = rtrim($oid, '/');
            if ($oid !== '' && str_starts_with($oid, 'https://')) {
                // Cache into events for status view
                if (function_exists('ap_masto_ensure_remote_note_event')) {
                    ap_masto_ensure_remote_note_event($oid);
                }
                return $oid;
            }
        }
    }
    // Last resort: try ensure with the pasted URL as-is
    if (function_exists('ap_masto_ensure_remote_note_event')) {
        $ev = ap_masto_ensure_remote_note_event($url);
        if (is_array($ev) && !empty($ev['object_id'])) {
            return rtrim((string) $ev['object_id'], '/');
        }
    }
    return $url;
}

/**
 * Request-local lookup for notification target statuses prefetched in one
 * bounded query. The database remains authoritative; this only avoids
 * repeating note_id SELECTs while hydrating one notification page.
 */
function ap_masto_notification_prefetched_status(string $objectId): ?array
{
    $key = rtrim(trim($objectId), '/');
    if ($key === '' || !isset($GLOBALS['ap_notification_status_rows'])
        || !is_array($GLOBALS['ap_notification_status_rows'])) {
        return null;
    }
    $row = $GLOBALS['ap_notification_status_rows'][$key]
        ?? $GLOBALS['ap_notification_status_rows'][$key . '/']
        ?? null;
    return is_array($row) ? $row : null;
}

/**
 * Resolve a local post that was liked/boosted (notes URL, statuses URL, or outbox id).
 *
 * @return array<string,mixed>|null Mastodon Status entity
 */
function ap_masto_resolve_our_liked_status(string $objectId): ?array
{
    $objectId = ap_masto_mention_target_object_id($objectId);
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return null;
    }

    // Direct note_id / object URL hit
    $local = ap_masto_notification_prefetched_status($objectId)
        ?? ap_masto_status_by_note_id($objectId);
    if (is_array($local)) {
        return ap_masto_status_from_row($local);
    }
    $looked = ap_masto_lookup_status_by_object_url($objectId, 0);
    if (is_array($looked)) {
        $lookedAcctUrl = rtrim((string) ($looked['account']['url'] ?? $looked['account']['uri'] ?? ''), '/');
        $lookedAcctId = (string) ($looked['account']['id'] ?? '');
        $isLocalLooked = ($lookedAcctId !== '' && function_exists('ap_masto_local_user_by_account_id')
                && ap_masto_local_user_by_account_id($lookedAcctId) !== null)
            || ($lookedAcctUrl !== '' && ap_masto_is_local_actor_url($lookedAcctUrl))
            || ap_masto_local_note_actor_id($objectId) !== null;
        if ($isLocalLooked) {
            return $looked;
        }
    }

    // Local /users/{key}/statuses/{id} (Mastodon-shaped) → try public status id
    if (preg_match('#^https://mkultra\.monster/users/[A-Za-z0-9_]+/statuses/(\d+)/?$#', $objectId, $m)) {
        $sid = (int) $m[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        if (is_array($row)) {
            return ap_masto_status_from_row($row);
        }
        // Snowflake / legacy public id via interaction resolver
        if (function_exists('ap_masto_resolve_status_interaction')) {
            $pack = ap_masto_resolve_status_interaction($sid);
            if ($pack !== null && !empty($pack['is_ours']) && is_array($pack['status'])) {
                return $pack['status'];
            }
        }
    }

    // Outbox note by exact id
    try {
        $st = ap_db()->prepare('SELECT * FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$objectId, $objectId . '/']);
        $ob = $st->fetch();
        if (is_array($ob) && function_exists('ap_masto_status_from_as2_note')) {
            $raw = (string) ($ob['raw_create_json'] ?? '');
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            $note = is_array($decoded) ? ($decoded['object'] ?? $decoded) : null;
            if (is_array($note)) {
                $status = ap_masto_status_from_as2_note($note, $objectId);
                if (is_array($status)) {
                    return $status;
                }
            }
            // Plain outbox row → ensure masto_statuses then re-read
            if (function_exists('ap_masto_backfill_outbox_statuses')) {
                ap_masto_backfill_outbox_statuses();
            }
            $local2 = ap_masto_status_by_note_id($objectId);
            if (is_array($local2)) {
                return ap_masto_status_from_row($local2);
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    return null;
}

/** True when mention content/object indicates a quote of one of our notes. */
function ap_masto_mention_is_quote_of_ours(array $row): bool
{
    $activity = strtolower((string) ($row['activity_type'] ?? ''));
    $objType = strtolower((string) ($row['type'] ?? ''));
    if ($activity === 'quote' || $activity === 'quotepost' || $objType === 'quote' || $objType === 'quotepost') {
        return true;
    }
    $content = trim(html_entity_decode(strip_tags((string) ($row['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    // Enrichment / GTS quote posts often prefix with RE: <our note url>
    // (Do NOT treat a bare link to our note in free text as a quote.)
    if (preg_match('#^RE:\s*https://mkultra\.monster/users/cmdr_nova/notes/[a-f0-9]+#i', $content)
        || str_contains($content, '↪ QT')) {
        return true;
    }
    $oid = (string) ($row['object_id'] ?? '');
    if (str_contains($oid, '#quote-')) {
        return true;
    }
    return false;
}

/** True when a mentions row was ingested from a connected Bluesky account. */
function ap_masto_mention_is_bluesky(array $row): bool
{
    $activityId = (string) ($row['activity_id'] ?? '');
    $actorId = rtrim((string) ($row['actor_id'] ?? ''), '/');
    $objectId = (string) ($row['object_id'] ?? '');
    if (str_starts_with($activityId, 'at://')) {
        return true;
    }
    if (str_starts_with($actorId, 'https://bsky.app/')) {
        return true;
    }
    if (str_starts_with($objectId, 'https://bsky.app/') || str_starts_with($objectId, 'bsky:')) {
        return true;
    }
    return false;
}

/** True when a mentions row was staged from Nostr (vaak-worker nostr/notif.rs). */
function ap_masto_mention_is_nostr(array $row): bool
{
    return str_starts_with((string) ($row['activity_id'] ?? ''), 'nostr:')
        || str_starts_with((string) ($row['actor_id'] ?? ''), 'https://njump.me/')
        || str_starts_with((string) ($row['object_id'] ?? ''), 'https://njump.me/');
}

/**
 * Sats in a Nostr zap notification (0 for anything else). nostr/notif.rs
 * stores a zap's object_id as `{note}#zap-{sats}s{hash}`.
 */
function ap_masto_mention_zap_sats(string $objectId): int
{
    if (!str_starts_with($objectId, 'https://njump.me/')
        || !preg_match('/#zap-([1-9][0-9]{0,14})s[a-f0-9]{12}$/', $objectId, $m)) {
        return 0;
    }
    return (int) $m[1];
}

/**
 * The Nostr card fields on a notification status built from a Nostr
 * mentions row, so the web card shows the signed Nostr actions. $author is
 * the note's author key ('' when it is the owner's own note).
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_masto_nostr_status_fields(array $status, string $noteUrl, string $author): array
{
    if (!function_exists('ap_nostr_bech32_decode')) {
        require_once __DIR__ . '/ap-nostr.php';
    }
    $hex = static function (string $url, string $hrp): string {
        $tail = substr(rtrim($url, '/'), strlen('https://njump.me/'));
        $got = str_starts_with($url, 'https://njump.me/') ? ap_nostr_bech32_decode($tail) : null;
        return is_array($got) && $got[0] === $hrp && strlen($got[1]) === 32 ? bin2hex($got[1]) : '';
    };
    $status['source'] = 'nostr';
    $status['vaak_nostr_event_id'] = $hex($noteUrl, 'note');
    $status['vaak_nostr_pubkey'] = $author !== '' ? $hex($author, 'npub') : '';
    $status['url'] = $noteUrl;
    return $status;
}

/**
 * Text and media of the stored Nostr note behind a notification status
 * (nostr_events), the way nostr/render.rs paints Home cards: image and
 * video links (by NIP-92 imeta mime or file extension) become attachments
 * and leave the text. PHP paints notification pages that Rust hands back
 * (grouped like cards), so without this a crossposted photo showed as a
 * bare link. Unchanged when the note isn't stored.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_masto_nostr_note_media(array $status, ?PDO $db = null): array
{
    $id = (string) ($status['vaak_nostr_event_id'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $id)) {
        return $status;
    }
    static $cache = [];
    if (!array_key_exists($id, $cache)) {
        $cache[$id] = null;
        try {
            $db ??= function_exists('ap_db') ? ap_db() : null;
            if ($db instanceof PDO) {
                $st = $db->prepare('SELECT content, tags FROM nostr_events WHERE id = ? LIMIT 1');
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                $cache[$id] = is_array($row) ? $row : null;
            }
        } catch (Throwable $e) {
            $cache[$id] = null;
        }
    }
    $row = $cache[$id];
    if (!is_array($row)) {
        return $status;
    }
    $tags = is_string($row['tags']) ? json_decode($row['tags'], true) : $row['tags'];
    $meta = [];
    foreach (is_array($tags) ? $tags : [] as $tag) {
        if (!is_array($tag) || ($tag[0] ?? '') !== 'imeta') {
            continue;
        }
        $url = $mime = $alt = '';
        foreach (array_slice($tag, 1) as $part) {
            [$k, $v] = array_pad(explode(' ', (string) $part, 2), 2, '');
            if ($k === 'url') {
                $url = trim($v);
            } elseif ($k === 'm') {
                $mime = strtolower(trim($v));
            } elseif ($k === 'alt') {
                $alt = mb_substr(trim($v), 0, 1500);
            }
        }
        if (str_starts_with($url, 'https://')) {
            $meta[$url] = [$mime, $alt];
        }
    }
    $kind = static function (string $url, string $mime): ?string {
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        $path = strtolower((string) preg_replace('/[?#].*$/', '', $url));
        if (preg_match('/\.(png|jpe?g|gif|webp|avif)$/', $path)) {
            return 'image';
        }
        return preg_match('/\.(mp4|webm|mov|m4v)$/', $path) ? 'video' : null;
    };
    $text = trim((string) $row['content']);
    $html = '';
    $media = [];
    $at = 0;
    $esc = static fn (string $t): string => str_replace("\n", '<br>', htmlspecialchars($t, ENT_QUOTES, 'UTF-8'));
    preg_match_all('~https?://[^\s<>"]+~', $text, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as [$raw, $pos]) {
        $url = rtrim($raw, '.,;:!?)]}"\'');
        $html .= $esc(substr($text, $at, $pos - $at));
        $at = $pos + strlen($url);
        [$mime, $alt] = $meta[$url] ?? ['', ''];
        $type = str_starts_with($url, 'https://') ? $kind($url, $mime) : null;
        // An imeta entry with no mime still marks attached media (Bluesky
        // getBlob links from bridges have no extension), as in render.rs.
        if ($type === null && $mime === '' && isset($meta[$url]) && str_starts_with($url, 'https://')) {
            $type = 'image';
        }
        if ($type !== null && count($media) < 4) {
            $media[] = [
                'id' => 'nostr:' . $id . '-m' . (count($media) + 1),
                'type' => $type,
                'url' => $url,
                'preview_url' => $type === 'image' ? $url : null,
                'remote_url' => $url,
                'description' => $alt !== '' ? $alt : null,
                'blurhash' => null,
            ];
            continue;
        }
        $shown = (string) preg_replace('~^https?://~', '', $url);
        if (mb_strlen($shown) > 48) {
            $shown = mb_substr($shown, 0, 47) . '…';
        }
        $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="nofollow noopener noreferrer">'
            . htmlspecialchars($shown, ENT_QUOTES, 'UTF-8') . '</a>';
    }
    $html .= $esc(substr($text, $at));
    if ($media === []) {
        return $status;
    }
    $html = (string) preg_replace('~^(\s*<br>\s*)+|(\s*<br>\s*)+$~', '', trim($html));
    $status['content'] = $html !== '' ? '<p>' . $html . '</p>' : '';
    $status['media_attachments'] = $media;
    return $status;
}

/**
 * Resolve a Bluesky handle/DID/profile URL to a linked VAAK owner_user_id (0 if none).
 */
function ap_masto_notif_bsky_owner_user_id(string $handleOrDidOrUrl): int
{
    $ref = trim($handleOrDidOrUrl);
    if ($ref === '') {
        return 0;
    }
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $ref, $m)) {
        $ref = rawurldecode($m[1]);
    }
    $ref = ltrim($ref, '@');
    if ($ref === '') {
        return 0;
    }
    static $cache = [];
    $cacheKey = strtolower($ref);
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }
    try {
        if (str_starts_with($ref, 'did:')) {
            $st = ap_db()->prepare('SELECT owner_user_id FROM bsky_sessions WHERE did = ? LIMIT 1');
            $st->execute([$ref]);
        } else {
            $st = ap_db()->prepare(
                'SELECT owner_user_id FROM bsky_sessions
                 WHERE lower(handle) = lower(?) OR lower(handle) = lower(?)
                 LIMIT 1'
            );
            $st->execute([$ref, ltrim($ref, '@')]);
        }
        $uid = (int) ($st->fetchColumn() ?: 0);
        $cache[$cacheKey] = $uid;
        return $uid;
    } catch (Throwable $e) {
        $cache[$cacheKey] = 0;
        return 0;
    }
}

/**
 * Stable identity key for Mentions twin-identity dedupe.
 * Linked Fedi + Bluesky accounts for the same VAAK user share one key.
 */
function ap_masto_notif_actor_identity_key(string $actorId): string
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '') {
        return 'unknown';
    }
    if (preg_match('~^https://mkultra\.monster/users/([^/?#]+)$~i', $actorId, $m)) {
        $uid = function_exists('ap_db_owner_user_id_for_actor')
            ? ap_db_owner_user_id_for_actor($actorId)
            : 0;
        if ($uid > 0) {
            return 'vaak:' . $uid;
        }
        return 'vaak:' . strtolower((string) $m[1]);
    }
    if (str_starts_with($actorId, 'https://bsky.app/') || str_starts_with($actorId, 'did:')) {
        $uid = ap_masto_notif_bsky_owner_user_id($actorId);
        if ($uid > 0) {
            return 'vaak:' . $uid;
        }
        if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $actorId, $m)) {
            return 'bsky:' . strtolower(rawurldecode($m[1]));
        }
        if (str_starts_with($actorId, 'did:')) {
            return 'bsky:' . strtolower($actorId);
        }
    }
    return 'actor:' . strtolower($actorId);
}

/**
 * Canonical status URI for Mentions like/boost grouping across Fedi/Bluesky twins.
 */
function ap_masto_notif_canonical_status_key(string $statusUri, int $ownerUserId = 0): string
{
    $statusUri = rtrim(trim($statusUri), '/');
    if ($statusUri === '') {
        return '';
    }
    if (str_starts_with($statusUri, 'https://mkultra.monster/users/')
        && str_contains($statusUri, '/notes/')) {
        return $statusUri;
    }
    $probe = $statusUri;
    if (str_starts_with($statusUri, 'https://bsky.app/')
        && function_exists('ap_bsky_at_uri_from_any_url')) {
        $at = ap_bsky_at_uri_from_any_url($statusUri);
        if (is_string($at) && str_starts_with($at, 'at://')) {
            $probe = $at;
        }
    }
    if ((str_starts_with($probe, 'at://') || str_starts_with($statusUri, 'https://bsky.app/'))
        && function_exists('ap_bsky_local_note_id_for_at_uri')) {
        $twin = ap_bsky_local_note_id_for_at_uri($probe, $ownerUserId, false);
        if (is_string($twin) && str_starts_with($twin, 'https://')) {
            return rtrim($twin, '/');
        }
    }
    if (str_starts_with($probe, 'at://') && function_exists('ap_bsky_crosspost_by_uri')) {
        $xp = ap_bsky_crosspost_by_uri($probe);
        if (is_array($xp)) {
            $note = rtrim((string) ($xp['note_id'] ?? ''), '/');
            if ($note !== '' && str_starts_with($note, 'https://')) {
                return $note;
            }
        }
    }
    return $statusUri;
}

/**
 * Drop Bluesky like/boost mention rows that duplicate a linked local VAAK
 * identity's action on the same (twin) status. Presentation + API fetch share
 * this so Mentions and Ice Cubes stay consistent.
 *
 * @param list<array{sort:int|float,kind:string,row:array}> $items
 * @return list<array{sort:int|float,kind:string,row:array}>
 */
function ap_masto_notifications_dedupe_twin_actions(array $items): array
{
    $best = [];
    $drop = [];
    foreach ($items as $i => $item) {
        if (!is_array($item) || (string) ($item['kind'] ?? '') !== 'mention') {
            continue;
        }
        $row = is_array($item['row'] ?? null) ? $item['row'] : null;
        if ($row === null) {
            continue;
        }
        $type = ap_masto_mention_notif_type($row);
        if (!in_array($type, ['favourite', 'reblog'], true)) {
            continue;
        }
        $actorId = (string) ($row['actor_id'] ?? '');
        $ident = ap_masto_notif_actor_identity_key($actorId);
        // Only collapse when the actor maps to a linked VAAK user.
        if (!str_starts_with($ident, 'vaak:')) {
            continue;
        }
        $target = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
        $canon = ap_masto_notif_canonical_status_key(
            $target,
            (int) ($row['owner_user_id'] ?? 0)
        );
        if ($canon === '') {
            continue;
        }
        $key = $type . ':' . $canon . ':' . $ident;
        $isBsky = ap_masto_mention_is_bluesky($row);
        if (!isset($best[$key])) {
            $best[$key] = ['i' => $i, 'bsky' => $isBsky];
            continue;
        }
        $prev = $best[$key];
        if ($isBsky && !$prev['bsky']) {
            $drop[$i] = true;
            continue;
        }
        if (!$isBsky && $prev['bsky']) {
            $drop[$prev['i']] = true;
            $best[$key] = ['i' => $i, 'bsky' => false];
            continue;
        }
        // Same class (both local or both Bluesky): keep the first (newer in DESC scan).
        $drop[$i] = true;
    }
    if ($drop === []) {
        return $items;
    }
    // Self-heal: soft-delete dropped Bluesky twin echoes so later Mentions
    // pages cannot resurrect them once the local row ages out of the window.
    if (function_exists('ap_mention_soft_delete_interaction')) {
        foreach ($drop as $di => $_) {
            $drow = is_array($items[$di]['row'] ?? null) ? $items[$di]['row'] : null;
            if ($drow === null || !ap_masto_mention_is_bluesky($drow)) {
                continue;
            }
            $dtype = ap_masto_mention_notif_type($drow);
            $dkind = $dtype === 'reblog' ? 'reblog' : 'like';
            $dtarget = ap_masto_mention_target_object_id((string) ($drow['object_id'] ?? ''));
            $dactor = (string) ($drow['actor_id'] ?? '');
            if ($dtarget !== '' && $dactor !== '') {
                try {
                    ap_mention_soft_delete_interaction(
                        $dactor,
                        $dtarget,
                        $dkind,
                        trim((string) ($drow['activity_id'] ?? '')) ?: null
                    );
                } catch (Throwable $e) {
                    // best-effort
                }
            }
        }
    }
    $out = [];
    foreach ($items as $i => $item) {
        if (!isset($drop[$i])) {
            $out[] = $item;
        }
    }
    return $out;
}

function ap_masto_mention_notif_type(array $row): ?string
{
    $activity = strtolower((string) ($row['activity_type'] ?? ''));
    $objType = strtolower((string) ($row['type'] ?? ''));
    if ($activity === 'webmention' || str_contains((string) ($row['object_id'] ?? ''), '#webmention-')) {
        return 'mention';
    }
    $objectId = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
    $ownerActor = rtrim((string) ($row['owner_actor_id'] ?? ''), '/');
    if ($ownerActor !== '') {
        $ourPrefix = $ownerActor;
    } else {
        $ourPrefix = ap_masto_session_actor_id();
    }
    $ourNote = str_starts_with($objectId, $ourPrefix . '/notes/')
        || str_starts_with($objectId, $ourPrefix . '/statuses/');
    $actorId = rtrim((string) ($row['actor_id'] ?? ''), '/');
    $isSelf = $actorId === $ourPrefix;

    // Never surface our own posts/replies as notifications (self-thread loopback).
    if ($isSelf) {
        return null;
    }

    // Bluesky-connected ingest: map by activity_type without requiring local AP note URLs.
    // Nostr rows come from the owner's linked npub the same way.
    if (ap_masto_mention_is_bluesky($row) || ap_masto_mention_is_nostr($row)) {
        // A Nostr zap (NIP-57) is a like with sats (ap_masto_mention_zap_sats).
        if ($activity === 'like' || $objType === 'like' || $activity === 'zap' || $objType === 'zap') {
            return 'favourite';
        }
        if ($activity === 'announce' || $objType === 'announce') {
            return 'reblog';
        }
        if ($activity === 'quote' || $activity === 'quotepost' || $objType === 'quote' || $objType === 'quotepost'
            || str_contains((string) ($row['object_id'] ?? ''), '#quote-')
            || str_contains((string) ($row['content'] ?? ''), '↪ QT')) {
            return 'quote';
        }
        // mention / reply Creates
        if ($activity === 'create' || $activity === 'mention' || $objType === 'note' || ($row['content'] ?? '') !== '') {
            return 'mention';
        }
        return null;
    }

    if ($activity === 'like' || $objType === 'like' || $activity === 'emojireact') {
        return 'favourite';
    }
    if ($activity === 'bite' || $objType === 'bite') {
        return 'bite';
    }
    if ($activity === 'announce' || $objType === 'announce') {
        // Boost of our post → reblog; boost of something else that tagged us → mention-ish
        return $ourNote ? 'reblog' : 'mention';
    }
    // Quote-boost of our post (Create with quote→our note, or Quote/QuotePost activity)
    if (ap_masto_mention_is_quote_of_ours($row)) {
        return 'quote';
    }
    // Author edited a post we favourited (never our own edits).
    // PeerTube/etc. federate frequent Video Updates (live metadata, timestamps)
    // that are not real “edits” — only Note-like objects count.
    if ($activity === 'update') {
        if ($ourNote) {
            return null;
        }
        if (!in_array($objType, ['note', 'article', 'page', 'question', ''], true)) {
            return null;
        }
        // Video watch URLs even if type was stored oddly
        if (str_contains($objectId, '/videos/') || str_contains($objectId, '/w/')) {
            return null;
        }
        if (function_exists('ap_masto_favourite_by_object_id') && ap_masto_favourite_by_object_id($objectId)) {
            return 'update';
        }
        return null;
    }
    if (in_array($objType, ['person', 'application', 'service', 'group'], true)) {
        return null;
    }
    // Create Note / Article / reply / bare content
    if (in_array($objType, ['note', 'article', 'page', 'question', ''], true) || ($row['content'] ?? '') !== '') {
        $inReplyTo = rtrim((string) ($row['in_reply_to'] ?? ''), '/');
        if ($inReplyTo !== '' && str_starts_with($inReplyTo, $ourPrefix . '/notes/')) {
            return 'mention';
        }
        $content = (string) ($row['content'] ?? '');
        if ($content !== '' && ap_content_addresses_local_actor($content, $ourPrefix)) {
            return 'mention';
        }
        $ownerUserId = (int) ($row['owner_user_id'] ?? 0);
        if ($ownerUserId < 1 && $ourPrefix !== '' && function_exists('ap_db_owner_user_id_for_actor')) {
            $ownerUserId = ap_db_owner_user_id_for_actor($ourPrefix);
        }
        if (
            $actorId !== ''
            && function_exists('ap_post_subscription_is')
            && ap_post_subscription_is($actorId, $ownerUserId > 0 ? $ownerUserId : null)
        ) {
            return 'status';
        }
        return null;
    }
    return null;
}

/**
 * Time-ordered notification ids (Mastodon snowflake shape).
 * Ice Cubes re-sorts by id — legacy mix of tiny mention ids + 1_000_000+ follow
 * ids pushed brand-new likes below older follows.
 */
function ap_masto_notification_id_for_mention(int $mentionId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        $createdAt = gmdate('c');
    }
    return ap_masto_snowflake_id($createdAt, $mentionId, 5);
}

function ap_masto_notification_id_for_follow_event(int $eventId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        $createdAt = gmdate('c');
    }
    return ap_masto_snowflake_id($createdAt, $eventId, 6);
}

function ap_masto_notification_id_for_poll(int $pollLocalId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        $createdAt = gmdate('c');
    }
    return ap_masto_snowflake_id($createdAt, $pollLocalId, 7);
}

/**
 * Push-only notification id for an inbound DM (type 8). Ice Cubes fetches
 * GET /api/v1/notifications/{notification_id} for every push and paints the
 * sender and type from that answer, so a DM push must carry an id that
 * resolves to the DM itself, never a bare direct_messages row id (which
 * parses as a legacy mention id and lands on someone else's like or boost).
 */
function ap_masto_notification_id_for_dm(int $dmId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        $createdAt = gmdate('c');
    }
    return ap_masto_snowflake_id($createdAt, $dmId, 8);
}

/**
 * Id for a push that has no stored notification behind it (type 9). It parses
 * to nothing, so GET /api/v1/notifications/{id} answers 404 and clients show
 * the push title and body as sent instead of borrowing an unrelated row.
 */
function ap_masto_notification_id_unresolvable(?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        $createdAt = gmdate('c');
    }
    return ap_masto_snowflake_id($createdAt, random_int(0, 99999999), 9);
}

/**
 * A v2 notification id carries its row's created_at second. Reject ids whose
 * second does not match the row, so a stray id can never borrow another row
 * that merely shares the low digits.
 */
function ap_masto_notification_id_matches_row(array $parsed, array $row, string $col = 'created_at'): bool
{
    if ((int) ($parsed['ver'] ?? 0) !== 2) {
        return true;
    }
    $sec = (int) ($parsed['sec'] ?? 0);
    $t = strtotime((string) ($row[$col] ?? ''));
    if ($sec < 1 || $t === false) {
        return false;
    }
    return abs($t - $sec) <= 1;
}

/**
 * @return array{kind:string,db_id:int,ver?:int}|null
 */
function ap_masto_parse_notification_id(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    // Legacy namespaces (pre-snowflake notifs)
    if ($id < 1000000) {
        return ['kind' => 'mention', 'db_id' => $id, 'ver' => 0];
    }
    if ($id < 2000000) {
        return ['kind' => 'follow', 'db_id' => $id - 1000000, 'ver' => 0];
    }
    if ($id < 3000000) {
        return ['kind' => 'poll', 'db_id' => $id - 2000000, 'ver' => 0];
    }
    // v2 notif snowflake (types 5–8; 9 = push with no stored row)
    if ($id >= 1000000000000000000) {
        $dbId = $id % 100000000;
        $typeNum = (int) floor(($id % 1000000000) / 100000000);
        $sec = intdiv($id, 1000000000);
        return match ($typeNum) {
            5 => ['kind' => 'mention', 'db_id' => $dbId, 'ver' => 2, 'sec' => $sec],
            6 => ['kind' => 'follow', 'db_id' => $dbId, 'ver' => 2, 'sec' => $sec],
            7 => ['kind' => 'poll', 'db_id' => $dbId, 'ver' => 2, 'sec' => $sec],
            8 => ['kind' => 'dm', 'db_id' => $dbId, 'ver' => 2, 'sec' => $sec],
            default => null,
        };
    }
    // v1
    $dbId = $id % 10000;
    $typeNum = (int) floor(($id % 100000) / 10000);
    return match ($typeNum) {
        5 => ['kind' => 'mention', 'db_id' => $dbId, 'ver' => 1],
        6 => ['kind' => 'follow', 'db_id' => $dbId, 'ver' => 1],
        7 => ['kind' => 'poll', 'db_id' => $dbId, 'ver' => 1],
        default => null,
    };
}

/**
 * Build one notification entity, or null.
 *
 * @param array{kind:string,row:array} $item
 */
function ap_masto_notification_entity(array $item): ?array
{
    $kind = $item['kind'];
    $row = $item['row'];
    if ($kind === 'follow') {
        $actorId = (string) ($row['actor_id'] ?? '');
        if ($actorId === '' || (function_exists('ap_row_is_hidden') ? ap_row_is_hidden($actorId, null, ap_db_masto_owner_user_id()) : ap_row_is_blocked($actorId))) {
            return null;
        }
        $createdAt = isset($row['created_at']) ? (string) $row['created_at'] : null;
        $id = ap_masto_notification_id_for_follow_event((int) $row['id'], $createdAt);
        return [
            'id' => $id,
            'type' => 'follow',
            'group_key' => 'ungrouped-' . $id,
            'created_at' => ap_masto_format_time($createdAt),
            'account' => ap_masto_remote_account($actorId),
            'status' => null,
        ];
    }

    if ($kind === 'poll') {
        // Synthetic poll-ended row from masto_polls
        $pollLocalId = (int) ($row['local_id'] ?? 0);
        $statusLocalId = (int) ($row['status_local_id'] ?? 0);
        if ($pollLocalId < 1 || $statusLocalId < 1) {
            return null;
        }
        $statusRow = ap_masto_status_by_local_id($statusLocalId);
        if (!$statusRow) {
            return null;
        }
        $status = ap_masto_status_from_row($statusRow);
        $created = (string) ($row['expires_at'] ?? $row['created_at'] ?? '');
        $id = ap_masto_notification_id_for_poll($pollLocalId, $created !== '' ? $created : null);
        // Mastodon: poll notif account = poll author (status.account), never the viewer session
        return [
            'id' => $id,
            'type' => 'poll',
            'group_key' => 'ungrouped-' . $id,
            'created_at' => ap_masto_format_time($created !== '' ? $created : null),
            'account' => is_array($status['account'] ?? null) ? $status['account'] : ap_masto_account(),
            'status' => $status,
        ];
    }

    // mention / favourite / reblog / quote / update from mentions table
    $notifActor = isset($row['actor_id']) ? (string) $row['actor_id'] : null;
    if (function_exists('ap_row_is_hidden') ? ap_row_is_hidden($notifActor, null, ap_db_masto_owner_user_id()) : ap_row_is_blocked($notifActor)) {
        return null;
    }
    $type = ap_masto_mention_notif_type($row);
    if ($type === null) {
        return null;
    }
    $actorId = (string) ($row['actor_id'] ?? '');
    $account = $actorId !== '' ? ap_masto_remote_account($actorId) : ap_masto_account();
    $status = null;
    $objectId = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
    $isBsky = ap_masto_mention_is_bluesky($row);
    $isNostr = ap_masto_mention_is_nostr($row);
    if ($isNostr) {
        // A like/repost shows the owner's own note; anything else the notifier's.
        $status = ap_masto_status_from_mention($row);
        if ($type === 'favourite' || $type === 'reblog') {
            $ownerActor = rtrim((string) ($row['owner_actor_id'] ?? ''), '/');
            $ownerAcct = $ownerActor !== '' && function_exists('ap_masto_account_for_local_url')
                ? ap_masto_account_for_local_url($ownerActor)
                : null;
            if (!is_array($ownerAcct) && function_exists('ap_masto_account')) {
                $ownerAcct = ap_masto_account();
            }
            if (is_array($ownerAcct)) {
                $status['account'] = $ownerAcct;
            }
            if (trim(strip_tags((string) ($status['content'] ?? ''))) === '') {
                $status['content'] = '<p>Nostr note</p>';
            }
            $status = ap_masto_nostr_note_media(ap_masto_nostr_status_fields($status, $objectId, ''));
        } else {
            $status = ap_masto_nostr_note_media(ap_masto_nostr_status_fields($status, $objectId, $actorId));
        }
    } elseif ($type === 'favourite' || $type === 'reblog') {
        $status = ap_masto_resolve_our_liked_status($objectId);
        // Bluesky likes/reposts: prefer the mapped VAAK post body when this was a cross-post.
        if ($status === null && $isBsky) {
            $subjectKey = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
            $mappedNote = null;
            if (str_starts_with($subjectKey, 'https://mkultra.monster/users/')
                && function_exists('ap_masto_status_by_note_id')) {
                $mappedNote = ap_masto_status_by_note_id($subjectKey);
            } else {
                if (!function_exists('ap_bsky_local_note_id_for_at_uri')) {
                    $bskyLib = __DIR__ . '/ap-bsky.php';
                    if (is_file($bskyLib)) {
                        require_once $bskyLib;
                    }
                }
                if (function_exists('ap_bsky_local_note_id_for_at_uri')) {
                    $noteId = ap_bsky_local_note_id_for_at_uri($subjectKey, (int) ($row['owner_user_id'] ?? 0));
                    if (is_string($noteId) && $noteId !== '' && function_exists('ap_masto_status_by_note_id')) {
                        $mappedNote = ap_masto_status_by_note_id($noteId);
                    }
                }
            }
            if (is_array($mappedNote) && function_exists('ap_masto_status_from_row')) {
                $status = ap_masto_status_from_row($mappedNote);
            }
        }
        if ($status === null && $isBsky) {
            $status = ap_masto_status_from_mention($row);
            // Favourite/reblog status must be *our* post; account on the notification
            // remains the remote actor. Rewrite the embedded status author to us.
            $ownerAcct = null;
            $ownerActor = rtrim((string) ($row['owner_actor_id'] ?? ''), '/');
            if ($ownerActor !== '' && function_exists('ap_masto_account_for_local_url')) {
                $ownerAcct = ap_masto_account_for_local_url($ownerActor);
            }
            if (!is_array($ownerAcct) && function_exists('ap_masto_account')) {
                $ownerAcct = ap_masto_account();
            }
            if (is_array($ownerAcct)) {
                $status['account'] = $ownerAcct;
            }
            $subjectUrl = ap_masto_mention_target_object_id((string) ($row['object_id'] ?? ''));
            if (str_starts_with($subjectUrl, 'https://bsky.app/')
                || str_starts_with($subjectUrl, 'https://mkultra.monster/')) {
                $status['url'] = $subjectUrl;
                $status['uri'] = $subjectUrl;
            }
            // Hydrate empty / placeholder body from Bluesky cache (common for likes on replies).
            $bodyPlain = trim(strip_tags((string) ($status['content'] ?? '')));
            $rowContent = (string) ($row['content'] ?? '');
            $needsPreview = $bodyPlain === ''
                || str_contains($rowContent, 'your Bluesky post')
                || $bodyPlain === 'Bluesky post'
                || str_contains((string) ($status['content'] ?? ''), 'Bluesky post');
            if ($needsPreview) {
                if (!function_exists('ap_bsky_subject_post_preview_text')) {
                    $bskyLib = __DIR__ . '/ap-bsky.php';
                    if (is_file($bskyLib)) {
                        require_once $bskyLib;
                    }
                }
                if (function_exists('ap_bsky_subject_post_preview_text')) {
                    $preview = ap_bsky_subject_post_preview_text(
                        $subjectUrl,
                        (int) ($row['owner_user_id'] ?? 0)
                    );
                    if ($preview !== '') {
                        $status['content'] = function_exists('ap_plain_text_to_html')
                            ? ap_plain_text_to_html($preview)
                            : ('<p>' . htmlspecialchars($preview, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>');
                        // Prefer local twin URL when available.
                        if (function_exists('ap_bsky_local_note_id_for_at_uri')) {
                            $twin = ap_bsky_local_note_id_for_at_uri(
                                $subjectUrl,
                                (int) ($row['owner_user_id'] ?? 0)
                            );
                            if (is_string($twin) && str_starts_with($twin, 'https://mkultra.monster/')) {
                                $status['url'] = rtrim($twin, '/');
                                $status['uri'] = rtrim($twin, '/');
                            }
                        }
                        $needsPreview = false;
                    }
                }
            }
            // Placeholder only when we truly have no body.
            if ($needsPreview) {
                $status['content'] = '<p>Bluesky post</p>';
            }
        }
        // Quote posts and media posts: carry the post's own media and the
        // quoted post (with its media) from the Bluesky cache.
        if ($status !== null && $isBsky) {
            $status = ap_masto_notif_bsky_subject_enrich(
                $status,
                ap_masto_mention_target_object_id((string) ($row['object_id'] ?? '')),
                (int) ($row['owner_user_id'] ?? 0)
            );
        }
        // Liked/boosted post gone (deleted) → drop the notification entirely
        if ($status === null) {
            return null;
        }
    } elseif ($type === 'bite') {
        // Post bite → show our post; user bite → synthetic status from mention content
        if (str_contains($objectId, '/notes/') || str_contains($objectId, '/statuses/')) {
            $status = ap_masto_resolve_our_liked_status($objectId)
                ?? ap_masto_status_from_mention($row);
        } else {
            $status = ap_masto_status_from_mention($row);
        }
    } elseif ($type === 'update') {
        // Edited remote status we favourited
        $looked = $objectId !== '' ? ap_masto_lookup_status_by_object_url($objectId, 1) : null;
        $status = $looked ?? ap_masto_status_from_mention($row);
    } elseif ($type === 'quote') {
        // Quoting status (the Create that quotes us)
        $status = ap_masto_status_from_mention($row);
    } else {
        $status = ap_masto_status_from_mention($row);
    }

    $createdAt = isset($row['created_at']) ? (string) $row['created_at'] : null;
    $id = ap_masto_notification_id_for_mention((int) $row['id'], $createdAt);
    $groupRef = is_array($status) && !empty($status['id'])
        ? (string) $status['id']
        : ($objectId !== '' ? rtrim($objectId, '/') : (string) $id);
    $groupKey = $type . '-' . substr(hash('sha256', ($actorId !== '' ? rtrim($actorId, '/') : '-') . '|' . $groupRef), 0, 24);
    $entity = [
        'id' => $id,
        'type' => $type,
        'group_key' => $groupKey,
        'created_at' => ap_masto_format_time($createdAt),
        'account' => $account,
        'status' => $status,
    ];
    $zapSats = $type === 'favourite' ? ap_masto_mention_zap_sats((string) ($row['object_id'] ?? '')) : 0;
    if ($zapSats > 0) {
        $entity['vaak_zap_sats'] = $zapSats;
    }
    return $entity;
}

/**
 * Mastodon 4.3+ / Ice Cubes grouped notifications payload.
 * Repeated favourite/reblog events sharing a target are collapsed into one
 * opaque group key; unsupported or non-targeted events remain individual.
 * Account payloads are de-duplicated in the root `accounts` array; groups
 * carry only sampled account IDs.
 *
 * Ice Cubes decodes most_recent_notification_id as a JSON integer. Every
 * other id in this payload is a JSON string. Non-standard types (Phyrian,
 * and any other value outside the Mastodon notification enum) are dropped
 * here so the web Mentions page can keep them while API clients do not.
 *
 * @param list<string> $types
 * @param list<string> $exclude
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,notification_groups:list<array<string,mixed>>,partial_accounts?:list<array<string,mixed>>}
 */
function ap_masto_notifications_grouped_fetch(int $limit = 40, ?string $maxId = null, ?string $sinceId = null, array $types = [], array $exclude = [], string $expandAccounts = 'full'): array
{
    $notifs = ap_masto_notifications_fetch_visible($limit, $maxId, $sinceId, $types, $exclude);
    return ap_masto_notifications_grouped_from_items(is_array($notifs) ? $notifs : [], $expandAccounts);
}

function ap_masto_https_avatar_fallback(): string
{
    if (defined('AP_REMOTE_AVATAR_FALLBACK') && is_string(AP_REMOTE_AVATAR_FALLBACK) && str_starts_with(AP_REMOTE_AVATAR_FALLBACK, 'https://')) {
        return AP_REMOTE_AVATAR_FALLBACK;
    }
    return 'https://mkultra.monster/img/avatar/default.webp';
}

function ap_masto_https_header_fallback(): string
{
    return 'https://mkultra.monster/img/gifs/waves.gif';
}

/**
 * Absolute https URL, or $fallback when the value is missing, relative, or an ActivityPub image object.
 */
function ap_masto_https_media_url(mixed $value, ?string $fallback = null, int $depth = 0): ?string
{
    if ($depth > 4) {
        return null;
    }
    $next = static function (?string $fallback, int $depth): ?string {
        return $fallback === null ? null : ap_masto_https_media_url($fallback, null, $depth + 1);
    };
    if (is_array($value)) {
        if (array_key_exists('url', $value) || array_key_exists('href', $value)) {
            return ap_masto_https_media_url($value['url'] ?? $value['href'] ?? null, $fallback, $depth + 1);
        }
        if (array_is_list($value) && isset($value[0])) {
            return ap_masto_https_media_url($value[0], $fallback, $depth + 1);
        }
        return $next($fallback, $depth);
    }
    if (!is_string($value)) {
        return $next($fallback, $depth);
    }
    $value = trim($value);
    $parts = $value === '' ? false : parse_url($value);
    $ok = is_array($parts)
        && ($parts['scheme'] ?? '') === 'https'
        && ($parts['host'] ?? '') !== ''
        && !isset($parts['user'])
        && !isset($parts['pass'])
        && preg_match('/\s/', $value) !== 1
        && filter_var($value, FILTER_VALIDATE_URL) !== false;
    if (!$ok || (function_exists('ap_account_media_is_broken_local') && ap_account_media_is_broken_local($value))) {
        return $next($fallback, $depth);
    }
    return $value;
}

function ap_masto_api_visibility(mixed $value): string
{
    $visibility = is_string($value) ? strtolower(trim($value)) : '';
    if ($visibility === 'local') {
        return 'unlisted';
    }
    if (in_array($visibility, ['followers', 'followers_only', 'mutual', 'private'], true)) {
        return 'private';
    }
    if (in_array($visibility, ['public', 'unlisted', 'direct'], true)) {
        return $visibility;
    }
    return 'public';
}

function ap_masto_notification_api_type(string $type): ?string
{
    $type = strtolower(trim($type));
    if ($type === 'bite') {
        return 'favourite';
    }
    if (str_starts_with($type, 'phyrian')) {
        return null;
    }
    $allowed = [
        'follow', 'follow_request', 'favourite', 'reblog', 'mention', 'quote',
        'poll', 'status', 'update', 'quoted_update', 'added_to_collection', 'collection_update',
    ];
    return in_array($type, $allowed, true) ? $type : null;
}

function ap_masto_api_time(mixed $value): string
{
    $iso = null;
    if (is_int($value)) {
        $iso = gmdate('c', $value);
    } elseif (is_string($value) && trim($value) !== '') {
        $iso = trim($value);
    }
    if ($iso !== null && function_exists('ap_masto_format_time')) {
        $formatted = ap_masto_format_time($iso);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $formatted) === 1) {
            return $formatted;
        }
    }
    return gmdate('Y-m-d\TH:i:s.000\Z');
}

function ap_masto_api_bool(mixed $value, bool $default = false): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int) $value !== 0;
    }
    if (is_string($value)) {
        $lower = strtolower(trim($value));
        if (in_array($lower, ['1', 'true', 'yes'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'no', ''], true)) {
            return false;
        }
    }
    return $default;
}

function ap_masto_api_int(mixed $value, int $default = 0): int
{
    if (is_bool($value)) {
        return $value ? 1 : 0;
    }
    if (is_int($value)) {
        return $value;
    }
    if (is_float($value) || (is_string($value) && is_numeric($value))) {
        return (int) $value;
    }
    return $default;
}

/** Notification ids must round-trip through a signed 64-bit integer for Ice Cubes. */
function ap_masto_api_digit_id(mixed $value): ?string
{
    if (is_int($value)) {
        return $value > 0 ? (string) $value : null;
    }
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if ($value === '' || preg_match('/^[1-9]\d*$/', $value) !== 1) {
        return null;
    }
    $asInt = (int) $value;
    if ($asInt <= 0 || (string) $asInt !== $value) {
        return null;
    }
    return $value;
}

function ap_masto_api_string_id(mixed $value): ?string
{
    if (is_int($value)) {
        return (string) $value;
    }
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    return $value === '' ? null : $value;
}

function ap_masto_api_nullable_id(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    return ap_masto_api_string_id($value);
}

/**
 * @return list<array{name:string,value:string,verified_at:?string}>
 */
function ap_masto_api_fields(mixed $fields): array
{
    if (!is_array($fields)) {
        return [];
    }
    $out = [];
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $name = $field['name'] ?? '';
        $value = $field['value'] ?? '';
        if (!is_string($name)) {
            $name = is_scalar($name) ? (string) $name : '';
        }
        if (!is_string($value)) {
            $value = is_scalar($value) ? (string) $value : '';
        }
        $verified = $field['verified_at'] ?? null;
        $out[] = [
            'name' => $name,
            'value' => $value,
            'verified_at' => is_string($verified) && $verified !== '' ? $verified : null,
        ];
    }
    return $out;
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_api_emojis(mixed $emojis): array
{
    if (!is_array($emojis)) {
        return [];
    }
    $out = [];
    foreach ($emojis as $emoji) {
        if (!is_array($emoji)) {
            continue;
        }
        $short = $emoji['shortcode'] ?? '';
        if (!is_string($short) || $short === '') {
            continue;
        }
        $url = ap_masto_https_media_url($emoji['url'] ?? null, null);
        $static = ap_masto_https_media_url($emoji['static_url'] ?? null, $url);
        if ($url === null || $static === null) {
            continue;
        }
        $item = [
            'shortcode' => $short,
            'url' => $url,
            'static_url' => $static,
            'visible_in_picker' => ap_masto_api_bool($emoji['visible_in_picker'] ?? true, true),
        ];
        if (is_string($emoji['category'] ?? null)) {
            $item['category'] = $emoji['category'];
        }
        $out[] = $item;
    }
    return $out;
}

function ap_masto_api_media_meta(mixed $meta): ?array
{
    if (!is_array($meta) || array_is_list($meta)) {
        return null;
    }
    $original = $meta['original'] ?? null;
    if (!is_array($original) || array_is_list($original)) {
        return null;
    }
    $clean = [];
    if (isset($original['width']) && is_numeric($original['width']) && !is_string($original['width'])) {
        $clean['width'] = (int) $original['width'];
    } elseif (isset($original['width']) && is_string($original['width']) && is_numeric($original['width'])) {
        $clean['width'] = (int) $original['width'];
    }
    if (isset($original['height']) && is_numeric($original['height'])) {
        $clean['height'] = (int) $original['height'];
    }
    return $clean === [] ? null : ['original' => $clean];
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_api_media_list(mixed $list): array
{
    if (!is_array($list)) {
        return [];
    }
    $out = [];
    foreach ($list as $media) {
        if (!is_array($media)) {
            continue;
        }
        $id = ap_masto_api_string_id($media['id'] ?? null);
        if ($id === null) {
            continue;
        }
        $type = is_string($media['type'] ?? null) ? $media['type'] : 'unknown';
        if (!in_array($type, ['unknown', 'image', 'gifv', 'video', 'audio'], true)) {
            $type = 'unknown';
        }
        $out[] = [
            'id' => $id,
            'type' => $type,
            'url' => ap_masto_https_media_url($media['url'] ?? null, null),
            'preview_url' => ap_masto_https_media_url($media['preview_url'] ?? null, null),
            'remote_url' => ap_masto_https_media_url($media['remote_url'] ?? null, null),
            'text_url' => ap_masto_https_media_url($media['text_url'] ?? null, null),
            'meta' => ap_masto_api_media_meta($media['meta'] ?? null),
            'description' => is_string($media['description'] ?? null) ? $media['description'] : null,
            'blurhash' => is_string($media['blurhash'] ?? null) && $media['blurhash'] !== '' ? $media['blurhash'] : null,
        ];
    }
    return $out;
}

/**
 * @return list<array{id:string,username:string,acct:string,url:string}>
 */
function ap_masto_api_mentions(mixed $list): array
{
    if (!is_array($list)) {
        return [];
    }
    $out = [];
    foreach ($list as $mention) {
        if (!is_array($mention)) {
            continue;
        }
        $id = ap_masto_api_string_id($mention['id'] ?? null);
        $username = is_string($mention['username'] ?? null) ? trim($mention['username']) : '';
        $acct = is_string($mention['acct'] ?? null) ? trim($mention['acct']) : '';
        $url = ap_masto_https_media_url($mention['url'] ?? null, null);
        if ($id === null || $username === '' || $acct === '' || $url === null) {
            continue;
        }
        $out[] = [
            'id' => $id,
            'username' => $username,
            'acct' => $acct,
            'url' => $url,
        ];
    }
    return $out;
}

/**
 * @return list<array{name:string,url:string}>
 */
function ap_masto_api_tags(mixed $list): array
{
    if (!is_array($list)) {
        return [];
    }
    $out = [];
    foreach ($list as $tag) {
        if (!is_array($tag)) {
            continue;
        }
        $name = is_string($tag['name'] ?? null) ? trim($tag['name']) : '';
        if ($name === '') {
            continue;
        }
        $url = is_string($tag['url'] ?? null) ? trim($tag['url']) : '';
        if ($url === '') {
            $url = 'https://mkultra.monster/tags/' . rawurlencode(ltrim($name, '#'));
        }
        $out[] = ['name' => $name, 'url' => $url];
    }
    return $out;
}

function ap_masto_api_card(mixed $card): ?array
{
    if (!is_array($card)) {
        return null;
    }
    $url = is_string($card['url'] ?? null) ? trim($card['url']) : '';
    if ($url === '') {
        return null;
    }
    $type = is_string($card['type'] ?? null) ? $card['type'] : 'link';
    if (!in_array($type, ['link', 'photo', 'video', 'rich'], true)) {
        $type = 'link';
    }
    return [
        'url' => $url,
        'title' => is_string($card['title'] ?? null) ? $card['title'] : '',
        'description' => is_string($card['description'] ?? null) ? $card['description'] : '',
        'type' => $type,
        'image' => ap_masto_https_media_url($card['image'] ?? null, null),
        'width' => ap_masto_api_int($card['width'] ?? 0),
        'height' => ap_masto_api_int($card['height'] ?? 0),
    ];
}

function ap_masto_api_poll(mixed $poll): ?array
{
    if (!is_array($poll)) {
        return null;
    }
    $id = ap_masto_api_string_id($poll['id'] ?? null);
    if ($id === null) {
        return null;
    }
    $options = [];
    foreach (is_array($poll['options'] ?? null) ? $poll['options'] : [] as $opt) {
        if (!is_array($opt)) {
            continue;
        }
        $title = $opt['title'] ?? '';
        if (!is_string($title)) {
            $title = is_scalar($title) ? (string) $title : '';
        }
        $votes = $opt['votes_count'] ?? null;
        $options[] = [
            'title' => $title,
            'votes_count' => is_numeric($votes) ? (int) $votes : null,
        ];
    }
    $expires = $poll['expires_at'] ?? null;
    return [
        'id' => $id,
        'expires_at' => is_string($expires) && trim($expires) !== '' ? ap_masto_api_time($expires) : null,
        'expired' => ap_masto_api_bool($poll['expired'] ?? false),
        'multiple' => ap_masto_api_bool($poll['multiple'] ?? false),
        'votes_count' => ap_masto_api_int($poll['votes_count'] ?? 0),
        'voters_count' => array_key_exists('voters_count', $poll) && $poll['voters_count'] !== null
            ? ap_masto_api_int($poll['voters_count'])
            : null,
        'voted' => array_key_exists('voted', $poll) && $poll['voted'] !== null
            ? ap_masto_api_bool($poll['voted'])
            : null,
        'own_votes' => is_array($poll['own_votes'] ?? null) ? array_values(array_map('intval', $poll['own_votes'])) : null,
        'options' => $options,
    ];
}

/**
 * @return array{current_user:string,automatic:list<string>,manual:list<string>}
 */
function ap_masto_api_quote_approval(mixed $value): array
{
    $current = 'automatic';
    $automatic = [];
    $manual = [];
    if (is_array($value)) {
        $raw = $value['current_user'] ?? '';
        if (is_string($raw) && in_array($raw, ['automatic', 'manual', 'denied', 'unknown'], true)) {
            $current = $raw;
        }
        foreach (['automatic' => 'automatic', 'manual' => 'manual'] as $key => $which) {
            $list = [];
            if (is_array($value[$key] ?? null)) {
                foreach ($value[$key] as $item) {
                    if (is_string($item) || is_int($item)) {
                        $list[] = (string) $item;
                    }
                }
            }
            if ($which === 'automatic') {
                $automatic = $list;
            } else {
                $manual = $list;
            }
        }
    }
    return [
        'current_user' => $current,
        'automatic' => $automatic,
        'manual' => $manual,
    ];
}

function ap_masto_api_quote(mixed $quote, int $depth): ?array
{
    if (!is_array($quote)) {
        return null;
    }
    $state = is_string($quote['state'] ?? null) ? $quote['state'] : 'pending';
    if (!in_array($state, ['accepted', 'pending', 'rejected', 'revoked', 'deleted', 'unauthorized'], true)) {
        $state = 'pending';
    }
    $quoted = null;
    if ($depth < 2 && is_array($quote['quoted_status'] ?? null)) {
        $quoted = ap_masto_api_status($quote['quoted_status'], $depth + 1);
    }
    $qid = null;
    if ($quoted !== null) {
        $qid = (string) $quoted['id'];
    } else {
        $qid = ap_masto_api_nullable_id($quote['quoted_status_id'] ?? null);
    }
    return [
        'state' => $state,
        'quoted_status' => $quoted,
        'quoted_status_id' => $qid,
    ];
}

function ap_masto_api_application(mixed $app): ?array
{
    if (!is_array($app)) {
        return null;
    }
    $name = $app['name'] ?? '';
    if (!is_string($name)) {
        $name = '';
    }
    return [
        'name' => $name,
        'website' => ap_masto_https_media_url($app['website'] ?? null, null),
    ];
}

function ap_masto_api_account(?array $account, int $depth = 0): ?array
{
    if ($account === null || $depth > 2) {
        return null;
    }
    $id = ap_masto_api_string_id($account['id'] ?? null);
    if ($id === null) {
        return null;
    }
    $username = is_string($account['username'] ?? null) ? trim($account['username']) : '';
    if ($username === '') {
        $username = 'user';
    }
    $acct = is_string($account['acct'] ?? null) ? trim($account['acct']) : '';
    if ($acct === '') {
        $acct = $username;
    }
    $display = $account['display_name'] ?? null;
    if (!is_string($display)) {
        $display = $username;
    }
    $avatar = ap_masto_https_media_url($account['avatar'] ?? null, ap_masto_https_avatar_fallback())
        ?? ap_masto_https_avatar_fallback();
    $header = ap_masto_https_media_url($account['header'] ?? null, ap_masto_https_header_fallback())
        ?? ap_masto_https_header_fallback();
    $out = [
        'id' => $id,
        'username' => $username,
        'acct' => $acct,
        'display_name' => $display,
        'locked' => ap_masto_api_bool($account['locked'] ?? false),
        'bot' => ap_masto_api_bool($account['bot'] ?? false),
        'discoverable' => ap_masto_api_bool($account['discoverable'] ?? false),
        'created_at' => ap_masto_api_time($account['created_at'] ?? null),
        'note' => is_string($account['note'] ?? null) ? $account['note'] : '',
        'url' => ap_masto_https_media_url($account['url'] ?? ($account['uri'] ?? null), null),
        'avatar' => $avatar,
        'avatar_static' => ap_masto_https_media_url($account['avatar_static'] ?? null, $avatar) ?? $avatar,
        'header' => $header,
        'header_static' => ap_masto_https_media_url($account['header_static'] ?? null, $header) ?? $header,
        'followers_count' => ap_masto_api_int($account['followers_count'] ?? 0),
        'following_count' => ap_masto_api_int($account['following_count'] ?? 0),
        'statuses_count' => ap_masto_api_int($account['statuses_count'] ?? 0),
        'last_status_at' => is_string($account['last_status_at'] ?? null) ? $account['last_status_at'] : null,
        'emojis' => ap_masto_api_emojis($account['emojis'] ?? []),
        'fields' => ap_masto_api_fields($account['fields'] ?? []),
    ];
    if ($depth < 2 && is_array($account['moved'] ?? null)) {
        $moved = ap_masto_api_account($account['moved'], $depth + 1);
        if ($moved !== null) {
            $out['moved'] = $moved;
        }
    }
    return $out;
}

/**
 * @param array<string,mixed> $account
 * @return array<string,mixed>
 */
function ap_masto_api_partial_account(array $account): array
{
    $avatar = ap_masto_https_media_url($account['avatar'] ?? null, ap_masto_https_avatar_fallback())
        ?? ap_masto_https_avatar_fallback();
    $url = ap_masto_https_media_url($account['url'] ?? null, null) ?? 'https://mkultra.monster/';
    return [
        'id' => (string) ($account['id'] ?? ''),
        'acct' => (string) ($account['acct'] ?? $account['username'] ?? 'user'),
        'url' => $url,
        'avatar' => $avatar,
        'avatar_static' => ap_masto_https_media_url($account['avatar_static'] ?? null, $avatar) ?? $avatar,
        'locked' => ap_masto_api_bool($account['locked'] ?? false),
        'bot' => ap_masto_api_bool($account['bot'] ?? false),
    ];
}

function ap_masto_api_status(?array $status, int $depth = 0): ?array
{
    if ($status === null || $depth > 3) {
        return null;
    }
    if ($depth === 0) {
        $status = ap_masto_rehome_flattened_quote_media($status);
    }
    $id = ap_masto_api_string_id($status['id'] ?? null);
    $account = ap_masto_api_account(is_array($status['account'] ?? null) ? $status['account'] : null);
    if ($id === null || $account === null) {
        return null;
    }
    $content = $status['content'] ?? '';
    if (!is_string($content)) {
        $content = '';
    }
    $spoiler = $status['spoiler_text'] ?? '';
    if (!is_string($spoiler)) {
        $spoiler = '';
    }
    $edited = $status['edited_at'] ?? null;
    $reblog = null;
    if ($depth < 1 && is_array($status['reblog'] ?? null)) {
        $reblog = ap_masto_api_status($status['reblog'], $depth + 1);
    }
    $out = [
        'id' => $id,
        'created_at' => ap_masto_api_time($status['created_at'] ?? null),
        'edited_at' => is_string($edited) && trim($edited) !== '' ? ap_masto_api_time($edited) : null,
        'in_reply_to_id' => ap_masto_api_nullable_id($status['in_reply_to_id'] ?? null),
        'in_reply_to_account_id' => ap_masto_api_nullable_id($status['in_reply_to_account_id'] ?? null),
        'sensitive' => ap_masto_api_bool($status['sensitive'] ?? false),
        'spoiler_text' => $spoiler,
        'visibility' => ap_masto_api_visibility($status['visibility'] ?? 'public'),
        'language' => is_string($status['language'] ?? null) && $status['language'] !== '' ? $status['language'] : null,
        'uri' => is_string($status['uri'] ?? null) ? $status['uri'] : null,
        'url' => is_string($status['url'] ?? null) ? $status['url'] : null,
        'replies_count' => ap_masto_api_int($status['replies_count'] ?? 0),
        'reblogs_count' => ap_masto_api_int($status['reblogs_count'] ?? 0),
        'favourites_count' => ap_masto_api_int($status['favourites_count'] ?? 0),
        'quotes_count' => ap_masto_api_int($status['quotes_count'] ?? 0),
        'favourited' => ap_masto_api_bool($status['favourited'] ?? false),
        'reblogged' => ap_masto_api_bool($status['reblogged'] ?? false),
        'bookmarked' => ap_masto_api_bool($status['bookmarked'] ?? false),
        'pinned' => ap_masto_api_bool($status['pinned'] ?? false),
        'content' => $content,
        'reblog' => $reblog,
        'media_attachments' => ap_masto_api_media_list($status['media_attachments'] ?? []),
        'mentions' => ap_masto_api_mentions($status['mentions'] ?? []),
        'tags' => ap_masto_api_tags($status['tags'] ?? []),
        'emojis' => ap_masto_api_emojis($status['emojis'] ?? []),
        'card' => ap_masto_api_card($status['card'] ?? null),
        'poll' => ap_masto_api_poll($status['poll'] ?? null),
        'account' => $account,
    ];
    if (is_array($status['application'] ?? null)) {
        $app = ap_masto_api_application($status['application']);
        if ($app !== null) {
            $out['application'] = $app;
        }
    }
    if (is_array($status['quote'] ?? null)) {
        $quote = ap_masto_api_quote($status['quote'], $depth);
        if ($quote !== null) {
            $out['quote'] = $quote;
        }
    }
    if (is_array($status['quote_approval'] ?? null)) {
        $out['quote_approval'] = ap_masto_api_quote_approval($status['quote_approval']);
    }
    return $out;
}

function ap_masto_api_notification(array $n): ?array
{
    $type = ap_masto_notification_api_type((string) ($n['type'] ?? ''));
    if ($type === null) {
        return null;
    }
    $id = ap_masto_api_digit_id($n['id'] ?? null);
    if ($id === null) {
        return null;
    }
    $account = ap_masto_api_account(is_array($n['account'] ?? null) ? $n['account'] : null);
    if ($account === null) {
        return null;
    }
    $status = ap_masto_api_status(is_array($n['status'] ?? null) ? $n['status'] : null);
    $groupKey = isset($n['group_key']) && is_string($n['group_key']) && $n['group_key'] !== ''
        ? $n['group_key']
        : ('ungrouped-' . $id);
    return [
        'id' => $id,
        'type' => $type,
        'group_key' => $groupKey,
        'created_at' => ap_masto_api_time($n['created_at'] ?? null),
        'account' => $account,
        'status' => $status,
    ];
}

/**
 * @param list<mixed> $notifs
 * @return list<array<string,mixed>>
 */
function ap_masto_notifications_api_list(array $notifs): array
{
    $out = [];
    foreach ($notifs as $n) {
        if (!is_array($n)) {
            continue;
        }
        $one = ap_masto_api_notification($n);
        if ($one !== null) {
            $out[] = $one;
        }
    }
    return $out;
}

/**
 * v2 group key for a like or boost: the post's canonical key, so Fedi and
 * Bluesky twins of one post land in one group. Null keeps the item's own key.
 * Hashed so the key stays URL-safe for /api/v2/notifications/{group_key}.
 */
function ap_masto_notification_v2_group_key(string $type, array $status): ?string
{
    if (!in_array($type, ['favourite', 'reblog'], true)) {
        return null;
    }
    $statusKey = rtrim((string) ($status['uri'] ?? $status['url'] ?? ''), '/');
    if ($statusKey === '') {
        return null;
    }
    if (function_exists('ap_masto_notif_canonical_status_key')) {
        $ownerHint = 0;
        $owner = $status['account']['uri'] ?? null;
        if (is_string($owner) && $owner !== '' && function_exists('ap_db_owner_user_id_for_actor')) {
            $ownerHint = (int) ap_db_owner_user_id_for_actor($owner);
        }
        $canonical = ap_masto_notif_canonical_status_key($statusKey, $ownerHint);
        if ($canonical !== '') {
            $statusKey = $canonical;
        }
    }
    return $type . '-' . substr(hash('sha256', $statusKey), 0, 24);
}

/** One key per person, so a linked Fedi/Bluesky pair counts once in a group. */
function ap_masto_notification_v2_identity_key(array $account): string
{
    $ref = rtrim((string) ($account['uri'] ?? $account['url'] ?? ''), '/');
    if ($ref !== '' && function_exists('ap_masto_notif_actor_identity_key')) {
        return ap_masto_notif_actor_identity_key($ref);
    }
    return (string) ($account['id'] ?? $ref);
}

/**
 * @param list<mixed> $notifs
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,notification_groups:list<array<string,mixed>>,partial_accounts?:list<array<string,mixed>>}
 */
function ap_masto_notifications_grouped_from_items(array $notifs, string $expandAccounts = 'full'): array
{
    $expand = $expandAccounts === 'partial_avatars' ? 'partial_avatars' : 'full';
    $accounts = [];
    $statuses = [];
    $groups = [];
    $groupIndex = [];
    $groupIdents = [];
    $statusTypes = ['mention', 'status', 'reblog', 'favourite', 'poll', 'update', 'quote', 'quoted_update'];
    foreach ($notifs as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $n = ap_masto_api_notification($raw);
        if ($n === null) {
            continue;
        }
        $acct = $n['account'];
        $acctId = (string) $acct['id'];
        $accounts[$acctId] = $acct;
        $status = $n['status'];
        $statusId = null;
        if (is_array($status) && isset($status['id'])) {
            $statusId = (string) $status['id'];
            $statuses[$statusId] = $status;
        }
        $nid = (string) $n['id'];
        $nidInt = (int) $nid;
        $type = (string) $n['type'];
        // Same collapse as the web Notifications view: likes and boosts of one
        // post share a group across accounts and Fedi/Bluesky twins. Every
        // other type keeps its own key, which clients can fetch back by id.
        $groupKey = ap_masto_notification_v2_group_key($type, is_array($status) ? $status : [])
            ?? (string) $n['group_key'];
        $ident = ap_masto_notification_v2_identity_key($acct);
        $createdAt = (string) $n['created_at'];
        if (isset($groupIndex[$groupKey])) {
            $idx = $groupIndex[$groupKey];
            $existing = $groups[$idx];
            // A linked Fedi/Bluesky pair is one person, as on the web.
            if (isset($groupIdents[$idx][$ident])) {
                $existing['page_min_id'] = (string) min((int) $existing['page_min_id'], $nidInt);
                $existing['page_max_id'] = (string) max((int) $existing['page_max_id'], $nidInt);
                $groups[$idx] = $existing;
                continue;
            }
            $groupIdents[$idx][$ident] = true;
            $existing['notifications_count'] = (int) $existing['notifications_count'] + 1;
            $existingMin = (int) $existing['page_min_id'];
            $existingMax = (int) $existing['page_max_id'];
            $existing['page_min_id'] = (string) min($existingMin, $nidInt);
            $existing['page_max_id'] = (string) max($existingMax, $nidInt);
            if ($nidInt >= (int) $existing['most_recent_notification_id']) {
                $existing['most_recent_notification_id'] = $nidInt;
                $existing['latest_page_notification_at'] = $createdAt;
            }
            if (!in_array($acctId, $existing['sample_account_ids'], true) && count($existing['sample_account_ids']) < 3) {
                $existing['sample_account_ids'][] = $acctId;
            }
            if ($statusId !== null && array_key_exists('status_id', $existing) && $existing['status_id'] === null) {
                $existing['status_id'] = $statusId;
            }
            $groups[$idx] = $existing;
            continue;
        }
        $group = [
            'group_key' => $groupKey,
            'notifications_count' => 1,
            'type' => $type,
            'most_recent_notification_id' => $nidInt,
            'page_min_id' => $nid,
            'page_max_id' => $nid,
            'latest_page_notification_at' => $createdAt,
            'sample_account_ids' => [$acctId],
        ];
        if (in_array($type, $statusTypes, true)) {
            $group['status_id'] = $statusId;
        }
        $groupIndex[$groupKey] = count($groups);
        $groupIdents[count($groups)] = [$ident => true];
        $groups[] = $group;
    }
    $referencedAccounts = [];
    $referencedStatuses = [];
    foreach ($groups as $group) {
        foreach ($group['sample_account_ids'] as $sampleId) {
            $referencedAccounts[(string) $sampleId] = true;
        }
        if (isset($group['status_id']) && is_string($group['status_id']) && $group['status_id'] !== '') {
            $referencedStatuses[$group['status_id']] = true;
        }
    }
    $primary = [];
    foreach ($groups as $group) {
        $first = $group['sample_account_ids'][0] ?? '';
        if ($first !== '') {
            $primary[$first] = true;
        }
    }
    $fullAccounts = [];
    $partialAccounts = [];
    foreach ($accounts as $id => $account) {
        if (!isset($referencedAccounts[$id])) {
            continue;
        }
        if ($expand === 'partial_avatars' && !isset($primary[$id])) {
            $partialAccounts[] = ap_masto_api_partial_account($account);
            continue;
        }
        $fullAccounts[] = $account;
    }
    $fullStatuses = [];
    foreach ($statuses as $id => $status) {
        if (isset($referencedStatuses[$id])) {
            $fullStatuses[] = $status;
        }
    }
    $out = [
        'accounts' => $fullAccounts,
        'statuses' => $fullStatuses,
        'notification_groups' => $groups,
    ];
    if ($expand === 'partial_avatars') {
        $out['partial_accounts'] = $partialAccounts;
    }
    return $out;
}

/**
 * One group from an already-sanitized grouped payload, with only the accounts and statuses it references.
 *
 * @param array<string,mixed> $grouped
 * @return array<string,mixed>|null
 */
function ap_masto_notifications_grouped_slice(array $grouped, string $key): ?array
{
    $match = null;
    foreach (is_array($grouped['notification_groups'] ?? null) ? $grouped['notification_groups'] : [] as $group) {
        if (is_array($group) && (string) ($group['group_key'] ?? '') === $key) {
            $match = $group;
            break;
        }
    }
    if ($match === null) {
        return null;
    }
    $want = [];
    foreach (is_array($match['sample_account_ids'] ?? null) ? $match['sample_account_ids'] : [] as $id) {
        $want[(string) $id] = true;
    }
    $accounts = [];
    foreach (is_array($grouped['accounts'] ?? null) ? $grouped['accounts'] : [] as $account) {
        if (is_array($account) && isset($want[(string) ($account['id'] ?? '')])) {
            $accounts[] = $account;
        }
    }
    $partial = [];
    foreach (is_array($grouped['partial_accounts'] ?? null) ? $grouped['partial_accounts'] : [] as $account) {
        if (is_array($account) && isset($want[(string) ($account['id'] ?? '')])) {
            $partial[] = $account;
        }
    }
    $statuses = [];
    $statusId = $match['status_id'] ?? null;
    if (is_string($statusId) && $statusId !== '') {
        foreach (is_array($grouped['statuses'] ?? null) ? $grouped['statuses'] : [] as $status) {
            if (is_array($status) && (string) ($status['id'] ?? '') === $statusId) {
                $statuses[] = $status;
            }
        }
    }
    $out = [
        'accounts' => $accounts,
        'statuses' => $statuses,
        'notification_groups' => [$match],
    ];
    if (array_key_exists('partial_accounts', $grouped)) {
        $out['partial_accounts'] = $partial;
    }
    return $out;
}

/**
 * Internal projection provenance; never part of the public notification DTO.
 * 3 = status.content is the reply or quote commentary only (no ↩ parent preview).
 * Older bodies baked that preview and must be rebuilt from the mention row.
 */
function ap_notification_projection_payload(array $item): string|false
{
    $item['_vaak_reply_preview_version'] = 3;
    return json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Legacy projection bodies must be rebuilt from canonical rows, never heuristically stripped. */
function ap_notification_projection_item(array $item): ?array
{
    if (($item['_vaak_reply_preview_version'] ?? null) !== 3) return null;
    unset($item['_vaak_reply_preview_version']);
    return $item;
}

/** Write a bounded, rebuildable notification response projection. */
function ap_notification_projection_write(int $ownerUserId, array $items): void
{
    if ($ownerUserId <= 0 || $items === []) {
        return;
    }
    // A hidden Bluesky sender must not land in the projection. Read-time
    // filtering still drops a row written before this check existed.
    if (function_exists('ap_notifications_drop_bsky_hidden_senders')) {
        $items = ap_notifications_drop_bsky_hidden_senders($items, $ownerUserId);
        if ($items === []) {
            return;
        }
    }
    try {
        $db = ap_db();
        $st = $db->prepare(
            'INSERT INTO ap_notification_projection
                (owner_user_id, notification_id, notification_type, actor_id, status_id, payload_json, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(owner_user_id, notification_id) DO UPDATE SET
                notification_type = excluded.notification_type,
                actor_id = excluded.actor_id,
                status_id = excluded.status_id,
                payload_json = excluded.payload_json,
                created_at = excluded.created_at,
                updated_at = excluded.updated_at'
        );
        $now = gmdate('c');
        foreach (array_slice($items, 0, 80) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $notificationId = trim((string) ($item['id'] ?? ''));
            if ($notificationId === '') {
                continue;
            }
            $account = is_array($item['account'] ?? null) ? $item['account'] : [];
            $status = is_array($item['status'] ?? null) ? $item['status'] : [];
            $created = trim((string) ($item['created_at'] ?? $now));
            $payload = ap_notification_projection_payload($item);
            if (!is_string($payload) || $payload === '') {
                continue;
            }
            $st->execute([
                $ownerUserId,
                $notificationId,
                (string) ($item['type'] ?? 'mention'),
                (string) ($account['id'] ?? ''),
                (string) ($status['id'] ?? ''),
                $payload,
                $created !== '' ? $created : $now,
                $now,
            ]);
        }
    } catch (Throwable $e) {
        // Projection writes are rebuildable and must never break notifications.
        error_log('[ap-masto] notification projection write skipped: ' . $e->getMessage());
    }
}

/** @return list<array<string,mixed>> */
function ap_notification_projection_read(int $ownerUserId, int $limit, array $want, array $exclude): array
{
    if ($ownerUserId <= 0 || $limit < 1) return [];
    try {
        $cutoff = gmdate('c', time() - 900);
        $st = ap_db()->prepare(
            'SELECT payload_json FROM ap_notification_projection
             WHERE owner_user_id = ? AND updated_at >= ?
             ORDER BY created_at DESC, notification_id DESC LIMIT 80'
        );
        $st->execute([$ownerUserId, $cutoff]);
        $out = [];
        $items = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $item = json_decode((string) ($row['payload_json'] ?? ''), true);
            if (!is_array($item)) return [];
            $item = ap_notification_projection_item($item);
            if ($item === null) return [];
            $items[] = $item;
        }
        if (function_exists('ap_notifications_drop_bsky_hidden_senders')) {
            $items = ap_notifications_drop_bsky_hidden_senders($items, $ownerUserId);
        }
        foreach ($items as $item) {
            $type = (string) ($item['type'] ?? '');
            if ($type === '' || !in_array($type, $want, true) || in_array($type, $exclude, true)) continue;
            $acct = is_array($item['account'] ?? null) ? $item['account'] : [];
            $actor = (string) ($acct['id'] ?? '');
            if ($actor !== '' && function_exists('ap_row_is_hidden') && ap_row_is_hidden($actor, null, $ownerUserId)) continue;
            $out[] = $item;
            if (count($out) >= $limit) break;
        }
        return count($out) >= $limit ? $out : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** True when running under `notif-list-warm.php` / `vaak-worker notif-list`. */
function ap_masto_notifications_list_warm_mode(): bool
{
    $warm = getenv('VAAK_NOTIF_LIST_WARM');
    if ($warm === false || $warm === '') {
        return false;
    }
    return !in_array(strtolower(trim((string) $warm)), ['0', 'false', 'off', 'no'], true);
}

/**
 * Redis list key for Mastodon notification pages (Mentions / Ice Cubes).
 *
 * @param list<string> $want expanded type list
 * @param list<string> $exclude
 */
function ap_masto_notifications_list_redis_key(
    int $ownerUserId,
    int $limit,
    ?string $maxId,
    ?string $sinceId,
    array $want,
    array $exclude = [],
    ?string $epoch = null
): string {
    if ($epoch === null) {
        $epoch = function_exists('ap_notification_list_epoch') ? ap_notification_list_epoch($ownerUserId) : '';
    }
    if (function_exists('ap_notification_list_epoch_parts')) {
        [$server, $user] = ap_notification_list_epoch_parts($epoch);
    } else {
        $server = '0';
        $user = '0';
    }
    // The hash payload is unchanged so PHP and Rust stay on the same digest.
    // The epoch is a path segment: a bump makes every old page a miss.
    return 'vaak:notifications:v4:' . $ownerUserId . ':' . $server . ':' . $user . ':' . hash('sha256', json_encode([
        // Include exclusions so an Ice Cubes request using exclude_types cannot
        // reuse a cache entry built for a different notification filter.
        'limit' => $limit, 'max' => $maxId, 'since' => $sinceId, 'types' => $want, 'exclude' => $exclude,
    ], JSON_UNESCAPED_SLASHES) ?: '');
}

/**
 * Expand requested notification types the same way as ap_masto_notifications_fetch.
 *
 * @param list<string> $types
 * @param list<string> $exclude
 * @return list<string>
 */
function ap_masto_notifications_want_types(array $types = [], array $exclude = []): array
{
    $want = ['mention', 'follow', 'favourite', 'reblog', 'quote', 'poll', 'update', 'bite', 'status'];
    if ($types) {
        $want = array_values(array_intersect($want, $types));
    }
    if ($exclude) {
        $want = array_values(array_diff($want, $exclude));
    }
    return $want;
}

/**
 * Age in seconds of a warm list envelope, or null if missing/unreadable.
 */
function ap_masto_notifications_list_cache_age(string $redisKey): ?int
{
    if ($redisKey === '' || !function_exists('ap_redis_json_get')) {
        return null;
    }
    $cached = ap_redis_json_get($redisKey);
    if (!is_array($cached)) {
        return null;
    }
    $ts = 0;
    if (isset($cached['items']) && is_array($cached['items'])) {
        $ts = (int) ($cached['ts'] ?? 0);
    } elseif ($cached === [] || array_is_list($cached)) {
        // Legacy bare list — treat as unknown age (force refresh).
        return null;
    } else {
        return null;
    }
    if ($ts < 1) {
        return null;
    }
    return max(0, time() - $ts);
}

/**
 * Write a Mentions list envelope (used by list-warm to derive all30 from all40).
 *
 * @param list<array<string,mixed>> $items
 * @param list<string> $types
 * @param list<string> $exclude
 */
function ap_masto_notifications_list_cache_put(
    int $ownerUserId,
    int $limit,
    array $items,
    array $types = [],
    array $exclude = [],
    ?string $source = null
): string {
    $want = ap_masto_notifications_want_types($types, $exclude);
    if ($want === []) {
        return '';
    }
    $redisKey = ap_masto_notifications_list_redis_key($ownerUserId, $limit, null, null, $want, $exclude);
    if ($redisKey === '' || !function_exists('ap_redis_json_set')) {
        return $redisKey;
    }
    $listRustPrimary = getenv('VAAK_NOTIF_LIST_RUST_PRIMARY');
    $listRustPrimary = ($listRustPrimary === false || $listRustPrimary === '')
        ? true
        : !in_array(strtolower(trim((string) $listRustPrimary)), ['0', 'false', 'off', 'no'], true);
    if ($source === null || $source === '') {
        $source = ap_masto_notifications_list_warm_mode() ? 'vaak-worker-live' : 'php';
    }
    $ttl = $listRustPrimary ? 600 : 300;
    if (ap_redis_json_set($redisKey, ['ts' => time(), 'items' => array_values($items), 'source' => $source], $ttl)
        && function_exists('ap_notification_page_index_add')) {
        ap_notification_page_index_add($redisKey, $ttl);
    }
    return $redisKey;
}

/**
 * Mentions M5: read Mastodon notification JSON from localhost Axum shadow.
 * Returns a list on 200 cache hit; null on miss/error so callers fall back to PHP.
 *
 * @param list<string> $types
 * @return list<array<string,mixed>>|null
 */
/**
 * How long the Mastodon API notifications read waits for the Rust worker (ms).
 * A warm page answers in a few ms. A cold newest page is now a database keyset
 * read there (VAAK_NOTIF_NEWEST_DB), which can take longer than the old fixed
 * 350 ms, and the PHP fallback it would replace takes seconds.
 * VAAK_NOTIF_AXUM_TIMEOUT_MS, default 2000, clamped 300..10000.
 */
function ap_masto_notifications_axum_timeout_ms(): int
{
    $raw = getenv('VAAK_NOTIF_AXUM_TIMEOUT_MS');
    if ($raw === false || trim((string) $raw) === '') {
        return 2000;
    }
    return max(300, min(10000, (int) $raw));
}

function ap_masto_notifications_axum_fetch(
    int $limit = 30,
    ?string $maxId = null,
    ?string $sinceId = null,
    array $types = [],
    int $ownerUserId = 0,
    array $exclude = []
): ?array {
    $enabled = getenv('VAAK_NOTIF_AXUM_PRIMARY');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled) {
        return null;
    }
    if ($ownerUserId < 1) {
        $ownerUserId = function_exists('ap_db_masto_owner_user_id')
            ? (int) ap_db_masto_owner_user_id()
            : (int) ap_db_default_owner_user_id();
    }
    if ($ownerUserId < 1) {
        return null;
    }
    $limit = max(1, min(80, $limit));
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    // Localhost-only cutover; refuse non-loopback bases.
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $query = [
        'owner_id' => $ownerUserId,
        'limit' => $limit,
    ];
    if ($maxId !== null && $maxId !== '') {
        $query['max_id'] = $maxId;
    }
    if ($sinceId !== null && $sinceId !== '') {
        $query['since_id'] = $sinceId;
    }
    if ($types !== []) {
        $query['types'] = implode(',', array_values(array_filter(array_map(
            static fn($t) => strtolower(trim((string) $t)),
            $types
        ), static fn($t) => $t !== '')));
    }
    if ($exclude !== []) {
        $query['exclude_types'] = implode(',', array_values(array_filter(array_map(
            static fn($t) => strtolower(trim((string) $t)),
            $exclude
        ), static fn($t) => $t !== '')));
    }
    $url = $base . '/api/v1/notifications?' . http_build_query($query);
    $responseHeaders = [];
    $GLOBALS['ap_notif_axum_exclude_applied'] = false;
    $GLOBALS['ap_notif_has_more_known'] = false;
    $body = null;
    $code = 0;
    $started = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 120,
            CURLOPT_TIMEOUT_MS => ap_masto_notifications_axum_timeout_ms(),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Connection: close'], ap_shadow_http_auth_headers()),
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $responseHeaders[] = $line;
                return strlen($line);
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
                $responseHeaders[] = (string) $hline;
                if (preg_match('#^HTTP/\S+\s+(\d+)#', (string) $hline, $m)) {
                    $code = (int) $m[1];
                }
            }
        }
    }
    foreach ($responseHeaders as $hline) {
        if (preg_match('/^Link:\s*(.+)$/i', trim((string) $hline), $m)) {
            $GLOBALS['ap_notif_list_link'] = trim($m[1]);
        } elseif (preg_match('/^X-VAAK-Notif-Has-More:\s*([01])/i', trim((string) $hline), $m)) {
            $GLOBALS['ap_notif_has_more_known'] = true;
            $GLOBALS['ap_notif_list_has_more'] = $m[1] === '1';
        } elseif (preg_match('/^X-VAAK-Notif-Exclude-Applied:\s*1/i', trim((string) $hline))) {
            $GLOBALS['ap_notif_axum_exclude_applied'] = true;
        }
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('notifications.axum_fetch', (float) $ms);
    }
    // The slow line copies X-VAAK-* headers: say what Rust answered and how fast.
    if (!headers_sent()) {
        header('X-VAAK-Notif-Axum: code=' . $code . ' ms=' . $ms . ' bytes=' . (is_string($body) ? strlen($body) : 0));
    }
    if ($code !== 200 || !is_string($body) || $body === '') {
        return null;
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        return null;
    }
    // A confirmed empty notification list is a quiet account/page, not a Home
    // timeline miss. Keep the notification-list contract and avoid an unrelated
    // ranked Home request (which cannot supply notification entities).
    /** @var list<array<string,mixed>> $items */
    $items = [];
    foreach ($decoded as $row) {
        if (is_array($row)) {
            $items[] = $row;
        }
    }
    $GLOBALS['ap_notif_list_cache_hit'] = true;
    $GLOBALS['ap_notif_list_source'] = 'axum-shadow';
    return $items;
}

/**
 * HTML Home / soft-nav assist (Mentions M5 twin): fetch hydrated Mastodon
 * statuses from localhost Axum (same Redis envelope as Ice Cubes).
 * Returns a list on 200 cache hit; null on miss/error so callers fall back.
 *
 * Flag: VAAK_HOME_AXUM_PRIMARY (default on). Rollback: set 0.
 *
 * @return list<array<string,mixed>>|null
 */
function ap_masto_timeline_home_axum_fetch(int $limit = 15, int $ownerUserId = 0): ?array
{
    $enabled = getenv('VAAK_HOME_AXUM_PRIMARY');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled) {
        return null;
    }
    if ($ownerUserId < 1) {
        $ownerUserId = function_exists('ap_db_masto_owner_user_id')
            ? (int) ap_db_masto_owner_user_id()
            : (int) (function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0);
    }
    if ($ownerUserId < 1 && function_exists('admin_owner_user_id')) {
        $ownerUserId = (int) admin_owner_user_id();
    }
    if ($ownerUserId < 1) {
        return null;
    }
    $limit = max(1, min(80, $limit));
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $url = $base . '/api/v1/timelines/home?' . http_build_query([
        'owner_id' => $ownerUserId,
        'limit' => $limit,
    ]);
    $body = null;
    $code = 0;
    $started = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 120,
            CURLOPT_TIMEOUT_MS => 350,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Connection: close'], ap_shadow_http_auth_headers()),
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
                if (preg_match('#^HTTP/\S+\s+(\d+)#', (string) $hline, $m)) {
                    $code = (int) $m[1];
                }
            }
        }
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('timelines.home.axum_html_fetch', (float) $ms);
    }
    if ($code !== 200 || !is_string($body) || $body === '') {
        return null;
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !array_is_list($decoded) || $decoded === []) {
        return null;
    }
    /** @var list<array<string,mixed>> $out */
    $out = [];
    foreach ($decoded as $row) {
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out !== [] ? $out : null;
}

/**
 * Home live-poll via Axum ranked+hydrate since filter (0.6.74).
 *
 * Hit semantics (distinct from ap_masto_timeline_home_axum_fetch):
 * - null → miss/disabled/error → PHP must fall back to admin_tl_fetch_newer
 * - array with 'statuses' => [] → confirmed empty (do NOT hit PG)
 * - array with non-empty statuses → paint via admin_render_masto_status_card
 *
 * Flag: VAAK_HOME_NEWER_AXUM (default on). Rollback: set 0.
 *
 * @return array{statuses:list<array<string,mixed>>,newest:int,source:string}|null
 */
/**
 * Why the Home live poll's Axum calls missed this request, for the
 * X-TL-Newer-Axum response header (e.g. "html=404/31ms; json=404/9ms hydrate miss").
 * Pass a part to record it; call with no argument to read the joined parts.
 */
function ap_masto_home_since_diag(?string $part = null): string
{
    static $parts = [];
    if ($part !== null) {
        $clean = preg_replace('/[^A-Za-z0-9 ()=\/;.:_+-]+/', ' ', $part);
        $parts[] = trim(substr(is_string($clean) ? $clean : '', 0, 120));
    }
    return substr(implode('; ', array_filter($parts, static fn (string $p): bool => $p !== '')), 0, 300);
}

/**
 * How long the Home live poll waits for Rust (ms). Prod showed the since
 * painter often needs a bit over the old 700 ms under load, and a miss costs
 * a 13-20 s PHP scan, so waiting up to VAAK_HOME_NEWER_AXUM_TIMEOUT_MS
 * (default 2500, 300..8000) is far cheaper.
 */
function ap_masto_home_since_timeout_ms(): int
{
    $raw = getenv('VAAK_HOME_NEWER_AXUM_TIMEOUT_MS');
    if ($raw === false || trim((string) $raw) === '') {
        return 2500;
    }
    return max(300, min(8000, (int) $raw));
}

function ap_masto_timeline_home_axum_since_fetch(int $sinceTs, int $limit = 20, int $ownerUserId = 0): ?array
{
    $enabled = getenv('VAAK_HOME_NEWER_AXUM');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled) {
        return null;
    }
    $sinceTs = max(0, $sinceTs);
    if ($sinceTs <= 0) {
        return null;
    }
    if ($ownerUserId < 1) {
        $ownerUserId = function_exists('ap_db_masto_owner_user_id')
            ? (int) ap_db_masto_owner_user_id()
            : (int) (function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0);
    }
    if ($ownerUserId < 1 && function_exists('admin_owner_user_id')) {
        $ownerUserId = (int) admin_owner_user_id();
    }
    if ($ownerUserId < 1) {
        return null;
    }
    $limit = max(1, min(40, $limit));
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $url = $base . '/api/v1/timelines/home/since?' . http_build_query([
        'owner_id' => $ownerUserId,
        'since_ts' => $sinceTs,
        'limit' => $limit,
    ]);
    $body = null;
    $code = 0;
    $cacheHdr = '';
    $newestHdr = 0;
    $started = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 120,
            CURLOPT_TIMEOUT_MS => ap_masto_home_since_timeout_ms(),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Connection: close'], ap_shadow_http_auth_headers()),
            CURLOPT_HEADER => true,
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            ap_masto_home_since_diag('json=' . ($errno === 28 ? 'timeout' : 'err' . $errno) . '/' . (int) round((microtime(true) - $started) * 1000) . 'ms');
            return null;
        }
        $rawHeaders = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        foreach (preg_split('/\r\n|\n|\r/', (string) $rawHeaders) ?: [] as $hline) {
            if (stripos($hline, 'X-VAAK-TL-Cache:') === 0) {
                $cacheHdr = trim(substr($hline, strlen('X-VAAK-TL-Cache:')));
            } elseif (stripos($hline, 'X-Newest:') === 0) {
                $newestHdr = (int) trim(substr($hline, strlen('X-Newest:')));
            }
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => ap_masto_home_since_timeout_ms() / 1000,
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
                if (preg_match('#^HTTP/\S+\s+(\d+)#', (string) $hline, $m)) {
                    $code = (int) $m[1];
                } elseif (stripos((string) $hline, 'X-VAAK-TL-Cache:') === 0) {
                    $cacheHdr = trim(substr((string) $hline, strlen('X-VAAK-TL-Cache:')));
                } elseif (stripos((string) $hline, 'X-Newest:') === 0) {
                    $newestHdr = (int) trim(substr((string) $hline, strlen('X-Newest:')));
                }
            }
        }
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('timelines.home.axum_since_fetch', (float) $ms);
    }
    // Older worker binaries only expose the head hydrate endpoint.  Keep the
    // newer poller useful during a rolling Rust deploy by filtering that warm
    // head locally instead of dropping all the way to the slow/incomplete PG
    // event query.  The head is ranked, so this preserves Bluesky, RSS,
    // hashtag, recommendation, and followed-content sources.
    if ($code !== 200 || !is_string($body)) {
        $missNote = '';
        if (is_string($body) && $body !== '') {
            $missBody = json_decode($body, true);
            $missNote = is_array($missBody) ? (string) ($missBody['note'] ?? '') : '';
        }
        ap_masto_home_since_diag('json=' . ($code > 0 ? (string) $code : 'timeout') . '/' . $ms . 'ms' . ($missNote !== '' ? ' ' . $missNote : ''));
        if (function_exists('ap_masto_timeline_home_axum_fetch')) {
            $head = ap_masto_timeline_home_axum_fetch(40, $ownerUserId);
            if (is_array($head)) {
                $statuses = [];
                $newest = $sinceTs;
                foreach ($head as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $created = (string) ($row['created_at'] ?? '');
                    $ts = $created !== '' ? (int) strtotime($created) : 0;
                    if ($ts > $sinceTs) {
                        $statuses[] = $row;
                        $newest = max($newest, $ts);
                    }
                }
                usort($statuses, static function (array $a, array $b): int {
                    return ((int) strtotime((string) ($b['created_at'] ?? ''))) <=>
                        ((int) strtotime((string) ($a['created_at'] ?? '')));
                });
                return [
                    'statuses' => array_slice($statuses, 0, $limit),
                    'newest' => $newest,
                    'source' => 'axum-ranked-head-fallback',
                ];
            }
        }
        return null;
    }
    if (stripos($cacheHdr, 'axum-ranked-since') === false) {
        ap_masto_home_since_diag('json=nocache/' . $ms . 'ms');
        return null;
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        return null;
    }
    /** @var list<array<string,mixed>> $statuses */
    $statuses = [];
    $newest = max($sinceTs, $newestHdr);
    foreach ($decoded as $row) {
        if (!is_array($row)) {
            continue;
        }
        $statuses[] = $row;
        $created = (string) ($row['created_at'] ?? '');
        $ts = $created !== '' ? (int) strtotime($created) : 0;
        if ($ts > $newest) {
            $newest = $ts;
        }
    }
    return [
        'statuses' => $statuses,
        'newest' => $newest,
        'source' => 'axum-ranked',
    ];
}

/**
 * Fetch the Home live-poll HTML painted by Rust/Axum. This is deliberately a
 * separate endpoint from the Mastodon-shaped JSON poll: the browser's “New N
 * posts” insertion must not regress to the PHP card renderer (and its legacy
 * Open/Remote action row) when the Axum poll succeeds.
 *
 * @return array{html:string,newest:int,count:int,source:string}|null
 */
function ap_masto_timeline_home_axum_since_html_fetch(int $sinceTs, int $limit = 20, int $ownerUserId = 0): ?array
{
    $enabled = getenv('VAAK_HOME_NEWER_AXUM');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled || $sinceTs <= 0 || !function_exists('curl_init')) {
        return null;
    }
    if ($ownerUserId < 1 && function_exists('admin_owner_user_id')) {
        $ownerUserId = (int) admin_owner_user_id();
    }
    if ($ownerUserId < 1 && function_exists('ap_db_masto_owner_user_id')) {
        $ownerUserId = (int) ap_db_masto_owner_user_id();
    }
    if ($ownerUserId < 1) {
        return null;
    }
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $url = $base . '/shadow/home-since-html?' . http_build_query([
        'owner_id' => $ownerUserId,
        'since_ts' => max(0, $sinceTs),
        'limit' => max(1, min(40, $limit)),
    ]);
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    $started = microtime(true);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 120,
        CURLOPT_TIMEOUT_MS => ap_masto_home_since_timeout_ms(),
        CURLOPT_HTTPHEADER => array_merge(['Accept: text/html', 'Connection: close'], ap_shadow_http_auth_headers()),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $errno = curl_errno($ch);
    curl_close($ch);
    if (!is_string($raw) || $code !== 200) {
        $why = $errno === 28 ? 'timeout' : ($code > 0 ? (string) $code : 'err' . $errno);
        ap_masto_home_since_diag('html=' . $why . '/' . (int) round((microtime(true) - $started) * 1000) . 'ms');
        return null;
    }
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $cache = '';
    $newest = $sinceTs;
    $count = 0;
    foreach (preg_split('/\r\n|\n|\r/', $headers) ?: [] as $line) {
        if (stripos($line, 'X-VAAK-TL-Cache:') === 0) {
            $cache = trim(substr($line, strlen('X-VAAK-TL-Cache:')));
        } elseif (stripos($line, 'X-Newest:') === 0) {
            $newest = max($newest, (int) trim(substr($line, strlen('X-Newest:'))));
        } elseif (stripos($line, 'X-New-Count:') === 0) {
            $count = max(0, (int) trim(substr($line, strlen('X-New-Count:'))));
        }
    }
    if (stripos($cache, 'axum-ranked-since-html') === false) {
        ap_masto_home_since_diag('html=nocache');
        return null;
    }
    if (function_exists('ap_timing_record')) {
        ap_timing_record('timelines.home.axum_since_html_fetch', (microtime(true) - $started) * 1000.0);
    }
    return [
        'html' => is_string($body) ? $body : '',
        'newest' => $newest,
        'count' => $count,
        'source' => 'axum-ranked-since-html',
    ];
}

/**
 * Local / Federated live-poll HTML from the Rust painter.
 *
 * A miss, including a warm head with nothing newer, returns null so PHP can
 * still query posts that fan-out stored before the hydrate envelope rebuilt.
 *
 * @return array{html:string,newest:int,count:int,source:string}|null
 */
function ap_masto_timeline_chrono_axum_since_html_fetch(string $view, int $sinceTs, int $limit = 20, int $ownerUserId = 0): ?array
{
    $view = strtolower(trim($view));
    if ($view !== 'local' && $view !== 'feed') {
        return null;
    }
    $enabled = getenv('VAAK_PUBLIC_NEWER_AXUM');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled || $sinceTs <= 0 || !function_exists('curl_init')) {
        return null;
    }
    if ($ownerUserId < 1 && function_exists('admin_owner_user_id')) {
        $ownerUserId = (int) admin_owner_user_id();
    }
    if ($ownerUserId < 1 && function_exists('ap_db_masto_owner_user_id')) {
        $ownerUserId = (int) ap_db_masto_owner_user_id();
    }
    if ($ownerUserId < 1) {
        return null;
    }
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $url = $base . '/shadow/' . $view . '-since-html?' . http_build_query([
        'owner_id' => $ownerUserId,
        'since_ts' => max(0, $sinceTs),
        'limit' => max(1, min(40, $limit)),
    ]);
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    $started = microtime(true);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 120,
        CURLOPT_TIMEOUT_MS => 700,
        CURLOPT_HTTPHEADER => array_merge(['Accept: text/html', 'Connection: close'], ap_shadow_http_auth_headers()),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if (!is_string($raw) || $code !== 200) {
        return null;
    }
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $cache = '';
    $newest = $sinceTs;
    $count = 0;
    foreach (preg_split('/\r\n|\n|\r/', $headers) ?: [] as $line) {
        if (stripos($line, 'X-VAAK-TL-Cache:') === 0) {
            $cache = trim(substr($line, strlen('X-VAAK-TL-Cache:')));
        } elseif (stripos($line, 'X-Newest:') === 0) {
            $newest = max($newest, (int) trim(substr($line, strlen('X-Newest:'))));
        } elseif (stripos($line, 'X-New-Count:') === 0) {
            $count = max(0, (int) trim(substr($line, strlen('X-New-Count:'))));
        }
    }
    if (stripos($cache, 'axum-chrono-since-html') === false || $count < 1 || trim($body) === '') {
        return null;
    }
    if (function_exists('ap_timing_record')) {
        ap_timing_record('timelines.' . $view . '.axum_since_html_fetch', (microtime(true) - $started) * 1000.0);
    }
    return [
        'html' => $body,
        'newest' => $newest,
        'count' => $count,
        'source' => 'axum-chrono-since-html',
    ];
}

/**
 * Best-effort prime of Home hydrate Redis so HTML Axum assist can hit next time.
 */
function ap_masto_timeline_home_hydrate_warm_async(int $ownerUserId, int $limit = 15): void
{
    if ($ownerUserId < 1) {
        return;
    }
    static $scheduled = [];
    if (isset($scheduled[$ownerUserId])) {
        return;
    }
    $scheduled[$ownerUserId] = true;
    $limit = max(1, min(80, $limit));
    $script = __DIR__ . '/bin/home-timeline-warm.php';
    if (!is_file($script)) {
        return;
    }
    register_shutdown_function(static function () use ($ownerUserId, $limit, $script): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            $php = getenv('VAAK_PHP_BIN') ?: PHP_BINARY ?: '/usr/bin/php';
            // Always store 15+40+50+80 — Ice Cubes uses limit=50 (0.7.21).
            $limits = '15,40,50,80,160,240';
            if ($limit > 240) {
                $limits = '15,40,50,80,160,240,' . (int) $limit;
            }
            $cmd = escapeshellarg($php) . ' ' . escapeshellarg($script)
                . ' --owner-id=' . (int) $ownerUserId
                . ' --limits=' . escapeshellarg($limits)
                . ' >/dev/null 2>&1 &';
            if (function_exists('exec')) {
                @exec($cmd);
            }
        } catch (Throwable $e) {
            // optional
        }
    });
}

/**
 * Drop notifications whose notifier is muted or blocked for this viewer,
 * personally or server-wide, including a Bluesky DID on the owner's hide set
 * (block, mute, listblock, listmute). Cached lists (Redis, projection, Axum)
 * are built before a mute/block can land, so this runs at read time: hiding
 * is immediate and unmuting/unblocking brings the rows back.
 * The embedded status is often the viewer's own post, so only the notifier counts.
 *
 * @param list<mixed> $items
 * @return list<array<string,mixed>>
 */
function ap_masto_notifications_drop_hidden(array $items, ?int $ownerUserId = null): array
{
    if ($ownerUserId === null) {
        $ownerUserId = function_exists('ap_db_masto_owner_user_id')
            ? ap_db_masto_owner_user_id()
            : ap_db_default_owner_user_id();
    }
    $out = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $acct = is_array($item['account'] ?? null) ? $item['account'] : [];
        if ($acct !== [] && function_exists('ap_search_account_hidden')
            && ap_search_account_hidden($acct, (int) $ownerUserId)) {
            continue;
        }
        $out[] = $item;
    }
    if (function_exists('ap_notifications_drop_bsky_hidden_senders')) {
        $out = ap_notifications_drop_bsky_hidden_senders($out, (int) $ownerUserId);
    }
    return $out;
}

/**
 * Digit compare for notification ids. Longer ids are newer. This matches
 * integer order for the snowflakes this server actually issues.
 */
function ap_masto_notifications_id_cmp(string $a, string $b): int
{
    $a = preg_replace('/\D/', '', $a) ?? '';
    $b = preg_replace('/\D/', '', $b) ?? '';
    $la = strlen($a);
    $lb = strlen($b);
    if ($la !== $lb) {
        return $la < $lb ? -1 : 1;
    }
    return $a <=> $b;
}

/**
 * Exclusive mention id for a v2 type-5 cursor (`id < db_id`). A follow cursor
 * is not a mention id. Other cursors return null and the caller seeks.
 */
function ap_masto_notifications_fast_mention_bound(int $maxId): ?int
{
    if ($maxId <= 0 || !function_exists('ap_masto_parse_notification_id')) {
        return null;
    }
    $parsed = ap_masto_parse_notification_id($maxId);
    if (!is_array($parsed)) {
        return null;
    }
    if ((int) ($parsed['ver'] ?? 0) === 2 && ($parsed['kind'] ?? '') === 'mention') {
        $dbId = (int) ($parsed['db_id'] ?? 0);
        return $dbId > 0 ? $dbId : null;
    }
    return null;
}

/**
 * @param list<array{id:string,sort:int,hidden:bool}> $rows
 * @return array{ids:list<string>,has_more:bool,next_cursor:?string,need_more:bool,oldest_seen:?string}
 */
function ap_masto_notifications_page_decision(array $rows, int $limit, ?string $maxId, ?string $sinceId, ?int $unfinishedWatermark): array
{
    $limit = max(1, min(80, $limit));
    $maxId = $maxId !== null ? (preg_replace('/\D/', '', $maxId) ?? '') : '';
    $sinceId = $sinceId !== null ? (preg_replace('/\D/', '', $sinceId) ?? '') : '';
    $kept = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = preg_replace('/\D/', '', (string) ($row['id'] ?? '')) ?? '';
        if ($id === '') {
            continue;
        }
        if ($maxId !== '' && ap_masto_notifications_id_cmp($id, $maxId) >= 0) {
            continue;
        }
        $kept[] = ['id' => $id, 'sort' => (int) ($row['sort'] ?? 0), 'hidden' => !empty($row['hidden'])];
    }
    usort($kept, static function (array $a, array $b): int {
        if ($a['sort'] !== $b['sort']) {
            return $b['sort'] <=> $a['sort'];
        }
        return ap_masto_notifications_id_cmp($b['id'], $a['id']);
    });
    $visible = [];
    $oldest = null;
    $stoppedSince = false;
    $blocked = false;
    foreach ($kept as $row) {
        if ($sinceId !== '' && ap_masto_notifications_id_cmp($row['id'], $sinceId) <= 0) {
            $stoppedSince = true;
            break;
        }
        if ($unfinishedWatermark !== null && $row['sort'] <= $unfinishedWatermark) {
            $blocked = true;
            break;
        }
        $oldest = $row['id'];
        if ($row['hidden']) {
            continue;
        }
        $visible[] = $row['id'];
        if (count($visible) === $limit + 1) {
            break;
        }
    }
    $hasExtra = count($visible) > $limit;
    if ($hasExtra) {
        $visible = array_slice($visible, 0, $limit);
    }
    return [
        'ids' => array_values($visible),
        'has_more' => $hasExtra,
        'next_cursor' => $hasExtra ? (string) $visible[count($visible) - 1] : null,
        'need_more' => !$hasExtra && count($visible) < $limit && $blocked && !$stoppedSince,
        'oldest_seen' => $oldest,
    ];
}

/**
 * @param array{ids:list<string>,has_more:bool,next_cursor:?string,need_more:bool,oldest_seen:?string} $decision
 * @return array{ids:list<string>,has_more:bool,next_cursor:?string,need_more:bool,oldest_seen:?string}
 */
function ap_masto_notifications_finalize_capped(array $decision, int $limit): array
{
    if (empty($decision['need_more'])) {
        return $decision;
    }
    $decision['need_more'] = false;
    $limit = max(1, min(80, $limit));
    if (count($decision['ids']) >= $limit) {
        $decision['next_cursor'] = (string) $decision['ids'][count($decision['ids']) - 1];
    } else {
        $decision['next_cursor'] = $decision['oldest_seen'] ?? ($decision['ids'][count($decision['ids']) - 1] ?? null);
    }
    $decision['has_more'] = is_string($decision['next_cursor']) && $decision['next_cursor'] !== '';
    return $decision;
}

/**
 * A cached page is complete when it is empty, explicitly finished, or full.
 * A short legacy envelope (no has_more flag) is rebuilt so filtering cannot
 * stop the list early.
 *
 * @param list<mixed> $items
 */
function ap_masto_notifications_cache_page_complete(array $items, int $limit, mixed $hasMore): bool
{
    $count = count($items);
    if ($count === 0 || $hasMore === false) {
        return true;
    }
    return $count >= max(1, min(80, $limit));
}

function ap_masto_notifications_query_encode(string $value): string
{
    return rawurlencode($value);
}

/**
 * Mastodon Link header. next is max_id, prev is min_id. since_id is never written.
 * types[] and exclude_types[] use empty brackets.
 *
 * @param list<string> $types
 * @param list<string> $exclude
 */
function ap_masto_notifications_link(array $items, int $limit, bool $hasMore, ?string $nextCursor, array $types = [], array $exclude = [], ?string $base = null): string
{
    $base = $base ?? (function_exists('ap_masto_timeline_base_url')
        ? ap_masto_timeline_base_url('/api/v1/notifications')
        : 'https://vaak.monster/api/v1/notifications');
    if ($limit === 0) {
        $limit = 40;
    }
    $extra = '';
    foreach ($types as $type) {
        $type = (string) $type;
        if ($type !== '') {
            $extra .= '&types%5B%5D=' . rawurlencode($type);
        }
    }
    foreach ($exclude as $type) {
        $type = (string) $type;
        if ($type !== '') {
            $extra .= '&exclude_types%5B%5D=' . rawurlencode($type);
        }
    }
    $parts = [];
    if ($hasMore) {
        $cursor = $nextCursor !== null && $nextCursor !== ''
            ? $nextCursor
            : (string) ($items === [] ? '' : ($items[count($items) - 1]['id'] ?? ''));
        if ($cursor !== '') {
            $parts[] = '<' . $base . '?limit=' . $limit . '&max_id=' . rawurlencode($cursor) . $extra . '>; rel="next"';
        }
    }
    $first = (string) ($items[0]['id'] ?? '');
    if ($first !== '') {
        $parts[] = '<' . $base . '?limit=' . $limit . '&min_id=' . rawurlencode($first) . $extra . '>; rel="prev"';
    }
    return $parts ? implode(', ', $parts) : '';
}

/** Keep Rust's path and query, and put the Link on the host the client called. */
function ap_masto_notifications_rewrite_link_host(string $link): string
{
    $link = trim($link);
    if ($link === '') {
        return '';
    }
    $base = function_exists('ap_masto_timeline_base_url')
        ? ap_masto_timeline_base_url('/api/v1/notifications')
        : 'https://vaak.monster/api/v1/notifications';
    $origin = (string) preg_replace('#/api/v1/notifications$#', '', $base);
    return (string) preg_replace('#https?://[^/<>\s]+(?=/api/v1/notifications)#', $origin, $link);
}

/**
 * ap_masto_notifications_fetch for API readers, with mute/block applied.
 *
 * @param list<string> $types
 * @param list<string> $exclude
 * @return list<array<string,mixed>>
 */
function ap_masto_notifications_fetch_visible(int $limit = 40, ?string $maxId = null, ?string $sinceId = null, array $types = [], array $exclude = []): array
{
    return ap_masto_notifications_drop_hidden(ap_masto_notifications_fetch($limit, $maxId, $sinceId, $types, $exclude));
}

/**
 * @param list<string> $types empty = all supported
 * @param list<string> $exclude
 * @return list<array<string,mixed>>
 */
/**
 * Indexed exclusive upper id, or null when the page starts at the newest row.
 * 0 means the seek proved there is nothing older than the cursor.
 */
function ap_masto_notifications_mention_exclusive_id(int $ownerUserId, int $maxId): ?int
{
    if ($maxId <= 0) {
        return null;
    }
    $fast = ap_masto_notifications_fast_mention_bound($maxId);
    if ($fast !== null) {
        return $fast;
    }
    try {
        $span = ap_db()->prepare(
            'SELECT MIN(id) AS lo, MAX(id) AS hi FROM mentions WHERE owner_user_id = ? AND deleted_at IS NULL'
        );
        $span->execute([$ownerUserId]);
        $bounds = $span->fetch();
        $lo = (int) ($bounds['lo'] ?? 0);
        $hi = (int) ($bounds['hi'] ?? 0);
        if ($lo < 1 || $hi < 1) {
            return 0;
        }
        $best = 0;
        for ($step = 0; $step < 48 && $lo <= $hi; $step++) {
            $mid = $lo + intdiv($hi - $lo, 2);
            $probe = ap_db()->prepare(
                'SELECT id, created_at FROM mentions
                 WHERE owner_user_id = ? AND deleted_at IS NULL AND id <= ?
                 ORDER BY id DESC LIMIT 1'
            );
            $probe->execute([$ownerUserId, $mid]);
            $row = $probe->fetch();
            if (!is_array($row)) {
                $hi = $mid - 1;
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $snow = (int) ap_masto_snowflake_id((string) ($row['created_at'] ?? ''), $id, 5);
            if ($snow < $maxId) {
                $best = $id;
                $lo = $id + 1;
            } else {
                $hi = $id - 1;
            }
        }
        return $best > 0 ? $best + 1 : 0;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Follows that belong to one owner: accepted local follows and Bluesky
 * follows aimed at this actor. The unread badge keeps its own copy of this
 * predicate. Page and seek queries must call this helper instead of pasting
 * another one — a third copy is a new target-actor scan.
 */
function ap_masto_notifications_follow_where(): string
{
    // nostr_follow: first kind 3 list that names the owner (nostr/notif.rs).
    return "type = 'Follow'
               AND action_taken IN ('local_accept_followback', ?, 'nostr_follow')
               AND (target_actor = ? OR target_actor = ?)";
}

function ap_masto_notifications_follow_exclusive_id(string $ownerActorId, int $maxId): ?int
{
    if ($maxId <= 0 || $ownerActorId === '') {
        return $ownerActorId === '' ? 0 : null;
    }
    $parsed = function_exists('ap_masto_parse_notification_id') ? ap_masto_parse_notification_id($maxId) : null;
    if (is_array($parsed) && (int) ($parsed['ver'] ?? 0) === 2 && ($parsed['kind'] ?? '') === 'follow') {
        $dbId = (int) ($parsed['db_id'] ?? 0);
        return $dbId > 0 ? $dbId : 0;
    }
    try {
        $where = ap_masto_notifications_follow_where();
        $span = ap_db()->prepare(
            'SELECT MIN(id) AS lo, MAX(id) AS hi FROM events WHERE ' . $where
        );
        $bsky = defined('AP_BSKY_FOLLOW_ACTION') ? AP_BSKY_FOLLOW_ACTION : 'bsky_follow';
        $span->execute([$bsky, $ownerActorId, $ownerActorId . '/']);
        $bounds = $span->fetch();
        $lo = (int) ($bounds['lo'] ?? 0);
        $hi = (int) ($bounds['hi'] ?? 0);
        if ($lo < 1 || $hi < 1) {
            return 0;
        }
        $best = 0;
        for ($step = 0; $step < 48 && $lo <= $hi; $step++) {
            $mid = $lo + intdiv($hi - $lo, 2);
            $probe = ap_db()->prepare(
                'SELECT id, created_at FROM events WHERE ' . $where . ' AND id <= ? ORDER BY id DESC LIMIT 1'
            );
            $probe->execute([$bsky, $ownerActorId, $ownerActorId . '/', $mid]);
            $row = $probe->fetch();
            if (!is_array($row)) {
                $hi = $mid - 1;
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $snow = (int) ap_masto_snowflake_id((string) ($row['created_at'] ?? ''), $id, 6);
            if ($snow < $maxId) {
                $best = $id;
                $lo = $id + 1;
            } else {
                $hi = $id - 1;
            }
        }
        return $best > 0 ? $best + 1 : 0;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Block, mute, missing-note, and Bluesky hide-set rows are known from the
 * raw row. Mark them before the limit is chosen so they do not shorten the page.
 *
 * @param list<array<string,mixed>> $pool
 */
function ap_masto_notifications_mark_cheap_hidden(int $ownerUserId, array &$pool, int $from): void
{
    $from = max(0, $from);
    $targets = [];
    for ($i = $from; $i < count($pool); $i++) {
        if (($pool[$i]['kind'] ?? '') !== 'mention' || !is_array($pool[$i]['row'] ?? null)) {
            continue;
        }
        $target = function_exists('ap_notification_target_object_id')
            ? ap_notification_target_object_id((string) ($pool[$i]['row']['object_id'] ?? ''))
            : (string) ($pool[$i]['row']['object_id'] ?? '');
        $target = rtrim($target, '/');
        if ($target !== '') {
            $targets[$target] = true;
        }
    }
    $missing = function_exists('ap_notification_missing_local_notes')
        ? ap_notification_missing_local_notes(array_keys($targets))
        : [];
    $phrases = function_exists('ap_muted_words_phrases_cached')
        ? ap_muted_words_phrases_cached($ownerUserId)
        : [];
    $texts = ($phrases !== [] && function_exists('ap_notification_status_texts_for_notes'))
        ? ap_notification_status_texts_for_notes(array_keys($targets))
        : [];
    for ($i = $from; $i < count($pool); $i++) {
        if (!empty($pool[$i]['hidden']) || !is_array($pool[$i]['row'] ?? null)) {
            continue;
        }
        $row = $pool[$i]['row'];
        $actor = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if ($actor !== '' && function_exists('ap_row_is_hidden') && ap_row_is_hidden($actor, null, $ownerUserId)) {
            $pool[$i]['hidden'] = true;
            continue;
        }
        if (($pool[$i]['kind'] ?? '') !== 'mention') {
            continue;
        }
        $target = function_exists('ap_notification_target_object_id')
            ? ap_notification_target_object_id((string) ($row['object_id'] ?? ''))
            : '';
        $target = rtrim($target, '/');
        if ($target !== '' && !empty($missing[$target])) {
            $pool[$i]['hidden'] = true;
            continue;
        }
        if ($phrases !== [] && function_exists('ap_notification_mention_row_muted')
            && ap_notification_mention_row_muted($ownerUserId, $row, $texts)) {
            $pool[$i]['hidden'] = true;
        }
    }
    // Bluesky block, mute, listblock, and listmute. One hide-set read for the
    // new rows, before this batch is counted toward the page.
    if (!function_exists('ap_notifications_drop_bsky_hidden_senders')) {
        return;
    }
    $pending = [];
    for ($i = $from; $i < count($pool); $i++) {
        if (!empty($pool[$i]['hidden']) || !is_array($pool[$i]['row'] ?? null)) {
            continue;
        }
        $pending[] = $pool[$i];
    }
    if ($pending === []) {
        return;
    }
    $keptIds = [];
    foreach (ap_notifications_drop_bsky_hidden_senders($pending, $ownerUserId) as $item) {
        if (is_array($item)) {
            $keptIds[(string) ($item['id'] ?? '')] = true;
        }
    }
    for ($i = $from; $i < count($pool); $i++) {
        if (!empty($pool[$i]['hidden'])) {
            continue;
        }
        $id = (string) ($pool[$i]['id'] ?? '');
        if ($id !== '' && empty($keptIds[$id])) {
            $pool[$i]['hidden'] = true;
        }
    }
}

/**
 * Keyset notification page. Hidden rows do not consume the limit. A short page
 * is returned only at the true end, or with a next cursor when the scan cap
 * still has older rows.
 *
 * @param list<string> $want
 * @return array{items:list<array<string,mixed>>,has_more:bool,next_cursor:string}
 */
function ap_masto_notifications_db_page(
    int $ownerUserId,
    string $ownerActorId,
    int $limit,
    ?string $maxId,
    ?string $sinceId,
    array $want
): array {
    $limit = max(1, min(80, $limit));
    $mentionTypes = ['mention', 'favourite', 'reblog', 'quote', 'update', 'bite', 'status'];
    $maxIdInt = ($maxId !== null && $maxId !== '') ? (int) $maxId : 0;
    $sinceIdInt = ($sinceId !== null && $sinceId !== '') ? (int) $sinceId : 0;
    $batch = 80;
    $mentionBefore = $maxIdInt > 0 ? ap_masto_notifications_mention_exclusive_id($ownerUserId, $maxIdInt) : null;
    $followBefore = $maxIdInt > 0 ? ap_masto_notifications_follow_exclusive_id($ownerActorId, $maxIdInt) : null;
    $sources = [
        'mention' => ['wanted' => (bool) array_intersect($want, $mentionTypes), 'done' => false, 'loaded' => false, 'before' => $mentionBefore, 'oldest' => null],
        'follow' => ['wanted' => in_array('follow', $want, true) && $ownerActorId !== '', 'done' => false, 'loaded' => false, 'before' => $followBefore, 'oldest' => null],
        'poll' => ['wanted' => in_array('poll', $want, true), 'done' => false, 'loaded' => false, 'before' => null, 'oldest' => null],
    ];
    foreach ($sources as $name => $source) {
        if (!$source['wanted']) {
            $sources[$name]['done'] = true;
            $sources[$name]['loaded'] = true;
        }
        if ($source['before'] === 0) {
            $sources[$name]['done'] = true;
            $sources[$name]['loaded'] = true;
        }
    }
    $pool = [];
    $seenActivity = [];
    $followerSet = null;
    $poolMarked = 0;
    $bskyFollowAction = defined('AP_BSKY_FOLLOW_ACTION') ? AP_BSKY_FOLLOW_ACTION : 'bsky_follow';
    $decision = ['ids' => [], 'has_more' => false, 'next_cursor' => null, 'need_more' => true, 'oldest_seen' => null];
    for ($round = 0; $round < 8; $round++) {
        $progress = false;
        if (!$sources['mention']['done']) {
            if ($sources['mention']['before'] === null) {
                $st = ap_db()->prepare(
                    'SELECT * FROM mentions WHERE owner_user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT ' . $batch
                );
                $st->execute([$ownerUserId]);
            } else {
                $st = ap_db()->prepare(
                    'SELECT * FROM mentions WHERE owner_user_id = ? AND deleted_at IS NULL AND id < ? ORDER BY id DESC LIMIT ' . $batch
                );
                $st->execute([$ownerUserId, (int) $sources['mention']['before']]);
            }
            $rows = $st->fetchAll() ?: [];
            if (count($rows) < $batch) {
                $sources['mention']['done'] = true;
            }
            if ($rows === []) {
                $sources['mention']['done'] = true;
            } else {
                $progress = true;
                $last = (int) ($rows[count($rows) - 1]['id'] ?? 0);
                $sources['mention']['before'] = $last;
                $oldest = null;
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $activityId = trim((string) ($row['activity_id'] ?? ''));
                    if ($activityId !== '') {
                        if (isset($seenActivity[$activityId])) {
                            continue;
                        }
                        $seenActivity[$activityId] = true;
                    }
                    $type = ap_masto_mention_notif_type($row);
                    $sort = strtotime((string) ($row['created_at'] ?? '')) ?: (int) ($row['id'] ?? 0);
                    if ($oldest === null || $sort < $oldest) {
                        $oldest = $sort;
                    }
                    $hidden = $type === null || !in_array($type, $want, true);
                    $nid = ap_masto_notification_id_for_mention((int) $row['id'], (string) ($row['created_at'] ?? ''));
                    $pool[] = [
                        'id' => $nid,
                        'sort' => $sort,
                        'hidden' => $hidden,
                        'kind' => 'mention',
                        'row' => $row,
                    ];
                }
                if ($oldest !== null) {
                    $sources['mention']['oldest'] = $oldest;
                }
            }
            $sources['mention']['loaded'] = true;
        }
        if (!$sources['follow']['done']) {
            if ($followerSet === null) {
                $followerSet = [];
                try {
                    foreach (ap_followers_list($ownerActorId) as $fr) {
                        $aid = rtrim((string) ($fr['actor_id'] ?? ''), '/');
                        if ($aid !== '') {
                            $followerSet[$aid] = true;
                        }
                    }
                } catch (Throwable $e) {
                    $followerSet = [];
                }
            }
            $followWhere = ap_masto_notifications_follow_where();
            if ($sources['follow']['before'] === null) {
                $st = ap_db()->prepare(
                    'SELECT id, created_at, actor_id, object_id, target_actor, action_taken FROM events WHERE '
                    . $followWhere . ' ORDER BY id DESC LIMIT ' . $batch
                );
                $st->execute([$bskyFollowAction, $ownerActorId, $ownerActorId . '/']);
            } else {
                $st = ap_db()->prepare(
                    'SELECT id, created_at, actor_id, object_id, target_actor, action_taken FROM events WHERE '
                    . $followWhere . ' AND id < ? ORDER BY id DESC LIMIT ' . $batch
                );
                $st->execute([$bskyFollowAction, $ownerActorId, $ownerActorId . '/', (int) $sources['follow']['before']]);
            }
            $rows = $st->fetchAll() ?: [];
            if (count($rows) < $batch) {
                $sources['follow']['done'] = true;
            }
            if ($rows === []) {
                $sources['follow']['done'] = true;
            } else {
                $progress = true;
                $sources['follow']['before'] = (int) ($rows[count($rows) - 1]['id'] ?? 0);
                $oldest = null;
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $fa = rtrim((string) ($row['actor_id'] ?? ''), '/');
                    $action = (string) ($row['action_taken'] ?? '');
                    $sort = strtotime((string) ($row['created_at'] ?? '')) ?: (int) ($row['id'] ?? 0);
                    if ($oldest === null || $sort < $oldest) {
                        $oldest = $sort;
                    }
                    $hidden = false;
                    if ($action === 'local_accept_followback' && $fa !== '' && $followerSet !== [] && empty($followerSet[$fa])) {
                        $hidden = true;
                    }
                    if ($action === $bskyFollowAction && $fa !== '' && function_exists('ap_bsky_twin_local_actor_id')) {
                        $twin = ap_bsky_twin_local_actor_id($fa);
                        if ($twin !== '' && !empty($followerSet[$twin])) {
                            $hidden = true;
                        }
                    }
                    $pool[] = [
                        'id' => ap_masto_notification_id_for_follow_event((int) $row['id'], (string) ($row['created_at'] ?? '')),
                        'sort' => $sort,
                        'hidden' => $hidden,
                        'kind' => 'follow',
                        'row' => $row,
                    ];
                }
                if ($oldest !== null) {
                    $sources['follow']['oldest'] = $oldest;
                }
            }
            $sources['follow']['loaded'] = true;
        }
        if (!$sources['poll']['done']) {
            try {
                $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');
                if ($sources['poll']['before'] === null) {
                    $st = ap_db()->prepare(
                        'SELECT * FROM masto_polls WHERE expires_at <= ? ORDER BY local_id DESC LIMIT ' . $batch
                    );
                    $st->execute([$now]);
                } else {
                    $st = ap_db()->prepare(
                        'SELECT * FROM masto_polls WHERE expires_at <= ? AND local_id < ? ORDER BY local_id DESC LIMIT ' . $batch
                    );
                    $st->execute([$now, (int) $sources['poll']['before']]);
                }
                $rows = $st->fetchAll() ?: [];
                if (count($rows) < $batch) {
                    $sources['poll']['done'] = true;
                }
                if ($rows === []) {
                    $sources['poll']['done'] = true;
                } else {
                    $progress = true;
                    $sources['poll']['before'] = (int) ($rows[count($rows) - 1]['local_id'] ?? 0);
                    $me = rtrim($ownerActorId, '/');
                    $oldest = null;
                    foreach ($rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $noteId = rtrim((string) ($row['note_id'] ?? ''), '/');
                        $ours = $me !== '' && str_starts_with($noteId, $me . '/notes/');
                        $voted = false;
                        $voters = json_decode((string) ($row['voters_json'] ?? '[]'), true);
                        if (is_array($voters)) {
                            foreach ($voters as $v) {
                                if (rtrim((string) $v, '/') === $me) {
                                    $voted = true;
                                    break;
                                }
                            }
                        }
                        $sort = strtotime((string) ($row['expires_at'] ?? '')) ?: (int) ($row['local_id'] ?? 0);
                        if ($oldest === null || $sort < $oldest) {
                            $oldest = $sort;
                        }
                        if (!$ours && !$voted) {
                            continue;
                        }
                        $pool[] = [
                            'id' => ap_masto_notification_id_for_poll((int) $row['local_id'], (string) ($row['expires_at'] ?? '')),
                            'sort' => $sort,
                            'hidden' => false,
                            'kind' => 'poll',
                            'row' => $row,
                        ];
                    }
                    if ($oldest !== null) {
                        $sources['poll']['oldest'] = $oldest;
                    }
                }
            } catch (Throwable $e) {
                $sources['poll']['done'] = true;
            }
            $sources['poll']['loaded'] = true;
        }
        if (count($pool) > $poolMarked) {
            ap_masto_notifications_mark_cheap_hidden($ownerUserId, $pool, $poolMarked);
            $poolMarked = count($pool);
        }
        $mark = null;
        foreach ($sources as $source) {
            if (!$source['wanted'] || $source['done']) {
                continue;
            }
            if (!$source['loaded']) {
                $mark = PHP_INT_MAX;
                break;
            }
            $oldest = $source['oldest'] ?? PHP_INT_MAX;
            $mark = $mark === null ? $oldest : max($mark, $oldest);
        }
        $open = false;
        foreach ($sources as $source) {
            if (!empty($source['wanted']) && empty($source['done'])) {
                $open = true;
                break;
            }
        }
        $slackLimit = min(80, $limit + 8);
        $slack = ap_masto_notifications_page_decision($pool, $slackLimit, $maxId, $sinceId, $mark);
        $decision = ap_masto_notifications_page_decision($pool, $limit, $maxId, $sinceId, $mark);
        if (!$progress || count($slack['ids']) >= $slackLimit || (empty($slack['need_more']) && !$open)) {
            break;
        }
    }
    $stillOpen = false;
    foreach ($sources as $source) {
        if (!empty($source['wanted']) && empty($source['done'])) {
            $stillOpen = true;
            break;
        }
    }
    if (!empty($decision['need_more']) || ($stillOpen && empty($decision['has_more']) && count($decision['ids']) < $limit)) {
        $decision['need_more'] = true;
        $decision = ap_masto_notifications_finalize_capped($decision, $limit);
    }
    $wideMark = $stillOpen ? ($mark ?? null) : null;
    $wide = ap_masto_notifications_page_decision($pool, 80, $maxId, $sinceId, $wideMark);
    $byId = [];
    foreach ($pool as $item) {
        $byId[(string) $item['id']] = $item;
    }
    $raw = [];
    foreach ($wide['ids'] as $id) {
        if (isset($byId[$id]) && empty($byId[$id]['hidden'])) {
            $raw[] = $byId[$id];
        }
    }
    if (function_exists('ap_masto_notifications_dedupe_twin_actions')) {
        $raw = ap_masto_notifications_dedupe_twin_actions($raw);
    }
    $out = [];
    foreach ($raw as $item) {
        try {
            $ent = ap_masto_notification_entity($item);
        } catch (Throwable $e) {
            continue;
        }
        if (!is_array($ent)) {
            continue;
        }
        $entId = (int) ($ent['id'] ?? 0);
        if ($maxIdInt > 0 && $entId >= $maxIdInt) {
            continue;
        }
        if ($sinceIdInt > 0 && $entId <= $sinceIdInt) {
            break;
        }
        $one = [$ent];
        if (function_exists('ap_notifications_apply_viewer_filters')) {
            $one = ap_notifications_apply_viewer_filters($one, $ownerUserId);
        }
        if (function_exists('ap_masto_notifications_drop_hidden')) {
            $one = ap_masto_notifications_drop_hidden($one, $ownerUserId);
        }
        if ($one === [] || !is_array($one[0] ?? null)) {
            continue;
        }
        $out[] = $one[0];
        if (count($out) === $limit + 1) {
            break;
        }
    }
    $hasMore = false;
    $next = '';
    if (count($out) > $limit) {
        $out = array_slice($out, 0, $limit);
        $hasMore = true;
        $next = (string) ($out[count($out) - 1]['id'] ?? '');
    } elseif (count($out) === $limit && (!empty($wide['has_more']) || $stillOpen)) {
        $hasMore = true;
        $next = (string) ($out[count($out) - 1]['id'] ?? '');
    } elseif (count($out) < $limit && ($stillOpen || !empty($wide['has_more']) || !empty($decision['has_more']))) {
        $hasMore = true;
        $next = (string) ($wide['oldest_seen'] ?? ($decision['oldest_seen'] ?? ''));
    }
    if ($hasMore && $next === '' && $out !== []) {
        $next = (string) ($out[count($out) - 1]['id'] ?? '');
    }
    if ($next === '') {
        $hasMore = false;
    }
    return ['items' => array_values($out), 'has_more' => $hasMore, 'next_cursor' => $next];
}

function ap_masto_notifications_fetch(int $limit = 40, ?string $maxId = null, ?string $sinceId = null, array $types = [], array $exclude = [], bool $bypassCache = false): array
{
    $notifStartedAt = microtime(true);
    $recordNotifTiming = static function (string $phase, float $startedAt): void {
        if (function_exists('ap_timing_record')) {
            ap_timing_record('notifications.' . $phase, (microtime(true) - $startedAt) * 1000.0);
        }
    };
    $limit = max(1, min(80, $limit));
    $GLOBALS['ap_notif_list_has_more'] = false;
    $GLOBALS['ap_notif_list_next_cursor'] = '';
    $GLOBALS['ap_notif_list_link'] = '';
    $GLOBALS['ap_notif_has_more_known'] = false;
    // favourites, mentions, boosts, quote-boosts, bites, poll ended, favourited-status edits, follows, subscribed posts
    $want = ap_masto_notifications_want_types($types, $exclude);
    if (!$want) {
        $recordNotifTiming('total', $notifStartedAt);
        return [];
    }

    $GLOBALS['ap_notif_list_cache_hit'] = false;

    $ownerUserId = function_exists('ap_db_masto_owner_user_id')
        ? ap_db_masto_owner_user_id()
        : ap_db_default_owner_user_id();
    $ownerActorId = function_exists('ap_db_owner_actor_id_for_user_id')
        ? ap_db_owner_actor_id_for_user_id($ownerUserId)
        : (string) ($GLOBALS['vaak_actor_id'] ?? 'https://mkultra.monster/users/cmdr_nova');
    $ownerActorId = rtrim($ownerActorId, '/');
    $presentNotifications = static function (array $rows) use ($ownerUserId): array {
        return function_exists('ap_notifications_apply_viewer_filters')
            ? ap_notifications_apply_viewer_filters($rows, (int) $ownerUserId)
            : $rows;
    };
    // Read before any source query and before the cache key is built. A hydrate
    // takes seconds; if a follow or mention invalidated the caches meanwhile,
    // this page is already older than the badge and must not be written back
    // (see $listEpochCurrent). The epoch is part of the key, so the write also
    // lands on a page new readers will not open.
    $listEpoch = function_exists('ap_notification_list_epoch') ? ap_notification_list_epoch($ownerUserId) : '';
    $redisKey = ap_masto_notifications_list_redis_key($ownerUserId, $limit, $maxId, $sinceId, $want, $exclude, $listEpoch);
    $listEpochCurrent = static function () use ($listEpoch, $ownerUserId): bool {
        return $listEpoch === '' || !function_exists('ap_notification_list_epoch')
            || ap_notification_list_epoch($ownerUserId) === $listEpoch;
    };
    $notifStampedeLock = '';
    $holdNotifLock = false;
    // When Rust/PHP list-warm owns rebuilds, trust Redis longer so Mentions soft-nav
    // fill and Ice Cubes polls rarely cold-hydrate on the request path.
    $listRustPrimary = getenv('VAAK_NOTIF_LIST_RUST_PRIMARY');
    $listRustPrimary = ($listRustPrimary === false || $listRustPrimary === '')
        ? true
        : !in_array(strtolower(trim((string) $listRustPrimary)), ['0', 'false', 'off', 'no'], true);
    $listWarmMode = ap_masto_notifications_list_warm_mode();
    $notifFreshSec = $listRustPrimary ? 120 : 45;
    $notifStaleSec = $listRustPrimary ? 600 : 300; // Ice Cubes retries fast; serve stale rather than 3–5s cold rebuilds
    $unwrapNotifCache = static function (?array $cached): ?array {
        if (!is_array($cached)) {
            return null;
        }
        // New envelope: {ts, items}; legacy: bare notification list
        if (isset($cached['items']) && is_array($cached['items'])) {
            return [
                'ts' => (int) ($cached['ts'] ?? 0),
                'items' => $cached['items'],
                'source' => (string) ($cached['source'] ?? ''),
                'has_more' => array_key_exists('has_more', $cached) ? (bool) $cached['has_more'] : null,
                'next_cursor' => (string) ($cached['next_cursor'] ?? ''),
            ];
        }
        if ($cached === [] || array_is_list($cached)) {
            return ['ts' => time(), 'items' => $cached, 'source' => ''];
        }
        return null;
    };
    if (!$bypassCache && function_exists('ap_redis_json_get')) {
        $wrapped = $unwrapNotifCache(ap_redis_json_get($redisKey));
        if (is_array($wrapped)) {
            $age = time() - (int) ($wrapped['ts'] ?? 0);
            $items = $wrapped['items'];
            $cachedHasMore = array_key_exists('has_more', $wrapped) ? $wrapped['has_more'] : null;
            $cacheComplete = ap_masto_notifications_cache_page_complete(
                is_array($items) ? $items : [],
                $limit,
                $cachedHasMore
            );
            if ($cacheComplete && $age >= 0 && $age <= $notifFreshSec) {
                $GLOBALS['ap_notif_list_cache_hit'] = true;
                $GLOBALS['ap_notif_list_source'] = 'redis';
                $GLOBALS['ap_notif_list_has_more'] = $cachedHasMore === null
                    ? count($items) >= $limit
                    : (bool) $cachedHasMore;
                $GLOBALS['ap_notif_list_next_cursor'] = (string) ($wrapped['next_cursor'] ?? '');
                $recordNotifTiming('cache_fresh', $notifStartedAt);
                $recordNotifTiming('total', $notifStartedAt);
                return $presentNotifications($items);
            }
            if ($cacheComplete && $age >= 0 && $age <= $notifStaleSec) {
                $GLOBALS['ap_notif_list_cache_hit'] = true;
                $GLOBALS['ap_notif_list_source'] = 'redis';
                $GLOBALS['ap_notif_list_has_more'] = $cachedHasMore === null
                    ? count($items) >= $limit
                    : (bool) $cachedHasMore;
                $GLOBALS['ap_notif_list_next_cursor'] = (string) ($wrapped['next_cursor'] ?? '');
                // Stale-while-revalidate: answer immediately. When list-warm is
                // primary, skip request-path rebuild — the worker refreshes keys.
                if (!$listRustPrimary) {
                    ap_masto_notifications_schedule_rebuild(
                        $redisKey,
                        $limit,
                        $maxId,
                        $sinceId,
                        $want
                    );
                }
                $recordNotifTiming('cache_stale', $notifStartedAt);
                $recordNotifTiming('total', $notifStartedAt);
                return $presentNotifications($items);
            }
        }
        if (function_exists('ap_masto_stage')) { ap_masto_stage('notif_cache'); }
        // Exact page missed. Reuse Rust before locking a database rebuild.
        // A short scroll page is rejected so Ice Cubes does not stop early.
        // exclude_types is trusted only when this Rust build says it applied them.
        if (function_exists('ap_masto_notifications_axum_fetch')) {
            $axumItems = ap_masto_notifications_axum_fetch($limit, $maxId, $sinceId, $types, 0, $exclude);
            if (function_exists('ap_masto_stage')) { ap_masto_stage('notif_axum'); }
            $excludeApplied = $exclude === [] || !empty($GLOBALS['ap_notif_axum_exclude_applied']);
            // A since_id/min_id poll asks "anything newer?" and the usual
            // answer is no. Rust read the same tables and answered []; the
            // PHP rebuild after it took 1.3-2.6 s to say the same thing
            // (slow lines 2026-12-19). Trust Rust's empty answer there.
            // Head and scroll pages still fall through on [].
            if ($excludeApplied && $axumItems === [] && $sinceId !== null && $sinceId !== ''
                && ($maxId === null || $maxId === '') && ap_masto_notifications_trust_axum_empty_since()) {
                $GLOBALS['ap_notif_list_cache_hit'] = true;
                $GLOBALS['ap_notif_list_source'] = 'axum-notif-api-empty';
                $GLOBALS['ap_notif_list_has_more'] = false;
                $recordNotifTiming('axum_empty_since', $notifStartedAt);
                $recordNotifTiming('total', $notifStartedAt);
                return [];
            }
            if ($excludeApplied && is_array($axumItems) && $axumItems !== []
                && ($maxId === null || $maxId === '' || count($axumItems) >= $limit)) {
                $GLOBALS['ap_notif_list_cache_hit'] = true;
                $GLOBALS['ap_notif_list_source'] = 'axum-notif-api';
                $linkKnown = trim((string) ($GLOBALS['ap_notif_list_link'] ?? '')) !== '';
                if (!$linkKnown && empty($GLOBALS['ap_notif_has_more_known']) && count($axumItems) >= $limit) {
                    $GLOBALS['ap_notif_list_has_more'] = true;
                    $last = $axumItems[count($axumItems) - 1];
                    $GLOBALS['ap_notif_list_next_cursor'] = is_array($last) ? (string) ($last['id'] ?? '') : '';
                }
                $recordNotifTiming('axum', $notifStartedAt);
                $recordNotifTiming('total', $notifStartedAt);
                return $presentNotifications($axumItems);
            }
        }
        // Coalesce cold notification list rebuilds after idle.
        $notifStampedeLock = 'notif-rebuild:' . substr(hash('sha256', $redisKey), 0, 16);
        $holdNotifLock = function_exists('ap_redis_lock') && ap_redis_lock($notifStampedeLock, 30);
        if (!$holdNotifLock && function_exists('ap_redis_stampede_wait')) {
            $peer = ap_redis_stampede_wait(
                static function () use ($redisKey, $unwrapNotifCache) {
                    return $unwrapNotifCache(ap_redis_json_get($redisKey));
                },
                200
            );
            if (is_array($peer) && isset($peer['items']) && is_array($peer['items'])) {
                $peerHasMore = array_key_exists('has_more', $peer) ? $peer['has_more'] : null;
                if (ap_masto_notifications_cache_page_complete($peer['items'], $limit, $peerHasMore)) {
                    $GLOBALS['ap_notif_list_has_more'] = $peerHasMore === null
                        ? count($peer['items']) >= $limit
                        : (bool) $peerHasMore;
                    $GLOBALS['ap_notif_list_next_cursor'] = (string) ($peer['next_cursor'] ?? '');
                    return $presentNotifications($peer['items']);
                }
            }
        }
    }

    // Redis may be empty after a restart.  Reuse a recent owner-scoped
    // projection only when it can satisfy the complete first page; otherwise
    // fall through to authoritative mention/event queries. List-warm bypass
    // always rebuilds so Redis gets a fresh hydrated envelope.
    if (!$bypassCache && $maxId === null && $sinceId === null) {
        $projectionStartedAt = microtime(true);
        $projected = ap_notification_projection_read($ownerUserId, $limit, $want, $exclude);
        if ($projected !== []) {
            $recordNotifTiming('projection_hit', $projectionStartedAt);
            $GLOBALS['ap_notif_list_has_more'] = true;
            if (function_exists('ap_redis_json_set') && $listEpochCurrent()) {
                if (ap_redis_json_set($redisKey, ['ts' => time(), 'items' => $projected, 'source' => 'php-projection'], 300)
                    && function_exists('ap_notification_page_index_add')) {
                    ap_notification_page_index_add($redisKey, 300);
                }
            }
            $recordNotifTiming('total', $notifStartedAt);
            return $presentNotifications($projected);
        }
    }

    if (function_exists('ap_masto_stage')) { ap_masto_stage('notif_wait'); }
    $queryStartedAt = microtime(true);
    $page = ap_masto_notifications_db_page($ownerUserId, $ownerActorId, $limit, $maxId, $sinceId, $want);
    $out = $page['items'];
    $GLOBALS['ap_notif_list_has_more'] = (bool) ($page['has_more'] ?? false);
    $GLOBALS['ap_notif_list_next_cursor'] = (string) ($page['next_cursor'] ?? '');
    $recordNotifTiming('query', $queryStartedAt);
    if (function_exists('ap_masto_stage')) { ap_masto_stage('notif_db'); }
    $out = $presentNotifications($out);
    if (function_exists('ap_masto_stage')) { ap_masto_stage('notif_filter'); }
    // Warm the durable projection only on a cache rebuild.  Cache hits remain
    // read-only and the projection is never authoritative for privacy rules.
    // Skip both writes when an invalidation landed during the hydrate: this
    // caller still gets $out, and the next read rebuilds with the new row.
    $writeBack = $listEpochCurrent();
    if ($writeBack) {
        ap_notification_projection_write($ownerUserId, $out);
    } elseif (function_exists('ap_timing_record')) {
        ap_timing_record('notifications.stale_write_skipped', 0.0);
    }
    if ($writeBack && function_exists('ap_redis_json_set')) {
        $source = $listWarmMode ? 'vaak-worker-live' : 'php';
        // Keep 5–10 minutes for stale-while-revalidate; freshness is gated by ts.
        $ttl = $listRustPrimary ? 600 : 300;
        if (ap_redis_json_set($redisKey, [
            'ts' => time(),
            'items' => $out,
            'source' => $source,
            'has_more' => (bool) ($GLOBALS['ap_notif_list_has_more'] ?? false),
            'next_cursor' => (string) ($GLOBALS['ap_notif_list_next_cursor'] ?? ''),
        ], $ttl) && function_exists('ap_notification_page_index_add')) {
            ap_notification_page_index_add($redisKey, $ttl);
        }
    }
    if ($holdNotifLock && $notifStampedeLock !== '' && function_exists('ap_redis_unlock')) {
        ap_redis_unlock($notifStampedeLock);
    }
    $recordNotifTiming('total', $notifStartedAt);
    return $out;
}

/** VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY=0 sends empty since_id polls to the PHP rebuild again. */
function ap_masto_notifications_trust_axum_empty_since(): bool
{
    $raw = getenv('VAAK_NOTIF_SINCE_TRUST_AXUM_EMPTY');
    return $raw === false || trim((string) $raw) === ''
        || !in_array(strtolower(trim((string) $raw)), ['0', 'false', 'off', 'no'], true);
}

/**
 * After answering Ice Cubes from a stale notifications cache, refresh in the
 * background so the next open is fresh without a multi-second wait.
 *
 * @param list<string> $want
 */
function ap_masto_notifications_schedule_rebuild(
    string $redisKey,
    int $limit,
    ?string $maxId,
    ?string $sinceId,
    array $want
): void {
    static $scheduled = [];
    if ($redisKey === '' || isset($scheduled[$redisKey])) {
        return;
    }
    $scheduled[$redisKey] = true;
    register_shutdown_function(static function () use ($redisKey, $limit, $maxId, $sinceId, $want): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            $lock = 'notif-rebuild:' . substr(hash('sha256', $redisKey), 0, 16);
            if (function_exists('ap_redis_lock') && !ap_redis_lock($lock, 30)) {
                return;
            }
            try {
                // Bypass cache so fetch rebuilds synchronously (no stale loop).
                ap_masto_notifications_fetch($limit, $maxId, $sinceId, $want, [], true);
            } finally {
                if (function_exists('ap_redis_unlock')) {
                    ap_redis_unlock($lock);
                }
            }
        } catch (Throwable $e) {
            error_log('[ap-masto] notif rebuild: ' . $e->getMessage());
        }
    });
}

/**
 * Prefer Axum `/shadow/notif?live=1` for the unread badge (~30ms Rust compute)
 * over PHP PG rebuild (Caddy outliers 14–62s). Writes the live Redis key so
 * subsequent PHP polls stay hot. Flag: VAAK_NOTIF_UNREAD_AXUM (default on).
 *
 * @return array{count:int,last_read_id:string,latest_unread_id:string,latest_id:string}|null
 */
function ap_masto_notifications_unread_axum_fetch(int $ownerUserId, int $scan = 80): ?array
{
    $enabled = getenv('VAAK_NOTIF_UNREAD_AXUM');
    $enabled = ($enabled === false || $enabled === '')
        ? true
        : !in_array(strtolower(trim((string) $enabled)), ['0', 'false', 'off', 'no'], true);
    if (!$enabled || $ownerUserId < 1) {
        return null;
    }
    $scan = max(1, min(80, $scan));
    $base = getenv('VAAK_SHADOW_HTTP');
    $base = is_string($base) && trim($base) !== ''
        ? rtrim(trim($base), '/')
        : 'http://127.0.0.1:8787';
    $host = parse_url($base, PHP_URL_HOST);
    if (!is_string($host) || !in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        return null;
    }
    $url = $base . '/shadow/notif?' . http_build_query([
        'owner_id' => $ownerUserId,
        'live' => '1',
    ]);
    $body = null;
    $code = 0;
    $started = microtime(true);
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    // Axum live compute is ~30ms; keep the budget tight so a down worker
    // fails into stale-file/PHP without parking an FPM worker on every paint.
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 80,
        CURLOPT_TIMEOUT_MS => 400,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Connection: close'], ap_shadow_http_auth_headers()),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $ms = (int) round((microtime(true) - $started) * 1000);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('notif.unread.axum_fetch', (float) $ms);
    }
    if ($code !== 200 || !is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !array_key_exists('count', $decoded)) {
        return null;
    }
    return [
        'count' => max(0, min($scan, (int) ($decoded['count'] ?? 0))),
        'last_read_id' => preg_replace('/\D+/', '', (string) ($decoded['last_read_id'] ?? '0')) ?: '0',
        'latest_unread_id' => preg_replace('/\D+/', '', (string) ($decoded['latest_unread_id'] ?? '')) ?: '',
        'latest_id' => preg_replace('/\D+/', '', (string) ($decoded['latest_id'] ?? '')) ?: '',
    ];
}

/**
 * Unread notification state vs masto_markers.notifications.last_read_id.
 *
 * @return array{count:int,last_read_id:string,latest_unread_id:string,latest_id:string}
 */
function ap_masto_notifications_unread_state(int $scan = 80, bool $bypassCache = false): array
{
    $scan = max(1, min(80, $scan));
    $markers = ap_masto_markers_get();
    $lastRead = '0';
    $nMark = $markers->notifications ?? null;
    if (is_array($nMark) && isset($nMark['last_read_id'])) {
        $lastRead = (string) $nMark['last_read_id'];
    } elseif (is_object($nMark) && isset($nMark->last_read_id)) {
        $lastRead = (string) $nMark->last_read_id;
    }
    // Compare as digit strings — snowflake ids can exceed float precision if cast poorly.
    $lastRead = preg_replace('/\D+/', '', $lastRead) ?: '0';

    $ownerUserId = function_exists('ap_db_masto_owner_user_id')
        ? ap_db_masto_owner_user_id()
        : (function_exists('ap_db_default_owner_user_id') ? ap_db_default_owner_user_id() : 0);
    // Guests / unbound sessions have no badge — never stampede-wait on a key
    // the Rust live writer will not populate.
    if ($ownerUserId < 1 || !empty($GLOBALS['vaak_guest_profile'])) {
        $GLOBALS['ap_notif_unread_source'] = 'guest';
        return [
            'count' => 0,
            'last_read_id' => $lastRead,
            'latest_unread_id' => '',
            'latest_id' => '',
        ];
    }
    // Badge polls every ~12s; keep Redis/file hot longer so rebuilds stay rare.
    $cacheTtl = $bypassCache ? 0 : 45;
    $unreadEpoch = function_exists('ap_notification_unread_epoch') ? ap_notification_unread_epoch($ownerUserId) : '0';
    $redisKey = function_exists('ap_notification_unread_redis_key')
        ? ap_notification_unread_redis_key($ownerUserId, $scan, $lastRead, $unreadEpoch)
        : 'vaak:notifications:v1:unread:' . $ownerUserId . ':0:' . $scan . ':' . hash('sha256', $lastRead);
    $unreadStampedeLock = '';
    $holdUnreadLock = false;
    $cacheDir = '/var/lib/mkultra/ap';
    if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
        $cacheDir = sys_get_temp_dir();
    }
    $cachePath = $cacheDir . '/notif_unread_' . (int) $ownerUserId . '_' . substr(sha1($lastRead), 0, 12) . '.json';
    $readUnreadCache = static function (array $row) use ($scan, $lastRead): array {
        return [
            'count' => max(0, min($scan, (int) ($row['c'] ?? 0))),
            'last_read_id' => $lastRead,
            'latest_unread_id' => (string) ($row['u'] ?? ''),
            'latest_id' => (string) ($row['l'] ?? ''),
        ];
    };
    $readFileUnread = static function (int $maxAge) use ($cachePath, $readUnreadCache): ?array {
        if (!is_file($cachePath)) {
            return null;
        }
        $age = time() - (int) @filemtime($cachePath);
        if ($age < 0 || $age >= $maxAge) {
            return null;
        }
        $raw = @file_get_contents($cachePath);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['c'])) {
            return null;
        }
        return $readUnreadCache($decoded);
    };
    // Rust-primary notif badge (vaak-worker notif-badge --live --loop). PHP rebuilds on miss.
    $notifRustPrimary = getenv('VAAK_NOTIF_RUST_PRIMARY');
    $notifRustPrimary = $notifRustPrimary === false
        ? true
        : !in_array(strtolower(trim((string) $notifRustPrimary)), ['0', 'false', 'off', 'no'], true);
    // Long stale-file shortcuts are only safe when a live Rust writer refreshes
    // this owner. A single --owner-id 1 loop used to leave every other account
    // on a 5–10 minute zero badge while Mentions still showed new rows.
    $rustLiveOwnerEnv = getenv('VAAK_NOTIF_RUST_OWNER_ID');
    $rustLiveOwner = $rustLiveOwnerEnv === false ? 0 : (int) $rustLiveOwnerEnv;
    // owner 0 / unset = Rust loops all local users (preferred). Positive = pinned.
    $rustCoversOwner = $notifRustPrimary && ($rustLiveOwner <= 0 || $rustLiveOwner === $ownerUserId);

    if ($cacheTtl > 0 && function_exists('ap_redis_json_get')) {
        $redisCached = ap_redis_json_get($redisKey);
        if (is_array($redisCached) && isset($redisCached['c'])) {
            $GLOBALS['ap_notif_unread_source'] = 'redis';
            return $readUnreadCache($redisCached);
        }
    }

    // 0.7.3: on Redis miss, prefer Axum live (~30ms) before stale-file /
    // stampede / PHP rebuild. Every HTML paint (nav badge) and ajax poll
    // shares this path — keeps soft-nav and full pages off the 14–62s cliff.
    if (function_exists('ap_masto_notifications_unread_axum_fetch')) {
        $axumState = ap_masto_notifications_unread_axum_fetch($ownerUserId, $scan);
        if (is_array($axumState)) {
            $GLOBALS['ap_notif_unread_source'] = 'axum';
            return $axumState;
        }
    }

    if ($cacheTtl > 0) {
        // Prefer a slightly stale file badge before any stampede wait — page
        // paints (profiles/Home) must not block when Axum/peer is busy.
        // Uncovered owners rebuild after the normal 45s TTL instead of 300–600s.
        $staleAge = $rustCoversOwner ? 300 : $cacheTtl;
        $staleBeforeWait = $readFileUnread($staleAge);
        if (is_array($staleBeforeWait)) {
            $GLOBALS['ap_notif_unread_source'] = 'file';
            return $staleBeforeWait;
        }
        if (function_exists('ap_redis_json_get')) {
            $unreadStampedeLock = 'notif-unread:' . substr(hash('sha256', $redisKey), 0, 16);
            $holdUnreadLock = function_exists('ap_redis_lock') && ap_redis_lock($unreadStampedeLock, 20);
            if (!$holdUnreadLock && function_exists('ap_redis_stampede_wait')) {
                // Brief wait only — never park a PHP worker for multi-second badge sync.
                $peerWaitMs = $notifRustPrimary ? 250 : 200;
                $peer = ap_redis_stampede_wait(
                    static function () use ($redisKey) {
                        $row = ap_redis_json_get($redisKey);
                        return (is_array($row) && isset($row['c'])) ? $row : null;
                    },
                    $peerWaitMs
                );
                if (is_array($peer) && isset($peer['c'])) {
                    $GLOBALS['ap_notif_unread_source'] = 'redis-peer';
                    return $readUnreadCache($peer);
                }
                $stale = $readFileUnread($staleAge);
                if (is_array($stale)) {
                    $GLOBALS['ap_notif_unread_source'] = 'file';
                    return $stale;
                }
            }
        }
        $freshFile = $readFileUnread($cacheTtl);
        if (is_array($freshFile)) {
            $GLOBALS['ap_notif_unread_source'] = 'file';
            return $freshFile;
        }
        // Last resort under Rust ownership for covered owners only.
        if ($rustCoversOwner) {
            $stale = $readFileUnread(600);
            if (is_array($stale)) {
                $GLOBALS['ap_notif_unread_source'] = 'file-stale';
                return $stale;
            }
        }
    }

    $GLOBALS['ap_notif_unread_source'] = 'php';
    $ownerActorId = function_exists('ap_db_owner_actor_id_for_user_id')
        ? ap_db_owner_actor_id_for_user_id($ownerUserId)
        : (string) ($GLOBALS['vaak_actor_id'] ?? 'https://mkultra.monster/users/cmdr_nova');
    $ownerActorId = rtrim((string) $ownerActorId, '/');

    $ids = [];
    $senderItems = [];
    try {
        // Mentions / favs / boosts / quotes / bites / updates — light rows (no entity hydrate).
        // Column list must match the real mentions schema (there is no object_type).
        // A bad SELECT here was swallowed by the catch below and left the nav badge stuck at 0
        // while the full notifications view (SELECT *) still showed new mentions.
        $st = ap_db()->prepare(
            'SELECT id, created_at, type, activity_id, activity_type,
                    object_id, owner_actor_id, actor_id, content, in_reply_to, owner_user_id
             FROM mentions
             WHERE owner_user_id = ? AND deleted_at IS NULL
             ORDER BY id DESC LIMIT 250'
        );
        $st->execute([$ownerUserId]);
        $mentionRows = $st->fetchAll() ?: [];
        $mentionTargets = [];
        foreach ($mentionRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $target = function_exists('ap_notification_target_object_id')
                ? ap_notification_target_object_id((string) ($row['object_id'] ?? ''))
                : '';
            if ($target !== '') {
                $mentionTargets[$target] = true;
            }
        }
        $missingLocal = function_exists('ap_notification_missing_local_notes')
            ? ap_notification_missing_local_notes(array_keys($mentionTargets))
            : [];
        $statusTexts = [];
        if (function_exists('ap_muted_words_phrases_cached')
            && ap_muted_words_phrases_cached($ownerUserId) !== []
            && function_exists('ap_notification_status_texts_for_notes')) {
            $statusTexts = ap_notification_status_texts_for_notes(array_keys($mentionTargets));
        }
        $seenActivityIds = [];
        foreach ($mentionRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $activityId = trim((string) ($row['activity_id'] ?? ''));
            if ($activityId !== '') {
                if (isset($seenActivityIds[$activityId])) {
                    continue;
                }
                $seenActivityIds[$activityId] = true;
            }
            if (function_exists('ap_masto_mention_notif_type') && ap_masto_mention_notif_type($row) === null) {
                continue;
            }
            $notifActor = rtrim((string) ($row['actor_id'] ?? ''), '/');
            if ($notifActor !== '' && function_exists('ap_row_is_hidden')
                && ap_row_is_hidden($notifActor, null, $ownerUserId)) {
                continue;
            }
            $mentionTarget = function_exists('ap_notification_target_object_id')
                ? ap_notification_target_object_id((string) ($row['object_id'] ?? ''))
                : '';
            if ($mentionTarget !== '' && !empty($missingLocal[$mentionTarget])) {
                continue;
            }
            if (function_exists('ap_notification_mention_row_muted')
                && ap_notification_mention_row_muted($ownerUserId, $row, $statusTexts)) {
                continue;
            }
            $mentionNid = ap_masto_notification_id_for_mention(
                (int) ($row['id'] ?? 0),
                isset($row['created_at']) ? (string) $row['created_at'] : null
            );
            $mentionKind = function_exists('ap_masto_mention_notif_type')
                ? (string) (ap_masto_mention_notif_type($row) ?? 'mention')
                : 'mention';
            $senderItems[] = [
                'id' => $mentionNid,
                'type' => $mentionKind,
                'kind' => in_array($mentionKind, ['mention', 'quote', 'status'], true) ? 'mention' : $mentionKind,
                'activity_id' => (string) ($row['activity_id'] ?? ''),
                'actor_id' => (string) ($row['actor_id'] ?? ''),
                'object_id' => (string) ($row['object_id'] ?? ''),
                'row' => ['id' => (int) ($row['id'] ?? 0)],
            ];
            $ids[] = $mentionNid;
        }
    } catch (Throwable $e) {
        // fall through
    }

    try {
        // Keep in sync with ap_masto_notifications_fetch follow scan: Bluesky
        // follows use action_taken=bsky_follow and are NOT in AP followers[].
        // The badge used to only count local_accept_followback, so a new Bluesky
        // follow showed in Mentions with no nav badge.
        $bskyFollowAction = defined('AP_BSKY_FOLLOW_ACTION') ? AP_BSKY_FOLLOW_ACTION : 'bsky_follow';
        $st = ap_db()->prepare(
            "SELECT id, created_at, actor_id, action_taken FROM events
             WHERE type = 'Follow'
               AND action_taken IN ('local_accept_followback', ?, 'nostr_follow')
               AND (target_actor = ? OR target_actor = ?)
             ORDER BY id DESC LIMIT 100"
        );
        $st->execute([$bskyFollowAction, $ownerActorId, $ownerActorId . '/']);
        $followerSet = [];
        try {
            foreach (ap_followers_list($ownerActorId) as $fr) {
                $aid = rtrim((string) ($fr['actor_id'] ?? ''), '/');
                if ($aid !== '') {
                    $followerSet[$aid] = true;
                }
            }
        } catch (Throwable $e) {
            $followerSet = [];
        }
        foreach ($st->fetchAll() ?: [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $fa = rtrim((string) ($row['actor_id'] ?? ''), '/');
            $action = (string) ($row['action_taken'] ?? '');
            // Drop AP follow notifs once the actor has unfollowed (Undo Follow).
            // Bluesky follows are not in AP followers[] — never require that set.
            if ($action === 'local_accept_followback'
                && $fa !== '' && $followerSet !== [] && empty($followerSet[$fa])) {
                continue;
            }
            if ($action === $bskyFollowAction && $fa !== '' && function_exists('ap_bsky_twin_local_actor_id')) {
                $twin = ap_bsky_twin_local_actor_id($fa);
                if ($twin !== '' && !empty($followerSet[$twin])) {
                    continue;
                }
            }
            if ($fa !== '' && function_exists('ap_row_is_hidden')
                && ap_row_is_hidden($fa, null, $ownerUserId)) {
                continue;
            }
            $followNid = ap_masto_notification_id_for_follow_event(
                (int) ($row['id'] ?? 0),
                isset($row['created_at']) ? (string) $row['created_at'] : null
            );
            $senderItems[] = ['id' => $followNid, 'type' => 'follow', 'actor_id' => $fa];
            $ids[] = $followNid;
        }
    } catch (Throwable $e) {
        // fall through
    }

    // The Notifications list drops Wafrn/Bridgy twin mentions and senders
    // blocked or muted on Bluesky. Drop the same rows here: opening
    // Notifications marks read up to the newest row the list shows, so a
    // newer row the list hides stayed unread and the badge kept coming back.
    if ($senderItems !== [] && function_exists('ap_notifications_drop_bsky_hidden_senders')) {
        try {
            $keptSenders = ap_notifications_drop_bsky_hidden_senders($senderItems, $ownerUserId);
            if (count($keptSenders) !== count($senderItems)) {
                $keptIds = [];
                foreach ($keptSenders as $keptItem) {
                    if (is_array($keptItem)) {
                        $keptIds[(string) ($keptItem['id'] ?? '')] = true;
                    }
                }
                $ids = array_values(array_filter(
                    $ids,
                    static fn ($nid): bool => isset($keptIds[(string) $nid])
                ));
            }
        } catch (Throwable $e) {
            // keep the unfiltered count
        }
    }

    // Newest-first by snowflake string length then lexicographic compare.
    usort($ids, static function (string $a, string $b): int {
        $la = strlen($a);
        $lb = strlen($b);
        if ($la !== $lb) {
            return $lb <=> $la;
        }
        return $b <=> $a;
    });
    $ids = array_slice($ids, 0, $scan);

    $count = 0;
    $latestId = '';
    $latestUnreadId = '';
    foreach ($ids as $nidRaw) {
        $nid = preg_replace('/\D+/', '', (string) $nidRaw) ?: '0';
        if ($latestId === '') {
            $latestId = $nid;
        }
        $isUnread = false;
        if (strlen($nid) === strlen($lastRead)) {
            if ($nid > $lastRead) {
                $isUnread = true;
            }
        } elseif (strlen($nid) > strlen($lastRead)) {
            $isUnread = true;
        }
        if ($isUnread) {
            $count++;
            if ($latestUnreadId === '') {
                $latestUnreadId = $nid;
            }
        }
    }

    $payload = [
        'c' => $count,
        'u' => $latestUnreadId,
        'l' => $latestId,
        'ts' => time(),
    ];
    if ($cacheTtl > 0 && function_exists('ap_redis_json_set')) {
        ap_redis_json_set($redisKey, $payload, $cacheTtl);
    }
    @file_put_contents($cachePath, json_encode($payload), LOCK_EX);
    if ($holdUnreadLock && $unreadStampedeLock !== '' && function_exists('ap_redis_unlock')) {
        ap_redis_unlock($unreadStampedeLock);
    }
    return [
        'count' => $count,
        'last_read_id' => $lastRead,
        'latest_unread_id' => $latestUnreadId,
        'latest_id' => $latestId,
    ];
}

/**
 * Unread notification count vs masto_markers.notifications.last_read_id.
 * Same logic Ice Cubes uses via /api/v1/notifications/unread_count.
 */
function ap_masto_notifications_unread_count(int $scan = 80): int
{
    $state = ap_masto_notifications_unread_state($scan, false);
    return (int) ($state['count'] ?? 0);
}

/**
 * Newest snowflake among digit-only ids (length then lexicographic).
 */
function ap_masto_snowflake_newest(string ...$ids): string
{
    $best = '0';
    foreach ($ids as $raw) {
        $id = preg_replace('/\D+/', '', (string) $raw) ?: '0';
        if ($id === '0') {
            continue;
        }
        if ($best === '0') {
            $best = $id;
            continue;
        }
        $lb = strlen($best);
        $li = strlen($id);
        if ($li > $lb || ($li === $lb && $id > $best)) {
            $best = $id;
        }
    }
    return $best;
}

/**
 * Mark notifications timeline read up to $lastId (or the newest notification).
 * Returns the last_read_id that was written.
 *
 * Always takes the max of: explicit id, light-scan tip, hydrated fetch tip, and
 * the existing marker — never regress. A wrong/older snowflake for the same
 * mention id (clock skew / now()-fallback) used to leave real newer ids unread
 * so the badge came back after leaving Notifications.
 */
function ap_masto_notifications_mark_read(?string $lastId = null): string
{
    $candidates = [];
    if ($lastId !== null && $lastId !== '') {
        $candidates[] = $lastId;
    }
    // Tip-less mark_read must stay light. A full notifications_fetch(1) /
    // unread_state(bypass) rebuild here used to cost 10–47s on Mentions soft-nav.
    // Prefer Axum head id first; only then cached unread-state. Never force a
    // cold unread rebuild just to clear the badge (0.6.75).
    if ($lastId === null || $lastId === '') {
        $haveAxumTip = false;
        if (function_exists('ap_masto_notifications_axum_fetch')) {
            try {
                $axumHead = ap_masto_notifications_axum_fetch(1);
                if (is_array($axumHead) && function_exists('ap_notifications_apply_viewer_filters')) {
                    $axumHead = ap_notifications_apply_viewer_filters($axumHead);
                }
                if (is_array($axumHead) && isset($axumHead[0]) && is_array($axumHead[0])) {
                    $axTip = (string) ($axumHead[0]['id'] ?? '');
                    if ($axTip !== '') {
                        $candidates[] = $axTip;
                        $haveAxumTip = true;
                    }
                }
            } catch (Throwable $e) {
                // fall through
            }
        }
        if (!$haveAxumTip) {
            try {
                // Cache/stale only — unread_state still rebuilds on total miss,
                // so skip when Axum already supplied a tip.
                $state = ap_masto_notifications_unread_state(80, false);
                $candidates[] = (string) ($state['latest_id'] ?? '');
                $candidates[] = (string) ($state['latest_unread_id'] ?? '');
                $candidates[] = (string) ($state['last_read_id'] ?? '');
            } catch (Throwable $e) {
                // fall through
            }
        }
    }
    try {
        $markers = ap_masto_markers_get();
        $nMark = $markers->notifications ?? null;
        if (is_array($nMark) && isset($nMark['last_read_id'])) {
            $candidates[] = (string) $nMark['last_read_id'];
        } elseif (is_object($nMark) && isset($nMark->last_read_id)) {
            $candidates[] = (string) $nMark->last_read_id;
        }
    } catch (Throwable $e) {
        // fall through
    }

    $best = ap_masto_snowflake_newest(...$candidates);
    if ($best === '' || $best === '0') {
        return '0';
    }
    ap_masto_markers_set(['notifications' => ['last_read_id' => $best]]);
    // Drop short-lived unread badge cache so the nav clears immediately.
    if (function_exists('ap_masto_notifications_unread_invalidate')) {
        ap_masto_notifications_unread_invalidate();
    }
    return $best;
}

/**
 * Soft-dismiss a notification for the current token user (Ice Cubes swipe-away).
 * Mention-backed notifs are soft-deleted; follow/poll are acknowledged only.
 */
function ap_masto_notification_dismiss(string $id): bool
{
    $parsed = ap_masto_parse_notification_id((int) $id);
    if ($parsed === null) {
        return false;
    }
    if (($parsed['kind'] ?? '') !== 'mention') {
        return true; // follow/poll: nothing durable to delete
    }
    $ownerUserId = ap_db_default_owner_user_id();
    $dbId = (int) ($parsed['db_id'] ?? 0);
    if ($dbId < 1 || $ownerUserId < 1) {
        return false;
    }
    try {
        $st = ap_db()->prepare(
            'UPDATE mentions SET deleted_at = ? WHERE id = ? AND owner_user_id = ? AND deleted_at IS NULL'
        );
        $st->execute([ap_db_now(), $dbId, $ownerUserId]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Inbound DM behind a type-8 push id, as a Mastodon `mention` notification
 * (what Mastodon itself sends for a direct message). Owner-scoped, inbound
 * only, and the id's second must match the DM's created_at.
 *
 * @param array{kind:string,db_id:int,ver?:int,sec?:int} $parsed
 */
function ap_masto_notification_for_dm_id(array $parsed): ?array
{
    $dmId = (int) ($parsed['db_id'] ?? 0);
    $ownerUserId = ap_db_default_owner_user_id();
    if ($dmId < 1 || $ownerUserId < 1) {
        return null;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT * FROM direct_messages
             WHERE id = ? AND owner_user_id = ? AND direction = 'in' AND deleted_at IS NULL"
        );
        $st->execute([$dmId, $ownerUserId]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($row) || !ap_masto_notification_id_matches_row($parsed, $row)) {
        return null;
    }
    $peer = (string) ($row['peer_actor_id'] ?? '');
    if ($peer === '' || (function_exists('ap_row_is_hidden')
        ? ap_row_is_hidden($peer, null, $ownerUserId)
        : ap_row_is_blocked($peer))) {
        return null;
    }
    if (function_exists('ap_dm_peer_gate') && ap_dm_peer_gate($peer, $ownerUserId) !== 'open') {
        return null;
    }
    $createdAt = isset($row['created_at']) ? (string) $row['created_at'] : null;
    $id = ap_masto_notification_id_for_dm($dmId, $createdAt);
    return [
        'id' => $id,
        'type' => 'mention',
        'group_key' => 'ungrouped-' . $id,
        'created_at' => ap_masto_format_time($createdAt),
        'account' => ap_masto_remote_account($peer),
        'status' => ap_masto_status_from_dm($row),
    ];
}

/**
 * Ice Cubes reads GET /api/v1/notifications/{id} for every push and keeps
 * that answer. Resolve an unknown sender first so it never shows the
 * server's name in place of the account.
 */
function ap_masto_notification_resolve_sender(string $actorId): void
{
    if ($actorId === '' || !function_exists('ap_remote_actor_resolve_now')) {
        return;
    }
    try {
        ap_remote_actor_resolve_now($actorId);
    } catch (Throwable $e) {
        error_log('[ap-masto] notification sender resolve: ' . $e->getMessage());
    }
}

function ap_masto_notification_by_id(string $id): ?array
{
    $parsed = ap_masto_parse_notification_id((int) $id);
    if ($parsed === null) {
        return null;
    }
    $kind = $parsed['kind'];
    $dbId = $parsed['db_id'];
    if ($kind === 'dm') {
        return ap_masto_notification_for_dm_id($parsed);
    }
    if ($kind === 'poll') {
        try {
            $st = ap_db()->prepare('SELECT * FROM masto_polls WHERE local_id = ?');
            $st->execute([$dbId]);
            $row = $st->fetch();
            if (!is_array($row)) {
                return null;
            }
            return ap_masto_notification_entity(['kind' => 'poll', 'row' => $row]);
        } catch (Throwable $e) {
            return null;
        }
    }
    if ($kind === 'follow') {
        $st = ap_db()->prepare(
            "SELECT id, created_at, actor_id FROM events
             WHERE id = ? AND type = 'Follow' AND action_taken = 'local_accept_followback'"
        );
        $st->execute([$dbId]);
        $row = $st->fetch();
        if (!is_array($row) || !ap_masto_notification_id_matches_row($parsed, $row)) {
            return null;
        }
        ap_masto_notification_resolve_sender((string) ($row['actor_id'] ?? ''));
        return ap_masto_notification_entity(['kind' => 'follow', 'row' => $row]);
    }
    $ownerUserId = ap_db_default_owner_user_id();
    $st = ap_db()->prepare(
        'SELECT * FROM mentions WHERE id = ? AND owner_user_id = ? AND deleted_at IS NULL'
    );
    $st->execute([$dbId, $ownerUserId]);
    $row = $st->fetch();
    if (!is_array($row) || !ap_masto_notification_id_matches_row($parsed, $row)) {
        return null;
    }
    ap_masto_notification_resolve_sender((string) ($row['actor_id'] ?? ''));
    $ent = ap_masto_notification_entity(['kind' => 'mention', 'row' => $row]);
    if (!is_array($ent) || !function_exists('ap_notifications_apply_viewer_filters')) {
        return is_array($ent) ? $ent : null;
    }
    $visible = ap_notifications_apply_viewer_filters([$ent], (int) $ownerUserId);
    return $visible[0] ?? null;
}

function ap_masto_markers_get(?int $ownerUserId = null): object
{
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    $out = new stdClass();
    try {
        $st = ap_db()->prepare(
            'SELECT timeline, last_read_id, updated_at FROM masto_markers WHERE owner_user_id = ?'
        );
        $st->execute([$ownerUserId]);
        foreach ($st->fetchAll() as $r) {
            $tl = (string) $r['timeline'];
            $out->{$tl} = [
                'last_read_id' => (string) $r['last_read_id'],
                'version' => 1,
                'updated_at' => ap_masto_format_time((string) $r['updated_at']),
            ];
        }
    } catch (Throwable $e) {
        // table may not exist yet on first boot before migrate
    }
    return $out;
}

/** Synthetic status id for a federated events-table row. */
function ap_masto_event_status_id(int $eventId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        return (string) (3000000 + $eventId); // legacy fallback
    }
    return ap_masto_snowflake_id($createdAt, $eventId, 1);
}

function ap_masto_event_id_from_status_id(int $statusId): ?int
{
    $p = ap_masto_parse_public_status_id($statusId);
    if (!$p || $p['type'] !== 'event') {
        return null;
    }
    // Legacy fixed namespace
    if ($statusId >= 3000000 && $statusId < 4000000) {
        return $statusId - 3000000;
    }
    $ver = (int) ($p['ver'] ?? 1);
    if ($ver === 2) {
        // Full event id embedded — exact lookup
        return (int) $p['db_id'];
    }
    // v1: db_id was event_id % 10000; disambiguate by timestamp
    return ap_masto_disambiguate_mod_id(
        'events',
        (int) $p['db_id'],
        (int) ($p['ms'] ?? 0),
        'created_at',
        false
    );
}

/**
 * Resolve the original Note author for an Announce (boost) events row.
 * Prefer target_actor, then a matching Create, then URL heuristics / local notes.
 */
function ap_masto_announce_original_actor(array $row, bool $allowFetch = false): ?string
{
    $target = rtrim(trim((string) ($row['target_actor'] ?? '')), '/');
    if ($target !== '' && str_starts_with($target, 'https://')) {
        return $target;
    }
    $objectId = rtrim(trim((string) ($row['object_id'] ?? '')), '/');
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return null;
    }
    $localNoteActor = ap_masto_local_note_actor_id($objectId);
    if ($localNoteActor !== null) {
        return $localNoteActor;
    }
    if (ap_masto_is_local_actor_url($objectId)) {
        return rtrim($objectId, '/');
    }
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id FROM events
             WHERE type = 'Create'
               AND (object_id = ? OR object_id = ?)
               AND COALESCE(action_taken, '') != 'deleted'
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$objectId, $objectId . '/']);
        $cr = $st->fetch();
        if (is_array($cr) && !empty($cr['actor_id'])) {
            return rtrim((string) $cr['actor_id'], '/');
        }
    } catch (Throwable $e) {
        // ignore
    }
    $guess = ap_masto_actor_url_from_object_url($objectId);
    if (is_string($guess) && $guess !== '') {
        return rtrim($guess, '/');
    }
    // Remote AS2 fetch is opt-in — timeline/admin render must stay offline-fast
    // (relay firehose made sync fetches blow past gateway timeouts).
    if ($allowFetch && function_exists('ap_fetch_as2_object')) {
        $doc = ap_fetch_as2_object($objectId);
        if (is_array($doc)) {
            if (function_exists('ap_unwrap_as2_object')) {
                $doc = ap_unwrap_as2_object($doc) ?? $doc;
            }
            $at = null;
            if (function_exists('ap_as_id')) {
                $at = ap_as_id($doc['attributedTo'] ?? null) ?: ap_as_id($doc['actor'] ?? null);
            } elseif (!empty($doc['attributedTo']) && is_string($doc['attributedTo'])) {
                $at = $doc['attributedTo'];
            }
            if (is_string($at) && str_starts_with($at, 'https://')) {
                return rtrim($at, '/');
            }
        }
    }
    return null;
}

/**
 * Status entity from a public inbound events row (Create firehose / following feed).
 */
function ap_masto_status_from_event(array $row, ?string $profileBoostActor = null): ?array
{
    $eventId = (int) ($row['id'] ?? 0);
    if ($eventId <= 0) {
        return null;
    }
    $actorId = (string) ($row['actor_id'] ?? '');
    $evHost = isset($row['host']) ? (string) $row['host'] : null;
    $allowHidden = !empty($row['_allow_hidden_actor']);
    if ($actorId === '' || (!$allowHidden && (function_exists('ap_row_is_hidden')
        ? ap_row_is_hidden($actorId, $evHost, !empty($GLOBALS['vaak_trend_selected_mapper_cache_only']) ? 0 : ap_db_masto_owner_user_id())
        : ap_row_is_blocked($actorId, $evHost)))) {
        return null;
    }
    // Skip session actor's own outbound copies (shown via local statuses / outbox cards).
    // Other local instance accounts must remain resolvable for fav/boost/etc.
    $sessionActor = empty($GLOBALS['vaak_trend_selected_mapper_cache_only']) && function_exists('ap_local_actor_id') ? rtrim(ap_local_actor_id(), '/') : '';
    if ($sessionActor !== '' && rtrim($actorId, '/') === $sessionActor) {
        // Only the validated local profile Boosts caller may display its own
        // ledger entry. This changes presentation, never the inner audience.
        // Payload fields and return_view cannot opt into this exception.
        $profileBoostActor = $profileBoostActor === null ? '' : rtrim(trim($profileBoostActor), '/');
        $allowProfileBoost = false;
        if (($row['type'] ?? '') === 'Announce' && $profileBoostActor === $sessionActor) {
            try {
                $current = ap_db()->prepare("SELECT id FROM events WHERE id = ? AND type = 'Announce' AND actor_id = ? AND COALESCE(object_id, '') = ? LIMIT 1");
                $current->execute([$eventId, $actorId, (string) ($row['object_id'] ?? '')]);
                $allowProfileBoost = $current->fetchColumn() !== false;
            } catch (Throwable $e) {
                $allowProfileBoost = false;
            }
        }
        if (!$allowProfileBoost) {
            return null;
        }
    }

    $account = ap_masto_remote_account($actorId);
    $text = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Defense: some callers stuffed raw HTML into events.summary. Escaping that
    // as plain text paints literal <p>/<a> tags in the shared card.
    if ($text !== '' && str_contains($text, '<')) {
        $text = function_exists('ap_html_to_plain_text')
            ? ap_html_to_plain_text($text)
            : trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if (in_array(trim($text), ['(attachment)', '(media)', '(poll)', '(quote)', '(boost)'], true)) {
        // Keep empty body when the row has media; placeholder is not user text.
        if (!empty($row['media_urls']) && (string) $row['media_urls'] !== '[]') {
            $text = '';
        }
    }
    $spoilerText = trim((string) ($row['spoiler_text'] ?? ''));
    $isSensitive = !empty($row['sensitive']) || $spoilerText !== '';
    // Strip RE:<url> prefixes from quote commentary (keep ↪ QT block intact)
    if ($text !== '' && function_exists('ap_masto_clean_mention_text')) {
        if (str_contains($text, '↪ QT')) {
            if (preg_match('/^(.*?)((?:\n\n|\n)↪ QT.*)$/us', $text, $cm)) {
                $text = ap_masto_clean_mention_text($cm[1]) . $cm[2];
            } else {
                $text = ap_masto_clean_mention_text($text);
            }
        } else {
            $text = ap_masto_clean_mention_text($text);
        }
    }
    $objectId = (string) ($row['object_id'] ?? '');
    $url = $objectId !== '' ? $objectId : $actorId;
    // Human "Open remote" / status.url — Bridgy convert/ap URLs are AP JSON, not a webpage
    $webUrl = $url;
    if ($objectId !== '' && function_exists('ap_remote_object_web_url')) {
        $mapped = ap_remote_object_web_url($objectId);
        if ($mapped !== '') {
            $webUrl = $mapped;
        }
    }

    $media = [];
    if (!empty($row['media_urls'])) {
        $decoded = json_decode((string) $row['media_urls'], true);
        if (is_array($decoded)) {
            $i = 0;
            foreach ($decoded as $u) {
                $clean = is_string($u) ? ap_profile_sanitize_https_url($u) : null;
                if ($clean === null) {
                    continue;
                }
                $i++;
                $ext = strtolower(pathinfo(parse_url($clean, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
                $type = in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'm3u8'], true) ? 'video' : 'image';
                if (function_exists('ap_media_is_model') && ap_media_is_model($clean)) {
                    // 3D model: Mastodon clients show "unknown" as a link;
                    // never warm it as an image or use it as a preview.
                    $media[] = [
                        'id' => ap_masto_event_status_id($eventId, isset($row['created_at']) ? (string) $row['created_at'] : null) . $i,
                        'type' => 'unknown',
                        'url' => $clean,
                        'preview_url' => null,
                        'remote_url' => $clean,
                        'preview_remote_url' => null,
                        'text_url' => null,
                        'meta' => null,
                        'description' => null,
                        'blurhash' => null,
                        'mediaType' => 'model/gltf-binary',
                    ];
                    if ($i >= 4) {
                        break;
                    }
                    continue;
                }
                $displayUrl = ($type === 'image' && function_exists('ap_remote_post_media_resolve'))
                    ? ap_remote_post_media_resolve($clean)
                    : $clean;
                // Never use the playable video URL as preview_url — HTML video
                // poster must be an image (Mastodon /small/*.png or Bluesky thumb).
                $previewUrl = $displayUrl;
                if ($type === 'video') {
                    $previewUrl = function_exists('admin_guess_video_poster_url')
                        ? admin_guess_video_poster_url($clean)
                        : '';
                    if ($previewUrl === '' && preg_match('~^(https://.+)/original/([^/?#]+)\.(mp4|m4v|mov|webm)([?#].*)?$~i', $clean, $pm)) {
                        $previewUrl = $pm[1] . '/small/' . $pm[2] . '.png';
                    }
                }
                $media[] = [
                    'id' => ap_masto_event_status_id($eventId, isset($row['created_at']) ? (string) $row['created_at'] : null) . $i,
                    'type' => $type,
                    'url' => $displayUrl,
                    'preview_url' => $previewUrl !== '' ? $previewUrl : null,
                    'remote_url' => $clean,
                    'preview_remote_url' => null,
                    'text_url' => null,
                    'meta' => null,
                    'description' => null,
                    'blurhash' => null,
                ];
                if ($i >= 4) {
                    break;
                }
            }
        }
    }

    // Allow empty stubs in thread context (CW-only / fetch failures still need a parent card).
    // Announces of our own notes often store null summary — still show the boost wrapper.
    $type = strtolower((string) ($row['type'] ?? 'Create'));
    $allowEmpty = !empty($row['_allow_empty_for_context']) || $type === 'announce';
    $hasCw = trim((string) ($row['spoiler_text'] ?? '')) !== '' || !empty($row['sensitive']);
    if (trim($text) === '' && !$media && !$hasCw) {
        if (!$allowEmpty) {
            return null;
        }
        $text = '';
    }

    $replyPublicId = null;
    $replyAccountId = null;
    $replyParentActor = null;
    $inReplyToUrl = rtrim((string) ($row['in_reply_to'] ?? ''), '/');
    if ($inReplyToUrl !== '' && str_starts_with($inReplyToUrl, 'https://')) {
        // Optionally fetch missing parent (detail/context paths set _fetch_reply_parent)
        if (!empty($row['_fetch_reply_parent'])
            && (!function_exists('ap_feature_enabled') || ap_feature_enabled('detail_parent_hydration', true))) {
            $parentPack = ap_masto_resolve_object_url_to_status_ref($inReplyToUrl);
            if ($parentPack === null) {
                ap_masto_ensure_remote_note_event($inReplyToUrl);
            }
        }
        $parentPack = ap_masto_resolve_object_url_to_status_ref($inReplyToUrl);
        if ($parentPack !== null) {
            $replyPublicId = $parentPack['status_id'];
            $replyAccountId = $parentPack['account_id'];
            // Prefer live actor from the cached parent event when present
            if (function_exists('ap_event_by_object_id')) {
                $prow = ap_event_by_object_id($inReplyToUrl);
                if (is_array($prow) && !empty($prow['actor_id'])) {
                    $replyParentActor = rtrim((string) $prow['actor_id'], '/');
                }
            }
        }
        if ($replyParentActor === null) {
            $replyParentActor = ap_masto_actor_url_from_object_url($inReplyToUrl);
        }
        if ($replyAccountId === null && $replyParentActor !== null) {
            $replyAccountId = ap_masto_remote_account_id($replyParentActor);
        }
        // Synthetic fallback so profile exclude_replies + Ice Cubes reply UI still work
        // when the parent Note isn't in our local store yet.
        if ($replyPublicId === null) {
            $replyPublicId = (string) (900000000 + (abs(crc32($inReplyToUrl)) % 99999999));
        }
    }

    $extraActors = [];
    if (is_string($replyParentActor) && $replyParentActor !== '') {
        $extraActors[] = $replyParentActor;
    }
    // Fast path: no @mentions → skip the expensive mention resolver (timeline hot path).
    if ($text === '' || !str_contains($text, '@')) {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escaped = preg_replace_callback(
            '/(^|[^A-Za-z0-9_&\/%])#([\p{L}\p{N}_]{1,100})/u',
            static function (array $m): string {
                $tag = $m[2];
                if (preg_match('/\p{L}/u', $tag) !== 1) {
                    return $m[0];
                }
                $href = 'https://mkultra.monster/tags/' . rawurlencode(mb_strtolower($tag));
                return $m[1] . '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
                    . '" class="mention hashtag" rel="tag">#<span>'
                    . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '</span></a>';
            },
            $escaped
        ) ?? $escaped;
        $pack = [
            'content' => $escaped !== '' ? ('<p>' . nl2br($escaped) . '</p>') : '',
            'mentions' => [],
            'tags' => [],
        ];
        if (preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', $text, $tm)) {
            $seenTag = [];
            foreach ($tm[1] as $rawTag) {
                $tn = function_exists('ap_masto_normalize_tag_name')
                    ? ap_masto_normalize_tag_name((string) $rawTag)
                    : mb_strtolower((string) $rawTag);
                if ($tn === '' || isset($seenTag[$tn]) || preg_match('/\p{L}/u', $tn) !== 1) {
                    continue;
                }
                $seenTag[$tn] = true;
                $pack['tags'][] = [
                    'name' => $tn,
                    'url' => 'https://mkultra.monster/tags/' . rawurlencode($tn),
                ];
            }
        }
    } else {
        $pack = ap_masto_content_with_mentions($text, $extraActors);
    }
    // Ice Cubes StatusRowReplyView: mentions must include in_reply_to_account_id
    if ($replyAccountId !== null && $replyParentActor) {
        $has = false;
        foreach ($pack['mentions'] as $m) {
            if ((string) ($m['id'] ?? '') === (string) $replyAccountId) {
                $has = true;
                break;
            }
        }
        if (!$has) {
            array_unshift($pack['mentions'], ap_masto_mention_from_actor($replyParentActor));
        }
    }
    // Dedupe mentions by account id
    $dedup = [];
    foreach ($pack['mentions'] as $m) {
        $mid = (string) ($m['id'] ?? '');
        if ($mid === '' || isset($dedup[$mid])) {
            continue;
        }
        $dedup[$mid] = $m;
    }
    $pack['mentions'] = array_values($dedup);

    $status = [
        'id' => ap_masto_event_status_id($eventId, isset($row['created_at']) ? (string) $row['created_at'] : null),
        'created_at' => ap_masto_format_time(isset($row['created_at']) ? (string) $row['created_at'] : null),
        'in_reply_to_id' => $replyPublicId,
        'in_reply_to_account_id' => $replyAccountId,
        'sensitive' => $isSensitive,
        'spoiler_text' => $spoilerText,
        'visibility' => function_exists('ap_normalize_visibility')
            ? ap_normalize_visibility($row['visibility'] ?? 'public')
            : (string) ($row['visibility'] ?? 'public'),
        'language' => 'en',
        'uri' => $url,
        'url' => $webUrl,
        'replies_count' => 0,
        'reblogs_count' => 0,
        'favourites_count' => 0,
        'edited_at' => null,
        'favourited' => false,
        'reblogged' => false,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => false,
        'content' => $pack['content'],
        'reblog' => null,
        'application' => null,
        'account' => $account,
        'media_attachments' => $media,
        'mentions' => $pack['mentions'],
        'tags' => $pack['tags'] ?? [],
        'emojis' => [],
        'card' => ap_masto_remote_link_card((string) ($row['summary'] ?? ''), count($media) > 0),
        'poll' => null,
        // Explicit null prevents clients from carrying a stale native quote
        // card across status updates when this remote post has no quote.
        'quote' => null,
        'quote_approval' => [
            'automatic' => ['public'],
            'manual' => [],
            'current_user' => 'automatic',
        ],
    ];
    // Web shared card paints ↩ reply to from this URL (Ice Cubes uses in_reply_to_id).
    if ($inReplyToUrl !== '') {
        $status['vaak_in_reply_to_url'] = $inReplyToUrl;
    }

    // Fediverse quote posts (↪ QT / RE: / FEP-044f): attach structured quote so the
    // shared card paints nested media instead of leaving raw QT text in the body.
    if (($status['quote'] ?? null) === null && function_exists('ap_masto_quote_entity')) {
        $quoteObjectUrl = ap_masto_quote_url_from_event_summary(
            html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')
        );
        if ($quoteObjectUrl === null || $quoteObjectUrl === '') {
            // Some enriched rows stash the target on object fields via metrics/json.
            foreach (['quote_object_id', 'quote_url'] as $qk) {
                $qv = trim((string) ($row[$qk] ?? ''));
                if (str_starts_with($qv, 'https://')) {
                    $quoteObjectUrl = rtrim($qv, '/');
                    break;
                }
            }
        }
        if (is_string($quoteObjectUrl) && str_starts_with($quoteObjectUrl, 'https://')) {
            // Firehose display: treat as authorized so we don't stick on "pending"
            // for remote quotes we already have locally (or Bluesky previews).
            $quoteEnt = ap_masto_quote_entity($quoteObjectUrl, 0, false, true);
            if (is_array($quoteEnt)) {
                $status['quote'] = $quoteEnt;
                $status['quote_url'] = $quoteObjectUrl;
                // Card-only: nest owns the quote payload; body keeps commentary only.
                $plainBody = trim(html_entity_decode(strip_tags((string) ($status['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                // When the nest is still pending, keep a preview from the ↪ QT line so
                // paint can show a real quote card instead of "not cached yet".
                if (($quoteEnt['state'] ?? '') === 'pending' && $plainBody !== ''
                    && !is_array($quoteEnt['quoted_status'] ?? null)) {
                    $splitForPreview = null;
                    if (function_exists('admin_split_quote_summary')) {
                        $splitForPreview = admin_split_quote_summary($plainBody);
                    } elseif (preg_match('/^(.*?)(?:\n\n|\n)↪\s*QT(?:\s+@(\S+))?\s*:\s*(.*)$/us', $plainBody, $pm)) {
                        $splitForPreview = [
                            'commentary' => trim((string) ($pm[1] ?? '')),
                            'quoted' => '↪ QT' . (isset($pm[2]) && $pm[2] !== '' ? ' @' . $pm[2] : '') . ': ' . trim((string) ($pm[3] ?? '')),
                        ];
                    }
                    if (is_array($splitForPreview)) {
                        $qLine = (string) ($splitForPreview['quoted'] ?? '');
                        if (preg_match('/^↪\s*QT(?:\s+@(\S+))?\s*:\s*(.*)$/us', $qLine, $qm)) {
                            $prevText = trim((string) ($qm[2] ?? ''));
                            if ($prevText !== '' && $prevText !== '(quoted post unavailable)'
                                && $prevText !== '(quoted post)'
                                && !(str_starts_with($prevText, 'https://') && !str_contains($prevText, ' '))) {
                                $status['vaak_quote_preview'] = [
                                    'acct' => trim((string) ($qm[1] ?? '')),
                                    'text' => $prevText,
                                    'url' => $quoteObjectUrl,
                                ];
                            }
                        }
                    }
                }
                if ($plainBody !== '') {
                    $qPlain = null;
                    if (is_array($quoteEnt['quoted_status'] ?? null)) {
                        $qPlain = trim(html_entity_decode(
                            strip_tags((string) ($quoteEnt['quoted_status']['content'] ?? '')),
                            ENT_QUOTES | ENT_HTML5,
                            'UTF-8'
                        ));
                        if ($qPlain === '') {
                            $qPlain = null;
                        }
                    }
                    $commentary = function_exists('ap_plain_strip_raw_quote_lines')
                        ? ap_plain_strip_raw_quote_lines($plainBody, $qPlain)
                        : $plainBody;
                    if ($commentary !== $plainBody) {
                        if ($commentary === '') {
                            $status['content'] = '';
                        } else {
                            $status['content'] = function_exists('ap_plain_text_to_html')
                                ? ap_plain_text_to_html($commentary)
                                : ('<p>' . nl2br(htmlspecialchars($commentary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>');
                        }
                    }
                }
                // Known quoted assets leave the parent (url or remote_url). A loaded
                // quote with an explicit empty attachment list does not take the
                // parent's own files. A summary stub still holds the flattened copy.
                $status = ap_masto_rehome_flattened_quote_media($status);
            }
        }
    }

    // Announce → Mastodon reblog wrapper: outer = booster, inner = original author
    if ($type === 'announce') {
        $origActor = ap_masto_announce_original_actor($row);
        // Never attribute the boosted Note to the booster when we can avoid it.
        if ($origActor === null || rtrim($origActor, '/') === rtrim($actorId, '/')) {
            // Last resort: leave inner as-is only if we truly cannot resolve — still wrap.
            $origActor = $origActor ?: $actorId;
        }
        $inner = $status;
        // Empty boost shells (common when we only saw an Announce of a GoToSocial
        // note under authorized-fetch) — try to hydrate the real Create/Note once.
        $innerPlain = trim(html_entity_decode(strip_tags((string) ($inner['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $innerMedia = is_array($inner['media_attachments'] ?? null) ? $inner['media_attachments'] : [];
        if ($innerPlain === '' && $innerMedia === [] && $objectId !== ''
            && empty($row['_skip_announce_hydrate'])
            && function_exists('ap_masto_ensure_remote_note_event')
        ) {
            $ensured = ap_masto_ensure_remote_note_event($objectId);
            $ensType = is_array($ensured) ? strtolower((string) ($ensured['type'] ?? '')) : '';
            if (is_array($ensured) && in_array($ensType, ['create', 'update'], true)) {
                $ensured['_skip_announce_hydrate'] = true;
                $hydrated = ap_masto_status_from_event($ensured);
                if (is_array($hydrated)) {
                    $inner = $hydrated;
                }
            }
        }
        if ($origActor !== '' && rtrim($origActor, '/') !== rtrim($actorId, '/')) {
            // Keep hydrated Create author when present; otherwise use resolved original actor.
            $innerAcctUri = rtrim((string) (($inner['account']['uri'] ?? null) ?: ($inner['account']['url'] ?? '')), '/');
            if ($innerAcctUri === '' || $innerAcctUri === rtrim($actorId, '/')) {
                $inner['account'] = (ap_masto_local_actor_key_from_url($origActor) !== null)
                    ? ap_masto_account_for_local_url($origActor)
                    : ap_masto_remote_account($origActor);
            }
        }
        // Prefer a Create-event snowflake for the inner status id when available
        $innerId = $inner['id'];
        try {
            $oid = rtrim($objectId, '/');
            if ($oid !== '') {
                $cst = ap_db()->prepare(
                    "SELECT id, created_at FROM events
                     WHERE type = 'Create' AND (object_id = ? OR object_id = ?)
                     ORDER BY id DESC LIMIT 1"
                );
                $cst->execute([$oid, $oid . '/']);
                $crow = $cst->fetch();
                if (is_array($crow) && !empty($crow['id'])) {
                    $innerId = ap_masto_event_status_id(
                        (int) $crow['id'],
                        isset($crow['created_at']) ? (string) $crow['created_at'] : null
                    );
                } elseif (ap_masto_local_note_actor_id($oid) !== null) {
                    $local = function_exists('ap_masto_status_by_note_id') ? ap_masto_status_by_note_id($oid) : null;
                    if (is_array($local) && !empty($local['local_id'])) {
                        $innerId = ap_masto_snowflake_id(
                            (string) ($local['published'] ?? $inner['created_at']),
                            (int) $local['local_id'],
                            0
                        );
                    }
                }
            }
        } catch (Throwable $e) {
            // keep announce-based id
        }
        // Always uniquify inner vs outer — Ice Cubes Identifiable / SearchResults
        // choke when boost wrapper and reblog share the same id.
        // Use type-8 announce_inner snowflakes (not type-1 event) so favourite /
        // bookmark / GET status can resolve them without inventing fake event rows.
        if ($innerId === $status['id'] || $innerId === '') {
            if ($objectId !== '') {
                $innerId = ap_masto_announce_inner_synth_id(
                    (string) ($status['created_at'] ?? $row['created_at'] ?? gmdate('c')),
                    $objectId
                );
            } else {
                $innerId = ap_masto_event_status_id(
                    $eventId,
                    isset($row['created_at']) ? (string) $row['created_at'] : null
                );
                $innerId = (string) ((int) $innerId + 1);
            }
        }
        $inner['id'] = $innerId;
        $inner['uri'] = $objectId !== '' ? $objectId : (string) ($inner['uri'] ?? '');
        $inner['url'] = $inner['uri'];
        unset($inner['reblog']);
        $inner['reblog'] = null;
        // Thin Announce (no Create body/media yet): mark the INNER status degraded
        // so web + Ice Cubes share one Mastodon reblog model. Fav/bookmark/boost
        // keys stay on the inner id + object URL (same as API apply_interaction_flags).
        $innerPlain = trim(html_entity_decode(strip_tags((string) ($inner['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $innerMedia = is_array($inner['media_attachments'] ?? null) ? $inner['media_attachments'] : [];
        if (
            ($innerPlain === '' || preg_match('/^\(boost\)$/i', $innerPlain))
            && $innerMedia === []
            && empty($inner['vaak_ask'])
            && empty($inner['quote'])
        ) {
            $inner['vaak_degraded'] = true;
            $inner['vaak_degraded_reason'] = 'announce_only';
            $inner['content'] = '';
        }

        $status = [
            'id' => $status['id'], // announce / event snowflake
            'created_at' => $status['created_at'],
            'in_reply_to_id' => null,
            'in_reply_to_account_id' => null,
            'sensitive' => false,
            'spoiler_text' => '',
            'visibility' => $inner['visibility'] ?? 'public',
            'language' => null,
            'uri' => ($objectId !== '' ? $objectId : $url) . '#announce-' . $eventId,
            'url' => $objectId !== '' ? $objectId : $url,
            'replies_count' => 0,
            'reblogs_count' => 0,
            'favourites_count' => 0,
            'quotes_count' => 0,
            'edited_at' => null,
            'favourited' => false,
            'reblogged' => false,
            'muted' => false,
            'bookmarked' => false,
            'pinned' => false,
            'content' => '',
            'reblog' => $inner,
            'application' => null,
            'account' => $account, // booster
            'media_attachments' => [],
            'mentions' => [],
            'tags' => [],
            'emojis' => [],
            'card' => null,
            'poll' => null,
            // Web AJAX hydrate for thin boosts (event id of the Announce row).
            'vaak_announce_event_id' => $eventId > 0 ? $eventId : null,
        ];
    }

    $status = ap_masto_apply_interaction_flags($status);
    // Normalize inner of boosts too when present.
    if (isset($status['reblog']) && is_array($status['reblog']) && function_exists('ap_normalize_status')) {
        $status['reblog'] = ap_normalize_status($status['reblog']);
    }
    return function_exists('ap_normalize_status')
        ? ap_normalize_status($status)
        : $status;
}

/**
 * Federated public timeline (inbound Creates) or home (following only).
 *
 * @param 'federated'|'home' $mode
 * @return list<array<string,mixed>>
 */
/**
 * Log only slow timeline stages. The timing call itself is cheap, while the
 * threshold keeps normal request logs quiet and makes regressions visible.
 */
function ap_timeline_perf_log(string $stage, float $startedAt, array $fields = []): void
{
    $elapsedMs = (microtime(true) - $startedAt) * 1000.0;
    if ($elapsedMs < 250.0) {
        return;
    }
    $fields = ['ms' => round($elapsedMs, 1)] + $fields;
    error_log('[vaak-timeline] ' . $stage . ' ' . (json_encode($fields, JSON_UNESCAPED_SLASHES) ?: '{}'));
}

/** Hide a timeline row when its visible actor or related original is hidden. */
function ap_timeline_row_is_hidden(array $row, int $ownerUserId): bool
{
    $actor = (string) ($row['actor_id'] ?? '');
    $host = $row['host'] ?? null;
    $hidden = function_exists('ap_row_is_hidden')
        ? ap_row_is_hidden($actor !== '' ? $actor : null, $host, $ownerUserId)
        : (function_exists('ap_row_is_blocked') && ap_row_is_blocked($actor !== '' ? $actor : null, $host));
    if ($hidden) {
        return true;
    }
    $type = strtolower((string) ($row['type'] ?? ''));
    if ($type === 'announce') {
        $original = function_exists('ap_masto_announce_original_actor')
            ? ap_masto_announce_original_actor($row)
            : null;
        if (($original === null || $original === '') && !empty($row['target_actor'])) {
            $original = (string) $row['target_actor'];
        }
        if (is_string($original) && $original !== '') {
            return function_exists('ap_row_is_hidden')
                ? ap_row_is_hidden($original, null, $ownerUserId)
                : (function_exists('ap_row_is_blocked') && ap_row_is_blocked($original, null));
        }
    }
    if (in_array($type, ['quote', 'quotepost'], true)
        && function_exists('ap_quote_post_parent_url')
        && function_exists('ap_masto_actor_url_from_object_url')) {
        $parent = ap_quote_post_parent_url((string) ($row['object_id'] ?? ''));
        $quotedActor = $parent !== null ? ap_masto_actor_url_from_object_url($parent) : null;
        if (is_string($quotedActor) && $quotedActor !== '') {
            return function_exists('ap_row_is_hidden')
                ? ap_row_is_hidden($quotedActor, null, $ownerUserId)
                : (function_exists('ap_row_is_blocked') && ap_row_is_blocked($quotedActor, null));
        }
    }
    return false;
}

/**
 * Optional lightweight diversity pass for discovery/federated views only.
 * Home remains chronological. The switch is off by default until measured.
 *
 * @param list<array<string,mixed>> $statuses
 * @return list<array<string,mixed>>
 */
function ap_timeline_author_diversity(array $statuses, int $limit): array
{
    if (!function_exists('ap_feature_enabled')
        || !ap_feature_enabled('federated_author_diversity', false)
        || count($statuses) < 2) {
        return array_slice($statuses, 0, $limit);
    }
    $out = [];
    $deferred = [];
    $lastActor = '';
    $run = 0;
    foreach ($statuses as $status) {
        $actor = (string) (($status['account']['id'] ?? '') ?: ($status['account']['acct'] ?? ''));
        if ($actor !== '' && $actor === $lastActor && $run >= 3) {
            $deferred[] = $status;
            continue;
        }
        $out[] = $status;
        if ($actor !== '' && $actor === $lastActor) {
            $run++;
        } else {
            $lastActor = $actor;
            $run = 1;
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    if (count($out) < $limit) {
        foreach ($deferred as $status) {
            $out[] = $status;
            if (count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}

/**
 * Collapse PeerTube's account Create + immediate video-channel Announce into
 * the original status for Mastodon-compatible timelines.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
/**
 * Drop same-actor Announce rows when a Create/Quote/QuotePost/Update of the
 * same object_id is already in the window (quote-boost dual publish).
 *
 * Legitimate boosts of someone else's post keep different actor_ids, so they
 * stay. Self-announces of a quote note collapse to the richer Create/Quote card.
 *
 * @param list<array<string,mixed>> $rows events rows
 * @return list<array<string,mixed>>
 */
function ap_events_collapse_self_announces(array $rows): array
{
    $createKeys = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $type = strtolower((string) ($row['type'] ?? ''));
        if (!in_array($type, ['create', 'quote', 'quotepost', 'update'], true)) {
            continue;
        }
        $actor = rtrim((string) ($row['actor_id'] ?? ''), '/');
        $oid = rtrim((string) ($row['object_id'] ?? ''), '/');
        if ($actor === '' || $oid === '') {
            continue;
        }
        $createKeys[$actor . "\n" . $oid] = true;
        if (preg_match('#^(https://.+)/QuotePost$#i', $oid, $m)) {
            $createKeys[$actor . "\n" . rtrim($m[1], '/')] = true;
        }
    }
    if ($createKeys === []) {
        return $rows;
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (strcasecmp((string) ($row['type'] ?? ''), 'Announce') === 0) {
            $actor = rtrim((string) ($row['actor_id'] ?? ''), '/');
            $oid = rtrim((string) ($row['object_id'] ?? ''), '/');
            if ($actor !== '' && $oid !== '' && !empty($createKeys[$actor . "\n" . $oid])) {
                continue;
            }
            if (
                $actor !== ''
                && $oid !== ''
                && preg_match('#^(https://.+)/QuotePost$#i', $oid, $m)
                && !empty($createKeys[$actor . "\n" . rtrim($m[1], '/')])
            ) {
                continue;
            }
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Same collapse for Mastodon status arrays: drop a reblog when another status
 * in the page is the same account's non-reblog of the reblogged URI.
 *
 * @param list<array<string,mixed>> $statuses
 * @return list<array<string,mixed>>
 */
function ap_masto_collapse_self_announce_statuses(array $statuses): array
{
    $createKeys = [];
    foreach ($statuses as $st) {
        if (!is_array($st) || !empty($st['reblog'])) {
            continue;
        }
        $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
        $acctId = (string) ($acct['id'] ?? '');
        $uri = rtrim((string) ($st['uri'] ?? $st['url'] ?? ''), '/');
        if ($uri !== '' && str_contains($uri, '#')) {
            $uri = rtrim((string) (preg_replace('/#.*$/', '', $uri) ?? $uri), '/');
        }
        if ($acctId === '' || $uri === '') {
            continue;
        }
        $createKeys[$acctId . "\n" . $uri] = true;
    }
    if ($createKeys === []) {
        return $statuses;
    }
    $out = [];
    foreach ($statuses as $st) {
        if (!is_array($st)) {
            continue;
        }
        if (!empty($st['reblog']) && is_array($st['reblog'])) {
            $acct = is_array($st['account'] ?? null) ? $st['account'] : [];
            $acctId = (string) ($acct['id'] ?? '');
            $inner = $st['reblog'];
            $uri = rtrim((string) ($inner['uri'] ?? $inner['url'] ?? ''), '/');
            if ($uri !== '' && str_contains($uri, '#')) {
                $uri = rtrim((string) (preg_replace('/#.*$/', '', $uri) ?? $uri), '/');
            }
            if ($acctId !== '' && $uri !== '' && !empty($createKeys[$acctId . "\n" . $uri])) {
                continue;
            }
        }
        $out[] = $st;
    }
    return $out;
}

function ap_masto_peertube_prefer_create_event(array $row): array
{
    if (strcasecmp((string) ($row['type'] ?? ''), 'Announce') !== 0) {
        return $row;
    }
    $objectId = rtrim((string) ($row['object_id'] ?? ''), '/');
    $actorId = rtrim((string) ($row['actor_id'] ?? ''), '/');
    if (
        $objectId === '' || $actorId === ''
        || !preg_match('#/(?:videos/watch|w)/[^/]+$#i', $objectId)
        || !str_contains((string) (parse_url($actorId, PHP_URL_PATH) ?: ''), '/video-channels/')
        || strcasecmp((string) parse_url($objectId, PHP_URL_HOST), (string) parse_url($actorId, PHP_URL_HOST)) !== 0
    ) {
        return $row;
    }
    static $memo = [];
    if (!array_key_exists($objectId, $memo)) {
        try {
            $st = ap_db()->prepare(
                "SELECT * FROM events
                 WHERE (object_id = ? OR object_id = ?)
                   AND type = 'Create'
                   AND action_taken IN ('log', 'local_observe')
                 ORDER BY id DESC LIMIT 1"
            );
            $st->execute([$objectId, $objectId . '/']);
            $found = $st->fetch();
            $memo[$objectId] = is_array($found) ? $found : false;
        } catch (Throwable $e) {
            $memo[$objectId] = false;
        }
    }
    return is_array($memo[$objectId]) ? $memo[$objectId] : $row;
}

/**
 * @param array{exhausted:bool,floor:string}|null $pageMeta Filled on return:
 *   `exhausted` when no older matching row is left, otherwise `floor` is the
 *   created_at of the oldest row this call looked at. Rows between the floor
 *   and older items merged in from other sources were not read yet.
 */
function ap_masto_timeline_events(string $mode, int $limit = 40, ?string $maxId = null, ?string $sinceId = null, bool $onlyMedia = false, bool $mobile = false, ?array &$pageMeta = null): array
{
    $pageMeta = ['exhausted' => false, 'floor' => ''];
    $startedAt = microtime(true);
    // Mobile clients paginate through a filtered view (blocks, mutes, dedupe,
    // visibility). Keep a generous but bounded source window so a page does
    // not look like the end of the timeline after those filters run.
    $limit = max(1, min(200, $limit));
    $params = [];
    // Home includes Creates + Announces (boosts) from people we follow.
    // Federated stays Create-focused for the public firehose.
    $typeClause = $mode === 'home'
        ? "type IN ('Create', 'Announce')"
        : "type = 'Create'";
    $where = [
        $typeClause,
        // Allow media-only posts (empty text summary) onto timelines
        "( (summary IS NOT NULL AND summary != '') OR (media_urls IS NOT NULL AND media_urls != '' AND media_urls != '[]') OR (spoiler_text IS NOT NULL AND spoiler_text != '') OR (sensitive IS NOT NULL AND sensitive != 0) )",
        "action_taken IN ('log', 'local_observe')",
    ];

    if ($mode !== 'home') {
        $where[] = "COALESCE(visibility, 'public') = 'public'";
    }

    if ($mode === 'home') {
        // Always scope the graph to the OAuth/session actor.  The implicit
        // legacy fallback can otherwise select cmdr_nova when Ice Cubes is
        // authenticated as another local account, making Home appear empty.
        $ownerActor = function_exists('ap_masto_session_actor_id')
            ? ap_masto_session_actor_id()
            : '';
        $following = ap_following_list($ownerActor !== '' ? $ownerActor : null);
        if (function_exists('ap_masto_stage')) {
            ap_masto_stage('home_graph');
        }
        if (!$following) {
            return [];
        }
        // The mobile compatibility feed must stay responsive on broad follow
        // graphs. A bounded actor window avoids giant IN clauses and leaves
        // the web/ranked Home path completely unchanged.
        if ($mobile && count($following) > 100) {
            $following = array_slice($following, 0, 100);
        }
        // Exact actor match via IN (uses idx_events_actor_created). Host-wide
        // expansion only for true instance actors (…/actor), NOT Bridgy Fed.
        $actorIds = [];
        $likeHosts = [];
        foreach ($following as $f) {
            $a = rtrim((string) ($f['actor_id'] ?? ''), '/');
            if ($a === '') {
                continue;
            }
            $actorIds[$a] = true;
            $actorIds[$a . '/'] = true;
            $host = (string) ($f['host'] ?? '');
            if ($host === '') {
                $h = parse_url($a, PHP_URL_HOST);
                $host = is_string($h) ? strtolower($h) : '';
            }
            if ($host === '' || str_ends_with($host, 'brid.gy') || $host === 'brid.gy') {
                continue;
            }
            $path = trim((string) (parse_url($a, PHP_URL_PATH) ?? ''), '/');
            // True instance/gateway actors only (…/actor or bare host root)
            if ($path === '' || $path === 'actor') {
                $likeHosts[$host] = true;
            }
        }
        if (!$actorIds && !$likeHosts) {
            return [];
        }
        $actorClause = [];
        if ($actorIds) {
            $ids = array_keys($actorIds);
            $actorClause[] = 'actor_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        foreach (array_keys($likeHosts) as $host) {
            $actorClause[] = 'actor_id LIKE ?';
            $params[] = 'https://' . $host . '/%';
        }
        $where[] = '(' . implode(' OR ', $actorClause) . ')';
    }

    if ($onlyMedia) {
        $where[] = "media_urls IS NOT NULL AND media_urls != '' AND media_urls != '[]'";
    }

    // Page by created_at (feed order). Derive bounds from max_id/since_id for any
    // status kind — local snowflakes used to be ignored, so deep scroll dropped remotes.
    $beforeSql = null;
    $afterSql = null;
    if ($maxId !== null && $maxId !== '') {
        $beforeAt = ap_masto_status_created_at_by_id((int) $maxId);
        if ($beforeAt !== null && $beforeAt !== '') {
            try {
                $beforeSql = (new DateTimeImmutable($beforeAt))->format('c');
            } catch (Throwable $e) {
                $beforeSql = null;
            }
        }
        if ($beforeSql === null) {
            $eid = ap_masto_event_id_from_status_id((int) $maxId);
            if ($eid !== null) {
                $where[] = 'id < ?';
                $params[] = $eid;
            }
        }
    }
    if ($sinceId !== null && $sinceId !== '') {
        $afterAt = ap_masto_status_created_at_by_id((int) $sinceId);
        if ($afterAt !== null && $afterAt !== '') {
            try {
                $afterSql = (new DateTimeImmutable($afterAt))->format('c');
            } catch (Throwable $e) {
                $afterSql = null;
            }
        }
        if ($afterSql === null) {
            $eid = ap_masto_event_id_from_status_id((int) $sinceId);
            if ($eid !== null) {
                $where[] = 'id > ?';
                $params[] = $eid;
            }
        }
    }
    if ($beforeSql !== null) {
        $where[] = 'created_at < ?';
        $params[] = $beforeSql;
    }
    if ($afterSql !== null) {
        $where[] = 'created_at > ?';
        $params[] = $afterSql;
    }

    // Order by created_at (not id): outbox backfill inserts older posts with
    // newer row ids, which otherwise push real recent inbox Creates out of the
    // over-fetch window and make Home look empty of follows.
    // Over-fetch to survive filtering without making unbounded queries.
    // Federated/API pages: keep the SQL window tight (Ice Cubes ~5–10s client
    // timeouts). Home needs some over-fetch for follow-graph sparsity, but not
    // the old limit*4→800 stampede that made every Home refresh multi-second.
    $sqlLimit = $mode === 'home'
        ? ($mobile
            ? (int) min(80, $limit + 15)
            : (int) min(240, max($limit * 2, $limit + 40)))
        : (int) min(200, max($limit * 2, $limit + 24));
    // Federated only needs a small overflow for diversity — converting 2×limit was expensive.
    $hydrateCap = $mode === 'home' ? $limit : $limit + 8;
    // Mastodon clients treat a short page as the end of the timeline (Ice
    // Cubes stops paging below 40 statuses). When filters (blocks, mutes,
    // Bluesky rows on Federated, dedupe) thin a full SQL window, read the
    // next older window from where this one stopped instead of returning a
    // short page. Bounded by window count and time so a sparse graph cannot
    // turn one request into a table scan.
    // Home follow graphs can be thin under blocks and mutes for many windows
    // in a row. A short Home page reads as the end in Ice Cubes, so Home gets
    // more windows; the time budget still bounds the request.
    $maxWindows = $mode === 'home' ? 12 : 4;
    $windowBudgetSec = 2.5;
    $queryMs = 0.0;
    $hydrateStartedAt = microtime(true);
    $out = [];
    $seenUri = [];
    $ownerUserId = ap_db_masto_owner_user_id();
    $hiddenCount = 0;
    $fetchedCount = 0;
    $windows = 0;
    $keyset = null;
    $exhausted = false;
    $examinedAt = '';
    while (true) {
        $windows++;
        $passWhere = $where;
        $passParams = $params;
        if ($keyset !== null) {
            // Row comparison seeks the (created_at DESC, id DESC) indexes.
            $passWhere[] = '(created_at, id) < (?, ?)';
            $passParams[] = $keyset['at'];
            $passParams[] = $keyset['id'];
        }
        $sql = 'SELECT * FROM events WHERE ' . implode(' AND ', $passWhere)
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . $sqlLimit;
        $queryStartedAt = microtime(true);
        $st = ap_db()->prepare($sql);
        $st->execute($passParams);
        $rows = $st->fetchAll();
        if (!is_array($rows)) {
            $rows = [];
        }
        $queryMs += (microtime(true) - $queryStartedAt) * 1000.0;
        $fetchedCount += count($rows);
        if ($mode === 'home') {
            // Time before the first query (cursor lookups) lands here too.
            if (function_exists('ap_masto_stage')) { ap_masto_stage('home_sql'); }
        }
        $windowFull = count($rows) >= $sqlLimit;
        if ($rows !== []) {
            $lastRow = $rows[count($rows) - 1];
            $keyset = [
                'at' => (string) ($lastRow['created_at'] ?? ''),
                'id' => (int) ($lastRow['id'] ?? 0),
            ];
            if ($keyset['at'] === '') {
                $windowFull = false;
            }
        }
        // Quote-boost dual publish: same actor Create + Announce of one note → keep Create.
        if ($mode === 'home' && function_exists('ap_events_collapse_self_announces')) {
            $rows = ap_events_collapse_self_announces($rows);
        }
        // Prefetch remote_actors for this window so per-card account builds stay in-memory.
        if (function_exists('ap_remote_actors_prefetch')) {
            $prefetchIds = [];
            foreach ($rows as $row) {
                $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
                if ($aid !== '') {
                    $prefetchIds[$aid] = true;
                    $prefetchIds[$aid . '/'] = true;
                }
            }
            if ($prefetchIds !== []) {
                ap_remote_actors_prefetch(array_keys($prefetchIds));
            }
        }
        foreach ($rows as $row) {
            $sourceRow = $row;
            $examinedAt = (string) ($row['created_at'] ?? $examinedAt);
            if ($mode !== 'home') {
                $actor = rtrim(trim((string) ($row['actor_id'] ?? '')), '/');
                $object = strtolower(rtrim(trim((string) ($row['object_id'] ?? '')), '/'));
                // Federated is ActivityPub-only. A local ActivityPub Create is
                // valid; native Bluesky/AT-URI rows are not. Local quote/boost
                // actions are supplied separately by the merged timeline path.
                if ($actor === '' || str_starts_with($object, 'at://')
                    || str_contains($object, 'bsky.app/')
                    || str_contains($object, 'bsky.mkultra.monster/')) {
                    continue;
                }
                if (function_exists('ap_bsky_is_profile_ref') && ap_bsky_is_profile_ref($actor)) {
                    continue;
                }
            }
            if ($mode === 'home') {
                if (ap_timeline_row_is_hidden($sourceRow, $ownerUserId)) {
                    $hiddenCount++;
                    continue;
                }
                $row = ap_masto_peertube_prefer_create_event($row);
            }
            // Apply the authenticated user's personal blocks and mutes to both
            // sides of a boost: the booster and the original author. This mirrors
            // Mastodon timeline behavior and prevents blocked originals returning
            // through someone else's Announce.
            if (ap_timeline_row_is_hidden($row, $ownerUserId)) {
                $hiddenCount++;
                continue;
            }
            $status = ap_masto_status_from_event($row);
            if ($status === null) {
                continue;
            }
            // Dedupe identical AS object URIs (shared-inbox retries)
            $uri = (string) ($status['uri'] ?? $status['url'] ?? $row['object_id'] ?? '');
            $uriKey = rtrim($uri, '/');
            $uriKey = preg_replace('#^http://#i', 'https://', $uriKey) ?? $uriKey;
            if ($uriKey !== '') {
                if (isset($seenUri[$uriKey])) {
                    continue;
                }
                $seenUri[$uriKey] = true;
            }
            $out[] = $status;
            if (count($out) >= $hydrateCap) {
                if ($mode === 'home') {
                    if (function_exists('ap_masto_stage')) { ap_masto_stage('home_hydrate'); }
                }
                break 2;
            }
        }
        if ($mode === 'home') {
            if (function_exists('ap_masto_stage')) { ap_masto_stage('home_hydrate'); }
        }
        if (!$windowFull) {
            $exhausted = true;
            break;
        }
        if ($windows >= $maxWindows
            || (microtime(true) - $startedAt) >= $windowBudgetSec) {
            if ($keyset !== null && $keyset['at'] !== '') {
                $examinedAt = $keyset['at'];
            }
            break;
        }
    }
    $pageMeta = ['exhausted' => $exhausted, 'floor' => $exhausted ? '' : $examinedAt];
    ap_timeline_perf_log('events', $startedAt, [
        'mode' => $mode,
        'query_ms' => round($queryMs, 1),
        'hydrate_ms' => round((microtime(true) - $hydrateStartedAt) * 1000.0, 1),
        'fetched' => $fetchedCount,
        'windows' => $windows,
        'hidden' => $hiddenCount,
        'returned' => count($out),
    ]);
    if ($mode !== 'home') {
        // Keep the hydrated overflow: the merged Federated page drops posts the
        // viewer has hidden and needs spares to still fill a full page (Ice
        // Cubes reads a page under 40 as the end of the timeline).
        $out = ap_timeline_author_diversity($out, max($limit, count($out)));
    }
    return $out;
}

/**
 * Resolve a home-timeline status id (local / event / mention / dm) to created_at (Zulu).
 */
function ap_masto_status_created_at_by_id(int $statusId): ?string
{
    if ($statusId <= 0) {
        return null;
    }
    // Fast path: snowflake encodes time (v2=seconds, v1=ms)
    if ($statusId >= 5000000) {
        $p = ap_masto_parse_public_status_id($statusId);
        if ($p && (int) ($p['ver'] ?? 0) === 2 && isset($p['sec'])) {
            return gmdate('Y-m-d\TH:i:s.000\Z', (int) $p['sec']);
        }
        $ms = (int) ($p['ms'] ?? floor($statusId / 100000));
        return gmdate('Y-m-d\TH:i:s.000\Z', (int) floor($ms / 1000));
    }
    $row = ap_masto_status_by_local_id($statusId);
    if ($row) {
        return ap_masto_format_time((string) ($row['published'] ?? ''));
    }
    $eid = ap_masto_event_id_from_status_id($statusId);
    if ($eid !== null) {
        $st = ap_db()->prepare('SELECT created_at FROM events WHERE id = ?');
        $st->execute([$eid]);
        $er = $st->fetch();
        if (is_array($er)) {
            return ap_masto_format_time((string) ($er['created_at'] ?? ''));
        }
    }
    $mid = ap_masto_mention_id_from_status_id($statusId);
    if ($mid !== null) {
        $st = ap_db()->prepare('SELECT created_at FROM mentions WHERE id = ?');
        $st->execute([$mid]);
        $mr = $st->fetch();
        if (is_array($mr)) {
            return ap_masto_format_time((string) ($mr['created_at'] ?? ''));
        }
    }
    $did = ap_masto_dm_id_from_status_id($statusId);
    if ($did !== null) {
        $dm = ap_dm_by_id($did);
        if ($dm) {
            return ap_masto_format_time((string) ($dm['created_at'] ?? ''));
        }
    }
    return null;
}

/** Resolve any public status id to a local masto_statuses row when applicable. */
/**
 * Whether the signed-in owner may read a local status looked up by id.
 * Ids are sequential, so the lookup alone must not hand out followers-only or
 * direct posts of other local accounts. Authors always see their own posts.
 */
function ap_masto_viewer_can_see_status(?array $status, int $ownerUserId): bool
{
    if (!is_array($status)) {
        return false;
    }
    $visibility = strtolower((string) ($status['visibility'] ?? 'public'));
    if (in_array($visibility, ['public', 'unlisted'], true)) {
        return true;
    }
    if ($ownerUserId < 1) {
        return false;
    }
    $viewer = rtrim(ap_db_owner_actor_id_for_user_id($ownerUserId), '/');
    $author = rtrim((string) ($status['account']['uri'] ?? ''), '/');
    $uri = (string) ($status['uri'] ?? '');
    if ($viewer !== '' && ($author === $viewer || str_starts_with($uri, $viewer . '/'))) {
        return true;
    }
    return ap_visibility_status_audience_allowed($status, $ownerUserId);
}

function ap_masto_local_row_from_public_id(int $statusId): ?array
{
    $p = ap_masto_parse_public_status_id($statusId);
    if (!$p || $p['type'] !== 'local') {
        return null;
    }
    $row = ap_masto_status_by_local_id($p['db_id']);
    if (!$row) {
        return null;
    }
    if ($statusId < 2000000 || (int) ($p['ver'] ?? 0) === 0) {
        return $row; // legacy
    }
    $t = strtotime((string) ($row['published'] ?? ''));
    if ($t === false) {
        return null;
    }
    $ver = (int) ($p['ver'] ?? 1);
    if ($ver === 2) {
        if (abs($t - (int) ($p['sec'] ?? 0)) > 180) {
            return null;
        }
        return $row;
    }
    // v1
    $ms = (int) ($p['ms'] ?? floor($statusId / 100000));
    if (abs(((int) $t * 1000) - $ms) > 180000) {
        return null;
    }
    return $row;
}

/**
 * Public/federated timeline for this single-user instance: remote Creates plus
 * our own public compose posts, sorted by created_at (deduped by URI).
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_timeline_public_merged(int $limit = 40, ?string $maxId = null, ?string $sinceId = null, bool $onlyMedia = false): array
{
    $limit = max(1, min(80, $limit));
    $before = ($maxId !== null && $maxId !== '') ? ap_masto_status_created_at_by_id((int) $maxId) : null;
    $after = ($sinceId !== null && $sinceId !== '') ? ap_masto_status_created_at_by_id((int) $sinceId) : null;

    // Pass the client page size through. ap_masto_timeline_events already
    // over-fetches SQL rows and hydrates a small overflow for diversity —
    // multiplying here again (limit*4 then *4 inside) was hydrating ~160+
    // statuses for Ice Cubes Federated and timing out mobile clients.
    $remote = ap_masto_timeline_events(
        'federated',
        $limit,
        $maxId,
        $sinceId,
        $onlyMedia
    );
    $ownCap = max(1, min(3, (int) ceil($limit * 0.2)));
    $local = [];
    foreach (ap_masto_statuses_recent(max($ownCap * 3, 12), $before, $after) as $r) {
        $status = ap_masto_status_from_row($r);
        if ($onlyMedia && empty($status['media_attachments'])) {
            continue;
        }
        // Public timeline: skip DMs
        if (($status['visibility'] ?? 'public') !== 'public') {
            continue;
        }
        $local[] = $status;
    }
    $boosts = [];
    if (!$onlyMedia) {
        if (function_exists('ap_masto_stage')) {
        ap_masto_stage('home_own');
    }
    $boosts = ap_masto_own_reblogs_as_statuses(max($ownCap * 3, 12), $maxId);
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('home_boosts');
    }
    }

    $all = array_merge($remote, $local, $boosts);
    usort($all, static function ($a, $b) {
        $cmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
    });

    $out = [];
    $seenUri = [];
    $seenId = [];
    $ownLocalEmitted = 0;
    $ownBoostEmitted = 0;
    $viewerId = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    foreach ($all as $status) {
        if (!ap_visibility_public_status($status)) {
            continue;
        }
        // Drop what the API layer would drop afterwards, so it does not leave
        // the page short.
        if ($viewerId > 0 && function_exists('ap_visibility_status_hidden')
            && ap_visibility_status_hidden($status, $viewerId)) {
            continue;
        }
        $ts = (string) ($status['created_at'] ?? '');
        if ($before !== null && $ts !== '' && strcmp($ts, $before) >= 0) {
            continue;
        }
        if ($after !== null && $ts !== '' && strcmp($ts, $after) <= 0) {
            continue;
        }
        $acct = is_array($status['account'] ?? null) ? $status['account'] : [];
        $selfId = ap_masto_session_account_id();
        $isOwn = (string) ($acct['id'] ?? '') === $selfId;
        $isOwnBoost = $isOwn && !empty($status['reblog']);
        $isOwnLocal = $isOwn && empty($status['reblog']);
        if ($isOwnLocal && $ownLocalEmitted >= $ownCap) {
            continue;
        }
        if ($isOwnBoost && $ownBoostEmitted >= $ownCap) {
            continue;
        }
        $sid = (string) ($status['id'] ?? '');
        if ($sid !== '') {
            if (isset($seenId[$sid])) {
                continue;
            }
            $seenId[$sid] = true;
        }
        $uri = rtrim((string) ($status['uri'] ?? $status['url'] ?? ''), '/');
        // Normalize trivial URI variants that caused federated/home duplicates
        $uri = preg_replace('#^http://#i', 'https://', $uri) ?? $uri;
        if ($uri !== '') {
            if (isset($seenUri[$uri])) {
                continue;
            }
            $seenUri[$uri] = true;
        }
        $out[] = $status;
        if ($isOwnLocal) {
            $ownLocalEmitted++;
        } elseif ($isOwnBoost) {
            $ownBoostEmitted++;
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Merge own local statuses into home timeline (by created_at).
 * Pagination uses created_at cursors derived from max_id/since_id so mixed
 * local (small ints) and federated (3000000+) ids don't reshuffle the feed.
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_timeline_home_merged(int $limit = 40, ?string $maxId = null, ?string $sinceId = null, bool $standardApi = false): array
{
    $startedAt = microtime(true);
    $limit = max(1, min(80, $limit));

    // Translate Mastodon max_id/since_id into time bounds (our ids are not snowflakes).
    $before = null; // exclusive upper bound for scrolling down
    $after = null;  // exclusive lower bound for since_id
    if ($maxId !== null && $maxId !== '') {
        $before = ap_masto_status_created_at_by_id((int) $maxId);
    }
    if ($sinceId !== null && $sinceId !== '') {
        $after = ap_masto_status_created_at_by_id((int) $sinceId);
    }

    // Page follows with the real cursor (head-fetch + PHP filter starved remotes on page 2+).
    // Pass a modest cap — ap_masto_timeline_events already over-fetches for home.
    // limit*4 here + *4 inside was hydrating 160+ statuses (~4–5s) for Ice Cubes Home.
    // Ice Cubes requests 50 statuses, but hydrating 80 followed events can
    // exceed the app's request timeout on a broad follow graph. Keep the
    // mobile compatibility path bounded; the web Home feed has its own
    // ranked/algorithmic budget and is not affected by this cap.
    // The cap must still reach the requested page size: Ice Cubes reads any
    // page shorter than 40 as the end of Home, and a 30-status cap ended its
    // chronological Home after one scroll page. ap_masto_timeline_events now
    // tops up thin windows itself, so this is the hydrate budget, not a guess.
    $remoteCap = $standardApi
        ? min(55, max(20, $limit + 5))
        : max($limit + 10, 40);
    $remoteMeta = null;
    $remote = ap_masto_timeline_events('home', $remoteCap, $maxId, $sinceId, false, $standardApi, $remoteMeta);
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('home_follows');
    }
    // Followed posts are read in bounded windows. When a window budget or the
    // hydrate cap stopped that read, followed posts older than where it
    // stopped were never looked at. Own posts, own boosts and tag posts come
    // from their own small queries and can be far older (a quiet own account
    // reaches back months). Placing one of those last on a page made the
    // client's next max_id jump past every followed post in between, which is
    // how Ice Cubes ended up two months back. Hold them for a later page.
    $remoteFloorTs = null;
    if (is_array($remoteMeta) && empty($remoteMeta['exhausted']) && (string) ($remoteMeta['floor'] ?? '') !== '') {
        $parsedFloor = strtotime((string) $remoteMeta['floor']);
        $remoteFloorTs = $parsedFloor !== false ? $parsedFloor : null;
    }
    // Mastodon-compatible clients receive a chronological feed, but connected
    // Bluesky follows are part of that user's non-algorithmic Home contract as
    // well. Use the already-warmed following cache only; never make a network
    // request on the mobile API path.
    $bsky = [];
    // Keep the Mastodon-compatible mobile feed reliable while Bluesky
    // observation hydration/migrations are running. The web Home timeline
    // still performs its normal ranked Bluesky merge; this only omits the
    // optional Bluesky addition from Ice Cubes' chronological API response.
    if (false && $standardApi && ($maxId === null || $maxId === '') && function_exists('ap_db_masto_owner_user_id')) {
        $ownerId = (int) ap_db_masto_owner_user_id();
        if ($ownerId > 0) {
            if (!function_exists('ap_bsky_following_feed') && is_file(__DIR__ . '/ap-bsky.php')) {
                require_once __DIR__ . '/ap-bsky.php';
            }
            $bskyCacheReady = function_exists('ap_bsky_tl_cache_key')
                && function_exists('ap_bsky_tl_cache_get')
                && ap_bsky_tl_cache_get(ap_bsky_tl_cache_key($ownerId, 'following', null, false), 900) !== null;
            if ($bskyCacheReady && function_exists('ap_bsky_following_feed') && function_exists('ap_masto_bsky_trend_status')) {
                try {
                    $feed = ap_bsky_following_feed($ownerId, min(40, max($limit, 20)), null, null, false, '');
                    foreach ((array) ($feed['feed'] ?? []) as $item) {
                        $post = is_array($item) && is_array($item['post'] ?? null) ? $item['post'] : null;
                        if ($post === null) {
                            continue;
                        }
                        $status = ap_masto_bsky_trend_status($post);
                        if (is_array($status)) {
                            $status['_from_bsky_follow'] = true;
                            $bsky[] = $status;
                        }
                    }
                } catch (Throwable $e) {
                    // A cold/failed Bluesky cache must not break Fediverse Home.
                }
            }
        }
    }
    // Own posts/boosts: spice, not the whole plate — fetch a small cursor window then cap.
    $ownCap = max(1, min(3, (int) ceil($limit * 0.2)));
    // At most $ownCap of each reach the page; each one hydrated costs
    // ~30-70 ms (home_own/home_boosts 0.3-0.9 s on 2026-12-19 for 12 each),
    // so read a few spares instead of four times the cap.
    $ownFetch = max($ownCap + 3, 6);
    // Only the viewer's own notes. Without the actor key this read every
    // local account's statuses, so other local users' posts (followers-only
    // and direct included) reached any viewer's Home uncapped.
    $ownKey = preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', ap_masto_session_actor_id(), $ownKeyMatch)
        ? strtolower($ownKeyMatch[1])
        : '';
    $localRows = $ownKey !== '' ? ap_masto_statuses_recent($ownFetch, $before, $after, $ownKey) : [];
    $local = [];
    foreach ($localRows as $r) {
        $local[] = ap_masto_status_from_row($r);
    }
    if (function_exists('ap_masto_stage')) { ap_masto_stage('home_own'); }
    // Own boosts appear as Mastodon reblog wrappers in Home
    $boosts = ap_masto_own_reblogs_as_statuses($ownFetch, $maxId);
    if (function_exists('ap_masto_stage')) { ap_masto_stage('home_boosts'); }
    if ($standardApi) {
        // RSS boosts are VAAK-local synthetic statuses and cannot be rendered
        // by Mastodon clients such as Ice Cubes. Keep them on VAAK's web Home
        // feed, but omit their rss:/rss-boost: wrappers from this API path.
        $boosts = array_values(array_filter($boosts, static function (array $status): bool {
            $id = (string) ($status['id'] ?? '');
            $reblogId = is_array($status['reblog'] ?? null)
                ? (string) (($status['reblog']['id'] ?? ''))
                : '';
            return !str_starts_with($id, 'rss-boost:')
                && !str_starts_with($reblogId, 'rss:');
        }));
    }

    // Followed hashtags land in Home, but stay a spice mix — not the main course.
    // Cap conversion + deprioritize vs follows/own posts when assembling the page.
    $tagPosts = [];
    if (false) {
        // Kept as a guard for emergency rollback; followed tags are also part
        // of the chronological mobile Home contract.
        $tagPosts = [];
    } else {
    try {
        $tagEventCap = min(10, max(4, (int) ceil($limit / 4)));
        foreach (ap_masto_followed_tag_event_rows_cached($tagEventCap) as $row) {
            $st = ap_masto_status_from_event($row);
            if (is_array($st)) {
                $st['_from_followed_tag'] = true;
                $tagPosts[] = $st;
            }
            if (count($tagPosts) >= $tagEventCap) {
                break;
            }
        }
        if (function_exists('ap_masto_stage')) { ap_masto_stage('home_tag_events'); }
        $followedNames = [];
        foreach (ap_masto_followed_tags(0) as $tag) {
            $tname = ap_masto_normalize_tag_name((string) ($tag['name'] ?? ''));
            if ($tname !== '') {
                $followedNames[] = $tname;
            }
        }
        if ($followedNames) {
            foreach (ap_masto_timeline_hashtag_local($followedNames, min(4, $limit), $maxId) as $st) {
                if (!is_array($st)) {
                    continue;
                }
                $st['_from_followed_tag'] = true;
                $tagPosts[] = $st;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    }

    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('home_tags');
    }
    $ownerForDeprio = function_exists('ap_db_masto_owner_user_id')
        ? (int) ap_db_masto_owner_user_id()
        : (function_exists('ap_db_default_owner_user_id') ? (int) ap_db_default_owner_user_id() : 0);
    $deprioSet = (!$standardApi && $ownerForDeprio > 0 && function_exists('ap_deprioritized_set_cached'))
        ? ap_deprioritized_set_cached($ownerForDeprio)
        : [];
    $deprioPenaltyHours = function_exists('ap_deprioritize_penalty_seconds')
        ? max(1, (int) round(ap_deprioritize_penalty_seconds() / 3600))
        : 6;

    $statusActorUrl = static function (array $status): string {
        $acct = is_array($status['account'] ?? null) ? $status['account'] : [];
        $acctId = (string) ($acct['id'] ?? '');
        if ($acctId !== '' && function_exists('ap_masto_actor_id_from_account_id')) {
            $url = (string) (ap_masto_actor_id_from_account_id($acctId) ?? '');
            if ($url !== '') {
                return rtrim($url, '/');
            }
        }
        foreach (['url', 'uri'] as $k) {
            $u = (string) ($acct[$k] ?? '');
            if (str_starts_with($u, 'https://')) {
                return rtrim($u, '/');
            }
        }
        return '';
    };

    $rankTs = static function (array $status) use ($deprioSet, $deprioPenaltyHours, $statusActorUrl, $standardApi): string {
        $ts = (string) ($status['created_at'] ?? '');
        if ($ts === '') {
            return '';
        }
        $penaltyH = 0;
        // Tag-only posts sort as if ~4h older so follows stay more prominent.
        // Web Home only: Mastodon clients page with the last status's real
        // created_at, so a shifted sort key would make max_id jump backwards.
        if (!$standardApi && !empty($status['_from_followed_tag'])) {
            $penaltyH += 4;
        }
        // Overflow "Deprioritize" — Home soft-rank only (Federated uses a different path).
        if ($deprioSet) {
            $actorUrl = $statusActorUrl($status);
            if ($actorUrl !== '' && (!empty($deprioSet[$actorUrl]) || !empty($deprioSet[$actorUrl . '/']))) {
                $penaltyH += $deprioPenaltyHours;
            }
        }
        if ($penaltyH > 0) {
            try {
                $dt = new DateTimeImmutable($ts);
                return $dt->modify('-' . $penaltyH . ' hours')->format('Y-m-d\TH:i:s.000\Z');
            } catch (Throwable $e) {
                return $ts;
            }
        }
        return $ts;
    };

    $all = array_merge($remote, $local, $boosts, $tagPosts, $bsky);
    if (function_exists('ap_masto_collapse_self_announce_statuses')) {
        $all = ap_masto_collapse_self_announce_statuses($all);
    }
    usort($all, static function ($a, $b) use ($rankTs) {
        $cmp = strcmp($rankTs($b), $rankTs($a));
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
    });

    $out = [];
    $seenUri = [];
    $seenId = [];
    $tagEmitted = 0;
    $primarySinceTag = 0;
    $ownLocalEmitted = 0;
    $ownBoostEmitted = 0;
    $maxTagShare = 0.25;
    $deprioEmitted = 0;
    $primarySinceDeprio = 0;
    // Exclusive lists: members are removed from Home (Mastodon exclusive lists).
    $exclusiveActors = function_exists('ap_list_exclusive_actor_map')
        ? ap_list_exclusive_actor_map()
        : [];
    $viewerId = $standardApi && function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    foreach ($all as $status) {
        $ts = (string) ($status['created_at'] ?? '');
        if ($before !== null && $ts !== '' && strcmp($ts, $before) >= 0) {
            continue; // not older than max_id cursor
        }
        // The API filters hidden posts after this merge; skipping them here
        // lets the page fill instead of coming back short.
        if ($viewerId > 0 && function_exists('ap_visibility_status_hidden')
            && ap_visibility_status_hidden($status, $viewerId)) {
            continue;
        }
        if ($after !== null && $ts !== '' && strcmp($ts, $after) <= 0) {
            continue; // not newer than since_id cursor
        }
        if ($remoteFloorTs !== null && $ts !== '') {
            $statusTs = strtotime($ts);
            if ($statusTs !== false && $statusTs < $remoteFloorTs) {
                continue; // older than the followed posts read so far
            }
        }
        $acct = is_array($status['account'] ?? null) ? $status['account'] : [];
        if ($exclusiveActors) {
            $acctId = (string) ($acct['id'] ?? '');
            $actorUrl = '';
            if ($acctId !== '' && function_exists('ap_masto_actor_id_from_account_id')) {
                $actorUrl = (string) (ap_masto_actor_id_from_account_id($acctId) ?? '');
            }
            $actorUrl = rtrim($actorUrl, '/');
            // Drop Home posts authored by exclusive-list members (Mastodon exclusive lists).
            if ($actorUrl !== '' && !empty($exclusiveActors[$actorUrl])) {
                continue;
            }
        }
        $selfId = ap_masto_session_account_id();
        $isOwn = (string) ($acct['id'] ?? '') === $selfId;
        $isOwnBoost = $isOwn && !empty($status['reblog']);
        $isOwnLocal = $isOwn && empty($status['reblog']) && empty($status['_from_followed_tag']);
        if ($isOwnLocal && $ownLocalEmitted >= $ownCap) {
            continue;
        }
        if ($isOwnBoost && $ownBoostEmitted >= $ownCap) {
            continue;
        }
        $sid = (string) ($status['id'] ?? '');
        if ($sid !== '') {
            if (isset($seenId[$sid])) {
                continue;
            }
            $seenId[$sid] = true;
        }
        $uri = rtrim((string) ($status['uri'] ?? $status['url'] ?? ''), '/');
        // Normalize trivial URI variants that caused federated/home duplicates
        $uri = preg_replace('#^http://#i', 'https://', $uri) ?? $uri;
        if ($uri !== '') {
            if (isset($seenUri[$uri])) {
                continue;
            }
            $seenUri[$uri] = true;
        }
        $isTag = !empty($status['_from_followed_tag']);
        // Only Deprioritize needs the author's actor URL.
        $actorUrl = $deprioSet ? $statusActorUrl($status) : '';
        $isDeprio = $deprioSet
            && $actorUrl !== ''
            && (!empty($deprioSet[$actorUrl]) || !empty($deprioSet[$actorUrl . '/']));
        if ($isTag) {
            // Prefer follows: require a few primary posts between tags + hard ratio cap.
            if ($primarySinceTag < 3 && count($out) > 0) {
                continue;
            }
            if (($tagEmitted + 1) / max(1, count($out) + 1) > $maxTagShare) {
                continue;
            }
        }
        if ($isDeprio && !$isTag) {
            // At most ~1 deprioritized post per 5 Home slots.
            if ($primarySinceDeprio < 4 && count($out) > 0) {
                continue;
            }
            if (($deprioEmitted + 1) / max(1, count($out) + 1) > 0.2) {
                continue;
            }
        }
        // Strip internal flags before JSON leaves the API.
        unset($status['_from_followed_tag']);
        unset($status['_from_bsky_follow']);
        $out[] = $status;
        if ($isTag) {
            $tagEmitted++;
            $primarySinceTag = 0;
        } else {
            $primarySinceTag++;
        }
        if ($isDeprio) {
            $deprioEmitted++;
            $primarySinceDeprio = 0;
        } else {
            $primarySinceDeprio++;
        }
        if ($isOwnLocal) {
            $ownLocalEmitted++;
        } elseif ($isOwnBoost) {
            $ownBoostEmitted++;
        }
        if (count($out) >= $limit) {
            break;
        }
    }
    if (function_exists('ap_masto_stage')) {
        ap_masto_stage('home_merge');
    }
    ap_timeline_perf_log('home-merge', $startedAt, [
        'limit' => $limit,
        'remote' => count($remote),
        'local' => count($local),
        'boosts' => count($boosts),
        'tags' => count($tagPosts),
        'returned' => count($out),
    ]);
    return $out;
}

/**
 * Write timeline markers. Notification (and home) last_read_id only advances —
 * never regresses. Ice Cubes / other clients often POST a stale last_read after
 * VAAK already marked newer items read, which resurrected the nav badge.
 */
function ap_masto_markers_set(array $input, ?int $ownerUserId = null): object
{
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    $writeMarker = static function (int $ownerUserId, string $tl, string $last) : void {
        $last = preg_replace('/\D+/', '', $last) ?: '';
        if ($last === '' || $last === '0') {
            return;
        }
        $now = ap_db_now();
        // Read existing so we can keep the newer snowflake.
        $existing = '0';
        try {
            $st = ap_db()->prepare(
                'SELECT last_read_id FROM masto_markers WHERE owner_user_id = ? AND timeline = ? LIMIT 1'
            );
            $st->execute([$ownerUserId, $tl]);
            $existing = preg_replace('/\D+/', '', (string) ($st->fetchColumn() ?: '0')) ?: '0';
        } catch (Throwable $e) {
            $existing = '0';
        }
        $best = function_exists('ap_masto_snowflake_newest')
            ? ap_masto_snowflake_newest($existing, $last)
            : $last;
        if ($best === '' || $best === '0') {
            return;
        }
        ap_db()->prepare(
            'INSERT INTO masto_markers (owner_user_id, timeline, last_read_id, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(owner_user_id, timeline) DO UPDATE SET
               last_read_id = excluded.last_read_id, updated_at = excluded.updated_at'
        )->execute([$ownerUserId, $tl, $best, $now]);
        // Drop unread badge caches when notifications marker moves forward.
        if ($tl === 'notifications' && $best !== $existing) {
            try {
                $cacheDir = '/var/lib/mkultra/ap';
                if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
                    $cacheDir = sys_get_temp_dir();
                }
                foreach (glob($cacheDir . '/notif_unread_' . (int) $ownerUserId . '_*.json') ?: [] as $path) {
                    @unlink($path);
                }
            } catch (Throwable $e) {
                // non-fatal
            }
        }
    };

    foreach (['notifications', 'home'] as $tl) {
        if (!isset($input[$tl]) || !is_array($input[$tl])) {
            continue;
        }
        $last = (string) ($input[$tl]['last_read_id'] ?? '');
        if ($last === '') {
            continue;
        }
        $writeMarker($ownerUserId, $tl, $last);
    }
    foreach ($input as $key => $val) {
        if (!is_string($key)) {
            continue;
        }
        if (preg_match('/^(notifications|home)\[last_read_id\]$/', $key, $m) && is_string($val) && $val !== '') {
            $writeMarker($ownerUserId, $m[1], $val);
        }
    }
    return ap_masto_markers_get($ownerUserId);
}

/* ----------------- Direct messages (Mastodon entities) ----------------- */

function ap_masto_dm_status_id(int $dmId, ?string $createdAt = null): string
{
    if ($createdAt === null || $createdAt === '') {
        return (string) (4000000 + $dmId);
    }
    return ap_masto_snowflake_id($createdAt, $dmId, 3);
}

function ap_masto_dm_id_from_status_id(int $statusId): ?int
{
    $p = ap_masto_parse_public_status_id($statusId);
    if (!$p || $p['type'] !== 'dm') {
        return null;
    }
    if ($statusId >= 4000000 && $statusId < 5000000) {
        return $statusId - 4000000;
    }
    $ver = (int) ($p['ver'] ?? 1);
    if ($ver === 2) {
        return (int) $p['db_id'];
    }
    return ap_masto_disambiguate_mod_id(
        'direct_messages',
        (int) $p['db_id'],
        (int) ($p['ms'] ?? 0),
        'created_at',
        true
    );
}

function ap_masto_status_from_dm(array $row): array
{
    $dmId = (int) ($row['id'] ?? 0);
    $peer = (string) ($row['peer_actor_id'] ?? '');
    $direction = (string) ($row['direction'] ?? 'in');
    $ownerActor = rtrim((string) ($row['owner_actor_id'] ?? ''), '/');
    if ($ownerActor === '') {
        $ownerActor = ap_masto_session_actor_id();
    }
    $selfAcct = ap_masto_account_for_local_url($ownerActor);
    $account = $direction === 'out' ? $selfAcct : ap_masto_remote_account($peer);
    $raw = (string) ($row['content'] ?? '');
    $objectId = (string) ($row['object_id'] ?? '');
    $media = [];
    $warn = function_exists('ap_dm_warning_from_row')
        ? ap_dm_warning_from_row($row)
        : ['spoiler_text' => '', 'sensitive' => false];
    if (function_exists('ap_dm_masto_media_list')) {
        $i = 0;
        $baseId = ap_masto_dm_status_id($dmId, isset($row['created_at']) ? (string) $row['created_at'] : null);
        foreach (ap_dm_masto_media_list($row) as $att) {
            $i++;
            $att['id'] = $baseId . $i;
            $media[] = $att;
        }
    }
    $extraActors = [];
    if ($peer !== '') {
        $extraActors[] = $peer;
    }
    $extraActors[] = $ownerActor;

    // Bridgy digests + Mastodon HTML: keep safe <a href> (Ice Cubes renders content HTML)
    $actionHtml = '';
    if (!empty($row['attachments_json']) && function_exists('ap_dm_action_links_html')) {
        $atts = json_decode((string) $row['attachments_json'], true);
        if (is_array($atts) && !str_contains($raw, 'class="dm-actions"')) {
            $actionHtml = ap_dm_action_links_html($atts);
        }
    }
    $hasStoredHtml = $raw !== '' && (
        str_contains($raw, '<a ') || str_contains($raw, '<p>') || str_contains($raw, '<ul')
    );
    if ($hasStoredHtml && function_exists('ap_dm_sanitize_html')) {
        $html = ap_dm_sanitize_html($raw);
        if ($actionHtml !== '' && !str_contains($html, 'class="dm-actions"')) {
            $html = ap_dm_sanitize_html($html . "\n" . $actionHtml);
        }
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $pack = ap_masto_content_with_mentions($text, $extraActors);
        if ($html === '' || $html === '<p></p>') {
            $html = $text !== '' ? (string) ($pack['content'] ?? '<p></p>') : '<p></p>';
        }
    } else {
        $text = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $pack = ap_masto_content_with_mentions($text, $extraActors);
        $html = $text !== '' ? (string) ($pack['content'] ?? '<p></p>') : '<p></p>';
        if ($text !== '' && (trim(strip_tags($html)) === '' || $html === '<p></p>')) {
            $html = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>';
        }
        if ($actionHtml !== '') {
            $html = function_exists('ap_dm_sanitize_html')
                ? ap_dm_sanitize_html($html . "\n" . $actionHtml)
                : ($html . "\n" . $actionHtml);
        }
    }
    // Ice Cubes renders status content as HTML — autolink any bare URLs
    if (function_exists('ap_dm_linkify_html')) {
        $html = ap_dm_linkify_html($html);
    }
    if (function_exists('ap_dm_sanitize_html')) {
        $html = ap_dm_sanitize_html($html);
    }
    $mentions = array_values($pack['mentions'] ?? []);
    if ($mentions === []) {
        if ($direction === 'out' && $peer !== '') {
            $ra = ap_masto_remote_account($peer);
            $mentions[] = [
                'id' => $ra['id'],
                'username' => $ra['username'],
                'url' => $ra['url'],
                'acct' => $ra['acct'],
            ];
        } elseif ($direction === 'in') {
            $mentions[] = [
                'id' => (string) ($selfAcct['id'] ?? ap_masto_session_account_id()),
                'username' => (string) ($selfAcct['username'] ?? ''),
                'url' => (string) ($selfAcct['url'] ?? $ownerActor),
                'acct' => (string) ($selfAcct['acct'] ?? ''),
            ];
        }
    }
    $status = [
        'id' => ap_masto_dm_status_id($dmId, isset($row['created_at']) ? (string) $row['created_at'] : null),
        'created_at' => ap_masto_format_time(isset($row['created_at']) ? (string) $row['created_at'] : null),
        'in_reply_to_id' => null,
        'in_reply_to_account_id' => null,
        'sensitive' => !empty($warn['sensitive']),
        'spoiler_text' => (string) ($warn['spoiler_text'] ?? ''),
        'visibility' => 'direct',
        'language' => 'en',
        'uri' => $objectId !== '' ? $objectId : ($ownerActor . '/notes/dm-' . $dmId),
        'url' => $objectId !== '' ? $objectId : null,
        'replies_count' => 0,
        'reblogs_count' => 0,
        'favourites_count' => 0,
        'edited_at' => null,
        'favourited' => false,
        'reblogged' => false,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => false,
        'content' => $html,
        'reblog' => null,
        'application' => null,
        'account' => $account,
        'media_attachments' => $media,
        'mentions' => $mentions,
        'tags' => $pack['tags'] ?? [],
        'emojis' => [],
        'card' => null,
        'poll' => null,
    ];
    return ap_masto_apply_interaction_flags($status);
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_conversations_list(int $limit = 40): array
{
    $out = [];
    foreach (ap_dm_conversations($limit) as $c) {
        // Message requests stay on the VAAK DM screen until accepted.
        if (($c['gate'] ?? 'open') !== 'open') {
            continue;
        }
        $peer = $c['peer_actor_id'];
        $last = $c['last'];
        $out[] = [
            'id' => ap_dm_conversation_id($peer),
            'unread' => ((int) $c['unread']) > 0,
            'accounts' => [ap_masto_remote_account($peer)],
            'last_status' => ap_masto_status_from_dm($last),
        ];
    }
    return $out;
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_direct_timeline(int $limit = 40, ?string $maxId = null): array
{
    $limit = max(1, min(80, $limit));
    $rows = ap_dm_list_recent($limit * 2, null, true);
    $out = [];
    foreach ($rows as $row) {
        $sid = (int) ap_masto_dm_status_id((int) $row['id'], isset($row['created_at']) ? (string) $row['created_at'] : null);
        if ($maxId !== null && $maxId !== '' && $sid >= (int) $maxId) {
            continue;
        }
        $out[] = ap_masto_status_from_dm($row);
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Accounts that follow us / we follow (Ice Cubes profile Followers / Following tabs).
 *
 * @param 'followers'|'following' $which
 * @return list<array<string,mixed>>
 */
function ap_masto_account_follow_list(string $which, int $limit = 40, ?string $ownerActorId = null): array
{
    $limit = max(1, min(80, $limit));
    $owner = rtrim((string) ($ownerActorId ?? ''), '/');
    if ($owner === '') {
        $owner = rtrim(function_exists('ap_local_actor_id') ? ap_local_actor_id() : 'https://mkultra.monster/users/cmdr_nova', '/');
    }
    $rows = $which === 'followers' ? ap_followers_list($owner) : ap_following_list($owner);
    $out = [];
    $seenAccountIds = [];
    foreach ($rows as $row) {
        $actorId = (string) ($row['actor_id'] ?? '');
        if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
            continue;
        }
        // Skip self if somehow present
        if (rtrim($actorId, '/') === $owner) {
            continue;
        }
        $acct = ap_masto_remote_account($actorId);
        $aid = (string) ($acct['id'] ?? '');
        if ($aid !== '' && isset($seenAccountIds[$aid])) {
            continue;
        }
        if ($aid !== '') {
            $seenAccountIds[$aid] = true;
        }
        $out[] = $acct;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Mastodon-compatible search over local federation data + optional WebFinger resolve.
 *
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,hashtags:list<array<string,mixed>>}
 */
/**
 * Keep only accounts we currently follow (Mastodon search ?following=true).
 *
 * @param list<array<string,mixed>> $accounts
 * @return list<array<string,mixed>>
 */
function ap_masto_filter_accounts_following(array $accounts): array
{
    $out = [];
    foreach ($accounts as $a) {
        if (!is_array($a)) {
            continue;
        }
        $id = (string) ($a['id'] ?? '');
        $selfId = function_exists('ap_masto_session_account_id') ? ap_masto_session_account_id() : '1';
        if ($id === '' || $id === $selfId) {
            continue;
        }
        $rel = ap_masto_relationship_for_account_id($id);
        if (!empty($rel['following'])) {
            $out[] = $a;
        }
    }
    return $out;
}

/**
 * Mastodon API search (/api/v2/search, /api/v1/search).
 *
 * Shaped like Mastodon's SearchService: a pasted URL resolves to that one
 * account or post (never a text search), @user@host resolves the handle,
 * everything else reads what is already stored. $offset pages each section
 * after mutes/blocks are applied, so Ice Cubes' "load more" (offset = rows
 * it already shows) gets the next rows instead of page one again.
 *
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,hashtags:list<array<string,mixed>>}
 */
function ap_masto_search(string $q, ?string $type = null, bool $resolve = false, int $limit = 20, int $offset = 0): array
{
    $q = trim(ap_fix_utf8($q));
    // Bound attacker-controlled query size (DoS / pathological LIKE)
    if (mb_strlen($q) > 200) {
        $q = mb_substr($q, 0, 200);
    }
    $limit = max(1, min(40, $limit));
    $offset = max(0, min(ap_masto_search_max_offset(), $offset));
    $type = $type !== null && $type !== '' ? strtolower(trim($type)) : null;
    if ($type !== null && !in_array($type, ['accounts', 'hashtags', 'statuses'], true)) {
        $type = null;
    }
    $owner = (int) ap_db_masto_owner_user_id();
    $empty = ['accounts' => [], 'statuses' => [], 'hashtags' => []];
    if ($q === '') {
        return $empty;
    }
    if (ap_masto_search_url_query($q)) {
        return ap_masto_search_page(ap_masto_search_url($q, $type, $resolve), $owner, $limit, $offset);
    }
    // Rows needed before filtering: everything up to the end of this page.
    // A few spare rows cover ones the mute/block filter drops.
    $gather = min(ap_masto_search_max_offset() + 40, $offset + $limit + 10);
    $searchCacheKey = 'vaak:search:' . hash('sha256', (string) json_encode([
        'owner' => $owner, 'q' => mb_strtolower($q), 'type' => $type, 'resolve' => $resolve, 'limit' => $gather,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $parts = ap_masto_search_query_parts($q);
    $cachedSearch = ap_redis_json_get($searchCacheKey);
    if (is_array($cachedSearch)
        && isset($cachedSearch['accounts'], $cachedSearch['statuses'], $cachedSearch['hashtags'])) {
        if (($type === null || $type === 'hashtags') && !($type === null && !empty($parts['is_host']))) {
            $cachedSearch['hashtags'] = ap_masto_search_hashtags($q, $gather);
        }
        return ap_masto_search_page($cachedSearch, $owner, $limit, $offset);
    }
    $wantAccounts = $type === null || $type === 'accounts';
    $wantTags = $type === null || $type === 'hashtags';
    $wantStatuses = $type === null || $type === 'statuses';
    // Instance-name queries (misskey.io / @misskey.io) → accounts on that host.
    // Skip expensive tag scans / keyword status search unless explicitly requested.
    if (!empty($parts['is_host']) && $type === null) {
        $wantTags = false;
        $wantStatuses = false;
    }

    $accounts = $wantAccounts ? ap_masto_search_accounts($q, $resolve, $gather) : [];
    $hashtags = $wantTags ? ap_masto_search_hashtags($q, $gather) : [];
    $statuses = $wantStatuses ? ap_masto_search_statuses($q, $gather) : [];
    // Flatten boost wrappers + fix ids/meta so Ice Cubes SearchResults (All) decodes
    $statuses = ap_masto_search_sanitize_statuses($statuses);
    $accounts = ap_masto_search_sanitize_accounts($accounts);

    $result = [
        'accounts' => $accounts,
        'statuses' => $statuses,
        'hashtags' => $hashtags,
    ];
    // A section cut short by the time budget is not cached: the next
    // keystroke or retry gets a fresh, complete try.
    if (!ap_masto_search_budget_spent()) {
        $searchTtl = function_exists('ap_redis_search_ttl') ? ap_redis_search_ttl() : 45;
        ap_redis_json_set($searchCacheKey, $result, $searchTtl);
    }
    return ap_masto_search_page($result, $owner, $limit, $offset);
}

/** Deepest offset served. Mastodon caps paging the same way; 6 pages of 20. */
function ap_masto_search_max_offset(): int
{
    return 100;
}

/**
 * Mutes/blocks/consent filter, then one page. Filtering comes first so the
 * offset Ice Cubes sends (rows it already shows) lines up with these rows.
 *
 * @param array<string,mixed> $bundle
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,hashtags:list<array<string,mixed>>}
 */
function ap_masto_search_page(array $bundle, int $owner, int $limit, int $offset): array
{
    $bundle = ap_search_filter_bundle($bundle, $owner, $offset + $limit);
    $out = [];
    foreach (['accounts', 'statuses', 'hashtags'] as $section) {
        $rows = is_array($bundle[$section] ?? null) ? array_values($bundle[$section]) : [];
        $out[$section] = array_slice($rows, $offset, $limit);
    }
    // Mastodon has four visibilities. Ice Cubes refuses the whole reply when
    // one post says "local", so local-only posts read as unlisted here.
    foreach ($out['statuses'] as $i => $status) {
        if (is_array($status)) {
            $out['statuses'][$i]['visibility'] = ap_masto_api_visibility($status['visibility'] ?? 'public');
        }
    }
    return $out;
}

/**
 * Time budget for one Mastodon API search. Optional sources (fuzzy scans,
 * Bluesky handle lookups) are skipped once it is spent, the way Mastodon
 * gives every search a hard limit instead of letting it hang the client.
 * Ice Cubes drops the request on every keystroke, so a slow answer is never
 * seen at all. Web Search sets no budget and keeps its old behaviour.
 */
function ap_masto_search_budget_start(float $seconds): void
{
    $GLOBALS['vaak_masto_search_deadline'] = microtime(true) + max(0.1, $seconds);
    $GLOBALS['vaak_masto_search_budget_spent'] = false;
}

function ap_masto_search_budget_end(): void
{
    unset($GLOBALS['vaak_masto_search_deadline'], $GLOBALS['vaak_masto_search_budget_spent']);
}

/**
 * Run one Mastodon API search under its hard limits: the budget above for
 * optional sources (VAAK_MASTO_SEARCH_BUDGET_SECS, default 4) and a 2 s
 * ceiling per SQL query, restored to the usual 30 s afterwards. A query that
 * hits the ceiling throws inside its own try block, so only that source is
 * left out.
 */
function ap_masto_search_limited(callable $search): mixed
{
    $budget = (float) (getenv('VAAK_MASTO_SEARCH_BUDGET_SECS') ?: 4);
    ap_masto_search_budget_start($budget);
    $pgsql = false;
    try {
        $pgsql = ap_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        if ($pgsql) {
            ap_db()->exec("SET statement_timeout = '2s'");
        }
        return $search();
    } finally {
        if ($pgsql) {
            ap_db()->exec("SET statement_timeout = '30s'");
        }
        ap_masto_search_budget_end();
    }
}

/** True inside a Mastodon API search (a budget is running). */
function ap_masto_search_api_mode(): bool
{
    return isset($GLOBALS['vaak_masto_search_deadline']);
}

/** Seconds left; INF when no budget runs. */
function ap_masto_search_budget_left(): float
{
    $deadline = $GLOBALS['vaak_masto_search_deadline'] ?? null;
    return is_float($deadline) ? $deadline - microtime(true) : INF;
}

/**
 * Whether an optional step may start: it needs at least $needs seconds.
 * A refusal marks the search as cut short (not cached).
 */
function ap_masto_search_budget_allows(float $needs = 0.0): bool
{
    if (ap_masto_search_budget_left() > $needs) {
        return true;
    }
    $GLOBALS['vaak_masto_search_budget_spent'] = true;
    return false;
}

function ap_masto_search_budget_spent(): bool
{
    return !empty($GLOBALS['vaak_masto_search_budget_spent']);
}

/**
 * A pasted link with a path (a profile or a post). Bare instance URLs such
 * as https://misskey.io/ stay instance browses.
 */
function ap_masto_search_url_query(string $q): bool
{
    if (!preg_match('#^https?://[^\s/]+(/\S*)?$#i', $q)) {
        return false;
    }
    $path = (string) (parse_url($q, PHP_URL_PATH) ?? '');
    return trim($path, '/') !== '';
}

/**
 * Mastodon ResolveURLService for search: a link becomes that one post or
 * that one account, never a text match. Ice Cubes asks this way when a post
 * links to another post (quote embeds, type=statuses) and when a profile or
 * post link is tapped. Network fetches happen only with resolve=true.
 *
 * @return array{accounts:list<array<string,mixed>>,statuses:list<array<string,mixed>>,hashtags:list<array<string,mixed>>}
 */
function ap_masto_search_url(string $url, ?string $type, bool $resolve): array
{
    $out = ['accounts' => [], 'statuses' => [], 'hashtags' => []];
    $url = trim($url);
    if (str_starts_with(strtolower($url), 'http://')) {
        $url = 'https://' . substr($url, 7);
    }
    $isStatus = ap_masto_url_looks_like_status($url);
    if ($isStatus && ($type === null || $type === 'statuses')) {
        $status = ap_masto_search_status_for_url($url, $resolve);
        if (is_array($status)) {
            $out['statuses'] = ap_masto_search_sanitize_statuses([$status]);
        }
        return $out;
    }
    if (!$isStatus && ($type === null || $type === 'accounts')) {
        $actorId = ap_masto_search_actor_for_url($url, $resolve);
        if (is_string($actorId) && $actorId !== '') {
            try {
                $out['accounts'] = ap_masto_search_sanitize_accounts([ap_masto_remote_account($actorId)]);
            } catch (Throwable $e) {
                // No account entity: no hit.
            }
        }
    }
    return $out;
}

/** A stored post (local note, event or mention) as a Mastodon status. */
function ap_masto_search_stored_status(string $objectUrl): ?array
{
    $objectUrl = rtrim(ap_masto_mention_target_object_id(trim($objectUrl)), '/');
    if ($objectUrl === '' || !str_starts_with($objectUrl, 'https://')) {
        return null;
    }
    try {
        $local = function_exists('ap_masto_status_by_note_id') ? ap_masto_status_by_note_id($objectUrl) : null;
        if (is_array($local)) {
            return ap_masto_status_from_row($local);
        }
        $event = function_exists('ap_event_by_object_id') ? ap_event_by_object_id($objectUrl) : null;
        if (is_array($event)) {
            if (($event['action_taken'] ?? '') === 'deleted'
                || in_array((string) ($event['type'] ?? ''), ['Delete', 'Tombstone'], true)) {
                return null;
            }
            $status = ap_masto_status_from_event($event);
            return is_array($status) ? $status : null;
        }
        $st = ap_db()->prepare(
            'SELECT * FROM mentions WHERE (object_id = ? OR object_id = ?) AND owner_user_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$objectUrl, $objectUrl . '/', (int) ap_db_masto_owner_user_id()]);
        $mention = $st->fetch();
        if (is_array($mention)) {
            return ap_masto_status_from_mention($mention);
        }
    } catch (Throwable $e) {
        // Not stored in a readable form.
    }
    return null;
}

/**
 * Status for a post link. Stored copies first, including the Mastodon
 * /users/x/statuses/N form of a https://host/@x/N web link, so a post we
 * already have needs no fetch. Then, with resolve, the AS2 fetch that the
 * web Search uses for pasted links.
 */
function ap_masto_search_status_for_url(string $url, bool $resolve): ?array
{
    $candidates = [$url];
    if (preg_match('#^(https://[^/]+)/@([A-Za-z0-9_.\-]+)/(\d+)/?$#', $url, $m)) {
        $candidates[] = $m[1] . '/users/' . $m[2] . '/statuses/' . $m[3];
    }
    foreach ($candidates as $candidate) {
        $status = ap_masto_search_stored_status($candidate);
        if (is_array($status)) {
            return $status;
        }
    }
    if (!$resolve || !ap_masto_search_budget_allows(1.0)) {
        return null;
    }
    if (!function_exists('ap_fetch_as2_object')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    try {
        $resolved = ap_masto_resolve_pasted_status_url($url);
    } catch (Throwable $e) {
        return null;
    }
    return is_string($resolved) && $resolved !== '' ? ap_masto_search_stored_status($resolved) : null;
}

/**
 * Actor id for a profile link: our own people, then a stored remote actor,
 * then (resolve) WebFinger for /@user links or the actor document.
 */
function ap_masto_search_actor_for_url(string $url, bool $resolve): ?string
{
    $url = rtrim($url, '/');
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
    if ($host === '' || !str_starts_with($url, 'https://')) {
        return null;
    }
    $ourHosts = ['mkultra.monster', 'www.mkultra.monster', 'vaak.monster', 'www.vaak.monster'];
    if (in_array($host, $ourHosts, true)
        && preg_match('#^/(?:vaak/)?(?:@|users/|ap/users/)([A-Za-z0-9_]+)$#', $path, $lm)) {
        $row = function_exists('ap_local_user_by_username') ? ap_local_user_by_username(strtolower($lm[1])) : null;
        return is_array($row) ? rtrim((string) ($row['actor_id'] ?? ''), '/') ?: null : null;
    }
    // Bluesky profile links: the same handle lookup the accounts search does.
    if (($host === 'bsky.app' || $host === 'www.bsky.app')
        && preg_match('#^/profile/([A-Za-z0-9.:\-]+)$#', $path, $bm)) {
        foreach (ap_masto_search_accounts($bm[1], $resolve, 1) as $acct) {
            $hit = rtrim((string) ($acct['url'] ?? ''), '/');
            if (str_starts_with($hit, 'https://bsky.app/profile/')) {
                return $hit;
            }
        }
        return null;
    }
    try {
        $st = ap_db()->prepare('SELECT actor_id FROM remote_actors WHERE actor_id = ? OR actor_id = ? LIMIT 1');
        $st->execute([$url, $url . '/']);
        $known = $st->fetchColumn();
        if (is_string($known) && $known !== '') {
            return rtrim($known, '/');
        }
    } catch (Throwable $e) {
        // fall through
    }
    $handle = null;
    if (preg_match('#^/@([A-Za-z0-9_.\-]+)$#', $path, $hm)) {
        $handle = $hm[1] . '@' . $host;
    }
    if ($handle !== null && function_exists('ap_remote_actor_id_by_acct')) {
        $stored = ap_remote_actor_id_by_acct(explode('@', $handle)[0], $host);
        if (is_string($stored) && $stored !== '') {
            return rtrim($stored, '/');
        }
    }
    if (!$resolve || !ap_masto_search_budget_allows(1.0)) {
        return null;
    }
    if (!function_exists('ap_resolve_actor_ref') || !function_exists('ap_fetch_actor_doc')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    try {
        if ($handle !== null) {
            $resolved = ap_resolve_actor_ref('@' . $handle);
            return is_string($resolved) && $resolved !== ''
                ? ap_masto_search_remember_actor($resolved, $handle)
                : null;
        }
        // Other profile paths (/users/x, /u/x, /profile/x): the link is the
        // actor id on most servers. ap_fetch_actor_doc keeps the SSRF guards.
        return ap_masto_search_remember_actor($url, null);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Fetch and store an actor document unless a fresh copy is stored, as the
 * @user@host resolve does. Returns the canonical actor id, or null when the
 * document cannot be read.
 */
function ap_masto_search_remember_actor(string $actorId, ?string $handle): ?string
{
    $actorId = rtrim($actorId, '/');
    $fresh = function_exists('ap_remote_actor_profile_fresh_for_resolve')
        && ap_remote_actor_profile_fresh_for_resolve($actorId);
    if ($fresh) {
        if ($handle !== null && function_exists('ap_remote_actor_acct_put')) {
            // Keep acct map warm even when we skipped the network fetch.
            ap_remote_actor_acct_put($handle, $actorId);
        }
        return $actorId;
    }
    if (!function_exists('ap_fetch_actor_doc')) {
        return $handle !== null ? $actorId : null;
    }
    $doc = ap_fetch_actor_doc($actorId);
    if (!is_array($doc)) {
        // WebFinger already vouched for a handle; a bare link did not.
        return $handle !== null ? $actorId : null;
    }
    $canon = function_exists('ap_as_id') ? ap_as_id($doc['id'] ?? null) : null;
    $resolved = is_string($canon) && $canon !== '' ? rtrim($canon, '/') : $actorId;
    if (function_exists('ap_remote_actor_upsert')) {
        $uname = isset($doc['preferredUsername']) && is_string($doc['preferredUsername'])
            ? $doc['preferredUsername'] : null;
        $dname = isset($doc['name']) && is_string($doc['name']) ? $doc['name'] : $uname;
        $host = parse_url($resolved, PHP_URL_HOST);
        $icon = null;
        if (is_array($doc['icon'] ?? null) && is_string($doc['icon']['url'] ?? null)) {
            $icon = $doc['icon']['url'];
        } elseif (is_string($doc['icon'] ?? null)) {
            $icon = $doc['icon'];
        }
        $image = null;
        if (is_array($doc['image'] ?? null) && is_string($doc['image']['url'] ?? null)) {
            $image = $doc['image']['url'];
        }
        $summaryHtml = null;
        if (!empty($doc['summary']) && is_string($doc['summary'])) {
            $summaryHtml = trim($doc['summary']) ?: null;
        }
        $profileJson = (!empty($doc['attachment']) && is_array($doc['attachment']))
            ? $doc['attachment']
            : null;
        ap_remote_actor_upsert($resolved, [
            'username' => $uname,
            'display_name' => $dname,
            'host' => is_string($host) ? $host : null,
            'summary' => $summaryHtml,
            'profile_json' => $profileJson,
            'icon_source_url' => $icon,
            'image_source_url' => $image,
        ]);
        // The name's custom emoji ride on the same document.
        if (function_exists('ap_remote_emoji_ingest_actor_doc')) {
            ap_remote_emoji_ingest_actor_doc($resolved, $doc);
        }
    }
    return $resolved;
}

/**
 * Fill the Account fields Ice Cubes decodes without a fallback (avatar,
 * header, note, fields, emojis, locked, bot, created_at). One null in any
 * account, including a post's author, fails the whole search reply.
 *
 * @param array<string,mixed> $a
 * @return array<string,mixed>
 */
function ap_masto_search_fill_account(array $a): array
{
    foreach (['avatar', 'header', 'avatar_static', 'header_static'] as $k) {
        $u = (string) ($a[$k] ?? '');
        $broken = function_exists('ap_account_media_is_broken_local') && ap_account_media_is_broken_local($u);
        if ($u === '' || !str_starts_with($u, 'https://') || $broken) {
            $a[$k] = 'https://mkultra.monster/img/avatar/default.jpg';
        }
    }
    if (!is_string($a['note'] ?? null)) {
        $a['note'] = '';
    }
    if (!is_array($a['fields'] ?? null)) {
        $a['fields'] = [];
    }
    if (!is_array($a['emojis'] ?? null)) {
        $a['emojis'] = [];
    }
    foreach (['bot', 'locked'] as $k) {
        $a[$k] = (bool) ($a[$k] ?? false);
    }
    if (empty($a['created_at']) || !is_string($a['created_at'])) {
        $a['created_at'] = '2020-01-01T00:00:00.000Z';
    }
    foreach (['username', 'acct', 'display_name'] as $k) {
        if (isset($a[$k]) && !is_string($a[$k])) {
            $a[$k] = (string) $a[$k];
        }
    }
    return $a;
}

/**
 * @param list<array<string,mixed>> $accounts
 * @return list<array<string,mixed>>
 */
function ap_masto_search_sanitize_accounts(array $accounts): array
{
    $out = [];
    $seenIds = [];
    foreach ($accounts as $a) {
        if (!is_array($a)) {
            continue;
        }
        $a = ap_masto_search_fill_account($a);
        // Drop keys Ice Cubes Account doesn't model (harmless, but keep payload lean)
        unset($a['group'], $a['uri'], $a['noindex'], $a['roles'], $a['indexable']);
        if (empty($a['id']) || empty($a['username']) || empty($a['acct'])) {
            continue;
        }
        // Hide numeric Threads-style usernames (and any all-digit handle) from search UX
        $username = (string) $a['username'];
        if (preg_match('/^\d+$/', $username)) {
            continue;
        }
        $id = (string) $a['id'];
        if (isset($seenIds[$id])) {
            continue;
        }
        $seenIds[$id] = true;
        $out[] = $a;
    }
    return $out;
}

/**
 * Make status search hits Ice Cubes–safe:
 * - Flatten Announce wrappers to the inner post (search matched the text, not the boost shell)
 * - Unique ids, null media meta, drop nested reblog on inners
 *
 * @param list<array<string,mixed>> $statuses
 * @return list<array<string,mixed>>
 */
function ap_masto_search_sanitize_statuses(array $statuses): array
{
    $out = [];
    $seenIds = [];
    $seenUris = [];
    foreach ($statuses as $st) {
        if (!is_array($st)) {
            continue;
        }
        // Prefer the post that actually contains the matched text
        if (!empty($st['reblog']) && is_array($st['reblog'])) {
            $st = $st['reblog'];
        }
        // Inners must not carry a nested reblog key (ReblogStatus has no reblog field)
        unset($st['reblog']);
        $st['reblog'] = null;

        $id = (string) ($st['id'] ?? '');
        if ($id === '' || isset($seenIds[$id])) {
            continue;
        }

        // Canonical object URL — Create + Announce of the same Note share this.
        // Strip #announce-… / interaction fragments so both collapse to one hit.
        $uri = (string) ($st['uri'] ?? $st['url'] ?? '');
        $uri = rtrim($uri, '/');
        if ($uri !== '' && str_contains($uri, '#')) {
            $uri = rtrim((string) (preg_replace('/#.*$/', '', $uri) ?? $uri), '/');
            $st['uri'] = $uri;
            if (!empty($st['url']) && str_contains((string) $st['url'], '#')) {
                $st['url'] = $uri;
            }
        }
        if ($uri !== '' && isset($seenUris[$uri])) {
            continue;
        }

        $seenIds[$id] = true;
        if ($uri !== '') {
            $seenUris[$uri] = true;
        }

        // Media meta: null not {} — some clients type-mismatch empty objects oddly
        if (!empty($st['media_attachments']) && is_array($st['media_attachments'])) {
            foreach ($st['media_attachments'] as $i => $m) {
                if (!is_array($m)) {
                    continue;
                }
                $st['media_attachments'][$i]['meta'] = null;
            }
        }

        if (!array_key_exists('quotes_count', $st)) {
            $st['quotes_count'] = 0;
        }
        if (!isset($st['account']) || !is_array($st['account'])) {
            continue;
        }
        // Required Ice Cubes Account fields (thin event/Bluesky authors had
        // header/created_at/locked/bot null, which failed the whole reply).
        $st['account'] = ap_masto_search_fill_account($st['account']);
        if (is_array($st['quote']['quoted_status']['account'] ?? null)) {
            $st['quote']['quoted_status']['account'] = ap_masto_search_fill_account($st['quote']['quoted_status']['account']);
        }
        if (!is_array($st['tags'] ?? null)) {
            $st['tags'] = [];
        }
        if (!is_array($st['mentions'] ?? null)) {
            $st['mentions'] = [];
        }
        if (!is_array($st['emojis'] ?? null)) {
            $st['emojis'] = [];
        }
        if (!is_array($st['media_attachments'] ?? null)) {
            $st['media_attachments'] = [];
        }

        $out[] = $st;
        if (count($out) >= 40) {
            break;
        }
    }
    return $out;
}

/**
 * Normalize a search query for account/host matching.
 * Mastodon-style "@misskey.io" / "misskey.io" should hit host, not keep the leading @.
 *
 * @return array{raw:string,lower:string,host:?string,is_host:bool,handle:?string}
 */
function ap_masto_search_query_parts(string $q): array
{
    $q = trim(ap_fix_utf8($q));
    if (mb_strlen($q) > 200) {
        $q = mb_substr($q, 0, 200);
    }
    $raw = $q;
    $lower = mb_strtolower($q);
    $host = null;
    $isHost = false;
    $handle = null;

    // Full @user@host
    if (preg_match('/^@?([A-Za-z0-9_.\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})$/', $q, $m)) {
        $handle = $m[1];
        $hostPart = explode('@', $handle, 2)[1] ?? '';
        $host = $hostPart !== '' ? mb_strtolower($hostPart) : null;
        // Prefer bare user@host for LIKE matching (strip leading @)
        $raw = $handle;
        $lower = mb_strtolower($handle);
    } else {
        // Domain-only: misskey.io, @misskey.io, https://misskey.io/...
        $candidate = $q;
        if (preg_match('#^https?://([^/]+)#i', $candidate, $m)) {
            $candidate = $m[1];
        }
        $candidate = ltrim($candidate, '@');
        $candidate = preg_replace('#^www\.#i', '', $candidate) ?? $candidate;
        if (preg_match('/^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $candidate)
            && !str_contains($candidate, '@')
            && substr_count($candidate, '.') >= 1
        ) {
            $host = mb_strtolower($candidate);
            $isHost = true;
            // Prefer searching without the leading @ so LIKE host matches work
            $lower = $host;
            $raw = $host;
        }
    }

    return [
        'raw' => $raw,
        'lower' => $lower,
        'host' => $host,
        'is_host' => $isHost,
        'handle' => $handle,
    ];
}

/** @return list<array<string,mixed>> */
function ap_masto_search_accounts(string $q, bool $resolve, int $limit): array
{
    $escapeSql = ap_masto_search_like_escape_sql();
    if (trim($q) === '') {
        return [];
    }
    $parts = ap_masto_search_query_parts($q);
    $q = $parts['raw'];
    $qLower = $parts['lower'];
    $seen = [];
    $out = [];
    $remoteRefs = [];

    $addActor = static function (string $actorId, ?array $sourceWitness = null) use (&$seen, &$out, &$remoteRefs, $limit): void {
        $actorId = rtrim(trim($actorId), '/');
        if ($actorId === '' || isset($seen['u:' . $actorId]) || count($out) >= $limit) {
            return;
        }
        if (!str_starts_with($actorId, 'https://')) {
            return;
        }
        // Never return non-https or javascript: etc. — already gated above
        $seen['u:' . $actorId] = true;
        if (!empty($GLOBALS['vaak_search_collect_account_sources']) && is_array($sourceWitness)) $GLOBALS['vaak_search_selected_actor_witnesses'][$actorId] ??= $sourceWitness;
        if (preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', rtrim($actorId, '/'), $lm)) {
            try {
                $st = ap_db()->prepare(
                    'SELECT * FROM ap_users WHERE lower(actor_key) = ? AND disabled_at IS NULL LIMIT 1'
                );
                $st->execute([strtolower($lm[1])]);
                $urow = $st->fetch();
                if (is_array($urow) && function_exists('ap_masto_account_from_user')) {
                    $acct = ap_masto_account_from_user($urow);
                    $aid = (string) ($acct['id'] ?? '');
                    if ($aid !== '' && isset($seen['id:' . $aid])) {
                        return;
                    }
                    if ($aid !== '') {
                        $seen['id:' . $aid] = true;
                    }
                    $out[] = $acct;
                    return;
                }
            } catch (Throwable $e) {
                // fall through to remote/local fallback
            }
            if (strtolower($lm[1]) === 'cmdr_nova') {
                $seen['id:1'] = true;
                $out[] = ap_masto_account_from_user([
                    'id' => 1,
                    'actor_key' => 'cmdr_nova',
                    'username' => 'cmdr_nova',
                    'actor_id' => 'https://mkultra.monster/users/cmdr_nova',
                ]);
                return;
            }
        }
        // Defer remote account serialization until all bounded search sources
        // have been collected, allowing one actor-cache prefetch for the page.
        $remoteRefs[] = $actorId;
    };
    $flushRemote = static function () use (&$remoteRefs, &$seen, &$out, $limit): void {
        if ($remoteRefs === [] || count($out) >= $limit) {
            return;
        }
        $remoteRefs = array_values(array_unique($remoteRefs));
        if (function_exists('ap_remote_actors_prefetch')) {
            ap_remote_actors_prefetch(array_slice($remoteRefs, 0, max($limit * 3, 60)));
        }
        foreach ($remoteRefs as $actorId) {
            if (count($out) >= $limit) {
                break;
            }
            // Under the API budget, answer with the accounts built so far.
            if ($out !== [] && !ap_masto_search_budget_allows()) {
                break;
            }
            try {
                $acct = ap_masto_remote_account($actorId);
            } catch (Throwable $e) {
                continue;
            }
            $aid = (string) ($acct['id'] ?? '');
            // Same person under /users/name and /ap/users/snowflake → one search hit
            if ($aid !== '' && isset($seen['id:' . $aid])) {
                continue;
            }
            if ($aid !== '') {
                $seen['id:' . $aid] = true;
            }
            if (!empty($GLOBALS['vaak_search_collect_account_sources'])) {
                $hash=hash('sha256',json_encode($acct,JSON_THROW_ON_ERROR));
                $GLOBALS['vaak_search_account_witnesses'][$hash] ??= ['provider'=>$actorId,'source'=>$GLOBALS['vaak_search_selected_actor_witnesses'][$actorId] ?? null];
            }
            $out[] = $acct;
        }
        $remoteRefs = [];
    };

    // Bluesky handle resolve (resolve checkbox): @dame.is / alice.bsky.social.
    // Must run before the host-only short-circuit — domain-like Bluesky handles
    // are classified as is_host by ap_masto_search_query_parts.
    if ($resolve) {
        $bskyHandleCand = '';
        if (is_string($parts['handle'] ?? null) && str_contains((string) $parts['handle'], '@')) {
            // Full @user@host is Fediverse — skip Bluesky here.
            $bskyHandleCand = '';
        } elseif (!empty($parts['is_host']) && is_string($parts['host'] ?? null)) {
            $bskyHandleCand = strtolower(ltrim((string) $parts['host'], '@'));
        } else {
            $cand = strtolower(ltrim(trim($q), '@'));
            if ($cand !== '' && !str_contains($cand, '@')
                && preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/', $cand)) {
                $bskyHandleCand = $cand;
            }
        }
        if ($bskyHandleCand !== '') {
            // Load Bluesky helpers before the feature gate (tab_enabled lives in ap-bsky.php).
            if ((!function_exists('ap_bsky_tab_enabled') || !function_exists('ap_bsky_get_profile'))
                && is_file(__DIR__ . '/ap-bsky.php')) {
                require_once __DIR__ . '/ap-bsky.php';
            }
        }
        // Bluesky lookups can wait up to 8 s each; under the API budget they
        // only start with time to spare.
        if ($bskyHandleCand !== '' && function_exists('ap_bsky_tab_enabled') && ap_bsky_tab_enabled()
            && ap_masto_search_budget_allows(2.0)) {
            $ownerForBsky = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
            if ($ownerForBsky < 1) {
                $ownerForBsky = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
            }
            $did = null;
            $profile = null;
            if (function_exists('ap_bsky_get_profile') && $ownerForBsky > 0) {
                $got = ap_bsky_get_profile($ownerForBsky, $bskyHandleCand);
                if (!empty($got['ok']) && is_array($got['profile'] ?? null)) {
                    $profile = $got['profile'];
                }
            }
            if ($profile === null && function_exists('ap_bsky_resolve_handle_did')) {
                $did = ap_bsky_resolve_handle_did($bskyHandleCand, $ownerForBsky);
                if (is_string($did) && $did !== '' && function_exists('ap_bsky_get_profile') && $ownerForBsky > 0) {
                    $got = ap_bsky_get_profile($ownerForBsky, $did);
                    if (!empty($got['ok']) && is_array($got['profile'] ?? null)) {
                        $profile = $got['profile'];
                    }
                }
            }
            // Public AppView fallback when no session owner (guest) or getProfile failed.
            if ($profile === null && function_exists('ap_bsky_xrpc') && defined('AP_BSKY_PUBLIC_API')) {
                $actorQ = is_string($did) && $did !== '' ? $did : $bskyHandleCand;
                $pub = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.actor.getProfile', 'GET', ['actor' => $actorQ], null, null, ap_masto_search_api_mode() ? 3 : 8);
                if (!empty($pub['ok']) && is_array($pub['json'] ?? null)) {
                    $profile = $pub['json'];
                }
            }
            if (is_array($profile)) {
                $did = trim((string) ($profile['did'] ?? $did ?? ''));
                $handleOut = strtolower(ltrim(trim((string) ($profile['handle'] ?? $bskyHandleCand)), '@'));
                if ($handleOut === '') {
                    $handleOut = $bskyHandleCand;
                }
                $profileUrl = 'https://bsky.app/profile/' . rawurlencode($handleOut !== '' ? $handleOut : $did);
                if (function_exists('ap_remote_actor_upsert')) {
                    ap_remote_actor_upsert($profileUrl, [
                        'username' => $handleOut !== '' ? $handleOut : $did,
                        'display_name' => trim((string) ($profile['displayName'] ?? '')) !== ''
                            ? (string) $profile['displayName']
                            : ($handleOut !== '' ? $handleOut : $did),
                        'host' => 'bsky.app',
                        'icon_source_url' => isset($profile['avatar']) && is_string($profile['avatar'])
                            ? $profile['avatar'] : null,
                    ]);
                }
                $addActor($profileUrl);
            }
        }
    }

    // Exact / handle resolve first when asked (Ice Cubes “add account”).
    // Only @user@host — never raw URLs/IPs (SSRF surface stays in ap_resolve_actor_ref + public-DNS checks).
    $handle = $parts['handle'] ?? ltrim($q, '@');
    if ($resolve && is_string($handle) && preg_match('/^[A-Za-z0-9_.\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $handle)) {
        if (!function_exists('ap_resolve_actor_ref')) {
            if (!defined('AP_INBOX_LIB_ONLY')) {
                define('AP_INBOX_LIB_ONLY', true);
            }
            require_once __DIR__ . '/ap-inbox.php';
        }
        if (function_exists('ap_resolve_actor_ref')) {
            $resolved = ap_resolve_actor_ref('@' . $handle);
            if (is_string($resolved) && $resolved !== '') {
                // Skip sync AS2 when flat/PG already has a fresh non-placeholder row
                // (acct Redis + PG resolve above already avoided a second WebFinger).
                $resolved = ap_masto_search_remember_actor($resolved, $handle) ?? $resolved;
                $addActor($resolved);
            }
        }
    }

    // Local accounts (all ap_users) — never hard-code only cmdr_nova as "you"
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id FROM ap_users
             WHERE disabled_at IS NULL
               AND (
                 lower(username) LIKE ? $escapeSql
                 OR lower(actor_key) LIKE ? $escapeSql
                 OR lower(actor_id) LIKE ? $escapeSql
               )
             ORDER BY id ASC LIMIT ?"
        );
        $localLike = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $qLower) . '%';
        $st->execute([$localLike, $localLike, $localLike, $limit]);
        foreach ($st->fetchAll() as $row) {
            $addActor((string) ($row['actor_id'] ?? ''));
        }
    } catch (Throwable $e) {
        // fall back below
    }
    if (str_contains('cmdr_nova', $qLower)
        || str_contains('mkultra.monster', $qLower)
        || str_contains('@cmdr_nova@mkultra.monster', $qLower)
        || str_contains('https://mkultra.monster/users/cmdr_nova', $qLower)
    ) {
        $addActor('https://mkultra.monster/users/cmdr_nova');
    }

    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $qLower) . '%';
    $hostExact = is_string($parts['host'] ?? null) ? (string) $parts['host'] : '';

    // Instance / host browse (Mastodon-style typing an instance name).
    // Prefer exact host match from remote_actors / following / followers / events.
    if ($hostExact !== '') {
        try {
            $st = ap_db()->prepare(
                "SELECT actor_id FROM remote_actors
                 WHERE lower(COALESCE(host,'')) = ?
                 ORDER BY updated_at DESC LIMIT ?"
            );
            $st->execute([$hostExact, $limit * 2]);
            foreach ($st->fetchAll() as $row) {
                $addActor((string) ($row['actor_id'] ?? ''));
            }
        } catch (Throwable $e) {
            // ignore
        }
        try {
            $st = ap_db()->prepare(
                "SELECT actor_id,owner_actor_id FROM following WHERE lower(COALESCE(host,'')) = ? LIMIT ?"
            );
            $st->execute([$hostExact, $limit * 2]);
            foreach ($st->fetchAll() as $row) {
                $addActor((string) ($row['actor_id'] ?? ''), ['table'=>'following','owner_actor_id'=>(string)($row['owner_actor_id'] ?? ''),'actor_id'=>(string)($row['actor_id'] ?? '')]);
            }
        } catch (Throwable $e) {
            // ignore
        }
        try {
            $st = ap_db()->prepare(
                "SELECT actor_id,owner_actor_id FROM followers WHERE lower(COALESCE(host,'')) = ? LIMIT ?"
            );
            $st->execute([$hostExact, $limit * 2]);
            foreach ($st->fetchAll() as $row) {
                $addActor((string) ($row['actor_id'] ?? ''), ['table'=>'followers','owner_actor_id'=>(string)($row['owner_actor_id'] ?? ''),'actor_id'=>(string)($row['actor_id'] ?? '')]);
            }
        } catch (Throwable $e) {
            // ignore
        }
        if (ap_masto_search_budget_allows()) try {
            $st = ap_db()->prepare(
                "SELECT actor_id FROM events
                 WHERE actor_id IS NOT NULL AND lower(COALESCE(host,'')) = ?
                 GROUP BY actor_id ORDER BY MAX(id) DESC LIMIT ?"
            );
            $st->execute([$hostExact, $limit * 3]);
            foreach ($st->fetchAll() as $row) {
                $sourceWitness=null;
            if (!empty($GLOBALS['vaak_search_collect_account_sources']) && !isset($seen['u:' . rtrim((string)($row['actor_id'] ?? ''),'/')])) {
                $w=ap_db()->prepare("SELECT id FROM events WHERE actor_id=? AND lower(COALESCE(host,''))=? ORDER BY id DESC LIMIT 1");
                $w->execute([(string)($row['actor_id'] ?? ''),$hostExact]);$id=$w->fetchColumn();
                if ($id!==false) $sourceWitness=['table'=>'events','id'=>(string)$id,'actor_id'=>(string)($row['actor_id'] ?? ''),'host'=>$hostExact];
            }
            $addActor((string) ($row['actor_id'] ?? ''),$sourceWitness);
            }
        } catch (Throwable $e) {
            // ignore
        }
        // Host-only queries: don't also run fuzzy username LIKE for "@misskey.io"
        // (that would match nothing useful and dilute results). Fall through only
        // when we still have room and this wasn't purely an instance browse.
        if (!empty($parts['is_host']) && count($out) > 0) {
            $flushRemote();
            return array_slice($out, 0, $limit);
        }
        if (!empty($parts['is_host'])) {
            $flushRemote();
            return array_slice($out, 0, $limit);
        }
    }

    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT actor_id FROM remote_actors
             WHERE lower(COALESCE(username,'')) LIKE ? $escapeSql
                OR lower(COALESCE(display_name,'')) LIKE ? $escapeSql
                OR lower(COALESCE(host,'')) LIKE ? $escapeSql
                OR lower(actor_id) LIKE ? $escapeSql
             ORDER BY updated_at DESC LIMIT ?"
        );
        $st->execute([$like, $like, $like, $like, $limit * 2]);
        foreach ($st->fetchAll() as $row) {
            $addActor((string) ($row['actor_id'] ?? ''));
        }
    } catch (Throwable $e) {
        // ignore
    }

    // followers has username; following is actor_id + host only
    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT actor_id,owner_actor_id FROM followers
             WHERE lower(COALESCE(username,'')) LIKE ? $escapeSql
                OR lower(COALESCE(host,'')) LIKE ? $escapeSql
                OR lower(actor_id) LIKE ? $escapeSql
             LIMIT ?"
        );
        $st->execute([$like, $like, $like, $limit * 2]);
        foreach ($st->fetchAll() as $row) {
            $addActor((string) ($row['actor_id'] ?? ''), ['table'=>'followers','owner_actor_id'=>(string)($row['owner_actor_id'] ?? ''),'actor_id'=>(string)($row['actor_id'] ?? '')]);
        }
    } catch (Throwable $e) {
        // ignore
    }
    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT actor_id,owner_actor_id FROM following
             WHERE lower(COALESCE(host,'')) LIKE ? $escapeSql
                OR lower(actor_id) LIKE ? $escapeSql
             LIMIT ?"
        );
        $st->execute([$like, $like, $limit * 2]);
        foreach ($st->fetchAll() as $row) {
            $addActor((string) ($row['actor_id'] ?? ''), ['table'=>'following','owner_actor_id'=>(string)($row['owner_actor_id'] ?? ''),'actor_id'=>(string)($row['actor_id'] ?? '')]);
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Actors seen in mentions / events. Mastodon's account search never
    // reads post text; this scan of every stored mention is web-only.
    if (!ap_masto_search_api_mode()) try {
        $st = ap_db()->prepare(
            "SELECT actor_id FROM mentions
             WHERE deleted_at IS NULL AND actor_id IS NOT NULL
               AND (lower(actor_id) LIKE ? $escapeSql OR lower(COALESCE(content,'')) LIKE ? $escapeSql)
             GROUP BY actor_id ORDER BY MAX(id) DESC LIMIT ?"
        );
        $st->execute([$like, $like, $limit * 2]);
        foreach ($st->fetchAll() as $row) {
            $sourceWitness=null;
            if (!empty($GLOBALS['vaak_search_collect_account_sources']) && !isset($seen['u:' . rtrim((string)($row['actor_id'] ?? ''),'/')])) {
                $w=ap_db()->prepare("SELECT id FROM mentions WHERE actor_id=? AND deleted_at IS NULL AND (lower(actor_id) LIKE ? $escapeSql OR lower(COALESCE(content,'')) LIKE ? $escapeSql) ORDER BY id DESC LIMIT 1");
                $w->execute([(string)($row['actor_id'] ?? ''),$like,$like]);$id=$w->fetchColumn();
                if ($id!==false) $sourceWitness=['table'=>'mentions','id'=>(string)$id,'actor_id'=>(string)($row['actor_id'] ?? '')];
            }
            $addActor((string) ($row['actor_id'] ?? ''),$sourceWitness);
        }
    } catch (Throwable $e) {
        // ignore
    }

    $flushRemote();
    return array_slice($out, 0, $limit);
}

/** @return list<array<string,mixed>> */
function ap_masto_search_hashtags(string $q, int $limit): array
{
    $q = ltrim(trim($q), '#');
    $qLower = mb_strtolower($q);
    $currentRows=ap_search_local_indexing_rows();
    if ($currentRows===null) return [];
    $counts = [];
    // Only matching hashtag-bearing rows can contribute to the final corpus.
    // This is a text prefilter, never an admission cache: every contributor
    // still passes the unchanged current source, audience and actor checks.
    $contributes = static function (string $text) use ($qLower): bool {
        if (!preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', $text, $matches)) return false;
        foreach ($matches[1] as $tag) {
            if ($qLower === '' || str_contains(mb_strtolower($tag), $qLower)) return true;
        }
        return false;
    };

    $ingest = static function (string $text) use (&$counts): void {
        if ($text === '') {
            return;
        }
        if (!preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', $text, $m)) {
            return;
        }
        foreach ($m[1] as $tag) {
            $key = mb_strtolower($tag);
            if ($key === '') {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    };

    try {
        foreach (ap_db()->query(
            "SELECT id,content,visibility FROM outbox_notes ORDER BY published DESC LIMIT 400"
        )->fetchAll() as $row) {
            $text = (string) ($row['content'] ?? '');
            if (!$contributes($text)) continue;
            if (!ap_search_tag_row_allowed($row, 'outbox', ap_db_masto_owner_user_id(), $currentRows)) continue;
            $ingest($text);
        }
    } catch (Throwable $e) {
        // ignore
    }
    try {
        foreach (ap_db()->query(
            "SELECT id,object_id,actor_id,visibility,type,action_taken,summary FROM events WHERE summary IS NOT NULL AND summary != '' ORDER BY id DESC LIMIT 600"
        )->fetchAll() as $row) {
            $text = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!$contributes($text)) continue;
            if (!ap_search_tag_row_allowed($row, 'event', ap_db_masto_owner_user_id(), $currentRows)) continue;
            $ingest($text);
        }
    } catch (Throwable $e) {
        // ignore
    }
    try {
        foreach (ap_db()->query(
            "SELECT id,object_id,actor_id,deleted_at,content FROM mentions WHERE deleted_at IS NULL AND content IS NOT NULL ORDER BY id DESC LIMIT 300"
        )->fetchAll() as $row) {
            $text = (string) ($row['content'] ?? '');
            if (!$contributes($text)) continue;
            if (!ap_search_tag_row_allowed($row, 'mention', ap_db_masto_owner_user_id(), $currentRows)) continue;
            $ingest($text);
        }
    } catch (Throwable $e) {
        // ignore
    }

    if ($qLower !== '') {
        $filtered = [];
        foreach ($counts as $name => $uses) {
            if (is_string($name) && str_contains($name, $qLower)) {
                $filtered[$name] = $uses;
            }
        }
        $counts = $filtered;
    }
    arsort($counts, SORT_NUMERIC);
    $names = [];
    foreach ($counts as $name => $uses) {
        $names[] = (string) $name;
        if (count($names) >= $limit) {
            break;
        }
    }
    $exact = ap_masto_search_exact_tag_query($q);
    if ($exact !== null && (in_array($exact, $names, true)
        || ap_masto_search_tag_in_painted_trends($exact, ap_db_masto_owner_user_id())
        || ap_masto_search_bsky_tag_in_trend_window($exact, time()))) {
        $names = ap_masto_search_exact_tag_first($names, $exact, $limit);
    }
    return array_map('ap_masto_tag_entity', $names);
}

/**
 * The tag a search names exactly (#Foo or foo), as Mastodon's
 * TagSearchService ensure_exact_match does. Null for text that is not one
 * whole tag, or for an all-digit tag (trends and Tags both drop those).
 */
function ap_masto_search_exact_tag_query(string $q): ?string
{
    $raw = mb_strtolower(ltrim(trim($q), '#'));
    $name = ap_masto_normalize_tag_name($raw);
    return $name !== '' && $name === $raw && !ctype_digit($name) ? $name : null;
}

/** Exact tag first, once, capped. */
function ap_masto_search_exact_tag_first(array $names, string $exact, int $limit): array
{
    $out = [$exact];
    foreach ($names as $name) {
        if ($name !== $exact) {
            $out[] = $name;
        }
    }
    return array_slice($out, 0, max(0, $limit));
}

/**
 * Whether the tag is on this viewer's painted On VAAK trending list (the
 * list the right rail shows), whatever source made it trend. Rust reads the
 * same key in search_component_admission.rs tag_in_painted_trends.
 */
function ap_masto_search_tag_in_painted_trends(string $name, int $ownerUserId): bool
{
    try {
        if (!function_exists('ap_trends_painted_read')) {
            return false;
        }
        $row = ap_trends_painted_read('tags', $ownerUserId, 1);
        foreach ((is_array($row) ? ($row['items'] ?? []) : []) as $item) {
            if (is_array($item) && mb_strtolower(ltrim(trim((string) ($item['name'] ?? '')), '#')) === $name) {
                return true;
            }
        }
    } catch (Throwable $e) {
        // No Redis: no painted list.
    }
    return false;
}

/**
 * Whether a Bluesky post in the trends window (the same 3000 newest posts of
 * the last 7 days that On VAAK trends count) uses the tag. The Tags scan
 * reads only outbox, events and mentions, so a tag trending from Bluesky
 * came back with no Tags at all.
 */
function ap_masto_search_bsky_tag_in_trend_window(string $name, int $now): bool
{
    $since = gmdate('c', intdiv($now, 86400) * 86400 - 6 * 86400);
    try {
        $st = ap_db()->prepare(
            "SELECT text FROM (SELECT text FROM bsky_posts WHERE published_at >= ? AND text IS NOT NULL AND text <> '' ORDER BY indexed_at DESC LIMIT 3000) b WHERE strpos(lower(b.text), ?) > 0 LIMIT 50"
        );
        $st->execute([$since, '#' . $name]);
        foreach ($st->fetchAll() ?: [] as $row) {
            if (preg_match_all('/#([\p{L}\p{N}_]{1,100})/u', (string) ($row['text'] ?? ''), $m)) {
                foreach ($m[1] as $tag) {
                    if (mb_strtolower($tag) === $name) {
                        return true;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // No bsky_posts (or no strpos, SQLite fixtures): no Bluesky tags.
    }
    return false;
}

/** Normalize hashtag name (no leading #, lowercase). */
function ap_masto_normalize_tag_name(string $name): string
{
    $name = ltrim(trim(ap_fix_utf8($name)), '#');
    $name = mb_strtolower($name);
    // Keep letters/numbers/underscore only (Mastodon-ish)
    $name = preg_replace('/[^\p{L}\p{N}_]/u', '', $name) ?? '';
    return mb_substr($name, 0, 100);
}

function ap_masto_tag_is_following(string $name, ?int $ownerUserId = null): bool
{
    $name = ap_masto_normalize_tag_name($name);
    if ($name === '') {
        return false;
    }
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    $cached = $GLOBALS['ap_followed_tags_cache'][$ownerUserId] ?? null;
    if (is_array($cached) && !isset($cached['__loading'])) {
        foreach ($cached as $tag) {
            if ((string) ($tag['name'] ?? '') === $name) {
                return true;
            }
        }
        return false;
    }
    try {
        $st = ap_db()->prepare('SELECT 1 FROM masto_followed_tags WHERE owner_user_id = ? AND name = ?');
        $st->execute([$ownerUserId, $name]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function ap_masto_followed_tags_cache_clear(?int $ownerUserId = null): void
{
    if (!isset($GLOBALS['ap_followed_tags_cache']) || !is_array($GLOBALS['ap_followed_tags_cache'])) {
        return;
    }
    if ($ownerUserId === null || $ownerUserId < 1) {
        $GLOBALS['ap_followed_tags_cache'] = [];
        return;
    }
    unset($GLOBALS['ap_followed_tags_cache'][$ownerUserId]);
}

function ap_masto_tag_follow(string $name, ?int $ownerUserId = null): array
{
    $name = ap_masto_normalize_tag_name($name);
    if ($name === '') {
        return ['ok' => false, 'error' => 'Invalid tag name'];
    }
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    ap_db()->prepare(
        'INSERT INTO masto_followed_tags (owner_user_id, name, followed_at) VALUES (?, ?, ?)
         ON CONFLICT(owner_user_id, name) DO NOTHING'
    )->execute([$ownerUserId, $name, gmdate('c')]);
    ap_masto_followed_tags_cache_clear($ownerUserId);
    return ['ok' => true, 'tag' => ap_masto_tag_entity($name)];
}

function ap_masto_tag_unfollow(string $name, ?int $ownerUserId = null): array
{
    $name = ap_masto_normalize_tag_name($name);
    if ($name === '') {
        return ['ok' => false, 'error' => 'Invalid tag name'];
    }
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    ap_db()->prepare('DELETE FROM masto_followed_tags WHERE owner_user_id = ? AND name = ?')
        ->execute([$ownerUserId, $name]);
    ap_masto_followed_tags_cache_clear($ownerUserId);
    return ['ok' => true, 'tag' => ap_masto_tag_entity($name)];
}

/**
 * @param int $limit 0 = no limit (return all). Positive values are soft caps for API pagination.
 * @return list<array<string,mixed>>
 */
function ap_masto_followed_tags(int $limit = 0, ?int $ownerUserId = null): array
{
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    if (!isset($GLOBALS['ap_followed_tags_cache']) || !is_array($GLOBALS['ap_followed_tags_cache'])) {
        $GLOBALS['ap_followed_tags_cache'] = [];
    }
    if (isset($GLOBALS['ap_followed_tags_cache'][$ownerUserId])) {
        $cached = $GLOBALS['ap_followed_tags_cache'][$ownerUserId];
        if (!isset($cached['__loading'])) {
            return $limit > 0 ? array_slice($cached, 0, $limit) : $cached;
        }
    }
    $GLOBALS['ap_followed_tags_cache'][$ownerUserId] = ['__loading' => true];
    $out = [];
    try {
        $st = ap_db()->prepare('SELECT name FROM masto_followed_tags WHERE owner_user_id = ? ORDER BY followed_at DESC');
        $st->execute([$ownerUserId]);
        foreach ($st->fetchAll() as $row) {
            $out[] = ap_masto_tag_entity((string) ($row['name'] ?? ''), null, $ownerUserId);
        }
        $GLOBALS['ap_followed_tags_cache'][$ownerUserId] = $out;
    } catch (Throwable $e) {
        // ignore
    }
    return $limit > 0 ? array_slice($out, 0, max(1, min(5000, $limit))) : $out;
}

/**
 * Mastodon Tag entity for Ice Cubes tag pages / follow UI.
 *
 * @return array<string,mixed>
 */
/**
 * @param list<array{day:string,uses:string,accounts:string}>|null $history
 */
function ap_masto_tag_entity(string $name, ?array $history = null, ?int $ownerUserId = null): array
{
    $name = ap_masto_normalize_tag_name($name);
    $id = (string) (100000 + (abs(crc32($name)) % 800000000));
    if ($history === null) {
        // Minimal 7-day history so clients that decode history don't crash
        $history = [];
        $day = (int) (floor(time() / 86400) * 86400);
        for ($i = 0; $i < 7; $i++) {
            $history[] = [
                'day' => (string) ($day - ($i * 86400)),
                'uses' => '0',
                'accounts' => '0',
            ];
        }
    }
    return [
        'id' => $id,
        'name' => $name,
        'url' => 'https://mkultra.monster/tags/' . rawurlencode($name),
        'history' => $history,
        'following' => ap_masto_tag_is_following($name, $ownerUserId),
        'featuring' => false,
    ];
}

/** Shared trends cache TTL (admin sidebar + Ice Cubes /api/v1/trends/*). */
const AP_MASTO_TRENDS_CACHE_TTL = 7200; // 2 hours

/** Browser/Redis reuse window for an already filtered trending response. */
const AP_TRENDS_RESPONSE_TTL = 600;
/** Trending posts only consider posts (and engagement) from this many recent hours. */
const AP_MASTO_TREND_STATUS_WINDOW_HOURS = 48;
/** Age gravity for trending posts: score = (engagement + 1) / (age_h + 2)^gravity. */
const AP_MASTO_TREND_STATUS_GRAVITY = 1.5;
/** Bump when the trending-post selection changes so old cached lists are not served. */
const AP_MASTO_TREND_STATUS_SOURCE_VERSION = 4;

/**
 * @return array{path:string,ttl:int}
 */
function ap_masto_trend_actor_hidden(string $actor, int $ownerUserId, bool $includeDeprioritized = true): bool
{
    if ($actor === '') {
        return false;
    }
    $actor = rtrim(trim($actor), '/');
    if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($actor)) {
        return true;
    }
    if (function_exists('ap_is_globally_muted_actor') && ap_is_globally_muted_actor($actor)) {
        return true;
    }
    if ($ownerUserId < 1) {
        return false;
    }
    if (str_starts_with($actor, 'did:')) {
        static $bskyHidden = [];
        $cacheKey = $ownerUserId . ':' . $actor;
        if (!array_key_exists($cacheKey, $bskyHidden)) {
            if (function_exists('ap_bsky_hide_did_set')) {
                $set = ap_bsky_hide_did_set($ownerUserId);
                $bskyHidden[$cacheKey] = isset($set[$actor]) || isset($set[strtolower($actor)]);
            } else {
                $bskyHidden[$cacheKey] = false;
            }
        }
        if ($bskyHidden[$cacheKey]) {
            return true;
        }
        if (function_exists('ap_user_is_blocked') && ap_user_is_blocked($actor, 'bsky.app', $ownerUserId)) {
            return true;
        }
        if (function_exists('ap_is_muted_actor') && ap_is_muted_actor($actor, $ownerUserId)) {
            return true;
        }
        return false;
    }
    $host = parse_url($actor, PHP_URL_HOST);
    $host = is_string($host) ? strtolower($host) : null;
    if (function_exists('ap_user_is_blocked') && ap_user_is_blocked($actor, $host, $ownerUserId)) {
        return true;
    }
    if (function_exists('ap_is_muted_actor') && ap_is_muted_actor($actor, $ownerUserId)) {
        return true;
    }
    if ($includeDeprioritized && function_exists('ap_is_deprioritized_actor') && ap_is_deprioritized_actor($actor, $ownerUserId)) {
        return true;
    }
    return function_exists('ap_row_is_hidden') && ap_row_is_hidden($actor, $host, $ownerUserId);
}

/** @return list<string> */
function ap_masto_trend_item_actors(array $item): array
{
    $actors = [];
    foreach ((array) ($item['trend_actors'] ?? []) as $actor) {
        if (is_string($actor) && trim($actor) !== '') {
            $actors[] = rtrim(trim($actor), '/');
        }
    }
    if (is_array($item['account'] ?? null)) {
        foreach (['id', 'url'] as $key) {
            $v = trim((string) ($item['account'][$key] ?? ''));
            if ($v !== '') {
                $actors[] = rtrim($v, '/');
            }
        }
    }
    if (isset($item['author_did']) && is_string($item['author_did'])) {
        $actors[] = trim($item['author_did']);
    }
    return array_values(array_unique(array_filter($actors)));
}

/** @param list<string> $actors */
function ap_masto_trend_item_hidden(array $item, int $ownerUserId, array $actors = [], bool $includeDeprioritized = true): bool
{
    $actors = $actors !== [] ? $actors : ap_masto_trend_item_actors($item);
    foreach ($actors as $actor) {
        if (ap_masto_trend_actor_hidden((string) $actor, $ownerUserId, $includeDeprioritized)) {
            return true;
        }
    }
    if (function_exists('ap_muted_words_match')) {
        $texts = [];
        foreach (['name', 'title', 'url', 'content', 'spoiler_text', 'description'] as $key) {
            if (isset($item[$key]) && is_string($item[$key])) {
                $texts[] = $item[$key];
            }
        }
        // Tags paint a literal hash, while their URL encodes it. Honor both
        // the bare phrase and a muted literal hashtag without decoding URLs.
        if (isset($item['name']) && is_string($item['name']) && is_array($item['history'] ?? null)) {
            $texts[] = '#' . ltrim($item['name'], '#');
        }
        if (is_array($item['account'] ?? null)) {
            $texts[] = (string) ($item['account']['display_name'] ?? '');
            $texts[] = (string) ($item['account']['acct'] ?? '');
        }
        if ($texts !== [] && ap_muted_words_match($ownerUserId, ...$texts) !== null) {
            return true;
        }
    }
    return false;
}

/**
 * Trending hashtags mined from recent local + federated text (7-day window).
 * Powers /api/v1/trends/tags and the admin sidebar.
 * Recalculates at most once per hour (shared file cache across PHP-FPM workers).
 *
 * @return list<array<string,mixed>> Mastodon Tag entities with history
 */

function ap_masto_trends_cache_info(string $kind): array
{
    $kind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'tags';
    // Prefer the durable AP state dir (www-data writable). /tmp was leaving
    // root-owned stale files that FPM workers could not refresh.
    $dir = '/var/lib/mkultra/ap';
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = sys_get_temp_dir();
    }
    return [
        // v2 invalidates pre-Bluesky trend files after the schema/input mix
        // changes, while preserving stale-while-revalidate behavior.
        'path' => rtrim($dir, '/') . '/mkultra-ap-trends-' . (in_array($kind,['tags','links','statuses'],true) ? 'v3-' : 'v2-') . $kind . '.json',
        'ttl' => AP_MASTO_TRENDS_CACHE_TTL,
    ];
}

/**
 * Active Home suppression plus the saved downrank switch.
 * Null means the stamp could not be read, so callers must not reuse a response.
 */
function ap_trends_privacy_stamp(int $ownerUserId): ?string
{
    if ($ownerUserId < 1) return 'guest';
    try {
        $st = ap_db()->prepare('SELECT actor_id, suppressed_until FROM ap_home_suppression WHERE owner_user_id = ? AND suppressed_until > ? ORDER BY actor_id');
        $st->execute([$ownerUserId, gmdate('c')]);
        $parts = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $parts[] = (string) ($row['actor_id'] ?? '') . '=' . (string) ($row['suppressed_until'] ?? '');
        }
        $pref = ap_db()->prepare('SELECT COALESCE(p.downranking_enabled, 1) FROM ap_users u LEFT JOIN actor_profile p ON p.actor_key = u.actor_key WHERE u.id = ?');
        $pref->execute([$ownerUserId]);
        return sha1(implode("\n", $parts) . "\n" . (string) $pref->fetchColumn());
    } catch (Throwable $e) {
        return null;
    }
}

function ap_trends_painted_owner(string $kind, int $ownerUserId): int
{
    // Status paint is the shared public candidate list. Tags and links are scored per viewer.
    return $kind === 'statuses' ? 0 : max(0, $ownerUserId);
}

function ap_trends_painted_key(string $kind, int $ownerUserId): string
{
    $kind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'tags';
    $epoch = function_exists('ap_trends_policy_epoch') ? ap_trends_policy_epoch(ap_trends_painted_owner($kind, $ownerUserId)) : '0:0';
    return 'vaak:trends:painted:v4:' . $kind . ':' . ap_trends_painted_owner($kind, $ownerUserId) . ':' . $epoch;
}

/** @return array{items:list<array<string,mixed>>,age:int,stale:bool}|null */
function ap_trends_painted_read(string $kind, int $ownerUserId, int $minItems): ?array
{
    if (!empty($GLOBALS['vaak_trends_bypass_paint']) || !function_exists('ap_redis_json_get')) return null;
    $kind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'tags';
    $payload = ap_redis_json_get(ap_trends_painted_key($kind, $ownerUserId));
    if (!is_array($payload) || !is_array($payload['items'] ?? null)) return null;
    $items = $payload['items'];
    if (!in_array($kind, ['tags', 'links', 'statuses'], true) && count($items) < $minItems) return null;
    $cachedAt = (int) ($payload['cached_at'] ?? time());
    $elapsed = max(0, time() - $cachedAt);
    return [
        'items' => $items,
        'age' => (int) ($payload['age'] ?? 0) + $elapsed,
        'stale' => !empty($payload['stale']),
    ];
}

/** @param array{items:list<array<string,mixed>>,age:int,stale:bool} $row */
function ap_trends_painted_remember(string $kind, int $ownerUserId, array $row): array
{
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set(ap_trends_painted_key($kind, $ownerUserId), [
            'cached_at' => time(),
            'items' => $row['items'],
            'age' => (int) ($row['age'] ?? 0),
            'stale' => !empty($row['stale']),
        ], AP_TRENDS_RESPONSE_TTL);
    }
    return $row;
}

function ap_trends_http_key(string $kind, int $ownerUserId, string $variant): ?string
{
    $stamp = ap_trends_privacy_stamp($ownerUserId);
    if ($stamp === null) return null;
    $epoch = function_exists('ap_trends_policy_epoch') ? ap_trends_policy_epoch($ownerUserId) : '0:0';
    $kind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'tags';
    $variant = preg_replace('/[^a-z0-9_-]/', '', strtolower($variant)) ?: 'all';
    return 'vaak:trends:http:v2:' . $kind . ':' . max(0, $ownerUserId) . ':' . $epoch . ':' . $stamp . ':' . $variant;
}

/** @return array{body:string,etag:string,age:int,stale:bool}|null */
function ap_trends_http_get(string $kind, int $ownerUserId, string $variant): ?array
{
    if (!empty($GLOBALS['vaak_trends_bypass_paint']) || !function_exists('ap_redis_json_get')) return null;
    $key = ap_trends_http_key($kind, $ownerUserId, $variant);
    if ($key === null) return null;
    $payload = ap_redis_json_get($key);
    if (!is_array($payload) || !is_string($payload['body'] ?? null) || !is_string($payload['etag'] ?? null)) return null;
    $elapsed = max(0, time() - (int) ($payload['cached_at'] ?? time()));
    return [
        'body' => $payload['body'],
        'etag' => $payload['etag'],
        'age' => (int) ($payload['age'] ?? 0) + $elapsed,
        'stale' => !empty($payload['stale']),
    ];
}

/** @return array{body:string,etag:string,age:int,stale:bool} */
function ap_trends_http_put(string $kind, int $ownerUserId, string $variant, string $body, int $age, bool $stale): array
{
    $etag = '"' . sha1($kind . '|' . $ownerUserId . '|' . $variant . '|' . $body) . '"';
    $payload = ['body' => $body, 'etag' => $etag, 'age' => $age, 'stale' => $stale, 'cached_at' => time()];
    $key = ap_trends_http_key($kind, $ownerUserId, $variant);
    if ($key !== null && function_exists('ap_redis_json_set')) {
        ap_redis_json_set($key, $payload, AP_TRENDS_RESPONSE_TTL);
    }
    return ['body' => $body, 'etag' => $etag, 'age' => $age, 'stale' => $stale];
}

/** @return list<string> */
function ap_trends_reuse_header_lines(string $etag, bool $shared): array
{
    return [
        'Cache-Control: ' . ($shared ? 'public' : 'private') . ', max-age=' . AP_TRENDS_RESPONSE_TTL,
        'ETag: ' . $etag,
        'Vary: Authorization',
    ];
}

function ap_trends_send_reuse_headers(string $etag, bool $shared): void
{
    foreach (ap_trends_reuse_header_lines($etag, $shared) as $line) {
        header($line);
    }
}

function ap_trends_not_modified(string $etag): bool
{
    $header = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    if ($header === '' || $etag === '') return false;
    foreach (explode(',', $header) as $part) {
        $part = trim($part);
        if ($part === '*' || $part === $etag || $part === 'W/' . $etag) return true;
    }
    return false;
}

function ap_trends_replay_json(string $kind, int $ownerUserId, int $limit): bool
{
    if (!empty($_GET['fresh']) || !empty($_GET['refresh'])) {
        $GLOBALS['vaak_trends_bypass_paint'] = true;
        return false;
    }
    $hit = ap_trends_http_get($kind, $ownerUserId, 'json-' . $limit);
    if (!is_array($hit)) return false;
    ap_trends_send_reuse_headers($hit['etag'], $ownerUserId < 1);
    if (ap_trends_not_modified($hit['etag'])) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo $hit['body'];
    exit;
}

function ap_trends_emit_json(string $kind, int $ownerUserId, int $limit, mixed $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) {
        error_log('[ap-trends] json encode failed for ' . $kind);
        ap_masto_json([]);
    }
    $saved = ap_trends_http_put($kind, $ownerUserId, 'json-' . $limit, $json, 0, false);
    ap_trends_send_reuse_headers($saved['etag'], $ownerUserId < 1);
    if (ap_trends_not_modified($saved['etag'])) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo $json;
    exit;
}

/**
 * Read trends cache. When $allowStale is true, expired files are still returned
 * so the sidebar can paint immediately (stale-while-revalidate).
 *
 * @return array{items:list<array<string,mixed>>,age:int,stale:bool}|null
 */


function ap_masto_trends_cache_read(string $kind, int $minItems = 1, bool $allowStale = false, int $ownerUserId = 0): ?array
{
    // api/bin/trends-warm.php (run by the trends service) rebuilds every cache.
    if (!empty($GLOBALS['vaak_trends_force_recompute'])) return null;
    $info = ap_masto_trends_cache_info($kind);
    $paintedKind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'tags';
    $painted = ap_trends_painted_read($paintedKind, $ownerUserId, $minItems);
    if (is_array($painted)) return $painted;
    $redisKey = 'vaak:trends:' . (in_array($kind,['tags','links','statuses'],true) ? 'v3:' : 'v2:') . preg_replace('/[^a-z]/', '', strtolower($kind));
    $redisPayload = function_exists('ap_redis_json_get') ? ap_redis_json_get($redisKey) : null;
    if (is_array($redisPayload) && isset($redisPayload['items']) && is_array($redisPayload['items'])) {
        $cachedAt = (int) ($redisPayload['cached_at'] ?? time());
        $age = max(0, time() - $cachedAt);
        $stale = $age >= (int) $info['ttl'];
        if ((!$stale || $allowStale) && (in_array($kind,['tags','links','statuses'],true) || count($redisPayload['items']) >= $minItems)) {
            if (in_array($kind,['tags','links'],true)) {
                if (($redisPayload['source_policy_version'] ?? 0) !== 3 || !is_array($redisPayload['sources'] ?? null)) return null;
                return ap_trends_painted_remember($paintedKind, $ownerUserId, ['items' => ($kind==='tags'?ap_masto_trend_tags_recount($redisPayload['sources'],$ownerUserId):ap_masto_trend_links_recount($redisPayload['sources'],$ownerUserId)), 'age' => $age, 'stale' => $stale]);
            }
            if ($kind === 'statuses') {
                if (($redisPayload['status_source_version'] ?? 0) !== AP_MASTO_TREND_STATUS_SOURCE_VERSION) return null;
                return ap_trends_painted_remember($paintedKind, $ownerUserId, ['items'=>ap_masto_trend_status_public_items(ap_masto_trend_status_world_items($redisPayload['items'])), 'age'=>$age, 'stale'=>$stale]);
            }
            return ap_trends_painted_remember($paintedKind, $ownerUserId, ['items' => $redisPayload['items'], 'age' => $age, 'stale' => $stale]);
        }
    }
    $path = $info['path'];
    if (!is_file($path)) {
        return null;
    }
    $mtime = (int) filemtime($path);
    $age = time() - $mtime;
    if ($age < 0) {
        $age = 0;
    }
    $ttl = (int) $info['ttl'];
    $stale = $age >= $ttl;
    if ($stale && !$allowStale) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['items']) || !is_array($decoded['items'])) {
        return null;
    }
    if (in_array($kind,['tags','links'],true)) {
        if (($decoded['source_policy_version'] ?? 0) !== 3 || !is_array($decoded['sources'] ?? null)) return null;
        return ap_trends_painted_remember($paintedKind, $ownerUserId, ['items' => ($kind==='tags'?ap_masto_trend_tags_recount($decoded['sources'],$ownerUserId):ap_masto_trend_links_recount($decoded['sources'],$ownerUserId)), 'age' => $age, 'stale' => $stale]);
    }
    if ($kind === 'statuses') {
        if (($decoded['status_source_version'] ?? 0) !== AP_MASTO_TREND_STATUS_SOURCE_VERSION) return null;
        return ap_trends_painted_remember($paintedKind, $ownerUserId, ['items'=>ap_masto_trend_status_public_items(ap_masto_trend_status_world_items($decoded['items'])), 'age'=>$age, 'stale'=>$stale]);
    }
    if (count($decoded['items']) < $minItems) {
        return null;
    }
    return ap_trends_painted_remember($paintedKind, $ownerUserId, [
        'items' => $decoded['items'],
        'age' => $age,
        'stale' => $stale,
    ]);
}

/**
 * @return list<array<string,mixed>>|null
 */
function ap_masto_trends_cache_get(string $kind, int $minItems = 1, int $ownerUserId = 0): ?array
{
    $row = ap_masto_trends_cache_read($kind, $minItems, false, $ownerUserId);
    return is_array($row) ? $row['items'] : null;
}

/**
 * After the HTTP response is sent, recompute expired trend caches.
 * Safe to call multiple times per request (runs once).
 */
/**
 * True while vaak-worker trends-service is running (its heartbeat key is
 * set every 20 s with a 3 minute TTL). It rebuilds trend caches every few
 * minutes off the request path, so PHP-FPM must not do it too.
 */
function ap_trends_service_alive(): bool
{
    static $memo = null;
    if ($memo !== null) return $memo;
    if (getenv('VAAK_TRENDS_SERVICE') === '0' || !function_exists('ap_redis_client')) return $memo = false;
    $redis = ap_redis_client('cache');
    if (!$redis) return $memo = false;
    try {
        $beat = (int) ($redis->get('vaak:trends:service:heartbeat:v1') ?: 0);
    } catch (Throwable $e) {
        return $memo = false;
    }
    return $memo = $beat > 0 && (time() - $beat) < 180;
}

function ap_masto_trends_schedule_refresh(): void
{
    static $scheduled = false;
    if ($scheduled) {
        return;
    }
    // The trends service keeps these caches fresh; never spend an FPM worker on it.
    if (ap_trends_service_alive()) {
        return;
    }
    $scheduled = true;
    register_shutdown_function(static function (): void {
        try {
            if (function_exists('ap_redis_client') && ap_redis_client('queue') !== null
                && !ap_redis_lock('trends:refresh', 120)) {
                return;
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            // Force recompute: cache_get returns null when expired.
            if (function_exists('ap_masto_trends_tags')) {
                ap_masto_trends_tags(10);
            }
            if (function_exists('ap_masto_trends_links')) {
                ap_masto_trends_links(10);
            }
            if (function_exists('ap_masto_trends_statuses')) {
                ap_masto_trends_statuses(10);
            }
        } catch (Throwable $e) {
            error_log('[ap-masto] trends refresh: ' . $e->getMessage());
        }
    });
}

/**
 * @param list<array<string,mixed>> $items
 */
function ap_masto_trends_cache_set(string $kind, array $items, ?array $sources = null): void
{
    $info = ap_masto_trends_cache_info($kind);
    $redisKey = 'vaak:trends:' . (in_array($kind,['tags','links','statuses'],true) ? 'v3:' : 'v2:') . preg_replace('/[^a-z]/', '', strtolower($kind));
    $envelope = ['cached_at' => time(), 'items' => array_values($items)];
    if ($kind === 'statuses') $envelope['status_source_version'] = AP_MASTO_TREND_STATUS_SOURCE_VERSION;
    if (in_array($kind,['tags','links'],true)) {
        if ($sources === null) return;
        $envelope['source_policy_version'] = 3;
        $envelope['sources'] = array_values($sources);
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($redisKey, $envelope, max(60, (int) $info['ttl'] * 2));
    }
    $envelope['checked_at'] = gmdate('c');
    $payload = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($payload)) {
        return;
    }
    $tmp = $info['path'] . '.' . getmypid();
    if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
        @rename($tmp, $info['path']);
        @chmod($info['path'], 0664);
    }
}

/** Unix mtime of trends cache, or 0. */
function ap_masto_trends_cache_mtime(string $kind): int
{
    $path = ap_masto_trends_cache_info($kind)['path'];
    return is_file($path) ? (int) filemtime($path) : 0;
}

/**
 * Trending hashtags mined from recent local + federated text (7-day window).
 * Powers /api/v1/trends/tags and the admin sidebar.
 * Recalculates at most once per hour (shared file cache across PHP-FPM workers).
 *
 * @return list<array<string,mixed>> Mastodon Tag entities with history
 */
function ap_masto_trend_suppression_map(int $ownerUserId): array
{
    if ($ownerUserId < 1) return [];
    try {
        $st = ap_db()->prepare('SELECT actor_id, score, categories_json, suppressed_until FROM ap_home_suppression WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $actor = rtrim((string) ($row['actor_id'] ?? ''), '/');
            if ($actor === '') continue;
            $cats = json_decode((string) ($row['categories_json'] ?? '[]'), true);
            $out[$actor] = [
                'score' => max(0, (int) ($row['score'] ?? 0)),
                'until' => strtotime((string) ($row['suppressed_until'] ?? '')) ?: 0,
                'categories' => is_array($cats) ? array_values(array_filter(array_map('strval', $cats))) : [],
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function ap_masto_trend_actor_refs(string $actor): array
{
    $actor = ap_search_canonical_actor($actor);
    $out = [];
    foreach (ap_actor_moderation_aliases($actor) as $alias) {
        foreach (ap_moderation_syntactic_refs((string) $alias) as $ref) {
            $ref = rtrim((string) $ref, '/');
            if ($ref !== '' && !ctype_digit($ref)) $out[$ref] = true;
        }
    }
    return array_keys($out);
}

function ap_masto_trend_downrank_ref_set(int $ownerUserId): array
{
    if ($ownerUserId < 1) {
        return [];
    }
    $set = [];
    $now = time();
    $preference = ap_db()->prepare('SELECT COALESCE(p.downranking_enabled, 1) FROM ap_users u LEFT JOIN actor_profile p ON p.actor_key = u.actor_key WHERE u.id = ?');
    $preference->execute([$ownerUserId]);
    $temporaryEnabled = (bool) $preference->fetchColumn();
    // Same switch as Home: posts that match a downrank term drop out too.
    if ($temporaryEnabled) $set['__terms'] = true;
    foreach ($temporaryEnabled ? ap_masto_trend_suppression_map($ownerUserId) : [] as $actor => $row) {
        if ((int) ($row['until'] ?? 0) <= $now) {
            continue;
        }
        $refs = ap_masto_trend_actor_refs((string) $actor);
        foreach ($refs as $ref) {
            $ref = strtolower(rtrim((string) $ref, '/'));
            if ($ref !== '' && !ctype_digit($ref)) {
                $set[$ref] = true;
            }
        }
    }
    // Read the current manual choices directly; never inherit a cached HTML decision.
    $st = ap_db()->prepare('SELECT actor_id FROM ap_deprioritized_actors WHERE owner_user_id = ?');
    $st->execute([$ownerUserId]);
    foreach ($st->fetchAll() ?: [] as $row) {
        foreach (ap_masto_trend_actor_refs((string) ($row['actor_id'] ?? '')) as $ref) {
            $ref = rtrim((string) $ref, '/');
            if ($ref !== '' && !ctype_digit($ref)) $set['manual:' . $ref] = true;
        }
    }
    return $set;
}

function ap_masto_trend_status_is_downranked(array $item, array $refs): bool
{
    if ($refs === []) {
        return false;
    }
    $raw = function_exists('ap_masto_trend_item_actors') ? ap_masto_trend_item_actors($item) : [];
    $pull = static function ($account) use (&$raw): void {
        if (!is_array($account)) {
            return;
        }
        foreach (['uri', 'url', 'id'] as $key) {
            $raw[] = (string) ($account[$key] ?? '');
        }
    };
    $pull($item['account'] ?? null);
    foreach (['reblog', 'quote'] as $nest) {
        if (!is_array($item[$nest] ?? null)) {
            continue;
        }
        $pull($item[$nest]['account'] ?? null);
        $raw[] = (string) ($item[$nest]['author_did'] ?? '');
    }
    $raw[] = (string) ($item['author_did'] ?? '');
    if (!empty($refs['__terms']) && function_exists('ap_downrank_status_text_matches')
        && ap_downrank_status_text_matches($item)) {
        return true;
    }
    foreach ($raw as $actor) {
        $actor = trim((string) $actor);
        if ($actor === '' || ctype_digit(rtrim($actor, '/'))) {
            continue;
        }
        $candidates = ap_masto_trend_actor_refs($actor);
        foreach ($candidates as $ref) {
            if (isset($refs['manual:' . rtrim((string) $ref, '/')])) return true;
            $ref = strtolower(rtrim((string) $ref, '/'));
            if ($ref !== '' && isset($refs[$ref])) {
                return true;
            }
        }
    }
    return false;
}

function ap_masto_trend_tree_hidden(array $item, int $ownerUserId, int $depth = 0, ?array $downrankRefs = null): bool
{
    $downrankRefs ??= ap_masto_trend_downrank_ref_set($ownerUserId);
    if ($depth > 16 || ap_masto_trend_item_hidden($item, $ownerUserId, [], false)
        || ap_masto_trend_status_is_downranked($item, $downrankRefs)
        || (function_exists('ap_search_status_hidden') && ap_search_status_hidden($item, $ownerUserId))) return true;
    foreach (['quote', 'reblog', 'quoted_status', 'status', 'vaak_quote_preview'] as $nest) {
        if (is_array($item[$nest] ?? null) && ap_masto_trend_tree_hidden($item[$nest], $ownerUserId, $depth + 1, $downrankRefs)) return true;
    }
    $policy=ap_masto_trend_tag_policy_snapshot($ownerUserId);
    if ($policy===null) return true;
    $uri=(string)($item['uri']??'');
    $ask=function_exists('ap_ask_answer_for_note')?ap_ask_answer_for_note($uri):null;
    if (ap_masto_trend_tag_words_hidden($policy['words'],(string)($item['content']??''),(string)($item['spoiler_text']??''),(string)($ask['question']??$item['vaak_ask']['question']??''))) return true;
    return false;
}

function ap_masto_trends_filter_for_owner(array $items, int $ownerUserId, int $limit): array
{
    $items = array_values(array_filter($items, static function ($item): bool {
        return is_array($item) && ap_masto_trend_status_listable($item);
    }));
    if ($ownerUserId < 1) return array_slice($items, 0, $limit);
    try {
        $user = ap_auth_user_by_id($ownerUserId);
        if (!is_array($user) || (int) ($user['id'] ?? 0) !== $ownerUserId || !empty($user['disabled_at'])) return [];
        $downrankRefs = ap_masto_trend_downrank_ref_set($ownerUserId);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        try {
            if (ap_masto_trend_tree_hidden($item, $ownerUserId, 0, $downrankRefs)) continue;
            $out[] = ap_masto_trend_status_owner_metadata($item, $ownerUserId);
        } catch (Throwable $e) {
            continue;
        }
        if (count($out) >= $limit) break;
    }
    return $out;
}

function ap_masto_trend_tag_source_window(): array
{
    $since = gmdate('c', (int) (floor(time() / 86400) * 86400) - 6 * 86400);
    $sources = [];
    $queries = [
        'event' => ["SELECT id FROM events WHERE created_at >= ? AND summary IS NOT NULL AND summary != '' ORDER BY id DESC LIMIT 2500", 'id'],
        'bsky' => ["SELECT bsky_uri FROM bsky_posts WHERE published_at >= ? AND text IS NOT NULL AND text <> '' ORDER BY indexed_at DESC LIMIT 3000", 'bsky_uri'],
        'mention' => ["SELECT id FROM mentions WHERE deleted_at IS NULL AND created_at >= ? AND content IS NOT NULL ORDER BY id DESC LIMIT 800", 'id'],
        'outbox' => ["SELECT id FROM outbox_notes WHERE published >= ? ORDER BY published DESC LIMIT 400", 'id'],
    ];
    foreach ($queries as $source => [$sql, $key]) {
        try {
            $st = ap_db()->prepare($sql); $st->execute([$since]);
            foreach ($st->fetchAll() ?: [] as $row) $sources[] = ['source' => $source, 'id' => (string) $row[$key]];
        } catch (Throwable $e) {
            // Optional unavailable sources fail closed to no contribution.
        }
    }
    return $sources;
}

function ap_masto_trend_tag_current_rows(array $sources): array
{
    if (count($sources) > 6700) return [];
    $defs = [
        'event' => ['events', 'id', 'id,object_id,actor_id,visibility,type,action_taken,summary,spoiler_text,created_at'],
        'mention' => ['mentions', 'id', '*'],
        'outbox' => ['outbox_notes', 'id', 'id,visibility,content,raw_create_json,published'],
        'bsky' => ['bsky_posts', 'bsky_uri', 'bsky_uri,text,published_at,author_did'],
    ];
    $ids = []; $rows = []; $seen = []; $counts = [];
    $caps = ['event' => 2500, 'bsky' => 3000, 'mention' => 800, 'outbox' => 400];
    foreach ($sources as $entry) {
        if (!is_array($entry) || !isset($defs[$entry['source'] ?? '']) || !is_string($entry['id'] ?? null) || $entry['id'] === '') return [];
        $identity = $entry['source'] . ':' . $entry['id'];
        if (isset($seen[$identity]) || ($counts[$entry['source']] ?? 0) >= $caps[$entry['source']]) return [];
        $seen[$identity] = true; $counts[$entry['source']] = ($counts[$entry['source']] ?? 0) + 1;
        $ids[$entry['source']][] = $entry['id'];
    }
    foreach ($ids as $source => $selected) {
        [$table, $key, $columns] = $defs[$source];
        foreach (array_chunk(array_values(array_unique($selected)), 200) as $batch) {
            try {
                $st = ap_db()->prepare("SELECT {$columns} FROM {$table} WHERE {$key} IN (" . implode(',', array_fill(0, count($batch), '?')) . ')');
                $st->execute($batch);
                foreach ($st->fetchAll() ?: [] as $row) $rows[$source][(string) $row[$key]] = $row;
            } catch (Throwable $e) { /* Failed current reads contribute nothing. */ }
        }
    }
    $out = [];
    foreach ($sources as $entry) {
        $row = $rows[$entry['source']][$entry['id']] ?? null;
        if (is_array($row)) $out[] = ['source' => $entry['source'], 'row' => $row];
    }
    return $out;
}

function ap_masto_trend_status_fingerprint(array $row): string
{
    unset($row['latest']);ksort($row);
    return hash('sha256',json_encode($row,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}

/** AT record key, including the characters Bluesky accepts beyond base32 TIDs. */
function ap_masto_trend_status_rkey_pattern(): string
{
    return '[A-Za-z0-9._:\~-]+';
}

/**
 * Stable at:// DID identity embedded in a trending id, uri, or web URL.
 * Handle permalinks are intentionally not resolved here.
 */
function ap_masto_trend_status_embedded_at(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (str_starts_with($raw, 'bsky:')) {
        $raw = substr($raw, 5);
    }
    $rkey = ap_masto_trend_status_rkey_pattern();
    $candidates = [$raw];
    $decoded = rawurldecode($raw);
    if ($decoded !== $raw) {
        $candidates[] = $decoded;
    }
    foreach ($candidates as $candidate) {
        if (preg_match('~at://(did:[^/\s?#]+)/app\.bsky\.feed\.post/(' . $rkey . ')~', $candidate, $m)
            || preg_match('~^https://bsky\.app/profile/(did:[^/?#]+)/post/(' . $rkey . ')(?:[/?#]|$)~i', $candidate, $m)) {
            if ($m[2] === '.' || $m[2] === '..') {
                continue;
            }
            return 'at://' . $m[1] . '/app.bsky.feed.post/' . $m[2];
        }
    }
    return '';
}

/** Web aliases that do not name one post the status view can open. */
function ap_masto_trend_status_ref_is_lossy_web(string $url): bool
{
    $url = trim($url);
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return true;
    }
    if (preg_match('~^https://bsky\.app/profile/[^/?#]+/?$~i', $url)) {
        return true;
    }
    if (preg_match('~^https://bsky\.app/profile/(?!did:)[^/?#]+/post/' . ap_masto_trend_status_rkey_pattern() . '(?:[/?#]|$)~i', $url)) {
        return true;
    }
    if (preg_match('~^https://(?:www\.)?threads\.(?:net|com)/@[^/?#]+/?$~i', $url)) {
        return true;
    }
    return false;
}

/**
 * Identifier the status view can open without a handle lookup.
 * A stored https object id stays intact so a Bridgy copy can fall back to
 * ActivityPub. Native Bluesky rows resolve to their at:// DID instead.
 */
function ap_masto_trend_status_open_ref(array $item): string
{
    foreach (['uri', 'id'] as $key) {
        $raw = trim((string) ($item[$key] ?? ''));
        if ($raw !== '' && str_starts_with($raw, 'https://') && !ap_masto_trend_status_ref_is_lossy_web($raw)) {
            return $raw;
        }
    }
    $blobs = [];
    foreach (['uri', 'id', 'url'] as $key) {
        $blobs[] = (string) ($item[$key] ?? '');
    }
    $bsky = $item['bsky_post'] ?? null;
    if (is_array($bsky)) {
        $post = is_array($bsky['post'] ?? null) ? $bsky['post'] : $bsky;
        $blobs[] = (string) ($post['uri'] ?? '');
    }
    foreach ($blobs as $blob) {
        $at = ap_masto_trend_status_embedded_at($blob);
        if ($at !== '') {
            return $at;
        }
    }
    $url = trim((string) ($item['url'] ?? ''));
    if ($url !== '' && str_starts_with($url, 'https://') && !ap_masto_trend_status_ref_is_lossy_web($url)) {
        return $url;
    }
    return '';
}

/**
 * Tag rows pass through. Status rows need a resolvable public id already on the payload.
 */
function ap_masto_trend_status_listable(array $item): bool
{
    $looksStatus = array_key_exists('uri', $item) || array_key_exists('url', $item)
        || array_key_exists('content', $item) || array_key_exists('account', $item);
    if (!$looksStatus) {
        return true;
    }
    if (ap_masto_trend_status_open_ref($item) === '') {
        return false;
    }
    $visibility = strtolower(trim((string) ($item['visibility'] ?? '')));
    return $visibility === '' || $visibility === 'public';
}

/** A known local twin that is missing, deleted, or not public cannot be advertised. */
function ap_masto_trend_status_twin_blocked(?array $local): bool
{
    if (!is_array($local)) {
        return true;
    }
    if (!empty($local['deleted_at']) || ($local['action_taken'] ?? '') === 'deleted') {
        return true;
    }
    if (in_array((string) ($local['type'] ?? ''), ['Delete', 'Tombstone'], true)) {
        return true;
    }
    return strtolower(trim((string) ($local['visibility'] ?? ''))) !== 'public';
}

/**
 * Optional local mirrors of Bluesky posts. A missing table contributes nothing.
 *
 * @param list<string> $uris
 * @return array<string,string> at:// uri => local note id
 */
function ap_masto_trend_status_twin_map(array $uris): array
{
    $clean = [];
    foreach ($uris as $uri) {
        $uri = trim((string) $uri);
        if (str_starts_with($uri, 'at://')) {
            $clean[$uri] = true;
        }
    }
    $uris = array_keys($clean);
    if ($uris === []) {
        return [];
    }
    $out = [];
    $remember = static function (string $uri, string $noteId) use (&$out): void {
        $noteId = rtrim(trim($noteId), '/');
        if ($uri === '' || $noteId === '' || !str_contains($noteId, '/notes/')) {
            return;
        }
        $out[$uri] = $noteId;
        $trimmed = rtrim($uri, '/');
        if (!isset($out[$trimmed])) {
            $out[$trimmed] = $noteId;
        }
    };
    try {
        foreach (array_chunk($uris, 200) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $q = ap_db()->prepare('SELECT bsky_uri, note_id FROM bsky_crossposts WHERE bsky_uri IN (' . $marks . ')');
            $q->execute($batch);
            foreach ($q->fetchAll() ?: [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $remember((string) ($row['bsky_uri'] ?? ''), (string) ($row['note_id'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        // Optional table. Its absence must not empty the status list.
    }
    try {
        foreach (array_chunk($uris, 200) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $q = ap_db()->prepare('SELECT bsky_uri, fediverse_id, ap_object_id FROM bsky_post_links WHERE bsky_uri IN (' . $marks . ')');
            $q->execute($batch);
            foreach ($q->fetchAll() ?: [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $uri = (string) ($row['bsky_uri'] ?? '');
                if ($uri !== '' && isset($out[$uri])) {
                    continue;
                }
                $note = (string) ($row['fediverse_id'] ?? '');
                if ($note === '') {
                    $note = (string) ($row['ap_object_id'] ?? '');
                }
                $remember($uri, $note);
            }
        }
    } catch (Throwable $e) {
        // Optional table. Its absence must not empty the status list.
    }
    return $out;
}

function ap_masto_trend_status_current(array $items): ?array
{
    $entries=[];$ids=[];$origins=[];
    foreach($items as $item){$origin=$item['_vaak_trend_source']['announcer']??null;if(is_array($origin)&&isset($origin['id']))$origins[(string)$origin['id']]=['source'=>'event','id'=>(string)$origin['id']];}
    $nestedEntries=[];
    $walk=static function(array $node,int $depth=0) use (&$walk,&$nestedEntries,&$ids):void {
        if($depth>16)return;
        $uri=rtrim((string)($node['uri']??''),'/');
        if(str_starts_with($uri,'at://'))$ids[]=$uri;
        if($uri!=='')$nestedEntries[$uri]=['source'=>'event','row'=>['object_id'=>$uri]];
        foreach(['quote','reblog','quoted_status','status','vaak_quote_preview'] as $key)if(is_array($node[$key]??null))$walk($node[$key],$depth+1);
    };
    foreach($items as $item) {
        $walk($item);
        $proof=$item['_vaak_trend_source']??null;
        if(!is_array($proof)||!is_array($proof['row']??null))continue;
        $entries[]=['source'=>$proof['source'],'row'=>$proof['row']];
        if($proof['source']==='bsky')$ids[]=(string)($proof['row']['bsky_uri']??'');
    }
    $twins=ap_masto_trend_status_twin_map($ids);
    foreach($twins as $noteId)$entries[]=['source'=>'outbox','row'=>['id'=>$noteId]];
    $canonical=ap_masto_trend_status_canonical_rows(array_merge($entries,array_values($nestedEntries)));
    $policy=ap_masto_trend_tag_policy_snapshot(0);
    if($canonical===null||$policy===null)return null;
    try {
        $currentRows=ap_search_local_indexing_rows();if($currentRows===null)return null;$bsky=[];
        foreach(array_chunk(array_values(array_unique($ids)),200) as $batch) {
            $q=ap_db()->prepare('SELECT * FROM bsky_posts WHERE bsky_uri IN ('.implode(',',array_fill(0,count($batch),'?')).')');$q->execute($batch);
            foreach($q->fetchAll()?:[] as $row)$bsky[(string)$row['bsky_uri']]=$row;
        }
        $fallback=[];$fallbackUris=[];foreach($entries as $entry){$uri=rtrim((string)($entry['row']['object_id']??''),'/');if($uri!==''&&!isset($canonical['events'][$uri])&&isset($canonical['mentions'][$uri]))$fallbackUris[$uri]=true;}
        foreach(array_chunk(array_keys($fallbackUris),200) as $batch){$marks=implode(',',array_fill(0,count($batch),'?'));$q=ap_db()->prepare("SELECT * FROM (SELECT events.*,ROW_NUMBER() OVER(PARTITION BY object_id ORDER BY id DESC) AS latest FROM events WHERE object_id IN ($marks) AND type='Announce' AND ((summary IS NOT NULL AND summary!='') OR (media_urls IS NOT NULL AND media_urls!='' AND media_urls!='[]'))) selected_announcer WHERE latest=1");$q->execute($batch);foreach($q->fetchAll()?:[] as $row)$fallback[rtrim((string)$row['object_id'],'/')]=$row;}
        $originRows=[];foreach(ap_masto_trend_tag_current_rows(array_values($origins)) as $entry)$originRows[(string)$entry['row']['id']]=$entry['row'];foreach($fallback as $row)$originRows[(string)$row['id']]=$row;
        return ['canonical'=>$canonical,'policy'=>$policy,'index'=>$currentRows,'bsky'=>$bsky,'announcers'=>$originRows,'fallback_announces'=>$fallback,'twins'=>$twins];
    }catch(Throwable $e){return null;}
}

function ap_masto_trend_status_world_items(array $items, ?array $facts = null): array
{
    $facts??=ap_masto_trend_status_current($items);if($facts===null)return [];
    $out=[];
    foreach($items as $item) {
        $proof=$item['_vaak_trend_source']??null;
        if(!is_array($proof)||!is_array($proof['row']??null))continue;
        $row=$proof['row'];$source=$proof['source']??'';$uri=rtrim((string)($item['uri']??''),'/');
        $announcer=$proof['announcer']??null;
        if(is_array($announcer)){
            $origin=$facts['announcers'][(string)($announcer['id']??'')]??null;
            if(!is_array($origin))continue;
            $originCanonical=ap_masto_trend_tag_source_actor($origin,'event',$facts['index'],$facts['canonical']);
            $originActor=ap_search_canonical_actor((string)($origin['actor_id']??''));
            if($originCanonical===null||$originActor===''||!ap_search_indexing_allowed($originActor,0,$facts['index'])||ap_masto_trend_tag_actor_hidden($originActor,$facts['policy'],0))continue;
            $item['trend_actors']=array_values(array_unique(array_merge($item['trend_actors']??[],[$originActor])));
        }
        if($source==='bsky') {
            $current=$facts['bsky'][$row['bsky_uri']??'']??null;
            if(!is_array($current))continue;
            $actor=(string)($current['author_did']??'');
        }else {
            $actor=ap_masto_trend_tag_source_actor($row,$source,$facts['index'],$facts['canonical']);
            $current=$facts['canonical']['events'][$uri]??$facts['canonical']['mentions'][$uri]??null;
            if($actor===null||!is_array($current))continue;
            $local=$facts['canonical']['outbox'][$uri]??null;
            if(is_array($local)&&ap_muted_words_normalize_haystack((string)($local['content']??''))!==ap_muted_words_normalize_haystack((string)($current['summary']??$current['content']??'')))continue;
        }
        if($actor===''||ap_masto_trend_tag_actor_hidden($actor,$facts['policy'],0))continue;
        if(ap_masto_trend_status_fingerprint($current)!==ap_masto_trend_status_fingerprint($row)) {
            $freshSource=$source==='bsky'?'bsky':(isset($facts['canonical']['events'][$uri])?'event':'mention');
            $fresh=ap_masto_trend_status_map_current($current,$freshSource);if(!is_array($fresh))continue;
            if(is_array($fresh['reblog']??null))$fresh=$fresh['reblog'];
            foreach(['reblogs_count','favourites_count','replies_count'] as $key)$fresh[$key]=max((int)($fresh[$key]??0),(int)($item[$key]??0));
            $fresh['_vaak_trend_source']=['source'=>$freshSource,'row'=>$current];if(is_array($announcer))$fresh['_vaak_trend_source']['announcer']=$announcer;
            // This freshly painted actual row, not the older body, owns the proof.
            $repainted=ap_masto_trend_status_world_items([$fresh]);
            if($repainted!==[])$out[]=$repainted[0];
            continue;
        }
        if (!ap_masto_trend_status_nested_current($item,$facts)) continue;
        if($source==='bsky'){
            $twinId=(string)(($facts['twins'][(string)($row['bsky_uri']??'')]??''));
            if($twinId!==''){
                $local=$facts['canonical']['outbox'][rtrim($twinId,'/')]??null;
                if(ap_masto_trend_status_twin_blocked(is_array($local)?$local:null))continue;
            }
        }
        if(!ap_masto_trend_status_listable($item))continue;
        $out[]=$item;
    }
    return $out;
}

function ap_masto_trend_status_nested_current(array &$item,array $facts,int $depth=0,bool $child=false): bool
{
    if($depth>16)return false;
    $uri=rtrim((string)($item['uri']??''),'/');
    if($child&&$uri!=='') {
        $row=$facts['bsky'][$uri]??$facts['canonical']['events'][$uri]??$facts['canonical']['mentions'][$uri]??null;
        if(!is_array($row))return false;
        $source=isset($facts['bsky'][$uri])?'bsky':(isset($facts['canonical']['events'][$uri])?'event':'mention');
        $actor=ap_masto_trend_tag_source_actor($row,$source,$facts['index'],$facts['canonical']);
        if($actor===null||ap_masto_trend_tag_actor_hidden($actor,$facts['policy'],0))return false;
        $fresh=ap_masto_trend_status_map_current($row,$source);
        if(!is_array($fresh))return false;
        if(is_array($fresh['reblog']??null))$fresh=$fresh['reblog'];
        $changed=false;
        foreach(['content','spoiler_text','media_attachments','poll'] as $key)
            if(($fresh[$key]??null)!==($item[$key]??null))$changed=true;
        $freshActor=(string)($fresh['account']['uri']??$fresh['account']['url']??'');
        $paintedActor=(string)($item['account']['uri']??$item['account']['url']??'');
        if($freshActor!==$paintedActor||($fresh['vaak_ask']['question']??null)!==($item['vaak_ask']['question']??null))$changed=true;
        if($changed){$item=$fresh;$freshFacts=ap_masto_trend_status_current([$fresh]);if($freshFacts===null)return false;$facts=$freshFacts;}

    }
    foreach(['quote','reblog','quoted_status','status','vaak_quote_preview'] as $key)
        if(is_array($item[$key]??null)&&!ap_masto_trend_status_nested_current($item[$key],$facts,$depth+1,true))return false;
    return true;
}

function ap_masto_trend_status_map_current(array $row,string $source): ?array
{
    if($source==='bsky') {
        $raw=json_decode((string)($row['raw_json']??''),true);
        if(!is_array($raw))return null;
        $mapped=ap_masto_bsky_trend_status(is_array($raw['post']??null)?$raw['post']:$raw);
        return is_array($mapped)?ap_masto_trend_status_world_metadata($mapped):null;
    }
    $had=array_key_exists('vaak_trend_selected_mapper_cache_only',$GLOBALS);$prior=$GLOBALS['vaak_trend_selected_mapper_cache_only']??null;
    $GLOBALS['vaak_trend_selected_mapper_cache_only']=true;
    try {$mapped=$source==='mention'?ap_masto_status_from_mention($row):ap_masto_status_from_event($row);return is_array($mapped)?ap_masto_trend_status_world_metadata($mapped):null;}
    finally {if($had)$GLOBALS['vaak_trend_selected_mapper_cache_only']=$prior;else unset($GLOBALS['vaak_trend_selected_mapper_cache_only']);}
}

function ap_masto_trend_status_candidate_batch(array $entries,array $skipUris = []): iterable
{
    $proofItems=[];
    foreach($entries as $entry) {
        $row=$entry['row'];$source=$entry['source'];
        if($source==='event'&&($row['type']??'')==='Announce')$entry['announcer']=$row;
        $proofItems[]=['uri'=>$source==='bsky'?($row['bsky_uri']??''):($row['object_id']??''),'_vaak_trend_source'=>$entry];
    }
    $facts=ap_masto_trend_status_current($proofItems);if($facts===null)return [];
    $items=[];
    foreach($entries as $entry) {
        $source=$entry['source'];$row=$entry['row'];$uri=rtrim((string)($source==='bsky'?($row['bsky_uri']??''):($row['object_id']??'')),'/');
        if($source==='bsky')$row=$facts['bsky'][$uri]??null;
        else {
            $row=$facts['canonical']['events'][$uri]??$facts['canonical']['mentions'][$uri]??null;
            $source=isset($facts['canonical']['events'][$uri])?'event':'mention';
        }
        if(!is_array($row)||isset($skipUris[$uri]))continue;
        $actor=ap_masto_trend_tag_source_actor($row,$source,$facts['index'],$facts['canonical']);
        if($actor===null||ap_masto_trend_tag_actor_hidden($actor,$facts['policy'],0))continue;
        $status=ap_masto_trend_status_map_current($row,$source);if(!is_array($status))continue;
        if(is_array($status['reblog']??null))$status=$status['reblog'];
        $status['_vaak_trend_source']=['source'=>$source,'row'=>$row];
        if($entry['source']==='event'&&($entry['row']['type']??'')==='Announce')$status['_vaak_trend_source']['announcer']=$entry['row'];
        elseif($entry['source']==='event'&&isset($facts['fallback_announces'][$uri]))$status['_vaak_trend_source']['announcer']=$facts['fallback_announces'][$uri];
        $nested=false;foreach(['quote','reblog','vaak_quote_preview'] as $key)if(is_array($status[$key]??null))$nested=true;
        // Ordinary roots share the cohort snapshot; only actual selected nested
        // containers need a fresh bounded child projection before yielding.
        $admitted=ap_masto_trend_status_world_items([$status],$nested?null:$facts);
        if($admitted!==[])yield $admitted[0];
    }
}

function ap_masto_trend_status_world_metadata(array $item): array
{
    foreach(['favourited','reblogged','bookmarked','muted'] as $key)if(array_key_exists($key,$item))$item[$key]=false;
    if(is_array($item['poll']??null)){$item['poll']['voted']=false;$item['poll']['own_votes']=null;}
    if(is_array($item['bsky_post']??null)) {
        $strip=static function(array $node) use (&$strip):array {unset($node['viewer']);foreach($node as &$value)if(is_array($value))$value=$strip($value);unset($value);return $node;};
        $item['bsky_post']=$strip($item['bsky_post']);
    }
    foreach(['quote','reblog','quoted_status','status','vaak_quote_preview'] as $key)if(is_array($item[$key]??null))$item[$key]=ap_masto_trend_status_world_metadata($item[$key]);
    return $item;
}

function ap_masto_trend_ensure_bsky_viewer(): bool
{
    if (function_exists('ap_bsky_viewer_for_owner')) {
        return true;
    }
    $lib = __DIR__ . '/ap-bsky.php';
    if (!is_file($lib)) {
        return false;
    }
    try {
        require_once $lib;
    } catch (Throwable $e) {
        return false;
    }
    return function_exists('ap_bsky_viewer_for_owner');
}

function ap_masto_trend_status_owner_metadata(array $item,int $ownerUserId,int $depth=0): array
{
    if($depth>16||$ownerUserId<1)return ap_masto_trend_status_world_metadata($item);
    $memoHad=array_key_exists('ap_masto_flag_memo',$GLOBALS);$memoPrior=$GLOBALS['ap_masto_flag_memo']??null;unset($GLOBALS['ap_masto_flag_memo']);
    try {
    $id=(string)($item['id']??'');$uri=(string)($item['uri']??$item['url']??'');
    if($id!==''||$uri!=='') {
        $item['favourited']=ap_masto_status_is_favourited($id,$ownerUserId,$uri!==''?$uri:null);
        $item['bookmarked']=ap_masto_status_is_bookmarked($id,$ownerUserId,$uri!==''?$uri:null);
        $item['reblogged']=$id!==''&&ap_masto_status_is_reblogged($id,$ownerUserId);
        if(is_array($item['poll']??null)) {
            $item['poll']['voted']=false;$item['poll']['own_votes']=null;
            try {
                $q=ap_db()->prepare('SELECT voters_json FROM masto_polls WHERE note_id=?');$q->execute([$uri]);$voters=json_decode((string)$q->fetchColumn(),true);
                $actor=ap_db_owner_actor_id_for_user_id($ownerUserId);
                if($actor!==''&&is_array($voters)&&(in_array($actor,$voters,true)||in_array($actor.'/', $voters,true))){$item['poll']['voted']=true;$item['poll']['own_votes']=[];}
            }catch(Throwable $e){/* Same unavailable-poll fallback as ordinary PHP cards. */}
        }
        if(is_array($item['bsky_post']??null)&&str_starts_with($uri,'at://')) {
            try {
                // Cache hits skip the rebuild that used to load ap-bsky.php, so this
                // call fataled for signed-in clients whenever a Bluesky post was trending.
                if (!ap_masto_trend_ensure_bsky_viewer()) {
                    unset($item['bsky_post']['viewer']);
                } else {
                    $q=ap_db()->prepare('SELECT raw_json FROM bsky_posts WHERE bsky_uri=?');$q->execute([$uri]);$raw=json_decode((string)$q->fetchColumn(),true);$post=is_array($raw['post']??null)?$raw['post']:$raw;
                    $viewer=is_array($post['viewer']??null)?array_intersect_key($post['viewer'],array_flip(['like','repost'])):[];
                    $item['bsky_post']['viewer']=ap_bsky_viewer_for_owner($viewer,$ownerUserId,$uri);
                }
            } catch (Throwable $e) {
                unset($item['bsky_post']['viewer']);
            }
        }
    }
    foreach(['quote','reblog','quoted_status','status','vaak_quote_preview'] as $key)if(is_array($item[$key]??null))$item[$key]=ap_masto_trend_status_owner_metadata($item[$key],$ownerUserId,$depth+1);
    return $item;
    } catch (Throwable $e) {
        return ap_masto_trend_status_world_metadata($item);
    } finally {if($memoHad)$GLOBALS['ap_masto_flag_memo']=$memoPrior;else unset($GLOBALS['ap_masto_flag_memo']);}
}

function ap_masto_trend_status_public_items(array $items): array
{
    foreach($items as &$item)unset($item['_vaak_trend_source']);unset($item);return $items;
}

function ap_masto_trend_status_canonical_rows(array $entries): ?array
{
    $uris=[];
    foreach ($entries as $entry) {
        if ($entry['source']==='bsky') continue;
        $row=$entry['row'];
        $uri=rtrim((string)($entry['source']==='outbox'?($row['id']??''):($row['object_id']??'')),'/');
        if ($uri!=='') $uris[$uri]=true;
    }
    $out=['events'=>[],'mentions'=>[],'outbox'=>[]];
    try {
        foreach (array_chunk(array_keys($uris),200) as $batch) {
            $refs=[];foreach($batch as $uri){$refs[]=$uri;$refs[]=$uri.'/';}
            $marks=implode(',',array_fill(0,count($refs),'?'));
            $sql="SELECT * FROM (SELECT e.*,
                ROW_NUMBER() OVER(PARTITION BY rtrim(object_id,'/') ORDER BY id DESC) AS latest
                FROM events e WHERE object_id IN ($marks)
                AND (type IN ('Create','Update','Delete','Tombstone') OR (type IN ('Quote','QuotePost')
                AND NOT EXISTS(SELECT 1 FROM events n WHERE n.object_id IN (rtrim(e.object_id,'/'),rtrim(e.object_id,'/')||'/') AND n.type IN ('Create','Update'))))) current_source WHERE latest=1";
            $st=ap_db()->prepare($sql);$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['events'][rtrim((string)$row['object_id'],'/')]=$row;
            $st=ap_db()->prepare("SELECT * FROM (SELECT mentions.*,
                ROW_NUMBER() OVER(PARTITION BY rtrim(object_id,'/') ORDER BY id DESC) AS latest
                FROM mentions WHERE object_id IN ($marks)) current_source WHERE latest=1");$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['mentions'][rtrim((string)$row['object_id'],'/')]=$row;
            $st=ap_db()->prepare("SELECT * FROM outbox_notes WHERE id IN ($marks)");$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['outbox'][rtrim((string)$row['id'],'/')]=$row;
        }
        return $out;
    } catch(Throwable $e) { return null; }
}

function ap_masto_trend_tag_canonical_rows(array $entries): ?array
{
    $uris=[];
    foreach ($entries as $entry) {
        if ($entry['source']==='bsky') continue;
        $row=$entry['row'];
        $uri=rtrim((string)($entry['source']==='outbox'?($row['id']??''):($row['object_id']??'')),'/');
        if ($uri!=='') $uris[$uri]=true;
    }
    $out=['events'=>[],'mentions'=>[],'outbox'=>[]];
    try {
        foreach (array_chunk(array_keys($uris),200) as $batch) {
            $refs=[];foreach($batch as $uri){$refs[]=$uri;$refs[]=$uri.'/';}
            $marks=implode(',',array_fill(0,count($refs),'?'));
            $sql="SELECT * FROM (SELECT object_id,actor_id,visibility,type,action_taken,summary,spoiler_text,
                ROW_NUMBER() OVER(PARTITION BY rtrim(object_id,'/') ORDER BY id DESC) AS latest
                FROM events e WHERE object_id IN ($marks)
                AND (type IN ('Create','Update','Delete','Tombstone') OR (type IN ('Quote','QuotePost')
                AND NOT EXISTS(SELECT 1 FROM events n WHERE n.object_id IN (rtrim(e.object_id,'/'),rtrim(e.object_id,'/')||'/') AND n.type IN ('Create','Update'))))) current_source WHERE latest=1";
            $st=ap_db()->prepare($sql);$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['events'][rtrim((string)$row['object_id'],'/')]=$row;
            $st=ap_db()->prepare("SELECT * FROM (SELECT mentions.*,
                ROW_NUMBER() OVER(PARTITION BY rtrim(object_id,'/') ORDER BY id DESC) AS latest
                FROM mentions WHERE object_id IN ($marks)) current_source WHERE latest=1");$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['mentions'][rtrim((string)$row['object_id'],'/')]=$row;
            $st=ap_db()->prepare("SELECT id,visibility,content,raw_create_json FROM outbox_notes WHERE id IN ($marks)");$st->execute($refs);
            foreach($st->fetchAll()?:[] as $row)$out['outbox'][rtrim((string)$row['id'],'/')]=$row;
        }
        return $out;
    } catch(Throwable $e) { return null; }
}

function ap_masto_trend_tag_source_actor(array $row, string $source, array $currentRows, array $canonical): ?string
{
    if ($source==='bsky') return trim((string)($row['author_did']??''))?:null;
    if (strtolower((string)($row['visibility']??''))!=='public'
        || !empty($row['deleted_at']) || ($row['action_taken']??'')==='deleted') return null;
    $uri=rtrim((string)($source==='outbox'?($row['id']??''):($row['object_id']??'')),'/');
    if ($uri==='') return null;
    $local=$canonical['outbox'][$uri]??null;
    if ($source==='outbox' || preg_match('#^https://mkultra\.monster/users/[^/]+/notes/#',$uri)) {
        if(!is_array($local)) return null;
        $latest=$local;$actor=explode('/notes/',$uri,2)[0];
    } else {
        $latest=$canonical['events'][$uri]??$canonical['mentions'][$uri]??null;
        $actor=ap_search_canonical_actor((string)($latest['actor_id']??''));
        if(is_array($latest)&&(($latest['action_taken']??'')==='deleted'||in_array($latest['type']??'',['Delete','Tombstone'],true)))return null;
        // A durable local twin overrides the remote source audience too.
        if(is_array($local)) $latest=$local;
    }
    if(!is_array($latest)||strtolower((string)($latest['visibility']??''))!=='public'
        || !empty($latest['deleted_at']) || ($latest['action_taken']??'')==='deleted'
        || in_array($latest['type']??'',['Delete','Tombstone'],true)) return null;
    return $actor!==''&&ap_search_indexing_allowed($actor,0,$currentRows)?$actor:null;
}

function ap_masto_trend_tag_policy_snapshot(int $ownerUserId): ?array
{
    try {
        $out=['server'=>[],'personal'=>[],'words'=>[]];
        $out['server']=ap_db()->query('SELECT scope,value,kind FROM ap_blocks')->fetchAll()?:[];
        if($ownerUserId>0) {
            $st=ap_db()->prepare('SELECT scope,value FROM ap_user_blocks WHERE owner_user_id=?');$st->execute([$ownerUserId]);$out['personal']=$st->fetchAll()?:[];
            $st=ap_db()->prepare('SELECT actor_id FROM ap_mutes WHERE owner_user_id=?');$st->execute([$ownerUserId]);
            foreach($st->fetchAll()?:[] as $row)$out['personal'][]=['scope'=>'actor','value'=>$row['actor_id']];
            $st=ap_db()->prepare('SELECT phrase FROM ap_muted_words WHERE owner_user_id=?');$st->execute([$ownerUserId]);
            foreach($st->fetchAll()?:[] as $row){$phrase=mb_strtolower(trim((string)$row['phrase']),'UTF-8');if($phrase!=='')$out['words'][]=$phrase;}
        }
        foreach(['server','personal'] as $scope) foreach($out[$scope] as &$row) {
            if(($row['scope']??'')==='actor') {
                $value=rtrim((string)($row['value']??''),'/');
                $row['refs']=array_values(array_unique(array_merge(ap_actor_moderation_aliases($value),ap_moderation_syntactic_refs($value))));
            }
        }
        unset($row);
        $out['rules']=[];
        foreach(['server','personal'] as $scope) {
            $rules=['actors'=>[],'muted_actors'=>[],'domains'=>[]];
            foreach($out[$scope] as $row) {
                if(($row['scope']??'')==='domain') {
                    $domain=strtolower((string)($row['value']??''));if($domain!=='')$rules['domains'][$domain]=true;
                } elseif(($row['scope']??'')==='actor') {
                    $field=$scope==='server'&&($row['kind']??'')==='mute'?'muted_actors':'actors';
                    foreach($row['refs']??[] as $ref){$ref=rtrim((string)$ref,'/');if($field==='muted_actors')$ref=strtolower($ref);if($ref!=='')$rules[$field][$ref]=true;}
                }
            }
            $out['rules'][$scope]=$rules;
        }
        return $out;
    } catch(Throwable $e) { return null; }
}

function ap_masto_trend_tag_words_hidden(array $phrases,string ...$texts): bool
{
    $hay=[];foreach($texts as $text){$n=ap_muted_words_normalize_haystack($text);if($n!=='')$hay[]=$n;}
    $hay=implode(' ',$hay);
    foreach($phrases as $phrase)if($phrase!==''&&mb_strpos($hay,$phrase,0,'UTF-8')!==false)return true;
    return false;
}

function ap_masto_trend_tag_actor_hidden(string $actor,array $policy,int $ownerUserId): bool
{
    $refs=[];foreach(ap_search_actor_ref_list($actor) as $ref)$refs=array_merge($refs,ap_moderation_syntactic_refs($ref));
    if($refs===[])return false;
    $muteRefs=$refs;
    if(preg_match('~/(?:ap/)?(did:plc:[a-z0-9]+)~i',$actor,$m))$muteRefs=array_merge($muteRefs,ap_moderation_syntactic_refs($m[1]));
    // The existing actor helper checks each syntactic alias, including DID's
    // bsky.app profile host; a bare DID's empty host alone is insufficient.
    $hosts=[];foreach($refs as $ref){$host=parse_url($ref,PHP_URL_HOST);if(is_string($host)&&$host!=='')$hosts[strtolower($host)]=true;}
    foreach(['server','personal'] as $scope) {
        if($scope==='personal'&&($ownerUserId<1||ap_search_refs_are_self($refs,'',$ownerUserId)))continue;
        $rules=$policy['rules'][$scope];
        foreach(array_keys($hosts) as $host) {
            $parts=explode('.',$host);
            for($i=0;$i<count($parts);$i++)if(isset($rules['domains'][implode('.',array_slice($parts,$i))]))return true;
        }
        foreach($refs as $ref)if(isset($rules['actors'][rtrim($ref,'/')]))return true;
        if($scope==='server')foreach($muteRefs as $ref)if(isset($rules['muted_actors'][strtolower(rtrim($ref,'/'))]))return true;
    }
    return false;
}

function ap_masto_trend_source_downrank_ref_set(int $ownerUserId): ?array
{
    if ($ownerUserId < 1) {
        return [];
    }
    try {
    $set = [];
    $now = time();
    $preference = ap_db()->prepare('SELECT COALESCE(p.downranking_enabled, 1) FROM ap_users u LEFT JOIN actor_profile p ON p.actor_key = u.actor_key WHERE u.id = ?');
    $preference->execute([$ownerUserId]);
    $temporaryEnabled = (bool) $preference->fetchColumn();
    if ($temporaryEnabled) $set['__terms'] = true;
    $temporary=[];
    if($temporaryEnabled){$query=ap_db()->prepare('SELECT actor_id,suppressed_until FROM ap_home_suppression WHERE owner_user_id=?');$query->execute([$ownerUserId]);foreach($query->fetchAll()?:[] as $item)$temporary[(string)$item['actor_id']]=['until'=>strtotime((string)$item['suppressed_until'])?:0];}
    foreach ($temporary as $actor => $row) {
        if ((int) ($row['until'] ?? 0) <= $now) {
            continue;
        }
        $refs = ap_masto_trend_actor_refs((string) $actor);
        foreach ($refs as $ref) {
            $ref = strtolower(rtrim((string) $ref, '/'));
            if ($ref !== '' && !ctype_digit($ref)) {
                $set[$ref] = true;
            }
        }
    }
    // Read the current manual choices directly; never inherit a cached HTML decision.
    $st = ap_db()->prepare('SELECT actor_id FROM ap_deprioritized_actors WHERE owner_user_id = ?');
    $st->execute([$ownerUserId]);
    foreach ($st->fetchAll() ?: [] as $row) {
        foreach (ap_masto_trend_actor_refs((string) ($row['actor_id'] ?? '')) as $ref) {
            $ref = rtrim((string) $ref, '/');
            if ($ref !== '' && !ctype_digit($ref)) $set['manual:' . $ref] = true;
        }
    }
    return $set;
    }catch(Throwable $e){return null;}
}

/**
 * Trending score for one tag from 7 days of history (index 0 = today).
 *
 * Counts people, not posts: each account adds 1, plus 0.25 for a second post
 * the same day, and nothing after that. Posts with no known account count
 * like separate people. The tag is then compared with its own usual level:
 * (today + half of yesterday) against the daily mean of days 2-6, as
 * (current - baseline) / sqrt(baseline + 1). A tag that is always busy no
 * longer stays pinned, one account repeating a tag cannot outrank several
 * people, and a new tag several people pick up today rises fastest.
 * Twitter describes trends the same way (velocity above a topic's normal
 * level, by distinct accounts); this is a fresh formula, not their code.
 *
 * @param list<int> $uses posts per day
 * @param list<array<string,int>> $accounts per day: account => posts that day
 */
function ap_masto_trend_tag_score(array $uses, array $accounts): float
{
    $activity = [];
    $people = 0;
    for ($i = 0; $i < 7; $i++) {
        $dayAccounts = is_array($accounts[$i] ?? null) ? $accounts[$i] : [];
        $known = 0;
        $value = 0.0;
        foreach ($dayAccounts as $posts) {
            $posts = max(1, (int) $posts);
            $known += $posts;
            $value += 1.0 + ($posts >= 2 ? 0.25 : 0.0);
        }
        $value += max(0, (int) ($uses[$i] ?? 0) - $known);
        $activity[$i] = $value;
        if ($i <= 1) {
            $people += count($dayAccounts);
        }
    }
    $current = $activity[0] + (0.5 * $activity[1]);
    $baseline = ($activity[2] + $activity[3] + $activity[4] + $activity[5] + $activity[6]) / 5.0;
    if ($current <= 0.0) {
        // Only older use: keep it listed, below anything active now.
        return 0.01 * $baseline;
    }
    $score = (($current - $baseline) / sqrt($baseline + 1.0)) + (0.1 * $current);
    if ($people < 2) {
        // One person talking to themselves is not a trend yet.
        $score *= 0.25;
    }
    // Stay above the older-use tier even when below baseline.
    return max(0.05, $score + 0.05);
}

function ap_masto_trend_tags_recount(array $sources, int $ownerUserId = 0): array
{
    // dayIndex 0 = today … 6 = 6 days ago
    $dayStart = (int) (floor(time() / 86400) * 86400);
    /** @var array<string,array{uses:list<int>,accounts:list<array<string,int>>}> $stats */
    $stats = [];

    $ingest = static function (string $text, int $ts, string $accountKey) use (&$stats, $dayStart): void {
        if ($text === '' || $ts <= 0) {
            return;
        }
        $dayIdx = (int) floor(($dayStart - (int) (floor($ts / 86400) * 86400)) / 86400);
        if ($dayIdx < 0 || $dayIdx > 6) {
            return;
        }
        if (!preg_match_all('/#([\p{L}\p{N}_]{2,100})/u', $text, $m)) {
            return;
        }
        $seenInPost = [];
        foreach ($m[1] as $tag) {
            $key = mb_strtolower($tag);
            if ($key === '' || isset($seenInPost[$key])) {
                continue;
            }
            // Skip ultra-common spammy short tags and number-only "tags" (#039, #2026)
            if (in_array($key, ['nsfw', 'cw'], true) || ap_masto_trend_tag_is_numeric($key)) {
                continue;
            }
            $seenInPost[$key] = true;
            if (!isset($stats[$key])) {
                $stats[$key] = [
                    'uses' => [0, 0, 0, 0, 0, 0, 0],
                    'accounts' => [[], [], [], [], [], [], []],
                ];
            }
            $stats[$key]['uses'][$dayIdx]++;
            if ($accountKey !== '') {
                // Posts per account, so one account repeating a tag can be capped.
                $stats[$key]['accounts'][$dayIdx][$accountKey] = (int) ($stats[$key]['accounts'][$dayIdx][$accountKey] ?? 0) + 1;
            }
        }
    };

    $viewer = $ownerUserId > 0 ? ap_auth_user_by_id($ownerUserId) : null;
    if ($ownerUserId > 0 && (!is_array($viewer) || (int) ($viewer['id'] ?? 0) !== $ownerUserId || !empty($viewer['disabled_at']))) return [];
    $currentRows = ap_search_local_indexing_rows();
    if ($currentRows === null) return [];
    $downrankRefs = $ownerUserId > 0 ? ap_masto_trend_source_downrank_ref_set($ownerUserId) : [];
    if($downrankRefs===null)return [];
    $entries=ap_masto_trend_tag_current_rows($sources);
    $canonical=ap_masto_trend_tag_canonical_rows($entries);
    if($canonical===null) return [];
    $policy=ap_masto_trend_tag_policy_snapshot($ownerUserId);
    if($policy===null)return [];
    foreach ($entries as $entry) {
        $row = $entry['row']; $source = $entry['source'];
        if ($source === 'outbox') {
            $raw = json_decode((string) ($row['raw_create_json'] ?? ''), true);
            $row['spoiler_text'] = is_array($raw) && is_array($raw['object'] ?? null) ? (string) ($raw['object']['summary'] ?? '') : '';
        }
        $text = (string) ($row[$source === 'event' ? 'summary' : ($source === 'bsky' ? 'text' : 'content')] ?? '');
        if ($source === 'event') $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($source === 'outbox') $text = strip_tags($text);
        // Text-only prefilter does not authorize any contributing source.
        if (!preg_match('/#[\p{L}\p{N}_]{2,100}/u', $text)) continue;
        // Personal word matching stays strict even for an own contribution.
        if ($ownerUserId > 0 && ap_masto_trend_tag_words_hidden($policy['words'],$text,(string)($row['spoiler_text']??''))) continue;
        $actor = ap_masto_trend_tag_source_actor($row, $source, $currentRows, $canonical);
        if ($actor === null) continue;
        $uri=rtrim((string)($source==='outbox'?($row['id']??''):($row['object_id']??'')),'/');
        $current=$canonical['outbox'][$uri]??$canonical['events'][$uri]??$canonical['mentions'][$uri]??null;
        if($ownerUserId>0&&is_array($current)) {
            $raw=json_decode((string)($current['raw_create_json']??''),true);
            $cw=(string)($current['spoiler_text']??(is_array($raw)?($raw['object']['summary']??''):''));
            if(ap_masto_trend_tag_words_hidden($policy['words'],(string)($current['summary']??$current['content']??''),$cw))continue;
        }
        $sourceActor=$source==='outbox'?$actor:(string)($row['actor_id']??$row['author_did']??$actor);
        // World moderation remains strict even for the viewer's own contribution.
        if(ap_masto_trend_tag_actor_hidden($actor,$policy,$ownerUserId)||ap_masto_trend_tag_actor_hidden($sourceActor,$policy,$ownerUserId))continue;
        $contributor = ['account' => ['uri' => $actor], 'content' => $text, 'spoiler_text' => (string) ($row['spoiler_text'] ?? ''), 'trend_actors' => [$actor,$sourceActor]];
        if ($ownerUserId > 0 && ap_masto_trend_status_is_downranked($contributor, $downrankRefs)) continue;
        $ts = strtotime((string) ($row[$source === 'outbox' ? 'published' : ($source === 'bsky' ? 'published_at' : 'created_at')] ?? '')) ?: 0;
        $ingest($text,$ts,ap_search_canonical_actor($sourceActor));
    }
    if ($ownerUserId > 0) {
        // Nostr counts only in the trends of viewers with a linked npub, and
        // only notes from the keys they follow there (stored for Home).
        if (!function_exists('ap_nostr_trend_tag_notes')) {
            @require_once __DIR__ . '/ap-nostr.php';
        }
        if (function_exists('ap_nostr_trend_tag_notes')) {
            foreach (ap_nostr_trend_tag_notes($ownerUserId, $dayStart - 6 * 86400) as $note) {
                if (ap_masto_trend_tag_words_hidden($policy['words'], $note['content'], $note['cw'])) continue;
                $contributor = ['account' => ['uri' => 'nostr:' . $note['pubkey']], 'content' => $note['content'], 'spoiler_text' => $note['cw'], 'trend_actors' => []];
                if (ap_masto_trend_status_is_downranked($contributor, $downrankRefs)) continue;
                $ingest($note['content'], $note['created_at'], 'nostr:' . $note['pubkey']);
            }
        }
    }

    $scored = [];
    foreach ($stats as $name => $s) {
        $totalUses = array_sum($s['uses']);
        if ($totalUses < 2) {
            continue;
        }
        $scored[$name] = ap_masto_trend_tag_score($s['uses'], $s['accounts']);
    }
    arsort($scored, SORT_NUMERIC);

    $out = [];
    foreach ($scored as $name => $score) {
        $s = $stats[$name];
        $history = [];
        for ($i = 0; $i < 7; $i++) {
            $history[] = [
                'day' => (string) ($dayStart - ($i * 86400)),
                'uses' => (string) (int) $s['uses'][$i],
                'accounts' => (string) count($s['accounts'][$i]),
            ];
        }
        $tagEntity = ap_masto_tag_entity((string) $name, $history, $ownerUserId);
        $contributors = [];
        foreach ($s['accounts'] as $dayAccounts) {
            foreach (array_keys($dayAccounts) as $actor) {
                $contributors[] = $actor;
            }
        }
        $tagEntity['trend_actors'] = array_values(array_unique($contributors));
        $out[] = $tagEntity;
        if (count($out) >= 30) {
            break;
        }
    }
    if ($ownerUserId > 0) {
        $current = ap_auth_user_by_id($ownerUserId);
        if (!is_array($current) || !empty($current['disabled_at']) || (int) ($current['id'] ?? 0) !== $ownerUserId || ($current['actor_id'] ?? '') !== ($viewer['actor_id'] ?? '')) return [];
    }
    return $out;

}

function ap_masto_trend_link_source_window(): array
{
    $since = gmdate('c', (int) (floor(time() / 86400) * 86400) - 6 * 86400);
    $sources = [];
    $queries = [
        'event' => ["SELECT id FROM events WHERE created_at >= ? AND summary IS NOT NULL AND summary != '' AND type IN ('Create','Announce') ORDER BY id DESC LIMIT 3000", 'id'],
        'bsky' => ["SELECT bsky_uri FROM bsky_posts WHERE published_at >= ? AND text IS NOT NULL AND text <> '' ORDER BY indexed_at DESC LIMIT 3000", 'bsky_uri'],
        'mention' => ["SELECT id FROM mentions WHERE deleted_at IS NULL AND created_at >= ? AND content IS NOT NULL ORDER BY id DESC LIMIT 800", 'id'],
        'outbox' => ["SELECT id FROM outbox_notes WHERE published >= ? ORDER BY published DESC LIMIT 400", 'id'],
    ];
    foreach ($queries as $source => [$sql, $key]) {
        try {
            $st = ap_db()->prepare($sql); $st->execute([$since]);
            foreach ($st->fetchAll() ?: [] as $row) $sources[] = ['source' => $source, 'id' => (string) $row[$key]];
        } catch (Throwable $e) {
            // Optional unavailable sources fail closed to no contribution.
        }
    }
    return $sources;
}

function ap_masto_trend_link_current_rows(array $sources): array
{
    if (count($sources) > 7200) return [];
    $defs = [
        'event' => ['events', 'id', 'id,object_id,actor_id,visibility,type,action_taken,summary,spoiler_text,created_at'],
        'mention' => ['mentions', 'id', '*'],
        'outbox' => ['outbox_notes', 'id', 'id,visibility,content,raw_create_json,published'],
        'bsky' => ['bsky_posts', 'bsky_uri', 'bsky_uri,text,published_at,author_did'],
    ];
    $ids = []; $rows = []; $seen = []; $counts = [];
    $caps = ['event' => 3000, 'bsky' => 3000, 'mention' => 800, 'outbox' => 400];
    foreach ($sources as $entry) {
        if (!is_array($entry) || !isset($defs[$entry['source'] ?? '']) || !is_string($entry['id'] ?? null) || $entry['id'] === '') return [];
        $identity = $entry['source'] . ':' . $entry['id'];
        if (isset($seen[$identity]) || ($counts[$entry['source']] ?? 0) >= $caps[$entry['source']]) return [];
        $seen[$identity] = true; $counts[$entry['source']] = ($counts[$entry['source']] ?? 0) + 1;
        $ids[$entry['source']][] = $entry['id'];
    }
    foreach ($ids as $source => $selected) {
        [$table, $key, $columns] = $defs[$source];
        foreach (array_chunk(array_values(array_unique($selected)), 200) as $batch) {
            try {
                $st = ap_db()->prepare("SELECT {$columns} FROM {$table} WHERE {$key} IN (" . implode(',', array_fill(0, count($batch), '?')) . ')');
                $st->execute($batch);
                foreach ($st->fetchAll() ?: [] as $row) $rows[$source][(string) $row[$key]] = $row;
            } catch (Throwable $e) { /* Failed current reads contribute nothing. */ }
        }
    }
    $out = [];
    foreach ($sources as $entry) {
        $row = $rows[$entry['source']][$entry['id']] ?? null;
        if (is_array($row)) $out[] = ['source' => $entry['source'], 'row' => $row];
    }
    return $out;
}

function ap_masto_trend_links_recount(array $sources,int $ownerUserId=0,bool $allowMetadataFetch=false): array
{
    $dayStart = (int) (floor(time() / 86400) * 86400);
    /** @var array<string,array{uses:list<int>,accounts:list<array<string,int>>}> $stats */
    $stats = [];

    $ingest = static function (string $text, int $ts, string $accountKey) use (&$stats, $dayStart): void {
        if ($text === '' || $ts <= 0 || !function_exists('ap_link_preview_extract_all_urls')) {
            return;
        }
        $dayIdx = (int) floor(($dayStart - (int) (floor($ts / 86400) * 86400)) / 86400);
        if ($dayIdx < 0 || $dayIdx > 6) {
            return;
        }
        $urls = ap_link_preview_extract_all_urls($text, true);
        if (!$urls) {
            return;
        }
        $seenInPost = [];
        foreach ($urls as $url) {
            // Skip fediverse status/profile URLs — News wants articles/media sites
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
            $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: ''));
            if ($host === '' || str_ends_with($host, 'mkultra.monster')) {
                continue;
            }
            if (
                str_contains($path, '/users/')
                || str_contains($path, '/@')
                || str_contains($path, '/statuses/')
                || str_contains($path, '/notes/')
                || str_contains($path, '/objects/')
                || str_contains($path, '/activities/')
                || str_contains($path, '/tags/')
                || str_contains($host, 'brid.gy')
            ) {
                continue;
            }
            if (isset($seenInPost[$url])) {
                continue;
            }
            $seenInPost[$url] = true;
            if (!isset($stats[$url])) {
                $stats[$url] = [
                    'uses' => [0, 0, 0, 0, 0, 0, 0],
                    'accounts' => [[], [], [], [], [], [], []],
                ];
            }
            $stats[$url]['uses'][$dayIdx]++;
            if ($accountKey !== '') {
                $stats[$url]['accounts'][$dayIdx][$accountKey] = true;
            }
        }
    };

    $viewer = $ownerUserId > 0 ? ap_auth_user_by_id($ownerUserId) : null;
    if ($ownerUserId > 0 && (!is_array($viewer) || (int) ($viewer['id'] ?? 0) !== $ownerUserId || !empty($viewer['disabled_at']))) return [];
    $currentRows = ap_search_local_indexing_rows();
    if ($currentRows === null) return [];
    $downrankRefs = $ownerUserId > 0 ? ap_masto_trend_source_downrank_ref_set($ownerUserId) : [];
    if($downrankRefs===null)return [];
    if($downrankRefs===null)return [];
    $entries=ap_masto_trend_link_current_rows($sources);
    $canonical=ap_masto_trend_tag_canonical_rows($entries);
    if($canonical===null) return [];
    $policy=ap_masto_trend_tag_policy_snapshot($ownerUserId);
    if($policy===null)return [];
    foreach ($entries as $entry) {
        $row = $entry['row']; $source = $entry['source'];
        if ($source === 'outbox') {
            $raw = json_decode((string) ($row['raw_create_json'] ?? ''), true);
            $row['spoiler_text'] = is_array($raw) && is_array($raw['object'] ?? null) ? (string) ($raw['object']['summary'] ?? '') : '';
        }
        $text = (string) ($row[$source === 'event' ? 'summary' : ($source === 'bsky' ? 'text' : 'content')] ?? '');
        if ($source === 'event') $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($source === 'outbox') $text = strip_tags($text);
        // Text-only prefilter does not authorize any contributing source.
        if(!str_contains(strtolower($text),'https://'))continue;
        // Personal word matching stays strict even for an own contribution.
        if ($ownerUserId > 0 && ap_masto_trend_tag_words_hidden($policy['words'],$text,(string)($row['spoiler_text']??''))) continue;
        $actor = ap_masto_trend_tag_source_actor($row, $source, $currentRows, $canonical);
        if ($actor === null) continue;
        $uri=rtrim((string)($source==='outbox'?($row['id']??''):($row['object_id']??'')),'/');
        $current=$canonical['outbox'][$uri]??$canonical['events'][$uri]??$canonical['mentions'][$uri]??null;
        if($ownerUserId>0&&is_array($current)) {
            $raw=json_decode((string)($current['raw_create_json']??''),true);
            $cw=(string)($current['spoiler_text']??(is_array($raw)?($raw['object']['summary']??''):''));
            if(ap_masto_trend_tag_words_hidden($policy['words'],(string)($current['summary']??$current['content']??''),$cw))continue;
        }
        $sourceActor=$source==='outbox'?$actor:(string)($row['actor_id']??$row['author_did']??$actor);
        // World moderation remains strict even for the viewer's own contribution.
        if(ap_masto_trend_tag_actor_hidden($actor,$policy,$ownerUserId)||ap_masto_trend_tag_actor_hidden($sourceActor,$policy,$ownerUserId))continue;
        $contributor = ['account' => ['uri' => $actor], 'content' => $text, 'spoiler_text' => (string) ($row['spoiler_text'] ?? ''), 'trend_actors' => [$actor,$sourceActor]];
        if ($ownerUserId > 0 && ap_masto_trend_status_is_downranked($contributor, $downrankRefs)) continue;
        $ts = strtotime((string) ($row[$source === 'outbox' ? 'published' : ($source === 'bsky' ? 'published_at' : 'created_at')] ?? '')) ?: 0;
        $ingest($text,$ts,ap_search_canonical_actor($sourceActor));
    }

    $scored = [];
    foreach ($stats as $url => $s) {
        $totalUses = array_sum($s['uses']);
        if ($totalUses < 2) {
            continue;
        }
        $score = 0.0;
        $weights = [20, 8, 3, 1.5, 1, 0.5, 0.25];
        for ($i = 0; $i < 7; $i++) {
            $uses = (int) $s['uses'][$i];
            $accts = count($s['accounts'][$i]);
            $score += $weights[$i] * ($uses + (0.5 * $accts));
        }
        if ((int) $s['uses'][0] > 0) {
            $score *= 1.35;
        }
        $scored[$url] = $score;
    }
    arsort($scored, SORT_NUMERIC);

    $out = [];
    // Deferred ajax trends + 15m cache: warm titles for the sidebar (5) plus a few more.
    $fetchBudget = 8;
    foreach ($scored as $url => $score) {
        $s = $stats[$url];
        $history = [];
        for ($i = 0; $i < 7; $i++) {
            $history[] = [
                'day' => (string) ($dayStart - ($i * 86400)),
                'uses' => (string) (int) $s['uses'][$i],
                'accounts' => (string) count($s['accounts'][$i]),
            ];
        }
        $cached = function_exists('ap_link_preview_cache_get') ? ap_link_preview_cache_get((string) $url) : null;
        $hasOkTitle = is_array($cached)
            && ($cached['status'] ?? '') === 'ok'
            && trim((string) ($cached['title'] ?? '')) !== '';
        // Retry when missing or previously failed (fail rows used to block refetch).
        $allowFetch = $allowMetadataFetch && $fetchBudget > 0 && !$hasOkTitle;
        if ($allowFetch) {
            $fetchBudget--;
        }
        $linkEntity = ap_masto_trends_link_entity((string) $url, $history, $allowFetch);
        $contributors = [];
        foreach ($s['accounts'] as $dayAccounts) {
            foreach (array_keys($dayAccounts) as $actor) {
                $contributors[] = $actor;
            }
        }
        $linkEntity['trend_actors'] = array_values(array_unique($contributors));
        $out[] = $linkEntity;
        if (count($out) >= 20) {
            break;
        }
    }
    if($ownerUserId>0){$current=ap_auth_user_by_id($ownerUserId);if(!is_array($current)||!empty($current['disabled_at'])||(int)($current['id']??0)!==$ownerUserId||($current['actor_id']??'')!==($viewer['actor_id']??''))return [];}
    return $out;
}

/** Digit/underscore-only tags (#039) are not hashtags in VAAK; see the PR #181 linkify rule. */
function ap_masto_trend_tag_is_numeric(string $name): bool
{
    return $name !== '' && preg_match('/^[\p{N}_]+$/u', $name) === 1;
}

/**
 * Drop number-only tags from already cached trend rows.
 *
 * @param array<int,mixed> $items
 * @return list<mixed>
 */
function ap_masto_trend_tags_without_numeric(array $items): array
{
    return array_values(array_filter($items, static fn($tag): bool =>
        !is_array($tag) || !ap_masto_trend_tag_is_numeric((string) ($tag['name'] ?? ''))));
}

function ap_masto_trends_tags(int $limit = 10, int $ownerUserId = 0): array
{
    $limit = max(1, min(30, $limit));
    $cached = ap_masto_trends_cache_get('tags', 1, $ownerUserId);
    if (is_array($cached)) return array_slice(ap_masto_trend_tags_without_numeric($cached), 0, $limit);
    $sources = ap_masto_trend_tag_source_window();
    $items = ap_masto_trend_tags_recount($sources);
    ap_masto_trends_cache_set('tags', $items, $sources);
    return array_slice($ownerUserId > 0 ? ap_masto_trend_tags_recount($sources, $ownerUserId) : $items, 0, $limit);
}

/**
 * Build a Mastodon Trends::Link entity (PreviewCard + history).
 *
 * @param list<array{day:string,uses:string,accounts:string}> $history
 * @return array<string,mixed>
 */


function ap_masto_trends_link_entity(string $url, array $history, bool $allowFetch = false): array
{
    $card = null;
    if (function_exists('ap_link_preview_cache_get')) {
        $cached = ap_link_preview_cache_get($url);
        if (is_array($cached) && ($cached['status'] ?? '') === 'ok') {
            $card = ap_masto_preview_card($cached);
        }
    }
    if ($card === null && $allowFetch && function_exists('ap_link_preview_for_url')) {
        // Bypass a stale "fail" row so trends can retry after redirect/UA fixes.
        try {
            ap_db()->prepare(
                "DELETE FROM link_preview_cards WHERE url = ? AND status = 'fail'"
            )->execute([function_exists('ap_link_preview_normalize_url')
                ? ap_link_preview_normalize_url($url)
                : $url]);
        } catch (Throwable $e) {
            // non-fatal
        }
        $fetched = ap_link_preview_for_url($url, true);
        if (is_array($fetched)) {
            $card = ap_masto_preview_card($fetched);
        }
    }
    if ($card === null) {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
        if (str_starts_with(strtolower($host), 'www.')) {
            $host = substr($host, 4);
        }
        $slugTitle = function_exists('ap_link_preview_title_from_url')
            ? ap_link_preview_title_from_url($url)
            : null;
        $card = [
            'url' => $url,
            'title' => $slugTitle !== null && $slugTitle !== ''
                ? $slugTitle
                : ($host !== '' ? $host : $url),
            'description' => '',
            'type' => 'link',
            'author_name' => '',
            'author_url' => '',
            'provider_name' => $host,
            'provider_url' => '',
            'html' => '',
            'width' => 0,
            'height' => 0,
            'image' => null,
            'embed_url' => '',
            'blurhash' => null,
            'language' => null,
            'published_at' => null,
            'authors' => [],
        ];
    }
    $card['history'] = $history;
    return $card;
}

/**
 * Trending links mined from recent local + federated text (7-day window).
 * Powers /api/v1/trends/links and the admin sidebar.
 *
 * @return list<array<string,mixed>> Mastodon Trends::Link entities
 */
function ap_masto_trends_links(int $limit=10,int $ownerUserId=0): array
{
    $limit=max(1,min(20,$limit));
    $cached=ap_masto_trends_cache_get('links',1,$ownerUserId);
    if(is_array($cached))return array_slice($cached,0,$limit);
    $sources=ap_masto_trend_link_source_window();
    $items=ap_masto_trend_links_recount($sources,0,true);
    // Metadata IO can outlive current source/audience/moderation facts.
    $items=ap_masto_trend_links_recount($sources,0,false);
    ap_masto_trends_cache_set('links',$items,$sources);
    return array_slice($ownerUserId>0?ap_masto_trend_links_recount($sources,$ownerUserId):$items,0,$limit);
}

/**
 * Whether an ActivityPub object URL looks like a shareable status (not a Like activity, etc.).
 */


function ap_masto_trends_is_status_object_url(string $objectId): bool
{
    $objectId = rtrim($objectId, '/');
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return false;
    }
    $path = strtolower((string) (parse_url($objectId, PHP_URL_PATH) ?: ''));
    if ($path === '' || str_contains($path, '/activities/') || str_contains($path, '/like/') || str_contains($path, '/emoji')) {
        return false;
    }
    // Prefer known note-ish paths; also allow Lemmy posts and generic objects
    if (
        str_contains($path, '/statuses/')
        || str_contains($path, '/notes/')
        || str_contains($path, '/objects/')
        || str_contains($path, '/post/')
        || str_contains($path, '/comment/')
        || preg_match('#/users/[^/]+/\d+#', $path)
    ) {
        return true;
    }
    // Reject obvious non-status AP collections
    if (str_contains($path, '/followers') || str_contains($path, '/following') || str_contains($path, '/outbox') || str_contains($path, '/inbox')) {
        return false;
    }
    return false;
}

/**
 * Convert cached Bluesky embeds into Mastodon-style media attachments.
 * Search and trends use the lightweight PostView cache, so this must remain
 * cache-only and tolerate both AppView and compact record shapes.
 *
 * @return list<array<string,mixed>>
 */
/**
 * Prefer a playable animated URL for Bluesky/Tenor/Klipy/Giphy GIF embeds.
 *
 * @return array{url:string,preview_url:string,type:string,mediaType:?string}
 */
function ap_masto_animated_media_from_url(string $url, string $preview = ''): array
{
    $url = trim($url);
    $preview = trim($preview);
    $lower = strtolower($url);
    $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
    $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');
    $playUrl = $url;
    $type = 'image';
    $mediaType = null;

    // Klipy: .gif?mp4=ID → sibling /ID.mp4 is the looping video.
    if (str_contains($lower, 'klipy.com') && $query !== ''
        && preg_match('/(?:^|&)mp4=([^&]+)/i', $query, $m)) {
        $dir = preg_replace('~/[^/]+$~', '/', (string) (parse_url($url, PHP_URL_PATH) ?? '')) ?: '/';
        $host = (string) (parse_url($url, PHP_URL_SCHEME) ?? 'https') . '://'
            . (string) (parse_url($url, PHP_URL_HOST) ?? 'static.klipy.com');
        $mp4Id = rawurldecode($m[1]);
        if ($mp4Id !== '') {
            $playUrl = $host . $dir . rawurlencode($mp4Id) . '.mp4';
            $type = 'gifv';
            $mediaType = 'video/mp4';
            if ($preview === '' || !str_starts_with($preview, 'https://')) {
                $preview = $url;
            }
            return [
                'url' => $playUrl,
                'preview_url' => $preview,
                'type' => $type,
                'mediaType' => $mediaType,
            ];
        }
    }

    if (str_ends_with($path, '.gif')
        || str_contains($lower, 'tenor.com')
        || str_contains($lower, 'giphy.com')
        || str_contains($lower, 'klipy.com')) {
        $type = 'gifv';
        $mediaType = str_ends_with($path, '.gif') ? 'image/gif' : 'image/gif';
        // Prefer a same-path .mp4 sibling when the host serves one (Klipy/Tenor-ish).
        if (str_ends_with($path, '.gif')) {
            $mp4Sibling = preg_replace('/\.gif$/i', '.mp4', $url);
            if (is_string($mp4Sibling) && $mp4Sibling !== $url && str_contains($lower, 'klipy.com')) {
                $playUrl = preg_replace('/\?.*$/', '', $mp4Sibling) ?? $mp4Sibling;
                $mediaType = 'video/mp4';
                if ($preview === '') {
                    $preview = $url;
                }
            }
        }
    }

    return [
        'url' => $playUrl,
        'preview_url' => str_starts_with($preview, 'https://') ? $preview : $url,
        'type' => $type,
        'mediaType' => $mediaType,
    ];
}

/**
 * Add media and the quoted post to a Bluesky like/repost notification status
 * from the durable bsky_posts cache (no AppView call at paint time). A like on
 * a quote post then shows the quote post's media and the quoted post with its
 * media, like the timeline card does.
 *
 * @param array<string,mixed> $status
 * @return array<string,mixed>
 */
function ap_masto_notif_bsky_subject_enrich(array $status, string $subjectUrl, int $ownerUserId = 0): array
{
    $hasMedia = is_array($status['media_attachments'] ?? null) && $status['media_attachments'] !== [];
    $hasQuote = is_array($status['quote'] ?? null) && $status['quote'] !== [];
    if (($hasMedia && $hasQuote) || $subjectUrl === '') {
        return $status;
    }
    if (!function_exists('ap_bsky_post_item_by_uri')) {
        $bskyLib = __DIR__ . '/ap-bsky.php';
        if (!is_file($bskyLib)) {
            return $status;
        }
        require_once $bskyLib;
    }
    $at = null;
    if (str_starts_with($subjectUrl, 'https://mkultra.monster/') && function_exists('ap_bsky_crosspost_by_note_id')) {
        $map = ap_bsky_crosspost_by_note_id(rtrim($subjectUrl, '/'));
        $at = is_array($map) ? (string) ($map['bsky_uri'] ?? '') : null;
    } elseif (function_exists('ap_bsky_cached_at_uri_for_web_url')) {
        $at = ap_bsky_cached_at_uri_for_web_url($subjectUrl);
    }
    if (!is_string($at) || !str_starts_with($at, 'at://')) {
        return $status;
    }
    $item = ap_bsky_post_item_by_uri($at);
    $post = is_array($item['post'] ?? null) ? $item['post'] : null;
    if ($post === null) {
        return $status;
    }
    if (!$hasMedia) {
        $media = ap_masto_bsky_media_attachments($post, (string) ($status['id'] ?? $at));
        if ($media !== []) {
            $status['media_attachments'] = $media;
        }
    }
    if (!$hasQuote) {
        $embed = is_array($post['embed'] ?? null) ? $post['embed'] : [];
        $embedType = (string) ($embed['$type'] ?? '');
        $rec = null;
        if (str_contains($embedType, 'recordWithMedia')) {
            $rec = is_array($embed['record']['record'] ?? null) ? $embed['record']['record'] : null;
        } elseif (str_contains($embedType, 'embed.record') || str_contains($embedType, 'record#view')) {
            $rec = is_array($embed['record'] ?? null) ? $embed['record'] : null;
        }
        $qUri = is_array($rec) ? trim((string) ($rec['uri'] ?? '')) : '';
        if ($qUri !== '' && str_starts_with($qUri, 'at://')) {
            // Prefer the full cached quoted post; fall back to the embedded view.
            $qItem = ap_bsky_post_item_by_uri($qUri);
            $qPost = is_array($qItem['post'] ?? null) ? $qItem['post'] : null;
            if ($qPost === null) {
                $value = is_array($rec['value'] ?? null) ? $rec['value'] : [];
                $qEmbeds = is_array($rec['embeds'] ?? null) ? $rec['embeds'] : [];
                $qPost = [
                    'uri' => $qUri,
                    'cid' => (string) ($rec['cid'] ?? ''),
                    'author' => is_array($rec['author'] ?? null) ? $rec['author'] : [],
                    'record' => $value,
                    'embed' => is_array($qEmbeds[0] ?? null) ? $qEmbeds[0] : null,
                    'indexedAt' => (string) ($value['createdAt'] ?? ''),
                ];
            }
            $quoted = ap_masto_bsky_trend_status($qPost);
            if (is_array($quoted)) {
                $status['quote'] = ['state' => 'accepted', 'quoted_status' => $quoted];
            }
        }
    }
    return $status;
}

function ap_masto_bsky_media_attachments(array $post, string $statusId): array
{
    $embed = is_array($post['embed'] ?? null)
        ? $post['embed']
        : (is_array($post['record']['embed'] ?? null) ? $post['record']['embed'] : null);
    if (!is_array($embed)) {
        return [];
    }
    $type = strtolower((string) ($embed['$type'] ?? ''));
    $sources = [$embed];
    if (str_contains($type, 'recordwithmedia') && is_array($embed['media'] ?? null)) {
        $sources[] = $embed['media'];
    }
    $out = [];
    $n = 0;
    $pushImage = static function (array $image) use (&$out, &$n, $statusId): void {
        $url = trim((string) (
            $image['fullsize']
            ?? $image['url']
            ?? $image['thumb']
            ?? $image['thumbnail']
            ?? ''
        ));
        if (!str_starts_with($url, 'https://')) {
            return;
        }
        $displayUrl = function_exists('ap_remote_post_media_resolve')
            ? ap_remote_post_media_resolve($url)
            : $url;
        $preview = trim((string) ($image['thumb'] ?? $image['thumbnail'] ?? $url));
        $previewUrl = function_exists('ap_remote_post_media_resolve')
            ? ap_remote_post_media_resolve($preview)
            : $preview;
        $anim = ap_masto_animated_media_from_url($displayUrl, $previewUrl);
        $out[] = [
            'id' => $statusId . '#media-' . (++$n),
            'type' => $anim['type'],
            'url' => $anim['url'],
            'preview_url' => $anim['preview_url'],
            'remote_url' => $url,
            'text_url' => $url,
            'description' => (string) ($image['alt'] ?? ($anim['type'] === 'gifv' ? 'GIF' : '')),
            'meta' => null,
            'blurhash' => null,
            'mediaType' => $anim['mediaType'],
        ];
    };
    $pushExternalGif = static function (array $source) use (&$out, &$n, $statusId): void {
        $ext = is_array($source['external'] ?? null) ? $source['external'] : null;
        if ($ext === null) {
            return;
        }
        $uri = trim((string) ($ext['uri'] ?? ''));
        if ($uri === '' || !str_starts_with($uri, 'https://')) {
            return;
        }
        $looksMedia = function_exists('ap_bsky_url_looks_like_media')
            ? ap_bsky_url_looks_like_media($uri)
            : (bool) preg_match('/\.(gif|png|jpe?g|webp|mp4|webm)(\?|#|$)/i', $uri);
        if (!$looksMedia) {
            return;
        }
        $thumb = trim((is_string($ext['thumb'] ?? null) ? $ext['thumb'] : ''));
        if (is_array($ext['thumb'] ?? null)) {
            $thumb = '';
        }
        $anim = ap_masto_animated_media_from_url($uri, $thumb);
        $out[] = [
            'id' => $statusId . '#media-' . (++$n),
            'type' => $anim['type'] === 'image' ? 'gifv' : $anim['type'],
            'url' => $anim['url'],
            'preview_url' => $anim['preview_url'],
            'remote_url' => $uri,
            'text_url' => $uri,
            'description' => trim((string) ($ext['title'] ?? $ext['description'] ?? 'GIF')) ?: 'GIF',
            'meta' => null,
            'blurhash' => null,
            'mediaType' => $anim['mediaType'] ?? 'image/gif',
        ];
    };
    foreach ($sources as $source) {
        if (!is_array($source)) {
            continue;
        }
        // Prefer one image list: gallery items[] OR images[] (compact may mirror
        // both; counting both doubled 4-image galleries to 8 attachments).
        $imageList = [];
        if (is_array($source['items'] ?? null) && $source['items'] !== []) {
            $imageList = $source['items'];
        } elseif (is_array($source['images'] ?? null)) {
            $imageList = $source['images'];
        }
        foreach ($imageList as $image) {
            if (!is_array($image)) {
                continue;
            }
            $pushImage($image);
            if (count($out) >= 4) {
                return $out;
            }
        }
        $video = is_array($source['video'] ?? null) ? $source['video'] : $source;
        $playlist = trim((string) ($video['playlist'] ?? $video['url'] ?? ''));
        $srcType = strtolower((string) ($source['$type'] ?? $type));
        if ($playlist !== '' && str_starts_with($playlist, 'https://')
            && (str_contains($srcType, 'video') || isset($source['playlist']) || isset($source['video']))) {
            $preview = trim((string) ($video['thumbnail'] ?? $video['thumb'] ?? ''));
            $out[] = [
                'id' => $statusId . '#media-' . (++$n),
                'type' => 'video',
                'url' => $playlist,
                'preview_url' => str_starts_with($preview, 'https://') ? $preview : null,
                'remote_url' => $playlist,
                'text_url' => $playlist,
                'description' => '',
                'meta' => null,
                'blurhash' => null,
            ];
            if (count($out) >= 4) {
                return $out;
            }
        }
        // Bluesky GIFs are often external embeds (Tenor/Klipy/Giphy), including
        // as the media side of recordWithMedia quote-boosts.
        if ($out === [] || str_contains($srcType, 'external') || isset($source['external'])) {
            $before = count($out);
            $pushExternalGif($source);
            if (count($out) > $before && count($out) >= 4) {
                return $out;
            }
        }
    }
    return $out;
}

/**
 * Trending statuses ranked by boosts / likes / replies we observed (7-day window).
 * Powers /api/v1/trends/statuses and the admin sidebar.
 *
 * @return list<array<string,mixed>> Mastodon Status entities
 */
function ap_masto_bsky_trend_status(array $post): ?array
{
    // Prefer thin URL helpers; avoid parsing full ap-bsky.php on trends rebuild.
    if (!function_exists('ap_bsky_https_url_from_at_uri')) {
        $urlsPath = __DIR__ . '/ap-bsky-urls.php';
        if (is_file($urlsPath)) {
            require_once $urlsPath;
        } elseif (is_file(__DIR__ . '/ap-bsky.php')) {
            require_once __DIR__ . '/ap-bsky.php';
        }
    }
    $uri = trim((string) ($post['uri'] ?? ''));
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    // Fill thin authors from bsky_actor_profiles / prior posts (Home first paint).
    if ($author !== [] && function_exists('ap_bsky_enrich_author_view')) {
        $author = ap_bsky_enrich_author_view(
            $author,
            (int) ($GLOBALS['vaak_owner_id'] ?? 0)
        );
        $post['author'] = $author;
    }
    $did = trim((string) ($author['did'] ?? ''));
    if ($uri === '' || $did === '') {
        return null;
    }
    $handle = trim((string) ($author['handle'] ?? ''));
    if (function_exists('ap_bsky_https_url_from_at_uri')) {
        $url = ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null);
    } else {
        // Minimal fallback so trends still mix if ap-bsky failed to load.
        $actor = $handle !== '' ? $handle : $did;
        $rkey = '';
        if (preg_match('~^at://[^/]+/app\.bsky\.feed\.post/([^/\s?]+)~', $uri, $m)) {
            $rkey = (string) $m[1];
        }
        $actorPath = str_starts_with($actor, 'did:') ? $actor : rawurlencode($actor);
        $url = $rkey !== ''
            ? ('https://bsky.app/profile/' . $actorPath . '/post/' . rawurlencode($rkey))
            : ('https://bsky.app/profile/' . $actorPath);
    }
    $text = trim((string) (($post['record']['text'] ?? '') ?: ($post['text'] ?? '')));
    $media = ap_masto_bsky_media_attachments($post, $uri);
    $displayName = trim((string) ($author['displayName'] ?? ''));
    if ($displayName === '') {
        $displayName = $handle !== '' ? $handle : $did;
    }
    $status = [
        'id' => $uri,
        'url' => $url,
        'uri' => $uri,
        'content' => nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false),
        'created_at' => (string) (($post['record']['createdAt'] ?? '') ?: ($post['indexedAt'] ?? gmdate('c'))),
        'visibility' => 'public',
        'language' => 'en',
        'account' => [
            'id' => $did,
            'url' => function_exists('ap_bsky_actor_profile_url')
                ? ap_bsky_actor_profile_url($handle !== '' ? $handle : $did)
                : 'https://bsky.app/profile/' . (str_starts_with($handle !== '' ? $handle : $did, 'did:')
                    ? ($handle !== '' ? $handle : $did)
                    : rawurlencode($handle !== '' ? $handle : $did)),
            'username' => $handle !== '' ? $handle : $did,
            'acct' => $handle !== '' ? $handle : $did,
            'display_name' => $displayName,
            'avatar' => (string) ($author['avatar'] ?? ''),
            'avatar_static' => (string) ($author['avatar'] ?? ''),
            'uri' => function_exists('ap_bsky_actor_profile_url')
                ? ap_bsky_actor_profile_url($did !== '' ? $did : $handle)
                : ('https://bsky.app/profile/' . ($did !== '' ? $did : rawurlencode($handle))),
        ],
        'reblogs_count' => (int) ($post['repostCount'] ?? 0),
        'favourites_count' => (int) ($post['likeCount'] ?? 0),
        'replies_count' => (int) ($post['replyCount'] ?? 0),
        'media_attachments' => $media,
        'reblog' => null,
        'quote' => null,
        'source' => 'bluesky',
        'author_did' => $did,
        'trend_actors' => [$did],
        'bsky_post' => $post,
        'bsky_cid' => (string) ($post['cid'] ?? ''),
        'sensitive' => false,
        'spoiler_text' => '',
        'in_reply_to_id' => null,
        'in_reply_to_account_id' => null,
    ];
    // Reply parent from AppView record (shared card ↩ reply to chrome).
    $replyParentRef = is_array($post['record']['reply']['parent'] ?? null)
        ? $post['record']['reply']['parent']
        : null;
    if (is_array($replyParentRef) && !empty($replyParentRef['uri'])) {
        $parentAt = trim((string) $replyParentRef['uri']);
        if (str_starts_with($parentAt, 'at://')) {
            $status['in_reply_to_id'] = $parentAt;
            $parentHttps = function_exists('ap_bsky_https_url_from_at_uri')
                ? ap_bsky_https_url_from_at_uri($parentAt, null)
                : '';
            if (is_string($parentHttps) && str_starts_with($parentHttps, 'https://')) {
                $status['vaak_in_reply_to_url'] = $parentHttps;
            } else {
                $status['vaak_in_reply_to_url'] = $parentAt;
            }
        }
    }
    return function_exists('ap_normalize_status')
        ? ap_normalize_status($status)
        : $status;
}

/**
 * Trending statuses ranked by boosts / likes / replies we observed (7-day window).
 * Powers /api/v1/trends/statuses and the admin sidebar.
 *
 * @return list<array<string,mixed>> Mastodon Status entities
 */

/** URI set for trend de-dupe. A missing uri must not become an empty array key. */
function ap_masto_trend_status_seen_uris(array $rows): array
{
    $seen = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $uri = $row['uri'] ?? null;
        if (!is_string($uri) || $uri === '') {
            continue;
        }
        $seen[$uri] = true;
    }
    return $seen;
}

/**
 * Age-decayed trend score: (engagement + 1) / (age_h + 2)^gravity.
 * Engagement counts are lifetime totals, so the gravity has to be steep
 * enough that a day-old viral post yields to one taking off right now.
 */
function ap_masto_trend_status_score(int $engagement, float $ageHours): float
{
    return (max(0, $engagement) + 1) / ((max(0.0, $ageHours) + 2) ** AP_MASTO_TREND_STATUS_GRAVITY);
}

/**
 * Order trending posts from both networks by one popularity score:
 * likes + 2 × (boosts + replies + quotes), decayed by post age. Posts older
 * than AP_MASTO_TREND_STATUS_WINDOW_HOURS are dropped outright, so a viral
 * post from days ago can't sit on the list. Stable for equal scores.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function ap_masto_trend_statuses_rank_mixed(array $items, ?int $now = null): array
{
    $now ??= time();
    $maxAgeHours = (float) AP_MASTO_TREND_STATUS_WINDOW_HOURS;
    $scored = [];
    foreach (array_values($items) as $i => $st) {
        $eng = max(0, (int) ($st['favourites_count'] ?? 0))
            + 2 * (max(0, (int) ($st['reblogs_count'] ?? 0))
                + max(0, (int) ($st['replies_count'] ?? 0))
                + max(0, (int) ($st['quotes_count'] ?? 0)));
        $ts = strtotime((string) ($st['created_at'] ?? '')) ?: $now;
        $ageHours = max(0.0, ($now - $ts) / 3600.0);
        if ($ageHours > $maxAgeHours) {
            continue;
        }
        $scored[] = [ap_masto_trend_status_score($eng, $ageHours), $i, $st];
    }
    usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
    return array_column($scored, 2);
}

/**
 * Bluesky candidate rows (lifetime counts from the bsky_posts cache) re-ordered
 * by the same age-decayed score the final ranking uses, so the 20 Bluesky
 * candidates are the ones rising now, not the biggest totals of the window.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function ap_masto_trend_bsky_rows_by_score(array $rows, ?int $now = null): array
{
    $now ??= time();
    $scored = [];
    foreach (array_values($rows) as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        $eng = max(0, (int) ($row['like_count'] ?? 0))
            + 2 * (max(0, (int) ($row['repost_count'] ?? 0))
                + max(0, (int) ($row['reply_count'] ?? 0))
                + max(0, (int) ($row['quote_count'] ?? 0)));
        $ts = strtotime((string) ($row['published_at'] ?? '')) ?: $now;
        $ageHours = max(0.0, ($now - $ts) / 3600.0);
        if ($ageHours > AP_MASTO_TREND_STATUS_WINDOW_HOURS) {
            continue;
        }
        $scored[] = [ap_masto_trend_status_score($eng, $ageHours), $i, $row];
    }
    usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
    return array_column($scored, 2);
}

function ap_masto_trends_statuses(int $limit = 10): array
{
    $limit = max(1, min(20, $limit));
    $cached = ap_masto_trends_cache_get('statuses', 1);
    if (is_array($cached)) {
        return array_slice($cached, 0, $limit);
    }

    // Trending posts look at a short rolling window (tags keep their 7 days
    // for sparklines). A day-bucketed 7-day window let posts linger ~a week.
    $now = time();
    $since = gmdate('c', $now - AP_MASTO_TREND_STATUS_WINDOW_HOURS * 3600);
    /** @var array<string,array{announces:int,likes:int,replies:int,accounts:array<string,bool>,last_ts:int}> $agg */
    $agg = [];

    $bump = static function (string $objectId, string $kind, int $ts, string $actorKey) use (&$agg): void {
        $objectId = rtrim($objectId, '/');
        if ($objectId === '' || !ap_masto_trends_is_status_object_url($objectId)) {
            return;
        }
        if (!isset($agg[$objectId])) {
            $agg[$objectId] = [
                'announces' => 0,
                'likes' => 0,
                'replies' => 0,
                'accounts' => [],
                'last_ts' => 0,
            ];
        }
        if ($kind === 'announce') {
            $agg[$objectId]['announces']++;
        } elseif ($kind === 'like') {
            $agg[$objectId]['likes']++;
        } elseif ($kind === 'reply') {
            $agg[$objectId]['replies']++;
        }
        if ($actorKey !== '') {
            $agg[$objectId]['accounts'][$actorKey] = true;
        }
        if ($ts > $agg[$objectId]['last_ts']) {
            $agg[$objectId]['last_ts'] = $ts;
        }
    };

    try {
        $st = ap_db()->prepare(
            "SELECT type, object_id, actor_id, created_at, in_reply_to FROM events
             WHERE created_at >= ?
               AND type IN ('Announce', 'Like', 'Create')
             ORDER BY id DESC LIMIT 8000"
        );
        $st->execute([$since]);
        foreach ($st->fetchAll() as $row) {
            $type = strtolower((string) ($row['type'] ?? ''));
            $ts = strtotime((string) ($row['created_at'] ?? '')) ?: 0;
            $actor = rtrim((string) ($row['actor_id'] ?? ''), '/');
            if ($type === 'announce') {
                $bump((string) ($row['object_id'] ?? ''), 'announce', $ts, $actor);
            } elseif ($type === 'like') {
                $bump((string) ($row['object_id'] ?? ''), 'like', $ts, $actor);
            } elseif ($type === 'create') {
                $replyTo = rtrim((string) ($row['in_reply_to'] ?? ''), '/');
                if ($replyTo !== '') {
                    $bump($replyTo, 'reply', $ts, $actor);
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    $scored = [];
    foreach ($agg as $oid => $a) {
        $eng = ((int) $a['announces'] * 5) + ((int) $a['likes'] * 3) + ((int) $a['replies'] * 2);
        if ($eng < 2 && count($a['accounts']) < 2) {
            continue;
        }
        $ageHours = max(1.0, (time() - max(1, (int) $a['last_ts'])) / 3600.0);
        // Stronger recency so yesterday's viral posts don't own the sidebar for days
        $recency = 96.0 / $ageHours;
        $scored[$oid] = $eng + (0.75 * count($a['accounts'])) + $recency;
    }
    arsort($scored, SORT_NUMERIC);

    $out = [];
    $seenIds = [];
    /** @var array<string,int> $perAcct */
    $perAcct = [];
    $takeStatus = static function (array $status, array $row, string $source = 'event') use (&$out, &$seenIds, &$perAcct): bool {
        // candidate_batch already admitted this exact current painted source.
        $sid = (string) ($status['id'] ?? '');
        if ($sid === '' || isset($seenIds[$sid])) {
            return false;
        }
        $acctKey = '';
        if (!empty($status['account']) && is_array($status['account'])) {
            $acctKey = (string) ($status['account']['acct'] ?? $status['account']['id'] ?? '');
        }
        if ($acctKey !== '' && ($perAcct[$acctKey] ?? 0) >= 2) {
            return false; // keep Explore varied
        }
        $seenIds[$sid] = true;
        if ($acctKey !== '') {
            $perAcct[$acctKey] = ($perAcct[$acctKey] ?? 0) + 1;
        }
        $out[] = $status;
        return true;
    };

    // Each network gets up to 20 candidates; one shared score picks the winners below.
    $fediCap = 20;
    foreach (array_chunk(array_keys($scored),32) as $oids) {
        if (count($out) >= $fediCap) break;
        try {
        $entries=[];foreach($oids as $oid)$entries[]=['source'=>'event','row'=>['object_id'=>$oid]];
        foreach(ap_masto_trend_status_candidate_batch($entries,ap_masto_trend_status_seen_uris($out)) as $status) {
            if(count($out)>=$fediCap)break;
            $oid=rtrim((string)($status['uri']??''),'/');$a=$agg[$oid]??null;if(!is_array($a))continue;
            $status['reblogs_count']=max((int)($status['reblogs_count']??0),(int)$a['announces']);
            $status['favourites_count']=max((int)($status['favourites_count']??0),(int)$a['likes']);
            $status['replies_count']=max((int)($status['replies_count']??0),(int)$a['replies']);
            $takeStatus($status,$status['_vaak_trend_source']['row']);
        }
        } catch (Throwable $e) {
            continue;
        }
    }

    // Fill with recent original Creates if engagement set is thin
    if (count($out) < $limit) {
        try {
            $st = ap_db()->prepare(
                "SELECT * FROM events
                 WHERE created_at >= ? AND type = 'Create'
                   AND (in_reply_to IS NULL OR in_reply_to = '')
                   AND summary IS NOT NULL AND summary != ''
                   AND (action_taken = 'log' OR action_taken = 'local_observe')
                 ORDER BY id DESC LIMIT 120"
            );
            $st->execute([$since]);
            foreach(array_chunk($st->fetchAll()?:[],32) as $batch) {
                if(count($out)>=max($limit,10))break;
                $entries=[];foreach($batch as $row)$entries[]=['source'=>'event','row'=>$row];
                foreach(ap_masto_trend_status_candidate_batch($entries,ap_masto_trend_status_seen_uris($out)) as $status) {
                    if(count($out)>=max($limit,10))break;
                    $takeStatus($status,$status['_vaak_trend_source']['row']);
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    // Add cached Bluesky posts to Explore. This reads only bsky_posts; the
    // feed/AppView workers are responsible for warming that table separately.
    try {
        if (function_exists('ap_bsky_posts_migrate')) {
            ap_bsky_posts_migrate();
        }
        $st = ap_db()->prepare(
            'SELECT * FROM bsky_posts
             WHERE published_at >= ? AND raw_json IS NOT NULL AND raw_json <> \'\'
             ORDER BY (COALESCE(like_count, 0) + COALESCE(repost_count, 0) * 2 + COALESCE(reply_count, 0) * 2 + COALESCE(quote_count, 0) * 2) DESC,
                      indexed_at DESC LIMIT 300'
        );
        $st->execute([$since]);
        $bskyRows = ap_masto_trend_bsky_rows_by_score($st->fetchAll() ?: [], $now);
        $bskyAdded = 0;
        $bskyCap = 20;
        foreach(array_chunk($bskyRows,32) as $batch) {
            if($bskyAdded>=$bskyCap)break;
            $entries=[];foreach($batch as $row)$entries[]=['source'=>'bsky','row'=>$row];
            foreach(ap_masto_trend_status_candidate_batch($entries,ap_masto_trend_status_seen_uris($out)) as $status) {
                if($bskyAdded>=$bskyCap)break;
                if($takeStatus($status,$status['_vaak_trend_source']['row'],'bsky'))$bskyAdded++;
            }
        }
    } catch (Throwable $e) {
        // Optional Bluesky cache must never affect Fediverse trends.
    }

    // One ranking across both networks: no fixed fediverse/Bluesky quota.
    $out = ap_masto_trend_statuses_rank_mixed($out);

    ap_masto_trends_cache_set('statuses', array_slice($out, 0, 20));
    return ap_masto_trend_status_public_items(array_slice($out, 0, $limit));
}

/* -------------------------------------------------------------------------- */
/* Follow suggestions (“For You” in official Mastodon Explore)                */
/* -------------------------------------------------------------------------- */

/**
 * Pick the cache-richest actor IRI among aliases (/@user vs /users/user, etc.).
 * Cache-only — never sync-fetches.
 */


function ap_masto_suggestion_best_actor_id(string $actorId): string
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return $actorId;
    }
    $candidates = [$actorId];
    if (preg_match('~^(https://[^/]+)/@([^/?#]+)$~', $actorId, $m)) {
        $candidates[] = $m[1] . '/users/' . rawurlencode(rawurldecode($m[2]));
    } elseif (preg_match('~^(https://[^/]+)/users/([^/?#]+)$~', $actorId, $m)) {
        $user = rawurldecode($m[2]);
        if ($user !== '' && !preg_match('/^\d{6,}$/', $user)) {
            $candidates[] = $m[1] . '/@' . rawurlencode($user);
        }
    }
    if (function_exists('ap_masto_actor_id_aliases')) {
        foreach (ap_masto_actor_id_aliases($actorId) as $alias) {
            $alias = rtrim((string) $alias, '/');
            if ($alias !== '' && str_starts_with($alias, 'https://')) {
                $candidates[] = $alias;
            }
        }
    }
    $bestId = $actorId;
    $bestScore = -1;
    foreach (array_values(array_unique($candidates)) as $cand) {
        $row = function_exists('ap_remote_actor_get') ? ap_remote_actor_get($cand) : null;
        $score = 0;
        if (is_array($row)) {
            $uname = trim((string) ($row['username'] ?? ''));
            if ($uname !== '' && !(function_exists('ap_remote_actor_username_is_placeholder')
                && ap_remote_actor_username_is_placeholder($uname))) {
                $score += 4;
            }
            if (trim((string) ($row['display_name'] ?? '')) !== '') {
                $score += 2;
            }
            if (!empty($row['icon_source_url'])) {
                $score += 3;
            }
            if (!empty($row['image_source_url'])) {
                $score += 1;
            }
        }
        if (str_contains($cand, '/users/') && !str_contains($cand, '/ap/users/')) {
            $score += 1;
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestId = $cand;
        }
    }
    return $bestId;
}

/**
 * Build a suggestion Account from already-fetched profile cache only.
 * Returns null when the profile is still too thin to show accurately.
 *
 * @return array<string,mixed>|null
 */
function ap_masto_suggestion_account(string $actorId): ?array
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return null;
    }
    $bestId = ap_masto_suggestion_best_actor_id($actorId);
    try {
        $account = ap_masto_remote_account($bestId, false);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($account) || ($account['id'] ?? '') === '') {
        return null;
    }

    // Bluesky: prefer handle/display/avatar already indexed from the home feed.
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $bestId, $bm)
        || preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $actorId, $bm)) {
        $key = strtolower(rawurldecode($bm[1]));
        $handle = '';
        $display = '';
        $avatar = '';
        try {
            if (str_starts_with($key, 'did:')) {
                $st = ap_db()->prepare(
                    "SELECT author_handle, author_display, author_avatar
                     FROM bsky_posts
                     WHERE author_did = ?
                       AND author_handle IS NOT NULL AND author_handle != ''
                     ORDER BY indexed_at DESC
                     LIMIT 1"
                );
                $st->execute([$key]);
            } else {
                $st = ap_db()->prepare(
                    "SELECT author_handle, author_display, author_avatar
                     FROM bsky_posts
                     WHERE lower(author_handle) = ?
                     ORDER BY indexed_at DESC
                     LIMIT 1"
                );
                $st->execute([$key]);
            }
            $row = $st->fetch();
            if (is_array($row)) {
                $handle = trim((string) ($row['author_handle'] ?? ''));
                $display = trim((string) ($row['author_display'] ?? ''));
                $avatar = trim((string) ($row['author_avatar'] ?? ''));
            }
        } catch (Throwable $e) {
            // ignore
        }
        if ($handle !== '') {
            $account['username'] = $handle;
            $account['acct'] = $handle;
            $account['url'] = 'https://bsky.app/profile/' . rawurlencode($handle);
        } elseif ($key !== '' && !str_starts_with($key, 'did:')) {
            $account['username'] = $key;
            $account['acct'] = $key;
        }
        if ($display !== '') {
            $account['display_name'] = $display;
        }
        $fallback = defined('AP_REMOTE_AVATAR_FALLBACK')
            ? AP_REMOTE_AVATAR_FALLBACK
            : 'https://mkultra.monster/img/avatar/default.jpg';
        if ($avatar !== '' && (string) ($account['avatar'] ?? '') === $fallback) {
            $safe = function_exists('ap_masto_https_media_url')
                ? ap_masto_https_media_url($avatar, $fallback)
                : (str_starts_with($avatar, 'https://') ? $avatar : $fallback);
            if (is_string($safe) && $safe !== '') {
                $account['avatar'] = $safe;
                $account['avatar_static'] = $safe;
            }
        }
    }

    // Keep uri on the richest cached actor so Follow/profile open hit real data.
    $account['uri'] = $bestId;

    $username = trim((string) ($account['username'] ?? ''));
    $display = trim((string) ($account['display_name'] ?? ''));
    $acct = trim((string) ($account['acct'] ?? ''));
    $thinUser = $username === '' || $username === 'user'
        || (function_exists('ap_remote_actor_username_is_placeholder')
            && ap_remote_actor_username_is_placeholder($username));
    $thinDisplay = $display === '' || $display === 'user'
        || (function_exists('ap_remote_actor_username_is_placeholder')
            && ap_remote_actor_username_is_placeholder($display));
    // Skip stubs that would render as @host / @@numbers / default-only shells.
    if ($thinUser && $thinDisplay) {
        return null;
    }
    if ($acct === '' || $acct === 'user' || str_starts_with($acct, 'user@')) {
        // Still usable if we have a real display name, but prefer skipping.
        if ($thinUser) {
            return null;
        }
    }
    return $account;
}

/**
 * @return array<string,true> actor_id => true
 */
function ap_masto_suggestion_dismissed_set(?int $ownerUserId = null): array
{
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    if ($ownerUserId < 1) {
        return [];
    }
    $out = [];
    try {
        $st = ap_db()->prepare('SELECT actor_id FROM masto_suggestion_dismissals WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        foreach ($st as $row) {
            $id = rtrim((string) ($row['actor_id'] ?? ''), '/');
            if ($id !== '') {
                $out[$id] = true;
            }
        }
    } catch (Throwable $e) {
        // table may not exist yet mid-migrate
    }
    return $out;
}

function ap_masto_suggestion_dismiss(string $actorId): void
{
    $ownerUserId = ap_db_default_owner_user_id();
    if ($ownerUserId < 1) {
        return;
    }
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return;
    }
    ap_db()->prepare(
        'INSERT INTO masto_suggestion_dismissals (owner_user_id, actor_id, dismissed_at) VALUES (?, ?, ?)
         ON CONFLICT(owner_user_id, actor_id) DO UPDATE SET dismissed_at = excluded.dismissed_at'
    )->execute([$ownerUserId, $actorId, ap_db_now()]);
    ap_masto_suggestions_cache_clear($ownerUserId);
}

function ap_masto_suggestions_cache_path(int $ownerUserId, int $limit): string
{
    $dir = '/var/lib/mkultra/ap/suggestions';
    if (!is_dir($dir) && is_writable(dirname($dir))) {
        @mkdir($dir, 0750, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = sys_get_temp_dir();
    }
    return rtrim($dir, '/') . '/suggestions-' . $ownerUserId . '-' . $limit . '.json';
}

function ap_masto_suggestions_cache_clear(?int $ownerUserId = null): void
{
    // The Redis copy is read first, so it has to go too or a fresh follow can
    // keep showing in Who to follow / Home until it ages out.
    // Graph sync can invalidate once per synced follow; one clear per owner per
    // second in a process is plenty.
    static $lastClear = [];
    $memoKey = $ownerUserId ?? 'all';
    $nowClear = microtime(true);
    if (isset($lastClear[$memoKey]) && $nowClear - $lastClear[$memoKey] < 1.0) {
        return;
    }
    $lastClear[$memoKey] = $nowClear;
    // Suggestions keys include a server generation and a per-owner generation.
    // Either bump makes the cached pages unreachable. Limits are 1..80, so a
    // SCAN of every suggestion key is not required.
    if ($ownerUserId !== null && function_exists('ap_redis_generation_bump')) {
        ap_redis_generation_bump('vaak:recommend:epoch:v1:' . $ownerUserId, 'suggestions invalidate');
    } elseif ($ownerUserId === null && function_exists('ap_redis_generation_bump')) {
        ap_redis_generation_bump('vaak:recommend:epoch:v1:server', 'suggestions invalidate');
    }
    $dir = '/var/lib/mkultra/ap/suggestions';
    if (!is_dir($dir) || !is_readable($dir)) {
        return;
    }
    foreach (glob(rtrim($dir, '/') . '/suggestions-*.json') ?: [] as $path) {
        if ($ownerUserId !== null && !str_contains(basename($path), 'suggestions-' . $ownerUserId . '-')) {
            continue;
        }
        @unlink($path);
    }
}

/**
 * Identity keys for one account reference, so a recommendation can be matched
 * against follows/blocks made under a different spelling of the same person:
 *   url:<actor>      the URL plus its /@user and /users/user twins
 *   bsky:<did|handle> bsky.app profiles, Bridgy /ap/did: actors, and the
 *                     user.host.ap.brid.gy handle Bridgy gives a fediverse account
 *   nostr:<hex>       Mostr-bridged Nostr keys
 *   local             any account on this server (never recommended)
 * Pure string work: no DB, no network.
 *
 * @return list<string>
 */
function ap_masto_suggestion_identity_keys(string $ref): array
{
    $ref = rtrim(trim($ref), '/');
    if ($ref === '') {
        return [];
    }
    $keys = [];
    if (str_starts_with($ref, 'did:')) {
        return ['bsky:' . strtolower($ref)];
    }
    if (str_starts_with($ref, 'at://did:') && preg_match('#^at://(did:[^/]+)#i', $ref, $am)) {
        return ['bsky:' . strtolower($am[1])];
    }
    if (!preg_match('~^https://([^/?#]+)(/[^?#]*)?~i', $ref, $um)) {
        return [];
    }
    $host = strtolower($um[1]);
    $path = (string) ($um[2] ?? '');
    $keys[] = 'url:' . $ref;
    if ($host === 'mkultra.monster' && preg_match('~^/(?:users/|@)[A-Za-z0-9_]+$~', $path)) {
        $keys[] = 'local';
    }
    if (($host === 'bsky.app' || $host === 'staging.bsky.app') && preg_match('~^/profile/([^/]+)~', $path, $pm)) {
        $who = strtolower(ltrim(rawurldecode($pm[1]), '@'));
        if ($who !== '') {
            $keys[] = 'bsky:' . $who;
            if (str_ends_with($who, '.mkultra.monster.ap.brid.gy')) {
                $keys[] = 'local';
            }
        }
        return array_values(array_unique($keys));
    }
    if (preg_match('~/(?:ap/)?(did:[a-z0-9]+:[a-z0-9._:%-]+)$~i', $path, $dm)) {
        $keys[] = 'bsky:' . strtolower(rawurldecode($dm[1]));
        return array_values(array_unique($keys));
    }
    if (in_array($host, ['mostr.pub', 'momostr.pink'], true) && preg_match('~^/users/([0-9a-f]{64})$~i', $path, $nm)) {
        $keys[] = 'nostr:' . strtolower($nm[1]);
        return array_values(array_unique($keys));
    }
    $user = '';
    if (preg_match('~^/@([^/@]+)$~', $path, $m)) {
        $user = rawurldecode($m[1]);
        $keys[] = 'url:https://' . $um[1] . '/users/' . rawurlencode($user);
    } elseif (preg_match('~^/users/([^/]+)$~', $path, $m)) {
        $user = rawurldecode($m[1]);
        if (!preg_match('/^\d{6,}$/', $user)) {
            $keys[] = 'url:https://' . $um[1] . '/@' . rawurlencode($user);
        } else {
            $user = '';
        }
    }
    // Bridgy Fed shows a fediverse account on Bluesky as user.host.ap.brid.gy
    // (underscores become hyphens), so following one hides the other.
    if ($user !== '' && preg_match('/^[A-Za-z0-9_.-]+$/', $user) && !str_ends_with($host, 'brid.gy')) {
        $keys[] = 'bsky:' . strtolower(str_replace('_', '-', $user)) . '.' . $host . '.ap.brid.gy';
    }
    return array_values(array_unique($keys));
}

/** @param array<string,true> $set */
function ap_masto_suggestion_keys_hit(array $set, string ...$refs): bool
{
    foreach ($refs as $ref) {
        foreach (ap_masto_suggestion_identity_keys($ref) as $key) {
            if (isset($set[$key])) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Accounts a profile text links to on the OTHER network, as identity keys.
 * Many people run a fediverse account and a separate (unbridged) Bluesky
 * account and say so in their bio or profile fields. $want 'bsky' reads a
 * fediverse bio for Bluesky links (bsky.app/profile/..., name.bsky.social,
 * did:plc:...); $want 'fedi' reads a Bluesky bio for fediverse handles
 * (@user@host) and profile links (https://host/@user). Same-network mentions
 * are ignored on purpose: a bio that names friends should not hide them.
 * Pure string work: no DB, no network.
 *
 * @return list<string>
 */
function ap_masto_suggestion_linked_keys(string $text, string $want): array
{
    if (trim($text) === '') {
        return [];
    }
    // Keep link targets (Mastodon bios show a shortened link text) next to
    // the visible text, then drop the markup.
    $plain = preg_replace('~<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\'][^>]*>~i', ' $1 ', $text) ?? $text;
    $plain = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], ' ', $plain)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $keys = [];
    if ($want === 'bsky') {
        if (preg_match_all('~https?://(?:www\.|staging\.)?bsky\.app/profile/([A-Za-z0-9._:%-]+)~i', $plain, $m)) {
            foreach ($m[1] as $who) {
                $who = strtolower(ltrim(rawurldecode($who), '@'));
                if ($who !== '') $keys['bsky:' . $who] = true;
            }
        }
        if (preg_match_all('~(?<![A-Za-z0-9.@/_-])@?([a-z0-9][a-z0-9-]{0,62}\.bsky\.social)(?![A-Za-z0-9.-]*[A-Za-z0-9])~i', $plain, $m)) {
            foreach ($m[1] as $h) $keys['bsky:' . strtolower($h)] = true;
        }
        if (preg_match_all('~\bdid:plc:([a-z2-7]{24})\b~i', $plain, $m)) {
            foreach ($m[1] as $d) $keys['bsky:did:plc:' . strtolower($d)] = true;
        }
    } elseif ($want === 'fedi') {
        $urls = [];
        if (preg_match_all('~(?<![A-Za-z0-9_.@/-])@([A-Za-z0-9_]{1,64})@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})~', $plain, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) $urls[] = 'https://' . strtolower(rtrim($hit[2], '.')) . '/@' . $hit[1];
        }
        if (preg_match_all('~https://([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})/(@|users/)([A-Za-z0-9_]{1,64})(?![A-Za-z0-9_@/.-])~', $plain, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) $urls[] = 'https://' . strtolower($hit[1]) . '/' . $hit[2] . $hit[3];
        }
        foreach ($urls as $url) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            if ($host === 'bsky.app' || str_ends_with($host, 'brid.gy')) continue;
            foreach (ap_masto_suggestion_identity_keys($url) as $key) {
                if (str_starts_with($key, 'url:')) $keys[$key] = true;
            }
        }
    }
    return array_keys($keys);
}

/**
 * Extra identity keys for one candidate from the profile caches (no
 * network): a Bluesky account's other spelling (DID <-> handle) and the
 * fediverse account its bio links; a fediverse account's linked Bluesky
 * account (with that account's DID/handle twin). Lets the suggestion guard
 * see that a candidate is someone the viewer follows on the other network.
 *
 * @return list<string>
 */
function ap_masto_suggestion_cross_keys(PDO $db, string $ref): array
{
    static $memo = [];
    $ref = rtrim(trim($ref), '/');
    if ($ref === '') {
        return [];
    }
    if (array_key_exists($ref, $memo)) {
        return $memo[$ref];
    }
    $rows = static function (string $sql, array $args) use ($db): array {
        try {
            $st = $db->prepare($sql);
            $st->execute($args);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    };
    // Bluesky DID/handle twins plus fediverse links from the Bluesky bio.
    $bsky = static function (string $who) use ($rows): array {
        $who = strtolower(ltrim($who, '@'));
        $out = ['bsky:' . $who => true];
        $dids = [];
        $profiles = [];
        if (str_starts_with($who, 'did:')) {
            $dids[$who] = true;
        } else {
            foreach ($rows('SELECT author_did FROM bsky_posts WHERE lower(author_handle) = ? LIMIT 1', [$who]) as $r) {
                $d = strtolower(trim((string) ($r['author_did'] ?? '')));
                if (str_starts_with($d, 'did:')) $dids[$d] = true;
            }
            foreach ($rows('SELECT did, profile_json FROM bsky_actor_profiles WHERE actor_ref IN (?, ?)', [$who, 'https://bsky.app/profile/' . $who]) as $r) {
                $d = strtolower(trim((string) ($r['did'] ?? '')));
                if (str_starts_with($d, 'did:')) $dids[$d] = true;
                $profiles[] = (string) ($r['profile_json'] ?? '');
            }
        }
        foreach (array_slice(array_keys($dids), 0, 2) as $did) {
            $out['bsky:' . $did] = true;
            foreach ($rows('SELECT profile_json FROM bsky_actor_profiles WHERE did = ? LIMIT 3', [$did]) as $r) {
                $profiles[] = (string) ($r['profile_json'] ?? '');
            }
            foreach ($rows('SELECT author_handle FROM bsky_posts WHERE author_did = ? LIMIT 1', [$did]) as $r) {
                $h = strtolower(trim((string) ($r['author_handle'] ?? '')));
                if ($h !== '') $out['bsky:' . $h] = true;
            }
        }
        foreach ($profiles as $json) {
            $p = json_decode($json, true);
            if (!is_array($p)) continue;
            $h = strtolower(trim((string) ($p['handle'] ?? '')));
            if ($h !== '' && !str_starts_with($h, 'did:') && $h !== 'handle.invalid') $out['bsky:' . $h] = true;
            foreach (ap_masto_suggestion_linked_keys((string) ($p['description'] ?? ''), 'fedi') as $k) $out[$k] = true;
        }
        return $out;
    };
    $keys = [];
    $own = ap_masto_suggestion_identity_keys($ref);
    $bskyWho = '';
    foreach ($own as $key) {
        if (str_starts_with($key, 'bsky:') && !str_ends_with($key, '.ap.brid.gy')) {
            $bskyWho = substr($key, 5);
            break;
        }
    }
    if ($bskyWho !== '' && (str_starts_with($ref, 'https://bsky.app/') || str_starts_with($ref, 'did:')
        || str_starts_with($ref, 'at://') || str_contains($ref, '/did:'))) {
        $keys = $bsky($bskyWho);
    } elseif (str_starts_with($ref, 'https://')) {
        $text = '';
        foreach ($rows('SELECT summary, profile_json FROM remote_actors WHERE actor_id = ? OR actor_id = ? LIMIT 1', [$ref, $ref . '/']) as $r) {
            $text = (string) ($r['summary'] ?? '');
            $fields = json_decode((string) ($r['profile_json'] ?? ''), true);
            if (is_array($fields)) {
                foreach ($fields as $f) {
                    if (is_array($f)) $text .= ' ' . (string) ($f['name'] ?? '') . ' ' . (string) ($f['value'] ?? '');
                }
            }
        }
        foreach (array_slice(ap_masto_suggestion_linked_keys($text, 'bsky'), 0, 3) as $key) {
            $keys += $bsky(substr($key, 5));
        }
    }
    if (count($memo) > 2000) {
        $memo = [];
    }
    return $memo[$ref] = array_keys($keys);
}

/**
 * Everyone the viewer should not be offered, as identity keys:
 * follows on every network (fediverse incl. pending requests and still-queued
 * follows, Bluesky, Nostr), the viewer's own identities, and dismissals go in
 * "exclude"; Bluesky/Nostr blocks, mutes and moderation lists go in "hidden".
 * Each source is best effort so one missing table never empties the guard.
 *
 * @param list<array<string,mixed>> $followingRows ap_following_list() rows
 * @param array<string,true> $dismissed actor_id => true
 * @param array<string,true> $bskyHideDids ap_bsky_hide_did_set() output
 * @param list<string> $legacyBskyFollowActors actor ids from bsky_follow events
 * @return array{exclude: array<string,true>, hidden: array<string,true>}
 */
function ap_masto_suggestion_exclusions(
    PDO $db,
    int $ownerUserId,
    string $localActor,
    array $followingRows,
    array $dismissed = [],
    array $bskyHideDids = [],
    array $legacyBskyFollowActors = []
): array {
    $exclude = ['local' => true];
    $hidden = [];
    $add = static function (array &$set, string $ref): void {
        foreach (ap_masto_suggestion_identity_keys($ref) as $key) {
            $set[$key] = true;
        }
    };
    $add($exclude, $localActor);
    foreach ($followingRows as $row) {
        if (is_array($row)) {
            $add($exclude, (string) ($row['actor_id'] ?? ''));
        }
    }
    foreach (array_keys($dismissed) as $ref) {
        $add($exclude, (string) $ref);
    }
    foreach ($legacyBskyFollowActors as $ref) {
        $add($exclude, (string) $ref);
    }
    foreach (array_keys($bskyHideDids) as $did) {
        $add($hidden, (string) $did);
    }
    if ($ownerUserId < 1) {
        return ['exclude' => $exclude, 'hidden' => $hidden];
    }
    $rows = static function (string $sql, array $args) use ($db): array {
        try {
            $st = $db->prepare($sql);
            $st->execute($args);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    };
    // A follow request someone turned down is not a reason to offer them again.
    foreach ($rows("SELECT actor_id FROM following WHERE (owner_actor_id = ? OR owner_actor_id = ?) AND follow_state = 'rejected'",
        [rtrim($localActor, '/'), rtrim($localActor, '/') . '/']) as $r) {
        $add($exclude, (string) ($r['actor_id'] ?? ''));
    }
    // Follows still waiting in the action queue (not yet in following/graph_sync).
    foreach ($rows("SELECT target_key FROM ap_action_queue WHERE owner_user_id = ? AND action_kind = 'follow' AND desired_state = 1",
        [$ownerUserId]) as $r) {
        $add($exclude, (string) ($r['target_key'] ?? ''));
    }
    // Bluesky follows (synced graph), then the handles those DIDs go by.
    $dids = [];
    foreach ($rows("SELECT target_did FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = 'follow'", [$ownerUserId]) as $r) {
        $did = strtolower(trim((string) ($r['target_did'] ?? '')));
        if (str_starts_with($did, 'did:')) {
            $dids[$did] = true;
        }
    }
    // The viewer's own Bluesky account.
    foreach ($rows('SELECT did, handle FROM bsky_sessions WHERE owner_user_id = ?', [$ownerUserId]) as $r) {
        $add($exclude, strtolower(trim((string) ($r['did'] ?? ''))));
        $handle = strtolower(trim((string) ($r['handle'] ?? '')));
        if ($handle !== '') {
            $exclude['bsky:' . $handle] = true;
        }
    }
    // Accounts the AppView last said we follow (covers follows made in other apps
    // before graph sync catches up).
    foreach ($rows("SELECT v.actor_ref, p.did FROM bsky_actor_viewers v LEFT JOIN bsky_actor_profiles p ON p.actor_ref = v.actor_ref
                    WHERE v.owner_user_id = ? AND v.following_uri IS NOT NULL AND v.following_uri != ''", [$ownerUserId]) as $r) {
        foreach ([(string) ($r['actor_ref'] ?? ''), (string) ($r['did'] ?? '')] as $ref) {
            $ref = strtolower(trim($ref));
            if ($ref === '') continue;
            if (str_starts_with($ref, 'did:')) {
                $dids[$ref] = true;
            } elseif (!str_contains($ref, '/')) {
                $exclude['bsky:' . ltrim($ref, '@')] = true;
            } else {
                $add($exclude, $ref);
            }
        }
    }
    foreach ($exclude as $key => $_) {
        if (str_starts_with($key, 'bsky:did:')) {
            $dids[substr($key, 5)] = true;
        }
    }
    $hiddenDids = [];
    foreach ($hidden as $key => $_) {
        if (str_starts_with($key, 'bsky:did:')) {
            $hiddenDids[substr($key, 5)] = true;
        }
    }
    // Handles those DIDs go by, from the post and profile caches.
    // With $links, a followed Bluesky account's bio links to its fediverse
    // twin too (people often keep an unbridged account on each network).
    $handleKeys = static function (array $didList, bool $links = false) use ($rows): array {
        $out = [];
        foreach ($didList as $did) {
            $out['bsky:' . $did] = true;
        }
        foreach (array_chunk($didList, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($rows("SELECT DISTINCT lower(author_handle) AS h FROM bsky_posts
                            WHERE lower(author_did) IN ($ph) AND author_handle IS NOT NULL AND author_handle != ''", $chunk) as $r) {
                $h = trim((string) ($r['h'] ?? ''));
                if ($h !== '') $out['bsky:' . $h] = true;
            }
            foreach ($rows("SELECT profile_json FROM bsky_actor_profiles WHERE lower(did) IN ($ph)", $chunk) as $r) {
                $profile = json_decode((string) ($r['profile_json'] ?? ''), true);
                $h = is_array($profile) ? strtolower(trim((string) ($profile['handle'] ?? ''))) : '';
                if ($h !== '' && !str_starts_with($h, 'did:')) $out['bsky:' . $h] = true;
                if ($links && is_array($profile)) {
                    foreach (ap_masto_suggestion_linked_keys((string) ($profile['description'] ?? ''), 'fedi') as $k) $out[$k] = true;
                }
            }
        }
        return $out;
    };
    // Fediverse follows whose bio or profile fields link their Bluesky
    // account: that account counts as followed too.
    $fediIds = [];
    foreach ($followingRows as $row) {
        $id = is_array($row) ? rtrim(trim((string) ($row['actor_id'] ?? '')), '/') : '';
        if ($id !== '' && str_starts_with($id, 'https://') && !str_contains($id, 'brid.gy/')) {
            $fediIds[$id] = true;
        }
    }
    $linkedHandles = [];
    foreach (array_chunk(array_keys($fediIds), 200) as $chunk) {
        $args = [];
        foreach ($chunk as $id) {
            $args[] = $id;
            $args[] = $id . '/';
        }
        $ph = implode(',', array_fill(0, count($args), '?'));
        foreach ($rows("SELECT summary, profile_json FROM remote_actors WHERE actor_id IN ($ph)", $args) as $r) {
            $text = (string) ($r['summary'] ?? '');
            $fields = json_decode((string) ($r['profile_json'] ?? ''), true);
            if (is_array($fields)) {
                foreach ($fields as $f) {
                    if (is_array($f)) $text .= ' ' . (string) ($f['name'] ?? '') . ' ' . (string) ($f['value'] ?? '');
                }
            }
            foreach (ap_masto_suggestion_linked_keys($text, 'bsky') as $key) {
                $exclude[$key] = true;
                if (str_starts_with($key, 'bsky:did:')) {
                    $dids[substr($key, 5)] = true;
                } else {
                    $linkedHandles[substr($key, 5)] = true;
                }
            }
        }
    }
    // Their DIDs, so a candidate shown by DID matches a handle in a bio.
    foreach (array_chunk(array_keys($linkedHandles), 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach ($rows("SELECT DISTINCT author_did FROM bsky_posts WHERE lower(author_handle) IN ($ph)", $chunk) as $r) {
            $d = strtolower(trim((string) ($r['author_did'] ?? '')));
            if (str_starts_with($d, 'did:')) $dids[$d] = true;
        }
    }
    $exclude += $handleKeys(array_keys($dids), true);
    $hidden += $handleKeys(array_keys($hiddenDids));
    // Nostr: contact list and own key; mutes and admin blocks.
    foreach ($rows('SELECT pubkey FROM nostr_follows WHERE owner_user_id = ? UNION SELECT pubkey FROM nostr_links WHERE owner_user_id = ?',
        [$ownerUserId, $ownerUserId]) as $r) {
        $pk = strtolower(trim((string) ($r['pubkey'] ?? '')));
        if ($pk !== '') $exclude['nostr:' . $pk] = true;
    }
    foreach ($rows('SELECT pubkey FROM nostr_mutes WHERE owner_user_id = ? UNION SELECT pubkey FROM nostr_blocks',
        [$ownerUserId]) as $r) {
        $pk = strtolower(trim((string) ($r['pubkey'] ?? '')));
        if ($pk !== '') $hidden['nostr:' . $pk] = true;
    }
    return ['exclude' => $exclude, 'hidden' => $hidden];
}

/**
 * Official Explore → For You: accounts to follow (not a post feed).
 * Sources mirror Mastodon Suggestion: past_interactions + global.
 *
 * @return list<array{source:string,sources?:list<string>,account:array}>
 */
function ap_masto_suggestions_v2_uncached(int $limit = 40): array
{
    $limit = max(1, min(80, $limit));
    $local = ap_masto_session_actor_id();
    $dismissed = ap_masto_suggestion_dismissed_set();
    $ownerUserId = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
    if ($ownerUserId > 0 && function_exists('ap_bsky_graph_sync_migrate')) {
        try {
            ap_bsky_graph_sync_migrate();
        } catch (Throwable $e) {
            // ignore
        }
    }
    // Older Bluesky follows recorded as events (kept as before: a wider net).
    $legacyBskyFollows = [];
    if ($ownerUserId > 0 && function_exists('ap_events_distinct_actor_ids')) {
        try {
            $legacyBskyFollows = ap_events_distinct_actor_ids(defined('AP_BSKY_FOLLOW_ACTION') ? AP_BSKY_FOLLOW_ACTION : 'bsky_follow');
        } catch (Throwable $e) {
            $legacyBskyFollows = [];
        }
    }
    $exclusions = ap_masto_suggestion_exclusions(
        ap_db(),
        $ownerUserId,
        (string) $local,
        ap_following_list(),
        $dismissed,
        ($ownerUserId > 0 && function_exists('ap_bsky_hide_did_set')) ? ap_bsky_hide_did_set($ownerUserId) : [],
        $legacyBskyFollows
    );
    $excludeKeys = $exclusions['exclude'];
    $hiddenKeys = $exclusions['hidden'];

    $skip = static function (string $actorId) use ($local, $excludeKeys, $hiddenKeys, $ownerUserId): bool {
        $actorId = rtrim($actorId, '/');
        if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
            return true;
        }
        // Never suggest the logged-in local actor (or any mkultra.monster local user)
        if ($actorId === $local || ap_masto_is_local_actor_url($actorId)) {
            return true;
        }
        // Check both the recommendation URL and its best known alias. This
        // matters for Bridgy/Bluesky actors which can have distinct AP URLs.
        $refs = [$actorId];
        if (function_exists('ap_masto_suggestion_best_actor_id')) {
            $refs[] = ap_masto_suggestion_best_actor_id($actorId);
        }
        $refs = array_values(array_unique($refs));
        // Already followed (any network, any spelling), requested, queued, self, or dismissed.
        if (ap_masto_suggestion_keys_hit($excludeKeys, ...$refs) || ap_masto_suggestion_keys_hit($hiddenKeys, ...$refs)) {
            return true;
        }
        foreach ($refs as $ref) {
            if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($ref)) {
                return true;
            }
            if ($ownerUserId > 0 && function_exists('ap_user_is_blocked') && ap_user_is_blocked($ref, null, $ownerUserId)) {
                return true;
            }
            if ($ownerUserId > 0 && function_exists('ap_is_muted_actor') && ap_is_muted_actor($ref, $ownerUserId)) {
                return true;
            }
            if (function_exists('ap_is_globally_muted_actor') && ap_is_globally_muted_actor($ref)) {
                return true;
            }
        }
        return false;
    };

    /** @var array<string,array{score:float,sources:array<string,true>}> $scores */
    $scores = [];
    $bump = static function (string $actorId, float $w, string $source) use (&$scores, $skip): void {
        $actorId = rtrim($actorId, '/');
        if ($skip($actorId)) {
            return;
        }
        if (!isset($scores[$actorId])) {
            $scores[$actorId] = ['score' => 0.0, 'sources' => []];
        }
        $scores[$actorId]['score'] += $w;
        $scores[$actorId]['sources'][$source] = true;
    };

    // Include recent queued actions from both networks. This query is only run
    // on a cache miss; normal suggestion requests serve the short-lived cache.
    try {
        $signalSt = ap_db()->prepare(
            "SELECT platform, target_key, weight, metadata_json
             FROM ap_user_signals
             WHERE owner_user_id = ? AND created_at >= ?
             ORDER BY id DESC LIMIT 2000"
        );
        $signalSt->execute([$ownerUserId, gmdate('c', time() - 90 * 86400)]);
        foreach ($signalSt->fetchAll() as $signal) {
            $meta = json_decode((string) ($signal['metadata_json'] ?? '{}'), true);
            require_once __DIR__ . '/ap-signals.php';
            $actor = is_array($meta) ? ap_signal_meta_actor($meta) : '';
            if ($actor === '') continue;
            $weight = (float) ($signal['weight'] ?? 0);
            if ($weight > 0) {
                $bump($actor, min(8.0, $weight * 2.5), 'recent_interactions');
            }
        }
    } catch (Throwable $e) {
        // Older installations may not have the signal table yet.
    }

    // Past positive interactions: people whose posts this viewer favourited / boosted
    // (owner scoped, so one account's likes never drive another's suggestions)
    try {
        $st = ap_db()->prepare(
            "SELECT target_actor AS a, COUNT(*) AS c FROM masto_favourites
             WHERE owner_user_id = ? AND target_actor IS NOT NULL AND target_actor != ''
             GROUP BY target_actor ORDER BY c DESC LIMIT 80"
        );
        $st->execute([$ownerUserId]);
        foreach ($st as $row) {
            $bump((string) $row['a'], 3.0 * (float) $row['c'], 'past_interactions');
        }
    } catch (Throwable $e) {
    }
    try {
        $st = ap_db()->prepare(
            "SELECT target_actor AS a, COUNT(*) AS c FROM masto_reblogs
             WHERE owner_user_id = ? AND target_actor IS NOT NULL AND target_actor != ''
             GROUP BY target_actor ORDER BY c DESC LIMIT 80"
        );
        $st->execute([$ownerUserId]);
        foreach ($st as $row) {
            $bump((string) $row['a'], 4.0 * (float) $row['c'], 'past_interactions');
        }
    } catch (Throwable $e) {
    }
    // People who mentioned / replied to us a lot (familiar but not followed)
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id AS a, COUNT(*) AS c FROM mentions
             WHERE owner_user_id = ? AND deleted_at IS NULL AND actor_id IS NOT NULL AND actor_id != ''
             GROUP BY actor_id ORDER BY c DESC LIMIT 80"
        );
        $st->execute([$ownerUserId]);
        foreach ($st as $row) {
            $bump((string) $row['a'], 2.0 * (float) $row['c'], 'past_interactions');
        }
    } catch (Throwable $e) {
    }

    // Global: frequent authors in the recent public firehose
    try {
        $recentCutoff = ap_db_driver() === 'pgsql'
            ? "NOW() - INTERVAL '14 days'"
            : "datetime('now', '-14 days')";
        $st = ap_db()->query(
            "SELECT actor_id AS a, COUNT(*) AS c FROM events
             WHERE type IN ('Create','Announce')
               AND COALESCE(action_taken,'') NOT IN ('deleted','blocked','rejected')
               AND actor_id IS NOT NULL AND actor_id != ''
               AND created_at >= {$recentCutoff}
             GROUP BY actor_id
             ORDER BY c DESC
             LIMIT 120"
        );
        foreach ($st as $row) {
            $bump((string) $row['a'], 1.0 * sqrt((float) $row['c']), 'global');
        }
    } catch (Throwable $e) {
    }

    uasort($scores, static function (array $a, array $b): int {
        return $b['score'] <=> $a['score'];
    });

    // Recommendation cards are served from a short-lived cache, but a cache
    // miss can still score dozens of candidates. Warm the bounded candidate
    // window in one remote_actors query before account serialization so the
    // cache-only account builder does not perform one metadata lookup per row.
    if (function_exists('ap_remote_actors_prefetch') && $scores !== []) {
        $prefetchIds = [];
        $prefetchCap = min(count($scores), max(80, $limit * 4));
        foreach (array_slice(array_keys($scores), 0, $prefetchCap) as $candidateId) {
            $candidateId = rtrim(trim((string) $candidateId), '/');
            if ($candidateId === '' || !str_starts_with($candidateId, 'https://')) {
                continue;
            }
            $prefetchIds[$candidateId] = true;
            if (preg_match('~^(https://[^/]+)/@([^/?#]+)$~', $candidateId, $pm)) {
                $prefetchIds[$pm[1] . '/users/' . rawurlencode(rawurldecode($pm[2]))] = true;
            } elseif (preg_match('~^(https://[^/]+)/users/([^/?#]+)$~', $candidateId, $pm)) {
                $user = rawurldecode($pm[2]);
                if ($user !== '' && !preg_match('/^\d{6,}$/', $user)) {
                    $prefetchIds[$pm[1] . '/@' . rawurlencode($user)] = true;
                }
            }
        }
        if ($prefetchIds !== []) {
            ap_remote_actors_prefetch(array_keys($prefetchIds));
        }
    }

    $out = [];
    // Oversample so we can skip thin/uncached profile shells without sync-fetching.
    $want = $limit;
    foreach ($scores as $actorId => $meta) {
        if (count($out) >= $want) {
            break;
        }
        $account = function_exists('ap_masto_suggestion_account')
            ? ap_masto_suggestion_account((string) $actorId)
            : null;
        if ($account === null) {
            continue;
        }
        // The Account serializer can resolve additional canonical aliases (notably
        // Bridgy-backed Bluesky actors); apply moderation to those before returning.
        if ($skip((string) ($account['uri'] ?? '')) || $skip((string) ($account['url'] ?? ''))) {
            continue;
        }
        // Followed under another spelling or on the other network: a Bluesky
        // handle whose DID is followed, or a fediverse account whose bio links
        // a followed Bluesky account (and the other way round). Cache reads
        // only, and only for the few candidates that reach the list.
        $crossHit = false;
        foreach (array_unique([(string) $actorId, (string) ($account['uri'] ?? ''), (string) ($account['url'] ?? '')]) as $ref) {
            foreach (ap_masto_suggestion_cross_keys(ap_db(), $ref) as $key) {
                if (isset($excludeKeys[$key]) || isset($hiddenKeys[$key])) {
                    $crossHit = true;
                    break 2;
                }
            }
        }
        if ($crossHit) {
            continue;
        }
        $sources = array_keys($meta['sources']);
        // Prefer past_interactions label when both apply (official apps show one primary source)
        $primary = in_array('past_interactions', $sources, true) ? 'past_interactions' : ($sources[0] ?? 'global');
        $out[] = [
            'source' => $primary,
            'sources' => $sources,
            'account' => $account,
        ];
    }
    return $out;
}

/** Cached recommendation serving; the expensive candidate build stays off the hot path. */
/**
 * How long a computed suggestions list is served before it is rebuilt.
 * Building one takes 4-5 s on prod (Caddy, 2026-12-03: ajax=who_to_follow
 * p50 5.3 s, ajax=home_suggestions p50 3.8 s), and with a 30 s window nearly
 * every page paid it. Anything that changes who should be suggested (follow,
 * unfollow, dismiss, graph sync) already bumps the owner's epoch in
 * ap_masto_suggestions_cache_clear(), which skips this cache at once; the
 * window only delays brand-new candidates. VAAK_SUGGESTIONS_FRESH_SECS
 * overrides it (30..3600).
 */
function ap_masto_suggestions_fresh_secs(): int
{
    $raw = getenv('VAAK_SUGGESTIONS_FRESH_SECS');
    if (is_string($raw) && preg_match('/^\d+$/', trim($raw))) {
        return max(30, min(3600, (int) trim($raw)));
    }
    return 600;
}

/**
 * How long a suggestions list may be served stale while one request rebuilds
 * it after the response (VAAK_SUGGESTIONS_STALE_SECS, 0 = always rebuild
 * inline). Who to follow loads were ~10 min apart, so with only the fresh
 * window nearly every load paid the ~5 s rebuild.
 */
function ap_masto_suggestions_stale_secs(): int
{
    $raw = getenv('VAAK_SUGGESTIONS_STALE_SECS');
    if (is_string($raw) && preg_match('/^\d+$/', trim($raw))) {
        return max(0, min(86400, (int) trim($raw)));
    }
    return 21600;
}

/** Rebuilds can run after the response only under PHP-FPM; CLI rebuilds inline. */
function ap_masto_suggestions_can_defer(): bool
{
    return PHP_SAPI !== 'cli';
}

/** Rebuild one suggestions list and store it in Redis and the file cache. */
function ap_masto_suggestions_v2_store(int $limit, string $redisKey, string $path, int $keepSecs, string $gen = ''): array
{
    $now = time();
    $items = ap_masto_suggestions_v2_uncached($limit);
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($redisKey, ['created_at' => $now, 'items' => $items], max(300, $keepSecs));
    }
    // The file copy carries the invalidation generations it was built under,
    // so a follow made since (epoch bump) never reads it back.
    @file_put_contents($path, json_encode(['created_at' => $now, 'gen' => $gen, 'items' => $items], JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $items;
}

function ap_masto_suggestions_v2(int $limit = 40): array
{
    $limit = max(1, min(80, $limit));
    $owner = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    $suggestServer = function_exists('ap_redis_generation') ? ap_redis_generation('vaak:recommend:epoch:v1:server') : '0';
    $suggestOwner = function_exists('ap_redis_generation') ? ap_redis_generation('vaak:recommend:epoch:v1:' . $owner) : '0';
    $suggestServer = function_exists('ap_redis_generation_token') ? ap_redis_generation_token($suggestServer) : '0';
    $suggestOwner = function_exists('ap_redis_generation_token') ? ap_redis_generation_token($suggestOwner) : '0';
    $fresh = ap_masto_suggestions_fresh_secs();
    $staleSecs = ap_masto_suggestions_stale_secs();
    $redisKey = 'vaak:recommend:v1:suggestions:' . $owner . ':' . $suggestServer . ':' . $suggestOwner . ':' . $limit;
    $gen = $suggestServer . ':' . $suggestOwner;
    $path = ap_masto_suggestions_cache_path($owner, $limit);
    $now = time();
    // Only the Redis copy may be served stale: its key carries the
    // invalidation generations, so a follow/unfollow never reads it.
    $staleItems = null;
    if (function_exists('ap_redis_json_get')) {
        $redisCached = ap_redis_json_get($redisKey);
        if (is_array($redisCached) && isset($redisCached['created_at'], $redisCached['items'])
            && is_array($redisCached['items'])) {
            $age = $now - (int) $redisCached['created_at'];
            if ($age <= $fresh) {
                return $redisCached['items'];
            }
            if ($age <= $fresh + $staleSecs) {
                $staleItems = $redisCached['items'];
            }
        }
    }
    $cached = null;
    if (is_file($path)) {
        $decoded = json_decode((string) @file_get_contents($path), true);
        // A file written before the last follow/unfollow/dismiss (or by an
        // older release with no generation) still lists who was just followed:
        // skip it. Clearing the file on invalidate is not enough, because the
        // process that bumps the epoch (graph sync, inbox) may not be able to
        // unlink a file another user wrote.
        // (A build that fails still falls back to it below.)
        if (is_array($decoded) && is_array($decoded['items'] ?? null)) {
            $cached = $decoded;
            if ((string) ($decoded['gen'] ?? '') === $gen
                && ($now - (int) ($decoded['created_at'] ?? 0)) <= $fresh) {
                return $decoded['items'];
            }
        }
    }
    if ($staleItems !== null && ap_masto_suggestions_can_defer()) {
        static $scheduled = [];
        if (!isset($scheduled[$redisKey])) {
            $scheduled[$redisKey] = true;
            $keep = $fresh + $staleSecs;
            register_shutdown_function(static function () use ($limit, $redisKey, $path, $keep, $gen): void {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                $lock = 'suggestions-refresh:' . sha1($redisKey);
                if (function_exists('ap_redis_lock') && !ap_redis_lock($lock, 120)) {
                    return; // another request is already rebuilding this list
                }
                try {
                    ap_masto_suggestions_v2_store($limit, $redisKey, $path, $keep, $gen);
                } catch (Throwable $e) {
                    error_log('[ap-masto] deferred suggestions refresh: ' . $e->getMessage());
                } finally {
                    if (function_exists('ap_redis_unlock')) {
                        ap_redis_unlock($lock);
                    }
                }
            });
        }
        return $staleItems;
    }
    try {
        return ap_masto_suggestions_v2_store($limit, $redisKey, $path, $fresh + $staleSecs, $gen);
    } catch (Throwable $e) {
        if (is_array($cached) && is_array($cached['items'] ?? null)
            && ($now - (int) ($cached['created_at'] ?? 0)) <= 300) {
            return $cached['items'];
        }
        throw $e;
    }
}

/**
 * Deprecated v1 shape: bare Account array.
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_suggestions_v1(int $limit = 40): array
{
    $out = [];
    foreach (ap_masto_suggestions_v2($limit) as $row) {
        if (!empty($row['account']) && is_array($row['account'])) {
            $out[] = $row['account'];
        }
    }
    return $out;
}

/**
 * Statuses containing a hashtag (local posts + mentions + federated firehose text).
 *
 * @return list<array<string,mixed>>
 */
/**
 * Local/mention posts matching any of the given hashtags (no events scan).
 *
 * @param list<string> $tagNames
 * @return list<array<string,mixed>>
 */
function ap_masto_timeline_hashtag_local(array $tagNames, int $limit = 20, ?string $maxId = null): array
{
    $escapeSql = ap_masto_search_like_escape_sql();
    $limit = max(1, min(40, $limit));
    $names = [];
    foreach ($tagNames as $n) {
        $n = ap_masto_normalize_tag_name((string) $n);
        if ($n !== '') {
            $names[$n] = true;
        }
    }
    $names = array_keys($names);
    if (!$names) {
        return [];
    }
    $before = ($maxId !== null && $maxId !== '') ? ap_masto_status_created_at_by_id((int) $maxId) : null;
    $out = [];
    $seenId = [];
    $ors = [];
    $params = [];
    foreach ($names as $n) {
        $ors[] = 'lower(content_text) LIKE ? ' . $escapeSql;
        $params[] = '%#' . str_replace(['%', '_'], ['\\%', '\\_'], $n) . '%';
        $ors[] = 'lower(COALESCE(spoiler_text,\'\')) LIKE ? ' . $escapeSql;
        $params[] = '%#' . str_replace(['%', '_'], ['\\%', '\\_'], $n) . '%';
    }
    try {
        $sql = 'SELECT * FROM masto_statuses WHERE (' . implode(' OR ', $ors) . ') ORDER BY local_id DESC LIMIT ?';
        $params[] = $limit * 3;
        $st = ap_db()->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll() as $row) {
            $status = ap_masto_status_from_row($row);
            $hit = false;
            foreach ($names as $n) {
                if (ap_masto_status_has_tag($status, $n)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
            $ts = (string) ($status['created_at'] ?? '');
            if ($before !== null && $ts !== '' && strcmp($ts, $before) >= 0) {
                continue;
            }
            $sid = (string) ($status['id'] ?? '');
            if ($sid !== '' && isset($seenId[$sid])) {
                continue;
            }
            if ($sid !== '') {
                $seenId[$sid] = true;
            }
            $out[] = $status;
            if (count($out) >= $limit) {
                return $out;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    $ors = [];
    $params = [];
    foreach ($names as $n) {
        $ors[] = 'lower(COALESCE(content,\'\')) LIKE ? ' . $escapeSql;
        $params[] = '%#' . str_replace(['%', '_'], ['\\%', '\\_'], $n) . '%';
    }
    try {
        $sql = 'SELECT * FROM mentions WHERE deleted_at IS NULL AND (' . implode(' OR ', $ors) . ') ORDER BY id DESC LIMIT ?';
        $params[] = $limit * 3;
        $st = ap_db()->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll() as $row) {
            $status = ap_masto_status_from_mention($row);
            $hit = false;
            foreach ($names as $n) {
                if (ap_masto_status_has_tag($status, $n)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
            $ts = (string) ($status['created_at'] ?? '');
            if ($before !== null && $ts !== '' && strcmp($ts, $before) >= 0) {
                continue;
            }
            $sid = (string) ($status['id'] ?? '');
            if ($sid !== '' && isset($seenId[$sid])) {
                continue;
            }
            if ($sid !== '') {
                $seenId[$sid] = true;
            }
            $out[] = $status;
            if (count($out) >= $limit) {
                break;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $out;
}

/**
 * True if a Mastodon status (or its reblog wrapper) contains #tag.
 */
function ap_masto_status_has_tag(array $status, string $tagName): bool
{
    $tagName = ap_masto_normalize_tag_name($tagName);
    if ($tagName === '') {
        return false;
    }
    $needle = '#' . mb_strtolower($tagName);
    $parts = [
        (string) ($status['content'] ?? ''),
        (string) ($status['spoiler_text'] ?? ''),
    ];
    $tagLists = [];
    if (!empty($status['tags']) && is_array($status['tags'])) {
        $tagLists[] = $status['tags'];
    }
    if (!empty($status['reblog']) && is_array($status['reblog'])) {
        $parts[] = (string) ($status['reblog']['content'] ?? '');
        $parts[] = (string) ($status['reblog']['spoiler_text'] ?? '');
        if (!empty($status['reblog']['tags']) && is_array($status['reblog']['tags'])) {
            $tagLists[] = $status['reblog']['tags'];
        }
    }
    foreach ($tagLists as $list) {
        foreach ($list as $t) {
            if (!is_array($t)) {
                continue;
            }
            if (ap_masto_normalize_tag_name((string) ($t['name'] ?? '')) === $tagName) {
                return true;
            }
        }
    }
    $blob = mb_strtolower(strip_tags(implode("\n", $parts)));
    if (str_contains($blob, $needle)) {
        return true;
    }
    return (bool) preg_match('/#' . preg_quote($tagName, '/') . '\b/ui', $blob);
}

/**
 * Event rows matching any followed hashtag (for admin Home + helpers).
 *
 * @return list<array<string,mixed>>
 */
/**
 * ap_masto_followed_tag_event_rows for the viewer, kept in Redis briefly.
 * The query is a LIKE scan over events summaries and cost 0.35-1.5 s of
 * each Ice Cubes Home head build (slow lines 2026-12-19) for at most ten
 * posts. Tag posts are a side dish in Home: a couple of minutes old is fine.
 * Blocks and mutes still apply when the page is assembled.
 * VAAK_MASTO_HOME_TAG_CACHE_SECS (default 180, 0 = off).
 *
 * @return list<array<string,mixed>>
 */
function ap_masto_followed_tag_event_rows_cached(int $limit): array
{
    $raw = getenv('VAAK_MASTO_HOME_TAG_CACHE_SECS');
    $secs = ($raw === false || trim((string) $raw) === '') ? 180 : max(0, min(1800, (int) $raw));
    $owner = function_exists('ap_db_masto_owner_user_id') ? (int) ap_db_masto_owner_user_id() : 0;
    if ($secs < 1 || $owner < 1 || !function_exists('ap_redis_json_get') || !function_exists('ap_redis_json_set')) {
        return ap_masto_followed_tag_event_rows($limit);
    }
    $key = 'vaak:masto:home-tag-rows:v1:' . $owner . ':' . $limit;
    $cached = ap_redis_json_get($key);
    if (is_array($cached) && is_array($cached['rows'] ?? null) && (int) ($cached['ts'] ?? 0) >= time() - $secs) {
        return array_values(array_filter($cached['rows'], 'is_array'));
    }
    $rows = ap_masto_followed_tag_event_rows($limit);
    ap_redis_json_set($key, ['ts' => time(), 'rows' => $rows], $secs);
    return $rows;
}

/**
 * `htag_a | htag_b` for tags the search indexer can have written
 * (letters, numbers and _, 2-64 long; same rule as the Rust Home's
 * followed_tag_tsquery). Null when no tag qualifies.
 *
 * @param list<string> $names normalized tag names
 */
function ap_masto_followed_tag_tsquery(array $names): ?string
{
    $parts = [];
    foreach ($names as $name) {
        $name = (string) $name;
        $len = mb_strlen($name);
        if ($len < 2 || $len > 64 || trim($name, '_') === '' || !preg_match('/^[\p{L}\p{N}_]+$/u', $name)) {
            continue;
        }
        $parts['htag_' . $name] = true;
    }
    return $parts !== [] ? implode(' | ', array_keys($parts)) : null;
}

/**
 * Followed-tag events found through the search docs' htag_ tokens (GIN on
 * ap_search_docs.body_tsv), as web Home does in Rust (ranked_warm.rs
 * FOLLOWED_TAG_INDEXED_SQL). The LIKE scan it replaces took 0.4-1.4 s of
 * each Ice Cubes Home build (2026-12-19/20). Last 14 days only, newest
 * first. Null when the index path is not there (SQLite, no body_tsv,
 * query error): the caller scans instead.
 * VAAK_MASTO_HOME_TAG_INDEX=0 always scans.
 *
 * @param list<string> $names
 * @return list<array<string,mixed>>|null
 */
function ap_masto_followed_tag_event_rows_indexed(array $names, int $limit): ?array
{
    $raw = strtolower(trim((string) getenv('VAAK_MASTO_HOME_TAG_INDEX')));
    if (in_array($raw, ['0', 'off', 'false', 'no'], true)) {
        return null;
    }
    $tsquery = ap_masto_followed_tag_tsquery($names);
    if ($tsquery === null) {
        return [];
    }
    $db = ap_db();
    if ((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
        return null;
    }
    $since = gmdate('Y-m-d\TH:i:s\Z', time() - 14 * 86400);
    try {
        $st = $db->prepare(
            "WITH hits AS (
                SELECT d.source_pk FROM ap_search_docs d
                WHERE d.source = 'event'
                  AND d.body_tsv @@ to_tsquery('simple', ?)
                  AND d.created_at >= ?
                ORDER BY d.created_at DESC
                LIMIT 600
             )
             SELECT events.* FROM events
             JOIN hits ON hits.source_pk = events.id
             WHERE events.summary IS NOT NULL AND events.summary != ''
               AND lower(COALESCE(events.type, '')) IN ('create', 'announce', 'update')
               AND events.action_taken IN ('log', 'local_observe')
             ORDER BY events.id DESC
             LIMIT " . max(1, min(600, $limit))
        );
        $st->execute([$tsquery, $since]);
        $rows = $st->fetchAll();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return null;
    }
}

function ap_masto_followed_tag_event_rows(int $limit = 80, ?int $ownerUserId = null): array
{
    $escapeSql = ap_masto_search_like_escape_sql();
    $limit = max(1, min(200, $limit));
    $tags = [];
    foreach (ap_masto_followed_tags(0, $ownerUserId) as $tag) {
        $n = ap_masto_normalize_tag_name((string) ($tag['name'] ?? ''));
        if ($n !== '') {
            $tags[$n] = true;
        }
    }
    if (!$tags) {
        return [];
    }
    $names = array_keys($tags);
    // One query with OR of LIKE patterns (bound; capped tag count)
    $names = array_slice($names, 0, 40);
    $ors = [];
    $params = [];
    foreach ($names as $n) {
        $ors[] = 'lower(summary) LIKE ? ' . $escapeSql;
        $params[] = '%#' . str_replace(['%', '_'], ['\\%', '\\_'], $n) . '%';
    }
    $sql = "SELECT * FROM events
            WHERE summary IS NOT NULL AND summary != ''
              AND lower(COALESCE(type,'')) IN ('create','announce','update')
              AND (action_taken = 'log' OR action_taken = 'local_observe')
              AND (" . implode(' OR ', $ors) . ")
            ORDER BY id DESC LIMIT ?";
    $params[] = max($limit * 3, 60);
    $out = [];
    $seen = [];
    try {
        $rows = ap_masto_followed_tag_event_rows_indexed($names, max($limit * 3, 60));
        if ($rows === null) {
            $st = ap_db()->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();
        }
        foreach ($rows as $row) {
            $sum = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $matched = false;
            foreach ($names as $n) {
                if (preg_match('/#' . preg_quote($n, '/') . '\b/ui', $sum)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
            $aid = (string) ($row['actor_id'] ?? '');
            if ($aid === '' || (function_exists('ap_row_is_hidden')
                ? ap_row_is_hidden($aid, $row['host'] ?? null, ap_db_masto_owner_user_id())
                : (function_exists('ap_row_is_blocked') && ap_row_is_blocked($aid, $row['host'] ?? null)))) {
                continue;
            }
            // Skip local actors' mirrored copies (any invitee / cmdr_nova)
            if (ap_masto_is_local_actor_url($aid) || str_contains($aid, 'mkultra.monster/users/')) {
                continue;
            }
            $oid = rtrim((string) ($row['object_id'] ?? ''), '/');
            $key = $oid !== '' ? $oid : ('e:' . (string) ($row['id'] ?? ''));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $row['_from_followed_tag'] = true;
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $out;
}

function ap_masto_timeline_hashtag(string $name, int $limit = 20, ?string $maxId = null, ?string $sinceId = null): array
{
    $name = ap_masto_normalize_tag_name($name);
    $limit = max(1, min(40, $limit));
    if ($name === '') {
        return [];
    }
    // Match #tag as a word-ish boundary in HTML/plain text
    $needle = '#' . $name;
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($needle)) . '%';
    $before = ($maxId !== null && $maxId !== '') ? ap_masto_status_created_at_by_id((int) $maxId) : null;
    $after = ($sinceId !== null && $sinceId !== '') ? ap_masto_status_created_at_by_id((int) $sinceId) : null;
    $sqlTime = static function (?string $ts): ?string {
        if ($ts === null || $ts === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($ts))->format('c');
        } catch (Throwable $e) {
            return null;
        }
    };
    $beforeSql = $sqlTime($before);
    $afterSql = $sqlTime($after);
    // Each source pages by its own time column with the cursor in SQL, then
    // the sources merge newest-first. The old version read the newest rows of
    // each table with no cursor and appended them source by source, so the
    // tag page ran dry after a page or two and the next max_id could jump
    // backwards past newer posts.
    $bounds = static function (string $column) use ($beforeSql, $afterSql): array {
        $sql = '';
        $params = [];
        if ($beforeSql !== null) {
            $sql .= ' AND ' . $column . ' < ?';
            $params[] = $beforeSql;
        }
        if ($afterSql !== null) {
            $sql .= ' AND ' . $column . ' > ?';
            $params[] = $afterSql;
        }
        return [$sql, $params];
    };

    $candidates = [];
    $accept = static function (array $status) use (&$candidates, $name, $before, $after): void {
        if (!ap_masto_status_has_tag($status, $name)) {
            return;
        }
        $ts = (string) ($status['created_at'] ?? '');
        if ($before !== null && $ts !== '' && strcmp($ts, $before) >= 0) {
            return;
        }
        if ($after !== null && $ts !== '' && strcmp($ts, $after) <= 0) {
            return;
        }
        $candidates[] = $status;
    };

    try {
        [$bSql, $bParams] = $bounds('published');
        $st = ap_db()->prepare(
            "SELECT * FROM masto_statuses
             WHERE (lower(content_text) LIKE ? OR lower(COALESCE(spoiler_text,'')) LIKE ?)" . $bSql . "
             ORDER BY published DESC, local_id DESC LIMIT ?"
        );
        $st->execute(array_merge([$like, $like], $bParams, [$limit * 2]));
        foreach ($st->fetchAll() as $row) {
            $accept(ap_masto_status_from_row($row));
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        [$bSql, $bParams] = $bounds('created_at');
        $st = ap_db()->prepare(
            "SELECT * FROM mentions
             WHERE deleted_at IS NULL AND lower(COALESCE(content,'')) LIKE ?" . $bSql . "
             ORDER BY created_at DESC, id DESC LIMIT ?"
        );
        $st->execute(array_merge([$like], $bParams, [$limit * 2]));
        foreach ($st->fetchAll() as $row) {
            $accept(ap_masto_status_from_mention($row));
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Creates + Announces (relay hashtag firehose is mostly Announce)
    try {
        [$bSql, $bParams] = $bounds('created_at');
        $st = ap_db()->prepare(
            "SELECT * FROM events
             WHERE summary IS NOT NULL AND summary != ''
               AND lower(COALESCE(type,'')) IN ('create','announce','update')
               AND lower(summary) LIKE ?
               AND (action_taken = 'log' OR action_taken = 'local_observe')" . $bSql . "
             ORDER BY created_at DESC, id DESC LIMIT ?"
        );
        $st->execute(array_merge([$like], $bParams, [$limit * 3]));
        foreach ($st->fetchAll() as $row) {
            $sum = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('/#' . preg_quote($name, '/') . '\b/ui', $sum)) {
                continue;
            }
            $status = ap_masto_status_from_event($row);
            if ($status) {
                $accept($status);
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    usort($candidates, static function (array $a, array $b): int {
        $cmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        return $cmp !== 0 ? $cmp : strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
    });
    $out = [];
    $seenId = [];
    $seenUri = [];
    foreach ($candidates as $status) {
        $sid = (string) ($status['id'] ?? '');
        if ($sid !== '') {
            if (isset($seenId[$sid])) {
                continue;
            }
            $seenId[$sid] = true;
        }
        $uri = rtrim((string) ($status['uri'] ?? $status['url'] ?? ''), '/');
        $uri = preg_replace('#^http://#i', 'https://', $uri) ?? $uri;
        if ($uri !== '') {
            if (isset($seenUri[$uri])) {
                continue;
            }
            $seenUri[$uri] = true;
        }
        $out[] = $status;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Local status text search (own posts + mentions + federated events).
 * Hashtag queries (#feet) match tag tokens in content/summary, not only literal substrings.
 *
 * @return list<array<string,mixed>>
 */
/** PostgreSQL PDO scans backslash escapes while counting placeholders.
 * An explicit E-string with two SQL backslashes preserves the intended single
 * LIKE escape character and keeps every following parameter visible to PDO.
 * SQLite retains its ordinary one-character literal.
 */
function ap_masto_search_like_escape_sql(): string
{
    return ap_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
        ? "ESCAPE E'\\\\'"
        : "ESCAPE '\\'";
}

function ap_masto_search_statuses(string $q, int $limit): array
{
    $q = trim(ap_fix_utf8($q));
    if ($q === '' || mb_strlen($q) < 2) {
        return [];
    }
    if (mb_strlen($q) > 200) {
        $q = mb_substr($q, 0, 200);
    }
    $qLower = mb_strtolower($q);
    $escapeSql = ap_masto_search_like_escape_sql();
    // Only explicit #tag queries use hashtag-precision mode.
    // Bare words (linux, queuing, …) stay normal FTS text search so posts
    // without a #hashtag still match.
    $tagName = '';
    if (str_starts_with($qLower, '#')) {
        $tagName = ap_masto_normalize_tag_name($q);
    }

    $out = [];
    $seenIds = [];

    $push = static function (array $status) use (&$out, &$seenIds, $limit): void {
        if (count($out) >= $limit) {
            return;
        }
        $id = (string) ($status['id'] ?? '');
        if ($id === '' || isset($seenIds[$id])) {
            return;
        }
        $seenIds[$id] = true;
        $out[] = $status;
    };

    // Prefer local FTS5 index (scales to 10^5+ docs). Falls back to LIKE if unavailable.
    if (!function_exists('ap_search_fts_available')) {
        require_once __DIR__ . '/ap-search-fts.php';
    }
    if (function_exists('ap_search_fts_available') && ap_search_fts_available()) {
        $hits = ap_search_fts_query($q, max($limit * 3, 40), $tagName);
        // Hydrate FTS hits in bounded set-based queries (incl. bsky_post via object_id).
        // Hashtag search previously ignored ~90% bsky_post FTS hits and fell back to a
        // sequential lower(text) LIKE scan on bsky_posts — that made tag clicks feel slow.
        $hitIds = ['status' => [], 'mention' => [], 'event' => []];
        $bskyUris = [];
        foreach ($hits as $hit) {
            $source = (string) ($hit['source'] ?? '');
            $pk = (int) ($hit['source_pk'] ?? 0);
            if ($pk > 0 && isset($hitIds[$source])) {
                $hitIds[$source][$pk] = true;
            }
            if ($source === 'bsky_post') {
                $oid = trim((string) ($hit['object_id'] ?? ''));
                if (str_starts_with($oid, 'at://')) {
                    $bskyUris[$oid] = true;
                }
            }
        }
        $hydrated = ['status' => [], 'mention' => [], 'event' => [], 'bsky_post' => []];
        $canonByObject = [];
        try {
            foreach ($hitIds as $source => $idsMap) {
                $ids = array_keys($idsMap);
                if ($ids === []) {
                    continue;
                }
                foreach (array_chunk($ids, 120) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $sql = $source === 'status'
                        ? "SELECT * FROM masto_statuses WHERE local_id IN ($ph)"
                        : ($source === 'mention'
                            ? "SELECT * FROM mentions WHERE id IN ($ph) AND deleted_at IS NULL"
                            : "SELECT * FROM events WHERE id IN ($ph)");
                    $st = ap_db()->prepare($sql);
                    $st->execute($chunk);
                    $key = $source === 'status' ? 'local_id' : 'id';
                    foreach ($st->fetchAll() ?: [] as $row) {
                        if (is_array($row)) {
                            $hydrated[$source][(int) ($row[$key] ?? 0)] = $row;
                        }
                    }
                }
            }
            // Batch-remap Announce/Like FTS rows onto Create/Update for the same object URL.
            $announceObjects = [];
            foreach ($hydrated['event'] as $evRow) {
                $evType = strtolower((string) ($evRow['type'] ?? ''));
                $evObject = rtrim((string) ($evRow['object_id'] ?? ''), '/');
                if ($evObject !== '' && !in_array($evType, ['create', 'update'], true)) {
                    $announceObjects[$evObject] = true;
                    $announceObjects[$evObject . '/'] = true;
                }
            }
            if ($announceObjects !== []) {
                $oids = array_keys($announceObjects);
                foreach (array_chunk($oids, 80) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $st = ap_db()->prepare(
                        "SELECT * FROM events
                         WHERE (object_id IN ($ph))
                           AND type IN ('Create', 'Update')
                           AND COALESCE(action_taken, '') != 'deleted'
                         ORDER BY CASE type WHEN 'Create' THEN 0 ELSE 1 END ASC, id DESC"
                    );
                    $st->execute($chunk);
                    foreach ($st->fetchAll() ?: [] as $cr) {
                        if (!is_array($cr)) {
                            continue;
                        }
                        $oid = rtrim((string) ($cr['object_id'] ?? ''), '/');
                        if ($oid !== '' && !isset($canonByObject[$oid])) {
                            $canonByObject[$oid] = $cr;
                        }
                    }
                }
            }
            if ($bskyUris !== []) {
                if (function_exists('ap_bsky_posts_migrate')) {
                    ap_bsky_posts_migrate();
                }
                $uris = array_keys($bskyUris);
                foreach (array_chunk($uris, 80) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $st = ap_db()->prepare(
                        "SELECT bsky_uri, raw_json FROM bsky_posts WHERE bsky_uri IN ($ph) AND raw_json IS NOT NULL"
                    );
                    $st->execute($chunk);
                    foreach ($st->fetchAll() ?: [] as $brow) {
                        if (!is_array($brow)) {
                            continue;
                        }
                        $uriKey = (string) ($brow['bsky_uri'] ?? '');
                        if ($uriKey !== '') {
                            $hydrated['bsky_post'][$uriKey] = $brow;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Fall through with whatever source maps were hydrated; search is
            // best-effort and the LIKE fallback remains available below.
        }
        foreach ($hits as $hit) {
            // Under the API budget, answer with the posts built so far.
            if ($out !== [] && !ap_masto_search_budget_allows()) {
                break;
            }
            $source = (string) ($hit['source'] ?? '');
            $pk = (int) ($hit['source_pk'] ?? 0);
            try {
                if ($source === 'status') {
                    if ($pk <= 0) {
                        continue;
                    }
                    $row = $hydrated['status'][$pk] ?? null;
                    if (is_array($row)) {
                        $push(ap_masto_status_from_row($row));
                    }
                } elseif ($source === 'mention') {
                    if ($pk <= 0) {
                        continue;
                    }
                    $row = $hydrated['mention'][$pk] ?? null;
                    if (is_array($row)) {
                        $push(ap_masto_status_from_mention($row));
                    }
                } elseif ($source === 'event') {
                    if ($pk <= 0) {
                        continue;
                    }
                    $row = $hydrated['event'][$pk] ?? null;
                    if (is_array($row)) {
                        if ($tagName !== '') {
                            $sum = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            // Prefer real #tag token; FTS may also match bare word via htag:
                            if (!preg_match('/#' . preg_quote($tagName, '/') . '\b/ui', $sum)) {
                                continue;
                            }
                        }
                        $evType = strtolower((string) ($row['type'] ?? ''));
                        $evObject = rtrim((string) ($row['object_id'] ?? ''), '/');
                        if ($evObject !== '' && !in_array($evType, ['create', 'update'], true)
                            && isset($canonByObject[$evObject])
                        ) {
                            $row = $canonByObject[$evObject];
                        }
                        $status = ap_masto_status_from_event($row);
                        if (is_array($status)) {
                            $push($status);
                        }
                    }
                } elseif ($source === 'bsky_post') {
                    $oid = trim((string) ($hit['object_id'] ?? ''));
                    $brow = $oid !== '' ? ($hydrated['bsky_post'][$oid] ?? null) : null;
                    if (is_array($brow)) {
                        $raw = json_decode((string) ($brow['raw_json'] ?? ''), true);
                        $post = is_array($raw['post'] ?? null) ? $raw['post'] : $raw;
                        if (is_array($post)) {
                            $text = (string) (($post['record']['text'] ?? '') ?: ($post['text'] ?? ''));
                            if ($tagName === '' || preg_match('/#' . preg_quote($tagName, '/') . '\b/ui', $text)) {
                                $status = ap_masto_bsky_trend_status($post);
                                if (is_array($status)) {
                                    $push($status);
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // skip bad row
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        // LIKE scan only when FTS hydration under-filled (legacy / sparse index).
        // Hashtag queries with indexed bsky_post docs should skip this path.
        // The Mastodon API reads only the index, as Mastodon does: this scan
        // walks 30 days of cached Bluesky text.
        if (count($out) < $limit && !ap_masto_search_api_mode()) {
            try {
                if (function_exists('ap_bsky_posts_migrate')) {
                    ap_bsky_posts_migrate();
                }
                $needle = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $qLower) . '%';
                $bskySt = ap_db()->prepare(
                    'SELECT raw_json FROM bsky_posts
                     WHERE published_at >= ? AND text IS NOT NULL AND lower(text) LIKE ? ' . $escapeSql . '
                     ORDER BY published_at DESC LIMIT ?'
                );
                $bskySt->execute([gmdate('c', time() - (30 * 86400)), $needle, max(40, ($limit - count($out)) * 3)]);
                foreach ($bskySt->fetchAll() ?: [] as $bskyRow) {
                    $raw = json_decode((string) ($bskyRow['raw_json'] ?? ''), true);
                    $post = is_array($raw['post'] ?? null) ? $raw['post'] : $raw;
                    if (!is_array($post)) {
                        continue;
                    }
                    $text = (string) (($post['record']['text'] ?? '') ?: ($post['text'] ?? ''));
                    if ($tagName !== '' && !preg_match('/#' . preg_quote($tagName, '/') . '\\b/ui', $text)) {
                        continue;
                    }
                    $status = ap_masto_bsky_trend_status($post);
                    if (is_array($status)) {
                        $push($status);
                    }
                    if (count($out) >= $limit) {
                        break;
                    }
                }
            } catch (Throwable $e) {
                // Optional Bluesky cache must never break local search.
            }
        }
        if ($out) {
            return array_slice($out, 0, $limit);
        }
        // Empty FTS result is authoritative once backfill is done.
        if ((ap_search_fts_meta_get('backfill_phase') ?? '') === 'done') {
            return [];
        }
    }

    $likeNeedle = $tagName !== '' ? '#' . $tagName : $qLower;
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $likeNeedle) . '%';

    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT * FROM masto_statuses
             WHERE lower(content_text) LIKE ? $escapeSql
                OR lower(COALESCE(spoiler_text,'')) LIKE ? $escapeSql
             ORDER BY local_id DESC LIMIT ?"
        );
        $st->execute([$like, $like, $limit]);
        foreach ($st->fetchAll() as $row) {
            $push(ap_masto_status_from_row($row));
        }
    } catch (Throwable $e) {
        // ignore
    }
    if (count($out) >= $limit) {
        return $out;
    }

    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT * FROM mentions
             WHERE deleted_at IS NULL AND lower(COALESCE(content,'')) LIKE ? $escapeSql
             ORDER BY id DESC LIMIT ?"
        );
        $st->execute([$like, $limit]);
        foreach ($st->fetchAll() as $row) {
            $push(ap_masto_status_from_mention($row));
            if (count($out) >= $limit) {
                return $out;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Federated notes / boosts in the events firehose (hashtag / keyword hits).
    // Relay traffic is often Announce with the post text in summary.
    if (ap_masto_search_budget_allows()) try {
        $st = ap_db()->prepare(
            "SELECT * FROM events
             WHERE summary IS NOT NULL AND summary != ''
               AND lower(summary) LIKE ? $escapeSql
               AND lower(COALESCE(type,'')) IN ('create','update','announce','note')
             ORDER BY id DESC LIMIT ?"
        );
        $st->execute([$like, max($limit * 4, 60)]);
        foreach ($st->fetchAll() as $row) {
            // For hashtags, require a real #tag token (avoid matching "feet" inside unrelated words)
            if ($tagName !== '') {
                $sum = html_entity_decode((string) ($row['summary'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('/#' . preg_quote($tagName, '/') . '\b/ui', $sum)) {
                    continue;
                }
            }
            $status = ap_masto_status_from_event($row);
            if (is_array($status)) {
                // Canonicalize Announce → Create when cheap (single lookup is OK here;
                // this LIKE fallback is already a cold path).
                $evType = strtolower((string) ($row['type'] ?? ''));
                $evObject = rtrim((string) ($row['object_id'] ?? ''), '/');
                if ($evObject !== '' && !in_array($evType, ['create', 'update'], true)
                    && function_exists('ap_event_by_object_id')
                ) {
                    $canon = ap_event_by_object_id($evObject);
                    if (is_array($canon) && !empty($canon['id'])
                        && (int) ($canon['id'] ?? 0) !== (int) ($row['id'] ?? 0)
                    ) {
                        $canonStatus = ap_masto_status_from_event($canon);
                        if (is_array($canonStatus)) {
                            $status = $canonStatus;
                        }
                    }
                }
                $push($status);
            }
            if (count($out) >= $limit) {
                break;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Search the local Bluesky cache as a fallback. This never performs a
    // network request; feed workers are responsible for warming bsky_posts.
    if (ap_masto_search_budget_allows()) try {
        if (function_exists('ap_bsky_posts_migrate')) {
            ap_bsky_posts_migrate();
        }
        $needle = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $qLower) . '%';
        $bskySt = ap_db()->prepare(
            'SELECT raw_json FROM bsky_posts
             WHERE published_at >= ? AND text IS NOT NULL AND lower(text) LIKE ? ' . $escapeSql . '
             ORDER BY published_at DESC LIMIT ?'
        );
        $bskySt->execute([gmdate('c', time() - (30 * 86400)), $needle, max(80, $limit * 5)]);
        foreach ($bskySt->fetchAll() ?: [] as $bskyRow) {
            $raw = json_decode((string) ($bskyRow['raw_json'] ?? ''), true);
            $post = is_array($raw['post'] ?? null) ? $raw['post'] : $raw;
            if (!is_array($post)) {
                continue;
            }
            $text = (string) (($post['record']['text'] ?? '') ?: ($post['text'] ?? ''));
            if ($tagName !== '' && !preg_match('/#' . preg_quote($tagName, '/') . '\\b/ui', $text)) {
                continue;
            }
            $status = ap_masto_bsky_trend_status($post);
            if (is_array($status)) {
                $push($status);
            }
            if (count($out) >= $limit) {
                break;
            }
        }
    } catch (Throwable $e) {
        // Optional Bluesky cache must never break local search.
    }

    return array_slice($out, 0, $limit);
}

/** True if hashtag was recently seen in local cache (cheap existence check). */
function ap_masto_search_tag_seen(string $name): bool
{
    $escapeSql = ap_masto_search_like_escape_sql();
    $name = ap_masto_normalize_tag_name($name);
    if ($name === '') {
        return false;
    }
    if (!function_exists('ap_search_fts_exists')) {
        require_once __DIR__ . '/ap-search-fts.php';
    }
    if (function_exists('ap_search_fts_exists') && ap_search_fts_available() && ap_search_fts_exists('#' . $name, $name)) {
        return true;
    }
    $needle = '%#' . str_replace(['%', '_'], ['\\%', '\\_'], $name) . '%';
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM events WHERE summary IS NOT NULL AND lower(summary) LIKE ? $escapeSql LIMIT 1"
        );
        $st->execute([$needle]);
        if ($st->fetchColumn()) {
            return true;
        }
    } catch (Throwable $e) {
        // ignore
    }
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM outbox_notes WHERE lower(COALESCE(content,'')) LIKE ? $escapeSql LIMIT 1"
        );
        $st->execute([$needle]);
        if ($st->fetchColumn()) {
            return true;
        }
    } catch (Throwable $e) {
        // ignore
    }
    return false;
}

/**
 * Find an Announce whose fabricated inner Note id matches $statusId.
 * Covers type-8 announce_inner ids and legacy type-1 crc32 phantoms (pre-fix).
 *
 * @return array<string,mixed>|null events row
 */
function ap_masto_announce_row_for_inner_synth_id(int $statusId): ?array
{
    $p = ap_masto_parse_public_status_id($statusId);
    if (!$p || (int) ($p['ver'] ?? 0) !== 2) {
        return null;
    }
    $type = (string) ($p['type'] ?? '');
    // type 8 = current; type event with missing row = legacy phantom inners
    if ($type !== 'announce_inner' && $type !== 'event') {
        return null;
    }
    $dbMod = (int) ($p['db_id'] ?? 0);
    $sec = (int) ($p['sec'] ?? 0);
    if ($dbMod < 0 || $sec < 1) {
        return null;
    }
    $from = gmdate('c', max(0, $sec - 2));
    $to = gmdate('c', $sec + 2);
    try {
        $st = ap_db()->prepare(
            "SELECT * FROM events
             WHERE type = 'Announce'
               AND created_at >= ? AND created_at <= ?
             ORDER BY id DESC
             LIMIT 80"
        );
        $st->execute([$from, $to]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($rows) || !$rows) {
        return null;
    }
    $wantType = $type === 'announce_inner' ? 8 : 1;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $oid = rtrim((string) ($row['object_id'] ?? ''), '/');
        if ($oid === '') {
            continue;
        }
        $created = (string) ($row['created_at'] ?? '');
        $cand = ap_masto_snowflake_id($created !== '' ? $created : gmdate('c', $sec), abs(crc32($oid)) % 100000000, $wantType);
        if ((int) $cand === $statusId) {
            return $row;
        }
        // Also accept type-8 match when client still holds a legacy type-1 id
        // for the same object (or vice versa) within the same second window.
        $altType = $wantType === 8 ? 1 : 8;
        $alt = ap_masto_snowflake_id($created !== '' ? $created : gmdate('c', $sec), abs(crc32($oid)) % 100000000, $altType);
        if ((int) $alt === $statusId) {
            return $row;
        }
    }
    return null;
}

/**
 * Build interaction pack for a synthetic boost-inner status id.
 *
 * @return array{status:array<string,mixed>,object_id:string,target_actor:?string,is_ours:bool}|null
 */
function ap_masto_resolve_announce_inner_interaction(int $statusId): ?array
{
    $erow = ap_masto_announce_row_for_inner_synth_id($statusId);
    if ($erow === null) {
        return null;
    }
    $full = ap_masto_status_from_event($erow);
    if (!$full) {
        return null;
    }
    // Prefer the inner Note entity — Ice Cubes bookmarks/favourites that id.
    $status = $full;
    if (!empty($full['reblog']) && is_array($full['reblog'])) {
        $status = $full['reblog'];
    }
    $status['id'] = (string) $statusId;
    $objectId = rtrim((string) ($status['uri'] ?? $erow['object_id'] ?? ''), '/');
    $actor = null;
    if (!empty($status['account']['url']) && is_string($status['account']['url'])) {
        $actor = (string) $status['account']['url'];
    } elseif (!empty($status['account']['uri']) && is_string($status['account']['uri'])) {
        $actor = (string) $status['account']['uri'];
    } else {
        $orig = ap_masto_announce_original_actor($erow);
        $actor = is_string($orig) && $orig !== '' ? $orig : null;
    }
    $ourPrefix = ap_masto_session_actor_id();
    $isOurs = $objectId !== '' && (
        $objectId === $ourPrefix
        || str_starts_with($objectId, $ourPrefix . '/')
    );
    if (!$isOurs && is_string($actor) && rtrim($actor, '/') === $ourPrefix) {
        $isOurs = true;
    }
    return [
        'status' => $status,
        'object_id' => $objectId,
        'target_actor' => $actor,
        'is_ours' => $isOurs,
    ];
}

/**
 * Resolve a boost target from its status id, falling back to the canonical
 * object URI. Rust cards (Home/Local/profile) paint local notes with synthetic
 * snowflakes that PHP cannot map back to masto_statuses, so the web controller
 * already fell back to the object URI. The action-queue worker must do the
 * same, or local-to-local boosts stay stuck as "status no longer available"
 * (no masto_reblogs row, no Announce, no Bluesky repost). Cache-only.
 *
 * @return array{status:array<string,mixed>,object_id:string,target_actor:?string,is_ours:bool}|null
 */
function ap_masto_resolve_boost_target(int $statusId, string $objectId): ?array
{
    $objectId = rtrim(trim($objectId), '/');
    $objectId = preg_replace('/#announce-\d+$/', '', $objectId) ?? $objectId;
    $resolved = $statusId > 0 ? ap_masto_resolve_status_interaction($statusId) : null;
    if ($resolved !== null) {
        $resolvedObject = rtrim((string) ($resolved['object_id'] ?? ''), '/');
        $inner = $resolved['status']['reblog']['uri'] ?? null;
        $innerObject = is_string($inner) ? rtrim($inner, '/') : '';
        // A synthetic id can decode to an unrelated row; trust it only when
        // it lands on the object the card actually submitted.
        if ($objectId === '' || $resolvedObject === $objectId || $innerObject === $objectId) {
            return $resolved;
        }
    }
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return $resolved;
    }
    $cached = ap_masto_lookup_status_by_object_url($objectId, 0, false, true);
    if (!is_array($cached)) {
        return $resolved;
    }
    $actor = '';
    if (is_array($cached['account'] ?? null)) {
        $actor = (string) (($cached['account']['uri'] ?? '') ?: ($cached['account']['url'] ?? ''));
    }
    $session = rtrim((string) ap_masto_session_actor_id(), '/');
    return [
        'status' => $cached,
        'object_id' => $objectId,
        'target_actor' => $actor !== '' ? $actor : null,
        'is_ours' => $session !== '' && str_starts_with($objectId, $session . '/'),
    ];
}

/**
 * Resolve a public Mastodon status id for favourite/bookmark (local, event, mention, DM).
 *
 * @return array{status:array<string,mixed>,object_id:string,target_actor:?string,is_ours:bool}|null
 */
function ap_masto_resolve_status_interaction(int $statusId): ?array
{
    if ($statusId <= 0) {
        return null;
    }
    // Session actor — not hard-coded cmdr_nova (invitees interact with peers)
    $ourPrefix = ap_masto_session_actor_id();

    $pack = static function (array $status, string $objectId, ?string $targetActor) use ($ourPrefix): array {
        $objectId = rtrim($objectId, '/');
        $isOurs = $objectId !== '' && (
            $objectId === $ourPrefix
            || str_starts_with($objectId, $ourPrefix . '/')
        );
        if (!$isOurs && is_string($targetActor) && rtrim($targetActor, '/') === $ourPrefix) {
            $isOurs = true;
        }
        return [
            'status' => $status,
            'object_id' => $objectId,
            'target_actor' => $targetActor,
            'is_ours' => $isOurs,
        ];
    };

    $row = ap_masto_local_row_from_public_id($statusId)
        ?? (($statusId < 2000000) ? ap_masto_status_by_local_id($statusId) : null);
    if ($row) {
        $status = ap_masto_status_from_row($row);
        if (!ap_masto_viewer_can_see_status($status, ap_db_masto_owner_user_id())) {
            return null;
        }
        $noteId = (string) ($row['note_id'] ?? '');
        $noteActor = null;
        if ($noteId !== '' && preg_match('#^(https://mkultra\.monster/users/[A-Za-z0-9_]+)/#', $noteId, $nm)) {
            $noteActor = $nm[1];
        }
        return $pack($status, $noteId, $noteActor);
    }

    $mentionId = ap_masto_mention_id_from_status_id($statusId);
    if ($mentionId !== null) {
        $st = ap_db()->prepare('SELECT * FROM mentions WHERE id = ? AND owner_user_id = ? AND deleted_at IS NULL');
        $st->execute([$mentionId, ap_db_masto_owner_user_id()]);
        $mrow = $st->fetch();
        if (is_array($mrow)) {
            $status = ap_masto_status_from_mention($mrow);
            $objectId = (string) ($mrow['object_id'] ?? '');
            $actor = (string) ($mrow['actor_id'] ?? '');
            return $pack($status, $objectId, $actor !== '' ? $actor : null);
        }
    }

    $eventId = ap_masto_event_id_from_status_id($statusId);
    if ($eventId !== null) {
        $st = ap_db()->prepare('SELECT * FROM events WHERE id = ?');
        $st->execute([$eventId]);
        $erow = $st->fetch();
        if (is_array($erow)) {
            $status = ap_masto_status_from_event($erow);
            if ($status) {
                $objectId = (string) ($erow['object_id'] ?? '');
                $actor = (string) ($erow['actor_id'] ?? '');
                return $pack($status, $objectId, $actor !== '' ? $actor : null);
            }
        }
        // Legacy: boost inners used type=1 + crc32(object) and looked like missing events.
        $synth = ap_masto_resolve_announce_inner_interaction($statusId);
        if ($synth !== null) {
            return $synth;
        }
    }

    // Current type-8 announce_inner snowflakes
    $parsed = ap_masto_parse_public_status_id($statusId);
    if ($parsed && ($parsed['type'] ?? '') === 'announce_inner') {
        $synth = ap_masto_resolve_announce_inner_interaction($statusId);
        if ($synth !== null) {
            return $synth;
        }
    }

    // Our Local timeline represents a stored boost with a type-4
    // `boost_status_id`. Resolve that wrapper before rejecting the action: a
    // user may boost a post that somebody else already boosted, and the
    // wrapper's synthetic id is not present in `masto_statuses` or `events`.
    // Keep the original object URI as the interaction target so
    // `ap_masto_reblog_perform()` can never announce another boost wrapper.
    $boostRow = function_exists('ap_masto_reblog_row_by_boost_id')
        ? ap_masto_reblog_row_by_boost_id((string) $statusId)
        : null;
    if ($boostRow === null && $parsed && ($parsed['type'] ?? '') === 'reblog'
        && (int) ($parsed['db_id'] ?? 0) > 0) {
        try {
            $st = ap_db()->prepare('SELECT * FROM masto_reblogs WHERE id = ?');
            $st->execute([(int) $parsed['db_id']]);
            $candidate = $st->fetch();
            $boostRow = is_array($candidate) ? $candidate : null;
        } catch (Throwable $e) {
            $boostRow = null;
        }
    }
    if (is_array($boostRow)) {
        $original = null;
        $origSid = (int) ($boostRow['status_id'] ?? 0);
        if ($origSid > 0 && $origSid !== $statusId) {
            $origResolved = ap_masto_resolve_status_interaction($origSid);
            $original = is_array($origResolved['status'] ?? null)
                ? $origResolved['status']
                : null;
        }
        $objectId = rtrim((string) ($boostRow['object_id'] ?? ''), '/');
        if ($original === null && $objectId !== ''
            && function_exists('ap_masto_lookup_status_by_object_url')) {
            // Cache-only lookup; actions must stay responsive and must not
            // turn a boost click into a synchronous remote fetch.
            $original = ap_masto_lookup_status_by_object_url($objectId, 0, false);
        }
        if ($original === null && $objectId !== '') {
            // A thin original still contains everything the boost mutation
            // needs. The next timeline warm can hydrate its body/media.
            $original = [
                'id' => (string) ($boostRow['status_id'] ?? $statusId),
                'uri' => $objectId,
                'url' => $objectId,
                'content' => '',
                'account' => [],
                'reblog' => null,
            ];
        }
        if (is_array($original) && $objectId !== '') {
            $targetActor = trim((string) ($boostRow['target_actor'] ?? '')) ?: null;
            $wrapped = ap_masto_status_from_reblog($boostRow, $original);
            return $pack($wrapped, $objectId, $targetActor);
        }
    }

    $dmId = ap_masto_dm_id_from_status_id($statusId);
    if ($dmId !== null) {
        $dm = ap_dm_by_id($dmId);
        if ($dm) {
            $status = ap_masto_status_from_dm($dm);
            $objectId = (string) ($dm['object_id'] ?? '');
            $peer = (string) ($dm['peer_actor_id'] ?? '');
            return $pack($status, $objectId, $peer !== '' ? $peer : null);
        }
    }

    return null;
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_favourites_list(int $limit = 40, ?string $maxId = null, ?array $nativeWindow = null, ?array $sourceRows = null): array
{
    $limit = ap_masto_library_api_bounds($limit)['limit'];
    $out = [];
    foreach (($sourceRows ?? ap_masto_favourite_rows($limit, $maxId)) as $rawOrdinal => $row) {
        $status = ap_masto_interaction_row_to_status($row, 'favourited');
        if ($status === null) {
            continue;
        }
        // Raw provenance precedes hydration omissions and the controller's
        // Bluesky filtering/slice. The private Rust renderer independently
        // binds this pointer to the complete current owner SQL window.
        if ($nativeWindow !== null) {
            $status['_native_source_binding'] = [
                'producer_kind' => $sourceRows === null ? 'favourites_fedi' : 'favourites_fedi_data',
                'selected_kind' => 'fedi', 'reference' => (string) $row['id'],
                'selected_ordinal' => (int) $rawOrdinal, 'folder_id' => 0,
                'offset' => (int) $nativeWindow['offset'], 'limit' => (int) $nativeWindow['limit'],
            ];
        }
        $out[] = $status;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Hydrate a favourite/bookmark DB row into a Mastodon status.
 * Prefers status_id resolve; falls back to stored object_id when the snowflake
 * no longer maps (deleted event, legacy boost-inner phantom, etc.).
 *
 * @param array<string,mixed> $row
 * @param 'favourited'|'bookmarked' $flag
 * @return array<string,mixed>|null
 */
function ap_masto_interaction_row_to_status(array $row, string $flag): ?array
{
    $statusIdRaw = trim((string) ($row['status_id'] ?? ''));
    $sid = (int) $statusIdRaw; // numeric Mastodon/snowflake ids only; "rss:123" → 0
    $status = null;
    // Favourites/bookmarks store the Note URL, sometimes with a leftover
    // #announce-{eventId} fragment from boost-card interaction ids.
    $objectIdRaw = rtrim(trim((string) ($row['object_id'] ?? '')), '/');
    $objectId = preg_replace('/#announce-\d+$/', '', $objectIdRaw) ?? $objectIdRaw;
    $objectId = rtrim($objectId, '/');

    // Local-only RSS bookmarks/favourites (status_id = rss:{item_id}).
    if ($status === null && (str_starts_with($statusIdRaw, 'rss:')
        || str_starts_with($objectIdRaw, 'rss:'))
    ) {
        if (!function_exists('ap_rss_status_by_local_id')) {
            @require_once __DIR__ . '/ap-rss.php';
        }
        $rssKey = str_starts_with($statusIdRaw, 'rss:')
            ? $statusIdRaw
            : $objectIdRaw;
        if (function_exists('ap_rss_status_by_local_id')) {
            $owner = (int) ($row['owner_user_id'] ?? 0);
            $status = ap_rss_status_by_local_id($rssKey, $owner > 0 ? $owner : null);
        }
    }

    // VAAK-only bookmarks of Nostr notes (status_id = nostr:{id}).
    if ($status === null && preg_match('/^nostr:([0-9a-f]{64})$/', $statusIdRaw, $nostrMatch)) {
        if (!function_exists('ap_nostr_statuses')) {
            @require_once __DIR__ . '/ap-nostr.php';
        }
        if (function_exists('ap_nostr_statuses')) {
            $status = ap_nostr_statuses([$nostrMatch[1]])[$nostrMatch[1]] ?? null;
        }
    }

    if ($sid > 0) {
        $resolved = ap_masto_resolve_status_interaction($sid);
        if ($resolved !== null) {
            $status = $resolved['status'];
        }
    }
    // Mastodon /api/v1/favourites|bookmarks return the original Note, never a
    // boost wrapper. Announce snowflakes resolve to an empty outer + filled
    // reblog — unwrap so web cards and Ice Cubes see author/media/body.
    // Keep the interaction-row status_id so unfav/unbookmark keys stay stable.
    $interactionStatusId = $statusIdRaw !== '' ? $statusIdRaw : '';
    if (is_array($status) && isset($status['reblog']) && is_array($status['reblog'])) {
        $status = $status['reblog'];
        if ($interactionStatusId !== '' && $interactionStatusId !== '0') {
            $status['id'] = $interactionStatusId;
        }
    }
    // Cache-first retry on the stripped object URL when resolve was empty or
    // still has no visible body (Announce-only / Like-only event rows).
    $needsObjectLookup = !is_array($status);
    if (!$needsObjectLookup && is_array($status)) {
        if (function_exists('ap_normalize_status_has_visible_body')) {
            $needsObjectLookup = !ap_normalize_status_has_visible_body($status);
        } else {
            $plain = trim(html_entity_decode(strip_tags((string) ($status['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $media = is_array($status['media_attachments'] ?? null) ? $status['media_attachments'] : [];
            $needsObjectLookup = ($plain === '' && $media === []);
        }
    }
    if ($needsObjectLookup && $objectId !== '' && str_starts_with($objectId, 'https://')) {
        $byUrl = ap_masto_lookup_status_by_object_url($objectId, 0, false);
        if (is_array($byUrl)) {
            if (isset($byUrl['reblog']) && is_array($byUrl['reblog'])) {
                $byUrl = $byUrl['reblog'];
            }
            if ($interactionStatusId !== '' && $interactionStatusId !== '0') {
                $byUrl['id'] = $interactionStatusId;
            }
            $status = $byUrl;
        }
    }
    if ($status === null && $objectId !== '' && str_starts_with($objectId, 'https://')) {
        if (function_exists('ap_masto_status_from_as2_note')) {
            // Minimal stub so the bookmark/favourite still appears in VAAK
            $actor = (string) ($row['target_actor'] ?? '');
            $status = [
                'id' => (string) ($row['status_id'] ?? '0'),
                'created_at' => ap_masto_format_time((string) ($row['created_at'] ?? gmdate('c'))),
                'in_reply_to_id' => null,
                'in_reply_to_account_id' => null,
                'sensitive' => false,
                'spoiler_text' => '',
                'visibility' => 'public',
                'language' => null,
                'uri' => $objectId,
                'url' => $objectId,
                'replies_count' => 0,
                'reblogs_count' => 0,
                'favourites_count' => 0,
                'edited_at' => null,
                'favourited' => false,
                'reblogged' => false,
                'muted' => false,
                'bookmarked' => false,
                'pinned' => false,
                'content' => '<p><a href="' . htmlspecialchars($objectId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                    . htmlspecialchars($objectId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></p>',
                'reblog' => null,
                'application' => null,
                'account' => $actor !== ''
                    ? (ap_masto_local_actor_key_from_url($actor) !== null
                        ? ap_masto_account_for_local_url($actor)
                        : ap_masto_remote_account($actor))
                    : ap_masto_remote_account($objectId),
                'media_attachments' => [],
                'mentions' => [],
                'tags' => [],
                'emojis' => [],
                'card' => null,
                'poll' => null,
                'vaak_library_stub' => true,
            ];
        }
    }
    if (!is_array($status)) {
        return null;
    }
    if ($flag === 'favourited') {
        $status['favourited'] = true;
    } else {
        $status['bookmarked'] = true;
    }
    return $status;
}

/**
 * @return list<array<string,mixed>>
 */
function ap_masto_bookmarks_list(int $limit = 40, ?string $maxId = null): array
{
    $limit = ap_masto_library_api_bounds($limit)['limit'];
    $out = [];
    foreach (ap_masto_bookmark_rows($limit, $maxId) as $row) {
        $status = ap_masto_interaction_row_to_status($row, 'bookmarked');
        if ($status === null) {
            continue;
        }
        $out[] = $status;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function ap_masto_bookmarks_for_status_ids(array $statusIds, ?int $ownerUserId = null): array
{
    $ownerUserId = $ownerUserId ?? ap_db_default_owner_user_id();
    $ids = array_values(array_unique(array_filter(array_map(
        static fn($id): string => trim((string) $id),
        array_slice($statusIds, 0, 500)
    ), static fn(string $id): bool => $id !== '')));
    if ($ownerUserId < 1 || $ids === []) {
        return [];
    }
    try {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $st = ap_db()->prepare(
            'SELECT * FROM masto_bookmarks WHERE owner_user_id = ? AND status_id IN (' . $marks . ') ORDER BY created_at DESC'
        );
        $st->execute(array_merge([$ownerUserId], $ids));
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $status = ap_masto_interaction_row_to_status($row, 'bookmarked');
            if ($status !== null) {
                $out[] = $status;
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Mastodon-shaped boost wrapper status for one of our Announces.
 *
 * @param array<string,mixed> $reblogRow masto_reblogs row
 * @param array<string,mixed> $original original status entity
 * @return array<string,mixed>
 */
function ap_masto_status_from_reblog(array $reblogRow, array $original): array
{
    $created = ap_masto_format_time((string) ($reblogRow['created_at'] ?? gmdate('c')));
    $dbId = (int) ($reblogRow['id'] ?? 0);
    $boostId = (string) ($reblogRow['boost_status_id'] ?? '');
    if ($boostId === '' && $dbId > 0) {
        $boostId = ap_masto_snowflake_id((string) ($reblogRow['created_at'] ?? gmdate('c')), $dbId, 4);
    }
    $announceUri = (string) ($reblogRow['announce_activity_id'] ?? '');
    // Unwrap nested boosts — wrapper always points at the original Note
    if (!empty($original['reblog']) && is_array($original['reblog'])) {
        $original = $original['reblog'];
    }
    $inner = ap_masto_apply_interaction_flags($original);
    $inner['reblogged'] = true;
    return [
        'id' => $boostId,
        'created_at' => $created,
        'in_reply_to_id' => null,
        'in_reply_to_account_id' => null,
        'sensitive' => false,
        'spoiler_text' => '',
        'visibility' => 'public',
        'language' => null,
        'uri' => $announceUri !== ''
            ? $announceUri
            : (rtrim((string) ($reblogRow['owner_actor_id'] ?? ap_masto_session_actor_id()), '/') . '/announces/' . $boostId),
        'url' => (string) ($original['url'] ?? $original['uri'] ?? ''),
        'replies_count' => 0,
        'reblogs_count' => 1,
        'favourites_count' => 0,
        'edited_at' => null,
        'favourited' => false,
        'reblogged' => true,
        'muted' => false,
        'bookmarked' => false,
        'pinned' => false,
        'content' => '',
        'reblog' => $inner,
        'application' => ['name' => 'mkultra.monster', 'website' => 'https://mkultra.monster'],
        'account' => !empty($reblogRow['owner_actor_id'])
            ? ap_masto_account_for_local_url((string) $reblogRow['owner_actor_id'])
            : ap_masto_account(),
        'media_attachments' => [],
        'mentions' => [],
        'tags' => [],
        'emojis' => [],
        'card' => null,
        'poll' => null,
    ];
}

/**
 * Build Mastodon Status entities for our outbound boosts.
 *
 * @return list<array<string,mixed>>
 */
/**
 * @param ?string $notBefore skip boosts older than this time (rows come newest
 *        first, so the read stops there): a profile page already full of posts
 *        has no room for them, and hydrating each one costs queries.
 */
function ap_masto_own_reblogs_as_statuses(int $limit = 40, ?string $maxId = null, ?int $ownerUserId = null, ?string $notBefore = null): array
{
    static $didBackfill = false;
    if (!$didBackfill && function_exists('ap_masto_backfill_reblogs_from_events')) {
        $didBackfill = true;
        try {
            ap_masto_backfill_reblogs_from_events();
        } catch (Throwable $e) {
            // non-fatal
        }
    }
    $limit = max(1, min(80, $limit));
    $out = [];
    $notBeforeTs = ($notBefore !== null && $notBefore !== '') ? strtotime($notBefore) : false;
    foreach (ap_masto_reblog_rows($limit, $maxId, $ownerUserId) as $row) {
        if ($notBeforeTs !== false) {
            $rowTs = strtotime((string) ($row['created_at'] ?? ''));
            if ($rowTs !== false && $rowTs < $notBeforeTs) {
                break;
            }
        }
        $reblogStatusId = strtolower(trim((string) ($row['status_id'] ?? '')));
        $reblogObjectId = strtolower(trim((string) ($row['object_id'] ?? '')));
        // Bluesky-native reposts share the local reblog table, but are not
        // ActivityPub boosts and must not leak into Local/Federated API feeds.
        if (str_starts_with($reblogStatusId, 'bsky-repost-')
            || str_starts_with($reblogObjectId, 'https://bsky.app/')
            || str_contains($reblogObjectId, 'bsky.mkultra.monster/')) {
            continue;
        }
        // Nostr boosts/quotes (nostr:{id}, nostr/share.rs) are VAAK-only and
        // have no Mastodon status a client could open or act on.
        if (str_starts_with($reblogStatusId, 'nostr:') || str_starts_with($reblogObjectId, 'nostr:')) {
            continue;
        }
        $targetActor = (string) ($row['target_actor'] ?? '');
        if ($targetActor !== '' && function_exists('ap_row_is_hidden')
            && ap_row_is_hidden($targetActor, null, $ownerUserId)) {
            continue;
        }
        $original = null;
        $sid = (int) ($row['status_id'] ?? 0);
        if ($sid > 0) {
            $resolved = ap_masto_resolve_status_interaction($sid);
            if ($resolved !== null) {
                $original = $resolved['status'];
            }
        }
        if ($original === null) {
            $objectId = rtrim((string) ($row['object_id'] ?? ''), '/');
            if ($objectId !== '' && function_exists('ap_event_by_object_id')) {
                $erow = ap_event_by_object_id($objectId);
                if (is_array($erow)) {
                    // Allow empty / Announce-shaped rows for boost display
                    $erow['_allow_empty_for_context'] = true;
                    // Don't treat our own Creates as the boosted remote note
                    $actor = rtrim((string) ($erow['actor_id'] ?? ''), '/');
                    $boostOwner = rtrim((string) ($row['owner_actor_id'] ?? ap_masto_session_actor_id()), '/');
                    if ($actor === '' || ($actor !== $boostOwner && !ap_masto_is_local_actor_url($actor))) {
                        $original = ap_masto_status_from_event($erow);
                    }
                }
            }
        }
        if ($original === null) {
            // Boosted post not cached: leave the boost out rather than send
            // clients an empty "<p></p>" stub with no real author.
            continue;
        }
        $out[] = ap_masto_status_from_reblog($row, $original);
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

/**
 * Build boost/unboost response for a resolved original status.
 *
 * @param array{status:array<string,mixed>,object_id:string,target_actor:?string,is_ours:bool} $resolved
 * @return array{ok:bool,status?:array<string,mixed>,error?:string}
 */
function ap_masto_reblog_perform(array $resolved, bool $undo = false, ?string $stableActivityId = null, ?string $stableUndoId = null, bool $deferBskyMirror = false): array
{
    $original = $resolved['status'];
    $statusId = (string) ($original['id'] ?? '');
    if ($statusId === '') {
        return ['ok' => false, 'error' => 'missing status id'];
    }
    $objectId = (string) ($resolved['object_id'] ?? '');
    if (!empty($original['reblog']) && is_array($original['reblog']) && !empty($original['reblog']['uri'])) {
        // Don't boost a boost — boost the underlying Note
        $objectId = (string) $original['reblog']['uri'];
        $original = $original['reblog'];
        $statusId = (string) ($original['id'] ?? $statusId);
    }
    $objectId = preg_replace('/#announce-\d+$/', '', $objectId) ?? $objectId;
    if ($objectId === '' || !str_starts_with($objectId, 'https://')) {
        return ['ok' => false, 'error' => 'missing object uri'];
    }
    // Prefer AP actor id over profile URL (/@handle). Wrong target_actor breaks
    // author cc on Announces and confuses remote servers.
    $targetActor = $resolved['target_actor'];
    if (!empty($original['account']['id']) && is_string($original['account']['id'])
        && str_starts_with((string) $original['account']['id'], 'https://')) {
        $targetActor = (string) $original['account']['id'];
    } elseif (!empty($original['account']['uri']) && is_string($original['account']['uri'])
        && str_starts_with((string) $original['account']['uri'], 'https://')) {
        // Local accounts keep the actor IRI in `uri`; their `url` is the
        // vaak.monster profile mask, which is not an ActivityPub actor.
        $targetActor = (string) $original['account']['uri'];
    } elseif (!empty($original['account']['url']) && is_string($original['account']['url'])
        && str_starts_with((string) $original['account']['url'], 'https://')
        && !preg_match('#https://[^/]+/@[^/]+/?$#', (string) $original['account']['url'])
        && !preg_match('#^https://(www\.)?vaak\.monster/#i', (string) $original['account']['url'])) {
        $targetActor = (string) $original['account']['url'];
    }
    if ((!is_string($targetActor) || $targetActor === '' || preg_match('#https://[^/]+/@[^/]+/?$#', $targetActor))
        && preg_match('#^(https://[^/]+/users/[^/]+)/#', $objectId, $am)) {
        $targetActor = $am[1];
    }

    if ($undo) {
        $prev = ap_masto_reblog_row_by_status($statusId);
        if ($prev && !empty($prev['announce_activity_id'])) {
            if (!function_exists('ap_cmdr_send_undo_announce')) {
                if (!defined('AP_INBOX_LIB_ONLY')) {
                    define('AP_INBOX_LIB_ONLY', true);
                }
                require_once __DIR__ . '/ap-inbox.php';
            }
            $undoResult = ap_cmdr_send_undo_announce(
                (string) $prev['announce_activity_id'],
                (string) ($prev['object_id'] ?? $objectId),
                isset($prev['target_actor']) ? (string) $prev['target_actor'] : $targetActor,
                $stableUndoId
            );
            if (empty($undoResult['ok'])) {
                // Keep local boost state intact so the durable worker can retry
                // the same Undo activity id on its next pass.
                return ['ok' => false, 'error' => (string) ($undoResult['error'] ?? 'Could not deliver boost undo')];
            }
            ap_masto_reblog_remove($statusId);
        } else {
            ap_masto_reblog_remove($statusId);
        }
        // VAAK boosts may also have created a Bluesky repost for a mapped
        // object. Undo both sides when the target has an ATProto twin.
        $bskyMirror = ['ok' => true, 'skipped' => true];
        if (!$deferBskyMirror) {
            try {
                if (!function_exists('ap_bsky_unrepost_object')) require_once __DIR__ . '/ap-bsky.php';
                if (function_exists('ap_bsky_unrepost_object')) {
                    $bskyMirror = ap_bsky_unrepost_object(ap_db_default_owner_user_id(), $objectId);
                }
            } catch (Throwable $e) {
                error_log('[ap-masto] bsky_unrepost: ' . $e->getMessage());
            }
        }
        $original['reblogged'] = false;
        return ['ok' => true, 'status' => ap_masto_apply_interaction_flags($original), 'bsky_mirror' => $bskyMirror];
    }

    $existing = ap_masto_reblog_row_by_status($statusId);
    if ($existing) {
        $bskyMirror = ['ok' => true, 'skipped' => true];
        if ($stableActivityId !== null && !$deferBskyMirror) {
            try {
                if (!function_exists('ap_bsky_repost_object')) require_once __DIR__ . '/ap-bsky.php';
                if (function_exists('ap_bsky_repost_object')) {
                    $bskyOwner = ap_db_default_owner_user_id();
                    // Let ATProto choose a valid TID here; durable queue writes
                    // pass their own persisted, valid record key separately.
                    $bskyMirror = ap_bsky_repost_object($bskyOwner, $objectId);
                }
            } catch (Throwable $e) { $bskyMirror = ['ok' => false, 'error' => 'Bluesky mirror failed']; }
        }
        return ['ok' => true, 'status' => ap_masto_status_from_reblog($existing, $original), 'bsky_mirror' => $bskyMirror];
    }

    if (!function_exists('ap_cmdr_send_announce')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    $fan = ap_cmdr_send_announce($objectId, is_string($targetActor) ? $targetActor : null, $stableActivityId);
    if (empty($fan['ok']) || empty($fan['announce_id'])) {
        return ['ok' => false, 'error' => $fan['error'] ?? 'Could not boost'];
    }
    // Best-effort Bluesky repost when the target has an AT twin (or is a bsky URL).
    $bskyMirror = ['ok' => true, 'skipped' => true];
    if (!$deferBskyMirror) {
        try {
            if (!function_exists('ap_bsky_repost_object')) require_once __DIR__ . '/ap-bsky.php';
            if (function_exists('ap_bsky_repost_object') && function_exists('ap_db_masto_owner_user_id')) {
                $bskyOwner = ap_db_masto_owner_user_id();
                if ($bskyOwner > 0) $bskyMirror = ap_bsky_repost_object($bskyOwner, $objectId);
            }
        } catch (Throwable $e) {
            error_log('[ap-masto] bsky_repost: ' . $e->getMessage());
        }
    }
    $created = gmdate('c');
    // Provisional id until we know DB id — insert then update boost_status_id
    $tmpBoostId = 'pending-' . bin2hex(random_bytes(4));
    $ins = ap_masto_reblog_add(
        $statusId,
        $tmpBoostId,
        $objectId,
        is_string($targetActor) ? $targetActor : null,
        (string) $fan['announce_id']
    );
    if (empty($ins['ok']) || empty($ins['row'])) {
        return ['ok' => false, 'error' => $ins['error'] ?? 'Could not store boost'];
    }
    $row = $ins['row'];
    $dbId = (int) ($row['id'] ?? 0);
    $boostId = ap_masto_snowflake_id($created, $dbId > 0 ? $dbId : ((int) sprintf('%u', crc32($statusId)) % 10000), 4);
    try {
        ap_db()->prepare('UPDATE masto_reblogs SET boost_status_id = ?, created_at = ? WHERE id = ?')
            ->execute([$boostId, $created, $dbId]);
        $row['boost_status_id'] = $boostId;
        $row['created_at'] = $created;
    } catch (Throwable $e) {
        // keep tmp id
    }

    // 0.6.69: prepend boost onto warm Home ranked so soft-nav/hard-refresh see it.
    if ($statusId !== '' && function_exists('ap_timeline_fanout_local_status')) {
        $fanoutOwner = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        if ($fanoutOwner < 1 && function_exists('ap_db_default_owner_user_id')) {
            $fanoutOwner = ap_db_default_owner_user_id();
        }
        if ($fanoutOwner > 0) {
            ap_timeline_fanout_local_status($fanoutOwner, [
                'k' => 'boost',
                'id' => $statusId,
                's' => 'boost',
            ], ['home']);
        }
    }

    return ['ok' => true, 'status' => ap_masto_status_from_reblog($row, $original), 'bsky_mirror' => $bskyMirror];
}
