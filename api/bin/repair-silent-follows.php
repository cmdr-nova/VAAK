#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Opt-in repair: send Follow again to fediverse accounts whose posts never
 * reach VAAK.
 *
 * Many following rows predate follow_state ("unknown"), came from imports or
 * survived a server move, and the remote server never counted them as a
 * follow, so it never delivers. Those accounts stay silent on Home while
 * they keep posting. A repeat Follow is harmless where the follow already
 * exists (Mastodon and friends answer it with another Accept and send no new
 * notification) and starts delivery where it didn't. The row becomes
 * "pending" until the Accept arrives; pending follows that stay unanswered
 * are picked up by the quiet-follow outbox fallback (ap-follow-fallback.php).
 *
 * Picks follows with no stored post for --quiet-days (default 30), skips
 * rejected follows, local accounts and Bluesky, and skips any follow resent
 * in the last --retry-days (default 14). Dry run by default.
 *
 *   php api/bin/repair-silent-follows.php                 (every local account, dry run)
 *   php api/bin/repair-silent-follows.php --owner=1 --apply --limit=60
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$apply = false;
$owner = 0;
$limit = 40;
$quietDays = 30;
$retryDays = 14;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif (preg_match('/^--owner=(\d+)$/', $arg, $m)) {
        $owner = (int) $m[1];
    } elseif (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, min(500, (int) $m[1]));
    } elseif (preg_match('/^--quiet-days=(\d+)$/', $arg, $m)) {
        $quietDays = max(3, min(365, (int) $m[1]));
    } elseif (preg_match('/^--retry-days=(\d+)$/', $arg, $m)) {
        $retryDays = max(1, min(365, (int) $m[1]));
    } else {
        fwrite(STDERR, "Usage: repair-silent-follows.php [--owner=N] [--limit=N] [--quiet-days=N] [--retry-days=N] [--apply]\n");
        exit(1);
    }
}

if (getenv('AP_DB_DSN') === false || getenv('AP_DB_DSN') === '') {
    putenv('AP_DB_DSN=pgsql:dbname=novalandia');
    $_ENV['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
    $_SERVER['AP_DB_DSN'] = 'pgsql:dbname=novalandia';
}
if (!defined('AP_INBOX_LIB_ONLY')) {
    define('AP_INBOX_LIB_ONLY', true);
}
require_once dirname(__DIR__) . '/ap-db.php';
require_once dirname(__DIR__) . '/ap-inbox.php';

$db = ap_db();
$sql = "SELECT id, actor_key, rtrim(actor_id, '/') AS actor_id FROM ap_users
        WHERE disabled_at IS NULL AND actor_key IS NOT NULL AND actor_key <> ''"
    . ($owner > 0 ? ' AND id = ?' : '') . ' ORDER BY id';
$st = $db->prepare($sql);
$st->execute($owner > 0 ? [$owner] : []);
$users = $st->fetchAll(PDO::FETCH_ASSOC);

$now = time();
$sent = 0;
$failed = 0;
$budget = $limit;
foreach ($users as $user) {
    $me = (string) $user['actor_id'];
    if (!str_starts_with($me, 'https://mkultra.monster/users/')) {
        continue;
    }
    $rows = $db->prepare(
        "SELECT rtrim(f.actor_id, '/') AS actor_id, COALESCE(f.follow_state, 'unknown') AS follow_state,
                COALESCE(f.state_at, '') AS state_at, COALESCE(f.follow_activity_id, '') AS follow_activity_id,
                (SELECT max(e.created_at) FROM events e
                  WHERE e.actor_id IN (rtrim(f.actor_id, '/'), rtrim(f.actor_id, '/') || '/')
                    AND e.type IN ('Create', 'Announce')) AS last_post
         FROM following f
         WHERE f.owner_actor_id IN (?, ?) AND f.actor_id LIKE 'https://%'"
    );
    $rows->execute([$me, $me . '/']);
    $cands = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['state_at'] = $r['state_at'] !== '' ? (int) (strtotime((string) $r['state_at']) ?: 0) : 0;
        $r['last_post'] = !empty($r['last_post']) ? (int) (strtotime((string) $r['last_post']) ?: 0) : 0;
        $cands[] = $r;
    }
    $picked = ap_follow_repair_pick($cands, $now, $quietDays * 86400, $retryDays * 86400, $budget);
    printf("%s: %d follows, %d silent for %d+ days%s\n", $user['actor_key'], count($cands),
        count(ap_follow_repair_pick($cands, $now, $quietDays * 86400, $retryDays * 86400, PHP_INT_MAX)),
        $quietDays, $apply ? ", resending $budget at most" : '');
    if (!$picked) {
        continue;
    }
    ap_request_actor_set((string) $user['actor_key']);
    $GLOBALS['vaak_actor_id'] = $me;
    foreach ($picked as $row) {
        $label = sprintf('  %-9s last post %-10s %s', $row['follow_state'],
            $row['last_post'] > 0 ? gmdate('Y-m-d', $row['last_post']) : 'never', $row['actor_id']);
        if (!$apply) {
            echo $label, "\n";
            continue;
        }
        $stable = (string) $row['follow_activity_id'];
        $res = ap_follow_remote_actor($row['actor_id'], false, $stable !== '' ? $stable : null, true);
        if (!empty($res['ok'])) {
            $sent++;
            echo $label, "  -> Follow sent\n";
        } else {
            $failed++;
            echo $label, '  -> failed: ', ap_delivery_scrub((string) ($res['error'] ?? 'unknown')), "\n";
        }
        $budget--;
        usleep(400000);
    }
    unset($GLOBALS['vaak_actor_id']);
    ap_request_actor_set(null);
    if ($apply && $budget <= 0) {
        echo "limit reached; run again for the rest\n";
        break;
    }
}
echo $apply ? "sent=$sent failed=$failed\n" : "dry run: nothing sent (add --apply)\n";

/**
 * Follows to send again: no post from them reached VAAK for $quietSeconds,
 * so their server most likely never counted the follow (rows carried over
 * from before follow_state existed, lost Accepts, server moves). Rejected
 * follows are left alone, and a Follow resent less than $retrySeconds ago is
 * given time to be answered. Oldest attempt first.
 *
 * Each row: actor_id, follow_state, state_at (unix, 0 = never), last_post
 * (unix of their newest stored post, 0 = none).
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function ap_follow_repair_pick(array $rows, int $now, int $quietSeconds, int $retrySeconds, int $limit): array
{
    $picked = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $actor = rtrim(trim((string) ($row['actor_id'] ?? '')), '/');
        $host = strtolower((string) (parse_url($actor, PHP_URL_HOST) ?: ''));
        if (!str_starts_with($actor, 'https://') || $host === '' || $host === 'mkultra.monster'
            || str_contains($actor, 'bsky.app/')) {
            continue;
        }
        $state = ap_follow_state_normalize((string) ($row['follow_state'] ?? ''));
        if ($state === 'rejected') {
            continue;
        }
        $lastPost = (int) ($row['last_post'] ?? 0);
        if ($lastPost > 0 && $now - $lastPost < $quietSeconds) {
            continue;
        }
        $stateAt = (int) ($row['state_at'] ?? 0);
        if ($state === 'pending' && $stateAt > 0 && $now - $stateAt < $retrySeconds) {
            continue;
        }
        if ($state === 'accepted' && $stateAt > 0 && $now - $stateAt < $retrySeconds) {
            continue;
        }
        $row['actor_id'] = $actor;
        $row['state_at'] = $stateAt;
        $picked[] = $row;
    }
    usort($picked, static fn (array $a, array $b): int => [$a['state_at'], $a['actor_id']] <=> [$b['state_at'], $b['actor_id']]);
    return array_slice($picked, 0, max(0, $limit));
}
