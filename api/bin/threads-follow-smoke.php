<?php
declare(strict_types=1);
// Actual resolver and Follow builder. No live requests, keys or writes.
if (PHP_SAPI !== 'cli') exit(1);
putenv('VAAK_REDIS_ENABLED=0');
require __DIR__.'/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-public-doc.php', ['ap_as2_is_threads_host']);
reference_load(dirname(__DIR__).'/ap-inbox.php', [
    'ap_resolve_actor_ref', 'ap_follow_remote_actor', 'ap_as_id', 'ap_threads_follow_body',
    'ap_resolve_personal_inbox_from_actor_doc', 'ap_resolve_inbox_from_actor_doc',
]);
$checks = 0;
function verify_threads(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    ++$GLOBALS['checks'];
}
function ap_fix_utf8($value) { return $value; }
function ap_host_resolves_public($host) { return true; }
function ap_is_blocked_host($host) { return $host === $GLOBALS['deny']; }
function ap_is_blocked_actor($id) { return $id === $GLOBALS['deny']; }
function ap_http_user_agent() { return 'fixture'; }
function ap_webfinger_should_skip(...$args) { return false; }
function ap_webfinger_note_success(...$args) {}
function ap_http_curl_get_ex($url, ...$rest) {
    $GLOBALS['requests'][] = $url;
    return ['status'=>200, 'body'=>json_encode(['links'=>[['rel'=>'self',
        'type'=>'application/activity+json','href'=>'https://www.threads.net/ap/users/a_b/']]])];
}
function ap_local_actor_id() { return 'https://local.test/users/local'; }
function ap_local_key_id() { return 'fixture'; }
function ap_local_priv_path() { return 'fixture'; }
function ap_following_list($id) { return []; }
function ap_fetch_actor_doc($id) {
    return ['id'=>'https://threads.net/ap/users/42/', 'inbox'=>'https://threads.net/ap/users/42/inbox/',
        'endpoints'=>['sharedInbox'=>'https://threads.net/ap/inbox/']];
}
function ap_deliver_signed_json($url, $follow, ...$rest) {
    $GLOBALS['sent'][] = [$url,$follow];
    $GLOBALS['ap_delivery_last_error'] = 'HTTP 500 private response';
    return $GLOBALS['accept'];
}
function ap_log($line) {}
function ap_short($value) { return $value; }
function ap_metrics_record(...$args) {}
function ap_following_upsert(...$args) { $GLOBALS['saved'][] = $args; }
$requests = $sent = $saved = [];
$deny = null;
$accept = false;
foreach (['https://www.threads.com/@a_b/?share=x','https://threads.net/@a_b',
          'acct:a_b@threads.com','@a_b@www.threads.net','a_b@threads.net'] as $ref) {
    verify_threads(ap_resolve_actor_ref($ref)==='https://www.threads.net/ap/users/a_b/', 'authoritative self link');
    verify_threads(array_pop($requests)==='https://threads.net/.well-known/webfinger?resource=acct%3Aa_b%40threads.net', 'one canonical lookup');
}
foreach (['https://threads.com/@a_b/post/xyz','https://threads.com.example/@a_b',
          'https://threads.net/ap/users/42/','https://threads.com@other.example/@a_b'] as $url) {
    verify_threads(ap_resolve_actor_ref($url)===$url && !$requests, 'preserve non-profile URL');
}
foreach (['threads.com','threads.net'] as $deny) {
    verify_threads(ap_resolve_actor_ref('@a_b@threads.com')===null && !$requests, 'blocked domain');
}
$deny = 'https://threads.net/ap/users/42/';
verify_threads(!ap_follow_remote_actor('@a_b@threads.net',false)['ok'] && !$sent, 'blocked canonical actor');
$deny = null;
$res = ap_follow_remote_actor('@a_b@threads.com',false);
verify_threads(!$res['ok'] && !$saved && count($sent)===2, 'failed deliveries do not create follows');
verify_threads(str_contains($res['error'],'HTTP 500') && !str_contains($res['error'],'private'), 'safe failure');
verify_threads($sent[0][1] === $sent[1][1] && $sent[0][1]['object']==='https://threads.net/ap/users/42/', 'same follow and canonical id');
$compact = ap_threads_follow_body('threads.net', $sent[0][1]);
verify_threads($compact === ['@context'=>'https://www.w3.org/ns/activitystreams', 'id'=>$sent[0][1]['id'],
    'type'=>'Follow', 'actor'=>ap_local_actor_id(), 'object'=>$sent[0][1]['object']], 'actual Follow fits Threads wire profile');
$accept = true;
$res = ap_follow_remote_actor('https://www.threads.com/@a_b',false);
verify_threads($res['ok'] && count($sent)===3 && count($saved)===1 && $saved[0][2]==='pending', 'delivery only establishes pending');
echo "Threads follow fixture passed ($checks checks)\n";
