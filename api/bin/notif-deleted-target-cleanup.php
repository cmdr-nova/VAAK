#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Hide notifications whose target post is gone.
 *
 * Dry run unless --apply. A local note is gone when it is in neither
 * masto_statuses nor outbox_notes. A remote post is gone only when a Delete
 * or Tombstone event names it. Prints mention ids and counts, never account ids.
 *
 *   php api/bin/notif-deleted-target-cleanup.php
 *   php api/bin/notif-deleted-target-cleanup.php --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$apply = in_array('--apply', array_slice($argv, 1), true);

require_once dirname(__DIR__) . '/ap-db.php';

$rows = ap_notification_stale_mention_ids();
$ids = [];
foreach ($rows as $row) {
    $id = (int) ($row['id'] ?? 0);
    if ($id < 1) {
        continue;
    }
    $ids[] = $id;
    $reason = (string) ($row['reason'] ?? 'stale');
    echo ($apply ? 'hide' : 'would hide') . " mention {$id} reason={$reason}\n";
}

$hidden = 0;
if ($apply && $ids !== []) {
    $owners = [];
    $db = ap_db();
    foreach (array_chunk($ids, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $sel = $db->prepare("SELECT DISTINCT owner_user_id FROM mentions WHERE id IN ($ph) AND deleted_at IS NULL");
            $sel->execute($chunk);
            foreach ($sel->fetchAll(PDO::FETCH_COLUMN) ?: [] as $owner) {
                $owner = (int) $owner;
                if ($owner > 0) {
                    $owners[$owner] = true;
                }
            }
        } catch (Throwable $e) {
            // The hide below still runs. Unread caches expire on their own.
        }
        $upd = $db->prepare("UPDATE mentions SET deleted_at = ? WHERE deleted_at IS NULL AND id IN ($ph)");
        $upd->execute(array_merge([ap_db_now()], $chunk));
        $hidden += (int) $upd->rowCount();
    }
    if (function_exists('ap_notification_projection_invalidate_all')) {
        ap_notification_projection_invalidate_all();
    }
    if (function_exists('ap_notification_unread_invalidate_owners')) {
        ap_notification_unread_invalidate_owners(array_keys($owners));
    }
}

$found = count($ids);
echo $apply
    ? "notif-deleted-target-cleanup: hid {$hidden} of {$found} notifications\n"
    : "notif-deleted-target-cleanup: {$found} notifications (dry run; add --apply)\n";

/**
 * Active mentions whose target post is a missing local note, or any https
 * target with a Delete/Tombstone event. Paged. Does not print account ids.
 *
 * @return list<array{id:int,reason:string}>
 */
function ap_notification_stale_mention_ids(): array
{
    $out = [];
    $last = 0;
    try {
        $db = ap_db();
        while (true) {
            $st = $db->prepare(
                'SELECT id, object_id FROM mentions
                 WHERE deleted_at IS NULL AND id > ? AND object_id LIKE ?
                 ORDER BY id LIMIT 400'
            );
            $st->execute([$last, 'https://%']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                break;
            }
            $local = [];
            $remote = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $last = (int) ($row['id'] ?? $last);
                $target = ap_notification_target_object_id((string) ($row['object_id'] ?? ''));
                if (ap_notification_is_local_note($target)) {
                    $local[$target][] = (int) $row['id'];
                } elseif (str_starts_with($target, 'https://')) {
                    $remote[$target][] = (int) $row['id'];
                }
            }
            if ($local !== []) {
                $missing = ap_notification_missing_local_notes(array_keys($local));
                foreach ($missing as $uri => $_) {
                    foreach ($local[$uri] ?? [] as $id) {
                        $out[] = ['id' => $id, 'reason' => 'local_missing'];
                    }
                }
            }
            if ($remote !== []) {
                $deleted = ap_notification_event_deleted_objects(array_keys($remote));
                foreach ($deleted as $uri => $_) {
                    foreach ($remote[$uri] ?? [] as $id) {
                        $out[] = ['id' => $id, 'reason' => 'remote_delete'];
                    }
                }
            }
            if (count($rows) < 400) {
                break;
            }
        }
    } catch (Throwable $e) {
        error_log('[ap-db] stale mention scan failed');
    }
    return $out;
}

/**
 * Remote (or any https) targets that have a Delete or Tombstone event.
 * action_taken=deleted is also used for an undone boost, so it is not a deleted post.
 *
 * @param list<string> $uris
 * @return array<string,true>
 */
function ap_notification_event_deleted_objects(array $uris): array
{
    $want = [];
    foreach ($uris as $uri) {
        $uri = rtrim(trim((string) $uri), '/');
        if ($uri !== '' && str_starts_with($uri, 'https://')) {
            $want[$uri] = true;
        }
    }
    if ($want === []) {
        return [];
    }
    $found = [];
    try {
        $db = ap_db();
        foreach (array_chunk(array_keys($want), 80) as $chunk) {
            $keys = [];
            foreach ($chunk as $uri) {
                $keys[] = $uri;
                $keys[] = $uri . '/';
            }
            $ph = implode(',', array_fill(0, count($keys), '?'));
            $st = $db->prepare(
                "SELECT object_id FROM events
                 WHERE object_id IN ($ph)
                   AND type IN ('Delete', 'Tombstone')"
            );
            $st->execute($keys);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $found[rtrim((string) $id, '/')] = true;
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach (array_keys($want) as $uri) {
        if (!empty($found[$uri])) {
            $out[$uri] = true;
        }
    }
    return $out;
}
