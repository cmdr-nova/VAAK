<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('ASK_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_ask_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_ASK_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$now = 1704240000; // 2 days after 2024-01-01 UTC.
$command = 'ask-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command);
$db->exec(file_get_contents(dirname(__DIR__) . '/migrations/20260929_wafrn_asks_postgres.sql'));
foreach (vaak_migrate_cpu_index_statements('idx_ap_asks_unanswered_created','create') as $sql) $db->exec($sql);
$db->exec(<<<'SQL'
INSERT INTO ap_asks (ask_id, question, asked_actor, owner_user_id, answered, created_at, updated_at)
VALUES
    ('old','private','one',1,0,'2023-12-31T23:59:59+00:00','2024-01-02'),
    ('exact','private','two',2,0,'2024-01-01T00:00:00+00:00','2024-01-01'),
    ('fresh','private','one',1,0,'2024-01-01T00:00:01+00:00','2024-01-01'),
    ('answered','private','one',1,1,'2022-01-01','2022-01-02'),
    ('busy','private','two',2,0,'2023-01-01','2023-01-01');
SQL);
$seed = static function (int $n) use ($db) {
    $db->exec("INSERT INTO ap_asks (ask_id, question, asked_actor, created_at, updated_at)
        SELECT i::text,'private','one','2023-12-01','2023-12-01' FROM generate_series(1,$n) i");
};
$seed(10000);
$check($dry() === 10002, 'dry run counts entire backlog');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE ap_asks SET answered=1 WHERE ask_id='busy'");
$check($native() === 10001 && $dry() === 1, 'drain beyond cache cap and skip concurrent answer');
putenv('VAAK_RUST_ASK_PRUNE=0');
$check($apply() === 0 && $dry() === 1, 'fallback skips locked answer');
putenv('VAAK_RUST_ASK_PRUNE=1');
$writer->commit();
$check($native() === 0, 'idempotent');
$check($db->query('SELECT ask_id FROM ap_asks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    === ['exact','fresh','answered','busy'], 'exact boundary and both owners retain answers');
$db->exec('CREATE TEMP TABLE ap_asks (LIKE public.ap_asks)');
$check($native() === null, 'reject private table mismatch');
$db->exec('DROP TABLE pg_temp.ap_asks');
$seed(501);
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected ask interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON ap_asks FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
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
echo "PostgreSQL unanswered Ask cleanup PASS\n";
