<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/ap-rust-worker-bridge.php';

function ap_publish_delivery_execute(array $row, array $payload): array
{
    if (!in_array($payload['visibility'] ?? null, ['public', 'unlisted', 'private', 'local'], true)) {
        return ['ok' => false, 'error' => 'Invalid publication visibility.'];
    }
    $owner = (int) ($row['owner_user_id'] ?? 0);
    if (!ap_action_queue_bind_owner($owner)) return ['ok' => false, 'error' => 'Publishing account is unavailable.'];
    $db = ap_db();
    $st = $db->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ? OR id = ? LIMIT 1');
    $st->execute([(string) $row['note_id'], rtrim((string) $row['note_id'], '/') . '/']);
    $raw = $st->fetchColumn();
    $create = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($create) || empty($create['object']) || !is_array($create['object'])) {
        return ['ok' => false, 'error' => 'Locally stored post is unavailable.'];
    }
    $note = $create['object'];
    $actor = (string) ($create['actor'] ?? ap_local_actor_id());
    $visibility = $payload['visibility'];
    $pendingQuote = false;
    $priority = [];
    $priorityActors = [];
    $replyTo = (string) ($payload['in_reply_to'] ?? '');
    // Bluesky-thread replies (decided at compose) never reach ActivityPub.
    $skipFedi = !empty($payload['skip_fedi']);
    if ($replyTo !== '' && !$skipFedi) {
        $parent = ap_fetch_as2_object($replyTo);
        if (is_array($parent)) {
            $parentActor = ap_as_id($parent['attributedTo'] ?? null) ?: ap_as_id($parent['actor'] ?? null);
            if ($parentActor !== '') {
                $priorityActors[] = $parentActor;
                if (rtrim($parentActor, '/') !== rtrim($actor, '/')) {
                    $note['to'] = is_array($note['to'] ?? null) ? $note['to'] : [];
                    if (!in_array($parentActor, $note['to'], true)) $note['to'][] = $parentActor;
                }
            }
        }
    }
    $quoteId = (string) ($payload['quote_object_id'] ?? '');
    if ($quoteId !== '') {
        $sameActorQuote = str_starts_with(rtrim($quoteId, '/') . '/', rtrim($actor, '/') . '/notes/');
        // Bluesky / Bridgy AT targets are not ActivityPub QuoteAuthorization
        // subjects — never hold them as FEP-044f "pending" (that skipped the
        // Bluesky mirror entirely while still marking bsky_done).
        $isBskyQuote = str_starts_with($quoteId, 'https://bsky.app/')
            || str_starts_with($quoteId, 'at://')
            || str_contains($quoteId, 'bsky.brid.gy');
        if (!$sameActorQuote && !$isBskyQuote && empty($note['quoteAuthorization'])) {
            $pendingQuote = true;
            $qDoc = ap_fetch_as2_object($quoteId);
            if (is_array($qDoc)) {
                $qDoc = ap_unwrap_as2_object($qDoc);
                $qActor = ap_as_id($qDoc['attributedTo'] ?? null) ?: ap_as_id($qDoc['actor'] ?? null);
                if ($qActor && rtrim($qActor, '/') !== rtrim($actor, '/')) {
                    $note['cc'] = is_array($note['cc'] ?? null) ? $note['cc'] : [];
                    if (!in_array($qActor, $note['cc'], true) && !in_array($qActor, $note['to'] ?? [], true)) $note['cc'][] = $qActor;
                } elseif ($qActor) {
                    $pendingQuote = false;
                }
            }
        }
    }
    foreach (($note['tag'] ?? []) as $tag) {
        if (is_array($tag) && strtolower((string) ($tag['type'] ?? '')) === 'mention') {
            $id = (string) ($tag['href'] ?? '');
            if ($id !== '') $priorityActors[] = $id;
        }
    }
    // Persist reply/quote addressing resolved by the worker before the Create
    // is sent. This keeps remote object fetches off the request path while
    // preserving normal ActivityPub addressing.
    $create['object'] = $note;
    $create['to'] = $note['to'] ?? ($create['to'] ?? []);
    $create['cc'] = $note['cc'] ?? ($create['cc'] ?? []);
    // Remote lookups above can race edits or quote acceptance. Reload on
    // the next worker attempt instead of replacing a newer Note.
    $save = $db->prepare('UPDATE outbox_notes SET raw_create_json = ?, to_json = ?, cc_json = ?
        WHERE id IN (?, ?) AND raw_create_json = ?');
    $save->execute([
        json_encode($create, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        json_encode($create['to'] ?? [], JSON_UNESCAPED_SLASHES),
        json_encode($create['cc'] ?? [], JSON_UNESCAPED_SLASHES),
        (string) $row['note_id'], rtrim((string) $row['note_id'], '/') . '/', $raw,
    ]);
    if ($save->rowCount() !== 1) return ['ok'=>false, 'error'=>'Outbox changed during delivery'];
    foreach (($skipFedi ? [] : array_slice(array_unique($priorityActors), 0, 8)) as $targetActor) {
        if ($targetActor === $actor || ap_is_blocked_actor($targetActor)) continue;
        $doc = ap_fetch_actor_doc($targetActor);
        if (!$doc) continue;
        $inbox = ap_resolve_personal_inbox_from_actor_doc($doc) ?: ap_resolve_inbox_from_actor_doc($doc);
        if ($inbox && !ap_is_blocked_inbox($inbox)
            && !str_contains($inbox, rtrim($actor, '/') . '/inbox')
            && !preg_match('#mkultra\.monster/users/[A-Za-z0-9_]+/inbox#', $inbox)
            && !str_contains($inbox, 'mkultra.monster/inbox')) $priority[] = $inbox;
    }

    if (empty($payload['fedi_done'])) {
        $fan = ($visibility === 'local' || $skipFedi)
            ? ['delivered' => 0, 'queued' => 0]
            : (($visibility === 'public')
            ? ap_deliver_public_activity($create, $priority, $pendingQuote)
            : ap_deliver_followers_activity($create, $priority));
        $payload['fedi_done'] = true;
        ap_publish_delivery_checkpoint($row, $payload);
        ap_log('publish_delivery fedi note=' . $row['note_id'] . ' delivered=' . (int) ($fan['delivered'] ?? 0) . ' queued=' . (int) ($fan['queued'] ?? 0)
            . ($skipFedi ? ' skip_fedi=bsky_thread' : ''));
    }
    $quoteId = (string) ($payload['quote_object_id'] ?? '');
    if ($quoteId !== '' && $pendingQuote && $visibility !== 'local' && empty($payload['quote_request_done'])) {
        if (!ap_quote_request_send($quoteId, $note)) return ['ok' => false, 'error' => 'Quote authorization request could not be queued.'];
        $payload['quote_request_done'] = true;
        ap_publish_delivery_checkpoint($row, $payload);
    } elseif ($quoteId !== '' && !$pendingQuote) {
        $payload['quote_request_done'] = true;
    }

    if (empty($payload['bsky_done'])) {
        if (!function_exists('ap_bsky_crosspost_status')) require_once __DIR__ . '/ap-bsky.php';
        $bsky = null;
        // Never rebuild the mirror from payload_json. It can predate an edit.
        if (empty($payload['skip_bsky']) && $visibility === 'public' && !$pendingQuote) {
            $bsky = ap_bsky_crosspost_status($owner, (string)$row['note_id']);
        }
        if (is_array($bsky) && !empty($bsky['ok']) && empty($bsky['skipped']) && !empty($bsky['uri'])) {
            $note = ap_note_attach_bsky_proxy($note, $bsky['uri'], $bsky['cid'] ?? null);
            if (!$skipFedi && in_array($visibility, ['public', 'unlisted'], true)) {
                $update = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $actor . '/updates/' . bin2hex(random_bytes(8)),
                    'type' => 'Update', 'actor' => $actor, 'published' => gmdate('c'), 'to' => $create['to'] ?? [],
                    'cc' => $create['cc'] ?? [], 'object' => $note];
                if ($visibility === 'public') ap_deliver_public_activity($update, []);
                else ap_deliver_followers_activity($update, []);
            }
        } elseif (is_array($bsky) && $owner > 0 && function_exists('ap_bsky_crosspost_retry_enqueue')) {
            $reason = (string) ($bsky['error'] ?? 'Background publication retry');
            if (function_exists('ap_bsky_crosspost_should_retry') && ap_bsky_crosspost_should_retry($bsky)) {
                $retry = ap_bsky_crosspost_retry_enqueue((string)$row['note_id'], $owner, (int)($payload['local_id'] ?? 0), $reason, 60);
                if (empty($retry['ok'])) return ['ok' => false, 'error' => 'Bluesky retry could not be saved'];
            }
        }
        $payload['bsky_done'] = true;
        ap_publish_delivery_checkpoint($row, $payload);
    }
    return ['ok' => true];
}

// A normal run takes seconds. A run past this is hung: while it holds the
// lock every later run only reports "busy", so no post reaches the Fediverse
// or Bluesky (2026-11-05: one hung run blocked the queue for two days).
// Matches the 600 s claim lease below.
const AP_PUBLISH_DELIVERY_MAX_SECONDS = 600;

function ap_publish_delivery_lock_path(): string
{
    return sys_get_temp_dir() . '/vaak-publish-delivery.lock';
}

// Claude handoff: the Rust child never receives post bodies, keys or
// recipients. Always re-read the current claim before performing effects.
function ap_publish_delivery_checkpoint(array $row, array $payload): void
{
    $st = ap_db()->prepare("UPDATE ap_publish_delivery_queue SET payload_json = ?, updated_at = ?
        WHERE id = ? AND status = 'processing' AND claimed_at = ?");
    $st->execute([json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        gmdate('c'), $row['id'], $row['claimed_at']]);
    if ($st->rowCount() !== 1) throw new RuntimeException('Publication claim changed');
}

function ap_publish_delivery_apply(int $id, string $lease): array
{
    $st = ap_db()->prepare("SELECT * FROM ap_publish_delivery_queue WHERE id=? AND status='processing' AND claimed_at=?");
    $st->execute([$id, $lease]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['ok'=>false, 'error'=>'Publication claim changed'];
    try {
        $payload = json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        $result = ap_publish_delivery_execute($row, $payload);
    } catch (Throwable $e) {
        error_log('[ap-publish-delivery] ' . get_class($e));
        $result = ['ok'=>false, 'error'=>'Delivery worker error'];
    }
    if (!empty($result['ok'])) return ['ok' => true, 'error' => ''];
    $message = str_replace(chr(0), '', (string) ($result['error'] ?? 'Delivery failed'));
    return ['ok' => false, 'error' => mb_strcut($message, 0, 400, 'UTF-8')];
}

function ap_publish_delivery_rust_run(PDO $db, int $limit): ?array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || getenv('VAAK_RUST_PUBLISH_QUEUE') === '0') return null;
    $identity = $db->query("SELECT pg_backend_pid(), 'ap_publish_delivery_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
    return ap_rust_worker_exchange('publish-queue', [
        '--backpressure',
        '--backend', (string) $identity[0], '--table', (string) $identity[1], '--limit', (string) $limit,
    ], static function (array $job): string {
        if ($job['op'] !== 'deliver') throw new RuntimeException('Unexpected publication operation');
        return json_encode(ap_publish_delivery_apply($job['id'], $job['lease']), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    });
}

function ap_publish_delivery_worker_run(int $limit = 10): array
{
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'superseded' => 0];
    require_once __DIR__ . '/ap-worker-lock.php';
    $taken = ap_worker_lock_take(ap_publish_delivery_lock_path(), AP_PUBLISH_DELIVERY_MAX_SECONDS, 'ap-publish-delivery-worker');
    $lock = $taken['lock'];
    if (!$lock) return $stats + ['busy' => 1, 'busy_reason' => $taken['busy']];
    if ($taken['reaped']) $stats['reaped'] = 1;
    try {
        $db = ap_db();
        $limit = max(1, min(50, $limit));
        $rust = ap_publish_delivery_rust_run($db, $limit);
        if ($rust !== null) return $rust + ['engine'=>'rust'] + $stats;
        // Claude: only the fallback sizes its own batch. Rust counts before recovery.
        $pending = (int) $db->query("SELECT COUNT(*) FROM (SELECT 1 FROM ap_publish_delivery_queue WHERE status = 'pending' LIMIT 5000) backlog")->fetchColumn();
        if (function_exists('ap_worker_backpressure_limit')) {
            $limit = ap_worker_backpressure_limit('publish-delivery', $limit, $pending);
        }
        $stats['engine'] = 'php';
        $now = gmdate('c');
        $staleAt = gmdate('c', time() - 600);
        $db->prepare("UPDATE ap_publish_delivery_queue SET status='failed',claimed_at=NULL,last_error='Worker lease repeatedly expired',updated_at=? WHERE status='processing' AND (claimed_at IS NULL OR claimed_at < ?) AND attempts >= 11")
            ->execute([$now, $staleAt]);
        $db->prepare("UPDATE ap_publish_delivery_queue SET status='pending',attempts=attempts+1,claimed_at=NULL,last_error='Worker lease expired; retrying',updated_at=? WHERE status='processing' AND (claimed_at IS NULL OR claimed_at < ?)")
            ->execute([$now, $staleAt]);
        $st = $db->prepare("SELECT id, attempts FROM ap_publish_delivery_queue WHERE status='pending' AND next_attempt_at <= ? ORDER BY priority, next_attempt_at, id LIMIT ?");
        $st->bindValue(1, $now); $st->bindValue(2, $limit, PDO::PARAM_INT); $st->execute();
        foreach ($st->fetchAll() as $row) {
            $lease = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
            $claim = $db->prepare("UPDATE ap_publish_delivery_queue SET status='processing',claimed_at=?,updated_at=? WHERE id=? AND status='pending' AND next_attempt_at <= ?");
            $claim->execute([$lease, gmdate('c'), (int) $row['id'], $now]);
            if ($claim->rowCount() !== 1) continue;
            $stats['claimed']++;
            $result = ap_publish_delivery_apply((int) $row['id'], $lease);
            if (!empty($result['ok'])) {
                $update = $db->prepare("UPDATE ap_publish_delivery_queue SET status='succeeded',claimed_at=NULL,last_error=NULL,updated_at=? WHERE id=? AND status='processing' AND claimed_at=?");
                $update->execute([gmdate('c'), $row['id'], $lease]);
                $key = 'succeeded';
            } else {
                $attempts = (int) $row['attempts'] + 1;
                $terminal = $attempts >= 12;
                $delay = min(3600, 15 * (2 ** min(8, $attempts - 1)));
                $update = $db->prepare("UPDATE ap_publish_delivery_queue SET status=?,attempts=?,next_attempt_at=?,claimed_at=NULL,last_error=?,updated_at=? WHERE id=? AND status='processing' AND claimed_at=?");
                $update->execute([$terminal ? 'failed' : 'pending', $attempts, gmdate('c', time() + $delay), $result['error'], gmdate('c'), $row['id'], $lease]);
                $key = $terminal ? 'failed' : 'retried';
            }
            $stats[$update->rowCount() ? $key : 'superseded']++;
        }
    } finally { ap_worker_lock_release($lock); }
    return $stats;
}
