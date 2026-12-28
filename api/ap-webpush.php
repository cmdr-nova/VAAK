<?php
/**
 * Mastodon Web Push for Ice Cubes (VAPID + encrypted payloads).
 * Keys live in /etc/mkultra/vapid.json (outside deploy/rsync).
 * Library: /srv/mkultra/services/webpush (minishlink/web-push).
 */
declare(strict_types=1);
// Refuse direct HTTP hits (include/require only)
if (PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'Library only';
    exit;
}


require_once __DIR__ . '/ap-db.php';

const AP_WEBPUSH_VAPID_PATH = '/etc/mkultra/vapid.json';
const AP_WEBPUSH_AUTOLOAD = '/srv/mkultra/services/webpush/vendor/autoload.php';

/**
 * @return array{publicKey:string,privateKey:string,subject:string}|null
 */
function ap_webpush_vapid_keys(): ?array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }
    if (!is_readable(AP_WEBPUSH_VAPID_PATH)) {
        return null;
    }
    $raw = @file_get_contents(AP_WEBPUSH_VAPID_PATH);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || empty($data['publicKey']) || empty($data['privateKey'])) {
        return null;
    }
    $cached = [
        'publicKey' => (string) $data['publicKey'],
        'privateKey' => (string) $data['privateKey'],
        'subject' => (string) ($data['subject'] ?? 'mailto:cmdr-nova@mkultra.monster'),
    ];
    return $cached;
}

/** Public VAPID key for instance/apps API (empty string if unavailable). */
function ap_webpush_vapid_public_key(): string
{
    $k = ap_webpush_vapid_keys();
    return $k['publicKey'] ?? '';
}

function ap_webpush_migrate(): void
{
    $db = ap_db();
    if (ap_db_driver($db) === 'pgsql') {
        // PostgreSQL schema is provisioned by the migration/import runbook.
        return;
    }
    $idColumn = 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $db->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
    id {$idColumn},
    token_id INTEGER NOT NULL UNIQUE,
    access_token TEXT NOT NULL,
    endpoint TEXT NOT NULL,
    p256dh TEXT NOT NULL,
    auth_key TEXT NOT NULL,
    alert_follow INTEGER NOT NULL DEFAULT 1,
    alert_favourite INTEGER NOT NULL DEFAULT 1,
    alert_reblog INTEGER NOT NULL DEFAULT 1,
    alert_mention INTEGER NOT NULL DEFAULT 1,
    alert_poll INTEGER NOT NULL DEFAULT 1,
    alert_status INTEGER NOT NULL DEFAULT 0,
    alert_update INTEGER NOT NULL DEFAULT 0,
    policy TEXT NOT NULL DEFAULT 'all',
    content_encoding TEXT NOT NULL DEFAULT 'aesgcm',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);\n");
}

/**
 * @param array<string,mixed> $tokenRow from ap_masto_require_token / oauth lookup
 * @return array<string,mixed> WebPushSubscription entity
 */
function ap_webpush_subscription_upsert(array $tokenRow, string $accessTokenPlain, array $input): array
{
    ap_webpush_migrate();
    $tokenId = (int) ($tokenRow['id'] ?? 0);
    if ($tokenId < 1) {
        throw new RuntimeException('missing token id');
    }
    $endpoint = trim((string) ($input['subscription']['endpoint']
        ?? $input['subscription[endpoint]']
        ?? ''));
    $p256dh = trim((string) ($input['subscription']['keys']['p256dh']
        ?? $input['subscription[keys][p256dh]']
        ?? ''));
    $auth = trim((string) ($input['subscription']['keys']['auth']
        ?? $input['subscription[keys][auth]']
        ?? ''));
    if ($endpoint === '' || !str_starts_with($endpoint, 'https://')) {
        throw new InvalidArgumentException('subscription[endpoint] required (https)');
    }
    if ($p256dh === '' || $auth === '') {
        throw new InvalidArgumentException('subscription keys required');
    }

    $alertsIn = $input['data']['alerts'] ?? [];
    if (!is_array($alertsIn)) {
        $alertsIn = [];
    }
    // Also accept flat data[alerts][follow] form fields
    foreach (['follow', 'favourite', 'reblog', 'mention', 'poll', 'status', 'update'] as $k) {
        $flat = $input['data[alerts][' . $k . ']'] ?? null;
        if ($flat !== null && !isset($alertsIn[$k])) {
            $alertsIn[$k] = $flat;
        }
    }
    $bool = static function ($v, bool $default): int {
        if ($v === null) {
            return $default ? 1 : 0;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        $s = strtolower(trim((string) $v));
        if (in_array($s, ['1', 'true', 'yes', 'on'], true)) {
            return 1;
        }
        if (in_array($s, ['0', 'false', 'no', 'off'], true)) {
            return 0;
        }
        return $default ? 1 : 0;
    };

    $now = ap_db_now();
    $policy = trim((string) ($input['policy'] ?? 'all')) ?: 'all';
    $encoding = !empty($input['subscription']['standard']) || !empty($input['subscription[standard]'])
        ? 'aes128gcm'
        : 'aesgcm';

    ap_db()->prepare(
        'INSERT INTO push_subscriptions
         (token_id, access_token, endpoint, p256dh, auth_key,
          alert_follow, alert_favourite, alert_reblog, alert_mention, alert_poll, alert_status, alert_update,
          policy, content_encoding, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(token_id) DO UPDATE SET
           access_token = excluded.access_token,
           endpoint = excluded.endpoint,
           p256dh = excluded.p256dh,
           auth_key = excluded.auth_key,
           alert_follow = excluded.alert_follow,
           alert_favourite = excluded.alert_favourite,
           alert_reblog = excluded.alert_reblog,
           alert_mention = excluded.alert_mention,
           alert_poll = excluded.alert_poll,
           alert_status = excluded.alert_status,
           alert_update = excluded.alert_update,
           policy = excluded.policy,
           content_encoding = excluded.content_encoding,
           updated_at = excluded.updated_at'
    )->execute([
        $tokenId,
        $accessTokenPlain,
        $endpoint,
        $p256dh,
        $auth,
        $bool($alertsIn['follow'] ?? null, true),
        $bool($alertsIn['favourite'] ?? null, true),
        $bool($alertsIn['reblog'] ?? null, true),
        $bool($alertsIn['mention'] ?? null, true),
        $bool($alertsIn['poll'] ?? null, true),
        $bool($alertsIn['status'] ?? null, false),
        $bool($alertsIn['update'] ?? null, false),
        mb_substr($policy, 0, 40),
        $encoding,
        $now,
        $now,
    ]);

    $row = ap_webpush_subscription_by_token_id($tokenId);
    if ($row === null) {
        throw new RuntimeException('subscription save failed');
    }
    return ap_webpush_subscription_entity($row);
}

/**
 * Update alerts only (PUT).
 *
 * @return array<string,mixed>|null
 */
function ap_webpush_subscription_update_alerts(int $tokenId, array $input): ?array
{
    ap_webpush_migrate();
    $row = ap_webpush_subscription_by_token_id($tokenId);
    if ($row === null) {
        return null;
    }
    $alertsIn = $input['data']['alerts'] ?? [];
    if (!is_array($alertsIn)) {
        $alertsIn = [];
    }
    foreach (['follow', 'favourite', 'reblog', 'mention', 'poll', 'status', 'update'] as $k) {
        $flat = $input['data[alerts][' . $k . ']'] ?? null;
        if ($flat !== null && !isset($alertsIn[$k])) {
            $alertsIn[$k] = $flat;
        }
    }
    $bool = static function ($v, int $current): int {
        if ($v === null) {
            return $current;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        $s = strtolower(trim((string) $v));
        if (in_array($s, ['1', 'true', 'yes', 'on'], true)) {
            return 1;
        }
        if (in_array($s, ['0', 'false', 'no', 'off'], true)) {
            return 0;
        }
        return $current;
    };
    ap_db()->prepare(
        'UPDATE push_subscriptions SET
           alert_follow = ?, alert_favourite = ?, alert_reblog = ?, alert_mention = ?,
           alert_poll = ?, alert_status = ?, alert_update = ?, updated_at = ?
         WHERE token_id = ?'
    )->execute([
        $bool($alertsIn['follow'] ?? null, (int) $row['alert_follow']),
        $bool($alertsIn['favourite'] ?? null, (int) $row['alert_favourite']),
        $bool($alertsIn['reblog'] ?? null, (int) $row['alert_reblog']),
        $bool($alertsIn['mention'] ?? null, (int) $row['alert_mention']),
        $bool($alertsIn['poll'] ?? null, (int) $row['alert_poll']),
        $bool($alertsIn['status'] ?? null, (int) $row['alert_status']),
        $bool($alertsIn['update'] ?? null, (int) $row['alert_update']),
        ap_db_now(),
        $tokenId,
    ]);
    $row = ap_webpush_subscription_by_token_id($tokenId);
    return $row ? ap_webpush_subscription_entity($row) : null;
}

function ap_webpush_subscription_by_token_id(int $tokenId): ?array
{
    ap_webpush_migrate();
    $st = ap_db()->prepare('SELECT * FROM push_subscriptions WHERE token_id = ?');
    $st->execute([$tokenId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

function ap_webpush_subscription_delete(int $tokenId): bool
{
    ap_webpush_migrate();
    $st = ap_db()->prepare('DELETE FROM push_subscriptions WHERE token_id = ?');
    $st->execute([$tokenId]);
    return $st->rowCount() > 0;
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function ap_webpush_subscription_entity(array $row): array
{
    // Ice Cubes decodes id as Int (not String) — must be a JSON number.
    return [
        'id' => (int) ($row['id'] ?? 0),
        'endpoint' => (string) ($row['endpoint'] ?? ''),
        'server_key' => ap_webpush_vapid_public_key(),
        'alerts' => [
            'follow' => !empty($row['alert_follow']),
            'favourite' => !empty($row['alert_favourite']),
            'reblog' => !empty($row['alert_reblog']),
            'mention' => !empty($row['alert_mention']),
            'poll' => !empty($row['alert_poll']),
            'status' => !empty($row['alert_status']),
            // Ice Cubes PushSubscription.Alerts has no "update" field; omit it.
        ],
        'policy' => (string) ($row['policy'] ?? 'all'),
    ];
}

/**
 * Map our notification type to subscription alert column.
 * Quotes use the mention alert toggle (Ice Cubes has no separate quote switch).
 */
function ap_webpush_alert_enabled(array $sub, string $type): bool
{
    return match ($type) {
        'follow' => !empty($sub['alert_follow']),
        'favourite' => !empty($sub['alert_favourite']),
        'reblog' => !empty($sub['alert_reblog']),
        'mention', 'quote', 'bite' => !empty($sub['alert_mention']),
        // DMs are high-signal — always push when a subscription exists.
        'dm' => true,
        'poll' => !empty($sub['alert_poll']),
        'status' => !empty($sub['alert_status']),
        'update' => !empty($sub['alert_update']),
        default => false,
    };
}

function ap_webpush_active_subscriptions(int $ownerUserId, string $type, ?ApInboxPush $job): array
{
    // Only this account's OAuth tokens. Legacy NULL user_id rows = cmdr_nova.
    $browserOnly = $job?->browserOnly() ?? false;
    $legacy = $type !== 'dm' && $ownerUserId === (function_exists('ap_db_cmdr_nova_user_id') ? (int) ap_db_cmdr_nova_user_id() : 1);
    $st = ap_db()->prepare(
        'SELECT s.* FROM push_subscriptions s
         INNER JOIN oauth_tokens t ON t.id = s.token_id
         WHERE t.revoked_at IS NULL AND (t.user_id = ?' . ($legacy ? ' OR t.user_id IS NULL' : '') . ')'
         . ($browserOnly ? ' AND t.client_id = ?' : '')
    );
    $st->execute($browserOnly ? [$ownerUserId,AP_WEBPUSH_VAAK_WEB_CLIENT_ID] : [$ownerUserId]);
    $subs = $st->fetchAll() ?: [];
    if (!$job) return $subs;
    return array_filter($subs, static fn ($sub) => $job->eligible($sub) && ap_webpush_alert_enabled($sub, $type));
}

/**
 * Best-effort push to active subscriptions for ONE recipient account.
 * Never broadcast to every Ice Cubes login on the instance (ghost badges).
 *
 * @param array{type:string,notification_id:string|int,title:string,body?:string,icon?:string,owner_user_id?:int} $event
 */
function ap_webpush_dispatch(array $event, ?ApInboxPush $job = null): bool
{
    try {
        ap_webpush_migrate();
        $type = (string) ($event['type'] ?? '');
        if ($type === '') {
            return true;
        }
        $ownerUserId = (int) ($event['owner_user_id'] ?? 0);
        if ($ownerUserId < 1) {
            // Fail closed — missing owner used to fan out to every token on the server.
            error_log('[ap-webpush] dispatch skipped: missing owner_user_id type=' . $type);
            return true;
        }
        $vapid = ap_webpush_vapid_keys();
        if ($vapid === null || !is_readable(AP_WEBPUSH_AUTOLOAD)) {
            return false;
        }
        require_once AP_WEBPUSH_AUTOLOAD;
        $subs = ap_webpush_active_subscriptions($ownerUserId, $type, $job);
        if (!$subs) return true;

        $auth = [
            'VAPID' => [
                'subject' => $vapid['subject'],
                'publicKey' => $vapid['publicKey'],
                'privateKey' => $vapid['privateKey'],
            ],
        ];
        $webPush = new \Minishlink\WebPush\WebPush($auth);
        $webPush->setReuseVAPIDHeaders(true);
        $webPush->setAutomaticPadding(true);

        return ap_webpush_send_subscriptions($webPush, $event, $subs, $job);
    } catch (Throwable $e) {
        error_log('[ap-webpush] dispatch: ' . get_class($e));
        return false;
    }
}

/** Dispatch only after the owner, active tokens and moderation checks above. */
function ap_webpush_send_subscriptions(object $webPush, array $event, array $subs, ?ApInboxPush $job = null): bool
{
    $type = (string) $event['type'];
    $ownerUserId = (int) $event['owner_user_id'];
    $notifId = $event['notification_id'];
    if ($type === 'dm') {
        // Keep private data out of device previews even for legacy callers.
        $event['title'] = 'New private message';
        $event['body'] = $event['icon'] = '';
    }
    // Ice Cubes decodes notification_id as Int — send numeric JSON
    $notifIdNum = is_numeric($notifId) ? (int) $notifId : (int) sprintf('%u', crc32((string) $notifId));

    // One receipt per owner, notification and endpoint, even with multiple tokens.
    // Outside the spool there is no receipt lookup or additional database work.
    $effects = $job ?? $GLOBALS['ap_inbox_effects'] ?? null;
    $complete = true;
    $sent = $effects?->receipts() ?? [];
    $queued = [];
    $tokens = [];
    foreach ($subs as $sub) {
        if (!is_array($sub) || !ap_webpush_alert_enabled($sub, $type)) {
            continue;
        }
        if ($effects) {
            $endpoint = (string) $sub['endpoint'];
            $key = ApInboxEffects::key('push', $ownerUserId, $type, (string) $notifId, $endpoint);
            if (isset($sent[$key]) || isset($queued[$endpoint])) continue;
        }
        $payload = json_encode($job?->browserOnly() ? [
            'title'=>'New private message', 'notification_type'=>'dm', 'notification_id'=>$notifId,
        ] : [
            'access_token' => (string) $sub['access_token'],
            'preferred_locale' => 'en',
            'notification_id' => $notifIdNum,
            'notification_type' => ($type === 'quote' || $type === 'dm') ? 'mention' : $type,
            'icon' => (string) ($event['icon'] ?? 'https://mkultra.monster/img/avatar/default.jpg'),
            'title' => (string) ($event['title'] ?? 'Nova'),
            'body' => ap_webpush_body_for_subscription($sub, $type, (string) ($event['body'] ?? '')),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            continue;
        }
        $encoding = (string) ($sub['content_encoding'] ?? 'aesgcm');
        if ($encoding !== 'aes128gcm') {
            $encoding = 'aesgcm';
        }
        try {
            $subscription = \Minishlink\WebPush\Subscription::create([
                'endpoint' => (string) $sub['endpoint'],
                'publicKey' => (string) $sub['p256dh'],
                'authToken' => (string) $sub['auth_key'],
                'contentEncoding' => $encoding,
            ]);
            $webPush->queueNotification($subscription, $payload);
            if ($effects) $queued[$endpoint] = $key;
            $tokens[(string) $sub['endpoint']] = (int) ($sub['token_id'] ?? 0);
        } catch (Throwable $e) {
            $complete = false;
            error_log('[ap-webpush] queue: ' . get_class($e));
        }
    }

    foreach ($webPush->flush() as $report) {
        /** @var \Minishlink\WebPush\MessageSentReport $report */
        $endpoint = $report->getEndpoint();
        $key = $queued[$endpoint] ?? null;
        unset($queued[$endpoint]);
        if ($effects && $report->isSuccess()) {
            if ($key !== null) $effects->record([$key => true]);
        } elseif (!$report->isSuccess()) {
            $code = $report->getResponse() ? $report->getResponse()->getStatusCode() : 0;
            // Gone / Not Found → drop subscription
            if (in_array($code, [404, 410], true)) {
                if ($job && $key !== null) $job->record([$key => true]);
                try {
                    ap_db()->prepare('DELETE FROM push_subscriptions WHERE endpoint = ? AND token_id = ?')
                        ->execute([$endpoint, $tokens[$endpoint] ?? 0]);
                } catch (Throwable $e) {
                    // ignore
                }
            }
            if (!in_array($code, [404, 410], true)) $complete = false;
            error_log('[ap-webpush] send fail ' . $code);
        }
    }
    return $complete && !$queued;
}

/**
 * Ice Cubes fetches the notification for each push and, for every type but
 * mention, writes its own label in front of our body. Its English labels end
 * in ": " ("🚀 Boosted: ") except the quote one ("🔊 quoted"), so a quote push
 * read "🔊 quotedpost text". Only Ice Cubes subscriptions (its relay endpoint)
 * get the separator; other clients show our body as it is.
 */
function ap_webpush_body_for_subscription(array $sub, string $type, string $body): string
{
    if ($type !== 'quote' || $body === '') {
        return $body;
    }
    $host = strtolower((string) parse_url((string) ($sub['endpoint'] ?? ''), PHP_URL_HOST));
    return $host === 'icecubesrelay.fly.dev' ? ': ' . $body : $body;
}

/**
 * Post HTML or stored plain text → one line of plain text for a push body.
 * Entities are decoded once (stored rows and Create content both carry
 * htmlspecialchars output such as "&#039;" and "&amp;").
 */
function ap_webpush_plain_body(string $body): string
{
    $text = preg_replace('#<br\s*/?>|</(?:p|div|blockquote|li|h[1-6])>#i', ' ', $body) ?? $body;
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * Fire push after a notifiable mention/follow is stored.
 * Safe to call from inbox; never throws to caller.
 *
 * @param int|null $ownerUserId Recipient ap_users.id — required for multi-user isolation.
 */
function ap_webpush_notify_event(
    string $type,
    string $actorId,
    ?string $notifId = null,
    ?string $body = null,
    ?int $ownerUserId = null,
    ?ApInboxPush $job = null
): bool {
    try {
        if ($ownerUserId === null || $ownerUserId < 1) {
            // Prefer explicit request/token actor → their ap_users row
            $reqKey = '';
            if (function_exists('ap_request_actor_get')) {
                $req = ap_request_actor_get();
                $reqKey = is_array($req) ? (string) ($req['key'] ?? '') : '';
            }
            if ($reqKey === '') {
                $reqKey = strtolower(trim((string) ($GLOBALS['vaak_actor_key'] ?? '')));
            }
            if ($reqKey !== '' && function_exists('ap_local_user_by_username')) {
                $u = ap_local_user_by_username($reqKey);
                if (is_array($u)) {
                    $ownerUserId = (int) ($u['id'] ?? 0);
                }
            }
            if ($ownerUserId === null || $ownerUserId < 1) {
                $ownerUserId = function_exists('ap_db_default_owner_user_id')
                    ? ap_db_default_owner_user_id()
                    : 0;
            }
        }
        if ($ownerUserId < 1) {
            error_log('[ap-webpush] notify_event skipped: no owner type=' . $type);
            return true;
        }
        // Private delivery was authorized against the live DM by ApInboxPush.
        // Never resolve a profile, expose the sender or put a preview on a lock screen.
        if ($type === 'dm' && $job) {
            if (!$notifId) return true;
            return ap_webpush_dispatch([
                'type'=>'dm', 'notification_id'=>$notifId, 'title'=>'New private message',
                'body'=>'', 'icon'=>'', 'owner_user_id'=>$ownerUserId,
            ], $job);
        }
        // Muted or blocked notifiers (personal or server-wide) never buzz the phone.
        if ($actorId !== '' && function_exists('ap_search_actor_hidden')
            && ap_search_actor_hidden($actorId, $ownerUserId)) {
            return true;
        }

        // Soft-load helpers used for titles/avatars (inbox may not have pulled them in yet)
        if (!function_exists('ap_masto_remote_account')) {
            $ent = __DIR__ . '/ap-masto-entities.php';
            if (is_file($ent)) {
                require_once __DIR__ . '/ap-r2.php';
                require_once $ent;
            }
        }
        // A first-time sender (Rust-routed follows/likes/boosts never store
        // the actor document) would title the push with its server name, and
        // Ice Cubes caches the notification it fetches for this push.
        if ($actorId !== '' && function_exists('ap_remote_actor_resolve_now')) {
            try {
                ap_remote_actor_resolve_now($actorId);
            } catch (Throwable $e) {
                error_log('[ap-webpush] sender resolve: ' . $e->getMessage());
            }
        }
        $icon = 'https://mkultra.monster/img/avatar/default.jpg';
        $acct = $actorId;
        if ($actorId !== '' && function_exists('ap_masto_remote_account')) {
            try {
                $acc = ap_masto_remote_account($actorId);
                $acct = (string) ($acc['acct'] ?? $acc['display_name'] ?? $actorId);
                if (!empty($acc['avatar'])) {
                    $icon = (string) $acc['avatar'];
                }
            } catch (Throwable $e) {
                // ignore
            }
        } elseif ($actorId !== '' && function_exists('ap_remote_media_account_urls')) {
            try {
                $urls = ap_remote_media_account_urls($actorId);
                if (!empty($urls['avatar'])) {
                    $icon = (string) $urls['avatar'];
                }
            } catch (Throwable $e) {
                // ignore
            }
        }
        $title = $acct . ' · ' . match ($type) {
            'follow' => 'followed you',
            'favourite' => 'favourited your post',
            'reblog' => 'boosted your post',
            'mention' => 'mentioned you',
            'quote' => 'quoted you',
            'poll' => 'poll ended',
            'update' => 'edited a post',
            'status' => 'posted',
            'bite' => 'bit you',
            'dm' => 'sent you a DM',
            default => $type,
        };
        // Push bodies are plain text: phones show "&#039;" literally, so
        // decode entities after dropping tags, and keep line breaks as spaces.
        $bodyText = $body !== null ? ap_webpush_plain_body($body) : '';
        if (function_exists('mb_substr') && mb_strlen($bodyText) > 140) {
            $bodyText = mb_substr($bodyText, 0, 137) . '…';
        } elseif (strlen($bodyText) > 140) {
            $bodyText = substr($bodyText, 0, 137) . '…';
        }
        // Ice Cubes fetches GET /api/v1/notifications/{notification_id} for
        // every push and paints sender + type from that answer. A made-up id
        // (it used to be time()) parsed as some old like/boost row, so a DM
        // showed up as "<someone> boosted". No real id → one that 404s.
        if ($notifId === null || $notifId === '') {
            $notifId = function_exists('ap_masto_notification_id_unresolvable')
                ? ap_masto_notification_id_unresolvable()
                : '';
        }
        if ($notifId === '') {
            return true;
        }
        return ap_webpush_dispatch([
            'type' => $type,
            'notification_id' => $notifId,
            'title' => $title,
            'body' => $bodyText,
            'icon' => $icon,
            'owner_user_id' => $ownerUserId,
        ], $job);
    } catch (Throwable $e) {
        error_log('[ap-webpush] notify_event: ' . get_class($e));
        return false;
    }
}

/** Stable OAuth client_id for VAAK browser push (not Ice Cubes). */
const AP_WEBPUSH_VAAK_WEB_CLIENT_ID = 'vaak-web-push';

/**
 * Ensure the VAAK Web OAuth app exists (for session-native PushManager subs).
 *
 * @return array<string,mixed>|null oauth_apps row
 */
function ap_webpush_ensure_vaak_web_app(): ?array
{
    $existing = function_exists('ap_oauth_app_by_client_id')
        ? ap_oauth_app_by_client_id(AP_WEBPUSH_VAAK_WEB_CLIENT_ID)
        : null;
    if (is_array($existing)) {
        return $existing;
    }
    try {
        $secret = bin2hex(random_bytes(32));
        $hash = password_hash($secret, PASSWORD_DEFAULT);
        ap_db()->prepare(
            'INSERT INTO oauth_apps (client_name, client_id, client_secret_hash, redirect_uris, scopes, website, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'VAAK Web',
            AP_WEBPUSH_VAAK_WEB_CLIENT_ID,
            $hash,
            'https://mkultra.monster/vaak/',
            'read push',
            'https://mkultra.monster/vaak/',
            ap_db_now(),
        ]);
    } catch (Throwable $e) {
        error_log('[ap-webpush] ensure vaak web app: ' . $e->getMessage());
    }
    return function_exists('ap_oauth_app_by_client_id')
        ? ap_oauth_app_by_client_id(AP_WEBPUSH_VAAK_WEB_CLIENT_ID)
        : null;
}

/**
 * This browser's saved subscription (VAAK Web token, matched by endpoint).
 * Ice Cubes and other app subscriptions never count here.
 *
 * @return array<string,mixed>|null push_subscriptions row
 */
function ap_webpush_browser_subscription(int $userId, string $endpoint): ?array
{
    $endpoint = trim($endpoint);
    if ($userId < 1 || $endpoint === '') {
        return null;
    }
    try {
        ap_webpush_migrate();
        $st = ap_db()->prepare(
            'SELECT s.* FROM push_subscriptions s
             INNER JOIN oauth_tokens t ON t.id = s.token_id
             WHERE t.user_id = ? AND t.client_id = ? AND t.revoked_at IS NULL
               AND s.endpoint = ?
             ORDER BY s.id DESC LIMIT 1'
        );
        $st->execute([$userId, AP_WEBPUSH_VAAK_WEB_CLIENT_ID, $endpoint]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        error_log('[ap-webpush] browser subscription lookup: ' . $e->getMessage());
        return null;
    }
}

/**
 * Browsers never refresh their OAuth token, so the daily purge used to
 * delete it after 180 days and the subscription went silent. Each visit
 * from a subscribed browser pushes the expiry out again.
 */
function ap_webpush_browser_touch(int $tokenId): void
{
    if ($tokenId < 1) {
        return;
    }
    try {
        $now = time();
        ap_db()->prepare(
            'UPDATE oauth_tokens SET expires_at = ?, refresh_expires_at = ?
             WHERE id = ? AND client_id = ? AND revoked_at IS NULL'
        )->execute([
            gmdate('c', $now + ap_oauth_token_ttl_seconds()),
            gmdate('c', $now + ap_oauth_refresh_ttl_seconds()),
            $tokenId,
            AP_WEBPUSH_VAAK_WEB_CLIENT_ID,
        ]);
    } catch (Throwable $e) {
        error_log('[ap-webpush] browser touch: ' . $e->getMessage());
    }
}

/**
 * Mint or reuse the VAAK Web oauth token for ONE browser (by endpoint).
 * Each browser/device gets its own token, because push_subscriptions has one
 * row per token: a shared token meant enabling on the phone replaced the
 * desktop subscription.
 *
 * @return array{ok:bool,error?:string,token_row?:array,access_token?:string}
 */
function ap_webpush_vaak_web_token_for_user(int $userId, string $endpoint = ''): array
{
    if ($userId < 1) {
        return ['ok' => false, 'error' => 'Not signed in.'];
    }
    ap_webpush_migrate();
    $app = ap_webpush_ensure_vaak_web_app();
    if (!is_array($app)) {
        return ['ok' => false, 'error' => 'Could not provision VAAK Web push app.'];
    }
    $clientId = AP_WEBPUSH_VAAK_WEB_CLIENT_ID;
    $existing = ap_webpush_browser_subscription($userId, $endpoint);
    if (is_array($existing)) {
        $plain = trim((string) ($existing['access_token'] ?? ''));
        $st = ap_db()->prepare('SELECT * FROM oauth_tokens WHERE id = ? LIMIT 1');
        $st->execute([(int) $existing['token_id']]);
        $row = $st->fetch();
        if ($plain !== '' && is_array($row)) {
            return ['ok' => true, 'token_row' => $row, 'access_token' => $plain];
        }
    }
    try {
        // Leftover tokens with no subscription (a subscribe that failed half
        // way). Ten minutes of grace so two devices enabling at once never
        // revoke each other's fresh token.
        ap_db()->prepare(
            'UPDATE oauth_tokens SET revoked_at = ?
             WHERE user_id = ? AND client_id = ? AND revoked_at IS NULL AND created_at < ?
               AND NOT EXISTS (SELECT 1 FROM push_subscriptions s WHERE s.token_id = oauth_tokens.id)'
        )->execute([ap_db_now(), $userId, $clientId, gmdate('c', time() - 600)]);
    } catch (Throwable $e) {
        error_log('[ap-webpush] vaak web orphan revoke: ' . $e->getMessage());
    }
    if (!function_exists('ap_oauth_token_create')) {
        return ['ok' => false, 'error' => 'OAuth unavailable.'];
    }
    $created = ap_oauth_token_create($clientId, 'read push', $userId);
    $plain = (string) ($created['access_token'] ?? '');
    if ($plain === '') {
        return ['ok' => false, 'error' => 'Could not mint push token.'];
    }
    $hash = hash('sha256', $plain);
    $st2 = ap_db()->prepare('SELECT * FROM oauth_tokens WHERE access_token_hash = ? LIMIT 1');
    $st2->execute([$hash]);
    $tokenRow = $st2->fetch();
    if (!is_array($tokenRow)) {
        return ['ok' => false, 'error' => 'Token created but not found.'];
    }
    return ['ok' => true, 'token_row' => $tokenRow, 'access_token' => $plain];
}

/**
 * Save this browser's PushManager subscription for $userId.
 * A browser belongs to one account: the same endpoint saved earlier under
 * another VAAK login is dropped, so its alerts stop landing here.
 *
 * @param array<string,mixed> $subscription PushSubscription.toJSON()
 * @return array<string,mixed> WebPushSubscription entity
 */
function ap_webpush_browser_subscribe(int $userId, array $subscription, string $contentEncoding = 'aes128gcm'): array
{
    $endpoint = trim((string) ($subscription['endpoint'] ?? ''));
    if ($endpoint === '') {
        throw new InvalidArgumentException('subscription endpoint required');
    }
    $tokPack = ap_webpush_vaak_web_token_for_user($userId, $endpoint);
    if (empty($tokPack['ok'])) {
        throw new RuntimeException((string) ($tokPack['error'] ?? 'Could not mint push token.'));
    }
    $tokenId = (int) $tokPack['token_row']['id'];
    $st = ap_db()->prepare(
        'SELECT s.token_id FROM push_subscriptions s
         INNER JOIN oauth_tokens t ON t.id = s.token_id
         WHERE s.endpoint = ? AND t.client_id = ? AND s.token_id <> ?'
    );
    $st->execute([$endpoint, AP_WEBPUSH_VAAK_WEB_CLIENT_ID, $tokenId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $staleTokenId) {
        ap_webpush_subscription_delete((int) $staleTokenId);
        ap_db()->prepare('UPDATE oauth_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
            ->execute([ap_db_now(), (int) $staleTokenId]);
    }
    // RFC 8291 aes128gcm is what every current browser speaks, and the only
    // one Apple's push service (iPhone Home Screen app, macOS Safari) takes.
    $subscription['standard'] = $contentEncoding !== 'aesgcm';
    $entity = ap_webpush_subscription_upsert(
        $tokPack['token_row'],
        (string) $tokPack['access_token'],
        ['subscription' => $subscription]
    );
    ap_webpush_browser_touch($tokenId);
    return $entity;
}

/** Forget this browser's subscription (and revoke its token). */
function ap_webpush_browser_unsubscribe(int $userId, string $endpoint): bool
{
    $row = ap_webpush_browser_subscription($userId, $endpoint);
    if (!is_array($row)) {
        return false;
    }
    $tokenId = (int) $row['token_id'];
    ap_webpush_subscription_delete($tokenId);
    ap_db()->prepare('UPDATE oauth_tokens SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
        ->execute([ap_db_now(), $tokenId]);
    return true;
}
