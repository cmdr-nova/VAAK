<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
// Fresh PostgreSQL and isolated Redis only. No federation transport.
$dsn = getenv('POLL_TALLY_TEST_DSN') ?: '';
$port = (int) getenv('POLL_TALLY_TEST_REDIS_PORT');
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_tally_fixture$/D', $dsn)
    || $port < 1 || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixtures required');
putenv('AP_DB_DSN='.$dsn);
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$redis = new Redis();
$redis->connect('127.0.0.1',$port);
$redis->select(13);
if ($redis->dbSize() !== 0) throw new RuntimeException('Expected empty Redis test DB');
$api = dirname(__DIR__);
require __DIR__.'/migration-reference-functions.php';
require $api.'/ap-poll-tally-worker.php';
reference_load($api.'/ap-db.php',['ap_note_with_poll_tally','ap_note_addressed_public']);
reference_load($api.'/ap-inbox.php',['ap_poll_tally_after_vote','ap_poll_tally_update_activity','ap_poll_tally_publish']);
const AP_POLL_TALLY_GAP_SECS = 180;
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_redis_client($purpose): ?Redis { return $GLOBALS['redis']; }
function ap_as2_ensure_top_context($update) { return $update; }
function ap_log($text): void {}
function ap_actor_delivery_inboxes($voter): array { $GLOBALS['lookups'][]=$voter; return [$voter.'/inbox']; }
function ap_deliver_public_activity($update,$extra,$skip) {
    if (!empty($GLOBALS['throw'])) throw new RuntimeException('fixture interruption');
    if (!empty($GLOBALS['vote_during_send'])) ap_poll_tally_after_vote(1);
    $GLOBALS['calls'][]=['public',$update['object']['id'],$extra,$skip];
    return [];
}
function ap_deliver_followers_activity($update,$extra=[]) {
    $GLOBALS['calls'][]=['followers',$update['object']['id'],$extra];
    return [];
}
$count=0;
function verify_tally($ok,$why): void {
    if (!$ok) throw new RuntimeException($why);
    $GLOBALS['count']++;
}
$db->exec("CREATE TABLE masto_statuses(local_id bigint primary key,note_id text unique,visibility text);
    CREATE TABLE masto_polls(local_id bigint primary key,status_local_id bigint unique,note_id text unique,
        expires_at text,options_json text,voters_json text,voters_count int);
    CREATE TABLE outbox_notes(id text primary key,raw_create_json text)");
$actor='https://mkultra.monster/users/a_b';
$prefix=$actor.'/notes/';
$public='https://www.w3.org/ns/activitystreams#Public';
$followers=$actor.'/followers';
$now=time();
$add=static function ($id,$visibility,$to,$cc,$expires,$override=[]) use ($db,$actor,$prefix) {
    $uri=$prefix.$id;
    $note=$override+['id'=>$uri,'attributedTo'=>$actor,'type'=>'Question','to'=>$to,'cc'=>$cc,
        'oneOf'=>[['name'=>'Tea']]];
    $db->prepare('INSERT INTO masto_statuses VALUES (?,?,?)')->execute([$id+1000,$uri,$visibility]);
    $db->prepare('INSERT INTO masto_polls VALUES (?,?,?,?,?,?,1)')->execute([$id,$id+1000,$uri,$expires,
        '[{"title":"Tea","votes_count":1}]','["https://remote.test/a"]']);
    $db->prepare('INSERT INTO outbox_notes VALUES (?,?)')->execute([$uri,json_encode(['actor'=>$actor,'object'=>$note])]);
};
$end=gmdate('c',$now-60);
$open=gmdate('c',$now+3600);
$add(1,'public',[$public],[$followers],$open);
$add(2,'local',[$followers],[],$end);
$add(3,'private',[$followers],[],$end);
$add(4,'unlisted',[$followers],[$public],$end);
$add(5,'public',[$public],[],$end);
$add(6,'direct',['https://remote.test/a'],[],$end);
$add(7,'private',[$public],[],$open);
$add(8,'public',[],[],$open);
$add(9,'public',[$public],[],$open,['attributedTo'=>'https://mkultra.monster/users/axb']);
$add(10,'public',[$public],[],'not-a-time');
$add(11,'public',[$public],[],gmdate('c',$now-21601));
$add(12,'public',[$public],[],gmdate('c',$now-21600));
$add(13,'public',[$public],[],$open,['id'=>$prefix.'1']);
$add(14,'public',[$public],[],$open);
$db->exec("UPDATE masto_statuses SET note_id='wrong' WHERE local_id=1014");
$lookups=$calls=[];
foreach ([2,6,7,8,9,13,14] as $id) verify_tally(!ap_poll_tally_publish($id,'vote'),'deny '.$id);
verify_tally(!$calls && !$lookups,'no audience expansion');
putenv('VAAK_RUST_POLL_TALLY_PLAN=0');
$expected=ap_poll_tally_closed_plan($db,$now);
verify_tally($expected===['closed'=>[12,5,4,3]],'PHP selection');
putenv('VAAK_RUST_POLL_TALLY_PLAN=1');
$identity=$db->query("SELECT pg_backend_pid(), 'masto_polls'::regclass::oid")->fetch(PDO::FETCH_NUM);
$plan=ap_rust_worker_exchange('poll-tally-plan',['--backend',(string)$identity[0],'--table',(string)$identity[1],'--now',(string)$now],
    static fn () => throw new RuntimeException('Unexpected operation'));
verify_tally($plan===$expected,'compiled Rust selection');
$db->exec('DELETE FROM masto_polls WHERE local_id=12');
$dirty='vaak:poll_tally:dirty';
ap_poll_tally_after_vote(1);
ap_poll_tally_after_vote(1);
ap_poll_tally_after_vote(5);
verify_tally(!$calls && !$lookups && $redis->zCard($dirty)===2,'no synchronous remote effects');
$stats=ap_poll_tally_flush();
verify_tally($stats===['dirty'=>1,'closed'=>3],'one final per poll, no duplicate held');
verify_tally($calls===[['public',$prefix.'5',['https://remote.test/a/inbox'],true],
    ['followers',$prefix.'4',[]],['followers',$prefix.'3',[]],['public',$prefix.'1',['https://remote.test/a/inbox'],true]],'delivery scope');
verify_tally(count($lookups)===2 && !$redis->zCard($dirty),'restricted voters never looked up');
verify_tally(ap_poll_tally_flush()===['dirty'=>0,'closed'=>0],'repeat suppressed');
ap_poll_tally_after_vote(1);
verify_tally($redis->zScore($dirty,'1') > time()-10 && ap_poll_tally_flush()['dirty']===0,'gap');
$redis->zAdd($dirty,time()-190,'1');
$db->exec("UPDATE masto_statuses SET visibility='local' WHERE local_id=1001");
verify_tally(ap_poll_tally_flush()['dirty']===0 && count($calls)===4,'recheck current visibility');
$db->exec("UPDATE masto_statuses SET visibility='public' WHERE local_id=1001");
$redis->zAdd($dirty,time()-190,'1');
$throw=true;
try {
    ap_poll_tally_flush();
    throw new RuntimeException('expected fixture interruption');
} catch (RuntimeException $e) {
    verify_tally($e->getMessage()==='fixture interruption' && $redis->zScore($dirty,'1')!==false,'interrupted update remains queued');
}
$throw=false;
$vote_during_send=true;
$redis->zAdd($dirty,time()-190,'1');
verify_tally(ap_poll_tally_flush()['dirty']===1 && $redis->zScore($dirty,'1')!==false,'mid-send vote preserved');
$vote_during_send=false;
$redis->zAdd($dirty,time()-190,'1');
verify_tally(ap_poll_tally_flush()['dirty']===1 && !$redis->zCard($dirty),'clean acknowledgement');
putenv('VAAK_POLL_TALLY_UPDATES=0');
ap_poll_tally_after_vote(1);
verify_tally(!$redis->zCard($dirty) && ap_poll_tally_flush()===['dirty'=>0,'closed'=>0],'disabled');
echo "Poll tally PASS ($count checks)\n";
