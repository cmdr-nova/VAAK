<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_recovery_schema_fixture(;user=postgres)?$/D', getenv('AP_DB_DSN') ?: '')) {
    throw new RuntimeException('Use the migrated local PostgreSQL fixture');
}
putenv('VAAK_REDIS_ENABLED=0');
putenv('VAAK_BSKY_DMS=1');
require dirname(__DIR__) . '/ap-inbox-retention.php';
require dirname(__DIR__) . '/ap-webpush.php';
require_once dirname(__DIR__) . '/ap-bsky.php';
require_once dirname(__DIR__) . '/ap-bsky-chat.php';
$db = ap_db();
foreach (['ap_inbox_push','bsky_chat_convos','bsky_chat_messages','bsky_chat_state','bsky_chat_reactions','bsky_hide_dids'] as $name) {
    $db->exec("CREATE TEMP TABLE $name (LIKE public.$name INCLUDING ALL)");
}
$db->exec("CREATE TEMP TABLE ap_inbox_spool(id bigint,state text);
    CREATE TEMP TABLE bsky_sessions(owner_user_id bigint,did text);
    CREATE TEMP TABLE ap_users(id bigint, actor_id text, actor_key text, username text, disabled_at text);
    CREATE TEMP TABLE oauth_tokens(id bigint,user_id bigint,client_id text,revoked_at text);
    CREATE TEMP TABLE push_subscriptions(token_id bigint,endpoint text,created_at text);
    INSERT INTO ap_users VALUES(7,'https://mkultra.monster/users/owner','owner','owner',null);
    INSERT INTO bsky_sessions VALUES(7,'did:plc:me');
    INSERT INTO oauth_tokens VALUES(1,7,'vaak-web-push',null),(2,7,'ice-cubes',null),(3,8,'vaak-web-push',null);
    INSERT INTO push_subscriptions VALUES(1,'web','2020-01-01'),(2,'app','2020-01-01'),(3,'other','2020-01-01')");
$n=0;
$check=static function(bool $ok,string $label) use (&$n): void {
    if (!$ok) throw new LogicException($label);
    ++$n;
};
$me='did:plc:me';
$peer='did:plc:peer';
$message=['$type'=>'chat.bsky.convo.defs#messageView','id'=>'private-id','rev'=>'002','sender'=>['did'=>$peer],
    'sentAt'=>gmdate('c'),'text'=>'DO NOT LEAK'];
$convo=['id'=>'private-convo','members'=>[['did'=>$me],['did'=>$peer,'handle'=>'alice.test']],
    'status'=>'accepted','muted'=>false,'unreadCount'=>1,'rev'=>'001','lastMessage'=>$message];
$log=['$type'=>'chat.bsky.convo.defs#logCreateMessage','convoId'=>$convo['id'],'message'=>$message,'rev'=>'002'];
$transient=false;
$GLOBALS['ap_bsky_chat_transport']=static function($owner,$method,$verb,$query) use ($convo,$log,&$transient) {
    return match ($method) {
        'chat.bsky.convo.listConvos'=>['ok'=>true,'json'=>['convos'=>[$convo]]],
        'chat.bsky.convo.getLog'=>['ok'=>true,'json'=>['logs'=>$query['cursor']==='001' ? [$log] : []]],
        'chat.bsky.convo.getConvo'=>$transient ? ['ok'=>false,'status'=>503] : ['ok'=>true,'json'=>['convo'=>$convo]],
        default=>throw new LogicException('unexpected call')
    };
};
$count=static fn()=>(int)$db->query('SELECT count(*) FROM ap_inbox_push')->fetchColumn();
$sync=static function() {
    $GLOBALS['ap_bsky_chat_now']=($GLOBALS['ap_bsky_chat_now'] ?? time())+1000;
    return ap_bsky_chat_sync(7);
};
$check($sync()['ok'] && !$count(),'no history alerts');
$db->exec("UPDATE bsky_chat_state SET log_cursor='001'");
$db->exec("UPDATE bsky_chat_state SET log_cursor='', synced_at=".(time()-60));
$check($sync()['ok'] && $count()===1,'first arrival after empty baseline');
$db->exec("DELETE FROM pg_temp.ap_inbox_push");
$db->exec("UPDATE bsky_chat_state SET log_cursor='001'");
$transient=true;
$check(!$sync()['ok'] && !$count() && ap_bsky_chat_state(7)['log_cursor']==='001','retry refresh before commit');
$transient=false;
$db->exec('ALTER TABLE pg_temp.ap_inbox_push ADD CONSTRAINT fail_alert CHECK (false)');
$result=$sync();
$check(!$result['ok'] && $result['error']==='Bluesky DM delivery checkpoint deferred','no details in error');
$check(ap_bsky_chat_state(7)['log_cursor']==='001' && !$count(),'cursor rollback');
$db->exec('ALTER TABLE pg_temp.ap_inbox_push DROP CONSTRAINT fail_alert');
$check($sync()['ok'] && $count()===1 && ap_bsky_chat_state(7)['log_cursor']==='002','queued with cursor');
$db->exec("UPDATE bsky_chat_state SET log_cursor='001'");
$check($sync()['ok'] && $count()===1,'replay');
foreach ([['muted'=>true],['status'=>'request'],['unreadCount'=>0],['members'=>[['did'=>$peer]]],
    ['members'=>[['did'=>$peer],['did'=>$me],['did'=>'did:plc:third']]],['lastMessage'=>['sender'=>['did'=>$me]]+$message],
    ['lastMessage'=>['sentAt'=>'2001-01-01T00:00:00Z']+$message]] as $bad) {
    $check(!ap_bsky_chat_push_candidate($me,$convo['id'],$bad+$convo,[$message['id']=>$peer]),'ineligible conversation');
}
$raw=json_encode($db->query('SELECT * FROM ap_inbox_push')->fetch());
foreach (['private-id','private-convo','DO NOT LEAK','did:plc'] as $word) $check(!str_contains($raw,$word),'queue privacy');
$job=ApInboxPush::claim($db);
$check($job && !ApInboxPush::claim($db),'exclusive lease');
$args=$job->notification();
$check($args && $args[0]==='dm' && $args[1]==='' && $args[3]===null && $args[4]===7,'generic');
$subs=ap_webpush_active_subscriptions(7,'dm',$job);
$check(array_column($subs,'endpoint')===['web'],'web only');
final class LinkedSub { public static function create(array $data): string { return $data['endpoint']; } }
class_alias(LinkedSub::class,'Minishlink\WebPush\Subscription');
$sender=new class {
    public array $payload=[];
    public function queueNotification(string $endpoint,string $payload): void { $this->payload=json_decode($payload,true); }
    public function flush(): array { return []; }
};
$sub=reset($subs)+['access_token'=>'secret','p256dh'=>'fixture','auth_key'=>'fixture'];
ap_webpush_send_subscriptions($sender,['type'=>'dm','notification_id'=>$args[2],'owner_user_id'=>7],[$sub],$job);
$check($sender->payload===['title'=>'New private message','notification_type'=>'dm','notification_id'=>$args[2]],'browser payload');
$GLOBALS['vaak_dm_repo'][$peer]='suspended';
$check(!$job->notification(),'cached suspension veto');
unset($GLOBALS['vaak_dm_repo'][$peer]);
foreach (["UPDATE bsky_chat_convos SET unread_count=0","UPDATE bsky_chat_messages SET deleted=1",
    "UPDATE bsky_chat_convos SET muted=1","UPDATE bsky_chat_convos SET status='request'",
    "UPDATE bsky_chat_convos SET peer_handle='deleted.invalid'","UPDATE bsky_chat_convos SET peer_did='did:plc:other'",
    "UPDATE bsky_chat_state SET scope_ok=0","UPDATE bsky_sessions SET did='did:plc:other'",
    "DELETE FROM bsky_sessions","UPDATE ap_users SET disabled_at='now'",
    "INSERT INTO bsky_hide_dids(owner_user_id,did,reason,updated_at) VALUES(7,'did:plc:peer','block','now')"] as $sql) {
    $db->beginTransaction();
    $db->exec($sql);
    $check(!$job->notification(),'suppress on '.$sql);
    $db->rollBack();
}
// Force a provider page past the refresh budget. The server cursor must
// not cause message 16 to be skipped when the next poll resumes.
$refreshes=0;
$GLOBALS['ap_bsky_chat_transport']=static function($owner,$method,$verb,$query) use ($convo,$log,$message,&$refreshes) {
    if ($method==='chat.bsky.convo.getLog') {
        $logs=[];
        for ($i=(int)$query['cursor']+1; $i<=18; ++$i) {
            $logs[]=['convoId'=>"c$i",'rev'=>sprintf('%03d',$i),'message'=>['id'=>"m$i"]+$message]+$log;
        }
        return ['ok'=>true,'json'=>['logs'=>$logs,'cursor'=>'018']];
    }
    if ($method!=='chat.bsky.convo.getConvo') throw new LogicException('unexpected call');
    $refreshes++;
    $id=$query['convoId'];
    return ['ok'=>true,'json'=>['convo'=>['id'=>$id,'lastMessage'=>['id'=>'m'.substr($id,1)]+$message]+$convo]];
};
$check($sync()['ok'] && $refreshes===15 && ap_bsky_chat_state(7)['log_cursor']==='017' && $count()===16,'bounded checkpoint');
$check($sync()['ok'] && $refreshes===16 && ap_bsky_chat_state(7)['log_cursor']==='018' && $count()===17,'resume remaining alert');
echo "Bluesky push $n checks passed\n";
