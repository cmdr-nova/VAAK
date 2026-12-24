<?php
/** Trusted local operator only; never called from the web or a guest process. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) { fwrite(STDERR,"Local root operator required.\n"); exit(1); }
require_once dirname(__DIR__).'/ap-agent-registration.php';
require_once dirname(__DIR__).'/ap-registration-approvals.php';
require_once dirname(__DIR__).'/ap-agent-registration-center.php';

function agent_reg_check_pause(): void {
    // Trusted local configuration only, not supplied by a request or database row.
    $paths=getenv('VAAK_AGENT_REGISTRATION_PAUSE_FILES');
    agent_reg_require(is_string($paths) && $paths!=='');
    foreach(explode(':',$paths) as $path) {
        agent_reg_require(str_starts_with($path,'/') && is_dir(dirname($path)) && !file_exists($path) && !is_link($path));
    }
}
function agent_reg_check_keys(array $draft): void {
    foreach(ap_actor_key_paths($draft['username']) as $path)agent_reg_require(!file_exists($path) && !is_link($path));
}
function agent_reg_publish(string $kind, string $bytes): array {
    // Dedicated prefix: never invoke the shared upload/prune helper.
    $dir=ap_profile_media_dir();
    agent_reg_require(is_dir($dir) && is_writable($dir) && !is_link($dir));
    $name='agent-'.$kind.'-'.bin2hex(random_bytes(16)).'.png';
    $path=$dir.'/'.$name;
    $fh=fopen($path,'xb');
    agent_reg_require(is_resource($fh));
    try {
        agent_reg_require(fwrite($fh,$bytes) === strlen($bytes) && fflush($fh) && chmod($path,0644));
    } catch (Throwable $e) { fclose($fh); @unlink($path); throw $e; }
    fclose($fh);
    return ['path'=>$path,'url'=>'https://mkultra.monster/img/profile/'.$name];
}
function agent_reg_export(array $row,string $digest,string $directory): array {
    $draft=agent_reg_review($row,$digest);
    agent_reg_require(str_starts_with($directory,'/') && preg_match('/\A[A-Za-z0-9_-]+\z/D',basename($directory)) === 1
        && realpath(dirname($directory)) === dirname($directory)
        && (fileperms(dirname($directory)) & 0077) === 0 && fileowner(dirname($directory)) === 0
        && !str_starts_with($directory,dirname(__DIR__,2).'/') && !file_exists($directory));
    agent_reg_require(mkdir($directory,0700));
    foreach (['avatar','header'] as $kind) {
        $key=$kind.'_png';
        if ($draft[$key] !== null) {
            $bytes=agent_reg_b64($draft[$key],128000);
            agent_reg_require(file_put_contents($directory.'/'.$kind.'.png',$bytes,LOCK_EX) === strlen($bytes));
            $draft[$key]=['file'=>$kind.'.png','sha256'=>hash('sha256',$bytes)];
        }
    }
    $review=['fingerprint'=>$row['fingerprint'],'digest'=>$digest,'profile'=>$draft,'expires'=>(int)$row['expires']];
    $json=agent_reg_json($review);
    agent_reg_require(file_put_contents($directory.'/profile.json',$json."\n",LOCK_EX) === strlen($json)+1);
    return $review;
}
umask(0077);
try {
    $cmd=$argv[1]??'';
    $fp=$argv[2]??'';
    $digest=$argv[3]??'';
    $now=time();
    $guest=static fn(string $id,int $at): array => agent_reg_guest((string)getenv('VAAK_AGENT_REGISTRATION_GUEST_DB'),$id,$at);
    $db=ap_db();
    if ($cmd==='init' && $argc===2) {
        agent_reg_schema($db); agent_center_schema($db); $out=['initialized'=>true];
    } elseif ($cmd==='center-status' && $argc===2) {
        agent_reg_require(agent_center_enabled());$out=agent_center_projection($db,$now);
    } elseif ($cmd==='center-work' && $argc===2) {
        $out=agent_center_run($db,$now,$guest,'agent_reg_publish','agent_reg_check_pause',
            static fn($name,$id)=>!empty(ap_auth_provision_registered_account($name,$id,true)['ok']),'agent_reg_check_keys');
    } elseif ($cmd==='enroll' && $argc===3) {
        agent_reg_require(agent_reg_enabled() && ap_registration_accepting($db)); agent_reg_enroll($db,$guest($fp,$now),$now);
        $out=['enrolled'=>$fp];
    } elseif ($cmd==='expire' && $argc===2) {
        $db->beginTransaction(); agent_reg_lock($db);
        $out=['expired'=>agent_reg_expire_locked($db,$now)]; $db->commit();
    } elseif ($cmd==='list' && $argc===2) {
        $out=$db->query('SELECT fingerprint,state,digest,expires,created,updated,user_id FROM ap_agent_registration ORDER BY created DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($cmd==='review' && $argc===5) {
        $out=agent_reg_export(agent_reg_row($db,$fp),$digest,$argv[4]);
    } elseif (in_array($cmd,['approve','deny'],true) && $argc===4) {
        if ($cmd==='approve') {
            agent_reg_check_pause();
            $draft=agent_reg_review(agent_reg_row($db,$fp),$digest);
            agent_reg_check_keys($draft);
        }
        $out=agent_reg_decide($db,$fp,$digest,$cmd==='approve',$now,$guest,'agent_reg_publish',$cmd==='approve'?static function(array $draft):void {agent_reg_check_pause();agent_reg_check_keys($draft);}:null);
        if ($cmd==='approve') {
            // Same normal registration effects, outside the transaction, once only.
            try { $out['provisioned']=!empty(ap_auth_provision_registered_account($out['username'],$out['user_id'],true)['ok']); }
            catch (Throwable $e) { $out['provisioned']=false; }
        }
    } elseif ($cmd==='revoke' && $argc===3) {
        $db->beginTransaction(); agent_reg_lock($db); $row=agent_reg_row($db,$fp,true);
        agent_reg_require(in_array($row['state'],['invited','pending'],true));
        $db->prepare("UPDATE ap_agent_registration SET state='revoked',draft=NULL,credential_hash=NULL,updated=? WHERE fingerprint=?")->execute([$now,$fp]);
        agent_reg_audit($db,$fp,'revoked',$now,$row['digest']); $db->commit();
        $out=['revoked'=>$fp];
    } else {
        throw new DomainException('Usage: init | center-status | center-work | enroll FINGERPRINT | expire | list | review FINGERPRINT DIGEST PRIVATE_DIR | approve FINGERPRINT DIGEST | deny FINGERPRINT DIGEST | revoke FINGERPRINT');
    }
    echo agent_reg_json($out)."\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,"Agent registration operation failed. No automatic retry.\n"); exit(1);
}
