<?php
declare(strict_types=1);
// Capture the real delivery adapter's cURL options before transport. No DNS,
// no sockets, no database, no persistent keys or production credentials.
if (PHP_SAPI !== 'cli') exit(1);
if (function_exists('curl_exec') || function_exists('curl_setopt_array')) {
    $child = proc_open([PHP_BINARY, '-d', 'disable_functions=curl_exec,curl_setopt_array', __FILE__],
        [STDIN, STDOUT, STDERR], $pipes);
    exit(is_resource($child) ? proc_close($child) : 1);
}
if (!function_exists('curl_setopt_array')) {
    function curl_setopt_array($handle, array $options): bool {
        $GLOBALS['capture'] = $options;
        return true;
    }
}
function ap_net_curl_pin($handle, $url): bool { return false; }
function ap_host_resolves_public($host): bool { return true; }
function ap_http_user_agent(): string { return 'fixture'; }
function ap_delivery_observe(...$args): void {}
require __DIR__.'/migration-reference-functions.php';
require dirname(__DIR__).'/ap-public-doc.php';
reference_load(dirname(__DIR__).'/ap-inbox.php', ['ap_threads_follow_body','ap_deliver_signed_json']);
$worker = getenv('VAAK_WORKER_BIN');
$checks = 0;
function wire_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
$key = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA, 'private_key_bits'=>2048]);
openssl_pkey_export($key, $pem);
$public = openssl_pkey_get_details($key)['key'];
$actor = 'https://mkultra.monster/users/test';
$object = 'https://threads.net/ap/users/42/';
$as = 'https://www.w3.org/ns/activitystreams';
$follow = ['@context'=>[$as,'https://w3id.org/security/v1'], 'id'=>$actor.'/follows/queue-42-1',
    'type'=>'Follow', 'actor'=>$actor, 'object'=>$object, 'to'=>[$object]];
$minimal = ['@context'=>$as,'id'=>$follow['id'],'type'=>'Follow','actor'=>$actor,'object'=>$object];
$update = ['@context'=>$as,'type'=>'Update','actor'=>$actor,'object'=>[
    'id'=>$actor,'preferredUsername'=>'test','type'=>'Person','blueskyDid'=>'did:plc:fixture',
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
    ap_deliver_signed_json('https://'.$host.$target,$activity,$actor.'#main-key','data://text/plain;base64,'.base64_encode($pem));
    $body = $capture[CURLOPT_POSTFIELDS];
    $headers = [];
    foreach ($capture[CURLOPT_HTTPHEADER] as $line) {
        [$name,$value] = explode(':',$line,2);
        $headers[strtolower($name)] = trim($value);
    }
    if ($activity === $update && $host === 'threads.net') {
        $profile = json_decode($body,true,512,JSON_THROW_ON_ERROR)['object'];
        wire_check($profile['webfinger']==='test@mkultra.monster' && !isset($profile['blueskyDid'])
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
        $input = ['key_pem'=>$pem,'key_id'=>$actor.'#main-key','method'=>'post',
            'url'=>'https://'.$host.$target,'date'=>$headers['date'],'activity'=>$activity];
        fwrite($pipes[0],json_encode(['cases'=>[['id'=>'follow','input'=>$input]]],JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $reply = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        wire_check(proc_close($proc)===0, 'Rust replay');
        $out = json_decode($reply,true,512,JSON_THROW_ON_ERROR)['cases'][0]['output'];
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
echo "Threads wire fixture passed ($checks checks)\n";
