<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Requires a fresh disposable PostgreSQL database shared with the Rust child.
// The second PDO connection simulates clicks while the worker waits on a remote.
$dsn = getenv('ACTION_DRAIN_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_action_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN=' . $dsn);
$connect = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db = $connect();
$click = $connect();
$click->exec("SET lock_timeout = '1s'");
$api = dirname(__DIR__);
require __DIR__ . '/migration-reference-functions.php';
require $api . '/ap-rust-worker-bridge.php';
reference_load($api . '/ap-action-queue.php', ['ap_action_queue_enqueue','ap_action_queue_make_tid','ap_action_queue_status']);
reference_load($api . '/ap-action-queue-effects.php', ['ap_action_queue_apply_claim','ap_action_queue_rust_run',
    'ap_action_queue_worker_run','ap_action_queue_error_context','ap_action_queue_backoff']);
const AP_ACTION_QUEUE_MAX_SECONDS = 600;
function ap_action_queue_lock_path(): string {return sys_get_temp_dir().'/vaak-action-test-'.getmypid().'.lock';}
function ap_db(): PDO {return !empty($GLOBALS['clicking']) ? $GLOBALS['click'] : $GLOBALS['db'];}
function ap_db_driver(PDO $db): string {return 'pgsql';}
function ap_db_last_insert_id($table,$key,$db): int {return (int)$db->lastInsertId('ap_action_queue_id_seq');}
function ap_signal_record(...$args): void {}
reference_load(dirname(__DIR__).'/ap-redis.php', ['ap_worker_backpressure_limit']);
function ap_redis_metric_inc(string $metric, int $amount = 1): void {
    if ($metric === 'worker_backpressure') $GLOBALS['pressureMetrics'] += $amount;
}
function ap_action_queue_clear_caches($owner,$platform): void {$GLOBALS['clears'][] = [$owner,$platform];}
function queue_click(string $name,bool $want=true,int $owner=1,array $receipt=[]): int {
    $platform = $name==='undo'?'bsky':'fedi';
    $GLOBALS['clicking']=true;
    $res=ap_action_queue_enqueue($owner,$platform,$name==='undo'?'boost':'follow','https://remote.test/'.$name,$want,['name'=>$name],$receipt);
    $GLOBALS['clicking']=false;
    if (!$res['ok']) throw new RuntimeException('enqueue failed');
    return $res['id'];
}
function ap_action_queue_execute($row,$payload,$receipt): array {
    $name=$payload['name'];
    $GLOBALS['calls'][]=[$name,$row['owner_user_id'],$row['desired_state'],$receipt];
    if ($row['desired_state']===0) return ['ok'=>true,'receipt'=>[]];
    if ($name==='undo') {
        $GLOBALS['key']=$payload['record_key'];
        queue_click($name,false);
        return ['ok'=>true,'receipt'=>['record_uri'=>'at://did:plc:test/app.bsky.feed.repost/'.$payload['record_key']]];
    }
    if ($name==='replace') queue_click($name,false,1,['follow_id'=>'new']);
    if ($name==='race_error') queue_click($name,false);
    if ($name==='leased') $GLOBALS['click']->exec("UPDATE ap_action_queue SET claimed_at='2099-01-01T00:00:00+00:00' WHERE id=".(int)$row['id']);
    if ($name==='trigger') queue_click('later',false);
    if (in_array($name,['retry','terminal','race_error'],true)) return ['ok'=>false,'error'=>'HTTP 503'];
    return ['ok'=>true,'receipt'=>['follow_id'=>'old']];
}
$count=0;
function check_action(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['count']++;
}
$schema=file_get_contents($api.'/ap-db.php');
if (!preg_match('/CREATE TABLE IF NOT EXISTS ap_action_queue \(.*?\n\);/s',$schema,$m)) throw new RuntimeException('Missing schema');
$db->exec(str_replace(['IF NOT EXISTS ','INTEGER PRIMARY KEY AUTOINCREMENT'],['','BIGSERIAL PRIMARY KEY'],$m[0]));
$old=gmdate('c',time()-1200);
$later=gmdate('c',time()+1200);
$read=static fn () => $db->query("SELECT target_key,status,revision,desired_state,confirmed_state,receipt_json,attempts,last_error_code,last_error_host
    FROM ap_action_queue WHERE owner_user_id=1 ORDER BY id")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
foreach (['php','rust'] as $engine) {
    putenv('VAAK_RUST_ACTION_DRAIN='.($engine==='php'?'0':'1'));
    $db->exec('DELETE FROM ap_action_queue');
    $calls=$clears=[];
    $ids=[];
    foreach (['undo','replace','race_error','leased','retry','terminal','stale','missing','live','delayed','trigger','later','bad'] as $name) $ids[$name]=queue_click($name);
    $other=queue_click('undo',true,2);
    $db->exec("UPDATE ap_action_queue SET next_attempt_at='$old';
        UPDATE ap_action_queue SET attempts=11 WHERE id={$ids['terminal']};
        UPDATE ap_action_queue SET status='processing',claimed_at='$old' WHERE id={$ids['stale']};
        UPDATE ap_action_queue SET status='processing' WHERE id={$ids['missing']};
        UPDATE ap_action_queue SET status='processing',claimed_at='$later' WHERE id={$ids['live']};
        UPDATE ap_action_queue SET next_attempt_at='$later' WHERE id IN ({$ids['delayed']},$other);
        UPDATE ap_action_queue SET payload_json='{' WHERE id={$ids['bad']}");
    $pressureMetrics = 0;
    $db->exec("INSERT INTO ap_action_queue(owner_user_id,platform,action_kind,target_key,desired_state,next_attempt_at,created_at,updated_at)
        SELECT 33,'fedi','follow','pressure-'||i,1,'2999','','' FROM generate_series(1,250) i");
    $stats = ap_action_queue_worker_run(2);
    check_action($pressureMetrics === 1 && !isset($stats['backpressure']), 'pressure metric exactly once');
    $db->exec("DELETE FROM ap_action_queue WHERE owner_user_id=33");
    check_action($stats['engine']===$engine && $stats['claimed']===1 && $stats['superseded']===1,'engine and pressure limit');
    $first=$read()['https://remote.test/undo'];
    $uri='at://did:plc:test/app.bsky.feed.repost/'.$key;
    check_action($first['status']==='pending' && $first['confirmed_state']===1 && $first['desired_state']===0 && json_decode($first['receipt_json'],true)['record_uri']===$uri,'undo inherits receipt');
    check_action(json_decode($db->query("SELECT payload_json FROM ap_action_queue WHERE id={$ids['undo']}")->fetchColumn(),true)['record_key']===$key,'stable record key');
    check_action(ap_action_queue_status(1,$other)===null && ap_action_queue_status(2,$other)['revision']===1,'owner isolation');
    $stats=ap_action_queue_worker_run(50);
    $rows=$read();
    $one=static fn ($name) => $rows['https://remote.test/'.$name];
    check_action($one('undo')['confirmed_state']===0 && $one('undo')['receipt_json']==='[]' && end($calls)[3]['record_uri']===$uri,'undo consumes receipt');
    check_action(json_decode($one('replace')['receipt_json'],true)['follow_id']==='new','new receipt wins');
    check_action($one('race_error')['attempts']===0 && $one('race_error')['last_error_code']===null,'old failure leaves new intent clean');
    check_action($one('leased')['status']==='processing' && $one('leased')['receipt_json']===null,'replacement lease preserved');
    check_action($one('retry')['attempts']===1 && $one('retry')['last_error_host']==='remote.test' && $one('retry')['last_error_code']===503,'retry metadata');
    check_action($one('terminal')['status']==='failed' && $one('terminal')['attempts']===12,'terminal boundary');
    check_action($one('stale')['status']==='succeeded' && $one('missing')['status']==='succeeded','lease recovery');
    check_action($one('live')['status']==='processing' && $one('delayed')['status']==='pending','live and delayed');
    check_action($one('later')['revision']===2 && $one('later')['status']==='pending','stale snapshot skipped');
    check_action($one('bad')['attempts']===1 && !in_array('bad',array_column($calls,0),true),'malformed payload');
    check_action(count($clears)===7,'cache invalidation');
    unset($stats['engine']);
    ksort($stats);
    if ($engine==='php') $expected=[$rows,$stats,$clears];
    else check_action($expected===[$rows,$stats,$clears],'row, counter and invalidation parity');
}
// Drop the acknowledgement after the first local commit. The next batch
// must skip it and process only the still-pending second row.
$db->exec('DELETE FROM ap_action_queue');
queue_click('first');
queue_click('second');
$calls=[];
$identity=$db->query("SELECT pg_backend_pid(), 'ap_action_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
$lost=false;
try {
    ap_rust_worker_exchange('action-drain', [
        '--backend',(string)$identity[0],'--table',(string)$identity[1],'--limit','2',
    ], static function (array $job) use ($db): string {
        check_action(count($job)===6 && $job['op']==='action','minimal claim message');
        $key=ap_action_queue_apply_claim($db,$job['id'],$job['revision'],$job['lease'],$job['terminal'],$job['delay']);
        check_action($key==='succeeded','commit before disconnect');
        throw new RuntimeException('fixture disconnect');
    });
} catch (RuntimeException $e) {
    $lost=$e->getMessage()==='fixture disconnect';
}
$rows=$read();
check_action($lost && $rows['https://remote.test/first']['status']==='succeeded' && $rows['https://remote.test/second']['status']==='pending','disconnect isolation');
check_action(ap_action_queue_worker_run(2)['succeeded']===1 && array_column($calls,0)===['first','second'],'no replay after commit');
putenv('VAAK_WORKER_BIN=/usr/bin/false');
check_action(ap_action_queue_worker_run(1)['engine']==='php','unavailable binary fallback');
echo "Action drain PASS ($count checks)\n";
