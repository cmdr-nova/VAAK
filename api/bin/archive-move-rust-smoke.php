<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('ARCHIVE_MOVE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_move_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_ARCHIVE_MOVE=1');
define('AP_MAINTAIN_LIB_ONLY', true);
require dirname(__DIR__) . '/ap-maintain.php';
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$now = 1704672000; // Seven days after January 1 UTC.
$move = static fn ($table, $dry=false) => ap_maintain_move_archive($db, $table, $now, 7, $dry);
$count = static fn ($table) => (int)$db->query("SELECT count(*) FROM $table")->fetchColumn();
ap_maintain_ensure_cold_archive($db, true);
$db->exec(<<<'SQL'
CREATE TABLE events (id bigserial PRIMARY KEY, actor_id text, created_at text NOT NULL, summary text);
CREATE TABLE bsky_actor_refresh_queue (owner_user_id int, actor_ref text, status text, queued_at text,
    PRIMARY KEY(owner_user_id,actor_ref));
INSERT INTO bsky_actor_refresh_queue VALUES
 (1,'did:plc:test','failed','2023'),(2,'did:plc:test','failed','2023'),
 (3,'did:plc:test','pending','2023'),(4,'did:plc:test','succeeded','2023');
INSERT INTO events(actor_id,created_at,summary) VALUES
 ('https://mkultra.monster/users/local_user','2022','local'),
 ('https://other.test/users/local_user','2024-01-01T00:00:00+00:00','exact'),
 (NULL,'2023','locked'),(NULL,'2023','null actor');
CREATE TABLE copy_audit (pid integer);
CREATE FUNCTION audit_insert() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN INSERT INTO copy_audit VALUES (pg_backend_pid()); RETURN NEW; END $$;
CREATE TRIGGER audit_insert AFTER INSERT ON ap_cold_archive FOR EACH ROW EXECUTE FUNCTION audit_insert();
SQL);
foreach (['ap_publish_delivery_queue','ap_fanout_delivery_queue','ap_media_warm_queue'] as $table) {
    $db->exec("CREATE TABLE $table (id bigserial PRIMARY KEY,status text,updated_at text,detail text);
        INSERT INTO $table (status,updated_at,detail) VALUES
        ('failed','2023','é / 本'),('succeeded','2023',NULL),('pending','2023',NULL),
        ('resolved','2023',NULL),('failed','2024-01-01T00:00:00+00:00',NULL)");
    $expected = $table === 'ap_fanout_delivery_queue' ? 3 : 2;
    $check($move($table,true)['deleted'] === $expected && $count($table) === 5, 'dry count '.$table);
    $check($move($table) === ['deleted'=>$expected,'conflicts'=>0], 'terminal policy '.$table);
    $check($count($table) === 5-$expected, 'sources '.$table);
    $check($db->query("SELECT payload_json::jsonb->>'detail' FROM ap_cold_archive WHERE source_table='$table'")->fetchAll(PDO::FETCH_COLUMN)
        === ['é / 本'], 'failed payload only');
}
$actor = 'bsky_actor_refresh_queue';
$check($move($actor)['deleted'] === 3 && $count($actor) === 1, 'composite key');
$db->exec("INSERT INTO bsky_actor_refresh_queue VALUES
 (1,'did:plc:test','failed','2023'), (2,'did:plc:test','failed','2022')");
$check($move($actor) === ['deleted'=>1,'conflicts'=>1], 'exact retry vs changed failure');
$check($db->query("SELECT owner_user_id FROM bsky_actor_refresh_queue ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) === [2,3], 'correct owners');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE events SET actor_id='https://mkultra.monster/users/kept' WHERE id=3");
$check($move('events')['deleted'] === 1, 'null actor retained in archive while lock is skipped');
$writer->commit();
$check($move('events')['deleted'] === 0 && $count('events') === 3, 'local actors and cutoff retained');
$check($count('ap_cold_archive') === 6 && $db->query('SELECT bool_and(pid<>pg_backend_pid()) FROM copy_audit')->fetchColumn(),
    'real Rust connection made all copies');
$db->exec(<<<'SQL'
INSERT INTO events(created_at,summary) SELECT '2023',i::text FROM generate_series(1,251) i;
CREATE FUNCTION stop_copy() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.source_id='255' THEN RAISE EXCEPTION 'expected archive interruption'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER stop_copy BEFORE INSERT ON ap_cold_archive FOR EACH ROW EXECUTE FUNCTION stop_copy();
SQL);
$mustFail = static function () use ($move, $check) {
    try { $move('events'); } catch (RuntimeException $e) {
        $check(str_contains($e->getMessage(), 'stopped without result'), 'post-handshake failure');
        return;
    }
    throw new RuntimeException('unexpected success');
};
$mustFail();
$check($count('events') === 4 && $count('ap_cold_archive') === 256, 'second page failed without replay');
$db->exec('DROP TRIGGER stop_copy ON ap_cold_archive');
$db->exec(<<<'SQL'
CREATE FUNCTION skip_row() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NULL; END $$;
CREATE TRIGGER skip_copy BEFORE INSERT ON ap_cold_archive FOR EACH ROW EXECUTE FUNCTION skip_row();
SQL);
$mustFail();
$check($count('events') === 4, 'silently suppressed copy keeps source');
$db->exec('DROP TRIGGER skip_copy ON ap_cold_archive;
    CREATE TRIGGER skip_delete BEFORE DELETE ON events FOR EACH ROW EXECUTE FUNCTION skip_row()');
$mustFail();
$check($count('events') === 4 && $count('ap_cold_archive') === 256, 'suppressed delete rolls back copy');
$db->exec('DROP TRIGGER skip_delete ON events');
$db->beginTransaction();
$check($move('events')['deleted'] === 1 && $count('events') === 3, 'caller transaction');
$db->rollBack();
$check($move('events')['deleted'] === 1 && $move('events')['deleted'] === 0, 'retry then idle');
$db->exec("INSERT INTO events(created_at) VALUES ('2023'); CREATE TEMP TABLE ap_cold_archive (LIKE public.ap_cold_archive INCLUDING ALL)");
try {
    $move('events');
    throw new RuntimeException('private archive accepted');
} catch (RuntimeException $e) {
    $check($e->getMessage() === 'Permanent archive relations required' && $count('events') === 4, 'private archive refused');
}
$db->exec('DROP TABLE pg_temp.ap_cold_archive');
putenv('VAAK_RUST_ARCHIVE_MOVE=0');
$db->exec('CREATE TRIGGER skip_copy BEFORE INSERT ON ap_cold_archive FOR EACH ROW EXECUTE FUNCTION skip_row()');
$db->beginTransaction();
try {
    $move('events');
    throw new RuntimeException('PDO ignored missing copy');
} catch (RuntimeException $e) {
    $check($e->getMessage() === 'Missing archive copy' && $db->inTransaction() && $count('events') === 4, 'PDO savepoint');
}
$db->commit();
$db->exec('DROP TRIGGER skip_copy ON ap_cold_archive');
$check($move($actor) === ['deleted'=>0,'conflicts'=>1], 'PDO keeps conflicting composite source');
putenv('VAAK_RUST_ARCHIVE_MOVE=1');
// A retained conflict before the page boundary must not stall keyset paging.
$db->exec("INSERT INTO bsky_actor_refresh_queue SELECT 5,'did:plc:'||i,'failed','2023' FROM generate_series(1,501) i");
$check($move($actor) === ['deleted'=>501,'conflicts'=>1], 'worker advances across composite pages');
$db->exec("INSERT INTO bsky_actor_refresh_queue SELECT 6,'did:plc:'||i,'failed','2023' FROM generate_series(1,251) i");
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($move('events')['deleted'] === 1 && $count('events') === 3, 'missing executable uses PDO');
$check($move($actor) === ['deleted'=>251,'conflicts'=>1] && $count($actor) === 2, 'PDO advances past composite conflict');
echo "PostgreSQL atomic archive move PASS\n";
