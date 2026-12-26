<?php
declare(strict_types=1);

// Count attempts even when the snapshot catches a failed prepare.
final class PhyrianLookupPdo extends PDO
{
    public int $prepares = 0;

    public function __construct(private bool $forbid = false)
    {
        parent::__construct('sqlite::memory:');
    }

    public function reset(array &$memo): void
    {
        $memo = [];
        $this->prepares = 0;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepares++;
        if ($this->forbid) {
            throw new RuntimeException('Unexpected player lookup');
        }
        return parent::prepare($query, $options);
    }
}
