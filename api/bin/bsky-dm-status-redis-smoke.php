<?php
declare(strict_types=1);
// Dedicated disposable Redis databases. Never consume a real actor queue.
if (PHP_SAPI !== 'cli' || !preg_match('~^redis://127\.0\.0\.1:\d+/0$~D', (string)getenv('VAAK_REDIS_DSN'))) exit(2);
putenv('VAAK_REDIS_CACHE_DB=12');
putenv('VAAK_REDIS_QUEUE_DB=13');
require dirname(__DIR__) . '/ap-redis.php';
require dirname(__DIR__) . '/ap-bsky-chat.php';
$cache = ap_redis_client();
$q = ap_redis_client('queue');
$name = 'vaak:queue:bsky_actor_warm';
if (!$cache || !$q || $q->exists($name)) throw new RuntimeException('Empty local fixture queue required');
function check_status(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
$rows = [];
$prefix = 'did:plc:' . bin2hex(random_bytes(8));
foreach (range(0, 7) as $i) {
    $rows[] = ['peer_did'=>$prefix.$i, 'convo_id'=>'private', 'peer_handle'=>'old.example', 'owner_user_id'=>1];
}
$rows[7]['peer_handle'] = ''; // No profile link left. The DID still works.
$rows[] = $rows[0];
$rows[] = ['peer_did'=>'did:bad data'];
$key = static fn ($i) => 'vaak:dm-repo:v1:'.hash('sha256',$prefix.$i);
$put = static function ($i, $status, $age = 0, $other = false) use ($cache, $prefix, $key) {
    $cache->setex($key($i), 60, json_encode(['did'=>$other ? 'did:plc:other' : $prefix.$i,
        'status'=>$status, 'checked_at'=>time()-$age], JSON_THROW_ON_ERROR));
};
$put(0,'deleted');
$put(1,'suspended');
$put(2,'deactivated');
$put(3,'deleted',0,true);
$put(4,'active',301);
ap_bsky_chat_load_statuses($rows, $prefix.'7');
check_status($q->lLen($name) === 4, 'four-job cap');
foreach ([7,3,5,6] as $i) {
    $job = json_decode($q->rPop($name),true);
    check_status($job === ['did'=>$prefix.$i,'source'=>'dm-repo-status'], 'DID-only job in priority order');
}
foreach (['Account deleted','Account suspended','Account deactivated','',''] as $i=>$status) {
    check_status(ap_bsky_chat_peer_status($rows[$i]) === $status, 'validate identity and status '.$i);
}
ap_bsky_chat_load_statuses($rows);
check_status($q->lLen($name) === 1 && json_decode($q->rPop($name),true)['did'] === $prefix.'4', 'list advances past in-flight peers');
$put(0,'active');
ap_bsky_chat_load_statuses($rows);
check_status(!$q->exists($name) && ap_bsky_chat_peer_status($rows[0]) === '', 'reactivated and deduplicated');
echo "Bluesky DM Redis status PASS\n";
