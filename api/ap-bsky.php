<?php
/**
 * VAAK Bluesky (ATProto) client — Phase A/B.
 *
 * Opt-in per-user session (app password → createSession). Timeline is read-only
 * for now. Profile sync (avatar / banner / bio) pushes VAAK profile → PDS.
 * Does not interact with Bridgy. Feature-flagged via ap_feature_enabled('bluesky_tab').
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-version.php';

require_once __DIR__ . '/ap-bsky-urls.php';
require_once __DIR__ . '/ap-net-guard.php';

const AP_BSKY_DEFAULT_PDS = 'https://bsky.social';
const AP_BSKY_VAAK_PDS = 'https://bsky.mkultra.monster';
const AP_BSKY_PUBLIC_API = 'https://public.api.bsky.app';
/** DNS/TCP connect cap — keep UI from stalling on dead resolvers. */
const AP_BSKY_CONNECT_TIMEOUT = 2;
/** Default XRPC total timeout (interactive reads/writes). */
const AP_BSKY_DEFAULT_TIMEOUT = 8;
/** Hard wall-clock budget for in-request crosspost (web). CLI retries use a longer budget. */
const AP_BSKY_CROSSPOST_BUDGET_WEB = 8;
const AP_BSKY_CROSSPOST_BUDGET_CLI = 180;

/**
 * Request-scoped Bluesky time budget so stacked XRPC calls cannot lock FPM workers.
 * null = no budget (legacy / unlimited within per-call timeouts).
 */
function ap_bsky_budget_begin(int $seconds): void
{
    $seconds = max(1, $seconds);
    $GLOBALS['ap_bsky_budget_deadline'] = microtime(true) + $seconds;
}

function ap_bsky_budget_clear(): void
{
    unset($GLOBALS['ap_bsky_budget_deadline']);
}

function ap_bsky_budget_remaining(): ?float
{
    if (!isset($GLOBALS['ap_bsky_budget_deadline'])) {
        return null;
    }
    return (float) $GLOBALS['ap_bsky_budget_deadline'] - microtime(true);
}

function ap_bsky_budget_exceeded(): bool
{
    $left = ap_bsky_budget_remaining();
    return $left !== null && $left <= 0.05;
}

/**
 * Cap a requested timeout against the active budget (and floor at 1s when budget remains).
 */
function ap_bsky_effective_timeout(int $timeoutSec): int
{
    $timeoutSec = max(1, $timeoutSec);
    $left = ap_bsky_budget_remaining();
    if ($left === null) {
        return $timeoutSec;
    }
    if ($left <= 0.05) {
        return 0; // signal caller to abort
    }
    return max(1, min($timeoutSec, (int) floor($left)));
}

/**
 * Validate remote media URLs before a worker downloads them.
 *
 * Profile images and video URLs can originate in remote ActivityPub/Bluesky
 * objects, so HTTPS alone is not sufficient: a hostile actor could point a
 * blob at a private or metadata address.  Keep this check local to the
 * Bluesky downloader and do not follow redirects, which also avoids DNS
 * rebinding through an untrusted Location header.
 */
function ap_bsky_remote_media_url_allowed(string $url): bool
{
    if ($url === '' || strlen($url) > 2000 || !str_starts_with(strtolower($url), 'https://')) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === ''
        || !empty($parts['user']) || !empty($parts['pass'])) {
        return false;
    }
    // Shared outbound guard: every A/AAAA answer public, mapped and CGNAT
    // forms refused. Fetches pin to the vetted addresses (ap_net_curl_exec).
    return ap_net_host_is_public(strtolower((string) $parts['host']));
}

function ap_bsky_tab_enabled(): bool
{
    return function_exists('ap_feature_enabled')
        ? ap_feature_enabled('bluesky_tab', false)
        : false;
}

function ap_bsky_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    // Avoid CREATE/ALTER spam when the runtime DB role has no DDL (prod www-data).
    $tableReady = false;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
        if ($driver === 'pgsql') {
            $tableReady = function_exists('ap_schema_has_table')
                ? ap_schema_has_table(ap_db(), 'bsky_sessions')
                : (bool) ap_db()->query(
                    "SELECT EXISTS (
                        SELECT 1 FROM information_schema.tables
                        WHERE table_schema = current_schema() AND table_name = 'bsky_sessions'
                     )"
                )->fetchColumn();
        } else {
            $tableReady = (bool) ap_db()->query(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='bsky_sessions' LIMIT 1"
            )->fetchColumn();
        }
    } catch (Throwable $e) {
        $tableReady = false;
    }

    if (!$tableReady) {
        try {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_sessions (
    owner_user_id BIGINT PRIMARY KEY,
    handle TEXT NOT NULL,
    did TEXT NOT NULL,
    pds_host TEXT NOT NULL DEFAULT 'https://bsky.social',
    access_jwt_enc TEXT NOT NULL,
    refresh_jwt_enc TEXT NOT NULL,
    connected_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
            $tableReady = true;
            if (function_exists('ap_schema_remember_table')) {
                ap_schema_remember_table(ap_db(), 'bsky_sessions');
            }
        } catch (Throwable $e) {
            // Runtime role may lack DDL — provision via ops.
            error_log('[ap-bsky] bsky_sessions migrate: ' . $e->getMessage());
            return;
        }
    }

    // Notification poll watermarks (already added on prod; keep best-effort for fresh DBs).
    foreach (['notif_cursor', 'notif_seen_at', 'notif_polled_at'] as $col) {
        try {
            $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
            if ($driver === 'pgsql') {
                $have = function_exists('ap_schema_has_column')
                    ? ap_schema_has_column(ap_db(), 'bsky_sessions', $col)
                    : (bool) ap_db()->query(
                        "SELECT EXISTS (
                            SELECT 1 FROM information_schema.columns
                            WHERE table_schema = current_schema()
                              AND table_name = 'bsky_sessions'
                              AND column_name = " . ap_db()->quote($col) . '
                         )'
                    )->fetchColumn();
                if (!$have) {
                    ap_db()->exec("ALTER TABLE bsky_sessions ADD COLUMN IF NOT EXISTS {$col} TEXT");
                    if (function_exists('ap_schema_remember_column')) {
                        ap_schema_remember_column(ap_db(), 'bsky_sessions', $col, null);
                    }
                }
            } else {
                $info = ap_db()->query('PRAGMA table_info(bsky_sessions)')->fetchAll();
                $have = false;
                foreach ($info as $row) {
                    if (($row['name'] ?? '') === $col) {
                        $have = true;
                        break;
                    }
                }
                if (!$have) {
                    ap_db()->exec("ALTER TABLE bsky_sessions ADD COLUMN {$col} TEXT");
                }
            }
        } catch (Throwable $e) {
            // Ignore — file watermark fallback still works.
        }
    }
}

/** Reasons we ingest into VAAK notifications (DMs stay out). */
const AP_BSKY_NOTIF_REASONS = ['mention', 'reply', 'quote', 'repost', 'like', 'follow'];

/** Seconds of Bluesky calls per account per notification poll / hide-set refresh (CLI cron). */
const AP_BSKY_NOTIF_POLL_BUDGET = 45;

/** events.action_taken for Bluesky follows (not AP followers table). */
const AP_BSKY_FOLLOW_ACTION = 'bsky_follow';

/**
 * Ensure bsky_crossposts map table exists (note_id ↔ at:// URI).
 * Prod www-data may lack DDL — ops can CREATE once; helpers degrade gracefully.
 */
function ap_bsky_crossposts_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
        if ($driver === 'pgsql') {
            $have = function_exists('ap_schema_has_table')
                ? ap_schema_has_table(ap_db(), 'bsky_crossposts')
                : (bool) ap_db()->query(
                    "SELECT EXISTS (
                        SELECT 1 FROM information_schema.tables
                        WHERE table_schema = current_schema() AND table_name = 'bsky_crossposts'
                     )"
                )->fetchColumn();
            if (!$have) {
                ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_crossposts (
    note_id TEXT PRIMARY KEY,
    bsky_uri TEXT NOT NULL,
    bsky_cid TEXT,
    owner_user_id BIGINT,
    created_at TEXT NOT NULL
)
SQL);
                try {
                    ap_db()->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_bsky_crossposts_uri ON bsky_crossposts (bsky_uri)');
                    if (function_exists('ap_schema_remember_index')) {
                        ap_schema_remember_index(ap_db(), 'idx_bsky_crossposts_uri');
                    }
                } catch (Throwable $e) {
                    // ignore
                }
                if (function_exists('ap_schema_remember_table')) {
                    ap_schema_remember_table(ap_db(), 'bsky_crossposts');
                }
            }
        } else {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_crossposts (
    note_id TEXT PRIMARY KEY,
    bsky_uri TEXT NOT NULL UNIQUE,
    bsky_cid TEXT,
    owner_user_id INTEGER,
    created_at TEXT NOT NULL
)
SQL);
        }
    } catch (Throwable $e) {
        // Table may already exist via ops.
    }
}

/**
 * Pending Bluesky mirror retries (DNS/auth blips, or reply waiting on parent mirror).
 * Prod www-data may lack DDL — ops CREATE once; helpers degrade gracefully.
 */
function ap_bsky_crosspost_retries_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
        if ($driver === 'pgsql') {
            $have = function_exists('ap_schema_has_table')
                ? ap_schema_has_table(ap_db(), 'bsky_crosspost_retries')
                : (bool) ap_db()->query(
                    "SELECT EXISTS (
                        SELECT 1 FROM information_schema.tables
                        WHERE table_schema = current_schema() AND table_name = 'bsky_crosspost_retries'
                     )"
                )->fetchColumn();
            if (!$have) {
                ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_crosspost_retries (
    id BIGSERIAL PRIMARY KEY,
    note_id TEXT NOT NULL UNIQUE,
    owner_user_id BIGINT NOT NULL,
    local_id BIGINT,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 8,
    next_attempt_at TEXT NOT NULL,
    claimed_at TEXT,
    last_error TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
                if (function_exists('ap_schema_remember_table')) {
                    ap_schema_remember_table(ap_db(), 'bsky_crosspost_retries');
                    ap_schema_remember_column(ap_db(), 'bsky_crosspost_retries', 'claimed_at', null);
                }
            }
            $claimedKnown = function_exists('ap_schema_has_column')
                && ap_schema_has_column(ap_db(), 'bsky_crosspost_retries', 'claimed_at');
            if (!$claimedKnown) {
                try {
                    ap_db()->exec('ALTER TABLE bsky_crosspost_retries ADD COLUMN IF NOT EXISTS claimed_at TEXT');
                    if (function_exists('ap_schema_remember_column')) {
                        ap_schema_remember_column(ap_db(), 'bsky_crosspost_retries', 'claimed_at', null);
                    }
                } catch (Throwable $e) {
                    // Existing schema or a restricted runtime; the worker will degrade safely.
                }
            }
            $dueKnown = function_exists('ap_schema_has_index')
                && ap_schema_has_index(ap_db(), 'idx_bsky_crosspost_retries_due');
            $leaseKnown = function_exists('ap_schema_has_index')
                && ap_schema_has_index(ap_db(), 'idx_bsky_crosspost_retries_lease');
            if (!$dueKnown || !$leaseKnown) {
                try {
                    if (!$dueKnown) {
                        ap_db()->exec(
                            'CREATE INDEX IF NOT EXISTS idx_bsky_crosspost_retries_due
                             ON bsky_crosspost_retries (status, next_attempt_at)'
                        );
                        if (function_exists('ap_schema_remember_index')) {
                            ap_schema_remember_index(ap_db(), 'idx_bsky_crosspost_retries_due');
                        }
                    }
                    if (!$leaseKnown) {
                        ap_db()->exec(
                            'CREATE INDEX IF NOT EXISTS idx_bsky_crosspost_retries_lease
                             ON bsky_crosspost_retries (status, claimed_at)'
                        );
                        if (function_exists('ap_schema_remember_index')) {
                            ap_schema_remember_index(ap_db(), 'idx_bsky_crosspost_retries_lease');
                        }
                    }
                } catch (Throwable $e) {
                    // Non-essential indexes may be installed by ops.
                }
            }
        } else {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_crosspost_retries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id TEXT NOT NULL UNIQUE,
    owner_user_id INTEGER NOT NULL,
    local_id INTEGER,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 8,
    next_attempt_at TEXT NOT NULL,
    claimed_at TEXT,
    last_error TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
            try {
                ap_db()->exec('ALTER TABLE bsky_crosspost_retries ADD COLUMN claimed_at TEXT');
            } catch (Throwable $e) {
                // Existing schema or a restricted runtime; the worker will degrade safely.
            }
            try {
                ap_db()->exec(
                    'CREATE INDEX IF NOT EXISTS idx_bsky_crosspost_retries_due
                     ON bsky_crosspost_retries (status, next_attempt_at)'
                );
                ap_db()->exec(
                    'CREATE INDEX IF NOT EXISTS idx_bsky_crosspost_retries_lease
                     ON bsky_crosspost_retries (status, claimed_at)'
                );
            } catch (Throwable $e) {
                // Non-essential indexes may be installed by ops.
            }
        }
    } catch (Throwable $e) {
        // Table may already exist via ops.
    }
}

/**
 * Whether a crosspost outcome should be retried in the background.
 */
function ap_bsky_crosspost_should_retry(?array $result): bool
{
    if (!is_array($result)) {
        return true;
    }
    if (!empty($result['ok']) && empty($result['skipped'])) {
        return false;
    }
    $err = trim((string) ($result['error'] ?? ''));
    if ($err === '') {
        return !empty($result['skipped']) ? false : true;
    }
    // Permanent / intentional skips — do not retry.
    $permanent = [
        'Visibility not cross-posted',
        'Bluesky not connected',
        'Nothing to cross-post',
        'No owner',
        'No Bluesky session',
        'Missing DID',
        'Reply parent is not a Bluesky post',
        // A genuinely Fediverse-only parent must remain Fediverse-only. Retrying
        // can otherwise mirror the reply later if an unrelated mapping appears.
        'Reply parent is Fediverse-only',
        // Quote posts follow the quoted post's source too; do not retry an
        // intentional Fediverse-only quote as a plain-text Bluesky post.
        'Quote target is Fediverse-only',
        'no_owner_session_mapping',
    ];
    foreach ($permanent as $p) {
        if (strcasecmp($err, $p) === 0) {
            return false;
        }
    }
    // Soft skip: parent may get mirrored later (or already did).
    if (stripos($err, 'Fediverse-only') !== false) {
        return true;
    }
    // Explicitly deferred (video / budget) — always backfill.
    if (!empty($result['deferred'])) {
        return true;
    }
    // Rate limits — queue until the window resets.
    if (ap_bsky_result_is_rate_limited($result)) {
        return true;
    }
    // Hard failures (timeouts, auth, DNS, createRecord errors).
    if (empty($result['ok']) || !empty($result['error'])) {
        return true;
    }
    return false;
}

/**
 * Backoff seconds by attempt number (1-indexed after increment).
 */
function ap_bsky_crosspost_retry_backoff_sec(int $attempt): int
{
    $table = [60, 120, 300, 600, 1200, 2400, 5400, 10800];
    $idx = max(0, min(count($table) - 1, $attempt - 1));
    $base = $table[$idx];
    // Spread independent workers over a bounded window so a provider outage
    // does not cause every queued post to retry at the same second.
    try {
        $jitter = random_int((int) floor($base * -0.20), (int) ceil($base * 0.20));
    } catch (Throwable $e) {
        $jitter = 0;
    }
    return max(1, $base + $jitter);
}

/**
 * Queue / refresh a retry for a note that failed to mirror.
 *
 * @return array{ok:bool,queued?:bool,error?:string}
 */
function ap_bsky_crosspost_retry_enqueue(
    string $noteId,
    int $ownerUserId,
    ?int $localId = null,
    ?string $lastError = null,
    int $delaySec = 60
): array {
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '' || !str_starts_with($noteId, 'https://') || $ownerUserId < 1) {
        return ['ok' => false, 'error' => 'Invalid retry enqueue'];
    }
    // Already mirrored — nothing to do.
    if (ap_bsky_crosspost_by_note_id($noteId) !== null) {
        return ['ok' => true, 'queued' => false];
    }
    ap_bsky_crosspost_retries_migrate();
    $now = gmdate('c');
    $next = gmdate('c', time() + max(15, $delaySec));
    $err = $lastError !== null ? mb_substr(trim($lastError), 0, 500) : null;
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_crosspost_retries
                (note_id, owner_user_id, local_id, attempts, max_attempts, next_attempt_at, last_error, status, created_at, updated_at)
             VALUES (?, ?, ?, 0, 8, ?, ?, \'pending\', ?, ?)
             ON CONFLICT (note_id) DO UPDATE SET
               owner_user_id = excluded.owner_user_id,
               local_id = COALESCE(excluded.local_id, bsky_crosspost_retries.local_id),
               last_error = COALESCE(excluded.last_error, bsky_crosspost_retries.last_error),
               status = CASE
                 WHEN bsky_crosspost_retries.status = \'done\' THEN \'done\'
                 ELSE \'pending\'
               END,
               next_attempt_at = CASE
                 WHEN bsky_crosspost_retries.status = \'done\' THEN bsky_crosspost_retries.next_attempt_at
                 WHEN bsky_crosspost_retries.next_attempt_at <= excluded.next_attempt_at
                   THEN bsky_crosspost_retries.next_attempt_at
                 ELSE excluded.next_attempt_at
               END,
               updated_at = excluded.updated_at'
        );
        $st->execute([$noteId, $ownerUserId, $localId, $next, $err, $now, $now]);
        return ['ok' => true, 'queued' => true];
    } catch (Throwable $e) {
        error_log('[ap-bsky] crosspost_retry_enqueue: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Mark a retry row done (or drop if already mirrored).
 */
function ap_bsky_crosspost_retry_mark_done(string $noteId): void
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return;
    }
    ap_bsky_crosspost_retries_migrate();
    try {
        $st = ap_db()->prepare(
            'UPDATE bsky_crosspost_retries
             SET status = \'done\', claimed_at = NULL, updated_at = ?, last_error = NULL
             WHERE note_id = ? OR note_id = ?'
        );
        $st->execute([gmdate('c'), $noteId, $noteId . '/']);
    } catch (Throwable $e) {
        // ignore
    }
}

/**
 * Reconstruct publish inputs and attempt one Bluesky mirror.
 *
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string,cid?:string,posts?:int}
 */
function ap_bsky_crosspost_retry_one(array $row): array
{
    $noteId = rtrim((string) ($row['note_id'] ?? ''), '/');
    $ownerUserId = (int) ($row['owner_user_id'] ?? 0);
    if ($noteId === '' || $ownerUserId < 1) {
        return ['ok' => false, 'error' => 'Invalid retry row'];
    }
    if (ap_bsky_crosspost_by_note_id($noteId) !== null) {
        ap_bsky_crosspost_retry_mark_done($noteId);
        return ['ok' => true, 'skipped' => true, 'error' => 'Already mirrored'];
    }

    $status = null;
    try {
        $st = ap_db()->prepare(
            'SELECT local_id, note_id, visibility, spoiler_text, content_text, in_reply_to_local_id
             FROM masto_statuses
             WHERE note_id = ? OR note_id = ?
             LIMIT 1'
        );
        $st->execute([$noteId, $noteId . '/']);
        $status = $st->fetch();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Status lookup failed: ' . $e->getMessage()];
    }
    if (!is_array($status)) {
        return ['ok' => false, 'skipped' => true, 'error' => 'Status missing'];
    }

    $localId = (int) ($status['local_id'] ?? 0);
    $mediaIds = [];
    if ($localId > 0 && function_exists('ap_media_by_local_ids')) {
        try {
            $m = ap_db()->prepare(
                'SELECT local_id FROM masto_media WHERE status_local_id = ? ORDER BY local_id ASC'
            );
            $m->execute([$localId]);
            foreach ($m->fetchAll() as $mr) {
                if (is_array($mr)) {
                    $mediaIds[] = (int) ($mr['local_id'] ?? 0);
                }
            }
            $mediaIds = array_values(array_filter($mediaIds, static fn($i) => $i > 0));
        } catch (Throwable $e) {
            $mediaIds = [];
        }
    }

    $inReplyTo = null;
    $replyLocal = (int) ($status['in_reply_to_local_id'] ?? 0);
    if ($replyLocal > 0) {
        try {
            $p = ap_db()->prepare('SELECT note_id FROM masto_statuses WHERE local_id = ? LIMIT 1');
            $p->execute([$replyLocal]);
            $parentNote = $p->fetchColumn();
            if (is_string($parentNote) && str_starts_with($parentNote, 'https://')) {
                $inReplyTo = $parentNote;
            }
        } catch (Throwable $e) {
            $inReplyTo = null;
        }
    }

    // Quote object from stored Note when present.
    $quoteObjectId = null;
    try {
        $ost = ap_db()->prepare(
            'SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1'
        );
        $ost->execute([$noteId, $noteId . '/']);
        $orow = $ost->fetch();
        if (is_array($orow)) {
            $create = json_decode((string) ($orow['raw_create_json'] ?? ''), true);
            $obj = is_array($create['object'] ?? null) ? $create['object'] : null;
            if (is_array($obj)) {
                $q = $obj['quote'] ?? null;
                if (is_string($q) && str_starts_with($q, 'https://')) {
                    $quoteObjectId = rtrim($q, '/');
                }
            }
        }
    } catch (Throwable $e) {
        $quoteObjectId = null;
    }

    $plain = trim((string) ($status['content_text'] ?? ''));
    if (in_array($plain, ['(media)', '(poll)', '(quote)'], true)) {
        $plain = '';
    }
    // Bluesky has no native polls — never mirror Question / masto_polls rows.
    if ($localId > 0 || $noteId !== '') {
        try {
            $pst = ap_db()->prepare(
                'SELECT 1 FROM masto_polls WHERE status_local_id = ? OR note_id = ? OR note_id = ? LIMIT 1'
            );
            $pst->execute([$localId, $noteId, $noteId . '/']);
            if ($pst->fetchColumn()) {
                return ['ok' => true, 'skipped' => true, 'error' => 'Polls are Fediverse-only'];
            }
        } catch (Throwable $e) {
            // continue
        }
    }

    $res = ap_bsky_crosspost_status(
        $ownerUserId,
        $plain,
        (string) ($status['visibility'] ?? 'public'),
        $mediaIds,
        (string) ($status['spoiler_text'] ?? ''),
        $inReplyTo,
        $quoteObjectId,
        $noteId
    );

    if (!empty($res['ok']) && empty($res['skipped']) && !empty($res['uri']) && is_string($res['uri'])) {
        if (function_exists('ap_note_attach_bsky_proxy')) {
            try {
                $ost = ap_db()->prepare(
                    'SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1'
                );
                $ost->execute([$noteId, $noteId . '/']);
                $orow = $ost->fetch();
                if (is_array($orow)) {
                    $create = json_decode((string) ($orow['raw_create_json'] ?? ''), true);
                    if (is_array($create) && is_array($create['object'] ?? null)) {
                        $create['object'] = ap_note_attach_bsky_proxy(
                            $create['object'],
                            (string) $res['uri'],
                            isset($res['cid']) ? (string) $res['cid'] : null
                        );
                        ap_db()->prepare(
                            'UPDATE outbox_notes SET raw_create_json = ? WHERE id = ? OR id = ?'
                        )->execute([
                            json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                            $noteId,
                            $noteId . '/',
                        ]);
                    }
                }
            } catch (Throwable $e) {
                error_log('[ap-bsky] retry stamp FEP: ' . $e->getMessage());
            }
        }
        ap_bsky_crosspost_retry_mark_done($noteId);
    }

    return $res;
}

/**
 * Process due Bluesky crosspost retries.
 *
 * @return array{claimed:int,ok:int,failed:int,skipped:int,dead:int}
 */
function ap_bsky_crosspost_retry_worker_run(int $limit = 5): array
{
    $stats = ['claimed' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'dead' => 0];
    ap_bsky_crosspost_retries_migrate();
    $limit = max(1, min(20, $limit));
    $pending = 0;
    try {
        $pending = (int) ap_db()->query("SELECT COUNT(*) FROM bsky_crosspost_retries WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable $e) {
        // Keep the safe caller-provided default when queue statistics fail.
    }
    if (function_exists('ap_worker_backpressure_limit')) {
        $limit = ap_worker_backpressure_limit('bsky-crosspost', $limit, $pending);
    }
    $now = gmdate('c');
    $rows = [];
    try {
        $staleAt = gmdate('c', time() - 600);
        ap_db()->prepare(
            "UPDATE bsky_crosspost_retries
             SET status = 'pending', claimed_at = NULL, next_attempt_at = ?,
                 last_error = 'Worker lease expired', updated_at = ?
             WHERE status = 'processing' AND claimed_at < ?"
        )->execute([$now, $now, $staleAt]);
        $st = ap_db()->prepare(
            "SELECT * FROM bsky_crosspost_retries
             WHERE status = 'pending' AND next_attempt_at <= ?
             ORDER BY next_attempt_at ASC
             LIMIT ?"
        );
        $st->execute([$now, $limit]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[ap-bsky] retry_worker list: ' . $e->getMessage());
        return $stats;
    }
    if (!is_array($rows) || $rows === []) {
        return $stats;
    }

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $noteId = rtrim((string) ($row['note_id'] ?? ''), '/');
        if ($noteId === '') {
            continue;
        }
        $claimedAt = gmdate('c');
        try {
            $claim = ap_db()->prepare(
                "UPDATE bsky_crosspost_retries
                 SET status = 'processing', claimed_at = ?, updated_at = ?
                 WHERE (note_id = ? OR note_id = ?) AND status = 'pending'"
            );
            $claim->execute([$claimedAt, $claimedAt, $noteId, $noteId . '/']);
            if ($claim->rowCount() !== 1) {
                continue;
            }
        } catch (Throwable $e) {
            continue;
        }
        $stats['claimed']++;
        $attempts = (int) ($row['attempts'] ?? 0) + 1;
        $maxAttempts = max(1, (int) ($row['max_attempts'] ?? 8));
        $res = ap_bsky_crosspost_retry_one($row);

        if (!empty($res['ok']) && empty($res['skipped'])) {
            $stats['ok']++;
            continue;
        }
        if (!empty($res['ok']) && !empty($res['skipped']) && !ap_bsky_crosspost_should_retry($res)) {
            // Permanent skip or already mirrored.
            ap_bsky_crosspost_retry_mark_done($noteId);
            $stats['skipped']++;
            continue;
        }

        $err = (string) ($res['error'] ?? 'retry failed');
        $ownerId = (int) ($row['owner_user_id'] ?? 0);

        // Rate limits: wait for the window reset and do NOT burn attempt budget.
        if (ap_bsky_result_is_rate_limited($res)) {
            $delay = ap_bsky_result_retry_after_sec($res, 300);
            $next = gmdate('c', time() + $delay);
            try {
                $u = ap_db()->prepare(
                    "UPDATE bsky_crosspost_retries
                     SET next_attempt_at = ?, last_error = ?, status = 'pending', claimed_at = NULL, updated_at = ?
                     WHERE note_id = ? OR note_id = ?"
                );
                $u->execute([
                    $next,
                    mb_substr('Rate limit exceeded; retry in ' . $delay . 's', 0, 500),
                    gmdate('c'),
                    $noteId,
                    $noteId . '/',
                ]);
            } catch (Throwable $e) {
                // ignore
            }
            if ($ownerId > 0) {
                ap_bsky_crosspost_retry_pause_owner(
                    $ownerId,
                    $delay,
                    'Rate limit exceeded; paused owner queue'
                );
            }
            $stats['failed']++;
            continue;
        }

        if ($attempts >= $maxAttempts || !ap_bsky_crosspost_should_retry($res)) {
            try {
                $u = ap_db()->prepare(
                    "UPDATE bsky_crosspost_retries
                     SET status = 'dead', attempts = ?, last_error = ?, claimed_at = NULL, updated_at = ?
                     WHERE note_id = ? OR note_id = ?"
                );
                $u->execute([$attempts, mb_substr($err, 0, 500), gmdate('c'), $noteId, $noteId . '/']);
            } catch (Throwable $e) {
                // ignore
            }
            $stats['dead']++;
            continue;
        }

        $next = gmdate('c', time() + ap_bsky_crosspost_retry_backoff_sec($attempts));
        try {
            $u = ap_db()->prepare(
                "UPDATE bsky_crosspost_retries
                 SET attempts = ?, next_attempt_at = ?, last_error = ?, status = 'pending', claimed_at = NULL, updated_at = ?
                 WHERE note_id = ? OR note_id = ?"
            );
            $u->execute([$attempts, $next, mb_substr($err, 0, 500), gmdate('c'), $noteId, $noteId . '/']);
        } catch (Throwable $e) {
            // ignore
        }
        $stats['failed']++;
    }

    return $stats;
}

/**
 * @return array{note_id:string,bsky_uri:string,bsky_cid:?string,owner_user_id:?int}|null
 */
function ap_bsky_crosspost_save(string $noteId, string $bskyUri, ?string $bskyCid = null, ?int $ownerUserId = null): ?array
{
    $noteId = rtrim(trim($noteId), '/');
    $bskyUri = trim($bskyUri);
    if ($noteId === '' || !str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    ap_bsky_crossposts_migrate();
    $cid = is_string($bskyCid) && $bskyCid !== '' ? $bskyCid : null;
    // Note.blueskyUri stores the *root* segment; bsky_crossposts should keep the *tip*
    // so later self-replies nest under the last chunk. Never clobber a tip with its root.
    $existing = ap_bsky_crosspost_by_note_id($noteId);
    if (is_array($existing)) {
        $prevUri = trim((string) ($existing['bsky_uri'] ?? ''));
        if ($prevUri !== '' && $prevUri !== $bskyUri && ap_bsky_uri_is_thread_root_of($bskyUri, $prevUri)) {
            if (($existing['bsky_cid'] === null || $existing['bsky_cid'] === '') && $cid !== null) {
                try {
                    $ust = ap_db()->prepare(
                        'UPDATE bsky_crossposts SET bsky_cid = COALESCE(bsky_cid, ?) WHERE note_id = ? OR note_id = ?'
                    );
                    $ust->execute([$cid, $noteId, $noteId . '/']);
                } catch (Throwable $e) {
                    // ignore
                }
            }
            return [
                'note_id' => $noteId,
                'bsky_uri' => $prevUri,
                'bsky_cid' => isset($existing['bsky_cid']) && $existing['bsky_cid'] !== ''
                    ? (string) $existing['bsky_cid']
                    : $cid,
                'owner_user_id' => $ownerUserId ?? (isset($existing['owner_user_id']) ? (int) $existing['owner_user_id'] : null),
            ];
        }
    }
    $now = gmdate('c');
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_crossposts (note_id, bsky_uri, bsky_cid, owner_user_id, created_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (note_id) DO UPDATE SET
               bsky_uri = excluded.bsky_uri,
               bsky_cid = COALESCE(excluded.bsky_cid, bsky_crossposts.bsky_cid),
               owner_user_id = COALESCE(excluded.owner_user_id, bsky_crossposts.owner_user_id)'
        );
        $st->execute([$noteId, $bskyUri, $cid, $ownerUserId, $now]);
        if ($existing === null) {
            ap_bsky_apply_post_policy($noteId, $bskyUri, $ownerUserId);
        }
        return [
            'note_id' => $noteId,
            'bsky_uri' => $bskyUri,
            'bsky_cid' => $cid,
            'owner_user_id' => $ownerUserId,
        ];
    } catch (Throwable $e) {
        error_log('[ap-bsky] crosspost_save: ' . $e->getMessage());
        return null;
    }
}

/**
 * A crossposted note with its own "who can reply / quote" choice
 * (api/ap-post-policy.php) gets the matching Bluesky threadgate and postgate,
 * written under the post's own record key as Bluesky requires. Best effort:
 * a failure leaves the Bluesky copy open and is logged.
 */
function ap_bsky_apply_post_policy(string $noteId, string $bskyUri, ?int $ownerUserId): void
{
    try {
        require_once __DIR__ . '/ap-post-policy.php';
        $policy = ap_post_policy_for_note($noteId);
        if ($policy === null || ($policy['reply'] === 'anyone' && $policy['quote'] === 'anyone')) {
            return;
        }
        if (!preg_match('#^at://(did:[^/]+)/app\.bsky\.feed\.post/([A-Za-z0-9._:~-]+)$#', $bskyUri, $m)) {
            return;
        }
        $owner = (int) ($ownerUserId ?? 0);
        if ($owner < 1 && function_exists('ap_db_owner_user_id_for_actor')) {
            $owner = ap_db_owner_user_id_for_actor((string) preg_replace('#/notes/.*$#', '', $noteId));
        }
        $session = $owner > 0 ? ap_bsky_session_row($owner) : null;
        if ($session === null || (string) ($session['did'] ?? '') !== $m[1]) {
            return;
        }
        $st = ap_db()->prepare('SELECT in_reply_to FROM outbox_notes WHERE id = ? LIMIT 1');
        $st->execute([$noteId]);
        $isReply = trim((string) ($st->fetchColumn() ?: '')) !== '';
        foreach (ap_post_policy_bsky_records($bskyUri, $policy, $isReply) as $rec) {
            $res = ap_bsky_account_xrpc($owner, 'com.atproto.repo.putRecord', 'POST', null, [
                'repo' => $m[1],
                'collection' => $rec['collection'],
                'rkey' => $m[2],
                'record' => $rec['record'],
            ]);
            if (empty($res['ok'])) {
                error_log('[ap-bsky] ' . $rec['collection'] . ' failed: ' . (string) ($res['error'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post policy gates: ' . $e->getMessage());
    }
}

/**
 * True when $maybeRoot is the thread root (or ancestor) of $tipUri.
 */
function ap_bsky_uri_is_thread_root_of(string $maybeRoot, string $tipUri): bool
{
    $maybeRoot = trim($maybeRoot);
    $tipUri = trim($tipUri);
    if ($maybeRoot === '' || $tipUri === '' || $maybeRoot === $tipUri) {
        return false;
    }
    if (!str_starts_with($maybeRoot, 'at://') || !str_starts_with($tipUri, 'at://')) {
        return false;
    }
    try {
        $st = ap_db()->prepare(
            'SELECT reply_parent, reply_root FROM bsky_posts WHERE bsky_uri = ? LIMIT 1'
        );
        $st->execute([$tipUri]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $parent = trim((string) ($row['reply_parent'] ?? ''));
        $root = trim((string) ($row['reply_root'] ?? ''));
        return $root === $maybeRoot || $parent === $maybeRoot;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * True when $noteId is a local VAAK outbox note URL.
 */
function ap_bsky_is_local_note_id(string $noteId): bool
{
    $noteId = rtrim(trim($noteId), '/');
    return $noteId !== ''
        && str_starts_with($noteId, 'https://mkultra.monster/users/')
        && str_contains($noteId, '/notes/');
}

/**
 * True while a local reply parent is still on its way to Bluesky: its publish
 * delivery or mirror retry has not finished. Replies run before top-level
 * posts in the delivery queue, so a reply posted right after its parent can
 * reach the crosspost step first.
 */
function ap_bsky_local_parent_mirror_pending(string $parentNoteId): bool
{
    $parentNoteId = rtrim(trim($parentNoteId), '/');
    if (!ap_bsky_is_local_note_id($parentNoteId)) {
        return false;
    }
    $ids = [$parentNoteId, $parentNoteId . '/'];
    foreach ([
        "SELECT 1 FROM ap_publish_delivery_queue WHERE note_id IN (?, ?) AND status IN ('pending', 'processing') LIMIT 1",
        "SELECT 1 FROM bsky_crosspost_retries WHERE note_id IN (?, ?) AND status IN ('pending', 'processing') LIMIT 1",
    ] as $sql) {
        try {
            $st = ap_db()->prepare($sql);
            $st->execute($ids);
            if ($st->fetchColumn()) {
                return true;
            }
        } catch (Throwable $e) {
            // Table missing on this install; check the next source.
        }
    }
    return false;
}

/**
 * Cache/DB-only: local VAAK note id if this Bluesky URI is (part of) a
 * VAAK→Bluesky mirror thread — including long-post split tails whose root or
 * tip is mapped but the segment itself has no fediverseId.
 */
function ap_bsky_vaak_mirror_note_id_for_uri(string $bskyUri): ?string
{
    $bskyUri = trim($bskyUri);
    if (!str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    static $memo = [];
    if (array_key_exists($bskyUri, $memo)) {
        return $memo[$bskyUri];
    }
    $flags = ap_bsky_mirror_segment_flags([$bskyUri]);
    if (!empty($flags[$bskyUri]['mirror']) && !empty($flags[$bskyUri]['note_id'])) {
        return $memo[$bskyUri] = (string) $flags[$bskyUri]['note_id'];
    }
    return $memo[$bskyUri] = null;
}

/**
 * Strict variant for dedupe: the URI's own crosspost/link row, or a mirror
 * segment authored by a VAAK-linked Bluesky account. The root-based fallback
 * above alone would also match other people's replies inside a mirrored
 * thread, which must never be hidden as duplicates.
 */
function ap_bsky_own_mirror_note_id_for_uri(string $bskyUri): ?string
{
    $bskyUri = trim($bskyUri);
    if (!preg_match('~^at://(did:[^/]+)/app\.bsky\.feed\.post/[^/]+$~', $bskyUri, $m)) {
        return null;
    }
    try {
        $st = ap_db()->prepare('SELECT note_id FROM bsky_crossposts WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$bskyUri]);
        $note = rtrim((string) ($st->fetchColumn() ?: ''), '/');
        if (ap_bsky_is_local_note_id($note)) {
            return $note;
        }
        $st = ap_db()->prepare('SELECT 1 FROM bsky_sessions WHERE did = ? LIMIT 1');
        $st->execute([$m[1]]);
        if (!$st->fetchColumn()) {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    return ap_bsky_vaak_mirror_note_id_for_uri($bskyUri);
}

/**
 * Batch classify Bluesky URIs as VAAK mirror-thread segments (root or split
 * tail). One or two SQL round-trips; never calls XRPC.
 *
 * @param list<string> $uris
 * @return array<string,array{mirror:bool,note_id:?string}>
 */
function ap_bsky_mirror_segment_flags(array $uris): array
{
    $out = [];
    $clean = [];
    foreach ($uris as $uri) {
        $uri = trim((string) $uri);
        if ($uri === '' || !str_starts_with($uri, 'at://')) {
            continue;
        }
        if (!isset($out[$uri])) {
            $out[$uri] = ['mirror' => false, 'note_id' => null];
            $clean[] = $uri;
        }
    }
    if ($clean === []) {
        return $out;
    }

    $rootByUri = [];
    foreach ($clean as $uri) {
        $rootByUri[$uri] = $uri;
    }
    try {
        $ph = implode(',', array_fill(0, count($clean), '?'));
        $st = ap_db()->prepare(
            "SELECT bsky_uri, reply_root FROM bsky_posts WHERE bsky_uri IN ($ph)"
        );
        $st->execute($clean);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uri = trim((string) ($row['bsky_uri'] ?? ''));
            $root = trim((string) ($row['reply_root'] ?? ''));
            if ($uri !== '' && $root !== '' && str_starts_with($root, 'at://')) {
                $rootByUri[$uri] = $root;
            }
        }
    } catch (Throwable $e) {
        // Fall through with root=self.
    }

    $candidates = array_values(array_unique(array_merge($clean, array_values($rootByUri))));
    /** @var array<string,string> $uriToNote */
    $uriToNote = [];

    // Direct crosspost map (may store tip, not root).
    try {
        $ph = implode(',', array_fill(0, count($candidates), '?'));
        $st = ap_db()->prepare(
            "SELECT bsky_uri, note_id FROM bsky_crossposts WHERE bsky_uri IN ($ph)"
        );
        $st->execute($candidates);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uri = trim((string) ($row['bsky_uri'] ?? ''));
            $note = rtrim(trim((string) ($row['note_id'] ?? '')), '/');
            if ($uri !== '' && ap_bsky_is_local_note_id($note)) {
                $uriToNote[$uri] = $note;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    // post_links.fediverse_id (root segment usually has this).
    try {
        $ph = implode(',', array_fill(0, count($candidates), '?'));
        $st = ap_db()->prepare(
            "SELECT bsky_uri, fediverse_id, ap_object_id FROM bsky_post_links WHERE bsky_uri IN ($ph)"
        );
        $st->execute($candidates);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uri = trim((string) ($row['bsky_uri'] ?? ''));
            $note = rtrim(trim((string) ($row['fediverse_id'] ?? $row['ap_object_id'] ?? '')), '/');
            if ($uri !== '' && ap_bsky_is_local_note_id($note) && !isset($uriToNote[$uri])) {
                $uriToNote[$uri] = $note;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    // Tip-stored maps: any crosspost whose cached post shares a candidate root.
    $roots = array_values(array_unique(array_values($rootByUri)));
    if ($roots !== []) {
        try {
            $ph = implode(',', array_fill(0, count($roots), '?'));
            $st = ap_db()->prepare(
                "SELECT p.bsky_uri, p.reply_root, c.note_id
                 FROM bsky_crossposts c
                 INNER JOIN bsky_posts p ON p.bsky_uri = c.bsky_uri
                 WHERE p.reply_root IN ($ph) OR p.bsky_uri IN ($ph)"
            );
            $st->execute(array_merge($roots, $roots));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $note = rtrim(trim((string) ($row['note_id'] ?? '')), '/');
                if (!ap_bsky_is_local_note_id($note)) {
                    continue;
                }
                $tip = trim((string) ($row['bsky_uri'] ?? ''));
                $tipRoot = trim((string) ($row['reply_root'] ?? ''));
                if ($tip !== '') {
                    $uriToNote[$tip] = $note;
                }
                if ($tipRoot !== '' && str_starts_with($tipRoot, 'at://')) {
                    $uriToNote[$tipRoot] = $note;
                }
            }
        } catch (Throwable $e) {
            // ignore
        }

        // Same for post_links on any segment under these roots.
        try {
            $ph = implode(',', array_fill(0, count($roots), '?'));
            $st = ap_db()->prepare(
                "SELECT p.bsky_uri, p.reply_root, COALESCE(NULLIF(l.fediverse_id, ''), l.ap_object_id) AS note_id
                 FROM bsky_posts p
                 INNER JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
                 WHERE (p.reply_root IN ($ph) OR p.bsky_uri IN ($ph))
                   AND (
                     l.fediverse_id LIKE 'https://mkultra.monster/users/%/notes/%'
                     OR l.ap_object_id LIKE 'https://mkultra.monster/users/%/notes/%'
                   )"
            );
            $st->execute(array_merge($roots, $roots));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $note = rtrim(trim((string) ($row['note_id'] ?? '')), '/');
                if (!ap_bsky_is_local_note_id($note)) {
                    continue;
                }
                $seg = trim((string) ($row['bsky_uri'] ?? ''));
                $segRoot = trim((string) ($row['reply_root'] ?? ''));
                if ($seg !== '') {
                    $uriToNote[$seg] = $note;
                }
                if ($segRoot !== '' && str_starts_with($segRoot, 'at://')) {
                    $uriToNote[$segRoot] = $note;
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    foreach ($clean as $uri) {
        $root = $rootByUri[$uri] ?? $uri;
        $note = $uriToNote[$uri] ?? $uriToNote[$root] ?? null;
        if (is_string($note) && ap_bsky_is_local_note_id($note)) {
            $out[$uri] = ['mirror' => true, 'note_id' => $note];
        }
    }
    return $out;
}

/**
 * @return array{note_id:string,bsky_uri:string,bsky_cid:?string,owner_user_id:?int}|null
 */
function ap_bsky_crosspost_by_note_id(string $noteId): ?array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return null;
    }
    ap_bsky_crossposts_migrate();
    try {
        $st = ap_db()->prepare('SELECT * FROM bsky_crossposts WHERE note_id = ? OR note_id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @return array{note_id:string,bsky_uri:string,bsky_cid:?string,owner_user_id:?int}|null
 */
/**
 * @param bool $allowOutboxScan Unindexed LIKE over outbox_notes (~100ms+ each).
 *        Keep false on list/render paths (Bookmarks folder tabs, card chrome).
 */
function ap_bsky_crosspost_by_uri(string $bskyUri, bool $allowOutboxScan = false): ?array
{
    $bskyUri = trim($bskyUri);
    // Accept bsky.app HTTPS and normalize to at:// when possible via map table scan of https… no —
    // callers should normalize first. Also accept our stored at://.
    if (str_starts_with($bskyUri, 'https://bsky.app/')) {
        $resolved = ap_bsky_at_uri_from_https($bskyUri);
        if ($resolved !== null) {
            $bskyUri = $resolved;
        }
    }
    if (!str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    static $memo = [];
    $memoKey = $bskyUri . ':' . ($allowOutboxScan ? '1' : '0');
    if (array_key_exists($memoKey, $memo)) {
        return $memo[$memoKey];
    }
    ap_bsky_crossposts_migrate();
    try {
        $st = ap_db()->prepare('SELECT * FROM bsky_crossposts WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$bskyUri]);
        $row = $st->fetch();
        if (is_array($row)) {
            return $memo[$memoKey] = $row;
        }
    } catch (Throwable $e) {
        // fall through
    }
    if (!$allowOutboxScan) {
        return $memo[$memoKey] = null;
    }
    // Fallback: scan recent outbox raw JSON (unindexed — last resort / repair only).
    try {
        $st = ap_db()->prepare(
            "SELECT id, raw_create_json FROM outbox_notes
             WHERE raw_create_json LIKE ?
             ORDER BY published DESC
             LIMIT 5"
        );
        $st->execute(['%' . $bskyUri . '%']);
        while ($row = $st->fetch()) {
            $raw = (string) ($row['raw_create_json'] ?? '');
            $j = json_decode($raw, true);
            $obj = is_array($j) ? ($j['object'] ?? $j) : null;
            if (!is_array($obj)) {
                continue;
            }
            $uri = (string) ($obj['blueskyUri'] ?? '');
            if ($uri === $bskyUri) {
                $cid = isset($obj['blueskyCid']) ? (string) $obj['blueskyCid'] : null;
                ap_bsky_crosspost_save((string) $row['id'], $uri, $cid);
                return $memo[$memoKey] = [
                    'note_id' => (string) $row['id'],
                    'bsky_uri' => $uri,
                    'bsky_cid' => $cid,
                    'owner_user_id' => null,
                ];
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $memo[$memoKey] = null;
}

/**
 * Cache-only https://bsky.app/profile/{actor}/post/{rkey} → AT-URI for paint
 * paths: DID in the URL, else the indexed bsky_posts rkey lookup. Never scans
 * bsky_crossposts and never resolves a handle over the network.
 */
function ap_bsky_cached_at_uri_for_web_url(string $url): ?string
{
    if (str_starts_with($url, 'at://')) {
        return $url;
    }
    if (!preg_match('~^https://bsky\.app/profile/([^/]+)/post/([^/?#]+)~i', trim($url), $m)) {
        return null;
    }
    $actor = rawurldecode($m[1]);
    $rkey = rawurldecode($m[2]);
    if (str_starts_with($actor, 'did:')) {
        return 'at://' . $actor . '/app.bsky.feed.post/' . $rkey;
    }
    try {
        $pg = ap_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $st = ap_db()->prepare($pg
            ? "SELECT bsky_uri FROM bsky_posts
               WHERE split_part(bsky_uri, '/app.bsky.feed.post/', 2) = ? AND lower(author_handle) = lower(?) LIMIT 1"
            : 'SELECT bsky_uri FROM bsky_posts WHERE bsky_uri LIKE ? AND lower(author_handle) = lower(?) LIMIT 1');
        $st->execute([$pg ? $rkey : ('%/app.bsky.feed.post/' . $rkey), $actor]);
        $uri = $st->fetchColumn();
        return is_string($uri) && str_starts_with($uri, 'at://') ? $uri : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Convert https://bsky.app/profile/{actor}/post/{rkey} → at://did…/app.bsky.feed.post/{rkey}.
 * Resolves handles via identity.resolveHandle when needed.
 */
function ap_bsky_at_uri_from_https(string $url, int $ownerUserId = 0): ?string
{
    $url = trim($url);
    if (!preg_match('~^https://bsky\.app/profile/([^/]+)/post/([^/?#]+)~i', $url, $m)) {
        return null;
    }
    $actor = rawurldecode($m[1]);
    $rkey = rawurldecode($m[2]);
    if (str_starts_with($actor, 'did:')) {
        return 'at://' . $actor . '/app.bsky.feed.post/' . $rkey;
    }
    // Handle → look up our crossposts by rkey first (cheap, no network).
    ap_bsky_crossposts_migrate();
    try {
        $st = ap_db()->prepare('SELECT * FROM bsky_crossposts WHERE bsky_uri LIKE ? LIMIT 1');
        $st->execute(['%/app.bsky.feed.post/' . $rkey]);
        $row = $st->fetch();
        if (is_array($row) && !empty($row['bsky_uri'])) {
            return (string) $row['bsky_uri'];
        }
    } catch (Throwable $e) {
        // ignore
    }
    // Quote objects frequently retain the bsky.app web permalink even when
    // the post exists only in the shared bsky_posts cache. Resolve by handle
    // and rkey before attempting identity resolution or a network fetch.
    try {
        if (ap_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // Same expression as idx_bsky_posts_post_rkey. One lookup for this
            // permalink; Home batches many rkeys with = ANY($1).
            $st = ap_db()->prepare(
                "SELECT bsky_uri, COALESCE(author_handle, '')
                 FROM bsky_posts
                 WHERE split_part(bsky_uri, '/app.bsky.feed.post/', 2) = ?"
            );
            $st->execute([$rkey]);
            $fallback = null;
            foreach ($st->fetchAll() ?: [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $cachedUri = (string) ($row['bsky_uri'] ?? '');
                if (!str_starts_with($cachedUri, 'at://')) {
                    continue;
                }
                $handle = (string) ($row['author_handle'] ?? '');
                if ($handle !== '' && strcasecmp($handle, $actor) === 0) {
                    return $cachedUri;
                }
                if ($fallback === null) {
                    $fallback = $cachedUri;
                }
            }
            if (is_string($fallback)) {
                return $fallback;
            }
        } else {
            $st = ap_db()->prepare(
                'SELECT bsky_uri FROM bsky_posts
                 WHERE bsky_uri LIKE ? AND lower(author_handle) = lower(?)
                 LIMIT 1'
            );
            $st->execute(['%/' . $rkey, $actor]);
            $cachedUri = $st->fetchColumn();
            if (is_string($cachedUri) && str_starts_with($cachedUri, 'at://')) {
                return $cachedUri;
            }
            $st = ap_db()->prepare('SELECT bsky_uri FROM bsky_posts WHERE bsky_uri LIKE ? LIMIT 1');
            $st->execute(['%/' . $rkey]);
            $cachedUri = $st->fetchColumn();
            if (is_string($cachedUri) && str_starts_with($cachedUri, 'at://')) {
                return $cachedUri;
            }
        }
    } catch (Throwable $e) {
        // ignore cache lookup failures; identity resolution remains the fallback
    }
    // Resolve handle → DID (uses existing ap_bsky_resolve_handle_did later in this file).
    $did = ap_bsky_resolve_handle_did($actor, $ownerUserId);
    if ($did !== null && str_starts_with($did, 'did:')) {
        return 'at://' . $did . '/app.bsky.feed.post/' . $rkey;
    }
    return null;
}

/**
 * Find the local VAAK note id for a Bluesky post AT-URI (map table or record.fediverseId).
 */
function ap_bsky_local_note_id_for_at_uri(string $atUri, int $ownerUserId = 0, bool $allowFetch = true): ?string
{
    $atUri = trim($atUri);
    if (!str_starts_with($atUri, 'at://')) {
        if (str_starts_with($atUri, 'https://bsky.app/')) {
            $converted = ap_bsky_at_uri_from_https($atUri);
            if ($converted === null) {
                return null;
            }
            $atUri = $converted;
        } else {
            return null;
        }
    }
    static $memo = [];
    $memoKey = $atUri . '|' . (int) $ownerUserId . '|' . ($allowFetch ? '1' : '0');
    if (array_key_exists($memoKey, $memo)) {
        return $memo[$memoKey];
    }
    // Indexed maps only on the hot path. Outbox LIKE scans and PDS getRecord
    // belong to explicit repair/fetch callers — never Bookmarks list paint.
    $map = ap_bsky_crosspost_by_uri($atUri, false);
    if (is_array($map) && !empty($map['note_id'])) {
        return $memo[$memoKey] = (string) $map['note_id'];
    }
    $link = function_exists('ap_bsky_post_link_by_uri') ? ap_bsky_post_link_by_uri($atUri) : null;
    if (is_array($link)) {
        $fedi = rtrim((string) ($link['fediverse_id'] ?? $link['ap_object_id'] ?? ''), '/');
        if ($fedi !== '' && str_contains($fedi, '/notes/')) {
            return $memo[$memoKey] = $fedi;
        }
    }
    if (!$allowFetch) {
        return $memo[$memoKey] = null;
    }
    // Read fediverseId from the Bluesky record (Wafrn-compatible dual-publish marker).
    if ($ownerUserId < 1) {
        // Try default owner from sessions
        try {
            $ownerUserId = (int) (ap_db()->query('SELECT owner_user_id FROM bsky_sessions LIMIT 1')->fetchColumn() ?: 0);
        } catch (Throwable $e) {
            $ownerUserId = 0;
        }
    }
    if ($ownerUserId < 1 || !preg_match('~^at://([^/]+)/(app\.bsky\.feed\.post)/([^/]+)$~', $atUri, $m)) {
        return $memo[$memoKey] = null;
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return $memo[$memoKey] = null;
    }
    $row = ap_bsky_session_row($ownerUserId);
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $got = null;
    foreach (ap_bsky_feed_hosts($pds) as $host) {
        $got = ap_bsky_xrpc($host, 'com.atproto.repo.getRecord', 'GET', [
            'repo' => $m[1],
            'collection' => $m[2],
            'rkey' => $m[3],
        ], null, (string) $tok['access'], 12);
        if (!empty($got['ok'])) {
            break;
        }
    }
    if (empty($got['ok'])) {
        return $memo[$memoKey] = null;
    }
    $value = is_array($got['json']['value'] ?? null) ? $got['json']['value'] : [];
    $fedi = trim((string) ($value['fediverseId'] ?? ''));
    $cid = (string) ($got['json']['cid'] ?? '');
    if ($fedi !== '' && str_starts_with($fedi, 'https://mkultra.monster/users/')) {
        ap_bsky_crosspost_save($fedi, $atUri, $cid !== '' ? $cid : null, $ownerUserId);
        return $memo[$memoKey] = $fedi;
    }
    return $memo[$memoKey] = null;
}

/**
 * Cache-only Bluesky bookmarks for a set of AT/https object refs (folder tabs).
 *
 * @param list<string> $objectIds
 * @return array{ok:bool,bookmarks:list<array<string,mixed>>}
 */
function ap_bsky_get_bookmarks_for_uris(int $ownerUserId, array $objectIds, int $limit = 80): array
{
    if ($ownerUserId < 1 || !ap_bsky_bookmark_cache_migrate()) {
        return ['ok' => true, 'bookmarks' => []];
    }
    $want = [];
    foreach ($objectIds as $oid) {
        $oid = trim((string) $oid);
        if ($oid === '') {
            continue;
        }
        if (str_starts_with($oid, 'at://')) {
            $want[$oid] = true;
            continue;
        }
        if (str_starts_with($oid, 'https://bsky.app/') && function_exists('ap_bsky_at_uri_from_any_url')) {
            $at = ap_bsky_at_uri_from_any_url($oid);
            if (is_string($at) && str_starts_with($at, 'at://')) {
                $want[$at] = true;
            }
        }
    }
    if ($want === []) {
        return ['ok' => true, 'bookmarks' => []];
    }
    $limit = max(1, min(200, $limit));
    $uris = array_keys($want);
    $out = [];
    try {
        foreach (array_chunk($uris, 100) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = ap_db()->prepare(
                "SELECT post_json, bookmarked_at, bookmark_uri FROM bsky_bookmark_cache
                 WHERE owner_user_id = ? AND bookmark_uri IN ($ph)
                 ORDER BY bookmarked_at DESC, bookmark_uri DESC"
            );
            $st->execute(array_merge([$ownerUserId], $chunk));
            foreach ($st->fetchAll() ?: [] as $row) {
                $item = json_decode((string) ($row['post_json'] ?? ''), true);
                if (!is_array($item) || !is_array($item['post'] ?? null)) {
                    continue;
                }
                $item['post']['viewer'] = is_array($item['post']['viewer'] ?? null) ? $item['post']['viewer'] : [];
                $item['post']['viewer']['bookmarked'] = true;
                if ((string) ($item['post']['uri'] ?? '') === (string) ($row['bookmark_uri'] ?? '')) {
                    ap_bsky_bookmark_owner_state_set((string) $row['bookmark_uri'], $ownerUserId, true);
                }
                $item['_vaak_bookmarked_at'] = (string) ($row['bookmarked_at'] ?? '');
                $out[] = $item;
                if (count($out) >= $limit) {
                    return ['ok' => true, 'bookmarks' => $out];
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] bookmarks_for_uris failed');
        return ['ok' => true, 'bookmarks' => []];
    }
    return ['ok' => true, 'bookmarks' => $out];
}

/**
 * Resolve a strongRef {uri,cid} for a local note URL, bsky.app URL, or at:// URI.
 *
 * @return array{uri:string,cid:string}|null
 */
function ap_bsky_resolve_strong_ref(string $ref, int $ownerUserId = 0, ?string &$failure = null): ?array
{
    // null: $ref has no Bluesky identity. 'cid_unavailable': it maps to an
    // at:// post whose CID could not be read right now (retry later).
    // 'not_found': the author's PDS says that post does not exist.
    $failure = null;
    $ref = rtrim(trim($ref), '/');
    if ($ref === '') {
        return null;
    }
    $uri = null;
    $cid = null;
    if (str_starts_with($ref, 'at://')) {
        $uri = $ref;
        $map = ap_bsky_crosspost_by_uri($uri);
        if (is_array($map) && !empty($map['bsky_cid'])) {
            $cid = (string) $map['bsky_cid'];
        }
    } elseif (str_starts_with($ref, 'https://bsky.app/')) {
        $uri = ap_bsky_at_uri_from_https($ref, $ownerUserId);
        if ($uri !== null) {
            $map = ap_bsky_crosspost_by_uri($uri);
            if (is_array($map) && !empty($map['bsky_cid'])) {
                $cid = (string) $map['bsky_cid'];
            }
        }
    } elseif (str_starts_with($ref, 'https://mkultra.monster/users/')) {
        $map = ap_bsky_crosspost_by_note_id($ref);
        if (is_array($map)) {
            $uri = (string) $map['bsky_uri'];
            $cid = isset($map['bsky_cid']) ? (string) $map['bsky_cid'] : null;
        } else {
            // Pull from outbox raw JSON
            try {
                $st = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
                $st->execute([$ref, $ref . '/']);
                $raw = (string) ($st->fetchColumn() ?: '');
                $j = json_decode($raw, true);
                $obj = is_array($j) ? ($j['object'] ?? $j) : null;
                if (is_array($obj) && !empty($obj['blueskyUri'])) {
                    $uri = (string) $obj['blueskyUri'];
                    $cid = isset($obj['blueskyCid']) ? (string) $obj['blueskyCid'] : null;
                    ap_bsky_crosspost_save($ref, $uri, $cid, $ownerUserId > 0 ? $ownerUserId : null);
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
    } elseif (str_starts_with($ref, 'https://')) {
        // Dual-publish remotes (Wafrn / Bridgy / etc.): fediverse Note URL → AT URI map
        if (function_exists('ap_bsky_post_link_by_fedi')) {
            $link = ap_bsky_post_link_by_fedi($ref);
            if (is_array($link) && !empty($link['bsky_uri'])) {
                $uri = (string) $link['bsky_uri'];
                $cid = isset($link['bsky_cid']) ? (string) $link['bsky_cid'] : null;
            }
        }
    }
    if ($uri === null || !str_starts_with($uri, 'at://')) {
        return null;
    }
    if ($cid !== null && $cid !== '') {
        return ['uri' => $uri, 'cid' => $cid];
    }
    $notFound = false;
    $cid = ap_bsky_cid_for_uri($uri, $ownerUserId, $notFound);
    if ($cid === null || $cid === '') {
        $failure = $notFound ? 'not_found' : 'cid_unavailable';
        return null;
    }
    return ['uri' => $uri, 'cid' => $cid];
}

// ---------------------------------------------------------------------------
// AppView-independent identity + record reads.
//
// A Bluesky AppView takedown or label hides an account's profile and posts at
// api.bsky.app / public.api.bsky.app, but the account's PDS keeps serving its
// repo and keeps accepting writes. Everything VAAK needs in order to *post*
// (strongRef CIDs, reply roots, handle -> DID, "was this deleted?") can be read
// from the DID document and the repo's own PDS, so these helpers never ask the
// AppView. Callers try them first for VAAK's own accounts and fall back to
// them when the AppView fails or omits a record.
// ---------------------------------------------------------------------------

/** Unauthenticated HTTPS GET for identity documents (guarded, size-capped). */
function ap_bsky_identity_http_get(string $url, int $timeoutSec = 4): array
{
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'status' => 0, 'error' => 'Bluesky budget exceeded'];
    }
    $timeoutSec = ap_bsky_effective_timeout($timeoutSec);
    if ($timeoutSec < 1 || !str_starts_with($url, 'https://')) {
        return ['ok' => false, 'status' => 0, 'error' => 'Invalid identity URL'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'curl_init failed'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => min(AP_BSKY_CONNECT_TIMEOUT, $timeoutSec),
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_MAXFILESIZE => 65536,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json, text/plain',
            'User-Agent: ' . vaak_user_agent('Bluesky'),
        ],
    ]);
    $body = ap_net_curl_exec($ch, $url, 2, true);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || strlen($body) > 65536) {
        return ['ok' => false, 'status' => $status, 'error' => 'Identity fetch failed'];
    }
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body];
}

/** did:plc / did:web (bare domain) only. */
function ap_bsky_did_is_resolvable(string $did): bool
{
    return (bool) preg_match('/^did:plc:[a-z2-7]{24}$/', $did)
        || (bool) preg_match('/^did:web:[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', $did);
}

/**
 * The parts of a DID document VAAK uses: the atproto PDS endpoint and the
 * at:// handles in alsoKnownAs. PLC directory for did:plc, /.well-known/did.json
 * for did:web. Cached (6 h hit, 5 min miss) in Redis and per request.
 *
 * @return array{pds:string,handles:list<string>}|null
 */
function ap_bsky_did_document(string $did, int $timeoutSec = 4): ?array
{
    static $memo = [];
    $did = trim($did);
    if (!ap_bsky_did_is_resolvable($did)) {
        return null;
    }
    if (array_key_exists($did, $memo)) {
        return $memo[$did];
    }
    $key = 'vaak:bsky:diddoc:v1:' . $did;
    if (function_exists('ap_redis_json_get')) {
        $hit = ap_redis_json_get($key);
        if (is_array($hit)) {
            $doc = ($hit['pds'] ?? '') !== ''
                ? ['pds' => (string) $hit['pds'], 'handles' => array_values(array_map('strval', (array) ($hit['handles'] ?? [])))]
                : null;
            return $memo[$did] = $doc;
        }
    }
    $url = str_starts_with($did, 'did:plc:')
        ? 'https://plc.directory/' . $did
        : 'https://' . strtolower(substr($did, 8)) . '/.well-known/did.json';
    $got = ap_bsky_identity_http_get($url, $timeoutSec);
    $json = !empty($got['ok']) ? json_decode((string) ($got['body'] ?? ''), true) : null;
    $doc = is_array($json) ? ap_bsky_parse_did_document($did, $json) : null;
    // Only remember a miss the server actually answered (404, bad doc); a
    // network blip should not pin "no PDS" for five minutes.
    if (function_exists('ap_redis_json_set') && ($doc !== null || (int) ($got['status'] ?? 0) > 0)) {
        ap_redis_json_set($key, $doc ?? ['pds' => ''], $doc !== null ? 21600 : 300);
    }
    return $memo[$did] = $doc;
}

/**
 * @param array<string,mixed> $json
 * @return array{pds:string,handles:list<string>}|null
 */
function ap_bsky_parse_did_document(string $did, array $json): ?array
{
    if ((string) ($json['id'] ?? '') !== $did) {
        return null;
    }
    $pds = '';
    foreach ((array) ($json['service'] ?? []) as $svc) {
        if (!is_array($svc)) {
            continue;
        }
        $id = (string) ($svc['id'] ?? '');
        if (($id === '#atproto_pds' || $id === $did . '#atproto_pds')
            && (string) ($svc['type'] ?? '') === 'AtprotoPersonalDataServer'
            && is_string($svc['serviceEndpoint'] ?? null)) {
            $pds = rtrim((string) $svc['serviceEndpoint'], '/');
            break;
        }
    }
    if (!preg_match('~^https://[a-z0-9.-]+(:\d+)?$~i', $pds)) {
        return null;
    }
    $handles = [];
    foreach ((array) ($json['alsoKnownAs'] ?? []) as $aka) {
        if (is_string($aka) && str_starts_with($aka, 'at://')) {
            $handles[] = strtolower(substr($aka, 5));
        }
    }
    return ['pds' => $pds, 'handles' => $handles];
}

/** PDS base URL for a DID, from its DID document. Null when unknown. */
function ap_bsky_did_pds_endpoint(string $did, int $timeoutSec = 4): ?string
{
    $doc = ap_bsky_did_document($did, $timeoutSec);
    return is_array($doc) && $doc['pds'] !== '' ? $doc['pds'] : null;
}

/**
 * Read one record straight from the repo's own PDS (unauthenticated; repo
 * reads are public). `not_found` is true only when that PDS explicitly says
 * RecordNotFound, which is the one answer that may be treated as "deleted".
 *
 * @return array{ok:bool,not_found?:bool,cid?:string,value?:array,error?:string,status?:int}
 */
function ap_bsky_get_record_direct(string $atUri, int $timeoutSec = 6): array
{
    if (!preg_match('#^at://(did:[a-z0-9]+:[A-Za-z0-9._:%-]+)/([a-z0-9.-]+)/([A-Za-z0-9._~:-]{1,512})$#i', trim($atUri), $m)) {
        return ['ok' => false, 'error' => 'Not an at:// record URI'];
    }
    $pds = ap_bsky_did_pds_endpoint($m[1]);
    if ($pds === null) {
        return ['ok' => false, 'error' => 'PDS unknown for ' . $m[1]];
    }
    $got = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
        'repo' => $m[1],
        'collection' => $m[2],
        'rkey' => $m[3],
    ], null, null, $timeoutSec);
    $cid = trim((string) ($got['json']['cid'] ?? ''));
    if (!empty($got['ok']) && $cid !== '') {
        $value = is_array($got['json']['value'] ?? null) ? $got['json']['value'] : [];
        return ['ok' => true, 'cid' => $cid, 'value' => $value, 'status' => (int) ($got['status'] ?? 200)];
    }
    $code = is_array($got['json'] ?? null) ? (string) ($got['json']['error'] ?? '') : '';
    $status = (int) ($got['status'] ?? 0);
    return [
        'ok' => false,
        'not_found' => $status === 400 && strcasecmp($code, 'RecordNotFound') === 0,
        'error' => (string) ($got['error'] ?? 'getRecord failed'),
        'status' => $status,
    ];
}

/*
 * Bluemoji: custom emoji on Bluesky posts (blue.moji.richtext.facet).
 * Spec: https://github.com/aendra-rininsland/bluemoji (RENDERING.md).
 *
 * Rows live in remote_custom_emojis with host = the emoji owner's DID, so the
 * Rust and PHP painters share one cache. Paint is cache-only; misses are
 * warmed after the response (PHP) or by api/bin/bsky-bluemoji-warm.php
 * (spawned by the Rust worker). remote_emoji_host_meta (host = DID) holds
 * the per-DID cooldown. Mirrors rust/vaak-worker/src/bluemoji.rs.
 */

/** CIDv1 base32, as ATproto blobs use. */
function ap_bsky_bluemoji_valid_cid(string $cid): bool
{
    return (bool) preg_match('/^b[a-z2-7]{7,127}$/', $cid);
}

/** CID from a facet format (string) or a record blob ref ({ref:{$link}}). */
function ap_bsky_bluemoji_cid_of(mixed $v): ?string
{
    $raw = null;
    if (is_string($v)) {
        $raw = $v;
    } elseif (is_array($v)) {
        $ref = $v['ref'] ?? null;
        if (is_array($ref) && is_string($ref['$link'] ?? null)) {
            $raw = $ref['$link'];
        } elseif (is_string($ref)) {
            $raw = $ref;
        } elseif (is_string($v['$link'] ?? null)) {
            $raw = $v['$link'];
        }
    }
    $raw = is_string($raw) ? trim($raw) : '';
    return ap_bsky_bluemoji_valid_cid($raw) ? $raw : null;
}

/**
 * [url cid, static cid] from a formats object. Animated first for url, still
 * first for static. Lottie and v0 booleans are never an <img>.
 *
 * @return array{0:string,1:string}|null
 */
function ap_bsky_bluemoji_pick_formats(mixed $formats): ?array
{
    if (!is_array($formats)) {
        return null;
    }
    $get = static fn (string $k): ?string => ap_bsky_bluemoji_cid_of($formats[$k] ?? null);
    $animated = $get('gif_128') ?? $get('apng_128');
    $still = $get('png_128') ?? $get('webp_128');
    $url = $animated ?? $get('webp_128') ?? $still;
    if ($url === null) {
        return null;
    }
    return [$url, $still ?? $url];
}

/** adultOnly or any self-label: stays text (inline emoji have no CW gate). */
function ap_bsky_bluemoji_is_adult(array $v): bool
{
    if (($v['adultOnly'] ?? false) === true) {
        return true;
    }
    $labels = is_array($v['labels'] ?? null) ? $v['labels'] : [];
    return is_array($labels['values'] ?? null) && $labels['values'] !== [];
}

function ap_bsky_bluemoji_code(string $raw): ?string
{
    $code = trim(trim(trim($raw), ':'));
    return preg_match('/^[A-Za-z0-9_-]{1,80}$/', $code) ? $code : null;
}

/**
 * Bluemoji a post claims, first per shortcode. The shortcode is the facet's
 * visible `:code:` text when it is one (painters swap what they see), else
 * the feature's name.
 *
 * @param list<mixed> $facets
 * @return list<array{did:string,code:string,cid:string,static_cid:string}>
 */
function ap_bsky_bluemoji_claims(string $text, array $facets): array
{
    $out = [];
    $len = strlen($text);
    foreach ($facets as $facet) {
        if (!is_array($facet) || !is_array($facet['features'] ?? null)) {
            continue;
        }
        foreach ($facet['features'] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $type = (string) ($f['$type'] ?? '');
            if ($type !== 'blue.moji.richtext.facet' && $type !== 'blue.moji.richtext.facet#main') {
                continue;
            }
            $did = trim((string) ($f['did'] ?? ''));
            if (ap_bsky_bluemoji_is_adult($f) || !ap_bsky_did_is_resolvable($did)) {
                continue;
            }
            $pick = ap_bsky_bluemoji_pick_formats($f['formats'] ?? null);
            if ($pick === null) {
                continue;
            }
            $code = null;
            $s = $facet['index']['byteStart'] ?? null;
            $e = $facet['index']['byteEnd'] ?? null;
            if (is_int($s) && is_int($e) && $s >= 0 && $s < $e && $e <= $len) {
                $slice = substr($text, $s, $e - $s);
                if (strlen($slice) > 2 && $slice[0] === ':' && $slice[strlen($slice) - 1] === ':') {
                    $code = ap_bsky_bluemoji_code($slice);
                }
            }
            $code ??= ap_bsky_bluemoji_code((string) ($f['name'] ?? ''));
            if ($code === null || isset($out[$code])) {
                continue;
            }
            $out[$code] = ['did' => $did, 'code' => $code, 'cid' => $pick[0], 'static_cid' => $pick[1]];
        }
    }
    return array_values($out);
}

function ap_bsky_bluemoji_blob_url(string $pds, string $did, string $cid): string
{
    return rtrim($pds, '/') . '/xrpc/com.atproto.sync.getBlob?did=' . rawurlencode($did) . '&cid=' . rawurlencode($cid);
}

/**
 * shortcode => url for cached Bluemoji claims. Cache-only.
 *
 * @param list<array{did:string,code:string}> $claims
 * @return array<string,string>
 */
function ap_bsky_bluemoji_map(array $claims): array
{
    $map = [];
    foreach ($claims as $c) {
        if (!function_exists('ap_remote_emoji_map_for_host')) {
            break;
        }
        $url = ap_remote_emoji_map_for_host($c['did'])[$c['code']] ?? null;
        if (is_string($url)) {
            $map[$c['code']] = $url;
        }
    }
    return $map;
}

/**
 * Fetch and cache Bluemoji for the claimed DIDs: one DID document lookup
 * (Redis-cached) and up to 3 pages of the owner's blue.moji.collection.item
 * records per DID. Verified records supply formats and adultOnly; a claim
 * with no record falls back to the facet's own CID (the spec allows that
 * best-effort render). At most 5 DIDs per call, one fetch per DID per hour
 * unless $force.
 *
 * @param list<array{did:string,code:string,cid:string,static_cid:string}> $claims
 * @return array{dids:int,fetched:int,stored:int,skipped:int}
 */
function ap_bsky_bluemoji_warm(array $claims, bool $force = false): array
{
    $stats = ['dids' => 0, 'fetched' => 0, 'stored' => 0, 'skipped' => 0];
    $byDid = [];
    foreach ($claims as $c) {
        if (!is_array($c)) {
            continue;
        }
        $did = trim((string) ($c['did'] ?? ''));
        $code = ap_bsky_bluemoji_code((string) ($c['code'] ?? ''));
        $cid = trim((string) ($c['cid'] ?? ''));
        $static = trim((string) ($c['static_cid'] ?? ''));
        if (!ap_bsky_did_is_resolvable($did) || $code === null || !ap_bsky_bluemoji_valid_cid($cid)) {
            continue;
        }
        if (!ap_bsky_bluemoji_valid_cid($static)) {
            $static = $cid;
        }
        if (!isset($byDid[$did]) && count($byDid) >= 5) {
            continue;
        }
        $byDid[$did][$code] = ['cid' => $cid, 'static_cid' => $static];
    }
    $db = ap_db();
    foreach ($byDid as $did => $wanted) {
        $stats['dids']++;
        if (!$force) {
            $meta = $db->prepare('SELECT fetched_at FROM remote_emoji_host_meta WHERE host = ?');
            $meta->execute([$did]);
            $at = $meta->fetchColumn();
            $age = is_string($at) && $at !== '' ? time() - (strtotime($at) ?: 0) : PHP_INT_MAX;
            if ($age >= 0 && $age < 3600) {
                $stats['skipped']++;
                continue;
            }
        }
        // Mark first: a slow or dead PDS must not be retried by every page.
        $db->prepare(
            'INSERT INTO remote_emoji_host_meta (host, fetched_at, source) VALUES (?, ?, ?)
             ON CONFLICT(host) DO UPDATE SET fetched_at = excluded.fetched_at, source = excluded.source'
        )->execute([$did, ap_db_now(), 'bluemoji']);
        $pds = ap_bsky_did_pds_endpoint($did);
        if ($pds === null) {
            continue;
        }
        $stats['fetched']++;
        // lowercase name => [url, static] | false (adult / labelled)
        $verified = [];
        $cursor = null;
        for ($page = 0; $page < 3; $page++) {
            $q = ['repo' => $did, 'collection' => 'blue.moji.collection.item', 'limit' => 100];
            if ($cursor !== null) {
                $q['cursor'] = $cursor;
            }
            $got = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', $q, null, null, 6);
            if (empty($got['ok']) || !is_array($got['json']['records'] ?? null)) {
                break;
            }
            foreach ($got['json']['records'] as $rec) {
                $v = is_array($rec['value'] ?? null) ? $rec['value'] : [];
                $name = ap_bsky_bluemoji_code((string) ($v['name'] ?? ''));
                if ($name === null) {
                    continue;
                }
                $key = strtolower($name);
                if (ap_bsky_bluemoji_is_adult($v)) {
                    $verified[$key] = false;
                    continue;
                }
                $pick = ap_bsky_bluemoji_pick_formats($v['formats'] ?? null);
                if ($pick !== null && !isset($verified[$key])) {
                    $verified[$key] = [
                        ap_bsky_bluemoji_blob_url($pds, $did, $pick[0]),
                        ap_bsky_bluemoji_blob_url($pds, $did, $pick[1]),
                    ];
                }
            }
            $next = $got['json']['cursor'] ?? null;
            if (!is_string($next) || $next === '' || count($got['json']['records']) < 100) {
                break;
            }
            $cursor = $next;
        }
        $items = [];
        foreach ($wanted as $code => $claim) {
            $hit = $verified[strtolower($code)] ?? null;
            if ($hit === false) {
                continue;
            }
            if (is_array($hit)) {
                $items[] = ['shortcode' => $code, 'url' => $hit[0], 'static_url' => $hit[1]];
            } else {
                $items[] = [
                    'shortcode' => $code,
                    'url' => ap_bsky_bluemoji_blob_url($pds, $did, $claim['cid']),
                    'static_url' => ap_bsky_bluemoji_blob_url($pds, $did, $claim['static_cid']),
                ];
            }
        }
        if ($items !== [] && function_exists('ap_remote_emoji_upsert_batch')) {
            ap_remote_emoji_upsert_batch($did, $items);
            $stats['stored'] += count($items);
        }
    }
    return $stats;
}

/**
 * Queue {@see ap_bsky_bluemoji_warm} for claims with no cached row, after the
 * response, so a page never waits on a PDS. At most 3 DIDs per request.
 *
 * @param list<array{did:string,code:string,cid:string,static_cid:string}> $claims
 */
function ap_bsky_bluemoji_ensure_deferred(array $claims): void
{
    static $pending = [];
    static $registered = false;
    $cached = ap_bsky_bluemoji_map($claims);
    foreach ($claims as $c) {
        if (isset($cached[$c['code']])) {
            continue;
        }
        $dids = array_unique(array_column($pending, 'did'));
        if (!in_array($c['did'], $dids, true) && count($dids) >= 3) {
            continue;
        }
        $pending[$c['did'] . ' ' . $c['code']] = $c;
    }
    if ($pending === [] || $registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(static function () use (&$pending): void {
        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            ap_bsky_bluemoji_warm(array_values($pending));
        } catch (Throwable $e) {
            error_log('[ap-bsky] deferred bluemoji warm: ' . $e->getMessage());
        }
        $pending = [];
    });
}

/**
 * DIDs of every connected VAAK Bluesky session (per request).
 *
 * @return array<string,int> did => owner_user_id
 */
function ap_bsky_session_dids(): array
{
    static $memo = null;
    if (is_array($memo)) {
        return $memo;
    }
    $memo = [];
    try {
        foreach (ap_db()->query('SELECT owner_user_id, did, handle FROM bsky_sessions')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $did = trim((string) ($r['did'] ?? ''));
            if (str_starts_with($did, 'did:')) {
                $memo[$did] = (int) ($r['owner_user_id'] ?? 0);
            }
        }
    } catch (Throwable $e) {
        // No sessions table yet.
    }
    return $memo;
}

/** DID in an at:// URI when it belongs to a connected VAAK account. */
function ap_bsky_uri_is_session_repo(string $atUri): bool
{
    if (!preg_match('~^at://(did:[^/]+)/~', trim($atUri), $m)) {
        return false;
    }
    return isset(ap_bsky_session_dids()[$m[1]]);
}

/** @return list<string> TXT values for $name (empty on any DNS failure). */
function ap_bsky_dns_txt(string $name): array
{
    $out = [];
    $txt = @dns_get_record($name, DNS_TXT);
    foreach (is_array($txt) ? $txt : [] as $rec) {
        if (is_array($rec) && isset($rec['txt'])) {
            $out[] = (string) $rec['txt'];
        }
    }
    return $out;
}

/**
 * Handle -> DID without the AppView: DNS TXT _atproto.<handle>, then
 * https://<handle>/.well-known/atproto-did, then a check that the DID document
 * claims the handle back (so a stray TXT record cannot hijack a mention).
 */
function ap_bsky_resolve_handle_direct(string $handle, int $timeoutSec = 3): ?string
{
    $handle = strtolower(ltrim(trim($handle), '@'));
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $handle)
        || strlen($handle) > 253) {
        return null;
    }
    $did = null;
    foreach (ap_bsky_dns_txt('_atproto.' . $handle) as $val) {
        $val = trim($val);
        if (str_starts_with($val, 'did=') && ap_bsky_did_is_resolvable(substr($val, 4))) {
            $did = substr($val, 4);
            break;
        }
    }
    if ($did === null) {
        $got = ap_bsky_identity_http_get('https://' . $handle . '/.well-known/atproto-did', $timeoutSec);
        $val = !empty($got['ok']) ? trim((string) ($got['body'] ?? '')) : '';
        if (ap_bsky_did_is_resolvable($val)) {
            $did = $val;
        }
    }
    if ($did === null) {
        return null;
    }
    $doc = ap_bsky_did_document($did);
    if (!is_array($doc) || !in_array($handle, $doc['handles'], true)) {
        return null;
    }
    return $did;
}

/**
 * CID for an at:// post. Cache first, then the network.
 *
 * Posts in a connected VAAK account's repo are read straight from that
 * repo's PDS first, so an AppView takedown or label on the account (which
 * hides its posts from getPosts) never stops replies, quotes, likes or
 * reposts that need a strongRef. Other posts ask the public AppView first
 * (one cheap call) and fall back to the author's PDS.
 *
 * $notFound is set when the author's PDS said the record does not exist.
 */
function ap_bsky_cid_for_uri(string $uri, int $ownerUserId = 0, ?bool &$notFound = null): ?string
{
    $notFound = false;
    $uri = trim($uri);
    if (!str_starts_with($uri, 'at://')) {
        return null;
    }
    $link = ap_bsky_post_link_by_uri($uri);
    if (is_array($link) && trim((string) ($link['bsky_cid'] ?? '')) !== '') {
        return (string) $link['bsky_cid'];
    }
    $item = ap_bsky_post_item_by_uri($uri);
    if (is_array($item) && is_array($item['post'] ?? null)) {
        $cached = trim((string) ($item['post']['cid'] ?? ''));
        if ($cached !== '') {
            ap_bsky_post_link_upsert($uri, $cached);
            return $cached;
        }
    }
    $map = ap_bsky_crosspost_by_uri($uri);
    if (is_array($map) && trim((string) ($map['bsky_cid'] ?? '')) !== '') {
        return (string) $map['bsky_cid'];
    }
    $cid = '';
    $direct = null;
    $ownRepo = ap_bsky_uri_is_session_repo($uri);
    if ($ownRepo) {
        $direct = ap_bsky_get_record_direct($uri, 6);
        $cid = !empty($direct['ok']) ? (string) $direct['cid'] : '';
    }
    if ($cid === '' && empty($direct['not_found'])) {
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
            'uris' => $uri,
        ], null, null, $ownRepo ? 4 : 8);
        if (!empty($got['ok']) && is_array($got['json']['posts'][0] ?? null)) {
            $cid = trim((string) ($got['json']['posts'][0]['cid'] ?? ''));
        }
    }
    if ($cid === '' && $direct === null) {
        // AppView failed or hides the post (takedown / label): ask its PDS.
        $direct = ap_bsky_get_record_direct($uri, 6);
        $cid = !empty($direct['ok']) ? (string) $direct['cid'] : '';
    }
    if ($cid === '' && empty($direct['not_found']) && $ownerUserId > 0
        && preg_match('~^at://([^/]+)/([^/]+)/([^/]+)$~', $uri, $m)) {
        // Last resort when the DID document could not be read: the viewer's
        // own PDS (its access token goes to that PDS only, never the AppView),
        // then the public AppView's unauthenticated getRecord.
        $row = ap_bsky_session_row($ownerUserId);
        $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
        $tok = ap_bsky_access_token($ownerUserId, false);
        $bearer = !empty($tok['ok']) ? (string) $tok['access'] : null;
        foreach (array_unique([$pds, AP_BSKY_PUBLIC_API]) as $host) {
            $rec = ap_bsky_xrpc($host, 'com.atproto.repo.getRecord', 'GET', [
                'repo' => $m[1],
                'collection' => $m[2],
                'rkey' => $m[3],
            ], null, $host === $pds ? $bearer : null, 6);
            $cid = trim((string) ($rec['json']['cid'] ?? ''));
            if ($cid !== '') {
                break;
            }
        }
    }
    if ($cid === '') {
        $notFound = !empty($direct['not_found']);
        return null;
    }
    ap_bsky_post_link_upsert($uri, $cid);
    return $cid;
}

/**
 * When replying to our own dual-published / split thread, parent at the tip
 * of our own self-reply chain below the parent (split segments, or earlier
 * self-continuations) so Bluesky nests the continuation instead of forking a
 * sibling. Only follows posts by us whose reply.parent is the previous link:
 * our replies on other branches of the same thread (e.g. a reply to someone
 * else under our OP) are never picked. Leaves other people's posts alone.
 *
 * @param array{uri:string,cid:string} $parent
 * @return array{uri:string,cid:string}
 */
function ap_bsky_self_thread_tip_ref(array $parent, int $ownerUserId): array
{
    $parentUri = trim((string) ($parent['uri'] ?? ''));
    $parentCid = trim((string) ($parent['cid'] ?? ''));
    if ($ownerUserId < 1 || !preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/([^/\s]+)$~', $parentUri, $m)) {
        return $parent;
    }
    $parentDid = $m[1];
    $row = ap_bsky_session_row($ownerUserId);
    $myDid = is_array($row) ? trim((string) ($row['did'] ?? '')) : '';
    if ($myDid === '' || $parentDid !== $myDid) {
        return $parent;
    }

    // Walk down our own direct replies, newest child first at each fork.
    $tipUri = $parentUri;
    $tipCid = $parentCid;
    try {
        $st = ap_db()->prepare(
            'SELECT bsky_uri, bsky_cid
             FROM bsky_posts
             WHERE author_did = ?
               AND reply_parent = ?
             ORDER BY COALESCE(published_at, indexed_at) DESC NULLS LAST, updated_at DESC
             LIMIT 1'
        );
        $seen = [$tipUri => true];
        for ($hop = 0; $hop < 64; $hop++) {
            $st->execute([$myDid, $tipUri]);
            $child = $st->fetch(PDO::FETCH_ASSOC);
            $childUri = is_array($child) ? trim((string) ($child['bsky_uri'] ?? '')) : '';
            if ($childUri === '' || isset($seen[$childUri]) || !str_starts_with($childUri, 'at://')) {
                break;
            }
            $seen[$childUri] = true;
            $tipUri = $childUri;
            $tipCid = trim((string) ($child['bsky_cid'] ?? ''));
        }
    } catch (Throwable $e) {
        // fall through with whatever tip we reached
    }

    if ($tipUri === $parentUri) {
        return $parent;
    }
    if ($tipCid === '') {
        $resolved = ap_bsky_resolve_strong_ref($tipUri, $ownerUserId);
        if (is_array($resolved) && !empty($resolved['cid'])) {
            return $resolved;
        }
        // Keep parent if we can't get a cid for the tip.
        return $parent;
    }
    return ['uri' => $tipUri, 'cid' => $tipCid];
}

/**
 * Build Bluesky reply {root,parent} from a parent strongRef.
 * Fetches the parent record so nested replies keep the real thread root
 * (previously we incorrectly set root=parent for every reply).
 *
 * @param array{uri:string,cid:string} $parent
 * @return array{root:array{uri:string,cid:string},parent:array{uri:string,cid:string}}
 */
function ap_bsky_reply_ref_for_parent(array $parent, int $ownerUserId, ?bool &$unverified = null): array
{
    // Set when the parent record could not be read anywhere, so its thread
    // root is a guess (root = parent). Callers should retry later.
    $unverified = false;
    $parentUri = (string) ($parent['uri'] ?? '');
    $parentCid = (string) ($parent['cid'] ?? '');
    $parentRef = ['uri' => $parentUri, 'cid' => $parentCid];
    if ($parentUri === '' || $parentCid === '' || $ownerUserId < 1) {
        return ['root' => $parentRef, 'parent' => $parentRef];
    }
    if (!preg_match('~^at://([^/]+)/([^/]+)/([^/]+)$~', $parentUri, $m)) {
        return ['root' => $parentRef, 'parent' => $parentRef];
    }
    // The parent record lives in its author's repo: read it from that PDS
    // (no AppView, no token), so threading survives AppView takedowns.
    $got = ap_bsky_get_record_direct($parentUri, 8);
    if (empty($got['ok'])) {
        $row = ap_bsky_session_row($ownerUserId);
        $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
        $tok = ap_bsky_access_token($ownerUserId, false);
        $bearer = !empty($tok['ok']) ? (string) $tok['access'] : null;
        foreach (array_unique(array_merge([$pds], ap_bsky_feed_hosts($pds))) as $host) {
            // The access token is for the account's PDS only.
            $got = ap_bsky_xrpc($host, 'com.atproto.repo.getRecord', 'GET', [
                'repo' => $m[1],
                'collection' => $m[2],
                'rkey' => $m[3],
            ], null, $host === $pds ? $bearer : null, 8);
            if (!empty($got['ok'])) {
                $got['value'] = is_array($got['json']['value'] ?? null) ? $got['json']['value'] : null;
                break;
            }
        }
    }
    $value = is_array($got['value'] ?? null) ? $got['value'] : null;
    if (empty($got['ok'])) {
        $unverified = true;
    }
    $reply = is_array($value['reply'] ?? null) ? $value['reply'] : null;
    $root = is_array($reply['root'] ?? null) ? $reply['root'] : null;
    $rootUri = is_array($root) ? (string) ($root['uri'] ?? '') : '';
    $rootCid = is_array($root) ? (string) ($root['cid'] ?? '') : '';
    if ($rootUri !== '' && $rootCid !== '' && str_starts_with($rootUri, 'at://')) {
        return [
            'root' => ['uri' => $rootUri, 'cid' => $rootCid],
            'parent' => $parentRef,
        ];
    }
    // Parent is a thread root (or getRecord failed) — root == parent.
    return ['root' => $parentRef, 'parent' => $parentRef];
}

/**
 * @return array{owner_user_id:int,handle:string,did:string,pds_host:string,access_jwt_enc:string,refresh_jwt_enc:string,connected_at:string,updated_at:string}|null
 */
function ap_bsky_session_row(int $ownerUserId): ?array
{
    if ($ownerUserId < 1) {
        return null;
    }
    try {
        $st = ap_db()->prepare('SELECT * FROM bsky_sessions WHERE owner_user_id = ? LIMIT 1');
        $st->execute([$ownerUserId]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function ap_bsky_disconnect(int $ownerUserId): bool
{
    if ($ownerUserId < 1) {
        return false;
    }
    try {
        $st = ap_db()->prepare('DELETE FROM bsky_sessions WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @return array{ok:bool,error?:string,status?:int,json?:mixed,body?:string}
 */
/** Authenticated XRPC using this account's PDS/AppView proxy hosts. */
function ap_bsky_account_xrpc(int $ownerUserId, string $nsid, string $method = 'GET', ?array $query = null, ?array $body = null): array
{
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $token = ap_bsky_access_token($ownerUserId, false);
    if (empty($token['ok'])) {
        $token = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($token['ok'])) {
        return ['ok' => false, 'error' => (string) ($token['error'] ?? 'Bluesky session expired')];
    }
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $last = ['ok' => false, 'error' => $nsid . ' failed'];
    // com.atproto.* (createRecord, putRecord, deleteRecord, ...) is the PDS's
    // own API: never hand those, or the account's token, to the AppView.
    // app.bsky.* reads may fall back to the public AppView.
    $hosts = str_starts_with($nsid, 'com.atproto.') ? [$pds] : ap_bsky_feed_hosts($pds);
    foreach ($hosts as $host) {
        $last = ap_bsky_xrpc($host, $nsid, $method, $query, $body, (string) $token['access'], 15);
        if (($last['status'] ?? 0) === 401) {
            $token = ap_bsky_access_token($ownerUserId, true);
            if (empty($token['ok'])) {
                return ['ok' => false, 'error' => (string) ($token['error'] ?? 'Bluesky session expired')];
            }
            $last = ap_bsky_xrpc($host, $nsid, $method, $query, $body, (string) $token['access'], 15);
        }
        if (!empty($last['ok'])) {
            return $last;
        }
    }
    return $last;
}

/**
 * @return array{ok:bool,error?:string,feed?:list<array>,cursor?:?string}
 */

function ap_bsky_xrpc(
    string $base,
    string $nsid,
    string $method = 'GET',
    ?array $query = null,
    ?array $jsonBody = null,
    ?string $bearer = null,
    int $timeoutSec = AP_BSKY_DEFAULT_TIMEOUT,
    array $extraHeaders = []
): array {
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded', 'status' => 0];
    }
    $timeoutSec = ap_bsky_effective_timeout($timeoutSec);
    if ($timeoutSec < 1) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded', 'status' => 0];
    }
    $base = rtrim($base, '/');
    if ($base === '' || !str_starts_with($base, 'https://')) {
        return ['ok' => false, 'error' => 'Invalid API host'];
    }
    // The PDS host is user-supplied. Never let it point at this server or a private network.
    if (!ap_net_host_is_public((string) (parse_url($base, PHP_URL_HOST) ?: ''))) {
        return ['ok' => false, 'error' => 'Invalid API host'];
    }
    $nsid = trim($nsid);
    if ($nsid === '' || !preg_match('/^[a-z0-9.-]+$/i', $nsid)) {
        return ['ok' => false, 'error' => 'Invalid XRPC method'];
    }
    $providerHost = strtolower((string) (parse_url($base, PHP_URL_HOST) ?: $base));
    $providerCircuit = 'bluesky:' . $providerHost;
    if (function_exists('ap_provider_circuit_allow') && !ap_provider_circuit_allow($providerCircuit)) {
        return ['ok' => false, 'error' => 'Bluesky provider temporarily unavailable', 'status' => 503, 'circuit_open' => true];
    }
    $url = $base . '/xrpc/' . $nsid;
    if ($method === 'GET' && is_array($query) && $query !== []) {
        $url .= '?' . http_build_query($query);
    }
    $headers = [
        'Accept: application/json',
        'User-Agent: ' . vaak_user_agent('Bluesky'),
    ];
    if ($bearer !== null && $bearer !== '') {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    // Extra headers (e.g. atproto-proxy for chat.bsky.*). Never let one smuggle a second header line.
    foreach ($extraHeaders as $extra) {
        $extra = (string) $extra;
        if ($extra === '' || preg_match('/[\r\n]/', $extra) || !preg_match('/^[A-Za-z0-9-]+:\s?\S/', $extra)) {
            return ['ok' => false, 'error' => 'Invalid request header'];
        }
        $headers[] = $extra;
    }
    $payload = null;
    if ($method !== 'GET' && is_array($jsonBody)) {
        $payload = json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            return ['ok' => false, 'error' => 'JSON encode failed'];
        }
        $headers[] = 'Content-Type: application/json';
    }
    $ch = curl_init($url);
    if ($ch === false) {
        if (function_exists('ap_provider_circuit_failure')) ap_provider_circuit_failure($providerCircuit);
        return ['ok' => false, 'error' => 'curl_init failed'];
    }
    $connectTimeout = min(AP_BSKY_CONNECT_TIMEOUT, $timeoutSec);
    $respHeaders = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $respHeaders .= $line;
            return strlen($line);
        },
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }
    $xrpcStarted = microtime(true);
    // Redirects are followed by hand, each hop checked and pinned. A redirect
    // to another host is not followed while a bearer token is attached.
    $body = ap_net_curl_exec($ch, $url, 3, $bearer === null || $bearer === '');
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (function_exists('ap_timing_record')) {
        ap_timing_record('bluesky.xrpc', (microtime(true) - $xrpcStarted) * 1000.0);
    }
    $rate = ap_bsky_parse_rate_limit_headers($respHeaders);
    if ($errno !== 0 || !is_string($body)) {
        if (function_exists('ap_provider_circuit_failure')) ap_provider_circuit_failure($providerCircuit);
        return ['ok' => false, 'error' => $err !== '' ? $err : 'HTTP request failed', 'status' => $status] + $rate;
    }
    $json = json_decode($body, true);
    if ($status >= 200 && $status < 300) {
        if (function_exists('ap_provider_circuit_success')) ap_provider_circuit_success($providerCircuit);
        ap_bsky_authenticated_viewer_response($json, $bearer, $nsid);
        return ['ok' => true, 'status' => $status, 'json' => $json, 'body' => $body] + $rate;
    }
    $msg = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : '';
    $errCode = is_array($json) ? (string) ($json['error'] ?? '') : '';
    if ($msg === '') {
        $msg = 'HTTP ' . $status;
    }
    $out = ['ok' => false, 'error' => $msg, 'status' => $status, 'json' => $json, 'body' => $body] + $rate;
    if ($status === 429 || strcasecmp($errCode, 'RateLimitExceeded') === 0
        || stripos($msg, 'rate limit') !== false || stripos($msg, 'too many requests') !== false) {
        $out['rate_limited'] = true;
        $out['error'] = 'Rate limit exceeded';
        if (empty($out['retry_after_sec'])) {
            $out['retry_after_sec'] = ap_bsky_rate_limit_fallback_delay_sec($rate);
        }
    }
    if ($status >= 500 || $status === 429) {
        if (function_exists('ap_provider_circuit_failure')) ap_provider_circuit_failure($providerCircuit);
    } else if (function_exists('ap_provider_circuit_success')) {
        ap_provider_circuit_success($providerCircuit);
    }
    return $out;
}

/**
 * Parse ATProto / Bluesky rate-limit response headers.
 *
 * @return array{retry_after_sec?:int,reset_at?:int,ratelimit_remaining?:int,ratelimit_limit?:int}
 */
function ap_bsky_parse_rate_limit_headers(string $headerBlob): array
{
    $out = [];
    if ($headerBlob === '') {
        return $out;
    }
    $retryAfter = null;
    $resetAt = null;
    $remaining = null;
    $limit = null;
    foreach (preg_split("/\r\n|\n|\r/", $headerBlob) ?: [] as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $value] = array_map('trim', explode(':', $line, 2));
        $lname = strtolower($name);
        if ($lname === 'retry-after') {
            if (ctype_digit($value)) {
                $retryAfter = (int) $value;
            } else {
                $ts = strtotime($value);
                if ($ts !== false) {
                    $retryAfter = max(0, $ts - time());
                }
            }
        } elseif ($lname === 'ratelimit-reset') {
            // Bluesky usually sends a unix timestamp; some stacks send delta seconds.
            if (ctype_digit($value)) {
                $n = (int) $value;
                $resetAt = ($n > 1_000_000_000) ? $n : (time() + $n);
            }
        } elseif ($lname === 'ratelimit-remaining' && ctype_digit($value)) {
            $remaining = (int) $value;
        } elseif ($lname === 'ratelimit-limit' && ctype_digit($value)) {
            $limit = (int) $value;
        }
    }
    if ($resetAt !== null) {
        $out['reset_at'] = $resetAt;
        $out['retry_after_sec'] = max(1, $resetAt - time());
    }
    if ($retryAfter !== null) {
        $out['retry_after_sec'] = max(1, (int) $retryAfter);
    }
    if ($remaining !== null) {
        $out['ratelimit_remaining'] = $remaining;
    }
    if ($limit !== null) {
        $out['ratelimit_limit'] = $limit;
    }
    return $out;
}

/**
 * When headers are missing, pick a conservative wait (hourly write window).
 */
function ap_bsky_rate_limit_fallback_delay_sec(array $rate = []): int
{
    if (!empty($rate['retry_after_sec'])) {
        return ap_bsky_clamp_retry_delay((int) $rate['retry_after_sec']);
    }
    if (!empty($rate['reset_at'])) {
        return ap_bsky_clamp_retry_delay((int) $rate['reset_at'] - time());
    }
    return 300; // 5 minutes
}

/** Clamp delay: at least 60s, at most 6 hours. */
function ap_bsky_clamp_retry_delay(int $sec): int
{
    return max(60, min(6 * 3600, $sec));
}

function ap_bsky_result_is_rate_limited(?array $result): bool
{
    if (!is_array($result)) {
        return false;
    }
    if (!empty($result['rate_limited'])) {
        return true;
    }
    $status = (int) ($result['status'] ?? 0);
    if ($status === 429) {
        return true;
    }
    $err = (string) ($result['error'] ?? '');
    return stripos($err, 'rate limit') !== false || stripos($err, 'too many requests') !== false;
}

/**
 * Seconds to wait before retrying a rate-limited Bluesky call.
 */
function ap_bsky_result_retry_after_sec(?array $result, int $fallback = 300): int
{
    if (!is_array($result)) {
        return ap_bsky_clamp_retry_delay($fallback);
    }
    if (!empty($result['retry_after_sec'])) {
        return ap_bsky_clamp_retry_delay((int) $result['retry_after_sec']);
    }
    if (!empty($result['reset_at'])) {
        return ap_bsky_clamp_retry_delay((int) $result['reset_at'] - time());
    }
    return ap_bsky_clamp_retry_delay($fallback);
}

/**
 * Push next_attempt_at forward for all pending retries of one owner (shared rate-limit window).
 */
function ap_bsky_crosspost_retry_pause_owner(int $ownerUserId, int $delaySec, ?string $reason = null): void
{
    if ($ownerUserId < 1) {
        return;
    }
    ap_bsky_crosspost_retries_migrate();
    $delaySec = ap_bsky_clamp_retry_delay($delaySec);
    $next = gmdate('c', time() + $delaySec);
    $now = gmdate('c');
    $err = $reason !== null ? mb_substr(trim($reason), 0, 500) : null;
    try {
        $st = ap_db()->prepare(
            "UPDATE bsky_crosspost_retries
             SET next_attempt_at = CASE
                    WHEN next_attempt_at IS NULL OR next_attempt_at < ? THEN ?
                    ELSE next_attempt_at
                 END,
                 last_error = COALESCE(?, last_error),
                 updated_at = ?
             WHERE owner_user_id = ? AND status = 'pending'"
        );
        $st->execute([$next, $next, $err, $now, $ownerUserId]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] pause_owner: ' . $e->getMessage());
    }
}

/**
 * Connect with Bluesky handle + app password. Stores encrypted JWTs.
 *
 * @return array{ok:bool,error?:string,handle?:string,did?:string}
 */
function ap_bsky_connect(int $ownerUserId, string $identifier, string $appPassword, string $pdsHost = AP_BSKY_DEFAULT_PDS): array
{
    if ($ownerUserId < 1) {
        return ['ok' => false, 'error' => 'Not signed in'];
    }
    if (!function_exists('ap_auth_secret_encrypt')) {
        require_once __DIR__ . '/ap-auth.php';
    }
    $identifier = trim(ltrim($identifier, '@'));
    $appPassword = trim($appPassword);
    $pdsHost = rtrim(trim($pdsHost) !== '' ? trim($pdsHost) : AP_BSKY_DEFAULT_PDS, '/');
    if ($identifier === '' || $appPassword === '') {
        return ['ok' => false, 'error' => 'Handle and app password required'];
    }
    if (!str_starts_with($pdsHost, 'https://')) {
        return ['ok' => false, 'error' => 'PDS host must be https://…'];
    }
    if (!ap_net_host_is_public((string) (parse_url($pdsHost, PHP_URL_HOST) ?: ''))) {
        return ['ok' => false, 'error' => 'PDS host must be a public server'];
    }
    ap_bsky_migrate();
    $res = ap_bsky_xrpc($pdsHost, 'com.atproto.server.createSession', 'POST', null, [
        'identifier' => $identifier,
        'password' => $appPassword,
    ], null, 12);
    if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Login failed')];
    }
    $j = $res['json'];
    $access = (string) ($j['accessJwt'] ?? '');
    $refresh = (string) ($j['refreshJwt'] ?? '');
    $did = (string) ($j['did'] ?? '');
    $handle = (string) ($j['handle'] ?? $identifier);
    if ($access === '' || $refresh === '' || $did === '') {
        return ['ok' => false, 'error' => 'Session response missing tokens'];
    }
    $accessEnc = ap_auth_secret_encrypt($access);
    $refreshEnc = ap_auth_secret_encrypt($refresh);
    if ($accessEnc === '' || $refreshEnc === '') {
        return ['ok' => false, 'error' => 'Could not encrypt session tokens'];
    }
    $now = gmdate('c');
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_sessions (owner_user_id, handle, did, pds_host, access_jwt_enc, refresh_jwt_enc, connected_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (owner_user_id) DO UPDATE SET
               handle = EXCLUDED.handle,
               did = EXCLUDED.did,
               pds_host = EXCLUDED.pds_host,
               access_jwt_enc = EXCLUDED.access_jwt_enc,
               refresh_jwt_enc = EXCLUDED.refresh_jwt_enc,
               updated_at = EXCLUDED.updated_at'
        );
        $st->execute([$ownerUserId, $handle, $did, $pdsHost, $accessEnc, $refreshEnc, $now, $now]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save session (is bsky_sessions provisioned?)'];
    }
    // Best-effort: mirror VAAK avatar / header / bio onto the Bluesky profile.
    $sync = ap_bsky_sync_profile_from_vaak($ownerUserId);
    // Existing accounts (including accounts migrated onto the VAAK PDS) may
    // have years of posts. Import them through the durable worker so account
    // connection never waits on history or creates a burst of federation.
    ap_bsky_own_posts_backfill_enqueue($ownerUserId, $did);
    return [
        'ok' => true,
        'handle' => $handle,
        'did' => $did,
        'profile_synced' => !empty($sync['ok']),
        'profile_sync_error' => empty($sync['ok']) ? (string) ($sync['error'] ?? '') : '',
    ];
}

/** DID from a bsky_sessions row. The served actor document is not consulted. */
function ap_bsky_session_did(?array $session): string
{
    $did = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    return str_starts_with($did, 'did:') ? $did : '';
}

/** Queue key for one page of the linked account's own Bluesky posts. */
function ap_bsky_own_posts_backfill_ref(string $did, ?string $cursor = null): string
{
    $did = trim($did);
    $cursor = trim((string) $cursor);
    $ref = '__vaak_own_posts__:' . $did;
    if ($cursor !== '') {
        $ref .= ':' . rtrim(strtr(base64_encode($cursor), '+/', '-_'), '=');
    }
    return $ref;
}

/**
 * @return array{did:string,cursor:?string}
 */
function ap_bsky_own_posts_backfill_parse(string $actorRef): array
{
    $empty = ['did' => '', 'cursor' => null];
    if (!str_starts_with($actorRef, '__vaak_own_posts__:')) {
        return $empty;
    }
    $payload = substr($actorRef, strlen('__vaak_own_posts__:'));
    if (!preg_match('/^(did:(?:plc|web):[^:]+)(?::([A-Za-z0-9_-]+))?$/', $payload, $m)) {
        return $empty;
    }
    $did = trim((string) ($m[1] ?? ''));
    if (!str_starts_with($did, 'did:')) {
        return $empty;
    }
    $cursor = null;
    $cursorToken = (string) ($m[2] ?? '');
    if ($cursorToken !== '') {
        $b64 = strtr($cursorToken, '-_', '+/');
        $b64 .= str_repeat('=', (4 - (strlen($b64) % 4)) % 4);
        $decoded = base64_decode($b64, true);
        if (is_string($decoded) && $decoded !== '') {
            $cursor = $decoded;
        }
    }
    return ['did' => $did, 'cursor' => $cursor];
}

/** Queue a paginated import of a connected account's existing Bluesky posts. */
function ap_bsky_own_posts_backfill_enqueue(int $ownerUserId, string $did, ?string $cursor = null, int $delaySeconds = 0): void
{
    $did = ap_bsky_session_did(['did' => $did]);
    if ($ownerUserId < 1 || $did === '' || !ap_bsky_actor_refresh_migrate()) {
        return;
    }
    $actorRef = ap_bsky_own_posts_backfill_ref($did, $cursor);
    $now = gmdate('c');
    $nextAttempt = gmdate('c', time() + max(0, min(300, $delaySeconds)));
    try {
        $db = ap_db();
        $db->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = CASE WHEN bsky_actor_refresh_queue.status IN ('succeeded','failed') THEN 'pending' ELSE bsky_actor_refresh_queue.status END, queued_at = CASE WHEN bsky_actor_refresh_queue.status IN ('succeeded','failed') THEN excluded.queued_at ELSE bsky_actor_refresh_queue.queued_at END, next_attempt_at = CASE WHEN bsky_actor_refresh_queue.status IN ('succeeded','failed') THEN excluded.next_attempt_at ELSE bsky_actor_refresh_queue.next_attempt_at END, attempts = CASE WHEN bsky_actor_refresh_queue.status IN ('succeeded','failed') THEN 0 ELSE bsky_actor_refresh_queue.attempts END, locked_at = NULL, last_error = NULL")
            ->execute([$ownerUserId, $actorRef, $now, $nextAttempt]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] own post backfill enqueue failed: ' . $e->getMessage());
    }
}

/** Resume history import for older linked accounts that predate the queue. */
function ap_bsky_own_posts_backfill_maybe_enqueue(int $ownerUserId, string $did): void
{
    $did = trim($did);
    if ($ownerUserId < 1 || !str_starts_with($did, 'did:')) {
        return;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM bsky_actor_refresh_queue
             WHERE owner_user_id = ? AND actor_ref LIKE ? LIMIT 1"
        );
        $st->execute([$ownerUserId, '__vaak_own_posts__:' . $did . '%']);
        if ($st->fetchColumn() === false) {
            ap_bsky_own_posts_backfill_enqueue($ownerUserId, $did);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] backfill resume check failed: ' . $e->getMessage());
    }
}

/**
 * Create and link a native account on the VAAK PDS.
 * The PDS currently requires an invite code; it is deliberately supplied by
 * the user rather than stored in VAAK or exposed to other accounts.
 *
 * @return array{ok:bool,error?:string,handle?:string,did?:string,profile_synced?:bool,profile_sync_error?:string}
 */
function ap_bsky_create_account(
    int $ownerUserId,
    string $handleLocal,
    string $email,
    string $password,
    string $inviteCode
): array {
    if ($ownerUserId < 1) return ['ok' => false, 'error' => 'Not signed in'];
    if (!function_exists('ap_auth_secret_encrypt')) require_once __DIR__ . '/ap-auth.php';
    if (ap_bsky_session_row($ownerUserId) !== null) {
        return ['ok' => false, 'error' => 'A Bluesky account is already connected. Disconnect it before creating another.'];
    }
    $handleLocal = strtolower(trim(ltrim($handleLocal, '@')));
    $email = trim($email);
    $password = trim($password);
    $inviteCode = trim($inviteCode);
    if (!preg_match('/^[a-z][a-z0-9-]{2,23}$/', $handleLocal)) {
        return ['ok' => false, 'error' => 'Handle must be 3–24 characters, start with a letter, and use only letters, numbers, or hyphens.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid recovery email address.'];
    if (strlen($password) < 8 || strlen($password) > 256) return ['ok' => false, 'error' => 'Password must be between 8 and 256 characters.'];
    if ($inviteCode === '' || strlen($inviteCode) > 256) return ['ok' => false, 'error' => 'A VAAK PDS invite code is required.'];

    ap_bsky_migrate();
    $handle = $handleLocal . '.bsky.mkultra.monster';
    $res = ap_bsky_xrpc(AP_BSKY_VAAK_PDS, 'com.atproto.server.createAccount', 'POST', null, [
        'email' => $email,
        'handle' => $handle,
        'password' => $password,
        'inviteCode' => $inviteCode,
    ], null, 15);
    if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not create the VAAK Bluesky account.')];
    }
    ap_bsky_mark_pds_invite_used($inviteCode);
    $j = $res['json'];
    $access = (string) ($j['accessJwt'] ?? '');
    $refresh = (string) ($j['refreshJwt'] ?? '');
    $did = (string) ($j['did'] ?? '');
    $actualHandle = (string) ($j['handle'] ?? $handle);
    if ($access === '' || $refresh === '' || $did === '') return ['ok' => false, 'error' => 'PDS account response was missing session tokens.'];
    $accessEnc = ap_auth_secret_encrypt($access);
    $refreshEnc = ap_auth_secret_encrypt($refresh);
    if ($accessEnc === '' || $refreshEnc === '') return ['ok' => false, 'error' => 'Could not encrypt the new Bluesky session.'];
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_sessions (owner_user_id, handle, did, pds_host, access_jwt_enc, refresh_jwt_enc, connected_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$ownerUserId, $actualHandle, $did, AP_BSKY_VAAK_PDS, $accessEnc, $refreshEnc, gmdate('c'), gmdate('c')]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] create account session save: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The PDS account was created, but VAAK could not save its connection. Contact the operator before retrying.'];
    }
    $sync = ap_bsky_sync_profile_from_vaak($ownerUserId);
    $carried = ap_bsky_follow_carry_enqueue($ownerUserId, $did);
    return [
        'ok' => true,
        'handle' => $actualHandle,
        'did' => $did,
        'profile_synced' => !empty($sync['ok']),
        'profile_sync_error' => empty($sync['ok']) ? (string) ($sync['error'] ?? '') : '',
        'carried_follows' => $carried,
    ];
}

/**
 * Whether this user's VAAK follows carry over to Bluesky (follows of local
 * accounts that have a VAAK Bluesky account, now and when they make one).
 * On for every account; a row in bsky_follow_mirror_optout (ATmosphere
 * setting) turns it off. Before the deploy migration
 * api/migrations/20261221_bsky_follow_mirror_optout_postgres.sql runs, this
 * reads as on.
 */
function ap_bsky_follow_carry_enabled(int $ownerUserId): bool
{
    if ($ownerUserId < 1) return false;
    try {
        $st = ap_db()->prepare('SELECT 1 FROM bsky_follow_mirror_optout WHERE owner_user_id = ? LIMIT 1');
        $st->execute([$ownerUserId]);
        return $st->fetchColumn() === false;
    } catch (Throwable $e) {
        return true;
    }
}

/** @return array{ok:bool,error?:string} */
function ap_bsky_follow_carry_set(int $ownerUserId, bool $enabled): array
{
    if ($ownerUserId < 1) return ['ok' => false, 'error' => 'Not signed in'];
    try {
        $db = ap_db();
        if ($enabled) {
            $db->prepare('DELETE FROM bsky_follow_mirror_optout WHERE owner_user_id = ?')->execute([$ownerUserId]);
        } else {
            $db->prepare('INSERT INTO bsky_follow_mirror_optout (owner_user_id, disabled_at) VALUES (?, ?) ON CONFLICT (owner_user_id) DO NOTHING')
                ->execute([$ownerUserId, gmdate('c')]);
        }
        return ['ok' => true];
    } catch (Throwable $e) {
        error_log('[ap-bsky] follow carry setting: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'This setting is not available until the next deploy migration runs.'];
    }
}

/**
 * A VAAK user just created a Bluesky account with $did. Queue a Bluesky
 * follow of it for each local VAAK follower who has Bluesky connected and
 * has not switched it off. The follows go through ap_action_queue so the account creation
 * request never waits on other users' PDS writes, and failures retry.
 *
 * @return int follows queued
 */
function ap_bsky_follow_carry_enqueue(int $newOwnerUserId, string $did): int
{
    $did = trim($did);
    if ($newOwnerUserId < 1 || !str_starts_with($did, 'did:')) return 0;
    if (!function_exists('ap_action_queue_enqueue')) require_once __DIR__ . '/ap-action-queue.php';
    try {
        $db = ap_db();
        $st = $db->prepare('SELECT actor_id FROM ap_users WHERE id = ? LIMIT 1');
        $st->execute([$newOwnerUserId]);
        $actorId = rtrim((string) ($st->fetchColumn() ?: ''), '/');
        if ($actorId === '') return 0;
        // Accepted local followers only; pending requests live in ap_follow_requests.
        $st = $db->prepare(
            "SELECT DISTINCT u.id, s.did
             FROM followers f
             JOIN ap_users u ON u.actor_id = f.actor_id OR u.actor_id || '/' = f.actor_id
             JOIN bsky_sessions s ON s.owner_user_id = u.id
             WHERE (f.owner_actor_id = ? OR f.owner_actor_id = ?)
               AND u.id <> ? AND u.disabled_at IS NULL"
        );
        $st->execute([$actorId, $actorId . '/', $newOwnerUserId]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[ap-bsky] follow carry lookup: ' . $e->getMessage());
        return 0;
    }
    $queued = 0;
    foreach ($rows ?: [] as $row) {
        $followerId = (int) ($row['id'] ?? 0);
        if ($followerId < 1 || (string) ($row['did'] ?? '') === $did || !ap_bsky_follow_carry_enabled($followerId)) continue;
        $q = ap_action_queue_enqueue($followerId, 'bsky', 'follow', $did, true, ['actor' => $did, 'source' => 'local_follow_carry']);
        if (!empty($q['ok'])) $queued++;
    }
    return $queued;
}

/**
 * Keep this user's Bluesky follows in step with their VAAK follows of local
 * accounts that have a Bluesky account (bsky_sessions). On for every
 * account, like the creation-time carry above; the ATmosphere setting
 * turns both off (ap_bsky_follow_carry_enabled).
 *
 * Follows a twin DID when the user follows its VAAK account and no queue row
 * says otherwise. A user's own Bluesky unfollow of that DID (a queue row with
 * desired_state 0 that this mirror did not write) is respected. Unfollows only
 * undo follows that the mirror or the carry queued, so a follow made by hand
 * on Bluesky is never removed. Writes go through ap_action_queue (retries).
 *
 * @return array{follow:int,unfollow:int}
 */
function ap_bsky_follow_mirror_reconcile(int $ownerUserId): array
{
    $out = ['follow' => 0, 'unfollow' => 0];
    if ($ownerUserId < 1 || !ap_bsky_follow_carry_enabled($ownerUserId)) return $out;
    $session = ap_bsky_session_row($ownerUserId);
    $ownDid = trim((string) ($session['did'] ?? ''));
    if (!str_starts_with($ownDid, 'did:')) return $out;
    if (!function_exists('ap_action_queue_enqueue')) require_once __DIR__ . '/ap-action-queue.php';
    try {
        $db = ap_db();
        $st = $db->prepare('SELECT actor_id FROM ap_users WHERE id = ? LIMIT 1');
        $st->execute([$ownerUserId]);
        $actorId = rtrim((string) ($st->fetchColumn() ?: ''), '/');
        if ($actorId === '') return $out;
        $st = $db->prepare(
            "SELECT DISTINCT s.did
             FROM following f
             JOIN ap_users u ON u.actor_id = f.actor_id OR u.actor_id || '/' = f.actor_id
             JOIN bsky_sessions s ON s.owner_user_id = u.id
             WHERE (f.owner_actor_id = ? OR f.owner_actor_id = ?)
               AND u.id <> ? AND u.disabled_at IS NULL
               AND COALESCE(f.follow_state, 'accepted') NOT IN ('pending', 'rejected')"
        );
        $st->execute([$actorId, $actorId . '/', $ownerUserId]);
        $wanted = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $did) {
            $did = trim((string) $did);
            if (str_starts_with($did, 'did:') && $did !== $ownDid) $wanted[$did] = true;
        }
        $st = $db->prepare(
            "SELECT target_key, desired_state, payload_json FROM ap_action_queue
             WHERE owner_user_id = ? AND platform = 'bsky' AND action_kind = 'follow'"
        );
        $st->execute([$ownerUserId]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[ap-bsky] follow mirror lookup: ' . $e->getMessage());
        return $out;
    }
    $queued = [];
    foreach ($rows ?: [] as $row) {
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        $queued[(string) $row['target_key']] = [
            'on' => !empty($row['desired_state']),
            'ours' => in_array((string) ($payload['source'] ?? ''), ['local_follow_mirror', 'local_follow_carry'], true),
        ];
    }
    foreach ($wanted as $did => $_) {
        $q = $queued[$did] ?? null;
        if ($q !== null && ($q['on'] || !$q['ours'])) continue;
        $res = ap_action_queue_enqueue($ownerUserId, 'bsky', 'follow', $did, true, ['actor' => $did, 'source' => 'local_follow_mirror']);
        if (!empty($res['ok']) && empty($res['coalesced'])) $out['follow']++;
    }
    foreach ($queued as $did => $q) {
        if (!$q['on'] || !$q['ours'] || isset($wanted[$did]) || !str_starts_with($did, 'did:')) continue;
        $res = ap_action_queue_enqueue($ownerUserId, 'bsky', 'follow', $did, false, ['actor' => $did, 'source' => 'local_follow_mirror']);
        if (!empty($res['ok']) && empty($res['coalesced'])) $out['unfollow']++;
    }
    return $out;
}

/** Run the follow mirror for every active account with Bluesky connected (opted-out ones return at once). */
function ap_bsky_follow_mirror_reconcile_all(): array
{
    $out = ['owners' => 0, 'follow' => 0, 'unfollow' => 0];
    try {
        $ids = ap_db()->query(
            'SELECT s.owner_user_id FROM bsky_sessions s
             JOIN ap_users u ON u.id = s.owner_user_id
             WHERE u.disabled_at IS NULL ORDER BY s.owner_user_id'
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return $out;
    }
    foreach ($ids ?: [] as $id) {
        $r = ap_bsky_follow_mirror_reconcile((int) $id);
        $out['owners']++;
        $out['follow'] += $r['follow'];
        $out['unfollow'] += $r['unfollow'];
    }
    return $out;
}

/**
 * A local account's VAAK follow of $targetActorId changed. When the target is
 * a local account, bring the follower's Bluesky follows in step right away.
 * Never throws: follow bookkeeping must not fail because of the mirror.
 */
function ap_bsky_follow_mirror_after_local_change(string $ownerActorId, string $targetActorId): void
{
    $host = strtolower((string) (parse_url($targetActorId, PHP_URL_HOST) ?: ''));
    if ($host !== 'mkultra.monster' || !function_exists('ap_db_owner_user_id_for_actor')) return;
    try {
        // The queue opens its own transaction; inside a caller's one the
        // periodic pass in the action queue worker picks this up instead.
        if (ap_db()->inTransaction()) return;
        $uid = ap_db_owner_user_id_for_actor($ownerActorId);
        if ($uid > 0) ap_bsky_follow_mirror_reconcile($uid);
    } catch (Throwable $e) {
        error_log('[ap-bsky] follow mirror: ' . $e->getMessage());
    }
}

/**
 * Mastodon API follow/unfollow (Ice Cubes, bots) of a Bluesky account.
 * Returns handled=false when $actor is not a Bluesky ref, or is a Bridgy
 * bsky.brid.gy actor and Bluesky is not connected (then the ActivityPub
 * follow works). A plain Bluesky account with Bluesky not connected is
 * handled with an error, since ActivityPub can't reach it. The write goes
 * through ap_action_queue like the web Follow button, so it retries.
 *
 * @return array{handled:bool,ok?:bool,error?:string}
 */
function ap_bsky_masto_api_follow(int $ownerUserId, string $actor, bool $want): array
{
    $actor = rtrim(trim($actor), '/');
    if ($actor === '' || !ap_bsky_is_profile_ref($actor)) return ['handled' => false];
    $connected = $ownerUserId > 0 && is_array(ap_bsky_session_row($ownerUserId));
    if (!$connected) {
        if (str_starts_with($actor, 'https://bsky.brid.gy/')) return ['handled' => false];
        return ['handled' => true, 'ok' => false, 'error' => 'Connect Bluesky in VAAK settings first'];
    }
    if (!function_exists('ap_action_queue_enqueue')) require_once __DIR__ . '/ap-action-queue.php';
    $did = ap_bsky_resolve_target_did($actor, $ownerUserId);
    $target = is_string($did) && str_starts_with($did, 'did:') ? $did : $actor;
    $q = ap_action_queue_enqueue($ownerUserId, 'bsky', 'follow', $target, $want, ['actor' => $target, 'source' => 'masto_api']);
    return empty($q['ok'])
        ? ['handled' => true, 'ok' => false, 'error' => (string) ($q['error'] ?? 'Could not queue the Bluesky follow')]
        : ['handled' => true, 'ok' => true];
}

/** Read the local PDS admin credentials without exposing them to callers. */
function ap_bsky_pds_admin_config(): array
{
    $path = '/etc/mkultra/vaak-pds.env';
    $cfg = [];
    if (is_readable($path)) {
        foreach (preg_split("/\r\n|\n|\r/", (string) @file_get_contents($path)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            $cfg[$key] = trim($value, " \t\"'");
        }
    }
    return $cfg;
}

/** Issue a single-use invite from the VAAK PDS admin API. */
function ap_bsky_create_pds_invite(?int $ownerUserId = null): array
{
    $cfg = ap_bsky_pds_admin_config();
    $password = (string) ($cfg['PDS_ADMIN_PASSWORD'] ?? '');
    if ($password === '') return ['ok' => false, 'error' => 'PDS invite generation is not configured yet.'];
    $ch = curl_init(AP_BSKY_VAAK_PDS . '/xrpc/com.atproto.server.createInviteCode');
    if ($ch === false) return ['ok' => false, 'error' => 'Could not initialize the PDS connection.'];
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['useCount' => 1], JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_USERPWD => 'admin:' . $password,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 8,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($json) || empty($json['code'])) {
        $detail = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : '';
        return ['ok' => false, 'error' => $detail !== '' ? $detail : ('PDS invite generation failed' . ($status > 0 ? ' (HTTP ' . $status . ')' : ($err !== '' ? ': ' . $err : '.')))];
    }
    $code = (string) $json['code'];
    if ($ownerUserId !== null && $ownerUserId > 0) {
        try {
            ap_db()->prepare('INSERT INTO ap_pds_invites (owner_user_id, code, created_at) VALUES (?, ?, ?) ON CONFLICT (code) DO NOTHING')
                ->execute([$ownerUserId, $code, ap_db_now()]);
        } catch (Throwable $e) {
            error_log('[ap-bsky] invite ledger save: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'code' => $code];
}

/**
 * Return a user's issued PDS invites and reconcile one-time use with the PDS.
 * The short admin request is limited to this page and never runs in feeds.
 */
function ap_bsky_pds_invites_for_user(int $ownerUserId): array
{
    if ($ownerUserId < 1) return [];
    try {
        $st = ap_db()->prepare('SELECT id, code, created_at, used_at FROM ap_pds_invites WHERE owner_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 50');
        $st->execute([$ownerUserId]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[ap-bsky] invite ledger read: ' . $e->getMessage());
        return [];
    }
    if (!$rows) return [];
    $cfg = ap_bsky_pds_admin_config();
    $password = (string) ($cfg['PDS_ADMIN_PASSWORD'] ?? '');
    if ($password === '') return $rows;
    $ch = curl_init(AP_BSKY_VAAK_PDS . '/xrpc/com.atproto.server.getInviteCodes?limit=500');
    if ($ch === false) return $rows;
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERPWD => 'admin:' . $password,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => 3,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    $remote = [];
    foreach ((is_array($json) ? ($json['codes'] ?? []) : []) as $item) {
        if (!is_array($item) || empty($item['code'])) continue;
        $remote[(string) $item['code']] = $item;
    }
    if (!$remote) return $rows;
    foreach ($rows as &$row) {
        if (!empty($row['used_at'])) continue;
        $item = $remote[(string) ($row['code'] ?? '')] ?? null;
        $uses = is_array($item) ? ($item['uses'] ?? []) : [];
        $usedAt = is_array($uses) && !empty($uses[0]['usedAt']) ? (string) $uses[0]['usedAt'] : '';
        if ($usedAt === '' && is_array($item) && array_key_exists('available', $item) && !$item['available']) {
            $usedAt = ap_db_now();
        }
        if ($usedAt !== '') {
            try {
                ap_db()->prepare('UPDATE ap_pds_invites SET used_at = ? WHERE id = ? AND used_at IS NULL')->execute([$usedAt, (int) $row['id']]);
                $row['used_at'] = $usedAt;
            } catch (Throwable $e) {
                error_log('[ap-bsky] invite ledger status save: ' . $e->getMessage());
            }
        }
    }
    unset($row);
    return $rows;
}

function ap_bsky_mark_pds_invite_used(string $code): void
{
    $code = trim($code);
    if ($code === '') return;
    try {
        ap_db()->prepare('UPDATE ap_pds_invites SET used_at = COALESCE(used_at, ?) WHERE code = ?')->execute([ap_db_now(), $code]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] invite ledger use save: ' . $e->getMessage());
    }
}

/**
 * @return array{ok:bool,error?:string,access?:string}
 */
/**
 * True when a JWT is missing/unreadable or past exp (with a small skew).
 * Used to refresh before createRecord instead of posting with a dead access token.
 */
function ap_bsky_jwt_expired(?string $jwt, int $skewSec = 60): bool
{
    $jwt = is_string($jwt) ? trim($jwt) : '';
    if ($jwt === '' || !str_contains($jwt, '.')) {
        return true;
    }
    $parts = explode('.', $jwt);
    if (count($parts) < 2) {
        return true;
    }
    $payload = $parts[1];
    $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
    $json = base64_decode(strtr($payload, '-_', '+/'), true);
    if (!is_string($json) || $json === '') {
        return true;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['exp'])) {
        return true;
    }
    $exp = (int) $data['exp'];
    return $exp <= (time() + max(0, $skewSec));
}

/**
 * Auth errors that mean the stored Bluesky login is dead (password reset, revoked
 * refresh token, etc.) — clear the session so Profile shows reconnect.
 */
function ap_bsky_auth_error_is_fatal(?string $message): bool
{
    $m = strtolower(trim((string) $message));
    if ($m === '') {
        return false;
    }
    return str_contains($m, 'expired')
        || str_contains($m, 'invalidtoken')
        || str_contains($m, 'invalid token')
        || str_contains($m, 'token has been revoked')
        || str_contains($m, 'authenticationrequired')
        || str_contains($m, 'unauthorized');
}

function ap_bsky_access_token(int $ownerUserId, bool $forceRefresh = false, int $timeoutSec = 6): array
{
    if (!function_exists('ap_auth_secret_decrypt') || !function_exists('ap_auth_secret_encrypt')) {
        require_once __DIR__ . '/ap-auth.php';
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $access = ap_auth_secret_decrypt((string) ($row['access_jwt_enc'] ?? ''));
    $refresh = ap_auth_secret_decrypt((string) ($row['refresh_jwt_enc'] ?? ''));
    if (!is_string($refresh) || $refresh === '') {
        ap_bsky_disconnect($ownerUserId);
        return ['ok' => false, 'error' => 'Session expired — reconnect Bluesky in Profile'];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $accessOk = is_string($access) && $access !== '' && !ap_bsky_jwt_expired($access);
    if (!$forceRefresh && $accessOk) {
        ap_bsky_access_owner_register($access, $ownerUserId, (string) ($row['did'] ?? ''));
        return ['ok' => true, 'access' => $access];
    }
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    $timeoutSec = ap_bsky_effective_timeout($timeoutSec);
    if ($timeoutSec < 1) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    // refreshSession: Authorization = refreshJwt, POST with NO body
    // (PDS returns 400 "body provided when none was expected" if we send {}).
    $ch = curl_init($pds . '/xrpc/com.atproto.server.refreshSession');
    if ($ch === false) {
        return ['ok' => false, 'error' => 'Refresh failed'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => min(AP_BSKY_CONNECT_TIMEOUT, $timeoutSec),
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $refresh,
            'Accept: application/json',
            'User-Agent: ' . vaak_user_agent('Bluesky'),
            'Content-Length: 0',
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($j)) {
        $msg = is_array($j) ? (string) ($j['message'] ?? $j['error'] ?? '') : '';
        $errCode = is_array($j) ? (string) ($j['error'] ?? '') : '';
        $combined = trim($errCode . ' ' . $msg);
        // Password reset / revoked refresh — drop the zombie "Connected" row.
        if ($status === 401 || ap_bsky_auth_error_is_fatal($combined) || ap_bsky_jwt_expired($refresh, 0)) {
            ap_bsky_disconnect($ownerUserId);
            return [
                'ok' => false,
                'error' => 'Bluesky login expired (password reset or revoked session) — reconnect in Profile',
            ];
        }
        return [
            'ok' => false,
            'error' => $msg !== ''
                ? ('Session refresh failed: ' . $msg)
                : 'Session expired — reconnect Bluesky in Profile',
        ];
    }
    $newAccess = (string) ($j['accessJwt'] ?? '');
    $newRefresh = (string) ($j['refreshJwt'] ?? $refresh);
    if ($newAccess === '') {
        ap_bsky_disconnect($ownerUserId);
        return ['ok' => false, 'error' => 'Session expired — reconnect Bluesky in Profile'];
    }
    $accessEnc = ap_auth_secret_encrypt($newAccess);
    $refreshEnc = ap_auth_secret_encrypt($newRefresh);
    try {
        $st = ap_db()->prepare(
            'UPDATE bsky_sessions SET access_jwt_enc = ?, refresh_jwt_enc = ?, handle = COALESCE(NULLIF(?, \'\'), handle), updated_at = ? WHERE owner_user_id = ?'
        );
        $st->execute([
            $accessEnc,
            $refreshEnc,
            (string) ($j['handle'] ?? ''),
            gmdate('c'),
            $ownerUserId,
        ]);
    } catch (Throwable $e) {
        // still return token even if persist fails
    }
    ap_bsky_access_owner_register($newAccess, $ownerUserId, (string) ($row['did'] ?? ''));
    return ['ok' => true, 'access' => $newAccess];
}

/**
 * Hosts to try for feed reads, in order.
 * Custom PDSes often reject / aren't accepted by public.api.bsky.app JWTs, but
 * proxy AppView themselves — so prefer the account's PDS first for those.
 *
 * @return list<string>
 */
function ap_bsky_feed_hosts(string $pdsHost): array
{
    $pdsHost = rtrim($pdsHost, '/');
    $hosts = [];
    $isBskySocial = $pdsHost === 'https://bsky.social'
        || str_ends_with(parse_url($pdsHost, PHP_URL_HOST) ?: '', '.bsky.social');
    if (!$isBskySocial && $pdsHost !== '') {
        $hosts[] = $pdsHost;
    }
    $hosts[] = AP_BSKY_PUBLIC_API;
    if ($isBskySocial && $pdsHost !== '' && !in_array($pdsHost, $hosts, true)) {
        $hosts[] = $pdsHost;
    }
    return array_values(array_unique($hosts));
}

/**
 * @return array{ok:bool,error?:string,feed?:list<array>,cursor?:?string}
 */
function ap_bsky_get_timeline(int $ownerUserId, int $limit = 40, ?string $cursor = null): array
{
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        // One forced refresh before giving up
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $query = ['limit' => max(1, min(50, $limit))];
    if (is_string($cursor) && $cursor !== '') {
        $query['cursor'] = $cursor;
    }
    $lastErr = 'Timeline fetch failed';
    $res = null;
    foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
        $attempt = ap_bsky_xrpc($apiHost, 'app.bsky.feed.getTimeline', 'GET', $query, null, (string) $tok['access'], 6);
        if (($attempt['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true, 4);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $attempt = ap_bsky_xrpc($apiHost, 'app.bsky.feed.getTimeline', 'GET', $query, null, (string) $tok['access'], 6);
        }
        if (!empty($attempt['ok']) && is_array($attempt['json'] ?? null)) {
            $res = $attempt;
            break;
        }
        $lastErr = (string) ($attempt['error'] ?? $lastErr);
    }
    if ($res === null) {
        return ['ok' => false, 'error' => $lastErr];
    }
    $j = $res['json'];
    $feed = is_array($j['feed'] ?? null) ? $j['feed'] : [];
    $next = isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null;

    // Brand-new PDS accounts often have an empty home timeline (no follows yet).
    // Surface the user's own posts so the tab isn't a dead empty state.
    if ($feed === [] && ($cursor === null || $cursor === '')) {
        $own = ap_bsky_get_author_feed($ownerUserId, $limit, null);
        if (!empty($own['ok']) && !empty($own['feed'])) {
            return $own + ['source' => 'author'];
        }
    }

    return ['ok' => true, 'feed' => $feed, 'cursor' => $next, 'source' => 'home'];
}

/**
 * Author feed (own posts). Used as empty-Following fallback and for its pagination
 * (author cursors are not valid on getTimeline).
 *
 * @return array{ok:bool,error?:string,feed?:list<array>,cursor?:?string,source?:string}
 */
function ap_bsky_get_author_feed(int $ownerUserId, int $limit = 40, ?string $cursor = null, ?string $actor = null): array
{
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Not connected'];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $handle = (string) ($row['handle'] ?? '');
    $did = ap_bsky_session_did($row);
    $actor = is_string($actor) && trim($actor) !== '' ? trim($actor) : ($handle !== '' ? $handle : $did);
    if ($actor === '') {
        return ['ok' => false, 'error' => 'Missing Bluesky actor'];
    }
    // posts_and_author_threads: roots + replies on the author's own threads
    // (catches Bluesky self-thread continuations that posts_no_replies would drop).
    $query = [
        'actor' => $actor,
        'limit' => max(1, min(50, $limit)),
        'filter' => 'posts_and_author_threads',
    ];
    if (is_string($cursor) && $cursor !== '') {
        $query['cursor'] = $cursor;
    }
    $lastErr = 'Author feed failed';
    foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
        $af = ap_bsky_xrpc(
            $apiHost,
            'app.bsky.feed.getAuthorFeed',
            'GET',
            $query,
            null,
            (string) $tok['access'],
            12
        );
        if (($af['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $af = ap_bsky_xrpc(
                $apiHost,
                'app.bsky.feed.getAuthorFeed',
                'GET',
                $query,
                null,
                (string) $tok['access'],
                12
            );
        }
        if (!empty($af['ok']) && is_array($af['json'] ?? null)) {
            $feed = is_array($af['json']['feed'] ?? null) ? $af['json']['feed'] : [];
            ap_bsky_index_feed_items($feed, $ownerUserId, count($feed));
            ap_bsky_import_own_feed_as_local($ownerUserId, $feed);
            // Drop durable cache rows in this page's window that AppView no longer returns.
            $authorDid = $did;
            if (!str_starts_with($actor, 'did:')) {
                foreach ($feed as $feedItem) {
                    if (!is_array($feedItem)) {
                        continue;
                    }
                    $p = is_array($feedItem['post'] ?? null) ? $feedItem['post'] : [];
                    $ad = trim((string) ($p['author']['did'] ?? ''));
                    if (str_starts_with($ad, 'did:')) {
                        $authorDid = $ad;
                        break;
                    }
                }
                if (!str_starts_with($authorDid, 'did:') && function_exists('ap_bsky_resolve_handle_did')) {
                    $resolved = ap_bsky_resolve_handle_did(ltrim($actor, '@'), $ownerUserId);
                    if (is_string($resolved) && str_starts_with($resolved, 'did:')) {
                        $authorDid = $resolved;
                    }
                }
            } else {
                $authorDid = $actor;
            }
            if (str_starts_with($authorDid, 'did:')) {
                ap_bsky_reconcile_author_cache_deletes($authorDid, $feed, $ownerUserId);
            }
            return [
                'ok' => true,
                'feed' => $feed,
                'cursor' => isset($af['json']['cursor']) && is_string($af['json']['cursor'])
                    ? $af['json']['cursor']
                    : null,
                'source' => 'author',
            ];
        }
        $lastErr = (string) ($af['error'] ?? $lastErr);
    }
    return ['ok' => false, 'error' => $lastErr];
}

/**
 * Upsert inbound/outbound AP↔AT link for Wafrn-style dedupe.
 */
function ap_bsky_post_links_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
        if ($driver === 'pgsql') {
            $have = function_exists('ap_schema_has_table')
                ? ap_schema_has_table(ap_db(), 'bsky_post_links')
                : (bool) ap_db()->query(
                    "SELECT EXISTS (
                        SELECT 1 FROM information_schema.tables
                        WHERE table_schema = current_schema() AND table_name = 'bsky_post_links'
                     )"
                )->fetchColumn();
            if (!$have) {
                ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_post_links (
    bsky_uri TEXT PRIMARY KEY,
    bsky_cid TEXT,
    fediverse_id TEXT,
    ap_object_id TEXT,
    seen_at TEXT NOT NULL
)
SQL);
                try {
                    ap_db()->exec('CREATE INDEX IF NOT EXISTS idx_bsky_post_links_fedi ON bsky_post_links (fediverse_id)');
                    if (function_exists('ap_schema_remember_index')) {
                        ap_schema_remember_index(ap_db(), 'idx_bsky_post_links_fedi');
                    }
                } catch (Throwable $e) {
                    // ignore
                }
                if (function_exists('ap_schema_remember_table')) {
                    ap_schema_remember_table(ap_db(), 'bsky_post_links');
                }
            }
        } else {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_post_links (
    bsky_uri TEXT PRIMARY KEY,
    bsky_cid TEXT,
    fediverse_id TEXT,
    ap_object_id TEXT,
    seen_at TEXT NOT NULL
)
SQL);
        }
    } catch (Throwable $e) {
        // ops may provision
    }
}

/**
 * @return array{bsky_uri:string,bsky_cid:?string,fediverse_id:?string,ap_object_id:?string}|null
 */
function ap_bsky_post_link_upsert(
    string $bskyUri,
    ?string $bskyCid = null,
    ?string $fediverseId = null,
    ?string $apObjectId = null
): ?array {
    $bskyUri = trim($bskyUri);
    if (!str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    ap_bsky_post_links_migrate();
    $fediverseId = is_string($fediverseId) && str_starts_with($fediverseId, 'https://') ? $fediverseId : null;
    $apObjectId = is_string($apObjectId) && str_starts_with($apObjectId, 'https://') ? $apObjectId : $fediverseId;
    $cid = is_string($bskyCid) && $bskyCid !== '' ? $bskyCid : null;
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_post_links (bsky_uri, bsky_cid, fediverse_id, ap_object_id, seen_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (bsky_uri) DO UPDATE SET
               bsky_cid = COALESCE(excluded.bsky_cid, bsky_post_links.bsky_cid),
               fediverse_id = COALESCE(excluded.fediverse_id, bsky_post_links.fediverse_id),
               ap_object_id = COALESCE(excluded.ap_object_id, bsky_post_links.ap_object_id),
               seen_at = excluded.seen_at'
        );
        $st->execute([$bskyUri, $cid, $fediverseId, $apObjectId, gmdate('c')]);
        return [
            'bsky_uri' => $bskyUri,
            'bsky_cid' => $cid,
            'fediverse_id' => $fediverseId,
            'ap_object_id' => $apObjectId,
        ];
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_link_upsert: ' . $e->getMessage());
        return null;
    }
}

/**
 * @return array{bsky_uri:string,bsky_cid:?string,fediverse_id:?string,ap_object_id:?string}|null
 */
function ap_bsky_post_link_by_uri(string $bskyUri): ?array
{
    $bskyUri = trim($bskyUri);
    if (!str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    ap_bsky_post_links_migrate();
    try {
        $st = ap_db()->prepare('SELECT * FROM bsky_post_links WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$bskyUri]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @return array{bsky_uri:string,bsky_cid:?string,fediverse_id:?string,ap_object_id:?string}|null
 */
function ap_bsky_post_link_by_fedi(string $fediverseId): ?array
{
    $fediverseId = rtrim(trim($fediverseId), '/');
    if ($fediverseId === '' || !str_starts_with($fediverseId, 'https://')) {
        return null;
    }
    ap_bsky_post_links_migrate();
    try {
        // Prefer the thread root when several long-post segments share one note id.
        $st = ap_db()->prepare(
            'SELECT l.*
             FROM bsky_post_links l
             LEFT JOIN bsky_posts p ON p.bsky_uri = l.bsky_uri
             WHERE l.fediverse_id = ? OR l.fediverse_id = ? OR l.ap_object_id = ? OR l.ap_object_id = ?
             ORDER BY CASE
               WHEN p.reply_root IS NULL OR p.reply_root = \'\' OR p.reply_root = p.bsky_uri THEN 0
               ELSE 1
             END ASC, l.seen_at ASC NULLS LAST
             LIMIT 1'
        );
        $st->execute([$fediverseId, $fediverseId . '/', $fediverseId, $fediverseId . '/']);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Record dual-publish markers from a Bluesky feed post (inbound dedupe).
 *
 * @param array<string,mixed> $post
 */
function ap_bsky_index_feed_post_links(array $post): void
{
    $uri = trim((string) ($post['uri'] ?? ''));
    if (!str_starts_with($uri, 'at://')) {
        return;
    }
    $cid = trim((string) ($post['cid'] ?? ''));
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    $fedi = trim((string) ($record['fediverseId'] ?? ''));
    if ($fedi === '' && isset($record['fediverse_id'])) {
        $fedi = trim((string) $record['fediverse_id']);
    }
    ap_bsky_post_link_upsert($uri, $cid !== '' ? $cid : null, $fedi !== '' ? $fedi : null, null);
}

/** Max plain text stored for a cached Bluesky post (mirrors events.summary cap). */
const AP_BSKY_POST_TEXT_MAX = 4000;
/** Ages (seconds) at which the delete sweep re-asks AppView about a post. */
const AP_BSKY_GONE_CHECK_POINTS = [300, 1800, 10800, 43200, 129600];
/** Posts older than this are no longer swept (48 h). */
const AP_BSKY_GONE_SWEEP_WINDOW = 172800;
/** Posts asked about per sweep (getPosts takes 25 URIs per call). */
const AP_BSKY_GONE_SWEEP_BATCH = 100;

function ap_bsky_posts_migrate(?PDO $db = null): void
{
    static $doneByConnection = [];
    $db ??= ap_db();
    $connectionKey = spl_object_id($db);
    if (isset($doneByConnection[$connectionKey])) {
        return;
    }
    $doneByConnection[$connectionKey] = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver($db) : 'sqlite';
        if ($driver === 'pgsql') {
            $have = function_exists('ap_schema_has_table')
                ? ap_schema_has_table($db, 'bsky_posts')
                : (bool) $db->query(
                    "SELECT EXISTS (
                        SELECT 1 FROM information_schema.tables
                        WHERE table_schema = current_schema() AND table_name = 'bsky_posts'
                     )"
                )->fetchColumn();
            if (!$have) {
                $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_posts (
    bsky_uri TEXT PRIMARY KEY,
    bsky_cid TEXT,
    author_did TEXT NOT NULL,
    author_handle TEXT,
    author_display TEXT,
    author_avatar TEXT,
    indexed_at TEXT,
    published_at TEXT,
    text TEXT NOT NULL DEFAULT '',
    embed_json TEXT,
    reply_parent TEXT,
    reply_root TEXT,
    like_count INTEGER,
    repost_count INTEGER,
    reply_count INTEGER,
    quote_count INTEGER,
    reason_json TEXT,
    raw_json TEXT,
    owner_user_id BIGINT,
    seen_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
                try {
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_author_idx ON bsky_posts (author_did, indexed_at DESC)');
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_seen ON bsky_posts (seen_at)');
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_owner_idx ON bsky_posts (owner_user_id, indexed_at DESC)');
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_lower_handle ON bsky_posts (lower(author_handle))');
                    $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_reply_root ON bsky_posts (reply_root)');
                    if (function_exists('ap_schema_remember_index')) {
                        ap_schema_remember_index($db, 'idx_bsky_posts_author_idx');
                        ap_schema_remember_index($db, 'idx_bsky_posts_seen');
                        ap_schema_remember_index($db, 'idx_bsky_posts_owner_idx');
                        ap_schema_remember_index($db, 'idx_bsky_posts_lower_handle');
                        ap_schema_remember_index($db, 'idx_bsky_posts_reply_root');
                    }
                } catch (Throwable $e) {
                    // ignore
                }
                if (function_exists('ap_schema_remember_table')) {
                    ap_schema_remember_table($db, 'bsky_posts');
                }
            } else {
                foreach ([
                    'idx_bsky_posts_lower_handle' => 'CREATE INDEX IF NOT EXISTS idx_bsky_posts_lower_handle ON bsky_posts (lower(author_handle))',
                    'idx_bsky_posts_reply_root' => 'CREATE INDEX IF NOT EXISTS idx_bsky_posts_reply_root ON bsky_posts (reply_root)',
                ] as $indexName => $indexSql) {
                    if (function_exists('ap_schema_has_index') && ap_schema_has_index($db, $indexName)) {
                        continue;
                    }
                    try {
                        $db->exec($indexSql);
                        if (function_exists('ap_schema_remember_index')) {
                            ap_schema_remember_index($db, $indexName);
                        }
                    } catch (Throwable $e) {
                        // ignore
                    }
                }
            }
        } else {
            $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_posts (
    bsky_uri TEXT PRIMARY KEY,
    bsky_cid TEXT,
    author_did TEXT NOT NULL,
    author_handle TEXT,
    author_display TEXT,
    author_avatar TEXT,
    indexed_at TEXT,
    published_at TEXT,
    text TEXT NOT NULL DEFAULT '',
    embed_json TEXT,
    reply_parent TEXT,
    reply_root TEXT,
    like_count INTEGER,
    repost_count INTEGER,
    reply_count INTEGER,
    quote_count INTEGER,
    reason_json TEXT,
    raw_json TEXT,
    owner_user_id INTEGER,
    seen_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
            $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_lower_handle ON bsky_posts (lower(author_handle))');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_posts_reply_root ON bsky_posts (reply_root)');
        }
        ap_bsky_post_observations_migrate($db);
        ap_bsky_post_gone_migrate($db);
    } catch (Throwable $e) {
        // ops may provision
    }
}

/**
 * Remembered Bluesky deletes and the delete-check state for posts by
 * accounts no VAAK user follows.
 *
 * bsky_post_gone keeps every URI a Jetstream delete commit named. Record
 * keys are never reused, so a remembered URI can never be a live post
 * again; without it, an AppView or author-feed read that raced the delete
 * wrote the post back and nothing ever removed it a second time.
 *
 * bsky_post_gone_checks holds when the delete sweep last asked AppView
 * about a post Jetstream does not cover (see ap_bsky_gone_sweep).
 */
function ap_bsky_post_gone_migrate(?PDO $db = null): void
{
    static $doneByConnection = [];
    $db ??= ap_db();
    $connectionKey = spl_object_id($db);
    if (isset($doneByConnection[$connectionKey])) {
        return;
    }
    $doneByConnection[$connectionKey] = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver($db) : 'sqlite';
        $ready = $driver === 'pgsql'
            && function_exists('ap_schema_has_table')
            && ap_schema_has_table($db, 'bsky_post_gone')
            && ap_schema_has_table($db, 'bsky_post_gone_checks');
        if ($ready) {
            return;
        }
        $db->exec('CREATE TABLE IF NOT EXISTS bsky_post_gone (
            bsky_uri TEXT PRIMARY KEY,
            deleted_at TEXT NOT NULL
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_post_gone_deleted ON bsky_post_gone (deleted_at)');
        $db->exec('CREATE TABLE IF NOT EXISTS bsky_post_gone_checks (
            bsky_uri TEXT PRIMARY KEY,
            checked_at TEXT NOT NULL
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_post_gone_checks_at ON bsky_post_gone_checks (checked_at)');
        if ($driver === 'pgsql' && function_exists('ap_schema_remember_table')) {
            ap_schema_remember_table($db, 'bsky_post_gone');
            ap_schema_remember_table($db, 'bsky_post_gone_checks');
            if (function_exists('ap_schema_remember_index')) {
                ap_schema_remember_index($db, 'idx_bsky_post_gone_deleted');
                ap_schema_remember_index($db, 'idx_bsky_post_gone_checks_at');
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post gone migration failed: ' . $e->getMessage());
    }
}

/** Remember a Bluesky post its author deleted (Jetstream delete commit). */
function ap_bsky_post_gone_remember(string $uri): void
{
    $uri = trim($uri);
    if (!str_starts_with($uri, 'at://') || !str_contains($uri, '/app.bsky.feed.post/')) {
        return;
    }
    try {
        ap_bsky_post_gone_migrate();
        ap_db()->prepare('INSERT INTO bsky_post_gone (bsky_uri, deleted_at) VALUES (?, ?) ON CONFLICT (bsky_uri) DO NOTHING')
            ->execute([$uri, gmdate('c')]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] post gone remember: ' . $e->getMessage());
    }
}

/** True when a Jetstream delete already named this post. */
function ap_bsky_post_is_gone(string $uri): bool
{
    $uri = trim($uri);
    if (!str_starts_with($uri, 'at://')) {
        return false;
    }
    try {
        ap_bsky_post_gone_migrate();
        $st = ap_db()->prepare('SELECT 1 FROM bsky_post_gone WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$uri]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * True when a delete check for a post published at $published is due: the
 * newest check point it has passed came after its last check.
 */
function ap_bsky_gone_check_due(int $published, ?int $checkedAt, int $now): bool
{
    $age = $now - $published;
    if ($age < 0 || $age > AP_BSKY_GONE_SWEEP_WINDOW) {
        return false;
    }
    $due = null;
    foreach (AP_BSKY_GONE_CHECK_POINTS as $point) {
        if ($age >= $point) {
            $due = $point;
        }
    }
    if ($due === null) {
        return false;
    }
    return $checkedAt === null || $checkedAt < $published + $due;
}

/**
 * Track which connected VAAK accounts have observed a canonical Bluesky post.
 *
 * The post body is intentionally shared in bsky_posts.  This relation keeps
 * owner-specific discovery semantics without copying the same post once per
 * connected account.
 */
function ap_bsky_post_observations_migrate(?PDO $db = null): void
{
    static $doneByConnection = [];
    $db ??= ap_db();
    $connectionKey = spl_object_id($db);
    if (isset($doneByConnection[$connectionKey])) {
        return;
    }
    $doneByConnection[$connectionKey] = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver($db) : 'sqlite';
        $idType = $driver === 'pgsql' ? 'BIGINT' : 'INTEGER';
        $observationsReady = $driver === 'pgsql'
            && function_exists('ap_schema_has_table')
            && function_exists('ap_schema_has_index')
            && ap_schema_has_table($db, 'bsky_post_observations')
            && ap_schema_has_index($db, 'idx_bsky_post_observations_owner_time');
        if (!$observationsReady) {
            $db->exec("CREATE TABLE IF NOT EXISTS bsky_post_observations (
                bsky_uri TEXT NOT NULL,
                owner_user_id {$idType} NOT NULL,
                first_seen_at TEXT NOT NULL,
                last_seen_at TEXT NOT NULL,
                PRIMARY KEY (bsky_uri, owner_user_id)
            )");
            $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_post_observations_owner_time ON bsky_post_observations (owner_user_id, last_seen_at DESC)');
            if ($driver === 'pgsql' && function_exists('ap_schema_remember_table')) {
                ap_schema_remember_table($db, 'bsky_post_observations');
                ap_schema_remember_index($db, 'idx_bsky_post_observations_owner_time');
            }
        }
        // Live ingest records rows via ap_bsky_post_observation_touch. CLI
        // maintenance only fills posts seen inside the fresh window, in batches,
        // and does not rewrite an observation that was bumped recently.
        if (PHP_SAPI === 'cli') {
            ap_bsky_post_observations_refresh($db);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post observations migration failed: ' . $e->getMessage());
    }
}

/** How long an observation stays fresh before last_seen_at may be rewritten. */
function ap_bsky_observation_fresh_seconds(): int
{
    return 600;
}

function ap_bsky_observation_stamp(int $unix): string
{
    return gmdate('c', $unix);
}

/**
 * Insert or bump one observation.
 *
 * Repeat ingest inside the fresh window does not rewrite the row, so the
 * owner/time index is not maintained for a no-op touch. first_seen_at is
 * kept on conflict.
 */
function ap_bsky_post_observation_touch(string $bskyUri, int $ownerUserId, ?PDO $db = null): void
{
    if ($ownerUserId < 1 || !str_starts_with($bskyUri, 'at://')) {
        return;
    }
    $db ??= ap_db();
    ap_bsky_post_observations_migrate($db);
    $nowUnix = time();
    $now = ap_bsky_observation_stamp($nowUnix);
    $cutoff = ap_bsky_observation_stamp($nowUnix - ap_bsky_observation_fresh_seconds());
    try {
        $st = $db->prepare(
            'INSERT INTO bsky_post_observations (bsky_uri, owner_user_id, first_seen_at, last_seen_at)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE
             SET last_seen_at = excluded.last_seen_at
             WHERE bsky_post_observations.last_seen_at < ?'
        );
        $st->execute([$bskyUri, $ownerUserId, $now, $now, $cutoff]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] post observation touch failed: ' . $e->getMessage());
    }
}

/**
 * One batch of the owned-post observation sync.
 *
 * Only posts seen inside the fresh window are candidates. Rows whose
 * last_seen_at is still inside that window are left alone. The conflict
 * WHERE drops a write that lost the race and became fresh.
 *
 * @return array{written:int,scanned:int,cursor:string}
 */
function ap_bsky_post_observations_refresh_batch(PDO $db, string $afterUri, int $limit, ?int $nowUnix = null): array
{
    $nowUnix ??= time();
    $limit = max(1, min(500, $limit));
    $now = ap_bsky_observation_stamp($nowUnix);
    $cutoff = ap_bsky_observation_stamp($nowUnix - ap_bsky_observation_fresh_seconds());
    $sql = 'INSERT INTO bsky_post_observations (bsky_uri, owner_user_id, first_seen_at, last_seen_at)
        SELECT p.bsky_uri, p.owner_user_id, COALESCE(p.seen_at, ?), COALESCE(p.seen_at, ?)
        FROM bsky_posts p
        WHERE p.owner_user_id IS NOT NULL
          AND p.seen_at >= ?
          AND p.bsky_uri > ?
          AND NOT EXISTS (
            SELECT 1 FROM bsky_post_observations o
            WHERE o.bsky_uri = p.bsky_uri
              AND o.owner_user_id = p.owner_user_id
              AND o.last_seen_at >= ?
          )
        ORDER BY p.bsky_uri
        LIMIT ?
        ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE
        SET last_seen_at = excluded.last_seen_at
        WHERE bsky_post_observations.last_seen_at < excluded.last_seen_at
          AND bsky_post_observations.last_seen_at < ?
        RETURNING bsky_uri';
    $st = $db->prepare($sql);
    $st->bindValue(1, $now);
    $st->bindValue(2, $now);
    $st->bindValue(3, $cutoff);
    $st->bindValue(4, $afterUri);
    $st->bindValue(5, $cutoff);
    $st->bindValue(6, $limit, PDO::PARAM_INT);
    $st->bindValue(7, $cutoff);
    $st->execute();
    $uris = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) {
        $uri = (string) $uri;
        if ($uri !== '') {
            $uris[] = $uri;
        }
    }
    if ($uris === []) {
        return ['written' => 0, 'scanned' => 0, 'cursor' => $afterUri];
    }
    sort($uris, SORT_STRING);
    return [
        'written' => count($uris),
        'scanned' => count($uris),
        'cursor' => $uris[count($uris) - 1],
    ];
}

/**
 * Walk recent owned posts in batches. Stops when a batch is short, so a quiet
 * database is one small statement instead of a rewrite of every owned post.
 */
function ap_bsky_post_observations_refresh(?PDO $db = null, int $batchSize = 200, int $maxBatches = 5, ?int $nowUnix = null): int
{
    $db ??= ap_db();
    $batchSize = max(1, min(500, $batchSize));
    $maxBatches = max(1, min(20, $maxBatches));
    $written = 0;
    $cursor = '';
    for ($i = 0; $i < $maxBatches; $i++) {
        $step = ap_bsky_post_observations_refresh_batch($db, $cursor, $batchSize, $nowUnix);
        $written += (int) $step['written'];
        if ($step['scanned'] < $batchSize || $step['cursor'] === $cursor) {
            break;
        }
        $cursor = (string) $step['cursor'];
    }
    return $written;
}

/** Return connected VAAK owners who follow or own a Bluesky DID. */
function ap_bsky_jetstream_observer_ids(string $did, ?PDO $db = null): array
{
    $did = trim($did);
    if (!str_starts_with($did, 'did:')) return [];
    $db ??= ap_db();
    $owners = [];
    try {
        $st = $db->prepare("SELECT DISTINCT owner_user_id FROM bsky_graph_sync WHERE kind = 'follow' AND target_did = ?
            UNION SELECT owner_user_id FROM bsky_sessions WHERE did = ?");
        $st->execute([$did, $did]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $owner) {
            $owner = (int) $owner;
            if ($owner > 0) $owners[$owner] = true;
        }
    } catch (Throwable $e) {
        // The stream is optional; a missing relationship cache must not stop it.
    }
    return array_keys($owners);
}

/**
 * Session owners of this DID. Observers who follow the account are not owners
 * and must not receive this account's posts, likes, or follows as their own.
 *
 * @return list<int>
 */
function ap_bsky_jetstream_own_session_owners(string $did, ?PDO $db = null): array
{
    $did = trim($did);
    if (!str_starts_with($did, 'did:')) {
        return [];
    }
    $db ??= ap_db();
    try {
        $st = $db->prepare('SELECT owner_user_id FROM bsky_sessions WHERE did = ?');
        $st->execute([$did]);
        $owners = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $owner) {
            $owner = (int) $owner;
            if ($owner > 0) {
                $owners[$owner] = true;
            }
        }
        return array_keys($owners);
    } catch (Throwable $e) {
        return [];
    }
}

/** vaakOrigin on a local note, or an empty string when the note is not imported. */
function ap_bsky_imported_note_origin(string $noteId): string
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '' || !str_starts_with($noteId, 'https://')) {
        return '';
    }
    try {
        $st = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $raw = $st->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        $doc = json_decode($raw, true);
        return is_array($doc) ? (string) ($doc['object']['vaakOrigin'] ?? '') : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Remove a Bluesky-origin local note without an ActivityPub Delete.
 * VAAK-origin mirrors are left for the federating delete path.
 *
 * @return array{ok:bool,skipped?:bool,retracted?:bool}
 */
function ap_bsky_retract_imported_note(int $ownerUserId, string $noteId): array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($ownerUserId < 1 || $noteId === '' || ap_bsky_imported_note_origin($noteId) !== 'bluesky') {
        return ['ok' => true, 'skipped' => true];
    }
    $removed = false;
    $statements = [
        'DELETE FROM outbox_notes WHERE id = ? OR id = ?',
        'DELETE FROM masto_statuses WHERE note_id = ? OR note_id = ?',
        'DELETE FROM bsky_crossposts WHERE note_id = ? OR note_id = ?',
        'DELETE FROM bsky_post_links WHERE fediverse_id = ? OR fediverse_id = ? OR ap_object_id = ? OR ap_object_id = ?',
    ];
    foreach ($statements as $sql) {
        try {
            $st = ap_db()->prepare($sql);
            if (substr_count($sql, '?') === 4) {
                $st->execute([$noteId, $noteId . '/', $noteId, $noteId . '/']);
            } else {
                $st->execute([$noteId, $noteId . '/']);
            }
            if ($st->rowCount() > 0) {
                $removed = true;
            }
        } catch (Throwable $e) {
            // A deployment may not have every optional map table.
        }
    }
    // Bluesky-origin removal does not federate. Notifications that point at
    // the local note still have to disappear with it.
    if (function_exists('ap_mention_soft_delete')) {
        ap_mention_soft_delete($noteId);
    }
    if (function_exists('ap_events_mark_object_deleted')) {
        ap_events_mark_object_deleted($noteId);
    }
    return ['ok' => true, 'retracted' => $removed];
}

/**
 * Copy one of our own AppView commits into VAAK without ActivityPub delivery.
 * Posts, replies, quotes, and media use the existing local import. Reposts,
 * likes, follows, and unlikes enqueue the account sync workers. A profile
 * edit refreshes the Bluesky actor cache only. Blocks, mutes, and text edits
 * of an already imported post are not applied here.
 *
 * @param array<string,mixed> $commit
 * @return array{ok:bool,actions:list<string>}
 */
function ap_bsky_jetstream_backfill_own(string $did, string $collection, string $action, string $uri, array $commit): array
{
    $actions = [];
    try {
        $owners = ap_bsky_jetstream_own_session_owners($did);
        if ($owners === []) {
            return ['ok' => true, 'actions' => []];
        }
        $record = is_array($commit['record'] ?? null) ? $commit['record'] : [];
        if ($collection === 'app.bsky.feed.post' && $action === 'create') {
            $post = [
                'uri' => $uri,
                'cid' => (string) ($commit['cid'] ?? ''),
                'author' => ['did' => $did],
                'record' => $record,
            ];
            $embed = is_array($record['embed'] ?? null) ? $record['embed'] : null;
            if ($embed !== null && function_exists('ap_bsky_record_embed_view')) {
                $view = ap_bsky_record_embed_view($embed, $did);
                if (is_array($view)) {
                    $post['embed'] = $view;
                }
            }
            foreach ($owners as $owner) {
                if (!function_exists('ap_bsky_import_own_post_as_local')) {
                    continue;
                }
                ap_bsky_import_own_post_as_local((int) $owner, $post);
                $actions[] = 'import_post';
            }
        } elseif ($collection === 'app.bsky.feed.post' && $action === 'delete') {
            foreach ($owners as $owner) {
                $note = function_exists('ap_bsky_local_note_id_for_at_uri')
                    ? ap_bsky_local_note_id_for_at_uri($uri, (int) $owner, false)
                    : null;
                if (!is_string($note) || $note === '') {
                    continue;
                }
                ap_bsky_retract_imported_note((int) $owner, $note);
                $actions[] = 'retract_post';
            }
        } elseif ($collection === 'app.bsky.feed.repost' && ($action === 'create' || $action === 'delete')) {
            $subject = is_array($record['subject'] ?? null) ? trim((string) ($record['subject']['uri'] ?? '')) : '';
            foreach ($owners as $owner) {
                if ($subject !== '' && function_exists('ap_bsky_own_repost_profile_sync')) {
                    ap_bsky_own_repost_profile_sync((int) $owner, $subject, $action === 'create');
                    $actions[] = $action === 'create' ? 'repost_sync' : 'repost_undo';
                }
                if (function_exists('ap_bsky_background_sync_enqueue')) {
                    ap_bsky_background_sync_enqueue((int) $owner, 'reposts', true);
                    $actions[] = 'repost_refresh';
                }
            }
        } elseif ($collection === 'app.bsky.feed.like' && ($action === 'create' || $action === 'delete')) {
            foreach ($owners as $owner) {
                if (!function_exists('ap_bsky_background_sync_enqueue')) {
                    continue;
                }
                ap_bsky_background_sync_enqueue((int) $owner, 'favourites', true);
                $actions[] = $action === 'delete' ? 'unlike_refresh' : 'like_refresh';
            }
        } elseif ($collection === 'app.bsky.graph.follow' && ($action === 'create' || $action === 'delete')) {
            foreach ($owners as $owner) {
                if (!function_exists('ap_bsky_follow_sync_enqueue')) {
                    continue;
                }
                ap_bsky_follow_sync_enqueue((int) $owner, null, true);
                $actions[] = $action === 'delete' ? 'unfollow_refresh' : 'follow_refresh';
            }
        } elseif ($collection === 'app.bsky.actor.profile' && ($action === 'create' || $action === 'update')) {
            foreach ($owners as $owner) {
                if (!function_exists('ap_bsky_actor_refresh_enqueue')) {
                    continue;
                }
                ap_bsky_actor_refresh_enqueue((int) $owner, $did, true);
                $actions[] = 'profile_refresh';
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] jetstream own backfill failed');
        return ['ok' => false, 'actions' => $actions];
    }
    return ['ok' => true, 'actions' => $actions];
}

/** Ingest one filtered Jetstream commit into the shared canonical cache. */
function ap_bsky_jetstream_ingest_event(array $event): array
{
    $did = trim((string) ($event['did'] ?? ''));
    $commit = is_array($event['commit'] ?? null) ? $event['commit'] : [];
    $collection = trim((string) ($commit['collection'] ?? ''));
    $action = trim((string) ($commit['operation'] ?? $commit['action'] ?? ''));
    $rkey = trim((string) ($commit['rkey'] ?? ''));
    if (!str_starts_with($did, 'did:') || $collection === '' || $rkey === '') {
        return ['ok' => false, 'ignored' => true, 'error' => 'Invalid Jetstream commit'];
    }
    // Wafrn Asks on Bluesky come from the asks-only stream (any DID).
    if ($collection === 'net.wafrn.feed.ask') {
        if (!function_exists('ap_ask_bsky_ingest_commit')) {
            require_once __DIR__ . '/ap-asks.php';
        }
        $askRecord = is_array($commit['record'] ?? null) ? $commit['record'] : [];
        $askResult = ap_ask_bsky_ingest_commit($did, $action, $rkey, $askRecord);
        if (!empty($askResult['ok']) && empty($askResult['stored']) && empty($askResult['removed'])) {
            $askResult['ignored'] = true;
        }
        return $askResult;
    }
    $uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
    $owners = ap_bsky_jetstream_observer_ids($did);
    // Own AppView commits land in VAAK here. The import and sync workers do
    // not enqueue ActivityPub delivery.
    ap_bsky_jetstream_backfill_own($did, $collection, $action, $uri, $commit);
    if ($collection === 'app.bsky.feed.post' && $action === 'create') {
        $record = is_array($commit['record'] ?? null) ? $commit['record'] : [];
        $post = [
            'uri' => $uri,
            'cid' => (string) ($commit['cid'] ?? ''),
            'author' => ['did' => $did],
            'record' => $record,
        ];
        ap_bsky_post_upsert_from_feed_item($post, null);
        foreach ($owners as $owner) {
            ap_bsky_post_observation_touch($uri, (int) $owner);
            if (function_exists('ap_bsky_actor_refresh_enqueue')) {
                ap_bsky_actor_refresh_enqueue((int) $owner, $did, true);
            }
        }
        // Media and cached quotes paint from the record; queue the AppView view
        // for labels and quotes that were not cached.
        $recEmbedType = (string) ($record['embed']['$type'] ?? '');
        if (ap_bsky_record_embed_looks_media(is_array($record['embed'] ?? null) ? $record['embed'] : null)
            || $recEmbedType === 'app.bsky.embed.record') {
            ap_bsky_post_preview_warm_enqueue($uri, (int) ($owners[0] ?? 0));
        }
        return ['ok' => true, 'type' => 'post', 'owners' => count($owners)];
    }
    if ($action === 'delete' && $collection === 'app.bsky.feed.like' && function_exists('ap_mention_soft_delete_at_uri')) {
        ap_mention_soft_delete_at_uri($uri);
    }
    if ($action === 'delete' && $collection === 'app.bsky.graph.follow' && function_exists('ap_notification_dismiss_follow_object')) {
        ap_notification_dismiss_follow_object($uri);
    }
    if ($action === 'delete' && ($collection === 'app.bsky.feed.post' || $collection === 'app.bsky.feed.repost')) {
        ap_bsky_tombstone_uri($uri, null, $collection === 'app.bsky.feed.post');
        try {
            ap_db()->prepare('DELETE FROM bsky_post_observations WHERE bsky_uri = ?')->execute([$uri]);
        } catch (Throwable $e) { /* optional relation cleanup */ }
        return ['ok' => true, 'type' => 'delete', 'owners' => count($owners)];
    }
    // Reposts/likes/follows still reconcile through the account-scoped workers;
    // enqueue recent author refreshes for observers without blocking the stream.
    if ($collection === 'app.bsky.feed.repost' && $action === 'create') {
        foreach ($owners as $owner) ap_bsky_author_feed_refresh_enqueue((int) $owner, $did, 60);
    }
    return ['ok' => true, 'ignored' => true, 'owners' => count($owners)];
}

/**
 * Bluesky label values that should blur media like Fediverse "sensitive".
 *
 * @return list<string>
 */
function ap_bsky_sensitive_label_vals(): array
{
    return [
        'porn',
        'sexual',
        'nudity',
        'graphic-media',
        'sexual-cartoon',
        'sexual-figurative',
        'nsfw',
        'self-harm',
        'sensitive',
    ];
}

/**
 * Compact label list from PostView labels or record selfLabels.
 *
 * @param mixed $labels
 * @return list<array{val:string,src?:string}>
 */
function ap_bsky_compact_label_list(mixed $labels): array
{
    if (!is_array($labels)) {
        return [];
    }
    // selfLabels: { $type, values: [ {val}, ... ] }
    if (isset($labels['values']) && is_array($labels['values'])) {
        $labels = $labels['values'];
    }
    $out = [];
    $seen = [];
    foreach ($labels as $lab) {
        $val = '';
        $src = '';
        if (is_array($lab)) {
            $val = strtolower(trim((string) ($lab['val'] ?? '')));
            $src = trim((string) ($lab['src'] ?? ''));
        } elseif (is_string($lab)) {
            $val = strtolower(trim($lab));
        }
        if ($val === '' || isset($seen[$val])) {
            continue;
        }
        $seen[$val] = true;
        $row = ['val' => $val];
        if ($src !== '') {
            $row['src'] = $src;
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * All label vals on a PostView-shaped post (top-level + record self-labels +
 * the author's account labels). A viewRecord (quoted post) keeps its record
 * under `value`.
 *
 * @param array<string,mixed> $post
 * @return list<string>
 */
function ap_bsky_post_label_vals(array $post): array
{
    $vals = [];
    foreach (ap_bsky_compact_label_list($post['labels'] ?? null) as $lab) {
        $vals[] = (string) ($lab['val'] ?? '');
    }
    $record = is_array($post['record'] ?? null) ? $post['record'] : (is_array($post['value'] ?? null) ? $post['value'] : []);
    foreach (ap_bsky_compact_label_list($record['labels'] ?? ($record['selfLabels'] ?? null)) as $lab) {
        $vals[] = (string) ($lab['val'] ?? '');
    }
    // Bluesky moderation labels whole accounts (e.g. `porn`) as well as posts;
    // such an author's posts often carry no post label of their own.
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    foreach (ap_bsky_compact_label_list($author['labels'] ?? null) as $lab) {
        $vals[] = (string) ($lab['val'] ?? '');
    }
    $vals = array_values(array_filter(array_unique($vals), static fn(string $v): bool => $v !== ''));
    return $vals;
}

/**
 * True while a post's stored labels may predate Bluesky moderation: labels
 * never read from AppView, or read before the 2 min / 30 min points the Rust
 * label re-check (thin_media_warm) uses. Posts older than 2 h are settled.
 *
 * @param array<string,mixed> $post
 */
function ap_bsky_post_labels_stale(array $post, ?int $now = null): bool
{
    $now ??= time();
    $created = strtotime((string) ($post['record']['createdAt'] ?? $post['indexedAt'] ?? ''));
    if ($created === false) {
        return false;
    }
    $age = $now - $created;
    if ($age < 0 || $age > 7200) {
        return false;
    }
    $at = $post['vaak_labels_at'] ?? null;
    if (!is_int($at)) {
        return true;
    }
    $due = $age >= 1800 ? 1800 : ($age >= 120 ? 120 : null);
    return $due !== null && $at < $created + $due;
}

/**
 * True when a Bluesky post carries adult/graphic moderation labels.
 *
 * @param array<string,mixed> $post
 */
function ap_bsky_post_is_sensitive(array $post): bool
{
    $sens = array_fill_keys(ap_bsky_sensitive_label_vals(), true);
    foreach (ap_bsky_post_label_vals($post) as $val) {
        if (isset($sens[$val])) {
            return true;
        }
    }
    return false;
}

/**
 * Compact embed projection for cache (images / external / quote stub).
 *
 * @param array<string,mixed>|null $embed
 * @return array<string,mixed>|null
 */
function ap_bsky_embed_video_view(?array $embed): ?array
{
    if ($embed === null) {
        return null;
    }
    $type = (string) ($embed['$type'] ?? '');
    if (str_contains($type, 'recordWithMedia')) {
        $media = is_array($embed['media'] ?? null) ? $embed['media'] : null;
        if ($media === null) {
            return null;
        }
        if (is_array($media['video'] ?? null)) {
            return $media['video'];
        }
        if (str_contains((string) ($media['$type'] ?? ''), 'video')
            || isset($media['playlist']) || isset($media['thumbnail'])) {
            return $media;
        }
        return null;
    }
    if (!str_contains($type, 'video')) {
        return null;
    }
    if (is_array($embed['video'] ?? null)) {
        $inner = $embed['video'];
        if (isset($inner['playlist']) || isset($inner['thumbnail']) || isset($inner['url'])) {
            return $inner;
        }
    }
    return (isset($embed['playlist']) || isset($embed['thumbnail'])) ? $embed : null;
}

/** CID of a record blob ref (`ref.$link`, or the legacy `cid` form). */
function ap_bsky_blob_cid(mixed $blob): ?string
{
    if (!is_array($blob)) {
        return null;
    }
    $cid = $blob['ref']['$link'] ?? ($blob['cid'] ?? null);
    $cid = is_string($cid) ? trim($cid) : '';
    return preg_match('/^[A-Za-z0-9]{8,128}$/', $cid) ? $cid : null;
}

/**
 * AppView-shaped view of a record embed, built from its blob refs.
 *
 * Jetstream carries only the record, so its posts reach bsky_posts with no
 * view embed and no media URLs. Bluesky serves blobs from fixed CDN paths,
 * so the view can be rebuilt without an AppView call. Quoted records are left
 * out (they need the quoted post); the media half of recordWithMedia is kept.
 *
 * @param array<string,mixed>|null $recEmbed
 * @return array<string,mixed>|null
 */
function ap_bsky_record_embed_view(?array $recEmbed, string $did): ?array
{
    if (!is_array($recEmbed) || !preg_match('/^did:[a-z0-9]+:[A-Za-z0-9._:%-]+$/', $did)) {
        return null;
    }
    $type = (string) ($recEmbed['$type'] ?? '');
    $img = static fn(string $kind, string $cid): string
        => 'https://cdn.bsky.app/img/' . $kind . '/plain/' . $did . '/' . $cid . '@jpeg';
    if ($type === 'app.bsky.embed.images') {
        $images = [];
        foreach (is_array($recEmbed['images'] ?? null) ? array_slice($recEmbed['images'], 0, 4) : [] as $image) {
            $cid = is_array($image) ? ap_bsky_blob_cid($image['image'] ?? null) : null;
            if ($cid === null) {
                continue;
            }
            $images[] = [
                'thumb' => $img('feed_thumbnail', $cid),
                'fullsize' => $img('feed_fullsize', $cid),
                'alt' => (string) ($image['alt'] ?? ''),
            ];
        }
        return $images === [] ? null : ['$type' => 'app.bsky.embed.images#view', 'images' => $images];
    }
    if ($type === 'app.bsky.embed.video') {
        $cid = ap_bsky_blob_cid($recEmbed['video'] ?? null);
        if ($cid === null) {
            return null;
        }
        $base = 'https://video.bsky.app/watch/' . rawurlencode($did) . '/' . $cid;
        $view = [
            '$type' => 'app.bsky.embed.video#view',
            'cid' => $cid,
            'playlist' => $base . '/playlist.m3u8',
            'thumbnail' => $base . '/thumbnail.jpg',
            'alt' => (string) ($recEmbed['alt'] ?? ''),
        ];
        if (is_array($recEmbed['aspectRatio'] ?? null)) {
            $view['aspectRatio'] = $recEmbed['aspectRatio'];
        }
        return $view;
    }
    if ($type === 'app.bsky.embed.external' && is_array($recEmbed['external'] ?? null)) {
        $ext = $recEmbed['external'];
        $thumb = ap_bsky_blob_cid($ext['thumb'] ?? null);
        return [
            '$type' => 'app.bsky.embed.external#view',
            'external' => [
                'uri' => (string) ($ext['uri'] ?? ''),
                'title' => (string) ($ext['title'] ?? ''),
                'description' => (string) ($ext['description'] ?? ''),
                'thumb' => $thumb === null ? '' : $img('feed_thumbnail', $thumb),
            ],
        ];
    }
    if ($type === 'app.bsky.embed.recordWithMedia') {
        $media = ap_bsky_record_embed_view(is_array($recEmbed['media'] ?? null) ? $recEmbed['media'] : null, $did);
        $quote = ap_bsky_cached_quote_view((string) ($recEmbed['record']['record']['uri'] ?? ''));
        if ($media === null && $quote === null) {
            return null;
        }
        $view = ['$type' => 'app.bsky.embed.recordWithMedia#view'];
        if ($media !== null) {
            $view['media'] = $media;
        }
        if ($quote !== null) {
            $view['record'] = ['record' => $quote];
        }
        return $view;
    }
    if ($type === 'app.bsky.embed.record') {
        $quote = ap_bsky_cached_quote_view((string) ($recEmbed['record']['uri'] ?? ''));
        // An empty view still marks the row for the AppView warm scan.
        return ['$type' => 'app.bsky.embed.record#view'] + ($quote === null ? [] : ['record' => $quote]);
    }
    return null;
}

/**
 * viewRecord for a quoted post already in bsky_posts, with its own media
 * under `embeds` so the quote card paints it inside the quote.
 *
 * @return array<string,mixed>|null
 */
function ap_bsky_cached_quote_view(string $uri): ?array
{
    if (!preg_match('#^at://did:[^/]+/app\.bsky\.feed\.post/[A-Za-z0-9._:~-]+$#', $uri)) {
        return null;
    }
    try {
        $st = ap_db()->prepare('SELECT bsky_cid, author_did, author_handle, author_display, author_avatar,
            text, published_at, embed_json FROM bsky_posts WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$uri]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $view = [
        '$type' => 'app.bsky.embed.record#viewRecord',
        'uri' => $uri,
        'cid' => (string) ($row['bsky_cid'] ?? ''),
        'author' => [
            'did' => (string) ($row['author_did'] ?? ''),
            'handle' => (string) ($row['author_handle'] ?? ''),
            'displayName' => (string) ($row['author_display'] ?? ''),
            'avatar' => (string) ($row['author_avatar'] ?? ''),
        ],
        'value' => [
            '$type' => 'app.bsky.feed.post',
            'text' => (string) ($row['text'] ?? ''),
            'createdAt' => (string) ($row['published_at'] ?? ''),
        ],
    ];
    $embed = json_decode((string) ($row['embed_json'] ?? ''), true);
    if (is_array($embed) && $embed !== []) {
        $view['embeds'] = [$embed];
    }
    return $view;
}

/**
 * Compact cache embed rebuilt from a record embed, flagged `vaak_synth` so
 * render paths still queue the AppView fetch that brings moderation labels
 * and any quoted post that was not cached yet.
 *
 * @return array<string,mixed>|null
 */
function ap_bsky_record_embed_synth_compact(mixed $recEmbed, string $did): ?array
{
    $view = ap_bsky_record_embed_view(is_array($recEmbed) ? $recEmbed : null, $did);
    $compact = $view === null ? null : ap_bsky_post_embed_compact($view);
    if (!is_array($compact) || (count($compact) < 2 && !str_contains((string) ($compact['$type'] ?? ''), 'embed.record'))) {
        return null;
    }
    $compact['vaak_synth'] = true;
    return $compact;
}

/**
 * True for a record-built quote embed whose quoted post was not in bsky_posts
 * when it was made: `record#view` (or recordWithMedia) with no quoted record.
 */
function ap_bsky_synth_quote_missing(mixed $compact): bool
{
    if (!is_array($compact) || empty($compact['vaak_synth'])) {
        return false;
    }
    $type = (string) ($compact['$type'] ?? '');
    if (str_contains($type, 'recordWithMedia')) {
        return !is_array($compact['record']['record'] ?? null);
    }
    return str_contains($type, 'embed.record') && !is_array($compact['record'] ?? null);
}

function ap_bsky_post_embed_compact(?array $embed): ?array
{
    if ($embed === null) {
        return null;
    }
    $type = (string) ($embed['$type'] ?? '');
    $out = ['$type' => $type];
    if (str_contains($type, 'images') && is_array($embed['images'] ?? null)) {
        $imgs = [];
        foreach (array_slice($embed['images'], 0, 4) as $img) {
            if (!is_array($img)) {
                continue;
            }
            $thumb = (string) ($img['thumb'] ?? $img['fullsize'] ?? '');
            $full = (string) ($img['fullsize'] ?? $img['thumb'] ?? '');
            if (!str_starts_with($thumb, 'https://') && !str_starts_with($full, 'https://')) {
                continue;
            }
            $imgs[] = [
                'thumb' => str_starts_with($thumb, 'https://') ? $thumb : $full,
                'fullsize' => str_starts_with($full, 'https://') ? $full : $thumb,
                'alt' => (string) ($img['alt'] ?? ''),
            ];
        }
        if ($imgs !== []) {
            $out['images'] = $imgs;
        }
    }
    // AppView gallery#view uses items[] (viewImage), not images[].
    // Older compact only kept $type and dropped media on Home.
    if (str_contains($type, 'gallery') && is_array($embed['items'] ?? null)) {
        $imgs = [];
        $items = [];
        foreach (array_slice($embed['items'], 0, 4) as $img) {
            if (!is_array($img)) {
                continue;
            }
            $thumb = (string) ($img['thumbnail'] ?? $img['thumb'] ?? $img['fullsize'] ?? '');
            $full = (string) ($img['fullsize'] ?? $img['thumbnail'] ?? $img['thumb'] ?? '');
            if (!str_starts_with($thumb, 'https://') && !str_starts_with($full, 'https://')) {
                continue;
            }
            $norm = [
                'thumb' => str_starts_with($thumb, 'https://') ? $thumb : $full,
                'fullsize' => str_starts_with($full, 'https://') ? $full : $thumb,
                'thumbnail' => str_starts_with($thumb, 'https://') ? $thumb : $full,
                'alt' => (string) ($img['alt'] ?? ''),
                '$type' => 'app.bsky.embed.gallery#viewImage',
            ];
            if (is_array($img['aspectRatio'] ?? null)) {
                $norm['aspectRatio'] = [
                    'width' => (int) ($img['aspectRatio']['width'] ?? 0),
                    'height' => (int) ($img['aspectRatio']['height'] ?? 0),
                ];
            }
            $imgs[] = [
                'thumb' => $norm['thumb'],
                'fullsize' => $norm['fullsize'],
                'alt' => $norm['alt'],
            ];
            $items[] = $norm;
        }
        if ($items !== []) {
            $out['items'] = $items;
            // Also mirror as images so older media helpers keep working.
            if (empty($out['images'])) {
                $out['images'] = $imgs;
            }
        }
    }
    if (str_contains($type, 'external') && is_array($embed['external'] ?? null)) {
        $ext = $embed['external'];
        $out['external'] = [
            'uri' => (string) ($ext['uri'] ?? ''),
            'title' => (string) ($ext['title'] ?? ''),
            'description' => mb_substr((string) ($ext['description'] ?? ''), 0, 500),
            'thumb' => (is_string($ext['thumb'] ?? null) ? $ext['thumb'] : ''),
        ];
    }
    // AppView video#view puts playlist/thumbnail on the embed itself, not under `video`.
    $video = ap_bsky_embed_video_view($embed);
    if ($video !== null) {
        $playlist = (string) ($video['playlist'] ?? $video['url'] ?? '');
        $thumbnail = (string) ($video['thumbnail'] ?? $video['thumb'] ?? '');
        if (str_starts_with($playlist, 'https://') || str_starts_with($thumbnail, 'https://')) {
            $out['video'] = [
                'playlist' => str_starts_with($playlist, 'https://') ? $playlist : '',
                'thumbnail' => str_starts_with($thumbnail, 'https://') ? $thumbnail : '',
                'alt' => mb_substr((string) ($video['alt'] ?? ''), 0, 500),
            ];
            if (is_array($video['aspectRatio'] ?? null)) {
                $out['video']['aspectRatio'] = [
                    'width' => (int) ($video['aspectRatio']['width'] ?? 0),
                    'height' => (int) ($video['aspectRatio']['height'] ?? 0),
                ];
            }
        }
    }
    // Store quote embeds in a shape ap_bsky_quote_preview understands
    // (viewRecord with author + value.text), not a flat {text} stub.
    $compactViewRecord = static function (?array $rec): ?array {
        if (!is_array($rec)) {
            return null;
        }
        if (isset($rec['record']) && is_array($rec['record'])
            && (isset($rec['record']['author']) || isset($rec['record']['value']))) {
            $rec = $rec['record'];
        }
        // viewBlocked / viewNotFound / viewDetached carry no post. Rebuilding
        // them as a viewRecord left a hollow quote (DID as the name, no text)
        // that every painter drew as a real post. Keep the state instead.
        $recType = (string) ($rec['$type'] ?? '');
        if (str_contains($recType, 'Blocked') || str_contains($recType, 'NotFound') || str_contains($recType, 'Detached')) {
            $gone = ['$type' => $recType, 'uri' => (string) ($rec['uri'] ?? '')];
            foreach (['blocked', 'notFound', 'detached'] as $flag) {
                if (isset($rec[$flag])) {
                    $gone[$flag] = (bool) $rec[$flag];
                }
            }
            $goneDid = (string) ($rec['author']['did'] ?? '');
            if ($goneDid !== '') {
                $gone['author'] = ['did' => $goneDid];
            }
            return $gone;
        }
        $author = is_array($rec['author'] ?? null) ? $rec['author'] : [];
        $value = is_array($rec['value'] ?? null)
            ? $rec['value']
            : (is_array($rec['record'] ?? null) ? $rec['record'] : []);
        $text = trim((string) ($value['text'] ?? $rec['text'] ?? ''));
        if (mb_strlen($text) > 400) {
            $text = mb_substr($text, 0, 397) . '…';
        }
        $outRec = [
            '$type' => 'app.bsky.embed.record#viewRecord',
            'uri' => (string) ($rec['uri'] ?? ''),
            'cid' => (string) ($rec['cid'] ?? ''),
            'author' => [
                'did' => (string) ($author['did'] ?? ''),
                'handle' => (string) ($author['handle'] ?? ''),
                'displayName' => (string) ($author['displayName'] ?? ''),
                'avatar' => ap_bsky_avatar_public_url($author['avatar'] ?? null, (string) ($author['did'] ?? '')) ?? '',
            ],
            'value' => [
                '$type' => 'app.bsky.feed.post',
                'text' => $text,
                'createdAt' => (string) ($value['createdAt'] ?? $rec['indexedAt'] ?? ''),
            ],
        ];
        // Quoted NSFW posts keep their CW: moderation, self and account labels.
        $recLabels = ap_bsky_compact_label_list($rec['labels'] ?? null);
        if ($recLabels !== []) {
            $outRec['labels'] = $recLabels;
        }
        $selfLabels = ap_bsky_compact_label_list($value['labels'] ?? null);
        if ($selfLabels !== []) {
            $outRec['value']['labels'] = [
                '$type' => 'com.atproto.label.defs#selfLabels',
                'values' => $selfLabels,
            ];
        }
        $authorLabels = ap_bsky_compact_label_list($author['labels'] ?? null);
        if ($authorLabels !== []) {
            $outRec['author']['labels'] = $authorLabels;
        }
        // Keep quoted media so timeline quote blocks can show images/videos.
        $embedsOut = [];
        $srcEmbeds = is_array($rec['embeds'] ?? null) ? $rec['embeds'] : [];
        foreach ($srcEmbeds as $em) {
            if (!is_array($em)) {
                continue;
            }
            $c = ap_bsky_post_embed_compact($em);
            if (is_array($c)) {
                $embedsOut[] = $c;
            }
        }
        if ($embedsOut === [] && is_array($value['embed'] ?? null)) {
            $c = ap_bsky_post_embed_compact($value['embed']);
            if (is_array($c)) {
                $embedsOut[] = $c;
            }
        }
        if ($embedsOut !== []) {
            $outRec['embeds'] = $embedsOut;
        }
        return $outRec;
    };
    if (str_contains($type, 'recordWithMedia') && is_array($embed['media'] ?? null)) {
        $mediaCompact = ap_bsky_post_embed_compact($embed['media']);
        if ($mediaCompact !== null) {
            $out['media'] = $mediaCompact;
        }
        $viewRec = $compactViewRecord(
            is_array($embed['record']['record'] ?? null)
                ? $embed['record']['record']
                : (is_array($embed['record'] ?? null) ? $embed['record'] : null)
        );
        if ($viewRec !== null) {
            $out['record'] = ['record' => $viewRec];
        }
    } elseif (str_contains($type, 'embed.record') || str_contains($type, 'record#view')) {
        $viewRec = $compactViewRecord(
            is_array($embed['record'] ?? null) ? $embed['record'] : null
        );
        if ($viewRec !== null) {
            $out['record'] = $viewRec;
        }
    }
    return $out;
}

/**
 * Keep Bluesky rich-text facets that point at a real URL.
 *
 * The visible post text is often a shortened label (`bsky.app/profile/…` or
 * `host/path...`) with no scheme. The facet URI is the only correct href.
 * Byte offsets are into `$text` after an optional leading-whitespace shift.
 *
 * @param list<array<string,mixed>> $facets
 * @return list<array<string,mixed>>
 */
function ap_bsky_compact_facets(array $facets, string $text, int $byteShift = 0): array
{
    $max = strlen($text);
    $out = [];
    foreach ($facets as $facet) {
        if (!is_array($facet) || !is_array($facet['index'] ?? null)) {
            continue;
        }
        $start = (int) ($facet['index']['byteStart'] ?? -1) - $byteShift;
        $end = (int) ($facet['index']['byteEnd'] ?? -1) - $byteShift;
        if ($start < 0 || $end <= $start || $end > $max) {
            continue;
        }
        $featuresIn = is_array($facet['features'] ?? null) ? $facet['features'] : [];
        $features = [];
        foreach ($featuresIn as $feat) {
            if (!is_array($feat)) {
                continue;
            }
            $type = (string) ($feat['$type'] ?? '');
            if (str_contains($type, '#link')) {
                $uri = trim((string) ($feat['uri'] ?? ''));
                if (str_starts_with($uri, 'http') && !str_contains($uri, '...') && !str_contains($uri, '…')) {
                    $features[] = [
                        '$type' => 'app.bsky.richtext.facet#link',
                        'uri' => $uri,
                    ];
                }
            } elseif (str_contains($type, '#mention')) {
                $did = trim((string) ($feat['did'] ?? ''));
                if (str_starts_with($did, 'did:')) {
                    $features[] = [
                        '$type' => 'app.bsky.richtext.facet#mention',
                        'did' => $did,
                    ];
                }
            } elseif (str_contains($type, '#tag')) {
                $tag = trim((string) ($feat['tag'] ?? ''));
                if ($tag !== '') {
                    $features[] = [
                        '$type' => 'app.bsky.richtext.facet#tag',
                        'tag' => $tag,
                    ];
                }
            }
        }
        if ($features === []) {
            continue;
        }
        $out[] = [
            'index' => ['byteStart' => $start, 'byteEnd' => $end],
            'features' => $features,
        ];
    }
    return $out;
}

/**
 * Upsert a durable Bluesky post body from a FeedViewPost or PostView.
 *
 * @param array<string,mixed> $itemOrPost
 */
function ap_bsky_post_upsert_from_feed_item(array $itemOrPost, ?int $ownerUserId = null): void
{
    $post = is_array($itemOrPost['post'] ?? null) ? $itemOrPost['post'] : $itemOrPost;
    if (!is_array($post)) {
        return;
    }
    $uri = trim((string) ($post['uri'] ?? ''));
    if (!str_starts_with($uri, 'at://')) {
        return;
    }
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    $authorDid = trim((string) ($author['did'] ?? ''));
    if ($authorDid === '') {
        return;
    }
    ap_bsky_posts_migrate();
    // A read that raced the author's delete must not bring the post back.
    if (function_exists('ap_bsky_post_is_gone') && ap_bsky_post_is_gone($uri)) {
        return;
    }
    $avatarPublic = ap_bsky_avatar_public_url($author['avatar'] ?? null, $authorDid);
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    $originalText = (string) ($record['text'] ?? '');
    $leadBytes = strlen($originalText) - strlen(ltrim($originalText));
    $text = trim($originalText);
    $facetLimit = strlen($text);
    if (mb_strlen($text) > AP_BSKY_POST_TEXT_MAX) {
        $prefix = mb_substr($text, 0, AP_BSKY_POST_TEXT_MAX - 1);
        $facetLimit = strlen($prefix);
        $text = $prefix . '…';
    }
    $replyParent = null;
    $replyRoot = null;
    if (is_array($record['reply'] ?? null)) {
        $replyParent = isset($record['reply']['parent']['uri'])
            ? trim((string) $record['reply']['parent']['uri']) : null;
        $replyRoot = isset($record['reply']['root']['uri'])
            ? trim((string) $record['reply']['root']['uri']) : null;
    }
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    $embedCompact = ap_bsky_post_embed_compact($embed);
    $reason = is_array($itemOrPost['reason'] ?? null) ? $itemOrPost['reason'] : null;
    $now = gmdate('c');
    $indexedAt = trim((string) ($post['indexedAt'] ?? ''));
    if ($indexedAt === '') {
        $indexedAt = trim((string) ($record['createdAt'] ?? $now));
    }
    $publishedAt = trim((string) ($record['createdAt'] ?? $indexedAt));
    // Trimmed PostView for re-render (drop huge blobs).
    $raw = [
        'uri' => $uri,
        'cid' => (string) ($post['cid'] ?? ''),
        'author' => [
            'did' => $authorDid,
            'handle' => (string) ($author['handle'] ?? ''),
            'displayName' => (string) ($author['displayName'] ?? ''),
            'avatar' => $avatarPublic ?? '',
        ],
        'record' => [
            '$type' => (string) ($record['$type'] ?? 'app.bsky.feed.post'),
            'text' => $text,
            'createdAt' => $publishedAt,
        ],
        'embed' => $embedCompact,
        'indexedAt' => $indexedAt,
        'likeCount' => (int) ($post['likeCount'] ?? 0),
        'repostCount' => (int) ($post['repostCount'] ?? 0),
        'replyCount' => (int) ($post['replyCount'] ?? 0),
        'quoteCount' => (int) ($post['quoteCount'] ?? 0),
        'viewer' => is_array($post['viewer'] ?? null) ? $post['viewer'] : null,
        // Keep moderation labels so Gallery / CW can blur adult media.
        'labels' => ap_bsky_compact_label_list($post['labels'] ?? null),
    ];
    // AppView views carry indexedAt; Jetstream records do not. Moderation
    // labels often land seconds after a post is made, so the Rust label
    // re-check (thin_media_warm) fetches posts again when this stamp is
    // too close to the post's creation.
    if (trim((string) ($post['indexedAt'] ?? '')) !== '') {
        $raw['vaak_labels_at'] = time();
    }
    $authorLabels = ap_bsky_compact_label_list($author['labels'] ?? null);
    if ($authorLabels !== []) {
        $raw['author']['labels'] = $authorLabels;
    }
    if (isset($record['reply']) && is_array($record['reply'])) {
        $raw['record']['reply'] = $record['reply'];
    }
    // Keep record.embed (blob refs) so Jetstream-only rows can still signal
    // images/video/recordWithMedia and trigger AppView media repair.
    if (isset($record['embed']) && is_array($record['embed'])) {
        $raw['record']['embed'] = $record['embed'];
    }
    if (!empty($record['fediverseId'])) {
        $raw['record']['fediverseId'] = (string) $record['fediverseId'];
    }
    // Never clobber a hydrated AppView embed with a later Jetstream/thin upsert,
    // and never let any re-upsert wipe moderation labels already stored: a view
    // that lacks them (Jetstream replay, a cached copy, a feed read before the
    // labeler acted) would uncover an NSFW post. The Rust label re-check
    // replaces labels from AppView when they really change.
    try {
        $prev = ap_db()->prepare('SELECT embed_json, raw_json FROM bsky_posts WHERE bsky_uri = ? LIMIT 1');
        $prev->execute([$uri]);
        $prevRow = $prev->fetch(PDO::FETCH_ASSOC);
        if (is_array($prevRow)) {
            $prevRaw = json_decode((string) ($prevRow['raw_json'] ?? ''), true);
            if ($embedCompact === null) {
                $prevEmbed = json_decode((string) ($prevRow['embed_json'] ?? ''), true);
                if (!is_array($prevEmbed)) {
                    $prevEmbed = is_array($prevRaw['embed'] ?? null) ? $prevRaw['embed'] : null;
                }
                if (is_array($prevEmbed) && $prevEmbed !== []) {
                    $embedCompact = $prevEmbed;
                    $raw['embed'] = $prevEmbed;
                }
            }
            if (is_array($prevRaw) && ap_bsky_compact_label_list($author['labels'] ?? null) === []
                && is_array($prevRaw['author']['labels'] ?? null) && $prevRaw['author']['labels'] !== []) {
                $raw['author']['labels'] = $prevRaw['author']['labels'];
            }
            if (is_array($prevRaw) && is_array($prevRaw['labels'] ?? null)) {
                $seenVals = [];
                foreach ($raw['labels'] as $lab) {
                    if (is_array($lab) && isset($lab['val'])) {
                        $seenVals[strtolower((string) $lab['val'])] = true;
                    }
                }
                foreach ($prevRaw['labels'] as $lab) {
                    if (!is_array($lab)) {
                        continue;
                    }
                    $val = strtolower(trim((string) ($lab['val'] ?? '')));
                    if ($val === '' || isset($seenVals[$val])) {
                        continue;
                    }
                    $raw['labels'][] = $lab;
                    $seenVals[$val] = true;
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    // Jetstream posts have no view embed. Build the media URLs from the blob
    // refs so Home shows them before (or without) the AppView repair.
    if ($embedCompact === null) {
        $synth = ap_bsky_record_embed_synth_compact($record['embed'] ?? null, $authorDid);
        if ($synth !== null) {
            $embedCompact = $synth;
            $raw['embed'] = $synth;
            // A quote of a post VAAK has not cached yet has nothing to paint
            // until AppView sends the quoted record. Ask now: the thin scan
            // alone runs every few minutes, so a fresh quote showed bare.
            if (ap_bsky_synth_quote_missing($synth) && function_exists('ap_bsky_post_preview_warm_enqueue')) {
                try {
                    ap_bsky_post_preview_warm_enqueue($uri, (int) ($ownerUserId ?? 0));
                } catch (Throwable $e) {
                    // best-effort; the thin scan still picks the row up
                }
            }
        }
    }
    // Self-labels live on the record (composer shield); also fold into top-level labels.
    $selfLabels = ap_bsky_compact_label_list($record['labels'] ?? ($record['selfLabels'] ?? null));
    if ($selfLabels !== []) {
        $raw['record']['labels'] = [
            '$type' => 'com.atproto.label.defs#selfLabels',
            'values' => $selfLabels,
        ];
        $seenVals = [];
        foreach ($raw['labels'] as $lab) {
            if (is_array($lab) && isset($lab['val'])) {
                $seenVals[strtolower((string) $lab['val'])] = true;
            }
        }
        foreach ($selfLabels as $lab) {
            $val = strtolower((string) ($lab['val'] ?? ''));
            if ($val === '' || isset($seenVals[$val])) {
                continue;
            }
            $raw['labels'][] = $lab;
            $seenVals[$val] = true;
        }
    }
    $isNew = false;
    // Bluesky shortens link labels in `text` and keeps the real target on the
    // facet. Dropping facets made those labels plain, scheme-less, and unusable.
    $facetText = substr($text, 0, $facetLimit);
    $compactFacets = ap_bsky_compact_facets(
        is_array($record['facets'] ?? null) ? $record['facets'] : [],
        $facetText,
        $leadBytes
    );
    if ($compactFacets === [] && (str_contains($facetText, '...') || str_contains($facetText, '…'))) {
        try {
            $prevFacetSt = ap_db()->prepare('SELECT raw_json FROM bsky_posts WHERE bsky_uri = ? LIMIT 1');
            $prevFacetSt->execute([$uri]);
            $prevFacetJson = $prevFacetSt->fetchColumn();
            if (is_string($prevFacetJson) && $prevFacetJson !== '') {
                $prevFacetRaw = json_decode($prevFacetJson, true);
                $prevFacets = is_array($prevFacetRaw['record']['facets'] ?? null) ? $prevFacetRaw['record']['facets'] : [];
                $compactFacets = ap_bsky_compact_facets($prevFacets, $facetText, 0);
            }
        } catch (Throwable $e) {
            // A thin re-upsert can continue without facets.
        }
    }
    if ($compactFacets !== []) {
        $raw['record']['facets'] = $compactFacets;
    }
    try {
        $chk = ap_db()->prepare('SELECT 1 FROM bsky_posts WHERE bsky_uri = ? LIMIT 1');
        $chk->execute([$uri]);
        $isNew = !$chk->fetchColumn();
    } catch (Throwable $e) {
        $isNew = false;
    }
    try {
        $st = ap_db()->prepare(
            'INSERT INTO bsky_posts (
                bsky_uri, bsky_cid, author_did, author_handle, author_display, author_avatar,
                indexed_at, published_at, text, embed_json, reply_parent, reply_root,
                like_count, repost_count, reply_count, quote_count, reason_json, raw_json,
                owner_user_id, seen_at, updated_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT (bsky_uri) DO UPDATE SET
               bsky_cid = COALESCE(excluded.bsky_cid, bsky_posts.bsky_cid),
               author_did = excluded.author_did,
               author_handle = COALESCE(excluded.author_handle, bsky_posts.author_handle),
               author_display = COALESCE(excluded.author_display, bsky_posts.author_display),
               author_avatar = COALESCE(excluded.author_avatar, bsky_posts.author_avatar),
               indexed_at = COALESCE(excluded.indexed_at, bsky_posts.indexed_at),
               published_at = COALESCE(excluded.published_at, bsky_posts.published_at),
               text = excluded.text,
               embed_json = COALESCE(excluded.embed_json, bsky_posts.embed_json),
               reply_parent = COALESCE(excluded.reply_parent, bsky_posts.reply_parent),
               reply_root = COALESCE(excluded.reply_root, bsky_posts.reply_root),
               like_count = excluded.like_count,
               repost_count = excluded.repost_count,
               reply_count = excluded.reply_count,
               quote_count = excluded.quote_count,
               reason_json = COALESCE(excluded.reason_json, bsky_posts.reason_json),
               raw_json = COALESCE(excluded.raw_json, bsky_posts.raw_json),
               owner_user_id = COALESCE(excluded.owner_user_id, bsky_posts.owner_user_id),
               seen_at = excluded.seen_at,
               updated_at = excluded.updated_at'
        );
        $st->execute([
            $uri,
            trim((string) ($post['cid'] ?? '')) ?: null,
            $authorDid,
            trim((string) ($author['handle'] ?? '')) ?: null,
            trim((string) ($author['displayName'] ?? '')) ?: null,
            $avatarPublic,
            $indexedAt,
            $publishedAt,
            $text,
            $embedCompact !== null ? json_encode($embedCompact, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $replyParent,
            $replyRoot,
            (int) ($post['likeCount'] ?? 0),
            (int) ($post['repostCount'] ?? 0),
            (int) ($post['replyCount'] ?? 0),
            (int) ($post['quoteCount'] ?? 0),
            $reason !== null ? json_encode($reason, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ($ownerUserId !== null && $ownerUserId > 0) ? $ownerUserId : null,
            $now,
            $now,
        ]);
        if ($ownerUserId !== null && $ownerUserId > 0) {
            ap_bsky_post_observation_touch($uri, $ownerUserId);
        }
        // 0.6.71: first insert only → followers' Home ranked (skip ON CONFLICT refresh stampede).
        if ($isNew && function_exists('ap_timeline_fanout_followers_home_bsky')) {
            ap_timeline_fanout_followers_home_bsky($uri, $authorDid);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_upsert: ' . $e->getMessage());
    }
    // Wake active mixed-timeline streams. The stream still applies its normal
    // since/visibility/deduplication checks, so older cache refreshes are cheap.
    if (function_exists('ap_timeline_notify')) {
        ap_timeline_notify('BskyCreate', $authorDid, $uri, $publishedAt);
    }
    // Keep link map in sync.
    ap_bsky_index_feed_post_links($post);
}

/**
 * Index a FeedViewPost (or PostView) into durable cache + link map.
 *
 * @param array<string,mixed> $item
 */
function ap_bsky_index_feed_item(array $item, ?int $ownerUserId = null): void
{
    ap_bsky_post_upsert_from_feed_item($item, $ownerUserId);
}

/**
 * @param list<array> $feed
 */
function ap_bsky_index_feed_items(array $feed, ?int $ownerUserId = null, int $syncLimit = 15): void
{
    $syncLimit = max(0, min(50, $syncLimit));
    $i = 0;
    foreach ($feed as $item) {
        if (!is_array($item)) {
            continue;
        }
        if ($i < $syncLimit) {
            ap_bsky_index_feed_item($item, $ownerUserId);
        }
        $i++;
    }
    if ($i > $syncLimit) {
        $rest = array_slice($feed, $syncLimit);
        register_shutdown_function(static function () use ($rest, $ownerUserId): void {
            try {
                foreach ($rest as $item) {
                    if (is_array($item)) {
                        ap_bsky_index_feed_item($item, $ownerUserId);
                    }
                }
                if ($ownerUserId !== null && $ownerUserId > 0) {
                    ap_bsky_import_own_feed_as_local($ownerUserId, $rest);
                }
            } catch (Throwable $e) {
                // ignore
            }
        });
    }
}

/**
 * Stable local note id for a Bluesky AT-URI (idempotent re-imports).
 */
function ap_bsky_local_note_id_for_import(string $actorId, string $atUri): string
{
    $actorId = rtrim($actorId, '/');
    return $actorId . '/notes/' . substr(hash('sha256', $atUri), 0, 16);
}

/**
 * Resolve a Bluesky quote embed to a URL VAAK can hydrate (local twin preferred).
 *
 * @param array<string,mixed> $post
 */
function ap_bsky_quote_target_url_for_import(array $post, int $ownerUserId = 0): ?string
{
    if (!function_exists('ap_bsky_quote_preview')) {
        return null;
    }
    $q = ap_bsky_quote_preview($post);
    if (!is_array($q)) {
        return null;
    }
    $at = trim((string) ($q['uri'] ?? ''));
    $web = trim((string) ($q['url'] ?? ''));
    if ($at !== '' && str_starts_with($at, 'at://') && $ownerUserId > 0) {
        $local = ap_bsky_local_note_id_for_at_uri($at, $ownerUserId);
        if (is_string($local) && str_starts_with($local, 'https://')) {
            return rtrim($local, '/');
        }
    }
    if ($web !== '' && $web !== 'https://bsky.app/' && str_starts_with($web, 'https://')) {
        if (function_exists('ap_bsky_normalize_web_url')) {
            $web = ap_bsky_normalize_web_url($web);
        }
        return $web;
    }
    if ($at !== '' && str_starts_with($at, 'at://') && function_exists('ap_bsky_https_url_from_at_uri')) {
        $handle = trim((string) ($q['handle'] ?? ''));
        return ap_bsky_https_url_from_at_uri($at, $handle !== '' ? $handle : null);
    }
    return null;
}

/**
 * Patch an already-imported Bluesky-origin note that is missing quote context.
 *
 * @param array<string,mixed> $post
 * @return array{ok:bool,updated?:bool,error?:string}
 */
function ap_bsky_repair_imported_note_quote(string $noteId, array $post, int $ownerUserId = 0): array
{
    $noteId = rtrim(trim($noteId), '/');
    $quoteUrl = ap_bsky_quote_target_url_for_import($post, $ownerUserId);
    if ($noteId === '' || $quoteUrl === null || $quoteUrl === '') {
        return ['ok' => true, 'updated' => false];
    }
    try {
        $st = ap_db()->prepare('SELECT raw_create_json, kind FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ok' => false, 'error' => 'Note missing'];
        }
        $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
        if (!is_array($create) || !is_array($create['object'] ?? null)) {
            return ['ok' => false, 'error' => 'Bad create JSON'];
        }
        $obj = &$create['object'];
        $hasQuote = false;
        foreach (['quote', 'quoteUri', 'quoteUrl', '_misskey_quote'] as $k) {
            if (!empty($obj[$k]) && is_string($obj[$k]) && str_starts_with($obj[$k], 'https://')) {
                $hasQuote = true;
                break;
            }
        }
        if ($hasQuote) {
            return ['ok' => true, 'updated' => false];
        }
        $obj['quote'] = $quoteUrl;
        $obj['quoteUri'] = $quoteUrl;
        $obj['_misskey_quote'] = $quoteUrl;
        $tag = [
            'type' => 'Link',
            'mediaType' => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            'rel' => 'https://misskey-hub.net/ns#_misskey_quote',
            'href' => $quoteUrl,
        ];
        if (!isset($obj['tag']) || !is_array($obj['tag'])) {
            $obj['tag'] = [$tag];
        } else {
            $tags = isset($obj['tag']['type']) || isset($obj['tag']['href']) ? [$obj['tag']] : $obj['tag'];
            $tags[] = $tag;
            $obj['tag'] = $tags;
        }
        $raw = json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $up = ap_db()->prepare(
            "UPDATE outbox_notes SET raw_create_json = ?, kind = 'quote' WHERE id = ? OR id = ?"
        );
        $up->execute([$raw, $noteId, $noteId . '/']);
        // Refresh compose summary so Home cards can show QT text without AppView.
        $qPrev = function_exists('ap_bsky_quote_preview') ? ap_bsky_quote_preview($post) : null;
        if (is_array($qPrev) && function_exists('ap_metrics_record')) {
            $handle = trim((string) ($qPrev['handle'] ?? ''));
            $qText = trim((string) ($qPrev['text'] ?? ''));
            $commentary = trim((string) (($post['record']['text'] ?? '') ?: ''));
            $summary = $commentary;
            if ($qText !== '' || $handle !== '') {
                $summary = ($commentary !== '' ? $commentary . "\n\n" : '')
                    . '↪ QT' . ($handle !== '' ? ' @' . $handle : '') . ': '
                    . ($qText !== '' ? $qText : $quoteUrl);
            }
            // Best-effort: update latest compose event summary for this object.
            try {
                $est = ap_db()->prepare(
                    "UPDATE events SET summary = ? WHERE id = (
                        SELECT id FROM events
                        WHERE object_id = ? AND action_taken = 'compose'
                        ORDER BY id DESC LIMIT 1
                     )"
                );
                $est->execute([$summary, $noteId]);
                // The quote count reads event_quote_targets, not summary text.
                // This rewrite can add the quoted URL after the Create was stored.
                if (function_exists('ap_events_store_quote_targets')) {
                    $idSt = ap_db()->prepare(
                        "SELECT id, type, object_id FROM events
                         WHERE object_id = ? AND action_taken = 'compose'
                         ORDER BY id DESC LIMIT 1"
                    );
                    $idSt->execute([$noteId]);
                    $row = $idSt->fetch();
                    if (is_array($row)) {
                        $eventId = (int) ($row['id'] ?? 0);
                        if ($eventId > 0) {
                            try {
                                ap_db()->prepare('DELETE FROM event_quote_targets WHERE event_id = ?')
                                    ->execute([$eventId]);
                            } catch (Throwable $e) {
                                // event_quote_targets is created by deploy/remote/migrate.php
                            }
                            ap_events_store_quote_targets(
                                $eventId,
                                (string) ($row['type'] ?? ''),
                                (string) ($row['object_id'] ?? ''),
                                $summary
                            );
                        }
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
        return ['ok' => true, 'updated' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Bluesky post text + app.bsky.richtext.facet list -> stored note HTML.
 *
 * Bluesky clients shorten link text ("example.com/some-pa...") and keep the
 * real URL only in the link facet, so ap_plain_text_to_html left those as
 * dead text. Facet offsets are UTF-8 byte offsets, which is what PHP substr
 * uses. Links keep the record's visible label; mentions get Mastodon h-card
 * markup; tags become local /tags/ links like VAAK-composed posts.
 * Every facet anchor carries data-vaak-facet so the Mastodon status builders
 * keep this HTML instead of rebuilding it from the (shortened) plain text.
 */
function ap_bsky_record_text_html(string $text, array $facets): string
{
    $text = str_replace(["\r\n", "\r"], ["\n ", ' '], $text);
    $lead = strlen($text) - strlen(ltrim($text));
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $max = strlen($text);
    $ranges = [];
    foreach ($facets as $facet) {
        if (!is_array($facet) || !is_array($facet['index'] ?? null)) {
            continue;
        }
        $start = (int) ($facet['index']['byteStart'] ?? -1) - $lead;
        $end = (int) ($facet['index']['byteEnd'] ?? -1) - $lead;
        if ($start < 0 || $end <= $start || $end > $max) {
            continue;
        }
        $label = substr($text, $start, $end - $start);
        if (!mb_check_encoding($label, 'UTF-8')) {
            continue; // offsets not on character boundaries
        }
        foreach ((array) ($facet['features'] ?? []) as $feat) {
            if (!is_array($feat)) {
                continue;
            }
            $type = (string) ($feat['$type'] ?? '');
            if (str_ends_with($type, '#link')) {
                $uri = trim((string) ($feat['uri'] ?? ''));
                if (preg_match('~^https?://\S+$~i', $uri)) {
                    $ranges[] = [$start, $end, 'link', $uri, $label];
                    break;
                }
            } elseif (str_ends_with($type, '#mention')) {
                $did = trim((string) ($feat['did'] ?? ''));
                if (preg_match('~^did:[a-z]+:[A-Za-z0-9._:%-]+$~', $did)) {
                    $ranges[] = [$start, $end, 'mention', $did, $label];
                    break;
                }
            } elseif (str_ends_with($type, '#tag')) {
                $tag = ltrim(trim((string) ($feat['tag'] ?? '')), '#');
                if ($tag !== '' && preg_match('/\p{L}/u', $tag) === 1) {
                    $ranges[] = [$start, $end, 'tag', $tag, $label];
                    break;
                }
            }
        }
    }
    if ($ranges === []) {
        return function_exists('ap_plain_text_to_html') ? ap_plain_text_to_html($text) : '<p>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
    }
    usort($ranges, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // Plain stretch: escape, autolink bare https URLs, keep paragraph breaks.
    $plain = static function (string $s) use ($esc): string {
        $out = $esc($s);
        $out = preg_replace_callback(
            '#https://[^\s<>"\']+#u',
            static function (array $m): string {
                $url = rtrim($m[0], '.,);]!?\'"');
                $trail = substr($m[0], strlen($url));
                return '<a href="' . $url . '" target="_blank" rel="nofollow noopener noreferrer">' . $url . '</a>' . $trail;
            },
            $out
        ) ?? $out;
        $out = preg_replace("/\n{2,}/", "\x00", $out) ?? $out;
        return str_replace(["\n", "\x00"], ['<br>', "</p>\n<p>"], $out);
    };
    $html = '';
    $cursor = 0;
    foreach ($ranges as [$start, $end, $kind, $value, $label]) {
        if ($start < $cursor) {
            continue; // overlapping facet
        }
        $html .= $plain(substr($text, $cursor, $start - $cursor));
        $labelText = str_replace("\n", ' ', $label);
        if ($kind === 'link') {
            $html .= '<a href="' . $esc($value) . '" target="_blank" rel="nofollow noopener noreferrer" data-vaak-facet="link">'
                . $esc($labelText) . '</a>';
        } elseif ($kind === 'mention') {
            $handle = ltrim($labelText, '@');
            $html .= '<span class="h-card"><a href="https://bsky.app/profile/' . $esc($value)
                . '" class="u-url mention" data-vaak-facet="mention">@<span>' . $esc($handle) . '</span></a></span>';
        } else {
            $norm = function_exists('ap_masto_normalize_tag_name') ? ap_masto_normalize_tag_name($value) : mb_strtolower($value);
            $url = function_exists('ap_masto_tag_url') ? ap_masto_tag_url($norm) : 'https://mkultra.monster/tags/' . rawurlencode($norm);
            $html .= '<a href="' . $esc($url) . '" class="mention hashtag" rel="tag" data-vaak-facet="tag">#<span>'
                . $esc(ltrim($labelText, '#')) . '</span></a>';
        }
        $cursor = $end;
    }
    $html .= $plain(substr($text, $cursor));
    return '<p>' . $html . '</p>';
}

/** Note HTML for an imported own post (record text + facets). */
function ap_bsky_import_content_html(array $post): string
{
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    $text = (string) ($record['text'] ?? '');
    $facets = is_array($record['facets'] ?? null) ? $record['facets'] : [];
    if (!function_exists('ap_masto_tag_url') && is_file(__DIR__ . '/ap-masto-entities.php')) {
        require_once __DIR__ . '/ap-masto-entities.php';
    }
    return ap_bsky_record_text_html($text, $facets);
}

/**
 * Media of an own Bluesky post, in the order Bluesky shows it, for the local
 * import: images (with alt text and size), else a video, else a direct GIF
 * link card. 'attachment_url' is the URL the stored Create has always used.
 *
 * @param array<string,mixed> $post
 * @return list<array{url:string,preview:string,attachment_url:string,mime:string,kind:string,alt:string,width:int,height:int}>
 */
function ap_bsky_import_media_items(array $post): array
{
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    $out = [];
    $images = [];
    if (is_array($embed)) {
        $type = (string) ($embed['$type'] ?? '');
        if (str_contains($type, 'images') && is_array($embed['images'] ?? null)) {
            $images = $embed['images'];
        } elseif (str_contains($type, 'gallery') && is_array($embed['items'] ?? null)) {
            $images = $embed['items'];
        } elseif (str_contains($type, 'recordWithMedia') && is_array($embed['media']['images'] ?? null)) {
            $images = $embed['media']['images'];
        } elseif (str_contains($type, 'recordWithMedia') && is_array($embed['media']['items'] ?? null)) {
            $images = $embed['media']['items'];
        }
    }
    // The record keeps the alt text even when a thin view dropped it.
    $recEmbed = is_array($record['embed'] ?? null) ? $record['embed'] : [];
    $recImages = is_array($recEmbed['images'] ?? null) ? $recEmbed['images']
        : (is_array($recEmbed['media']['images'] ?? null) ? $recEmbed['media']['images'] : []);
    foreach (array_values($images) as $i => $img) {
        if (!is_array($img)) {
            continue;
        }
        $thumb = (string) ($img['thumb'] ?? $img['thumbnail'] ?? '');
        $full = (string) ($img['fullsize'] ?? '');
        $attachmentUrl = $thumb !== '' ? $thumb : $full;
        if (!str_starts_with($attachmentUrl, 'https://')) {
            continue;
        }
        $alt = (string) ($img['alt'] ?? '');
        if ($alt === '' && is_array($recImages[$i] ?? null)) {
            $alt = (string) ($recImages[$i]['alt'] ?? '');
        }
        $ratio = is_array($img['aspectRatio'] ?? null) ? $img['aspectRatio']
            : (is_array($recImages[$i]['aspectRatio'] ?? null) ? $recImages[$i]['aspectRatio'] : []);
        $out[] = [
            'url' => str_starts_with($full, 'https://') ? $full : ap_bsky_cdn_fullsize_url($attachmentUrl),
            'preview' => $attachmentUrl,
            'attachment_url' => $attachmentUrl,
            'mime' => 'image/jpeg',
            'kind' => 'image',
            'alt' => trim($alt),
            'width' => max(0, (int) ($ratio['width'] ?? 0)),
            'height' => max(0, (int) ($ratio['height'] ?? 0)),
        ];
    }
    if ($out !== []) {
        return $out;
    }
    $video = function_exists('ap_bsky_embed_video_view') ? ap_bsky_embed_video_view($embed) : null;
    $playlist = is_array($video) ? (string) ($video['playlist'] ?? $video['url'] ?? '') : '';
    if (str_starts_with($playlist, 'https://')) {
        $thumb = (string) ($video['thumbnail'] ?? $video['thumb'] ?? '');
        $ratio = is_array($video['aspectRatio'] ?? null) ? $video['aspectRatio'] : [];
        return [[
            'url' => $playlist,
            'preview' => str_starts_with($thumb, 'https://') ? $thumb : '',
            'attachment_url' => $playlist,
            'mime' => 'application/x-mpegURL',
            'kind' => 'video',
            'alt' => trim((string) ($video['alt'] ?? '')),
            'width' => max(0, (int) ($ratio['width'] ?? 0)),
            'height' => max(0, (int) ($ratio['height'] ?? 0)),
        ]];
    }
    // Bluesky GIFs are commonly external embeds rather than image blobs.
    $linkEmbed = is_array($embed) ? $embed : ($recEmbed !== [] ? $recEmbed : null);
    $external = is_array($linkEmbed['external'] ?? null) ? $linkEmbed['external'] : null;
    if ($external === null && is_array($linkEmbed['media']['external'] ?? null)) {
        $external = $linkEmbed['media']['external'];
    }
    $externalUrl = is_array($external) ? trim((string) ($external['uri'] ?? '')) : '';
    if (str_starts_with($externalUrl, 'https://') && function_exists('ap_bsky_url_looks_like_media')
        && ap_bsky_url_looks_like_media($externalUrl)) {
        $path = strtolower((string) (parse_url($externalUrl, PHP_URL_PATH) ?? ''));
        return [[
            'url' => $externalUrl,
            'preview' => '',
            'attachment_url' => $externalUrl,
            'mime' => str_ends_with($path, '.gif') ? 'image/gif' : 'image/jpeg',
            'kind' => 'image',
            'alt' => trim((string) ($external['title'] ?? '')),
            'width' => 0,
            'height' => 0,
        ]];
    }
    return [];
}

/** cdn.bsky.app feed_thumbnail URL → the matching feed_fullsize URL (others unchanged). */
function ap_bsky_cdn_fullsize_url(string $url): string
{
    if (str_starts_with($url, 'https://cdn.bsky.app/img/feed_thumbnail/')) {
        return 'https://cdn.bsky.app/img/feed_fullsize/' . substr($url, strlen('https://cdn.bsky.app/img/feed_thumbnail/'));
    }
    return $url;
}

/**
 * AS2 attachments for the stored Create of an import. Alt text goes in name.
 *
 * @param list<array<string,mixed>> $items from ap_bsky_import_media_items()
 * @return list<array<string,mixed>>
 */
function ap_bsky_import_media_attachments(array $items): array
{
    $out = [];
    foreach ($items as $item) {
        $att = [
            'type' => 'Document',
            'mediaType' => (string) $item['mime'],
            'url' => (string) $item['attachment_url'],
            'name' => (string) $item['alt'],
        ];
        if ($item['kind'] === 'video') {
            $att['thumbnail'] = $item['preview'] !== '' ? (string) $item['preview'] : null;
        }
        $out[] = $att;
    }
    return $out;
}

/**
 * Media items rebuilt from an import's stored Create, for repairs when the
 * post itself can no longer be fetched (no alt text or size then).
 *
 * @param array<string,mixed> $object Create.object
 * @return list<array<string,mixed>>
 */
function ap_bsky_import_media_items_from_object(array $object): array
{
    $atts = $object['attachment'] ?? null;
    if (!is_array($atts)) {
        return [];
    }
    if (isset($atts['type'])) {
        $atts = [$atts];
    }
    $out = [];
    foreach ($atts as $att) {
        $url = is_array($att) ? (string) ($att['url'] ?? '') : '';
        if (!str_starts_with($url, 'https://')) {
            continue;
        }
        $mime = strtolower((string) ($att['mediaType'] ?? 'image/jpeg'));
        $isVideo = str_starts_with($mime, 'video/') || str_contains($mime, 'mpegurl');
        $thumb = (string) ($att['thumbnail'] ?? '');
        $out[] = [
            'url' => $isVideo ? $url : ap_bsky_cdn_fullsize_url($url),
            'preview' => $isVideo ? (str_starts_with($thumb, 'https://') ? $thumb : '') : $url,
            'attachment_url' => $url,
            'mime' => $mime !== '' ? $mime : 'image/jpeg',
            'kind' => $isVideo ? 'video' : 'image',
            'alt' => trim((string) ($att['name'] ?? '')),
            'width' => 0,
            'height' => 0,
        ];
    }
    return $out;
}

/**
 * Give an imported status its masto_media rows when it has none. The rows
 * point at Bluesky's CDN and carry no storage key, so deleting the post (or
 * retention) never tries to delete a VAAK file. Returns rows written.
 *
 * @param list<array<string,mixed>> $items
 */
function ap_bsky_import_media_rows_ensure(int $statusLocalId, int $ownerUserId, array $items, bool $dryRun = false): int
{
    if ($statusLocalId < 1 || $items === []) {
        return 0;
    }
    $db = ap_db();
    $st = $db->prepare('SELECT COUNT(*) FROM masto_media WHERE status_local_id = ?');
    $st->execute([$statusLocalId]);
    if ((int) $st->fetchColumn() > 0) {
        return 0;
    }
    if ($dryRun) {
        return count($items);
    }
    $ins = $db->prepare(
        "INSERT INTO masto_media (owner_user_id, created_at, s3_key, public_url, preview_url, media_type, mime, file_size, width, height, description, status_local_id)
         VALUES (?, ?, '', ?, ?, ?, ?, 0, ?, ?, ?, ?)"
    );
    $now = function_exists('ap_db_now') ? ap_db_now() : gmdate('c');
    $n = 0;
    foreach (array_slice($items, 0, 4) as $item) {
        $ins->execute([
            max(1, $ownerUserId),
            $now,
            (string) $item['url'],
            $item['preview'] !== '' ? (string) $item['preview'] : null,
            $item['kind'] === 'video' ? 'video' : 'image',
            (string) $item['mime'],
            $item['width'] > 0 ? (int) $item['width'] : null,
            $item['height'] > 0 ? (int) $item['height'] : null,
            $item['alt'] !== '' ? (string) $item['alt'] : null,
            $statusLocalId,
        ]);
        $n++;
    }
    return $n;
}

/**
 * Repair an earlier import's media: add the masto_media rows imports used to
 * skip (the post showed only its text outside the profile) and put the alt
 * text back on the stored attachments. $post may be null when the post can't
 * be fetched; the stored attachments are used then. Only vaakOrigin=bluesky.
 *
 * @param array<string,mixed>|null $post
 * @return array{ok:bool,updated:bool,rows?:int,error?:string}
 */
function ap_bsky_repair_imported_note_media(string $noteId, ?array $post, int $ownerUserId, bool $dryRun = false): array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return ['ok' => false, 'updated' => false, 'error' => 'No note'];
    }
    try {
        $db = ap_db();
        $st = $db->prepare('SELECT id, raw_create_json, create_id FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ok' => false, 'updated' => false, 'error' => 'Note missing'];
        }
        $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
        if (!is_array($create) || !is_array($create['object'] ?? null)
            || (string) ($create['object']['vaakOrigin'] ?? '') !== 'bluesky') {
            return ['ok' => true, 'updated' => false];
        }
        $items = is_array($post) ? ap_bsky_import_media_items($post) : [];
        if ($items === []) {
            $items = ap_bsky_import_media_items_from_object($create['object']);
        }
        if ($items === []) {
            return ['ok' => true, 'updated' => false];
        }
        $st = $db->prepare('SELECT local_id FROM masto_statuses WHERE note_id = ? OR note_id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $localId = (int) ($st->fetchColumn() ?: 0);
        $rows = ap_bsky_import_media_rows_ensure($localId, $ownerUserId, $items, $dryRun);

        // Alt text the first import dropped (attachment name was always '').
        $altChanged = false;
        $atts = $create['object']['attachment'] ?? null;
        if (is_array($atts) && !isset($atts['type'])) {
            foreach ($atts as $i => $att) {
                $alt = is_array($att) && is_array($items[$i] ?? null) ? (string) $items[$i]['alt'] : '';
                if ($alt !== '' && trim((string) ($att['name'] ?? '')) === ''
                    && (string) ($att['url'] ?? '') === (string) $items[$i]['attachment_url']) {
                    $create['object']['attachment'][$i]['name'] = $alt;
                    $altChanged = true;
                }
            }
        }
        if ($altChanged && !$dryRun) {
            $db->prepare('UPDATE outbox_notes SET raw_create_json = ? WHERE id = ?')->execute([
                json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                (string) $row['id'],
            ]);
        }
        // Rows added by an earlier, alt-less repair get the alt once it is known.
        if (!$dryRun && $localId > 0 && $rows === 0) {
            $mst = $db->prepare('SELECT local_id, description, public_url, preview_url FROM masto_media WHERE status_local_id = ? AND s3_key = \'\' ORDER BY local_id ASC');
            $mst->execute([$localId]);
            foreach ($mst->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $m) {
                $alt = is_array($items[$i] ?? null) ? (string) $items[$i]['alt'] : '';
                if ($alt !== '' && trim((string) ($m['description'] ?? '')) === ''
                    && in_array((string) $items[$i]['attachment_url'], [(string) $m['public_url'], (string) ($m['preview_url'] ?? '')], true)) {
                    $db->prepare('UPDATE masto_media SET description = ? WHERE local_id = ?')->execute([$alt, (int) $m['local_id']]);
                    $altChanged = true;
                }
            }
        }
        $updated = $rows > 0 || $altChanged;
        if ($updated && !$dryRun && function_exists('ap_public_doc_invalidate_note')) {
            ap_public_doc_invalidate_note($noteId, (string) ($row['create_id'] ?? '') ?: null);
        }
        return ['ok' => true, 'updated' => $updated, 'rows' => $rows];
    } catch (Throwable $e) {
        return ['ok' => false, 'updated' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Rewrite the stored HTML of an earlier import whose content lost its facet
 * links. Only touches vaakOrigin=bluesky notes. Returns updated=true when the
 * content changed.
 *
 * @return array{ok:bool,updated:bool,error?:string}
 */
function ap_bsky_repair_imported_note_content(string $noteId, array $post, bool $dryRun = false): array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return ['ok' => false, 'updated' => false, 'error' => 'No note'];
    }
    $facets = $post['record']['facets'] ?? null;
    if (!is_array($facets) || $facets === []) {
        return ['ok' => true, 'updated' => false];
    }
    try {
        $st = ap_db()->prepare('SELECT id, content, raw_create_json, create_id FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ok' => false, 'updated' => false, 'error' => 'Note missing'];
        }
        $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
        if (!is_array($create) || !is_array($create['object'] ?? null)
            || (string) ($create['object']['vaakOrigin'] ?? '') !== 'bluesky') {
            return ['ok' => true, 'updated' => false];
        }
        $html = ap_bsky_import_content_html($post);
        if ($html === '' || $html === (string) ($row['content'] ?? '')) {
            return ['ok' => true, 'updated' => false];
        }
        if ($dryRun) {
            return ['ok' => true, 'updated' => true];
        }
        $create['object']['content'] = $html;
        ap_db()->prepare('UPDATE outbox_notes SET content = ?, raw_create_json = ? WHERE id = ?')->execute([
            $html,
            json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            (string) $row['id'],
        ]);
        if (function_exists('ap_public_doc_invalidate_note')) {
            ap_public_doc_invalidate_note($noteId, (string) ($row['create_id'] ?? '') ?: null);
        }
        return ['ok' => true, 'updated' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'updated' => false, 'error' => $e->getMessage()];
    }
}

/**
 * in_reply_to for a post imported from the Bluesky appview.
 *
 * A parent with a local twin (our own earlier post, imported or mirrored)
 * links to that note; an uncached own parent is imported first. Any other
 * parent (someone else's Bluesky post) links to its bsky.app permalink in
 * DID form, the same shape a reply composed in VAAK stores. Before this, a
 * reply to another account was saved with no parent at all, so it painted as
 * a standalone post with no thread above it.
 *
 * @param array<string,mixed> $record app.bsky.feed.post record
 */
function ap_bsky_import_reply_parent_target(int $ownerUserId, array $record, int $depth = 0): ?string
{
    $reply = is_array($record['reply'] ?? null) ? $record['reply'] : null;
    $parentUri = is_array($reply['parent'] ?? null) ? trim((string) ($reply['parent']['uri'] ?? '')) : '';
    if (!preg_match('~^at://(did:[^/\s]+)/app\.bsky\.feed\.post/([^/\s?#]+)$~', $parentUri, $m)) {
        return null;
    }
    $parentNote = ap_bsky_local_note_id_for_at_uri($parentUri, $ownerUserId);
    if (!is_string($parentNote) || !str_starts_with($parentNote, 'https://')) {
        $parentNote = null;
        $parentItem = ap_bsky_post_item_by_uri($parentUri);
        $parentPost = is_array($parentItem['post'] ?? null) ? $parentItem['post'] : null;
        if (is_array($parentPost) && $depth < 4) {
            // Only imports our own posts; anyone else's comes back skipped.
            $parentImp = ap_bsky_import_own_post_as_local($ownerUserId, $parentPost, $depth + 1);
            if (!empty($parentImp['note_id']) && is_string($parentImp['note_id'])
                && str_starts_with($parentImp['note_id'], 'https://')) {
                $parentNote = $parentImp['note_id'];
            }
        }
    }
    if (is_string($parentNote)) {
        return rtrim($parentNote, '/');
    }
    return 'https://bsky.app/profile/' . $m[1] . '/post/' . rawurlencode($m[2]);
}

/**
 * Give an earlier import its missing reply parent (see
 * ap_bsky_import_reply_parent_target). Only fills a blank in_reply_to.
 *
 * @param array<string,mixed> $post PostView
 * @return array{ok:bool,updated:bool,in_reply_to?:string,error?:string}
 */
function ap_bsky_repair_imported_note_reply(string $noteId, array $post, int $ownerUserId, bool $dryRun = false): array
{
    $noteId = rtrim(trim($noteId), '/');
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    if ($noteId === '' || !is_array($record['reply'] ?? null)) {
        return ['ok' => true, 'updated' => false];
    }
    try {
        $st = ap_db()->prepare('SELECT id, in_reply_to, raw_create_json, create_id FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ok' => false, 'updated' => false, 'error' => 'Note missing'];
        }
        if (trim((string) ($row['in_reply_to'] ?? '')) !== '') {
            return ['ok' => true, 'updated' => false];
        }
        $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
        if (!is_array($create) || !is_array($create['object'] ?? null)
            || (string) ($create['object']['vaakOrigin'] ?? '') !== 'bluesky') {
            return ['ok' => true, 'updated' => false];
        }
        $target = ap_bsky_import_reply_parent_target($ownerUserId, $record, 1);
        if ($target === null || $target === $noteId) {
            return ['ok' => true, 'updated' => false];
        }
        if ($dryRun) {
            return ['ok' => true, 'updated' => true, 'in_reply_to' => $target];
        }
        $create['object']['inReplyTo'] = $target;
        ap_db()->prepare('UPDATE outbox_notes SET in_reply_to = ?, raw_create_json = ? WHERE id = ?')->execute([
            $target,
            json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            (string) $row['id'],
        ]);
        // A local parent also threads through masto_statuses (status context,
        // Mastodon clients); a Bluesky parent is walked from outbox in_reply_to.
        if (str_starts_with($target, 'https://mkultra.monster/') && function_exists('ap_masto_status_by_note_id')) {
            $prow = ap_masto_status_by_note_id($target);
            $parentLocal = is_array($prow) ? (int) ($prow['local_id'] ?? 0) : 0;
            if ($parentLocal > 0) {
                ap_db()->prepare('UPDATE masto_statuses SET in_reply_to_local_id = ? WHERE note_id = ? AND in_reply_to_local_id IS NULL')
                    ->execute([$parentLocal, (string) $row['id']]);
            }
        }
        if (function_exists('ap_public_doc_invalidate_note')) {
            ap_public_doc_invalidate_note($noteId, (string) ($row['create_id'] ?? '') ?: null);
        }
        if (function_exists('ap_timeline_cache_invalidate_owner')) {
            ap_timeline_cache_invalidate_owner($ownerUserId);
        }
        return ['ok' => true, 'updated' => true, 'in_reply_to' => $target];
    } catch (Throwable $e) {
        return ['ok' => false, 'updated' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Import a Bluesky-native post (authored by the connected account) as a local
 * VAAK outbox note for Your Posts + HTML profile. Does NOT federate Create.
 *
 * @param array<string,mixed> $post PostView
 * @return array{ok:bool,skipped?:bool,error?:string,note_id?:string,created?:bool}
 */
function ap_bsky_import_own_post_as_local(int $ownerUserId, array $post, int $depth = 0): array
{
    if ($ownerUserId < 1 || $depth > 4) {
        return ['ok' => false, 'error' => 'Invalid import'];
    }
    $sess = ap_bsky_session_row($ownerUserId);
    if ($sess === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'No Bluesky session'];
    }
    $myDid = trim((string) ($sess['did'] ?? ''));
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    $authorDid = trim((string) ($author['did'] ?? ''));
    if ($myDid === '' || $authorDid === '' || $authorDid !== $myDid) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Not own post'];
    }
    $uri = trim((string) ($post['uri'] ?? ''));
    $cid = trim((string) ($post['cid'] ?? ''));
    if (!preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/([^/\s]+)$~', $uri)) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Not a feed post'];
    }
    // Already dual-published / previously imported.
    $existing = ap_bsky_local_note_id_for_at_uri($uri, $ownerUserId);
    if (is_string($existing) && str_starts_with($existing, 'https://')) {
        $existing = rtrim($existing, '/');
        $repaired = ap_bsky_repair_imported_note_quote($existing, $post, $ownerUserId);
        $relinked = ap_bsky_repair_imported_note_content($existing, $post);
        ap_bsky_repair_imported_note_reply($existing, $post, $ownerUserId);
        if (!empty($relinked['updated'])) {
            if (function_exists('ap_timeline_cache_invalidate_owner')) {
                ap_timeline_cache_invalidate_owner($ownerUserId);
            }
        }
        return [
            'ok' => true,
            'skipped' => true,
            'note_id' => $existing,
            'created' => false,
            'repaired_quote' => !empty($repaired['ok']) && !empty($repaired['updated']),
        ];
    }
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    if (!empty($record['fediverseId']) && is_string($record['fediverseId'])
        && str_starts_with($record['fediverseId'], 'https://mkultra.monster/')) {
        // VAAK→Bluesky mirror — never create a second local twin.
        ap_bsky_crosspost_save(rtrim($record['fediverseId'], '/'), $uri, $cid !== '' ? $cid : null, $ownerUserId);
        return ['ok' => true, 'skipped' => true, 'note_id' => rtrim($record['fediverseId'], '/'), 'created' => false];
    }
    // Long-post split tails: no per-segment fediverseId, but the thread root
    // (or tip map) already points at the VAAK note. Never mint reply twins.
    if (function_exists('ap_bsky_vaak_mirror_note_id_for_uri')) {
        $mirrorNote = ap_bsky_vaak_mirror_note_id_for_uri($uri);
        if (is_string($mirrorNote) && $mirrorNote !== '') {
            ap_bsky_crosspost_save($mirrorNote, $uri, $cid !== '' ? $cid : null, $ownerUserId);
            if (function_exists('ap_bsky_post_link_upsert')) {
                ap_bsky_post_link_upsert($uri, $cid !== '' ? $cid : null, $mirrorNote, $mirrorNote);
            }
            return ['ok' => true, 'skipped' => true, 'note_id' => $mirrorNote, 'created' => false, 'mirror_segment' => true];
        }
    }

    $actorId = ap_db_owner_actor_id_for_user_id($ownerUserId);
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return ['ok' => false, 'error' => 'Missing local actor'];
    }
    $noteId = ap_bsky_local_note_id_for_import($actorId, $uri);
    try {
        $st = ap_db()->prepare('SELECT id, raw_create_json, kind FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $existingRow = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($existingRow) && !empty($existingRow['id'])) {
            ap_bsky_crosspost_save($noteId, $uri, $cid !== '' ? $cid : null, $ownerUserId);
            // Repair quote context on earlier imports that dropped the embed.
            $repaired = ap_bsky_repair_imported_note_quote($noteId, $post, $ownerUserId);
            $relinked = ap_bsky_repair_imported_note_content($noteId, $post);
            $remedia = ap_bsky_repair_imported_note_media($noteId, $post, $ownerUserId);
            ap_bsky_repair_imported_note_reply($noteId, $post, $ownerUserId);
            if (!empty($relinked['updated']) || !empty($remedia['updated'])) {
                if (function_exists('ap_timeline_cache_invalidate_owner')) {
                    ap_timeline_cache_invalidate_owner($ownerUserId);
                }
            }
            return [
                'ok' => true,
                'skipped' => true,
                'note_id' => $noteId,
                'created' => false,
                'repaired_quote' => !empty($repaired['ok']) && !empty($repaired['updated']),
            ];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    // Ensure parent self-thread notes exist first (HTML profile reply threading).
    $inReplyTo = ap_bsky_import_reply_parent_target($ownerUserId, $record, $depth);

    $text = trim((string) ($record['text'] ?? ''));
    $published = trim((string) ($record['createdAt'] ?? ($post['indexedAt'] ?? '')));
    if ($published === '') {
        $published = gmdate('c');
    }
    $contentHtml = ap_bsky_import_content_html($post);

    $mediaItems = ap_bsky_import_media_items($post);
    $attachments = ap_bsky_import_media_attachments($mediaItems);

    $createId = $actorId . '/creates/' . substr(hash('sha256', 'bsky-import:' . $uri), 0, 16);
    $to = ['https://www.w3.org/ns/activitystreams#Public'];
    $cc = [$actorId . '/followers'];
    $note = [
        'id' => $noteId,
        'type' => 'Note',
        'attributedTo' => $actorId,
        'content' => $contentHtml,
        'published' => $published,
        'to' => $to,
        'cc' => $cc,
        'url' => $noteId,
        'vaakOrigin' => 'bluesky',
    ];
    if ($inReplyTo !== null) {
        $note['inReplyTo'] = $inReplyTo;
    }
    if ($attachments !== []) {
        $note['attachment'] = $attachments;
    }
    $kind = 'compose';
    $quoteUrl = ap_bsky_quote_target_url_for_import($post, $ownerUserId);
    if (is_string($quoteUrl) && $quoteUrl !== '') {
        $note['quote'] = $quoteUrl;
        $note['quoteUri'] = $quoteUrl;
        $note['_misskey_quote'] = $quoteUrl;
        $tag = [
            'type' => 'Link',
            'mediaType' => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            'rel' => 'https://misskey-hub.net/ns#_misskey_quote',
            'href' => $quoteUrl,
        ];
        $note['tag'] = [$tag];
        $kind = 'quote';
    }
    if (function_exists('ap_note_attach_bsky_proxy')) {
        $note = ap_note_attach_bsky_proxy($note, $uri, $cid !== '' ? $cid : null);
    } else {
        $note['blueskyUri'] = $uri;
        if ($cid !== '') {
            $note['blueskyCid'] = $cid;
        }
    }

    $create = [
        'id' => $createId,
        'type' => 'Create',
        'actor' => $actorId,
        'published' => $published,
        'to' => $to,
        'cc' => $cc,
        'object' => $note,
    ];
    if (function_exists('ap_create_finalize')) {
        $create = ap_create_finalize($create);
    }

    try {
        ap_outbox_store([
            'id' => $noteId,
            'create_id' => $createId,
            'published' => $published,
            'content' => $contentHtml !== '' ? $contentHtml : '<p></p>',
            'in_reply_to' => $inReplyTo,
            'to' => $to,
            'cc' => $cc,
            'raw_create_json' => json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'kind' => $kind,
            'visibility' => 'public',
        ]);
        $replyLocalId = null;
        if ($inReplyTo !== null && function_exists('ap_masto_status_by_note_id')) {
            $prow = ap_masto_status_by_note_id($inReplyTo);
            if (is_array($prow)) {
                $replyLocalId = (int) ($prow['local_id'] ?? 0) ?: null;
            }
        }
        if (function_exists('ap_masto_status_register')) {
            $statusLocalId = ap_masto_status_register(
                $noteId,
                $createId,
                $published,
                $text,
                $replyLocalId,
                '',
                false,
                'public'
            );
            // Status pages, notifications, link cards and Mastodon clients read
            // masto_media, not the stored Create, so the image has to live there too.
            try {
                ap_bsky_import_media_rows_ensure((int) $statusLocalId, $ownerUserId, $mediaItems);
            } catch (Throwable $e) {
                error_log('[ap-bsky] import media rows: ' . $e->getMessage());
            }
        }
        ap_bsky_crosspost_save($noteId, $uri, $cid !== '' ? $cid : null, $ownerUserId);
        ap_bsky_post_link_upsert($uri, $cid !== '' ? $cid : null, $noteId, $noteId);
        if (function_exists('ap_metrics_record')) {
            ap_metrics_record('Create', $actorId, $noteId, null, strlen($contentHtml), 'bsky_import', $text);
        }
        // Intentionally no ActivityPub fanout — origin is Bluesky.
        return ['ok' => true, 'note_id' => $noteId, 'created' => true];
    } catch (Throwable $e) {
        error_log('[ap-bsky] import_own_post: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Import Bluesky-native posts from a feed page for the connected account.
 *
 * @param list<array<string,mixed>> $feed
 * @return array{imported:int,skipped:int,errors:int}
 */
/** Stable masto_reblogs status id for one of the owner's own Bluesky reposts. */
function ap_bsky_own_repost_status_id(string $selfDid, string $subjectUri): string
{
    return 'bsky-repost-' . substr(hash('sha256', $selfDid . '|' . $subjectUri), 0, 32);
}

/**
 * True when a Bluesky repost of $subjectUri only mirrors a VAAK boost this
 * owner already stored: the subject is the Bluesky mirror of a local note and
 * masto_reblogs already has the owner's boost of that note. Boosting a local
 * post queues the Bluesky repost of its mirror, so without this check the
 * profile Boosts tab lists the same post twice (VAAK card + Bluesky card).
 */
function ap_bsky_repost_shadows_local_boost(int $ownerUserId, string $subjectUri): bool
{
    $subjectUri = trim($subjectUri);
    if ($ownerUserId < 1 || !str_starts_with($subjectUri, 'at://')) {
        return false;
    }
    $note = ap_bsky_own_mirror_note_id_for_uri($subjectUri);
    if ($note === null || $note === '') {
        return false;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM masto_reblogs
             WHERE owner_user_id = ? AND (object_id = ? OR object_id = ?)
               AND status_id NOT LIKE 'bsky-repost-%'
             LIMIT 1"
        );
        $st->execute([$ownerUserId, $note, $note . '/']);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Drop the owner's Bluesky-repost profile rows that shadow their VAAK boost
 * of $noteId (one per mirrored segment). Returns rows removed.
 */
function ap_bsky_drop_shadow_reposts_for_note(int $ownerUserId, string $noteId): int
{
    $session = ap_bsky_session_row($ownerUserId);
    $selfDid = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    if ($selfDid === '') {
        return 0;
    }
    $removed = 0;
    foreach (ap_bsky_uris_for_note($noteId) as $uri) {
        try {
            $st = ap_db()->prepare('DELETE FROM masto_reblogs WHERE owner_user_id = ? AND status_id = ?');
            $st->execute([$ownerUserId, ap_bsky_own_repost_status_id($selfDid, $uri)]);
            $removed += $st->rowCount();
        } catch (Throwable $e) {
            // ignore
        }
    }
    return $removed;
}

/**
 * Keep the owner's profile Boosts tab in step with a repost made from VAAK.
 * Uses the same row key as the author-feed import, so a later import of the
 * same repost updates this row instead of adding a second one.
 */
function ap_bsky_own_repost_profile_sync(int $ownerUserId, string $subjectUri, bool $reposted): void
{
    $subjectUri = trim($subjectUri);
    if ($ownerUserId < 1 || !preg_match('~^at://([^/]+)/app\.bsky\.feed\.post/~', $subjectUri, $m)) {
        return;
    }
    $session = ap_bsky_session_row($ownerUserId);
    $selfDid = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    if ($selfDid === '') {
        return;
    }
    $stable = ap_bsky_own_repost_status_id($selfDid, $subjectUri);
    try {
        if (!$reposted) {
            ap_db()->prepare('DELETE FROM masto_reblogs WHERE owner_user_id = ? AND status_id = ?')
                ->execute([$ownerUserId, $stable]);
            return;
        }
        if (ap_bsky_repost_shadows_local_boost($ownerUserId, $subjectUri)) {
            return;
        }
        if (!function_exists('ap_masto_reblog_add')) {
            require_once __DIR__ . '/ap-masto-entities.php';
        }
        if (!function_exists('ap_masto_reblog_add')) {
            return;
        }
        ap_masto_reblog_add(
            $stable,
            $stable,
            ap_bsky_https_url_from_at_uri($subjectUri),
            ap_bsky_actor_profile_url($m[1]),
            $stable,
            $ownerUserId
        );
    } catch (Throwable $e) {
        error_log('[ap-bsky] own repost profile sync: ' . $e->getMessage());
    }
}

function ap_bsky_import_own_feed_as_local(int $ownerUserId, array $feed): array
{
    $stats = ['imported' => 0, 'skipped' => 0, 'errors' => 0];
    if ($ownerUserId < 1 || $feed === []) {
        return $stats;
    }
    // Oldest first so parents exist before replies when possible.
    $posts = [];
    foreach ($feed as $item) {
        if (!is_array($item)) {
            continue;
        }
        $post = is_array($item['post'] ?? null) ? $item['post'] : (isset($item['uri']) ? $item : null);
        if (!is_array($post)) {
            continue;
        }
        $posts[] = $post;
    }
    usort($posts, static function (array $a, array $b): int {
        $ta = strtotime((string) (($a['record']['createdAt'] ?? null) ?: ($a['indexedAt'] ?? ''))) ?: 0;
        $tb = strtotime((string) (($b['record']['createdAt'] ?? null) ?: ($b['indexedAt'] ?? ''))) ?: 0;
        return $ta <=> $tb;
    });
    foreach ($posts as $post) {
        $res = ap_bsky_import_own_post_as_local($ownerUserId, $post);
        if (!empty($res['created'])) {
            $stats['imported']++;
        } elseif (!empty($res['skipped'])) {
            $stats['skipped']++;
        } elseif (empty($res['ok'])) {
            $stats['errors']++;
        } else {
            $stats['skipped']++;
        }
    }
    // Reposts are represented by FeedViewPost.reason rather than a post record.
    // Preserve them for the owner's VAAK/HTML profile without publishing a new
    // ActivityPub Announce to the network.
    $session = ap_bsky_session_row($ownerUserId);
    $selfDid = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    foreach ($feed as $item) {
        if (!is_array($item) || $selfDid === '') {
            continue;
        }
        $reason = is_array($item['reason'] ?? null) ? $item['reason'] : [];
        $reasonType = strtolower((string) ($reason['$type'] ?? ''));
        $reasonBy = is_array($reason['by'] ?? null) ? trim((string) ($reason['by']['did'] ?? '')) : '';
        $post = is_array($item['post'] ?? null) ? $item['post'] : [];
        $uri = trim((string) ($post['uri'] ?? ''));
        if (!str_contains($reasonType, 'reasonrepost') || $reasonBy !== $selfDid || !str_starts_with($uri, 'at://')) {
            continue;
        }
        if (ap_bsky_repost_shadows_local_boost($ownerUserId, $uri)) {
            continue;
        }
        try {
            if (!function_exists('ap_masto_reblog_add')) {
                require_once __DIR__ . '/ap-masto-entities.php';
            }
            if (!function_exists('ap_masto_reblog_add')) {
                continue;
            }
            $author = is_array($post['author'] ?? null) ? $post['author'] : [];
            $handle = trim((string) ($author['handle'] ?? ''));
            $targetActor = $handle !== '' && function_exists('ap_bsky_actor_profile_url')
                ? ap_bsky_actor_profile_url($handle)
                : null;
            $stable = ap_bsky_own_repost_status_id($selfDid, $uri);
            $targetUrl = function_exists('ap_bsky_https_url_from_at_uri')
                ? ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null)
                : $uri;
            ap_masto_reblog_add($stable, $stable, $targetUrl, $targetActor, $stable, $ownerUserId);
        } catch (Throwable $e) {
            error_log('[ap-bsky] repost profile import: ' . $e->getMessage());
        }
    }
    return $stats;
}

/**
 * Recent cached Bluesky posts for Home mix (posts this owner last warmed/saw).
 *
 * @param ?string $beforeIndexedAt Exclusive upper bound (ISO-8601) for infinite-scroll extend.
 * @return list<array{post:array,reason?:?array,bsky_uri:string,indexed_at:?string,fediverse_id:?string}>
 */
function ap_bsky_posts_for_home(
    int $ownerUserId,
    int $limit = 40,
    ?string $excludeAuthorDid = null,
    ?string $beforeIndexedAt = null,
    ?string $afterIndexedAt = null
): array {
    if ($ownerUserId < 1) {
        return [];
    }
    ap_bsky_posts_migrate();
    $limit = max(1, min(120, $limit));
    try {
        $sql = 'SELECT p.bsky_uri, p.raw_json, p.reason_json, p.indexed_at, p.author_did,
                       p.author_handle, p.author_display, p.author_avatar,
                       l.fediverse_id
                FROM bsky_posts p
                LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
                WHERE EXISTS (
                    SELECT 1 FROM bsky_post_observations o
                    WHERE o.bsky_uri = p.bsky_uri AND o.owner_user_id = ?
                )
                  AND p.text IS NOT NULL';
        $bind = [$ownerUserId];
        if (is_string($excludeAuthorDid) && str_starts_with($excludeAuthorDid, 'did:')) {
            $sql .= ' AND p.author_did <> ?';
            $bind[] = $excludeAuthorDid;
        }
        $beforeIndexedAt = is_string($beforeIndexedAt) ? trim($beforeIndexedAt) : '';
        if ($beforeIndexedAt !== '') {
            $sql .= ' AND p.indexed_at < ?';
            $bind[] = $beforeIndexedAt;
        }
        $afterIndexedAt = is_string($afterIndexedAt) ? trim($afterIndexedAt) : '';
        if ($afterIndexedAt !== '') {
            $sql .= ' AND p.indexed_at > ?';
            $bind[] = $afterIndexedAt;
        }
        $sql .= ' ORDER BY p.indexed_at DESC, p.updated_at DESC LIMIT ?';
        $bind[] = $limit;
        $st = ap_db()->prepare($sql);
        $st->execute($bind);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $raw = is_string($row['raw_json'] ?? null) ? json_decode((string) $row['raw_json'], true) : null;
            if (!is_array($raw)) {
                continue;
            }
            // Skip empty stubs
            $text = trim((string) ($raw['record']['text'] ?? ''));
            $hasEmbed = !empty($raw['embed']);
            if ($text === '' && !$hasEmbed) {
                continue;
            }
            // Patch denormalized author columns onto thin raw blobs.
            if (is_array($raw['author'] ?? null)) {
                $ah = trim((string) ($row['author_handle'] ?? ''));
                $ad = trim((string) ($row['author_display'] ?? ''));
                $aa = trim((string) ($row['author_avatar'] ?? ''));
                if ($ah !== '' && trim((string) ($raw['author']['handle'] ?? '')) === '') {
                    $raw['author']['handle'] = $ah;
                }
                if ($ad !== '' && trim((string) ($raw['author']['displayName'] ?? '')) === '') {
                    $raw['author']['displayName'] = $ad;
                }
                if ($aa !== '' && trim((string) ($raw['author']['avatar'] ?? '')) === '') {
                    $raw['author']['avatar'] = $aa;
                }
                if (trim((string) ($raw['author']['did'] ?? '')) === ''
                    && trim((string) ($row['author_did'] ?? '')) !== '') {
                    $raw['author']['did'] = (string) $row['author_did'];
                }
            }
            $item = [
                'post' => $raw,
                'bsky_uri' => (string) ($row['bsky_uri'] ?? $raw['uri'] ?? ''),
                'indexed_at' => isset($row['indexed_at']) ? (string) $row['indexed_at'] : null,
                'fediverse_id' => isset($row['fediverse_id']) && is_string($row['fediverse_id'])
                    ? rtrim((string) $row['fediverse_id'], '/')
                    : null,
            ];
            if (!empty($row['reason_json'])) {
                $reason = json_decode((string) $row['reason_json'], true);
                if (is_array($reason)) {
                    $item['reason'] = $reason;
                }
            }
            $out[] = ap_bsky_enrich_feed_item_authors($item, $ownerUserId);
        }
        return $out;
    } catch (Throwable $e) {
        error_log('[ap-bsky] posts_for_home: ' . $e->getMessage());
        return [];
    }
}

/**
 * Cheap Home-rank keys for every followed Bluesky account.
 * $perAuthor is the recent-post cap for each DID, not a cap on the follow graph.
 * Observations also store suggested posts, so Home reads bsky_graph_sync follows.
 *
 * @return list<array{uri:string,indexed_at:string,fediverse_id:string,author_did:string}>
 */
function ap_bsky_home_rank_keys(
    int $ownerUserId,
    int $perAuthor = 25,
    ?string $excludeAuthorDid = null
): array {
    if ($ownerUserId < 1) {
        return [];
    }
    ap_bsky_posts_migrate();
    $perAuthor = max(1, min(25, $perAuthor));
    try {
        $sql = 'SELECT p.bsky_uri, p.indexed_at, p.author_did, l.fediverse_id
                FROM bsky_graph_sync g
                JOIN LATERAL (
                  SELECT bsky_uri, indexed_at, author_did, updated_at
                  FROM bsky_posts
                  WHERE author_did = g.target_did
                    AND text IS NOT NULL
                  ORDER BY indexed_at DESC
                  LIMIT ?
                ) p ON true
                LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
                WHERE g.owner_user_id = ?
                  AND g.kind = \'follow\'';
        $bind = [$perAuthor, $ownerUserId];
        if (is_string($excludeAuthorDid) && str_starts_with($excludeAuthorDid, 'did:')) {
            $sql .= ' AND g.target_did <> ?';
            $bind[] = $excludeAuthorDid;
        }
        $sql .= ' ORDER BY p.indexed_at DESC, p.updated_at DESC';
        $st = ap_db()->prepare($sql);
        $st->execute($bind);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $uri = trim((string) ($row['bsky_uri'] ?? ''));
            if ($uri === '' || !str_starts_with($uri, 'at://')) {
                continue;
            }
            $out[] = [
                'uri' => $uri,
                'indexed_at' => (string) ($row['indexed_at'] ?? ''),
                'fediverse_id' => rtrim((string) ($row['fediverse_id'] ?? ''), '/'),
                'author_did' => (string) ($row['author_did'] ?? ''),
            ];
        }
        return $out;
    } catch (Throwable $e) {
        error_log('[ap-bsky] home_rank_keys: ' . $e->getMessage());
        return [];
    }
}

/** Flat DID Redis key written by `vaak-worker actor-warm` (cache DB0). */
function ap_bsky_actor_flat_redis_key(string $did): string
{
    return 'vaak:actor:v1:bsky:' . trim($did);
}

/**
 * MGET flat actor keys into request-local memo `$GLOBALS['vaak_bsky_actor_memo']`.
 * Shape per DID: `{did,handle,displayName,avatar,updated_at}` or null on miss.
 *
 * @param list<string> $dids
 */
function ap_bsky_actors_prefetch(array $dids): void
{
    if (!isset($GLOBALS['vaak_bsky_actor_memo']) || !is_array($GLOBALS['vaak_bsky_actor_memo'])) {
        $GLOBALS['vaak_bsky_actor_memo'] = [];
    }
    /** @var array<string,array<string,mixed>|null> $memo */
    $memo = &$GLOBALS['vaak_bsky_actor_memo'];
    $want = [];
    foreach ($dids as $did) {
        $did = trim((string) $did);
        if ($did === '' || !str_starts_with($did, 'did:')) {
            continue;
        }
        if (!array_key_exists($did, $memo)) {
            $want[$did] = true;
        }
    }
    if ($want === []) {
        return;
    }
    $redis = function_exists('ap_redis_client') ? ap_redis_client('cache') : null;
    if (!$redis) {
        foreach (array_keys($want) as $did) {
            $memo[$did] = null;
        }
        return;
    }
    try {
        foreach (array_chunk(array_keys($want), 200) as $chunk) {
            $keys = [];
            foreach ($chunk as $did) {
                $keys[] = ap_bsky_actor_flat_redis_key($did);
            }
            $vals = $redis->mGet($keys);
            if (!is_array($vals)) {
                $vals = array_fill(0, count($chunk), false);
            }
            foreach ($chunk as $i => $did) {
                $raw = $vals[$i] ?? false;
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                $memo[$did] = is_array($decoded) ? $decoded : null;
            }
        }
    } catch (Throwable $e) {
        foreach (array_keys($want) as $did) {
            if (!array_key_exists($did, $memo)) {
                $memo[$did] = null;
            }
        }
    }
}

/**
 * Apply a flat actor memo/Redis blob onto a thin author view.
 *
 * @param array<string,mixed> $author
 * @param array<string,mixed> $flat
 * @return array{0:array<string,mixed>,1:string,2:string,3:string,4:bool}
 */
function ap_bsky_author_apply_flat(array $author, array $flat, string $handle, string $display, string $avatar, bool $handleThin): array
{
    $ch = trim((string) ($flat['handle'] ?? ''));
    $cdn = trim((string) ($flat['displayName'] ?? ''));
    $cav = trim((string) ($flat['avatar'] ?? ''));
    if ($handleThin && $ch !== '' && !str_starts_with($ch, 'did:')) {
        $author['handle'] = $ch;
        $handle = $ch;
        $handleThin = false;
    }
    if ($display === '' && $cdn !== '') {
        $author['displayName'] = $cdn;
        $display = $cdn;
    }
    if ($avatar === '' && $cav !== '') {
        $norm = ap_bsky_avatar_public_url($cav, trim((string) ($author['did'] ?? ''))) ?? '';
        if ($norm !== '') {
            $author['avatar'] = $norm;
            $avatar = $norm;
        }
    }
    return [$author, $handle, $display, $avatar, $handleThin];
}

/**
 * Public Bluesky avatar URL. AppView usually sends an https CDN string. Jetstream
 * and some embeds send a blob ref. The DID must stay unescaped: did%3Aplc%3A 404s.
 */
function ap_bsky_avatar_public_url(mixed $avatar, string $did = ''): ?string
{
    $did = trim($did);
    if (is_string($avatar)) {
        $avatar = trim($avatar);
        if ($avatar === '') {
            return null;
        }
        if (str_starts_with($avatar, 'https://')) {
            return function_exists('ap_profile_sanitize_https_url')
                ? ap_profile_sanitize_https_url($avatar)
                : $avatar;
        }
        if (str_starts_with($did, 'did:') && !str_contains($did, '%') && ap_bsky_avatar_cid_ok($avatar)) {
            return 'https://cdn.bsky.app/img/avatar/plain/' . $did . '/' . $avatar . '@jpeg';
        }
        return null;
    }
    if (!is_array($avatar)) {
        return null;
    }
    $mime = strtolower((string) ($avatar['mimeType'] ?? $avatar['mime'] ?? ''));
    $ext = 'jpeg';
    if (str_contains($mime, 'png')) {
        $ext = 'png';
    } elseif (str_contains($mime, 'webp')) {
        $ext = 'webp';
    } elseif (str_contains($mime, 'gif')) {
        $ext = 'gif';
    }
    $cid = '';
    $ref = $avatar['ref'] ?? null;
    if (is_array($ref)) {
        $cid = trim((string) ($ref['$link'] ?? $ref['link'] ?? ''));
    } elseif (is_string($ref)) {
        $cid = trim($ref);
    }
    if ($cid === '') {
        $cid = trim((string) ($avatar['cid'] ?? $avatar['$link'] ?? ''));
    }
    if (!str_starts_with($did, 'did:') || str_contains($did, '%') || !ap_bsky_avatar_cid_ok($cid)) {
        return null;
    }
    return 'https://cdn.bsky.app/img/avatar/plain/' . $did . '/' . $cid . '@' . $ext;
}

function ap_bsky_avatar_cid_ok(string $cid): bool
{
    $cid = trim($cid);
    $len = strlen($cid);
    return $len >= 20 && $len <= 128 && (bool) preg_match('/^[A-Za-z0-9]+$/', $cid);
}

/**
 * Fill thin AppView/Jetstream author blobs (empty handle/avatar/displayName) from
 * local caches — same idea as Wafrn's users-row join before Home paint.
 *
 * Order: flat DID Redis / request memo → hashed profile cache / bsky_actor_profiles
 * → other bsky_posts columns for this DID.
 * Never blocks on XRPC; optionally enqueues actor refresh when still thin.
 *
 * @param array<string,mixed> $author
 * @return array<string,mixed>
 */
function ap_bsky_enrich_author_view(array $author, int $ownerUserId = 0): array
{
    $did = trim((string) ($author['did'] ?? ''));
    $handle = trim((string) ($author['handle'] ?? ''));
    $display = trim((string) ($author['displayName'] ?? ''));
    $avatar = ap_bsky_avatar_public_url($author['avatar'] ?? null, $did) ?? '';
    $author['avatar'] = $avatar;
    $handleThin = $handle === '' || str_starts_with($handle, 'did:');
    $needs = $handleThin || $display === '' || $avatar === '';
    if (!$needs || $did === '' || !str_starts_with($did, 'did:')) {
        return $author;
    }

    // 0) Request-local flat memo / flat DID Redis (Rust actor-warm).
    $flat = null;
    if (isset($GLOBALS['vaak_bsky_actor_memo']) && is_array($GLOBALS['vaak_bsky_actor_memo'])
        && array_key_exists($did, $GLOBALS['vaak_bsky_actor_memo'])) {
        $flat = $GLOBALS['vaak_bsky_actor_memo'][$did];
    } elseif (function_exists('ap_redis_json_get')) {
        $flat = ap_redis_json_get(ap_bsky_actor_flat_redis_key($did));
        if (!isset($GLOBALS['vaak_bsky_actor_memo']) || !is_array($GLOBALS['vaak_bsky_actor_memo'])) {
            $GLOBALS['vaak_bsky_actor_memo'] = [];
        }
        $GLOBALS['vaak_bsky_actor_memo'][$did] = is_array($flat) ? $flat : null;
    }
    if (is_array($flat) && $flat !== []) {
        [$author, $handle, $display, $avatar, $handleThin] = ap_bsky_author_apply_flat(
            $author,
            $flat,
            $handle,
            $display,
            $avatar,
            $handleThin
        );
        $needs = $handleThin || $display === '' || $avatar === '';
        if (!$needs) {
            return $author;
        }
    }

    // 1) Durable profile cache (filled by actor-refresh / prior AppView profiles).
    if (function_exists('ap_bsky_actor_profile_cache_get')) {
        $cached = ap_bsky_actor_profile_cache_get($did, $ownerUserId > 0 ? $ownerUserId : 0);
        $profile = is_array($cached['profile'] ?? null) ? $cached['profile'] : [];
        if ($profile !== []) {
            $ch = trim((string) ($profile['handle'] ?? ''));
            $cdn = trim((string) ($profile['displayName'] ?? ''));
            $cav = ap_bsky_avatar_public_url($profile['avatar'] ?? null, $did) ?? '';
            if ($handleThin && $ch !== '' && !str_starts_with($ch, 'did:')) {
                $author['handle'] = $ch;
                $handle = $ch;
                $handleThin = false;
            }
            if ($display === '' && $cdn !== '') {
                $author['displayName'] = $cdn;
                $display = $cdn;
            }
            if ($avatar === '' && $cav !== '') {
                $author['avatar'] = $cav;
                $avatar = $cav;
            }
        }
    }

    // 2) Denormalized columns on any prior post by this DID.
    // author_did + indexed_at matches idx_bsky_posts_author_idx. seen_at does not,
    // and sorting the whole author history of a huge table is the wrong plan.
    if ($handleThin || $display === '' || $avatar === '') {
        static $bskyAuthorMemo = [];
        if (!array_key_exists($did, $bskyAuthorMemo)) {
            $bskyAuthorMemo[$did] = null;
            try {
                ap_bsky_posts_migrate();
                $st = ap_db()->prepare(
                    "SELECT author_handle, author_display, author_avatar
                     FROM bsky_posts
                     WHERE author_did = ?
                       AND author_handle IS NOT NULL AND author_handle <> ''
                       AND author_handle NOT LIKE 'did:%'
                     ORDER BY indexed_at DESC
                     LIMIT 1"
                );
                $st->execute([$did]);
                $row = $st->fetch();
                $bskyAuthorMemo[$did] = is_array($row) ? $row : false;
            } catch (Throwable $e) {
                $bskyAuthorMemo[$did] = false;
            }
        }
        $row = $bskyAuthorMemo[$did];
        if (is_array($row)) {
            $ph = trim((string) ($row['author_handle'] ?? ''));
            $pd = trim((string) ($row['author_display'] ?? ''));
            $pa = ap_bsky_avatar_public_url($row['author_avatar'] ?? null, $did) ?? '';
            if ($handleThin && $ph !== '') {
                $author['handle'] = $ph;
                $handle = $ph;
                $handleThin = false;
            }
            if ($display === '' && $pd !== '') {
                $author['displayName'] = $pd;
                $display = $pd;
            }
            if ($avatar === '' && $pa !== '') {
                $author['avatar'] = $pa;
                $avatar = $pa;
            }
        }
        if ($avatar === '') {
            static $bskyAvatarMemo = [];
            if (!array_key_exists($did, $bskyAvatarMemo)) {
                $bskyAvatarMemo[$did] = '';
                try {
                    $stAv = ap_db()->prepare(
                        "SELECT author_avatar
                         FROM bsky_posts
                         WHERE author_did = ?
                           AND author_avatar IS NOT NULL AND author_avatar <> ''
                         ORDER BY indexed_at DESC
                         LIMIT 1"
                    );
                    $stAv->execute([$did]);
                    $av = $stAv->fetchColumn();
                    $bskyAvatarMemo[$did] = is_string($av) ? trim($av) : '';
                } catch (Throwable $e) {
                    $bskyAvatarMemo[$did] = '';
                }
            }
            $pa = ap_bsky_avatar_public_url($bskyAvatarMemo[$did], $did) ?? '';
            if ($pa !== '') {
                $author['avatar'] = $pa;
                $avatar = $pa;
            }
        }
    }

    // Still thin → queue background refresh (Wafrn would block; we stay paint-first).
    if (
        ($handleThin || $avatar === '')
        && $ownerUserId > 0
        && function_exists('ap_bsky_actor_refresh_enqueue')
        && function_exists('ap_bsky_actor_profile_url')
    ) {
        ap_bsky_actor_refresh_enqueue($ownerUserId, ap_bsky_actor_profile_url($did));
    }

    // Rust actor-warm Redis queue (best-effort; mirrors thin-media enqueue).
    if ($handleThin || $avatar === '') {
        $rustPrimary = getenv('VAAK_ACTOR_WARM_RUST_PRIMARY');
        $rustPrimary = $rustPrimary === false
            ? true
            : !in_array(strtolower(trim((string) $rustPrimary)), ['0', 'false', 'off', 'no'], true);
        if ($rustPrimary && function_exists('ap_redis_queue_push')) {
            $lockKey = 'bsky-actor-warm:' . hash('sha256', $did);
            $locked = !function_exists('ap_redis_lock') || ap_redis_lock($lockKey, 45);
            if ($locked) {
                $payload = json_encode([
                    'did' => $did,
                    'owner' => max(0, $ownerUserId),
                    'ts' => time(),
                    'source' => 'thin-author',
                ], JSON_UNESCAPED_SLASHES);
                if (is_string($payload)) {
                    ap_redis_queue_push('bsky_actor_warm', $payload);
                }
            }
        }
    }

    return $author;
}

/**
 * Enrich post.author (+ reason.by for reposts) from local profile caches.
 *
 * @param array<string,mixed> $postOrItem PostView or FeedViewPost
 * @return array<string,mixed>
 */
function ap_bsky_enrich_feed_item_authors(array $postOrItem, int $ownerUserId = 0): array
{
    if (isset($postOrItem['post']) && is_array($postOrItem['post'])) {
        $post = $postOrItem['post'];
        if (is_array($post['author'] ?? null)) {
            $post['author'] = ap_bsky_enrich_author_view($post['author'], $ownerUserId);
        }
        $postOrItem['post'] = $post;
    } elseif (is_array($postOrItem['author'] ?? null)) {
        $postOrItem['author'] = ap_bsky_enrich_author_view($postOrItem['author'], $ownerUserId);
    }
    if (isset($postOrItem['reason']) && is_array($postOrItem['reason'])) {
        $reason = $postOrItem['reason'];
        if (is_array($reason['by'] ?? null)) {
            $reason['by'] = ap_bsky_enrich_author_view($reason['by'], $ownerUserId);
            $postOrItem['reason'] = $reason;
        }
    }
    return $postOrItem;
}

/** Server-only request provenance; never read an owner marker from post JSON. */
function ap_bsky_bookmark_owner_state(string $uri, int $ownerUserId): ?bool
{
    $state = $GLOBALS['vaak_bsky_bookmark_owner_state'][$ownerUserId][trim($uri)] ?? null;
    if (!is_array($state)) return null;
    $session = function_exists('ap_bsky_session_row') ? ap_bsky_session_row($ownerUserId) : null;
    $did = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    return ($state['did'] ?? null) === $did && is_bool($state['bookmarked'] ?? null) ? $state['bookmarked'] : null;
}

function ap_bsky_bookmark_owner_state_set(string $uri, int $ownerUserId, bool $bookmarked, int $priority = 1): void
{
    $uri = trim($uri);
    if ($ownerUserId < 1 || !preg_match('~^at://[^/]+/app\.bsky\.feed\.post/[^/?#]+$~', $uri)) return;
    $session = function_exists('ap_bsky_session_row') ? ap_bsky_session_row($ownerUserId) : null;
    $did = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
    $old = $GLOBALS['vaak_bsky_bookmark_owner_state'][$ownerUserId][$uri] ?? null;
    if (is_array($old) && ($old['did'] ?? null) === $did && (int) ($old['priority'] ?? 0) > $priority) return;
    $GLOBALS['vaak_bsky_bookmark_owner_state'][$ownerUserId][$uri] = ['did'=>$did,'bookmarked'=>$bookmarked,'priority'=>$priority];
}

/** Bind only server-decrypted session access credentials, including refresh. */
function ap_bsky_access_owner_register(string $access, int $ownerUserId, string $did): void
{
    if ($access === '' || $ownerUserId < 1 || $did === '') return;
    $key = hash('sha256', $access);
    $existing = $GLOBALS['vaak_bsky_access_owners'][$key] ?? null;
    if (is_array($existing) && (($existing['owner'] ?? 0) !== $ownerUserId || ($existing['did'] ?? '') !== $did)) {
        $GLOBALS['vaak_bsky_access_owners'][$key] = false;
        return;
    }
    if ($existing === false) return;
    $GLOBALS['vaak_bsky_access_owners'][$key] = ['owner'=>$ownerUserId,'did'=>$did];
}

/** Successful authenticated response only; public/shared JSON has no authority. */
function ap_bsky_authenticated_viewer_response(mixed $json, ?string $bearer, string $nsid): void
{
    if (!in_array($nsid, ['app.bsky.feed.getTimeline', 'app.bsky.feed.getAuthorFeed', 'app.bsky.feed.getFeed', 'app.bsky.feed.getListFeed', 'app.bsky.feed.getActorLikes', 'app.bsky.feed.getPosts', 'app.bsky.feed.getPostThread', 'app.bsky.bookmark.getBookmarks'], true)) return;
    if (!is_string($bearer) || $bearer === '') return;
    $context = $GLOBALS['vaak_bsky_access_owners'][hash('sha256', $bearer)] ?? null;
    if (!is_array($context)) return;
    $owner = (int) ($context['owner'] ?? 0);
    $session = function_exists('ap_bsky_session_row') ? ap_bsky_session_row($owner) : null;
    if (!is_array($session) || ($session['did'] ?? '') !== ($context['did'] ?? null)) return;
    if (!is_array($json)) return;
    $post = static function (mixed $value) use ($owner): void {
        if (!is_array($value) || !is_string($value['uri'] ?? null) || !is_array($value['viewer'] ?? null)) return;
        $viewer = $value['viewer'];
        $flags = array_filter([$viewer['bookmarked'] ?? null, $viewer['bookmark'] ?? null], 'is_bool');
        // Older AppViews omit these optional fields: absence is unknown, not an undo.
        if ($flags !== []) ap_bsky_bookmark_owner_state_set($value['uri'], $owner, in_array(true, $flags, true), 2);
    };
    // Traverse response-defined PostViews only. User-supplied record/value JSON
    // can contain arbitrary uri/viewer keys and must never establish provenance.
    foreach (is_array($json['feed'] ?? null) ? $json['feed'] : [] as $item) $post(is_array($item) ? ($item['post'] ?? null) : null);
    foreach (is_array($json['posts'] ?? null) ? $json['posts'] : [] as $item) $post($item);
    $thread = static function (mixed $value, int $depth = 0) use (&$thread, $post): void {
        if (!is_array($value) || $depth > 32) return;
        $post($value['post'] ?? null);
        if (is_array($value['parent'] ?? null)) $thread($value['parent'], $depth + 1);
        foreach (is_array($value['replies'] ?? null) ? $value['replies'] : [] as $child) $thread($child, $depth + 1);
    };
    $thread($json['thread'] ?? null);
    foreach (is_array($json['bookmarks'] ?? null) ? $json['bookmarks'] : [] as $row) {
        $item = is_array($row) ? ($row['item'] ?? $row['post'] ?? null) : null;
        if (is_array($item) && is_string($item['uri'] ?? null)) ap_bsky_bookmark_owner_state_set($item['uri'], $owner, true, 2);
    }
}

/** Filter display-only engagement; retain authoritative remote policy fields. */
function ap_bsky_viewer_for_owner(array $viewer, int $ownerUserId, string $postUri = ''): array
{
    $did = '';
    if ($ownerUserId > 0 && function_exists('ap_bsky_session_row')) {
        try {
            $session = ap_bsky_session_row($ownerUserId);
            $did = is_array($session) ? trim((string) ($session['did'] ?? '')) : '';
        } catch (Throwable $e) {
            $did = '';
        }
    }
    foreach (['like' => 'app.bsky.feed.like', 'repost' => 'app.bsky.feed.repost'] as $key => $collection) {
        $record = is_string($viewer[$key] ?? null) ? trim($viewer[$key]) : '';
        if ($record === '') continue;
        if ($did === '' || !preg_match('~^at://([^/]+)/([^/]+)/[^/?#]+$~', $record, $match)
            || $match[1] !== $did || $match[2] !== $collection) {
            unset($viewer[$key]);
        }
    }
    unset($viewer['bookmark'], $viewer['bookmarked']);
    if (ap_bsky_bookmark_owner_state($postUri, $ownerUserId) === true) $viewer['bookmarked'] = true;
    return $viewer;
}

/** Load a cached PostView for owner-bound display; shared policy remains intact. */
function ap_bsky_post_item_by_uri(string $bskyUri): ?array
{
    $bskyUri = trim($bskyUri);
    if (!str_starts_with($bskyUri, 'at://')) {
        return null;
    }
    ap_bsky_posts_migrate();
    try {
        $st = ap_db()->prepare(
            'SELECT bsky_uri, raw_json, reason_json, author_did, author_handle, author_display, author_avatar
             FROM bsky_posts WHERE bsky_uri = ? LIMIT 1'
        );
        $st->execute([$bskyUri]);
        $row = $st->fetch();
        if (!is_array($row)) {
            return null;
        }
        $raw = is_string($row['raw_json'] ?? null) ? json_decode((string) $row['raw_json'], true) : null;
        if (!is_array($raw)) {
            return null;
        }
        // Patch denormalized columns onto thin raw author before profile-cache enrich.
        if (is_array($raw['author'] ?? null)) {
            $ah = trim((string) ($row['author_handle'] ?? ''));
            $ad = trim((string) ($row['author_display'] ?? ''));
            $aa = trim((string) ($row['author_avatar'] ?? ''));
            if ($ah !== '' && trim((string) ($raw['author']['handle'] ?? '')) === '') {
                $raw['author']['handle'] = $ah;
            }
            if ($ad !== '' && trim((string) ($raw['author']['displayName'] ?? '')) === '') {
                $raw['author']['displayName'] = $ad;
            }
            if ($aa !== '' && trim((string) ($raw['author']['avatar'] ?? '')) === '') {
                $raw['author']['avatar'] = $aa;
            }
            if (trim((string) ($raw['author']['did'] ?? '')) === '' && trim((string) ($row['author_did'] ?? '')) !== '') {
                $raw['author']['did'] = (string) $row['author_did'];
            }
        }
        $item = ['post' => $raw, 'bsky_uri' => (string) ($row['bsky_uri'] ?? $bskyUri)];
        if (!empty($row['reason_json'])) {
            $reason = json_decode((string) $row['reason_json'], true);
            if (is_array($reason)) {
                $item['reason'] = $reason;
            }
        }
        $ownerId = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
        if (is_array($item['post']['viewer'] ?? null)) {
            $item['post']['viewer'] = ap_bsky_viewer_for_owner($item['post']['viewer'], $ownerId, (string) ($item['post']['uri'] ?? ''));
        }
        return ap_bsky_enrich_feed_item_authors($item, $ownerId);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Load cached posts for an author (newest first).
 *
 * @return list<array{post:array,reason?:array}>
 */
function ap_bsky_posts_for_author(string $authorDid, int $limit = 20, int $offset = 0): array
{
    $authorDid = trim($authorDid);
    if ($authorDid === '' || !str_starts_with($authorDid, 'did:')) {
        return [];
    }
    ap_bsky_posts_migrate();
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    try {
        $st = ap_db()->prepare(
            'SELECT raw_json, reason_json FROM bsky_posts
             WHERE author_did = ?
             ORDER BY indexed_at DESC NULLS LAST, updated_at DESC
             LIMIT ? OFFSET ?'
        );
        $st->execute([$authorDid, $limit, $offset]);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $raw = is_string($row['raw_json'] ?? null) ? json_decode((string) $row['raw_json'], true) : null;
            if (!is_array($raw)) {
                continue;
            }
            $item = ['post' => $raw];
            if (!empty($row['reason_json'])) {
                $reason = json_decode((string) $row['reason_json'], true);
                if (is_array($reason)) {
                    $item['reason'] = $reason;
                }
            }
            $out[] = $item;
        }
        return $out;
    } catch (Throwable $e) {
        // SQLite may not like NULLS LAST
        try {
            $st = ap_db()->prepare(
                'SELECT raw_json, reason_json FROM bsky_posts
                 WHERE author_did = ?
                 ORDER BY indexed_at DESC, updated_at DESC
                LIMIT ? OFFSET ?'
            );
            $st->execute([$authorDid, $limit, $offset]);
            $out = [];
            foreach ($st->fetchAll() ?: [] as $row) {
                $raw = is_string($row['raw_json'] ?? null) ? json_decode((string) $row['raw_json'], true) : null;
                if (!is_array($raw)) {
                    continue;
                }
                $item = ['post' => $raw];
                if (!empty($row['reason_json'])) {
                    $reason = json_decode((string) $row['reason_json'], true);
                    if (is_array($reason)) {
                        $item['reason'] = $reason;
                    }
                }
                $out[] = $item;
            }
            return $out;
        } catch (Throwable $e2) {
            return [];
        }
    }
}

/** Return the cached Bluesky post count for an author without loading bodies. */
function ap_bsky_posts_count_for_author(string $authorDid): int
{
    $authorDid = trim($authorDid);
    if ($authorDid === '' || !str_starts_with($authorDid, 'did:')) {
        return 0;
    }
    $key = 'vaak:profile:bsky-count:v1:' . hash('sha256', $authorDid);
    if (function_exists('ap_redis_json_get')) {
        $cached = ap_redis_json_get($key);
        if (is_array($cached) && isset($cached['count'])) {
            return max(0, (int) $cached['count']);
        }
    }
    try {
        ap_bsky_posts_migrate();
        $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_posts WHERE author_did = ?');
        $st->execute([$authorDid]);
        $count = max(0, (int) $st->fetchColumn());
        if (function_exists('ap_redis_json_set')) {
            ap_redis_json_set($key, ['count' => $count], 60);
        }
        return $count;
    } catch (Throwable $e) {
        return 0;
    }
}

/** Cached mixed-author posts for a VAAK custom list; refreshes are queued lazily. */
function ap_bsky_posts_for_authors(array $authorDids, int $ownerUserId, int $limit = 40): array
{
    $dids = array_values(array_unique(array_filter(array_map('trim', $authorDids), static fn(string $did): bool => str_starts_with($did, 'did:'))));
    if ($ownerUserId < 1 || $dids === []) {
        return [];
    }
    $dids = array_slice($dids, 0, 500);
    foreach ($dids as $did) {
        ap_bsky_author_feed_refresh_enqueue($ownerUserId, $did, 180);
    }
    ap_bsky_posts_migrate();
    $limit = max(1, min(100, $limit));
    $ph = implode(',', array_fill(0, count($dids), '?'));
    try {
        $st = ap_db()->prepare("SELECT raw_json, reason_json FROM bsky_posts WHERE author_did IN ($ph) AND raw_json IS NOT NULL ORDER BY indexed_at DESC NULLS LAST, updated_at DESC LIMIT " . (int) ($limit * 3));
        $st->execute($dids);
    } catch (Throwable $e) {
        try {
            $st = ap_db()->prepare("SELECT raw_json, reason_json FROM bsky_posts WHERE author_did IN ($ph) AND raw_json IS NOT NULL ORDER BY indexed_at DESC, updated_at DESC LIMIT " . (int) ($limit * 3));
            $st->execute($dids);
        } catch (Throwable $e2) {
            return [];
        }
    }
    $items = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $post = is_string($row['raw_json'] ?? null) ? json_decode((string) $row['raw_json'], true) : null;
        if (!is_array($post)) {
            continue;
        }
        $item = ['post' => $post];
        $reason = is_string($row['reason_json'] ?? null) ? json_decode((string) $row['reason_json'], true) : null;
        if (is_array($reason)) {
            $item['reason'] = $reason;
        }
        $items[] = $item;
    }
    if (function_exists('ap_bsky_filter_hidden_authors')) {
        $items = ap_bsky_filter_hidden_authors($ownerUserId, $items);
    }
    return array_slice($items, 0, $limit);
}

function ap_bsky_graph_sync_list(int $ownerUserId, string $kind): array
{
    if ($ownerUserId < 1 || $kind === '') {
        return [];
    }
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare(
            'SELECT * FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = ? ORDER BY updated_at DESC'
        );
        $st->execute([$ownerUserId, $kind]);
        return $st->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Local Bluesky graph edge count (Wafrn-style durable counts; no AppView). */
function ap_bsky_graph_sync_count(int $ownerUserId, string $kind): int
{
    if ($ownerUserId < 1 || $kind === '') {
        return 0;
    }
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare(
            'SELECT COUNT(*) FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = ?'
        );
        $st->execute([$ownerUserId, $kind]);
        return max(0, (int) $st->fetchColumn());
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * True when a Bluesky follow/follower backfill has landed at least once.
 * Meta row kind=meta target_did=graph_sync_v1 is written by the sync worker.
 */
function ap_bsky_graph_sync_ready(int $ownerUserId): bool
{
    if ($ownerUserId < 1) {
        return false;
    }
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = 'meta' AND target_did = 'graph_sync_v1' LIMIT 1"
        );
        $st->execute([$ownerUserId]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * @return array{ok:bool,followers:int,following:int,edge_followers:int,edge_following:int,synced_at?:string}|null
 */
function ap_bsky_graph_sync_profile_counts(int $ownerUserId): ?array
{
    if ($ownerUserId < 1) {
        return null;
    }
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare(
            "SELECT bsky_uri FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = 'meta' AND target_did = 'graph_sync_v1' LIMIT 1"
        );
        $st->execute([$ownerUserId]);
        $raw = $st->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            return null;
        }
        $edgeFollowing = max(0, (int) ($j['following'] ?? 0));
        $edgeFollowers = max(0, (int) ($j['followers'] ?? 0));
        $following = max($edgeFollowing, (int) ($j['profile_following'] ?? $edgeFollowing));
        $followers = max($edgeFollowers, (int) ($j['profile_followers'] ?? $edgeFollowers));
        return [
            'ok' => true,
            'followers' => $followers,
            'following' => $following,
            'edge_followers' => $edgeFollowers,
            'edge_following' => $edgeFollowing,
            'synced_at' => isset($j['synced_at']) ? (string) $j['synced_at'] : null,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/** @return list<array{actor_id:string,username:string,host:string,followed_at:string,bsky_did?:string}> */
function ap_bsky_admin_following_rows(int $ownerUserId, bool $resolveHandles = true): array
{
    $out = [];
    foreach (ap_bsky_graph_sync_list($ownerUserId, 'follow') as $row) {
        $did = trim((string) ($row['target_did'] ?? ''));
        if (!str_starts_with($did, 'did:')) {
            continue;
        }
        $handle = '';
        if ($resolveHandles && function_exists('ap_bsky_actor_profile_cache_get')) {
            $cached = ap_bsky_actor_profile_cache_get($did, $ownerUserId);
            $handle = trim((string) (($cached['profile']['handle'] ?? '') ?: ''));
        }
        $actor = function_exists('ap_bsky_actor_profile_url')
            ? ap_bsky_actor_profile_url($handle !== '' ? $handle : $did)
            : ('https://bsky.app/profile/' . rawurlencode($handle !== '' ? $handle : $did));
        $out[] = [
            // Prefer handle URL when known; DID URL always available via bsky_did aliases.
            'actor_id' => $actor,
            'username' => $handle !== '' ? $handle : $did,
            'host' => 'bsky.app',
            'followed_at' => (string) ($row['updated_at'] ?? gmdate('c')),
            'bsky_did' => $did,
            'bsky_handle' => $handle,
        ];
        if ($resolveHandles && $handle === '' && function_exists('ap_bsky_actor_refresh_enqueue')) {
            ap_bsky_actor_refresh_enqueue($ownerUserId, $did);
        }
    }
    return $out;
}

/** Bluesky accounts that follow this VAAK user (notification ingest, not AP followers table). */
function ap_bsky_admin_follower_rows(int $ownerUserId, string $ownerActorId): array
{
    $out = [];
    $action = defined('AP_BSKY_FOLLOW_ACTION') ? AP_BSKY_FOLLOW_ACTION : 'bsky_follow';
    $ownerActorId = rtrim($ownerActorId, '/');
    if ($ownerActorId === '') {
        return [];
    }
    try {
        $st = ap_db()->prepare(
            "SELECT actor_id, created_at FROM events
             WHERE type = 'Follow' AND action_taken = ?
               AND (target_actor = ? OR target_actor = ?)
             ORDER BY created_at DESC LIMIT 500"
        );
        $st->execute([$action, $ownerActorId, $ownerActorId . '/']);
        $seen = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
            if ($aid === '' || isset($seen[$aid])) {
                continue;
            }
            $seen[$aid] = true;
            $handle = '';
            if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $aid, $hm)) {
                $handle = rawurldecode($hm[1]);
                if (str_starts_with($handle, 'did:')) {
                    $handle = '';
                }
            }
            $out[] = [
                'actor_id' => $aid,
                'username' => $handle,
                'host' => 'bsky.app',
                'followed_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/**
 * Local VAAK actor whose connected Bluesky account is $actorRef
 * (https://bsky.app/profile/{handle|did}, a handle, or a DID), or ''.
 * Used to count a linked VAAK + Bluesky pair as one person.
 */
function ap_bsky_twin_local_actor_id(string $actorRef): string
{
    $ref = rtrim(trim($actorRef), '/');
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)$~i', $ref, $m)) {
        $ref = rawurldecode($m[1]);
    } elseif (str_starts_with($ref, 'https://')) {
        return '';
    }
    $ref = strtolower(ltrim($ref, '@'));
    if ($ref === '') return '';
    static $twins = null;
    if ($twins === null) {
        $twins = [];
        try {
            $st = ap_db()->query(
                'SELECT s.handle, s.did, u.actor_id FROM bsky_sessions s
                 JOIN ap_users u ON u.id = s.owner_user_id'
            );
            foreach ($st ? $st->fetchAll() : [] as $row) {
                $local = rtrim((string) ($row['actor_id'] ?? ''), '/');
                if ($local === '') continue;
                foreach (['handle', 'did'] as $col) {
                    $k = strtolower(trim((string) ($row[$col] ?? '')));
                    if ($k !== '') $twins[$k] = $local;
                }
            }
        } catch (Throwable $e) {
            $twins = [];
        }
    }
    return $twins[$ref] ?? '';
}

function ap_bsky_merge_follow_rows(array $base, array $extra): array
{
    // Rows only: a stray scalar would make usort's typed closure throw.
    $base = array_values(array_filter($base, 'is_array'));
    $seen = [];
    foreach ($base as $row) {
        $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if ($aid !== '') {
            $seen[$aid] = true;
        }
    }
    foreach ($extra as $row) {
        if (!is_array($row)) {
            continue;
        }
        $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if ($aid === '' || isset($seen[$aid])) {
            continue;
        }
        $seen[$aid] = true;
        $base[] = $row;
    }
    usort($base, static function (array $a, array $b): int {
        $ta = strtotime((string) ($a['followed_at'] ?? '')) ?: 0;
        $tb = strtotime((string) ($b['followed_at'] ?? '')) ?: 0;
        return $tb <=> $ta;
    });
    return $base;
}

/**
 * For the "All" Followers/Following list: drop a Bluesky row when the same
 * person's local VAAK account is already in $rows, so a linked pair lists
 * once. The Fediverse and Bluesky tabs, and relationship id sets, keep both.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function ap_bsky_collapse_twin_rows(array $rows): array
{
    $local = [];
    foreach ($rows as $row) {
        $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if (str_starts_with($aid, 'https://mkultra.monster/users/')) {
            $local[$aid] = true;
        }
    }
    if ($local === []) {
        return array_values($rows);
    }
    $out = [];
    foreach ($rows as $row) {
        $aid = rtrim((string) ($row['actor_id'] ?? ''), '/');
        if (str_starts_with($aid, 'https://bsky.app/profile/')) {
            $twin = ap_bsky_twin_local_actor_id($aid);
            if ($twin !== '' && isset($local[$twin])) {
                continue;
            }
        }
        $out[] = $row;
    }
    return $out;
}

/** Queue connected-profile public counts without making profile HTML wait on XRPC. */
function ap_bsky_profile_counts_enqueue(int $ownerUserId, string $handle): bool
{
    $handle = ltrim(trim($handle), '@');
    if ($ownerUserId < 1 || $handle === '' || !preg_match('/^[a-z0-9][a-z0-9._:-]*$/i', $handle)
        || str_ends_with(strtolower($handle), '.ap.brid.gy') || str_ends_with(strtolower($handle), '.brid.gy')
        || !ap_bsky_actor_refresh_migrate()) {
        return false;
    }
    $actorRef = '__vaak_profile_counts__:' . strtolower($handle);
    $now = gmdate('c');
    try {
        $st = ap_db()->prepare('SELECT status, queued_at FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ? LIMIT 1');
        $st->execute([$ownerUserId, $actorRef]);
        $existing = $st->fetch();
        if (is_array($existing)) {
            $status = (string) ($existing['status'] ?? '');
            $queuedAt = strtotime((string) ($existing['queued_at'] ?? '')) ?: 0;
            if (in_array($status, ['pending', 'processing'], true)
                || ($status === 'succeeded' && $queuedAt > time() - 120)) {
                return true;
            }
        }
        $up = ap_db()->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = 'pending', queued_at = excluded.queued_at, next_attempt_at = excluded.next_attempt_at, attempts = 0, locked_at = NULL, last_error = NULL WHERE bsky_actor_refresh_queue.status IN ('succeeded', 'failed')");
        $up->execute([$ownerUserId, $actorRef, $now, $now]);
        return true;
    } catch (Throwable $e) {
        error_log('[ap-bsky] profile counts enqueue failed');
        return false;
    }
}

/** Coalesce a fresh authenticated pull of an author's feed onto the durable profile-refresh queue. */
function ap_bsky_author_feed_refresh_enqueue(int $ownerUserId, string $authorDid, int $freshForSec = 180, ?PDO $db = null): void
{
    $authorDid = trim($authorDid);
    if ($ownerUserId < 1 || !str_starts_with($authorDid, 'did:')) {
        return;
    }
    $db ??= ap_db();
    ap_bsky_posts_migrate($db);
    $freshForSec = max(30, min(3600, $freshForSec));
    try {
        $st = $db->prepare('SELECT MAX(seen_at) FROM bsky_posts WHERE author_did = ?');
        $st->execute([$authorDid]);
        $lastPostSeen = strtotime((string) ($st->fetchColumn() ?: '')) ?: 0;
        if ($lastPostSeen > time() - $freshForSec) {
            return;
        }
        // An empty author feed still needs a short cooldown after a successful pull.
        if (ap_bsky_actor_refresh_migrate($db)) {
            $st = $db->prepare("SELECT status, queued_at FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ? LIMIT 1");
            $st->execute([$ownerUserId, $authorDid]);
            $job = $st->fetch();
            if (is_array($job)) {
                if (in_array((string) ($job['status'] ?? ''), ['pending', 'processing'], true)) {
                    return;
                }
                $lastAttempt = strtotime((string) ($job['queued_at'] ?? '')) ?: 0;
                if ((string) ($job['status'] ?? '') === 'succeeded' && $lastAttempt > time() - $freshForSec) {
                    return;
                }
            }
        }
        ap_bsky_actor_refresh_enqueue($ownerUserId, $authorDid, true, $db);
    } catch (Throwable $e) {
        // Keep a background-refresh failure from breaking profile/timeline rendering.
    }
}


/**
 * Remove a Bluesky post from the durable cache when AppView/PDS say it is gone.
 * Does not delete dual-publish map rows (those need local Note + federation Delete).
 *
 * @return bool True when a bsky_posts row was removed
 */
function ap_bsky_tombstone_uri(string $uri, ?int $ownerUserId = null, bool $remember = false): bool
{
    $uri = trim($uri);
    if (!str_starts_with($uri, 'at://')) {
        return false;
    }
    ap_bsky_posts_migrate();
    // Only an author's own delete commit is remembered. AppView can also
    // omit a post for a takedown it later lifts, so those stay re-cacheable.
    if ($remember) {
        ap_bsky_post_gone_remember($uri);
    }
    $removed = false;
    try {
        $st = ap_db()->prepare('DELETE FROM bsky_posts WHERE bsky_uri = ?');
        $st->execute([$uri]);
        $removed = $st->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('[ap-bsky] tombstone_uri posts: ' . $e->getMessage());
    }
    try {
        ap_db()->prepare('DELETE FROM bsky_post_observations WHERE bsky_uri = ?')->execute([$uri]);
    } catch (Throwable $e) {
        // Older installations may not have run the shared-observation migration yet.
    }
    // Drop orphan link rows that are not protecting a local crosspost map.
    try {
        ap_db()->prepare(
            'DELETE FROM bsky_post_links
             WHERE bsky_uri = ?
               AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri = bsky_post_links.bsky_uri)'
        )->execute([$uri]);
    } catch (Throwable $e) {
        try {
            ap_db()->prepare(
                'DELETE FROM bsky_post_links
                 WHERE bsky_uri = ?
                   AND bsky_uri NOT IN (SELECT bsky_uri FROM bsky_crossposts WHERE bsky_uri IS NOT NULL)'
            )->execute([$uri]);
        } catch (Throwable $e2) {
            // ignore
        }
    }
    if (function_exists('ap_mention_soft_delete_at_uri')) {
        ap_mention_soft_delete_at_uri($uri);
    }
    if ($removed) {
        $owners = [];
        if ($ownerUserId !== null && $ownerUserId > 0) {
            $owners[] = $ownerUserId;
        } else {
            try {
                foreach (ap_db()->query('SELECT owner_user_id FROM bsky_sessions')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $oid) {
                    $oid = (int) $oid;
                    if ($oid > 0) {
                        $owners[] = $oid;
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
        foreach (array_unique($owners) as $oid) {
            if (function_exists('ap_bsky_tl_cache_clear_owner')) {
                ap_bsky_tl_cache_clear_owner((int) $oid);
            }
            if (function_exists('ap_timeline_cache_invalidate_owner')) {
                ap_timeline_cache_invalidate_owner((int) $oid);
            } elseif (function_exists('admin_tl_cache_clear_owner')) {
                admin_tl_cache_clear_owner((int) $oid);
            } elseif (function_exists('ap_fragment_tl_invalidate')) {
                ap_fragment_tl_invalidate((int) $oid);
            }
        }
    }
    return $removed;
}

/**
 * Delete sweep for cached posts by accounts that no VAAK user follows.
 *
 * Jetstream only carries commits from followed DIDs and VAAK's own accounts
 * (wanted-dids.json), so a stranger's post that reached Home as a
 * recommendation, a followed hashtag, a quote or a reply parent stayed
 * cached after its author deleted it. This asks AppView about those posts
 * at fixed ages (AP_BSKY_GONE_CHECK_POINTS) and removes the ones it no longer
 * returns. Only a successful getPosts answer counts: a failed call checks
 * nothing and removes nothing.
 *
 * @return array{checked:int,removed:int,failed:int}
 */
function ap_bsky_gone_sweep(int $batch = AP_BSKY_GONE_SWEEP_BATCH, float $budgetSec = 8.0, ?int $now = null): array
{
    $out = ['checked' => 0, 'removed' => 0, 'failed' => 0];
    $now ??= time();
    $started = microtime(true);
    ap_bsky_posts_migrate();
    ap_bsky_post_gone_migrate();
    $since = gmdate('c', $now - AP_BSKY_GONE_SWEEP_WINDOW - 86400);
    try {
        $st = ap_db()->prepare(
            "SELECT p.bsky_uri, COALESCE(p.published_at, p.indexed_at, ''), c.checked_at
             FROM bsky_posts p
             LEFT JOIN bsky_post_gone_checks c ON c.bsky_uri = p.bsky_uri
             WHERE p.seen_at >= ?
               AND NOT EXISTS (SELECT 1 FROM bsky_sessions s WHERE s.did = p.author_did)
               AND NOT EXISTS (
                 SELECT 1 FROM bsky_graph_sync g
                 WHERE g.kind = 'follow' AND g.target_did = p.author_did
               )
             ORDER BY p.seen_at DESC
             LIMIT 3000"
        );
        $st->execute([$since]);
        $rows = $st->fetchAll(PDO::FETCH_NUM) ?: [];
    } catch (Throwable $e) {
        error_log('[ap-bsky] gone sweep select: ' . $e->getMessage());
        return $out;
    }
    $due = [];
    foreach ($rows as $row) {
        $uri = (string) ($row[0] ?? '');
        if (!str_starts_with($uri, 'at://') || !str_contains($uri, '/app.bsky.feed.post/')) {
            continue;
        }
        $published = strtotime((string) ($row[1] ?? ''));
        if ($published === false) {
            continue;
        }
        $checked = isset($row[2]) && $row[2] !== null ? strtotime((string) $row[2]) : null;
        if (ap_bsky_gone_check_due($published, $checked === false ? null : $checked, $now)) {
            $due[] = $uri;
            if (count($due) >= max(1, $batch)) {
                break;
            }
        }
    }
    if ($due === []) {
        return $out;
    }
    $stamp = gmdate('c', $now);
    foreach (array_chunk($due, 25) as $chunk) {
        if (microtime(true) - $started > $budgetSec) {
            break;
        }
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
            'uris' => implode(',', $chunk),
        ], null, null, 6);
        if (empty($got['ok']) || !is_array($got['json']['posts'] ?? null)) {
            $out['failed'] += count($chunk);
            continue;
        }
        $found = [];
        foreach ($got['json']['posts'] as $post) {
            $u = is_array($post) ? trim((string) ($post['uri'] ?? '')) : '';
            if ($u !== '') {
                $found[$u] = true;
            }
        }
        foreach ($chunk as $uri) {
            $out['checked']++;
            if (isset($found[$uri])) {
                try {
                    ap_db()->prepare(
                        'INSERT INTO bsky_post_gone_checks (bsky_uri, checked_at) VALUES (?, ?)
                         ON CONFLICT (bsky_uri) DO UPDATE SET checked_at = excluded.checked_at'
                    )->execute([$uri, $stamp]);
                } catch (Throwable $e) {
                    // The next sweep asks again.
                }
                continue;
            }
            if (ap_bsky_tombstone_uri($uri)) {
                $out['removed']++;
            }
            try {
                ap_db()->prepare('DELETE FROM bsky_post_gone_checks WHERE bsky_uri = ?')->execute([$uri]);
            } catch (Throwable $e) {
                // Pruned with the post cache.
            }
        }
    }
    return $out;
}

/**
 * Batch-check AppView getPosts and tombstone URIs that no longer resolve.
 *
 * @param list<string> $uris
 * @return int Number of tombstoned URIs
 */
function ap_bsky_purge_missing_uris(array $uris, ?int $ownerUserId = null): int
{
    $clean = [];
    foreach ($uris as $uri) {
        $uri = trim((string) $uri);
        if (str_starts_with($uri, 'at://')) {
            $clean[$uri] = true;
        }
    }
    $list = array_keys($clean);
    if ($list === []) {
        return 0;
    }
    $tombstoned = 0;
    foreach (array_chunk($list, 25) as $chunk) {
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
            'uris' => implode(',', $chunk),
        ], null, null, 10);
        $found = [];
        if (!empty($got['ok']) && is_array($got['json']['posts'] ?? null)) {
            foreach ($got['json']['posts'] as $post) {
                if (!is_array($post)) {
                    continue;
                }
                $u = trim((string) ($post['uri'] ?? ''));
                if (str_starts_with($u, 'at://')) {
                    $found[$u] = true;
                }
            }
        } elseif (empty($got['ok'])) {
            // Network/API failure — do not mass-tombstone on a bad response.
            continue;
        }
        foreach ($chunk as $uri) {
            if (isset($found[$uri])) {
                continue;
            }
            // A VAAK account's own posts vanish from the AppView when Bluesky
            // takes the account down or labels it. Keep them cached (thread
            // tips, profile tabs, reply CIDs) unless their PDS confirms the
            // delete.
            if (ap_bsky_uri_is_session_repo($uri)) {
                $probe = ap_bsky_get_record_direct($uri, 4);
                if (empty($probe['not_found'])) {
                    continue;
                }
            }
            if (ap_bsky_tombstone_uri($uri, $ownerUserId)) {
                $tombstoned++;
            }
        }
    }
    return $tombstoned;
}

/**
 * After an author feed page is fetched, drop local cache rows in that time
 * window that AppView no longer returns (deleted on PDS).
 *
 * @param list<array<string,mixed>> $feed
 * @return int Tombstoned count
 */
function ap_bsky_reconcile_author_cache_deletes(string $authorDid, array $feed, ?int $ownerUserId = null): int
{
    $authorDid = trim($authorDid);
    if (!str_starts_with($authorDid, 'did:') || $feed === []) {
        return 0;
    }
    $live = [];
    $oldest = null;
    foreach ($feed as $item) {
        if (!is_array($item)) {
            continue;
        }
        $post = is_array($item['post'] ?? null) ? $item['post'] : null;
        if ($post === null) {
            continue;
        }
        $uri = trim((string) ($post['uri'] ?? ''));
        if (str_starts_with($uri, 'at://')) {
            $live[$uri] = true;
        }
        $rec = is_array($post['record'] ?? null) ? $post['record'] : [];
        $ts = strtotime((string) ($rec['createdAt'] ?? $post['indexedAt'] ?? '')) ?: null;
        if ($ts !== null && ($oldest === null || $ts < $oldest)) {
            $oldest = $ts;
        }
    }
    if ($live === [] || $oldest === null) {
        return 0;
    }
    // Small slack so clock skew does not keep a just-deleted sibling.
    $cutoff = gmdate('c', max(0, $oldest - 120));
    ap_bsky_posts_migrate();
    $candidates = [];
    try {
        $st = ap_db()->prepare(
            'SELECT bsky_uri FROM bsky_posts
             WHERE author_did = ?
               AND (
                 (published_at IS NOT NULL AND published_at >= ?)
                 OR (indexed_at IS NOT NULL AND indexed_at >= ?)
               )'
        );
        $st->execute([$authorDid, $cutoff, $cutoff]);
        $candidates = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
        return 0;
    }
    $missing = [];
    foreach ($candidates as $uri) {
        if ($uri !== '' && !isset($live[$uri])) {
            $missing[] = $uri;
        }
    }
    // Confirm with AppView before deleting (author feed filters can omit posts:
    // posts_and_author_threads leaves out replies to others, so a busy replier
    // has many). One getPosts per 25 URIs, not one per URI: the per-URI calls
    // took actor jobs past the cron's 540 s limit on 2026-12-03.
    return $missing === [] ? 0 : ap_bsky_purge_missing_uris($missing, $ownerUserId);
}

/**
 * Prune durable Bluesky posts older than cutoff (ISO-8601), same window as events.
 *
 * @return array{posts:int,links:int}
 */

/**
 * After a Home timeline warm, sample recent cached posts from authors in the
 * feed and tombstone any AppView says are gone (deleted on PDS).
 *
 * @param list<array<string,mixed>> $feed
 * @return int
 */
function ap_bsky_reconcile_timeline_cache_deletes(int $ownerUserId, array $feed): int
{
    if ($ownerUserId < 1 || $feed === []) {
        return 0;
    }
    $live = [];
    $authors = [];
    foreach ($feed as $item) {
        if (!is_array($item)) {
            continue;
        }
        $post = is_array($item['post'] ?? null) ? $item['post'] : null;
        if ($post === null) {
            continue;
        }
        $uri = trim((string) ($post['uri'] ?? ''));
        if (str_starts_with($uri, 'at://')) {
            $live[$uri] = true;
        }
        $did = trim((string) ($post['author']['did'] ?? ''));
        if (str_starts_with($did, 'did:')) {
            $authors[$did] = true;
        }
    }
    $authorList = array_keys($authors);
    if ($authorList === []) {
        return 0;
    }
    // Cap authors sampled per warm to keep XRPC cheap.
    $authorList = array_slice($authorList, 0, 12);
    ap_bsky_posts_migrate();
    $cutoff = gmdate('c', time() - 14 * 86400);
    $ph = implode(',', array_fill(0, count($authorList), '?'));
    $params = $authorList;
    $params[] = $cutoff;
    $candidates = [];
    try {
        $st = ap_db()->prepare(
            "SELECT bsky_uri FROM bsky_posts
             WHERE author_did IN ($ph)
               AND seen_at >= ?
             ORDER BY seen_at DESC
             LIMIT 40"
        );
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) {
            $uri = (string) $uri;
            if ($uri !== '' && !isset($live[$uri])) {
                $candidates[] = $uri;
            }
        }
    } catch (Throwable $e) {
        return 0;
    }
    if ($candidates === []) {
        return 0;
    }
    return ap_bsky_purge_missing_uris(array_slice($candidates, 0, 25), $ownerUserId);
}

function ap_bsky_posts_prune(string $cutoffIso, bool $dryRun = false): array
{
    ap_bsky_posts_migrate();
    ap_bsky_post_links_migrate();
    $posts = 0;
    $links = 0;
    try {
        $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_posts WHERE seen_at < ?');
        $st->execute([$cutoffIso]);
        $posts = (int) $st->fetchColumn();
        if ($posts > 0 && !$dryRun) {
            $del = ap_db()->prepare('DELETE FROM bsky_posts WHERE seen_at < ?');
            $del->execute([$cutoffIso]);
            $posts = $del->rowCount();
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] posts_prune: ' . $e->getMessage());
        $posts = 0;
    }
    // Orphan link rows: not in posts and not a local crosspost map.
    try {
        $sql = 'SELECT COUNT(*) FROM bsky_post_links l
                WHERE NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = l.bsky_uri)
                  AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri = l.bsky_uri)
                  AND l.seen_at < ?';
        $st = ap_db()->prepare($sql);
        $st->execute([$cutoffIso]);
        $links = (int) $st->fetchColumn();
        if ($links > 0 && !$dryRun) {
            $del = ap_db()->prepare(
                'DELETE FROM bsky_post_links
                 WHERE bsky_uri IN (
                   SELECT l.bsky_uri FROM bsky_post_links l
                   WHERE NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = l.bsky_uri)
                     AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri = l.bsky_uri)
                     AND l.seen_at < ?
                 )'
            );
            // Fallback simpler delete for SQLite
            try {
                $del->execute([$cutoffIso]);
                $links = $del->rowCount();
            } catch (Throwable $e) {
                $del2 = ap_db()->prepare(
                    'DELETE FROM bsky_post_links WHERE seen_at < ?
                     AND bsky_uri NOT IN (SELECT bsky_uri FROM bsky_posts)
                     AND bsky_uri NOT IN (SELECT bsky_uri FROM bsky_crossposts WHERE bsky_uri IS NOT NULL)'
                );
                $del2->execute([$cutoffIso]);
                $links = $del2->rowCount();
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_links orphan prune: ' . $e->getMessage());
        $links = 0;
    }
    // Orphan observation rows: every reader joins them to bsky_posts, so a row
    // whose post is gone does nothing. Nothing else removed them, and they had
    // grown to about 3x the post cache.
    $observations = 0;
    try {
        ap_bsky_post_observations_migrate();
        $orphanWhere = 'o.last_seen_at < ? AND NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = o.bsky_uri)';
        if ($dryRun) {
            $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_post_observations o WHERE ' . $orphanWhere);
            $st->execute([$cutoffIso]);
            $observations = (int) $st->fetchColumn();
        } else {
            $del = ap_db()->prepare('DELETE FROM bsky_post_observations AS o WHERE ' . $orphanWhere);
            $del->execute([$cutoffIso]);
            $observations = $del->rowCount();
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post_observations orphan prune: ' . $e->getMessage());
        $observations = 0;
    }
    // Remembered deletes and sweep stamps age out with the post cache.
    $gone = 0;
    try {
        ap_bsky_post_gone_migrate();
        if ($dryRun) {
            $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_post_gone WHERE deleted_at < ?');
            $st->execute([$cutoffIso]);
            $gone = (int) $st->fetchColumn();
        } else {
            $del = ap_db()->prepare('DELETE FROM bsky_post_gone WHERE deleted_at < ?');
            $del->execute([$cutoffIso]);
            $gone = $del->rowCount();
            ap_db()->prepare(
                'DELETE FROM bsky_post_gone_checks AS c
                 WHERE c.checked_at < ?
                    OR NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri = c.bsky_uri)'
            )->execute([gmdate('c', time() - AP_BSKY_GONE_SWEEP_WINDOW - 86400)]);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] post gone prune: ' . $e->getMessage());
        $gone = 0;
    }
    return ['posts' => $posts, 'links' => $links, 'observations' => $observations, 'gone' => $gone];
}

/**
 * Index FEP-fffd / Wafrn blueskyUri markers from an inbound AS2 Note.
 *
 * @param array<string,mixed> $note
 */
function ap_bsky_index_as2_note_links(array $note): void
{
    $apId = '';
    if (isset($note['id']) && is_string($note['id']) && str_starts_with($note['id'], 'https://')) {
        $apId = rtrim($note['id'], '/');
    }
    $bskyUri = '';
    $bskyCid = null;
    if (!empty($note['blueskyUri']) && is_string($note['blueskyUri']) && str_starts_with($note['blueskyUri'], 'at://')) {
        $bskyUri = trim($note['blueskyUri']);
    }
    if (!empty($note['blueskyCid']) && is_string($note['blueskyCid'])) {
        $bskyCid = trim($note['blueskyCid']);
    }
    $urlField = $note['url'] ?? null;
    $urls = [];
    if (is_string($urlField)) {
        $urls[] = $urlField;
    } elseif (is_array($urlField)) {
        $urls = $urlField;
    }
    foreach ($urls as $u) {
        if (is_string($u) && str_starts_with($u, 'at://') && $bskyUri === '') {
            $bskyUri = $u;
        }
        if (!is_array($u)) {
            continue;
        }
        $href = trim((string) ($u['href'] ?? ''));
        $rel = $u['rel'] ?? null;
        $rels = is_array($rel) ? $rel : [$rel];
        $isProxy = false;
        foreach ($rels as $r) {
            if (is_string($r) && ($r === 'alternate' || $r === 'canonical')) {
                $isProxy = true;
                break;
            }
        }
        // Wafrn / Bridgy often omit rel; still accept at:// Link hrefs.
        if ($href !== '' && str_starts_with($href, 'at://') && ($isProxy || $bskyUri === '')) {
            $bskyUri = $href;
        }
    }
    if ($bskyUri === '') {
        return;
    }
    ap_bsky_post_link_upsert($bskyUri, $bskyCid, $apId !== '' ? $apId : null, $apId !== '' ? $apId : null);
}

/**
 * @return array{ok:bool,error?:string,preferences?:list<array>}
 */
function ap_bsky_get_preferences(int $ownerUserId): array
{
    $cachePath = sys_get_temp_dir() . '/vaak-bsky-prefs-' . $ownerUserId . '.json';
    if (is_file($cachePath) && (time() - (int) @filemtime($cachePath)) < 600) {
        $raw = @file_get_contents($cachePath);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($j) && isset($j['preferences']) && is_array($j['preferences'])) {
            return ['ok' => true, 'preferences' => $j['preferences'], 'cached' => true];
        }
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $lastErr = 'getPreferences failed';
    $res = null;
    foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
        $attempt = ap_bsky_xrpc($apiHost, 'app.bsky.actor.getPreferences', 'GET', null, null, (string) $tok['access'], 12);
        if (($attempt['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $attempt = ap_bsky_xrpc($apiHost, 'app.bsky.actor.getPreferences', 'GET', null, null, (string) $tok['access'], 12);
        }
        if (!empty($attempt['ok']) && is_array($attempt['json'] ?? null)) {
            $res = $attempt;
            break;
        }
        $lastErr = (string) ($attempt['error'] ?? $lastErr);
    }
    if ($res === null) {
        return ['ok' => false, 'error' => $lastErr];
    }
    $prefs = is_array($res['json']['preferences'] ?? null) ? $res['json']['preferences'] : [];
    @file_put_contents($cachePath, json_encode(['preferences' => $prefs], JSON_UNESCAPED_SLASHES), LOCK_EX);
    return ['ok' => true, 'preferences' => $prefs];
}

/**
 * @param list<array> $preferences
 * @return array{
 *   mergeFeedEnabled:bool,
 *   hideReplies:bool,
 *   hideReposts:bool,
 *   hideQuotePosts:bool,
 *   hideRepliesByUnfollowed:bool,
 *   pinned:list<array{id:string,type:string,value:string}>,
 *   savedFeedUris:list<string>
 * }
 */
function ap_bsky_parse_feed_prefs(array $preferences): array
{
    $out = [
        'mergeFeedEnabled' => false,
        'hideReplies' => false,
        'hideReposts' => false,
        'hideQuotePosts' => false,
        'hideRepliesByUnfollowed' => true,
        'pinned' => [],
        'savedFeedUris' => [],
    ];
    $savedV2 = null;
    $savedV1 = null;
    foreach ($preferences as $pref) {
        if (!is_array($pref)) {
            continue;
        }
        $type = (string) ($pref['$type'] ?? '');
        if ($type === 'app.bsky.actor.defs#feedViewPref' && (string) ($pref['feed'] ?? '') === 'home') {
            $out['hideReplies'] = !empty($pref['hideReplies']);
            $out['hideReposts'] = !empty($pref['hideReposts']);
            $out['hideQuotePosts'] = !empty($pref['hideQuotePosts']);
            if (array_key_exists('hideRepliesByUnfollowed', $pref)) {
                $out['hideRepliesByUnfollowed'] = !empty($pref['hideRepliesByUnfollowed']);
            }
            // Unspecced lab flag used by official Bluesky app.
            $out['mergeFeedEnabled'] = !empty($pref['lab_mergeFeedEnabled']);
        }
        if ($type === 'app.bsky.actor.defs#savedFeedsPrefV2') {
            $savedV2 = $pref;
        }
        if ($type === 'app.bsky.actor.defs#savedFeedsPref') {
            $savedV1 = $pref;
        }
    }
    if (is_array($savedV2) && is_array($savedV2['items'] ?? null)) {
        foreach ($savedV2['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $t = (string) ($item['type'] ?? '');
            $v = (string) ($item['value'] ?? '');
            $id = (string) ($item['id'] ?? $v);
            if ($t === '' || $v === '') {
                continue;
            }
            if (!empty($item['pinned'])) {
                $out['pinned'][] = ['id' => $id, 'type' => $t, 'value' => $v];
            }
            if (($t === 'feed' || $t === 'list') && str_starts_with($v, 'at://')) {
                $out['savedFeedUris'][] = $v;
            }
        }
    } elseif (is_array($savedV1)) {
        foreach ((array) ($savedV1['pinned'] ?? []) as $uri) {
            if (!is_string($uri) || !str_starts_with($uri, 'at://')) {
                continue;
            }
            $out['pinned'][] = ['id' => $uri, 'type' => 'feed', 'value' => $uri];
            $out['savedFeedUris'][] = $uri;
        }
        foreach ((array) ($savedV1['saved'] ?? []) as $uri) {
            if (is_string($uri) && str_starts_with($uri, 'at://')) {
                $out['savedFeedUris'][] = $uri;
            }
        }
    }
    $out['savedFeedUris'] = array_values(array_unique($out['savedFeedUris']));
    // Ensure Following tab exists first when timeline pin missing.
    $hasTimeline = false;
    foreach ($out['pinned'] as $p) {
        if (($p['type'] ?? '') === 'timeline') {
            $hasTimeline = true;
            break;
        }
    }
    if (!$hasTimeline) {
        array_unshift($out['pinned'], ['id' => 'following', 'type' => 'timeline', 'value' => 'following']);
    }
    return $out;
}

/** Seconds a custom feed's first page stays fresh in Redis. */
const AP_BSKY_CUSTOM_FEED_HEAD_TTL = 90;
/** Seconds an older (cursor) page stays cached; cursor pages barely change. */
const AP_BSKY_CUSTOM_FEED_PAGE_TTL = 600;
/** Seconds a head page may be served stale while a refetch is busy or failing. */
const AP_BSKY_CUSTOM_FEED_STALE_TTL = 900;
/** Head posts copied into bsky_posts per real fetch (Home recommendations read them). */
const AP_BSKY_CUSTOM_FEED_INDEX_HEAD = 8;

/**
 * Per-owner generation folded into every custom feed cache key. Bumping it
 * (one INCR) retires all of that owner's cached pages without a key scan.
 */
function ap_bsky_custom_feed_cache_gen(int $ownerUserId, bool $bump = false): int
{
    $redis = function_exists('ap_redis_client') ? ap_redis_client('cache') : null;
    if (!$redis || $ownerUserId < 1) {
        return 0;
    }
    $key = 'vaak:bsky:feed:gen:v1:' . $ownerUserId;
    try {
        if ($bump) {
            $gen = (int) $redis->incr($key);
            $redis->expire($key, 86400 * 7);
            return $gen;
        }
        return (int) ($redis->get($key) ?: 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function ap_bsky_custom_feed_cache_key(int $ownerUserId, string $feedUri, ?string $cursor, int $limit): string
{
    $page = ($cursor === null || $cursor === '') ? 'head' : substr(hash('sha256', $cursor), 0, 20);
    return 'vaak:bsky:feed:v1:' . $ownerUserId . ':g' . ap_bsky_custom_feed_cache_gen($ownerUserId)
        . ':' . substr(hash('sha256', $feedUri), 0, 24) . ':' . $page . ':' . $limit;
}

/** Retire every cached custom feed page for one owner (after a like, delete, block...). */
function ap_bsky_custom_feed_cache_clear_owner(int $ownerUserId): void
{
    ap_bsky_custom_feed_cache_gen($ownerUserId, true);
}

/**
 * One page of a Bluesky custom feed or list feed, fetched only when someone
 * is looking at it. Nothing polls feeds in the background.
 *
 * Pages are cached in Redis (head 90 s, cursor pages 10 min) and a lock keeps
 * two tabs from fetching the same page twice. A busy or failed refetch of the
 * head serves the last good copy for up to 15 min. AppView already sends fully
 * hydrated posts, so pages are not written to bsky_posts; only a few head
 * posts per real fetch are copied after the response (Home recommendations
 * read them). Blocks and mutes are applied on every read, cached or not.
 *
 * @return array{ok:bool,error?:string,feed?:list<array>,cursor?:?string,source?:string,cache?:string}
 */
function ap_bsky_get_custom_feed(int $ownerUserId, string $feedUri, int $limit = 40, ?string $cursor = null): array
{
    $feedUri = trim($feedUri);
    if (!str_starts_with($feedUri, 'at://')) {
        return ['ok' => false, 'error' => 'Invalid feed URI'];
    }
    $limit = max(1, min(50, $limit));
    $isHead = ($cursor === null || $cursor === '');
    $redisOn = function_exists('ap_redis_json_get') && function_exists('ap_redis_json_set');
    $cacheKey = ap_bsky_custom_feed_cache_key($ownerUserId, $feedUri, $cursor, $limit);
    $staleKey = $cacheKey . ':stale';
    $fromCache = static function (?array $hit, string $tag) use ($ownerUserId): ?array {
        if (!is_array($hit) || !is_array($hit['feed'] ?? null)) {
            return null;
        }
        return [
            'ok' => true,
            'feed' => ap_bsky_filter_hidden_authors($ownerUserId, $hit['feed']),
            'cursor' => isset($hit['cursor']) && is_string($hit['cursor']) && $hit['cursor'] !== '' ? $hit['cursor'] : null,
            'source' => 'feed',
            'cache' => $tag,
        ];
    };
    if ($redisOn) {
        $hit = $fromCache(ap_redis_json_get($cacheKey), 'hit');
        if ($hit !== null) {
            return $hit;
        }
    }
    $lockKey = 'bsky-feed:' . substr(hash('sha256', $cacheKey), 0, 32);
    $locked = function_exists('ap_redis_lock') ? ap_redis_lock($lockKey, 10) : false;
    if (!$locked && $redisOn && function_exists('ap_redis_lock')) {
        // Another request is fetching this exact page. Wait briefly for it.
        $waited = function_exists('ap_redis_stampede_wait')
            ? ap_redis_stampede_wait(static fn () => ap_redis_json_get($cacheKey), 2500)
            : null;
        $hit = $fromCache(is_array($waited) ? $waited : null, 'hit');
        if ($hit !== null) {
            return $hit;
        }
        if ($isHead) {
            $stale = $fromCache(ap_redis_json_get($staleKey), 'stale');
            if ($stale !== null) {
                return $stale;
            }
        }
    }
    try {
        $tok = ap_bsky_access_token($ownerUserId, false);
        if (empty($tok['ok'])) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
            }
        }
        $row = ap_bsky_session_row($ownerUserId);
        $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
        $isList = str_contains($feedUri, '/app.bsky.graph.list/');
        $nsid = $isList ? 'app.bsky.feed.getListFeed' : 'app.bsky.feed.getFeed';
        $query = $isList ? ['list' => $feedUri, 'limit' => $limit] : ['feed' => $feedUri, 'limit' => $limit];
        if (!$isHead) {
            $query['cursor'] = $cursor;
        }
        $lastErr = $nsid . ' failed';
        $t0 = microtime(true);
        foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
            // A slow feed generator must not hold a PHP worker for long:
            // 6 s per call, and no second host once that budget is spent.
            if (microtime(true) - $t0 > 6.0) {
                break;
            }
            $attempt = ap_bsky_xrpc($apiHost, $nsid, 'GET', $query, null, (string) $tok['access'], 6);
            if (($attempt['status'] ?? 0) === 401) {
                $tok = ap_bsky_access_token($ownerUserId, true);
                if (empty($tok['ok'])) {
                    return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
                }
                $attempt = ap_bsky_xrpc($apiHost, $nsid, 'GET', $query, null, (string) $tok['access'], 6);
            }
            if (!empty($attempt['ok']) && is_array($attempt['json'] ?? null)) {
                $feed = array_values(array_filter(
                    is_array($attempt['json']['feed'] ?? null) ? $attempt['json']['feed'] : [],
                    'is_array'
                ));
                $next = isset($attempt['json']['cursor']) && is_string($attempt['json']['cursor'])
                    ? $attempt['json']['cursor'] : null;
                if ($redisOn) {
                    $doc = ['feed' => $feed, 'cursor' => $next, 'ts' => time()];
                    ap_redis_json_set($cacheKey, $doc, $isHead ? AP_BSKY_CUSTOM_FEED_HEAD_TTL : AP_BSKY_CUSTOM_FEED_PAGE_TTL);
                    if ($isHead) {
                        ap_redis_json_set($staleKey, $doc, AP_BSKY_CUSTOM_FEED_STALE_TTL);
                    }
                }
                if ($isHead && $feed !== []) {
                    // syncLimit 0: every write runs after the response is sent.
                    ap_bsky_index_feed_items(array_slice($feed, 0, AP_BSKY_CUSTOM_FEED_INDEX_HEAD), $ownerUserId, 0);
                }
                ap_bsky_schedule_hide_refresh($ownerUserId);
                return [
                    'ok' => true,
                    'feed' => ap_bsky_filter_hidden_authors($ownerUserId, $feed),
                    'cursor' => $next,
                    'source' => 'feed',
                    'cache' => 'miss',
                ];
            }
            $lastErr = (string) ($attempt['error'] ?? $lastErr);
        }
        if ($isHead && $redisOn) {
            $stale = $fromCache(ap_redis_json_get($staleKey), 'stale');
            if ($stale !== null) {
                return $stale;
            }
        }
        return ['ok' => false, 'error' => $lastErr];
    } finally {
        if ($locked && function_exists('ap_redis_unlock')) {
            ap_redis_unlock($lockKey);
        }
    }
}

/**
 * Display names for pinned feeds and lists, keyed by AT-URI. Each name is
 * looked up once on the public AppView and cached for a day; at most four
 * new lookups run per call, the rest fall back to the record key until then.
 *
 * @param list<array{id?:string,type?:string,value?:string}> $pinned
 * @return array<string,string>
 */
function ap_bsky_feed_labels(array $pinned, int $maxLookups = 4): array
{
    $out = [];
    $lookups = 0;
    foreach ($pinned as $pin) {
        $uri = is_array($pin) ? (string) ($pin['value'] ?? '') : '';
        if (!str_starts_with($uri, 'at://') || isset($out[$uri])) {
            continue;
        }
        $fallback = basename($uri);
        $key = 'vaak:bsky:feedname:v1:' . substr(hash('sha256', $uri), 0, 32);
        $cached = function_exists('ap_redis_json_get') ? ap_redis_json_get($key) : null;
        if (is_array($cached) && array_key_exists('name', $cached)) {
            $name = trim((string) $cached['name']);
            $out[$uri] = $name !== '' ? $name : $fallback;
            continue;
        }
        if ($lookups >= $maxLookups || !defined('AP_BSKY_PUBLIC_API')) {
            $out[$uri] = $fallback;
            continue;
        }
        $lookups++;
        $isList = str_contains($uri, '/app.bsky.graph.list/');
        $got = $isList
            ? ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.graph.getList', 'GET', ['list' => $uri, 'limit' => 1], null, null, 4)
            : ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getFeedGenerator', 'GET', ['feed' => $uri], null, null, 4);
        $name = '';
        if (!empty($got['ok']) && is_array($got['json'] ?? null)) {
            $name = $isList
                ? (string) ($got['json']['list']['name'] ?? '')
                : (string) ($got['json']['view']['displayName'] ?? '');
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) > 40) {
            $name = mb_substr($name, 0, 39) . '…';
        }
        if (function_exists('ap_redis_json_set')) {
            // Remember misses for an hour so a dead feed is not retried on every paint.
            ap_redis_json_set($key, ['name' => $name], $name !== '' ? 86400 : 3600);
        }
        $out[$uri] = $name !== '' ? $name : $fallback;
    }
    return $out;
}

/**
 * Search Bluesky feed generators by name (the same lookup bsky.app uses).
 * Runs only when someone opens the Feeds tab in Search. Results carry no
 * viewer state, so they are cached for 10 min and shared by every user.
 *
 * @return array{ok:bool,error?:string,feeds?:list<array<string,mixed>>,cache?:string}
 */
function ap_bsky_search_feeds(int $ownerUserId, string $query, int $limit = 25): array
{
    $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
    if ($query === '' || mb_strlen($query) > 100) {
        return ['ok' => false, 'error' => 'Type a feed name to search'];
    }
    $limit = max(1, min(50, $limit));
    $cacheKey = 'vaak:bsky:feedsearch:v1:' . substr(hash('sha256', mb_strtolower($query) . "\n" . $limit), 0, 32);
    $cached = function_exists('ap_redis_json_get') ? ap_redis_json_get($cacheKey) : null;
    if (is_array($cached) && is_array($cached['feeds'] ?? null)) {
        return ['ok' => true, 'feeds' => $cached['feeds'], 'cache' => 'hit'];
    }
    $params = ['query' => $query, 'limit' => $limit];
    // Public AppView first (no token, shareable). Fall back to the account's
    // PDS proxy if the public endpoint refuses an unauthenticated call.
    $got = defined('AP_BSKY_PUBLIC_API')
        ? ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.unspecced.getPopularFeedGenerators', 'GET', $params, null, null, 6)
        : ['ok' => false, 'error' => 'No public API'];
    if (empty($got['ok']) && $ownerUserId > 0) {
        $tok = ap_bsky_access_token($ownerUserId, false);
        $row = ap_bsky_session_row($ownerUserId);
        if (!empty($tok['ok']) && is_array($row)) {
            $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
            $got = ap_bsky_xrpc($pds, 'app.bsky.unspecced.getPopularFeedGenerators', 'GET', $params, null, (string) $tok['access'], 6);
        }
    }
    if (empty($got['ok']) || !is_array($got['json'] ?? null)) {
        return ['ok' => false, 'error' => (string) ($got['error'] ?? 'Feed search failed')];
    }
    $feeds = [];
    foreach ((array) ($got['json']['feeds'] ?? []) as $f) {
        if (!is_array($f)) {
            continue;
        }
        $uri = (string) ($f['uri'] ?? '');
        if (!str_starts_with($uri, 'at://')) {
            continue;
        }
        $creator = is_array($f['creator'] ?? null) ? $f['creator'] : [];
        $avatar = (string) ($f['avatar'] ?? '');
        $feeds[] = [
            'uri' => $uri,
            'name' => trim((string) ($f['displayName'] ?? '')) ?: basename($uri),
            'description' => mb_substr(trim((string) ($f['description'] ?? '')), 0, 300),
            'avatar' => str_starts_with($avatar, 'https://') ? $avatar : '',
            'creator_handle' => (string) ($creator['handle'] ?? ''),
            'creator_did' => (string) ($creator['did'] ?? ''),
            'likes' => max(0, (int) ($f['likeCount'] ?? 0)),
        ];
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set($cacheKey, ['feeds' => $feeds], 600);
    }
    return ['ok' => true, 'feeds' => $feeds, 'cache' => 'miss'];
}

/** AT-URIs of the owner's pinned feeds/lists, from the cached preferences. */
function ap_bsky_pinned_feed_uris(int $ownerUserId): array
{
    $prefsRaw = ap_bsky_get_preferences($ownerUserId);
    $prefs = ap_bsky_parse_feed_prefs(!empty($prefsRaw['ok']) ? (array) ($prefsRaw['preferences'] ?? []) : []);
    $out = [];
    foreach ((array) ($prefs['pinned'] ?? []) as $pin) {
        $v = is_array($pin) ? (string) ($pin['value'] ?? '') : '';
        if (str_starts_with($v, 'at://')) {
            $out[$v] = true;
        }
    }
    return $out;
}

/** True for a feed generator or list AT-URI (what savedFeedsPrefV2 can pin). */
function ap_bsky_feed_uri_valid(string $uri): bool
{
    // '#' delimiter: '~' appears inside the record-key class below.
    return preg_match('#^at://[^/\s]+/app\.bsky\.(feed\.generator|graph\.list)/[A-Za-z0-9._:~-]+$#D', $uri) === 1;
}

/**
 * Pin or unpin a feed (or list) in the account's Bluesky preferences, the
 * same savedFeedsPrefV2 record bsky.app edits. Unpinning leaves the feed
 * saved, like the official app.
 *
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_feed_set_pinned(int $ownerUserId, string $feedUri, bool $pinned): array
{
    return ap_bsky_saved_feeds_edit($ownerUserId, $pinned ? 'pin' : 'unpin', $feedUri);
}

/**
 * Edit the account's saved feeds (savedFeedsPrefV2) in place.
 *   pin / unpin  set the pinned flag (pin also saves a feed not saved yet)
 *   remove       drop it from saved feeds entirely (Following cannot be removed)
 *   up / down    move it one place among items with the same pinned state
 * Preferences are read fresh from the PDS and decoded as objects right before
 * the write: putPreferences replaces the whole list, and an array decode would
 * turn every {} into [] in the account's other preferences.
 *
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_saved_feeds_edit(int $ownerUserId, string $op, string $feedUri): array
{
    $feedUri = trim($feedUri);
    $isTimeline = $feedUri === 'following';
    if (!in_array($op, ['pin', 'unpin', 'remove', 'up', 'down'], true)) {
        return ['ok' => false, 'error' => 'Unknown feed change'];
    }
    if (!$isTimeline && !ap_bsky_feed_uri_valid($feedUri)) {
        return ['ok' => false, 'error' => 'Invalid feed'];
    }
    if ($isTimeline && $op === 'remove') {
        return ['ok' => false, 'error' => 'Following can be unpinned but not removed'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'No Bluesky account connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    // Preferences live on the PDS itself, never behind the AppView proxy.
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $got = ap_bsky_xrpc($pds, 'app.bsky.actor.getPreferences', 'GET', null, null, (string) $tok['access'], 10);
    if (($got['status'] ?? 0) === 401) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
        }
        $got = ap_bsky_xrpc($pds, 'app.bsky.actor.getPreferences', 'GET', null, null, (string) $tok['access'], 10);
    }
    $doc = (!empty($got['ok']) && is_string($got['body'] ?? null)) ? json_decode((string) $got['body'], false) : null;
    if (!is_object($doc) || !isset($doc->preferences) || !is_array($doc->preferences)) {
        return ['ok' => false, 'error' => (string) ($got['error'] ?? 'Could not read Bluesky preferences')];
    }
    $prefs = array_values($doc->preferences);
    $saved = null;
    foreach ($prefs as $pref) {
        if (is_object($pref) && (string) ($pref->{'$type'} ?? '') === 'app.bsky.actor.defs#savedFeedsPrefV2') {
            $saved = $pref;
            break;
        }
    }
    if ($saved === null) {
        $saved = (object) ['$type' => 'app.bsky.actor.defs#savedFeedsPrefV2', 'items' => [
            (object) ['type' => 'timeline', 'value' => 'following', 'pinned' => true, 'id' => bin2hex(random_bytes(7))],
        ]];
        $prefs[] = $saved;
    }
    $items = isset($saved->items) && is_array($saved->items) ? array_values($saved->items) : [];
    $items = ap_bsky_saved_feed_items_apply($items, $op, $feedUri);
    if ($items === null) {
        return ['ok' => false, 'error' => 'That feed is not in your saved feeds'];
    }
    $saved->items = $items;
    // $prefs holds stdClass objects; ap_bsky_xrpc's json_encode keeps {} as {}.
    $put = ap_bsky_xrpc($pds, 'app.bsky.actor.putPreferences', 'POST', null, ['preferences' => $prefs], (string) $tok['access'], 10);
    if (($put['status'] ?? 0) === 401) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'app.bsky.actor.putPreferences', 'POST', null, ['preferences' => $prefs], (string) $tok['access'], 10);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'Bluesky refused the change')];
    }
    @file_put_contents(
        sys_get_temp_dir() . '/vaak-bsky-prefs-' . $ownerUserId . '.json',
        json_encode(['preferences' => $prefs], JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
    if (function_exists('ap_redis_delete')) {
        ap_redis_delete('vaak:bsky:chips:v1:' . $ownerUserId);
    }
    return ['ok' => true];
}

/** Seconds between background samples of one owner's saved feeds. */
const AP_BSKY_FEED_SAMPLE_EVERY = 900;

/** Sampled feed posts kept as Home recommendation picks (newest first). */
const AP_BSKY_FEED_PICKS_KEEP = 40;

/** Seconds a sampled feed pick stays eligible for Home. */
const AP_BSKY_FEED_PICKS_TTL = 3 * 86400;

/**
 * Pure merge behind the feed-picks Redis doc that the Rust Home ranker reads
 * (vaak:bsky:feedpicks:v1:{owner}). Adds the top-level posts of one sampled
 * feed page in front of the existing picks, drops replies, duplicates and
 * picks older than AP_BSKY_FEED_PICKS_TTL, and keeps AP_BSKY_FEED_PICKS_KEEP.
 *
 * @param array<string,mixed>|null $doc
 * @param list<array<string,mixed>> $feedItems getFeed / getListFeed items
 * @return array{items:list<array{uri:string,feed:string,at:int}>}
 */
function ap_bsky_feed_picks_merge(?array $doc, array $feedItems, string $feedUri, int $now): array
{
    $fresh = [];
    foreach ($feedItems as $item) {
        if (!is_array($item) || isset($item['reply']) || isset($item['reason'])) {
            continue;
        }
        $post = is_array($item['post'] ?? null) ? $item['post'] : [];
        $uri = (string) ($post['uri'] ?? '');
        $record = is_array($post['record'] ?? null) ? $post['record'] : [];
        if (isset($record['reply']) || !preg_match('#^at://did:[^/]+/app\.bsky\.feed\.post/#', $uri)) {
            continue;
        }
        $fresh[] = ['uri' => $uri, 'feed' => $feedUri, 'at' => $now];
    }
    $old = is_array($doc['items'] ?? null) ? $doc['items'] : [];
    $out = [];
    $seen = [];
    foreach (array_merge($fresh, $old) as $pick) {
        $uri = is_array($pick) ? (string) ($pick['uri'] ?? '') : '';
        $at = is_array($pick) ? (int) ($pick['at'] ?? 0) : 0;
        if ($uri === '' || isset($seen[$uri]) || $at < $now - AP_BSKY_FEED_PICKS_TTL) {
            continue;
        }
        $seen[$uri] = true;
        $out[] = ['uri' => $uri, 'feed' => (string) ($pick['feed'] ?? ''), 'at' => $at];
        if (count($out) >= AP_BSKY_FEED_PICKS_KEEP) {
            break;
        }
    }
    return ['items' => $out];
}

/**
 * Next saved feed to sample, round-robin over every saved feed and list
 * (pinned or not). Following is the Home timeline and is skipped.
 *
 * @param list<array{type?:string,value?:string,pinned?:bool}> $items
 */
function ap_bsky_feed_sample_pick(array $items, int $turn): ?string
{
    $uris = [];
    foreach ($items as $item) {
        $uri = is_array($item) ? (string) ($item['value'] ?? '') : '';
        if ($uri !== 'following' && ap_bsky_feed_uri_valid($uri) && !in_array($uri, $uris, true)) {
            $uris[] = $uri;
        }
    }
    if ($uris === []) {
        return null;
    }
    return $uris[(($turn % count($uris)) + count($uris)) % count($uris)];
}

/**
 * Background sample for Home recommendations: at most one saved feed per
 * owner every AP_BSKY_FEED_SAMPLE_EVERY seconds, through the same Redis page
 * cache and single-flight lock the chips use. A fresh fetch records its top
 * AP_BSKY_CUSTOM_FEED_INDEX_HEAD posts as seen (bsky_post_observations), which
 * is where Home's Bluesky recommendations come from. Off with
 * VAAK_BSKY_FEED_SAMPLE=0, and skipped entirely without Redis (no gate).
 *
 * @return array{sampled:bool,feed?:string,posts?:int,picks?:int,cache?:string,reason?:string}
 */
function ap_bsky_feed_sample_tick(int $ownerUserId, bool $dryRun = false): array
{
    $flag = getenv('VAAK_BSKY_FEED_SAMPLE');
    if ($flag !== false && trim((string) $flag) === '0') {
        return ['sampled' => false, 'reason' => 'off'];
    }
    if ($ownerUserId < 1 || !function_exists('ap_redis_client') || !($redis = ap_redis_client())) {
        return ['sampled' => false, 'reason' => 'no-redis'];
    }
    $gateKey = 'vaak:bsky:feedsample:gate:v1:' . $ownerUserId;
    $turnKey = 'vaak:bsky:feedsample:turn:v1:' . $ownerUserId;
    try {
        if ($redis->exists($gateKey)) {
            return ['sampled' => false, 'reason' => 'recent'];
        }
        $list = ap_bsky_saved_feed_list($ownerUserId);
        $items = !empty($list['ok']) && is_array($list['items'] ?? null) ? $list['items'] : [];
        $turn = (int) $redis->get($turnKey);
        $uri = ap_bsky_feed_sample_pick($items, $turn);
        if ($uri === null) {
            if (!$dryRun) {
                $redis->set($gateKey, '1', ['ex' => AP_BSKY_FEED_SAMPLE_EVERY]);
            }
            return ['sampled' => false, 'reason' => 'no-saved-feeds'];
        }
        if ($dryRun) {
            return ['sampled' => false, 'feed' => $uri, 'reason' => 'dry-run'];
        }
        // Gate first so a slow or failing feed never retries every tick.
        $redis->set($gateKey, '1', ['ex' => AP_BSKY_FEED_SAMPLE_EVERY]);
        $redis->set($turnKey, (string) ($turn + 1), ['ex' => 30 * 86400]);
        $got = ap_bsky_get_custom_feed($ownerUserId, $uri, AP_BSKY_CUSTOM_FEED_INDEX_HEAD, null);
        $picks = 0;
        if (!empty($got['ok']) && is_array($got['feed'] ?? null) && function_exists('ap_redis_json_set')) {
            // Home's Bluesky recommendations only take strangers' posts that
            // clear an affinity bar; these picks let a couple through anyway.
            $picksKey = 'vaak:bsky:feedpicks:v1:' . $ownerUserId;
            $doc = ap_bsky_feed_picks_merge(ap_redis_json_get($picksKey), array_values($got['feed']), $uri, time());
            ap_redis_json_set($picksKey, $doc, AP_BSKY_FEED_PICKS_TTL);
            $picks = count($doc['items']);
        }
        return [
            'picks' => $picks,
            'sampled' => !empty($got['ok']),
            'feed' => $uri,
            'posts' => is_array($got['feed'] ?? null) ? count($got['feed']) : 0,
            'cache' => (string) ($got['cache'] ?? ''),
            'reason' => !empty($got['ok']) ? '' : (string) ($got['error'] ?? 'fetch failed'),
        ];
    } catch (Throwable $e) {
        return ['sampled' => false, 'reason' => 'error: ' . $e->getMessage()];
    }
}

/**
 * The account's saved feeds in Bluesky's order, from cached preferences.
 *
 * @return array{ok:bool,error?:string,items?:list<array{type:string,value:string,pinned:bool}>}
 */
function ap_bsky_saved_feed_list(int $ownerUserId): array
{
    $raw = ap_bsky_get_preferences($ownerUserId);
    if (empty($raw['ok']) || !is_array($raw['preferences'] ?? null)) {
        return ['ok' => false, 'error' => (string) ($raw['error'] ?? 'Could not read Bluesky preferences')];
    }
    $out = [];
    foreach ($raw['preferences'] as $pref) {
        if (!is_array($pref) || (string) ($pref['$type'] ?? '') !== 'app.bsky.actor.defs#savedFeedsPrefV2') {
            continue;
        }
        foreach ((array) ($pref['items'] ?? []) as $item) {
            $type = is_array($item) ? (string) ($item['type'] ?? '') : '';
            $value = is_array($item) ? (string) ($item['value'] ?? '') : '';
            if ($type === 'timeline' && $value === 'following') {
                $out[] = ['type' => 'timeline', 'value' => 'following', 'pinned' => !empty($item['pinned'])];
            } elseif (($type === 'feed' || $type === 'list') && str_starts_with($value, 'at://')) {
                $out[] = ['type' => $type, 'value' => $value, 'pinned' => !empty($item['pinned'])];
            }
        }
        return ['ok' => true, 'items' => $out];
    }
    // Old accounts with only savedFeedsPref (v1): show what it lists.
    $prefs = ap_bsky_parse_feed_prefs($raw['preferences']);
    $pinned = [];
    foreach ((array) ($prefs['pinned'] ?? []) as $pin) {
        $v = (string) ($pin['value'] ?? '');
        $pinned[$v] = true;
        $out[] = ['type' => (string) ($pin['type'] ?? 'feed'), 'value' => $v, 'pinned' => true];
    }
    foreach ((array) ($prefs['savedFeedUris'] ?? []) as $v) {
        if (!isset($pinned[$v])) {
            $out[] = ['type' => str_contains($v, '/app.bsky.graph.list/') ? 'list' : 'feed', 'value' => $v, 'pinned' => false];
        }
    }
    return ['ok' => true, 'items' => $out];
}

/**
 * Pure list edit behind ap_bsky_saved_feeds_edit (no I/O, so it is testable).
 * Items are savedFeedsPrefV2 entries as stdClass objects. Returns null when
 * the op needs an existing item that is not there.
 *
 * @param list<object> $items
 * @return list<object>|null
 */
function ap_bsky_saved_feed_items_apply(array $items, string $op, string $value): ?array
{
    $items = array_values(array_filter($items, 'is_object'));
    $at = null;
    foreach ($items as $i => $item) {
        if ((string) ($item->value ?? '') === $value) {
            $at = $i;
            break;
        }
    }
    if ($op === 'pin' && $at === null) {
        $items[] = (object) [
            'type' => $value === 'following' ? 'timeline' : (str_contains($value, '/app.bsky.graph.list/') ? 'list' : 'feed'),
            'value' => $value,
            'pinned' => true,
            'id' => bin2hex(random_bytes(7)),
        ];
        return $items;
    }
    if ($at === null) {
        return $op === 'unpin' ? $items : null;
    }
    if ($op === 'pin' || $op === 'unpin') {
        foreach ($items as $item) {
            if ((string) ($item->value ?? '') === $value) {
                $item->pinned = $op === 'pin';
            }
        }
        return $items;
    }
    if ($op === 'remove') {
        return array_values(array_filter($items, static fn ($item) => (string) ($item->value ?? '') !== $value));
    }
    // up / down: swap with the nearest neighbour in the same group (pinned
    // or saved), which is the order the Home chips and the Library page show.
    $pinned = !empty($items[$at]->pinned);
    $step = $op === 'up' ? -1 : 1;
    for ($j = $at + $step; $j >= 0 && $j < count($items); $j += $step) {
        if (!empty($items[$j]->pinned) === $pinned) {
            [$items[$at], $items[$j]] = [$items[$j], $items[$at]];
            break;
        }
    }
    return $items;
}

/** Bluesky feed head cache (mirrors admin TL / Masto JSON head discipline). */
function ap_bsky_tl_cache_dir(): string
{
    $dir = '/var/lib/mkultra/ap/bsky-tl-cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        $dir = sys_get_temp_dir() . '/vaak-bsky-tl-cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }
    return $dir;
}

function ap_bsky_tl_cache_key(int $ownerUserId, string $feedKey, ?string $cursor, bool $withMerge): string
{
    $c = ($cursor === null || $cursor === '') ? 'head' : ('c_' . substr(hash('sha256', $cursor), 0, 16));
    $m = $withMerge ? 'm1' : 'm0';
    return 'bsky_' . $ownerUserId . '_' . substr(hash('sha256', $feedKey), 0, 20) . '_' . $c . '_' . $m;
}

/**
 * @return array{ts:int,feed:list,cursor:?string,source?:string}|null
 */
function ap_bsky_tl_cache_get(string $key, int $ttlSec = 60): ?array
{
    $path = ap_bsky_tl_cache_dir() . '/' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key) . '.json';
    if (!is_file($path)) {
        return null;
    }
    $age = time() - (int) @filemtime($path);
    if ($age < 0 || $age >= max(15, $ttlSec)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || !isset($j['feed']) || !is_array($j['feed'])) {
        return null;
    }
    return $j;
}

/** Return an expired head while a queue worker refreshes it. */
function ap_bsky_tl_cache_get_stale(string $key, int $maxAgeSec = 900): ?array
{
    $path = ap_bsky_tl_cache_dir() . '/' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key) . '.json';
    if (!is_file($path)) {
        return null;
    }
    $age = time() - (int) @filemtime($path);
    if ($age < 0 || $age >= max(120, $maxAgeSec)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) && isset($j['feed']) && is_array($j['feed']) ? $j : null;
}

function ap_bsky_tl_cache_put(string $key, array $feed, ?string $cursor, string $source = 'home'): void
{
    $path = ap_bsky_tl_cache_dir() . '/' . preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key) . '.json';
    $payload = [
        'ts' => time(),
        'feed' => $feed,
        'cursor' => $cursor,
        'source' => $source,
    ];
    @file_put_contents($path, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function ap_bsky_tl_cache_clear_owner(int $ownerUserId): void
{
    ap_bsky_custom_feed_cache_clear_owner($ownerUserId);
    $dir = ap_bsky_tl_cache_dir();
    $prefix = 'bsky_' . $ownerUserId . '_';
    foreach (glob($dir . '/' . $prefix . '*.json') ?: [] as $f) {
        @unlink($f);
    }
}

function ap_bsky_hide_set_is_stale(int $ownerUserId, int $ttlSec = 900): bool
{
    $path = sys_get_temp_dir() . '/vaak-bsky-hide-' . $ownerUserId . '.json';
    if (!is_file($path)) {
        return true;
    }
    $age = time() - (int) @filemtime($path);
    return $age < 0 || $age >= max(60, $ttlSec);
}

/** Schedule hide-set refresh after the response (never block first paint). */
function ap_bsky_schedule_hide_refresh(int $ownerUserId): void
{
    static $scheduled = [];
    if ($ownerUserId < 1 || isset($scheduled[$ownerUserId])) {
        return;
    }
    if (!ap_bsky_hide_set_is_stale($ownerUserId)) {
        return;
    }
    $scheduled[$ownerUserId] = true;
    register_shutdown_function(static function () use ($ownerUserId): void {
        try {
            // Ignore client abort; finish hide sync in background of this request.
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            ap_bsky_refresh_hide_set($ownerUserId, false);
        } catch (Throwable $e) {
            error_log('[ap-bsky] deferred hide refresh: ' . $e->getMessage());
        }
    });
}

/**
 * Following feed with hide filters. Saved-feed merge is opt-in (defer for first paint).
 *
 * @param array<string,mixed>|null $prefsPreparsed from ap_bsky_parse_feed_prefs (avoids double prefs fetch)
 * @return array{ok:bool,error?:string,feed?:list<array>,cursor?:?string,source?:string,prefs?:array,cache?:string,merge_pending?:bool}
 */
function ap_bsky_following_feed(
    int $ownerUserId,
    int $limit = 40,
    ?string $cursor = null,
    ?array $prefsPreparsed = null,
    bool $includeMerge = false,
    string $sourceHint = ''
): array {
    $t0 = microtime(true);
    $isHead = ($cursor === null || $cursor === '');
    // The first paint should never wait for an expired Bluesky head. Serve the
    // last warm page and let the queue worker refresh it for the next request.
    if ($isHead && !$includeMerge && $prefsPreparsed === null) {
        $fastKey = ap_bsky_tl_cache_key($ownerUserId, 'following', null, false);
        $cached = ap_bsky_tl_cache_get($fastKey, 60);
        if ($cached === null) {
            $cached = ap_bsky_tl_cache_get_stale($fastKey, 900);
            if ($cached !== null) {
                ap_bsky_background_sync_enqueue($ownerUserId, 'timeline');
            }
        }
        if ($cached !== null) {
            // Do not turn a stale-feed fast path back into a network wait just
            // to populate optional pinned-feed labels. The next warm request
            // will refresh preferences normally.
            $prefs = [];
            $prefsPath = sys_get_temp_dir() . '/vaak-bsky-prefs-' . $ownerUserId . '.json';
            if (is_file($prefsPath) && (time() - (int) @filemtime($prefsPath)) < 900) {
                $prefsJson = json_decode((string) @file_get_contents($prefsPath), true);
                if (is_array($prefsJson) && is_array($prefsJson['preferences'] ?? null)) {
                    $prefs = ap_bsky_parse_feed_prefs($prefsJson['preferences']);
                }
            }
            $feed = ap_bsky_filter_hidden_authors($ownerUserId, $cached['feed']);
            ap_bsky_schedule_hide_refresh($ownerUserId);
            return [
                'ok' => true,
                'feed' => array_slice($feed, 0, $limit),
                'cursor' => $cached['cursor'] ?? null,
                'source' => (string) ($cached['source'] ?? 'home'),
                'prefs' => $prefs,
                'cache' => 'stale',
                'merge_pending' => !empty($prefs['mergeFeedEnabled']) && ($prefs['savedFeedUris'] ?? []) !== [],
                'timing_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
        }
    }
    $prefs = is_array($prefsPreparsed) ? $prefsPreparsed : null;
    if ($prefs === null) {
        $prefsRaw = ap_bsky_get_preferences($ownerUserId);
        $prefs = ap_bsky_parse_feed_prefs(
            !empty($prefsRaw['ok']) && is_array($prefsRaw['preferences'] ?? null)
                ? $prefsRaw['preferences']
                : []
        );
    }
    $wantMerge = $includeMerge && !empty($prefs['mergeFeedEnabled']) && $isHead && ($prefs['savedFeedUris'] ?? []) !== [];
    $cacheKey = ap_bsky_tl_cache_key($ownerUserId, 'following', $isHead ? null : $cursor, $wantMerge);
    if ($isHead) {
        $cached = ap_bsky_tl_cache_get($cacheKey, 60);
        if ($cached !== null) {
            $feed = ap_bsky_filter_hidden_authors($ownerUserId, $cached['feed']);
            ap_bsky_schedule_hide_refresh($ownerUserId);
            return [
                'ok' => true,
                'feed' => array_slice($feed, 0, $limit),
                'cursor' => $cached['cursor'] ?? null,
                'source' => (string) ($cached['source'] ?? 'home'),
                'prefs' => $prefs,
                'cache' => 'hit',
                'merge_pending' => !$includeMerge && !empty($prefs['mergeFeedEnabled']) && ($prefs['savedFeedUris'] ?? []) !== [],
                'timing_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
        }
    }

    // Author-feed fallback uses a different XRPC + cursor namespace — never feed
    // an author cursor into getTimeline or pagination silently dies.
    $tl = ($sourceHint === 'author')
        ? ap_bsky_get_author_feed($ownerUserId, $limit, $cursor)
        : ap_bsky_get_timeline($ownerUserId, $limit, $cursor);
    if (empty($tl['ok'])) {
        return $tl + ['prefs' => $prefs, 'cache' => 'miss'];
    }
    $feed = is_array($tl['feed'] ?? null) ? $tl['feed'] : [];
    // Durable body cache + link map (sync small window; rest after response).
    ap_bsky_index_feed_items($feed, $ownerUserId, 15);
    $feed = ap_bsky_filter_feed_items($feed, $prefs);
    // Never block paint on hide-set crawl — filter with last-known set; refresh async.
    ap_bsky_schedule_hide_refresh($ownerUserId);
    $feed = ap_bsky_filter_hidden_authors($ownerUserId, $feed);
    // Bluesky → VAAK: if a dual-published post was deleted on Bluesky, federate Delete.
    if ($isHead && function_exists('ap_bsky_reconcile_deleted_crossposts')) {
        try {
            ap_bsky_reconcile_deleted_crossposts($ownerUserId, 12);
        } catch (Throwable $e) {
            error_log('[ap-bsky] delete reconcile: ' . $e->getMessage());
        }
    }
    if ($isHead && $feed !== [] && function_exists('ap_bsky_reconcile_timeline_cache_deletes')) {
        try {
            ap_bsky_reconcile_timeline_cache_deletes($ownerUserId, $feed);
        } catch (Throwable $e) {
            error_log('[ap-bsky] timeline delete reconcile: ' . $e->getMessage());
        }
    }

    $mergePending = !$includeMerge && !empty($prefs['mergeFeedEnabled']) && $isHead && ($prefs['savedFeedUris'] ?? []) !== [];

    // Saved-feed merge only when explicitly requested (post-paint partial).
    if ($wantMerge) {
        $samples = [];
        foreach (array_slice($prefs['savedFeedUris'], 0, 4) as $feedUri) {
            $cf = ap_bsky_get_custom_feed($ownerUserId, $feedUri, 8, null);
            if (empty($cf['ok']) || empty($cf['feed'])) {
                continue;
            }
            foreach ($cf['feed'] as $item) {
                if (!is_array($item) || !is_array($item['post'] ?? null)) {
                    continue;
                }
                $item['_vaak_feed_source'] = $feedUri;
                $samples[] = $item;
            }
        }
        if ($samples !== []) {
            $merged = [];
            $si = 0;
            foreach ($feed as $i => $item) {
                $merged[] = $item;
                if ($i >= 8 && (($i - 8) % 5) === 0 && isset($samples[$si])) {
                    $merged[] = $samples[$si];
                    $si++;
                }
            }
            while ($si < count($samples) && count($merged) < $limit + 8) {
                $merged[] = $samples[$si];
                $si++;
            }
            $feed = array_slice($merged, 0, max($limit, count($feed)));
            $feed = ap_bsky_filter_hidden_authors($ownerUserId, $feed);
        }
        $mergePending = false;
    }

    if ($isHead) {
        ap_bsky_tl_cache_put($cacheKey, $feed, isset($tl['cursor']) && is_string($tl['cursor']) ? $tl['cursor'] : null, (string) ($tl['source'] ?? 'home'));
    }

    return [
        'ok' => true,
        'feed' => $feed,
        'cursor' => $tl['cursor'] ?? null,
        'source' => (string) ($tl['source'] ?? 'home'),
        'prefs' => $prefs,
        'cache' => 'miss',
        'merge_pending' => $mergePending,
        'timing_ms' => (int) round((microtime(true) - $t0) * 1000),
    ];
}

/**
 * @param list<array> $feed
 * @param array<string,mixed> $prefs
 * @return list<array>
 */
function ap_bsky_filter_feed_items(array $feed, array $prefs): array
{
    $out = [];
    foreach ($feed as $item) {
        if (!is_array($item) || !is_array($item['post'] ?? null)) {
            continue;
        }
        $post = $item['post'];
        $record = is_array($post['record'] ?? null) ? $post['record'] : [];
        $reason = is_array($item['reason'] ?? null) ? $item['reason'] : null;
        $isRepost = is_array($reason) && str_contains((string) ($reason['$type'] ?? ''), 'reasonRepost');
        if (!empty($prefs['hideReposts']) && $isRepost) {
            continue;
        }
        $hasReply = isset($record['reply']) && is_array($record['reply']);
        if (!empty($prefs['hideReplies']) && $hasReply) {
            continue;
        }
        $embedType = (string) (($post['embed']['$type'] ?? '') ?: ($record['embed']['$type'] ?? ''));
        if (!empty($prefs['hideQuotePosts']) && str_contains($embedType, 'embed.record')) {
            continue;
        }
        $out[] = $item;
    }
    return $out;
}

/**
 * Create app.bsky.feed.like for a strongRef.
 *
 * @param array{uri:string,cid:string} $subject
 * @return array{ok:bool,error?:string,uri?:string,cid?:string}
 */
function ap_bsky_create_like(int $ownerUserId, array $subject, ?string $recordKey = null): array
{
    $uri = (string) ($subject['uri'] ?? '');
    $cid = (string) ($subject['cid'] ?? '');
    if (!str_starts_with($uri, 'at://') || $cid === '') {
        return ['ok' => false, 'error' => 'Invalid like subject'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    $body = [
        'repo' => $did,
        'collection' => 'app.bsky.feed.like',
        'record' => [
            '$type' => 'app.bsky.feed.like',
            'subject' => ['uri' => $uri, 'cid' => $cid],
            'createdAt' => gmdate('c'),
        ],
    ];
    $endpoint = 'com.atproto.repo.createRecord';
    if ($recordKey !== null && preg_match('/^[A-Za-z0-9._~:-]{1,240}$/', $recordKey)) {
        $body['rkey'] = $recordKey;
        $endpoint = 'com.atproto.repo.putRecord';
    }
    $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 15);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 15);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'like failed')];
    }
    return [
        'ok' => true,
        'uri' => (string) ($put['json']['uri'] ?? ''),
        'cid' => (string) ($put['json']['cid'] ?? ''),
    ];
}

/**
 * Delete a repo record by its at:// URI (like / repost / etc.).
 *
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_delete_record_uri(int $ownerUserId, string $recordUri): array
{
    $recordUri = trim($recordUri);
    if (!preg_match('~^at://([^/]+)/([^/]+)/([^/]+)$~', $recordUri, $m)) {
        return ['ok' => false, 'error' => 'Invalid record URI'];
    }
    $repo = $m[1];
    $collection = $m[2];
    $rkey = $m[3];
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $ownDid = (string) ($row['did'] ?? '');
    if ($ownDid !== '' && $repo !== $ownDid && !str_starts_with($repo, 'did:')) {
        // Handle-form repo — still prefer own DID for delete.
        $repo = $ownDid;
    }
    $body = [
        'repo' => $ownDid !== '' ? $ownDid : $repo,
        'collection' => $collection,
        'rkey' => $rkey,
    ];
    $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($del['ok']) && (($del['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    if (empty($del['ok'])) {
        return ['ok' => false, 'error' => (string) ($del['error'] ?? 'delete failed')];
    }
    ap_bsky_tl_cache_clear_owner($ownerUserId);
    return ['ok' => true];
}

/**
 * Best-effort like of a VAAK/AP/bsky object URL.
 *
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string}
 */
function ap_bsky_like_object(int $ownerUserId, string $objectId): array
{
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return ['ok' => true, 'skipped' => true];
    }
    $ref = ap_bsky_resolve_strong_ref($objectId, $ownerUserId);
    if ($ref === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'No Bluesky subject'];
    }
    return ap_bsky_create_like($ownerUserId, $ref);
}

/** Extract plain text from a Bluesky post record. */
function ap_bsky_post_text(array $post): string
{
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    return trim((string) ($record['text'] ?? ''));
}

/**
 * Extract quoted post preview from a hydrated PostView embed.
 *
 * @return array{uri:?string,handle:string,display:string,text:string,url:string}|null
 */
/**
 * Media items (admin_media_row_html shape) from Bluesky embed view/compact trees.
 *
 * @param mixed $embeds Single embed map or list of embeds
 * @return list<array{url:string,mediaType:?string,preview_url?:string}>
 */
function ap_bsky_media_items_from_embeds(mixed $embeds): array
{
    if (!is_array($embeds)) {
        return [];
    }
    $list = isset($embeds['$type']) || isset($embeds['images']) || isset($embeds['items'])
        || isset($embeds['video']) || isset($embeds['playlist'])
        ? [$embeds]
        : $embeds;
    $items = [];
    foreach ($list as $em) {
        if (!is_array($em)) {
            continue;
        }
        // recordWithMedia → walk the media side too (outer images live there).
        $et = strtolower((string) ($em['$type'] ?? ''));
        if (str_contains($et, 'recordwithmedia') && is_array($em['media'] ?? null)) {
            foreach (ap_bsky_media_items_from_embeds($em['media']) as $nested) {
                $items[] = $nested;
                if (count($items) >= 4) {
                    return $items;
                }
            }
        }
        // Prefer gallery items[] OR images[] (same rule as ap_masto_bsky_media_attachments).
        $images = [];
        if (is_array($em['items'] ?? null) && $em['items'] !== []) {
            $images = $em['items'];
        } elseif (is_array($em['images'] ?? null)) {
            $images = $em['images'];
        }
        foreach ($images as $img) {
            if (!is_array($img)) {
                continue;
            }
            $url = (string) ($img['fullsize'] ?? $img['thumb'] ?? $img['url'] ?? $img['thumbnail'] ?? '');
            if (!str_starts_with($url, 'https://')) {
                continue;
            }
            $thumb = (string) ($img['thumb'] ?? $img['thumbnail'] ?? $img['preview_url'] ?? '');
            $items[] = [
                'url' => $url,
                'mediaType' => 'image/jpeg',
                'preview_url' => str_starts_with($thumb, 'https://') ? $thumb : '',
            ];
            if (count($items) >= 4) {
                return $items;
            }
        }
        $video = function_exists('ap_bsky_embed_video_view')
            ? ap_bsky_embed_video_view($em)
            : (is_array($em['video'] ?? null) ? $em['video'] : null);
        if (is_array($video)) {
            $playlist = (string) ($video['playlist'] ?? $video['url'] ?? '');
            $thumbnail = (string) ($video['thumbnail'] ?? $video['thumb'] ?? '');
            if (str_starts_with($playlist, 'https://')) {
                $items[] = [
                    'url' => $playlist,
                    'mediaType' => 'application/x-mpegURL',
                    'preview_url' => str_starts_with($thumbnail, 'https://') ? $thumbnail : '',
                ];
                if (count($items) >= 4) {
                    return $items;
                }
            }
        }
    }
    return $items;
}

/**
 * Quoted-post author with the best profile VAAK already has: the embed's own
 * fields first, then the shared Bluesky author lookup (actor memo, durable
 * profile cache, newest bsky_posts row). Cache-only; never fetches.
 *
 * @param array<string,mixed> $author
 * @return array<string,mixed>
 */
function ap_bsky_quote_author_best_known(array $author, string $quotedUri = ''): array
{
    $did = trim((string) ($author['did'] ?? ''));
    if (!str_starts_with($did, 'did:')
        && preg_match('#^at://(did:[a-z0-9]+:[A-Za-z0-9._:%-]+)/app\.bsky\.feed\.post/#', trim($quotedUri), $m)) {
        $author['did'] = $m[1];
    }
    if (!str_starts_with(trim((string) ($author['did'] ?? '')), 'did:') || !function_exists('ap_bsky_enrich_author_view')) {
        return $author;
    }
    $owner = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
    $did = trim((string) $author['did']);
    // The durable profile cache is what the hover card shows and what
    // actor-warm keeps fresh. An embed is a snapshot from when the quote was
    // ingested, so its avatar CID can be retired (CDN 404 → default face) and
    // its name stale. When the cache has a value, it wins.
    if (function_exists('ap_bsky_actor_profile_cache_get')) {
        try {
            $cached = ap_bsky_actor_profile_cache_get($did);
            $profile = is_array($cached['profile'] ?? null) ? $cached['profile'] : [];
            $cav = function_exists('ap_bsky_avatar_public_url')
                ? (ap_bsky_avatar_public_url($profile['avatar'] ?? null, $did) ?? '')
                : '';
            if (str_starts_with($cav, 'https://')) {
                $author['avatar'] = $cav;
            }
            $cdn = trim((string) ($profile['displayName'] ?? ''));
            if ($cdn !== '' && strcasecmp($cdn, 'bluesky user') !== 0) {
                $author['displayName'] = $cdn;
            }
            $ch = trim((string) ($profile['handle'] ?? ''));
            if ($ch !== '' && !str_starts_with($ch, 'did:') && $ch !== 'handle.invalid') {
                $author['handle'] = $ch;
            }
        } catch (Throwable $e) {
            // Fall through to the thin-author fill below.
        }
    }
    try {
        return ap_bsky_enrich_author_view($author, $owner);
    } catch (Throwable $e) {
        return $author;
    }
}

/**
 * A stored quote that older compact caches rebuilt from viewBlocked /
 * viewNotFound / viewDetached: a viewRecord with no text, no timestamp and no
 * media. A real quoted post always has value.createdAt.
 *
 * @param array<string,mixed> $viewRecord
 */
function ap_bsky_quote_view_is_hollow(array $viewRecord): bool
{
    $vType = (string) ($viewRecord['$type'] ?? '');
    if ($vType !== '' && !str_contains($vType, 'viewRecord')) {
        return false;
    }
    $value = is_array($viewRecord['value'] ?? null) ? $viewRecord['value'] : [];
    foreach ([$value['text'] ?? '', $value['createdAt'] ?? '', $viewRecord['text'] ?? '', $viewRecord['createdAt'] ?? '', $viewRecord['indexedAt'] ?? ''] as $field) {
        if (trim((string) $field) !== '') {
            return false;
        }
    }
    return empty($viewRecord['embeds']) && empty($value['embed'])
        && str_starts_with(trim((string) ($viewRecord['uri'] ?? '')), 'at://');
}

/**
 * @return array{uri:?string,handle:string,display:string,text:string,url:string,media?:list<array{url:string,mediaType:?string,preview_url?:string}>}|null
 */
function ap_bsky_quote_preview(array $post): ?array
{
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    if ($embed === null) {
        return null;
    }
    $type = (string) ($embed['$type'] ?? '');
    $viewRecord = null;
    if (str_contains($type, 'embed.recordWithMedia') || str_contains($type, 'recordWithMedia')) {
        $viewRecord = is_array($embed['record']['record'] ?? null)
            ? $embed['record']['record']
            : (is_array($embed['record'] ?? null) ? $embed['record'] : null);
    } elseif (str_contains($type, 'embed.record') || str_contains($type, 'record#view') || isset($embed['record'])) {
        $viewRecord = is_array($embed['record'] ?? null) ? $embed['record'] : null;
        if (is_array($viewRecord) && isset($viewRecord['record']) && is_array($viewRecord['record'])
            && (isset($viewRecord['record']['author']) || isset($viewRecord['record']['value']) || isset($viewRecord['record']['text']))) {
            $viewRecord = $viewRecord['record'];
        }
    }
    if (!is_array($viewRecord)) {
        return null;
    }
    $vType = (string) ($viewRecord['$type'] ?? '');
    $hollow = ap_bsky_quote_view_is_hollow($viewRecord);
    if ($hollow || ($vType !== '' && (str_contains($vType, 'NotFound') || str_contains($vType, 'Blocked') || str_contains($vType, 'Detached')))) {
        $goneUri = isset($viewRecord['uri']) ? trim((string) $viewRecord['uri']) : '';
        // A hollow cached quote may hide a live post (or a block). Queue the
        // AppView view of the quoting post; the next paint shows the truth.
        $outerUri = trim((string) ($post['uri'] ?? ''));
        if ($hollow && str_starts_with($outerUri, 'at://') && function_exists('ap_bsky_post_preview_warm_enqueue')) {
            try {
                ap_bsky_post_preview_warm_enqueue($outerUri, (int) ($GLOBALS['vaak_owner_id'] ?? 0));
            } catch (Throwable $e) {
                // best-effort
            }
        }
        if (!$hollow && $goneUri !== '' && (str_contains($vType, 'NotFound') || str_contains($vType, 'Detached'))) {
            ap_bsky_tombstone_uri($goneUri, null);
        }
        return [
            'uri' => $goneUri !== '' ? $goneUri : null,
            'handle' => '',
            'display' => 'Unavailable',
            'text' => str_contains($vType, 'Blocked') ? 'Quoted post is blocked' : 'Quoted post unavailable',
            'url' => 'https://bsky.app/',
            'media' => [],
        ];
    }
    // Custom feeds often embed feed generators / lists / starter packs as record#view.
    // Those are not quote-posts — don't render an empty "Open quoted" shell.
    if ($vType !== '' && (
        str_contains($vType, 'generatorView')
        || str_contains($vType, 'listView')
        || str_contains($vType, 'starterPack')
        || str_contains($vType, 'labelerView')
    )) {
        return null;
    }
    $author = is_array($viewRecord['author'] ?? null) ? $viewRecord['author'] : [];
    // A thin or cached embed can lack the quoted author's avatar/name even when
    // VAAK already knows the profile (hover card, Home). Fill it from the same
    // shared author lookup the post cards use. The at:// URI names the DID.
    $author = ap_bsky_quote_author_best_known($author, (string) ($viewRecord['uri'] ?? ''));
    $handle = (string) ($author['handle'] ?? '');
    $display = trim((string) ($author['displayName'] ?? ''));
    if ($display === '') {
        $display = $handle !== '' ? $handle : 'Bluesky user';
    }
    $quoteDid = trim((string) ($author['did'] ?? ''));
    $quoteAvatar = trim((string) ($author['avatar'] ?? ''));
    $value = is_array($viewRecord['value'] ?? null)
        ? $viewRecord['value']
        : (is_array($viewRecord['record'] ?? null) ? $viewRecord['record'] : []);
    $valueType = (string) ($value['$type'] ?? '');
    if ($valueType !== '' && !str_contains($valueType, 'feed.post')) {
        return null;
    }
    // Live XRPC uses value.text; our durable compact cache may put text on the record root.
    $text = trim((string) ($value['text'] ?? $viewRecord['text'] ?? ''));
    $media = [];
    $embeds = is_array($viewRecord['embeds'] ?? null) ? $viewRecord['embeds'] : [];
    if ($embeds !== []) {
        $media = ap_bsky_media_items_from_embeds($embeds);
    } elseif (is_array($value['embed'] ?? null)) {
        $media = ap_bsky_media_items_from_embeds($value['embed']);
    }
    // Older compact caches stripped quote embeds — fall back to the quoted post body cache.
    $uriEarly = (string) ($viewRecord['uri'] ?? '');
    if ($media === [] && str_starts_with($uriEarly, 'at://') && function_exists('ap_bsky_post_item_by_uri')) {
        $quotedItem = ap_bsky_post_item_by_uri($uriEarly);
        if (is_array($quotedItem) && is_array($quotedItem['post'] ?? null)) {
            $qp = $quotedItem['post'];
            if (is_array($qp['embed'] ?? null)) {
                $media = ap_bsky_media_items_from_embeds($qp['embed']);
            } elseif (is_array($qp['record']['embed'] ?? null)) {
                $media = ap_bsky_media_items_from_embeds($qp['record']['embed']);
            }
        }
    }
    // Image/video-only quotes: surface a short placeholder so the block isn't just "Open quoted".
    if ($text === '') {
        foreach ($embeds as $em) {
            if (!is_array($em)) {
                continue;
            }
            $et = (string) ($em['$type'] ?? '');
            if (str_contains($et, 'images') || str_contains($et, 'gallery')
                || !empty($em['images']) || !empty($em['items'])) {
                $text = '📷 Image';
                break;
            }
            if (str_contains($et, 'video') || isset($em['playlist']) || isset($em['thumbnail']) || isset($em['video'])) {
                $text = '🎬 Video';
                break;
            }
            if (str_contains($et, 'external') && is_array($em['external'] ?? null)) {
                $extTitle = trim((string) ($em['external']['title'] ?? ''));
                $extUri = trim((string) ($em['external']['uri'] ?? ''));
                $text = $extTitle !== '' ? $extTitle : ($extUri !== '' ? $extUri : '🔗 Link');
                break;
            }
        }
        if ($text === '' && $media !== []) {
            $text = '📷 Image';
        }
    }
    $uri = (string) ($viewRecord['uri'] ?? '');
    $url = $uri !== ''
        ? ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null)
        : 'https://bsky.app/';
    // No usable quote payload (common with broken compact cache) — don't render an empty shell.
    if ($text === '' && $handle === '' && $media === [] && ($uri === '' || $url === 'https://bsky.app/')) {
        return null;
    }
    // Generator-style records sometimes lack author; skip empty shells.
    if ($text === '' && $handle === '' && $media === []) {
        return null;
    }
    $out = [
        'uri' => $uri !== '' ? $uri : null,
        'handle' => $handle,
        'display' => $display,
        'text' => $text,
        'url' => $url,
        'media' => $media,
    ];
    // Without it the synthesized quote card fell back to "now" and read "0s".
    $quotedAt = trim((string) ($value['createdAt'] ?? $viewRecord['createdAt'] ?? $viewRecord['indexedAt'] ?? ''));
    if ($quotedAt !== '' && strtotime($quotedAt) !== false) {
        $out['created_at'] = $quotedAt;
    }
    // Quote cards (normalize + admin_quote_status_from_bsky_preview) read these.
    if (str_starts_with($quoteDid, 'did:')) {
        $out['did'] = $quoteDid;
    }
    if (str_starts_with($quoteAvatar, 'https://')) {
        $out['avatar'] = $quoteAvatar;
    }
    // Preserve external link embeds so quote cards can show a link preview.
    foreach ($embeds as $em) {
        if (!is_array($em)) {
            continue;
        }
        $et = (string) ($em['$type'] ?? '');
        if ((str_contains($et, 'external') || isset($em['external'])) && is_array($em['external'] ?? null)) {
            $ext = $em['external'];
            $out['external'] = $ext;
            $out['card'] = [
                'url' => (string) ($ext['uri'] ?? ''),
                'title' => (string) ($ext['title'] ?? ''),
                'description' => (string) ($ext['description'] ?? ''),
                'image' => (is_string($ext['thumb'] ?? null) ? $ext['thumb'] : ''),
                'provider_name' => '',
            ];
            break;
        }
    }
    if (!isset($out['external']) && is_array($value['embed'] ?? null)) {
        $ve = $value['embed'];
        $vet = (string) ($ve['$type'] ?? '');
        if ((str_contains($vet, 'external') || isset($ve['external'])) && is_array($ve['external'] ?? null)) {
            $ext = $ve['external'];
            $out['external'] = $ext;
            $out['card'] = [
                'url' => (string) ($ext['uri'] ?? ''),
                'title' => (string) ($ext['title'] ?? ''),
                'description' => (string) ($ext['description'] ?? ''),
                'image' => (is_string($ext['thumb'] ?? null) ? $ext['thumb'] : ''),
                'provider_name' => '',
            ];
        }
    }
    return $out;
}

/**
 * Extract an AT-URI post from bsky.app / Bridgy Fed / raw at:// URLs.
 */
function ap_bsky_at_uri_from_any_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (str_starts_with($url, 'at://')) {
        return preg_match('~^at://[^/]+/app\.bsky\.feed\.post/[A-Za-z0-9]+~', $url) ? $url : null;
    }
    // Bridgy: https://bsky.brid.gy/convert/ap/at://did:…/app.bsky.feed.post/rkey
    if (preg_match(
        '~(?:^|/)(?:convert/ap/)?at://(did:[^/\s]+)/app\.bsky\.feed\.post/([A-Za-z0-9]+)(?:[/?#]|$)~i',
        $url,
        $m
    )) {
        return 'at://' . $m[1] . '/app.bsky.feed.post/' . $m[2];
    }
    // URL-encoded at:// inside a Bridgy path
    if (preg_match(
        '~at%3A%2F%2F(did%3A[^/\s]+)/app\.bsky\.feed\.post/([A-Za-z0-9]+)~i',
        $url,
        $m
    )) {
        $did = rawurldecode($m[1]);
        return 'at://' . $did . '/app.bsky.feed.post/' . $m[2];
    }
    if (str_starts_with($url, 'https://bsky.app/')) {
        return ap_bsky_at_uri_from_https($url);
    }
    // Bridgy redirect wrapper → bsky.app
    if (preg_match('#^https://bsky\.brid\.gy/r/(https://bsky\.app/.+)$#i', $url, $m)) {
        return ap_bsky_at_uri_from_https($m[1]);
    }
    return null;
}

/**
 * Plain preview for a Bluesky post itself (not an embed) — used to hydrate
 * Bridgy Fed quote stubs on Home when the quoted AT post isn't in events.
 *
 * @param array<string,mixed> $post PostView-shaped
 * @return array{uri:?string,handle:string,display:string,text:string,url:string}|null
 */
function ap_bsky_post_as_quote_preview(array $post): ?array
{
    $uri = trim((string) ($post['uri'] ?? ''));
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    $handle = (string) ($author['handle'] ?? '');
    $display = trim((string) ($author['displayName'] ?? ''));
    if ($display === '') {
        $display = $handle !== '' ? $handle : 'Bluesky user';
    }
    $record = is_array($post['record'] ?? null) ? $post['record'] : [];
    $text = trim((string) ($record['text'] ?? ''));
    $media = [];
    if (is_array($post['embed'] ?? null)) {
        $media = ap_bsky_media_items_from_embeds($post['embed']);
    } elseif (is_array($record['embed'] ?? null)) {
        $media = ap_bsky_media_items_from_embeds($record['embed']);
    }
    if ($text === '' && $media !== []) {
        $text = '📷 Image';
    }
    $external = null;
    if (function_exists('ap_bsky_post_external')) {
        $external = ap_bsky_post_external($post);
    }
    if ($text === '' && is_array($external)) {
        $extTitle = trim((string) ($external['title'] ?? ''));
        $extUri = trim((string) ($external['uri'] ?? ''));
        $text = $extTitle !== '' ? $extTitle : ($extUri !== '' ? $extUri : '🔗 Link');
    }
    if ($text === '' && $handle === '' && $uri === '' && $media === [] && !is_array($external)) {
        return null;
    }
    $url = $uri !== ''
        ? ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null)
        : 'https://bsky.app/';
    // Keep full policy evidence request-local for later Library admission.
    // The compact returned preview remains unchanged (including JSON callers).
    if (!isset($GLOBALS['vaak_bsky_quote_policy_posts']) || !is_array($GLOBALS['vaak_bsky_quote_policy_posts'])) {
        $GLOBALS['vaak_bsky_quote_policy_posts'] = [];
    }
    if ($uri !== '') $GLOBALS['vaak_bsky_quote_policy_posts'][$uri] = $post;
    if ($url !== '') $GLOBALS['vaak_bsky_quote_policy_posts'][$url] = $post;
    $out = [
        'uri' => $uri !== '' ? $uri : null,
        'handle' => $handle,
        'display' => $display,
        'text' => $text,
        'url' => $url,
        'media' => $media,
    ];
    // Already on this post view (cache column or the response just read). No extra lookup.
    $avatar = trim((string) ($author['avatar'] ?? ''));
    if (str_starts_with($avatar, 'https://')) {
        $out['avatar'] = $avatar;
    }
    $created = trim((string) ($record['createdAt'] ?? $post['indexedAt'] ?? ''));
    if ($created !== '') {
        $out['created_at'] = $created;
    }
    if (is_array($external)) {
        $out['external'] = $external;
        $out['card'] = [
            'url' => (string) ($external['uri'] ?? ''),
            'title' => (string) ($external['title'] ?? ''),
            'description' => (string) ($external['description'] ?? ''),
            'image' => (string) ($external['thumb'] ?? ''),
            'provider_name' => '',
        ];
    }
    return $out;
}

/**
 * Resolve a quote-target URL (Bridgy / bsky.app / at://) into a preview.
 * Cache-first via bsky_posts; optional public AppView getPosts on miss.
 *
 * @return array{uri:?string,handle:string,display:string,text:string,url:string}|null
 */
function ap_bsky_post_preview_from_url(string $url, int $ownerUserId = 0, bool $allowFetch = false): ?array
{
    $atUri = ap_bsky_at_uri_from_any_url($url);
    if ($atUri === null) {
        return null;
    }
    // Durable cache
    $cached = ap_bsky_post_item_by_uri($atUri);
    if (is_array($cached) && is_array($cached['post'] ?? null)) {
        $prev = ap_bsky_post_as_quote_preview($cached['post']);
        if ($prev !== null && ($prev['text'] !== '' || $prev['handle'] !== '' || !empty($prev['media']))) {
            return $prev;
        }
    }
    if (!$allowFetch) {
        return null;
    }
    // Public AppView — no session required for public posts.
    $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
        'uris' => $atUri,
    ], null, null, 6);
    if (empty($got['ok']) || !is_array($got['json'] ?? null)) {
        return null;
    }
    $posts = is_array($got['json']['posts'] ?? null) ? $got['json']['posts'] : [];
    $post = is_array($posts[0] ?? null) ? $posts[0] : null;
    if ($post === null) {
        // AppView says the URI is gone — drop durable cache so Home/profile stop showing it.
        ap_bsky_tombstone_uri($atUri, $ownerUserId > 0 ? $ownerUserId : null);
        return null;
    }
    // Persist for next Home paint (and native Bluesky mix).
    try {
        ap_bsky_post_upsert_from_feed_item(['post' => $post], $ownerUserId > 0 ? $ownerUserId : null);
    } catch (Throwable $e) {
        // ignore
    }
    return ap_bsky_post_as_quote_preview($post);
}

/**
 * Queue a background AppView warm for a Bluesky quote/post URL.
 * Timeline paint stays cache-only; the next render can show the hydrated quote.
 */
function ap_bsky_post_preview_warm_enqueue(string $url, int $ownerUserId = 0): bool
{
    $atUri = function_exists('ap_bsky_at_uri_from_any_url') ? ap_bsky_at_uri_from_any_url($url) : null;
    if (!is_string($atUri) || !str_starts_with($atUri, 'at://')) {
        return false;
    }
    $lockKey = 'bsky-post-warm:' . hash('sha256', $atUri);
    if (function_exists('ap_redis_lock') && !ap_redis_lock($lockKey, 45)) {
        return false;
    }

    // Rust-primary warm queue (vaak-worker thin-media-warm --loop). PHP nohup is fallback.
    $rustPrimary = getenv('VAAK_THIN_MEDIA_RUST_PRIMARY');
    $rustPrimary = $rustPrimary === false
        ? true
        : !in_array(strtolower(trim((string) $rustPrimary)), ['0', 'false', 'off', 'no'], true);
    if ($rustPrimary && function_exists('ap_redis_queue_push')) {
        $payload = json_encode([
            'uri' => $atUri,
            'owner' => max(0, $ownerUserId),
            'ts' => time(),
            'source' => 'php-enqueue',
        ], JSON_UNESCAPED_SLASHES);
        if (is_string($payload) && ap_redis_queue_push('bsky_post_warm', $payload)) {
            return true;
        }
        // Queue push failed — fall through to PHP worker.
    }

    $worker = __DIR__ . '/ap-bsky-post-warm.php';
    $php = function_exists('ap_php_cli_binary') ? ap_php_cli_binary() : '/usr/bin/php';
    if ($php === '' || str_contains($php, 'php-fpm')) {
        $php = is_executable('/usr/bin/php8.3') ? '/usr/bin/php8.3'
            : (is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php');
    }
    if (!is_file($worker) || !is_string($php) || $php === '') {
        return false;
    }
    $lockPath = sys_get_temp_dir() . '/vaak-bsky-post-warm-' . hash('sha256', $atUri) . '.lock';
    @file_put_contents($lockPath, (string) time());
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($worker)
        . ' --uri=' . escapeshellarg($atUri)
        . ' --owner=' . escapeshellarg((string) max(0, $ownerUserId))
        . ' --lock=' . escapeshellarg($lockPath)
        . ' >/dev/null 2>&1 </dev/null &';
    exec($cmd);
    return true;
}

/**
 * Load a Bluesky post as a FeedViewPost-shaped item (cache, then public getPosts).
 * Used by the status/thread view so Open-from-notifications can render native
 * like/repost buttons instead of a dead ActivityPub favourite form.
 *
 * @return array{post:array,bsky_uri?:string}|null
 */
function ap_bsky_feed_item_from_any_url(string $url, int $ownerUserId = 0, bool $allowFetch = false): ?array
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (str_starts_with($url, 'bsky:')) {
        $url = substr($url, 5);
    }
    $hash = strpos($url, '#');
    if ($hash !== false) {
        $url = substr($url, 0, $hash);
    }
    $atUri = function_exists('ap_bsky_at_uri_from_any_url') ? ap_bsky_at_uri_from_any_url($url) : null;
    if ($atUri === null && str_starts_with($url, 'https://bsky.app/') && function_exists('ap_bsky_at_uri_from_https')) {
        $atUri = ap_bsky_at_uri_from_https($url, $ownerUserId);
    }
    if (!is_string($atUri) || !str_starts_with($atUri, 'at://')) {
        return null;
    }
    $cached = ap_bsky_post_item_by_uri($atUri);
    if (is_array($cached) && is_array($cached['post'] ?? null) && trim((string) ($cached['post']['uri'] ?? '')) !== '') {
        // Status/focus allowFetch: refresh missing/thin embeds + labels so NSFW
        // media is kept behind a CW instead of dropped from a Jetstream-only row.
        if ($allowFetch && function_exists('ap_bsky_repair_thin_media_embed')) {
            $GLOBALS['vaak_bsky_force_media_repair'] = true;
            $budget = &$GLOBALS['admin_bsky_gallery_repair_budget'];
            if (!isset($budget) || !is_int($budget) || $budget < 1) {
                $budget = 2;
            }
            $cached['post'] = ap_bsky_repair_thin_media_embed($cached['post'], $ownerUserId);
            unset($GLOBALS['vaak_bsky_force_media_repair']);
        }
        return $cached;
    }
    if (!$allowFetch) {
        return null;
    }
    $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
        'uris' => $atUri,
    ], null, null, 8);
    if (empty($got['ok']) || !is_array($got['json'] ?? null)) {
        return null;
    }
    $posts = is_array($got['json']['posts'] ?? null) ? $got['json']['posts'] : [];
    $post = is_array($posts[0] ?? null) ? $posts[0] : null;
    if ($post === null) {
        ap_bsky_tombstone_uri($atUri, $ownerUserId > 0 ? $ownerUserId : null);
        return null;
    }
    $item = ['post' => $post, 'bsky_uri' => (string) ($post['uri'] ?? $atUri)];
    try {
        ap_bsky_post_upsert_from_feed_item($item, $ownerUserId > 0 ? $ownerUserId : null);
    } catch (Throwable $e) {
        // ignore cache write
    }
    return $item;
}

/**
 * Hydrated reply parent from a FeedViewPost (`item.reply.parent`), when present.
 *
 * @param array<string,mixed> $item
 * @return array{uri:?string,handle:string,display:string,text:string,url:string}|null
 */
/**
 * Fill handle/display/text for a reply-parent preview when AppView only left an at:// ref.
 *
 * @param array{uri:?string,handle:string,display:string,text:string,url:string} $prev
 * @return array{uri:?string,handle:string,display:string,text:string,url:string}
 */
function ap_bsky_reply_parent_preview_enrich(array $prev, int $ownerUserId = 0): array
{
    $uri = trim((string) ($prev['uri'] ?? ''));
    $handle = trim((string) ($prev['handle'] ?? ''));
    $display = trim((string) ($prev['display'] ?? ''));
    $text = trim((string) ($prev['text'] ?? ''));
    $handleThin = $handle === '' || str_starts_with($handle, 'did:');
    $displayThin = $display === '' || $display === 'parent post' || $display === 'Bluesky user';

    // DID from at://did:…/app.bsky.feed.post/…
    $did = '';
    if (preg_match('#^at://(did:[^/]+)/#', $uri, $m)) {
        $did = (string) $m[1];
    }

    // 1) Cached parent post row (handle + snippet).
    if ($uri !== '' && str_starts_with($uri, 'at://') && ($handleThin || $displayThin || $text === '')) {
        try {
            if (function_exists('ap_bsky_posts_migrate')) {
                ap_bsky_posts_migrate();
            }
            $st = ap_db()->prepare(
                'SELECT author_did, author_handle, author_display, text
                 FROM bsky_posts WHERE bsky_uri = ? LIMIT 1'
            );
            $st->execute([$uri]);
            $row = $st->fetch();
            if (is_array($row)) {
                if ($did === '') {
                    $did = trim((string) ($row['author_did'] ?? ''));
                }
                $ph = trim((string) ($row['author_handle'] ?? ''));
                $pd = trim((string) ($row['author_display'] ?? ''));
                $pt = trim((string) ($row['text'] ?? ''));
                if ($handleThin && $ph !== '' && !str_starts_with($ph, 'did:')) {
                    $handle = $ph;
                    $handleThin = false;
                }
                if ($displayThin && $pd !== '') {
                    $display = $pd;
                    $displayThin = false;
                }
                if ($text === '' && $pt !== '') {
                    $text = mb_substr($pt, 0, 120);
                }
            }
        } catch (Throwable $e) {
            // non-fatal
        }
    }

    // 2) Author enrich from profile cache / prior posts by DID.
    if ($did !== '' && str_starts_with($did, 'did:') && ($handleThin || $displayThin)
        && function_exists('ap_bsky_enrich_author_view')) {
        $author = ap_bsky_enrich_author_view([
            'did' => $did,
            'handle' => $handleThin ? '' : $handle,
            'displayName' => $displayThin ? '' : $display,
            'avatar' => '',
        ], $ownerUserId);
        $eh = trim((string) ($author['handle'] ?? ''));
        $ed = trim((string) ($author['displayName'] ?? ''));
        if ($handleThin && $eh !== '' && !str_starts_with($eh, 'did:')) {
            $handle = $eh;
            $handleThin = false;
        }
        if ($displayThin && $ed !== '') {
            $display = $ed;
            $displayThin = false;
        }
    }

    // Final cache-only parity fallback: AppView can return the DID as the
    // parent's handle even when the durable actor profile has the real handle.
    // Never expose a raw DID in reply chrome when our profile cache can resolve
    // it locally; this must remain non-blocking and must not fetch the network.
    if ($did !== '' && str_starts_with($did, 'did:') && $handleThin) {
        try {
            $pst = ap_db()->prepare('SELECT profile_json FROM bsky_actor_profiles WHERE did = ? LIMIT 1');
            $pst->execute([$did]);
            $prow = $pst->fetch();
            if (is_array($prow)) {
                $profile = json_decode((string) ($prow['profile_json'] ?? ''), true);
                if (is_array($profile)) {
                    $ph = trim((string) ($profile['handle'] ?? ''));
                    $pd = trim((string) ($profile['displayName'] ?? $profile['display_name'] ?? ''));
                    if ($ph !== '' && !str_starts_with($ph, 'did:')) {
                        $handle = $ph;
                        $handleThin = false;
                    }
                    if ($displayThin && $pd !== '') {
                        $display = $pd;
                        $displayThin = false;
                    }
                }
            }
        } catch (Throwable $e) {
            // cache enrichment is best-effort
        }
    }

    if ($displayThin) {
        $display = $handle !== '' ? $handle : 'parent post';
    }
    $prev['handle'] = $handle;
    $prev['display'] = $display;
    $prev['text'] = $text;
    if ($uri !== '' && function_exists('ap_bsky_https_url_from_at_uri')) {
        $prev['url'] = ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null);
    }
    return $prev;
}

function ap_bsky_reply_parent_preview(array $item): ?array
{
    $ownerUserId = (int) ($GLOBALS['vaak_owner_id'] ?? 0);
    $parent = $item['reply']['parent'] ?? null;
    if (!is_array($parent)) {
        $post = is_array($item['post'] ?? null) ? $item['post'] : [];
        $rec = is_array($post['record'] ?? null) ? $post['record'] : [];
        $ref = is_array($rec['reply']['parent'] ?? null) ? $rec['reply']['parent'] : null;
        if (!is_array($ref) || empty($ref['uri'])) {
            return null;
        }
        $uri = (string) $ref['uri'];
        return ap_bsky_reply_parent_preview_enrich([
            'uri' => $uri,
            'handle' => '',
            'display' => 'parent post',
            'text' => '',
            'url' => ap_bsky_https_url_from_at_uri($uri, null),
        ], $ownerUserId);
    }
    $vType = (string) ($parent['$type'] ?? '');
    if ($vType !== '' && (str_contains($vType, 'NotFound') || str_contains($vType, 'Blocked'))) {
        return [
            'uri' => isset($parent['uri']) ? (string) $parent['uri'] : null,
            'handle' => '',
            'display' => 'Unavailable',
            'text' => '',
            'url' => 'https://bsky.app/',
        ];
    }
    $author = is_array($parent['author'] ?? null) ? $parent['author'] : [];
    $handle = (string) ($author['handle'] ?? '');
    $display = trim((string) ($author['displayName'] ?? ''));
    if ($display === '') {
        $display = $handle !== '' ? $handle : 'Bluesky user';
    }
    $rec = is_array($parent['record'] ?? null) ? $parent['record'] : [];
    $text = trim((string) ($rec['text'] ?? ''));
    $uri = (string) ($parent['uri'] ?? '');
    return ap_bsky_reply_parent_preview_enrich([
        'uri' => $uri !== '' ? $uri : null,
        'handle' => $handle,
        'display' => $display,
        'text' => $text,
        'url' => $uri !== '' ? ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null) : 'https://bsky.app/',
    ], $ownerUserId);
}

/**
 * @param array{uri:string,cid:string} $subject
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_create_bookmark(int $ownerUserId, array $subject): array
{
    $uri = (string) ($subject['uri'] ?? '');
    $cid = (string) ($subject['cid'] ?? '');
    if (!str_starts_with($uri, 'at://') || $cid === '') {
        return ['ok' => false, 'error' => 'Invalid bookmark subject'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $body = ['uri' => $uri, 'cid' => $cid];
    $put = ap_bsky_xrpc($pds, 'app.bsky.bookmark.createBookmark', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'app.bsky.bookmark.createBookmark', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'bookmark failed')];
    }
    if (function_exists('ap_bsky_bookmark_cache_clear')) {
        ap_bsky_bookmark_cache_clear($ownerUserId);
    }
    ap_bsky_bookmark_owner_state_set($uri, $ownerUserId, true, 3);
    return ['ok' => true];
}

/**
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_delete_bookmark(int $ownerUserId, string $uri): array
{
    $uri = trim($uri);
    if (!str_starts_with($uri, 'at://')) {
        return ['ok' => false, 'error' => 'Invalid bookmark uri'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $body = ['uri' => $uri];
    $put = ap_bsky_xrpc($pds, 'app.bsky.bookmark.deleteBookmark', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'app.bsky.bookmark.deleteBookmark', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'unbookmark failed')];
    }
    if (function_exists('ap_bsky_bookmark_cache_clear')) {
        ap_bsky_bookmark_cache_clear($ownerUserId, $uri);
    }
    ap_bsky_bookmark_owner_state_set($uri, $ownerUserId, false, 3);
    return ['ok' => true];
}

function ap_bsky_bookmark_cache_clear(int $ownerUserId, ?string $removeUri = null): void
{
    if ($ownerUserId < 1 || !ap_bsky_bookmark_cache_migrate()) return;
    try {
        if (is_string($removeUri) && str_starts_with($removeUri, 'at://')) {
            ap_db()->prepare('DELETE FROM bsky_bookmark_cache WHERE owner_user_id = ? AND bookmark_uri = ?')->execute([$ownerUserId, $removeUri]);
        }
        ap_db()->prepare('INSERT INTO bsky_bookmark_sync_state (owner_user_id, head_checked_at, full_synced_at, updated_at) VALUES (?, ?, NULL, ?) ON CONFLICT (owner_user_id) DO UPDATE SET head_checked_at = excluded.head_checked_at, updated_at = excluded.updated_at')
            ->execute([$ownerUserId, '1970-01-01T00:00:00+00:00', gmdate('c')]);
        ap_bsky_background_sync_enqueue($ownerUserId, 'bookmarks', true);
    } catch (Throwable $e) {
        error_log('[ap-bsky] bookmark cache invalidation failed');
    }
    if (function_exists('ap_redis_library_html_invalidate')) {
        ap_redis_library_html_invalidate($ownerUserId, 'bookmarks_bsky');
    }
}

/** PostgreSQL bookmark-cache tables are provisioned by the owner-run migration. */
function ap_bsky_bookmark_cache_migrate(?PDO $db = null): bool
{
    static $readyByConnection = [];
    $db ??= ap_db();
    $key = spl_object_id($db);
    if (isset($readyByConnection[$key])) return $readyByConnection[$key];
    try {
        if (function_exists('ap_db_driver') && ap_db_driver($db) === 'pgsql') {
            if (function_exists('ap_schema_has_table')) {
                return $readyByConnection[$key] = ap_schema_has_table($db, 'bsky_bookmark_cache')
                    && ap_schema_has_table($db, 'bsky_bookmark_sync_state');
            }
            $st = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN ('bsky_bookmark_cache', 'bsky_bookmark_sync_state')");
            $tables = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
            return $readyByConnection[$key] = isset($tables['bsky_bookmark_cache'], $tables['bsky_bookmark_sync_state']);
        }
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_bookmark_cache (
    owner_user_id INTEGER NOT NULL,
    bookmark_uri TEXT NOT NULL,
    bookmarked_at TEXT NOT NULL,
    post_json TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, bookmark_uri)
)
SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_bookmark_cache_owner_time ON bsky_bookmark_cache (owner_user_id, bookmarked_at DESC)');
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_bookmark_sync_state (
    owner_user_id INTEGER PRIMARY KEY,
    head_checked_at TEXT,
    full_synced_at TEXT,
    updated_at TEXT NOT NULL
)
SQL);
        return $readyByConnection[$key] = true;
    } catch (Throwable $e) {
        error_log('[ap-bsky] bookmark cache schema unavailable');
        return $readyByConnection[$key] = false;
    }
}

/** @return list<array{post:array<string,mixed>,_vaak_bookmarked_at:string}> */
function ap_bsky_bookmark_cache_read(int $ownerUserId, int $limit): array
{
    if ($ownerUserId < 1 || !ap_bsky_bookmark_cache_migrate()) return [];
    try {
        $st = ap_db()->prepare('SELECT post_json, bookmarked_at, bookmark_uri FROM bsky_bookmark_cache WHERE owner_user_id = ? ORDER BY bookmarked_at DESC, bookmark_uri DESC LIMIT ?');
        $st->bindValue(1, $ownerUserId, PDO::PARAM_INT);
        $st->bindValue(2, max(1, min(500, $limit)), PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $item = json_decode((string) ($row['post_json'] ?? ''), true);
            if (!is_array($item) || !is_array($item['post'] ?? null)) continue;
            $item['post']['viewer'] = is_array($item['post']['viewer'] ?? null) ? $item['post']['viewer'] : [];
            $item['post']['viewer']['bookmarked'] = true;
            if ((string) ($item['post']['uri'] ?? '') === (string) ($row['bookmark_uri'] ?? '')) {
                ap_bsky_bookmark_owner_state_set((string) $row['bookmark_uri'], $ownerUserId, true);
            }
            $item['_vaak_bookmarked_at'] = (string) ($row['bookmarked_at'] ?? '');
            $out[] = $item;
        }
        return $out;
    } catch (Throwable $e) {
        error_log('[ap-bsky] bookmark cache read failed');
        return [];
    }
}

/** Import the old volatile cache once, so deployment does not blank the first view. */
function ap_bsky_bookmark_cache_import_legacy(int $ownerUserId): void
{
    $path = sys_get_temp_dir() . '/vaak-bsky-bookmarks-' . $ownerUserId . '.json';
    if ($ownerUserId < 1 || !is_file($path) || !ap_bsky_bookmark_cache_migrate()) return;
    $legacy = json_decode((string) @file_get_contents($path), true);
    if (!is_array($legacy) || !is_array($legacy['bookmarks'] ?? null)) return;
    $db = ap_db();
    try {
        $st = $db->prepare('INSERT INTO bsky_bookmark_cache (owner_user_id, bookmark_uri, bookmarked_at, post_json, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (owner_user_id, bookmark_uri) DO NOTHING');
        $now = gmdate('c');
        foreach ($legacy['bookmarks'] as $item) {
            $post = is_array($item['post'] ?? null) ? $item['post'] : [];
            $uri = trim((string) ($post['uri'] ?? ''));
            if (!str_starts_with($uri, 'at://')) continue;
            $bookmarkedAt = trim((string) ($item['_vaak_bookmarked_at'] ?? '')) ?: $now;
            $st->execute([$ownerUserId, $uri, $bookmarkedAt, json_encode(['post' => $post], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $now]);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] legacy bookmark cache import failed');
    }
}

/** Queue cache warming for user-scoped Bluesky collections; never fetch in a page render. */
function ap_bsky_background_sync_enqueue(int $ownerUserId, string $collection, bool $force = false, ?int $cooldownSec = null): bool
{
    if ($ownerUserId < 1 || !in_array($collection, ['bookmarks', 'favourites', 'lists', 'starter_packs', 'reposts', 'timeline'], true)
        || !ap_bsky_actor_refresh_migrate()) return false;
    $actorRef = '__vaak_sync__:' . $collection;
    $now = gmdate('c');
    $cooldown = $cooldownSec ?? ($collection === 'timeline' ? 45 : 300);
    try {
        $st = ap_db()->prepare('SELECT status, queued_at FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ? LIMIT 1');
        $st->execute([$ownerUserId, $actorRef]);
        $existing = $st->fetch();
        if (is_array($existing)) {
            $status = (string) ($existing['status'] ?? '');
            $queuedAt = strtotime((string) ($existing['queued_at'] ?? '')) ?: 0;
            if (in_array($status, ['pending', 'processing'], true)
                || (!$force && $status === 'succeeded' && $queuedAt > time() - $cooldown)) return true;
        }
        $up = ap_db()->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = 'pending', queued_at = excluded.queued_at, next_attempt_at = excluded.next_attempt_at, attempts = 0, locked_at = NULL, last_error = NULL WHERE bsky_actor_refresh_queue.status IN ('succeeded', 'failed')");
        $up->execute([$ownerUserId, $actorRef, $now, $now]);
        return true;
    } catch (Throwable $e) {
        error_log('[ap-bsky] collection refresh enqueue failed');
        return false;
    }
}

/** Reconcile locally stored profile reposts against Bluesky's authoritative repo records. */
function ap_bsky_reconcile_own_reposts(int $ownerUserId): array
{
    $session = ap_bsky_session_row($ownerUserId);
    if (!is_array($session) || trim((string) ($session['did'] ?? '')) === '') {
        return ['ok' => true, 'skipped' => true, 'removed' => 0];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) $tok = ap_bsky_access_token($ownerUserId, true);
    if (empty($tok['ok'])) return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No Bluesky session')];
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = trim((string) $session['did']);
    $current = [];
    $currentRkeys = [];
    $cursor = null;
    for ($page = 0; $page < 50; $page++) {
        $params = ['repo' => $did, 'collection' => 'app.bsky.feed.repost', 'limit' => '100'];
        if ($cursor !== null && $cursor !== '') $params['cursor'] = $cursor;
        $res = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', $params, null, (string) $tok['access'], 15);
        if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not read Bluesky repost records')];
        foreach ((array) ($res['json']['records'] ?? []) as $record) {
            $subject = is_array($record['value']['subject'] ?? null) ? (string) ($record['value']['subject']['uri'] ?? '') : '';
            if ($subject !== '') {
                $current[$subject] = true;
                if (preg_match('~/([^/]+)$~', $subject, $m)) $currentRkeys[$m[1]] = true;
            }
        }
        $next = trim((string) ($res['json']['cursor'] ?? ''));
        if ($next === '' || $next === $cursor) break;
        $cursor = $next;
    }
    $removed = 0;
    try {
        $st = ap_db()->prepare("SELECT status_id, object_id FROM masto_reblogs WHERE owner_user_id = ? AND (status_id LIKE 'bsky-repost-%' OR announce_activity_id LIKE 'bsky-repost-%')");
        $st->execute([$ownerUserId]);
        foreach ($st->fetchAll() ?: [] as $row) {
            $object = trim((string) ($row['object_id'] ?? ''));
            $uri = str_starts_with($object, 'at://') ? $object : '';
            $present = $uri !== '' ? isset($current[$uri]) : (preg_match('~/([^/]+)$~', $object, $m) && isset($currentRkeys[$m[1]]));
            if (!$present && function_exists('ap_masto_reblog_remove')) {
                $removed += ap_masto_reblog_remove((string) ($row['status_id'] ?? ''), $ownerUserId) !== null ? 1 : 0;
            }
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Local repost reconciliation failed'];
    }
    return ['ok' => true, 'removed' => $removed, 'remote_count' => count($current)];
}


function ap_bsky_favourite_cache_migrate(?PDO $db = null): bool
{
    static $ready = [];
    $db = $db ?? ap_db();
    $key = spl_object_id($db);
    if (isset($ready[$key])) {
        return $ready[$key];
    }
    try {
        try {
            if (function_exists('ap_schema_has_table') && function_exists('ap_db_driver') && ap_db_driver($db) === 'pgsql'
                && ap_schema_has_table($db, 'bsky_favourite_cache') && ap_schema_has_table($db, 'bsky_favourite_sync_state')) {
                return $ready[$key] = true;
            }
            $db->query('SELECT 1 FROM bsky_favourite_cache LIMIT 1');
            $db->query('SELECT 1 FROM bsky_favourite_sync_state LIMIT 1');
            return $ready[$key] = true;
        } catch (Throwable $probeEx) {
            // Fall through and attempt CREATE TABLE (SQLite / fresh PG).
        }
        $db->exec('CREATE TABLE IF NOT EXISTS bsky_favourite_cache (
            owner_user_id INTEGER NOT NULL,
            favourite_uri TEXT NOT NULL,
            favourited_at TEXT NOT NULL,
            post_json TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (owner_user_id, favourite_uri)
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_favourite_cache_owner_time ON bsky_favourite_cache (owner_user_id, favourited_at DESC)');
        $db->exec('CREATE TABLE IF NOT EXISTS bsky_favourite_sync_state (
            owner_user_id INTEGER PRIMARY KEY,
            checked_at TEXT,
            updated_at TEXT NOT NULL
        )');
        return $ready[$key] = true;
    } catch (Throwable $e) {
        return $ready[$key] = false;
    }
}

/** @return list<array<string,mixed>> */
function ap_bsky_favourite_cache_read(int $ownerUserId, int $limit = 80, int $offset = 0): array
{
    if ($ownerUserId < 1 || !ap_bsky_favourite_cache_migrate()) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    try {
        $st = ap_db()->prepare(
            'SELECT post_json, favourited_at FROM bsky_favourite_cache
             WHERE owner_user_id = ?
             ORDER BY favourited_at DESC, favourite_uri DESC
             LIMIT ? OFFSET ?'
        );
        $st->execute([$ownerUserId, $limit, $offset]);
        $out = [];
        foreach ($st->fetchAll() ?: [] as $row) {
            $item = json_decode((string) ($row['post_json'] ?? ''), true);
            if (is_array($item) && is_array($item['post'] ?? null)) {
                $out[] = $item;
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function ap_bsky_favourite_cache_count(int $ownerUserId): int
{
    if ($ownerUserId < 1 || !ap_bsky_favourite_cache_migrate()) {
        return 0;
    }
    try {
        $st = ap_db()->prepare('SELECT COUNT(*) FROM bsky_favourite_cache WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * @return array{ok:bool,favourites?:list<array<string,mixed>>,cached?:bool,refreshing?:bool,has_more?:bool,error?:string}
 */
function ap_bsky_get_favourites_page(int $ownerUserId, int $offset = 0, int $limit = 20): array
{
    $base = ap_bsky_get_favourites($ownerUserId, 1, false);
    if (empty($base['ok'])) {
        return $base;
    }
    $limit = max(1, min(50, $limit));
    $offset = max(0, $offset);
    return [
        'ok' => true,
        'favourites' => ap_bsky_favourite_cache_read($ownerUserId, $limit, $offset),
        'cached' => true,
        'refreshing' => !empty($base['refreshing']),
        'has_more' => ($offset + $limit) < ap_bsky_favourite_cache_count($ownerUserId),
    ];
}

function ap_bsky_favourite_cache_clear(int $ownerUserId, ?string $removeUri = null): void
{
    if ($ownerUserId < 1 || !ap_bsky_favourite_cache_migrate()) {
        return;
    }
    try {
        if (is_string($removeUri) && str_starts_with($removeUri, 'at://')) {
            ap_db()->prepare('DELETE FROM bsky_favourite_cache WHERE owner_user_id = ? AND favourite_uri = ?')
                ->execute([$ownerUserId, $removeUri]);
        }
        // Force next page view to re-enqueue a sync.
        ap_db()->prepare(
            'INSERT INTO bsky_favourite_sync_state (owner_user_id, checked_at, updated_at)
             VALUES (?, ?, ?)
             ON CONFLICT (owner_user_id) DO UPDATE SET checked_at = excluded.checked_at, updated_at = excluded.updated_at'
        )->execute([$ownerUserId, '1970-01-01T00:00:00+00:00', gmdate('c')]);
    } catch (Throwable $e) {
        // ignore
    }
    if (function_exists('ap_redis_library_html_invalidate')) {
        ap_redis_library_html_invalidate($ownerUserId, 'favourites_bsky');
    }
}

/**
 * Cache-first Bluesky likes. Stale cache enqueues a background refresh.
 *
 * @return array{ok:bool,favourites?:list<array<string,mixed>>,cached?:bool,refreshing?:bool,error?:string,added?:int}
 */
function ap_bsky_get_favourites(int $ownerUserId, int $limit = 80, bool $refresh = false): array
{
    if ($ownerUserId < 1 || (!$refresh && !ap_bsky_tab_enabled()) || ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    if (!ap_bsky_favourite_cache_migrate()) {
        return ['ok' => false, 'error' => 'Bluesky favourite cache is not provisioned'];
    }
    if ($refresh) {
        return ap_bsky_favourites_refresh_worker($ownerUserId, $limit);
    }
    $cached = ap_bsky_favourite_cache_read($ownerUserId, $limit);
    $checked = 0;
    try {
        $st = ap_db()->prepare('SELECT checked_at FROM bsky_favourite_sync_state WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        $checked = strtotime((string) ($st->fetchColumn() ?: '')) ?: 0;
    } catch (Throwable $e) {
        // ignore
    }
    $stale = $checked < time() - 300;
    if ($stale) {
        ap_bsky_background_sync_enqueue($ownerUserId, 'favourites');
    }
    return ['ok' => true, 'favourites' => $cached, 'cached' => true, 'refreshing' => $stale];
}

/**
 * Pull newest app.bsky.feed.like records from the user's PDS and hydrate posts.
 *
 * @return array{ok:bool,favourites?:list<array<string,mixed>>,error?:string,added?:int}
 */
function ap_bsky_favourites_refresh_worker(int $ownerUserId, int $limit = 200): array
{
    if ($ownerUserId < 1 || !ap_bsky_favourite_cache_migrate()) {
        return ['ok' => false, 'error' => 'Favourite cache unavailable'];
    }
    $session = ap_bsky_session_row($ownerUserId);
    $token = ap_bsky_access_token($ownerUserId, false);
    if (empty($token['ok'])) {
        $token = ap_bsky_access_token($ownerUserId, true);
    }
    if ($session === null || empty($token['ok'])) {
        return ['ok' => false, 'error' => 'Bluesky session unavailable'];
    }
    $did = (string) ($session['did'] ?? '');
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $access = (string) $token['access'];
    if ($did === '') {
        return ['ok' => false, 'error' => 'Missing DID'];
    }

    $limit = max(20, min(200, $limit));
    $byUri = [];
    $cursor = null;
    $pages = 0;
    while ($pages < 3 && count($byUri) < $limit) {
        $pages++;
        $query = [
            'repo' => $did,
            'collection' => 'app.bsky.feed.like',
            'limit' => 100,
            // Default listRecords order is newest-first for TID rkeys.
        ];
        if (is_string($cursor) && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $res = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', $query, null, $access, 15);
        if (($res['status'] ?? 0) === 401) {
            $token = ap_bsky_access_token($ownerUserId, true);
            if (empty($token['ok'])) {
                return ['ok' => false, 'error' => (string) ($token['error'] ?? 'Bluesky session expired')];
            }
            $access = (string) $token['access'];
            $res = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', $query, null, $access, 15);
        }
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            if ($pages === 1) {
                return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not load Bluesky likes')];
            }
            break;
        }
        $rows = is_array($res['json']['records'] ?? null) ? $res['json']['records'] : [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $v = is_array($row['value'] ?? null) ? $row['value'] : [];
            $subject = is_array($v['subject'] ?? null) ? $v['subject'] : [];
            $uri = trim((string) ($subject['uri'] ?? ''));
            if (!str_starts_with($uri, 'at://') || isset($byUri[$uri])) {
                continue;
            }
            $byUri[$uri] = [
                'like_uri' => (string) ($row['uri'] ?? ''),
                'created' => trim((string) ($v['createdAt'] ?? gmdate('c'))) ?: gmdate('c'),
            ];
            if (count($byUri) >= $limit) {
                break;
            }
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) ? $res['json']['cursor'] : null;
        if ($cursor === null || $rows === []) {
            break;
        }
    }

    $items = [];
    $uris = array_keys($byUri);
    foreach (array_chunk($uris, 25) as $uriBatch) {
        // Bluesky expects repeated uris= params, not uris[0]=.
        $qs = implode('&', array_map(static fn($u) => 'uris=' . rawurlencode($u), $uriBatch));
        $url = rtrim(AP_BSKY_PUBLIC_API, '/') . '/xrpc/app.bsky.feed.getPosts?' . $qs;
        $ch = curl_init($url);
        if ($ch === false) {
            continue;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: ' . vaak_user_agent('Bluesky'),
            ],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $json = is_string($body) ? json_decode($body, true) : null;
        foreach (is_array($json['posts'] ?? null) ? $json['posts'] : [] as $post) {
            if (!is_array($post)) {
                continue;
            }
            $uri = trim((string) ($post['uri'] ?? ''));
            if ($uri === '' || !isset($byUri[$uri])) {
                continue;
            }
            $post['viewer'] = is_array($post['viewer'] ?? null) ? $post['viewer'] : [];
            $post['viewer']['like'] = (string) ($byUri[$uri]['like_uri'] ?? '');
            $encoded = json_encode(['post' => $post], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded)) {
                continue;
            }
            $items[] = [$uri, $byUri[$uri]['created'], $encoded];
        }
    }

    if ($uris !== [] && $items === []) {
        return ['ok' => false, 'error' => 'Could not hydrate Bluesky liked posts'];
    }

    try {
        $db = ap_db();
        $db->beginTransaction();
        $up = $db->prepare(
            'INSERT INTO bsky_favourite_cache (owner_user_id, favourite_uri, favourited_at, post_json, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (owner_user_id, favourite_uri) DO UPDATE SET
               favourited_at = excluded.favourited_at,
               post_json = excluded.post_json,
               updated_at = excluded.updated_at'
        );
        foreach ($items as $item) {
            $up->execute([$ownerUserId, $item[0], $item[1], $item[2], gmdate('c')]);
        }
        // Keep a bounded newest window.
        $keep = max(50, min(200, $limit));
        $db->prepare(
            'DELETE FROM bsky_favourite_cache
             WHERE owner_user_id = ?
               AND favourite_uri NOT IN (
                 SELECT favourite_uri FROM bsky_favourite_cache
                 WHERE owner_user_id = ?
                 ORDER BY favourited_at DESC
                 LIMIT ?
               )'
        )->execute([$ownerUserId, $ownerUserId, $keep]);
        $db->prepare(
            'INSERT INTO bsky_favourite_sync_state (owner_user_id, checked_at, updated_at)
             VALUES (?, ?, ?)
             ON CONFLICT (owner_user_id) DO UPDATE SET checked_at = excluded.checked_at, updated_at = excluded.updated_at'
        )->execute([$ownerUserId, gmdate('c'), gmdate('c')]);
        $db->commit();
    } catch (Throwable $e) {
        try {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
        } catch (Throwable $ignored) {
        }
        return ['ok' => false, 'error' => 'Could not store Bluesky favourites'];
    }
    return [
        'ok' => true,
        'favourites' => ap_bsky_favourite_cache_read($ownerUserId, $limit),
        'added' => count($items),
    ];
}


/**
 * Read the durable bookmark cache for page requests; queued workers refresh
 * the new head and only paginate the full set for an initial/daily baseline.
 *
 * @return array{ok:bool,bookmarks?:list<array<string,mixed>>,error?:string,cached?:bool,refreshing?:bool}
 */
function ap_bsky_get_bookmarks(int $ownerUserId, int $limit = 80, bool $refresh = false): array
{
    if ($ownerUserId < 1 || (!$refresh && !ap_bsky_tab_enabled())) {
        return ['ok' => false, 'error' => 'Bluesky is not connected'];
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $limit = max(1, min(200, $limit));
    if (!ap_bsky_bookmark_cache_migrate()) return ['ok' => false, 'error' => 'Bluesky bookmark cache is not provisioned'];
    if ($refresh) return ap_bsky_bookmarks_refresh_worker($ownerUserId, $limit);

    $cached = ap_bsky_bookmark_cache_read($ownerUserId, $limit);
    if ($cached === []) {
        ap_bsky_bookmark_cache_import_legacy($ownerUserId);
        $cached = ap_bsky_bookmark_cache_read($ownerUserId, $limit);
    }
    $state = null;
    try {
        $st = ap_db()->prepare('SELECT head_checked_at FROM bsky_bookmark_sync_state WHERE owner_user_id = ? LIMIT 1');
        $st->execute([$ownerUserId]);
        $state = $st->fetch();
    } catch (Throwable $e) {
        $state = null;
    }
    $checkedAt = is_array($state) ? (strtotime((string) ($state['head_checked_at'] ?? '')) ?: 0) : 0;
    $stale = $checkedAt < time() - 300;
    if ($stale) ap_bsky_background_sync_enqueue($ownerUserId, 'bookmarks');
    return ['ok' => true, 'bookmarks' => $cached, 'cached' => true, 'refreshing' => $stale];
}

/** Refresh only the new head, except for the initial/daily bounded baseline. */
function ap_bsky_bookmarks_refresh_worker(int $ownerUserId, int $limit = 200): array
{
    if ($ownerUserId < 1 || !ap_bsky_bookmark_cache_migrate()) return ['ok' => false, 'error' => 'Bookmark cache unavailable'];
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $token = ap_bsky_access_token($ownerUserId, false);
    if (empty($token['ok'])) {
        $token = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($token['ok'])) {
        return ['ok' => false, 'error' => (string) ($token['error'] ?? 'Bluesky session expired')];
    }
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $hosts = ap_bsky_feed_hosts($pds);
    $access = (string) $token['access'];
    $db = ap_db();
    $known = [];
    $state = null;
    try {
        $st = $db->prepare('SELECT bookmark_uri FROM bsky_bookmark_cache WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) $known[(string) $uri] = true;
        $st = $db->prepare('SELECT full_synced_at FROM bsky_bookmark_sync_state WHERE owner_user_id = ? LIMIT 1');
        $st->execute([$ownerUserId]);
        $state = $st->fetch();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read bookmark cache state'];
    }
    $fullAt = is_array($state) ? (strtotime((string) ($state['full_synced_at'] ?? '')) ?: 0) : 0;
    $fullSync = $known === [] || $fullAt < time() - 86400;
    $cursor = null;
    $newItems = [];
    $seenUris = [];
    $complete = false;
    $foundKnownBoundary = false;
    $lastError = 'Could not load Bluesky bookmarks';
    for ($page = 0; $page < 10; $page++) {
        $query = ['limit' => 100];
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $result = null;
        foreach ($hosts as $host) {
            $result = ap_bsky_xrpc($host, 'app.bsky.bookmark.getBookmarks', 'GET', $query, null, $access, 15);
            if (($result['status'] ?? 0) === 401) {
                $token = ap_bsky_access_token($ownerUserId, true);
                if (empty($token['ok'])) {
                    return ['ok' => false, 'error' => (string) ($token['error'] ?? 'Bluesky session expired')];
                }
                $access = (string) $token['access'];
                $result = ap_bsky_xrpc($host, 'app.bsky.bookmark.getBookmarks', 'GET', $query, null, $access, 15);
            }
            if (!empty($result['ok']) && is_array($result['json'] ?? null)) {
                break;
            }
            $lastError = (string) ($result['error'] ?? $lastError);
        }
        if (empty($result['ok']) || !is_array($result['json'] ?? null)) {
            if ($page === 0) {
                return ['ok' => false, 'error' => $lastError];
            }
            break;
        }
        $rows = is_array($result['json']['bookmarks'] ?? null) ? $result['json']['bookmarks'] : [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            // BookmarkView contains a strongRef in `subject` and the hydrated
            // PostView in `item`; render the latter so media/text aren't lost.
            $post = is_array($row['item'] ?? null) ? $row['item'] : (is_array($row['post'] ?? null) ? $row['post'] : null);
            if ($post === null || trim((string) ($post['uri'] ?? '')) === '') {
                continue;
            }
            $uri = trim((string) $post['uri']);
            if (!$fullSync && isset($known[$uri])) {
                $foundKnownBoundary = true;
                break;
            }
            $post['viewer'] = is_array($post['viewer'] ?? null) ? $post['viewer'] : [];
            $post['viewer']['bookmarked'] = true;
            $bookmarkedAt = trim((string) ($row['createdAt'] ?? '')) ?: gmdate('c');
            $json = json_encode(['post' => $post], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($json)) $newItems[] = ['uri' => $uri, 'bookmarked_at' => $bookmarkedAt, 'post_json' => $json];
            $seenUris[$uri] = true;
        }
        if ($foundKnownBoundary) break;
        $cursor = isset($result['json']['cursor']) && is_string($result['json']['cursor'])
            ? $result['json']['cursor'] : null;
        if ($cursor === null) {
            $complete = true;
            break;
        }
        if ($rows === []) {
            break;
        }
    }
    $now = gmdate('c');
    try {
        $db->beginTransaction();
        $up = $db->prepare('INSERT INTO bsky_bookmark_cache (owner_user_id, bookmark_uri, bookmarked_at, post_json, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (owner_user_id, bookmark_uri) DO UPDATE SET bookmarked_at = excluded.bookmarked_at, post_json = excluded.post_json, updated_at = excluded.updated_at');
        foreach ($newItems as $item) $up->execute([$ownerUserId, $item['uri'], $item['bookmarked_at'], $item['post_json'], $now]);
        $stateUp = $db->prepare('INSERT INTO bsky_bookmark_sync_state (owner_user_id, head_checked_at, full_synced_at, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT (owner_user_id) DO UPDATE SET head_checked_at = excluded.head_checked_at, full_synced_at = COALESCE(excluded.full_synced_at, bsky_bookmark_sync_state.full_synced_at), updated_at = excluded.updated_at');
        $stateUp->execute([$ownerUserId, $now, $complete ? $now : null, $now]);
        if ($complete) {
            $existing = $db->prepare('SELECT bookmark_uri FROM bsky_bookmark_cache WHERE owner_user_id = ?');
            $existing->execute([$ownerUserId]);
            $del = $db->prepare('DELETE FROM bsky_bookmark_cache WHERE owner_user_id = ? AND bookmark_uri = ?');
            foreach ($existing->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) if (!isset($seenUris[(string) $uri])) $del->execute([$ownerUserId, (string) $uri]);
        }
        $db->commit();
    } catch (Throwable $e) {
        try { if ($db->inTransaction()) $db->rollBack(); } catch (Throwable $ignored) {}
        error_log('[ap-bsky] bookmark cache write failed');
        return ['ok' => false, 'error' => 'Could not store Bluesky bookmarks'];
    }
    return ['ok' => true, 'bookmarks' => ap_bsky_bookmark_cache_read($ownerUserId, $limit), 'added' => count($newItems), 'full_sync' => $complete, 'boundary_found' => $foundKnownBoundary];
}

/** Create an owned Bluesky graph list. */
function ap_bsky_create_graph_list(int $ownerUserId, string $name, string $purpose = 'curation'): array
{
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $purpose = $purpose === 'moderation' ? 'app.bsky.graph.defs#modlist' : 'app.bsky.graph.defs#curatelist';
    $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.createRecord', 'POST', null, [
        'repo' => (string) ($session['did'] ?? ''),
        'collection' => 'app.bsky.graph.list',
        'record' => [
            '$type' => 'app.bsky.graph.list',
            'name' => mb_substr(trim($name), 0, 64),
            'purpose' => $purpose,
            'description' => '',
            'createdAt' => gmdate('c'),
        ],
    ]);
    if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not create Bluesky list')];
    return ['ok' => true, 'uri' => (string) ($res['json']['uri'] ?? ''), 'cid' => (string) ($res['json']['cid'] ?? '')];
}

/** Add a DID to an owned Bluesky list; caller stores the returned record URI. */
function ap_bsky_add_graph_list_member(int $ownerUserId, string $listUri, string $did): array
{
    if (!str_starts_with($listUri, 'at://') || !str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'A Bluesky list URI and account DID are required'];
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.createRecord', 'POST', null, [
        'repo' => (string) ($session['did'] ?? ''),
        'collection' => 'app.bsky.graph.listitem',
        'record' => [
            '$type' => 'app.bsky.graph.listitem',
            'list' => $listUri,
            'subject' => $did,
            'createdAt' => gmdate('c'),
        ],
    ]);
    if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not add Bluesky list member')];
    return ['ok' => true, 'uri' => (string) ($res['json']['uri'] ?? '')];
}

function ap_bsky_delete_graph_list_member(int $ownerUserId, string $itemUri): array
{
    if (!preg_match('~^at://[^/]+/app\.bsky\.graph\.listitem/[^/]+$~', $itemUri)) {
        return ['ok' => false, 'error' => 'Invalid Bluesky list-item URI'];
    }
    return ap_bsky_delete_record_uri($ownerUserId, $itemUri);
}

/** Apply or remove this account's mute/block subscription to an owned mod list. */
function ap_bsky_set_graph_list_moderation(int $ownerUserId, string $listUri, string $action): array
{
    if (!str_starts_with($listUri, 'at://') || !in_array($action, ['mute', 'block'], true)) {
        return ['ok' => false, 'error' => 'Invalid moderation list action'];
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $kind = $action === 'block' ? 'app.bsky.graph.listblock' : 'app.bsky.graph.listmute';
    $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.createRecord', 'POST', null, [
        'repo' => (string) ($session['did'] ?? ''),
        'collection' => $kind,
        'record' => ['$type' => $kind, 'subject' => $listUri, 'createdAt' => gmdate('c')],
    ]);
    if (empty($res['ok'])) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not subscribe to Bluesky moderation list')];
    ap_bsky_refresh_hide_set($ownerUserId, true);
    return ['ok' => true, 'uri' => (string) ($res['json']['uri'] ?? '')];
}

function ap_bsky_remove_graph_list_moderation(int $ownerUserId, string $listUri, string $action, string $recordUri = ''): array
{
    if (!str_starts_with($listUri, 'at://') || !in_array($action, ['mute', 'block'], true)) {
        return ['ok' => false, 'error' => 'Invalid moderation list action'];
    }
    if ($recordUri !== '') {
        $deleted = ap_bsky_delete_record_uri($ownerUserId, $recordUri);
        if (!empty($deleted['ok'])) {
            ap_bsky_refresh_hide_set($ownerUserId, true);
            return $deleted;
        }
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $collection = $action === 'block' ? 'app.bsky.graph.listblock' : 'app.bsky.graph.listmute';
    $cursor = null;
    for ($page = 0; $page < 20; $page++) {
        $query = ['repo' => (string) ($session['did'] ?? ''), 'collection' => $collection, 'limit' => 100];
        if ($cursor !== null) $query['cursor'] = $cursor;
        $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.listRecords', 'GET', $query);
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not inspect Bluesky list subscriptions')];
        }
        foreach ((array) ($res['json']['records'] ?? []) as $record) {
            $value = is_array($record['value'] ?? null) ? $record['value'] : [];
            if ((string) ($value['subject'] ?? '') === $listUri) {
                $uri = (string) ($record['uri'] ?? '');
                $deleted = $uri !== '' ? ap_bsky_delete_record_uri($ownerUserId, $uri) : ['ok' => false];
                if (!empty($deleted['ok'])) ap_bsky_refresh_hide_set($ownerUserId, true);
                return $deleted;
            }
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) ? $res['json']['cursor'] : null;
        if ($cursor === null) break;
    }
    return ['ok' => true, 'already_removed' => true];
}

/** Paginated collection fetch for an owned Bluesky list's hydrated entries. */
function ap_bsky_get_graph_list(int $ownerUserId, string $listUri, int $limit = 500): array
{
    if (!str_starts_with($listUri, 'at://')) return ['ok' => false, 'error' => 'Invalid Bluesky list URI'];
    $items = [];
    $cursor = null;
    $limit = max(1, min(2000, $limit));
    for ($page = 0; $page < 20 && count($items) < $limit; $page++) {
        $query = ['list' => $listUri, 'limit' => min(100, $limit - count($items))];
        if ($cursor !== null) $query['cursor'] = $cursor;
        $res = ap_bsky_account_xrpc($ownerUserId, 'app.bsky.graph.getList', 'GET', $query);
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not load Bluesky list'), 'status' => (int) ($res['status'] ?? 0), 'items' => $items, 'complete' => false];
        }
        $pageItems = is_array($res['json']['items'] ?? null) ? $res['json']['items'] : [];
        $items = array_merge($items, $pageItems);
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) ? $res['json']['cursor'] : null;
        if ($cursor === null) return ['ok' => true, 'items' => $items, 'complete' => true];
        if ($pageItems === []) break;
    }
    return ['ok' => true, 'items' => $items, 'complete' => false];
}

/** SQLite creates locally; PostgreSQL tables are provisioned by the owner migration. */
function ap_bsky_starter_pack_cache_ready(?PDO $db = null): bool
{
    static $ready = [];
    $db ??= ap_db();
    $key = spl_object_id($db);
    if (isset($ready[$key])) return $ready[$key];
    try {
        if (function_exists('ap_db_driver') && ap_db_driver($db) === 'pgsql') {
            if (function_exists('ap_schema_has_table')) {
                $names = [];
                foreach (['bsky_starter_pack_cache', 'bsky_starter_pack_sync_state'] as $starterTable) {
                    if (ap_schema_has_table($db, $starterTable)) {
                        $names[$starterTable] = true;
                    }
                }
            } else {
            $st = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN ('bsky_starter_pack_cache','bsky_starter_pack_sync_state')");
            $names = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
            }
            return $ready[$key] = isset($names['bsky_starter_pack_cache'], $names['bsky_starter_pack_sync_state']);
        }
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_starter_pack_cache (
 owner_user_id INTEGER NOT NULL, pack_uri TEXT NOT NULL, list_uri TEXT NOT NULL,
 name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL,
 members_json TEXT NOT NULL DEFAULT '[]', updated_at TEXT NOT NULL,
 PRIMARY KEY(owner_user_id, pack_uri)
)
SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_starter_pack_cache_owner ON bsky_starter_pack_cache(owner_user_id, updated_at DESC)');
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_starter_pack_sync_state (
 owner_user_id INTEGER PRIMARY KEY, synced_at TEXT, updated_at TEXT NOT NULL
)
SQL);
        return $ready[$key] = true;
    } catch (Throwable $e) {
        error_log('[ap-bsky] starter pack cache schema unavailable');
        return $ready[$key] = false;
    }
}

/** Refresh owned starter packs and their linked curated-list members in a worker. */
function ap_bsky_starter_packs_refresh_worker(int $ownerUserId): array
{
    if ($ownerUserId < 1 || !ap_bsky_starter_pack_cache_ready()) return ['ok' => false, 'error' => 'Starter pack cache is unavailable'];
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) return ['ok' => false, 'error' => 'Bluesky not connected'];
    $repo = (string) ($session['did'] ?? '');
    $cursor = null; $records = []; $complete = false;
    for ($page = 0; $page < 10; $page++) {
        $q = ['repo' => $repo, 'collection' => 'app.bsky.graph.starterpack', 'limit' => 100];
        if ($cursor !== null) $q['cursor'] = $cursor;
        $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.listRecords', 'GET', $q);
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not fetch starter packs')];
        foreach ((array) ($res['json']['records'] ?? []) as $row) {
            $value = is_array($row['value'] ?? null) ? $row['value'] : [];
            $uri = (string) ($row['uri'] ?? ''); $list = (string) ($value['list'] ?? '');
            if (str_starts_with($uri, 'at://') && str_starts_with($list, 'at://')) $records[$uri] = ['uri'=>$uri,'list'=>$list,'value'=>$value];
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) ? $res['json']['cursor'] : null;
        if ($cursor === null) { $complete = true; break; }
    }
    if (!$complete) return ['ok' => false, 'error' => 'Starter pack listing was incomplete'];
    $db = ap_db(); $now = gmdate('c');
    try {
        $up = $db->prepare('INSERT INTO bsky_starter_pack_cache (owner_user_id,pack_uri,list_uri,name,description,created_at,members_json,updated_at) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(owner_user_id,pack_uri) DO UPDATE SET list_uri=excluded.list_uri,name=excluded.name,description=excluded.description,created_at=excluded.created_at,members_json=excluded.members_json,updated_at=excluded.updated_at');
        foreach ($records as $uri => $pack) {
            $members = ap_bsky_get_graph_list($ownerUserId, $pack['list'], 500);
            if (empty($members['ok']) || empty($members['complete'])) continue;
            $items = [];
            foreach ((array) ($members['items'] ?? []) as $entry) {
                $subject = is_array($entry['subject'] ?? null) ? $entry['subject'] : [];
                $did = (string) ($subject['did'] ?? '');
                if (!str_starts_with($did, 'did:')) continue;
                $items[] = ['did'=>$did,'uri'=>(string)($entry['uri'] ?? ''),'handle'=>(string)($subject['handle'] ?? ''),'displayName'=>(string)($subject['displayName'] ?? ''),'avatar'=>(string)($subject['avatar'] ?? '')];
            }
            $v = $pack['value'];
            $up->execute([$ownerUserId,$uri,$pack['list'],mb_substr((string)($v['name'] ?? 'Starter Pack'),0,64),mb_substr((string)($v['description'] ?? ''),0,300), (string)($v['createdAt'] ?? $now), json_encode($items,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$now]);
        }
        $del = $db->prepare('DELETE FROM bsky_starter_pack_cache WHERE owner_user_id=? AND pack_uri=?');
        $st = $db->prepare('SELECT pack_uri FROM bsky_starter_pack_cache WHERE owner_user_id=?'); $st->execute([$ownerUserId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uri) if (!isset($records[(string)$uri])) $del->execute([$ownerUserId,(string)$uri]);
        $db->prepare('INSERT INTO bsky_starter_pack_sync_state(owner_user_id,synced_at,updated_at) VALUES(?,?,?) ON CONFLICT(owner_user_id) DO UPDATE SET synced_at=excluded.synced_at,updated_at=excluded.updated_at')->execute([$ownerUserId,$now,$now]);
        return ['ok'=>true,'synced'=>count($records)];
    } catch (Throwable $e) { error_log('[ap-bsky] starter pack cache write failed'); return ['ok'=>false,'error'=>'Could not store starter packs']; }
}

function ap_bsky_starter_packs_cached(int $ownerUserId): array
{
    if (!ap_bsky_starter_pack_cache_ready()) return [];
    try {
        $state=ap_db()->prepare('SELECT synced_at FROM bsky_starter_pack_sync_state WHERE owner_user_id=?'); $state->execute([$ownerUserId]);
        $syncedAt=strtotime((string)($state->fetchColumn() ?: '')) ?: 0;
        if ($syncedAt < time()-300) ap_bsky_starter_packs_enqueue($ownerUserId);
        $st=ap_db()->prepare('SELECT pack_uri,list_uri,name,description,created_at,members_json,updated_at FROM bsky_starter_pack_cache WHERE owner_user_id=? ORDER BY LOWER(name)'); $st->execute([$ownerUserId]);
        return array_map(static function(array $r): array { $r['members']=json_decode((string)$r['members_json'],true) ?: []; unset($r['members_json']); return $r; }, $st->fetchAll() ?: []);
    } catch (Throwable $e) { return []; }
}

function ap_bsky_starter_packs_enqueue(int $ownerUserId, bool $force = false): bool
{
    return ap_bsky_background_sync_enqueue($ownerUserId, 'starter_packs', $force);
}

function ap_bsky_starter_pack_create(int $ownerUserId, string $name, string $description = ''): array
{
    $name=trim($name); if ($name==='' || mb_strlen($name)>50) return ['ok'=>false,'error'=>'Name must be 1–50 characters'];
    $list=ap_bsky_create_graph_list($ownerUserId,$name,'curation'); if (empty($list['ok'])) return $list;
    $session=ap_bsky_session_row($ownerUserId); $did=(string)($session['did']??'');
    $made=ap_bsky_account_xrpc($ownerUserId,'com.atproto.repo.createRecord','POST',null,['repo'=>$did,'collection'=>'app.bsky.graph.starterpack','record'=>['$type'=>'app.bsky.graph.starterpack','name'=>$name,'description'=>mb_substr(trim($description),0,300),'list'=>(string)$list['uri'],'createdAt'=>gmdate('c')]]);
    if (empty($made['ok'])) { ap_bsky_delete_record_uri($ownerUserId,(string)$list['uri']); return ['ok'=>false,'error'=>(string)($made['error']??'Could not create Starter Pack')]; }
    ap_bsky_starter_packs_enqueue($ownerUserId,true); return ['ok'=>true,'uri'=>(string)($made['json']['uri']??''),'list_uri'=>(string)$list['uri']];
}

function ap_bsky_starter_pack_add_member(int $ownerUserId, string $packUri, string $ref): array
{
    $pack=null; foreach(ap_bsky_starter_packs_cached($ownerUserId) as $p) if (($p['pack_uri']??'')===$packUri) {$pack=$p;break;}
    if (!$pack) return ['ok'=>false,'error'=>'Starter Pack not found in your account'];
    $ref=trim($ref);
    $isBskyInput=str_starts_with($ref,'did:') || preg_match('~^https://bsky\.app/profile/[^/?#]+$~i',$ref)
        || preg_match('/^@?[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/i',$ref);
    if (!$isBskyInput) return ['ok'=>false,'error'=>'Starter Packs can only contain Bluesky accounts. Enter a Bluesky handle, DID, or bsky.app profile URL.'];
    $did=ap_bsky_resolve_target_did($ref,$ownerUserId); if (!is_string($did) || !str_starts_with($did,'did:')) return ['ok'=>false,'error'=>'Could not resolve that Bluesky account'];
    $made=ap_bsky_add_graph_list_member($ownerUserId,(string)$pack['list_uri'],$did);
    if (!empty($made['ok'])) ap_bsky_starter_packs_enqueue($ownerUserId,true);
    return $made;
}

function ap_bsky_starter_pack_remove_member(int $ownerUserId, string $packUri, string $did): array
{
    foreach(ap_bsky_starter_packs_cached($ownerUserId) as $p) if (($p['pack_uri']??'')===$packUri) {
        foreach((array)$p['members'] as $m) if (($m['did']??'')===$did && str_starts_with((string)($m['uri']??''),'at://')) {
            $res=ap_bsky_delete_graph_list_member($ownerUserId,(string)$m['uri']); if (!empty($res['ok'])) ap_bsky_starter_packs_enqueue($ownerUserId,true); return $res;
        }
    }
    return ['ok'=>false,'error'=>'Starter Pack member not found'];
}

function ap_bsky_starter_pack_delete(int $ownerUserId, string $packUri): array
{
    foreach(ap_bsky_starter_packs_cached($ownerUserId) as $p) if (($p['pack_uri']??'')===$packUri) {
        foreach((array)$p['members'] as $m) if (str_starts_with((string)($m['uri']??''),'at://')) ap_bsky_delete_graph_list_member($ownerUserId,(string)$m['uri']);
        $pack=ap_bsky_delete_record_uri($ownerUserId,$packUri); if (empty($pack['ok'])) return $pack;
        $list=ap_bsky_delete_record_uri($ownerUserId,(string)$p['list_uri']);
        try { ap_db()->prepare('DELETE FROM bsky_starter_pack_cache WHERE owner_user_id=? AND pack_uri=?')->execute([$ownerUserId,$packUri]); } catch(Throwable $e) {}
        return !empty($list['ok']) ? ['ok'=>true] : ['ok'=>true,'warning'=>'Starter Pack removed; its Bluesky list could not be deleted'];
    }
    return ['ok'=>false,'error'=>'Starter Pack not found in your account'];
}

// ---------------------------------------------------------------------------
// Moderation sync: VAAK mute/block ↔ Bluesky + subscribed blocklists hide set
// ---------------------------------------------------------------------------

function ap_bsky_graph_sync_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $driver = function_exists('ap_db_driver') ? ap_db_driver() : 'sqlite';
        if ($driver === 'pgsql') {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_graph_sync (
    owner_user_id BIGINT NOT NULL,
    kind TEXT NOT NULL,
    target_did TEXT NOT NULL,
    bsky_uri TEXT,
    source TEXT NOT NULL DEFAULT 'vaak',
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, kind, target_did)
)
SQL);
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_hide_dids (
    owner_user_id BIGINT NOT NULL,
    did TEXT NOT NULL,
    reason TEXT NOT NULL,
    list_uri TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, did, reason, list_uri)
)
SQL);
        } else {
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_graph_sync (
    owner_user_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    target_did TEXT NOT NULL,
    bsky_uri TEXT,
    source TEXT NOT NULL DEFAULT 'vaak',
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, kind, target_did)
)
SQL);
            ap_db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_hide_dids (
    owner_user_id INTEGER NOT NULL,
    did TEXT NOT NULL,
    reason TEXT NOT NULL,
    list_uri TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, did, reason, list_uri)
)
SQL);
        }
    } catch (Throwable $e) {
        // ops may provision
    }
}

/** Resolve a Bluesky DID from an actor URL, handle, or DID string. */
function ap_bsky_resolve_target_did(string $actorOrHandle, int $ownerUserId = 0): ?string
{
    $raw = trim($actorOrHandle);
    if ($raw === '') {
        return null;
    }
    if (str_starts_with($raw, 'did:')) {
        return $raw;
    }
    if (str_starts_with($raw, 'at://did:')) {
        if (preg_match('~^at://(did:[^/]+)~', $raw, $m)) {
            return $m[1];
        }
    }
    // https://bsky.app/profile/{did|handle}
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $raw, $m)) {
        $part = rawurldecode($m[1]);
        if (str_starts_with($part, 'did:')) {
            return $part;
        }
        return ap_bsky_resolve_handle_did($part, $ownerUserId);
    }
    // Bridgy: …/ap/did:plc:…
    if (preg_match('~/(?:ap/)?(did:plc:[a-z0-9]+)~i', $raw, $m)) {
        return $m[1];
    }
    // Bare handle
    if (preg_match('/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$/i', $raw) || str_contains($raw, '.bsky.')) {
        return ap_bsky_resolve_handle_did(ltrim($raw, '@'), $ownerUserId);
    }
    // alsoKnownAs on remote_actors / cached profile — best effort via path username
    return null;
}

function ap_bsky_resolve_handle_did(string $handle, int $ownerUserId = 0): ?string
{
    $handle = ltrim(trim($handle), '@');
    if ($handle === '') {
        return null;
    }
    // VAAK's own connected accounts: no network at all.
    try {
        $st = ap_db()->prepare('SELECT did FROM bsky_sessions WHERE lower(handle) = lower(?) LIMIT 1');
        $st->execute([$handle]);
        $own = trim((string) ($st->fetchColumn() ?: ''));
        if (str_starts_with($own, 'did:')) {
            return $own;
        }
    } catch (Throwable $e) {
        // fall through to the network
    }
    $tok = null;
    $pds = AP_BSKY_PUBLIC_API;
    if ($ownerUserId > 0) {
        $row = ap_bsky_session_row($ownerUserId);
        if (is_array($row)) {
            $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_PUBLIC_API), '/');
            $tok = ap_bsky_access_token($ownerUserId, false);
            if (empty($tok['ok'])) {
                $tok = ap_bsky_access_token($ownerUserId, true);
            }
        }
    }
    $bearer = (!empty($tok['ok'])) ? (string) $tok['access'] : null;
    // "Unable to resolve handle" means a server looked and found nothing;
    // anything else (timeout, 5xx, a takedown error) is not an answer.
    $answered = false;
    foreach (array_unique([$pds, AP_BSKY_PUBLIC_API]) as $host) {
        // The account's token goes to its own PDS only.
        $hostBearer = ($host === $pds && $host !== AP_BSKY_PUBLIC_API) ? $bearer : null;
        $r = ap_bsky_xrpc($host, 'com.atproto.identity.resolveHandle', 'GET', ['handle' => $handle], null, $hostBearer, 8);
        if (!empty($r['ok']) && !empty($r['json']['did']) && is_string($r['json']['did'])) {
            return (string) $r['json']['did'];
        }
        $answered = $answered || ((int) ($r['status'] ?? 0) === 400
            && stripos((string) ($r['error'] ?? ''), 'unable to resolve handle') !== false);
        // Fallback: getProfile
        $r = ap_bsky_xrpc($host, 'app.bsky.actor.getProfile', 'GET', ['actor' => $handle], null, $hostBearer, 8);
        if (!empty($r['ok']) && !empty($r['json']['did']) && is_string($r['json']['did'])) {
            return (string) $r['json']['did'];
        }
    }
    if ($answered) {
        return null;
    }
    // AppView and PDS unreachable: resolve the handle the way the protocol
    // defines it (DNS TXT / .well-known), checked against the DID document.
    return ap_bsky_resolve_handle_direct($handle);
}

function ap_bsky_graph_sync_upsert(
    int $ownerUserId,
    string $kind,
    string $did,
    ?string $bskyUri = null,
    string $source = 'vaak'
): void {
    ap_bsky_graph_sync_migrate();
    try {
        // The follow sync re-upserts every follow on each run. Only a new
        // edge (or a new follow record URI) changes the follow set, so only
        // that clears the following caches. Clearing on every re-upsert bumped
        // the suggestions epoch each run, which kept Who to follow and Home
        // suggestions rebuilding (4-5 s) on nearly every load.
        $changed = true;
        if ($kind === 'follow') {
            $prev = ap_db()->prepare(
                'SELECT bsky_uri FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = ? AND target_did = ? LIMIT 1'
            );
            $prev->execute([$ownerUserId, $kind, $did]);
            $prevRow = $prev->fetch(PDO::FETCH_NUM);
            if (is_array($prevRow)) {
                $changed = $bskyUri !== null && $bskyUri !== (string) ($prevRow[0] ?? '');
            }
        }
        $st = ap_db()->prepare(
            'INSERT INTO bsky_graph_sync (owner_user_id, kind, target_did, bsky_uri, source, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (owner_user_id, kind, target_did) DO UPDATE SET
               bsky_uri = COALESCE(excluded.bsky_uri, bsky_graph_sync.bsky_uri),
               source = excluded.source,
               updated_at = excluded.updated_at'
        );
        $st->execute([$ownerUserId, $kind, $did, $bskyUri, $source, gmdate('c')]);
        if ($kind === 'follow' && $changed) {
            if (function_exists('ap_following_id_set_invalidate_owner')) {
                ap_following_id_set_invalidate_owner($ownerUserId);
            } elseif (function_exists('ap_redis_delete')) {
                ap_redis_delete('vaak:bsky:followed-handles:' . $ownerUserId);
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] graph_sync_upsert: ' . $e->getMessage());
    }
}

function ap_bsky_graph_sync_get(int $ownerUserId, string $kind, string $did): ?array
{
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare(
            'SELECT * FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = ? AND target_did = ? LIMIT 1'
        );
        $st->execute([$ownerUserId, $kind, $did]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Whether this VAAK owner follows a Bluesky identity (DID, handle, or bsky.app URL).
 * Uses durable bsky_graph_sync; resolves handles via profile cache then identity API.
 */
function ap_bsky_owner_follows_ref(int $ownerUserId, string $ref): bool
{
    if ($ownerUserId < 1) {
        return false;
    }
    $ref = trim($ref);
    if ($ref === '') {
        return false;
    }
    $did = null;
    $handle = null;
    if (str_starts_with($ref, 'did:')) {
        $did = $ref;
    } elseif (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $ref, $m)) {
        $part = rawurldecode($m[1]);
        if (str_starts_with($part, 'did:')) {
            $did = $part;
        } else {
            $handle = strtolower(ltrim($part, '@'));
        }
    } elseif (str_starts_with($ref, 'at://did:')) {
        if (preg_match('#^at://(did:[^/]+)#', $ref, $m)) {
            $did = $m[1];
        }
    } elseif (str_contains($ref, '.') && !str_contains($ref, '@') && !str_starts_with($ref, 'https://')) {
        $handle = strtolower(ltrim($ref, '@'));
    }
    if (is_string($did) && str_starts_with($did, 'did:')
        && is_array(ap_bsky_graph_sync_get($ownerUserId, 'follow', $did))) {
        return true;
    }
    if ($handle !== null && $handle !== '') {
        // Short-TTL map of followed handles → DIDs (avoids scanning the full
        // graph + profile cache on every search/profile Follow button).
        $mapKey = 'vaak:bsky:followed-handles:' . $ownerUserId;
        $handleMap = null;
        if (function_exists('ap_redis_json_get')) {
            $cachedMap = ap_redis_json_get($mapKey);
            if (is_array($cachedMap)) {
                $handleMap = $cachedMap;
            }
        }
        if (!is_array($handleMap)) {
            $handleMap = [];
            foreach (ap_bsky_graph_sync_list($ownerUserId, 'follow') as $row) {
                $tdid = trim((string) ($row['target_did'] ?? ''));
                if (!str_starts_with($tdid, 'did:')) {
                    continue;
                }
                if (function_exists('ap_bsky_actor_profile_cache_get')) {
                    $cached = ap_bsky_actor_profile_cache_get($tdid, $ownerUserId);
                    $h = strtolower(trim((string) (($cached['profile']['handle'] ?? '') ?: '')));
                    if ($h !== '' && !str_starts_with($h, 'did:')) {
                        $handleMap[$h] = $tdid;
                    }
                }
            }
            if (function_exists('ap_redis_json_set')) {
                ap_redis_json_set($mapKey, $handleMap, 90);
            }
        }
        if (isset($handleMap[$handle]) && is_string($handleMap[$handle])) {
            return true;
        }
        // Last resort: resolve handle → DID (may hit identity.resolveHandle).
        if (function_exists('ap_bsky_resolve_handle_did')) {
            $resolved = ap_bsky_resolve_handle_did($handle, $ownerUserId);
            if (is_string($resolved) && str_starts_with($resolved, 'did:')
                && is_array(ap_bsky_graph_sync_get($ownerUserId, 'follow', $resolved))) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Rebuild the cache-only handle → DID map used by relationship checks.
 * This intentionally reads only durable graph/profile caches; it never calls
 * the Bluesky network from a maintenance run.
 */
function ap_bsky_followed_handle_map_warm(int $ownerUserId): int
{
    if ($ownerUserId < 1 || !function_exists('ap_bsky_graph_sync_list')) {
        return 0;
    }
    $map = [];
    foreach (ap_bsky_graph_sync_list($ownerUserId, 'follow') as $row) {
        $did = trim((string) ($row['target_did'] ?? ''));
        if (!str_starts_with($did, 'did:') || !function_exists('ap_bsky_actor_profile_cache_get')) {
            continue;
        }
        $cached = ap_bsky_actor_profile_cache_get($did, $ownerUserId);
        $handle = strtolower(trim((string) (($cached['profile']['handle'] ?? '') ?: '')));
        if ($handle !== '' && !str_starts_with($handle, 'did:')) {
            $map[$handle] = $did;
        }
    }
    if (function_exists('ap_redis_json_set')) {
        ap_redis_json_set('vaak:bsky:followed-handles:' . $ownerUserId, $map, 300);
    }
    return count($map);
}

function ap_bsky_graph_sync_delete(int $ownerUserId, string $kind, string $did): void
{
    try {
        ap_db()->prepare(
            'DELETE FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = ? AND target_did = ?'
        )->execute([$ownerUserId, $kind, $did]);
        if ($kind === 'follow') {
            if (function_exists('ap_following_id_set_invalidate_owner')) {
                ap_following_id_set_invalidate_owner($ownerUserId);
            } elseif (function_exists('ap_redis_delete')) {
                ap_redis_delete('vaak:bsky:followed-handles:' . $ownerUserId);
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
}

/** True if a follow/profile target is a Bluesky identity (not ActivityPub). */
function ap_bsky_is_profile_ref(string $ref): bool
{
    $ref = trim($ref);
    if ($ref === '') {
        return false;
    }
    if (str_starts_with($ref, 'did:')) {
        return true;
    }
    if (str_starts_with($ref, 'https://bsky.app/profile/')) {
        return true;
    }
    // Bridgy Fed exposes Bluesky identities as ActivityPub actors at
    // https://bsky.brid.gy/ap/{did}; hover cards and profile hydration should
    // use the same cached Bluesky profile as native bsky.app references.
    if (preg_match('#^https://bsky\.brid\.gy/ap/did:[a-z0-9:]+$#i', rtrim($ref, '/'))) {
        return true;
    }
    if (str_starts_with($ref, 'at://did:')) {
        return true;
    }
    return false;
}

/**
 * Fetch a Bluesky profile (app.bsky.actor.getProfile).
 *
 * @return array{ok:bool,error?:string,profile?:array<string,mixed>}
 */
function ap_bsky_get_profile(int $ownerUserId, string $actor): array
{
    $actor = trim($actor);
    if ($actor === '') {
        return ['ok' => false, 'error' => 'Missing actor'];
    }
    if (str_starts_with($actor, 'https://bsky.app/profile/')) {
        if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $actor, $m)) {
            $actor = rawurldecode($m[1]);
        }
    }
    if (str_starts_with($actor, 'at://did:')) {
        if (preg_match('~^at://(did:[^/]+)~', $actor, $m)) {
            $actor = $m[1];
        }
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $hosts = ap_bsky_feed_hosts(rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/'));
    $lastErr = 'getProfile failed';
    foreach ($hosts as $host) {
        $r = ap_bsky_xrpc($host, 'app.bsky.actor.getProfile', 'GET', ['actor' => $actor], null, (string) $tok['access'], 12);
        if (($r['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $r = ap_bsky_xrpc($host, 'app.bsky.actor.getProfile', 'GET', ['actor' => $actor], null, (string) $tok['access'], 12);
        }
        if (!empty($r['ok']) && is_array($r['json'] ?? null)) {
            return ['ok' => true, 'profile' => $r['json']];
        }
        $lastErr = (string) ($r['error'] ?? $lastErr);
    }
    return ['ok' => false, 'error' => $lastErr];
}

/** Persistent, owner-independent public profile cache plus owner-specific viewer state. */
function ap_bsky_actor_refresh_migrate(?PDO $db = null): bool
{
    static $readyByConnection = [];
    $db ??= ap_db();
    $key = spl_object_id($db);
    if (isset($readyByConnection[$key])) return $readyByConnection[$key];
    try {
        if (function_exists('ap_db_driver') && ap_db_driver($db) === 'pgsql') {
            if (function_exists('ap_schema_has_table')) {
                $names = [];
                foreach (['bsky_actor_profiles', 'bsky_actor_viewers', 'bsky_actor_refresh_queue'] as $actorTable) {
                    if (ap_schema_has_table($db, $actorTable)) {
                        $names[$actorTable] = true;
                    }
                }
            } else {
            $st = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name IN ('bsky_actor_profiles', 'bsky_actor_viewers', 'bsky_actor_refresh_queue')");
            $names = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
            }
            $ready = isset($names['bsky_actor_profiles'], $names['bsky_actor_viewers'], $names['bsky_actor_refresh_queue']);
            if (!$ready) error_log('[ap-bsky] actor refresh tables require owner provisioning; runtime role did not attempt DDL');
            return $readyByConnection[$key] = $ready;
        }
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_actor_profiles (
    actor_ref TEXT PRIMARY KEY,
    did TEXT,
    profile_json TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL);
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_actor_viewers (
    owner_user_id INTEGER NOT NULL,
    actor_ref TEXT NOT NULL,
    following_uri TEXT,
    followed_by INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, actor_ref)
)
SQL);
        $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS bsky_actor_refresh_queue (
    owner_user_id INTEGER NOT NULL,
    actor_ref TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    queued_at TEXT NOT NULL,
    next_attempt_at TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    locked_at TEXT,
    last_error TEXT,
    PRIMARY KEY (owner_user_id, actor_ref)
)
SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS idx_bsky_actor_refresh_ready ON bsky_actor_refresh_queue (status, next_attempt_at, queued_at)');
        return $readyByConnection[$key] = true;
    } catch (Throwable $e) {
        error_log('[ap-bsky] actor refresh schema: ' . $e->getMessage());
        return $readyByConnection[$key] = false;
    }
}

/**
 * Owner scope for the Bluesky profile Redis cache.
 * Owner 0 is the shared public generation; it is not bumped by a signed-in sync.
 */
function ap_bsky_profile_cache_scope(int $ownerUserId): string
{
    return $ownerUserId > 0 ? (string) $ownerUserId : 'public';
}

/** Redis INCR key. Readers put this generation in the cache key so a bump drops every entry without SCAN. */
function ap_bsky_profile_cache_version_key(int $ownerUserId): string
{
    return 'vaak:profile:v1:bsky:' . ap_bsky_profile_cache_scope($ownerUserId) . ':ver';
}

/**
 * Request-scoped memo of one generation. A bare static would outlive the
 * request on a reused PHP worker and keep serving the generation from the
 * previous follow sync. REQUEST_TIME_FLOAT changes on each request. An empty
 * mark is not memoized.
 */
function ap_bsky_profile_cache_version_memo(string $scope, ?string $set = null, bool $unset = false): ?string
{
    $mark = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (string) $_SERVER['REQUEST_TIME_FLOAT'] : '';
    if ($mark === '') {
        return $unset ? null : $set;
    }
    if (($GLOBALS['ap_bsky_profile_cache_ver_mark'] ?? null) !== $mark) {
        $GLOBALS['ap_bsky_profile_cache_ver'] = [];
        $GLOBALS['ap_bsky_profile_cache_ver_mark'] = $mark;
    }
    if ($unset) {
        unset($GLOBALS['ap_bsky_profile_cache_ver'][$scope]);
        return null;
    }
    if ($set !== null) {
        $GLOBALS['ap_bsky_profile_cache_ver'][$scope] = $set;
        return $set;
    }
    $stored = $GLOBALS['ap_bsky_profile_cache_ver'][$scope] ?? null;
    return is_string($stored) ? $stored : null;
}

/** Current generation, or "0" when Redis has no key yet. Missing Redis is a miss, not a shared stale view. */
function ap_bsky_profile_cache_version(int $ownerUserId): string
{
    $scope = ap_bsky_profile_cache_scope($ownerUserId);
    $cached = ap_bsky_profile_cache_version_memo($scope);
    if ($cached !== null) {
        return $cached;
    }
    $ver = '0';
    if (function_exists('ap_redis_client')) {
        $redis = ap_redis_client('cache');
        if ($redis) {
            try {
                $raw = $redis->get(ap_bsky_profile_cache_version_key($ownerUserId));
                if (is_int($raw) && $raw >= 0) {
                    $ver = (string) $raw;
                } elseif (is_string($raw) && $raw !== '' && ctype_digit($raw)) {
                    $ver = $raw;
                }
            } catch (Throwable $e) {
                error_log('[ap-bsky] profile cache version read failed: ' . $e->getMessage());
            }
        }
    }
    return ap_bsky_profile_cache_version_memo($scope, $ver) ?? $ver;
}

function ap_bsky_profile_cache_key(int $ownerUserId, string $hash): string
{
    return 'vaak:profile:v1:bsky:' . ap_bsky_profile_cache_scope($ownerUserId)
        . ':' . ap_bsky_profile_cache_version($ownerUserId) . ':' . $hash;
}

/**
 * Drop every cached Bluesky profile for this owner. One INCR; readers miss
 * because the generation is part of the key. Old keys expire on their TTL.
 */
function ap_bsky_profile_cache_invalidate(int $ownerUserId): void
{
    if ($ownerUserId < 1) {
        return;
    }
    $scope = ap_bsky_profile_cache_scope($ownerUserId);
    ap_bsky_profile_cache_version_memo($scope, null, true);
    if (!function_exists('ap_redis_client')) {
        return;
    }
    $redis = ap_redis_client('cache');
    if (!$redis) {
        return;
    }
    try {
        $next = $redis->incr(ap_bsky_profile_cache_version_key($ownerUserId));
        $redis->expire(ap_bsky_profile_cache_version_key($ownerUserId), 86400 * 30);
        if (is_int($next) || (is_string($next) && ctype_digit($next))) {
            ap_bsky_profile_cache_version_memo($scope, (string) $next);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] profile cache version bump failed: ' . $e->getMessage());
    }
}

/**
 * `column = ANY(CAST(? AS text[]))` on Postgres, `column IN (?,?,?)` on SQLite.
 * DID values are bound, not interpolated.
 *
 * @param list<string> $values
 * @return array{0:string,1:list<string>}
 */
function ap_bsky_sql_text_in(PDO $db, array $values): array
{
    $values = array_values($values);
    $driver = function_exists('ap_db_driver') ? ap_db_driver($db) : 'sqlite';
    if ($driver === 'pgsql') {
        return ['= ANY(CAST(? AS text[]))', [ap_bsky_pg_text_array($values)]];
    }
    return ['IN (' . implode(',', array_fill(0, count($values), '?')) . ')', $values];
}

/** @param list<string> $values */
function ap_bsky_pg_text_array(array $values): string
{
    $parts = [];
    foreach ($values as $value) {
        $parts[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value) . '"';
    }
    return '{' . implode(',', $parts) . '}';
}

/** @return array{profile:array<string,mixed>,did:?string,updated_at:string,viewer?:array<string,mixed>}|null */
function ap_bsky_actor_profile_cache_get(string $actorRef, int $ownerUserId = 0, ?PDO $db = null): ?array
{
    $db ??= ap_db();
    if (!ap_bsky_actor_refresh_migrate($db)) return null;
    $actorRef = trim($actorRef);
    if ($actorRef === '') return null;
    $keys = [$actorRef];
    if (preg_match('~^https://bsky\.app/profile/([^/?#]+)~i', $actorRef, $m)) {
        $ident = rawurldecode($m[1]);
        $keys[] = 'https://bsky.app/profile/' . $ident;
        $keys[] = 'https://bsky.app/profile/' . rawurlencode($ident);
        $keys[] = $ident;
        if (str_starts_with($ident, 'did:')) {
            $keys[] = $ident;
        }
    } elseif (str_starts_with($actorRef, 'did:')) {
        $keys[] = 'https://bsky.app/profile/' . $actorRef;
        $keys[] = 'https://bsky.app/profile/' . rawurlencode($actorRef);
    }
    $keys = array_values(array_unique(array_filter($keys)));
    $redisKey = ap_bsky_profile_cache_key($ownerUserId, hash('sha256', implode("\n", $keys)));
    if (function_exists('ap_redis_json_get')) {
        $redisCached = ap_redis_json_get($redisKey);
        if (is_array($redisCached)) return $redisCached;
    }
    try {
        $row = null;
        $st = $db->prepare('SELECT * FROM bsky_actor_profiles WHERE actor_ref = ? LIMIT 1');
        foreach ($keys as $key) {
            $st->execute([$key]);
            $hit = $st->fetch();
            if (is_array($hit)) {
                $row = $hit;
                $actorRef = $key;
                break;
            }
        }
        if (!is_array($row)) {
            $didKey = null;
            foreach ($keys as $key) {
                if (str_starts_with($key, 'did:')) {
                    $didKey = $key;
                    break;
                }
            }
            if ($didKey !== null) {
                $byDid = $db->prepare('SELECT * FROM bsky_actor_profiles WHERE did = ? ORDER BY updated_at DESC LIMIT 1');
                $byDid->execute([$didKey]);
                $hit = $byDid->fetch();
                if (is_array($hit)) {
                    $row = $hit;
                    $actorRef = (string) ($hit['actor_ref'] ?? $didKey);
                }
            }
        }
        if (!is_array($row)) return null;
        $profile = json_decode((string) ($row['profile_json'] ?? ''), true);
        if (!is_array($profile)) return null;
        $out = ['profile' => $profile, 'did' => (string) ($row['did'] ?? ''), 'updated_at' => (string) ($row['updated_at'] ?? '')];
        if ($ownerUserId > 0) {
            $vs = $db->prepare('SELECT following_uri, followed_by FROM bsky_actor_viewers WHERE owner_user_id = ? AND actor_ref = ? LIMIT 1');
            $vs->execute([$ownerUserId, $actorRef]);
            $viewer = $vs->fetch();
            if (is_array($viewer)) {
                $out['viewer'] = [
                    'following' => (string) ($viewer['following_uri'] ?? ''),
                    'followedBy' => !empty($viewer['followed_by']),
                ];
            }
        }
        if (function_exists('ap_redis_json_set')) {
            ap_redis_json_set($redisKey, $out, 300);
        }
        return $out;
    } catch (Throwable $e) {
        return null;
    }
}

function ap_bsky_actor_profile_cache_upsert(string $actorRef, int $ownerUserId, array $profile, ?PDO $db = null): void
{
    $db ??= ap_db();
    if (!ap_bsky_actor_refresh_migrate($db)) return;
    $actorRef = trim($actorRef);
    if ($actorRef === '' || $ownerUserId < 1) return;
    $viewer = is_array($profile['viewer'] ?? null) ? $profile['viewer'] : [];
    $did = trim((string) ($profile['did'] ?? ''));
    unset($profile['viewer']); // relationship state is scoped to the VAAK owner below.
    $json = json_encode($profile, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) return;
    $now = gmdate('c');
    try {
        $st = $db->prepare('INSERT INTO bsky_actor_profiles (actor_ref, did, profile_json, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT (actor_ref) DO UPDATE SET did = excluded.did, profile_json = excluded.profile_json, updated_at = excluded.updated_at');
        $st->execute([$actorRef, $did !== '' ? $did : null, $json, $now]);
        $vs = $db->prepare('INSERT INTO bsky_actor_viewers (owner_user_id, actor_ref, following_uri, followed_by, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET following_uri = excluded.following_uri, followed_by = excluded.followed_by, updated_at = excluded.updated_at');
        $vs->execute([$ownerUserId, $actorRef, is_string($viewer['following'] ?? null) ? $viewer['following'] : null, !empty($viewer['followedBy']) ? 1 : 0, $now]);
        if ($did !== '' && $did !== $actorRef) {
            $st->execute([$did, $did, $json, $now]);
            $vs->execute([$ownerUserId, $did, is_string($viewer['following'] ?? null) ? $viewer['following'] : null, !empty($viewer['followedBy']) ? 1 : 0, $now]);
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] actor profile cache write failed');
        return;
    }
    // After the rows commit, so a reader that misses cannot refill the new generation from the old row.
    ap_bsky_profile_cache_invalidate($ownerUserId);
}

/** Keep cached viewer state aligned with queued Follow/Unfollow completions. */
function ap_bsky_actor_viewer_cache_update(int $ownerUserId, string $did, ?string $followingUri): void
{
    if ($ownerUserId < 1 || !str_starts_with($did, 'did:')) return;
    ap_bsky_actor_viewer_cache_update_many($ownerUserId, [$did => $followingUri], true);
}

/**
 * Apply viewer rows for many DIDs. Aliases are loaded with one
 * `did = ANY(?)` (or IN on SQLite) per chunk, and each chunk commits on its
 * own. The owner profile cache is bumped once after the last chunk when
 * $invalidate is set, not once per DID.
 *
 * @param array<string,?string> $followingByDid
 */
function ap_bsky_actor_viewer_cache_update_many(int $ownerUserId, array $followingByDid, bool $invalidate = true): void
{
    if ($ownerUserId < 1 || $followingByDid === []) return;
    $db = ap_db();
    if (!ap_bsky_actor_refresh_migrate($db)) return;
    $pending = [];
    foreach ($followingByDid as $did => $uri) {
        $did = (string) $did;
        if (!str_starts_with($did, 'did:')) continue;
        $pending[$did] = is_string($uri) ? $uri : null;
    }
    if ($pending === []) return;
    foreach (array_chunk($pending, 200, true) as $chunk) {
        ap_bsky_actor_viewer_cache_apply_chunk($db, $ownerUserId, $chunk);
    }
    if ($invalidate) {
        ap_bsky_profile_cache_invalidate($ownerUserId);
    }
}

/**
 * @param array<string,?string> $followingByDid
 */
function ap_bsky_actor_viewer_cache_apply_chunk(PDO $db, int $ownerUserId, array $followingByDid): void
{
    if ($followingByDid === []) return;
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $dids = array_keys($followingByDid);
        $aliasesByDid = [];
        try {
            [$op, $params] = ap_bsky_sql_text_in($db, $dids);
            $aliases = $db->prepare('SELECT did, actor_ref FROM bsky_actor_profiles WHERE did ' . $op);
            $aliases->execute($params);
            foreach ($aliases->fetchAll() ?: [] as $row) {
                if (!is_array($row)) continue;
                $did = (string) ($row['did'] ?? '');
                $alias = trim((string) ($row['actor_ref'] ?? ''));
                // array_key_exists: a null follow URI is an unfollow, and isset treats null as missing.
                if ($did === '' || $alias === '' || !array_key_exists($did, $followingByDid)) continue;
                if (!isset($aliasesByDid[$did])) $aliasesByDid[$did] = [];
                // Same cap as the old per-DID `LIMIT 20`.
                if (count($aliasesByDid[$did]) >= 20 || in_array($alias, $aliasesByDid[$did], true)) continue;
                $aliasesByDid[$did][] = $alias;
            }
        } catch (Throwable $e) {
            // A failed statement aborts a Postgres transaction. Roll our chunk
            // back and continue with the DID refs only, as the per-DID path did.
            error_log('[ap-bsky] viewer alias lookup failed: ' . $e->getMessage());
            if (!$own) throw $e;
            if ($db->inTransaction()) $db->rollBack();
            $aliasesByDid = [];
            $db->beginTransaction();
        }
        $refsByDid = [];
        $allRefs = [];
        foreach ($followingByDid as $did => $uri) {
            $refs = [$did, 'https://bsky.app/profile/' . rawurlencode($did)];
            foreach ($aliasesByDid[$did] ?? [] as $alias) {
                if (!in_array($alias, $refs, true)) $refs[] = $alias;
            }
            $refsByDid[$did] = $refs;
            foreach ($refs as $ref) $allRefs[$ref] = true;
        }
        $followedBy = [];
        if ($allRefs !== []) {
            [$op, $params] = ap_bsky_sql_text_in($db, array_keys($allRefs));
            $st = $db->prepare('SELECT actor_ref, followed_by FROM bsky_actor_viewers WHERE owner_user_id = ? AND actor_ref ' . $op);
            $st->execute(array_merge([$ownerUserId], $params));
            foreach ($st->fetchAll() ?: [] as $row) {
                if (!is_array($row)) continue;
                $followedBy[(string) ($row['actor_ref'] ?? '')] = $row['followed_by'];
            }
        }
        $now = gmdate('c');
        // Skip the write when the follow URI did not change. The follow sync
        // re-applies every follow each run: this upsert ran ~265M times and
        // the table took 288M row updates by 2026-12-03. Nothing reads
        // updated_at.
        $up = $db->prepare('INSERT INTO bsky_actor_viewers (owner_user_id, actor_ref, following_uri, followed_by, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET following_uri = excluded.following_uri, updated_at = excluded.updated_at WHERE bsky_actor_viewers.following_uri IS DISTINCT FROM excluded.following_uri');
        foreach ($refsByDid as $did => $refs) {
            $followingUri = $followingByDid[$did];
            foreach ($refs as $ref) {
                $followsYou = array_key_exists($ref, $followedBy) ? $followedBy[$ref] : false;
                $up->execute([$ownerUserId, $ref, $followingUri, $followsYou === false ? 0 : (int) $followsYou, $now]);
            }
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        if (!$own) throw $e;
        // This chunk rolls back. Later chunks still run; the sync retries the rest.
        error_log('[ap-bsky] viewer cache chunk failed: ' . $e->getMessage());
    }
}

function ap_bsky_follow_sync_enqueue(int $ownerUserId, ?PDO $db = null, bool $force = false): void
{
    $db ??= ap_db();
    if ($ownerUserId < 1 || ap_bsky_session_row($ownerUserId) === null || !ap_bsky_actor_refresh_migrate($db)) {
        return;
    }
    $actorRef = '__vaak_sync__:follows';
    $now = gmdate('c');
    try {
        $st = $db->prepare('SELECT status, queued_at FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ? LIMIT 1');
        $st->execute([$ownerUserId, $actorRef]);
        $existing = $st->fetch();
        if (is_array($existing)) {
            $status = (string) ($existing['status'] ?? '');
            $queuedAt = strtotime((string) ($existing['queued_at'] ?? '')) ?: 0;
            if (in_array($status, ['pending', 'processing'], true)) {
                return;
            }
            // Manual refresh from Profile settings bypasses the cooldown.
            if (!$force && $status === 'succeeded' && $queuedAt > time() - 600) {
                return;
            }
        }
        if ($force) {
            $up = $db->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = 'pending', queued_at = excluded.queued_at, next_attempt_at = excluded.next_attempt_at, attempts = 0, locked_at = NULL, last_error = NULL");
        } else {
            $up = $db->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = 'pending', queued_at = excluded.queued_at, next_attempt_at = excluded.next_attempt_at, attempts = 0, locked_at = NULL, last_error = NULL WHERE bsky_actor_refresh_queue.status IN ('succeeded', 'failed')");
        }
        $up->execute([$ownerUserId, $actorRef, $now, $now]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] follow sync enqueue failed');
    }
}

/**
 * Cached-profile DIDs whose viewer rows the follow sync must (re)write, with
 * the follow URI to store (null = not followed). Same result as applying
 * every DID in bsky_actor_profiles, minus DIDs whose rows already match:
 *  - DIDs followed now, or followed at the last sync (unfollows),
 *  - DIDs any viewer row of this owner still marks as followed,
 *  - DIDs with no viewer row yet for the DID or one of its profile refs.
 *
 * @param array<string,?string> $follows DID => follow record URI
 * @param list<string> $previousFollowDids
 * @return array<string,?string>
 */
function ap_bsky_follow_sync_viewer_targets(PDO $db, int $ownerUserId, array $follows, array $previousFollowDids): array
{
    $candidates = [];
    foreach (array_keys($follows) as $did) $candidates[(string) $did] = true;
    foreach ($previousFollowDids as $did) $candidates[(string) $did] = true;
    $stale = $db->prepare("SELECT v.actor_ref, p.did FROM bsky_actor_viewers v LEFT JOIN bsky_actor_profiles p ON p.actor_ref = v.actor_ref WHERE v.owner_user_id = ? AND v.following_uri IS NOT NULL AND v.following_uri <> ''");
    $stale->execute([$ownerUserId]);
    $prefix = 'https://bsky.app/profile/';
    foreach ($stale->fetchAll() ?: [] as $row) {
        if (!is_array($row)) continue;
        $ref = (string) ($row['actor_ref'] ?? '');
        $did = (string) ($row['did'] ?? '');
        if ($did === '' && str_starts_with($ref, 'did:')) $did = $ref;
        if ($did === '' && str_starts_with($ref, $prefix)) $did = rawurldecode(substr($ref, strlen($prefix)));
        if ($did !== '') $candidates[$did] = true;
    }
    $out = [];
    $candidates = array_values(array_filter(array_keys($candidates), static fn (string $d): bool => str_starts_with($d, 'did:')));
    foreach (array_chunk($candidates, 500) as $chunk) {
        [$op, $params] = ap_bsky_sql_text_in($db, $chunk);
        $known = $db->prepare('SELECT DISTINCT did FROM bsky_actor_profiles WHERE did ' . $op);
        $known->execute($params);
        foreach ($known->fetchAll(PDO::FETCH_COLUMN) ?: [] as $did) {
            if (is_string($did) && str_starts_with($did, 'did:')) $out[$did] = $follows[$did] ?? null;
        }
    }
    // LEFT JOINs (not OR'd NOT EXISTS) so Postgres can hash-join both sides.
    $missing = $db->prepare("SELECT DISTINCT p.did FROM bsky_actor_profiles p
        LEFT JOIN bsky_actor_viewers a ON a.owner_user_id = ? AND a.actor_ref = p.did
        LEFT JOIN bsky_actor_viewers b ON b.owner_user_id = ? AND b.actor_ref = p.actor_ref
        WHERE p.did IS NOT NULL AND p.did <> '' AND (a.actor_ref IS NULL OR b.actor_ref IS NULL)");
    $missing->execute([$ownerUserId, $ownerUserId]);
    foreach ($missing->fetchAll(PDO::FETCH_COLUMN) ?: [] as $did) {
        if (is_string($did) && str_starts_with($did, 'did:')) $out[$did] = $follows[$did] ?? null;
    }
    return $out;
}

function ap_bsky_follow_sync_worker(int $ownerUserId): array
{
    $session = ap_bsky_session_row($ownerUserId);
    $repo = trim((string) ($session['did'] ?? ''));
    if ($repo === '' || !str_starts_with($repo, 'did:')) {
        return ['ok' => false, 'error' => 'Connected Bluesky DID unavailable'];
    }

    // Outgoing follows — authoritative repo records (Wafrn syncBskyFollows following half).
    $follows = [];
    $cursor = null;
    for ($page = 0; $page < 25; $page++) {
        $query = ['repo' => $repo, 'collection' => 'app.bsky.graph.follow', 'limit' => 100];
        if (is_string($cursor) && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.listRecords', 'GET', $query);
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Could not read Bluesky follows')];
        }
        foreach ((array) ($res['json']['records'] ?? []) as $record) {
            if (!is_array($record)) {
                continue;
            }
            $value = is_array($record['value'] ?? null) ? $record['value'] : [];
            $did = trim((string) ($value['subject'] ?? ''));
            if (!str_starts_with($did, 'did:')) {
                continue;
            }
            $uri = trim((string) ($record['uri'] ?? ''));
            $follows[$did] = $uri !== '' ? $uri : null;
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) && $res['json']['cursor'] !== ''
            ? $res['json']['cursor'] : null;
        if ($cursor === null) {
            break;
        }
    }
    if ($cursor !== null) {
        return ['ok' => false, 'error' => 'Bluesky follow list exceeds the safe per-run page limit'];
    }

    // Incoming followers — AppView graph (same idea as Wafrn getFollowers pages).
    // Prefer the session token; fall back to the public AppView.
    $followers = [];
    $followersPartial = false;
    $cursor = null;
    $tok = function_exists('ap_bsky_access_token') ? ap_bsky_access_token($ownerUserId, false) : ['ok' => false];
    $bearer = (!empty($tok['ok']) && is_string($tok['access'] ?? null)) ? (string) $tok['access'] : '';
    for ($page = 0; $page < 25; $page++) {
        $query = ['actor' => $repo, 'limit' => 100];
        if (is_string($cursor) && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $res = null;
        if ($bearer !== '') {
            $res = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.graph.getFollowers', 'GET', $query, null, $bearer, 20);
        }
        if (!is_array($res) || empty($res['ok'])) {
            $res = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.graph.getFollowers', 'GET', $query, null, null, 20);
        }
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            // Following half still succeeded — keep going with empty followers
            // rather than failing the whole sync (private/rate-limit edges).
            error_log('[ap-bsky] follower sync partial fail owner=' . $ownerUserId . ' err=' . (string) ($res['error'] ?? 'fail'));
            $followersPartial = true;
            break;
        }
        foreach ((array) ($res['json']['followers'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $did = trim((string) ($row['did'] ?? ''));
            if (str_starts_with($did, 'did:')) {
                $followers[$did] = null;
            }
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) && $res['json']['cursor'] !== ''
            ? $res['json']['cursor'] : null;
        if ($cursor === null) {
            break;
        }
    }

    ap_bsky_graph_sync_migrate();
    $db = ap_db();
    try {
        // Reads stay outside a write transaction. Upserts and deletes commit
        // every 200 rows so a large graph does not hold one transaction open
        // across the AppView count fetch or the viewer pass below. A retry
        // reconciles any chunk that did not finish: upserts are idempotent,
        // and removals run only after that kind's upserts have committed.
        $existing = $db->prepare("SELECT target_did FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = 'follow'");
        $existing->execute([$ownerUserId]);
        $existingDids = array_map('strval', $existing->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $existingF = $db->prepare("SELECT target_did FROM bsky_graph_sync WHERE owner_user_id = ? AND kind = 'follower'");
        $existingF->execute([$ownerUserId]);
        $existingFollowerDids = array_map('strval', $existingF->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $writeChunk = static function (PDO $db, array $steps): void {
            if ($steps === []) return;
            $db->beginTransaction();
            $pending = 0;
            try {
                foreach ($steps as $step) {
                    $step();
                    $pending++;
                    if ($pending < 200) continue;
                    $db->commit();
                    $db->beginTransaction();
                    $pending = 0;
                }
                if ($db->inTransaction()) $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        };
        $followSteps = [];
        foreach ($follows as $did => $uri) {
            $followSteps[] = static function () use ($ownerUserId, $did, $uri): void {
                ap_bsky_graph_sync_upsert($ownerUserId, 'follow', (string) $did, $uri, 'pull');
            };
        }
        $writeChunk($db, $followSteps);
        $followDrops = [];
        foreach ($existingDids as $did) {
            if (!array_key_exists($did, $follows)) {
                $followDrops[] = static function () use ($ownerUserId, $did): void {
                    ap_bsky_graph_sync_delete($ownerUserId, 'follow', $did);
                };
            }
        }
        $writeChunk($db, $followDrops);

        $followerSteps = [];
        foreach ($followers as $did => $_uri) {
            $followerSteps[] = static function () use ($ownerUserId, $did): void {
                ap_bsky_graph_sync_upsert($ownerUserId, 'follower', (string) $did, null, 'pull');
            };
        }
        $writeChunk($db, $followerSteps);
        // A partial follower list (AppView error mid-paging) must not prune
        // cached followers, or the profile count dips until the next sync.
        $followerDrops = [];
        if (!$followersPartial) {
            foreach ($existingFollowerDids as $did) {
                if (!array_key_exists($did, $followers)) {
                    $followerDrops[] = static function () use ($ownerUserId, $did): void {
                        ap_bsky_graph_sync_delete($ownerUserId, 'follower', $did);
                    };
                }
            }
        }
        $writeChunk($db, $followerDrops);

        $edgeFollowers = $followersPartial
            ? count(array_unique(array_merge($existingFollowerDids, array_map('strval', array_keys($followers)))))
            : count($followers);

        // AppView getProfile totals (can be higher than enumerable getFollowers
        // pages — Bluesky hides some accounts from the list but still counts them).
        $profileFollowers = $edgeFollowers;
        $profileFollowing = count($follows);
        $prevMeta = $followersPartial ? ap_bsky_graph_sync_profile_counts($ownerUserId) : null;
        if (is_array($prevMeta) && !empty($prevMeta['ok'])) {
            $profileFollowers = max($profileFollowers, (int) ($prevMeta['followers'] ?? 0));
        }
        $handleForProfile = is_array($session) ? ltrim((string) ($session['handle'] ?? ''), '@') : '';
        $actorRef = $handleForProfile !== '' ? $handleForProfile : $repo;
        $prof = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.actor.getProfile', 'GET', ['actor' => $actorRef], null, null, 12);
        if (empty($prof['ok']) && $bearer !== '') {
            $prof = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.actor.getProfile', 'GET', ['actor' => $actorRef], null, $bearer, 12);
        }
        if (!empty($prof['ok']) && is_array($prof['json'] ?? null)) {
            $profileFollowers = max(0, (int) ($prof['json']['followersCount'] ?? $profileFollowers));
            $profileFollowing = max(0, (int) ($prof['json']['followsCount'] ?? $profileFollowing));
        }

        // Mark graph ready for HTML profile counts (survives empty graphs).
        ap_bsky_graph_sync_upsert(
            $ownerUserId,
            'meta',
            'graph_sync_v1',
            json_encode([
                'following' => count($follows),
                'followers' => $edgeFollowers,
                'profile_following' => $profileFollowing,
                'profile_followers' => $profileFollowers,
                'synced_at' => gmdate('c'),
            ], JSON_UNESCAPED_SLASHES),
            'pull'
        );

        // Only DIDs whose viewer rows can change: see the helper. Walking every
        // cached profile here cost 4-14 s of CPU per run on 2026-12-03.
        $followingByDid = ap_bsky_follow_sync_viewer_targets($db, $ownerUserId, $follows, $existingDids);
        // Chunks commit on their own. One generation bump covers every DID.
        ap_bsky_actor_viewer_cache_update_many($ownerUserId, $followingByDid, true);

        // Keep the short AppView counts file warm so any leftover readers stay consistent.
        $handle = '';
        if (is_array($session)) {
            $handle = ltrim((string) ($session['handle'] ?? ''), '@');
        }
        if ($handle === '') {
            try {
                $stH = $db->prepare('SELECT actor_key, username FROM ap_users WHERE id = ? LIMIT 1');
                $stH->execute([$ownerUserId]);
                $urow = $stH->fetch();
                if (is_array($urow) && function_exists('ap_profile_bsky_handle')) {
                    $akey = (string) (($urow['actor_key'] ?? '') ?: ($urow['username'] ?? ''));
                    $h = $akey !== '' ? ap_profile_bsky_handle($akey) : null;
                    if (is_string($h) && $h !== '') {
                        $handle = $h;
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
        if ($handle !== '' && function_exists('ap_bsky_public_profile_counts')) {
            // Force-write via allowFetch path would hit AppView; write file directly.
            $cacheDir = sys_get_temp_dir() . '/vaak-bsky-counts';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0700, true);
            }
            $cachePath = $cacheDir . '/' . hash('sha256', strtolower($handle)) . '.json';
            @file_put_contents($cachePath, json_encode([
                'ok' => true,
                'followers' => $profileFollowers,
                'following' => $profileFollowing,
                'posts' => 0,
                'handle' => $handle,
                'source' => 'graph_sync',
            ], JSON_UNESCAPED_SLASHES), LOCK_EX);
        }

        return [
            'ok' => true,
            'count' => count($follows),
            'following' => count($follows),
            'followers' => $edgeFollowers,
            'followers_partial' => $followersPartial,
            'profile_following' => $profileFollowing,
            'profile_followers' => $profileFollowers,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not reconcile Bluesky follow cache'];
    }
}

/**
 * Cold Bluesky profile view: one bounded inline getProfile, plus the first
 * author-feed page when no posts are cached for that author, so the first
 * paint has a bio and posts instead of the "being refreshed" placeholder that
 * only clears after the background queue runs and the viewer reloads twice.
 *
 * The whole fill shares one wall-clock budget (default 4 s) on top of any
 * budget the request already has. A failed or empty attempt is remembered for
 * two minutes per owner and ref, so a dead handle never costs more than one
 * slow load. VAAK_BSKY_PROFILE_COLD_FILL=0 turns it off; the queued refresh
 * then does all the work as before.
 *
 * @return array{profile:array<string,mixed>,did:?string,updated_at:string,viewer?:array<string,mixed>}|null
 */
function ap_bsky_actor_profile_cold_fill(int $ownerUserId, string $actorRef, bool $withFeed, int $budgetSec = 4): ?array
{
    $switch = getenv('VAAK_BSKY_PROFILE_COLD_FILL');
    if ($switch !== false && in_array(strtolower(trim((string) $switch)), ['0', 'off', 'false', 'no'], true)) {
        return null;
    }
    $actorRef = trim($actorRef);
    if ($ownerUserId < 1 || $actorRef === '' || !ap_bsky_is_profile_ref($actorRef)) {
        return null;
    }
    static $tried = [];
    $markKey = 'vaak:bsky:profile-cold-fill:v1:' . $ownerUserId . ':' . hash('sha256', strtolower($actorRef));
    if (isset($tried[$markKey])) {
        return null;
    }
    $tried[$markKey] = true;
    if (function_exists('ap_redis_json_get') && is_array(ap_redis_json_get($markKey))) {
        return null;
    }
    $previousDeadline = $GLOBALS['ap_bsky_budget_deadline'] ?? null;
    $deadline = microtime(true) + max(1, $budgetSec);
    if (is_float($previousDeadline) || is_int($previousDeadline)) {
        $deadline = min($deadline, (float) $previousDeadline);
    }
    $GLOBALS['ap_bsky_budget_deadline'] = $deadline;
    $filled = null;
    try {
        $result = ap_bsky_get_profile($ownerUserId, $actorRef);
        if (!empty($result['ok']) && is_array($result['profile'] ?? null)) {
            ap_bsky_actor_profile_cache_upsert($actorRef, $ownerUserId, $result['profile']);
            $filled = ap_bsky_actor_profile_cache_get($actorRef, $ownerUserId);
            $did = trim((string) ($result['profile']['did'] ?? ''));
            if ($withFeed && str_starts_with($did, 'did:') && !ap_bsky_budget_exceeded()
                && function_exists('ap_bsky_posts_for_author') && ap_bsky_posts_for_author($did, 1) === []) {
                // Indexes the page into bsky_posts; failures leave the queue to retry.
                ap_bsky_get_author_feed($ownerUserId, 25, null, $did);
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] cold profile fill failed: ' . $e->getMessage());
        $filled = null;
    } finally {
        if ($previousDeadline === null) {
            unset($GLOBALS['ap_bsky_budget_deadline']);
        } else {
            $GLOBALS['ap_bsky_budget_deadline'] = $previousDeadline;
        }
    }
    if ($filled === null && function_exists('ap_redis_json_set')) {
        ap_redis_json_set($markKey, ['at' => time()], 120);
    }
    return $filled;
}

/** Coalesced durable enqueue; no network I/O occurs on the web request. */
function ap_bsky_actor_refresh_enqueue(int $ownerUserId, string $actorRef, bool $force = false, ?PDO $db = null): void
{
    $db ??= ap_db();
    if (!ap_bsky_actor_refresh_migrate($db)) return;
    $actorRef = trim($actorRef);
    if ($ownerUserId < 1 || $actorRef === '' || !ap_bsky_is_profile_ref($actorRef)) return;
    $cached = ap_bsky_actor_profile_cache_get($actorRef, $ownerUserId, $db);
    if (!$force && is_array($cached) && isset($cached['viewer'])
        && (strtotime($cached['updated_at']) ?: 0) > time() - 6 * 3600) return;
    $now = gmdate('c');
    try {
        $st = $db->prepare("INSERT INTO bsky_actor_refresh_queue (owner_user_id, actor_ref, status, queued_at, next_attempt_at, attempts) VALUES (?, ?, 'pending', ?, ?, 0) ON CONFLICT (owner_user_id, actor_ref) DO UPDATE SET status = 'pending', queued_at = excluded.queued_at, next_attempt_at = excluded.next_attempt_at, attempts = 0, locked_at = NULL, last_error = NULL WHERE bsky_actor_refresh_queue.status IN ('succeeded', 'failed')");
        $st->execute([$ownerUserId, $actorRef, $now, $now]);
    } catch (Throwable $e) {
        error_log('[ap-bsky] actor refresh enqueue failed');
    }
}

/** @return array{claimed:int,succeeded:int,retried:int,failed:int} */
function ap_bsky_actor_refresh_worker_run(int $limit = 3): array
{
    if (!ap_bsky_actor_refresh_migrate()) return ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0];
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'cpu_ms' => []];
    // CPU (user+sys) per job kind, for the cron log line: this worker used
    // about a quarter of a core on prod (2026-12-03) and the queue alone
    // did not show which jobs cost it.
    $cpuNow = static function (): float {
        $u = getrusage();
        return ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) * 1000.0
            + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1000.0;
    };
    $cpuMark = $cpuNow();
    $db = ap_db();
    $limit = max(1, min(15, $limit));
    $pending = (int) $db->query("SELECT COUNT(*) FROM bsky_actor_refresh_queue WHERE status = 'pending'")->fetchColumn();
    if (function_exists('ap_worker_backpressure_limit')) {
        $limit = ap_worker_backpressure_limit('bsky-refresh', $limit, $pending);
    }
    $now = gmdate('c');
    // Keep HTML-profile repost state canonical even when the user undoes a
    // repost directly in Bluesky rather than through VAAK. The enqueue helper
    // applies a five-minute cooldown and coalesces pending work.
    try {
        foreach ($db->query('SELECT owner_user_id FROM bsky_sessions')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sessionOwner) {
            $uid = (int) $sessionOwner;
            ap_bsky_background_sync_enqueue($uid, 'reposts');
            // Lists deleted or unsubscribed in the Bluesky app must stop
            // applying even when nobody opens Lists or Mod Lists in VAAK.
            ap_bsky_background_sync_enqueue($uid, 'lists', false, 900);
            // Wafrn-style: keep local Bluesky follow/follower graph warm for HTML profiles.
            if (function_exists('ap_bsky_follow_sync_enqueue')) {
                ap_bsky_follow_sync_enqueue($uid, $db);
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] repost reconciliation enqueue failed: ' . $e->getMessage());
    }
    $stale = gmdate('c', time() - 600);
    $staleJobs = $db->prepare("SELECT owner_user_id, actor_ref, attempts FROM bsky_actor_refresh_queue WHERE status = 'processing' AND locked_at < ?");
    $staleJobs->execute([$stale]);
    foreach ($staleJobs->fetchAll() ?: [] as $staleJob) {
        $owner = (int) $staleJob['owner_user_id'];
        $actorRef = (string) $staleJob['actor_ref'];
        $attempt = (int) $staleJob['attempts'] + 1;
        $dead = $attempt >= 8;
        $delay = min(3600, 30 * (2 ** min(7, max(0, $attempt - 1))));
        $db->prepare("UPDATE bsky_actor_refresh_queue SET status = ?, attempts = ?, next_attempt_at = ?, locked_at = NULL, last_error = 'Worker lease expired' WHERE owner_user_id = ? AND actor_ref = ? AND status = 'processing'")
            ->execute([$dead ? 'failed' : 'pending', $attempt, gmdate('c', time() + $delay), $owner, $actorRef]);
    }
    $st = $db->prepare("SELECT owner_user_id, actor_ref FROM bsky_actor_refresh_queue WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY CASE WHEN actor_ref LIKE '__vaak_sync__:%' THEN 0 ELSE 1 END, queued_at LIMIT ?");
    $st->bindValue(1, $now);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    // Hard wall clock so one stuck Bluesky sync cannot burn a CPU core for
    // 15+ minutes and starve interactive VAAK PHP-FPM workers.
    $refreshDeadline = microtime(true) + 45.0;
    $stats['cpu_ms']['setup'] = (int) round($cpuNow() - $cpuMark);
    foreach ($st->fetchAll() ?: [] as $job) {
        if (microtime(true) >= $refreshDeadline) {
            $stats['busy'] = 1;
            break;
        }
        $owner = (int) ($job['owner_user_id'] ?? 0);
        $actorRef = (string) ($job['actor_ref'] ?? '');
        $claim = $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'processing', locked_at = ? WHERE owner_user_id = ? AND actor_ref = ? AND status = 'pending'");
        $claim->execute([gmdate('c'), $owner, $actorRef]);
        if ($claim->rowCount() !== 1) continue;
        $stats['claimed']++;
        $jobKind = str_starts_with($actorRef, '__vaak_')
            ? preg_replace('/[^a-z_:]/', '', implode(':', array_slice(explode(':', $actorRef), 0, 2))) ?: 'vaak'
            : 'actor';
        $jobCpu = $cpuNow();
        try {
            if (str_starts_with($actorRef, '__vaak_profile_counts__:')) {
                $handle = substr($actorRef, strlen('__vaak_profile_counts__:'));
                $result = function_exists('ap_bsky_public_profile_counts')
                    ? ap_bsky_public_profile_counts($handle, 120, true)
                    : ['ok' => false, 'error' => 'Counts helper missing'];
                if (empty($result['ok'])) {
                    throw new RuntimeException((string) ($result['error'] ?? 'Bluesky profile counts refresh failed'));
                }
                $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'succeeded', attempts = 0, locked_at = NULL, last_error = NULL WHERE owner_user_id = ? AND actor_ref = ?")->execute([$owner, $actorRef]);
                $stats['succeeded']++;
                continue;
            }
            if (str_starts_with($actorRef, '__vaak_own_posts__:')) {
                $parsed = ap_bsky_own_posts_backfill_parse($actorRef);
                $did = $parsed['did'];
                $cursor = $parsed['cursor'];
                if ($did === '') {
                    throw new RuntimeException('Invalid Bluesky author for post backfill');
                }
                // Keep migration work deliberately incremental: one small page
                // per queue lease, with a short pause before the continuation.
                $result = ap_bsky_get_author_feed($owner, 25, $cursor);
                if (empty($result['ok'])) {
                    throw new RuntimeException((string) ($result['error'] ?? 'Bluesky author feed backfill failed'));
                }
                $feed = is_array($result['feed'] ?? null) ? $result['feed'] : [];
                // getAuthorFeed indexes the durable cache; this import creates
                // local Your Posts entries only for posts owned by this user.
                ap_bsky_import_own_feed_as_local($owner, $feed);
                $nextCursor = trim((string) ($result['cursor'] ?? ''));
                if ($nextCursor !== '') {
                    ap_bsky_own_posts_backfill_enqueue($owner, $did, $nextCursor, 10);
                }
                $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'succeeded', attempts = 0, locked_at = NULL, last_error = NULL WHERE owner_user_id = ? AND actor_ref = ?")
                    ->execute([$owner, $actorRef]);
                $stats['succeeded']++;
                continue;
            }
            if (str_starts_with($actorRef, '__vaak_sync__:')) {
                $kind = substr($actorRef, strlen('__vaak_sync__:'));
                $result = ['ok' => false, 'error' => 'Unknown collection sync'];
                if ($kind === 'lists') {
                    require_once __DIR__ . '/ap-lists.php';
                    $result = function_exists('ap_lists_sync_bsky')
                        ? ap_lists_sync_bsky($owner, true)
                        : ['ok' => false, 'error' => 'List sync unavailable'];
                } elseif ($kind === 'starter_packs') {
                    $result = ap_bsky_starter_packs_refresh_worker($owner);
                } elseif ($kind === 'favourites' && function_exists('ap_bsky_get_favourites')) {
                    $result = ap_bsky_get_favourites($owner, 200, true);
                } elseif ($kind === 'favourites') {
                    $result = ['ok' => false, 'error' => 'Favourites sync unavailable'];
                } elseif ($kind === 'bookmarks' && function_exists('ap_bsky_get_bookmarks')) {
                    $result = ap_bsky_get_bookmarks($owner, 200, true);
                } elseif ($kind === 'bookmarks') {
                    $result = ['ok' => true, 'skipped' => true];
                } elseif ($kind === 'timeline') {
                    // Refresh only the durable head. Page requests consume the
                    // previous head and never wait on this network call.
                    $result = ap_bsky_get_timeline($owner, 40, null);
                    if (!empty($result['ok']) && is_array($result['feed'] ?? null)) {
                        $feed = ap_bsky_filter_hidden_authors($owner, $result['feed']);
                        ap_bsky_index_feed_items($feed, $owner, 15);
                        ap_bsky_tl_cache_put(
                            ap_bsky_tl_cache_key($owner, 'following', null, false),
                            $feed,
                            isset($result['cursor']) && is_string($result['cursor']) ? $result['cursor'] : null,
                            (string) ($result['source'] ?? 'home')
                        );
                        if (function_exists('ap_bsky_reconcile_deleted_crossposts')) {
                            ap_bsky_reconcile_deleted_crossposts($owner, 12);
                        }
                        if ($feed !== [] && function_exists('ap_bsky_reconcile_timeline_cache_deletes')) {
                            ap_bsky_reconcile_timeline_cache_deletes($owner, $feed);
                        }
                    }
                } elseif ($kind === 'follows') {
                    $result = function_exists('ap_bsky_follow_sync_worker')
                        ? ap_bsky_follow_sync_worker($owner)
                        : ['ok' => true, 'skipped' => true];
                } elseif ($kind === 'reposts') {
                    $result = ap_bsky_reconcile_own_reposts($owner);
                }
                if (empty($result['ok'])) {
                    throw new RuntimeException((string) ($result['error'] ?? ($kind . ' synchronization failed')));
                }
                $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'succeeded', attempts = 0, locked_at = NULL, last_error = NULL WHERE owner_user_id = ? AND actor_ref = ?")->execute([$owner, $actorRef]);
                $stats['succeeded']++;
                continue;
            }
            $result = ap_bsky_get_profile($owner, $actorRef);
            if (empty($result['ok']) || !is_array($result['profile'] ?? null)) {
                throw new RuntimeException((string) ($result['error'] ?? 'Profile fetch failed'));
            }
            ap_bsky_actor_profile_cache_upsert($actorRef, $owner, $result['profile']);
            // Refresh recent posts + tombstone deletes in that window.
            $feedActor = trim((string) ($result['profile']['did'] ?? $actorRef));
            if ($feedActor === '') {
                $feedActor = $actorRef;
            }
            // Bank the profile half so the log tells profile and feed CPU apart.
            $stats['cpu_ms']['actor'] = (int) (($stats['cpu_ms']['actor'] ?? 0) + round($cpuNow() - $jobCpu));
            $jobCpu = $cpuNow();
            $jobKind = 'actor_feed';
            $feedRes = ap_bsky_get_author_feed($owner, 40, null, $feedActor);
            if (empty($feedRes['ok'])) {
                // Profile succeeded; feed refresh is best-effort (private/blocked authors).
                error_log('[ap-bsky] author feed refresh soft-fail owner=' . $owner . ' actor=' . $feedActor . ' err=' . (string) ($feedRes['error'] ?? 'fail'));
            }
            $db->prepare("UPDATE bsky_actor_refresh_queue SET status = 'succeeded', attempts = 0, locked_at = NULL, last_error = NULL WHERE owner_user_id = ? AND actor_ref = ?")->execute([$owner, $actorRef]);
            $stats['succeeded']++;
        } catch (Throwable $e) {
            $cur = $db->prepare('SELECT attempts FROM bsky_actor_refresh_queue WHERE owner_user_id = ? AND actor_ref = ?');
            $cur->execute([$owner, $actorRef]);
            $attempt = (int) $cur->fetchColumn() + 1;
            $failed = $attempt >= 8;
            $delay = min(3600, 30 * (2 ** min(7, max(0, $attempt - 1))));
            $db->prepare('UPDATE bsky_actor_refresh_queue SET status = ?, attempts = ?, next_attempt_at = ?, locked_at = NULL, last_error = ? WHERE owner_user_id = ? AND actor_ref = ?')
                ->execute([$failed ? 'failed' : 'pending', $attempt, gmdate('c', time() + $delay), substr($e->getMessage(), 0, 300), $owner, $actorRef]);
            $stats[$failed ? 'failed' : 'retried']++;
        } finally {
            $stats['cpu_ms'][$jobKind] = (int) (($stats['cpu_ms'][$jobKind] ?? 0) + round($cpuNow() - $jobCpu));
        }
    }
    return $stats;
}

/**
 * Follow a Bluesky DID via app.bsky.graph.follow.
 *
 * @return array{ok:bool,error?:string,skipped?:bool,already?:bool,uri?:string}
 */
function ap_bsky_follow_actor(int $ownerUserId, string $didOrRef, ?string $recordKey = null): array
{
    if (!ap_bsky_tab_enabled() || ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => false, 'error' => 'Connect Bluesky in Profile settings first'];
    }
    $did = ap_bsky_resolve_target_did($didOrRef, $ownerUserId);
    if ($did === null || !str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'Could not resolve Bluesky DID'];
    }
    $existing = ap_bsky_graph_sync_get($ownerUserId, 'follow', $did);
    if (is_array($existing) && !empty($existing['bsky_uri'])) {
        ap_bsky_actor_viewer_cache_update($ownerUserId, $did, (string) $existing['bsky_uri']);
        return ['ok' => true, 'already' => true, 'uri' => (string) $existing['bsky_uri']];
    }
    // Also check live profile viewer state
    $prof = ap_bsky_get_profile($ownerUserId, $did);
    if (!empty($prof['ok']) && is_array($prof['profile']['viewer'] ?? null)) {
        $followUri = (string) ($prof['profile']['viewer']['following'] ?? '');
        if (str_starts_with($followUri, 'at://')) {
            ap_bsky_graph_sync_upsert($ownerUserId, 'follow', $did, $followUri, 'pull');
            ap_bsky_actor_viewer_cache_update($ownerUserId, $did, $followUri);
            return ['ok' => true, 'already' => true, 'uri' => $followUri];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $repoDid = (string) ($row['did'] ?? '');
    if ($repoDid !== '' && $did === $repoDid) {
        return ['ok' => false, 'error' => 'Cannot follow yourself on Bluesky'];
    }
    $body = [
        'repo' => $repoDid,
        'collection' => 'app.bsky.graph.follow',
        'record' => [
            '$type' => 'app.bsky.graph.follow',
            'subject' => $did,
            'createdAt' => gmdate('c'),
        ],
    ];
    if ($recordKey !== null && preg_match('/^[A-Za-z0-9._~:-]{1,240}$/', $recordKey)) {
        $body['rkey'] = $recordKey;
    }
    $endpoint = $recordKey !== null && preg_match('/^[A-Za-z0-9._~:-]{1,240}$/', $recordKey)
        ? 'com.atproto.repo.putRecord' : 'com.atproto.repo.createRecord';
    $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'Bluesky follow failed')];
    }
    $uri = (string) ($put['json']['uri'] ?? '');
    ap_bsky_graph_sync_upsert($ownerUserId, 'follow', $did, $uri !== '' ? $uri : null, 'vaak');
    ap_bsky_actor_viewer_cache_update($ownerUserId, $did, $uri !== '' ? $uri : null);
    ap_bsky_tl_cache_clear_owner($ownerUserId);
    return ['ok' => true, 'uri' => $uri, 'already' => false];
}

/**
 * Unfollow a Bluesky DID (delete app.bsky.graph.follow record).
 *
 * @return array{ok:bool,error?:string,skipped?:bool,already?:bool}
 */
function ap_bsky_unfollow_actor(int $ownerUserId, string $didOrRef): array
{
    if (!ap_bsky_tab_enabled() || ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => false, 'error' => 'Connect Bluesky in Profile settings first'];
    }
    $did = ap_bsky_resolve_target_did($didOrRef, $ownerUserId);
    if ($did === null || !str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'Could not resolve Bluesky DID'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $followUri = '';
    $existing = ap_bsky_graph_sync_get($ownerUserId, 'follow', $did);
    if (is_array($existing)) {
        $followUri = trim((string) ($existing['bsky_uri'] ?? ''));
    }
    if ($followUri === '') {
        $prof = ap_bsky_get_profile($ownerUserId, $did);
        if (!empty($prof['ok']) && is_array($prof['profile']['viewer'] ?? null)) {
            $followUri = trim((string) ($prof['profile']['viewer']['following'] ?? ''));
        }
    }
    if ($followUri === '' || !preg_match('~^at://[^/]+/app\.bsky\.graph\.follow/([^/]+)$~', $followUri, $m)) {
        ap_bsky_graph_sync_delete($ownerUserId, 'follow', $did);
        ap_bsky_actor_viewer_cache_update($ownerUserId, $did, null);
        return ['ok' => true, 'already' => true, 'skipped' => true];
    }
    $rkey = $m[1];
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $body = [
        'repo' => (string) ($row['did'] ?? ''),
        'collection' => 'app.bsky.graph.follow',
        'rkey' => $rkey,
    ];
    $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($del['ok']) && (($del['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    ap_bsky_graph_sync_delete($ownerUserId, 'follow', $did);
    ap_bsky_actor_viewer_cache_update($ownerUserId, $did, null);
    ap_bsky_tl_cache_clear_owner($ownerUserId);
    if (empty($del['ok'])) {
        return ['ok' => false, 'error' => (string) ($del['error'] ?? 'Bluesky unfollow failed')];
    }
    return ['ok' => true];
}

/**
 * Follow record URIs in the owner's own repo, keyed by subject DID
 * (com.atproto.repo.listRecords, the same source as the follow sync).
 *
 * @return array<string,list<string>>|null null when the repo could not be read in full
 */
function ap_bsky_follow_record_uris(int $ownerUserId): ?array
{
    $session = ap_bsky_session_row($ownerUserId);
    $repo = trim((string) ($session['did'] ?? ''));
    if (!str_starts_with($repo, 'did:')) {
        return null;
    }
    $out = [];
    $cursor = null;
    for ($page = 0; $page < 25; $page++) {
        $query = ['repo' => $repo, 'collection' => 'app.bsky.graph.follow', 'limit' => 100];
        if (is_string($cursor) && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $res = ap_bsky_account_xrpc($ownerUserId, 'com.atproto.repo.listRecords', 'GET', $query);
        if (empty($res['ok']) || !is_array($res['json'] ?? null)) {
            return null;
        }
        foreach ((array) ($res['json']['records'] ?? []) as $record) {
            $subject = is_array($record) ? trim((string) ($record['value']['subject'] ?? '')) : '';
            $uri = is_array($record) ? trim((string) ($record['uri'] ?? '')) : '';
            if (str_starts_with($subject, 'did:') && $uri !== '') {
                $out[$subject][] = $uri;
            }
        }
        $cursor = isset($res['json']['cursor']) && is_string($res['json']['cursor']) && $res['json']['cursor'] !== ''
            ? $res['json']['cursor'] : null;
        if ($cursor === null) {
            return $out;
        }
    }
    return null;
}

/**
 * True when a Bluesky moderation list belongs to the owner's own account
 * (at://<owner did>/app.bsky.graph.list/...), not a subscribed list.
 */
function ap_bsky_list_is_own(int $ownerUserId, string $listUri): bool
{
    $session = ap_bsky_session_row($ownerUserId);
    $did = trim((string) ($session['did'] ?? ''));
    return $did !== '' && str_starts_with($listUri, 'at://' . $did . '/');
}

/**
 * Own block lists whose blocks do NOT end the follow: lists meant as temporary
 * blocks (for example lists a sync adds people to and later removes them from).
 * One entry per line in VAAK_BSKY_BLOCK_KEEP_FOLLOW_FILE (default
 * /etc/vaak/bsky-block-keep-follow-lists.txt): an at:// list URI, or a list
 * name (case-insensitive). Lines starting with # are comments. A missing file
 * means every own block list ends the follow, as before. Someone who is also
 * blocked directly or through another own block list is still unfollowed.
 */
function ap_bsky_block_keeps_follow_list(string $listUri, string $listName = ''): bool
{
    static $cache = null;
    if ($cache === null) {
        $cache = ['uris' => [], 'names' => []];
        $path = getenv('VAAK_BSKY_BLOCK_KEEP_FOLLOW_FILE') ?: '/etc/vaak/bsky-block-keep-follow-lists.txt';
        $lines = is_readable($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'at://')) {
                $cache['uris'][$line] = true;
            } else {
                $cache['names'][mb_strtolower($line)] = true;
            }
        }
    }
    if ($listUri !== '' && isset($cache['uris'][$listUri])) {
        return true;
    }
    $listName = mb_strtolower(trim($listName));
    return $listName !== '' && isset($cache['names'][$listName]);
}

/**
 * A block ends the follow. Bluesky keeps the follow record of an account you
 * block (the AppView only hides it), and the follow sync reads the repo, so
 * VAAK kept showing "Following". Delete the owner's follow record(s) for the
 * DID and the cached edge. Records come from the cached edge, or from
 * $repoFollows (ap_bsky_follow_record_uris) when the caller has the map.
 * A failed delete keeps the edge so the state stays visible and retryable.
 *
 * @param array<string,list<string>>|null $repoFollows
 * @return array{ok:bool,deleted:int,error?:string}
 */
function ap_bsky_drop_follow_for_block(int $ownerUserId, string $did, ?array $repoFollows = null): array
{
    if ($ownerUserId < 1 || !str_starts_with($did, 'did:')) {
        return ['ok' => false, 'deleted' => 0, 'error' => 'DID required'];
    }
    $edge = ap_bsky_graph_sync_get($ownerUserId, 'follow', $did);
    $uris = $repoFollows !== null ? ($repoFollows[$did] ?? []) : [];
    $edgeUri = is_array($edge) ? trim((string) ($edge['bsky_uri'] ?? '')) : '';
    if ($edgeUri !== '') {
        $uris[] = $edgeUri;
    }
    $deleted = 0;
    $error = null;
    if ($uris !== [] && ap_bsky_session_row($ownerUserId) !== null) {
        foreach (array_values(array_unique($uris)) as $uri) {
            if (!preg_match('~^at://[^/]+/app\.bsky\.graph\.follow/[^/]+$~', $uri)) {
                continue;
            }
            $res = ap_bsky_delete_record_uri($ownerUserId, $uri);
            if (!empty($res['ok'])) {
                $deleted++;
            } else {
                $error = (string) ($res['error'] ?? 'delete failed');
            }
        }
    }
    if ($error !== null) {
        error_log('[ap-bsky] block unfollow ' . $did . ': ' . $error);
        return ['ok' => false, 'deleted' => $deleted, 'error' => $error];
    }
    if (is_array($edge) || $deleted > 0) {
        ap_bsky_graph_sync_delete($ownerUserId, 'follow', $did);
        ap_bsky_actor_viewer_cache_update($ownerUserId, $did, null);
        ap_bsky_tl_cache_clear_owner($ownerUserId);
    }
    return ['ok' => true, 'deleted' => $deleted];
}

/**
 * @return array{ok:bool,error?:string,skipped?:bool}
 */
function ap_bsky_mute_actor(int $ownerUserId, string $did): array
{
    // Connected sessions write moderation even when the UI tab env flag is unset
    // (CLI/backfill often omit VAAK_FEATURE_BLUESKY_TAB that FPM sets).
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => true, 'skipped' => true];
    }
    if (!str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'DID required'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $hosts = ap_bsky_feed_hosts(rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/'));
    $lastErr = 'muteActor failed';
    foreach ($hosts as $host) {
        $r = ap_bsky_xrpc($host, 'app.bsky.graph.muteActor', 'POST', null, ['actor' => $did], (string) $tok['access'], 10);
        if (($r['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $r = ap_bsky_xrpc($host, 'app.bsky.graph.muteActor', 'POST', null, ['actor' => $did], (string) $tok['access'], 10);
        }
        if (!empty($r['ok'])) {
            ap_bsky_graph_sync_upsert($ownerUserId, 'mute', $did, null, 'vaak');
            ap_bsky_hide_did_add($ownerUserId, $did, 'mute');
            ap_bsky_tl_cache_clear_owner($ownerUserId);
            ap_bsky_hide_notifications_touch($ownerUserId);
            return ['ok' => true];
        }
        $lastErr = (string) ($r['error'] ?? $lastErr);
    }
    return ['ok' => false, 'error' => $lastErr];
}

/**
 * @return array{ok:bool,error?:string,skipped?:bool}
 */
function ap_bsky_unmute_actor(int $ownerUserId, string $did): array
{
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => true, 'skipped' => true];
    }
    if (!str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'DID required'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $hosts = ap_bsky_feed_hosts(rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/'));
    $lastErr = 'unmuteActor failed';
    foreach ($hosts as $host) {
        $r = ap_bsky_xrpc($host, 'app.bsky.graph.unmuteActor', 'POST', null, ['actor' => $did], (string) $tok['access'], 10);
        if (($r['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $r = ap_bsky_xrpc($host, 'app.bsky.graph.unmuteActor', 'POST', null, ['actor' => $did], (string) $tok['access'], 10);
        }
        if (!empty($r['ok'])) {
            ap_bsky_graph_sync_delete($ownerUserId, 'mute', $did);
            ap_bsky_hide_did_remove($ownerUserId, $did, 'mute');
            ap_bsky_tl_cache_clear_owner($ownerUserId);
            ap_bsky_hide_notifications_touch($ownerUserId);
            return ['ok' => true];
        }
        $lastErr = (string) ($r['error'] ?? $lastErr);
    }
    return ['ok' => false, 'error' => $lastErr];
}

/**
 * @return array{ok:bool,error?:string,skipped?:bool,uri?:string}
 */
function ap_bsky_block_actor(int $ownerUserId, string $did): array
{
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => true, 'skipped' => true];
    }
    if (!str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'DID required'];
    }
    $existing = ap_bsky_graph_sync_get($ownerUserId, 'block', $did);
    if (is_array($existing) && !empty($existing['bsky_uri'])) {
        ap_bsky_hide_did_add($ownerUserId, $did, 'block');
        ap_bsky_drop_follow_for_block($ownerUserId, $did);
        ap_bsky_hide_notifications_touch($ownerUserId);
        return ['ok' => true, 'uri' => (string) $existing['bsky_uri'], 'skipped' => true];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $repoDid = (string) ($row['did'] ?? '');
    $body = [
        'repo' => $repoDid,
        'collection' => 'app.bsky.graph.block',
        'record' => [
            '$type' => 'app.bsky.graph.block',
            'subject' => $did,
            'createdAt' => gmdate('c'),
        ],
    ];
    $put = ap_bsky_xrpc($pds, 'com.atproto.repo.createRecord', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'com.atproto.repo.createRecord', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'block failed')];
    }
    $uri = (string) ($put['json']['uri'] ?? '');
    ap_bsky_graph_sync_upsert($ownerUserId, 'block', $did, $uri !== '' ? $uri : null, 'vaak');
    ap_bsky_hide_did_add($ownerUserId, $did, 'block');
    ap_bsky_drop_follow_for_block($ownerUserId, $did);
    ap_bsky_tl_cache_clear_owner($ownerUserId);
    ap_bsky_hide_notifications_touch($ownerUserId);
    return ['ok' => true, 'uri' => $uri];
}

/**
 * @return array{ok:bool,error?:string,skipped?:bool}
 */
function ap_bsky_unblock_actor(int $ownerUserId, string $did): array
{
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => true, 'skipped' => true];
    }
    if (!str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'DID required'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $existing = ap_bsky_graph_sync_get($ownerUserId, 'block', $did);
    $blockUri = is_array($existing) ? trim((string) ($existing['bsky_uri'] ?? '')) : '';
    if ($blockUri === '' || !preg_match('~^at://[^/]+/app\.bsky\.graph\.block/([^/]+)$~', $blockUri, $m)) {
        // No stored rkey — still clear local hide + sync row.
        ap_bsky_graph_sync_delete($ownerUserId, 'block', $did);
        ap_bsky_hide_did_remove($ownerUserId, $did, 'block');
        ap_bsky_hide_notifications_touch($ownerUserId);
        return ['ok' => true, 'skipped' => true];
    }
    $rkey = $m[1];
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $body = [
        'repo' => (string) ($row['did'] ?? ''),
        'collection' => 'app.bsky.graph.block',
        'rkey' => $rkey,
    ];
    $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
    if (empty($del['ok']) && (($del['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, $body, (string) $tok['access'], 12);
        }
    }
    ap_bsky_graph_sync_delete($ownerUserId, 'block', $did);
    ap_bsky_hide_did_remove($ownerUserId, $did, 'block');
    ap_bsky_tl_cache_clear_owner($ownerUserId);
    ap_bsky_hide_notifications_touch($ownerUserId);
    if (empty($del['ok'])) {
        return ['ok' => false, 'error' => (string) ($del['error'] ?? 'unblock failed')];
    }
    return ['ok' => true];
}

/**
 * Best-effort push after VAAK mute/block mutations.
 *
 * @return array{ok:bool,skipped?:bool,error?:string,did?:string,uri?:string}
 */
function ap_bsky_sync_moderation_from_vaak(int $ownerUserId, string $actorUrl, string $op): array
{
    if ($ownerUserId < 1) {
        return ['ok' => true, 'skipped' => true, 'error' => 'no owner'];
    }
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'no bluesky session'];
    }
    try {
        $did = ap_bsky_resolve_target_did($actorUrl, $ownerUserId);
        if ($did === null) {
            error_log('[ap-bsky] sync_moderation ' . $op . ' unresolved: ' . $actorUrl);
            return ['ok' => false, 'error' => 'unresolved did'];
        }
        $res = match ($op) {
            'mute' => ap_bsky_mute_actor($ownerUserId, $did),
            'unmute' => ap_bsky_unmute_actor($ownerUserId, $did),
            'block' => ap_bsky_block_actor($ownerUserId, $did),
            'unblock' => ap_bsky_unblock_actor($ownerUserId, $did),
            default => ['ok' => false, 'error' => 'bad op'],
        };
        if (empty($res['ok']) && empty($res['skipped'])) {
            error_log('[ap-bsky] sync_moderation ' . $op . ' ' . $did . ': ' . (string) ($res['error'] ?? 'fail'));
        }
        $out = $res;
        $out['did'] = $did;
        return $out;
    } catch (Throwable $e) {
        error_log('[ap-bsky] sync_moderation: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function ap_bsky_hide_did_add(int $ownerUserId, string $did, string $reason, string $listUri = ''): void
{
    if ($ownerUserId < 1 || !str_starts_with($did, 'did:')) {
        return;
    }
    ap_bsky_graph_sync_migrate();
    try {
        ap_db()->prepare(
            'INSERT INTO bsky_hide_dids (owner_user_id, did, reason, list_uri, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (owner_user_id, did, reason, list_uri) DO UPDATE SET updated_at = excluded.updated_at'
        )->execute([$ownerUserId, $did, $reason, $listUri, gmdate('c')]);
    } catch (Throwable $e) {
        // ignore
    }
}

function ap_bsky_hide_did_remove(int $ownerUserId, string $did, string $reason, string $listUri = ''): void
{
    try {
        ap_db()->prepare(
            'DELETE FROM bsky_hide_dids
             WHERE owner_user_id = ? AND did = ? AND reason = ? AND list_uri = ?'
        )->execute([$ownerUserId, $did, $reason, $listUri]);
    } catch (Throwable $e) {
        // ignore
    }
}

/** @return array<string,true> did => true */
function ap_bsky_hide_did_set(int $ownerUserId): array
{
    if (!isset($GLOBALS['ap_bsky_hide_did_cache']) || !is_array($GLOBALS['ap_bsky_hide_did_cache'])) {
        $GLOBALS['ap_bsky_hide_did_cache'] = [];
    }
    $cache =& $GLOBALS['ap_bsky_hide_did_cache'];
    if (isset($cache[$ownerUserId])) {
        return $cache[$ownerUserId];
    }
    $out = [];
    if ($ownerUserId < 1) {
        return $out;
    }
    ap_bsky_graph_sync_migrate();
    try {
        $st = ap_db()->prepare('SELECT DISTINCT did FROM bsky_hide_dids WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        while ($row = $st->fetch()) {
            $d = (string) ($row['did'] ?? '');
            if ($d !== '') {
                $out[$d] = true;
            }
        }
    } catch (Throwable $e) {
        // empty
    }
    // Bluesky accounts on an active VAAK moderation list hide here too, even
    // before (or without) the Bluesky AppView reflecting a linked list.
    if (function_exists('ap_lists_moderation_dids')) {
        $out += ap_lists_moderation_dids($ownerUserId);
    }
    $cache[$ownerUserId] = $out;
    return $out;
}

function ap_bsky_hide_did_set_clear_cache(?int $ownerUserId = null): void
{
    if (isset($GLOBALS['ap_bsky_hide_did_cache']) && is_array($GLOBALS['ap_bsky_hide_did_cache'])) {
        if ($ownerUserId === null || $ownerUserId < 1) {
            $GLOBALS['ap_bsky_hide_did_cache'] = [];
        } else {
            unset($GLOBALS['ap_bsky_hide_did_cache'][$ownerUserId]);
        }
    }
    if (function_exists('ap_trends_policy_epoch_bump')) ap_trends_policy_epoch_bump($ownerUserId);
}

/**
 * One Bluesky hide-set change (mute, block, unmute, unblock).
 * Bulk list refresh invalidates once at the end instead of calling this per DID.
 */
function ap_bsky_hide_notifications_touch(int $ownerUserId): void
{
    if ($ownerUserId < 1) {
        return;
    }
    ap_bsky_hide_did_set_clear_cache($ownerUserId);
    if (function_exists('ap_notification_projection_invalidate_owner')) {
        ap_notification_projection_invalidate_owner($ownerUserId);
    }
}

/**
 * Pull Bluesky blocks, mutes, and subscribed block/mute modlist members into hide set.
 *
 * @return array{ok:bool,error?:string,blocks?:int,mutes?:int,list_members?:int,list_block_members?:int,list_mute_members?:int,cached?:bool}
 */
function ap_bsky_refresh_hide_set(int $ownerUserId, bool $force = false): array
{
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return ['ok' => false, 'error' => 'disabled'];
    }
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => false, 'error' => 'not connected'];
    }
    $cachePath = sys_get_temp_dir() . '/vaak-bsky-hide-' . $ownerUserId . '.json';
    if (!$force && is_file($cachePath) && (time() - (int) @filemtime($cachePath)) < 900) {
        return ['ok' => true, 'cached' => true];
    }
    ap_bsky_graph_sync_migrate();
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $row = ap_bsky_session_row($ownerUserId);
    $hosts = ap_bsky_feed_hosts(rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/'));
    $access = (string) $tok['access'];

    $fetchPage = static function (string $nsid, array $query) use ($hosts, &$access, $ownerUserId): ?array {
        foreach ($hosts as $host) {
            $r = ap_bsky_xrpc($host, $nsid, 'GET', $query, null, $access, 15);
            if (($r['status'] ?? 0) === 401) {
                $tok = ap_bsky_access_token($ownerUserId, true);
                if (empty($tok['ok'])) {
                    return null;
                }
                $access = (string) $tok['access'];
                $r = ap_bsky_xrpc($host, $nsid, 'GET', $query, null, $access, 15);
            }
            if (!empty($r['ok']) && is_array($r['json'] ?? null)) {
                return $r['json'];
            }
        }
        return null;
    };

    $now = gmdate('c');
    $blockCount = 0;
    $muteCount = 0;
    $listBlockCount = 0;
    $listMuteCount = 0;

    // Upsert what the pull returns, then drop older pull rows only for the parts
    // that fetched completely. A failed AppView call keeps the previous hide set
    // instead of leaving it empty until the next refresh.
    $complete = ['block' => true, 'mute' => true, 'listblock' => true, 'listmute' => true];
    $failedLists = [];

    // Blocks that appear since the last pull end their follow (see below).
    $prevBlocked = [];
    try {
        $prev = ap_db()->prepare("SELECT reason, did FROM bsky_hide_dids WHERE owner_user_id = ? AND reason IN ('block', 'listblock')");
        $prev->execute([$ownerUserId]);
        while ($r = $prev->fetch()) {
            $prevBlocked[(string) $r['reason'] . '|' . (string) $r['did']] = true;
        }
    } catch (Throwable $e) {
        $prevBlocked = null;
    }
    $newBlocks = [];

    // Blocks
    $cursor = null;
    for ($page = 0; $page < 20; $page++) {
        $q = ['limit' => 100];
        if ($cursor) {
            $q['cursor'] = $cursor;
        }
        $j = $fetchPage('app.bsky.graph.getBlocks', $q);
        if ($j === null) {
            $complete['block'] = false;
            break;
        }
        foreach ((array) ($j['blocks'] ?? []) as $prof) {
            $did = (string) ($prof['did'] ?? '');
            if ($did === '') {
                continue;
            }
            ap_bsky_hide_did_add($ownerUserId, $did, 'block');
            if (is_array($prevBlocked) && !isset($prevBlocked['block|' . $did])) {
                $newBlocks[$did] = true;
            }
            $blockCount++;
        }
        $cursor = isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null;
        if ($cursor === null) {
            break;
        }
    }

    // Mutes
    $cursor = null;
    for ($page = 0; $page < 20; $page++) {
        $q = ['limit' => 100];
        if ($cursor) {
            $q['cursor'] = $cursor;
        }
        $j = $fetchPage('app.bsky.graph.getMutes', $q);
        if ($j === null) {
            $complete['mute'] = false;
            break;
        }
        foreach ((array) ($j['mutes'] ?? []) as $prof) {
            $did = (string) ($prof['did'] ?? '');
            if ($did === '') {
                continue;
            }
            ap_bsky_hide_did_add($ownerUserId, $did, 'mute');
            $muteCount++;
        }
        $cursor = isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null;
        if ($cursor === null) {
            break;
        }
    }

    /**
     * Expand subscribed mod lists (block or mute) into hide DIDs.
     *
     * @param string $listsNsid getListBlocks | getListMutes
     * @param string $reason listblock | listmute
     */
    $expandSubscribedLists = static function (string $listsNsid, string $reason) use (
        $fetchPage,
        $ownerUserId,
        &$listBlockCount,
        &$listMuteCount,
        &$complete,
        &$failedLists,
        $prevBlocked,
        &$newBlocks
    ): void {
        $listUris = [];
        $listNames = [];
        $cursor = null;
        for ($page = 0; $page < 10; $page++) {
            $q = ['limit' => 50];
            if ($cursor) {
                $q['cursor'] = $cursor;
            }
            $j = $fetchPage($listsNsid, $q);
            if ($j === null) {
                $complete[$reason] = false;
                break;
            }
            foreach ((array) ($j['lists'] ?? []) as $list) {
                $uri = (string) ($list['uri'] ?? '');
                if ($uri !== '') {
                    $listUris[] = $uri;
                    $listNames[$uri] = (string) ($list['name'] ?? '');
                }
            }
            $cursor = isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null;
            if ($cursor === null) {
                break;
            }
        }
        foreach (array_slice(array_unique($listUris), 0, 30) as $listUri) {
            // A temporary block list keeps the follow (see ap_bsky_block_keeps_follow_list).
            $keepsFollow = $reason === 'listblock' && ap_bsky_block_keeps_follow_list($listUri, $listNames[$listUri] ?? '');
            $lCursor = null;
            for ($page = 0; $page < 30; $page++) {
                $q = ['list' => $listUri, 'limit' => 100];
                if ($lCursor) {
                    $q['cursor'] = $lCursor;
                }
                $j = $fetchPage('app.bsky.graph.getList', $q);
                if ($j === null) {
                    $failedLists[$listUri] = true;
                    break;
                }
                foreach ((array) ($j['items'] ?? []) as $item) {
                    $subj = is_array($item['subject'] ?? null) ? $item['subject'] : [];
                    $did = (string) ($subj['did'] ?? '');
                    if ($did === '') {
                        continue;
                    }
                    ap_bsky_hide_did_add($ownerUserId, $did, $reason, $listUri);
                    // Your own block list is your block; a subscribed list is not.
                    if ($reason === 'listblock' && !$keepsFollow && is_array($prevBlocked) && !isset($prevBlocked['listblock|' . $did])
                        && ap_bsky_list_is_own($ownerUserId, $listUri)) {
                        $newBlocks[$did] = true;
                    }
                    if ($reason === 'listmute') {
                        $listMuteCount++;
                    } else {
                        $listBlockCount++;
                    }
                }
                $lCursor = isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null;
                if ($lCursor === null) {
                    break;
                }
            }
        }
    };

    // Subscribed blocklists + mutelists
    $expandSubscribedLists('app.bsky.graph.getListBlocks', 'listblock');
    $expandSubscribedLists('app.bsky.graph.getListMutes', 'listmute');

    foreach ($complete as $reason => $ok) {
        if (!$ok) {
            continue;
        }
        $sql = 'DELETE FROM bsky_hide_dids WHERE owner_user_id = ? AND reason = ? AND updated_at < ?';
        $args = [$ownerUserId, $reason, $now];
        if ($failedLists !== [] && ($reason === 'listblock' || $reason === 'listmute')) {
            $sql .= ' AND list_uri NOT IN (' . implode(',', array_fill(0, count($failedLists), '?')) . ')';
            $args = array_merge($args, array_keys($failedLists));
        }
        try {
            ap_db()->prepare($sql)->execute($args);
        } catch (Throwable $e) {
            error_log('[ap-bsky] hide set prune: ' . $e->getMessage());
        }
    }
    $partial = in_array(false, $complete, true) || $failedLists !== [];

    // Bluesky keeps the follow record of an account you block, so a block made
    // since the last pull (in the Bluesky app, or by adding someone to your own
    // block list) ends the follow here. Capped so a first pull or a re-listed
    // block list never unfollows in bulk; older stale follows are handled by
    // api/bin/bsky-block-follow-cleanup.php.
    if (count($newBlocks) > 25) {
        error_log('[ap-bsky] hide set: ' . count($newBlocks) . ' new blocks for owner ' . $ownerUserId . ', follows left for bsky-block-follow-cleanup.php');
    } else {
        foreach (array_keys($newBlocks) as $did) {
            if (is_array(ap_bsky_graph_sync_get($ownerUserId, 'follow', (string) $did))) {
                ap_bsky_drop_follow_for_block($ownerUserId, (string) $did);
            }
        }
    }

    $listCount = $listBlockCount + $listMuteCount;
    @file_put_contents($cachePath, json_encode([
        'at' => $now,
        'blocks' => $blockCount,
        'mutes' => $muteCount,
        'list_members' => $listCount,
        'list_block_members' => $listBlockCount,
        'list_mute_members' => $listMuteCount,
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);

    // Hide-set memo can be stale within this long request — clear request cache.
    // Notification reads also drop these DIDs, so a list cached before this
    // rebuild cannot keep serving a newly hidden sender. Invalidation still
    // drops the stale projection and Redis pages.
    ap_bsky_hide_did_set_clear_cache($ownerUserId);
    if (function_exists('ap_timeline_cache_invalidate_owner')) {
        if (function_exists('ap_timeline_cache_invalidate_owner')) {
            ap_timeline_cache_invalidate_owner($ownerUserId);
        }
    }
    if (function_exists('ap_notification_projection_invalidate_owner')) {
        ap_notification_projection_invalidate_owner($ownerUserId);
    }

    return ($partial ? ['error' => 'partial fetch, kept previous rows'] : []) + [
        'ok' => !$partial,
        'blocks' => $blockCount,
        'mutes' => $muteCount,
        'list_members' => $listCount,
        'list_block_members' => $listBlockCount,
        'list_mute_members' => $listMuteCount,
    ];
}

/**
 * Drop feed items authored (or reposted) by hidden DIDs.
 *
 * @param list<array> $feed
 * @return list<array>
 */
function ap_bsky_filter_hidden_authors(int $ownerUserId, array $feed): array
{
    $hide = $ownerUserId > 0 ? ap_bsky_hide_did_set($ownerUserId) : [];
    $out = [];
    foreach ($feed as $item) {
        if (!is_array($item) || !is_array($item['post'] ?? null)) {
            continue;
        }
        $authorDid = (string) ($item['post']['author']['did'] ?? '');
        $authorHandle = strtolower(trim((string) ($item['post']['author']['handle'] ?? '')));
        $refs = [];
        if ($authorDid !== '') {
            $refs[] = $authorDid;
            $refs[] = 'https://bsky.app/profile/' . $authorDid;
        }
        if ($authorHandle !== '') {
            $refs[] = 'https://bsky.app/profile/' . $authorHandle;
        }
        $hidden = false;
        if ($authorDid !== '' && isset($hide[$authorDid])) {
            $hidden = true;
        }
        // Instance-wide server block/mute (ap_blocks) — hide for every VAAK user.
        if (!$hidden) {
            foreach ($refs as $ref) {
                if (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($ref)) {
                    $hidden = true;
                    break;
                }
                if (function_exists('ap_is_globally_muted_actor') && ap_is_globally_muted_actor($ref)) {
                    $hidden = true;
                    break;
                }
            }
        }
        // Personal VAAK mute/block when owner is known (also covers non-synced rows).
        if (!$hidden && $ownerUserId > 0) {
            foreach ($refs as $ref) {
                if (function_exists('ap_user_is_blocked') && ap_user_is_blocked($ref, 'bsky.app', $ownerUserId)) {
                    $hidden = true;
                    break;
                }
                if (function_exists('ap_is_muted_actor') && ap_is_muted_actor($ref, $ownerUserId)) {
                    $hidden = true;
                    break;
                }
            }
        }
        if ($hidden) {
            continue;
        }
        $reason = is_array($item['reason'] ?? null) ? $item['reason'] : null;
        if (is_array($reason)) {
            $byDid = (string) ($reason['by']['did'] ?? '');
            if ($byDid !== '' && (
                isset($hide[$byDid])
                || (function_exists('ap_is_blocked_actor') && ap_is_blocked_actor($byDid))
                || (function_exists('ap_is_globally_muted_actor') && ap_is_globally_muted_actor($byDid))
            )) {
                continue;
            }
        }
        $out[] = $item;
    }
    return $out;
}

/**
 * External link embed from a PostView (shared links / link cards).
 *
 * @return array{uri:string,title:string,description:string,thumb:string}|null
 */
function ap_bsky_post_external(array $post): ?array
{
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    if ($embed === null) {
        return null;
    }
    $type = (string) ($embed['$type'] ?? '');
    $ext = null;
    if ((str_contains($type, 'external') || isset($embed['external'])) && is_array($embed['external'] ?? null)) {
        $ext = $embed['external'];
    } elseif (str_contains($type, 'recordWithMedia') && is_array($embed['media']['external'] ?? null)) {
        $ext = $embed['media']['external'];
    }
    if (!is_array($ext)) {
        return null;
    }
    $uri = trim((string) ($ext['uri'] ?? ''));
    if ($uri === '' || !preg_match('#^https?://#i', $uri)) {
        return null;
    }
    $thumb = (is_string($ext['thumb'] ?? null) ? $ext['thumb'] : '');
    if ($thumb !== '' && !str_starts_with($thumb, 'https://') && !str_starts_with($thumb, 'http://')) {
        $thumb = '';
    }
    return [
        'uri' => $uri,
        'title' => trim((string) ($ext['title'] ?? '')),
        'description' => trim((string) ($ext['description'] ?? '')),
        'thumb' => $thumb,
    ];
}

/**
 * HTML link-card for a Bluesky external embed (no network fetch).
 */
function ap_bsky_external_link_card_html(?array $ext): string
{
    if ($ext === null) {
        return '';
    }
    $uri = (string) ($ext['uri'] ?? '');
    if ($uri === '' || !preg_match('#^https?://#i', $uri)) {
        return '';
    }
    $title = trim((string) ($ext['title'] ?? ''));
    $desc = trim((string) ($ext['description'] ?? ''));
    $thumb = (is_string($ext['thumb'] ?? null) ? $ext['thumb'] : '');
    $host = parse_url($uri, PHP_URL_HOST);
    $host = is_string($host) ? strtolower($host) : '';
    if ($title === '') {
        $title = $host !== '' ? $host : $uri;
    }
    if (function_exists('ap_link_preview_html')) {
        return ap_link_preview_html([
            'status' => 'ok',
            'url' => $uri,
            'title' => $title,
            'description' => mb_substr($desc, 0, 280),
            'provider_name' => $host,
            'image' => $thumb !== '' ? $thumb : null,
            'type' => 'link',
        ], true);
    }
    $href = htmlspecialchars($uri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $titleH = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $descH = $desc !== '' ? '<div class="link-card__desc">' . htmlspecialchars(mb_substr($desc, 0, 280), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>' : '';
    $provH = $host !== '' ? '<div class="link-card__provider">' . htmlspecialchars($host, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>' : '';
    $imgH = ($thumb !== '' && str_starts_with($thumb, 'http'))
        ? '<div class="link-card__media"><img src="' . htmlspecialchars($thumb, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="" loading="lazy" referrerpolicy="no-referrer"></div>'
        : '';
    return '<a class="link-card" href="' . $href . '" target="_blank" rel="nofollow noopener noreferrer">'
        . $imgH
        . '<div class="link-card__body">' . $provH . '<div class="link-card__title">' . $titleH . '</div>' . $descH . '</div>'
        . '</a>';
}

/**
 * @return list<string>
 */
function ap_bsky_post_image_urls(array $post): array
{
    $out = [];
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    if ($embed === null) {
        return $out;
    }
    $type = (string) ($embed['$type'] ?? '');
    $images = [];
    if (str_contains($type, 'images') && is_array($embed['images'] ?? null)) {
        $images = $embed['images'];
    } elseif (str_contains($type, 'gallery') && is_array($embed['items'] ?? null)) {
        $images = $embed['items'];
    } elseif (str_contains($type, 'recordWithMedia') && is_array($embed['media']['images'] ?? null)) {
        $images = $embed['media']['images'];
    } elseif (str_contains($type, 'recordWithMedia') && is_array($embed['media']['items'] ?? null)) {
        $images = $embed['media']['items'];
    }
    foreach ($images as $img) {
        if (!is_array($img)) {
            continue;
        }
        $u = (string) ($img['thumb'] ?? $img['thumbnail'] ?? $img['fullsize'] ?? '');
        if ($u === '' && is_array($img['image'] ?? null)) {
            // raw blob — skip without CDN resolve in Phase A
            continue;
        }
        if (str_starts_with($u, 'https://')) {
            $out[] = $u;
        }
    }
    return $out;
}

/**
 * True when AppView gallery/images embed lost CDN URLs (compact bug / thin cache).
 *
 * @param array<string,mixed> $post
 */
function ap_bsky_record_embed_looks_media(?array $recEmbed): bool
{
    if (!is_array($recEmbed)) {
        return false;
    }
    $type = strtolower((string) ($recEmbed['$type'] ?? ''));
    if ($type === '') {
        return false;
    }
    return str_contains($type, 'gallery')
        || str_contains($type, 'images')
        || str_contains($type, 'video')
        || str_contains($type, 'recordwithmedia');
}

/**
 * True when AppView gallery/images/video embed is missing or lost CDN URLs.
 * Jetstream ingest stores record.embed blobs without a view embed — those need repair.
 */
function ap_bsky_post_embed_media_thin(array $post): bool
{
    // Blob-built URLs paint, but AppView still owes labels and the quoted post.
    if (!empty($post['embed']['vaak_synth'])) {
        return true;
    }
    $uri = (string) ($post['uri'] ?? 'x');
    $hasUrls = false;
    if (function_exists('ap_masto_bsky_media_attachments')) {
        $hasUrls = ap_masto_bsky_media_attachments($post, $uri) !== [];
    } else {
        $hasUrls = ap_bsky_post_image_urls($post) !== []
            || ap_bsky_embed_video_view(is_array($post['embed'] ?? null) ? $post['embed'] : null) !== null;
    }
    if ($hasUrls) {
        return false;
    }

    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    if (is_array($embed)) {
        $type = strtolower((string) ($embed['$type'] ?? ''));
        if ($type !== '') {
            $looksMedia = str_contains($type, 'gallery')
                || str_contains($type, 'images')
                || str_contains($type, 'video')
                || (str_contains($type, 'recordwithmedia') && is_array($embed['media'] ?? null));
            if ($looksMedia) {
                return true;
            }
        }
    }

    // Missing view embed: repair when record promised media, labels say adult,
    // or the caller forced a focus/status refresh.
    $recEmbed = is_array($post['record']['embed'] ?? null) ? $post['record']['embed'] : null;
    if (ap_bsky_record_embed_looks_media($recEmbed)) {
        return true;
    }
    if (ap_bsky_post_is_sensitive($post)) {
        return true;
    }
    if (!empty($GLOBALS['vaak_bsky_force_media_repair'])) {
        return true;
    }
    return false;
}

/**
 * Re-fetch AppView embed when gallery/images cache was stripped to $type only.
 *
 * Default budget is 0 (enqueue warm only) so Home/soft-nav/timeline paints stay
 * snappy. Status focus / allowFetch paths raise admin_bsky_gallery_repair_budget
 * for a small sync getPosts burst. Exhausted budget always enqueues warm.
 *
 * @param array<string,mixed> $post
 * @return array<string,mixed>
 */
function ap_bsky_repair_thin_media_embed(array $post, int $ownerUserId = 0): array
{
    if (!ap_bsky_post_embed_media_thin($post)) {
        return $post;
    }
    $uri = trim((string) ($post['uri'] ?? ''));
    if (!str_starts_with($uri, 'at://')) {
        return $post;
    }
    $budget = &$GLOBALS['admin_bsky_gallery_repair_budget'];
    // Timeline/soft-nav default: never block paint on AppView. Callers that need
    // sync repair (status focus, allowFetch) must raise the budget first.
    if (!isset($budget) || !is_int($budget)) {
        $budget = 0;
    }
    if ($budget < 1) {
        if (function_exists('ap_bsky_post_preview_warm_enqueue')) {
            ap_bsky_post_preview_warm_enqueue($uri, $ownerUserId);
        }
        return $post;
    }
    $budget--;
    if (!defined('AP_BSKY_PUBLIC_API') || !function_exists('ap_bsky_xrpc')) {
        return $post;
    }
    $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
        'uris' => $uri,
    ], null, null, 6);
    if (empty($got['ok']) || !is_array($got['json'] ?? null)) {
        if (function_exists('ap_bsky_post_preview_warm_enqueue')) {
            ap_bsky_post_preview_warm_enqueue($uri, $ownerUserId);
        }
        return $post;
    }
    $posts = is_array($got['json']['posts'] ?? null) ? $got['json']['posts'] : [];
    $live = is_array($posts[0] ?? null) ? $posts[0] : null;
    if (!is_array($live)) {
        return $post;
    }
    // Always fold live moderation labels (porn/nudity/…) onto the cached post
    // so CW gates work even when media was already present.
    $liveLabels = ap_bsky_compact_label_list($live['labels'] ?? null);
    if ($liveLabels !== []) {
        $post['labels'] = $liveLabels;
    }
    if (is_array($live['record'] ?? null)) {
        if (!is_array($post['record'] ?? null)) {
            $post['record'] = $live['record'];
        } else {
            if (isset($live['record']['embed']) && is_array($live['record']['embed'])) {
                $post['record']['embed'] = $live['record']['embed'];
            }
            $selfLabs = ap_bsky_compact_label_list($live['record']['labels'] ?? ($live['record']['selfLabels'] ?? null));
            if ($selfLabs !== []) {
                $post['record']['labels'] = [
                    '$type' => 'com.atproto.label.defs#selfLabels',
                    'values' => $selfLabs,
                ];
            }
        }
    }
    if (!is_array($live['embed'] ?? null)) {
        // Labels-only refresh still worth persisting.
        try {
            ap_bsky_post_upsert_from_feed_item(['post' => array_merge($post, [
                'labels' => $live['labels'] ?? ($post['labels'] ?? []),
                'record' => $post['record'] ?? ($live['record'] ?? []),
            ])], $ownerUserId > 0 ? $ownerUserId : null);
        } catch (Throwable $e) {
            // ignore
        }
        return $post;
    }
    $compact = ap_bsky_post_embed_compact($live['embed']);
    if (!is_array($compact)) {
        return $post;
    }
    $post['embed'] = $compact;
    // Persist repaired embed + labels so the next Home/status paint is cache-hit.
    try {
        ap_bsky_post_upsert_from_feed_item(['post' => array_merge($live, ['embed' => $live['embed']])], $ownerUserId > 0 ? $ownerUserId : null);
    } catch (Throwable $e) {
        // ignore
    }
    return $post;
}

/**
 * @return list<array{url:string,thumbnail:string,mediaType:string,is_video:bool}>
 */
function ap_bsky_post_video_media(array $post): array
{
    $embed = is_array($post['embed'] ?? null) ? $post['embed'] : null;
    $video = ap_bsky_embed_video_view($embed);
    if (!is_array($video)) {
        return [];
    }
    $url = (string) ($video['playlist'] ?? $video['url'] ?? '');
    if (!str_starts_with($url, 'https://')) {
        return [];
    }
    $thumbnail = (string) ($video['thumbnail'] ?? $video['thumb'] ?? '');
    return [[
        'url' => $url,
        'thumbnail' => str_starts_with($thumbnail, 'https://') ? $thumbnail : '',
        'mediaType' => 'application/x-mpegURL',
        'is_video' => true,
    ]];
}

function ap_bsky_post_url(array $post): string
{
    $author = is_array($post['author'] ?? null) ? $post['author'] : [];
    $handle = (string) ($author['handle'] ?? '');
    $uri = (string) ($post['uri'] ?? '');
    // at://did:plc:…/app.bsky.feed.post/RKEY
    $rkey = '';
    if (preg_match('#/app\.bsky\.feed\.post/([^/\s]+)$#', $uri, $m)) {
        $rkey = $m[1];
    }
    if ($handle !== '' && $rkey !== '') {
        return 'https://bsky.app/profile/' . rawurlencode($handle) . '/post/' . rawurlencode($rkey);
    }
    if ($handle !== '') {
        return 'https://bsky.app/profile/' . rawurlencode($handle);
    }
    return 'https://bsky.app/';
}

/** Bluesky profile description max graphemes (lexicon). */
const AP_BSKY_BIO_MAX = 256;

/**
 * Build Bluesky description from VAAK HTML bio: plain text, truncate, append
 * link to full HTML profile when truncated (or always append a short footer).
 */
function ap_bsky_bio_from_vaak_summary(string $summaryHtml, string $profileUrl): array
{
    $plain = trim(html_entity_decode(strip_tags($summaryHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $plain = preg_replace("/[ \t]+/u", ' ', $plain) ?? $plain;
    $plain = preg_replace("/\n{3,}/u", "\n\n", $plain) ?? $plain;
    $plain = trim($plain);
    $footer = ($profileUrl !== '') ? ("\n\nFull profile: " . $profileUrl) : '';
    if ($plain === '') {
        $desc = $footer !== '' ? trim($footer) : '';
        return ['description' => mb_substr($desc, 0, AP_BSKY_BIO_MAX), 'truncated' => false];
    }
    // Fits without a footer — use as-is
    if (mb_strlen($plain) <= AP_BSKY_BIO_MAX) {
        return ['description' => $plain, 'truncated' => false];
    }
    // Too long: truncate and append HTML profile link
    $maxBody = AP_BSKY_BIO_MAX - mb_strlen($footer);
    if ($maxBody < 32) {
        return [
            'description' => mb_substr('Full profile: ' . $profileUrl, 0, AP_BSKY_BIO_MAX),
            'truncated' => true,
        ];
    }
    $body = mb_substr($plain, 0, max(1, $maxBody - 1));
    $body = rtrim($body, " \t.,;:!-") . '…';
    $desc = $body . $footer;
    if (mb_strlen($desc) > AP_BSKY_BIO_MAX) {
        $desc = mb_substr($desc, 0, AP_BSKY_BIO_MAX);
    }
    return ['description' => $desc, 'truncated' => true];
}

/**
 * Download a remote image (https) for blob upload. Caps size at 2MB.
 *
 * @return array{ok:bool,error?:string,bytes?:string,mime?:string}
 */
function ap_bsky_fetch_image_bytes(string $url): array
{
    $url = trim($url);
    if (!ap_bsky_remote_media_url_allowed($url)) {
        return ['ok' => false, 'error' => 'Invalid image URL'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl_init failed'];
    }
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    $dlTimeout = ap_bsky_effective_timeout(12);
    if ($dlTimeout < 1) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => min(AP_BSKY_CONNECT_TIMEOUT, $dlTimeout),
        CURLOPT_TIMEOUT => $dlTimeout,
        CURLOPT_USERAGENT => vaak_user_agent('Bluesky'),
    ]);
    $bytes = ap_net_curl_exec($ch, $url, 0);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if (!is_string($bytes) || $bytes === '' || $status < 200 || $status >= 300) {
        return ['ok' => false, 'error' => 'Image download failed'];
    }
    if (strlen($bytes) > 2 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Image too large for Bluesky avatar/banner (>2MB)'];
    }
    $mime = 'image/jpeg';
    if (preg_match('#^(image/(?:jpeg|png|webp|gif))#i', $ctype, $m)) {
        $mime = strtolower($m[1]);
    } elseif (str_starts_with($bytes, "\x89PNG")) {
        $mime = 'image/png';
    } elseif (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        $mime = 'image/jpeg';
    } elseif (str_starts_with($bytes, 'RIFF') && str_contains(substr($bytes, 0, 16), 'WEBP')) {
        $mime = 'image/webp';
    } elseif (str_starts_with($bytes, 'GIF8')) {
        $mime = 'image/gif';
    }
    // Bluesky app.bsky.actor.profile only accepts image/jpeg or image/png for
    // avatar/banner blobs — convert webp/gif (and anything else) to JPEG.
    return ap_bsky_normalize_profile_image($bytes, $mime);
}

/**
 * Convert an image to JPEG/PNG for Bluesky profile blobs.
 *
 * @return array{ok:bool,error?:string,bytes?:string,mime?:string}
 */
function ap_bsky_normalize_profile_image(string $bytes, string $mime): array
{
    $mime = strtolower(trim($mime));
    if ($mime === 'image/jpg') {
        $mime = 'image/jpeg';
    }
    if (in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        return ['ok' => false, 'error' => 'Cannot convert ' . $mime . ' to JPEG (GD missing)'];
    }
    $im = @imagecreatefromstring($bytes);
    if ($im === false) {
        return ['ok' => false, 'error' => 'Could not decode ' . $mime . ' for Bluesky upload'];
    }
    if (function_exists('imagepalettetotruecolor')) {
        @imagepalettetotruecolor($im);
    }
    // Flatten alpha onto black so JPEG encode is safe.
    $w = imagesx($im);
    $h = imagesy($im);
    if ($w > 0 && $h > 0 && function_exists('imagecreatetruecolor')) {
        $flat = imagecreatetruecolor($w, $h);
        if ($flat !== false) {
            $bg = imagecolorallocate($flat, 0, 0, 0);
            imagefilledrectangle($flat, 0, 0, $w, $h, $bg);
            imagecopy($flat, $im, 0, 0, 0, 0, $w, $h);
            imagedestroy($im);
            $im = $flat;
        }
    }
    $out = null;
    foreach ([90, 82, 72] as $quality) {
        ob_start();
        $ok = imagejpeg($im, null, $quality);
        $encoded = ob_get_clean();
        if (!$ok || !is_string($encoded) || $encoded === '') {
            continue;
        }
        if (strlen($encoded) <= 2 * 1024 * 1024) {
            $out = $encoded;
            break;
        }
        $out = $encoded;
    }
    imagedestroy($im);
    if (!is_string($out) || $out === '') {
        return ['ok' => false, 'error' => 'JPEG encode failed for Bluesky upload'];
    }
    if (strlen($out) > 2 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Converted JPEG still too large for Bluesky (>2MB)'];
    }
    return ['ok' => true, 'bytes' => $out, 'mime' => 'image/jpeg'];
}

/**
 * @return array{ok:bool,error?:string,blob?:array}
 */
function ap_bsky_upload_blob(string $pdsHost, string $accessJwt, string $bytes, string $mime): array
{
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    $timeoutSec = ap_bsky_effective_timeout(20);
    if ($timeoutSec < 1) {
        return ['ok' => false, 'error' => 'Bluesky budget exceeded'];
    }
    $pdsHost = rtrim($pdsHost, '/');
    $url = $pdsHost . '/xrpc/com.atproto.repo.uploadBlob';
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl_init failed'];
    }
    $respHeaders = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_CONNECTTIMEOUT => min(AP_BSKY_CONNECT_TIMEOUT, $timeoutSec),
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessJwt,
            'Content-Type: ' . $mime,
            'Accept: application/json',
            'User-Agent: ' . vaak_user_agent('Bluesky'),
        ],
        CURLOPT_POSTFIELDS => $bytes,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $respHeaders .= $line;
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $rate = ap_bsky_parse_rate_limit_headers($respHeaders);
    $json = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($json) || !isset($json['blob'])) {
        $msg = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : '';
        $errCode = is_array($json) ? (string) ($json['error'] ?? '') : '';
        $out = ['ok' => false, 'error' => $msg !== '' ? $msg : ('uploadBlob HTTP ' . $status), 'status' => $status] + $rate;
        if ($status === 429 || strcasecmp($errCode, 'RateLimitExceeded') === 0
            || stripos($msg, 'rate limit') !== false) {
            $out['rate_limited'] = true;
            $out['error'] = 'Rate limit exceeded';
            if (empty($out['retry_after_sec'])) {
                $out['retry_after_sec'] = ap_bsky_rate_limit_fallback_delay_sec($rate);
            }
        }
        return $out;
    }
    return ['ok' => true, 'blob' => $json['blob']] + $rate;
}

/**
 * Download a video for Bluesky crosspost (up to 100MB).
 *
 * @return array{ok:bool,error?:string,bytes?:string,mime?:string}
 */
function ap_bsky_fetch_video_bytes(string $url, string $hintMime = ''): array
{
    $url = trim($url);
    if (!ap_bsky_remote_media_url_allowed($url)) {
        return ['ok' => false, 'error' => 'Invalid video URL'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl_init failed'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_USERAGENT => vaak_user_agent('Bluesky'),
        CURLOPT_ENCODING => 'identity',
    ]);
    $bytes = ap_net_curl_exec($ch, $url, 0);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if (!is_string($bytes) || $bytes === '' || $status < 200 || $status >= 300) {
        return ['ok' => false, 'error' => 'Video download failed (HTTP ' . $status . ')'];
    }
    // Soft cap: Bluesky allows up to ~100–300MB; keep PHP memory sane.
    if (strlen($bytes) > 100 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Video too large for Bluesky crosspost (>100MB)'];
    }
    $mime = strtolower(trim($hintMime));
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = '';
        if (preg_match('#^(video/[a-z0-9.+-]+)#i', $ctype, $m)) {
            $mime = strtolower($m[1]);
        }
    }
    if ($mime === '') {
        // Sniff common containers when Content-Type is missing/wrong.
        if (strlen($bytes) >= 12 && str_contains(substr($bytes, 4, 8), 'ftyp')) {
            $brand = substr($bytes, 8, 4);
            $mime = ($brand === 'qt  ') ? 'video/quicktime' : 'video/mp4';
        } elseif (str_starts_with($bytes, "\x1A\x45\xDF\xA3")) {
            $mime = 'video/webm';
        } else {
            $mime = 'video/mp4';
        }
    }
    return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
}

/**
 * Remux/transcode to MP4 when Bluesky's video service needs video/mp4.
 * Prefer stream-copy for H.264/AAC .mov (common from iPhone).
 *
 * @return array{ok:bool,error?:string,bytes?:string,mime?:string}
 */
function ap_bsky_video_ensure_mp4(string $bytes, string $mime, string $nameHint = 'video.mov'): array
{
    $mime = strtolower(trim($mime));
    if ($mime === 'video/mp4' || $mime === 'video/m4v') {
        return ['ok' => true, 'bytes' => $bytes, 'mime' => 'video/mp4'];
    }
    $ffmpeg = trim((string) shell_exec('command -v ffmpeg'));
    if ($ffmpeg === '') {
        // Hope the video service accepts the original container.
        return ['ok' => true, 'bytes' => $bytes, 'mime' => ($mime !== '' ? $mime : 'video/mp4')];
    }
    $ext = 'bin';
    if (str_contains($mime, 'quicktime') || str_ends_with(strtolower($nameHint), '.mov')) {
        $ext = 'mov';
    } elseif (str_contains($mime, 'webm') || str_ends_with(strtolower($nameHint), '.webm')) {
        $ext = 'webm';
    } elseif (str_contains($mime, 'mp4') || str_ends_with(strtolower($nameHint), '.mp4')) {
        $ext = 'mp4';
    }
    $in = tempnam(sys_get_temp_dir(), 'vaakvid_in_');
    $out = tempnam(sys_get_temp_dir(), 'vaakvid_out_');
    if ($in === false || $out === false) {
        return ['ok' => false, 'error' => 'tempnam failed for video remux'];
    }
    $inPath = $in . '.' . $ext;
    $outPath = $out . '.mp4';
    @unlink($in);
    @unlink($out);
    if (@file_put_contents($inPath, $bytes) === false) {
        @unlink($inPath);
        return ['ok' => false, 'error' => 'Could not write temp video for remux'];
    }
    // Fast path: remux without re-encode. Fall back to re-encode if copy fails.
    $cmdCopy = escapeshellarg($ffmpeg)
        . ' -y -hide_banner -loglevel error -i ' . escapeshellarg($inPath)
        . ' -c copy -movflags +faststart ' . escapeshellarg($outPath) . ' 2>&1';
    $outLog = [];
    $code = 0;
    exec($cmdCopy, $outLog, $code);
    if ($code !== 0 || !is_file($outPath) || filesize($outPath) < 32) {
        @unlink($outPath);
        $cmdEnc = escapeshellarg($ffmpeg)
            . ' -y -hide_banner -loglevel error -i ' . escapeshellarg($inPath)
            . ' -c:v libx264 -preset veryfast -crf 23 -c:a aac -b:a 128k -movflags +faststart '
            . escapeshellarg($outPath) . ' 2>&1';
        $outLog = [];
        $code = 0;
        exec($cmdEnc, $outLog, $code);
    }
    @unlink($inPath);
    if ($code !== 0 || !is_file($outPath) || filesize($outPath) < 32) {
        @unlink($outPath);
        $err = trim(implode("\n", $outLog));
        return ['ok' => false, 'error' => 'ffmpeg remux failed' . ($err !== '' ? (': ' . $err) : '')];
    }
    $mp4 = file_get_contents($outPath);
    @unlink($outPath);
    if (!is_string($mp4) || $mp4 === '') {
        return ['ok' => false, 'error' => 'ffmpeg remux produced empty file'];
    }
    if (strlen($mp4) > 100 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Remuxed MP4 still too large (>100MB)'];
    }
    return ['ok' => true, 'bytes' => $mp4, 'mime' => 'video/mp4'];
}

/**
 * Service-auth JWT so video.bsky.app can uploadBlob to the user's PDS.
 *
 * @return array{ok:bool,error?:string,token?:string}
 */
function ap_bsky_get_service_auth(
    string $pdsHost,
    string $accessJwt,
    string $lxm = 'com.atproto.repo.uploadBlob',
    int $ttlSec = 1800
): array {
    $host = parse_url(rtrim($pdsHost, '/'), PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return ['ok' => false, 'error' => 'Invalid PDS host for service auth'];
    }
    $exp = time() + max(60, $ttlSec);
    $res = ap_bsky_xrpc($pdsHost, 'com.atproto.server.getServiceAuth', 'GET', [
        'aud' => 'did:web:' . $host,
        'lxm' => $lxm,
        'exp' => $exp,
    ], null, $accessJwt, 15);
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'getServiceAuth failed')];
    }
    $token = (string) ($res['json']['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'error' => 'getServiceAuth missing token'];
    }
    return ['ok' => true, 'token' => $token];
}

/**
 * Upload video via video.bsky.app and poll until the PDS blob is ready.
 *
 * @return array{ok:bool,error?:string,blob?:array,jobId?:string}
 */
function ap_bsky_upload_video(
    string $pdsHost,
    string $accessJwt,
    string $did,
    string $bytes,
    string $mime = 'video/mp4',
    string $fileName = 'video.mp4',
    int $maxWaitSec = 180
): array {
    $did = trim($did);
    if ($did === '' || !str_starts_with($did, 'did:')) {
        return ['ok' => false, 'error' => 'Missing DID for video upload'];
    }
    if ($bytes === '') {
        return ['ok' => false, 'error' => 'Empty video bytes'];
    }
    $auth = ap_bsky_get_service_auth($pdsHost, $accessJwt);
    if (empty($auth['ok'])) {
        return ['ok' => false, 'error' => (string) ($auth['error'] ?? 'service auth failed')];
    }
    $token = (string) $auth['token'];
    $fileName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fileName) ?: 'video.mp4';
    if (!str_contains($fileName, '.')) {
        $fileName .= '.mp4';
    }
    $uploadUrl = 'https://video.bsky.app/xrpc/app.bsky.video.uploadVideo?'
        . http_build_query(['did' => $did, 'name' => $fileName]);
    $ch = curl_init($uploadUrl);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'curl_init failed'];
    }
    $contentType = str_starts_with(strtolower($mime), 'video/') ? $mime : 'video/mp4';
    // Lexicon declares video/mp4; prefer that when we remuxed.
    if ($contentType === 'video/m4v') {
        $contentType = 'video/mp4';
    }
    $respHeaders = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: ' . $contentType,
            'Content-Length: ' . (string) strlen($bytes),
            'Accept: application/json',
            'User-Agent: ' . vaak_user_agent('Bluesky'),
        ],
        CURLOPT_POSTFIELDS => $bytes,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $respHeaders .= $line;
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    $rate = ap_bsky_parse_rate_limit_headers($respHeaders);
    if (!is_string($body) || $body === '') {
        return ['ok' => false, 'error' => $cerr !== '' ? $cerr : 'uploadVideo empty response'] + $rate;
    }
    $json = json_decode($body, true);
    // Some responses nest under jobStatus; others return JobStatus at the root.
    $job = null;
    if (is_array($json)) {
        if (isset($json['jobStatus']) && is_array($json['jobStatus'])) {
            $job = $json['jobStatus'];
        } elseif (isset($json['jobId']) || isset($json['state'])) {
            $job = $json;
        }
    }
    if ($status < 200 || $status >= 300 || !is_array($job)) {
        $msg = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? '') : '';
        $errCode = is_array($json) ? (string) ($json['error'] ?? '') : '';
        $out = ['ok' => false, 'error' => $msg !== '' ? $msg : ('uploadVideo HTTP ' . $status), 'status' => $status] + $rate;
        if ($status === 429 || strcasecmp($errCode, 'RateLimitExceeded') === 0
            || stripos($msg, 'rate limit') !== false) {
            $out['rate_limited'] = true;
            $out['error'] = 'Rate limit exceeded';
            if (empty($out['retry_after_sec'])) {
                $out['retry_after_sec'] = ap_bsky_rate_limit_fallback_delay_sec($rate);
            }
        }
        return $out;
    }
    $jobId = (string) ($job['jobId'] ?? '');
    if ($jobId === '') {
        return ['ok' => false, 'error' => 'uploadVideo missing jobId'];
    }
    if (!empty($job['blob']) && is_array($job['blob'])) {
        return ['ok' => true, 'blob' => $job['blob'], 'jobId' => $jobId];
    }
    $state = (string) ($job['state'] ?? '');
    if ($state === 'JOB_STATE_FAILED') {
        $err = (string) ($job['error'] ?? $job['message'] ?? $job['failure_code'] ?? 'JOB_STATE_FAILED');
        return ['ok' => false, 'error' => 'Video job failed: ' . $err, 'jobId' => $jobId];
    }

    $deadline = time() + max(30, $maxWaitSec);
    $attempt = 0;
    while (time() < $deadline) {
        $attempt++;
        // Short polls early, then 2s.
        usleep($attempt <= 3 ? 750000 : 2000000);
        $poll = ap_bsky_xrpc('https://video.bsky.app', 'app.bsky.video.getJobStatus', 'GET', [
            'jobId' => $jobId,
        ], null, null, 20);
        if (empty($poll['ok'])) {
            continue;
        }
        $js = $poll['json']['jobStatus'] ?? $poll['json'] ?? null;
        if (!is_array($js)) {
            continue;
        }
        if (!empty($js['blob']) && is_array($js['blob'])) {
            return ['ok' => true, 'blob' => $js['blob'], 'jobId' => $jobId];
        }
        $state = (string) ($js['state'] ?? '');
        if ($state === 'JOB_STATE_FAILED') {
            $err = (string) ($js['error'] ?? $js['message'] ?? $js['failure_code'] ?? 'JOB_STATE_FAILED');
            return ['ok' => false, 'error' => 'Video job failed: ' . $err, 'jobId' => $jobId];
        }
    }
    return ['ok' => false, 'error' => 'Video processing timed out (job ' . $jobId . ')', 'jobId' => $jobId];
}

/**
 * Best-effort aspect ratio from media row / preview image.
 *
 * @param array<string,mixed> $mediaRow
 * @return array{width:int,height:int}|null
 */
function ap_bsky_video_aspect_ratio(array $mediaRow): ?array
{
    $w = (int) ($mediaRow['width'] ?? 0);
    $h = (int) ($mediaRow['height'] ?? 0);
    if ($w >= 1 && $h >= 1) {
        return ['width' => $w, 'height' => $h];
    }
    $preview = (string) ($mediaRow['preview_url'] ?? '');
    if ($preview !== '' && str_starts_with($preview, 'https://') && function_exists('getimagesize')) {
        $info = @getimagesize($preview);
        if (is_array($info) && (int) ($info[0] ?? 0) >= 1 && (int) ($info[1] ?? 0) >= 1) {
            return ['width' => (int) $info[0], 'height' => (int) $info[1]];
        }
    }
    return null;
}

/** Bluesky shows at most this many profile links. */
const AP_BSKY_PROFILE_LINKS_MAX = 10;

/** Kill switch: VAAK_BSKY_PROFILE_LINKS=0 leaves Bluesky profile links alone. */
function ap_bsky_profile_links_enabled(): bool
{
    $v = getenv('VAAK_BSKY_PROFILE_LINKS');
    return $v === false || trim((string) $v) !== '0';
}

/** app.bsky.actor.link records VAAK made, so it only ever removes its own. */
function ap_bsky_profile_links_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        ap_db()->exec(
            'CREATE TABLE IF NOT EXISTS bsky_profile_links (
                bsky_uri TEXT PRIMARY KEY,
                owner_user_id INTEGER NOT NULL,
                url TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
        );
    } catch (Throwable $e) {
        // ops may provision
    }
}

/**
 * The links in a VAAK profile's fields (Mastodon-style name/value rows) as
 * Bluesky profile links, in field order: an https URL in the value (link or
 * bare text), titled with the field's name.
 *
 * @param mixed $attachment actor_profile attachment rows
 * @return list<array{url:string,title:string}>
 */
function ap_bsky_profile_links_from_fields($attachment): array
{
    $out = [];
    $seen = [];
    if (!is_array($attachment)) {
        return $out;
    }
    foreach ($attachment as $row) {
        if (!is_array($row)) {
            continue;
        }
        $value = (string) ($row['value'] ?? '');
        $url = '';
        if (preg_match('~href\s*=\s*["\'](https://[^"\'\s]+)["\']~i', $value, $m)) {
            $url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else {
            $plain = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (preg_match('~^https://\S+$~i', $plain)) {
                $url = $plain;
            } elseif (preg_match('~^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?:/\S*)?$~i', $plain)) {
                // Bare "example.com/page" values, as Mastodon fields often hold.
                $url = 'https://' . $plain;
            }
        }
        $url = rtrim($url, '.,;:!?)');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        if ($url === '' || $host === '' || strlen($url) > 2000 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            continue;
        }
        if (isset($seen[$url])) {
            continue;
        }
        $seen[$url] = true;
        $title = trim(preg_replace('/\s+/u', ' ', ap_fix_utf8((string) ($row['name'] ?? ''))) ?? '');
        if ($title !== '' && ap_bsky_grapheme_length($title) > 40) {
            $title = function_exists('grapheme_substr')
                ? (string) grapheme_substr($title, 0, 40)
                : mb_substr($title, 0, 40);
        }
        $out[] = ['url' => $url, 'title' => $title];
        if (count($out) >= AP_BSKY_PROFILE_LINKS_MAX) {
            break;
        }
    }
    return $out;
}

/**
 * Make the linked Bluesky account's app.bsky.actor.link records match the
 * VAAK profile's link fields and return the profile's new `links` order:
 * VAAK's links first, then links added on Bluesky itself (kept, never
 * deleted) while there is room. Records VAAK made for links since removed
 * from VAAK come back in `stale`, to delete once the profile no longer
 * points at them. `links` is null when nothing should change.
 *
 * @param list<array{url:string,title:string}> $wanted
 * @param mixed $currentLinks the profile record's links field now
 * @return array{links:?list<array{uri:string,cid:string}>,stale:list<string>,error?:string}
 */
function ap_bsky_profile_links_sync(
    int $ownerUserId,
    string $pds,
    string $did,
    string $access,
    array $wanted,
    $currentLinks
): array {
    ap_bsky_profile_links_migrate();
    $owned = [];
    try {
        $st = ap_db()->prepare('SELECT bsky_uri FROM bsky_profile_links WHERE owner_user_id = ?');
        $st->execute([$ownerUserId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
            $owned[(string) $u] = true;
        }
    } catch (Throwable $e) {
        return ['links' => null, 'stale' => [], 'error' => 'Link history lookup failed'];
    }
    if ($wanted === [] && $owned === []) {
        // Nothing from VAAK, now or before: leave Bluesky's own links as they are.
        return ['links' => null, 'stale' => []];
    }

    // Every link record in the repo, by URI.
    $records = [];
    $cursor = null;
    for ($page = 0; $page < 3; $page++) {
        $q = ['repo' => $did, 'collection' => 'app.bsky.actor.link', 'limit' => 100];
        if ($cursor !== null) {
            $q['cursor'] = $cursor;
        }
        $list = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', $q, null, $access, 10);
        if (empty($list['ok'])) {
            return ['links' => null, 'stale' => [], 'error' => (string) ($list['error'] ?? 'listRecords failed')];
        }
        foreach ((array) ($list['json']['records'] ?? []) as $r) {
            if (is_array($r) && is_string($r['uri'] ?? null) && is_string($r['cid'] ?? null) && is_array($r['value'] ?? null)) {
                $records[$r['uri']] = $r;
            }
        }
        $cursor = isset($list['json']['cursor']) && is_string($list['json']['cursor']) ? $list['json']['cursor'] : null;
        if ($cursor === null) {
            break;
        }
    }

    $refs = [];
    $used = [];
    $remember = ap_db()->prepare(
        'INSERT INTO bsky_profile_links (bsky_uri, owner_user_id, url, created_at) VALUES (?, ?, ?, ?)
         ON CONFLICT (bsky_uri) DO UPDATE SET url = excluded.url'
    );
    foreach ($wanted as $w) {
        $match = null;
        // Reuse a record for the same URL, VAAK's own first.
        foreach ([true, false] as $preferOwned) {
            foreach ($records as $u => $r) {
                if (!isset($used[$u]) && isset($owned[$u]) === $preferOwned
                    && (string) ($r['value']['url'] ?? '') === $w['url']) {
                    $match = $r;
                    break 2;
                }
            }
        }
        if ($match !== null) {
            $u = (string) $match['uri'];
            $ref = ['uri' => $u, 'cid' => (string) $match['cid']];
            $title = (string) ($match['value']['title'] ?? '');
            if (isset($owned[$u]) && $title !== $w['title']) {
                $value = $match['value'];
                $value['$type'] = 'app.bsky.actor.link';
                if ($w['title'] !== '') {
                    $value['title'] = $w['title'];
                } else {
                    unset($value['title']);
                }
                $rkey = substr($u, strrpos($u, '/') + 1);
                $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
                    'repo' => $did,
                    'collection' => 'app.bsky.actor.link',
                    'rkey' => $rkey,
                    'record' => $value,
                    'swapRecord' => (string) $match['cid'],
                ], $access, 10);
                if (!empty($put['ok']) && is_string($put['json']['cid'] ?? null)) {
                    $ref['cid'] = (string) $put['json']['cid'];
                }
            }
            $used[$u] = true;
            $refs[] = $ref;
            continue;
        }
        $value = [
            '$type' => 'app.bsky.actor.link',
            'url' => $w['url'],
            'createdAt' => gmdate('c'),
        ];
        if ($w['title'] !== '') {
            $value['title'] = $w['title'];
        }
        $made = ap_bsky_xrpc($pds, 'com.atproto.repo.createRecord', 'POST', null, [
            'repo' => $did,
            'collection' => 'app.bsky.actor.link',
            'record' => $value,
        ], $access, 10);
        $u = (string) ($made['json']['uri'] ?? '');
        $c = (string) ($made['json']['cid'] ?? '');
        if (empty($made['ok']) || $u === '' || $c === '') {
            return ['links' => null, 'stale' => [], 'error' => (string) ($made['error'] ?? 'Could not create profile link')];
        }
        try {
            $remember->execute([$u, $ownerUserId, $w['url'], gmdate('c')]);
        } catch (Throwable $e) {
            error_log('[ap-bsky] profile_links remember: ' . $e->getMessage());
        }
        $owned[$u] = true;
        $used[$u] = true;
        $refs[] = ['uri' => $u, 'cid' => $c];
    }

    // Links added on Bluesky itself stay, after VAAK's, while there is room.
    if (is_array($currentLinks)) {
        foreach ($currentLinks as $ref) {
            $u = is_array($ref) ? (string) ($ref['uri'] ?? '') : '';
            if ($u === '' || isset($used[$u]) || isset($owned[$u]) || !isset($records[$u])) {
                continue;
            }
            if (count($refs) >= AP_BSKY_PROFILE_LINKS_MAX) {
                break;
            }
            $used[$u] = true;
            $refs[] = ['uri' => $u, 'cid' => (string) $records[$u]['cid']];
        }
    }

    $stale = [];
    foreach (array_keys($owned) as $u) {
        if (!isset($used[$u])) {
            $stale[] = (string) $u;
        }
    }
    return ['links' => $refs, 'stale' => $stale];
}

/** Delete VAAK-made link records the profile no longer shows. */
function ap_bsky_profile_links_delete_stale(int $ownerUserId, string $pds, string $did, string $access, array $stale): void
{
    $prefix = 'at://' . $did . '/app.bsky.actor.link/';
    foreach ($stale as $u) {
        $u = (string) $u;
        if (!str_starts_with($u, $prefix)) {
            continue;
        }
        $del = ap_bsky_xrpc($pds, 'com.atproto.repo.deleteRecord', 'POST', null, [
            'repo' => $did,
            'collection' => 'app.bsky.actor.link',
            'rkey' => substr($u, strlen($prefix)),
        ], $access, 10);
        if (!empty($del['ok']) || (int) ($del['status'] ?? 0) === 404) {
            try {
                ap_db()->prepare('DELETE FROM bsky_profile_links WHERE bsky_uri = ? AND owner_user_id = ?')
                    ->execute([$u, $ownerUserId]);
            } catch (Throwable $e) {
                // retried on the next sync
            }
        }
    }
}

/**
 * Push VAAK actor_profile (name, summary, icon, banner) onto the linked Bluesky
 * app.bsky.actor.profile record. Bio truncated to 256 graphemes with a link to
 * the full HTML profile when needed.
 *
 * @return array{ok:bool,error?:string,truncated?:bool}
 */
function ap_bsky_sync_profile_from_vaak(int $ownerUserId, ?string $actorKey = null): array
{
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    if ($actorKey === null || $actorKey === '') {
        try {
            $st = ap_db()->prepare('SELECT actor_key, username FROM ap_users WHERE id = ? LIMIT 1');
            $st->execute([$ownerUserId]);
            $u = $st->fetch();
            $actorKey = is_array($u)
                ? (string) ($u['actor_key'] ?? $u['username'] ?? '')
                : '';
        } catch (Throwable $e) {
            $actorKey = '';
        }
    }
    if ($actorKey === '') {
        return ['ok' => false, 'error' => 'Missing VAAK actor key'];
    }
    if (!function_exists('ap_profile_get')) {
        return ['ok' => false, 'error' => 'Profile helpers unavailable'];
    }
    $prof = ap_profile_get($actorKey);
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No access token')];
    }
    $access = (string) $tok['access'];
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    if ($did === '') {
        return ['ok' => false, 'error' => 'Missing DID'];
    }

    $profileUrl = 'https://mkultra.monster/vaak/users/' . rawurlencode($actorKey);
    $bio = ap_bsky_bio_from_vaak_summary((string) ($prof['summary'] ?? ''), $profileUrl);
    $displayName = trim((string) ($prof['name'] ?? ''));
    if (mb_strlen($displayName) > 64) {
        $displayName = mb_substr($displayName, 0, 64);
    }

    $avatarBlob = null;
    $bannerBlob = null;
    $iconUrl = (string) ($prof['icon_url'] ?? '');
    $imageUrl = (string) ($prof['image_url'] ?? '');
    if ($iconUrl !== '') {
        $img = ap_bsky_fetch_image_bytes($iconUrl);
        if (!empty($img['ok'])) {
            $up = ap_bsky_upload_blob($pds, $access, (string) $img['bytes'], (string) $img['mime']);
            if (!empty($up['ok'])) {
                $avatarBlob = $up['blob'];
            } elseif (($up['status'] ?? 0) === 401 || str_contains((string) ($up['error'] ?? ''), 'Expired')) {
                $tok = ap_bsky_access_token($ownerUserId, true);
                if (!empty($tok['ok'])) {
                    $access = (string) $tok['access'];
                    $up = ap_bsky_upload_blob($pds, $access, (string) $img['bytes'], (string) $img['mime']);
                    if (!empty($up['ok'])) {
                        $avatarBlob = $up['blob'];
                    }
                }
            }
        }
    }
    if ($imageUrl !== '') {
        $img = ap_bsky_fetch_image_bytes($imageUrl);
        if (!empty($img['ok'])) {
            $up = ap_bsky_upload_blob($pds, $access, (string) $img['bytes'], (string) $img['mime']);
            if (!empty($up['ok'])) {
                $bannerBlob = $up['blob'];
            }
        }
    }

    // Preserve existing profile fields we don't manage (e.g. createdAt) when present
    $existing = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
    ], null, $access, 10);
    $record = ['$type' => 'app.bsky.actor.profile'];
    if (!empty($existing['ok']) && is_array($existing['json']['value'] ?? null)) {
        $record = $existing['json']['value'];
        $record['$type'] = 'app.bsky.actor.profile';
    }
    if ($displayName !== '') {
        $record['displayName'] = $displayName;
    }
    $record['description'] = (string) ($bio['description'] ?? '');
    if (is_array($avatarBlob)) {
        $record['avatar'] = $avatarBlob;
    }
    if (is_array($bannerBlob)) {
        $record['banner'] = $bannerBlob;
    }
    // Profile links: VAAK fields that hold a link become Bluesky profile links.
    $linkSync = null;
    if (ap_bsky_profile_links_enabled()) {
        $linkSync = ap_bsky_profile_links_sync(
            $ownerUserId,
            $pds,
            $did,
            $access,
            ap_bsky_profile_links_from_fields($prof['attachment'] ?? []),
            $record['links'] ?? null
        );
        if (is_array($linkSync['links'] ?? null)) {
            if ($linkSync['links'] !== []) {
                $record['links'] = $linkSync['links'];
            } else {
                unset($record['links']);
            }
        } elseif (!empty($linkSync['error'])) {
            error_log('[ap-bsky] profile links skipped: ' . (string) $linkSync['error']);
        }
    }
    // Keep pinnedPost in sync with the newest VAAK pin that has a Bluesky twin.
    // (Bluesky supports a single profile pin; VAAK allows up to 5.)
    $pinRef = ap_bsky_pinned_strong_ref_from_vaak($ownerUserId);
    if ($pinRef !== null) {
        $record['pinnedPost'] = $pinRef;
    } else {
        // A routine VAAK profile update must not erase a valid Bluesky pin.
        // Explicit unpin actions use ap_bsky_sync_pin_to_bluesky(), which is
        // responsible for clearing pinnedPost after the user unpins locally.
    }

    $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
        'record' => $record,
    ], $access, 20);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
                'repo' => $did,
                'collection' => 'app.bsky.actor.profile',
                'rkey' => 'self',
                'record' => $record,
            ], (string) $tok['access'], 20);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'putRecord failed'), 'truncated' => !empty($bio['truncated'])];
    }
    if (is_array($linkSync) && !empty($linkSync['stale'])) {
        ap_bsky_profile_links_delete_stale($ownerUserId, $pds, $did, $access, $linkSync['stale']);
    }
    return [
        'ok' => true,
        'truncated' => !empty($bio['truncated']),
        'links' => is_array($linkSync['links'] ?? null) ? count($linkSync['links']) : null,
    ];
}

/**
 * Strong ref for the FIRST Bluesky segment of a VAAK note's mirror.
 *
 * Long posts split into a self-thread on Bluesky. bsky_crossposts keeps the
 * *tip* (last chunk, so replies nest under it), which is the wrong post to pin:
 * it is often just the trailing hashtags. Pins, and anything else that should
 * point at "the post", use the root segment. Order: Note.blueskyUri (always
 * segment 0), the tip's reply root when that root belongs to the same note,
 * bsky_post_links (prefers root), then the tip map for single-segment mirrors.
 *
 * @return array{uri:string,cid:string}|null
 */
function ap_bsky_mirror_root_strong_ref(string $noteId, int $ownerUserId): ?array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '') {
        return null;
    }
    $finish = static function (string $uri, string $cid) use ($ownerUserId): ?array {
        $uri = trim($uri);
        if (!str_starts_with($uri, 'at://')) {
            return null;
        }
        if ($cid !== '') {
            return ['uri' => $uri, 'cid' => $cid];
        }
        return function_exists('ap_bsky_resolve_strong_ref') ? ap_bsky_resolve_strong_ref($uri, $ownerUserId) : null;
    };
    ap_bsky_crossposts_migrate();
    ap_bsky_post_links_migrate();
    $sameNote = static function (string $uri) use ($noteId): bool {
        try {
            $st = ap_db()->prepare(
                'SELECT 1 FROM bsky_post_links WHERE bsky_uri = ? AND (fediverse_id IN (?, ?) OR ap_object_id IN (?, ?))
                 UNION ALL
                 SELECT 1 FROM bsky_crossposts WHERE bsky_uri = ? AND note_id IN (?, ?)
                 LIMIT 1'
            );
            $st->execute([$uri, $noteId, $noteId . '/', $noteId, $noteId . '/', $uri, $noteId, $noteId . '/']);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    };

    // 1) Note.blueskyUri / blueskyCid: written from the publish result's first segment.
    try {
        $st = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $raw = $st->fetchColumn();
        $j = is_string($raw) ? json_decode($raw, true) : null;
        $obj = is_array($j) ? ($j['object'] ?? $j) : null;
        if (is_array($obj) && is_string($obj['blueskyUri'] ?? null) && str_starts_with($obj['blueskyUri'], 'at://')) {
            $ref = $finish((string) $obj['blueskyUri'], is_string($obj['blueskyCid'] ?? null) ? (string) $obj['blueskyCid'] : '');
            if ($ref !== null) {
                return $ref;
            }
        }
    } catch (Throwable $e) {
        // fall through
    }

    $map = function_exists('ap_bsky_crosspost_by_note_id') ? ap_bsky_crosspost_by_note_id($noteId) : null;
    $tipUri = is_array($map) ? trim((string) ($map['bsky_uri'] ?? '')) : '';
    $tipCid = is_array($map) ? trim((string) ($map['bsky_cid'] ?? '')) : '';

    // 2) Tip is a split tail: its thread root is segment 0 when that root is the same note.
    if ($tipUri !== '') {
        try {
            $st = ap_db()->prepare('SELECT reply_root FROM bsky_posts WHERE bsky_uri = ? LIMIT 1');
            $st->execute([$tipUri]);
            $rootUri = trim((string) ($st->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $rootUri = '';
        }
        if ($rootUri !== '' && $rootUri !== $tipUri && $sameNote($rootUri)) {
            $ref = $finish($rootUri, '');
            if ($ref !== null) {
                return $ref;
            }
        }
    }

    // 3) Segment index (prefers the thread root when bsky_posts knows it).
    if (function_exists('ap_bsky_post_link_by_fedi')) {
        $link = ap_bsky_post_link_by_fedi($noteId);
        if (is_array($link) && !empty($link['bsky_uri'])) {
            $ref = $finish((string) $link['bsky_uri'], (string) ($link['bsky_cid'] ?? ''));
            if ($ref !== null) {
                return $ref;
            }
        }
    }

    // 4) Single-segment mirror: the tip is the post.
    if ($tipUri !== '') {
        return $finish($tipUri, $tipCid);
    }
    return null;
}

/**
 * Newest VAAK pin of this owner that has a Bluesky mirror → strongRef for
 * profile.pinnedPost (always the first segment of a split mirror).
 *
 * @return array{uri:string,cid:string}|null
 */
function ap_bsky_pinned_strong_ref_from_vaak(int $ownerUserId): ?array
{
    if ($ownerUserId < 1 || !function_exists('ap_masto_pinned_statuses')) {
        return null;
    }
    // Scope to this owner: without an actor key the list is the default owner's.
    $actorId = function_exists('ap_db_owner_actor_id_for_user_id') ? ap_db_owner_actor_id_for_user_id($ownerUserId) : '';
    $actorKey = $actorId !== '' ? (string) basename(rtrim($actorId, '/')) : '';
    if ($actorKey === '') {
        return null;
    }
    try {
        $pins = ap_masto_pinned_statuses(5, $actorKey);
    } catch (Throwable $e) {
        return null;
    }
    foreach ($pins as $prow) {
        if (!is_array($prow)) {
            continue;
        }
        $noteId = rtrim((string) ($prow['note_id'] ?? ''), '/');
        if ($noteId === '') {
            continue;
        }
        $ref = ap_bsky_mirror_root_strong_ref($noteId, $ownerUserId);
        if ($ref !== null) {
            return $ref;
        }
    }
    return null;
}

/**
 * Read pinnedPost from the linked Bluesky actor profile.
 *
 * @return array{uri:string,cid:string}|null
 */
function ap_bsky_get_profile_pinned_post(int $ownerUserId): ?array
{
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return null;
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return null;
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    if ($did === '') {
        return null;
    }
    $existing = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
    ], null, (string) $tok['access'], 12);
    if (empty($existing['ok']) || !is_array($existing['json']['value'] ?? null)) {
        return null;
    }
    $pin = $existing['json']['value']['pinnedPost'] ?? null;
    if (!is_array($pin)) {
        return null;
    }
    $uri = (string) ($pin['uri'] ?? '');
    $cid = (string) ($pin['cid'] ?? '');
    if ($uri === '' || $cid === '' || !str_starts_with($uri, 'at://')) {
        return null;
    }
    return ['uri' => $uri, 'cid' => $cid];
}

/**
 * Remove pinnedPost from the linked Bluesky actor profile.
 *
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_clear_profile_pinned_post(int $ownerUserId): array
{
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No access token')];
    }
    $access = (string) $tok['access'];
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    if ($did === '') {
        return ['ok' => false, 'error' => 'Missing DID'];
    }
    $existing = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
    ], null, $access, 12);
    $record = ['$type' => 'app.bsky.actor.profile'];
    if (!empty($existing['ok']) && is_array($existing['json']['value'] ?? null)) {
        $record = $existing['json']['value'];
        $record['$type'] = 'app.bsky.actor.profile';
    }
    unset($record['pinnedPost']);
    $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
        'record' => $record,
    ], $access, 20);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
                'repo' => $did,
                'collection' => 'app.bsky.actor.profile',
                'rkey' => 'self',
                'record' => $record,
            ], (string) $tok['access'], 20);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'putRecord failed')];
    }
    return ['ok' => true];
}

/**
 * After a Bluesky mirror lands for a note already pinned in VAAK, push pinnedPost.
 * Covers the race where Pin runs before crosspost finishes.
 */
function ap_bsky_maybe_sync_pin_after_crosspost(int $ownerUserId, string $noteId): void
{
    $noteId = rtrim(trim($noteId), '/');
    if ($ownerUserId < 1 || $noteId === '' || !function_exists('ap_masto_status_by_note_id')) {
        return;
    }
    try {
        $row = ap_masto_status_by_note_id($noteId);
        if (!is_array($row)) {
            return;
        }
        $localId = (int) ($row['local_id'] ?? 0);
        if ($localId <= 0 || !function_exists('ap_masto_status_is_pinned')) {
            return;
        }
        if (!ap_masto_status_is_pinned($localId, $ownerUserId)) {
            return;
        }
        // Twin for this note (first segment of a split mirror) — if Bluesky
        // already has it pinned, stop (no retry churn).
        $want = ap_bsky_mirror_root_strong_ref($noteId, $ownerUserId);
        $wantUri = is_array($want) ? rtrim((string) ($want['uri'] ?? ''), '/') : '';
        if ($wantUri !== '') {
            $have = ap_bsky_get_profile_pinned_post($ownerUserId);
            $haveUri = is_array($have) ? rtrim((string) ($have['uri'] ?? ''), '/') : '';
            if ($haveUri !== '' && $haveUri === $wantUri) {
                ap_log('bsky_pin_sync_after_crosspost skip=already_pinned note=' . ap_short($noteId)
                    . ' uri=' . ap_short($wantUri));
                return;
            }
        }
        // Never clear from a crosspost retry — only attach when a twin exists.
        $res = ap_bsky_sync_pin_to_bluesky($ownerUserId, false);
        if (!empty($res['ok']) && empty($res['cleared']) && !empty($res['uri'])) {
            ap_log('bsky_pin_sync_after_crosspost note=' . ap_short($noteId)
                . ' uri=' . ap_short((string) $res['uri']));
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] pin sync after crosspost: ' . $e->getMessage());
    }
}

/**
 * Push VAAK's newest pin that has a Bluesky twin to profile pinnedPost.
 * HTML profiles may show up to 5 pins; Bluesky only gets this one (latest).
 *
 * @param bool $allowClear When true (explicit Unpin only), remove Bluesky
 *        pinnedPost if no VAAK pin has a Bluesky twin. Retries / Pin must pass
 *        false so a missing twin never wipes an existing Bluesky pin.
 * @return array{ok:bool,error?:string,uri?:?string,cleared?:bool,skipped?:bool}
 */
function ap_bsky_sync_pin_to_bluesky(int $ownerUserId, bool $allowClear = false): array
{
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No access token')];
    }
    $access = (string) $tok['access'];
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    if ($did === '') {
        return ['ok' => false, 'error' => 'Missing DID'];
    }
    $pinRef = ap_bsky_pinned_strong_ref_from_vaak($ownerUserId);
    if ($pinRef === null && !$allowClear) {
        // Pin / crosspost retry with no twin yet — leave Bluesky pin untouched.
        return [
            'ok' => true,
            'uri' => null,
            'cleared' => false,
            'skipped' => true,
            'error' => 'No Bluesky twin for pinned post yet',
        ];
    }
    $existing = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
    ], null, $access, 12);
    $record = ['$type' => 'app.bsky.actor.profile'];
    if (!empty($existing['ok']) && is_array($existing['json']['value'] ?? null)) {
        $record = $existing['json']['value'];
        $record['$type'] = 'app.bsky.actor.profile';
    }
    // Already pinned to the same strongRef — treat as done (no putRecord / no retry).
    if ($pinRef !== null) {
        $cur = is_array($record['pinnedPost'] ?? null) ? $record['pinnedPost'] : null;
        $curUri = is_array($cur) ? rtrim((string) ($cur['uri'] ?? ''), '/') : '';
        $curCid = is_array($cur) ? (string) ($cur['cid'] ?? '') : '';
        $wantUri = rtrim((string) ($pinRef['uri'] ?? ''), '/');
        $wantCid = (string) ($pinRef['cid'] ?? '');
        if ($curUri !== '' && $curUri === $wantUri && ($wantCid === '' || $curCid === '' || $curCid === $wantCid)) {
            return [
                'ok' => true,
                'uri' => $wantUri,
                'cleared' => false,
                'skipped' => true,
                'error' => 'Already pinned on Bluesky',
            ];
        }
    }
    if ($pinRef !== null) {
        $record['pinnedPost'] = $pinRef;
    } else {
        unset($record['pinnedPost']);
    }
    $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
        'repo' => $did,
        'collection' => 'app.bsky.actor.profile',
        'rkey' => 'self',
        'record' => $record,
    ], $access, 20);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
                'repo' => $did,
                'collection' => 'app.bsky.actor.profile',
                'rkey' => 'self',
                'record' => $record,
            ], (string) $tok['access'], 20);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'putRecord failed')];
    }
    return [
        'ok' => true,
        'uri' => $pinRef['uri'] ?? null,
        'cleared' => $pinRef === null,
    ];
}

/**
 * Pull Bluesky profile pin into VAAK when a local twin exists.
 *
 * @return array{ok:bool,error?:string,pinned_local_id?:int,skipped?:bool,reason?:string}
 */
function ap_bsky_import_pin_to_vaak(int $ownerUserId): array
{
    $pin = ap_bsky_get_profile_pinned_post($ownerUserId);
    if ($pin === null) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'no_bluesky_pin'];
    }
    $uri = $pin['uri'];
    $noteId = null;
    if (function_exists('ap_bsky_post_link_by_uri')) {
        $link = ap_bsky_post_link_by_uri($uri);
        if (is_array($link)) {
            $noteId = rtrim((string) ($link['fediverse_id'] ?? $link['ap_object_id'] ?? ''), '/');
        }
    }
    if (($noteId === null || $noteId === '') && function_exists('ap_bsky_crosspost_by_uri')) {
        $map = ap_bsky_crosspost_by_uri($uri);
        if (is_array($map)) {
            $noteId = rtrim((string) ($map['note_id'] ?? ''), '/');
        }
    }
    // Record may carry fediverseId (Wafrn / VAAK dual-publish).
    if ($noteId === null || $noteId === '' || !str_starts_with($noteId, 'https://mkultra.monster/')) {
        $tok = ap_bsky_access_token($ownerUserId, false);
        if (empty($tok['ok'])) {
            $tok = ap_bsky_access_token($ownerUserId, true);
        }
        if (!empty($tok['ok']) && preg_match('~^at://([^/]+)/([^/]+)/([^/]+)$~', $uri, $m)) {
            $row = ap_bsky_session_row($ownerUserId);
            $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
            $got = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
                'repo' => $m[1],
                'collection' => $m[2],
                'rkey' => $m[3],
            ], null, (string) $tok['access'], 12);
            $fedi = is_array($got['json']['value'] ?? null)
                ? rtrim((string) ($got['json']['value']['fediverseId'] ?? ''), '/')
                : '';
            if ($fedi !== '' && str_starts_with($fedi, 'https://mkultra.monster/')) {
                $noteId = $fedi;
            } elseif ($fedi !== '') {
                // Index remote twin for HTML fallback; cannot masto-pin non-local notes.
                if (function_exists('ap_bsky_post_link_upsert')) {
                    ap_bsky_post_link_upsert($uri, $pin['cid'], $fedi, $fedi);
                }
                return [
                    'ok' => true,
                    'skipped' => true,
                    'reason' => 'remote_fediverse_pin',
                    'fediverse_id' => $fedi,
                    'bsky_uri' => $uri,
                ];
            }
        }
    }
    if ($noteId === null || $noteId === '' || !str_starts_with($noteId, 'https://mkultra.monster/')) {
        return [
            'ok' => true,
            'skipped' => true,
            'reason' => 'no_local_twin',
            'bsky_uri' => $uri,
        ];
    }
    $st = ap_db()->prepare('SELECT local_id FROM masto_statuses WHERE note_id = ? OR note_id = ? LIMIT 1');
    $st->execute([$noteId, $noteId . '/']);
    $localId = (int) ($st->fetchColumn() ?: 0);
    if ($localId < 1) {
        return ['ok' => false, 'error' => 'Local status row missing for ' . $noteId];
    }
    // Pin as the owning user (not whatever request actor is active).
    $prev = function_exists('ap_request_actor_get') ? ap_request_actor_get() : null;
    try {
        if (preg_match('#/users/([A-Za-z0-9_]+)/notes/#', $noteId, $um)
            && function_exists('ap_request_actor_set')) {
            ap_request_actor_set(strtolower($um[1]));
        }
        $res = function_exists('ap_masto_status_pin')
            ? ap_masto_status_pin($localId)
            : ['ok' => false, 'error' => 'pin unavailable'];
    } finally {
        if (function_exists('ap_request_actor_set')) {
            if (is_array($prev) && !empty($prev['key'])) {
                ap_request_actor_set((string) $prev['key']);
            } else {
                ap_request_actor_set(null);
            }
        }
    }
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => (string) ($res['error'] ?? 'pin failed')];
    }
    return ['ok' => true, 'pinned_local_id' => $localId, 'note_id' => $noteId, 'bsky_uri' => $uri];
}

/** Bluesky post text limit (grapheme clusters). */
const AP_BSKY_POST_GRAPHEME_LIMIT = 300;

function ap_bsky_grapheme_length(string $text): int
{
    if (function_exists('grapheme_strlen')) {
        $n = grapheme_strlen($text);
        return is_int($n) ? $n : mb_strlen($text);
    }
    return mb_strlen($text);
}

/**
 * Split plain text into Bluesky-sized thread segments (prefer paragraph / sentence / word breaks).
 *
 * @return list<string>
 */
function ap_bsky_split_thread_text(string $text, int $limit = AP_BSKY_POST_GRAPHEME_LIMIT): array
{
    $text = trim(ap_fix_utf8($text));
    if ($text === '') {
        return [];
    }
    if (ap_bsky_grapheme_length($text) <= $limit) {
        return [$text];
    }
    $parts = [];
    $remaining = $text;
    while ($remaining !== '') {
        if (ap_bsky_grapheme_length($remaining) <= $limit) {
            $parts[] = $remaining;
            break;
        }
        $chunk = function_exists('grapheme_substr')
            ? (string) grapheme_substr($remaining, 0, $limit)
            : mb_substr($remaining, 0, $limit);
        $breakAt = -1;
        foreach (["\n\n", "\n", '. ', '? ', '! ', '; ', ', ', ' '] as $sep) {
            $pos = mb_strrpos($chunk, $sep);
            if ($pos !== false && $pos >= (int) ($limit * 0.45)) {
                $breakAt = $pos + (($sep === ' ' || str_ends_with($sep, ' ')) ? mb_strlen(rtrim($sep)) : mb_strlen($sep));
                // Keep the punctuation with the chunk for ". " style seps
                if (in_array($sep, ['. ', '? ', '! ', '; ', ', '], true)) {
                    $breakAt = $pos + 1; // include punctuation, drop following space into next
                }
                break;
            }
        }
        if ($breakAt > 0) {
            $piece = trim(mb_substr($chunk, 0, $breakAt));
            $remaining = ltrim(mb_substr($remaining, $breakAt));
        } else {
            $piece = trim($chunk);
            $remaining = ltrim(function_exists('grapheme_substr')
                ? (string) grapheme_substr($remaining, $limit)
                : mb_substr($remaining, $limit));
        }
        if ($piece !== '') {
            $parts[] = $piece;
        }
        if (count($parts) > 40) { // safety
            if ($remaining !== '') {
                $parts[] = function_exists('grapheme_substr')
                    ? (string) grapheme_substr($remaining, 0, $limit)
                    : mb_substr($remaining, 0, $limit);
            }
            break;
        }
    }
    return $parts;
}

/**
 * Drop the run of fediverse-style @user@host handles at the start of a reply
 * mirrored to Bluesky ("@ada@remote.example @bea@other.example hi" -> "hi").
 * Stops at the first word that is not one. Bluesky handles (@alice.bsky.social,
 * or the @alice.bsky.social@bsky.app alias) and bare local @user stay, since
 * those become mention facets or were typed on purpose. Handles later in the
 * text are untouched.
 */
function ap_bsky_strip_leading_fedi_mentions(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $out = $text;
    while (preg_match('/^\s*@([^\s@]+)@([^\s@]+\.[^\s@]+?)[.,:;!?]*(?=\s|$)/u', $out, $m)) {
        if (strtolower($m[2]) === 'bsky.app') {
            break;
        }
        $out = (string) substr($out, strlen($m[0]));
    }
    return $out === $text ? $text : trim($out);
}

/**
 * Build app.bsky.richtext.facet list for URLs and hashtags (byte offsets).
 *
 * @return list<array<string,mixed>>
 */
function ap_bsky_build_facets(string $text): array
{
    $facets = [];
    $bytes = $text; // PHP strings are byte arrays; offsets must be UTF-8 byte indexes

    // URLs (http/https)
    if (preg_match_all('#https?://[^\s<>"\']+#iu', $text, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $hit) {
            $raw = $hit[0];
            $byteStart = $hit[1];
            // Trim trailing punctuation commonly glued to URLs
            $trimmed = rtrim($raw, '.,;:!?)】」\'"');
            $byteEnd = $byteStart + strlen($trimmed);
            if ($byteEnd <= $byteStart) {
                continue;
            }
            $uri = $trimmed;
            $facets[] = [
                'index' => ['byteStart' => $byteStart, 'byteEnd' => $byteEnd],
                'features' => [[
                    '$type' => 'app.bsky.richtext.facet#link',
                    'uri' => $uri,
                ]],
            ];
        }
    }

    // Hashtags: #tag (unicode letters/numbers/underscore)
    if (preg_match_all('/(^|[^[:alnum:]_])#([\p{L}\p{N}_]+)/u', $text, $m, PREG_OFFSET_CAPTURE)) {
        $n = count($m[0]);
        for ($i = 0; $i < $n; $i++) {
            $full = $m[0][$i][0];
            $fullStart = $m[0][$i][1];
            $tag = $m[2][$i][0];
            // byte offset of '#' within the full match
            $hashPos = strpos($full, '#');
            if ($hashPos === false) {
                continue;
            }
            $byteStart = $fullStart + $hashPos;
            $byteEnd = $byteStart + strlen('#' . $tag);
            if ($tag === '' || $byteEnd <= $byteStart) {
                continue;
            }
            $facets[] = [
                'index' => ['byteStart' => $byteStart, 'byteEnd' => $byteEnd],
                'features' => [[
                    '$type' => 'app.bsky.richtext.facet#tag',
                    'tag' => $tag,
                ]],
            ];
        }
    }


    // @handles with a domain (Bluesky) — mention/link facets so clients link them.
    // Bare @user without a dot is ambiguous across networks; skip those here.
    if (preg_match_all('/(^|[^A-Za-z0-9_@])@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})(?![A-Za-z0-9.@])/u', $text, $hm, PREG_OFFSET_CAPTURE)) {
        $hn = count($hm[0]);
        for ($hi = 0; $hi < $hn; $hi++) {
            $full = $hm[0][$hi][0];
            $fullStart = $hm[0][$hi][1];
            $handleRaw = $hm[2][$hi][0];
            $handle = strtolower($handleRaw);
            $atPos = strpos($full, '@');
            if ($atPos === false || $handle === '') {
                continue;
            }
            $byteStart = $fullStart + $atPos;
            $byteEnd = $byteStart + strlen('@' . $handleRaw);
            if ($byteEnd <= $byteStart) {
                continue;
            }
            $did = function_exists('ap_bsky_resolve_handle_did')
                ? ap_bsky_resolve_handle_did($handle, 0)
                : null;
            if (is_string($did) && str_starts_with($did, 'did:')) {
                $facets[] = [
                    'index' => ['byteStart' => $byteStart, 'byteEnd' => $byteEnd],
                    'features' => [[
                        '$type' => 'app.bsky.richtext.facet#mention',
                        'did' => $did,
                    ]],
                ];
            } else {
                $facets[] = [
                    'index' => ['byteStart' => $byteStart, 'byteEnd' => $byteEnd],
                    'features' => [[
                        '$type' => 'app.bsky.richtext.facet#link',
                        'uri' => 'https://bsky.app/profile/' . rawurlencode($handle),
                    ]],
                ];
            }
        }
    }

    usort($facets, static fn($a, $b) => ($a['index']['byteStart'] <=> $b['index']['byteStart']));
    return $facets;
}

/**
 * @param list<array{alt?:string,blob:array}> $images
 * @param array{blob:array,alt?:string,aspectRatio?:array{width:int,height:int}}|null $video
 * @param array{uri:string,cid:string}|null $quoteRef  Quote target strongRef
 * @return array{ok:bool,error?:string,uri?:string,cid?:string}
 */
function ap_bsky_create_post(
    string $pdsHost,
    string $accessJwt,
    string $did,
    string $text,
    ?array $reply = null,
    array $images = [],
    ?string $createdAt = null,
    ?string $fediverseId = null,
    ?array $quoteRef = null,
    ?array $video = null,
    array $extraRecord = []
): array {
    if ($text !== '' && function_exists('ap_collapse_duplicate_leading_mentions')) {
        $text = ap_collapse_duplicate_leading_mentions($text);
    }
    $record = [
        '$type' => 'app.bsky.feed.post',
        'text' => $text,
        'createdAt' => $createdAt !== null && $createdAt !== '' ? $createdAt : gmdate('c'),
    ];
    // Dual-publish marker (extra lexicon field; PDS preserves it).
    // Semantics (Wafrn): fediverseId means this Bluesky post is a *mirror* of the
    // canonical ActivityPub Note ("I'm just mirroring"); the AP id is the real post.
    if (is_string($fediverseId) && str_starts_with($fediverseId, 'https://')) {
        $record['fediverseId'] = $fediverseId;
    }
    // Wafrn's Bluesky Ask answer marker: askUri names the
    // net.wafrn.feed.ask record this post answers.
    $askUri = $extraRecord['askUri'] ?? null;
    if (is_string($askUri) && preg_match('~^at://did:[a-z]+:[a-zA-Z0-9._:%-]+/net\.wafrn\.feed\.ask/[A-Za-z0-9._~:-]+$~', $askUri)) {
        $record['askUri'] = $askUri;
    }
    $facets = ap_bsky_build_facets($text);
    if ($facets !== []) {
        $record['facets'] = $facets;
    }
    if (is_array($reply)) {
        $record['reply'] = $reply;
    }
    $quoteEmbed = null;
    if (is_array($quoteRef) && !empty($quoteRef['uri']) && !empty($quoteRef['cid'])
        && str_starts_with((string) $quoteRef['uri'], 'at://')) {
        $quoteEmbed = [
            '$type' => 'app.bsky.embed.record',
            'record' => [
                'uri' => (string) $quoteRef['uri'],
                'cid' => (string) $quoteRef['cid'],
            ],
        ];
    }
    // Bluesky: at most one video OR up to 4 images (not both). Prefer video when present.
    $mediaEmbed = null;
    if (is_array($video) && isset($video['blob']) && is_array($video['blob'])) {
        $videoEmbed = [
            '$type' => 'app.bsky.embed.video',
            'video' => $video['blob'],
        ];
        $alt = trim((string) ($video['alt'] ?? ''));
        if ($alt !== '') {
            $videoEmbed['alt'] = $alt;
        }
        if (isset($video['aspectRatio']) && is_array($video['aspectRatio'])) {
            $aw = (int) ($video['aspectRatio']['width'] ?? 0);
            $ah = (int) ($video['aspectRatio']['height'] ?? 0);
            if ($aw >= 1 && $ah >= 1) {
                $videoEmbed['aspectRatio'] = ['width' => $aw, 'height' => $ah];
            }
        }
        $mediaEmbed = $videoEmbed;
    } elseif ($images !== []) {
        $imgs = [];
        foreach (array_slice($images, 0, 4) as $img) {
            if (!is_array($img) || !isset($img['blob']) || !is_array($img['blob'])) {
                continue;
            }
            $imgs[] = [
                'alt' => (string) ($img['alt'] ?? ''),
                'image' => $img['blob'],
            ];
        }
        if ($imgs !== []) {
            $mediaEmbed = [
                '$type' => 'app.bsky.embed.images',
                'images' => $imgs,
            ];
        }
    }
    if ($mediaEmbed !== null && $quoteEmbed !== null) {
        $record['embed'] = [
            '$type' => 'app.bsky.embed.recordWithMedia',
            'record' => $quoteEmbed,
            'media' => $mediaEmbed,
        ];
    } elseif ($mediaEmbed !== null) {
        $record['embed'] = $mediaEmbed;
    } elseif ($quoteEmbed !== null) {
        $record['embed'] = $quoteEmbed;
    }
    $put = ap_bsky_xrpc($pdsHost, 'com.atproto.repo.createRecord', 'POST', null, [
        'repo' => $did,
        'collection' => 'app.bsky.feed.post',
        'record' => $record,
    ], $accessJwt, 8);
    if (empty($put['ok'])) {
        $out = ['ok' => false, 'error' => (string) ($put['error'] ?? 'createRecord failed')];
        if (ap_bsky_result_is_rate_limited($put)) {
            $out['rate_limited'] = true;
            $out['retry_after_sec'] = ap_bsky_result_retry_after_sec($put);
            $out['error'] = 'Rate limit exceeded';
        }
        return $out;
    }
    $uri = (string) ($put['json']['uri'] ?? '');
    $cid = (string) ($put['json']['cid'] ?? '');
    if ($uri === '' || $cid === '') {
        return ['ok' => false, 'error' => 'createRecord missing uri/cid'];
    }
    return ['ok' => true, 'uri' => $uri, 'cid' => $cid];
}

/**
 * Attach dual-publish markers onto the canonical AS2 Note (AP = "actually me").
 * Bluesky stays on blueskyUri / blueskyCid. `url` stays a single https string.
 * Pleroma/Soapbox rejects a url list and any non-http(s) value, which made
 * pinned mirrors refetch forever. Wafrn reads blueskyUri, not the url Link.
 *
 * @param array<string,mixed> $note
 * @return array<string,mixed>
 */
function ap_note_attach_bsky_proxy(array $note, string $bskyUri, ?string $bskyCid = null): array
{
    $bskyUri = trim($bskyUri);
    if ($bskyUri === '' || !str_starts_with($bskyUri, 'at://')) {
        return $note;
    }
    $htmlUrl = '';
    if (isset($note['url'])) {
        if (is_string($note['url']) && str_starts_with($note['url'], 'https://')) {
            $htmlUrl = $note['url'];
        } elseif (is_array($note['url'])) {
            foreach ($note['url'] as $u) {
                if (is_string($u) && str_starts_with($u, 'https://')) {
                    $htmlUrl = $u;
                    break;
                }
                if (is_array($u) && isset($u['href']) && is_string($u['href']) && str_starts_with($u['href'], 'https://')) {
                    $htmlUrl = $u['href'];
                    break;
                }
            }
        }
    }
    if ($htmlUrl === '' && isset($note['id']) && is_string($note['id']) && str_starts_with($note['id'], 'https://')) {
        $htmlUrl = $note['id'];
    }
    if ($htmlUrl !== '') {
        $note['url'] = $htmlUrl;
    } else {
        unset($note['url']);
    }
    $note['blueskyUri'] = $bskyUri;
    if (is_string($bskyCid) && $bskyCid !== '') {
        $note['blueskyCid'] = $bskyCid;
    }
    return $note;
}

/**
 * Best-effort cross-post of a VAAK status to the user's connected Bluesky account.
 * Public only. Silent-public/unlisted and followers-only posts stay on the
 * Fediverse and are never mirrored to Bluesky.
 *
 * Prefer calling this *before* ActivityPub fan-out so the Create can include FEP-fffd
 * proxy links (Wafrn / multi-protocol clients merge AP+Bluesky copies).
 *
 * @param list<int> $mediaLocalIds
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string,cid?:string,uris?:list<string>,cids?:list<string>,posts?:int}
 */
function ap_bsky_crosspost_status(
    int $ownerUserId,
    string $plainText,
    string $visibility = 'public',
    array $mediaLocalIds = [],
    string $spoilerText = '',
    ?string $inReplyTo = null,
    ?string $quoteObjectId = null,
    ?string $fediverseId = null,
    array $extraRootRecord = []
): array {
    if ($ownerUserId < 1) {
        return ['ok' => false, 'skipped' => true, 'error' => 'No owner'];
    }
    $visibility = strtolower(trim($visibility));
    if ($visibility !== 'public') {
        return ['ok' => true, 'skipped' => true, 'error' => 'Visibility not cross-posted'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky not connected'];
    }

    // Interactive web publishes get a hard wall-clock budget so Bluesky DNS/PDS
    // blips cannot pin PHP-FPM workers. CLI retries (backfill) get a longer budget.
    $isCli = (PHP_SAPI === 'cli');
    $budgetSec = $isCli ? AP_BSKY_CROSSPOST_BUDGET_CLI : AP_BSKY_CROSSPOST_BUDGET_WEB;
    ap_bsky_budget_begin($budgetSec);
    try {
        return ap_bsky_crosspost_status_inner(
            $ownerUserId,
            $plainText,
            $visibility,
            $mediaLocalIds,
            $spoilerText,
            $inReplyTo,
            $quoteObjectId,
            $fediverseId,
            $row,
            $isCli,
            $extraRootRecord
        );
    } finally {
        ap_bsky_budget_clear();
    }
}

/** True when any VAAK media row is a glTF/GLB 3D model. */
function ap_bsky_media_rows_have_model(array $mediaRows): bool
{
    foreach ($mediaRows as $m) {
        if (!is_array($m)) {
            continue;
        }
        $mime = strtolower((string) ($m['mime'] ?? $m['content_type'] ?? ''));
        if ($mime === 'model/gltf-binary' || $mime === 'model/gltf+json') {
            return true;
        }
        $url = (string) ($m['public_url'] ?? $m['url'] ?? $m['remote_url'] ?? '');
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        if (str_ends_with($path, '.glb') || str_ends_with($path, '.gltf')) {
            return true;
        }
    }
    return false;
}

/**
 * Bluesky mirror text for a post with a 3D model: appends a link to the VAAK
 * post, where the model viewer is. Unchanged without an https post URL or
 * when the link is already there.
 */
function ap_bsky_text_with_model_link(string $plainText, string $postUrl): string
{
    if (!str_starts_with($postUrl, 'https://')) {
        return $plainText;
    }
    if (!function_exists('ap_note_model_view_url')) {
        require_once __DIR__ . '/ap-r2.php';
    }
    $postUrl = ap_note_model_view_url($postUrl);
    if (str_contains($plainText, $postUrl)) {
        return $plainText;
    }
    $line = 'View the 3D model on VAAK: ' . $postUrl;
    return $plainText !== '' ? ($plainText . "\n\n" . $line) : $line;
}

/**
 * Local VAAK accounts that have a Bluesky account: lowercased actor key =>
 * Bluesky handle. Read once per request.
 *
 * @return array<string,string>
 */
function ap_bsky_local_twin_handles(): array
{
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    try {
        $st = ap_db()->query(
            "SELECT u.actor_key, u.username, s.handle FROM bsky_sessions s
             JOIN ap_users u ON u.id = s.owner_user_id
             WHERE u.disabled_at IS NULL AND s.handle IS NOT NULL AND s.handle <> ''"
        );
        foreach ($st ? $st->fetchAll() : [] as $row) {
            $handle = strtolower(trim((string) ($row['handle'] ?? '')));
            if ($handle === '' || !str_contains($handle, '.')) continue;
            foreach (['actor_key', 'username'] as $col) {
                $k = strtolower(trim((string) ($row[$col] ?? '')));
                if ($k !== '' && !isset($map[$k])) $map[$k] = $handle;
            }
        }
    } catch (Throwable $e) {
        $map = [];
    }
    return $map;
}

/**
 * Bluesky copy only: a mention of a local VAAK account (@user or
 * @user@mkultra.monster) that has a Bluesky account becomes its Bluesky
 * handle ("@cmdr_nova" -> "@valerie.bsky.mkultra.monster"), so it turns into
 * a real mention there. Other mentions stay as written.
 *
 * @param array<string,string>|null $twins actor key => handle (tests)
 */
function ap_bsky_local_mentions_to_handles(string $text, ?array $twins = null): string
{
    if (!str_contains($text, '@')) return $text;
    $twins ??= ap_bsky_local_twin_handles();
    if ($twins === []) return $text;
    $out = preg_replace_callback(
        '/(^|[^A-Za-z0-9_@\/.])@([A-Za-z][A-Za-z0-9_]{0,29})(?:@mkultra\.monster)?(?![A-Za-z0-9_@-]|\.[A-Za-z0-9])/u',
        static function (array $m) use ($twins): string {
            $handle = $twins[strtolower($m[2])] ?? '';
            return $handle !== '' ? $m[1] . '@' . $handle : $m[0];
        },
        $text
    );
    return is_string($out) ? $out : $text;
}

/**
 * Bluesky copy of a reply: drop the leading run of @handles that name the
 * parent post's author (Bluesky already shows who it answers, and its apps
 * add no handle). Other handles, and any later in the text, stay.
 *
 * @param callable(string):?string|null $resolveDid handle => DID (tests)
 */
function ap_bsky_strip_leading_parent_mention(string $text, string $parentDid, ?callable $resolveDid = null): string
{
    if (!str_starts_with($parentDid, 'did:')) return $text;
    $resolveDid ??= static fn (string $h): ?string => ap_bsky_resolve_handle_did($h, 0);
    $out = $text;
    while (preg_match('/^\s*@([A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})[,:;]?(?=\s|$)/u', $out, $m)) {
        if ($resolveDid(strtolower($m[1])) !== $parentDid) break;
        $out = (string) substr($out, strlen($m[0]));
    }
    return $out === $text ? $text : ltrim($out);
}

/** DID of a reply ref's parent post author (at://did/...), or ''. */
function ap_bsky_reply_parent_did(?array $replyRef): string
{
    $uri = (string) ($replyRef['parent']['uri'] ?? '');
    return preg_match('~^at://(did:[a-z0-9]+:[A-Za-z0-9._:%-]+)/~', $uri, $m) ? $m[1] : '';
}

/**
 * Text a VAAK post carries on its Bluesky mirror: drops VAAK's empty-body
 * sentinels, the fediverse @user@host seed on replies that thread on Bluesky,
 * a leading @handle of the parent's author, turns local @user mentions of
 * Bluesky-linked accounts into their Bluesky handle,
 * and puts a content warning in front as "CW: ...". Shared by the first
 * mirror and by edits, so an edit lands with the same shape.
 */
function ap_bsky_mirror_text(string $plainText, string $spoilerText, bool $threaded, bool $hasEmbed, string $parentDid = ''): string
{
    $plainText = trim(ap_fix_utf8($plainText));
    // VAAK stores "(media)" / "(poll)" / "(quote)" as masto_statuses sentinels for
    // empty commentary — never mirror those placeholders onto Bluesky.
    if (in_array($plainText, ['(media)', '(poll)', '(quote)'], true)) {
        $plainText = '';
    }
    // A reply that threads on Bluesky does not need the fediverse @user@host
    // seed the composer put in front: Bluesky links it by the reply ref, and
    // those handles would only show as unlinked text there.
    if ($threaded) {
        $stripped = ap_bsky_strip_leading_fedi_mentions($plainText);
        if ($stripped !== '' || $hasEmbed) {
            $plainText = $stripped;
        }
    }
    $plainText = ap_bsky_local_mentions_to_handles($plainText);
    if ($threaded && $parentDid !== '') {
        $stripped = ap_bsky_strip_leading_parent_mention($plainText, $parentDid);
        if ($stripped !== '' || $hasEmbed) {
            $plainText = $stripped;
        }
    }
    $spoilerText = trim(ap_fix_utf8($spoilerText));
    if ($spoilerText !== '') {
        $plainText = ($plainText !== '')
            ? ("CW: " . $spoilerText . "\n\n" . $plainText)
            : ('CW: ' . $spoilerText);
    }
    return $plainText;
}

/**
 * @param array<string,mixed> $row bsky_sessions row
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string,cid?:string,uris?:list<string>,cids?:list<string>,posts?:int,deferred?:bool}
 */
function ap_bsky_crosspost_status_inner(
    int $ownerUserId,
    string $plainText,
    string $visibility,
    array $mediaLocalIds,
    string $spoilerText,
    ?string $inReplyTo,
    ?string $quoteObjectId,
    ?string $fediverseId,
    array $row,
    bool $isCli,
    array $extraRootRecord = []
): array {
    // Resolve reply parent / quote target to Bluesky strongRefs when possible.
    $replyRef = null;
    $replyFallbackLink = null;
    if (is_string($inReplyTo) && $inReplyTo !== '') {
        // Profile URLs are not posts — don't treat as reply targets.
        if (preg_match('~^https://bsky\.app/profile/[^/]+/?$~i', rtrim($inReplyTo, '/'))) {
            return [
                'ok' => true,
                'skipped' => true,
                'error' => 'Reply parent is not a Bluesky post',
            ];
        }
        $parentFailure = null;
        $parent = ap_bsky_resolve_strong_ref($inReplyTo, $ownerUserId, $parentFailure);
        if ($parent === null && $parentFailure === 'cid_unavailable') {
            // The parent IS a Bluesky post; only its CID lookup failed (AppView
            // and PDS both unreachable). Retry instead of dropping the reply
            // as Fediverse-only for good.
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Reply parent record unavailable',
            ];
        }
        if ($parent === null && ap_bsky_local_parent_mirror_pending($inReplyTo)) {
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Reply parent mirror pending',
            ];
        }
        if ($parent === null) {
            // Pure Fediverse parent (Mastodon/Akkoma/etc.) with no Bluesky/Bridgy twin —
            // keep the reply on fedi only; do not orphan a root post on Bluesky.
            return [
                'ok' => true,
                'skipped' => true,
                'error' => 'Reply parent is Fediverse-only',
            ];
        }
        // Self-reply to our own split OP: nest under the tip segment, not a root sibling.
        $parent = ap_bsky_self_thread_tip_ref($parent, $ownerUserId);
        $rootUnverified = false;
        $replyRef = ap_bsky_reply_ref_for_parent($parent, $ownerUserId, $rootUnverified);
        if ($rootUnverified) {
            // Posting with root = parent would break the thread on Bluesky if
            // the parent is itself a reply. Wait until its record is readable.
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Reply thread root unavailable',
            ];
        }
    }
    $quoteRef = null;
    if (is_string($quoteObjectId) && $quoteObjectId !== '') {
        $quoteFailure = null;
        $quoteRef = ap_bsky_resolve_strong_ref($quoteObjectId, $ownerUserId, $quoteFailure);
        if ($quoteRef === null && $quoteFailure === 'cid_unavailable') {
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Quote target record unavailable',
            ];
        }
        if ($quoteRef === null) {
            // Do not turn a native Fediverse quote into a Bluesky text post
            // containing only a link. A quote mirrors only when its target has
            // a resolvable Bluesky identity (including a known dual-published
            // Fediverse/Bluesky mapping).
            return [
                'ok' => true,
                'skipped' => true,
                'error' => 'Quote target is Fediverse-only',
            ];
        }
    }
    if (ap_bsky_budget_exceeded()) {
        return ['ok' => false, 'deferred' => true, 'error' => 'Bluesky budget exceeded before auth'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false, 4);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true, 4);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No Bluesky session')];
    }
    $access = (string) $tok['access'];
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = ap_bsky_session_did($row);
    if ($did === '') {
        return ['ok' => false, 'error' => 'Missing DID'];
    }

    $plainText = ap_bsky_mirror_text(
        $plainText,
        $spoilerText,
        is_array($replyRef),
        $mediaLocalIds !== [] || $quoteRef !== null,
        ap_bsky_reply_parent_did($replyRef)
    );
    // Only append quote URL as text when we could not build a native quote embed.
    if ($quoteRef === null && is_string($quoteObjectId) && $quoteObjectId !== '' && str_starts_with($quoteObjectId, 'https://')) {
        $plainText = trim($plainText . ($plainText !== '' ? "\n\n" : '') . $quoteObjectId);
    }
    if (is_string($replyFallbackLink) && $replyFallbackLink !== '') {
        $plainText = trim('↩ re: ' . $replyFallbackLink . ($plainText !== '' ? "\n\n" . $plainText : ''));
    }

    // Upload media (first segment only). Bluesky allows 1 video XOR ≤4 images.
    $images = [];
    $videoEmbed = null;
    if ($mediaLocalIds !== [] && function_exists('ap_media_by_local_ids')) {
        if (!function_exists('ap_media_by_local_ids')) {
            require_once __DIR__ . '/ap-r2.php';
        }
        $mediaRows = ap_media_by_local_ids(array_map('intval', $mediaLocalIds));
        // Prefer the first video when present; otherwise upload images.
        $videoRow = null;
        foreach ($mediaRows as $m) {
            if (!is_array($m)) {
                continue;
            }
            $mime = strtolower((string) ($m['mime'] ?? $m['content_type'] ?? ''));
            if (str_starts_with($mime, 'video/')) {
                $videoRow = $m;
                break;
            }
        }
        // Video upload+transcode routinely exceeds the web budget — defer to CLI retry.
        if (is_array($videoRow) && !$isCli) {
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Video mirror deferred to background retry',
            ];
        }
        if (is_array($videoRow)) {
            $url = (string) ($videoRow['public_url'] ?? $videoRow['url'] ?? $videoRow['remote_url'] ?? '');
            $mime = strtolower((string) ($videoRow['mime'] ?? $videoRow['content_type'] ?? 'video/mp4'));
            if ($url !== '' && str_starts_with($url, 'https://')) {
                $fetched = ap_bsky_fetch_video_bytes($url, $mime);
                if (!empty($fetched['ok'])) {
                    $nameHint = basename(parse_url($url, PHP_URL_PATH) ?: 'video.mov');
                    $mp4 = ap_bsky_video_ensure_mp4(
                        (string) $fetched['bytes'],
                        (string) ($fetched['mime'] ?? $mime),
                        is_string($nameHint) ? $nameHint : 'video.mov'
                    );
                    if (!empty($mp4['ok'])) {
                        $upName = pathinfo(is_string($nameHint) ? $nameHint : 'video', PATHINFO_FILENAME) . '.mp4';
                        $up = ap_bsky_upload_video(
                            $pds,
                            $access,
                            $did,
                            (string) $mp4['bytes'],
                            (string) ($mp4['mime'] ?? 'video/mp4'),
                            $upName,
                            180
                        );
                        if (empty($up['ok']) && str_contains((string) ($up['error'] ?? ''), 'Expired')) {
                            $tok = ap_bsky_access_token($ownerUserId, true);
                            if (!empty($tok['ok'])) {
                                $access = (string) $tok['access'];
                                $up = ap_bsky_upload_video(
                                    $pds,
                                    $access,
                                    $did,
                                    (string) $mp4['bytes'],
                                    (string) ($mp4['mime'] ?? 'video/mp4'),
                                    $upName,
                                    180
                                );
                            }
                        }
                        if (ap_bsky_result_is_rate_limited($up)) {
                            return [
                                'ok' => false,
                                'deferred' => true,
                                'rate_limited' => true,
                                'retry_after_sec' => ap_bsky_result_retry_after_sec($up),
                                'error' => 'Rate limit exceeded',
                            ];
                        }
                        if (!empty($up['ok']) && is_array($up['blob'] ?? null)) {
                            $videoEmbed = [
                                'blob' => $up['blob'],
                                'alt' => (string) ($videoRow['description'] ?? $videoRow['alt'] ?? ''),
                            ];
                            $ar = ap_bsky_video_aspect_ratio($videoRow);
                            if ($ar !== null) {
                                $videoEmbed['aspectRatio'] = $ar;
                            }
                        } else {
                            error_log('[ap-bsky] video upload failed: ' . (string) ($up['error'] ?? 'unknown'));
                        }
                    } else {
                        error_log('[ap-bsky] video remux failed: ' . (string) ($mp4['error'] ?? 'unknown'));
                    }
                } else {
                    error_log('[ap-bsky] video fetch failed: ' . (string) ($fetched['error'] ?? 'unknown'));
                }
            }
        } else {
            foreach (array_slice($mediaRows, 0, 4) as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $mime = strtolower((string) ($m['mime'] ?? $m['content_type'] ?? ''));
                if ($mime !== '' && !str_starts_with($mime, 'image/')) {
                    continue; // skip audio / non-image
                }
                $url = (string) ($m['public_url'] ?? $m['url'] ?? $m['remote_url'] ?? '');
                if ($url === '' || !str_starts_with($url, 'https://')) {
                    continue;
                }
                $img = ap_bsky_fetch_image_bytes($url);
                if (empty($img['ok'])) {
                    continue;
                }
                $up = ap_bsky_upload_blob($pds, $access, (string) $img['bytes'], (string) $img['mime']);
                if (empty($up['ok']) && (($up['status'] ?? 0) === 401)) {
                    $tok = ap_bsky_access_token($ownerUserId, true, 4);
                    if (!empty($tok['ok'])) {
                        $access = (string) $tok['access'];
                        $up = ap_bsky_upload_blob($pds, $access, (string) $img['bytes'], (string) $img['mime']);
                    }
                }
                if (ap_bsky_result_is_rate_limited($up)) {
                    return [
                        'ok' => false,
                        'deferred' => true,
                        'rate_limited' => true,
                        'retry_after_sec' => ap_bsky_result_retry_after_sec($up),
                        'error' => 'Rate limit exceeded',
                    ];
                }
                if (!empty($up['ok']) && is_array($up['blob'] ?? null)) {
                    $images[] = [
                        'alt' => (string) ($m['description'] ?? $m['alt'] ?? ''),
                        'blob' => $up['blob'],
                    ];
                }
            }
        }
    }

    // Bluesky has no 3D model embed: point readers at the VAAK post instead.
    if (isset($mediaRows) && is_array($mediaRows) && ap_bsky_media_rows_have_model($mediaRows)) {
        $plainText = ap_bsky_text_with_model_link($plainText, is_string($fediverseId) ? $fediverseId : '');
    }

    if ($plainText === '' && $images === [] && $videoEmbed === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Nothing to cross-post'];
    }

    $segments = $plainText !== '' ? ap_bsky_split_thread_text($plainText) : [''];
    if ($segments === []) {
        $segments = [''];
    }

    $uris = [];
    $cids = [];
    $root = null;
    $parent = null;
    $fediverseId = is_string($fediverseId) && str_starts_with($fediverseId, 'https://')
        ? $fediverseId
        : null;
    foreach ($segments as $i => $segment) {
        $reply = null;
        if ($i === 0 && is_array($replyRef)) {
            $reply = $replyRef;
        } elseif ($i > 0 && is_array($root) && is_array($parent)) {
            $reply = ['root' => $root, 'parent' => $parent];
        }
        $imgs = ($i === 0) ? $images : [];
        $vid = ($i === 0) ? $videoEmbed : null;
        $qEmbed = ($i === 0) ? $quoteRef : null;
        // Avoid empty text with no embed
        if (trim($segment) === '' && $imgs === [] && $vid === null && $qEmbed === null) {
            continue;
        }
        // 2s skew between long-post segments so AppView ordering stays stable.
        $created = gmdate('c', time() + ($i * 2));
        // Only stamp fediverseId on the root post (Wafrn merge key).
        $fedi = ($i === 0) ? $fediverseId : null;
        $rootExtra = ($i === 0) ? $extraRootRecord : [];
        if (ap_bsky_budget_exceeded()) {
            return [
                'ok' => false,
                'deferred' => true,
                'error' => 'Bluesky budget exceeded before createRecord',
                'uris' => $uris,
                'cids' => $cids,
                'posts' => count($uris),
            ];
        }
        $res = ap_bsky_create_post($pds, $access, $did, $segment, $reply, $imgs, $created, $fedi, $qEmbed, $vid, $rootExtra);
        if (empty($res['ok']) && str_contains((string) ($res['error'] ?? ''), 'Expired')) {
            $tok = ap_bsky_access_token($ownerUserId, true, 4);
            if (!empty($tok['ok'])) {
                $access = (string) $tok['access'];
                $res = ap_bsky_create_post($pds, $access, $did, $segment, $reply, $imgs, $created, $fedi, $qEmbed, $vid, $rootExtra);
            }
        }
        if (empty($res['ok'])) {
            $err = (string) ($res['error'] ?? 'Bluesky create failed');
            $deferred = str_contains($err, 'budget exceeded') || str_contains($err, 'timed out');
            $out = [
                'ok' => false,
                'deferred' => $deferred,
                'error' => $err,
                'uris' => $uris,
                'cids' => $cids,
                'posts' => count($uris),
            ];
            if (ap_bsky_result_is_rate_limited($res)) {
                $out['rate_limited'] = true;
                $out['retry_after_sec'] = ap_bsky_result_retry_after_sec($res);
                $out['error'] = 'Rate limit exceeded';
                $out['deferred'] = true;
            }
            return $out;
        }
        $ref = ['uri' => (string) $res['uri'], 'cid' => (string) $res['cid']];
        $uris[] = $ref['uri'];
        $cids[] = $ref['cid'];
        if ($root === null) {
            // For AP replies, Bluesky thread root stays the remote parent root.
            // For long-post self-threads, first segment becomes the root.
            $root = is_array($replyRef) ? ($replyRef['root'] ?? $ref) : $ref;
        }
        $parent = $ref;
    }

    if ($uris !== [] && is_string($fediverseId) && $fediverseId !== '') {
        // Bidirectional map:
        // - Note.blueskyUri (caller) + record.fediverseId on segment 0 = FEP/Wafrn pair
        // - bsky_crossposts stores the *tip* so replies attach under the last chunk
        // - bsky_post_links indexes EVERY segment back to the AP Note so Your Posts
        //   / HTML profiles can hide long-post split tails without XRPC.
        $tip = count($uris) - 1;
        ap_bsky_crosspost_save(
            $fediverseId,
            (string) $uris[$tip],
            $cids[$tip] ?? null,
            $ownerUserId
        );
        foreach ($uris as $segIdx => $segUri) {
            ap_bsky_post_link_upsert(
                (string) $segUri,
                isset($cids[$segIdx]) ? (string) $cids[$segIdx] : null,
                $fediverseId,
                $fediverseId
            );
        }
        // If the user pinned in VAAK before this mirror finished, attach now.
        ap_bsky_maybe_sync_pin_after_crosspost($ownerUserId, $fediverseId);
    }

    return [
        'ok' => true,
        // Root AT-URI for FEP-fffd / Note.blueskyUri (first segment).
        'uri' => $uris[0] ?? null,
        'cid' => $cids[0] ?? null,
        // Tip used for reply nesting (same as uri when single-segment).
        'tip_uri' => $uris !== [] ? (string) $uris[count($uris) - 1] : null,
        'tip_cid' => $cids !== [] ? (string) $cids[count($cids) - 1] : null,
        'uris' => $uris,
        'cids' => $cids,
        'posts' => count($uris),
        'reply_nested' => is_array($replyRef),
        'reply_fallback' => is_string($replyFallbackLink) && $replyFallbackLink !== '',
    ];
}

/** Bluesky's AppView only accepts an edit this soon after posting (seconds). */
const AP_BSKY_EDIT_WINDOW_SEC = 300;
/** Leave room for the request itself: skip edits this close to the end of the window. */
const AP_BSKY_EDIT_WINDOW_MARGIN_SEC = 15;
/** Bluesky turns editing off for accounts younger than this (seconds). */
const AP_BSKY_EDIT_MIN_ACCOUNT_AGE_SEC = 7 * 86400;

/** Kill switch: VAAK_BSKY_EDIT_SYNC=0 keeps edits Fediverse-only again. */
function ap_bsky_edit_sync_enabled(): bool
{
    $v = getenv('VAAK_BSKY_EDIT_SYNC');
    return $v === false || trim((string) $v) !== '0';
}

/** One row per Bluesky mirror VAAK has edited: Bluesky accepts one edit per post. */
function ap_bsky_post_edits_migrate(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        ap_db()->exec(
            'CREATE TABLE IF NOT EXISTS bsky_post_edits (
                bsky_uri TEXT PRIMARY KEY,
                note_id TEXT NOT NULL,
                old_cid TEXT,
                new_cid TEXT,
                edited_at TEXT NOT NULL
            )'
        );
    } catch (Throwable $e) {
        // ops may provision
    }
}

/**
 * Facet features in order, without byte offsets. Bluesky rejects an edit that
 * adds, removes or changes a link, mention or tag, so VAAK compares these
 * before it sends one.
 *
 * @param mixed $facets
 * @return list<string>
 */
function ap_bsky_facet_feature_keys($facets): array
{
    $out = [];
    if (!is_array($facets)) {
        return $out;
    }
    foreach ($facets as $facet) {
        if (!is_array($facet) || !is_array($facet['features'] ?? null)) {
            continue;
        }
        foreach ($facet['features'] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $type = (string) ($f['$type'] ?? '');
            $val = (string) ($f['uri'] ?? $f['did'] ?? $f['tag'] ?? '');
            $out[] = $type . '|' . $val;
        }
    }
    return $out;
}

/**
 * Copy VAAK's current alt text onto the images or video of a Bluesky post
 * embed. Media itself can't change on an edit, so this only runs when the
 * embed and VAAK hold the same number of images (or one video).
 *
 * @param array<string,mixed> $embed
 * @param list<array<string,mixed>> $mediaRows
 * @return array<string,mixed>
 */
function ap_bsky_embed_with_alt_text(array $embed, array $mediaRows): array
{
    $type = (string) ($embed['$type'] ?? '');
    if ($type === 'app.bsky.embed.recordWithMedia' && is_array($embed['media'] ?? null)) {
        $embed['media'] = ap_bsky_embed_with_alt_text($embed['media'], $mediaRows);
        return $embed;
    }
    $alts = [];
    $videoAlt = null;
    foreach ($mediaRows as $m) {
        if (!is_array($m)) {
            continue;
        }
        $mime = strtolower((string) ($m['mime'] ?? $m['content_type'] ?? ''));
        $alt = (string) ($m['description'] ?? $m['alt'] ?? '');
        if (str_starts_with($mime, 'video/')) {
            $videoAlt ??= $alt;
        } elseif ($mime === '' || str_starts_with($mime, 'image/')) {
            $alts[] = $alt;
        }
    }
    if ($type === 'app.bsky.embed.images' && is_array($embed['images'] ?? null)
        && count($embed['images']) === count($alts)) {
        foreach ($embed['images'] as $i => $img) {
            if (is_array($img)) {
                $embed['images'][$i]['alt'] = $alts[$i];
            }
        }
    } elseif ($type === 'app.bsky.embed.video' && $videoAlt !== null) {
        if (trim($videoAlt) !== '') {
            $embed['alt'] = trim($videoAlt);
        } else {
            unset($embed['alt']);
        }
    }
    return $embed;
}

/**
 * Send a VAAK post edit to its Bluesky mirror (putRecord on the same rkey,
 * swapRecord on the CID it replaces). Bluesky's rules: one edit per post,
 * within 5 minutes of posting, text and alt text only, the same links,
 * mentions and tags, accounts at least 7 days old. Anything outside those
 * rules stays Fediverse-only, as before, and says why in `skipped`/`error`.
 *
 * @param list<array<string,mixed>> $mediaRows the post's media after the edit
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string,cid?:string}
 */
function ap_bsky_edit_mirror(
    int $ownerUserId,
    string $noteId,
    string $plainText,
    string $spoilerText = '',
    array $mediaRows = []
): array {
    $noteId = rtrim(trim($noteId), '/');
    if (!ap_bsky_edit_sync_enabled()) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky edit sync turned off'];
    }
    if ($ownerUserId < 1 || $noteId === '') {
        return ['ok' => true, 'skipped' => true, 'error' => 'No owner'];
    }
    $session = ap_bsky_session_row($ownerUserId);
    if ($session === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky not connected'];
    }
    $did = ap_bsky_session_did($session);
    if ($did === '') {
        return ['ok' => true, 'skipped' => true, 'error' => 'Missing DID'];
    }

    // Every Bluesky post that mirrors this note. A long post was split into a
    // thread, and an edit can't add or remove posts from it.
    ap_bsky_post_links_migrate();
    $uris = [];
    try {
        $st = ap_db()->prepare(
            'SELECT bsky_uri FROM bsky_post_links
             WHERE fediverse_id = ? OR fediverse_id = ? OR ap_object_id = ? OR ap_object_id = ?'
        );
        $st->execute([$noteId, $noteId . '/', $noteId, $noteId . '/']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
            $u = (string) $u;
            if (str_starts_with($u, 'at://' . $did . '/app.bsky.feed.post/')) {
                $uris[$u] = true;
            }
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Mirror lookup failed'];
    }
    if ($uris === []) {
        return ['ok' => true, 'skipped' => true, 'error' => 'No Bluesky mirror'];
    }
    if (count($uris) > 1) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Mirror is a thread of several Bluesky posts'];
    }
    $uri = (string) array_key_first($uris);
    $rkey = substr($uri, strlen('at://' . $did . '/app.bsky.feed.post/'));
    if ($rkey === '' || !preg_match('/^[A-Za-z0-9._~:-]{1,512}$/', $rkey)) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Bad mirror record key'];
    }

    ap_bsky_post_edits_migrate();
    try {
        $st = ap_db()->prepare('SELECT 1 FROM bsky_post_edits WHERE bsky_uri = ? LIMIT 1');
        $st->execute([$uri]);
        if ($st->fetchColumn()) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky allows one edit per post'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Edit history lookup failed'];
    }

    // A Bluesky Ask answer carries the question in its mirror text; rebuilding
    // that here would drift from the first mirror, so it stays as posted.
    if (!function_exists('ap_ask_answer_for_note') && is_file(__DIR__ . '/ap-asks.php')) {
        require_once __DIR__ . '/ap-asks.php';
    }
    if (function_exists('ap_ask_answer_for_note') && is_array(ap_ask_answer_for_note($noteId))) {
        return ['ok' => true, 'skipped' => true, 'error' => 'Ask answers keep their first Bluesky text'];
    }

    $isCli = (PHP_SAPI === 'cli');
    ap_bsky_budget_begin($isCli ? AP_BSKY_CROSSPOST_BUDGET_CLI : AP_BSKY_CROSSPOST_BUDGET_WEB);
    try {
        $tok = ap_bsky_access_token($ownerUserId, false, 4);
        if (empty($tok['ok'])) {
            $tok = ap_bsky_access_token($ownerUserId, true, 4);
        }
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No Bluesky session')];
        }
        $access = (string) $tok['access'];
        $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');

        $get = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
            'repo' => $did,
            'collection' => 'app.bsky.feed.post',
            'rkey' => $rkey,
        ], null, $access, 6);
        if (empty($get['ok']) && (($get['status'] ?? 0) === 401)) {
            $tok = ap_bsky_access_token($ownerUserId, true, 4);
            if (!empty($tok['ok'])) {
                $access = (string) $tok['access'];
                $get = ap_bsky_xrpc($pds, 'com.atproto.repo.getRecord', 'GET', [
                    'repo' => $did,
                    'collection' => 'app.bsky.feed.post',
                    'rkey' => $rkey,
                ], null, $access, 6);
            }
        }
        $record = $get['json']['value'] ?? null;
        $oldCid = (string) ($get['json']['cid'] ?? '');
        if (empty($get['ok']) || !is_array($record) || $oldCid === '') {
            return ['ok' => false, 'error' => (string) ($get['error'] ?? 'Mirror record unavailable')];
        }

        $createdTs = strtotime((string) ($record['createdAt'] ?? ''));
        if ($createdTs === false
            || time() - $createdTs > AP_BSKY_EDIT_WINDOW_SEC - AP_BSKY_EDIT_WINDOW_MARGIN_SEC) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Past Bluesky\'s 5-minute edit window'];
        }

        // Accounts under 7 days old can't edit; the AppView would ignore it.
        $prof = ap_bsky_xrpc($pds, 'app.bsky.actor.getProfile', 'GET', ['actor' => $did], null, $access, 4);
        $joinedTs = strtotime((string) ($prof['json']['createdAt'] ?? ''));
        if (!empty($prof['ok']) && $joinedTs !== false
            && time() - $joinedTs < AP_BSKY_EDIT_MIN_ACCOUNT_AGE_SEC) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky account is under 7 days old'];
        }

        $hasEmbed = is_array($record['embed'] ?? null);
        $text = ap_bsky_mirror_text($plainText, $spoilerText, is_array($record['reply'] ?? null), $hasEmbed,
            ap_bsky_reply_parent_did(is_array($record['reply'] ?? null) ? $record['reply'] : null));
        if (ap_bsky_media_rows_have_model($mediaRows)) {
            $text = ap_bsky_text_with_model_link($text, $noteId);
        }
        if ($text !== '' && function_exists('ap_collapse_duplicate_leading_mentions')) {
            $text = ap_collapse_duplicate_leading_mentions($text);
        }
        if ($text === '' && !$hasEmbed) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Nothing to mirror'];
        }
        if (count(ap_bsky_split_thread_text($text)) > 1) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Edited text no longer fits one Bluesky post'];
        }
        $facets = $text !== '' ? ap_bsky_build_facets($text) : [];
        if (ap_bsky_facet_feature_keys($facets) !== ap_bsky_facet_feature_keys($record['facets'] ?? [])) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Edit changes links, mentions or tags'];
        }

        $next = $record;
        $next['$type'] = 'app.bsky.feed.post';
        $next['text'] = $text;
        if ($facets !== []) {
            $next['facets'] = $facets;
        } else {
            unset($next['facets']);
        }
        if ($hasEmbed) {
            $next['embed'] = ap_bsky_embed_with_alt_text($record['embed'], $mediaRows);
        }
        if ($next == $record) {
            return ['ok' => true, 'skipped' => true, 'error' => 'Bluesky text unchanged'];
        }

        $put = ap_bsky_xrpc($pds, 'com.atproto.repo.putRecord', 'POST', null, [
            'repo' => $did,
            'collection' => 'app.bsky.feed.post',
            'rkey' => $rkey,
            'record' => $next,
            'swapRecord' => $oldCid,
        ], $access, 8);
        if (empty($put['ok'])) {
            return ['ok' => false, 'error' => (string) ($put['error'] ?? 'putRecord failed')];
        }
        $newCid = (string) ($put['json']['cid'] ?? '');
        try {
            ap_db()->prepare(
                'INSERT INTO bsky_post_edits (bsky_uri, note_id, old_cid, new_cid, edited_at)
                 VALUES (?, ?, ?, ?, ?) ON CONFLICT (bsky_uri) DO NOTHING'
            )->execute([$uri, $noteId, $oldCid, $newCid !== '' ? $newCid : null, gmdate('c')]);
        } catch (Throwable $e) {
            error_log('[ap-bsky] post_edits insert: ' . $e->getMessage());
        }
        if ($newCid !== '') {
            // Replies, quotes and the profile pin point at the newest CID.
            ap_bsky_post_link_upsert($uri, $newCid, $noteId, $noteId);
            ap_bsky_crosspost_save($noteId, $uri, $newCid, $ownerUserId);
            try {
                ap_db()->prepare('UPDATE bsky_posts SET bsky_cid = ? WHERE bsky_uri = ?')->execute([$newCid, $uri]);
            } catch (Throwable $e) {
                // the mirror may not be cached yet
            }
        }
        return ['ok' => true, 'uri' => $uri, 'cid' => $newCid];
    } finally {
        ap_bsky_budget_clear();
    }
}

/**
 * Create app.bsky.feed.repost for a strongRef.
 *
 * @param array{uri:string,cid:string} $subject
 * @return array{ok:bool,error?:string,uri?:string,cid?:string}
 */
function ap_bsky_create_repost(int $ownerUserId, array $subject, ?string $recordKey = null): array
{
    $uri = (string) ($subject['uri'] ?? '');
    $cid = (string) ($subject['cid'] ?? '');
    if (!str_starts_with($uri, 'at://') || $cid === '') {
        return ['ok' => false, 'error' => 'Invalid repost subject'];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bluesky not connected'];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    $body = [
        'repo' => $did,
        'collection' => 'app.bsky.feed.repost',
        'record' => [
            '$type' => 'app.bsky.feed.repost',
            'subject' => ['uri' => $uri, 'cid' => $cid],
            'createdAt' => gmdate('c'),
        ],
    ];
    $endpoint = 'com.atproto.repo.createRecord';
    if ($recordKey !== null && preg_match('/^[A-Za-z0-9._~:-]{1,240}$/', $recordKey)) {
        $body['rkey'] = $recordKey;
        $endpoint = 'com.atproto.repo.putRecord';
    }
    $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 15);
    if (empty($put['ok']) && (($put['status'] ?? 0) === 401)) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (!empty($tok['ok'])) {
            $put = ap_bsky_xrpc($pds, $endpoint, 'POST', null, $body, (string) $tok['access'], 15);
        }
    }
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => (string) ($put['error'] ?? 'repost failed')];
    }
    return [
        'ok' => true,
        'uri' => (string) ($put['json']['uri'] ?? ''),
        'cid' => (string) ($put['json']['cid'] ?? ''),
    ];
}

/**
 * Best-effort Bluesky repost for a VAAK/AP object URL (or bsky.app / at://).
 *
 * @return array{ok:bool,skipped?:bool,error?:string,uri?:string}
 */
function ap_bsky_repost_object(int $ownerUserId, string $objectId, ?string $recordKey = null): array
{
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return ['ok' => true, 'skipped' => true];
    }
    $ref = ap_bsky_resolve_strong_ref($objectId, $ownerUserId);
    if ($ref === null) {
        return ['ok' => true, 'skipped' => true, 'error' => 'No Bluesky subject'];
    }
    return ap_bsky_create_repost($ownerUserId, $ref, $recordKey);
}

/** Remove this account's Bluesky repost for a VAAK/AP object, when present. */
function ap_bsky_unrepost_object(int $ownerUserId, string $objectId): array
{
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return ['ok' => true, 'skipped' => true];
    }
    $ref = ap_bsky_resolve_strong_ref($objectId, $ownerUserId);
    if ($ref === null) {
        return ['ok' => true, 'skipped' => true];
    }
    $row = ap_bsky_session_row($ownerUserId);
    if ($row === null) {
        return ['ok' => true, 'skipped' => true];
    }
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    if (empty($tok['ok'])) {
        return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'No session')];
    }
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $did = (string) ($row['did'] ?? '');
    $list = ap_bsky_xrpc($pds, 'com.atproto.repo.listRecords', 'GET', [
        'repo' => $did,
        'collection' => 'app.bsky.feed.repost',
        'limit' => '100',
    ], null, (string) $tok['access'], 15);
    if (empty($list['ok'])) {
        return ['ok' => false, 'error' => (string) ($list['error'] ?? 'Could not inspect reposts')];
    }
    foreach ((array) ($list['json']['records'] ?? []) as $record) {
        $value = is_array($record['value'] ?? null) ? $record['value'] : [];
        $subject = is_array($value['subject'] ?? null) ? $value['subject'] : [];
        if ((string) ($subject['uri'] ?? '') !== (string) $ref['uri']) {
            continue;
        }
        $rkey = (string) ($record['uri'] ?? '');
        if (!preg_match('~/([^/]+)$~', $rkey, $m)) {
            continue;
        }
        return ap_bsky_delete_record_uri($ownerUserId, 'at://' . $did . '/app.bsky.feed.repost/' . $m[1]);
    }
    return ['ok' => true, 'skipped' => true];
}

/**
 * Collect every Bluesky post URI mapped to a VAAK note (root + split tip + links).
 *
 * @return list<string>
 */
function ap_bsky_uris_for_note(string $noteId): array
{
    $noteId = rtrim(trim($noteId), '/');
    if ($noteId === '' || !str_starts_with($noteId, 'https://')) {
        return [];
    }
    $uris = [];
    if (function_exists('ap_bsky_crosspost_by_note_id')) {
        $map = ap_bsky_crosspost_by_note_id($noteId);
        if (is_array($map) && !empty($map['bsky_uri'])) {
            $uris[] = trim((string) $map['bsky_uri']);
        }
    }
    try {
        ap_bsky_post_links_migrate();
        $st = ap_db()->prepare(
            'SELECT bsky_uri FROM bsky_post_links
             WHERE fediverse_id = ? OR fediverse_id = ? OR ap_object_id = ? OR ap_object_id = ?'
        );
        $st->execute([$noteId, $noteId . '/', $noteId, $noteId . '/']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $u = trim((string) ($row['bsky_uri'] ?? ''));
            if ($u !== '') {
                $uris[] = $u;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
    try {
        $st = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
        $st->execute([$noteId, $noteId . '/']);
        $raw = (string) ($st->fetchColumn() ?: '');
        $j = json_decode($raw, true);
        $obj = is_array($j) ? ($j['object'] ?? $j) : null;
        if (is_array($obj) && !empty($obj['blueskyUri']) && is_string($obj['blueskyUri'])) {
            $uris[] = trim((string) $obj['blueskyUri']);
        }
    } catch (Throwable $e) {
        // ignore
    }
    $out = [];
    $seen = [];
    foreach ($uris as $u) {
        if (!str_starts_with($u, 'at://') || isset($seen[$u])) {
            continue;
        }
        $seen[$u] = true;
        $out[] = $u;
    }
    return $out;
}

/**
 * Delete all Bluesky post records mapped from a VAAK note (split threads included).
 *
 * @return array{ok:bool,skipped?:bool,error?:string,deleted?:int,uris?:list<string>}
 */
function ap_bsky_delete_crosspost_for_note(int $ownerUserId, string $noteId): array
{
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return ['ok' => true, 'skipped' => true];
    }
    $noteId = rtrim(trim($noteId), '/');
    $uris = ap_bsky_uris_for_note($noteId);
    if ($uris === []) {
        return ['ok' => true, 'skipped' => true];
    }
    $deleted = 0;
    $errors = [];
    foreach ($uris as $uri) {
        $res = ap_bsky_delete_record_uri($ownerUserId, $uri);
        $err = strtolower((string) ($res['error'] ?? ''));
        // NotFound / already-gone still counts as cleaned up.
        if (!empty($res['ok']) || str_contains($err, 'not found') || str_contains($err, 'notfound')) {
            $deleted++;
            try {
                ap_db()->prepare('DELETE FROM bsky_posts WHERE bsky_uri = ?')->execute([$uri]);
            } catch (Throwable $e) {
                // ignore
            }
            try {
                ap_db()->prepare('DELETE FROM bsky_post_links WHERE bsky_uri = ?')->execute([$uri]);
            } catch (Throwable $e) {
                // ignore
            }
        } elseif (!empty($res['error'])) {
            $errors[] = (string) $res['error'];
        }
    }
    try {
        ap_db()->prepare('DELETE FROM bsky_crossposts WHERE note_id = ? OR note_id = ?')
            ->execute([$noteId, $noteId . '/']);
    } catch (Throwable $e) {
        // ignore
    }
    try {
        ap_db()->prepare(
            'DELETE FROM bsky_post_links WHERE fediverse_id = ? OR fediverse_id = ? OR ap_object_id = ? OR ap_object_id = ?'
        )->execute([$noteId, $noteId . '/', $noteId, $noteId . '/']);
    } catch (Throwable $e) {
        // ignore
    }
    if ($deleted < 1 && $errors !== []) {
        return ['ok' => false, 'error' => $errors[0], 'deleted' => 0, 'uris' => $uris];
    }
    return ['ok' => true, 'deleted' => $deleted, 'uris' => $uris];
}

/**
 * Bluesky → VAAK: if our dual-published Bluesky posts disappeared from the repo,
 * delete the local Note and federate ActivityPub Delete.
 *
 * @return array{checked:int,deleted:int}
 */
function ap_bsky_reconcile_deleted_crossposts(int $ownerUserId, int $limit = 15): array
{
    $out = ['checked' => 0, 'deleted' => 0];
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return $out;
    }
    $throttle = sys_get_temp_dir() . '/vaak-bsky-del-reconcile-' . $ownerUserId;
    if (is_file($throttle) && (time() - (int) @filemtime($throttle)) < 300) {
        return $out;
    }
    @touch($throttle);

    try {
        ap_bsky_crossposts_migrate();
        $st = ap_db()->prepare(
            'SELECT note_id, bsky_uri FROM bsky_crossposts
             WHERE owner_user_id = ?
             ORDER BY created_at DESC
             LIMIT ?'
        );
        $st->execute([$ownerUserId, max(1, min(40, $limit))]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return $out;
    }

    foreach ($rows as $row) {
        $uri = trim((string) ($row['bsky_uri'] ?? ''));
        $noteId = rtrim(trim((string) ($row['note_id'] ?? '')), '/');
        if (!str_starts_with($uri, 'at://') || !str_starts_with($noteId, 'https://')) {
            continue;
        }
        if (!preg_match('~^at://did:[^/]+/app\.bsky\.feed\.post/[^/]+$~', $uri)) {
            continue;
        }
        $out['checked']++;
        // Ask the repo's own PDS, never the AppView. An AppView takedown or
        // label hides every post of the account from getPosts, and treating
        // that as "deleted on Bluesky" would delete the VAAK posts and
        // federate Deletes. Only an explicit RecordNotFound from the PDS that
        // hosts the repo counts; timeouts and unknown PDS keep the post.
        $probe = ap_bsky_get_record_direct($uri, 6);
        if (empty($probe['not_found'])) {
            continue;
        }
        try {
            $lst = ap_db()->prepare(
                'SELECT local_id FROM masto_statuses WHERE note_id = ? OR note_id = ? LIMIT 1'
            );
            $lst->execute([$noteId, $noteId . '/']);
            $localId = (int) ($lst->fetchColumn() ?: 0);
            if ($localId < 1) {
                // Orphan map — just clear Bluesky cache/maps.
                ap_bsky_delete_crosspost_for_note($ownerUserId, $noteId);
                continue;
            }
            // AppView imports share bsky_crossposts with VAAK mirrors. Only the
            // mirror may federate Delete; a Bluesky-origin note is removed locally.
            if (ap_bsky_imported_note_origin($noteId) === 'bluesky') {
                ap_bsky_retract_imported_note($ownerUserId, $noteId);
                $out['deleted']++;
                continue;
            }
            if (!function_exists('ap_delete_local_status')) {
                require_once __DIR__ . '/ap-inbox.php';
            }
            // Deletes any remaining Bluesky segments, then federates ActivityPub Delete.
            $del = ap_delete_local_status($localId);
            if (!empty($del['ok'])) {
                $out['deleted']++;
            }
        } catch (Throwable $e) {
            error_log('[ap-bsky] reconcile delete: ' . $e->getMessage());
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Bluesky → VAAK notifications (mentions / replies / quotes / reposts / likes)
// ---------------------------------------------------------------------------

/**
 * File watermark fallback when bsky_sessions lacks notif_* columns.
 *
 * @return array{cursor:?string,seen_at:?string,polled_at:?string}
 */
function ap_bsky_notif_file_watermark(int $ownerUserId, ?array $set = null): array
{
    $dir = '/var/lib/mkultra/ap';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $path = $dir . '/bsky-notif-' . $ownerUserId . '.json';
    if (is_array($set)) {
        $payload = [
            'cursor' => isset($set['cursor']) && is_string($set['cursor']) ? $set['cursor'] : null,
            'seen_at' => isset($set['seen_at']) && is_string($set['seen_at']) ? $set['seen_at'] : null,
            'polled_at' => isset($set['polled_at']) && is_string($set['polled_at']) ? $set['polled_at'] : gmdate('c'),
        ];
        @file_put_contents($path, json_encode($payload, JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $payload;
    }
    $raw = is_file($path) ? @file_get_contents($path) : false;
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j)) {
        return ['cursor' => null, 'seen_at' => null, 'polled_at' => null];
    }
    return [
        'cursor' => isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null,
        'seen_at' => isset($j['seen_at']) && is_string($j['seen_at']) ? $j['seen_at'] : null,
        'polled_at' => isset($j['polled_at']) && is_string($j['polled_at']) ? $j['polled_at'] : null,
    ];
}

/**
 * @return array{cursor:?string,seen_at:?string,polled_at:?string,has_columns:bool}
 */
function ap_bsky_notif_watermark_get(int $ownerUserId): array
{
    $row = ap_bsky_session_row($ownerUserId);
    if (is_array($row) && array_key_exists('notif_polled_at', $row)) {
        return [
            'cursor' => isset($row['notif_cursor']) && is_string($row['notif_cursor']) && $row['notif_cursor'] !== ''
                ? $row['notif_cursor'] : null,
            'seen_at' => isset($row['notif_seen_at']) && is_string($row['notif_seen_at']) && $row['notif_seen_at'] !== ''
                ? $row['notif_seen_at'] : null,
            'polled_at' => isset($row['notif_polled_at']) && is_string($row['notif_polled_at']) && $row['notif_polled_at'] !== ''
                ? $row['notif_polled_at'] : null,
            'has_columns' => true,
        ];
    }
    $file = ap_bsky_notif_file_watermark($ownerUserId);
    return $file + ['has_columns' => false];
}

function ap_bsky_notif_watermark_set(int $ownerUserId, ?string $cursor, ?string $seenAt, ?string $polledAt = null): void
{
    $polledAt = $polledAt ?? gmdate('c');
    $wm = ap_bsky_notif_watermark_get($ownerUserId);
    if (!empty($wm['has_columns'])) {
        try {
            $st = ap_db()->prepare(
                'UPDATE bsky_sessions
                 SET notif_cursor = ?, notif_seen_at = COALESCE(?, notif_seen_at), notif_polled_at = ?, updated_at = ?
                 WHERE owner_user_id = ?'
            );
            $st->execute([$cursor, $seenAt, $polledAt, gmdate('c'), $ownerUserId]);
            return;
        } catch (Throwable $e) {
            // Fall through to file watermark.
        }
    }
    ap_bsky_notif_file_watermark($ownerUserId, [
        'cursor' => $cursor,
        'seen_at' => $seenAt ?? ($wm['seen_at'] ?? null),
        'polled_at' => $polledAt,
    ]);
}

/**
 * @param list<string>|null $reasons
 * @return array{ok:bool,error?:string,notifications?:list<array>,cursor?:?string,seenAt?:?string}
 */
function ap_bsky_list_notifications(
    int $ownerUserId,
    int $limit = 40,
    ?string $cursor = null,
    ?array $reasons = null
): array {
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $query = ['limit' => max(1, min(100, $limit))];
    if (is_string($cursor) && $cursor !== '') {
        $query['cursor'] = $cursor;
    }
    // Prefer client-side reason filter — repeated `reasons=` query encoding varies by host.
    $allow = null;
    if (is_array($reasons) && $reasons !== []) {
        $allow = [];
        foreach ($reasons as $r) {
            $r = strtolower(trim((string) $r));
            if ($r !== '') {
                $allow[$r] = true;
            }
        }
    }

    $lastErr = 'Notification fetch failed';
    $res = null;
    foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
        $attempt = ap_bsky_xrpc(
            $apiHost,
            'app.bsky.notification.listNotifications',
            'GET',
            $query,
            null,
            (string) $tok['access'],
            15
        );
        if (($attempt['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $attempt = ap_bsky_xrpc(
                $apiHost,
                'app.bsky.notification.listNotifications',
                'GET',
                $query,
                null,
                (string) $tok['access'],
                15
            );
        }
        if (!empty($attempt['ok']) && is_array($attempt['json'] ?? null)) {
            $res = $attempt;
            break;
        }
        $lastErr = (string) ($attempt['error'] ?? $lastErr);
    }
    if ($res === null) {
        return ['ok' => false, 'error' => $lastErr];
    }
    $j = $res['json'];
    $raw = is_array($j['notifications'] ?? null) ? $j['notifications'] : [];
    $out = [];
    foreach ($raw as $n) {
        if (!is_array($n)) {
            continue;
        }
        $reason = strtolower((string) ($n['reason'] ?? ''));
        if ($allow !== null && !isset($allow[$reason])) {
            continue;
        }
        $out[] = $n;
    }
    return [
        'ok' => true,
        'notifications' => $out,
        'cursor' => isset($j['cursor']) && is_string($j['cursor']) ? $j['cursor'] : null,
        'seenAt' => isset($j['seenAt']) && is_string($j['seenAt']) ? $j['seenAt'] : null,
    ];
}

/**
 * @return array{ok:bool,error?:string}
 */
function ap_bsky_update_seen(int $ownerUserId, ?string $seenAt = null): array
{
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    $pds = rtrim((string) ($row['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $body = ['seenAt' => $seenAt !== null && $seenAt !== '' ? $seenAt : gmdate('c')];
    $lastErr = 'updateSeen failed';
    foreach (ap_bsky_feed_hosts($pds) as $apiHost) {
        // updateSeen is typically AppView-backed; try public API first for custom PDS.
        $attempt = ap_bsky_xrpc(
            $apiHost,
            'app.bsky.notification.updateSeen',
            'POST',
            null,
            $body,
            (string) $tok['access'],
            10
        );
        if (($attempt['status'] ?? 0) === 401) {
            $tok = ap_bsky_access_token($ownerUserId, true);
            if (empty($tok['ok'])) {
                return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Session expired')];
            }
            $attempt = ap_bsky_xrpc(
                $apiHost,
                'app.bsky.notification.updateSeen',
                'POST',
                null,
                $body,
                (string) $tok['access'],
                10
            );
        }
        if (!empty($attempt['ok'])) {
            return ['ok' => true];
        }
        $lastErr = (string) ($attempt['error'] ?? $lastErr);
    }
    return ['ok' => false, 'error' => $lastErr];
}

/**
 * Preview text for a liked/boosted Bluesky subject (our post).
 * Prefers local VAAK twin, then durable bsky_posts cache, then AppView getPosts.
 */
function ap_bsky_subject_post_preview_text(string $subjectAtOrUrl, int $ownerUserId = 0): string
{
    $subjectAtOrUrl = trim($subjectAtOrUrl);
    if ($subjectAtOrUrl === '') {
        return '';
    }
    $at = $subjectAtOrUrl;
    if (!str_starts_with($at, 'at://')) {
        $resolved = function_exists('ap_bsky_at_uri_from_any_url')
            ? ap_bsky_at_uri_from_any_url($subjectAtOrUrl)
            : (function_exists('ap_bsky_at_uri_from_https') ? ap_bsky_at_uri_from_https($subjectAtOrUrl, $ownerUserId) : null);
        if (is_string($resolved) && str_starts_with($resolved, 'at://')) {
            $at = $resolved;
        }
    }
    // Local twin (dual-publish or Bluesky→VAAK import).
    if ($ownerUserId > 0 && str_starts_with($at, 'at://')) {
        $noteId = ap_bsky_local_note_id_for_at_uri($at, $ownerUserId);
        if (is_string($noteId) && str_starts_with($noteId, 'https://')
            && function_exists('ap_masto_status_by_note_id')) {
            $local = ap_masto_status_by_note_id($noteId);
            $txt = trim((string) ($local['content_text'] ?? ''));
            if ($txt !== '') {
                return $txt;
            }
        }
    }
    // Durable cache.
    if (str_starts_with($at, 'at://')) {
        $item = ap_bsky_post_item_by_uri($at);
        if (is_array($item)) {
            $post = is_array($item['post'] ?? null) ? $item['post'] : [];
            $txt = trim((string) (($post['record']['text'] ?? null) ?: ($post['text'] ?? '')));
            if ($txt !== '') {
                return $txt;
            }
        }
        // Intentionally no sync AppView fetch here — notification list paint
        // must stay local/cache-only (Ice Cubes polls this path often).
    }
    return '';
}

/**
 * Map one Bluesky notification into a VAAK mentions row (no DB write).
 *
 * @return array<string,mixed>|null
 */
/**
 * True when a URL is likely a displayable image/GIF/video (not a bare webpage).
 */
function ap_bsky_url_looks_like_media(string $url): bool
{
    $url = trim($url);
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return false;
    }
    if (preg_match('/\.(gif|png|jpe?g|webp|mp4|webm)(\?|#|$)/i', $url)) {
        return true;
    }
    // Common Bluesky GIF / CDN hosts (Tenor, Giphy, Klipy, bsky CDN).
    return (bool) preg_match(
        '#https?://(?:(?:media|static)\.)?(?:tenor\.com|giphy\.com|klipy\.com|cdn\.bsky\.app)/#i',
        $url
    );
}

/**
 * HTTPS media URLs for a Bluesky notification (images + GIF external thumbs/uris).
 * Prefer hydrated PostView / durable cache; fall back to raw record external.uri;
 * optionally one AppView getPosts at ingest time (not list-paint).
 *
 * @return list<string>
 */
function ap_bsky_notification_media_urls(array $notif, int $ownerUserId = 0, bool $allowFetch = true): array
{
    $urls = [];
    $push = static function (string $u) use (&$urls): void {
        $u = trim($u);
        if ($u !== '' && str_starts_with($u, 'https://') && !in_array($u, $urls, true)) {
            $urls[] = $u;
        }
    };
    $fromPost = static function (array $post) use ($push): void {
        if (function_exists('ap_bsky_post_image_urls')) {
            foreach (ap_bsky_post_image_urls($post) as $u) {
                $push((string) $u);
            }
        }
        if (function_exists('ap_bsky_post_external')) {
            $ext = ap_bsky_post_external($post);
            if (is_array($ext)) {
                $thumb = trim((is_string($ext['thumb'] ?? null) ? $ext['thumb'] : ''));
                $uri = trim((string) ($ext['uri'] ?? ''));
                // One attachment only: animated/media URI when available, else CDN thumb.
                // Pushing both made notifications show GIF + still of the same clip.
                if ($uri !== '' && ap_bsky_url_looks_like_media($uri)) {
                    $push($uri);
                } elseif ($thumb !== '') {
                    $push($thumb);
                }
            }
        }
        if (function_exists('ap_bsky_post_video_media')) {
            foreach (ap_bsky_post_video_media($post) as $vid) {
                if (!is_array($vid)) {
                    continue;
                }
                $thumb = trim((string) ($vid['thumbnail'] ?? ''));
                if ($thumb !== '') {
                    $push($thumb);
                }
            }
        }
    };

    // Rare: notification already carries a view embed.
    if (is_array($notif['embed'] ?? null)) {
        $fromPost([
            'uri' => (string) ($notif['uri'] ?? ''),
            'author' => is_array($notif['author'] ?? null) ? $notif['author'] : [],
            'embed' => $notif['embed'],
        ]);
    }
    if (is_array($notif['post'] ?? null)) {
        $fromPost($notif['post']);
    }

    $uri = trim((string) ($notif['uri'] ?? ''));
    // Durable cache (timeline warm / prior getPosts).
    if ($urls === [] && str_starts_with($uri, 'at://') && function_exists('ap_bsky_post_item_by_uri')) {
        $item = ap_bsky_post_item_by_uri($uri);
        if (is_array($item) && is_array($item['post'] ?? null)) {
            $fromPost($item['post']);
        }
    }

    // Raw record: external GIF pages often put the .gif on external.uri (thumb is a blob).
    $record = is_array($notif['record'] ?? null) ? $notif['record'] : [];
    $emb = is_array($record['embed'] ?? null) ? $record['embed'] : null;
    if (is_array($emb)) {
        $type = (string) ($emb['$type'] ?? '');
        $ext = null;
        if ((str_contains($type, 'external') || isset($emb['external'])) && is_array($emb['external'] ?? null)) {
            $ext = $emb['external'];
        } elseif (str_contains($type, 'recordWithMedia') && is_array($emb['media']['external'] ?? null)) {
            $ext = $emb['media']['external'];
        }
        if (is_array($ext)) {
            $eu = trim((string) ($ext['uri'] ?? ''));
            if ($eu !== '' && ap_bsky_url_looks_like_media($eu)) {
                $push($eu);
            }
            // thumb may already be https on some AppViews
            if (is_string($ext['thumb'] ?? null)) {
                $push((string) $ext['thumb']);
            }
        }
    }

    // Ingest-time hydrate: one public getPosts so GIF/image CDN URLs land in media_urls.
    if ($urls === [] && $allowFetch && str_starts_with($uri, 'at://') && function_exists('ap_bsky_post_preview_from_url')) {
        $https = function_exists('ap_bsky_https_url_from_at_uri')
            ? ap_bsky_https_url_from_at_uri($uri, null)
            : '';
        if ($https !== '' && $https !== 'https://bsky.app/') {
            // Side effect: upserts bsky_posts when fetch succeeds.
            ap_bsky_post_preview_from_url($https, $ownerUserId, true);
            $item = function_exists('ap_bsky_post_item_by_uri') ? ap_bsky_post_item_by_uri($uri) : null;
            if (is_array($item) && is_array($item['post'] ?? null)) {
                $fromPost($item['post']);
            }
        }
    }

    return array_slice($urls, 0, 4);
}

/**
 * True when a Bluesky like/repost is an echo of an already-stored local AP
 * interaction from the same linked VAAK user on the twin note.
 */
function ap_bsky_interaction_is_twin_echo(
    int $ownerUserId,
    string $localNoteId,
    string $kind,
    string $authorDid,
    string $authorHandle
): bool {
    $ownerUserId = (int) $ownerUserId;
    $localNoteId = rtrim(trim($localNoteId), '/');
    $kind = strtolower(trim($kind));
    if ($ownerUserId < 1 || $localNoteId === '' || !in_array($kind, ['like', 'reblog'], true)) {
        return false;
    }
    $linkedUid = 0;
    if ($authorDid !== '' && function_exists('ap_masto_notif_bsky_owner_user_id')) {
        $linkedUid = ap_masto_notif_bsky_owner_user_id($authorDid);
    }
    if ($linkedUid < 1 && $authorHandle !== '' && function_exists('ap_masto_notif_bsky_owner_user_id')) {
        $linkedUid = ap_masto_notif_bsky_owner_user_id($authorHandle);
    }
    if ($linkedUid < 1) {
        // Fallback direct session lookup when masto helpers are unavailable.
        try {
            if ($authorDid !== '') {
                $st = ap_db()->prepare('SELECT owner_user_id FROM bsky_sessions WHERE did = ? LIMIT 1');
                $st->execute([$authorDid]);
                $linkedUid = (int) ($st->fetchColumn() ?: 0);
            }
            if ($linkedUid < 1 && $authorHandle !== '') {
                $st = ap_db()->prepare(
                    'SELECT owner_user_id FROM bsky_sessions WHERE lower(handle) = lower(?) LIMIT 1'
                );
                $st->execute([ltrim($authorHandle, '@')]);
                $linkedUid = (int) ($st->fetchColumn() ?: 0);
            }
        } catch (Throwable $e) {
            return false;
        }
    }
    if ($linkedUid < 1) {
        return false;
    }
    $localActor = function_exists('ap_db_owner_actor_id_for_user_id')
        ? rtrim(ap_db_owner_actor_id_for_user_id($linkedUid), '/')
        : '';
    if ($localActor === '') {
        return false;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM mentions
             WHERE owner_user_id = ?
               AND deleted_at IS NULL
               AND (actor_id = ? OR actor_id = ?)
               AND object_id LIKE ?
               AND (
                 lower(coalesce(activity_type, '')) IN ('like', 'announce', 'emojireact')
                 OR lower(coalesce(type, '')) IN ('like', 'announce', 'emojireact')
               )
             LIMIT 1"
        );
        $st->execute([
            $ownerUserId,
            $localActor,
            $localActor . '/',
            $localNoteId . '#' . $kind . '-%',
        ]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * at:// URI of the post a Bluesky record quotes (app.bsky.embed.record or
 * the record half of recordWithMedia). Feed generators, lists and starter
 * packs ride the same embed type but are not quoted posts.
 */
function ap_bsky_record_quoted_post_uri(array $record): ?string
{
    $embed = is_array($record['embed'] ?? null) ? $record['embed'] : null;
    if ($embed === null) {
        return null;
    }
    $type = (string) ($embed['$type'] ?? '');
    $ref = null;
    if (str_contains($type, 'recordWithMedia')) {
        $ref = is_array($embed['record']['record'] ?? null) ? $embed['record']['record'] : null;
    } elseif (str_contains($type, 'embed.record') || ($type === '' && is_array($embed['record'] ?? null))) {
        $ref = is_array($embed['record'] ?? null) ? $embed['record'] : null;
    }
    $uri = is_array($ref) ? trim((string) ($ref['uri'] ?? '')) : '';
    return preg_match('~^at://did:[^/\s]+/app\.bsky\.feed\.post/[A-Za-z0-9._:\~-]+$~D', $uri) ? $uri : null;
}

/**
 * The fediverse post a Bluesky notification record says it mirrors, when that
 * is a remote fediverse URL (Wafrn sets fediverseId on every post it sends to
 * Bluesky). Local VAAK mirrors and bsky.app links return null.
 */
function ap_bsky_notification_fediverse_twin(array $record): ?string
{
    $fedi = trim((string) ($record['fediverseId'] ?? $record['fediverse_id'] ?? ''));
    if (!str_starts_with($fedi, 'https://') || str_starts_with($fedi, 'https://bsky.app/')) {
        return null;
    }
    if (function_exists('ap_bsky_is_local_note_id') && ap_bsky_is_local_note_id($fedi)) {
        return null;
    }

    return rtrim($fedi, '/');
}

/** True when the owner already has the fediverse copy of a dual-published post as a mention. */
function ap_bsky_owner_has_fediverse_mention(int $ownerUserId, string $objectId): bool
{
    if ($ownerUserId < 1 || $objectId === '' || !function_exists('ap_db')) {
        return false;
    }
    try {
        $st = ap_db()->prepare(
            "SELECT 1 FROM mentions
             WHERE owner_user_id = ? AND deleted_at IS NULL AND object_id IN (?, ?)
               AND COALESCE(activity_id, '') NOT LIKE 'at://%'
             LIMIT 1"
        );
        $st->execute([$ownerUserId, $objectId, $objectId . '/']);

        return $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Body text for a like / repost whose subject is not a post: a custom feed,
 * list, starter pack or labeler. Bluesky sends those with reason "like" too.
 * Empty string for posts (and anything unknown), so callers keep the post path.
 * The feed / list name comes from ap_bsky_feed_labels (cached a day).
 */
function ap_bsky_notification_non_post_subject_label(string $subjectAt): string
{
    if (!preg_match('~^at://[^/]+/(app\.bsky\.[a-z.]+)/[^/\s?#]+$~', trim($subjectAt), $m)) {
        return '';
    }
    $collection = $m[1];
    if ($collection === 'app.bsky.feed.generator' || $collection === 'app.bsky.graph.list') {
        $names = function_exists('ap_bsky_feed_labels') ? ap_bsky_feed_labels([['value' => $subjectAt]], 1) : [];
        $name = trim((string) ($names[$subjectAt] ?? ''));
        $kind = $collection === 'app.bsky.graph.list' ? 'List' : 'Custom feed';
        // ap_bsky_feed_labels falls back to the record key when the lookup fails.
        return ($name !== '' && $name !== basename($subjectAt)) ? ($kind . ': ' . $name) : $kind;
    }
    return match ($collection) {
        'app.bsky.graph.starterpack' => 'Starter pack',
        'app.bsky.labeler.service' => 'Labeler',
        default => '',
    };
}

function ap_bsky_notification_to_mention_row(int $ownerUserId, string $ownerActorId, array $notif): ?array
{
    $reason = strtolower(trim((string) ($notif['reason'] ?? '')));
    if (!in_array($reason, AP_BSKY_NOTIF_REASONS, true)) {
        return null;
    }
    // Follows go to events, not mentions.
    if ($reason === 'follow') {
        return null;
    }
    $uri = trim((string) ($notif['uri'] ?? ''));
    if ($uri === '') {
        return null;
    }
    $notifCid = trim((string) ($notif['cid'] ?? ''));
    $author = is_array($notif['author'] ?? null) ? $notif['author'] : [];
    $handle = ltrim(trim((string) ($author['handle'] ?? '')), '@');
    $did = trim((string) ($author['did'] ?? ''));
    if ($handle === '' && $did === '') {
        return null;
    }
    $actorKey = $handle !== '' ? $handle : $did;
    $actorId = ap_bsky_actor_profile_url($actorKey);

    // Skip self-noise (shouldn't appear, but be safe).
    $session = ap_bsky_session_row($ownerUserId);
    $selfDid = is_array($session) ? (string) ($session['did'] ?? '') : '';
    $selfHandle = is_array($session) ? strtolower((string) ($session['handle'] ?? '')) : '';
    if (($did !== '' && $did === $selfDid) || ($handle !== '' && strtolower($handle) === $selfHandle)) {
        return null;
    }

    $record = is_array($notif['record'] ?? null) ? $notif['record'] : [];
    // Another VAAK account's post mirrored to Bluesky (e.g. shana_flux →
    // shana-flux.bsky.mkultra.monster). Its local note already notified this
    // owner through VAAK, so the Bluesky copy would be a duplicate.
    if (in_array($reason, ['mention', 'reply', 'quote'], true)) {
        $mirrorOf = trim((string) ($record['fediverseId'] ?? ''));
        if (($mirrorOf === '' || !ap_bsky_is_local_note_id($mirrorOf)) && str_starts_with($uri, 'at://')) {
            $mirrorOf = (string) (ap_bsky_own_mirror_note_id_for_uri($uri) ?? '');
        }
        if ($mirrorOf !== '' && ap_bsky_is_local_note_id($mirrorOf)) {
            return null;
        }
    }
    $text = trim((string) ($record['text'] ?? ''));
    $reasonSubject = trim((string) ($notif['reasonSubject'] ?? ''));
    $indexedAt = trim((string) ($notif['indexedAt'] ?? ''));
    if ($indexedAt === '') {
        $indexedAt = gmdate('c');
    }

    $activityType = 'Create';
    $objType = 'Note';
    $kind = null;
    $subjectHandle = null;
    if ($reasonSubject !== '' && str_starts_with($reasonSubject, 'at://')) {
        $subjItem = ap_bsky_post_item_by_uri($reasonSubject);
        if (is_array($subjItem)) {
            $subjPost = is_array($subjItem['post'] ?? null) ? $subjItem['post'] : [];
            $subjAuthor = is_array($subjPost['author'] ?? null) ? $subjPost['author'] : [];
            $h = trim((string) ($subjAuthor['handle'] ?? ''));
            if ($h !== '') {
                $subjectHandle = $h;
            }
        }
    }
    $subjectHttps = $reasonSubject !== ''
        ? ap_bsky_https_url_from_at_uri($reasonSubject, $subjectHandle)
        : '';
    $postHttps = ap_bsky_https_url_from_at_uri($uri, $handle !== '' ? $handle : null);

    // Prefer local VAAK note id when the liked/boosted Bluesky post was cross-posted
    // or imported from Bluesky (including self-thread replies).
    $localNoteId = null;
    if ($reasonSubject !== '') {
        $localNoteId = ap_bsky_local_note_id_for_at_uri($reasonSubject, $ownerUserId);
    }

    switch ($reason) {
        case 'like':
            $activityType = 'Like';
            $objType = 'Like';
            $kind = 'like';
            // Like records have no text — preview the liked subject (works for replies too).
            $text = ap_bsky_notification_non_post_subject_label($reasonSubject);
            if ($text === '' && $reasonSubject !== '') {
                $preview = ap_bsky_subject_post_preview_text($reasonSubject, $ownerUserId);
                if ($preview !== '') {
                    $text = $preview;
                }
            }
            if ($text === '') {
                $text = 'liked your Bluesky post';
            }
            break;
        case 'repost':
            $activityType = 'Announce';
            $objType = 'Announce';
            $kind = 'reblog';
            $text = ap_bsky_notification_non_post_subject_label($reasonSubject);
            if ($text === '' && $reasonSubject !== '') {
                $preview = ap_bsky_subject_post_preview_text($reasonSubject, $ownerUserId);
                if ($preview !== '') {
                    $text = $preview;
                }
            }
            if ($text === '') {
                $text = 'boosted your Bluesky post';
            }
            break;
        case 'quote':
            $activityType = 'Quote';
            $objType = 'Note';
            // Quotes are their own post (the quote-boost). Do not pack object_id
            // as an interaction on the quoted subject — Open/like must target
            // the quoting record, not the original.
            $kind = null;
            break;
        case 'reply':
        case 'mention':
            $activityType = 'Create';
            $objType = 'Note';
            break;
    }

    // Twin-identity dedupe: skip Bluesky like/repost echoes when the author's
    // linked VAAK Fediverse account already notified on the local twin note.
    if ($kind !== null && is_string($localNoteId) && $localNoteId !== ''
        && ap_bsky_interaction_is_twin_echo($ownerUserId, $localNoteId, $kind, $did, $handle)) {
        return null;
    }

    // Interaction object_id: prefer local note id when mapped so resolve_our_liked_status works.
    if ($kind !== null && $localNoteId !== null) {
        $objectId = function_exists('ap_mention_interaction_object_id')
            ? ap_mention_interaction_object_id($localNoteId, $actorId, $kind)
            : ($localNoteId . '#' . $kind . '-' . substr(hash('sha256', $actorId . '|' . $uri), 0, 12));
    } elseif ($kind !== null && $subjectHttps !== '' && $subjectHttps !== 'https://bsky.app/') {
        $objectId = function_exists('ap_mention_interaction_object_id')
            ? ap_mention_interaction_object_id($subjectHttps, $actorId, $kind)
            : ($subjectHttps . '#' . $kind . '-' . substr(hash('sha256', $actorId . '|' . $uri), 0, 12));
    } else {
        $objectId = $postHttps !== 'https://bsky.app/' ? $postHttps : ('bsky:' . $uri);
    }

    if (in_array($reason, ['mention', 'reply', 'quote'], true)
        && str_starts_with($uri, 'at://') && str_contains($uri, '/app.bsky.feed.post/')
        && $notifCid !== '' && function_exists('ap_bsky_post_link_upsert')) {
        // Wafrn (and other dual-publishers) name their fediverse copy in the
        // record's fediverseId. Keep it so notification lists can drop this
        // Bluesky twin (ap_wafrn_twin_mention_ids / wafrn_crosspost.rs).
        $postLink = $postHttps !== 'https://bsky.app/' ? $postHttps : null;
        $twinOf = ap_bsky_notification_fediverse_twin($record);
        ap_bsky_post_link_upsert($uri, $notifCid, $twinOf ?? $postLink, $postLink);
        if ($twinOf !== null && ap_bsky_owner_has_fediverse_mention($ownerUserId, $twinOf)) {
            return null;
        }
    }

    $inReplyTo = null;
    if ($reason === 'reply' && $reasonSubject !== '') {
        $twin = function_exists('ap_bsky_local_note_id_for_at_uri')
            ? ap_bsky_local_note_id_for_at_uri($reasonSubject, $ownerUserId)
            : null;
        if (is_string($twin) && str_starts_with($twin, 'https://')) {
            $inReplyTo = rtrim($twin, '/');
        } else {
            $inReplyTo = ap_bsky_https_url_from_at_uri($reasonSubject, null);
        }
    }
    // Keep the quote target in content: the notification painters and Ice
    // Cubes read it from the "↪ QT <url>" line. A quote notification quotes
    // the subject; a reply or mention can quote any post (often the author's
    // own), named only by the record's embed.
    $quotedAt = $reason === 'quote' && $reasonSubject !== '' ? $reasonSubject : null;
    if ($quotedAt === null && in_array($reason, ['mention', 'reply'], true)) {
        $quotedAt = ap_bsky_record_quoted_post_uri($record);
    }
    if ($quotedAt !== null) {
        $qtLine = '↪ QT ' . ap_bsky_https_url_from_at_uri($quotedAt, null);
        $text = $text !== '' ? ($text . "\n\n" . $qtLine) : $qtLine;
    }

    // Upsert remote actor cache so Ice Cubes shows handle + avatar.
    if (function_exists('ap_remote_actor_upsert')) {
        ap_remote_actor_upsert($actorId, [
            // Keep the full Bluesky handle in username; host is always bsky.app
            // so acct renders like chiitan.love@bsky.app.
            'username' => $handle !== '' ? $handle : $did,
            'display_name' => trim((string) ($author['displayName'] ?? '')) !== ''
                ? (string) $author['displayName']
                : ($handle !== '' ? $handle : $did),
            'host' => 'bsky.app',
            'icon_source_url' => ap_bsky_avatar_public_url($author['avatar'] ?? null, $did),
        ]);
    }

    // Images / GIFs (external embeds) → mentions.media_urls for Ice Cubes + VAAK.
    $mediaUrls = [];
    if (in_array($reason, ['mention', 'reply', 'quote'], true)) {
        $mediaUrls = ap_bsky_notification_media_urls($notif, $ownerUserId, true);
    }
    if ($text === '' && $mediaUrls !== []) {
        // Keep empty body; clients render media_attachments. Avoid "(media)" sentinel
        // which hides that this was a Bluesky GIF/image share.
        $text = '';
    }

    return [
        'owner_user_id' => $ownerUserId,
        'owner_actor_id' => $ownerActorId,
        'activity_id' => $uri,
        'object_id' => $objectId,
        'actor_id' => $actorId,
        'type' => $objType,
        'activity_type' => $activityType,
        'content' => $text,
        'in_reply_to' => $inReplyTo,
        'created_at' => $indexedAt,
        'spoiler_text' => '',
        'sensitive' => 0,
        'media_urls' => $mediaUrls !== [] ? $mediaUrls : null,
    ];
}

/**
 * Store a Bluesky follow as a VAAK follow notification (events row).
 * Does NOT add to the AP followers table (would break delivery fan-out).
 *
 * @return array{inserted:bool,pushed:bool}
 */
function ap_bsky_ingest_follow_notification(
    int $ownerUserId,
    string $ownerActorId,
    array $notif,
    bool $pushNew = true
): array {
    $uri = trim((string) ($notif['uri'] ?? ''));
    $author = is_array($notif['author'] ?? null) ? $notif['author'] : [];
    $handle = ltrim(trim((string) ($author['handle'] ?? '')), '@');
    $did = trim((string) ($author['did'] ?? ''));
    if (($handle === '' && $did === '') || $uri === '') {
        return ['inserted' => false, 'pushed' => false];
    }
    $actorId = ap_bsky_actor_profile_url($handle !== '' ? $handle : $did);
    $indexedAt = trim((string) ($notif['indexedAt'] ?? ''));
    if ($indexedAt === '') {
        $indexedAt = gmdate('c');
    }

    if (function_exists('ap_remote_actor_upsert')) {
        ap_remote_actor_upsert($actorId, [
            'username' => $handle !== '' ? $handle : $did,
            'display_name' => trim((string) ($author['displayName'] ?? '')) !== ''
                ? (string) $author['displayName']
                : ($handle !== '' ? $handle : $did),
            'host' => 'bsky.app',
            'icon_source_url' => ap_bsky_avatar_public_url($author['avatar'] ?? null, $did),
        ]);
    }

    // Dedupe by activity uri stored in object_id.
    try {
        $st = ap_db()->prepare(
            "SELECT id FROM events
             WHERE type = 'Follow' AND action_taken = ?
               AND object_id = ?
             LIMIT 1"
        );
        $st->execute([AP_BSKY_FOLLOW_ACTION, $uri]);
        if ($st->fetchColumn()) {
            return ['inserted' => false, 'pushed' => false];
        }
    } catch (Throwable $e) {
        // proceed
    }

    if (function_exists('ap_metrics_record')) {
        ap_metrics_record(
            'Follow',
            $actorId,
            $uri,
            $ownerActorId,
            0,
            AP_BSKY_FOLLOW_ACTION,
            $handle !== '' ? ('@' . $handle) : $did,
            null,
            $indexedAt
        );
    } else {
        return ['inserted' => false, 'pushed' => false];
    }
    if (function_exists('ap_events_distinct_actor_ids_invalidate')) {
        ap_events_distinct_actor_ids_invalidate(AP_BSKY_FOLLOW_ACTION);
    }

    $pushed = false;
    // Mentions hides a linked VAAK user's Bluesky twin follow when their local
    // account already follows; do not push it either.
    $twin = ap_bsky_twin_local_actor_id($actorId);
    if ($pushNew && $twin !== '') {
        try {
            $owner = rtrim($ownerActorId, '/');
            $tw = ap_db()->prepare('SELECT 1 FROM followers WHERE (owner_actor_id = ? OR owner_actor_id = ?) AND (actor_id = ? OR actor_id = ?) LIMIT 1');
            $tw->execute([$owner, $owner . '/', $twin, $twin . '/']);
            if ($tw->fetchColumn() !== false) {
                $pushNew = false;
            }
        } catch (Throwable $e) {
            // push as before
        }
    }
    if ($pushNew && function_exists('ap_webpush_notify_event')) {
        $nid = null;
        try {
            if (function_exists('ap_masto_notification_id_for_follow_event')) {
                $fst = ap_db()->prepare(
                    "SELECT id, created_at FROM events
                     WHERE type = 'Follow' AND action_taken = ?
                       AND object_id = ?
                     ORDER BY id DESC LIMIT 1"
                );
                $fst->execute([AP_BSKY_FOLLOW_ACTION, $uri]);
                $frow = $fst->fetch();
                if (is_array($frow)) {
                    $nid = ap_masto_notification_id_for_follow_event(
                        (int) $frow['id'],
                        isset($frow['created_at']) ? (string) $frow['created_at'] : null
                    );
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
        ap_webpush_notify_event('follow', $actorId, $nid, null, $ownerUserId);
        $pushed = true;
    }
    return ['inserted' => true, 'pushed' => $pushed];
}

/**
 * Before notification rows are built, make sure every liked / reposted /
 * quoted / replied-to subject post is in the durable bsky_posts cache, and that
 * the owner's own appview-only posts are imported as local notes. Without
 * this, an interaction on a post VAAK never saw (e.g. a like on a reply made
 * in the Bluesky app) stored "liked your Bluesky post" and painted the
 * "Bluesky post" placeholder, or no post at all.
 *
 * Runs in the notification poller only (list paint stays cache-only). One
 * indexed lookup for the page, then at most two public getPosts calls for
 * the subjects that are missing; cached subjects cost nothing on later polls.
 *
 * @param list<array> $notifs
 * @return int Subjects fetched from AppView
 */
function ap_bsky_notification_subjects_warm(int $ownerUserId, array $notifs): int
{
    $want = [];
    foreach ($notifs as $notif) {
        if (!is_array($notif)) {
            continue;
        }
        $reason = strtolower(trim((string) ($notif['reason'] ?? '')));
        if (!in_array($reason, ['like', 'repost', 'quote', 'reply'], true)) {
            continue;
        }
        $subject = trim((string) ($notif['reasonSubject'] ?? ''));
        if (str_starts_with($subject, 'at://') && str_contains($subject, '/app.bsky.feed.post/')) {
            $want[$subject] = true;
        }
    }
    // Posts quoted inside a reply or mention: the quote card paints from the cache.
    foreach ($notifs as $notif) {
        $reason = is_array($notif) ? strtolower(trim((string) ($notif['reason'] ?? ''))) : '';
        if (!in_array($reason, ['mention', 'reply'], true) || !is_array($notif['record'] ?? null)) {
            continue;
        }
        $quoted = ap_bsky_record_quoted_post_uri($notif['record']);
        if ($quoted !== null) {
            $want[$quoted] = true;
        }
    }
    if ($want === [] || $ownerUserId < 1) {
        return 0;
    }
    ap_bsky_posts_migrate();
    $uris = array_keys($want);
    try {
        $ph = implode(',', array_fill(0, count($uris), '?'));
        $st = ap_db()->prepare("SELECT bsky_uri FROM bsky_posts WHERE bsky_uri IN ($ph)");
        $st->execute($uris);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cached) {
            unset($want[(string) $cached]);
        }
    } catch (Throwable $e) {
        return 0;
    }
    $session = ap_bsky_session_row($ownerUserId);
    $selfDid = ap_bsky_session_did(is_array($session) ? $session : null);
    // Own posts already cached (seen on Home) but not yet copied to the VAAK
    // profile by the backfill queue: import them now from the cache.
    if ($selfDid !== '') {
        foreach ($uris as $uri) {
            if (isset($want[$uri]) || !str_starts_with($uri, 'at://' . $selfDid . '/')) {
                continue;
            }
            $twin = ap_bsky_local_note_id_for_at_uri($uri, $ownerUserId, false);
            if (is_string($twin) && $twin !== '') {
                continue;
            }
            $item = ap_bsky_post_item_by_uri($uri);
            if (is_array($item['post'] ?? null)) {
                try {
                    ap_bsky_import_own_post_as_local($ownerUserId, $item['post']);
                } catch (Throwable $e) {
                    error_log('[ap-bsky] notification subject import: ' . $e->getMessage());
                }
            }
        }
    }
    // Do not retry the same missing (deleted / blocked) subject within a worker run.
    static $tried = [];
    $missing = [];
    foreach (array_keys($want) as $uri) {
        if (!isset($tried[$uri])) {
            $tried[$uri] = true;
            $missing[] = $uri;
        }
    }
    if ($missing === []) {
        return 0;
    }
    $fetched = 0;
    foreach (array_slice(array_chunk($missing, 25), 0, 2) as $chunk) {
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', [
            'uris' => implode(',', $chunk),
        ], null, null, 8);
        if (empty($got['ok']) || !is_array($got['json']['posts'] ?? null)) {
            continue;
        }
        foreach ($got['json']['posts'] as $post) {
            if (!is_array($post) || trim((string) ($post['uri'] ?? '')) === '') {
                continue;
            }
            try {
                ap_bsky_post_upsert_from_feed_item($post, $ownerUserId);
                $fetched++;
                // Own appview-only post: copy it to the VAAK profile now (no
                // federation) so the notification can open the local twin.
                $authorDid = trim((string) ($post['author']['did'] ?? ''));
                if ($selfDid !== '' && $authorDid === $selfDid) {
                    ap_bsky_import_own_post_as_local($ownerUserId, $post);
                }
            } catch (Throwable $e) {
                error_log('[ap-bsky] notification subject warm: ' . $e->getMessage());
            }
        }
    }
    return $fetched;
}

/**
 * Repair Bluesky like / repost notifications stored before subjects were
 * warmed at ingest. The poller only re-reads the newest page, so an older row
 * whose subject never reached bsky_posts keeps painting "Bluesky post" (or
 * nothing). Opt-in only: api/bin/bsky-notif-subject-backfill.php.
 *
 * @return array{rows:int,subjects:int,cached_before:int,fetched:int,text_updated:int,still_missing:list<int>,dry_run:bool}
 */
function ap_bsky_notification_subjects_backfill(int $ownerUserId, int $days, int $limit, bool $dryRun): array
{
    $out = ['rows' => 0, 'subjects' => 0, 'cached_before' => 0, 'fetched' => 0,
        'text_updated' => 0, 'non_post' => 0, 'still_missing' => [], 'dry_run' => $dryRun];
    if ($ownerUserId < 1) {
        return $out;
    }
    ap_bsky_posts_migrate();
    $st = ap_db()->prepare(
        "SELECT id, object_id, activity_id, activity_type, content FROM mentions
         WHERE owner_user_id = ? AND deleted_at IS NULL AND created_at >= ?
           AND activity_type IN ('Like', 'Announce') AND object_id LIKE 'https://bsky.app/profile/%'
         ORDER BY id DESC LIMIT ?"
    );
    $st->bindValue(1, $ownerUserId, PDO::PARAM_INT);
    $st->bindValue(2, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(3, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    $want = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $url = preg_replace('~#(like|reblog)-[a-z0-9]+$~i', '', (string) ($row['object_id'] ?? ''));
        $at = ap_bsky_at_uri_from_any_url((string) $url);
        if (!is_string($at) || !str_starts_with($at, 'at://')) {
            // A like / repost of a custom feed (or list, starter pack) was
            // stored with a bare profile link before ingest knew those.
            if (ap_bsky_notification_non_post_backfill_row($ownerUserId, $row, $dryRun)) {
                $out['non_post']++;
            } else {
                $out['still_missing'][] = (int) $row['id'];
            }
            continue;
        }
        $rows[] = ['id' => (int) $row['id'], 'at' => $at, 'content' => (string) ($row['content'] ?? '')];
        $want[$at] = (string) ($row['activity_type'] ?? '') === 'Announce' ? 'repost' : 'like';
    }
    $out['rows'] = count($rows) + count($out['still_missing']) + $out['non_post'];
    $out['subjects'] = count($want);
    if ($want === []) {
        if ($out['non_post'] > 0 && !$dryRun) {
            ap_notification_projection_invalidate_owner($ownerUserId);
        }
        return $out;
    }
    $uris = array_keys($want);
    $ph = implode(',', array_fill(0, count($uris), '?'));
    $cached = ap_db()->prepare("SELECT bsky_uri FROM bsky_posts WHERE bsky_uri IN ($ph)");
    $cached->execute($uris);
    $out['cached_before'] = count($cached->fetchAll(PDO::FETCH_COLUMN) ?: []);
    if ($dryRun) {
        return $out;
    }
    // The warm helper fetches at most 50 subjects per call; feed it in pages.
    foreach (array_chunk($uris, 50) as $chunk) {
        $notifs = [];
        foreach ($chunk as $at) {
            $notifs[] = ['reason' => $want[$at], 'reasonSubject' => $at];
        }
        $out['fetched'] += ap_bsky_notification_subjects_warm($ownerUserId, $notifs);
    }
    $upd = ap_db()->prepare('UPDATE mentions SET content = ? WHERE id = ? AND owner_user_id = ?');
    foreach ($rows as $row) {
        $preview = ap_bsky_subject_post_preview_text($row['at'], $ownerUserId);
        if ($preview === '') {
            $out['still_missing'][] = $row['id'];
            continue;
        }
        if (in_array($row['content'], ['liked your Bluesky post', 'boosted your Bluesky post', ''], true)) {
            $upd->execute([$preview, $row['id'], $ownerUserId]);
            $out['text_updated']++;
        }
    }
    // Cached notification pages still hold the empty paint.
    ap_notification_projection_invalidate_owner($ownerUserId);
    sort($out['still_missing']);
    return $out;
}

/**
 * One stored like / repost row whose object_id is a bare profile link: read
 * the like / repost record from the liker's PDS to learn its subject. When
 * that subject is a feed, list, starter pack or labeler, point the row at
 * its bsky.app page and give it a label body. False for anything else.
 *
 * @param array<string,mixed> $row id, object_id, activity_id, content
 */
function ap_bsky_notification_non_post_backfill_row(int $ownerUserId, array $row, bool $dryRun): bool
{
    $objectId = (string) ($row['object_id'] ?? '');
    if (!preg_match('~^https://bsky\.app/profile/[^/#?]+(#(?:like|reblog)-[a-z0-9]+)?$~i', $objectId, $om)) {
        return false;
    }
    $activity = trim((string) ($row['activity_id'] ?? ''));
    if (!preg_match('~^at://did:[^/]+/app\.bsky\.feed\.(like|repost)/[^/\s]+$~', $activity)) {
        return false;
    }
    $rec = ap_bsky_get_record_direct($activity);
    $subject = trim((string) ($rec['value']['subject']['uri'] ?? ''));
    $label = $subject !== '' ? ap_bsky_notification_non_post_subject_label($subject) : '';
    if (empty($rec['ok']) || $label === '') {
        return false;
    }
    if ($dryRun) {
        return true;
    }
    $newObject = ap_bsky_https_url_from_at_uri($subject, null) . ($om[1] ?? '');
    $content = (string) ($row['content'] ?? '');
    $newContent = in_array($content, ['liked your Bluesky post', 'boosted your Bluesky post', ''], true) ? $label : $content;
    ap_db()->prepare('UPDATE mentions SET object_id = ?, content = ? WHERE id = ? AND owner_user_id = ?')
        ->execute([$newObject, $newContent, (int) $row['id'], $ownerUserId]);
    return true;
}

/**
 * Repair Bluesky reply / mention notifications stored before ingest kept the
 * post they quote. Re-reads those posts from the public AppView, appends the
 * "↪ QT <url>" line and caches the quoted post so the card paints it.
 * Opt-in only: api/bin/bsky-notif-quote-backfill.php.
 *
 * @return array{rows:int,fetched:int,quoting:int,updated:int,dry_run:bool,ids:list<int>}
 */
function ap_bsky_notification_quotes_backfill(int $ownerUserId, int $days, int $limit, bool $dryRun): array
{
    $out = ['rows' => 0, 'fetched' => 0, 'quoting' => 0, 'updated' => 0, 'dry_run' => $dryRun, 'ids' => []];
    if ($ownerUserId < 1) {
        return $out;
    }
    $st = ap_db()->prepare(
        "SELECT id, activity_id, content FROM mentions
         WHERE owner_user_id = ? AND deleted_at IS NULL AND created_at >= ?
           AND activity_type = 'Create' AND activity_id LIKE 'at://%/app.bsky.feed.post/%'
           AND content NOT LIKE '%↪ QT%'
         ORDER BY id DESC LIMIT ?"
    );
    $st->bindValue(1, $ownerUserId, PDO::PARAM_INT);
    $st->bindValue(2, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(3, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $rows = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        $at = trim((string) ($row['activity_id'] ?? ''));
        if (preg_match('~^at://did:[^/\s]+/app\.bsky\.feed\.post/[A-Za-z0-9._:\~-]+$~D', $at)) {
            $rows[$at][] = ['id' => (int) $row['id'], 'content' => (string) ($row['content'] ?? '')];
        }
    }
    $out['rows'] = array_sum(array_map('count', $rows));
    $notifs = [];
    $upd = ap_db()->prepare('UPDATE mentions SET content = ? WHERE id = ? AND owner_user_id = ?');
    foreach (array_chunk(array_keys($rows), 25) as $chunk) {
        $got = ap_bsky_xrpc(AP_BSKY_PUBLIC_API, 'app.bsky.feed.getPosts', 'GET', ['uris' => implode(',', $chunk)], null, null, 8);
        if (empty($got['ok']) || !is_array($got['json']['posts'] ?? null)) {
            continue;
        }
        foreach ($got['json']['posts'] as $post) {
            $uri = is_array($post) ? (string) ($post['uri'] ?? '') : '';
            if (!isset($rows[$uri]) || !is_array($post['record'] ?? null)) {
                continue;
            }
            $out['fetched']++;
            $quoted = ap_bsky_record_quoted_post_uri($post['record']);
            if ($quoted === null) {
                continue;
            }
            $out['quoting']++;
            $notifs[] = ['reason' => 'reply', 'record' => $post['record']];
            $line = '↪ QT ' . ap_bsky_https_url_from_at_uri($quoted, null);
            foreach ($rows[$uri] as $row) {
                $out['ids'][] = $row['id'];
                if ($dryRun) {
                    continue;
                }
                $text = trim($row['content']);
                $upd->execute([$text !== '' ? ($text . "\n\n" . $line) : $line, $row['id'], $ownerUserId]);
                $out['updated']++;
            }
        }
    }
    if (!$dryRun && $notifs !== []) {
        foreach (array_chunk($notifs, 50) as $chunk) {
            ap_bsky_notification_subjects_warm($ownerUserId, $chunk);
        }
        ap_notification_projection_invalidate_owner($ownerUserId);
    }
    sort($out['ids']);
    return $out;
}

/**
 * True when this Bluesky notification's author DID is on the owner's hide set.
 * Local caches only. Does not federate and does not write.
 *
 * @param array<string,mixed> $notif
 */
function ap_bsky_notification_author_hidden(int $ownerUserId, array $notif): bool
{
    if ($ownerUserId < 1) {
        return false;
    }
    $author = is_array($notif['author'] ?? null) ? $notif['author'] : [];
    $did = trim((string) ($author['did'] ?? ''));
    if (!str_starts_with($did, 'did:')) {
        $uri = trim((string) ($notif['uri'] ?? ''));
        if (preg_match('~^at://(did:[^/]+)~', $uri, $m)) {
            $did = $m[1];
        }
    }
    if (!str_starts_with($did, 'did:')) {
        return false;
    }
    $set = ap_bsky_hide_did_set($ownerUserId);
    return isset($set[$did]);
}

/**
 * @param list<array> $notifs
 * @return array{ok:bool,inserted:int,skipped:int,pushed:int,errors:list<string>}
 */
function ap_bsky_ingest_notifications(int $ownerUserId, array $notifs, bool $pushNew = true): array
{
    $inserted = 0;
    $skipped = 0;
    $pushed = 0;
    $errors = [];
    if ($ownerUserId < 1) {
        return ['ok' => false, 'inserted' => 0, 'skipped' => 0, 'pushed' => 0, 'errors' => ['bad owner']];
    }
    $ownerActorId = function_exists('ap_db_owner_actor_id_for_user_id')
        ? (string) ap_db_owner_actor_id_for_user_id($ownerUserId)
        : '';
    if ($ownerActorId === '' && function_exists('ap_local_actor_id')) {
        $ownerActorId = (string) ap_local_actor_id();
    }
    try {
        ap_bsky_notification_subjects_warm($ownerUserId, $notifs);
    } catch (Throwable $e) {
        error_log('[ap-bsky] notification subjects warm: ' . $e->getMessage());
    }

    foreach ($notifs as $notif) {
        if (!is_array($notif)) {
            $skipped++;
            continue;
        }
        try {
            if (ap_bsky_notification_author_hidden($ownerUserId, $notif)) {
                $skipped++;
                continue;
            }
            $reason = strtolower(trim((string) ($notif['reason'] ?? '')));
            if ($reason === 'follow') {
                $fr = ap_bsky_ingest_follow_notification($ownerUserId, $ownerActorId, $notif, $pushNew);
                if (!empty($fr['inserted'])) {
                    $inserted++;
                    if (!empty($fr['pushed'])) {
                        $pushed++;
                    }
                } else {
                    $skipped++;
                }
                continue;
            }
            $row = ap_bsky_notification_to_mention_row($ownerUserId, $ownerActorId, $notif);
            if ($row === null) {
                $skipped++;
                continue;
            }
            $activityId = (string) ($row['activity_id'] ?? '');
            $objectId = (string) ($row['object_id'] ?? '');
            $exists = false;
            try {
                $st = ap_db()->prepare(
                    'SELECT id FROM mentions
                     WHERE owner_user_id = ?
                       AND deleted_at IS NULL
                       AND (activity_id = ? OR object_id = ?)
                     LIMIT 1'
                );
                $st->execute([$ownerUserId, $activityId, $objectId]);
                $exists = (bool) $st->fetchColumn();
            } catch (Throwable $e) {
                // proceed to store
            }
            if ($exists) {
                $skipped++;
                continue;
            }
            if (!function_exists('ap_mention_store')) {
                $errors[] = 'ap_mention_store missing';
                continue;
            }
            ap_mention_store($row);
            $inserted++;

            if ($pushNew && function_exists('ap_webpush_notify_event') && function_exists('ap_masto_mention_notif_type')) {
                $type = ap_masto_mention_notif_type($row);
                if (is_string($type) && $type !== '') {
                    $nid = null;
                    try {
                        $st = ap_db()->prepare(
                            'SELECT id, created_at FROM mentions
                             WHERE owner_user_id = ? AND object_id = ? AND deleted_at IS NULL
                             ORDER BY id DESC LIMIT 1'
                        );
                        $st->execute([$ownerUserId, $objectId]);
                        $mrow = $st->fetch();
                        if (is_array($mrow) && function_exists('ap_masto_notification_id_for_mention')) {
                            $nid = ap_masto_notification_id_for_mention(
                                (int) $mrow['id'],
                                isset($mrow['created_at']) ? (string) $mrow['created_at'] : null
                            );
                        }
                    } catch (Throwable $e) {
                        // push without stable id
                    }
                    ap_webpush_notify_event(
                        $type,
                        (string) ($row['actor_id'] ?? ''),
                        $nid,
                        (string) ($row['content'] ?? ''),
                        $ownerUserId
                    );
                    $pushed++;
                }
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    return [
        'ok' => $errors === [],
        'inserted' => $inserted,
        'skipped' => $skipped,
        'pushed' => $pushed,
        'errors' => $errors,
    ];
}

/** True when a Bluesky post record @-mentions this DID. */
function ap_bsky_record_mentions_did(?array $record, string $did): bool
{
    $did = trim($did);
    if ($did === '' || !is_array($record)) {
        return false;
    }
    $facets = $record['facets'] ?? [];
    if (!is_array($facets)) {
        return false;
    }
    foreach ($facets as $facet) {
        if (!is_array($facet)) {
            continue;
        }
        $features = $facet['features'] ?? [];
        if (!is_array($features)) {
            continue;
        }
        foreach ($features as $feat) {
            if (!is_array($feat)) {
                continue;
            }
            $t = strtolower((string) ($feat['$type'] ?? ''));
            if (str_contains($t, 'mention') && strcasecmp((string) ($feat['did'] ?? ''), $did) === 0) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Flatten getPostThread nodes into PostView-shaped posts (root first).
 *
 * @param array<string,mixed> $node
 * @param list<array<string,mixed>> $out
 */
function ap_bsky_collect_thread_posts(array $node, int $depth, int $maxDepth, array &$out): void
{
    if ($depth > $maxDepth || count($out) >= 40) {
        return;
    }
    $t = (string) ($node['$type'] ?? '');
    if ($t !== '' && (str_contains($t, 'NotFound') || str_contains($t, 'Blocked'))) {
        return;
    }
    $post = is_array($node['post'] ?? null) ? $node['post'] : null;
    if (is_array($post) && trim((string) ($post['uri'] ?? '')) !== '') {
        $out[] = $post;
    }
    $replies = $node['replies'] ?? [];
    if (!is_array($replies)) {
        return;
    }
    foreach ($replies as $child) {
        if (is_array($child)) {
            ap_bsky_collect_thread_posts($child, $depth + 1, $maxDepth, $out);
        }
    }
}

/**
 * Bluesky only emits `reply` when someone replies to *your* post, and `mention`
 * when the record still @-tags you. A follow-up reply to their own mention of
 * you is neither, so listNotifications never returns it. Walk recent mention
 * threads and ingest those replies as VAAK mention notifications.
 *
 * @return array{ok:bool,inserted:int,skipped:int,scanned:int}
 */
function ap_bsky_ingest_mention_thread_replies(int $ownerUserId, bool $pushNew = true): array
{
    $out = ['ok' => true, 'inserted' => 0, 'skipped' => 0, 'scanned' => 0];
    if ($ownerUserId < 1 || !ap_bsky_tab_enabled()) {
        return $out;
    }
    $session = ap_bsky_session_row($ownerUserId);
    if (!is_array($session)) {
        return $out;
    }
    $selfDid = trim((string) ($session['did'] ?? ''));
    $selfHandle = strtolower(ltrim((string) ($session['handle'] ?? ''), '@'));
    $pds = rtrim((string) ($session['pds_host'] ?? AP_BSKY_DEFAULT_PDS), '/');
    $since = gmdate('c', time() - 7 * 86400);
    $roots = [];
    try {
        $st = ap_db()->prepare(
            "SELECT activity_id FROM mentions
             WHERE owner_user_id = ?
               AND deleted_at IS NULL
               AND activity_id LIKE 'at://%'
               AND created_at >= ?
               AND COALESCE(activity_type, '') IN ('Create', 'Mention', 'Quote', '')
             ORDER BY created_at DESC
             LIMIT 12"
        );
        $st->execute([$ownerUserId, $since]);
        while ($row = $st->fetch()) {
            $uri = trim((string) ($row['activity_id'] ?? ''));
            if (str_starts_with($uri, 'at://') && str_contains($uri, '/app.bsky.feed.post/')) {
                $roots[$uri] = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-bsky] mention thread roots: ' . $e->getMessage());
        return $out;
    }
    if ($roots === []) {
        return $out;
    }

    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
    }
    $access = !empty($tok['ok']) ? (string) $tok['access'] : null;
    $synthetic = [];

    foreach (array_keys($roots) as $rootUri) {
        $out['scanned']++;
        $threadRes = null;
        $hosts = ap_bsky_feed_hosts($pds);
        $hosts[] = AP_BSKY_PUBLIC_API;
        foreach ($hosts as $apiHost) {
            $attempt = ap_bsky_xrpc(
                $apiHost,
                'app.bsky.feed.getPostThread',
                'GET',
                ['uri' => $rootUri, 'depth' => '4'],
                null,
                $access,
                10
            );
            if (!empty($attempt['ok']) && is_array($attempt['json']['thread'] ?? null)) {
                $threadRes = $attempt;
                break;
            }
        }
        if ($threadRes === null) {
            continue;
        }
        $posts = [];
        ap_bsky_collect_thread_posts($threadRes['json']['thread'], 0, 4, $posts);
        foreach ($posts as $post) {
            if (!is_array($post)) {
                continue;
            }
            $uri = trim((string) ($post['uri'] ?? ''));
            if ($uri === '' || isset($roots[$uri])) {
                continue; // skip the mention root itself
            }
            $author = is_array($post['author'] ?? null) ? $post['author'] : [];
            $authorDid = trim((string) ($author['did'] ?? ''));
            $authorHandle = strtolower(ltrim((string) ($author['handle'] ?? ''), '@'));
            if (($selfDid !== '' && $authorDid === $selfDid)
                || ($selfHandle !== '' && $authorHandle === $selfHandle)) {
                continue;
            }
            $record = is_array($post['record'] ?? null) ? $post['record'] : [];
            $parentUri = '';
            $reply = is_array($record['reply'] ?? null) ? $record['reply'] : [];
            if (is_array($reply['parent'] ?? null)) {
                $parentUri = trim((string) ($reply['parent']['uri'] ?? ''));
            }
            $rootReplyUri = '';
            if (is_array($reply['root'] ?? null)) {
                $rootReplyUri = trim((string) ($reply['root']['uri'] ?? ''));
            }
            $isDirectReplyToMention = $parentUri !== '' && isset($roots[$parentUri]);
            $isSameThreadAsMention = $rootReplyUri !== '' && isset($roots[$rootReplyUri]);
            $tagsUs = $selfDid !== '' && ap_bsky_record_mentions_did($record, $selfDid);
            // Direct reply to a post that mentioned us, or a later @-mention in
            // that thread. Do not ingest the entire hellthread.
            if (!$isDirectReplyToMention && !($isSameThreadAsMention && $tagsUs)) {
                continue;
            }
            $synthetic[] = [
                'reason' => $tagsUs ? 'mention' : 'reply',
                'uri' => $uri,
                'cid' => (string) ($post['cid'] ?? ''),
                'author' => $author,
                'record' => $record,
                'reasonSubject' => $parentUri !== '' ? $parentUri : $rootUri,
                'indexedAt' => (string) ($post['indexedAt'] ?? ($record['createdAt'] ?? gmdate('c'))),
                'isRead' => false,
            ];
            if (count($synthetic) >= 25) {
                break 2;
            }
        }
    }

    if ($synthetic === []) {
        return $out;
    }
    $ing = ap_bsky_ingest_notifications($ownerUserId, $synthetic, $pushNew);
    $out['inserted'] = (int) ($ing['inserted'] ?? 0);
    $out['skipped'] = (int) ($ing['skipped'] ?? 0);
    $out['ok'] = !empty($ing['ok']);
    return $out;
}

/**
 * Poll Bluesky notifications for one connected user and ingest into VAAK.
 *
 * @return array{ok:bool,error?:string,fetched?:int,inserted?:int,skipped?:int,pushed?:int,backfill?:bool}
 */
function ap_bsky_poll_notifications(int $ownerUserId, int $limit = 50): array
{
    if ($ownerUserId < 1) {
        return ['ok' => false, 'error' => 'bad owner'];
    }
    if (!ap_bsky_tab_enabled()) {
        return ['ok' => false, 'error' => 'bluesky_tab disabled'];
    }
    if (ap_bsky_session_row($ownerUserId) === null) {
        return ['ok' => false, 'error' => 'not connected'];
    }

    ap_bsky_migrate();
    $wm = ap_bsky_notif_watermark_get($ownerUserId);
    $isBackfill = ($wm['polled_at'] === null || $wm['polled_at'] === '');

    $listed = ap_bsky_list_notifications(
        $ownerUserId,
        $limit,
        null, // always take newest page; dedupe handles repeats
        AP_BSKY_NOTIF_REASONS
    );
    if (empty($listed['ok'])) {
        return ['ok' => false, 'error' => (string) ($listed['error'] ?? 'list failed')];
    }
    $notifs = is_array($listed['notifications'] ?? null) ? $listed['notifications'] : [];

    // Ensure webpush + masto helpers are available for push + type mapping.
    if (!function_exists('ap_webpush_notify_event')) {
        $wp = __DIR__ . '/ap-webpush.php';
        if (is_file($wp)) {
            require_once $wp;
        }
    }
    if (!function_exists('ap_masto_mention_notif_type')) {
        $ent = __DIR__ . '/ap-masto-entities.php';
        if (is_file($ent)) {
            require_once __DIR__ . '/ap-r2.php';
            require_once $ent;
        }
    }

    $ing = ap_bsky_ingest_notifications($ownerUserId, $notifs, !$isBackfill);
    $threadIng = ['inserted' => 0, 'skipped' => 0, 'scanned' => 0];
    if (!$isBackfill) {
        try {
            $threadIng = ap_bsky_ingest_mention_thread_replies($ownerUserId, true);
        } catch (Throwable $e) {
            error_log('[ap-bsky] mention thread replies: ' . $e->getMessage());
        }
    }
    $seenAt = gmdate('c');
    ap_bsky_notif_watermark_set(
        $ownerUserId,
        isset($listed['cursor']) && is_string($listed['cursor']) ? $listed['cursor'] : ($wm['cursor'] ?? null),
        $seenAt,
        $seenAt
    );
    // Best-effort: mark Bluesky side seen so their app unread badge clears too.
    ap_bsky_update_seen($ownerUserId, $seenAt);

    return [
        'ok' => true,
        'fetched' => count($notifs),
        'inserted' => (int) ($ing['inserted'] ?? 0) + (int) ($threadIng['inserted'] ?? 0),
        'skipped' => (int) ($ing['skipped'] ?? 0) + (int) ($threadIng['skipped'] ?? 0),
        'pushed' => (int) ($ing['pushed'] ?? 0),
        'thread_scanned' => (int) ($threadIng['scanned'] ?? 0),
        'backfill' => $isBackfill,
        'errors' => $ing['errors'] ?? [],
    ];
}

/**
 * Poll every connected Bluesky session.
 *
 * @return array{ok:bool,users:int,inserted:int,pushed:int,errors:list<string>}
 */
function ap_bsky_poll_all_notifications(int $limit = 50): array
{
    ap_bsky_migrate();
    $users = 0;
    $inserted = 0;
    $pushed = 0;
    $errors = [];
    try {
        $rows = ap_db()->query('SELECT owner_user_id FROM bsky_sessions ORDER BY owner_user_id ASC')->fetchAll();
    } catch (Throwable $e) {
        return ['ok' => false, 'users' => 0, 'inserted' => 0, 'pushed' => 0, 'errors' => [$e->getMessage()]];
    }
    foreach ($rows as $row) {
        $uid = (int) ($row['owner_user_id'] ?? 0);
        if ($uid < 1) {
            continue;
        }
        $users++;
        // Per-account Bluesky time cap so one slow account cannot hold the cron lock.
        $ownBudget = ap_bsky_budget_remaining() === null;
        if ($ownBudget) {
            ap_bsky_budget_begin(AP_BSKY_NOTIF_POLL_BUDGET);
        }
        try {
            $res = ap_bsky_poll_notifications($uid, $limit);
        } finally {
            if ($ownBudget) {
                ap_bsky_budget_clear();
            }
        }
        if (empty($res['ok'])) {
            $errors[] = 'user ' . $uid . ': ' . (string) ($res['error'] ?? 'fail');
            continue;
        }
        $inserted += (int) ($res['inserted'] ?? 0);
        $pushed += (int) ($res['pushed'] ?? 0);
        foreach ($res['errors'] ?? [] as $err) {
            if (is_string($err) && $err !== '') {
                $errors[] = 'user ' . $uid . ': ' . $err;
            }
        }
    }
    return [
        'ok' => $errors === [],
        'users' => $users,
        'inserted' => $inserted,
        'pushed' => $pushed,
        'errors' => $errors,
    ];
}

/** Home-only current local-mirror provenance; never XRPC or cached permissions. */
function ap_bsky_home_mirror_segment_flags(array $uris): array
{
    $clean=[]; $out=[];
    foreach($uris as $uri){$uri=rtrim(trim((string)$uri),'/');if(preg_match('~^at://(did:[^/]+)/app\.bsky\.feed\.post/[^/?#]+$~D',$uri)){$clean[$uri]=true;$out[$uri]=['mirror'=>false,'note_id'=>null,'canonical_note_id'=>null];}}
    if(!$clean)return $out;
    $db=ap_db(); $posts=[];
    $load=static function(array $keys)use($db,&$posts):void{
        foreach(array_chunk(array_values(array_unique($keys)),200)as $chunk){if(!$chunk)continue;$ph=implode(',',array_fill(0,count($chunk),'?'));
            $st=$db->prepare("SELECT p.bsky_uri,p.author_did,p.reply_root,p.reply_parent,p.raw_json,c.note_id,c.owner_user_id,l.fediverse_id,l.ap_object_id FROM bsky_posts p LEFT JOIN bsky_crossposts c ON c.bsky_uri=p.bsky_uri LEFT JOIN bsky_post_links l ON l.bsky_uri=p.bsky_uri WHERE p.bsky_uri IN ($ph)");$st->execute($chunk);
            foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[]as $row){$posts[(string)$row['bsky_uri']]=$row;}
        }
    };
    $load(array_keys($clean));$roots=[];$tipBudget=256;
    foreach($posts as $uri=>$row){$root=trim((string)($row['reply_root']??''));$roots[$root!==''?$root:$uri]=true;}
    ksort($roots,SORT_STRING);
    // Indexed tips under selected roots are anchors, not authority for siblings.
    foreach(array_chunk(array_keys($roots),200)as $chunk){if($tipBudget<1)break;$ph=implode(',',array_fill(0,count($chunk),'?'));$st=$db->prepare("SELECT p.bsky_uri FROM bsky_posts p WHERE (p.reply_root IN ($ph) OR p.bsky_uri IN ($ph)) AND EXISTS(SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri=p.bsky_uri) ORDER BY p.bsky_uri LIMIT $tipBudget");$st->execute(array_merge($chunk,$chunk));$tips=array_column($st->fetchAll(PDO::FETCH_ASSOC)?:[],'bsky_uri');$tipBudget-=count($tips);$load($tips);}
    $load(array_keys($roots));
    $claims=[];$notes=[];
    foreach($posts as $uri=>$p){
        if(!preg_match('~^at://(did:[^/]+)/app\.bsky\.feed\.post/[^/?#]+$~D',$uri,$m)||(string)($p['author_did']??'')!==$m[1])continue;
        $record=json_decode((string)($p['raw_json']??''),true);$record=is_array($record)?($record['record']??$record['post']['record']??$record['value']??[]):[];
        foreach([['note_id',(int)($p['owner_user_id']??0)],['fediverse_id',0],['ap_object_id',0],['record',0]]as [$key,$owner]){
            $note=rtrim(trim((string)($key==='record'?($record['fediverseId']??''):($p[$key]??''))),'/');
            if(!ap_bsky_is_local_note_id($note))continue;$claims[]=[$uri,$note,$m[1],$owner];$notes[$note]=true;
        }
    }
    if(!$claims)return $out;
    // Canonical identity survives local deletion; it cannot grant audience access.
    $trustedMaps=[];
    $owners=$db->query('SELECT u.id AS owner_user_id,u.actor_id,s.did FROM ap_users u LEFT JOIN bsky_sessions s ON s.owner_user_id=u.id')->fetchAll(PDO::FETCH_ASSOC)?:[];
    foreach($claims as [$uri,$note,$did,$owner])foreach($owners as $user){
        if($owner<1)continue;
        if(!str_starts_with($note,rtrim((string)$user['actor_id'],'/').'/notes/'))continue;
        if($owner>0?$owner===(int)$user['owner_user_id']:(string)($user['did']??'')===$did){if(isset($out[$uri]))$out[$uri]['canonical_note_id']=$note;$trustedMaps[$uri."\n".$note]=true;break;}
    }
    $local=[];
    foreach(array_chunk(array_keys($notes),200)as $chunk){$ph=implode(',',array_fill(0,count($chunk),'?'));
        $variants=[];foreach($chunk as $note){$variants[]=$note;$variants[]=$note.'/';}$ph=implode(',',array_fill(0,count($variants),'?'));
        $st=$db->prepare("SELECT n.note_id,u.id AS owner_user_id,s.did,o.raw_create_json FROM (SELECT note_id FROM masto_statuses WHERE note_id IN ($ph) UNION SELECT id AS note_id FROM outbox_notes WHERE id IN ($ph)) n JOIN ap_users u ON substr(rtrim(n.note_id,'/'),1,length(rtrim(u.actor_id,'/'))+7)=rtrim(u.actor_id,'/')||'/notes/' LEFT JOIN bsky_sessions s ON s.owner_user_id=u.id LEFT JOIN outbox_notes o ON rtrim(o.id,'/')=rtrim(n.note_id,'/') WHERE u.disabled_at IS NULL ");$st->execute(array_merge($variants,$variants));
        foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[]as $row){$local[rtrim((string)$row['note_id'],'/')]=$row;}
    }
    $imports=[];foreach($claims as [$uri,$note,$did,$owner]){
        $doc=json_decode((string)($local[$note]['raw_create_json']??''),true);$origin=is_array($doc)?(string)($doc['object']['vaakOrigin']??''):'';$sourceValid=is_array($doc)&&is_array($doc['object']??null);
        $actor=strstr($note,'/notes/',true);if($origin==='bluesky'||(!$sourceValid&&$actor!==false&&$note===$actor.'/notes/'.substr(hash('sha256',$uri),0,16)))$imports[$uri."\n".$note]=true;
    }
    foreach($out as $uri=>&$flag)if(isset($imports[$uri."\n".($flag['canonical_note_id']??'')]))$flag['canonical_note_id']=null;unset($flag);
    $anchors=[];
    foreach($claims as [$uri,$note,$did,$owner]){
        if(isset($imports[$uri."\n".$note]))continue;$l=$local[$note]??null;$mirror=false;
        if(is_array($l)){$mirror=$owner>0?$owner===(int)$l['owner_user_id']:(string)($l['did']??'')===$did;}
        if(!$mirror&&!isset($trustedMaps[$uri."\n".$note]))continue;
        $raw=json_decode((string)($l['raw_create_json']??''),true);$obj=is_array($raw)?($raw['object']??$raw):[];$first=trim((string)($obj['blueskyUri']??''));
        $anchors[]=[$uri,$note,$did,$first,$mirror];
    }
    // One bounded bulk ancestor read; no per-anchor/per-parent SQL loop.
    $ancestorSeeds=[];foreach($anchors as [$uri,$note,$did,$first,$mirror]){if($first!==$uri&&trim((string)($posts[$uri]['reply_parent']??''))!=='')$ancestorSeeds[$uri]=true;}
    $ancestorSeeds=array_keys($ancestorSeeds);sort($ancestorSeeds,SORT_STRING);$ancestorSeeds=array_slice($ancestorSeeds,0,256);
    if($ancestorSeeds){$ph=implode(',',array_fill(0,count($ancestorSeeds),'?'));
        $st=$db->prepare("WITH RECURSIVE lineage(bsky_uri,author_did,reply_root,reply_parent,raw_json) AS (SELECT bsky_uri,author_did,reply_root,reply_parent,raw_json FROM bsky_posts WHERE bsky_uri IN ($ph) UNION SELECT p.bsky_uri,p.author_did,p.reply_root,p.reply_parent,p.raw_json FROM bsky_posts p JOIN lineage a ON p.bsky_uri=a.reply_parent WHERE p.author_did=a.author_did AND (p.reply_root=a.reply_root OR p.bsky_uri=a.reply_root)) SELECT * FROM lineage LIMIT 2048");$st->execute($ancestorSeeds);
        foreach($st->fetchAll(PDO::FETCH_ASSOC)?:[]as $row){$key=(string)$row['bsky_uri'];if(!isset($posts[$key]))$posts[$key]=$row;}
    }
    foreach($anchors as [$uri,$note,$did,$first,$mirror]){
        $seen=[];$chain=[];$complete=false;$expectedRoot=trim((string)($posts[$uri]['reply_root']??''));
        for($depth=0;$depth<256;$depth++){
            if(isset($seen[$uri]))break;$seen[$uri]=true;$p=$posts[$uri]??null;
            if(!is_array($p)||(string)($p['author_did']??'')!==$did||!str_starts_with($uri,'at://'.$did.'/app.bsky.feed.post/'))break;
            if($chain&&$uri!==$expectedRoot&&trim((string)($p['reply_root']??''))!==$expectedRoot)break;
            $raw=json_decode((string)($p['raw_json']??''),true);$record=is_array($raw)?($raw['record']??$raw['post']['record']??$raw['value']??[]):[];
            $marker=rtrim(trim((string)($record['fediverseId']??'')),'/');
            if($marker!==''&&$marker!==$note)break;
            $chain[]=$uri;
            // Stop at this note's first segment, never the enclosing remote root.
            if(($first!==''&&$uri===$first)||rtrim((string)($record['fediverseId']??''),'/')===$note){$complete=true;break;}
            $parent=trim((string)($p['reply_parent']??''));$root=trim((string)($p['reply_root']??''));
            if($parent===''||$root===''||$uri===$root)break;
            $uri=$parent;
        }
        // Direct anchor remains proven. Inheritance needs a complete own-note boundary.
        $outUri=$chain[0]??'';if(isset($out[$outUri]))$out[$outUri]=['mirror'=>$mirror,'note_id'=>$mirror?$note:null,'canonical_note_id'=>$note];
        if($complete)foreach($chain as $segment)if(isset($out[$segment]))$out[$segment]=['mirror'=>$mirror,'note_id'=>$mirror?$note:null,'canonical_note_id'=>$note];
    }
    return $out;
}

/** Home-only top-level return boundary, including stale ranked/hydrated envelopes. */
function ap_bsky_home_filter_items(array $items, int $ownerUserId): array
{
    $uris=[];$keys=[];
    foreach($items as $i=>$item){$row=is_array($item['row']??null)?$item['row']:$item;$uri=(string)($row['bsky_uri']??$row['post']['uri']??$row['uri']??'');$uri=rtrim(trim($uri),'/');if(str_starts_with($uri,'at://')){$keys[$i]=$uri;$uris[]=$uri;}}
    if(!$uris)return $items;
    $session=ap_db()->prepare('SELECT did FROM bsky_sessions WHERE owner_user_id=? LIMIT 1');$session->execute([$ownerUserId]);$own=(string)($session->fetchColumn()?:'');
    $flags=ap_bsky_home_mirror_segment_flags($uris);$out=[];
    foreach($items as $i=>$item){$uri=$keys[$i]??'';if($uri!==''&&(($own!==''&&str_starts_with($uri,'at://'.$own.'/'))||!empty($flags[$uri]['mirror'])||!empty($flags[$uri]['canonical_note_id'])))continue;$out[]=$item;}
    return $out;
}

/**
 * Give Jetstream rows stored before blob-built embeds their media URLs.
 * Those rows have no embed_json, so Home painted the text alone (or a
 * "Bluesky post" link card when the post was media only). Opt-in only:
 * api/bin/bsky-jetstream-media-backfill.php.
 *
 * @return array{scanned:int,repaired:int,no_media:int,dry_run:bool,sample:list<string>}
 */
function ap_bsky_jetstream_media_backfill(int $days, int $limit, bool $dryRun): array
{
    $out = ['scanned' => 0, 'repaired' => 0, 'no_media' => 0, 'dry_run' => $dryRun, 'sample' => []];
    ap_bsky_posts_migrate();
    $st = ap_db()->prepare(
        "SELECT bsky_uri, author_did, raw_json FROM bsky_posts
         WHERE embed_json IS NULL AND indexed_at >= ? AND raw_json LIKE '%\"embed\":{%'
         ORDER BY indexed_at DESC LIMIT ?"
    );
    $st->bindValue(1, gmdate('Y-m-d\TH:i:s', time() - max(1, $days) * 86400));
    $st->bindValue(2, max(1, $limit), PDO::PARAM_INT);
    $st->execute();
    $upd = ap_db()->prepare('UPDATE bsky_posts SET embed_json = ?, raw_json = ? WHERE bsky_uri = ? AND embed_json IS NULL');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $out['scanned']++;
        $raw = json_decode((string) ($row['raw_json'] ?? ''), true);
        $synth = is_array($raw)
            ? ap_bsky_record_embed_synth_compact($raw['record']['embed'] ?? null, (string) ($row['author_did'] ?? ''))
            : null;
        if ($synth === null) {
            $out['no_media']++;
            continue;
        }
        $out['repaired']++;
        if (count($out['sample']) < 10) {
            $out['sample'][] = (string) $row['bsky_uri'];
        }
        if ($dryRun) {
            continue;
        }
        $raw['embed'] = $synth;
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $upd->execute([json_encode($synth, $flags), json_encode($raw, $flags), (string) $row['bsky_uri']]);
    }
    return $out;
}
