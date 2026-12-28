<?php
declare(strict_types=1);
// Empty disposable PostgreSQL only. No network or storage effects loaded.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_media_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Set loopback vaak_media_fixture DSN and VAAK_WORKER_BIN');
}
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
$db->exec("CREATE TABLE events(id bigint PRIMARY KEY, actor_id text, type text);
    CREATE TABLE remote_actors(actor_id text PRIMARY KEY, icon_source_url text, updated_at text)");
require dirname(__DIR__).'/ap-media-batch-plan.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_following_list(): array { return [['actor_id'=>' https://f.test/a/ '], ['actor_id'=>'https://f.test/b']]; }
function media_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
function media_parity(int $n): array {
    $cutoff = gmdate('c', time()-3*86400);
    $native = warm_batch_native($n, $cutoff);
    media_check($native === array_values(array_unique(warm_batch_php($n, $cutoff))), 'native raw parity');
    $actors = warm_batch_collect_actors($n, 3);
    putenv('VAAK_RUST_MEDIA_BATCH=0');
    media_check(warm_batch_collect_actors($n, 3) === $actors, 'merged priority parity');
    putenv('VAAK_RUST_MEDIA_BATCH=1');
    return $actors;
}
$checks = 0;
putenv('VAAK_RUST_MEDIA_BATCH=1');
media_check(media_parity(20) === ['https://f.test/a','https://f.test/b'], 'empty native list preserves follows');
$db->exec("INSERT INTO events VALUES (1,'https://e.test/a','Create'),(2,'https://e.test/b','Announce'),
    (3,'https://e.test/a/','Create'),(4,'https://f.test/a','Create'),(5,'http://bad.test','Create'),
    (6,'https://mkultra.monster/users/local','Create'),(7,'https://ignored.test','Like'),(8,NULL,'Create');
    INSERT INTO remote_actors VALUES ('https://m.test/a',NULL,'2001'),('https://m.test/b','','2999'),
    ('https://e.test/b','','2999'),('https://s.test/a','icon','1999'),('https://s.test/b','icon','2999')");
$expected = ['https://f.test/a','https://f.test/b','https://e.test/a','https://e.test/b',
             'https://m.test/b','https://m.test/a','https://s.test/a'];
media_check(media_parity(20) === $expected, 'filtering, priority, aliases and metadata freshness');
$db->exec("INSERT INTO events SELECT n,'https://burst.test/a','Create' FROM generate_series(9,4200) n");
array_splice($expected, 2, 0, ['https://burst.test/a']);
media_check(media_parity(20) === $expected, 'older distinct actors survive burst');
$db->exec("INSERT INTO events SELECT n,'https://many.test/'||n,'Create' FROM generate_series(4201,50000) n;
    INSERT INTO remote_actors SELECT 'https://icons.test/'||n,'','2999' FROM generate_series(1,100) n;
    INSERT INTO remote_actors SELECT 'https://old.test/'||n,'icon','1998' FROM generate_series(1,250) n;
    ANALYZE events");
$actors = media_parity(500);
media_check(count($actors) === 782 && $actors[2] === 'https://many.test/50000'
    && $actors[501] === 'https://many.test/49501', '500 recent, 80 missing and 200 stale');
$db->beginTransaction();
media_check(warm_batch_native(20,gmdate('c')) === null, 'transaction stays in PHP');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
media_check(warm_batch_collect_actors(500,3) === $actors, 'worker unavailable');
echo "Media batch passed ($checks checks)\n";
