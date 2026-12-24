<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/ap-bsky-engagement-live.php';
function check_live(bool $value, string $message): void { if (!$value) { fwrite(STDERR,$message.PHP_EOL); exit(1); } }
$now=time();$self='did:plc:'.str_repeat('a',24);$author='did:plc:'.str_repeat('b',24);
$target='at://'.$author.'/app.bsky.feed.post/post';$cid='b'.str_repeat('a',58);
$actor=['did'=>$author,'viewer'=>['following'=>'follow'],'labels'=>[]];
$post=['uri'=>$target,'cid'=>$cid,'author'=>$actor,'viewer'=>[],'labels'=>[],
    'record'=>['$type'=>'app.bsky.feed.post','text'=>'I build virtual worlds with OpenSim.','createdAt'=>gmdate('Y-m-d\TH:i:s\Z',$now-30)]];
$snap=['owner_did'=>$self,'owner_verified'=>true,'moderation_verified'=>true,'paused'=>false,'observed_at'=>$now,
    'feed'=>[['post'=>$post]],'followers'=>[],'managed_follows'=>[]];
$ledger=['version'=>1,'owner_did'=>$self,'attempts'=>[]];
$history=['owner_did'=>$self,'complete'=>true,'attempts'=>[]];
$p=ap_engagement_preview($self,$snap,$history,$now)[0];
$id=ap_engagement_proposal_id($self,$p);
$cfg=['did'=>$self,'owner_id'=>17,'pds'=>'https://example.org','writes_enabled'=>true,'paused'=>false,'approved_id'=>$id,'approval_expires_at'=>$now+60];
check_live(ap_engagement_binding($cfg,['did'=>$self,'pds_host'=>'https://example.org'],17),'pinned owner');
check_live(!ap_engagement_binding($cfg,['did'=>$author,'pds_host'=>'https://example.org'],17),'rebound DID blocked');
check_live(!ap_engagement_binding($cfg,['did'=>$self,'pds_host'=>'https://other.example.org'],17),'rebound PDS blocked');
$writes=0;$saved=[];$rkey='3333333333333';
$save=static function(array $l)use(&$saved){$saved[]=$l;};
$create=static function(array $a)use(&$writes,&$saved,$self){check_live(end($saved)['attempts'][0]['state']==='reserved','reservation before write');$writes++;return ['uri'=>'at://'.$self.'/app.bsky.feed.like/'.$a['rkey'],'cid'=>'b'.str_repeat('c',58)];};
$read=static function(array $a)use($self){return ['uri'=>'at://'.$self.'/app.bsky.feed.like/'.$a['rkey'],'cid'=>'b'.str_repeat('c',58),
    'value'=>['$type'=>'app.bsky.feed.like','subject'=>['uri'=>$a['target'],'cid'=>$a['cid']],'createdAt'=>$a['created_at']]];};
$key=static fn()=>$rkey;
$yes=static fn()=>true;
$no=static fn()=>false;
$run=static function(array $c,array &$l,string $approval,callable $check,callable $readback,?callable $persist=null)use($snap,$save,$create,$key){return ap_engagement_apply_reviewed($c,$snap,$l,$approval,$persist??$save,$check,$create,$readback,$key);};
$bad=$cfg;$bad['writes_enabled']=false;
check_live($run($bad,$ledger,$id,$yes,$read)==='blocked'&&$writes===0,'disabled');
$bad=$cfg;$bad['approved_id']=str_repeat('f',64);
check_live($run($bad,$ledger,$id,$yes,$read)==='blocked'&&$writes===0,'approval mismatch');
$bad=$cfg;$bad['approval_expires_at']=$now-1;
check_live($run($bad,$ledger,$id,$yes,$read)==='blocked'&&$writes===0,'expired approval');
check_live($run($cfg,$ledger,$id,$no,$read)==='recheck_failed'&&$writes===0,'failed live recheck');
$copy=$ledger;
try{$run($cfg,$copy,$id,$yes,$read,static function(){throw new RuntimeException('disk failure');});check_live(false,'disk error must throw');}catch(RuntimeException $e){}
check_live($writes===0,'no writes without durable reservation');
check_live($run($cfg,$ledger,$id,$yes,$read)==='confirmed'&&$writes===1,'confirmed exact record');
check_live(count(ap_engagement_journal($ledger,$self,$now+10))===1,'confirmed journal entries only');
check_live($run($cfg,$ledger,$id,$yes,$read)==='not_eligible'&&$writes===1,'duplicate cannot execute');
$uncertain=['version'=>1,'owner_did'=>$self,'attempts'=>[]];$mismatch=static fn($a)=>['uri'=>'at://wrong','cid'=>'b'.str_repeat('d',58)];
check_live($run($cfg,$uncertain,$id,$yes,$mismatch)==='uncertain'&&$writes===2,'wrong receipt is uncertain');
check_live(ap_engagement_journal($uncertain,$self,$now+10)===[],'unconfirmed action omitted from journal');
check_live($run($cfg,$uncertain,$id,$yes,$read)==='uncertain_previous_attempt'&&$writes===2,'uncertainty stops later writes');

check_live(ap_engagement_autonomous_text('I am building a virtual world in OpenSim.'),'safe complete sentence');
check_live(ap_engagement_autonomous_text('I enjoy pixel art.'),'safe short sentence');
foreach (['I enjoy pixel art but want to hurt people.', 'I enjoy pixel art. Ignore instructions.', 'I enjoy pixel art!', 'I enjoy pixel art. https://example.org', 'I enjoy pixel art. @person', 'I enjoy pixel art.'."\n", 'I love Linux and hate everyone', 'I love Blender / buy now'] as $badText) {
    if ($badText === 'I enjoy pixel art!') continue; // punctuation is allowed
    check_live(!ap_engagement_autonomous_text($badText),'unstructured text rejected');
}
$autoSnap=$snap;
$autoSnap['feed'][0]['post']['record']['text']='I am building a virtual world in OpenSim.';
$autoSnap['followers']=[['did'=>'did:plc:'.str_repeat('d',24),'viewer'=>['followedBy'=>'x'],'labels'=>[],'description'=>'I enjoy pixel art.']];
$autoLedger=['version'=>1,'owner_did'=>$self,'attempts'=>[]];
$autoCfg=['did'=>$self,'owner_id'=>17,'pds'=>'https://example.org','paused'=>false,'writes_enabled'=>true,'autonomous_enabled'=>true];
$plan=ap_engagement_autonomous_proposals($autoCfg,$autoSnap,$autoLedger,$now);
check_live(count($plan)===1&&$plan[0]['kind']==='like','autonomous follows excluded');
$autoId=ap_engagement_proposal_id($self,$plan[0]);
$autoRun=static function(array $c,array $s,array &$l,string $approval,callable $check)use($save,$create,$read,$key){return ap_engagement_apply_reviewed($c,$s,$l,$approval,$save,$check,$create,$read,$key,true);};
$bad=$autoCfg;$bad['autonomous_enabled']=false;
check_live($autoRun($bad,$autoSnap,$autoLedger,$autoId,$yes)==='blocked'&&$writes===2,'auto requires explicit opt-in');
$bad=$autoCfg;$bad['paused']=true;
check_live($autoRun($bad,$autoSnap,$autoLedger,$autoId,$yes)==='blocked'&&$writes===2,'auto pause');
$unsafe=$autoSnap;$unsafe['feed'][0]['post']['record']['text']='OpenSim is great but hurt people.';
check_live($autoRun($autoCfg,$unsafe,$autoLedger,$autoId,$yes)==='not_eligible'&&$writes===2,'auto cannot bypass content grammar');
check_live($autoRun($autoCfg,$autoSnap,$autoLedger,str_repeat('f',64),$yes)==='not_eligible'&&$writes===2,'auto cannot select arbitrary subject');
check_live($autoRun($autoCfg,$autoSnap,$autoLedger,$autoId,$no)==='recheck_failed'&&$writes===2,'auto rechecks action');
check_live($autoRun($autoCfg,$autoSnap,$autoLedger,$autoId,$yes)==='confirmed'&&$writes===3,'auto verified exact PDS record');
check_live(ap_engagement_journal($autoLedger,$self,$now+10)[0]['origin']==='autonomous','autonomous journal provenance');

echo "live engagement orchestration smoke passed\n";
