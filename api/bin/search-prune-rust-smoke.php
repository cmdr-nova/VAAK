<?php
declare(strict_types=1);

// Opt in with a fresh loopback PostgreSQL database. No production bootstrap.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('SEARCH_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_search_prune_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Disposable database and worker required');
}
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_SEARCH_PRUNE=1');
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
function check_prune(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function documents(): array
{
    return ap_db()->query("SELECT source || ':' || source_pk FROM ap_search_docs ORDER BY source,source_pk")
        ->fetchAll(PDO::FETCH_COLUMN);
}
ap_search_fts_migrate($db);
$db->exec("CREATE TABLE events (id bigint PRIMARY KEY, type text, action_taken text, summary text, created_at text);
    ALTER TABLE events ADD COLUMN spoiler_text text, ADD COLUMN object_id text;
    CREATE TABLE mentions (id bigint PRIMARY KEY, deleted_at text);
    CREATE TABLE masto_statuses (local_id bigint PRIMARY KEY);
    CREATE TABLE bsky_posts (bsky_uri text PRIMARY KEY);
    INSERT INTO events VALUES (1,'Create','log','live','2026-12-25');
    INSERT INTO mentions VALUES (1,NULL),(2,'gone');
    INSERT INTO masto_statuses VALUES (1);
    INSERT INTO bsky_posts VALUES ('at://live');
    INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body)
    SELECT source,pk,uri,'2026-12-25','live' FROM (VALUES
        ('event',1,NULL),('mention',1,NULL),('status',1,NULL),('bsky_post',2,'at://live'),('other',3,NULL)
    ) AS live(source,pk,uri)");
$live = documents();
$seed = "INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body)
    SELECT source,pk,uri,'2026-12-25','stale' FROM (VALUES
        ('event',2,NULL),('mention',2,NULL),('mention',3,NULL),('status',2,NULL),
        ('bsky_post',1,'at://gone'),('bsky_post',3,NULL)
    ) AS stale(source,pk,uri)";
$db->exec($seed);
$all = documents();
$db->beginTransaction();
check_prune(ap_search_fts_prune_native($db) === null, 'respect caller transaction');
check_prune(ap_search_fts_forget_missing() === 6 && documents() === $live, 'transactional PHP path');
$db->rollBack();
check_prune(documents() === $all, 'caller rollback');

$db->exec('CREATE TEMP TABLE mentions (id bigint, deleted_at text)');
check_prune(ap_search_fts_forget_missing() === 0 && documents() === $all, 'different sources must stop both writers');
$db->exec('DROP TABLE pg_temp.mentions');
// Reject the last operation. A fallback or autocommit would lose earlier rows.
$db->exec("CREATE FUNCTION fail_prune() RETURNS trigger LANGUAGE plpgsql AS
    'BEGIN RAISE EXCEPTION ''expected interruption''; END';
    CREATE TRIGGER reject_delete BEFORE DELETE ON ap_search_docs
    FOR EACH ROW WHEN (OLD.source='bsky_post') EXECUTE FUNCTION fail_prune()");
check_prune(ap_search_fts_forget_missing() === 0 && documents() === $all, 'rollback all four sources');
check_prune(ap_search_fts_catch_up_events() === 1 && ap_search_fts_meta_get('event_index_id') === '1',
    'indexing continues after failure');
$db->exec('DROP TRIGGER reject_delete ON ap_search_docs');
// A concurrent index writer must not be held up by a PHP retry. Bound the
// fixture's own connection too so a regression cannot hang the test.
$writer = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'));
$writer->beginTransaction();
$writer->exec("UPDATE ap_search_docs SET body='pending' WHERE source='status' AND source_pk=2");
$db->exec("SET lock_timeout='500ms'");
try {
    check_prune(ap_search_fts_forget_missing() === 0 && documents() === $all,
        'lock timeout rolls back earlier deletes and skips PHP replay');
} finally {
    $writer->rollBack();
}
check_prune(ap_search_fts_prune_native($db) === 6 && documents() === $live, 'real Rust retry and PHP parity');
check_prune(ap_search_fts_prune_native($db) === 0, 'idempotent');
check_prune(ap_search_fts_meta_get('event_index_id') === '1', 'cursor preserved');
check_prune((int) $db->query("SELECT count(*) FROM ap_search_docs WHERE body_tsv @@ to_tsquery('simple','stale')")->fetchColumn() === 0,
    'stale terms gone');
$db->exec($seed);
putenv('VAAK_RUST_SEARCH_PRUNE=0');
check_prune(ap_search_fts_prune_native($db) === null && ap_search_fts_forget_missing() === 6 && documents() === $live,
    'PHP switch');
$db->exec($seed);
putenv('VAAK_RUST_SEARCH_PRUNE=1');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
check_prune(ap_search_fts_forget_missing() === 6 && documents() === $live, 'unavailable binary fallback');
echo "Search prune PASS ($checks checks)\n";
