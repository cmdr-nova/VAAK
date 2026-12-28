<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Run only on a fresh disposable database. All network effects are recorded.
$dsn = getenv('PUBLISH_QUEUE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_publish_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable PostgreSQL and worker required');
putenv('AP_DB_DSN=' . $dsn);
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
require dirname(__DIR__) . '/ap-action-queue.php';
require dirname(__DIR__) . '/ap-publish-delivery.php';
if (function_exists('ap_action_queue_execute') || function_exists('ap_publish_delivery_execute')) throw new RuntimeException('Worker leaked into request library');
require dirname(__DIR__) . '/ap-publish-delivery-effects.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_actor_key_paths(): void {}
function ap_request_actor_set($key): void {}
function ap_log($msg): void {}
require_once __DIR__.'/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-redis.php', ['ap_worker_backpressure_limit']);
function ap_redis_metric_inc(string $metric, int $amount = 1): void {
    if ($metric === 'worker_backpressure') $GLOBALS['pressureMetrics'] += $amount;
}
function ap_deliver_public_activity($activity): array {
    $note = $activity['object']['id'];
    $GLOBALS['effects'][] = ['public',$GLOBALS['vaak_owner_id'],$note];
    if ($note === 'replaced') ap_db()->exec("UPDATE ap_publish_delivery_queue SET claimed_at='2099-01-01T00:00:00+00:00' WHERE note_id='replaced'");
    return [];
}
function ap_deliver_followers_activity($activity): array {
    $GLOBALS['effects'][] = ['followers',$GLOBALS['vaak_owner_id'],$activity['object']['id']];
    return [];
}
function ap_bsky_crosspost_status($owner, $note): array {
    $GLOBALS['effects'][] = ['mirror',$owner,$note];
    if ($note === 'partial' && $GLOBALS['fail']) throw new RuntimeException('simulated interruption');
    return ['ok'=>true,'skipped'=>true];
}
$count=0;
function verify_publish(bool $ok, string $label): void {
    $GLOBALS['count']++;
    if (!$ok) throw new RuntimeException($label);
}
$ddl = file_get_contents(dirname(__DIR__).'/migrations/20260915_publish_delivery_queue_postgres.sql');
$db->exec(explode('GRANT ', $ddl)[0]);
$db->exec("ALTER TABLE ap_publish_delivery_queue ADD COLUMN priority INTEGER NOT NULL DEFAULT 50;
CREATE TABLE ap_users(id bigint PRIMARY KEY, actor_key text, actor_id text, disabled_at text);
INSERT INTO ap_users VALUES (1,'a','https://test/a',NULL),(2,'b','https://test/b',NULL),(3,'c','https://test/c','disabled');
CREATE TABLE outbox_notes(id text PRIMARY KEY, raw_create_json text, to_json text, cc_json text)");
$old = gmdate('c',time()-1200);
$later = gmdate('c',time()+1200);
$add = $db->prepare('INSERT INTO outbox_notes VALUES (?, ?, NULL, NULL)');
$read = static fn () => ap_db()->query('SELECT note_id,status,attempts,payload_json,last_error FROM ap_publish_delivery_queue ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
foreach (['php','rust'] as $engine) {
    putenv('VAAK_RUST_PUBLISH_QUEUE='.($engine==='php'?'0':'1'));
    $db->exec('DELETE FROM ap_publish_delivery_queue; DELETE FROM outbox_notes');
    $effects = [];
    $fail = true;
    foreach (['local','private','unlisted','public','partial','disabled','invalid','missing','direct','replaced','expired','terminal','live','delayed','no_lease','last_try'] as $name) {
        $owner = match($name) {'private'=>2,'disabled','last_try'=>3,default=>1};
        $visibility = in_array($name,['private','unlisted','direct'],true) ? $name : (in_array($name,['public','partial','replaced'],true) ? 'public':'local');
        $add->execute([$name,json_encode(['actor'=>'https://test/'.chr(96+$owner),'object'=>['id'=>$name]])]);
        ap_publish_delivery_enqueue($owner,$name,['visibility'=>$visibility]);
    }
    $db->exec("UPDATE ap_publish_delivery_queue SET next_attempt_at='$old';
        UPDATE ap_publish_delivery_queue SET priority=10 WHERE note_id='public';
        UPDATE ap_publish_delivery_queue SET status='processing',claimed_at='$old' WHERE note_id IN ('expired','terminal');
        UPDATE ap_publish_delivery_queue SET status='processing' WHERE note_id='no_lease';
        UPDATE ap_publish_delivery_queue SET attempts=11 WHERE note_id IN ('terminal','last_try');
        UPDATE ap_publish_delivery_queue SET status='processing',claimed_at='$later' WHERE note_id='live';
        UPDATE ap_publish_delivery_queue SET next_attempt_at='$later' WHERE note_id='delayed';
        UPDATE ap_publish_delivery_queue SET payload_json='{' WHERE note_id='invalid';
        UPDATE ap_publish_delivery_queue SET payload_json='{}' WHERE note_id='missing'");
    $pressureMetrics = 0;
    $db->exec("INSERT INTO ap_publish_delivery_queue(owner_user_id,note_id,payload_json,next_attempt_at,created_at,updated_at)
        SELECT 33,'pressure-'||i,'{}','2999','','' FROM generate_series(1,1000) i");
    $stats = ap_publish_delivery_worker_run(3);
    verify_publish($pressureMetrics === 1 && !isset($stats['backpressure']), 'pressure metric exactly once');
    $db->exec("DELETE FROM ap_publish_delivery_queue WHERE owner_user_id=33");
    verify_publish(($stats['engine']??'')===$engine && $stats['claimed']===1 && $stats['succeeded']===1,'engine, pressure limit');
    verify_publish($effects===[['public',1,'public'],['mirror',1,'public']],'priority and mirror');
    $stats=ap_publish_delivery_worker_run(50);
    $rows=$read();
    verify_publish($stats['superseded']===1 && $rows['replaced']['status']==='processing' && !str_contains($rows['replaced']['payload_json'],'fedi_done'),'superseded checkpoint');
    verify_publish($rows['terminal']['status']==='failed' && $rows['last_try']['status']==='failed' && $rows['last_try']['attempts']===12,'terminal attempts');
    verify_publish($rows['expired']['attempts']===1 && $rows['no_lease']['status']==='succeeded' && $rows['live']['status']==='processing' && $rows['delayed']['status']==='pending','leases and delayed rows');
    foreach (['disabled','invalid','missing','direct'] as $name) verify_publish($rows[$name]['status']==='pending' && $rows[$name]['attempts']===1,$name);
    verify_publish(array_slice($effects,2)===[['followers',2,'private'],['followers',1,'unlisted'],['public',1,'partial'],['mirror',1,'partial'],['public',1,'replaced']], 'owner, visibility and missing data');
    verify_publish($rows['partial']['status']==='pending' && json_decode($rows['partial']['payload_json'],true)['fedi_done'],'checkpoint retained');
    $fail=false;
    $db->exec("UPDATE ap_publish_delivery_queue SET next_attempt_at='$old' WHERE note_id='partial'");
    $effects=[];
    ap_publish_delivery_worker_run(1);
    verify_publish($effects===[['mirror',1,'partial']] && $read()['partial']['status']==='succeeded','resume only incomplete mirror');
    if ($engine==='php') $expected=$rows;
    else verify_publish($expected===$rows, 'all stored outcomes match PHP');
}
// Disconnect after the PHP delivery checkpoints but before acknowledging Rust.
// The second row must still be pending. Recovery must not send the first twice.
$db->exec('DELETE FROM ap_publish_delivery_queue');
foreach (['interrupted','untouched'] as $name) {
    $add->execute([$name,json_encode(['actor'=>'https://test/a','object'=>['id'=>$name]])]);
    ap_publish_delivery_enqueue(1,$name,['visibility'=>'public']);
}
$effects=[];
$identity=$db->query("SELECT pg_backend_pid(), 'ap_publish_delivery_queue'::regclass::oid")->fetch(PDO::FETCH_NUM);
$lost=false;
try {
    ap_rust_worker_exchange('publish-queue', [
        '--backend',(string)$identity[0],'--table',(string)$identity[1],'--limit','2',
    ], static function (array $job): string {
        verify_publish(count($job)===3 && $job['op']==='deliver', 'no post payload on pipe');
        verify_publish(ap_publish_delivery_apply($job['id'],$job['lease'])['ok'], 'checkpoint before disconnect');
        throw new RuntimeException('fixture disconnect');
    });
} catch (RuntimeException $e) {
    $lost=$e->getMessage()==='fixture disconnect';
}
$rows=$read();
verify_publish($lost && $rows['interrupted']['status']==='processing' && $rows['untouched']['status']==='pending','lost acknowledgement and no preclaim');
$db->exec("UPDATE ap_publish_delivery_queue SET claimed_at='$old' WHERE note_id='interrupted'");
verify_publish(ap_publish_delivery_worker_run(2)['succeeded']===2, 'recover after lease expiry');
verify_publish($effects===[['public',1,'interrupted'],['mirror',1,'interrupted'],['public',1,'untouched'],['mirror',1,'untouched']], 'no repeat of checkpointed effects');
$bin=getenv('VAAK_WORKER_BIN');
putenv('VAAK_WORKER_BIN=/usr/bin/false');
verify_publish(ap_publish_delivery_worker_run(2)['engine']==='php','old binary fallback');
putenv('VAAK_WORKER_BIN='.$bin);
echo "Publication queue PASS ($count checks)\n";
