<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('PROJECTION_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_projection_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$now = 1706659200; // 30 days after 2024-01-01 UTC.
$command = 'notification-projection-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command);
$db->exec(file_get_contents(dirname(__DIR__) . '/migrations/20260929_notification_projection_postgres.sql'));
foreach (vaak_migrate_cpu_index_statements('idx_ap_notif_projection_updated','create') as $sql) $db->exec($sql);
$db->exec(<<<'SQL'
CREATE TABLE mentions (id integer PRIMARY KEY);
CREATE TABLE events (id integer PRIMARY KEY);
INSERT INTO mentions VALUES (1);
INSERT INTO events VALUES (1);
INSERT INTO ap_notification_projection
    (owner_user_id, notification_id, notification_type, payload_json, created_at, updated_at)
VALUES
    (1,'same','mention','{}','2021-01-01','2023-12-31T23:59:59+00:00'),
    (2,'same','mention','{}','2021-01-01','2024-01-01T00:00:00+00:00'),
    (1,'fresh','mention','{}','2021-01-01','2024-01-01T00:00:01+00:00'),
    (3,'busy','mention','{}','2021-01-01','2023-01-01T00:00:00+00:00');
SQL);
$seed = static function (int $n) use ($db) {
    $db->exec("INSERT INTO ap_notification_projection
        (owner_user_id, notification_id, notification_type, payload_json, created_at, updated_at)
        SELECT 4,i::text,'mention','{}','2021-01-01','2023-12-01T00:00:00+00:00' FROM generate_series(1,$n) i");
};
$seed(10000);
$check($dry() === 10002, 'dry run counts entire backlog');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE ap_notification_projection SET updated_at='2024-01-02T00:00:00+00:00' WHERE owner_user_id=3");
$check($native() === 10000 && $dry() === 2, 'bounded pages');
$check($native() === 1 && $dry() === 1, 'skip active refresh');
putenv('VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE=0');
$check($apply() === 0 && $dry() === 1, 'rollback also skips locked rows');
putenv('VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE=1');
$writer->commit();
$check($native() === 0, 'idempotent');
$check($db->query("SELECT owner_user_id || '/' || notification_id FROM ap_notification_projection ORDER BY owner_user_id")
    ->fetchAll(PDO::FETCH_COLUMN) === ['1/fresh','2/same','3/busy'], 'owner, exact cutoff and updated_at');
$db->exec('CREATE TEMP TABLE ap_notification_projection (LIKE public.ap_notification_projection)');
$check($native() === null, 'reject private table mismatch');
$db->exec('DROP TABLE pg_temp.ap_notification_projection');
$seed(501);
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected projection interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON ap_notification_projection FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === 1, 'no PHP replay after partial commit');
$check($native() === 1, 'next run completes remaining work');
$seed(501);
$db->beginTransaction();
$check($native() === null && $apply() === 501, 'caller transaction retained');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === 501 && $dry() === 0, 'unavailable worker fallback');
$check((int)$db->query('SELECT count(*) FROM mentions CROSS JOIN events')->fetchColumn() === 1, 'sources retained');
echo "PostgreSQL notification projection cleanup PASS\n";
