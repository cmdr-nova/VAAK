<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_recovery_schema_fixture(;user=postgres)?$/D', getenv('AP_DB_DSN') ?: '')) {
    throw new RuntimeException('Use the migrated local PostgreSQL fixture');
}
putenv('VAAK_REDIS_ENABLED=0');
require dirname(__DIR__) . '/ap-inbox-retention.php';
require dirname(__DIR__) . '/ap-webpush.php';
$db = ap_db();
$db->exec("CREATE TEMP TABLE ap_inbox_spool(id bigint, state text, attempts integer, claimed_at timestamptz, delivery_receipts jsonb);
    CREATE TEMP TABLE ap_inbox_push (LIKE public.ap_inbox_push INCLUDING ALL);
    CREATE TEMP TABLE events (LIKE public.events INCLUDING ALL);
    CREATE TEMP TABLE mentions (LIKE public.mentions INCLUDING ALL);
    CREATE TEMP TABLE ap_users(id bigint, actor_id text, actor_key text, username text, disabled_at text);
    CREATE TEMP TABLE oauth_tokens(id bigint, user_id bigint, revoked_at text);
    CREATE TEMP TABLE push_subscriptions(token_id bigint, endpoint text, alert_mention int, alert_follow int, created_at text);
    INSERT INTO ap_inbox_spool VALUES(1,'processing',1,now(),null);
    INSERT INTO ap_users VALUES(7,'https://local.invalid/a','a','a',null);
    INSERT INTO oauth_tokens VALUES(10,7,null),(11,7,null),(12,8,null),(13,7,null);
    INSERT INTO push_subscriptions VALUES(10,'https://one.invalid/',1,1,'2020-01-01'),(11,'https://two.invalid/',1,1,'2020-01-01'),
        (12,'https://other.invalid/',1,1,'2020-01-01'),(13,'https://late.invalid/',1,1,'2099-01-01')");
function verify_push(bool $ok, string $label): void {
    if (!$ok) throw new LogicException($label);
}
final class MockPushSubscription {
    public static function create(array $data): string { return $data['endpoint']; }
}
class_alias(MockPushSubscription::class, 'Minishlink\WebPush\Subscription');
final class MockPushSender {
    public array $queued = [];
    public function __construct(private int $secondCode) {}
    public function queueNotification(string $endpoint, string $payload): void {
        verify_push(!ap_db()->inTransaction(), 'network under lock');
        $this->queued[] = $endpoint;
    }
    public function flush(): Generator {
        foreach ($this->queued as $endpoint) {
            yield new class($endpoint, str_contains($endpoint,'two') ? $this->secondCode : 201) {
                public function __construct(private string $endpoint, private int $code) {}
                public function getEndpoint(): string { return $this->endpoint; }
                public function isSuccess(): bool { return $this->code === 201; }
                public function getResponse(): self { return $this; }
                public function getStatusCode(): int { return $this->code; }
            };
        }
    }
}
$effects = new ApInboxEffects($db,$db->query('SELECT * FROM ap_inbox_spool')->fetch());
$actor = 'https://remote.invalid/a';
$owner = 'https://local.invalid/a';
$write = static fn () => ap_mention_store(['actor_id'=>$actor,'owner_user_id'=>7,'owner_actor_id'=>$owner,
    'activity_type'=>'Create','type'=>'Note','object_id'=>$actor.'/n','content'=>'Hello','inbox_push'=>'mention']);
$count = static fn () => (int) $db->query('SELECT count(*) FROM ap_inbox_push')->fetchColumn();
$db->beginTransaction();
$effects->run($write);
verify_push($count() === 1, 'enqueue in transaction');
$db->rollBack();
verify_push(!$count(), 'rollback');
$effects->run($write);
$effects->run($write);
verify_push($count()===1 && !ApInboxPush::claim($db), 'no early claim or duplicate');
$db->exec("UPDATE ap_inbox_spool SET state='done'");
$job = ApInboxPush::claim($db);
verify_push($job && !ApInboxPush::claim($db), 'exclusive lease');
$send = static function (string $type,string $actor,string $id,?string $body,int $owner,ApInboxPush $job) use (&$sender): bool {
    verify_push($owner===7 && $body==='Hello' && $type==='mention' && ctype_digit($id), 'live notification');
    $subs = ap_webpush_active_subscriptions($owner,$type,$job);
    foreach ($subs as &$sub) $sub += ['access_token'=>'test','p256dh'=>'test','auth_key'=>'test'];
    return ap_webpush_send_subscriptions($sender,['type'=>$type,'notification_id'=>$id,'owner_user_id'=>$owner],$subs,$job);
};
$sender = new MockPushSender(503);
$job->deliver($send);
verify_push(count($sender->queued)===2 && !ApInboxPush::claim($db), 'transient backoff and isolation');
$expire = static fn () => $db->exec("UPDATE ap_inbox_push SET due_at=now()-interval '1 minute' WHERE due_at IS NOT NULL");
$expire();
$abandoned = ApInboxPush::claim($db);
$expire();
$retry = ApInboxPush::claim($db);
try {
    $abandoned->record(['late'=>true]);
    throw new LogicException('stale lease accepted');
} catch (RuntimeException $e) {
    verify_push($e->getMessage()==='Expired push lease','stale receipt');
}
$sender = new MockPushSender(201);
$retry->deliver($send);
verify_push($sender->queued===['https://two.invalid/'] && $db->query("SELECT outcome FROM ap_inbox_push")->fetchColumn()==='done','only failed device retried');
$db->exec("UPDATE ap_inbox_push SET due_at=now(), attempts=0, sent='{}'");
$sender = new MockPushSender(410);
ApInboxPush::claim($db)->deliver($send);
verify_push(!$db->query('SELECT 1 FROM push_subscriptions WHERE token_id=11')->fetchColumn()
    && !ApInboxPush::claim($db), 'gone endpoint retired');
$db->exec("UPDATE ap_inbox_push SET due_at=now(), attempts=4, sent='{}'");
ApInboxPush::claim($db)->deliver(static fn () => false);
verify_push($db->query('SELECT outcome FROM ap_inbox_push')->fetchColumn()==='failed' && !ApInboxPush::claim($db), 'retry cap');
$db->exec("UPDATE ap_inbox_push SET due_at=now(); UPDATE mentions SET deleted_at=created_at");
verify_push(ApInboxPush::claim($db)->notification()===null,'dismissed');
$db->exec("UPDATE ap_inbox_push SET due_at=NULL; UPDATE ap_inbox_spool SET state='processing'");
$effects->run(fn () => ap_metrics_record('Follow',$actor,$owner,$owner,10,'local_accept_followback'));
$db->exec("UPDATE ap_inbox_spool SET state='done'");
$follow = ApInboxPush::claim($db);
verify_push($follow && $follow->notification()[0]==='follow','follow queued');
$db->exec("UPDATE ap_users SET disabled_at='now'");
verify_push($follow->notification()===null,'disabled owner');
$db->exec("UPDATE ap_users SET disabled_at=NULL; UPDATE events SET target_actor='https://local.invalid/other'");
verify_push($follow->notification()===null,'wrong recipient');
$db->exec("UPDATE events SET target_actor='https://local.invalid/a', action_taken='local_follow_repeat'");
verify_push($follow->notification()===null,'collapsed follow');
$db->exec("UPDATE oauth_tokens SET revoked_at='now'");
verify_push(!ap_webpush_active_subscriptions(7,'follow',$follow),'revoked');
$db->exec("UPDATE ap_inbox_push SET queued_at=now()-interval '2 days'");
verify_push(ap_inbox_retention_page($db,'push') === ['pdo',2], 'session-local jobs use fallback');
ap_inbox_push_tick($db,true);
verify_push(!$count(),'expired jobs pruned');
echo "Inbox durable push PASS\n";
