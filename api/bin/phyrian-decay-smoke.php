<?php
declare(strict_types=1);
// Fresh disposable PostgreSQL with the base VAAK schema. No OpenSim transport.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_decay_fixture;user=postgres$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Expected local decay fixture and worker');
require dirname(__DIR__).'/ap-db.php';
require dirname(__DIR__).'/ap-phyrian.php';
require dirname(__DIR__).'/ap-phyrian-bridge.php';
require dirname(__DIR__).'/ap-rust-worker-bridge.php';
$db = ap_db();
ap_phyrian_migrate();
ap_phyrian_bridge_migrate();
if ($db->query('SELECT 1 FROM phyrian_players LIMIT 1')->fetchColumn()) throw new RuntimeException('Use an empty fixture');
$checks = 0;
function decay_check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
    ++$GLOBALS['checks'];
}
function decay_native(int $limit): array {
    $id = ap_db()->query("SELECT pg_backend_pid(), 'phyrian_players'::regclass::oid,
        'phyrian_bridge_links'::regclass::oid")->fetch(PDO::FETCH_NUM);
    return ap_rust_worker_exchange('phyrian-decay', [
        '--backend', (string)$id[0], '--table', (string)$id[1], '--links', (string)$id[2], '--limit', (string)$limit,
    ], static fn() => throw new RuntimeException('Unexpected operation')) ?? throw new RuntimeException('Rust unavailable');
}
function decay_read(int $id): array {
    return ap_db()->query('SELECT * FROM phyrian_players WHERE owner_user_id = '.$id)->fetch(PDO::FETCH_ASSOC);
}
putenv('VAAK_RUST_PHYRIAN_DECAY=1');
$seed = "INSERT INTO phyrian_players(owner_user_id,actor_id,status,strain,resonance,imprinted_at,last_decay_at,created_at)
    SELECT i, 'fixture-'||i, CASE WHEN i=8 THEN 'unknown' ELSE 'imprinted' END,
        CASE WHEN i=9 THEN '  ' ELSE 'Phyrian' END, CASE WHEN i=5 THEN 3 WHEN i=6 THEN 0 ELSE 70 END,
        CASE WHEN i=2 THEN NOW()-interval '40 hours' WHEN i=7 THEN NULL ELSE NOW()-interval '106 hours' END,
        CASE WHEN i=3 THEN NOW()-interval '23 hours' WHEN i=4 THEN NOW()-interval '51 hours' END,
        NOW()-interval '62 hours' FROM generate_series(1,10) i";
$db->exec($seed);
$db->exec("INSERT INTO phyrian_bridge_links(owner_user_id,avatar_uuid,status,unlinked_at)
    VALUES (1,'linked','verified',NULL),(10,'released','verified',NOW())");
$stale = decay_read(4);
$lock = new PDO($dsn);
$lock->beginTransaction();
$lock->query('SELECT 1 FROM phyrian_players WHERE owner_user_id=5 FOR UPDATE');
decay_check(decay_native(1) == ['scanned'=>1,'changed'=>0], 'skip locked oldest, advance zero clock');
decay_check(decay_read(6)['last_decay_at'] !== null && decay_read(5)['last_decay_at'] === null,'independent locks');
$lock->rollBack();
decay_check(decay_native(50) == ['scanned'=>4,'changed'=>4], 'only due unlinked rows');
foreach ([1=>70,2=>70,3=>70,4=>60,5=>0,6=>0,7=>65,8=>70,9=>70,10=>55] as $id=>$value) {
    decay_check((int)decay_read($id)['resonance']===$value, 'resonance '.$id);
}
decay_check(strtotime(decay_read(4)['last_decay_at'])-strtotime($stale['last_decay_at']) === 172800, 'carry partial day');
decay_check(decay_native(50) == ['scanned'=>0,'changed'=>0], 'no replay');
$db->exec("UPDATE phyrian_players SET resonance=88, last_decay_at=NOW() WHERE owner_user_id=4");
decay_check((int)ap_phyrian_apply_decay_row($stale)['resonance']===88 && (int)decay_read(4)['resonance']===88, 'stale lazy read cannot erase check-in');
$db->exec("UPDATE phyrian_players SET last_decay_at=NOW()-INTERVAL '25 hours' WHERE owner_user_id=4");
decay_check((int)ap_phyrian_apply_decay_row(decay_read(4))['resonance']===83, 'lazy path still applies');
foreach (['0','1'] as $flag) {
    $db->exec("UPDATE phyrian_players SET last_decay_at=NOW()-INTERVAL '25 hours',resonance=70 WHERE owner_user_id=4");
    putenv('VAAK_RUST_PHYRIAN_DECAY='.$flag);
    $proc=proc_open([PHP_BINARY,__DIR__.'/phyrian-decay.php','--limit=1'],[STDIN,['pipe','w'],STDERR],$pipes);
    $line=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    decay_check(proc_close($proc)===0 && str_contains($line,'scanned=1 changed=1') && (int)decay_read(4)['resonance']===65,'CLI parity '.$flag);
}
$db->exec("INSERT INTO phyrian_players(owner_user_id,actor_id,status,strain,resonance,imprinted_at)
    SELECT i, 'batch-'||i,'imprinted','Phyrian',20,NOW()-INTERVAL '53 hours'
    FROM generate_series(100,2100) i");
decay_check(decay_native(9999) == ['scanned'=>2000,'changed'=>2000], 'native upper limit');
decay_check((int)decay_read(2100)['resonance']===20, 'stable ordering on equal timestamps');
decay_check(decay_native(1) == ['scanned'=>1,'changed'=>1] && (int)decay_read(2100)['resonance']===15,
    'later owners reachable on next invocation');
decay_check(decay_native(500) == ['scanned'=>0,'changed'=>0], 'all eligible players processed exactly once');
echo "Decay passed ($checks checks)\n";
