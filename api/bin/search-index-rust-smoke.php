<?php
declare(strict_types=1);

// Opt in with a fresh loopback PostgreSQL database. No production bootstrap.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('SEARCH_INDEX_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_search_index_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Disposable database and worker required');
}
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_SEARCH_INDEX=1');
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if ($db->query("SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace")->fetchColumn() != 0) {
    throw new RuntimeException('Expected empty fixture');
}
require __DIR__.'/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-db.php', ['ap_fix_utf8']);
require dirname(__DIR__).'/ap-search-fts.php';
require dirname(__DIR__).'/ap-maintain-cache.php';
function ap_db(): PDO { return $GLOBALS['db']; }
$checks = 0;
function check_index(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function cursor_value(): ?string { return ap_search_fts_meta_get('event_index_id'); }
function event_docs(): array
{
    return ap_db()->query("SELECT source_pk, object_id, created_at, body FROM ap_search_docs
        WHERE source='event' ORDER BY source_pk")->fetchAll();
}
ap_search_fts_migrate($db);
$db->exec("CREATE TABLE events (id bigint PRIMARY KEY, type text, action_taken text,
    summary text, spoiler_text text, object_id text, created_at text);
    INSERT INTO events SELECT n,'Create','log','entry '||n,NULL,'https://example.test/'||n||'///','2026-12-25'
        FROM generate_series(1,105) n;
    UPDATE events SET summary=' #Tea #TEA &amp; #ΟΣ #猫  ', spoiler_text='CW',type='QuotePost',action_taken='compose' WHERE id=1;
    UPDATE events SET summary='cafÃ©',object_id=NULL,type='Update',action_taken='local_observe' WHERE id=2;
    UPDATE events SET summary=repeat('🍵',8000)||'#outside',object_id='',type='Announce' WHERE id=3;
    UPDATE events SET summary='&#32; ',type='Quote',action_taken='local_fav_update' WHERE id=101;
    UPDATE events SET summary='&quot;hello&quot; #123 #123 #x_y' WHERE id=102;
    INSERT INTO events(id,type,action_taken,summary) VALUES
        (106,'Create','deleted','hidden'),(107,'Delete','log','gone'),(108,'Create','log',''),(109,'Create','log',NULL);
    INSERT INTO ap_search_meta VALUES ('backfill_event_id','42');
    INSERT INTO ap_search_docs(source,source_pk,created_at,body) VALUES ('mention',101,'old','keep me');
    CREATE FUNCTION stop_index() RETURNS trigger LANGUAGE plpgsql AS
        'BEGIN RAISE EXCEPTION ''expected interruption''; END';
    CREATE TRIGGER fail_doc BEFORE INSERT ON ap_search_docs FOR EACH ROW
        WHEN (NEW.source_pk=103) EXECUTE FUNCTION stop_index()");
check_index(ap_search_fts_index_native($db, 100, 2) === 100, 'report only committed first batch');
check_index(cursor_value() === '100' && count(event_docs()) === 100, 'failed document rolls back batch');
$db->exec("DROP TRIGGER fail_doc ON ap_search_docs;
    INSERT INTO ap_search_docs(source,source_pk,created_at,body) VALUES ('event',101,'old','stale');
    CREATE TRIGGER fail_cursor BEFORE UPDATE ON ap_search_meta FOR EACH ROW
        WHEN (NEW.key='event_index_id') EXECUTE FUNCTION stop_index()");
$before = event_docs();
check_index(ap_search_fts_catch_up_events() === 0 && cursor_value() === '100' && event_docs() === $before,
    'failed cursor rolls back inserts and empty-body deletion');
putenv('VAAK_RUST_SEARCH_INDEX=0');
check_index(ap_search_fts_catch_up_events() === 0 && cursor_value() === '100' && event_docs() === $before,
    'fallback cursor failure rolls back');
putenv('VAAK_RUST_SEARCH_INDEX=1');
$db->exec('DROP TRIGGER fail_cursor ON ap_search_meta; CREATE TEMP TABLE events (LIKE public.events)');
check_index(ap_search_fts_catch_up_events() === 0 && cursor_value() === '100', 'reject mismatched source');
$db->exec('DROP TABLE pg_temp.events');
$writer = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'));
$writer->beginTransaction();
$writer->query("SELECT value FROM ap_search_meta WHERE key='event_index_id' FOR UPDATE")->fetchAll();
try {
    check_index(ap_search_fts_index_native($db,100,1) === 0 && cursor_value() === '100', 'busy cursor times out safely');
} finally {
    $writer->rollBack();
}
check_index(ap_search_fts_index_native($db,100,1) === 5 && cursor_value() === '105', 'resume from committed row');
check_index(ap_search_fts_catch_up_events() === 0, 'idempotent, excluded events skipped');
$native = event_docs();
check_index(count($native) === 104 && $native[0]['object_id'] === 'https://example.test/1', 'empty deleted and URL trimmed');
check_index(ap_search_fts_meta_get('backfill_event_id') === '42'
    && $db->query("SELECT body FROM ap_search_docs WHERE source='mention'")->fetchColumn() === 'keep me',
    'independent backfill cursor and source');
$db->exec("DELETE FROM ap_search_docs WHERE source='event'");
foreach ($db->query('SELECT * FROM events WHERE id<=105 ORDER BY id')->fetchAll() as $row) {
    ap_search_fts_index_event_row($row);
}
check_index(event_docs() === $native, 'exact live PHP normalization and document parity');
$db->exec("UPDATE ap_search_meta SET value='999999999999999999999999' WHERE key='event_index_id';
    DELETE FROM ap_search_docs WHERE source='event'");
check_index(ap_search_fts_index_native($db,1,1) === 100 && cursor_value() === '100', 'invalid cursor recovers with minimum batch');
$db->exec("CREATE TRIGGER fail_doc BEFORE INSERT ON ap_search_docs FOR EACH ROW
        WHEN (NEW.source_pk=103) EXECUTE FUNCTION stop_index()");
$worker = getenv('VAAK_WORKER_BIN');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
check_index(ap_search_fts_catch_up_events() === 0 && cursor_value() === '100' && count(event_docs()) === 100,
    'missing worker fallback write failure');
$db->exec('DROP TRIGGER fail_doc ON ap_search_docs');
$db->beginTransaction();
check_index(ap_search_fts_catch_up_events() === 5 && event_docs() === $native, 'caller transaction');
$db->rollBack();
check_index(cursor_value() === '100' && count(event_docs()) === 100, 'caller rollback');
check_index(ap_search_fts_catch_up_events() === 5 && event_docs() === $native, 'missing worker recovery');
putenv('VAAK_WORKER_BIN='.$worker);
$db->exec("INSERT INTO events SELECT n,'Create','log','batch #Search',NULL,NULL,'2026-12-25'
    FROM generate_series(110,1610) n");
check_index(ap_search_fts_index_native($db,1500,1) === 1500 && cursor_value() === '1609',
    'scheduled batch size counts eligible events across gaps');
check_index(ap_search_fts_catch_up_events(1500,40) === 1 && cursor_value() === '1610',
    'scheduled pass resumes at next eligible event');
check_index((int) $db->query("SELECT count(*) FROM ap_search_docs WHERE source='event'
    AND body_tsv @@ to_tsquery('simple','batch')")->fetchColumn() === 1501, 'generated Search vectors');
echo "Search index PASS ($checks checks)\n";
