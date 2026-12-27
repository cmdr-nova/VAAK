<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('ARCHIVE_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_archive_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_COLD_ARCHIVE_PRUNE=1');
define('AP_MAINTAIN_LIB_ONLY', true);
require dirname(__DIR__) . '/ap-maintain.php';
require_once dirname(__DIR__) . '/ap-maintain-cache.php';
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
ap_maintain_ensure_cold_archive($db, true);
foreach (vaak_migrate_cpu_index_statements('idx_ap_cold_archive_archived','create') as $sql) $db->exec($sql);
$days = 137;
$now = 1704067200 + $days * 86400;
$command = 'cold-archive-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command, $days);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command, $days);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command, $days);
$db->exec(<<<'SQL'
CREATE TABLE events (id bigint PRIMARY KEY);
INSERT INTO events VALUES (1);
INSERT INTO ap_cold_archive (source_table,source_id,occurred_at,payload_json,archived_at) VALUES
 ('events','1','2020-01-01','{}','2023-12-31T23:59:59+00:00'),
 ('ap_media_warm_queue','1','2020-01-01','{}','2024-01-01T00:00:00+00:00'),
 ('events','recent','2018-01-01','{}','2024-01-01T00:00:01+00:00'),
 ('events','busy','2019-01-01','{}','2023-01-01');
CREATE FUNCTION late_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO ap_cold_archive (source_table,source_id,occurred_at,payload_json,archived_at)
      VALUES ('events','late','2018-01-01','{}','2023-01-01') ON CONFLICT DO NOTHING;
    RETURN NULL;
END $$;
CREATE TRIGGER late_insert AFTER DELETE ON ap_cold_archive FOR EACH STATEMENT EXECUTE FUNCTION late_insert();
SQL);
$seed = static function (int $n) use ($db) {
    $db->exec("INSERT INTO ap_cold_archive (source_table,source_id,occurred_at,payload_json,archived_at)
        SELECT 'events','bulk'||i,'2020-01-01','{}','2023-02-01' FROM generate_series(1,$n) i");
};
$seed(10000);
$check($dry() === 10002, 'dry count');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE ap_cold_archive SET archived_at='2024-02-01' WHERE source_id='busy'");
$check($native() === 10001 && $dry() === 2, 'skip locked refresh and late backdated insert beyond the cache cap');
$writer->commit();
$db->exec('DROP TRIGGER late_insert ON ap_cold_archive');
$check($native() === 1 && $native() === 0, 'next run consumes late insert exactly once');
$check($db->query('SELECT source_id FROM ap_cold_archive ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    === ['1','recent','busy'], 'exact boundary, refreshed row and recent copy of an old event');
$check((int)$db->query('SELECT count(*) FROM events')->fetchColumn() === 1, 'live source intact');
$db->exec('CREATE TEMP TABLE ap_cold_archive (LIKE public.ap_cold_archive)');
$check($native() === null, 'private relation refused');
$db->exec('DROP TABLE pg_temp.ap_cold_archive');
$seed(501);
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected archive interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON ap_cold_archive FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === 1 && $native() === 1, 'no PHP replay after partial commit, retry succeeds');
$seed(501);
$db->beginTransaction();
$check($native() === null && $apply() === 501, 'preserve caller transaction');
$db->rollBack();
putenv('VAAK_RUST_COLD_ARCHIVE_PRUNE=0');
$check($apply() === 501, 'opt-out uses PDO');
$seed(501);
putenv('VAAK_RUST_COLD_ARCHIVE_PRUNE=1');
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === 501 && $dry() === 0, 'missing worker uses PDO');
echo "PostgreSQL cold archive expiry PASS\n";
