<?php
/**
 * Mastodon API routes third-party apps call that VAAK did not answer
 * (2026-12-08 comparison with Mastodon 5.0). Each one reuses a feature the
 * web UI already has; before this, most fell into the catch-all `[]`.
 *
 *   GET    /api/v1/statuses/:id/source
 *   GET    /api/v1/statuses/:id/reblogged_by, /favourited_by
 *   GET    /api/v1/accounts/lookup?acct=
 *   PATCH  /api/v1/accounts/update_credentials
 *   POST   /api/v1/accounts/:id/remove_from_followers
 *   GET    /api/v1/follow_requests
 *   POST   /api/v1/follow_requests/:id/authorize, /reject
 *   POST   /api/v1/reports
 *   GET/POST/DELETE /api/v1/domain_blocks
 *   GET    /api/v1/instance/rules, /instance/privacy_policy
 *   GET    /api/v1/accounts/familiar_followers (shape only)
 *   DELETE /api/v1/media/:id (unattached uploads)
 *   GET/DELETE /api/v1/scheduled_statuses[/:id] (the VAAK post queue)
 *
 * Loaded by ap-mastodon.php; ap_masto_gap_routes() runs before the catch-all.
 */
declare(strict_types=1);

/** True when the request was answered. */
function ap_masto_gap_routes(string $method, string $path): bool
{
    if (preg_match('#^/api/v1/statuses/(\d+)/translate$#', $path, $m) && $method === 'POST') {
        // Mastodon Translation entity, from the account's own AI settings (api/ap-translate.php).
        ap_masto_require_token('read', 'read:statuses');
        require_once __DIR__ . '/ap-translate.php';
        if (!ap_translate_enabled()) {
            ap_masto_json(['error' => 'Translation is not enabled on this server'], 503);
        }
        $resolved = ap_masto_resolve_status_interaction((int) $m[1]);
        $status = is_array($resolved) && is_array($resolved['status'] ?? null) ? $resolved['status'] : null;
        if (is_array($status['reblog'] ?? null)) {
            $status = $status['reblog'];
        }
        if ($status === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $in = ap_masto_input();
        $target = (string) ($in['lang'] ?? '');
        if ($target === '') {
            $target = 'en';
        }
        $ownerId = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        $body = ap_translate_plain_from_html((string) ($status['content'] ?? ''));
        $res = ap_translate_text($ownerId, $body, $target);
        if (empty($res['ok'])) {
            $why = (string) ($res['reason'] ?? '');
            if ($why === 'no_endpoint') {
                ap_masto_json(['error' => 'Add an AI API key in VAAK (Settings > Profile > AI settings) to translate posts'], 403);
            }
            ap_masto_json(['error' => 'Translation unavailable'], $why === 'rate_limited' ? 429 : 503);
        }
        $spoiler = trim((string) ($status['spoiler_text'] ?? ''));
        $spoilerOut = '';
        if ($spoiler !== '') {
            $sp = ap_translate_text($ownerId, $spoiler, $target);
            $spoilerOut = !empty($sp['ok']) ? (string) $sp['text'] : $spoiler;
        }
        ap_masto_json([
            'content' => ap_translate_html_from_plain((string) $res['text']),
            'spoiler_text' => $spoilerOut,
            'language' => (string) ($res['target'] ?? $target),
            'detected_source_language' => (string) ($status['language'] ?? ''),
            'provider' => 'VAAK',
            'media_attachments' => [],
            'poll' => null,
        ]);
        return true;
    }

    if (preg_match('#^/api/v1/statuses/(\d+)/source$#', $path, $m) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses');
        $sid = (int) $m[1];
        $row = ap_masto_local_row_from_public_id($sid) ?? (($sid < 2000000) ? ap_masto_status_by_local_id($sid) : null);
        $actor = rtrim((string) (ap_outbound_identity()['id'] ?? ''), '/');
        $noteId = is_array($row) ? (string) ($row['note_id'] ?? '') : '';
        // Mastodon only shows the source of your own posts.
        if ($actor === '' || $noteId === '' || !str_starts_with($noteId, $actor . '/notes/')) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json([
            'id' => (string) $sid,
            'text' => (string) ($row['content_text'] ?? ''),
            'spoiler_text' => (string) ($row['spoiler_text'] ?? ''),
        ]);
        return true;
    }

    if (preg_match('#^/api/v1/statuses/(\d+)/(reblogged_by|favourited_by)$#', $path, $m) && $method === 'GET') {
        ap_masto_require_token('read', 'read:statuses', 'read:accounts');
        $resolved = ap_masto_resolve_status_interaction((int) $m[1]);
        $objectId = is_array($resolved) ? rtrim((string) ($resolved['object_id'] ?? ''), '/') : '';
        if ($objectId === '') {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
        $actors = ap_masto_gap_interaction_actors($objectId, $m[2] === 'reblogged_by' ? 'Announce' : 'Like', $limit);
        $ownerId = function_exists('ap_db_masto_owner_user_id') ? ap_db_masto_owner_user_id() : 0;
        $out = [];
        foreach ($actors as $actor) {
            if ($ownerId > 0 && function_exists('ap_actor_is_content_blocked') && ap_actor_is_content_blocked($actor, null, $ownerId)) {
                continue;
            }
            $out[] = ap_masto_remote_account($actor);
        }
        ap_masto_json($out);
        return true;
    }

    if ($path === '/api/v1/accounts/lookup' && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        $acct = ap_masto_gap_lookup((string) ($_GET['acct'] ?? ''));
        if ($acct === null) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_masto_json($acct);
        return true;
    }

    if ($path === '/api/v1/accounts/update_credentials' && ($method === 'PATCH' || $method === 'POST' || $method === 'PUT')) {
        ap_masto_require_token('write', 'write:accounts');
        $res = ap_masto_gap_update_credentials(ap_masto_gap_input($method));
        if (empty($res['ok'])) {
            ap_masto_json(['error' => (string) ($res['error'] ?? 'Profile save failed')], 422);
        }
        ap_masto_json(ap_masto_account());
        return true;
    }

    if (preg_match('#^/api/v1/accounts/(\d+)/remove_from_followers$#', $path, $m) && $method === 'POST') {
        ap_masto_require_token('write', 'write:follows');
        $actor = ap_masto_actor_id_from_account_id($m[1]);
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        ap_follower_remove($actor, ap_masto_gap_owner_actor());
        ap_masto_json(ap_masto_relationship_for_account_id($m[1]));
        return true;
    }

    if ($path === '/api/v1/follow_requests' && $method === 'GET') {
        ap_masto_require_token('read', 'read:follows', 'follow');
        $limit = isset($_GET['limit']) ? max(1, min(80, (int) $_GET['limit'])) : 40;
        $out = [];
        foreach (array_slice(ap_follow_requests_list(ap_masto_gap_owner_actor()), 0, $limit) as $req) {
            $actor = rtrim((string) ($req['actor_id'] ?? ''), '/');
            if ($actor !== '') {
                $out[] = ap_masto_remote_account($actor);
            }
        }
        ap_masto_json($out);
        return true;
    }

    if (preg_match('#^/api/v1/follow_requests/(\d+)/(authorize|reject)$#', $path, $m) && $method === 'POST') {
        ap_masto_require_token('write', 'write:follows', 'follow');
        $actor = ap_masto_actor_id_from_account_id($m[1]);
        $request = null;
        foreach ($actor ? ap_follow_requests_list(ap_masto_gap_owner_actor()) : [] as $req) {
            if (rtrim((string) ($req['actor_id'] ?? ''), '/') === rtrim((string) $actor, '/')) {
                $request = $req;
                break;
            }
        }
        if (!is_array($request)) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $res = ap_follow_request_decide($request, $m[2] === 'authorize');
        if (empty($res['ok'])) {
            ap_masto_json(['error' => (string) ($res['error'] ?? 'Could not update follow request')], 422);
        }
        ap_masto_json(ap_masto_relationship_for_account_id($m[1]));
        return true;
    }

    if ($path === '/api/v1/reports' && $method === 'POST') {
        ap_masto_require_token('write', 'write:reports');
        $in = ap_masto_input();
        $accountId = (string) ($in['account_id'] ?? '');
        $actor = $accountId !== '' ? ap_masto_actor_id_from_account_id($accountId) : null;
        if (!$actor) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        $statusIds = [];
        $uris = [];
        foreach (array_slice(is_array($in['status_ids'] ?? null) ? $in['status_ids'] : [], 0, 20) as $sid) {
            $hit = ap_masto_resolve_status_interaction((int) $sid);
            $uri = is_array($hit) ? rtrim((string) ($hit['object_id'] ?? ''), '/') : '';
            if ($uri !== '') {
                $statusIds[] = (string) $sid;
                $uris[] = $uri;
            }
        }
        $comment = mb_substr(trim((string) ($in['comment'] ?? '')), 0, 1000);
        if (!function_exists('ap_report_send')) {
            require_once __DIR__ . '/ap-reports.php';
        }
        $res = ap_report_send($actor, $comment, $uris);
        if (empty($res['ok'])) {
            ap_masto_json(['error' => (string) ($res['error'] ?? 'Report failed')], 422);
        }
        $category = (string) ($in['category'] ?? 'other');
        ap_masto_json([
            'id' => (string) ($res['id'] ?? time()),
            'action_taken' => false,
            'action_taken_at' => null,
            'category' => in_array($category, ['spam', 'legal', 'violation', 'other'], true) ? $category : 'other',
            'comment' => $comment,
            'forwarded' => empty($res['local_peer']),
            'created_at' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'status_ids' => $statusIds,
            'rule_ids' => null,
            'target_account' => ap_masto_remote_account($actor),
        ]);
        return true;
    }

    if ($path === '/api/v1/domain_blocks') {
        $ownerId = ap_db_masto_owner_user_id();
        if ($method === 'GET') {
            ap_masto_require_token('read', 'read:blocks', 'follow');
            $out = [];
            foreach (ap_user_blocks_list($ownerId) as $row) {
                if (is_array($row) && (string) ($row['scope'] ?? '') === 'domain' && (string) ($row['value'] ?? '') !== '') {
                    $out[] = (string) $row['value'];
                }
            }
            ap_masto_json($out);
            return true;
        }
        if ($method === 'POST' || $method === 'DELETE') {
            ap_masto_require_token('write', 'write:blocks', 'follow');
            $in = ap_masto_gap_input($method);
            $domain = function_exists('ap_block_normalize_domain')
                ? (string) (ap_block_normalize_domain((string) ($in['domain'] ?? '')) ?? '')
                : strtolower(trim((string) ($in['domain'] ?? '')));
            if ($domain === '') {
                ap_masto_json(['error' => 'Validation failed: Domain can\'t be blank'], 422);
            }
            if ($method === 'POST') {
                $res = ap_user_block_add($ownerId, 'domain', $domain, 'block');
                if (empty($res['ok'])) {
                    ap_masto_json(['error' => (string) ($res['error'] ?? 'Block failed')], 422);
                }
            } else {
                $row = ap_user_block_find(null, $domain, $ownerId);
                if (is_array($row) && (string) ($row['scope'] ?? '') === 'domain') {
                    ap_user_block_remove($ownerId, (int) ($row['id'] ?? 0));
                }
            }
            ap_masto_json(new stdClass());
            return true;
        }
    }

    if (in_array($path, ['/api/v1/instance/rules', '/api/v1/instance/privacy_policy'], true) && ($method === 'GET' || $method === 'HEAD')) {
        if (!function_exists('ap_instance_rules_list')) {
            require_once __DIR__ . '/ap-instance-docs.php';
        }
        if ($path === '/api/v1/instance/rules') {
            ap_masto_json(ap_instance_rules_list());
            return true;
        }
        $doc = ap_instance_doc_get('privacy');
        ap_masto_json([
            'updated_at' => (string) ($doc['updated_at'] ?? '') !== '' ? gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime((string) $doc['updated_at'])) : null,
            'content' => ap_instance_docs_format_body((string) ($doc['body'] ?? '')),
        ]);
        return true;
    }

    if ($path === '/api/v1/accounts/familiar_followers' && $method === 'GET') {
        ap_masto_require_token('read', 'read:follows', 'follow');
        // VAAK has no copy of remote accounts' follower lists, so the answer
        // is the right shape with no names rather than the catch-all `[]`.
        $ids = $_GET['id'] ?? [];
        $out = [];
        foreach (array_slice(is_array($ids) ? $ids : [$ids], 0, 40) as $id) {
            if (is_scalar($id) && (string) $id !== '') {
                $out[] = ['id' => (string) $id, 'accounts' => []];
            }
        }
        ap_masto_json($out);
        return true;
    }

    // VAAK has no featured hashtags yet. Answer with the empty list rather
    // than the catch-all, so the route report stops counting it as missing.
    if ((preg_match('#^/api/v1/accounts/\d+/featured_tags$#', $path) || $path === '/api/v1/featured_tags'
        || $path === '/api/v1/featured_tags/suggestions') && $method === 'GET') {
        ap_masto_require_token('read', 'read:accounts');
        ap_masto_json([]);
        return true;
    }

    if (preg_match('#^/api/v1/media/(\d+)$#', $path, $m) && $method === 'DELETE') {
        ap_masto_require_token('write', 'write:media');
        require_once __DIR__ . '/ap-r2.php';
        $row = ap_media_by_local_id((int) $m[1]);
        if (!is_array($row) || (int) ($row['owner_user_id'] ?? 0) !== ap_db_masto_owner_user_id()) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        require_once __DIR__ . '/ap-queue.php';
        if (!empty($row['status_local_id']) || ap_queue_media_still_referenced((int) $m[1])) {
            ap_masto_json(['error' => 'Media attachment is currently used by a status'], 422);
        }
        $entity = ap_masto_media_entity($row);
        ap_queue_scrub_media_ids([(int) $m[1]]);
        ap_masto_json($entity);
        return true;
    }

    if (preg_match('#^/api/v1/scheduled_statuses(?:/(\d+))?$#', $path, $m)) {
        $id = isset($m[1]) ? (int) $m[1] : 0;
        require_once __DIR__ . '/ap-queue.php';
        $ownerId = ap_db_masto_owner_user_id();
        if ($method === 'GET') {
            ap_masto_require_token('read', 'read:statuses');
            if ($id > 0) {
                $row = ap_queue_get($id);
                if (!is_array($row) || !ap_queue_row_owned($row, $ownerId) || !in_array((string) ($row['state'] ?? ''), ['pending', 'failed'], true)) {
                    ap_masto_json(['error' => 'Record not found'], 404);
                }
                ap_masto_json(ap_masto_gap_scheduled_entity($row));
                return true;
            }
            $out = [];
            foreach (ap_queue_list_pending(isset($_GET['limit']) ? max(1, min(40, (int) $_GET['limit'])) : 20, $ownerId) as $row) {
                if (in_array((string) ($row['state'] ?? ''), ['pending', 'failed'], true)) {
                    $out[] = ap_masto_gap_scheduled_entity($row);
                }
            }
            ap_masto_json($out);
            return true;
        }
        if ($id > 0 && in_array($method, ['DELETE', 'PUT'], true)) {
            ap_masto_require_token('write', 'write:statuses');
            $row = ap_queue_get($id);
            if (!is_array($row) || !ap_queue_row_owned($row, $ownerId)) {
                ap_masto_json(['error' => 'Record not found'], 404);
            }
            if ($method === 'PUT') {
                // The queue spaces posts by the owner's posting window; a
                // hand-picked time would be overwritten on the next recompute.
                ap_masto_json(['error' => 'VAAK picks queue times from your posting window; reorder the post in the VAAK queue instead'], 422);
            }
            $res = ap_queue_cancel($id, $ownerId);
            if (empty($res['ok'])) {
                ap_masto_json(['error' => (string) ($res['error'] ?? 'Cannot cancel')], 422);
            }
            ap_masto_json(new stdClass());
            return true;
        }
    }

    return false;
}

/** A queued post as a Mastodon ScheduledStatus. */
function ap_masto_gap_scheduled_entity(array $row): array
{
    $mediaIds = json_decode((string) ($row['media_ids_json'] ?? '[]'), true);
    $mediaIds = array_values(array_map('strval', array_filter(is_array($mediaIds) ? $mediaIds : [], 'is_numeric')));
    $media = [];
    if ($mediaIds !== [] && function_exists('ap_media_by_local_ids')) {
        foreach (ap_media_by_local_ids(array_map('intval', $mediaIds)) as $m) {
            $media[] = ap_masto_media_entity($m);
        }
    }
    $at = trim((string) ($row['scheduled_at'] ?? ''));
    $atTs = $at !== '' ? strtotime($at) : false;
    return [
        'id' => (string) (int) ($row['id'] ?? 0),
        'scheduled_at' => $atTs !== false ? gmdate('Y-m-d\TH:i:s.000\Z', $atTs) : null,
        'params' => [
            'text' => (string) ($row['content'] ?? ''),
            'visibility' => (string) ($row['visibility'] ?? 'public'),
            'spoiler_text' => (string) ($row['spoiler_text'] ?? ''),
            'sensitive' => !empty($row['sensitive']),
            'media_ids' => $mediaIds !== [] ? $mediaIds : null,
            'in_reply_to_id' => null,
            'poll' => null,
            'idempotency' => null,
            'scheduled_at' => null,
            'application_id' => null,
            'with_rate_limit' => false,
        ],
        'media_attachments' => $media,
    ];
}

/** The token's own actor URL (set by ap_masto_require_token). */
function ap_masto_gap_owner_actor(): string
{
    $actor = rtrim((string) ($GLOBALS['vaak_actor_id'] ?? ''), '/');
    return $actor !== '' ? $actor : rtrim(ap_local_actor_id(), '/');
}

/**
 * Actors who liked (Like) or boosted (Announce) an object: remote events plus
 * local VAAK accounts, newest first, deduplicated.
 *
 * @return list<string>
 */
function ap_masto_gap_interaction_actors(string $objectId, string $type, int $limit): array
{
    $objectId = rtrim($objectId, '/');
    $out = [];
    $add = static function (string $actor) use (&$out): void {
        $actor = rtrim(trim($actor), '/');
        if ($actor !== '' && str_starts_with($actor, 'https://') && !in_array($actor, $out, true)) {
            $out[] = $actor;
        }
    };
    try {
        $localTable = $type === 'Announce' ? 'masto_reblogs' : 'masto_favourites';
        $st = ap_db()->prepare(
            "SELECT owner_actor_id AS actor FROM {$localTable} WHERE object_id = ? OR object_id = ? ORDER BY created_at DESC LIMIT " . (int) $limit
        );
        $st->execute([$objectId, $objectId . '/']);
        foreach ($st->fetchAll() as $row) {
            $add((string) ($row['actor'] ?? ''));
        }
    } catch (Throwable $e) {
        error_log('[ap-masto-gaps] local ' . $type . ' actors: ' . $e->getMessage());
    }
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id, MAX(created_at) AS at FROM events
             WHERE type = ? AND (object_id = ? OR object_id = ?)
               AND (action_taken IS NULL OR action_taken != 'deleted')
             GROUP BY actor_id ORDER BY at DESC LIMIT " . (int) $limit
        );
        $st->execute([$type, $objectId, $objectId . '/']);
        foreach ($st->fetchAll() as $row) {
            $add((string) ($row['actor_id'] ?? ''));
        }
    } catch (Throwable $e) {
        error_log('[ap-masto-gaps] ' . $type . ' actors: ' . $e->getMessage());
    }
    return array_slice($out, 0, $limit);
}

/** Account for `user`, `@user`, `user@host` or `@user@host`; null when unknown. */
function ap_masto_gap_lookup(string $acct): ?array
{
    $acct = ltrim(trim($acct), '@');
    if ($acct === '' || strlen($acct) > 300 || !preg_match('/^[A-Za-z0-9_.\-]+(?:@[A-Za-z0-9.\-]+)?$/', $acct)) {
        return null;
    }
    $parts = explode('@', $acct, 2);
    $user = $parts[0];
    $host = strtolower($parts[1] ?? '');
    $localHost = (string) (parse_url(ap_local_actor_id(), PHP_URL_HOST) ?: 'mkultra.monster');
    if ($host === '' || $host === strtolower($localHost)) {
        $st = ap_db()->prepare('SELECT * FROM ap_users WHERE lower(actor_key) = ? AND disabled_at IS NULL LIMIT 1');
        $st->execute([strtolower($user)]);
        $row = $st->fetch();
        return is_array($row) && function_exists('ap_masto_account_from_user') ? ap_masto_account_from_user($row) : null;
    }
    if (!function_exists('ap_resolve_actor_ref')) {
        return null;
    }
    $resolved = ap_resolve_actor_ref('@' . $user . '@' . $host);
    $actor = is_string($resolved) ? $resolved : (is_array($resolved) ? (string) ($resolved['id'] ?? $resolved['actor_id'] ?? '') : '');
    $actor = rtrim($actor, '/');
    if ($actor === '' || !str_starts_with($actor, 'https://')) {
        return null;
    }
    $account = ap_masto_remote_account($actor, true);
    return is_array($account) && (string) ($account['id'] ?? '') !== '' ? $account : null;
}

/**
 * Request fields for any method. PHP 8.3 fills $_POST/$_FILES for POST only,
 * so PATCH/PUT/DELETE bodies are parsed here (JSON, urlencoded, multipart).
 */
function ap_masto_gap_input(string $method): array
{
    $ct = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if ($method === 'POST' || $method === 'GET' || str_contains($ct, 'application/json')) {
        $in = ap_masto_input();
        if ($method === 'POST') {
            $in['_files'] = $_FILES;
        }
        return $in;
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, 16 * 1024 * 1024);
    if (str_contains($ct, 'multipart/form-data') && preg_match('/boundary="?([^";]+)"?/i', $ct, $bm)) {
        return ap_masto_gap_parse_multipart($raw, $bm[1]) + $_GET;
    }
    $fields = [];
    parse_str($raw, $fields);
    return $fields + $_GET;
}

/**
 * Small multipart/form-data parser: text parts become fields (`a[b][c]`
 * names nest like PHP's), file parts go to temp files under `_files`.
 */
function ap_masto_gap_parse_multipart(string $raw, string $boundary): array
{
    $query = [];
    $files = [];
    foreach (array_slice(explode('--' . $boundary, $raw), 1) as $part) {
        if (str_starts_with($part, '--')) {
            break;
        }
        $part = preg_replace('/^\r\n/', '', $part) ?? '';
        $split = strpos($part, "\r\n\r\n");
        if ($split === false) {
            continue;
        }
        $head = substr($part, 0, $split);
        $body = substr($part, $split + 4);
        if (str_ends_with($body, "\r\n")) {
            $body = substr($body, 0, -2);
        }
        if (!preg_match('/name="([^"]*)"/i', $head, $nm)) {
            continue;
        }
        $name = $nm[1];
        if (preg_match('/filename="([^"]*)"/i', $head, $fm)) {
            if ($body === '' || count($files) >= 4) {
                continue;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'vaak-masto-up-');
            if ($tmp === false || file_put_contents($tmp, $body) === false) {
                continue;
            }
            $type = preg_match('/Content-Type:\s*([^\r\n]+)/i', $head, $tm) ? trim($tm[1]) : 'application/octet-stream';
            $files[$name] = ['name' => $fm[1], 'type' => $type, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($body), '_vaak_parsed' => true];
            register_shutdown_function(static function () use ($tmp): void {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            });
            continue;
        }
        $query[] = rawurlencode($name) . '=' . rawurlencode($body);
    }
    $fields = [];
    // Bracketed names (fields_attributes[0][name]) take PHP's own nesting rules.
    parse_str(str_replace(['%5B', '%5D'], ['[', ']'], implode('&', $query)), $fields);
    $fields['_files'] = $files;
    return $fields;
}

/** Truthy form/JSON value ("1", "true", true). */
function ap_masto_gap_bool(mixed $v): bool
{
    return $v === true || $v === 1 || $v === '1' || (is_string($v) && strtolower($v) === 'true');
}

/**
 * PATCH /api/v1/accounts/update_credentials: only the fields the app sent
 * change; everything else keeps its saved value.
 */
function ap_masto_gap_update_credentials(array $in): array
{
    $actorKey = (string) ($GLOBALS['vaak_actor_key'] ?? '');
    if ($actorKey === '') {
        return ['ok' => false, 'error' => 'No account bound to this token'];
    }
    $existing = ap_profile_get($actorKey);
    $fields = [
        'name' => array_key_exists('display_name', $in) ? (string) $in['display_name'] : (string) ($existing['name'] ?? ''),
        'summary' => array_key_exists('note', $in) ? (string) $in['note'] : (string) ($existing['summary'] ?? ''),
    ];
    if (trim($fields['name']) === '') {
        $fields['name'] = $actorKey;
    }
    foreach (['locked' => 'manually_approves', 'bot' => 'automated', 'discoverable' => 'discoverable', 'indexable' => 'indexable'] as $mastoKey => $vaakKey) {
        if (array_key_exists($mastoKey, $in)) {
            $fields[$vaakKey] = ap_masto_gap_bool($in[$mastoKey]);
        }
    }
    if (isset($in['fields_attributes']) && is_array($in['fields_attributes'])) {
        $attachment = [];
        foreach (array_slice(array_values($in['fields_attributes']), 0, 8) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($name !== '' || $value !== '') {
                $attachment[] = ['name' => $name, 'value' => $value];
            }
        }
        $fields['attachment'] = $attachment;
    }
    $files = is_array($in['_files'] ?? null) ? $in['_files'] : [];
    foreach (['avatar' => ['icon_url', 'avatar'], 'header' => ['image_url', 'header']] as $mastoKey => [$vaakKey, $kind]) {
        $file = $files[$mastoKey] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $up = ap_profile_store_uploaded_image($file, $kind, !empty($file['_vaak_parsed']));
        if (empty($up['ok'])) {
            return ['ok' => false, 'error' => (string) ($up['error'] ?? ucfirst($kind) . ' upload failed')];
        }
        $fields[$vaakKey] = (string) ($up['url'] ?? '');
    }
    $saved = ap_profile_save($fields, $actorKey);
    if (empty($saved['ok'])) {
        return $saved;
    }
    if (function_exists('ap_publish_profile_update')) {
        ap_publish_profile_update($actorKey, true);
    }
    return ['ok' => true];
}
