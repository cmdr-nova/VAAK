<?php
declare(strict_types=1);
// Capture the real delivery adapter's cURL options before transport. No DNS,
// no sockets, no database, no persistent keys or production credentials.
if (PHP_SAPI !== 'cli') exit(1);
if (function_exists('curl_exec') || function_exists('curl_setopt_array') || function_exists('curl_getinfo')) {
    $child = proc_open([PHP_BINARY, '-d', 'disable_functions=curl_exec,curl_setopt_array,curl_getinfo', __FILE__],
        [STDIN, STDOUT, STDERR], $pipes);
    exit(is_resource($child) ? proc_close($child) : 1);
}
if (!function_exists('curl_setopt_array')) {
    function curl_setopt_array($handle, array $options): bool {
        $GLOBALS['capture'] = $options;
        return true;
    }
}
if (!function_exists('curl_exec')) {
    function curl_exec($handle): string {
        $callback = $GLOBALS['capture'][CURLOPT_HEADERFUNCTION] ?? null;
        if ($callback) {
            foreach ($GLOBALS['fixtureHeaders'] as $line) {
                wire_check($callback($handle, $line) === strlen($line), 'consume response header');
            }
        }
        return 'fixture response';
    }
}
if (!function_exists('curl_getinfo')) {
    function curl_getinfo($handle, $option): int { return $GLOBALS['fixtureStatus']; }
}
function ap_net_curl_pin($handle, $url): bool { return true; }
function ap_host_resolves_public($host): bool { return true; }
function ap_http_user_agent(): string { return 'fixture'; }
function ap_delivery_observe(...$args): void { $GLOBALS['observed'] = $args[4]; }
require __DIR__.'/migration-reference-functions.php';
require dirname(__DIR__).'/ap-public-doc.php';
reference_load(dirname(__DIR__).'/ap-inbox.php', ['ap_short','ap_threads_follow_body','ap_deliver_signed_json']);
$worker = getenv('VAAK_WORKER_BIN');
$checks = 0;
function wire_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
$key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA, 'private_key_bits'=>2048]);
openssl_pkey_export($key, $pem);
// Claude: exercise a worker owner switch and resolve the verifier from the
// rendered actor. A signature made and checked with one fixture key alone
// would miss a stale owner or keyId after switching accounts.
reference_load(dirname(__DIR__).'/ap-db.php', ['ap_request_actor_set','ap_request_actor_get',
    'ap_db_session_bound','ap_local_actor_id','ap_local_key_id','ap_local_priv_path']);
reference_load(dirname(__DIR__).'/ap-auth.php', ['ap_actor_key_paths']);
ap_request_actor_set('testxa');
ap_request_actor_set('test_a');
$actor = ap_local_actor_id();
$keyId = ap_local_key_id();
wire_check($actor === 'https://mkultra.monster/users/test_a', 'exact actor after owner switch');
wire_check(ap_local_priv_path() === ap_actor_key_paths('test_a')['private'], 'signing path belongs to owner');
$_SERVER['HTTP_USER_AGENT'] = 'facebookexternalua/1.1';
ob_start();
ap_public_doc_emit([
    'id'=>$actor,'type'=>'Person','preferredUsername'=>'test_a',
    'publicKey'=>['id'=>$actor.'#main-key','owner'=>$actor,'publicKeyPem'=>openssl_pkey_get_details($key)['key']],
], 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"', $actor, false);
$published = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
unset($_SERVER['HTTP_USER_AGENT']);
wire_check($published['id'] === explode('#',$keyId)[0] && $published['webfinger'] === 'test_a@mkultra.monster', 'actor resolves key URL');
wire_check($published['publicKey']['owner'] === $actor && $published['publicKey']['id'] === $keyId, 'published key binding');
$public = $published['publicKey']['publicKeyPem'];
$object = 'https://threads.net/ap/users/42/';
$as = 'https://www.w3.org/ns/activitystreams';
$follow = ['@context'=>[$as,'https://w3id.org/security/v1'], 'id'=>$actor.'/follows/queue-42-1',
    'type'=>'Follow', 'actor'=>$actor, 'object'=>$object, 'to'=>[$object]];
$minimal = ['@context'=>$as,'id'=>$follow['id'],'type'=>'Follow','actor'=>$actor,'object'=>$object];
$update = ['@context'=>$as,'type'=>'Update','actor'=>$actor,'object'=>[
    'id'=>$actor,'preferredUsername'=>'test_a','type'=>'Person','blueskyDid'=>'did:plc:fixture',
    'manuallyApprovesFollowers'=>true,'alsoKnownAs'=>['https://example.org/test','at://did:plc:fixture']]];
foreach ([
    ['threads.net','/ap/inbox/',$update,false],
    ['evilthreads.net','/inbox',$update,false],
    ['threads.net','/ap/users/42/inbox/',$follow,true],
    ['www.threads.com','/ap/inbox/?x=1&path=%2Ffoo',$follow,true],
    ['evilthreads.net','/inbox',$follow,false],
    ['mastodon.example','/inbox',$follow,false],
    ['threads.net','/ap/inbox/',array_replace($follow,['type'=>'Undo','object'=>$follow]),false],
    ['threads.net','/ap/inbox/',array_replace($follow,['type'=>'Like']),false],
    ['threads.net','/ap/inbox/',$follow+['cc'=>['https://other.example/']],false],
    ['threads.net','/ap/inbox/',array_replace($follow,['to'=>[$actor]]),false],
] as [$host,$target,$activity,$compat]) {
    $capture = [];
    $fixtureStatus = 500;
    $fixtureHeaders = ["HTTP/1.1 500 Error\r\n","X-FB-Request-ID: Test_42-a\r\n","Set-Cookie: ignored\r\n"];
    ap_deliver_signed_json('https://'.$host.$target,$activity,$keyId,'data://text/plain;base64,'.base64_encode($pem));
    $body = $capture[CURLOPT_POSTFIELDS];
    if ($compat) {
        $sent = json_decode($body,true,512,JSON_THROW_ON_ERROR);
        wire_check($sent['actor'] === $published['publicKey']['owner'], 'Follow actor owns published signing key');
    }
    $headers = [];
    foreach ($capture[CURLOPT_HTTPHEADER] as $line) {
        [$name,$value] = explode(':',$line,2);
        $headers[strtolower($name)] = trim($value);
    }
    wire_check($headers['accept'] === ($compat ? '*/*' : 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"'), 'response negotiation');
    wire_check($observed === ($compat ? 'fb_request_id=Test_42-a fixture response' : 'fixture response'), 'only Threads Follow failure carries correlation');
    wire_check(!str_contains($GLOBALS['ap_delivery_last_error'],'Test_42-a'), 'no remote ID in durable errors');
    if ($activity === $update && $host === 'threads.net') {
        $profile = json_decode($body,true,512,JSON_THROW_ON_ERROR)['object'];
        wire_check($profile['webfinger']==='test_a@mkultra.monster' && !isset($profile['blueskyDid'])
            && $profile['manuallyApprovesFollowers'] && $profile['alsoKnownAs']===['https://example.org/test'], 'Threads profile Update');
    } else {
        wire_check($body === json_encode($compat ? $minimal : $activity, JSON_UNESCAPED_SLASHES), 'wire JSON');
    }
    wire_check($headers['host'] === $host && $headers['content-type'] === 'application/activity+json', 'host and media type');
    wire_check($headers['digest'] === 'SHA-256='.base64_encode(hash('sha256',$body,true)), 'exact body digest');
    wire_check((int)$headers['content-length'] === strlen($body), 'body length');
    $fields = $compat ? 'host date content-type digest (request-target)' : '(request-target) host date digest';
    $prefix = 'keyId="'.$actor.'#main-key",algorithm="rsa-sha256",headers="'.$fields.'",signature="';
    wire_check(str_starts_with($headers['signature'],$prefix), 'covered fields and key');
    $headers['(request-target)'] = 'post '.$target;
    $lines = array_map(fn($name) => $name.': '.$headers[$name], explode(' ',$fields));
    $sig = base64_decode(substr($headers['signature'],strlen($prefix),-1),true);
    wire_check(openssl_verify(implode("\n",$lines),$sig,$public,OPENSSL_ALGO_SHA256) === 1, 'signature verifies');
    if ($worker && ($compat || $activity === $update)) {
        // Feed the ephemeral fixture directly to the same code used by Rust fan-out.
        $proc = proc_open([$worker,'parity-replay','--producer','ap-sign','--input','/dev/stdin'],
            [['pipe','r'],['pipe','w'],STDERR],$pipes);
        $input = ['key_pem'=>$pem,'key_id'=>$keyId,'method'=>'post',
            'url'=>'https://'.$host.$target,'date'=>$headers['date'],'activity'=>$activity];
        fwrite($pipes[0],json_encode(['cases'=>[['id'=>'follow','input'=>$input]]],JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $reply = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        wire_check(proc_close($proc)===0, 'Rust replay');
        $out = json_decode($reply,true,512,JSON_THROW_ON_ERROR)['cases'][0]['output'];
        wire_check($out['accept'] === $headers['accept'], 'same Rust Accept');
        if ($activity === $update) {
            // Object key order may differ. Verify each signature over its own serialized bytes.
            wire_check(json_decode($out['body'],true) == json_decode($body,true), 'same Rust Update');
            $digest = 'SHA-256='.base64_encode(hash('sha256',$out['body'],true));
            wire_check($out['digest']===$digest && str_starts_with($out['signature'],$prefix), 'Rust Update digest and fields');
            $headers['digest'] = $digest;
            $lines = array_map(fn($name) => $name.': '.$headers[$name], explode(' ',$fields));
            $sig = base64_decode(substr($out['signature'],strlen($prefix),-1),true);
            wire_check(openssl_verify(implode("\n",$lines),$sig,$public,OPENSSL_ALGO_SHA256) === 1, 'Rust Update signature');
            continue;
        }
        wire_check($out['body']===$body && $out['digest']===$headers['digest'], 'same Rust body and digest');
        wire_check($out['signature']===$headers['signature'], 'same Rust signature');
    }
}
foreach ([
    [202, ['X-FB-Request-ID: successful']],
    [500, ['X-FB-Request-ID: stale', 'HTTP/1.1 500 Error']],
    [500, ['X-FB-Request-ID: invalid token']],
    [500, ['X-FB-Request-ID: '.str_repeat('x',65)]],
] as [$fixtureStatus, $fixtureHeaders]) {
    ap_deliver_signed_json('https://threads.net/ap/inbox/', $follow, $keyId, 'data://text/plain;base64,'.base64_encode($pem));
    wire_check($observed === 'fixture response', 'ignore successful, interim and malformed response identifiers');
}
echo "Threads wire fixture passed ($checks checks)\n";
