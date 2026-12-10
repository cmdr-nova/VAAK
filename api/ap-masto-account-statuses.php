<?php
declare(strict_types=1);

/**
 * GET /api/v1/accounts/:id/statuses (the profile in Mastodon apps).
 *
 * Before 2026-12-10 this route ignored max_id, so every scroll page in Ice
 * Cubes was the newest page again (Ice Cubes does not dedupe), sent no Link
 * header, hydrated up to 40 of the account's boosts on every page even when
 * the posts filled it, and showed a local account's followers-only and
 * direct posts to any signed-in VAAK user. Route stats 2026-12-10: avg
 * 1.9 s, 7 of 17 requests over 2 s.
 *
 * The cursor is the time inside the snowflake id (ap_masto_status_created_at_by_id)
 * plus a numeric "id below max_id" check, so posts in the same second as the
 * cursor are neither repeated nor skipped.
 */

/**
 * @param array<string,mixed> $query
 * @return array{pinned:bool,only_reblogs:bool,exclude_reblogs:bool,only_media:bool,exclude_replies:bool,limit:int,max_id:?string}
 */
function ap_masto_account_statuses_request(array $query): array
{
    $flag = static function (string $key) use ($query): bool {
        $v = $query[$key] ?? null;
        return $v === '1' || $v === 'true' || $v === true || $v === 1;
    };
    $maxId = isset($query['max_id']) ? trim((string) $query['max_id']) : '';
    return [
        'pinned' => $flag('pinned'),
        'only_reblogs' => $flag('only_reblogs'),
        'exclude_reblogs' => $flag('exclude_reblogs'),
        'only_media' => $flag('only_media'),
        'exclude_replies' => $flag('exclude_replies'),
        'limit' => isset($query['limit']) ? max(1, min(80, (int) $query['limit'])) : 40,
        'max_id' => ($maxId !== '' && ctype_digit($maxId)) ? $maxId : null,
    ];
}

/**
 * Query flags that change the page, for the Link header and the page cache key.
 *
 * @param array<string,mixed> $req
 * @return array<string,string>
 */
function ap_masto_account_statuses_link_query(array $req): array
{
    $out = [];
    foreach (['only_reblogs', 'exclude_reblogs', 'only_media', 'exclude_replies'] as $k) {
        if (!empty($req[$k])) {
            $out[$k] = 'true';
        }
    }
    return $out;
}

/**
 * Exclusive SQL bound for a max_id: one second past the id's time, in the
 * 'c' format the tables store. Rows in that last second are trimmed by
 * ap_masto_account_statuses_below().
 */
function ap_masto_account_statuses_before(?string $maxId): ?string
{
    if ($maxId === null || $maxId === '' || !function_exists('ap_masto_status_created_at_by_id')) {
        return null;
    }
    $at = ap_masto_status_created_at_by_id((int) $maxId);
    if ($at === null || $at === '') {
        return null;
    }
    $t = strtotime($at);
    return $t === false ? null : gmdate('c', $t + 1);
}

/** True when the status sorts below the cursor id (or there is no cursor). */
function ap_masto_account_statuses_below(array $status, ?string $maxId): bool
{
    if ($maxId === null || $maxId === '') {
        return true;
    }
    $id = (string) ($status['id'] ?? '');
    if ($id === '' || !ctype_digit($id)) {
        return true;
    }
    if (strlen($id) !== strlen($maxId)) {
        return strlen($id) < strlen($maxId);
    }
    return strcmp($id, $maxId) < 0;
}

/**
 * Public and unlisted posts show to everyone. Others go through the same
 * audience check notifications use: author, addressed, mentioned, or a
 * follower for followers-only.
 */
function ap_masto_account_statuses_allowed(array $status, int $viewerUserId): bool
{
    $visibility = strtolower((string) ($status['visibility'] ?? 'public'));
    if (in_array($visibility, ['public', 'unlisted'], true)) {
        return true;
    }
    if ($viewerUserId < 1 || !function_exists('ap_visibility_status_audience_allowed')) {
        return false;
    }
    return ap_visibility_status_audience_allowed($status, $viewerUserId);
}

/**
 * Posts (and, unless excluded, boosts) of a local account.
 *
 * @param array<string,mixed> $req from ap_masto_account_statuses_request()
 * @return list<array<string,mixed>>
 */
function ap_masto_account_statuses_local(string $actorKey, int $ownerUserId, array $req, int $viewerUserId): array
{
    $limit = (int) $req['limit'];
    $maxId = $req['max_id'];
    if (!empty($req['only_reblogs'])) {
        return ap_masto_own_reblogs_as_statuses($limit, $maxId, $ownerUserId > 0 ? $ownerUserId : null);
    }
    $filtering = !empty($req['exclude_replies']) || !empty($req['only_media']);
    $window = $filtering ? min(80, max($limit * 2, $limit + 20)) : min(80, $limit + 5);
    $cursor = ap_masto_account_statuses_before($maxId);
    $out = [];
    $seen = [];
    for ($round = 0; $round < 4 && count($out) < $limit; $round++) {
        $rows = ap_masto_statuses_recent($window, $cursor, null, $actorKey !== '' ? $actorKey : null);
        foreach ($rows as $r) {
            $status = ap_masto_status_from_row($r);
            if (!is_array($status) || !ap_masto_account_statuses_below($status, $maxId)) {
                continue;
            }
            $sid = (string) ($status['id'] ?? '');
            if ($sid !== '' && isset($seen[$sid])) {
                continue;
            }
            $seen[$sid] = true;
            // Ice Cubes Posts tab sends exclude_replies=true; its Replies tab
            // is "posts and replies".
            if (!empty($req['exclude_replies']) && ($status['in_reply_to_id'] ?? null) !== null) {
                continue;
            }
            if (!empty($req['only_media']) && empty($status['media_attachments'])) {
                continue;
            }
            if (!ap_masto_account_statuses_allowed($status, $viewerUserId)) {
                continue;
            }
            $out[] = $status;
            if (count($out) >= $limit) {
                break;
            }
        }
        if (count($rows) < $window) {
            break;
        }
        $next = (string) ($rows[count($rows) - 1]['published'] ?? '');
        if ($next === '' || $next === $cursor) {
            break;
        }
        $cursor = $next;
    }
    // Mastodon mixes the account's boosts into its posts unless excluded.
    // A full page of posts only needs boosts newer than its oldest post;
    // older ones come on the next page through max_id.
    if (empty($req['exclude_reblogs']) && empty($req['only_media'])) {
        $notBefore = count($out) >= $limit ? (string) ($out[count($out) - 1]['created_at'] ?? '') : null;
        foreach (ap_masto_own_reblogs_as_statuses($limit, $maxId, $ownerUserId > 0 ? $ownerUserId : null, $notBefore) as $boost) {
            if (ap_masto_account_statuses_below($boost, $maxId)) {
                $out[] = $boost;
            }
        }
        usort($out, static function ($a, $b) {
            $cmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });
        $out = array_slice($out, 0, $limit);
    }
    return $out;
}

/**
 * Cached posts of a remote account (VAAK keeps no copy of its outbox).
 *
 * @param array<string,mixed> $req from ap_masto_account_statuses_request()
 * @return list<array<string,mixed>>
 */
function ap_masto_account_statuses_remote(string $actor, array $req, int $viewerUserId): array
{
    $limit = (int) $req['limit'];
    $maxId = $req['max_id'];
    // Mastodon often has /users/name and /ap/users/{id} for the same person;
    // posts may be stored under only one IRI.
    $actorAliases = function_exists('ap_masto_actor_id_aliases')
        ? ap_masto_actor_id_aliases($actor)
        : [$actor, rtrim($actor, '/') . '/'];
    if ($actorAliases === []) {
        $actorAliases = [$actor];
    }
    $ors = [];
    $bind = [];
    foreach ($actorAliases as $a) {
        $a = rtrim((string) $a, '/');
        if ($a === '') {
            continue;
        }
        $ors[] = 'actor_id = ? OR actor_id = ?';
        $bind[] = $a;
        $bind[] = $a . '/';
    }
    if ($ors === []) {
        return [];
    }
    $before = ap_masto_account_statuses_before($maxId);
    if ($before !== null) {
        $bind[] = $before;
    }
    $bind[] = (!empty($req['exclude_replies']) || !empty($req['only_media'])) ? 120 : min(80, $limit + 10);
    $st = ap_db()->prepare(
        "SELECT * FROM events WHERE type = 'Create' AND (" . implode(' OR ', $ors) . ")
         AND (
           (summary IS NOT NULL AND summary != '')
           OR (media_urls IS NOT NULL AND media_urls != '' AND media_urls != '[]')
         )
         AND (action_taken = 'log' OR action_taken = 'local_observe')"
        . ($before !== null ? ' AND created_at < ?' : '')
        . ' ORDER BY created_at DESC, id DESC LIMIT ?'
    );
    foreach ($bind as $i => $v) {
        $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $st->execute();
    $out = [];
    foreach ($st->fetchAll() as $row) {
        // Prefer the DB column: the status entity used to omit
        // in_reply_to_id when the parent wasn't cached.
        $eventIsReply = trim((string) ($row['in_reply_to'] ?? '')) !== '';
        if (!empty($req['exclude_replies']) && $eventIsReply) {
            continue;
        }
        $status = ap_masto_status_from_event($row);
        if ($status === null || !ap_masto_account_statuses_below($status, $maxId)) {
            continue;
        }
        if (!empty($req['only_media']) && empty($status['media_attachments'])) {
            continue;
        }
        if (!empty($req['exclude_replies']) && ($status['in_reply_to_id'] ?? null) !== null) {
            continue;
        }
        if (!ap_masto_account_statuses_allowed($status, $viewerUserId)) {
            continue;
        }
        $status['pinned'] = false;
        $out[] = $status;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}
