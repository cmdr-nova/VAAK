<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_race_fixture(;user=postgres)?$/D', getenv('AP_DB_DSN') ?: '')
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new LogicException('Disposable local fixture and worker required');
putenv('VAAK_REDIS_ENABLED=0');
require dirname(__DIR__).'/ap-blocklist-sync.php';
$db = ap_db();
$db->exec("SET statement_timeout='8s'");
$domain = 'race.invalid';
if (isset($argv[1])) {
    $id = (int)$argv[1];
    $sub = $db->query("SELECT * FROM blocklist_subscriptions WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
    $entries = [['domain'=>$domain, 'severity'=>'silence', 'comment'=>'fixture']];
    $result = ap_blocklist_exclusive($id, static fn () => ap_blocklist_apply($db,$id,$sub,
        static fn () => null, ['ok'=>true,'entries'=>$entries],false,true));
    echo json_encode($result);
    exit;
}
$n = 0;
$check = static function (bool $ok, string $label) use (&$n) {
    if (!$ok) throw new LogicException($label);
    $n++;
};
$check(!$db->query('SELECT EXISTS(SELECT FROM ap_blocks) OR EXISTS(SELECT FROM blocklist_subscriptions)
    OR EXISTS(SELECT FROM blocklist_subscription_entries)')->fetchColumn(), 'empty fixture');
$url = 'https://one.invalid/list';
$id = ap_blocklist_subscribe($url,'list')['id'];
$other = ap_blocklist_subscribe('https://two.invalid/list','list')['id'];
$owners = static fn () => (int)$db->query("SELECT count(*) FROM blocklist_subscription_entries WHERE domain='race.invalid'")->fetchColumn();
$current = static fn () => $db->query("SELECT * FROM ap_blocks WHERE value='race.invalid'")->fetch(PDO::FETCH_ASSOC);
// Parent deliberately holds the same key as a manual edit. Wait for the
// child to finish comparison and actually block on that key before editing.
$race = static function (callable $edit, bool $native) use ($db,$id,$other,$url,$check) {
    putenv('VAAK_RUST_BLOCKLIST_PLAN='.($native?'1':'0'));
    $db->query("SELECT pg_advisory_lock(174301,hashtext('race.invalid'))")->closeCursor();
    $proc = proc_open([PHP_BINARY,__FILE__,(string)$id],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    fclose($pipes[0]);
    try {
        $end = microtime(true)+5;
        do {
            $waiting = $db->query("SELECT EXISTS(SELECT FROM pg_locks WHERE locktype='advisory'
                AND classid=174301 AND NOT granted AND pg_backend_pid()=ANY(pg_blocking_pids(pid)))")->fetchColumn();
            if ($waiting) break;
            usleep(10000);
        } while (microtime(true)<$end);
        $check((bool)$waiting,'child waiting on domain');
        $check(!ap_blocklist_unsubscribe($id)['ok'],'busy unsubscribe');
        $check(!ap_blocklist_subscribe($url,'block')['ok'],'busy settings edit');
        $check(ap_blocklist_exclusive($other,static fn () => ['ok'=>true])['ok'],'independent list');
        $check(ap_block_upsert('domain','independent.invalid','mute')['ok'],'unrelated domain');
        $edit();
    } finally {
        $db->query("SELECT pg_advisory_unlock(174301,hashtext('race.invalid'))")->closeCursor();
    }
    $result = json_decode(stream_get_contents($pipes[1]),true);
    fclose($pipes[1]);
    $check(proc_close($proc)===0 && $result['ok'] && !$result['added'] && !$result['changed'],'stale write skipped');
};
$manual = static fn () => ap_block_upsert('domain',$domain,'block','manual');
$race($manual,true);
$check($current()['reason']==='manual' && !$owners(),'manual add wins');
ap_block_remove((int)$current()['id']);
$check(ap_blocklist_put($id,$domain,'block','add','original'),'seed change');
$race($manual,false);
$check($current()['reason']==='manual' && !$owners(),'manual replacement wins');
$check(!ap_blocklist_drop_entry($id,$domain) && $current()['reason']==='manual','stale drop');
ap_block_remove((int)$current()['id']);
ap_blocklist_put($id,$domain,'block','add','original');
$race(static fn () => ap_block_remove((int)$current()['id']),true);
$check(!$current() && $owners()===1,'manual lift preserved');
$check(!ap_blocklist_put($other,$domain,'block','add','other') && !$current(),'another subscription respects manual lift');
ap_blocklist_drop_entry($id,$domain);
ap_blocklist_put($other,$domain,'block','add','other');
$race($manual,true);
$check(!$owners() && $current()['reason']==='manual','stale adoption rejected');
ap_block_remove((int)$current()['id']);
ap_blocklist_put($other,$domain,'mute','add','other');
ap_blocklist_put($id,$domain,'block','add','conflict');
$check($owners()===2 && $current()['kind']==='mute','concurrent addition shares live kind');
$check(ap_blocklist_unsubscribe($other)['removed']===0 && $owners()===1,'shared removal');
$check(ap_blocklist_unsubscribe($id)['removed']===1 && !$current(),'last list removal');
$id = ap_blocklist_subscribe($url,'list')['id'];
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at)
    VALUES(71,'test','','test','https://mkultra.monster/users/test','','')");
$db->exec("INSERT INTO following(owner_actor_id,actor_id,followed_at,host,follow_state)
    VALUES ('https://mkultra.monster/users/test','https://race.invalid/test','','race.invalid','accepted')");
$db->exec("ALTER TABLE blocklist_subscription_entries ADD CONSTRAINT fixture_fail CHECK (domain <> 'race.invalid')");
try {
    ap_blocklist_put($id,$domain,'block','add','rollback');
    throw new LogicException('expected failure');
} catch (PDOException $e) {
    $check($e->getCode()==='23514' && !$current() && !$db->inTransaction(),'atomic rollback');
}
$db->exec("ALTER TABLE blocklist_subscription_entries DROP CONSTRAINT fixture_fail");
$check(!$db->query('SELECT count(*) FROM ap_action_queue')->fetchColumn(),'rollback leaves no Undo');
$check((int)$db->query("SELECT count(*) FROM following WHERE host='race.invalid'")->fetchColumn()===1,'rollback keeps follow without dispatch');
$check(ap_blocklist_put($id,$domain,'block','add','success') &&
    (int)$db->query("SELECT count(*) FROM ap_action_queue WHERE owner_user_id=71 AND status='pending'")->fetchColumn()===1,'one durable Undo at commit');
echo "blocklist race PASS ($n checks)\n";
