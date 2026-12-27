<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$dsn = getenv('HOME_EXPIRY_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_home_expiry_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_HOME_SUPPRESSION_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$now = 1704067200;
$command = 'home-suppression-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command);
$db->exec(file_get_contents(dirname(__DIR__) . '/migrations/20260929_home_suppression_postgres.sql'));
foreach (vaak_migrate_cpu_index_statements('idx_ap_home_suppression_expiry','create') as $sql) $db->exec($sql);
$db->exec(<<<'SQL'
INSERT INTO ap_home_suppression(owner_user_id,actor_id,suppressed_until,updated_at) VALUES
    (1,'shared','2023-12-31T23:59:59+00:00','now'),
    (2,'shared','2024-01-01T00:00:00+00:00','now'),
    (1,'other','2024-01-01T00:00:01+00:00','now'),
    (3,'busy','2023-01-01','now');
SQL);
$seed = static function (int $n) use ($db) {
    $db->exec("INSERT INTO ap_home_suppression(owner_user_id,actor_id,suppressed_until,updated_at)
        SELECT 4,i::text,'2023-12-01','now' FROM generate_series(1,$n) i");
};
$seed(10000);
$check($dry() === 10002, 'dry run counts all expired rows');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE ap_home_suppression SET suppressed_until='2025-01-01' WHERE actor_id='busy'");
$check($native() === 10000 && $dry() === 2, 'cap and lock skip');
$check($native() === 1 && $dry() === 1, 'next pass drains remainder without blocking');
putenv('VAAK_RUST_HOME_SUPPRESSION_PRUNE=0');
$check($apply() === 0 && $dry() === 1, 'fallback skips concurrent refresh');
$writer->commit();
putenv('VAAK_RUST_HOME_SUPPRESSION_PRUNE=1');
$check($native() === 0, 'retry preserves refresh');
$check($db->query("SELECT owner_user_id || '/' || actor_id FROM ap_home_suppression ORDER BY owner_user_id")->fetchAll(PDO::FETCH_COLUMN)
    === ['1/other','2/shared','3/busy'], 'viewer and actor isolation, exact cutoff');
// Local URLs and the literal operator suffix are exempt regardless of time.
$db->exec(<<<'SQL'
INSERT INTO ap_home_suppression(owner_user_id,actor_id,suppressed_until,updated_at)
    SELECT i,'https://mkultra.monster/users/example','2026-01-01','now' FROM generate_series(1,501) i;
INSERT INTO ap_home_suppression(owner_user_id,actor_id,suppressed_until,updated_at) VALUES
    (5,'https://MKULTRA.monster/@local','2026-01-01','now'),
    (5,'https://example.org/users/CMDR_NOVA/','2026-01-01','now'),
    (5,'https://example.org/@cmdr_nova','2026-01-01','now'),
    (5,'https://example.org/@cmdrXnova','2026-01-01','now'),
    (5,'https://example.org/users/cmdr_nova_fan','2026-01-01','now'),
    (5,'https://mkultra.monster.example.org/users/other','2026-01-01','now');
SQL);
$exempt = static fn () => ap_maintain_cache_prune_native($db, $now, 'home-exempt-prune');
$check(ap_maintain_cache_prune($db, $now, true, 'home-exempt-prune') === 504, 'exempt count and literal underscore');
$writer->beginTransaction();
$writer->exec("SELECT 1 FROM ap_home_suppression WHERE owner_user_id=1 AND actor_id='https://mkultra.monster/users/example' FOR UPDATE");
$check($exempt() === 503, 'multiple pages and locked owner preserved');
$writer->rollBack();
putenv('VAAK_RUST_HOME_SUPPRESSION_PRUNE=0');
$check($exempt() === null && ap_maintain_cache_prune($db, $now, false, 'home-exempt-prune') === 1, 'disabled worker uses PDO');
putenv('VAAK_RUST_HOME_SUPPRESSION_PRUNE=1');
$check($exempt() === 0 && (int)$db->query('SELECT count(*) FROM ap_home_suppression WHERE owner_user_id=5')->fetchColumn() === 3, 'similar handles and hosts remain');
$db->exec('CREATE TEMP TABLE ap_home_suppression (LIKE public.ap_home_suppression)');
$check($native() === null, 'refuse shadow relation');
$db->exec('DROP TABLE pg_temp.ap_home_suppression');
$seed(501);
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'fixture interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON ap_home_suppression FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === 1, 'no fallback replay after first page commit');
$check($native() === 1, 'later recovery');
$seed(501);
$db->beginTransaction();
$check($native() === null && $apply() === 501, 'respect caller transaction');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === 501 && $dry() === 0, 'missing worker fallback');
echo "PostgreSQL Home suppression cleanup PASS\n";
