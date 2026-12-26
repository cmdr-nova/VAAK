<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('EMOJI_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_emoji_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_EMOJI_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$now = 1706659200; // 30 days after 2024-01-01 UTC
$dry = static fn () => ap_maintain_emoji_prune($db,$now,30,true);
$native = static fn () => ap_maintain_emoji_prune_native($db,$now,30);
$apply = static fn () => ap_maintain_emoji_prune($db,$now,30,false);
$db->exec(<<<'SQL'
CREATE TABLE remote_custom_emojis (host text, shortcode text, updated_at text NOT NULL, PRIMARY KEY(host,shortcode));
CREATE TABLE remote_emoji_host_meta (host text PRIMARY KEY, fetched_at text NOT NULL);
INSERT INTO remote_custom_emojis VALUES
    ('one.test','wave','2023-12-31T23:59:59+00:00'),
    ('one.test','keep','2024-01-01T00:00:00+00:00'),
    ('did:plc:two','wave','2024-01-01T00:00:01+00:00'),
    ('busy.test','wave','2023-01-01T00:00:00+00:00');
INSERT INTO remote_emoji_host_meta VALUES
    ('one.test','2024-01-01T00:00:00+00:00'),
    ('did:plc:two','2023-12-31T23:59:59+00:00'),
    ('busy.test','2023-01-01T00:00:00+00:00');
INSERT INTO remote_custom_emojis SELECT 'huge.test',i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,10000) i;
INSERT INTO remote_emoji_host_meta SELECT i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,10002) i;
SQL);
foreach (['idx_remote_custom_emojis_updated_at','idx_remote_emoji_host_meta_fetched_at'] as $name) {
    foreach (vaak_migrate_cpu_index_statements($name,'create') as $sql) $db->exec($sql);
}
$check($dry() === [10002,10004], 'full dry counts');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE remote_custom_emojis SET updated_at='2024-01-02T00:00:00+00:00' WHERE host='busy.test';
    UPDATE remote_emoji_host_meta SET fetched_at='2024-01-02T00:00:00+00:00' WHERE host='busy.test'");
$check($native() === [10000,10000] && $dry() === [2,4], 'independent limits');
$check($native() === [1,3] && $dry() === [1,1], 'locked refresh skipped');
putenv('VAAK_RUST_EMOJI_PRUNE=0');
$check($apply() === [0,0] && $dry() === [1,1], 'rollback skips locks');
putenv('VAAK_RUST_EMOJI_PRUNE=1');
$writer->commit();
$check($native() === [0,0], 'idempotent');
$check($db->query("SELECT host || '/' || shortcode FROM remote_custom_emojis ORDER BY host")->fetchAll(PDO::FETCH_COLUMN)
    === ['busy.test/wave','did:plc:two/wave','one.test/keep'], 'host plus shortcode isolation');
$check($db->query("SELECT host FROM remote_emoji_host_meta ORDER BY host")->fetchAll(PDO::FETCH_COLUMN)
    === ['busy.test','one.test'], 'independent host expiry');
$db->exec('CREATE TEMP TABLE remote_emoji_host_meta (LIKE public.remote_emoji_host_meta)');
$check($native() === null, 'mismatched metadata refused before handshake');
$db->exec('DROP TABLE pg_temp.remote_emoji_host_meta');
$db->exec(<<<'SQL'
INSERT INTO remote_custom_emojis SELECT 'batch.test',i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,501) i;
INSERT INTO remote_emoji_host_meta SELECT i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,501) i;
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected emoji interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON remote_emoji_host_meta FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === [1,1], 'both second pages rolled back without replay');
$check($native() === [1,1], 'later retry');
$db->exec("INSERT INTO remote_custom_emojis VALUES ('old.test','wave','2023-12-01T00:00:00+00:00');
    INSERT INTO remote_emoji_host_meta SELECT i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,502) i");
$db->beginTransaction();
$check($native() === null && $apply() === [1,502], 'caller transaction retained');
$db->rollBack();
$check($native() === [1,502], 'metadata continues after short emoji page');
$db->exec("INSERT INTO remote_custom_emojis SELECT 'batch.test',i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,501) i");
$check($native() === [501,0], 'emoji continues after empty metadata page');
$db->exec("INSERT INTO remote_custom_emojis VALUES ('old.test','wave','2023-12-01T00:00:00+00:00');
    INSERT INTO remote_emoji_host_meta SELECT i::text,'2023-12-01T00:00:00+00:00' FROM generate_series(1,502) i");
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === [1,502] && $dry() === [0,0], 'missing worker fallback');
echo "PostgreSQL remote emoji cleanup PASS\n";
