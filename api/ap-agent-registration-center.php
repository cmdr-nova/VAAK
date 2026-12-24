<?php
/** Private human review queue. The web tier can request, never provision. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__) { http_response_code(403);exit; }
require_once __DIR__.'/ap-agent-registration.php';

function agent_center_owner_id(): int {
    $id=getenv('VAAK_AGENT_REGISTRATION_OWNER_ID');
    return is_string($id) && preg_match('/\A[1-9][0-9]{0,17}\z/D',$id)===1 ? (int)$id : 0;
}
function agent_center_enabled(): bool { return agent_reg_enabled() && getenv('VAAK_AGENT_REGISTRATION_CENTER')==='1' && agent_center_owner_id()>0; }
function agent_center_assert_owner(PDO $db,int $id,bool $lock=false): void {
    agent_reg_require(agent_center_enabled() && $id===agent_center_owner_id());
    $sql='SELECT id FROM ap_users WHERE id=? AND is_admin=1 AND disabled_at IS NULL';
    if ($lock && ap_db_driver($db)==='pgsql') $sql.=' FOR UPDATE';
    $st=$db->prepare($sql);$st->execute([$id]);agent_reg_require((int)$st->fetchColumn()===$id);
}
function agent_center_session(PDO $db): int {
    $admin=ap_registration_current_admin($db);
    $id=(int)($admin['id']??0);agent_center_assert_owner($db,$id);return $id;
}
function agent_center_schema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS ap_agent_registration_decisions (
      fingerprint TEXT PRIMARY KEY, digest TEXT NOT NULL, owner_id BIGINT NOT NULL,
      decision TEXT NOT NULL CHECK(decision IN ('approve','deny')), state TEXT NOT NULL CHECK(state IN ('queued','claimed','complete','failed')),
      requested BIGINT NOT NULL, updated BIGINT NOT NULL)");
}
function agent_center_queue(PDO $db,string $fp,string $digest,string $action,string $csrf,int $now): void {
    agent_reg_require(in_array($action,['approve','deny'],true) && ap_auth_csrf_ok($csrf));
    $id=agent_center_session($db);$db->beginTransaction();
    try {
        agent_reg_lock($db); agent_center_assert_owner($db,$id,true);
        $row=agent_reg_row($db,$fp,true); agent_reg_review($row,$digest);
        if ($action==='approve') agent_reg_require((int)$row['expires']>$now && ap_registration_accepting($db,true));
        $st=$db->prepare("INSERT INTO ap_agent_registration_decisions(fingerprint,digest,owner_id,decision,state,requested,updated)
        VALUES (?,?,?,?,'queued',?,?) ON CONFLICT(fingerprint) DO NOTHING");
        $st->execute([$fp,$digest,$id,$action,$now,$now]);agent_reg_require($st->rowCount()===1);
        agent_reg_audit($db,$fp,'owner_'.$action.'_queued',$now,$digest);$db->commit();
    } catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
}
function agent_center_rows(PDO $db,int $now): array {
    $st=$db->prepare("SELECT r.fingerprint,r.digest,r.expires,r.state,d.state AS decision_state,d.decision
      FROM ap_agent_registration r LEFT JOIN ap_agent_registration_decisions d ON d.fingerprint=r.fingerprint
      WHERE r.state='pending' ORDER BY r.created LIMIT 32");$st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function agent_center_projection(PDO $db,int $now): array {
    $rows=agent_center_rows($db,$now);$events=[];
    foreach($rows as $r) if ((int)$r['expires']>$now && $r['decision_state']===null)
        $events[]=hash('sha256',"VAAK-AGENT-REGISTRATION-NOTICE-V1\n".$r['fingerprint']."\n".$r['digest']);
    sort($events);
    return ['v'=>1,'updated'=>$now,'pending'=>count($events),'events'=>$events,
      'queued'=>count(array_filter($rows,static fn($r)=>in_array($r['decision_state'],['queued','claimed'],true))),
      'failed'=>min(32,(int)$db->query("SELECT COUNT(*) FROM ap_agent_registration_decisions WHERE state='failed'")->fetchColumn())];
}
function agent_center_claim(PDO $db,int $now): ?array {
    agent_reg_require(agent_center_enabled());
    $db->beginTransaction();
    try {
        agent_reg_lock($db);
        $row=$db->query("SELECT fingerprint,digest,owner_id,decision,requested FROM ap_agent_registration_decisions WHERE state='queued' ORDER BY requested LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row) {$db->commit();return null;}
        // One attempt only. A crash leaves a claimed record for manual reconciliation.
        $st=$db->prepare("UPDATE ap_agent_registration_decisions SET state='claimed',updated=? WHERE fingerprint=? AND state='queued'");
        $st->execute([$now,$row['fingerprint']]);agent_reg_require($st->rowCount()===1);
        agent_reg_audit($db,$row['fingerprint'],'owner_decision_claimed',$now,$row['digest']);$db->commit();return $row;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function agent_center_finish(PDO $db,array $row,string $state,int $now): void {
    agent_reg_require(in_array($state,['complete','failed'],true));$db->beginTransaction();
    try {
        agent_reg_lock($db);$st=$db->prepare("UPDATE ap_agent_registration_decisions SET state=?,updated=? WHERE fingerprint=? AND digest=? AND state='claimed'");
        $st->execute([$state,$now,$row['fingerprint'],$row['digest']]);agent_reg_require($st->rowCount()===1);
        agent_reg_audit($db,$row['fingerprint'],'owner_decision_'.$state,$now,$row['digest']);$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function agent_center_run(PDO $db,int $now,callable $guestCheck,callable $publish,callable $pauseCheck,callable $provision,?callable $verifyDraft=null): array {
    $pauseCheck();$row=agent_center_claim($db,$now);if(!$row)return ['state'=>'idle'];
    try {
        $pauseCheck();
        agent_reg_require((int)$row['requested'] >= $now-900 && (int)$row['requested'] <= $now+15);
        $result=agent_reg_decide($db,$row['fingerprint'],$row['digest'],$row['decision']==='approve',$now,$guestCheck,$publish,
            static function(array $draft) use($db,$row,$pauseCheck,$verifyDraft):void {$pauseCheck();agent_center_assert_owner($db,(int)$row['owner_id'],true);if($row['decision']==='approve' && $verifyDraft!==null)$verifyDraft($draft);});
    }catch(Throwable $e){agent_center_finish($db,$row,'failed',time());return ['state'=>'failed'];}
    if ($row['decision']==='approve') {
        try {$result['provisioned']=(bool)$provision($result['username'],$result['user_id']);}
        catch(Throwable $e){$result['provisioned']=false;}
    }
    $state=($row['decision']==='approve' && empty($result['provisioned']))?'failed':'complete';
    agent_center_finish($db,$row,$state,time());
    return ['state'=>$state,'provisioned'=>$result['provisioned']??null];
}
