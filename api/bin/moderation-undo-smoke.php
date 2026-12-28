<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_undo_fixture(;user=postgres)?$/D',getenv('AP_DB_DSN') ?: '')
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Fresh disposable PostgreSQL fixture and worker required');
putenv('VAAK_REDIS_ENABLED=0');
putenv('VAAK_RUST_ACTION_DRAIN=1');
require dirname(__DIR__).'/ap-db.php';
require dirname(__DIR__).'/ap-action-queue.php';
require dirname(__DIR__).'/ap-action-queue-effects.php';
$db = ap_db();
$actor = 'https://mkultra.monster/users/undo_test';
$target = 'https://remote.invalid/users/target';
$sent = [];
$mode = $argv[1] ?? '';
// Stand-ins for credentials and HTTP only. Exercise the real action claim and acknowledgement.
function ap_actor_key_paths($key) { return ['private'=>'fixture']; }
function ap_identity_for_local_actor($local) { return ['id'=>$local,'key_id'=>$local.'#main-key','priv'=>'fixture']; }
function ap_fetch_actor_doc($target) {
    if ($GLOBALS['mode']==='refollow') ($GLOBALS['follow'])();
    return ['id'=>$target,'inbox'=>'https://remote.invalid/inbox'];
}
function ap_resolve_personal_inbox_from_actor_doc($doc) { return $doc['inbox']; }
function ap_deliver_signed_json($inbox,$body,$key,$priv,$timeout) {
    if ($GLOBALS['db']->inTransaction() || $key!==$GLOBALS['actor'].'#main-key') throw new LogicException('wrong sender or open transaction');
    if ($GLOBALS['mode']==='lost-ack') {
        echo json_encode($body,JSON_THROW_ON_ERROR);
        exit(72);
    }
    $GLOBALS['sent'][]=$body;
    return $GLOBALS['mode']!=='offline';
}
$follow = static function () use ($db,$actor,$target) {
    $db->prepare("INSERT INTO following(owner_actor_id,actor_id,host,followed_at,follow_state,follow_activity_id)
        VALUES(?,?,'remote.invalid','','accepted',?)")->execute([$actor,$target,$actor.'/follows/original']);
};
if ($mode==='committed') {
    ap_block_upsert('domain','remote.invalid','block');
    exit(71);
}
if ($mode==='lost-ack') {
    ap_action_queue_rust_run($db,1);
    exit(1);
}
$n=0;
$check = static function (bool $ok,string $why) use (&$n) {
    if (!$ok) throw new LogicException($why);
    $n++;
};
$interrupt = static function (string $phase,int $code) use ($check) {
    $p=proc_open([PHP_BINARY,__FILE__,$phase],[['pipe','r'],['pipe','w'],STDERR],$pipes);
    fclose($pipes[0]);
    $out=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $check(proc_close($p)===$code,'forced stop '.$phase);
    return $out;
};
$job = static fn () => $db->query("SELECT * FROM ap_action_queue WHERE owner_user_id=71")->fetch(PDO::FETCH_ASSOC);
$check(!$db->query('SELECT count(*) FROM ap_action_queue')->fetchColumn(),'empty action queue');
$db->prepare("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at)
    VALUES(71,'undo_test','','undo_test',?,'','')")->execute([$actor]);
$follow();
$db->prepare("INSERT INTO following(owner_actor_id,actor_id,host,followed_at,follow_state)
    VALUES(?,'https://bsky.app/profile/did:plc:abc','remote.invalid','','accepted')")->execute([$actor]);
ap_block_upsert('domain','remote.invalid','mute');
$check(!$job() && (int)$db->query('SELECT count(*) FROM following')->fetchColumn()===2,'mute leaves follows');
$interrupt('committed',71);
$check(!$db->query('SELECT count(*) FROM following')->fetchColumn(),'committed deletion');
$check($job()['status']==='pending' && (int)$db->query('SELECT count(*) FROM ap_action_queue')->fetchColumn()===1,'one Fediverse intent only');
ap_block_upsert('domain','remote.invalid','block');
$check((int)$job()['revision']===1,'repeat without relationship is inert');
$first=json_decode($interrupt('lost-ack',72),true,16,JSON_THROW_ON_ERROR);
$check($job()['status']==='processing','acknowledgement lost');
$check(ap_action_queue_rust_run($db,1)['claimed']===0,'live lease protected');
$db->exec("UPDATE ap_action_queue SET claimed_at='2000-01-01T00:00:00+00:00'");
$check(ap_action_queue_rust_run($db,1)['succeeded']===1 && $sent===[$first],'recovered identical signed payload');
$check($first['actor']===$actor && $first['to']===[$target] && $first['object']['id']===$actor.'/follows/original'
    && $first['object']['object']===$target && $first['type']==='Undo','sender, recipient and original follow');
$check(ap_action_queue_rust_run($db,1)['claimed']===0,'no replay after completion');
$follow();
ap_block_upsert('actor',$target,'block');
$check((int)$job()['revision']===2 && $job()['status']==='pending','actor block starts fresh revision');
$mode='offline';
$check(ap_action_queue_rust_run($db,1)['retried']===1 && $job()['status']==='pending','network failure retries');
$check(count($sent)===2 && $sent[1]['id']!==$first['id'],'new revision has distinct Undo');
$db->exec("UPDATE ap_action_queue SET next_attempt_at='2000-01-01T00:00:00+00:00'");
$mode='refollow';
$check(ap_action_queue_rust_run($db,1)['succeeded']===1 && count($sent)===2,'refollow during discovery cancels stale delivery');
$check((int)$db->query('SELECT count(*) FROM following')->fetchColumn()===1,'new follow retained');
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at)
    VALUES(72,'undoxtest','','undoxtest','https://mkultra.monster/users/undoxtest','','');
    INSERT INTO following(owner_actor_id,actor_id,host,followed_at,follow_state)
    VALUES('https://mkultra.monster/users/undoxtest','https://remote.invalid/users/target','remote.invalid','','accepted')");
$personal=ap_user_block_add(71,'domain','remote.invalid');
$check(!empty($personal['unfollowed']['queued']) && $job()['revision']==3,'personal domain queued');
$check($db->query('SELECT owner_actor_id FROM following')->fetchAll(PDO::FETCH_COLUMN)===['https://mkultra.monster/users/undoxtest']
    && !$db->query('SELECT count(*) FROM ap_action_queue WHERE owner_user_id=72')->fetchColumn(),'personal owner isolation');
$mode='ok';
$check(ap_action_queue_rust_run($db,1)['succeeded']===1 && count($sent)===3,'personal delivery');
$follow();
ap_user_block_add(71,'domain','remote.invalid');
$db->exec("UPDATE ap_users SET disabled_at='disabled' WHERE id=71");
$check(ap_action_queue_rust_run($db,1)['retried']===1 && count($sent)===3,'disabled owner cannot sign');
$db->exec("UPDATE ap_users SET disabled_at=NULL WHERE id=71;
    UPDATE ap_action_queue SET next_attempt_at='2000-01-01T00:00:00+00:00'");
putenv('VAAK_RUST_ACTION_DRAIN=0');
$fallback=ap_action_queue_worker_run(1);
$check($fallback['engine']==='php' && $fallback['succeeded']===1 && count($sent)===4,'PHP fallback recovers same intent');
$follow();
ap_user_block_add(71,'domain','remote.invalid');
$previous=$job();
$click=ap_action_queue_enqueue(71,'fedi','follow',$target,true,['actor'=>$target]);
$check($click['ok'] && $job()['revision']>$previous['revision'] && $job()['desired_state']==1
    && !isset(json_decode($job()['payload_json'],true)['moderation_undo']),'new queued follow supersedes Undo');
echo "moderation Undo PASS ($n checks)\n";
