<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-scheduled-posts.php';
require_once __DIR__ . '/ap-blog.php';

// Claude: planner only. Never send article bodies or owners across the bridge.
function ap_scheduled_blog_plan(PDO $db, int $limit, int $now): array
{
    $limit = max(1, min(20, $limit));
    $out = ['due'=>[], 'reclaimed'=>0, 'rust'=>false];
    $eligible = "scheduled_at<>'' AND COALESCE(note_id,'')=''";
    if (!$db->query("SELECT 1 FROM vaak_blog_posts WHERE status IN ('scheduled','publishing') AND $eligible LIMIT 1")->fetchColumn()) {
        return $out;
    }
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && !$db->inTransaction()
        && str_starts_with((string) getenv('AP_DB_DSN'), 'pgsql:')
        && getenv('VAAK_RUST_SCHEDULED_BLOG') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'vaak_blog_posts'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $plan = ap_rust_worker_exchange('scheduled-blog', [
            '--backend', (string) $identity[0], '--table', (string) $identity[1],
            '--limit', (string) $limit, '--now', (string) $now,
        ], static fn () => throw new RuntimeException('Unexpected blog operation'));
        if ($plan !== null) return $plan + ['rust'=>true];
    }

    // SQLite diagnostics and pre-handshake rollback path. Preserve fractions.
    $parse = static function (string $value): ?DateTimeImmutable {
        if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $value)) return null;
        try {
            $date = new DateTimeImmutable($value);
            return DateTimeImmutable::getLastErrors() ? null : $date;
        } catch (Exception $e) {
            return null;
        }
    };
    $instant = new DateTimeImmutable('@'.$now);
    $rows = $db->query("SELECT id,scheduled_at FROM vaak_blog_posts WHERE status='scheduled' AND $eligible
        ORDER BY scheduled_at,id LIMIT 50");
    foreach ($rows as $row) {
        $deadline = $parse($row['scheduled_at']);
        if ($deadline && $deadline <= $instant) $out['due'][] = [(int) $row['id'], $row['scheduled_at']];
        if (count($out['due']) >= $limit) break;
    }
    $rows->closeCursor();
    $cutoff = $instant->modify('-10 minutes');
    $recover = $db->prepare("UPDATE vaak_blog_posts SET status='scheduled',updated_at=?
        WHERE id=? AND status='publishing' AND scheduled_at=? AND updated_at=? AND COALESCE(note_id,'')=''");
    $stale = $db->query("SELECT id,scheduled_at,updated_at FROM vaak_blog_posts WHERE status='publishing' AND $eligible
        ORDER BY updated_at,id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($stale as $row) {
        $touched = $parse($row['updated_at']);
        if (!$touched || $touched >= $cutoff) continue;
        $recover->execute([gmdate('c', $now), $row['id'], $row['scheduled_at'], $row['updated_at']]);
        $out['reclaimed'] += $recover->rowCount();
    }
    return $out;
}

function ap_scheduled_blog_finish(array $row, ?string $note = null, ?string $error = null): bool
{
    $stamp = ap_db_now();
    $finish = ap_db()->prepare("UPDATE vaak_blog_posts SET status=?,updated_at=?,scheduled_at=NULL,
        published_at=?,note_id=?,cover_teaser_media_id=NULL,last_error=?
        WHERE id=? AND owner_user_id=? AND actor_key=? AND slug=? AND status='publishing'
        AND updated_at=? AND scheduled_at=? AND COALESCE(note_id,'')=''");
    $finish->execute([$error === null ? 'published' : 'draft', $stamp, $error === null ? $stamp : null,
        $note, $error === null ? '' : 'Scheduled publish failed: '.mb_substr($error, 0, 400),
        $row['id'], $row['owner_user_id'], $row['actor_key'], $row['slug'], $row['updated_at'], $row['scheduled_at']]);
    return $finish->rowCount() === 1;
}

// Claude: never persist a temporary unattached copy. Read just what AS2
// needs, then recheck the owned source when inserting the attached copy.
function ap_scheduled_blog_cover(array $row): ?array
{
    $id = (int) ($row['cover_media_id'] ?? 0);
    if ($id < 1) return null;
    $read = ap_db()->prepare('SELECT local_id,owner_user_id,public_url,preview_url,mime,width,height,description
        FROM masto_media WHERE local_id=? AND owner_user_id=?');
    $read->execute([$id, $row['owner_user_id']]);
    $cover = $read->fetch(PDO::FETCH_ASSOC);
    if (!$cover || !str_starts_with((string) $cover['public_url'], 'https://')) return null;
    if (($row['cover_alt'] ?? '') !== '') $cover['description'] = $row['cover_alt'];
    return $cover;
}

function ap_scheduled_blog_attach(array $row, array $cover, string $note, int $local): int
{
    $db = ap_db();
    if (!$db->inTransaction()) throw new LogicException('Scheduled cover requires publication transaction');
    $copy = $db->prepare("INSERT INTO masto_media
        (owner_user_id,created_at,s3_key,public_url,preview_url,media_type,mime,file_size,width,height,blurhash,description,status_local_id)
        SELECT owner_user_id,?,'',public_url,preview_url,media_type,mime,file_size,width,height,blurhash,?,?
        FROM masto_media WHERE local_id=? AND owner_user_id=? AND public_url=? AND mime=?
        RETURNING local_id");
    $copy->execute([ap_db_now(), $cover['description'], $local, $cover['local_id'],
        $row['owner_user_id'], $cover['public_url'], $cover['mime']]);
    $id = (int) $copy->fetchColumn();
    $copy->closeCursor();
    if ($id < 1) throw new RuntimeException('Blog cover changed during publication');
    $link = $db->prepare("UPDATE vaak_blog_posts SET cover_teaser_media_id=?
        WHERE id=? AND owner_user_id=? AND status='published' AND note_id=? AND cover_media_id=?");
    $link->execute([$id, $row['id'], $row['owner_user_id'], $note, $cover['local_id']]);
    if ($link->rowCount() !== 1) throw new ScheduledPostClaimLost();
    return $id;
}

function ap_scheduled_blog_publish(array $row): array
{
    $owner = (int) $row['owner_user_id'];
    $key = $row['actor_key'];
    $actor = 'https://mkultra.monster/users/'.$key;
    if (!preg_match('/^[a-z0-9_]+$/D', $key) || $row['slug'] === ''
        || !in_array($row['teaser_visibility'], AP_BLOG_TEASER_VISIBILITIES, true)) {
        return ['ok'=>false, 'error'=>'Invalid scheduled article or audience'];
    }
    return ap_scheduled_as_owner($owner, $actor, static function () use ($row, $owner, $key, $actor): array {
        if ($row['teaser_visibility'] === 'none') {
            if (!ap_scheduled_blog_finish($row)) throw new ScheduledPostClaimLost();
            return ['ok'=>true];
        }
        $cover = ap_scheduled_blog_cover($row);
        $scheduledStore = static function (string $note, array $payload, callable $store) use ($row, $owner, $actor, $cover): int {
            $afterStore = static function (int $local, array $delivery) use ($row, $note, $cover): array {
                $mark = ap_db()->prepare("UPDATE outbox_notes SET kind='blog' WHERE id=?");
                $mark->execute([$note]);
                if ($mark->rowCount() !== 1) throw new RuntimeException('Missing blog outbox row');
                if ($cover !== null) {
                    $delivery['media_local_ids'] = [ap_scheduled_blog_attach($row, $cover, $note, $local)];
                }
                return $delivery;
            };
            return ap_scheduled_store($owner, $actor, $note, $payload, $store,
                static fn (): bool => ap_scheduled_blog_finish($row, $note), $afterStore);
        };
        return ap_blog_publish_row($row, $key, $scheduledStore, $cover);
    });
}

function ap_blog_publish_due(int $limit = 5, ?int $now = null): array
{
    $db = ap_db();
    $plan = ap_scheduled_blog_plan($db, $limit, $now ?? time());
    $stats = ['due'=>0, 'published'=>0, 'failed'=>0, 'lost'=>0, 'rust'=>$plan['rust'], 'reclaimed'=>$plan['reclaimed']];
    if (!$plan['due']) return $stats;
    $claim = $db->prepare("UPDATE vaak_blog_posts SET status='publishing',updated_at=?
        WHERE id=? AND status='scheduled' AND scheduled_at=? AND COALESCE(note_id,'')='' RETURNING *");
    foreach ($plan['due'] as [$id, $deadline]) {
        $stamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
        $claim->execute([$stamp, $id, $deadline]);
        $row = $claim->fetch(PDO::FETCH_ASSOC);
        $claim->closeCursor();
        if (!$row) continue;
        $stats['due']++;
        try {
            $result = ap_scheduled_blog_publish($row);
        } catch (ScheduledPostClaimLost $e) {
            $stats['lost']++;
            continue;
        } catch (Throwable $e) {
            // A post-commit wake-up can throw. Never demote a completed row.
            error_log('[scheduled-blog] publication exception for article '.(int) $id);
            $result = ['ok'=>false, 'error'=>'Publication interrupted'];
        }
        if (!empty($result['ok'])) $stats['published']++;
        elseif (ap_scheduled_blog_finish($row, error: $result['error'] ?? 'unknown error')) $stats['failed']++;
        else $stats['lost']++;
    }
    return $stats;
}
