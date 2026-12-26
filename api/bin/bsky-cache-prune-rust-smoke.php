<?php
declare(strict_types=1);

// Dedicated disposable database required. The deletion worker uses a second session.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('BSKY_PRUNE_TEST_DSN') ?: '';
$worker = getenv('VAAK_WORKER_BIN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_bsky_prune_fixture$/D', $dsn)
    || !is_executable($worker)) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_BSKY_CACHE_PRUNE=1');
putenv('VAAK_BSKY_PRUNE_BATCH_SIZE=500');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES=20');
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->query("SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace")->fetchColumn() != 0) {
    throw new RuntimeException('Expected empty database');
}
require dirname(__DIR__).'/ap-maintain-cache.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_posts_migrate(): void {}
function ap_bsky_post_links_migrate(): void {}
function ap_bsky_post_observations_migrate(): void {}
function ap_bsky_post_gone_migrate(): void {}
const AP_BSKY_GONE_SWEEP_WINDOW = 172800;
$checks = 0;
function check_retention(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}
function snapshot_retention(): array {
    $rows = [];
    foreach (['posts','post_links','crossposts','post_observations','post_gone','post_gone_checks'] as $table) {
        $rows[$table] = ap_db()->query("SELECT * FROM bsky_$table ORDER BY 1,2")->fetchAll(PDO::FETCH_NUM);
    }
    return $rows;
}
$db->exec(<<<'SQL'
CREATE TABLE bsky_posts (bsky_uri text PRIMARY KEY, seen_at text NOT NULL);
CREATE TABLE bsky_post_links (bsky_uri text PRIMARY KEY, seen_at text NOT NULL);
CREATE TABLE bsky_crossposts (bsky_uri text, owner_user_id bigint);
CREATE TABLE bsky_post_observations (bsky_uri text, owner_user_id bigint, last_seen_at text NOT NULL,
    PRIMARY KEY(bsky_uri, owner_user_id));
CREATE TABLE bsky_post_gone (bsky_uri text PRIMARY KEY, deleted_at text NOT NULL);
CREATE TABLE bsky_post_gone_checks (bsky_uri text PRIMARY KEY, checked_at text NOT NULL);
SQL);
$cutoff = gmdate('c', time() - 30*86400);
$old = gmdate('c', time() - 31*86400);
$new = gmdate('c');
$db->exec("INSERT INTO bsky_posts VALUES ('expired','$old'),('boundary','$cutoff'),('live','$new'),('mapped','$old');
    INSERT INTO bsky_crossposts VALUES ('mapped',17),(NULL,1);
    INSERT INTO bsky_post_links VALUES ('expired','$old'),('boundary','$old'),('mapped','$old'),
        ('missing','$old'),('fresh','$new'),('at-cutoff','$cutoff');
    INSERT INTO bsky_post_observations VALUES ('expired',1,'$old'),('expired',2,'$new'),
        ('missing',1,'$old'),('missing',2,'$old'),('live',1,'$old'),('recent',1,'$cutoff');
    INSERT INTO bsky_post_gone VALUES ('deleted','$old'),('remember','$cutoff');
    INSERT INTO bsky_post_gone_checks VALUES ('live','$new'),('boundary','$old'),('expired','$new'),('missing','$new')");
$initial = snapshot_retention();
$dry = ap_bsky_posts_prune_native($db,$cutoff,true);
check_retention($dry === ['posts'=>2,'links'=>1,'observations'=>2,'gone'=>1], 'real worker preview');
check_retention($dry === ap_bsky_posts_prune_php($cutoff,true) && snapshot_retention()===$initial, 'preview parity without writes');
$db->beginTransaction();
check_retention(ap_bsky_posts_prune_native($db,$cutoff,false)===null, 'private transaction stays on PHP');
$expected = ap_bsky_posts_prune($cutoff,false);
$remaining = snapshot_retention();
$db->rollBack();
check_retention($expected === ['posts'=>2,'links'=>2,'observations'=>3,'gone'=>1], 'newly orphaned rows counted');
putenv('VAAK_RUST_BSKY_CACHE_PRUNE=0');
check_retention(ap_bsky_posts_prune_native($db,$cutoff,false)===null && ap_bsky_posts_prune($cutoff,true)===$dry, 'disable switch');
putenv('VAAK_RUST_BSKY_CACHE_PRUNE=1');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
check_retention(ap_bsky_posts_prune($cutoff,true)===$dry, 'unavailable binary fallback');
putenv('VAAK_WORKER_BIN='.$worker);
function expect_abort(string $cutoff, string $label): void {
    try { ap_bsky_posts_prune($cutoff,false); }
    catch (RuntimeException $e) {
        check_retention(snapshot_retention()===$GLOBALS['initial'], $label);
        return;
    }
    throw new RuntimeException("Expected rejection: $label");
}
expect_abort($new,'unsafe recent cutoff');
$db->exec('CREATE TEMP TABLE bsky_posts (LIKE public.bsky_posts INCLUDING ALL);
    INSERT INTO pg_temp.bsky_posts SELECT * FROM public.bsky_posts');
expect_abort($cutoff,'shadowed primary table cannot trigger PHP fallback');
$db->exec('DROP TABLE pg_temp.bsky_posts');
$db->exec('CREATE TEMP TABLE bsky_crossposts (LIKE public.bsky_crossposts INCLUDING ALL);
    INSERT INTO pg_temp.bsky_crossposts SELECT * FROM public.bsky_crossposts');
expect_abort($cutoff,'different crosspost table');
$db->exec('DROP TABLE pg_temp.bsky_crossposts');
$db->exec(<<<'SQL'
CREATE FUNCTION stop_last_delete() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'expected final sweep failure'; END $$;
CREATE TRIGGER trip BEFORE DELETE ON bsky_post_gone_checks FOR EACH STATEMENT EXECUTE FUNCTION stop_last_delete();
SQL);
expect_abort($cutoff,'final failure rolls back entire pass');
$db->exec('DROP TRIGGER trip ON bsky_post_gone_checks');
$native = ap_bsky_posts_prune_native($db,$cutoff,false);
check_retention($native===$expected && snapshot_retention()===$remaining, 'all six tables and counts match PHP');
check_retention($remaining['crossposts']===$initial['crossposts'] && in_array(['mapped',$old],$remaining['post_links'],true), 'preserve crosspost and its link');
check_retention($remaining['post_gone_checks']===[['live',$new]], 'remove expired and orphan sweep stamps');
check_retention(array_sum(ap_bsky_posts_prune($cutoff,false))===0 && snapshot_retention()===$remaining, 'repeat is idle');
// A writer refreshing a post must not hold up independent cleanup.
$busy = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("INSERT INTO bsky_posts VALUES ('busy','$old'),('free','$old');
    INSERT INTO bsky_post_links VALUES ('busy','$old')");
$busy->beginTransaction();
$busy->exec("UPDATE bsky_posts SET seen_at='$new' WHERE bsky_uri='busy'");
try {
    check_retention(ap_bsky_posts_prune_native($db,$cutoff,true)['posts']===2, 'preview during concurrent ingestion');
    check_retention(ap_bsky_posts_prune_native($db,$cutoff,false)['posts']===1
        && $db->query("SELECT count(*) FROM bsky_post_links WHERE bsky_uri='busy'")->fetchColumn()==1,
        'locked post skipped, link protected, free post deleted');
} finally {
    $busy->rollBack();
}
$retry = ap_bsky_posts_prune($cutoff);
check_retention($retry['posts']===1 && $retry['links']===1, 'skipped post eligible next run');

putenv('VAAK_BSKY_PRUNE_BATCH_SIZE=2');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES=2');
foreach (['1','0'] as $nativeFlag) {
    putenv('VAAK_RUST_BSKY_CACHE_PRUNE='.$nativeFlag);
    $db->exec("INSERT INTO bsky_posts SELECT 'p'||i,'$old' FROM generate_series(1,7) i;
        INSERT INTO bsky_post_links SELECT 'l'||i,'$old' FROM generate_series(1,7) i;
        INSERT INTO bsky_post_observations SELECT 'shared',i,'$old' FROM generate_series(1,7) i;
        INSERT INTO bsky_post_observations VALUES ('shared',10,'$new');
        INSERT INTO bsky_post_gone SELECT 'g'||i,'$old' FROM generate_series(1,7) i;
        INSERT INTO bsky_post_gone_checks SELECT 'c'||i,'$old' FROM generate_series(1,7) i");
    $before = snapshot_retention();
    $preview = ap_bsky_posts_prune($cutoff,true);
    check_retention(array_values($preview)===[7,7,7,7] && $before===snapshot_retention(), 'full preview exceeds budget');
    $first = ap_bsky_posts_prune($cutoff,false,$progress);
    check_retention(array_values($first)===[4,4,4,4] && $progress===['rounds'=>2,'limited'=>true,'checks'=>4], 'two bounded batches in all tables');
    $second = ap_bsky_posts_prune($cutoff,false,$progress);
    check_retention(array_values($second)===[3,3,3,3] && $progress===['rounds'=>2,'limited'=>false,'checks'=>3], 'resume remaining backlog');
    check_retention($db->query("SELECT owner_user_id FROM bsky_post_observations WHERE bsky_uri='shared'")->fetchAll(PDO::FETCH_COLUMN)===[10], 'fresh observation for same URI retained');
    $db->exec("DELETE FROM bsky_post_observations WHERE bsky_uri='shared'");
    check_retention(snapshot_retention()===$remaining,'original protected rows unchanged');
}
putenv('VAAK_RUST_BSKY_CACHE_PRUNE=1');
$db->exec("INSERT INTO bsky_posts SELECT 'later'||i,'$old' FROM generate_series(1,5) i;
    INSERT INTO bsky_post_gone_checks SELECT 'stamp'||i,'$old' FROM generate_series(1,5) i");
$db->exec(<<<'SQL'
CREATE FUNCTION stop_second_batch() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF (SELECT count(*) FROM bsky_posts WHERE bsky_uri LIKE 'later%') < 3 THEN
        RAISE EXCEPTION 'expected second batch interruption';
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER trip BEFORE DELETE ON bsky_post_gone_checks FOR EACH STATEMENT EXECUTE FUNCTION stop_second_batch();
SQL);
$failed = false;
try { ap_bsky_posts_prune($cutoff); } catch (RuntimeException $e) { $failed = true; }
check_retention($failed && $db->query("SELECT count(*) FROM bsky_posts WHERE bsky_uri LIKE 'later%'")->fetchColumn()==3
    && $db->query("SELECT count(*) FROM bsky_post_gone_checks WHERE bsky_uri LIKE 'stamp%'")->fetchColumn()==3,
    'interruption preserves first batch and rolls back second without replay');
$db->exec('DROP TRIGGER trip ON bsky_post_gone_checks');
check_retention(ap_bsky_posts_prune($cutoff)['posts']===3 && snapshot_retention()===$remaining, 'retry after interruption');
// Large mixed backlog: dependents vary by URI and must still be found
// after a prior batch exhausted each orphan table.
putenv('VAAK_BSKY_PRUNE_BATCH_SIZE=500');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES=20');
$db->exec("INSERT INTO bsky_posts SELECT 'bulk'||i,'$old' FROM generate_series(1,5001) i;
    INSERT INTO bsky_post_links SELECT 'bulk'||i,'$old' FROM generate_series(1,5001,13) i;
    INSERT INTO bsky_post_observations SELECT 'bulk'||i,17,'$old' FROM generate_series(1,5001,17) i;
    INSERT INTO bsky_post_gone_checks SELECT 'bulk'||i,'$new' FROM generate_series(1,5001,19) i");
check_retention(ap_bsky_posts_prune_native($db,$cutoff,false,$progress)===
    ['posts'=>5001,'links'=>385,'observations'=>295,'gone'=>0]
    && $progress===['rounds'=>11,'limited'=>false,'checks'=>264], 'later batches recheck new orphans');
check_retention(snapshot_retention()===$remaining,'large pass preserves fresh rows');
$db->exec("INSERT INTO bsky_post_gone_checks SELECT 'sweep'||i,'$new' FROM generate_series(1,501) i");
check_retention(array_sum(ap_bsky_posts_prune($cutoff,false,$progress))===0
    && $progress===['rounds'=>2,'limited'=>false,'checks'=>501], 'sweep-only backlog continues');
putenv('VAAK_BSKY_PRUNE_BATCH_SIZE=999999');
putenv('VAAK_BSKY_PRUNE_MAX_BATCHES=999999');
check_retention(ap_bsky_prune_budget()===[2000,50], 'hard caps');
echo "Bluesky cache prune PASS ($checks checks)\n";
