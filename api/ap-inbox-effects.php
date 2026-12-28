<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/** Claude: receipts belong to one delivery, never to an actor or object globally. */
final class ApInboxEffects
{
    private const CLAIM = "id = ? AND state = 'processing' AND attempts = ? AND claimed_at = ?";
    private array $claim;

    public function __construct(private PDO $db, array $row)
    {
        $this->claim = [$row['id'], $row['attempts'], $row['claimed_at']];
    }

    public function spoolId(): int
    {
        return (int) $this->claim[0];
    }

    public function run(callable $route): mixed
    {
        $previous = $GLOBALS['ap_inbox_effects'] ?? null;
        $GLOBALS['ap_inbox_effects'] = $this;
        try {
            return $route();
        } finally {
            if ($previous === null) unset($GLOBALS['ap_inbox_effects']);
            else $GLOBALS['ap_inbox_effects'] = $previous;
        }
    }

    public static function key(mixed ...$parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Only SQL writes on this connection belong here. No network or fan-out.
     * @return array{int,bool} persisted id and whether this attempt wrote it
     */
    public function write(string $key, callable $insert): array
    {
        $own = !$this->db->inTransaction();
        if ($own) $this->db->beginTransaction();
        else $this->db->exec('SAVEPOINT inbox_effect');
        try {
            $read = $this->db->prepare('SELECT delivery_receipts ->> CAST(? AS text) FROM ap_inbox_spool WHERE ' . self::CLAIM . ' FOR UPDATE');
            $read->execute([$key, ...$this->claim]);
            $id = $read->fetchColumn();
            if ($id === false) throw new RuntimeException('Lost inbox effect claim');
            $fresh = $id === null;
            if ($fresh) {
                $id = $insert();
                if ($id < 1) throw new RuntimeException('Missing inbox effect id');
                $this->record([$key => $id]);
            }
            if ($own) $this->db->commit();
            else $this->db->exec('RELEASE SAVEPOINT inbox_effect');
            return [(int) $id, $fresh];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                if ($own) $this->db->rollBack();
                else {
                    $this->db->exec('ROLLBACK TO SAVEPOINT inbox_effect');
                    $this->db->exec('RELEASE SAVEPOINT inbox_effect');
                }
            }
            throw $e;
        }
    }

    // Run inside write(), so a crash cannot separate the notification from its job.
    public function enqueue(int $owner, string $source, int $id, string $created, string $actor, string $type): void
    {
        if (!$this->db->inTransaction() || $owner < 1 || $actor === '') {
            throw new RuntimeException('Invalid inbox push transaction or recipient');
        }
        static $sql;
        $sql ??= str_replace(['$1','$2','$3','$4','$5','$6','$7'], '?', file_get_contents(__DIR__ . '/sql/inbox-push.sql'));
        $this->db->prepare($sql)->execute([$this->claim[0], $owner, $source, $id, $created, $actor, $type]);
    }

    public function receipts(): array
    {
        $read = $this->db->prepare('SELECT delivery_receipts FROM ap_inbox_spool WHERE ' . self::CLAIM);
        $read->execute($this->claim);
        $raw = $read->fetchColumn();
        if ($raw === false) throw new RuntimeException('Lost inbox push claim');
        return json_decode($raw ?? '{}', true, 8, JSON_THROW_ON_ERROR);
    }

    public function record(array $entries): void
    {
        $save = $this->db->prepare("UPDATE ap_inbox_spool
            SET delivery_receipts = COALESCE(delivery_receipts, '{}'::jsonb) || CAST(? AS jsonb)
            WHERE " . self::CLAIM);
        $save->execute([json_encode($entries, JSON_THROW_ON_ERROR), ...$this->claim]);
        if (!$save->rowCount()) throw new RuntimeException('Lost inbox effect claim');
    }
}
