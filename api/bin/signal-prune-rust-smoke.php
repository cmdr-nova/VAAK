<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('SIGNAL_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_signal_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_SIGNAL_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$db->exec("SET lock_timeout='2500ms'");
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$now = 1711843200; // 90 days after 2024-01-01 UTC.
$command = 'signal-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command);
require dirname(__DIR__) . '/ap-signals.php';
$migration = file_get_contents(dirname(__DIR__) . '/migrations/20260921_user_signals_postgres.sql');
foreach (vaak_migrate_sql_statements($migration) as $sql) {
    if (str_starts_with($sql, 'CREATE ')) $db->exec($sql);
}
foreach (vaak_migrate_cpu_index_statements('idx_ap_user_signals_created','create') as $sql) $db->exec($sql);
$seed = static function (int $n) use ($db) {
    $db->exec("INSERT INTO ap_user_signals (owner_user_id,platform,signal_type,target_key,created_at)
        SELECT 7,'fedi','impression',i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,$n) i");
};
$insert = $db->prepare('INSERT INTO ap_user_signals
    (owner_user_id,platform,signal_type,target_key,weight,metadata_json,created_at) VALUES (?,?,?,?,?,?,?)');
foreach ([
    [7,'fedi','like',1,90*86400+1], [7,'fedi','like',1,90*86400],
    [8,'bsky','like',1,90*86400+1], [8,'bsky','like',1,90*86400-1],
    [8,'fedi','like',-1,120], [7,'bsky','dwell',2,14*86400],
    [7,'bsky','click',1,15*86400], [7,'fedi','impression',1,100*86400],
] as [$owner,$platform,$kind,$weight,$age]) {
    $insert->execute([$owner,$platform,$kind,'shared',$weight,'{"target_actor":"https://actor.test/u"}',gmdate('c',$now-$age)]);
}
$seed(10001);
$scores = static fn () => [ap_signal_suggestion_scores($db,7,$now), ap_signal_suggestion_scores($db,8,$now)];
$before = $scores();
$check($before[0] && $before[1] && $dry() === 10004, 'full dry count and scoring');
$writer = $open();
$writer->beginTransaction();
$writer->exec('SELECT id FROM ap_user_signals WHERE id=8 FOR UPDATE');
// A backdated import arriving during the pass must wait for the next run.
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION inject_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 1 THEN
        INSERT INTO ap_user_signals (owner_user_id,platform,signal_type,target_key,created_at)
        VALUES (9,'fedi','click','late','2023-12-31T00:00:00+00:00');
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER inject_history AFTER DELETE ON ap_user_signals FOR EACH STATEMENT EXECUTE FUNCTION inject_history();
SQL);
$check($native() === 10003 && $dry() === 2, 'no cache cap, skips lock and late insert');
$check((int)$db->query('SELECT last_value FROM pages')->fetchColumn() === 21, '500-row pages');
putenv('VAAK_RUST_SIGNAL_PRUNE=0');
$check($apply() === 1 && $dry() === 1, 'fallback skips locked history');
putenv('VAAK_RUST_SIGNAL_PRUNE=1');
$writer->commit();
// DROP TRIGGER requires an exclusive table lock, so release the test writer first.
$db->exec('DROP TRIGGER inject_history ON ap_user_signals');
$check($native() === 1 && $native() === 0, 'retry and idempotence');
$check($db->query('SELECT id::text FROM ap_user_signals ORDER BY id::bigint')->fetchAll(PDO::FETCH_COLUMN)
    === ['2','4','5','6','7'], 'exact boundary, owners, undo, passive retention');
$check($scores() === $before, 'scores and decay unchanged');
$db->exec('CREATE TEMP TABLE ap_user_signals (LIKE public.ap_user_signals)');
$check($native() === null, 'private table refused');
$db->exec('DROP TABLE pg_temp.ap_user_signals');
$seed(501);
$db->exec(<<<'SQL'
ALTER SEQUENCE pages RESTART;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected signal interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON ap_user_signals FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === 1, 'failed page rolled back without PHP replay');
$check($native() === 1, 'later retry');
$seed(10001);
$db->beginTransaction();
$check($native() === null && $apply() === 10001, 'caller retains transaction');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === 10001 && $dry() === 0 && $scores() === $before, 'worker unavailable');
echo "PostgreSQL signal cleanup PASS\n";
