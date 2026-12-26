<?php
declare(strict_types=1);

// Private CLI pipes and a second real connection require an empty local database.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('BSKY_OBSERVATIONS_TEST_DSN') ?: '';
$worker = getenv('VAAK_WORKER_BIN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_observations_fixture$/D', $dsn)
    || !is_executable($worker)) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_BSKY_OBSERVATIONS=1');
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($db->query("SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace")->fetchColumn() != 0) {
    throw new RuntimeException('Expected empty database');
}
define('AP_MAINTAIN_BSKY_REFRESH', true);
require __DIR__.'/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-bsky.php', ['ap_bsky_observation_fresh_seconds','ap_bsky_observation_stamp','ap_bsky_post_observations_migrate']);
require dirname(__DIR__).'/ap-bsky-observations-cli.php';
$checks = 0;
function observation_check(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}
function observed_rows(PDO $db): array {
    return $db->query('SELECT * FROM bsky_post_observations ORDER BY bsky_uri,owner_user_id')->fetchAll(PDO::FETCH_NUM);
}
$now = 1800000000;
$current = gmdate('c',$now);
$edge = gmdate('c',$now-600);
$old = gmdate('c',$now-601);
$db->exec("CREATE TABLE bsky_posts(bsky_uri text PRIMARY KEY,owner_user_id bigint,seen_at text);
    CREATE TABLE bsky_post_observations(bsky_uri text,owner_user_id bigint,first_seen_at text NOT NULL,
        last_seen_at text NOT NULL, PRIMARY KEY(bsky_uri,owner_user_id));
    INSERT INTO bsky_posts VALUES ('a',1,'$current'),('b',2,'$edge'),('c',3,'$old'),('d',NULL,'$current'),
        ('e',1,'$current'),('f',1,'$current'),('g',2,'$current'),('h',2,'$current'),('i',1,NULL);
    INSERT INTO bsky_post_observations VALUES ('a',1,'$old','$old'),('a',2,'$old','$old'),('e',1,'$old','$edge')");
$initial = observed_rows($db);
$db->beginTransaction();
observation_check(ap_bsky_observations_native($db,2,5,$now)===null,'stay on caller transaction');
observation_check(ap_bsky_post_observations_refresh($db,2,5,$now)===5,'PHP reference count');
$expected = observed_rows($db);
$db->rollBack();
observation_check($expected[0]===['a',1,$old,$current] && $expected[1]===['a',2,$old,$old],
    'preserve first sighting and unrelated owner');
observation_check($expected[2]===['b',2,$edge,$edge] && $expected[3]===['e',1,$old,$edge],
    'inclusive post boundary and no fresh rewrite');
putenv('VAAK_RUST_BSKY_OBSERVATIONS=0');
observation_check(ap_bsky_observations_native($db,2,5,$now)===null,'disable switch');
putenv('VAAK_RUST_BSKY_OBSERVATIONS=1');
$db->exec('CREATE TEMP TABLE bsky_posts (LIKE public.bsky_posts)');
$failed = false;
try { ap_bsky_post_observations_refresh($db,2,5,$now); } catch (RuntimeException $e) { $failed = true; }
observation_check($failed && observed_rows($db)===$initial, 'reject mismatched source');
$db->exec('DROP TABLE pg_temp.bsky_posts');
$db->exec(<<<'SQL'
CREATE FUNCTION reject_second_page() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.bsky_uri='g' THEN RAISE EXCEPTION 'expected page failure'; END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trip BEFORE INSERT ON bsky_post_observations FOR EACH ROW EXECUTE FUNCTION reject_second_page();
SQL);
$failed = false;
try { ap_bsky_post_observations_refresh($db,2,5,$now); } catch (RuntimeException $e) { $failed = true; }
observation_check($failed && observed_rows($db)===array_slice($expected,0,4),'commit page one and roll back page two');
$db->exec('DROP TRIGGER trip ON bsky_post_observations');
observation_check(ap_bsky_observations_native($db,2,1,$now)===2,'one page budget after restart');
observation_check(ap_bsky_observations_native($db,2,5,$now)===1 && observed_rows($db)===$expected,'whole PHP and Rust results match');
observation_check(ap_bsky_observations_native($db,2,5,$now)===0,'idle repeat');
$db->exec("INSERT INTO bsky_posts SELECT 'post'||i,17,'$current' FROM generate_series(1,1001) i");
observation_check(ap_bsky_observations_native($db,200,5,$now)===1000,'default ceiling');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
observation_check(ap_bsky_post_observations_refresh($db,200,5,$now)===1,'missing binary uses PHP');
// Exercise the actual timer's migration hook with a current timestamp.
putenv('VAAK_WORKER_BIN='.$worker);
function ap_db_driver(PDO $db): string { return 'pgsql'; }
$db->prepare('INSERT INTO bsky_posts VALUES (?,?,?)')->execute(['timer',42,gmdate('c')]);
ap_bsky_post_observations_migrate($db);
observation_check((int)$db->query("SELECT owner_user_id FROM bsky_post_observations WHERE bsky_uri='timer'")->fetchColumn()===42,
    'maintenance hook refreshes the recent owner row');
echo "Bluesky observation worker PASS ($checks checks)\n";
