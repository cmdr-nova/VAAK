<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-bsky-warm-plan.php';

// Claude: only the minute poller needs these adapters. Keep polling, token
// work and remote seen updates out of the notification and timeline readers.
/**
 * File watermark fallback when bsky_sessions lacks notif_* columns.
 *
 * @return array{cursor:?string,seen_at:?string,polled_at:?string}
 */
function ap_bsky_notif_file_watermark(int $ownerUserId, string $did, ?array $set = null): array
{
    $dir = '/var/lib/mkultra/ap';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $path = $dir . '/bsky-notif-' . $ownerUserId . '-' . hash('sha256', $did) . '.json';
    if (is_array($set)) {
        $payload = [
            'cursor' => isset($set['cursor']) && is_string($set['cursor']) ? $set['cursor'] : null,
            'seen_at' => isset($set['seen_at']) && is_string($set['seen_at']) ? $set['seen_at'] : null,
            'polled_at' => isset($set['polled_at']) && is_string($set['polled_at']) ? $set['polled_at'] : gmdate('c'),
        ];
        if (@file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Notification checkpoint unavailable');
        }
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

// A late response cannot move the replacement account's cursor. A failed
// database write must not silently switch to a separate file checkpoint.
function ap_bsky_notif_checkpoint(int $owner, string $did, bool $columns, ?string $cursor, string $seen): bool
{
    if (!$columns) {
        if (ap_bsky_warm_identity(ap_db(), $owner) !== $did) return false;
        ap_bsky_notif_file_watermark($owner, $did, ['cursor'=>$cursor,'seen_at'=>$seen,'polled_at'=>$seen]);
        return true;
    }
    $st = ap_db()->prepare('UPDATE bsky_sessions
        SET notif_cursor=?, notif_seen_at=?, notif_polled_at=?, updated_at=?
        WHERE owner_user_id=? AND did=? AND EXISTS
        (SELECT 1 FROM ap_users WHERE id=bsky_sessions.owner_user_id AND disabled_at IS NULL)');
    $st->execute([$cursor,$seen,$seen,$seen,$owner,$did]);
    return $st->rowCount() === 1;
}

/**
 * @param list<string>|null $reasons
 * @return array{ok:bool,error?:string,notifications?:list<array>,cursor?:?string,seenAt?:?string}
 */
function ap_bsky_list_notifications(
    int $ownerUserId,
    string $did,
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
    if (($row['did'] ?? null) !== $did) return ['ok'=>false,'error'=>'link changed'];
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
            if (ap_bsky_warm_identity(ap_db(), $ownerUserId) !== $did) return ['ok'=>false,'error'=>'link changed'];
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
function ap_bsky_update_seen(int $ownerUserId, string $did, ?string $seenAt = null): array
{
    $tok = ap_bsky_access_token($ownerUserId, false);
    if (empty($tok['ok'])) {
        $tok = ap_bsky_access_token($ownerUserId, true);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string) ($tok['error'] ?? 'Not connected')];
        }
    }
    $row = ap_bsky_session_row($ownerUserId);
    if (($row['did'] ?? null) !== $did) return ['ok'=>false,'error'=>'link changed'];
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
            if (ap_bsky_warm_identity(ap_db(), $ownerUserId) !== $did) return ['ok'=>false,'error'=>'link changed'];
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
    $row = ap_bsky_session_row($ownerUserId);
    $did = ap_bsky_warm_identity(ap_db(), $ownerUserId);
    if ($did === null || ($row['did'] ?? null) !== $did) {
        return ['ok' => false, 'error' => 'not connected'];
    }

    $columns = array_key_exists('notif_polled_at', $row) && array_key_exists('notif_seen_at', $row)
        && array_key_exists('notif_cursor', $row);
    $wm = $columns
        ? ['cursor'=>$row['notif_cursor'] ?? null,'polled_at'=>$row['notif_polled_at']]
        : ap_bsky_notif_file_watermark($ownerUserId, $did);
    unset($row);
    $isBackfill = ($wm['polled_at'] === null || $wm['polled_at'] === '');

    $listed = ap_bsky_list_notifications(
        $ownerUserId, $did,
        $limit,
        null, // always take newest page; dedupe handles repeats
        AP_BSKY_NOTIF_REASONS
    );
    if (empty($listed['ok'])) {
        return ['ok' => false, 'error' => (string) ($listed['error'] ?? 'list failed')];
    }
    if (ap_bsky_warm_identity(ap_db(), $ownerUserId) !== $did) return ['ok'=>false,'error'=>'link changed'];
    $notifs = is_array($listed['notifications'] ?? null) ? $listed['notifications'] : [];

    $ing = ap_bsky_ingest_notifications($ownerUserId, $notifs, !$isBackfill);
    $threadIng = ['inserted' => 0, 'skipped' => 0, 'scanned' => 0];
    if (!$isBackfill && ap_bsky_warm_identity(ap_db(), $ownerUserId) === $did) {
        try {
            $threadIng = ap_bsky_ingest_mention_thread_replies($ownerUserId, true);
        } catch (Throwable $e) {
            error_log('[ap-bsky] mention thread replies: ' . get_class($e));
        }
    }
    $seenAt = gmdate('c');
    $cursor = is_string($listed['cursor'] ?? null) ? $listed['cursor'] : ($wm['cursor'] ?? null);
    if (!ap_bsky_notif_checkpoint($ownerUserId, $did, $columns, $cursor, $seenAt)) {
        return ['ok'=>false,'error'=>'link changed'];
    }
    ap_bsky_update_seen($ownerUserId, $did, $seenAt);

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

// Run notification ingestion before any potentially slow block-list refresh.
// Each phase gets its own read-only pages. Failures stay local to one account.
function ap_bsky_notif_run(PDO $db, int $userId, int $limit): void
{
    $through = $userId ?: ap_bsky_owner_ceiling($db);
    $targets = static fn () => $userId ? [$userId] : ap_bsky_active_owners($db, $through);
    $users = $inserted = $pushed = 0;
    $ok = true;
    foreach ($targets() as $uid) {
        $users++;
        ap_bsky_budget_begin(AP_BSKY_NOTIF_POLL_BUDGET);
        try {
            $res = ap_bsky_poll_notifications($uid, $limit);
        } catch (Throwable $e) {
            $res = ['ok'=>false,'error'=>get_class($e)];
        } finally {
            ap_bsky_budget_clear();
        }
        $inserted += (int)($res['inserted'] ?? 0);
        $pushed += (int)($res['pushed'] ?? 0);
        if ($userId) {
            fwrite(STDOUT, sprintf(
                "[%s] bsky_notif_poll user=%d ok=%d fetched=%d inserted=%d skipped=%d pushed=%d backfill=%d err=%s\n",
                gmdate('c'), $uid, !empty($res['ok']) ? 1 : 0, (int)($res['fetched'] ?? 0),
                $inserted, (int)($res['skipped'] ?? 0), $pushed, !empty($res['backfill']) ? 1 : 0,
                empty($res['ok']) ? 'poll failed' : ''
            ));
        }
        if (empty($res['ok']) || !empty($res['errors'])) {
            $ok = false;
            // Never log the provider response, cursor, credential or notification.
            fwrite(STDOUT, sprintf("[%s] bsky_notif_poll err user %d: %s\n",
                gmdate('c'), $uid, empty($res['ok']) ? 'poll failed' : 'partial ingest'));
        }
    }
    if (!$userId) {
        fwrite(STDOUT, sprintf("[%s] bsky_notif_poll users=%d inserted=%d pushed=%d ok=%d\n",
            gmdate('c'), $users, $inserted, $pushed, (int)$ok));
    }
    foreach ($targets() as $uid) {
        ap_bsky_budget_begin(AP_BSKY_NOTIF_POLL_BUDGET);
        try {
            if (ap_bsky_warm_identity($db, $uid) === null) continue;
            $hide = ap_bsky_refresh_hide_set($uid, false);
            fwrite(STDOUT, sprintf(
                "[%s] bsky_hide_refresh user=%d ok=%d blocks=%d mutes=%d list=%d cached=%d\n",
                gmdate('c'), $uid, !empty($hide['ok']) ? 1 : 0, (int)($hide['blocks'] ?? 0),
                (int)($hide['mutes'] ?? 0), (int)($hide['list_members'] ?? 0), !empty($hide['cached']) ? 1 : 0
            ));
        } catch (Throwable $e) {
            fwrite(STDERR, sprintf("[%s] bsky_hide_refresh user=%d error %s\n", gmdate('c'), $uid, get_class($e)));
        } finally {
            ap_bsky_budget_clear();
        }
    }
}
