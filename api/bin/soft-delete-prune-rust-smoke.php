<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$dsn = getenv('SOFT_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_soft_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_SOFT_DELETE_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$writer = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$binary = getenv('VAAK_WORKER_BIN');
foreach (['deleted-mentions-prune'=>'mentions', 'deleted-dms-prune'=>'direct_messages'] as $command=>$table) {
    $days = $table === 'mentions' ? 7 : 180;
    $now = 1704067200 + $days * 86400;
    $dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command, $days);
    $apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command, $days);
    $native = static fn () => ap_maintain_cache_prune_native($db, $now, $command, $days);
    $id = $table === 'mentions' ? 'SERIAL' : 'BIGSERIAL';
    // No content column. An archival or rendering query would fail this fixture.
    $db->exec("CREATE TABLE $table (id $id PRIMARY KEY, owner_user_id bigint, object_id text,
        created_at text DEFAULT '2010-01-01', deleted_at text)");
    foreach (vaak_migrate_cpu_index_statements("idx_{$table}_deleted_retention", 'create') as $sql) $db->exec($sql);
    $db->exec("INSERT INTO $table (owner_user_id, object_id, deleted_at) VALUES
        (1,'shared','2023-12-31T23:59:59+00:00'),(2,'shared',NULL),
        (1,'exact','2024-01-01T00:00:00+00:00'),(2,'recent','2024-01-01T00:00:01+00:00'),
        (3,'restoring','2020-01-01')");
    $seed = static function (int $n) use ($db, $table): void {
        $db->exec("INSERT INTO $table(owner_user_id, object_id, deleted_at)
            SELECT 4,i::text,'2023-11-01' FROM generate_series(1,$n) i");
    };
    $seed(10000);
    $check($dry() === 10002, "$table dry run");
    $writer->beginTransaction();
    $writer->exec("UPDATE $table SET deleted_at=NULL WHERE object_id='restoring'");
    $check($native() === 10001 && $dry() === 1, "$table backlog and concurrent restore");
    putenv('VAAK_RUST_SOFT_DELETE_PRUNE=0');
    $check($native() === null && $apply() === 0 && $dry() === 1, "$table disabled worker skips busy row");
    putenv('VAAK_RUST_SOFT_DELETE_PRUNE=1');
    $writer->commit();
    $check($native() === 0 && $db->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) === [2,3,4,5],
        "$table keeps live, restored, exact boundary and recent rows");
    $db->exec("CREATE TEMP TABLE $table (LIKE public.$table)");
    $check($native() === null, "$table worker refuses shadow relation");
    $db->exec("DROP TABLE pg_temp.$table");
    $seed(501);
    // Insert a backdated row after the first page, then interrupt page two.
    $db->exec("CREATE SEQUENCE {$table}_pages;
        CREATE FUNCTION {$table}_interrupt() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            CASE nextval('{$table}_pages')
                WHEN 1 THEN INSERT INTO $table(object_id, deleted_at) VALUES ('late','2020-01-01');
                WHEN 2 THEN RAISE EXCEPTION 'expected interruption';
                ELSE NULL;
            END CASE;
            RETURN NULL;
        END \$\$;
        CREATE TRIGGER interrupt BEFORE DELETE ON $table FOR EACH STATEMENT EXECUTE FUNCTION {$table}_interrupt()");
    $failed = false;
    try {
        $apply();
    } catch (RuntimeException $e) {
        $failed = str_contains($e->getMessage(), 'stopped without result');
    }
    $check($failed && $dry() === 2, "$table no replay after commit");
    $check($native() === 2 && $dry() === 0, "$table recovers on next run");
    $db->exec("ALTER SEQUENCE {$table}_pages RESTART WITH 1");
    $db->exec("CREATE OR REPLACE FUNCTION {$table}_interrupt() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            IF nextval('{$table}_pages')=1 THEN
                INSERT INTO $table(object_id, deleted_at) VALUES ('late','2020-01-01');
            END IF;
            RETURN NULL;
        END \$\$");
    $seed(501);
    $check($native() === 501 && $dry() === 1, "$table new IDs deferred");
    $db->beginTransaction();
    $check($native() === null && $apply() === 1, "$table caller owns transaction");
    $db->rollBack();
    putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
    $check($apply() === 1 && $dry() === 0, "$table missing worker fallback");
    putenv("VAAK_WORKER_BIN=$binary");
    echo "$table PostgreSQL retention PASS\n";
}
