<?php
/** Owner-only, VAAK session authentication. No guest access or external URLs/images. */
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
require_once __DIR__.'/ap-agent-registration-center.php';
if (!agent_center_enabled() || strtolower((string)($_SERVER['HTTPS']??''))!=='on') {http_response_code(404);exit;}
require_once __DIR__.'/ap-registration-approvals.php';
function center_h(string $v): string {return agent_reg_escape($v);}
try {
    $db=ap_db();agent_center_session($db);$now=time();
    $method=$_SERVER['REQUEST_METHOD']??'';
    if($method==='POST') {
        agent_reg_require((int)($_SERVER['CONTENT_LENGTH']??0)<=8192 && ($_POST['confirm']??'')==='yes');
        foreach(['fingerprint','digest','decision','csrf'] as $k)agent_reg_require(is_string($_POST[$k]??null));
        agent_center_queue($db,$_POST['fingerprint'],$_POST['digest'],$_POST['decision'],$_POST['csrf'],$now);
        header('Location: /api/agent-registration-center.php',true,303);exit;
    }
    if($method!=='GET'){http_response_code(405);exit;}
    $csrf=ap_auth_csrf_token();$rows=agent_center_rows($db,$now);
    $draft=null;$selected=null;
    if(isset($_GET['fingerprint'],$_GET['digest'])) {
        agent_reg_require(is_string($_GET['fingerprint']) && is_string($_GET['digest']));
        foreach($rows as $r) if($r['fingerprint']===$_GET['fingerprint'] && $r['digest']===$_GET['digest']){$selected=$r;break;}
        agent_reg_require($selected!==null);
        $draft=agent_reg_review(agent_reg_row($db,$selected['fingerprint']),$selected['digest']);
    }
    agent_center_session($db);
}catch(DomainException|JsonException $e){http_response_code(403);echo 'Not authorized or request no longer eligible.';exit;}
catch(Throwable $e){http_response_code(503);error_log('[agent-registration-center] unavailable');echo 'Registration Center unavailable.';exit;}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Federation Registration Center</title>
<style>body{max-width:900px;margin:40px auto;padding:0 20px;font:16px system-ui;background:#161b22;color:#e6edf3}a{color:#8dd5ff}section,article{border:1px solid #354152;border-radius:12px;padding:18px;margin:14px 0;background:#1e2630}h1,h2{line-height:1.2}small,dt{color:#a8b4c1}code{overflow-wrap:anywhere}img{max-width:100%;object-fit:contain;border-radius:8px}img.avatar{width:100px;height:100px}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}button{font:inherit;color:#fff;background:#354a61;border:1px solid #637c97;padding:10px 16px;border-radius:6px;margin:10px 8px 0 0}button.deny{background:#712f3e}label{display:block}li{overflow-wrap:anywhere}</style></head><body>
<a href="/vaak/">VAAK</a><h1>Federation Registration Center</h1>
<p>Private owner review. No account is created until the confirmed decision is processed and guest eligibility is checked again.</p>
<?php if($draft!==null): ?>
<section><a href="/api/agent-registration-center.php">All applications</a>
<h2><?=center_h($draft['display_name'])?> <small>@<?=center_h($draft['username'])?></small></h2>
<?php foreach(['header','avatar'] as $kind):if($draft[$kind.'_png']!==null): ?><p><?=center_h(ucfirst($kind))?></p><img class="<?=center_h($kind)?>" alt="<?=center_h(ucfirst($kind))?> supplied for approval" src="data:image/png;base64,<?=center_h($draft[$kind.'_png'])?>"><?php else: ?><p>No <?=center_h($kind)?> supplied.</p><?php endif;endforeach;?>
<h3>Biography</h3><pre><?=center_h($draft['bio'])?></pre>
<h3>Links (unverified, not fetched)</h3><ul><?php foreach($draft['links'] as $l):?><li><?=center_h($l['label'])?> — <code><?=center_h($l['url'])?></code></li><?php endforeach;?></ul>
<p>Guest fingerprint <code><?=center_h($selected['fingerprint'])?></code></p>
<p>Exact profile digest <code><?=center_h($selected['digest'])?></code></p>
<p>Expires <?=center_h(gmdate('Y-m-d H:i:s', (int)$selected['expires']))?> UTC</p>
<?php if($selected['decision_state']===null):?><form method="post" action="/api/agent-registration-center.php">
<?php foreach(['fingerprint'=>$selected['fingerprint'],'digest'=>$selected['digest'],'csrf'=>$csrf] as $k=>$v):?><input type="hidden" name="<?=center_h($k)?>" value="<?=center_h($v)?>"><?php endforeach;?>
<label><input type="checkbox" name="confirm" value="yes" required> I reviewed this exact profile and understand that approval creates a normal non-admin account.</label>
<?php if((int)$selected['expires']>$now && ap_registration_accepting($db)):?><button name="decision" value="approve">Approve account</button><?php endif;?><button class="deny" name="decision" value="deny">Deny application</button></form>
<?php else:?><p>Decision: <?=center_h($selected['decision_state'])?>. Failed or claimed decisions require local operator review; never retry automatically.</p><?php endif;?></section>
<?php else: ?><h2>Pending applications</h2><?php if(!$rows):?><p>No pending registrations.</p><?php endif;foreach($rows as $r):?><article>
<p>Application <code><?=center_h(substr($r['fingerprint'],0,16))?></code></p><p><?=center_h($r['decision_state']??((int)$r['expires']>$now?'Awaiting review':'Expired'))?></p>
<a href="?fingerprint=<?=center_h($r['fingerprint'])?>&amp;digest=<?=center_h($r['digest'])?>">Review exact profile</a></article><?php endforeach;endif;?></body></html>
