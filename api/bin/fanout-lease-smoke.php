<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Run the fallback launcher against temporary tables. No keys, DNS or HTTP.
$dsn = getenv('FANOUT_LEASE_TEST_DSN') ?: 'sqlite::memory:';
$db = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$api = dirname(__DIR__);
require $api.'/ap-fanout-host.php';
if (function_exists('ap_fanout_host_note_terminal')) throw new RuntimeException('Worker code loaded on shared path');
require $api.'/ap-fanout-worker-effects.php';
function ap_db(): PDO { return $GLOBALS['db']; }
$checks=0;
function check_fanout(bool $ok, string $label): void {
    $GLOBALS['checks']++;
    if (!$ok) throw new RuntimeException($label);
}
function ap_deliver_signed_json($inbox,$activity,...$args): bool {
    $GLOBALS['sends'][]=$activity['id'];
    if (str_starts_with($activity['id'],'late')) {
        ap_db()->prepare("UPDATE ap_fanout_delivery_queue SET claimed_at='2999' WHERE inbox_url=?")->execute([$inbox]);
    }
    $GLOBALS['ap_delivery_last_error']='HTTP 410 Gone';
    return str_ends_with($activity['id'],'success');
}
$db->exec("CREATE TEMP TABLE ap_fanout_delivery_queue (
    id integer primary key, inbox_url text, activity_json text, key_id text, priv_path text,
    status text, priority integer, attempts integer, next_attempt_at text, claimed_at text, last_error text, updated_at text)");
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMP TABLE',ap_fanout_host_sqlite_ddl()));
$db->exec("INSERT INTO ap_fanout_host_health (host,updated_at) VALUES ('*','2000')");
$GLOBALS['ap_fanout_host_table_ready']=true;
$host='fixture-'.bin2hex(random_bytes(6)).'.invalid';
$add=$db->prepare("INSERT INTO ap_fanout_delivery_queue VALUES (?, ?, ?, 'key','path', ?, 50,0, ?, ?, NULL,'2000')");
foreach (['late-success','late-error','success','gone','bluesky','future','live','probe'] as $index=>$name) {
    $add->execute([$index+1,"https://$name.$host/inbox",json_encode(['id'=>$name,'actor'=>$name==='bluesky'?'did:plc:fixture':'https://example.test/a']),
        in_array($name,['live','bluesky'],true)?'processing':'pending',$name==='future'?'2999':'2000',$name==='live'?'2999':null]);
}
$inbox="https://probe.$host/inbox";
check_fanout(ap_fanout_claim($db,6,"https://future.$host/inbox")===null,'future retry');
check_fanout(ap_fanout_claim($db,8,'wrong')===null,'changed inbox');
$db->exec("UPDATE ap_fanout_delivery_queue SET last_error='host-probe' WHERE id=8");
$old=ap_fanout_claim($db,8,$inbox);
check_fanout($old['last_error']==='host-probe','fresh probe');
check_fanout(ap_fanout_claim($db,8,$inbox)===null,'exclusive claim');
$db->exec("UPDATE ap_fanout_delivery_queue SET claimed_at='new' WHERE id=8");
foreach (['succeeded','failed','pending'] as $status) check_fanout(!ap_fanout_finish($db,$old,$status,null,null),'reject stale '.$status);
$db->exec("DELETE FROM ap_fanout_delivery_queue WHERE id=8");
$db->exec("INSERT INTO ap_fanout_host_health (host,consecutive_terminal_failures,updated_at) VALUES ('late-success.$host', 1, '2000')");
$dir=sys_get_temp_dir().'/vaak-fanout-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('fixture directory');
$files=['ap-db.php','ap-auth.php','ap-r2.php','ap-bsky.php','ap-inbox.php','ap-fanout-worker-effects.php'];
try {
    foreach ($files as $file) file_put_contents("$dir/$file",'<?php');
    copy($api.'/ap-fanout-delivery-worker.php',"$dir/ap-fanout-delivery-worker.php");
    $sends=[];
    $stats=(static function ($dir) {
        $argv=['fixture'];
        require "$dir/ap-fanout-delivery-worker.php";
        return $stats;
    })($dir);
    check_fanout($stats===['claimed'=>5,'succeeded'=>1,'retried'=>0,'failed'=>2],'counts');
    check_fanout($sends===['late-success','late-error','success','gone'],'no Bluesky or delayed deliveries');
    $rows=$db->query('SELECT id,status,attempts,claimed_at,last_error FROM ap_fanout_delivery_queue')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    foreach ([1,2,7] as $id) check_fanout($rows[$id]['claimed_at']==='2999' && $rows[$id]['status']==='processing','protected lease');
    check_fanout($rows[5]['attempts']===2 && $rows[5]['last_error']==='Bluesky activity is not delivered','missing lease recovery and Bluesky guard');
    check_fanout($rows[4]['status']==='failed' && $rows[3]['status']==='succeeded','accepted completions');
    $health=$db->query('SELECT host,consecutive_terminal_failures FROM ap_fanout_host_health')->fetchAll(PDO::FETCH_KEY_PAIR);
    check_fanout(!isset($health["late-error.$host"]) && $health["late-success.$host"]===1,'no stale health writes');
    check_fanout(!file_exists(ap_fanout_circuit_file("late-error.$host")),'no stale circuit update');
} finally {
    foreach ([...$files,'ap-fanout-delivery-worker.php'] as $file) @unlink("$dir/$file");
    @rmdir($dir);
}
echo "Fanout lease PASS ($checks checks)\n";
