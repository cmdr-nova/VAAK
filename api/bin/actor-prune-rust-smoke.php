<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-actor-retention.php';
$dsn = getenv('ACTOR_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_actor_retention_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_ACTOR_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$writer = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__,2) . '/deploy/remote/migrate.php';
$now = 1704067200 + 60 * 86400;
$cutoff = gmdate('c', $now - 60 * 86400);
$schema = "CREATE TABLE remote_actors(actor_id text PRIMARY KEY, host text, username text, updated_at text NOT NULL);
    CREATE TABLE following(owner_actor_id text,actor_id text,follow_state text);
    CREATE TABLE followers(owner_actor_id text,actor_id text);
    CREATE TABLE ap_follow_requests(owner_actor_id text,actor_id text,status text);
    CREATE TABLE masto_account_actors(account_id text PRIMARY KEY,actor_id text UNIQUE);
    INSERT INTO following VALUES ('second','https://one/u_a///','pending');
    INSERT INTO followers VALUES ('third','https://one/incoming');
    INSERT INTO ap_follow_requests VALUES ('third','https://one/request/','pending'),('first','https://one/rejected','rejected');
    INSERT INTO masto_account_actors VALUES ('123','https://one/ap/users/42/'),('789','https://one/no-cache')";
$seed = "INSERT INTO remote_actors VALUES
    ('https://one/u_a','one','u_a','2023'),('https://one/uxa','one','uxa','2023'),
    ('https://one/incoming/','one','incoming','2023'),('https://one/request','one','request','2023'),
    ('https://one/rejected','one','rejected','2023'),('https://one/exact','one','exact','$cutoff'),
    ('https://one/ap/users/42','one','Alice','2023'),('https://one/users/alice','ONE','alice','2023'),
    ('https://two/users/alice','two','alice','2023'),('https://one/new','one','new','2025'),
    ('https://one/old',NULL,NULL,'2023')";
$expected = ['https://one/ap/users/42','https://one/exact','https://one/incoming/','https://one/new',
    'https://one/request','https://one/u_a','https://one/users/alice'];
foreach ([$db, new PDO('sqlite::memory:')] as $conn) {
    $conn->exec($schema);
    if ($conn === $db) {
        foreach (['idx_remote_actors_retention','idx_following_actor_key','idx_pending_request_actor_key',
            'idx_masto_account_actor_key','idx_remote_actors_lower_host_username'] as $name) {
            foreach (vaak_migrate_cpu_index_statements($name, 'create') as $sql) $conn->exec($sql);
        }
        $conn->exec("CREATE INDEX idx_followers_actor_key ON followers(rtrim(actor_id,'/'))");
    }
    $run = static fn (bool $dry=false) => ap_maintain_actor_prune($conn,$now,60,$dry);
    $graph = static function () use ($conn) {
        return array_map(static fn ($table) => $conn->query("SELECT * FROM $table ORDER BY 1,2")->fetchAll(PDO::FETCH_NUM),
            ['following','followers','ap_follow_requests','masto_account_actors']);
    };
    $original = $graph();
    foreach ($conn === $db ? ['rust','pdo'] : ['pdo'] as $engine) {
        putenv('VAAK_RUST_ACTOR_PRUNE=' . (int) ($engine === 'rust'));
        $conn->exec('DELETE FROM remote_actors');
        $conn->exec($seed);
        $check($run(true)['deleted'] === 4, 'dry count');
        $check($run() === ['engine'=>$engine,'deleted'=>4,'deferred'=>false], "$engine cleanup");
        $left = $conn->query('SELECT actor_id FROM remote_actors')->fetchAll(PDO::FETCH_COLUMN);
        sort($left);
        $check($left === $expected && $graph() === $original, 'exact survivors, graph and durable IDs');
        $check($run()['deleted'] === 0, 'idempotent');
        if ($conn !== $db) continue;
        $db->exec("INSERT INTO remote_actors VALUES ('busy',NULL,NULL,'2023'),('refresh',NULL,NULL,'2023')");
        $writer->beginTransaction();
        $writer->exec("INSERT INTO following VALUES ('second','busy','accepted')");
        $check($run()['deferred'], 'defer while graph changes');
        $writer->commit();
        $writer->beginTransaction();
        $writer->exec("UPDATE remote_actors SET updated_at='2025' WHERE actor_id='refresh'");
        $check($run()['deleted'] === 0, 'skip concurrent refresh');
        $writer->commit();
        $check($run(true)['deleted'] === 0, 'new follow and refreshed profile retained');
        $db->exec("DELETE FROM following WHERE actor_id='busy'");
        $writer->beginTransaction();
        $writer->exec("INSERT INTO masto_account_actors VALUES ('new','busy')");
        $check($run()['deferred'], 'defer while account ID is assigned');
        $writer->rollBack();
    }
}
putenv('VAAK_RUST_ACTOR_PRUNE=1');
$run = static fn (bool $dry=false) => ap_maintain_actor_prune($db,$now,60,$dry);
$db->exec("DELETE FROM remote_actors WHERE actor_id='busy';
    INSERT INTO remote_actors SELECT 'old-'||i,NULL,NULL,'2022' FROM generate_series(1,5001) i");
$check($run(true)['deleted'] === 5000 && $run()['deleted'] === 5000 && $run()['deleted'] === 1, 'page cap and resume');
// The first transaction commits, the second aborts. A replay through
// PDO would incorrectly hide the failure and consume the remaining row.
$db->exec("INSERT INTO remote_actors SELECT 'interrupt-'||i,NULL,NULL,'2022' FROM generate_series(1,101) i;
    CREATE SEQUENCE pages;
    CREATE FUNCTION fail_page() RETURNS trigger LANGUAGE plpgsql AS \$\$
    BEGIN
        IF nextval('pages')=2 THEN RAISE EXCEPTION 'expected interruption'; END IF;
        RETURN NULL;
    END \$\$;
    CREATE TRIGGER interrupt BEFORE DELETE ON remote_actors FOR EACH STATEMENT EXECUTE FUNCTION fail_page()");
$failed = false;
try { $run(); } catch (RuntimeException $e) { $failed = str_contains($e->getMessage(),'stopped without result'); }
$check($failed && $run(true)['deleted'] === 1 && $run()['deleted'] === 1, 'no replay and next-run recovery');
$db->exec("CREATE TEMP TABLE following (LIKE public.following)");
$refused = false;
try { $run(); } catch (RuntimeException $e) { $refused = str_contains($e->getMessage(), 'Unsafe actor'); }
$check($refused, 'refuse shadowed relationships');
echo "Actor retention PASS\n";
