<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Both connections must see real committed state. Use a new disposable DB.
$dsn = getenv('MEDIA_WARM_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_media_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_MEDIA_WARM_LOCKED=1');
const AP_MEDIA_WARM_FORCE_KIND = 'avatar_header_force';
require dirname(__DIR__) . '/ap-media-warm-effects.php';
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_remote_actor_ensure($actor, $refresh): void {
    $GLOBALS['calls'][] = [$actor, !empty($GLOBALS['ap_remote_actor_force_refresh'])];
}
function ap_remote_media_ensure($actor, $kind, $force) {
    $GLOBALS['calls'][] = [$actor, $kind, $force];
    return null;
}
function ap_remote_post_media_ensure($target) {
    $GLOBALS['calls'][] = $target;
    $GLOBALS['ap_media_last_error'] = '';
    if ($target === 'https://test/replaced') {
        // A different owner of the claim must not be acknowledged by this run.
        ap_db()->exec("UPDATE ap_media_warm_queue SET claimed_at='2099-01-01T00:00:00+00:00' WHERE target_key='https://test/replaced'");
    }
    if ($target === 'https://test/busy') {
        $GLOBALS['ap_media_last_error'] = 'Download slot busy';
        return null;
    }
    if ($target === 'https://test/error') throw new RuntimeException('fixture failure');
    return 'cached';
}
$count = 0;
function check_media(bool $ok, string $what): void {
    $GLOBALS['count']++;
    if (!$ok) throw new RuntimeException($what);
}
$sql = file_get_contents(dirname(__DIR__) . '/migrations/20260921_media_warm_queue_postgres.sql');
$db->exec(explode('GRANT ', $sql)[0]);
$add = $db->prepare("INSERT INTO ap_media_warm_queue (target_key,job_type,media_kind,status,attempts,max_attempts,next_attempt_at,claimed_at,created_at,updated_at)
    VALUES (?,?,?,?,?,5,?,?,?,?)");
$old = gmdate('c',time()-1800);
$future = gmdate('c',time()+1800);
$seed = static function () use ($add,$old,$future): void {
    foreach (['busy','error','forced','expired','missing','live','later','replaced','invalid'] as $name) {
        $processing = in_array($name,['expired','missing','live'],true);
        $add->execute([
            ($name==='invalid' ? 'http' : 'https').'://test/'.$name,
            $name==='forced' ? 'actor_media' : 'post_media',
            $name==='forced' ? AP_MEDIA_WARM_FORCE_KIND : 'image',
            $processing ? 'processing' : 'pending',
            in_array($name,['busy','invalid'],true) ? 4 : 0,
            $name==='later' ? $future : $old,
            match($name) {'expired'=>$old,'live'=>$future,default=>null},$old,$old,
        ]);
    }
};
$read = static fn () => ap_db()->query('SELECT target_key,status,attempts,claimed_at,last_error FROM ap_media_warm_queue ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
$seed();
$calls = [];
$php = ap_media_warm_worker_run(10);
$expected = $read();
$expectedCalls = $calls;
$db->exec('DELETE FROM ap_media_warm_queue');
$seed();
$calls = [];
$rust = ap_media_warm_rust_run($db, 10, 0);
check_media($rust !== null && $rust['claimed']===7 && $rust['superseded']===1, 'actual Rust claims');
ksort($rust);
ksort($php);
check_media($rust === $php, 'PHP counters ' . json_encode([$rust, $php]));
check_media($calls===$expectedCalls && !isset($GLOBALS['ap_remote_actor_force_refresh']), 'effect order and force cleanup');
check_media($expected===$read(), 'row status, attempts, claims and errors');
check_media($rust['succeeded']===3 && $rust['retried']===2 && $rust['failed']===1, 'outcome counts');
foreach (['busy'=>20,'error'=>30] as $name=>$delay) {
    $due = $db->query("SELECT next_attempt_at,updated_at FROM ap_media_warm_queue WHERE target_key='https://test/$name'")->fetch();
    check_media(abs(strtotime($due['next_attempt_at'])-strtotime($due['updated_at'])-$delay)<=1,'retry delay '.$name);
}
$db->exec("DELETE FROM ap_media_warm_queue");
foreach (range(1,4) as $i) $add->execute(["https://test/$i",'post_media','image','pending',0,$old,null,$old,$old]);
check_media(ap_media_warm_rust_run($db,1,0)['claimed']===1,'zero budget runs one batch');
check_media(ap_media_warm_rust_run($db,1,10)['claimed']===3,'budget drains remaining batches');
check_media(ap_media_warm_rust_run($db,1,10)['claimed']===0,'empty drain');
// Abort the adapter after a real claim. Do not immediately repeat effects.
$add->execute(['https://test/interrupted','post_media','image','pending',0,$old,null,$old,$old]);
$identity = $db->query("SELECT pg_backend_pid(), 'ap_media_warm_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
$stopped = false;
try {
    ap_rust_worker_exchange('media-warm-queue', [
        '--backend',(string)$identity[0],'--table',(string)$identity[1],'--limit','1','--budget','0',
    ], static function (array $row): string {
        throw new RuntimeException('fixture disconnect');
    });
} catch (RuntimeException $e) {
    $stopped = $e->getMessage() === 'fixture disconnect';
}
check_media($stopped && $read()['https://test/interrupted']['status'] === 'processing', 'lost acknowledgement retains claim');
check_media(ap_media_warm_rust_run($db,1,0)['claimed']===0, 'live lease is protected');
$db->prepare("UPDATE ap_media_warm_queue SET claimed_at=? WHERE target_key='https://test/interrupted'")->execute([$old]);
check_media(ap_media_warm_rust_run($db,1,0)['succeeded']===1, 'expired lease recovered');
putenv('VAAK_RUST_MEDIA_WARM=0');
check_media(ap_media_warm_rust_run($db,1,0)===null,'PHP opt out');
echo "Media warm PostgreSQL PASS ($count checks)\n";
