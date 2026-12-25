<?php
declare(strict_types=1);

/**
 * Background saves (api/assets/app/vaak-24.js).
 *
 * The shell sends ordinary form POSTs in the background instead of showing the
 * page-level "Saving…" pill, and retries them when the network or the server
 * fails. Two small server pieces make that safe:
 *
 *  - Job claims: every background POST carries bg_job (a random id). The first
 *    request to arrive claims it in Redis; a retry of a job that already ran
 *    answers "done" without running the action twice (a retry can follow a
 *    request that reached the server but whose answer never got back).
 *  - Failure notices: after five failed tries the browser files a notice here.
 *    Notifications shows it with a Try again button, on every device.
 *    Nostr actions the worker sent in the background and no relay took
 *    (nostr_outbox) are listed with them; their Try again goes to the worker.
 *
 * Redis is optional: without it claims are skipped (retries may repeat an
 * action, as a manual resubmit would) and notices stay in the browser only.
 */

require_once __DIR__ . '/ap-redis.php';

const VAAK_BG_JOB_TTL_RUNNING = 180;
const VAAK_BG_JOB_TTL_DONE = 86400;
const VAAK_BG_FAIL_TTL = 30 * 86400;
const VAAK_BG_FAIL_MAX = 20;
const VAAK_BG_FAIL_FIELDS_MAX_BYTES = 16384;

/**
 * Actions the browser never runs in the background (vaak-24.js keeps the same
 * list): they show something once, sign in or out, move accounts, or hand
 * the page to another site.
 */
function vaak_bg_excluded_actions(): array
{
    return [
        'switch_account', 'switch_account_add', 'switch_account_remove',
        'change_password', 'set_app_password', 'delete_account',
        '2fa_begin_setup', '2fa_confirm_setup', '2fa_disable',
        'create_api_key', 'bsky_connect', 'bsky_create_account', 'bsky_disconnect',
        'move_out', 'move_prepare_target', 'ie_import', 'ie_follow_continue',
        'save_nostr', 'save_nostr_bunker', 'nostr_bunker_dm', 'downrank_term_preview',
        'sl_link_start', 'phyrian_bridge_start', 'phyrian_sl_start',
        'blog_save', 'blog_delete', 'draft_publish',
        'bg_failure_add', 'bg_failure_dismiss', 'bg_failure_list',
    ];
}

function vaak_bg_job_id_ok(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{12,64}$/', $id);
}

function vaak_bg_job_key(int $ownerUserId, string $id): string
{
    return 'vaak:bgjob:v1:' . $ownerUserId . ':' . $id;
}

/**
 * Claim a background job before its action runs. Answers and exits when the
 * job already ran ("done") or another request is running it ("running", the
 * browser tries again later). Otherwise marks it running and, when this
 * request ends, done (or frees it after a fatal error / 5xx so a retry runs).
 */
function vaak_bg_job_claim(int $ownerUserId, string $id): void
{
    if ($ownerUserId < 1 || !vaak_bg_job_id_ok($id)) {
        return;
    }
    $redis = ap_redis_client('cache');
    if (!$redis) {
        return;
    }
    $key = vaak_bg_job_key($ownerUserId, $id);
    try {
        $claimed = $redis->set($key, 'running', ['nx', 'ex' => VAAK_BG_JOB_TTL_RUNNING]);
        if (!$claimed) {
            $state = (string) $redis->get($key);
            vaak_bg_job_answer($state === 'done' ? 'done' : 'running');
        }
    } catch (Throwable $e) {
        ap_redis_fail('cache', $e, 'bg_job_claim');
        return;
    }
    register_shutdown_function(static function () use ($key): void {
        $redis = ap_redis_client('cache');
        if (!$redis) {
            return;
        }
        $fatal = error_get_last();
        $failed = (is_array($fatal) && in_array((int) ($fatal['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true))
            || (int) http_response_code() >= 500;
        try {
            if ($failed) {
                $redis->del($key);
            } else {
                $redis->set($key, 'done', ['ex' => VAAK_BG_JOB_TTL_DONE]);
            }
        } catch (Throwable $e) {
            ap_redis_fail('cache', $e, 'bg_job_finish');
        }
    });
}

/**
 * Answer a background save once its action has run: JSON with the notice or
 * the error, instead of painting the whole page the browser throws away.
 * vaak-24.js reads {ok:false,error} as a failure it shows at once and
 * {ok:true,notice} as saved. Excluded actions never come here as background
 * jobs; if one does (an old tab), it keeps the full page.
 */
function vaak_bg_save_answer(string $action, ?string $notice, ?string $error): void
{
    if ($action === '' || in_array($action, vaak_bg_excluded_actions(), true)) {
        return;
    }
    $error = trim((string) $error);
    $notice = trim((string) $notice);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-VAAK-Bg-Answer: 1');
    $answer = $error !== '' ? ['ok' => false, 'error' => $error] : ['ok' => true, 'notice' => $notice];
    $hide = $GLOBALS['vaak_bg_hide'] ?? null;
    if ($error === '' && is_array($hide)) {
        $answer['hide'] = $hide;
    }
    echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * A block or mute was saved: tell the browser whose posts to take off the
 * timelines already on screen (vaak-24.js hideModerated). The server read
 * path filters every later load; this only covers cards painted before the
 * change. refs = the target's moderation aliases (Bluesky DID and handle
 * forms included); host = a blocked domain.
 */
function vaak_bg_hide_note(string $scope, string $value, string $kind): void
{
    $value = rtrim(trim($value), '/');
    if ($value === '') {
        return;
    }
    $mute = $kind === 'mute';
    if ($scope === 'domain') {
        $GLOBALS['vaak_bg_hide'] = ['refs' => [], 'host' => strtolower($value), 'mute' => $mute];
        return;
    }
    $refs = function_exists('ap_actor_moderation_aliases') ? ap_actor_moderation_aliases($value) : [$value];
    $GLOBALS['vaak_bg_hide'] = ['refs' => array_values(array_slice($refs, 0, 16)), 'host' => '', 'mute' => $mute];
}

function vaak_bg_job_answer(string $state): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-VAAK-Bg: ' . $state);
    http_response_code($state === 'done' ? 200 : 409);
    echo json_encode(['ok' => $state === 'done', 'bg' => $state]);
    exit;
}

function vaak_bg_fail_key(int $ownerUserId): string
{
    return 'vaak:bgfail:v1:' . $ownerUserId;
}

/** @return list<array<string,mixed>> */
function vaak_bg_failures(int $ownerUserId): array
{
    if ($ownerUserId < 1) {
        return [];
    }
    $list = ap_redis_json_get(vaak_bg_fail_key($ownerUserId));
    if (!is_array($list)) {
        return [];
    }
    return array_values(array_filter($list, static fn($row): bool => is_array($row) && isset($row['id'])));
}

function vaak_bg_failure_count(int $ownerUserId): int
{
    return count(vaak_bg_failures($ownerUserId)) + count(vaak_bg_nostr_failures($ownerUserId));
}

/** Sends at most (rust/vaak-worker/src/nostr/outbox.rs MAX_ATTEMPTS). */
const VAAK_BG_NOSTR_MAX_ATTEMPTS = 5;
/** A `sending` row older than this lost its worker (outbox.rs STALE_SENDING_SECS). */
const VAAK_BG_NOSTR_STALE_SECS = 120;

/**
 * Nostr actions no relay took (nostr_outbox, written by the worker), shaped
 * like the browser's failure notices. `kind: nostr` makes vaak-24.js send
 * Try again to the worker (action nostr_retry) instead of replaying a form.
 * Read once per request; [] before the migration or off Postgres.
 *
 * @return list<array<string,mixed>>
 */
function vaak_bg_nostr_failures(int $ownerUserId, bool $fresh = false): array
{
    static $memo = [];
    if ($ownerUserId < 1) {
        return [];
    }
    if (!$fresh && array_key_exists($ownerUserId, $memo)) {
        return $memo[$ownerUserId];
    }
    $out = [];
    try {
        if (!function_exists('ap_db')) {
            require_once __DIR__ . '/ap-db.php';
        }
        $db = ap_db();
        if (strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql'
            && is_string($db->query("SELECT to_regclass('public.nostr_outbox')")->fetchColumn())) {
            $st = $db->prepare(
                "SELECT event_id, purpose, status, attempts, last_error, updated_at FROM nostr_outbox
                 WHERE owner_user_id = ? AND (status IN ('failed', 'unrecorded') OR (status IN ('sending', 'recording') AND updated_at < ?))
                 ORDER BY updated_at DESC LIMIT " . VAAK_BG_FAIL_MAX
            );
            $st->execute([$ownerUserId, time() - VAAK_BG_NOSTR_STALE_SECS]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[] = vaak_bg_nostr_failure_row($row);
            }
        }
    } catch (Throwable $e) {
        $out = [];
    }
    return $memo[$ownerUserId] = $out;
}

/** @param array<string,mixed> $row nostr_outbox columns */
function vaak_bg_nostr_failure_row(array $row): array
{
    $labels = [
        'like' => 'Nostr like', 'unlike' => 'Nostr unlike', 'repost' => 'Nostr repost',
        'unrepost' => 'Undo Nostr repost', 'quote' => 'Nostr quote', 'reply' => 'Nostr reply',
        'post' => 'Nostr copy of your post', 'delete' => 'Nostr delete', 'report' => 'Nostr report',
    ];
    $purpose = (string) ($row['purpose'] ?? '');
    $attempts = max(1, (int) ($row['attempts'] ?? 1));
    // A relay already took it; VAAK couldn't write the like/share here.
    // Its Try again only redoes that write (nostr/outbox.rs).
    $saved = in_array((string) ($row['status'] ?? ''), ['unrecorded', 'recording'], true);
    $error = trim((string) ($row['last_error'] ?? ''));
    if ($error === '') {
        $error = $saved ? 'VAAK stopped while saving it.' : 'VAAK stopped while sending it.';
    }
    return [
        'id' => 'nostr-' . (string) ($row['event_id'] ?? ''),
        'kind' => 'nostr',
        'event_id' => (string) ($row['event_id'] ?? ''),
        'label' => $labels[$purpose] ?? 'Nostr action',
        'stage' => $saved ? 'save' : 'send',
        'error' => mb_substr($saved ? $error : 'No relay took it. ' . $error, 0, 300),
        'attempts' => $attempts,
        'max_attempts' => VAAK_BG_NOSTR_MAX_ATTEMPTS,
        'can_retry' => $attempts < VAAK_BG_NOSTR_MAX_ATTEMPTS,
        'failed_at' => gmdate('c', (int) ($row['updated_at'] ?? time())),
    ];
}

/** Dismiss on a Nostr notice: forget the send (not one still going out). */
function vaak_bg_nostr_dismiss(int $ownerUserId, string $id): void
{
    if ($ownerUserId < 1 || !preg_match('/^nostr-([0-9a-f]{64})$/', $id, $m)) {
        return;
    }
    try {
        $db = ap_db();
        if (!is_string($db->query("SELECT to_regclass('public.nostr_outbox')")->fetchColumn())) {
            return;
        }
        $db->prepare(
            "DELETE FROM nostr_outbox WHERE owner_user_id = ? AND event_id = ?
             AND (status IN ('failed', 'unrecorded') OR (status IN ('sending', 'recording') AND updated_at < ?))"
        )->execute([$ownerUserId, $m[1], time() - VAAK_BG_NOSTR_STALE_SECS]);
    } catch (Throwable $e) {
        error_log('[nostr] outbox dismiss failed: ' . $e->getMessage());
    }
}

/** Same-origin admin URLs only: "?view=…" or "/vaak/?…". */
function vaak_bg_url_ok(string $url): bool
{
    if ($url === '' || strlen($url) > 2048) {
        return false;
    }
    return (bool) preg_match('#^(?:/vaak/)?\?[^\s\\\\]*$#', $url);
}

/**
 * Clean one failure notice from the browser. Fields are the form's own
 * name/value pairs (no csrf, no bg_job); the browser replays them on Try
 * again with a fresh token.
 *
 * @return array<string,mixed>|null
 */
function vaak_bg_failure_clean(array $in): ?array
{
    $id = (string) ($in['id'] ?? '');
    $url = (string) ($in['url'] ?? '');
    if (!vaak_bg_job_id_ok($id) || !vaak_bg_url_ok($url)) {
        return null;
    }
    $fieldsJson = (string) ($in['fields'] ?? '');
    if ($fieldsJson === '' || strlen($fieldsJson) > VAAK_BG_FAIL_FIELDS_MAX_BYTES) {
        return null;
    }
    $rawFields = json_decode($fieldsJson, true);
    if (!is_array($rawFields)) {
        return null;
    }
    $fields = [];
    $action = '';
    foreach ($rawFields as $pair) {
        if (!is_array($pair) || count($pair) !== 2) {
            return null;
        }
        [$name, $value] = array_values($pair);
        if (!is_string($name) || !is_string($value) || $name === '' || strlen($name) > 200) {
            return null;
        }
        if ($name === 'csrf' || $name === 'bg_job') {
            continue;
        }
        if ($name === 'action') {
            $action = $value;
        }
        $fields[] = [$name, $value];
    }
    if ($action === '' || in_array($action, vaak_bg_excluded_actions(), true)) {
        return null;
    }
    $label = trim(preg_replace('/\s+/u', ' ', (string) ($in['label'] ?? '')) ?? '');
    if ($label === '') {
        $label = 'Saving that change';
    }
    $error = trim(preg_replace('/\s+/u', ' ', (string) ($in['error'] ?? '')) ?? '');
    return [
        'id' => $id,
        'url' => $url,
        'action' => $action,
        'label' => mb_substr($label, 0, 120),
        'error' => mb_substr($error, 0, 300),
        'fields' => $fields,
        'attempts' => max(1, min(99, (int) ($in['attempts'] ?? 5))),
        'failed_at' => gmdate('c'),
    ];
}

/** JSON endpoints for failure notices. Answers and exits. */
function vaak_bg_failure_action(string $action, int $ownerUserId, array $post): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($ownerUserId < 1) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'login_required']);
        exit;
    }
    $key = vaak_bg_fail_key($ownerUserId);
    $list = vaak_bg_failures($ownerUserId);
    $stored = true;
    if ($action === 'bg_failure_add') {
        $row = vaak_bg_failure_clean($post);
        if ($row === null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'invalid']);
            exit;
        }
        $list = array_values(array_filter($list, static fn(array $r): bool => (string) $r['id'] !== $row['id']));
        array_unshift($list, $row);
        $list = array_slice($list, 0, VAAK_BG_FAIL_MAX);
        $stored = ap_redis_json_set($key, $list, VAAK_BG_FAIL_TTL);
    } elseif ($action === 'bg_failure_dismiss') {
        $id = (string) ($post['id'] ?? '');
        if (str_starts_with($id, 'nostr-')) {
            vaak_bg_nostr_dismiss($ownerUserId, $id);
        }
        $list = array_values(array_filter($list, static fn(array $r): bool => (string) $r['id'] !== $id));
        if ($list === []) {
            ap_redis_delete($key);
        } else {
            $stored = ap_redis_json_set($key, $list, VAAK_BG_FAIL_TTL);
        }
    }
    // Nostr sends the worker gave up on come first; the browser's own
    // notices follow (they stay in Redis, these in nostr_outbox).
    $all = array_merge(vaak_bg_nostr_failures($ownerUserId, true), $list);
    echo json_encode(['ok' => true, 'stored' => $stored, 'failures' => $all], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
