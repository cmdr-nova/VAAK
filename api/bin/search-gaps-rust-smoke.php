<?php
declare(strict_types=1);

// Opt in with a fresh loopback PostgreSQL database. No production bootstrap.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('SEARCH_GAPS_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_search_gaps_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Disposable database and worker required');
}
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_SEARCH_GAPS=1');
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
function check_gap(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function docs(): array {
    return ap_db()->query("SELECT source_pk FROM ap_search_docs WHERE source='event' ORDER BY source_pk")
        ->fetchAll(PDO::FETCH_COLUMN);
}
function gap_cli(bool $preview): string {
    $command = [PHP_BINARY, dirname(__DIR__).'/ap-maintain.php', '--search-gaps-only'];
    if ($preview) $command[] = '--dry-run';
    $p = proc_open($command, [STDIN, ['pipe','w'], STDERR], $pipes);
    $line = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check_gap(proc_close($p) === 0, 'maintenance CLI exit');
    return $line;
}
ap_search_fts_migrate($db);
$db->exec("CREATE TABLE events(id bigint PRIMARY KEY, visibility text, type text, action_taken text,
    summary text, spoiler_text text, object_id text, created_at text);
    CREATE INDEX object_key ON events(rtrim(object_id,'/'),id DESC);
    CREATE TABLE mentions(object_id text,deleted_at text);
    CREATE TABLE masto_statuses(note_id text PRIMARY KEY,visibility text);
    CREATE TABLE outbox_notes(id text PRIMARY KEY,visibility text);
    INSERT INTO events SELECT n,'public','Create','log','tea &amp; #Tea','CW','https://e.test/'||n||'/','2026-12-25'
        FROM generate_series(1,20) n WHERE n<>2;
    INSERT INTO ap_search_meta VALUES ('event_index_id','19'),('backfill_event_id','7');
    INSERT INTO ap_search_docs(source,source_pk,created_at,body) VALUES ('event',3,'old','preserve'),('mention',1,'old','keep');
    UPDATE events SET visibility='private' WHERE id=4;
    UPDATE events SET visibility='direct' WHERE id=5;
    UPDATE events SET visibility='unlisted' WHERE id=6;
    UPDATE events SET visibility=NULL WHERE id=7;
    UPDATE events SET action_taken='deleted' WHERE id=8;
    UPDATE events SET summary='&#32;',spoiler_text='' WHERE id=9;
    UPDATE events SET object_id=NULL WHERE id=10;
    INSERT INTO mentions VALUES ('https://e.test/11#copy','gone');
    INSERT INTO masto_statuses VALUES ('https://e.test/12','local');
    INSERT INTO outbox_notes VALUES ('https://e.test/13','private');
    UPDATE events SET type='Tombstone',object_id='https://e.test/14' WHERE id=15;
    UPDATE events SET type='Update',object_id='https://e.test/16',visibility='private' WHERE id=17;
    UPDATE events SET action_taken='undone' WHERE id=18");
$line=gap_cli(true);
check_gap(str_contains($line,'scanned=18 missing=2 repaired=0 complete=1'), 'preview filters audiences and deletes: '.$line);
check_gap(docs()===[3] && ap_search_fts_meta_get('event_gap_before')===null, 'read-only preview');
$db->exec("CREATE FUNCTION fail_gap() RETURNS trigger LANGUAGE plpgsql AS
    'BEGIN RAISE EXCEPTION ''expected rollback''; END';
    CREATE TRIGGER reject_cursor BEFORE UPDATE ON ap_search_meta FOR EACH ROW EXECUTE FUNCTION fail_gap()");
try {
    ap_search_fts_gaps($db,false,4);
    throw new LogicException('expected failure');
} catch (RuntimeException $e) {
    check_gap(docs()===[3] && ap_search_fts_meta_get('event_gap_before')===null, 'cursor and repair roll back');
}
$db->exec('DROP TRIGGER reject_cursor ON ap_search_meta');
check_gap(ap_search_fts_gaps($db,false,4)===['complete'=>false,'missing'=>1,'repaired'=>1,'scanned'=>4], 'bounded first window');
check_gap(docs()===[3,19] && ap_search_fts_meta_get('event_gap_before')==='16', 'descending restart');
check_gap(str_contains(gap_cli(false),'missing=1 repaired=1 complete=1'), 'CLI repair remainder');
check_gap(docs()===[1,3,19] && ap_search_fts_meta_get('event_gap_before')==='0', 'only authorized gaps');
check_gap($db->query("SELECT body FROM ap_search_docs WHERE source='event' AND source_pk=1")->fetchColumn()==='CW tea & #Tea htag_tea', 'canonical normalization');
check_gap($db->query("SELECT count(*) FROM ap_search_docs WHERE body IN ('preserve','keep')")->fetchColumn()===2, 'preserve existing records');
check_gap(ap_search_fts_gaps($db,false)['missing']===0, 'repeat pass idle');
$db->exec("INSERT INTO events VALUES (2,'public','Update','log','late',NULL,'https://e.test/2','2026-12-25')");
$writer=new PDO($dsn,getenv('AP_DB_USER'),getenv('AP_DB_PASSWORD'));
$writer->beginTransaction();
$writer->exec("UPDATE events SET visibility='private' WHERE id=2");
$busy=ap_search_fts_gaps($db,false);
check_gap($busy['missing']===1 && $busy['repaired']===0, 'busy source skipped');
$writer->rollBack();
check_gap(ap_search_fts_gaps($db,false)['repaired']===1 && docs()===[1,2,3,19], 'late commit revisited');
check_gap(ap_search_fts_meta_get('event_index_id')==='19' && ap_search_fts_meta_get('backfill_event_id')==='7', 'forward cursors untouched');
$db->exec("INSERT INTO events SELECT n,'public','Create','log','bulk',NULL,'https://e.test/'||n,'2026-12-25'
    FROM generate_series(21,521) n;
    UPDATE ap_search_meta SET value='521' WHERE key='event_index_id'");
check_gap(ap_search_fts_gaps($db,false)['repaired']===250,'repair budget');
check_gap(ap_search_fts_gaps($db,false)['repaired']===250,'second budget');
check_gap(ap_search_fts_gaps($db,false)['repaired']===2 && count(docs())===506,'no skipped tail');
$db->exec("INSERT INTO events SELECT n,'public','Like','log','ignored',NULL,'https://e.test/'||n,'2026-12-25'
    FROM generate_series(522,5522) n;
    UPDATE events SET type='Create',object_id='https://mkultra.monster/users/a_b/notes/100' WHERE id=5522;
    UPDATE ap_search_meta SET value='5522' WHERE key='event_index_id'");
$limited=ap_search_fts_gaps($db,false,100000);
check_gap($limited['scanned']===5000 && !$limited['complete'] && $limited['missing']===0,
    'bound raw events even with no safe gaps and skip missing local outbox');
check_gap(ap_search_fts_meta_get('event_gap_before')==='523', 'resume past sparse window');
$db->exec("INSERT INTO outbox_notes VALUES ('https://mkultra.monster/users/a_b/notes/100','public')");
check_gap(ap_search_fts_gaps($db,false)['complete'], 'finish old window before restarting');
check_gap(ap_search_fts_gaps($db,false)['repaired']===1,'local post with confirmed public outbox');
$db->exec("DELETE FROM ap_search_docs WHERE source='event' AND source_pk=2;
    UPDATE ap_search_meta SET value='bad' WHERE key='event_index_id'");
check_gap(ap_search_fts_gaps($db,false)['scanned']===0,'malformed head fails closed');
putenv('VAAK_RUST_SEARCH_GAPS=0');
check_gap(ap_search_fts_gaps($db,false)===null,'kill switch');
putenv('VAAK_RUST_SEARCH_GAPS=1');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
check_gap(ap_search_fts_gaps($db,false)===null,'missing worker skips');
echo "Search gaps PASS ($checks checks)\n";
