<?php
declare(strict_types=1);

// Never bootstrap the application, read AP_DB_DSN or reach persistent tables.
class MaintenanceFixturePdo extends PDO
{
    public int $reads = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'SELECT')) $this->reads++;
        return parent::prepare($query, $options);
    }
}
function maintenance_fixture_db(): PDO
{
    $dsn = getenv('MAINTENANCE_TEST_PG_DSN') ?: 'sqlite::memory:';
    if ($dsn !== 'sqlite::memory:' && !str_starts_with($dsn, 'pgsql:')) {
        throw new InvalidArgumentException('Expected disposable PostgreSQL fixture');
    }
    $db = new MaintenanceFixturePdo($dsn, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $db->exec('SET search_path TO pg_temp, pg_catalog');
    }
    return $db;
}
