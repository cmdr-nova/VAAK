<?php
declare(strict_types=1);

/** Decide before loading a response. Never recycle an uncertain write during its one-hour window. */
function ap_masto_key_action(int $now, int $created, int $expires, bool $sameInput, bool $completed): string
{
    if ($now >= $expires) return 'claim';
    if (!$sameInput) return 'conflict';
    if (!$completed && $now < $created + 60) return 'busy';
    return 'lookup';
}

/** Normalize object field order, preserving ordered media and poll choices. */
function ap_masto_key_input(array $input): array
{
    if (!array_is_list($input)) ksort($input, SORT_STRING);
    foreach ($input as $key => $value) {
        if (is_array($value)) $input[$key] = ap_masto_key_input($value);
    }
    return $input;
}

/**
 * Only used after OAuth user/scope binding. Publishers supply their own generated
 * object id after validation, before persistence or delivery. A crash after storage
 * can therefore be recovered without re-running either publisher.
 */
final class ApMastoStatusKey
{
    private ?string $object = null;

    private function __construct(
        private int $owner,
        private string $actor,
        private string $keyHash,
        private string $inputHash
    ) {}

    public static function start(array $input): ?self
    {
        $key = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
        if ($key === '') return null;
        $guard = new self(
            (int)$GLOBALS['vaak_owner_id'], rtrim($GLOBALS['vaak_actor_id'], '/'),
            hash('sha256', $key),
            hash('sha256', json_encode(ap_masto_key_input($input), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        );
        $guard->replayIfPresent();
        return $guard;
    }

    private function busy(): never
    {
        header('Retry-After: 2');
        ap_masto_json(['error' => 'A post with this key is still being processed.'], 409);
    }

    private function replayIfPresent(): void
    {
        try {
            $st = ap_db()->prepare('SELECT * FROM masto_status_keys WHERE owner_user_id = ? AND key_hash = ?');
            $st->execute([$this->owner, $this->keyHash]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            ap_masto_json(['error' => 'Post retry protection unavailable.'], 503);
        }
        if (!$row) return;
        $done = (bool)$row['completed'];
        $action = ap_masto_key_action(time(), (int)$row['created_at'], (int)$row['expires_at'],
            hash_equals($row['input_hash'], $this->inputHash), $done);
        if ($action === 'claim') return;
        if ($action === 'conflict') {
            ap_masto_json(['error' => 'This Idempotency-Key was used for a different request.'], 409);
        }
        if ($action === 'busy') $this->busy();
        $object = $row['object_id'];
        if (!str_starts_with($object, $this->actor . '/notes/')) {
            ap_masto_json(['error' => 'Record not found'], 404);
        }
        if ($row['kind'] === 'dm') {
            $dm = ap_dm_by_object_id($object, $this->owner);
            if ($dm && $dm['direction'] === 'out' && !ap_is_blocked_actor($dm['peer_actor_id'])) {
                ap_masto_json(ap_masto_status_from_dm($dm));
            }
        } else {
            $status = ap_masto_status_by_note_id($object);
            if ($status) {
                $st = ap_db()->prepare('SELECT 1 FROM outbox_notes WHERE id = ?');
                $st->execute([$object]);
                if ($st->fetchColumn()) ap_masto_json(ap_masto_status_from_row($status));
            }
        }
        if (!$done) $this->busy();
        ap_masto_json(['error' => 'Record not found'], 404);
    }

    public function claim(string $object, string $kind): void
    {
        if (!str_starts_with($object, $this->actor . '/notes/') || $this->owner < 1) {
            ap_masto_json(['error' => 'Invalid publishing account'], 403);
        }
        $now = time();
        try {
            $st = ap_db()->prepare('INSERT INTO masto_status_keys
                (owner_user_id, key_hash, input_hash, object_id, kind, created_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (owner_user_id, key_hash) DO UPDATE SET
                  input_hash = excluded.input_hash, object_id = excluded.object_id, kind = excluded.kind,
                  created_at = excluded.created_at, expires_at = excluded.expires_at, completed = 0
                WHERE masto_status_keys.expires_at <= excluded.created_at');
            $st->execute([$this->owner, $this->keyHash, $this->inputHash, $object, $kind, $now, $now + 3600]);
        } catch (PDOException $e) {
            ap_masto_json(['error' => 'Post retry protection unavailable.'], 503);
        }
        if ($st->rowCount() !== 1) {
            // Another request won between the early lookup and the insert.
            $this->replayIfPresent();
            $this->busy();
        }
        $this->object = $object;
    }

    public function complete(): void
    {
        try {
            $st = ap_db()->prepare('UPDATE masto_status_keys SET completed = 1
                WHERE owner_user_id = ? AND key_hash = ? AND object_id = ?');
            $st->execute([$this->owner, $this->keyHash, $this->object]);
        } catch (PDOException $e) {
            // The existing reservation still locates the post once the grace period ends.
            error_log('[ap-masto] could not mark status key complete');
        }
    }
}
