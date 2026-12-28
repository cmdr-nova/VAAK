<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
$worker = getenv('VAAK_WORKER_BIN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_blocklist_fixture(;user=postgres)?$/D', $dsn)
    || !is_executable($worker)) throw new LogicException('Use a migrated local vaak_blocklist_fixture and compiled worker');
putenv('VAAK_REDIS_ENABLED=0');
putenv('VAAK_RUST_BLOCKLIST_PLAN=1');
require dirname(__DIR__).'/ap-blocklist-sync.php';
require dirname(__DIR__).'/ap-blocklist-plan-cli.php';
$db = ap_db();
$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) throw new LogicException($why);
    $n++;
};
$check(!$db->query('SELECT EXISTS(SELECT FROM ap_blocks) OR EXISTS(SELECT FROM blocklist_subscriptions)
    OR EXISTS(SELECT FROM blocklist_subscription_entries)')->fetchColumn(), 'empty fixture required');
$db->exec("INSERT INTO blocklist_subscriptions(id,url,created_at) VALUES
    (1,'https://one.invalid/list',''),(2,'https://two.invalid/list','');
    INSERT INTO blocklist_subscription_entries VALUES
    (1,'changed.invalid','block',''),(1,'lifted.invalid','mute',''),(1,'gone.invalid','block',''),
    (2,'gone.invalid','block',''),(2,'shared.invalid','suspend','');
    INSERT INTO ap_blocks(scope,value,kind,created_at,updated_at) VALUES
    ('domain','changed.invalid','block','',''),('domain','manual.invalid','mute','',''),
    ('domain','shared.invalid','suspend','',''),('domain','gone.invalid','block','',''),
    ('actor','actor.invalid','block','','')");
$desired = [];
foreach (['manual','changed','shared','lifted','actor','new'] as $d) {
    $desired["$d.invalid"] = ['kind'=>$d==='changed'?'mute':'block','comment'=>"reason $d"];
}
$compare = static function (array $wanted) use ($db,$check): array {
    $php = ap_blocklist_compare($db,1,$wanted,0,false,false);
    $rust = ap_blocklist_native_plan($db,1,$wanted);
    $check(is_array($rust),'real Rust process');
    sort($php['drop']);
    sort($rust['drop']);
    $check($php===$rust,'PHP and Rust action parity');
    return $rust;
};
$plan = $compare($desired);
$check($plan['change']===['changed.invalid'=>'mute'] && $plan['adopt']===['shared.invalid'=>'suspend'], 'ownership and severity');
$check(array_keys($plan['add'])===['actor.invalid','new.invalid'] && $plan['drop']===['gone.invalid'], 'manual block, lift and actor isolation');
$check(count($compare([])['drop'])===3, 'empty comparison');
$check(ap_blocklist_compare($db,1,[],3,false,true)['held']!==null,'empty hold');
$check(ap_blocklist_compare($db,1,$desired,20,false,true)['held']!==null,'shrink hold');
$check(ap_blocklist_compare($db,1,$desired,20,true,false)===$plan,'forced admin path');
$large = $desired;
for ($i=19994; $i>0; $i--) $large["d$i.invalid"]=['kind'=>'mute','comment'=>''];
$full = $compare($large);
$check(array_slice($full['add'],0,300,true)===array_slice($large,4,300,true),'source order across cap');
$check(!ap_blocklist_drop_entry(1,'manual.invalid') && !ap_blocklist_drop_entry(1,'gone.invalid'), 'stale and shared removals');
$check((int)$db->query('SELECT count(*) FROM ap_blocks')->fetchColumn()===5, 'manual and shared blocks retained');
$db->beginTransaction();
$check(ap_blocklist_native_plan($db,1,$desired)===null,'caller transaction stays local');
$db->rollBack();
foreach (['off','missing'] as $mode) {
    putenv('VAAK_RUST_BLOCKLIST_PLAN='.($mode==='off'?'0':'1'));
    putenv('VAAK_WORKER_BIN='.($mode==='off'?$worker:'/missing/worker'));
    $check(ap_blocklist_compare($db,1,$desired,0,false,true)===ap_blocklist_compare($db,1,$desired,0,false,false),$mode);
}
putenv('VAAK_WORKER_BIN='.$worker);
// Exercise the timer launcher with an isolated HTTP stand-in for the fetcher.
// Only adopt an existing shared row, never invoke live federation.
$db->exec('UPDATE blocklist_subscriptions SET enabled=0 WHERE id=2');
$server = stream_socket_server('tcp://127.0.0.1:0');
putenv('VAAK_BLOCKLIST_FETCH_URL=http://'.stream_socket_get_name($server,false).'/internal/blocklist/fetch');
putenv('VAAK_ADMIN_READ_SECRET='.bin2hex(random_bytes(32)));
putenv('VAAK_BLOCKLIST_SYNC=1');
foreach (['changed','held','failed','adopt'] as $mode) {
    // An unknown shared kind makes the real worker reject the comparison after handshake.
    $kind = $mode==='failed' ? 'invalid' : 'suspend';
    $db->prepare("UPDATE ap_blocks SET kind=? WHERE value='shared.invalid'")->execute([$kind]);
    $db->exec('UPDATE blocklist_subscriptions SET enabled=1,last_count=4,last_synced_at=NULL,last_status=NULL WHERE id=1');
    $proc = proc_open([PHP_BINARY,dirname(__DIR__).'/ap-blocklist-sync-worker.php'],
        [['pipe','r'],['pipe','w'],STDERR],$pipes);
    fclose($pipes[0]);
    $client = stream_socket_accept($server,5);
    $check((bool)$client,'timer requested list');
    $len = 0;
    while (($line = fgets($client)) !== false && trim($line)!=='') {
        if (stripos($line,'Content-Length:')===0) $len=(int)substr($line,15);
    }
    $request=json_decode(stream_get_contents($client,$len),true);
    $check($request['url']==='https://one.invalid/list','disabled subscription skipped');
    if ($mode==='changed') $db->exec('UPDATE blocklist_subscriptions SET enabled=0 WHERE id=1');
    $entries = $mode==='held' ? [] : [
        ['domain'=>'shared.invalid'],['domain'=>'changed.invalid'],['domain'=>'lifted.invalid','severity'=>'silence'],
    ];
    $body = json_encode(['protocol_version'=>1,'ok'=>true,'entries'=>$entries]);
    fwrite($client,"HTTP/1.1 200 OK\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    fclose($client);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $check(proc_close($proc)===0 && str_contains($out,'attempted 1 list'), 'timer exited cleanly');
    $status = $db->query('SELECT last_status FROM blocklist_subscriptions WHERE id=1')->fetchColumn();
    $check(match ($mode) {
        'changed', 'failed' => $status===null,
        'held' => str_contains($status,'empty'),
        'adopt' => str_contains($status,'3 domains: 0 added'),
    },'status after '.$mode);
    $shared = $db->query("SELECT kind FROM blocklist_subscription_entries WHERE subscription_id=1 AND domain='shared.invalid'")->fetchColumn();
    $check($shared===($mode==='adopt'?'suspend':false),'adoption after '.$mode);
}
fclose($server);
echo "blocklist plan PASS ($n checks)\n";
