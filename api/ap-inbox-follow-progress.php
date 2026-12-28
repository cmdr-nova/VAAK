<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/** Claude: only the PostgreSQL drain supplies this. Never hold a row lock over HTTP. */
final class ApInboxFollowProgress
{
    private const CLAIM = "id = ? AND state = 'processing' AND attempts = ? AND claimed_at = ?";
    private array $claim;
    private array $progress = [];

    public function __construct(private PDO $db, array $row)
    {
        $this->claim = [$row['id'], $row['attempts'], $row['claimed_at']];
    }

    public function suffix(string $kind): string
    {
        return substr(hash('sha256', $this->progress['nonce'] . ':' . $kind), 0, 20);
    }

    /** Commit the relationship and its receipt together. A later Undo or
     * moderation decision must win even if the drain died before finishing. */
    public function store(string $owner, string $actor, ?string $incomingId, bool $manual, callable $write): string
    {
        $scope = hash('sha256', json_encode([$owner, $actor, $incomingId, $manual], JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            $read = $this->db->prepare('SELECT follow_progress FROM ap_inbox_spool WHERE ' . self::CLAIM . ' FOR UPDATE');
            $read->execute($this->claim);
            $raw = $read->fetchColumn();
            if ($raw === false) throw new RuntimeException('Lost inbox Follow claim');
            if ($raw === null) {
                $this->progress = ['scope' => $scope, 'nonce' => bin2hex(random_bytes(16))];
                $followId = $incomingId ?: $actor . '#follows/' . $this->suffix('incoming');
                if (!$write($followId)) throw new RuntimeException('Could not store inbound Follow');
                $this->save();
            } else {
                $this->progress = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                if ($this->progress['scope'] !== $scope) {
                    throw new ApInboxSpoolReject('Follow identity or approval policy changed');
                }
                $sql = $manual
                    ? "SELECT 1 FROM ap_follow_requests WHERE owner_actor_id = ? AND actor_id = ? AND status = 'pending' AND follow_activity_id = ?"
                    : 'SELECT 1 FROM followers WHERE owner_actor_id = ? AND actor_id = ?';
                $params = [rtrim($owner, '/'), rtrim($actor, '/')];
                $followId = $incomingId ?: $actor . '#follows/' . $this->suffix('incoming');
                if ($manual) $params[] = $followId;
                $check = $this->db->prepare($sql);
                $check->execute($params);
                if (!$check->fetchColumn()) throw new ApInboxSpoolReject('Follow superseded');
            }
            $this->db->commit();
            return $followId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function save(): void
    {
        $stmt = $this->db->prepare('UPDATE ap_inbox_spool SET follow_progress = ? WHERE ' . self::CLAIM);
        $stmt->execute([json_encode($this->progress, JSON_THROW_ON_ERROR), ...$this->claim]);
        if (!$stmt->rowCount()) throw new RuntimeException('Lost inbox Follow claim');
    }

    /** Success only. An ambiguous HTTP result reuses the same ActivityPub id. */
    public function deliver(string $kind, callable $send): bool
    {
        if (!empty($this->progress[$kind])) return true;
        $check = $this->db->prepare('SELECT 1 FROM ap_inbox_spool WHERE ' . self::CLAIM);
        $check->execute($this->claim);
        if (!$check->fetchColumn()) throw new RuntimeException('Lost inbox Follow claim');
        if (!$send()) return false;
        $this->progress[$kind] = true;
        $this->save();
        return true;
    }
}
