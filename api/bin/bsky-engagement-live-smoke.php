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
$cfg=['did'=>$self,'owner_id'=>17,'pds'=>'https://example.org','writes_enabled'=>true,'approved_id'=>$id,'approval_expires_at'=>$now+60];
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
echo "live engagement orchestration smoke passed\n";
