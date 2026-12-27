<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-inbox-retention.php';
$dsn = getenv('INBOX_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_inbox_retention_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_INBOX_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$writer = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$migrations = dirname(__DIR__) . '/migrations/';
$db->exec(file_get_contents($migrations . '20261029_inbox_spool_postgres.sql'));
$page = static fn (bool $shadow = false) => ap_inbox_retention_page($db, $shadow);
$check($page(true) === ['absent',0] && $page() === ['idle',0], 'optional table and idle path');
$db->exec(file_get_contents($migrations . '20261104_inbox_route_shadow_postgres.sql'));
$insert = "INSERT INTO ap_inbox_spool(key_id,request_path,signature_path,activity_type,body,state,finished_at)
    SELECT '','','','','',state,now() - age FROM ";
foreach (['rust'=>1, 'pdo'=>0] as $path=>$enabled) {
    putenv("VAAK_RUST_INBOX_PRUNE=$enabled");
    $db->exec('TRUNCATE ap_inbox_spool,ap_inbox_route_shadow RESTART IDENTITY');
    $db->exec($insert . "(VALUES ('done',interval '8 days'),('dropped',interval '9 days'),
        ('failed',interval '31 days'),('failed',interval '29 days'),('pending',interval '90 days'),
        ('processing',interval '90 days'),('done',NULL),('done',interval '6 days'),
        ('other',interval '90 days'),('failed',interval '40 days')) f(state,age)");
    $db->exec("INSERT INTO ap_inbox_route_shadow VALUES (1,'',now()),(2,'',now()-interval '8 days')");
    $writer->beginTransaction();
    $writer->exec("UPDATE ap_inbox_spool SET state='pending', finished_at=NULL WHERE id=10");
    $check($page() === [$path,3], 'strict state windows, concurrent retry');
    $writer->commit();
    $check($db->query('SELECT id FROM ap_inbox_spool ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === range(4,10), 'surviving deliveries');
    $check($page(true) === [$path,1] && $db->query('SELECT spool_id FROM ap_inbox_route_shadow')->fetchColumn() === 1, 'independent shadow expiry');
    $check($page() === ['idle',0] && $page(true) === ['idle',0], 'idempotent');
    $db->exec($insert . "(SELECT 'done' AS state,interval '8 days' AS age FROM generate_series(1,5001)) f");
    $db->exec("INSERT INTO ap_inbox_route_shadow SELECT i,'',now()-interval '9 days' FROM generate_series(2,5002) i");
    foreach ([false,true] as $shadow) {
        $check($page($shadow) === [$path,5000] && $page($shadow) === [$path,1], 'one page per tick');
    }
}
putenv('VAAK_RUST_INBOX_PRUNE=1');
// PostgreSQL now() is frozen inside the caller transaction.
$db->beginTransaction();
$db->exec($insert . "(VALUES ('done',interval '7 days'),('failed',interval '30 days')) f(state,age)");
$db->exec("INSERT INTO ap_inbox_route_shadow VALUES (2,'',now()-interval '7 days')");
$check($page() === ['idle',0] && $page(true) === ['idle',0], 'strict boundaries');
$db->rollBack();
$db->exec($insert . "(VALUES ('done',interval '10 days')) f(state,age)");
$db->exec("INSERT INTO ap_inbox_route_shadow VALUES (2,'',now()-interval '8 days');
    CREATE SEQUENCE attempts;
    CREATE FUNCTION interrupt_cleanup() RETURNS trigger LANGUAGE plpgsql AS \$\$
    BEGIN
        IF nextval('attempts')=1 THEN RAISE EXCEPTION 'expected interruption'; END IF;
        RETURN NULL;
    END \$\$;
    CREATE TRIGGER interrupt BEFORE DELETE ON ap_inbox_spool FOR EACH STATEMENT EXECUTE FUNCTION interrupt_cleanup()");
ap_inbox_retention_tick($db);
$check($page(true) === ['idle',0] && $page() === ['rust',1], 'no replay, independent shadow and next tick recovery');
$check($db->query("SELECT count(*) FROM ap_inbox_spool WHERE state='pending'")->fetchColumn() === 2, 'pending retained');
echo "Inbox retention PostgreSQL PASS\n";
