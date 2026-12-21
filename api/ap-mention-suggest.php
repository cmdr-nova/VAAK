<?php
declare(strict_types=1);

/**
 * Composer @mention suggestions (GET /vaak/?ajax=mention_suggest&q=...).
 *
 * The composer asks while you type "@ali". Answers come from four places, in
 * this order, at most AP_MENTION_SUGGEST_LIMIT in all:
 *   1. local VAAK accounts (inserted as @user, which resolves local first);
 *   2. fediverse accounts you follow or that follow you (@user@host);
 *   3. Bluesky, when you have a Bluesky account connected: Bluesky's own
 *      typeahead through your session, people you follow first (@handle);
 *      a VAAK account's own connected Bluesky account folds into its VAAK
 *      row (one person, one row; the mirror turns @user into the handle);
 *   4. any other fediverse account this server has seen (username prefix).
 * Blocks and mutes (VAAK and Bluesky) are left out. Nostr is not offered:
 * nobody types an npub.
 *
 * Cost: one small query per source plus at most one Bluesky call, answered
 * from a 60 s per-account Redis cache when the same prefix comes back. The
 * client waits for a pause in typing before it asks.
 */

const AP_MENTION_SUGGEST_LIMIT = 8;
const AP_MENTION_SUGGEST_CACHE_SECS = 60;

/** Local hosts: a handle on one of these is a local account. */
function ap_mention_suggest_local_hosts(): array
{
    return ['mkultra.monster', 'www.mkultra.monster', 'vaak.monster', 'www.vaak.monster'];
}

/**
 * Split the typed text after "@" into a user part and an optional host part.
 * Returns null for anything that can't be a handle.
 *
 * @return array{raw:string,user:string,host:string}|null
 */
function ap_mention_suggest_parse(string $q): ?array
{
    $q = strtolower(trim($q));
    $q = ltrim($q, '@');
    if ($q === '' || strlen($q) > 100) {
        return null;
    }
    if (!preg_match('/^[a-z0-9_.\-]+(@[a-z0-9.\-]*)?$/', $q)) {
        return null;
    }
    $user = $q;
    $host = '';
    if (str_contains($q, '@')) {
        [$user, $host] = explode('@', $q, 2);
        if ($user === '') {
            return null;
        }
    }
    return ['raw' => $q, 'user' => $user, 'host' => $host];
}

function ap_mention_suggest_like_prefix(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s) . '%';
}

function ap_mention_suggest_like_contains(string $s): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s) . '%';
}

/** Only https image URLs reach the page; anything else is dropped. */
function ap_mention_suggest_https(?string $url): string
{
    $url = trim((string) $url);
    if ($url === '' || !str_starts_with($url, 'https://') || strlen($url) > 2000) {
        return '';
    }
    return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
}

/**
 * @return list<array<string,mixed>>
 */
function ap_mention_suggest(int $ownerUserId, string $ownerActorId, string $q): array
{
    $parts = ap_mention_suggest_parse($q);
    if ($parts === null || $ownerUserId < 1) {
        return [];
    }
    $cacheKey = 'vaak:mention_suggest:v2:' . $ownerUserId . ':' . hash('sha256', $parts['raw']);
    $redis = function_exists('ap_redis_client') ? ap_redis_client('cache') : null;
    if ($redis) {
        try {
            $hit = $redis->get($cacheKey);
            if (is_string($hit) && $hit !== '') {
                $rows = json_decode($hit, true);
                if (is_array($rows)) {
                    return $rows;
                }
            }
        } catch (Throwable $e) {
            // cache is optional
        }
    }
    $rows = ap_mention_suggest_collect($ownerUserId, $ownerActorId, $parts);
    if ($redis) {
        try {
            $redis->setex($cacheKey, AP_MENTION_SUGGEST_CACHE_SECS, json_encode($rows, JSON_UNESCAPED_SLASHES));
        } catch (Throwable $e) {
            // ignore
        }
    }
    return $rows;
}

/**
 * @param array{raw:string,user:string,host:string} $parts
 * @return list<array<string,mixed>>
 */
function ap_mention_suggest_collect(int $ownerUserId, string $ownerActorId, array $parts): array
{
    $limit = AP_MENTION_SUGGEST_LIMIT;
    $out = [];
    $seen = [];
    $ownerActorId = rtrim($ownerActorId, '/');
    $hasBsky = function_exists('ap_bsky_session_row') && ap_bsky_session_row($ownerUserId) !== null
        && (!function_exists('ap_bsky_tab_enabled') || ap_bsky_tab_enabled());
    $add = static function (array $row) use (&$out, &$seen, $limit): void {
        $key = strtolower((string) $row['insert']);
        if (count($out) >= $limit * 2 || isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $out[] = $row;
    };
    $pdo = ap_db();
    $isPg = false;
    try {
        $isPg = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        if ($isPg) {
            $pdo->exec("SET statement_timeout = '800ms'");
        }
    } catch (Throwable $e) {
        // ignore
    }
    $esc = $isPg ? "ESCAPE E'\\\\'" : "ESCAPE '\\'";
    try {
        $userPre = ap_mention_suggest_like_prefix($parts['user']);
        $nameHas = ap_mention_suggest_like_contains($parts['user']);
        $hostPre = ap_mention_suggest_like_prefix($parts['host']);
        $localHosts = ap_mention_suggest_local_hosts();
        $wantLocal = $parts['host'] === '' || in_array($parts['host'], $localHosts, true)
            || array_filter($localHosts, static fn($h) => str_starts_with($h, $parts['host'])) !== [];

        // VAAK accounts with a connected Bluesky account, by DID and handle,
        // so their Bluesky hit becomes the VAAK row (small table).
        $twins = ap_mention_suggest_local_twins($ownerUserId);
        $twinFor = static function (array $r) use ($twins): array {
            $id = (int) ($r['id'] ?? 0);
            foreach ($twins as $t) {
                if ((int) $t['id'] === $id) {
                    return $t;
                }
            }
            return [];
        };
        $localRow = static function (array $r) use ($twinFor): ?array {
            $username = (string) ($r['username'] ?? '');
            if ($username === '' || !preg_match('/^[A-Za-z0-9_]+$/', $username)) {
                return null;
            }
            $avatar = function_exists('ap_local_avatar_url')
                ? ap_local_avatar_url($r['icon_url'] ?? null)
                : ap_mention_suggest_https($r['icon_url'] ?? null);
            $twin = $twinFor($r);
            return [
                'network' => 'local',
                'insert' => '@' . $username,
                'handle' => '@' . $username,
                'name' => (string) ($r['name'] ?? '') !== '' ? (string) $r['name'] : $username,
                'avatar' => ap_mention_suggest_https($avatar),
                'following' => false,
                'bsky_handle' => (string) ($twin['handle'] ?? '') !== '' ? '@' . $twin['handle'] : '',
            ];
        };

        // 1. Local accounts.
        if ($wantLocal) {
            try {
                $st = $pdo->prepare(
                    "SELECT u.id, u.actor_key, u.username, u.actor_id, p.name, p.icon_url
                     FROM ap_users u LEFT JOIN actor_profile p ON p.actor_key = u.actor_key
                     WHERE u.disabled_at IS NULL AND u.id <> ?
                       AND (lower(u.username) LIKE ? $esc OR lower(COALESCE(p.name, '')) LIKE ? $esc)
                     ORDER BY (lower(u.username) LIKE ? $esc) DESC, u.id ASC LIMIT ?"
                );
                $st->execute([$ownerUserId, $userPre, $nameHas, $userPre, $limit]);
                foreach ($st->fetchAll() as $r) {
                    $row = $localRow($r);
                    if ($row !== null) {
                        $add($row);
                    }
                }
            } catch (Throwable $e) {
                // keep going with the other sources
            }
        }

        // 2. Fediverse accounts you follow, then ones that follow you.
        $fediRow = static function (array $r, bool $following) use ($hasBsky, $localHosts, $ownerUserId): ?array {
            $actorId = rtrim((string) ($r['actor_id'] ?? ''), '/');
            $username = (string) ($r['username'] ?? '');
            $host = strtolower((string) ($r['host'] ?? ''));
            if ($host === '' && $actorId !== '') {
                $host = strtolower((string) (parse_url($actorId, PHP_URL_HOST) ?: ''));
            }
            if ($actorId === '' || $username === '' || $host === '' || in_array($host, $localHosts, true)) {
                return null;
            }
            if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $username) || !preg_match('/^[a-z0-9.\-]+\.[a-z]{2,}$/', $host)) {
                return null;
            }
            // Bluesky people bridged in by Bridgy Fed: offer the real Bluesky
            // handle (source 3) instead when Bluesky is connected.
            if ($hasBsky && $host === 'bsky.brid.gy') {
                return null;
            }
            $acct = $username . '@' . $host;
            if (function_exists('ap_search_account_hidden')
                && ap_search_account_hidden(['uri' => $actorId, 'acct' => $acct], $ownerUserId)) {
                return null;
            }
            $avatar = function_exists('admin_actor_avatar_url') ? admin_actor_avatar_url($actorId) : '';
            return [
                'network' => 'fedi',
                'insert' => '@' . $acct,
                'handle' => '@' . $acct,
                'name' => trim((string) ($r['display_name'] ?? '')) !== '' ? trim((string) $r['display_name']) : $username,
                'avatar' => ap_mention_suggest_https($avatar),
                'following' => $following,
            ];
        };
        $hostSql = $parts['host'] !== '' ? " AND lower(COALESCE(ra.host, '')) LIKE ? $esc" : '';
        foreach (['following' => true, 'followers' => false] as $table => $isFollowing) {
            if (count($out) >= $limit || $ownerActorId === '') {
                break;
            }
            try {
                $st = $pdo->prepare(
                    "SELECT ra.actor_id, ra.username, ra.display_name, ra.host
                     FROM $table f JOIN remote_actors ra ON ra.actor_id = f.actor_id
                     WHERE f.owner_actor_id = ?
                       AND (lower(COALESCE(ra.username, '')) LIKE ? $esc
                            OR lower(COALESCE(ra.display_name, '')) LIKE ? $esc)
                       $hostSql
                     ORDER BY (lower(COALESCE(ra.username, '')) LIKE ? $esc) DESC, ra.updated_at DESC
                     LIMIT ?"
                );
                $args = [$ownerActorId, $userPre, $nameHas];
                if ($hostSql !== '') {
                    $args[] = $hostPre;
                }
                $args[] = $userPre;
                $args[] = $limit * 2;
                $st->execute($args);
                foreach ($st->fetchAll() as $r) {
                    $row = $fediRow($r, $isFollowing);
                    if ($row !== null) {
                        $add($row);
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }

        // 3. Bluesky.
        if ($hasBsky && count($out) < $limit && $parts['host'] === '') {
            foreach (ap_mention_suggest_bluesky($ownerUserId, $parts['user'], $limit) as $row) {
                $twin = null;
                foreach ($twins as $t) {
                    if ($t['did'] === ($row['did'] ?? '') || '@' . $t['handle'] === $row['insert']) {
                        $twin = $t;
                        break;
                    }
                }
                if ($twin === null) {
                    $add($row);
                } elseif ((int) $twin['id'] !== $ownerUserId && ($local = $localRow($twin)) !== null) {
                    $add($local);
                }
            }
        }

        // 4. Everyone else this server knows (username prefix only, so the
        // text_pattern_ops index answers it). Two letters at least.
        if (count($out) < $limit && strlen($parts['user']) >= 2) {
            try {
                $st = $pdo->prepare(
                    "SELECT ra.actor_id, ra.username, ra.display_name, ra.host FROM remote_actors ra
                     WHERE lower(ra.username) LIKE ? $esc $hostSql
                     ORDER BY ra.updated_at DESC LIMIT ?"
                );
                $args = [$userPre];
                if ($hostSql !== '') {
                    $args[] = $hostPre;
                }
                $args[] = $limit * 2;
                $st->execute($args);
                foreach ($st->fetchAll() as $r) {
                    $row = $fediRow($r, false);
                    if ($row !== null) {
                        $add($row);
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
    } finally {
        if ($isPg) {
            try {
                $pdo->exec("SET statement_timeout = '30s'");
            } catch (Throwable $e) {
                // ignore
            }
        }
    }
    // Local accounts first, then anyone you follow on either network, then
    // the rest (usort is stable, so each source keeps its own order).
    usort($out, static fn(array $a, array $b): int
        => ap_mention_suggest_rank($a) <=> ap_mention_suggest_rank($b));
    $out = array_slice($out, 0, $limit);
    foreach ($out as &$row) {
        unset($row['did']);
    }
    unset($row);
    return $out;
}

/**
 * Active VAAK accounts that have a Bluesky account connected.
 *
 * @return list<array{id:int,username:string,name:string,icon_url:?string,handle:string,did:string}>
 */
function ap_mention_suggest_local_twins(int $ownerUserId): array
{
    try {
        $st = ap_db()->query(
            "SELECT u.id, u.username, p.name, p.icon_url, s.handle, s.did
             FROM bsky_sessions s JOIN ap_users u ON u.id = s.owner_user_id
             LEFT JOIN actor_profile p ON p.actor_key = u.actor_key
             WHERE u.disabled_at IS NULL"
        );
        $out = [];
        foreach ($st ? $st->fetchAll() : [] as $r) {
            $handle = strtolower(trim((string) ($r['handle'] ?? '')));
            $did = trim((string) ($r['did'] ?? ''));
            if ($handle === '' && $did === '') {
                continue;
            }
            $out[] = [
                'id' => (int) $r['id'],
                'username' => (string) ($r['username'] ?? ''),
                'name' => (string) ($r['name'] ?? ''),
                'icon_url' => $r['icon_url'] ?? null,
                'handle' => $handle,
                'did' => $did,
            ];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function ap_mention_suggest_rank(array $row): int
{
    if (($row['network'] ?? '') === 'local') {
        return 0;
    }
    return !empty($row['following']) ? 1 : 2;
}

/**
 * Bluesky typeahead. Through the account's own session first (so people you
 * follow rank first and blocks are known), then the public AppView.
 *
 * @return list<array<string,mixed>>
 */
function ap_mention_suggest_bluesky(int $ownerUserId, string $term, int $limit): array
{
    if ($term === '' || !function_exists('ap_bsky_xrpc')) {
        return [];
    }
    $query = ['q' => $term, 'limit' => $limit];
    $actors = null;
    $session = function_exists('ap_bsky_session_row') ? ap_bsky_session_row($ownerUserId) : null;
    if (is_array($session) && function_exists('ap_bsky_access_token')) {
        $tok = ap_bsky_access_token($ownerUserId, false, 3);
        if (!empty($tok['ok'])) {
            $pds = rtrim((string) ($session['pds_host'] ?? ''), '/');
            if ($pds !== '') {
                $r = ap_bsky_xrpc($pds, 'app.bsky.actor.searchActorsTypeahead', 'GET', $query, null, (string) $tok['access'], 3);
                if (!empty($r['ok']) && is_array($r['json']['actors'] ?? null)) {
                    $actors = $r['json']['actors'];
                }
            }
        }
    }
    if ($actors === null) {
        $r = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.actor.searchActorsTypeahead', 'GET', $query, null, null, 3);
        $actors = (!empty($r['ok']) && is_array($r['json']['actors'] ?? null)) ? $r['json']['actors'] : [];
    }
    $selfDid = is_array($session) && function_exists('ap_bsky_session_did') ? ap_bsky_session_did($session) : '';
    $dids = [];
    foreach ($actors as $a) {
        if (is_array($a) && is_string($a['did'] ?? null)) {
            $dids[] = $a['did'];
        }
    }
    $hiddenDids = [];
    if ($dids !== []) {
        try {
            $in = implode(',', array_fill(0, count($dids), '?'));
            $st = ap_db()->prepare("SELECT did FROM bsky_hide_dids WHERE owner_user_id = ? AND did IN ($in)");
            $st->execute(array_merge([$ownerUserId], $dids));
            foreach ($st->fetchAll() as $h) {
                $hiddenDids[(string) $h['did']] = true;
            }
        } catch (Throwable $e) {
            // table may be missing on fresh installs
        }
    }
    $rows = [];
    foreach ($actors as $a) {
        if (!is_array($a)) {
            continue;
        }
        $did = (string) ($a['did'] ?? '');
        $handle = strtolower((string) ($a['handle'] ?? ''));
        if (!str_starts_with($did, 'did:') || $did === $selfDid || isset($hiddenDids[$did])) {
            continue;
        }
        if ($handle === '' || $handle === 'handle.invalid' || !preg_match('/^[a-z0-9][a-z0-9.\-]*\.[a-z]{2,}$/', $handle)) {
            continue;
        }
        $viewer = is_array($a['viewer'] ?? null) ? $a['viewer'] : [];
        if (!empty($viewer['blocking']) || !empty($viewer['blockedBy']) || !empty($viewer['muted'])) {
            continue;
        }
        if (function_exists('ap_search_account_hidden')
            && ap_search_account_hidden(['uri' => $did, 'acct' => $handle], $ownerUserId)) {
            continue;
        }
        $name = trim((string) ($a['displayName'] ?? ''));
        $rows[] = [
            'did' => $did,
            'network' => 'bsky',
            'insert' => '@' . $handle,
            'handle' => '@' . $handle,
            'name' => $name !== '' ? $name : $handle,
            'avatar' => ap_mention_suggest_https(is_string($a['avatar'] ?? null) ? $a['avatar'] : ''),
            'following' => !empty($viewer['following']),
        ];
    }
    // People you follow first; otherwise keep Bluesky's order.
    $followed = array_values(array_filter($rows, static fn($r) => $r['following']));
    $others = array_values(array_filter($rows, static fn($r) => !$r['following']));
    return array_merge($followed, $others);
}
