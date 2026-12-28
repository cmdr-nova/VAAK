<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_recovery_schema_fixture(;user=postgres)?$/D', getenv('AP_DB_DSN') ?: '')) {
    throw new RuntimeException('Use the migrated local PostgreSQL fixture');
}
putenv('VAAK_REDIS_ENABLED=0');
putenv('VAAK_DM_REQUESTS=1');
define('AP_INBOX_LIB_ONLY', true);
require dirname(__DIR__) . '/ap-inbox.php';
require dirname(__DIR__) . '/ap-inbox-retention.php';
require_once dirname(__DIR__) . '/ap-webpush.php';
$db = ap_db();
if (!is_executable(getenv('VAAK_WORKER_BIN') ?: '') || $db->query('SELECT 1 FROM ap_inbox_spool LIMIT 1')->fetchColumn()) {
    throw new RuntimeException('Empty fixture spool and built worker required');
}
putenv('VAAK_RUST_INBOX_RECOVERY=1');
$db->exec("CREATE TEMP TABLE ap_inbox_push (LIKE public.ap_inbox_push INCLUDING ALL);
    CREATE TEMP TABLE direct_messages (LIKE public.direct_messages INCLUDING ALL);
    CREATE TEMP TABLE ap_users(id bigint, actor_id text, actor_key text, username text, disabled_at text);
    CREATE TEMP TABLE dm_peer_requests (LIKE public.dm_peer_requests INCLUDING ALL);
    CREATE TEMP TABLE following (owner_actor_id text, actor_id text, follow_state text);
    CREATE TEMP TABLE ap_blocks (id bigint, scope text, value text, kind text, created_at text);
    CREATE TEMP TABLE ap_user_blocks (id bigint, owner_user_id bigint, scope text, value text, kind text, created_at text);
    CREATE TEMP TABLE masto_lists (id bigint, owner_user_id bigint, list_kind text, bsky_moderation_action text);
    CREATE TEMP TABLE masto_list_accounts (list_id bigint, actor_id text);
    CREATE TEMP TABLE ap_mutes (owner_user_id bigint, actor_id text, created_at text);
    CREATE TEMP TABLE oauth_tokens(id bigint, user_id bigint, revoked_at text);
    CREATE TEMP TABLE push_subscriptions(token_id bigint, endpoint text, created_at text);
    INSERT INTO ap_users VALUES(7,'https://mkultra.monster/users/a_b','a_b','a_b',null),(8,'https://mkultra.monster/users/axb','axb','axb',null);
    INSERT INTO oauth_tokens VALUES(10,7,null),(11,8,null),(12,null,null);
    INSERT INTO push_subscriptions VALUES(10,'https://one.invalid/','2020-01-01'),(11,'https://other.invalid/','2020-01-01'),(12,'https://legacy.invalid/','2020-01-01')");
$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    if (!$ok) throw new LogicException($label);
    $n++;
};
$owner = 'https://mkultra.monster/users/a_b';
$peer = 'https://remote.invalid/private-peer';
$dm = ['owner_user_id'=>7, 'owner_actor_id'=>$owner, 'direction'=>'in', 'peer_actor_id'=>$peer,
    'object_id'=>$peer.'/secret-object','content'=>'private fixture body','created_at'=>'private fixture body'];
$write = static fn (array $extra=[]) => ap_dm_store($extra+$dm);
$count = static fn () => (int)$db->query('SELECT count(*) FROM ap_inbox_push')->fetchColumn();
$check(ap_dm_addressed_to(['to'=>[$owner]],$owner),'explicit audience');
$check(ap_dm_addressed_to(['object'=>['content'=>'@a_b@mkultra.monster hi']],$owner),'direct handle');
$check(ap_dm_addressed_to(['object'=>['tag'=>[['type'=>'Mention','href'=>$owner]]]],$owner),'tag');
foreach ([$owner,$owner.'x','@axb','@a_b@elsewhere.invalid','<a href="'.$owner.'">blog</a>'] as $text) {
    $check(!ap_dm_addressed_to(['object'=>['content'=>$text]],$owner),'link or different actor');
}
$check(!ap_dm_addressed_to(['to'=>[$peer],'object'=>['content'=>'@a_b']],$owner),'different audience');
$check(!$write(['owner_user_id'=>8])['ok'] && !$write(['owner_user_id'=>0])['ok'],'no recipient fallback');
$check($write(['object_id'=>'request'])['ok'] && !$count(),'request stays silent');
$db->exec("INSERT INTO dm_peer_requests VALUES(7,'$peer','accepted','now')");
$check($write(['object_id'=>'request'])['ok'] && !$count(),'no retrospective push');
$check($write(['object_id'=>'read','read_at'=>gmdate('c')])['ok'] && !$count(),'read on arrival');
// Only the claim must be visible to the separate Rust connection.
$spoolId = (int) $db->query("INSERT INTO ap_inbox_spool(key_id,request_path,signature_path,activity_type,body,state,attempts,next_attempt_at)
    VALUES ('dm-fixture','','','Create','','pending',0,now()) RETURNING id")->fetchColumn();
register_shutdown_function(static function () use ($db,$spoolId): void {
    if ($db->inTransaction()) $db->rollBack();
    $db->prepare("DELETE FROM ap_inbox_spool WHERE id=? AND key_id='dm-fixture'")->execute([$spoolId]);
});
[$claim,$finish] = ap_inbox_drain_statements($db);
$claim->execute();
$fx = new ApInboxEffects($db,$claim->fetch());

$db->beginTransaction();
$fx->run($write);
$check($count()===1,'transactional enqueue');
$db->rollBack();
$check(!$count() && !$fx->receipts(),'rollback');
$result = $fx->run($write);
$check($result['ok'] && $fx->run($write)===$result && $count()===1 && !ApInboxPush::claim($db),'replay and parent fence');
$id = (int)$result['id'];
$raw = json_encode($db->query('SELECT * FROM ap_inbox_push')->fetch());
$check(!str_contains($raw,'private-peer') && !str_contains($raw,'secret-object') && !str_contains($raw,'fixture body'),'minimal metadata');
$db->exec("UPDATE ap_inbox_spool SET claimed_at=now()-interval '11 minutes' WHERE id=$spoolId");
$check(ap_inbox_recover_page($db)===['rust',1], 'Rust recovered interrupted DM claim');
$claim->execute();
$attempt = $claim->fetch();
$replay = new ApInboxEffects($db,$attempt);
$check($replay->run($write)===$result && $count()===1 && !ApInboxPush::claim($db),'single job after Rust recovery');
$finish->execute(['done','local_dm',$spoolId,$attempt['attempts'],$attempt['claimed_at']]);

$job = ApInboxPush::claim($db);
$args = $job->notification();
$check($args && $args[0]==='dm' && $args[1]==='' && $args[3]===null && $args[4]===7,'generic alert');
$parsed = ap_masto_parse_notification_id((int)$args[2]);
$check($parsed['kind']==='dm' && $parsed['db_id']===$id,'Ice Cubes notification lookup');
$check(count(ap_webpush_active_subscriptions(7,'dm',$job))===1,'explicit token owner');
$sub = ['created_at'=>'2020-01-01','policy'=>'followed'];
$check(!$job->eligible($sub),'followed policy');
$db->exec("INSERT INTO following VALUES('$owner','$peer','accepted')");
$check($job->eligible($sub) && !$job->eligible(['updated_at'=>'2099-01-01']+$sub),'followed and re-paired devices');
$db->exec('DELETE FROM following');
final class DmTestSubscription {
    public static function create(array $data): string { return $data['endpoint']; }
}
class_alias(DmTestSubscription::class, 'Minishlink\WebPush\Subscription');
$transport = new class {
    public array $payload = [];
    public function queueNotification(string $endpoint, string $body): void {
        $this->payload = json_decode($body,true,8,JSON_THROW_ON_ERROR);
    }
    public function flush(): array { return []; }
};
ap_webpush_send_subscriptions($transport,['type'=>'dm','owner_user_id'=>7,'notification_id'=>$args[2],
    'title'=>$peer,'body'=>$dm['content'],'icon'=>$peer.'/photo'],
    [['access_token'=>'fixture','p256dh'=>'fixture','auth_key'=>'fixture','endpoint'=>'https://one.invalid/']],$job);
$wire = $transport->payload;
$check($wire['title']==='New private message' && $wire['body']==='' && $wire['icon']===''
    && $wire['notification_type']==='mention' && $wire['notification_id']===(int)$args[2], 'private device payload');
$job->deliver(static fn () => false);
$db->exec("UPDATE ap_inbox_push SET due_at=now()");
$job = ApInboxPush::claim($db);
foreach ([
    ["UPDATE direct_messages SET read_at=created_at WHERE id=$id","UPDATE direct_messages SET read_at=NULL WHERE id=$id"],
    ["UPDATE direct_messages SET peer_actor_id='other' WHERE id=$id","UPDATE direct_messages SET peer_actor_id='$peer' WHERE id=$id"],
    ["UPDATE direct_messages SET direction='out' WHERE id=$id","UPDATE direct_messages SET direction='in' WHERE id=$id"],
    ["UPDATE direct_messages SET owner_user_id=8 WHERE id=$id","UPDATE direct_messages SET owner_user_id=7 WHERE id=$id"],
    ["UPDATE ap_users SET disabled_at='now'","UPDATE ap_users SET disabled_at=NULL"],
    ["UPDATE dm_peer_requests SET state='declined'","UPDATE dm_peer_requests SET state='accepted'"],
    ["INSERT INTO ap_user_blocks VALUES(1,7,'actor','$peer','block','now')",'DELETE FROM ap_user_blocks'],
    ["INSERT INTO masto_lists VALUES(1,7,'moderation','block'); INSERT INTO masto_list_accounts VALUES(1,'$peer')",'DELETE FROM masto_lists; DELETE FROM masto_list_accounts'],
    ["INSERT INTO ap_mutes VALUES(7,'$peer','now')",'DELETE FROM ap_mutes'],
    ["INSERT INTO ap_blocks VALUES(1,'domain','remote.invalid','block','now')",'DELETE FROM ap_blocks'],
] as [$deny,$undo]) {
    $db->exec($deny);
    $check($job->notification()===null,'suppress after '.$deny);
    $db->exec($undo);
    $check($job->notification()!==null,'fresh after '.$undo);
}
$check(!$write(['peer_actor_id'=>'https://other.invalid/x','dm_update'=>true])['ok'],'wrong peer update');
$db->exec("UPDATE direct_messages SET deleted_at=created_at WHERE id=$id");
$check($write()['ok'] && !$job->notification() && $count()===1,'redelivery preserves deletion');
$job->deliver(static fn () => throw new LogicException('unexpected send'));
$check($db->query('SELECT outcome FROM ap_inbox_push')->fetchColumn()==='skipped','deleted before retry');
$check($write(['object_id'=>'local','peer_actor_id'=>'https://mkultra.monster/users/axb'])['ok'] && ApInboxPush::claim($db)?->notification()[4]===7,'local delivery without spool');
$db->exec("UPDATE dm_peer_requests SET state='declined',updated_at='2025-01-01T00:00:00+00:00'");
$check($write(['object_id'=>'declined'])['ok'] && $count()===2,'declined on arrival');
$db->exec("INSERT INTO direct_messages(owner_user_id,owner_actor_id,peer_actor_id,object_id,direction,created_at)
    VALUES(7,'$owner','$peer','out','out','2024-01-01T00:00:00+00:00')");
$check(ap_dm_push_gate(7,$owner,$peer)==='declined','old outbound cannot override decline');
$db->exec("UPDATE direct_messages SET created_at='2026-01-01T00:00:00+00:00' WHERE direction='out'");
$check(ap_dm_push_gate(7,$owner,$peer)==='open','later intentional reply reopens');
echo "DM push $n checks passed\n";
