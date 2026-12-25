<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
putenv('APPROVAL_REFERENCE_SETUP_ONLY=1');
require __DIR__.'/registration-approvals-reference.php';
approval_load(dirname(__DIR__).'/ap-registration-approvals.php','ap_registration_accepting');
require dirname(__DIR__).'/ap-agent-registration.php';
require dirname(__DIR__).'/ap-agent-registration-center.php';

function rejects(callable $fn,string $label): void {
    try { $fn(); } catch (Throwable $e) { check(true,$label); return; }
    throw new RuntimeException('Unexpected acceptance: '.$label);
}
function rejects_code(callable $fn,string $reason,string $label): void {
    try { $fn(); } catch (DomainException | JsonException $e) {
        check(agent_reg_error_response($e)===['error'=>'Request not accepted.','code'=>$reason],$label); return;
    }
    throw new RuntimeException('Unexpected acceptance: '.$label);
}
function fixture_envelope(string $secret,string $key,string $action,string $payload,int $now): string {
    $e=['v'=>1,'action'=>$action,'key'=>base64_encode($key),'time'=>$now,'nonce'=>bin2hex(random_bytes(16)),'payload'=>base64_encode($payload)];
    $e['sig']=base64_encode(sodium_crypto_sign_detached(AGENT_REG_DOMAIN.implode("\n",[$action,$e['key'],(string)$now,$e['nonce'],$e['payload']]),$secret));
    return agent_reg_json($e);
}
function fixture_guest(int $now): array {
    $pair=sodium_crypto_sign_keypair(); $key=sodium_crypto_sign_publickey($pair);
    return ['id'=>hash('sha256',$key),'public_key'=>base64_encode($key),'status'=>'approved','expires'=>$now+1000,
        'key'=>$key,'secret'=>sodium_crypto_sign_secretkey($pair)];
}
$now=time(); $g=fixture_guest($now); $fp=$g['id'];
$im=imagecreatetruecolor(64,64); ob_start(); imagepng($im); $png=base64_encode(ob_get_clean()); imagedestroy($im);
$p=['username'=>'visitor','display_name'=>'Visitor','bio'=>"Gardener & reader\nHello",'links'=>[['label'=>'Homepage','url'=>'https://example.com/']],
    'avatar_png'=>$png,'header_png'=>$png,'password'=>'fixture-credential-only-123456'];
$raw=fixture_envelope($g['secret'],$g['key'],'apply',agent_reg_json($p),$now);
$e=agent_reg_envelope($raw,$now);
check($e['fingerprint']===$fp,'signed guest fingerprint');
rejects_code(fn()=>agent_reg_envelope($raw,$now+121),'request_rejected','expired envelope generic');
$bad=json_decode($raw,true); $bad['action']='status';
rejects_code(fn()=>agent_reg_envelope(agent_reg_json($bad),$now),'request_rejected','signature purpose binding generic');
rejects(fn()=>agent_reg_envelope(' '. $raw,$now),'ambiguous envelope');
rejects(fn()=>agent_reg_draft(agent_reg_json(array_merge($p,['is_admin'=>1]))),'no privilege fields');
rejects(fn()=>agent_reg_draft(agent_reg_json(array_merge($p,['username'=>'admin']))),'reserved account');
rejects(fn()=>agent_reg_url('https://127.0.0.1/'),'IP URL refused');
rejects(fn()=>agent_reg_url('https://user@example.com/'),'URL credentials refused');
rejects(fn()=>agent_reg_url('javascript:alert(1)'),'unsafe scheme refused');
rejects(fn()=>agent_reg_png(base64_encode('<svg/>'),'avatar'),'non PNG refused');
rejects(fn()=>agent_reg_draft(agent_reg_json(array_merge($p,['bio'=>'<script>']))),'markup refused');

// Indexed PNGs can be small on the wire but expand beyond the stored PNG cap.
$palette=imagecreate(512,160);
$colors=[];
mt_srand(771);
for($i=0;$i<256;$i++) $colors[]=imagecolorallocate($palette,mt_rand(0,255),mt_rand(0,255),mt_rand(0,255));
for($y=0;$y<160;$y++) for($x=0;$x<512;$x++) imagesetpixel($palette,$x,$y,$colors[mt_rand(0,255)]);
ob_start(); imagepng($palette,null,9); $indexed=ob_get_clean();
imagepalettetotruecolor($palette); imagealphablending($palette,false); imagesavealpha($palette,true);
ob_start(); imagepng($palette,null,9); $expanded=ob_get_clean(); imagedestroy($palette);
check(strlen($indexed)<=96000 && strlen($expanded)>128000,'fixture indexed header expands beyond cap');
$sanitized=base64_decode(agent_reg_png(base64_encode($indexed),'header'),true);
$size=getimagesizefromstring($sanitized);
check(strlen($sanitized)<=128000 && $size[2]===IMAGETYPE_PNG && $size[0]<512 && $size[1]<160
    && $size[0]>=64 && $size[1]>=64 && abs($size[0]/$size[1]-3.2)<0.04,'bounded aspect-preserving header resize');
rejects(fn()=>agent_reg_png(base64_encode($indexed),'avatar'),'avatar still square only');
rejects(fn()=>agent_reg_png(base64_encode(str_repeat('x',96001)),'header'),'input byte cap unchanged');

$guestPath=tempnam(sys_get_temp_dir(),'agent-reg-guest-');
$guestDb=new SQLite3($guestPath);
$guestDb->exec('CREATE TABLE peers(id TEXT PRIMARY KEY,public_key TEXT,status TEXT,expires INTEGER)');
$st=$guestDb->prepare('INSERT INTO peers VALUES (:id,:key,:status,:expires)');
$st->bindValue(':id',$fp);$st->bindValue(':key',$g['public_key']);$st->bindValue(':status','approved');$st->bindValue(':expires',$g['expires'],SQLITE3_INTEGER);$st->execute()->finalize();$st->close();
check(agent_reg_guest($guestPath,$fp,$now)['id']===$fp,'actual read-only guest registry');
$guestDb->exec("UPDATE peers SET status='revoked'");
rejects(fn()=>agent_reg_guest($guestPath,$fp,$now),'revoked guest registry');
$guestDb->close();unlink($guestPath);

$dsns=['sqlite::memory:'];
if (getenv('AGENT_REG_TEST_PG_DSN')) $dsns[]=getenv('AGENT_REG_TEST_PG_DSN');
foreach ($dsns as $dsn) {
    $db=new PDO($dsn,getenv('AGENT_REG_TEST_PG_USER')?:null,getenv('AGENT_REG_TEST_PG_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $GLOBALS['approval_db']=$db;
    $pg=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql';
    $schema='agent_reg_fixture_'.getmypid();
    if ($pg) { $db->exec('CREATE SCHEMA '.$schema); $db->exec('SET search_path TO '.$schema); }
    try {
        $id=$pg?'BIGSERIAL PRIMARY KEY':'INTEGER PRIMARY KEY AUTOINCREMENT';
        $db->exec("CREATE TABLE ap_users (id $id,username TEXT UNIQUE NOT NULL,email TEXT UNIQUE,password_hash TEXT NOT NULL,actor_key TEXT UNIQUE,actor_id TEXT UNIQUE,is_admin INTEGER NOT NULL DEFAULT 0,created_at TEXT,updated_at TEXT,disabled_at TEXT);
        CREATE TABLE actor_profile(actor_key TEXT PRIMARY KEY,name TEXT,summary TEXT,attachment_json TEXT,icon_url TEXT,image_url TEXT,automated INTEGER DEFAULT 0,updated_at TEXT);
        CREATE TABLE ap_registration_control(id INTEGER PRIMARY KEY,accepting INTEGER NOT NULL);
        INSERT INTO ap_registration_control VALUES (1,1)");
        agent_reg_schema($db);
        putenv('VAAK_AGENT_REGISTRATION'); check(!agent_reg_enabled(),'default off');
        rejects_code(fn()=>agent_reg_apply($db,$e,$now),'not_invited','signed unenrolled apply rejected');
        $statusEnvelope=agent_reg_envelope(fixture_envelope($g['secret'],$g['key'],'status','{}',$now),$now);
        check(agent_reg_apply($db,$statusEnvelope,$now)===['state'=>'not_invited','digest'=>null,'expires'=>null],'own uninvited status only');
        agent_reg_enroll($db,$g,$now);
        $db->exec('UPDATE ap_registration_control SET accepting=0');
        rejects_code(fn()=>agent_reg_apply($db,$e,$now),'registration_closed','closed registration coarse code');
        $db->exec('UPDATE ap_registration_control SET accepting=1');
        foreach (['username'=>['admin','username_rejected'],'header_png'=>['not-base64','image_rejected']] as $field=>[$value,$reason]) {
            $badDraft=agent_reg_envelope(fixture_envelope($g['secret'],$g['key'],'apply',agent_reg_json(array_merge($p,[$field=>$value])),$now),$now);
            rejects_code(fn()=>agent_reg_apply($db,$badDraft,$now),$reason,'invited invalid field coarse code: '.$field);
        }
        check(agent_reg_row($db,$fp)['state']==='invited' && (int)$db->query('SELECT COUNT(*) FROM ap_agent_registration_audit')->fetchColumn()===1,'rejected fields do not consume invitation or create audit transition');
        $pending=agent_reg_apply($db,$e,$now);
        check($pending['state']==='pending','staged');
        check((int)$db->query('SELECT COUNT(*) FROM ap_users')->fetchColumn()===0,'no account while pending');
        check((int)$db->query('SELECT COUNT(*) FROM actor_profile')->fetchColumn()===0,'no profile while pending');
        $row=agent_reg_row($db,$fp);
        check(!str_contains($row['draft'],$p['password']) && password_verify($p['password'],$row['credential_hash']),'only credential hash stored');
        rejects_code(fn()=>agent_reg_apply($db,$e,$now),'invitation_unavailable','apply replay rejected');
        $status=agent_reg_apply($db,agent_reg_envelope(fixture_envelope($g['secret'],$g['key'],'status','{}',$now),$now),$now);
        check(array_keys($status)===['state','digest','expires'],'status no private draft or credential');
        $publish=static function(string $kind,string $bytes): array { $p=tempnam(sys_get_temp_dir(),'agent-reg-media-'); file_put_contents($p,$bytes); $GLOBALS['test_media'][]=$p; return ['path'=>$p,'url'=>'https://example.com/'.$kind.'.png']; };
        $checkGuest=static fn()=> $g;
        rejects(fn()=>agent_reg_decide($db,$fp,$pending['digest'],true,$now,$checkGuest,$publish),'disabled approve');
        putenv('VAAK_AGENT_REGISTRATION=1');
        rejects(fn()=>agent_reg_decide($db,$fp,str_repeat('0',64),true,$now,$checkGuest,$publish),'exact digest enforced');
        rejects(fn()=>agent_reg_decide($db,$fp,$pending['digest'],true,$now,static function(){throw new DomainException('Revoked');},$publish),'fresh guest approval required');
        rejects(fn()=>agent_reg_decide($db,$fp,$pending['digest'],true,$now,$checkGuest,static function(){throw new RuntimeException('media failure');}),'media failure rollback');
        check((int)$db->query('SELECT COUNT(*) FROM ap_users')->fetchColumn()===0,'no partial user after rollback');
        $approved=agent_reg_decide($db,$fp,$pending['digest'],true,$now,$checkGuest,$publish);
        check($approved['state']==='approved' && $approved['user_id']>0,'owner approves exact draft');
        $u=$db->query('SELECT * FROM ap_users')->fetch();
        check((int)$u['is_admin']===0 && password_verify($p['password'],$u['password_hash']),'ordinary non-admin credentials');
        $profile=$db->query('SELECT * FROM actor_profile')->fetch();
        check((int)$profile['automated']===1 && str_contains($profile['summary'],'&amp;') && $profile['icon_url']!==null,'approved labeled profile');
        $row=agent_reg_row($db,$fp); check($row['draft']===null && $row['credential_hash']===null,'private draft purged after approval');
        rejects(fn()=>agent_reg_decide($db,$fp,$pending['digest'],true,$now,$checkGuest,$publish),'approval replay rejected');
        $g2=fixture_guest($now);agent_reg_enroll($db,$g2,$now);
        $e2=agent_reg_envelope(fixture_envelope($g2['secret'],$g2['key'],'apply',agent_reg_json($p),$now),$now);
        rejects_code(fn()=>agent_reg_apply($db,$e2,$now),'username_rejected','invited duplicate username coarse code');
        $e2=agent_reg_envelope(fixture_envelope($g2['secret'],$g2['key'],'apply',agent_reg_json(array_merge($p,['username'=>'collision_later'])),$now),$now);
        $pending2=agent_reg_apply($db,$e2,$now);
        $db->exec("INSERT INTO actor_profile(actor_key,name) VALUES ('collision_later','Existing profile')");
        rejects(fn()=>agent_reg_decide($db,$g2['id'],$pending2['digest'],true,$now,static fn()=>$g2,$publish),'existing profile never overwritten after staging');
        $denied=agent_reg_decide($db,$g2['id'],$pending2['digest'],false,$now,static fn()=>throw new RuntimeException('not needed'),$publish);
        check($denied['state']==='denied' && (int)$db->query('SELECT COUNT(*) FROM ap_users')->fetchColumn()===1,'denial no account');
        check((int)$db->query('SELECT COUNT(*) FROM ap_agent_registration_audit')->fetchColumn()===6,'audit records only state transitions');
        $g3=fixture_guest($now); $g3['expires']=$now+10; agent_reg_enroll($db,$g3,$now);
        $e3=agent_reg_envelope(fixture_envelope($g3['secret'],$g3['key'],'apply',agent_reg_json(array_merge($p,['username'=>'expiry_visitor'])),$now),$now);
        agent_reg_apply($db,$e3,$now);
        $db->beginTransaction();agent_reg_lock($db);check(agent_reg_expire_locked($db,$now+11)===1,'explicit expiry cleanup');$db->commit();
        $expired=agent_reg_row($db,$g3['id']);check($expired['state']==='revoked' && $expired['draft']===null && $expired['credential_hash']===null,'expired secrets cleared');
        agent_center_schema($db);
        $db->exec("INSERT INTO ap_users(username,actor_key,actor_id,password_hash,is_admin) VALUES ('operator','operator','https://local/users/operator','fixture',1)");
        $owner=(int)$db->query("SELECT id FROM ap_users WHERE username='operator'")->fetchColumn();
        putenv('VAAK_AGENT_REGISTRATION_OWNER_ID='.$owner);
        putenv('VAAK_AGENT_REGISTRATION_CENTER=1');
        $_SESSION=['vaak_user_id'=>$owner,AP_AUTH_CSRF_KEY=>'fixture-csrf'];
        $g4=fixture_guest($now);agent_reg_enroll($db,$g4,$now);
        $p4=array_merge($p,['username'=>'center_visitor']);
        $e4=agent_reg_envelope(fixture_envelope($g4['secret'],$g4['key'],'apply',agent_reg_json($p4),$now),$now);
        $pending4=agent_reg_apply($db,$e4,$now);
        $snapshot=agent_center_projection($db,$now);
        check($snapshot['pending']===1 && count($snapshot['events'])===1 && !str_contains(agent_reg_json($snapshot),'center_visitor'),'no guest profile data in notification projection');
        rejects(fn()=>agent_center_queue($db,$g4['id'],$pending4['digest'],'approve','bad',$now),'center CSRF required');
        $_SESSION['vaak_user_id']=(int)$u['id'];
        rejects(fn()=>agent_center_queue($db,$g4['id'],$pending4['digest'],'approve','fixture-csrf',$now),'non-owner session no center approval');
        $_SESSION['vaak_user_id']=$owner;
        rejects(fn()=>agent_center_queue($db,$g4['id'],str_repeat('0',64),'approve','fixture-csrf',$now),'center exact reviewed digest');
        agent_center_queue($db,$g4['id'],$pending4['digest'],'approve','fixture-csrf',$now);
        check((int)$db->query("SELECT COUNT(*) FROM ap_users WHERE username='center_visitor'")->fetchColumn()===0,'web approval only queues, no account');
        rejects(fn()=>agent_center_queue($db,$g4['id'],$pending4['digest'],'deny','fixture-csrf',$now),'no second owner decision');
        check(agent_center_projection($db,$now)['pending']===0,'queued case no repeated notification');
        rejects(fn()=>agent_center_run($db,$now,static fn()=>$g4,$publish,static fn()=>throw new DomainException('paused'),static fn()=>true),'paused worker refuses claim');
        $done=agent_center_run($db,$now,static fn()=>$g4,$publish,static fn()=>null,static fn()=>true);
        check($done['state']==='complete' && (int)$db->query("SELECT COUNT(*) FROM ap_users WHERE username='center_visitor'")->fetchColumn()===1,'worker final revalidation and provisioning');
        check(agent_center_run($db,$now,static fn()=>$g4,$publish,static fn()=>null,static fn()=>true)['state']==='idle','no worker replay');
        $g5=fixture_guest($now);agent_reg_enroll($db,$g5,$now);
        $e5=agent_reg_envelope(fixture_envelope($g5['secret'],$g5['key'],'apply',agent_reg_json(array_merge($p,['username'=>'revoked_owner_case'])),$now),$now);
        $pending5=agent_reg_apply($db,$e5,$now);
        agent_center_queue($db,$g5['id'],$pending5['digest'],'approve','fixture-csrf',$now);
        $db->prepare('UPDATE ap_users SET is_admin=0 WHERE id=?')->execute([$owner]);
        $failed=agent_center_run($db,$now,static fn()=>$g5,$publish,static fn()=>null,static fn()=>true);
        check($failed['state']==='failed' && (int)$db->query("SELECT COUNT(*) FROM ap_users WHERE username='revoked_owner_case'")->fetchColumn()===0,'revoked owner cannot provision');
        check(agent_center_projection($db,$now)['failed']===1,'failed owner decision visible');

    } finally {
        foreach ($GLOBALS['test_media']??[] as $path) @unlink($path);
        $GLOBALS['test_media']=[];
        if ($db->inTransaction()) $db->rollBack();
        if ($pg) $db->exec('DROP SCHEMA '.$schema.' CASCADE');
    }
}
echo "Agent registration smoke passed (".count($GLOBALS['checks'])." checks).\n";
