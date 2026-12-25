<?php
/** Staged agent registration. No guest authority is inherited by a VAAK account. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit;
}

const AGENT_REG_BODY_MAX = 400000;
const AGENT_REG_DOMAIN = "VAAK-AGENT-REGISTRATION-V1\0";

function agent_reg_enabled(): bool { return getenv('VAAK_AGENT_REGISTRATION') === '1'; }
function agent_reg_require(bool $ok): void { if (!$ok) throw new DomainException('Agent registration request not accepted.'); }

/** Only used after authenticating the envelope; never expose exception text. */
final class AgentRegistrationClientError extends DomainException {
    public function __construct(public readonly string $reason) {
        parent::__construct('Agent registration request not accepted.');
    }
}
function agent_reg_client_error(string $reason): never { throw new AgentRegistrationClientError($reason); }
function agent_reg_error_response(Throwable $e): array {
    $code = $e instanceof AgentRegistrationClientError && in_array($e->reason,
        ['not_invited','invitation_unavailable','registration_closed','username_rejected','image_rejected'],true)
        ? $e->reason : 'request_rejected';
    return ['error'=>'Request not accepted.','code'=>$code];
}
function agent_reg_json(mixed $v): string {
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
function agent_reg_fields(mixed $v, array $keys): void {
    agent_reg_require(is_array($v) && !array_is_list($v));
    $actual = array_keys($v); sort($actual); sort($keys);
    agent_reg_require($actual === $keys);
}
function agent_reg_b64(mixed $s, int $max): string {
    agent_reg_require(is_string($s) && strlen($s) <= 4 * (int)ceil($max / 3));
    $bytes = base64_decode($s, true);
    agent_reg_require(is_string($bytes) && strlen($bytes) <= $max && base64_encode($bytes) === $s);
    return $bytes;
}
function agent_reg_envelope(string $raw, int $now): array {
    agent_reg_require(strlen($raw) <= AGENT_REG_BODY_MAX);
    $e = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    agent_reg_fields($e, ['v','action','key','time','nonce','payload','sig']);
    agent_reg_require(agent_reg_json($e) === $raw && $e['v'] === 1 && in_array($e['action'], ['apply','status'], true));
    agent_reg_require(is_int($e['time']) && $e['time'] >= $now - 120 && $e['time'] <= $now + 15);
    agent_reg_require(is_string($e['nonce']) && preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D', $e['nonce']) === 1);
    $key = agent_reg_b64($e['key'], 32);
    $sig = agent_reg_b64($e['sig'], 64);
    $payload = agent_reg_b64($e['payload'], 280000);
    agent_reg_require(strlen($key) === 32 && strlen($sig) === 64);
    $msg = AGENT_REG_DOMAIN . implode("\n", [$e['action'],$e['key'], (string)$e['time'],$e['nonce'],$e['payload']]);
    agent_reg_require(sodium_crypto_sign_verify_detached($sig, $msg, $key));
    agent_reg_require($e['action'] !== 'status' || $payload === '{}');
    return ['fingerprint'=>hash('sha256',$key),'key'=>$e['key'],'action'=>$e['action'],'payload'=>$payload];
}
function agent_reg_text(mixed $s, int $max, bool $multiline = false): string {
    agent_reg_require(is_string($s) && mb_check_encoding($s, 'UTF-8') && mb_strlen($s) <= $max);
    $check = $multiline ? str_replace("\n", '', $s) : $s;
    agent_reg_require(!preg_match('/[\p{C}<>]/u', $check));
    return $s;
}
function agent_reg_url(mixed $v): string {
    $v = agent_reg_text($v, 400);
    agent_reg_require(!preg_match('/[\s\\x5c"\']/u', $v));
    $p = parse_url($v);
    agent_reg_require(is_array($p) && ($p['scheme'] ?? '') === 'https' && isset($p['host'])
        && !isset($p['user']) && !isset($p['pass']) && (!isset($p['port']) || $p['port'] === 443));
    $host = strtolower($p['host']);
    agent_reg_require(preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/D', $host) === 1
        && !preg_match('/\.(?:localhost|local|internal|test|invalid|onion)\z/D', $host));
    return $v; // Metadata only. Never resolve, fetch or verify these URLs.
}
function agent_reg_png(mixed $input, string $kind): ?string {
    if ($input === null) return null;
    $raw = agent_reg_b64($input, 96000);
    agent_reg_require($raw!=='');
    $info = @getimagesizefromstring($raw);
    agent_reg_require(is_array($info) && $info[2] === IMAGETYPE_PNG && $info[0] >= 64 && $info[1] >= 64
        && $info[0] <= ($kind === 'avatar' ? 512 : 1024) && $info[1] <= 512
        && ($kind !== 'avatar' || $info[0] === $info[1]) && !str_contains($raw, 'acTL'));
    $im = @imagecreatefromstring($raw);
    agent_reg_require($im instanceof GdImage);
    imagepalettetotruecolor($im); imagealphablending($im, false); imagesavealpha($im, true);
    // Keep the original byte/dimension limits and strip input metadata. A
    // palette-compressed header can expand when converted to truecolor;
    // use lossless compression first, then bounded, aspect-preserving resize.
    try {
        for ($attempt=0; $attempt<6; $attempt++) {
            ob_start();
            try { $ok = imagepng($im, null, 9); $bytes = ob_get_contents(); }
            finally { ob_end_clean(); }
            agent_reg_require($ok && is_string($bytes));
            if (strlen($bytes) <= 128000) return base64_encode($bytes);
            if ($kind !== 'header' || $attempt === 5) break;
            $w=imagesx($im); $h=imagesy($im);
            $nw=(int)floor($w*0.75); $nh=(int)floor($h*0.75);
            if ($nw<64 || $nh<64) break;
            $next=imagecreatetruecolor($nw,$nh);
            agent_reg_require($next instanceof GdImage);
            try {
                imagealphablending($next,false); imagesavealpha($next,true);
                agent_reg_require(imagecopyresampled($next,$im,0,0,0,0,$nw,$nh,$w,$h));
            } catch (Throwable $e) { imagedestroy($next); throw $e; }
            imagedestroy($im); $im=$next;
        }
        agent_reg_require(false);
    } finally { imagedestroy($im); }
}
function agent_reg_draft(string $raw): array {
    $p = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    agent_reg_require(agent_reg_json($p) === $raw);
    agent_reg_fields($p, ['username','display_name','bio','links','avatar_png','header_png','password']);
    if (!is_string($p['username']) || preg_match('/\A[a-z][a-z0-9_]{1,29}\z/D',$p['username']) !== 1
        || !ap_auth_username_ok($p['username'])) agent_reg_client_error('username_rejected');
    $name = agent_reg_text($p['display_name'], 100);
    agent_reg_require(trim($name) !== '');
    $bio = agent_reg_text($p['bio'], 1000, true);
    agent_reg_require(is_array($p['links']) && array_is_list($p['links']) && count($p['links']) <= 4);
    $links = [];
    foreach ($p['links'] as $link) {
        agent_reg_fields($link, ['label','url']);
        $label = agent_reg_text($link['label'], 60);
        agent_reg_require(trim($label) !== '');
        $links[] = ['label'=>$label,'url'=>agent_reg_url($link['url'])];
    }
    $credential = $p['password'];
    agent_reg_require(is_string($credential) && strlen($credential) >= 16 && strlen($credential) <= 72
        && !preg_match('/[\x00-\x1f\x7f]/', $credential));
    try {
        $avatar=agent_reg_png($p['avatar_png'],'avatar'); $header=agent_reg_png($p['header_png'],'header');
    } catch (DomainException $e) { agent_reg_client_error('image_rejected'); }
    $draft = ['username'=>$p['username'],'display_name'=>$name,'bio'=>$bio,'links'=>$links,
        'avatar_png'=>$avatar,'header_png'=>$header];
    return [$draft, password_hash($credential, PASSWORD_DEFAULT)];
}
function agent_reg_schema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS ap_agent_registration (
        fingerprint TEXT PRIMARY KEY, public_key TEXT NOT NULL, expires BIGINT NOT NULL,
        state TEXT NOT NULL CHECK(state IN ('invited','pending','approved','denied','revoked')),
        created BIGINT NOT NULL, updated BIGINT NOT NULL, draft TEXT, digest TEXT,
        credential_hash TEXT, user_id BIGINT)");
    $db->exec("CREATE TABLE IF NOT EXISTS ap_agent_registration_audit (
        fingerprint TEXT NOT NULL, event TEXT NOT NULL, at BIGINT NOT NULL, digest TEXT)");
}
function agent_reg_audit(PDO $db, string $fp, string $event, int $now, ?string $digest = null): void {
    $db->prepare('INSERT INTO ap_agent_registration_audit(fingerprint,event,at,digest) VALUES (?,?,?,?)')->execute([$fp,$event,$now,$digest]);
}
function agent_reg_find_row(PDO $db, string $fp, bool $lock = false): ?array {
    agent_reg_require(preg_match('/\A[a-f0-9]{64}\z/D',$fp) === 1);
    $sql = 'SELECT * FROM ap_agent_registration WHERE fingerprint=?';
    if ($lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') $sql .= ' FOR UPDATE';
    $st = $db->prepare($sql); $st->execute([$fp]); $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
function agent_reg_row(PDO $db, string $fp, bool $lock = false): array {
    $row=agent_reg_find_row($db,$fp,$lock);
    agent_reg_require($row!==null); return $row;
}
function agent_reg_lock(PDO $db): void {
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') $db->exec('LOCK TABLE ap_agent_registration IN SHARE ROW EXCLUSIVE MODE');
    else $db->exec("UPDATE ap_agent_registration SET updated=updated WHERE fingerprint=''");
}
function agent_reg_guest(string $path, string $fp, int $now): array {
    agent_reg_require(preg_match('/\A[a-f0-9]{64}\z/D',$fp) === 1 && $path !== '' && is_file($path)
        && realpath($path) === $path && !is_link($path));
    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true); $db->busyTimeout(1000);
    try {
        $st = $db->prepare('SELECT id,public_key,status,expires FROM peers WHERE id=:id');
        $st->bindValue(':id',$fp,SQLITE3_TEXT); $result = $st->execute(); $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize(); $st->close();
        agent_reg_require(is_array($row) && $row['status'] === 'approved' && (int)$row['expires'] > $now);
        $key = agent_reg_b64($row['public_key'],32);
        agent_reg_require(strlen($key) === 32 && hash_equals($fp, hash('sha256',$key)));
        return $row;
    } finally { $db->close(); }
}
/** Must run under gateway write lock inside a transaction. */
function agent_reg_expire_locked(PDO $db,int $now): int {
        // Purge private drafts of expired invitations; preserve audit and spent fingerprints.
        $expired=$db->prepare("SELECT fingerprint,digest FROM ap_agent_registration WHERE state IN ('invited','pending') AND expires<=?");
        $expired->execute([$now]);
        foreach ($expired->fetchAll(PDO::FETCH_ASSOC) as $old) agent_reg_audit($db,$old['fingerprint'],'expired',$now,$old['digest']);
        $st=$db->prepare("UPDATE ap_agent_registration SET state='revoked',draft=NULL,credential_hash=NULL,updated=? WHERE state IN ('invited','pending') AND expires<=?");
        $st->execute([$now,$now]);
    return $st->rowCount();
}
function agent_reg_enroll(PDO $db, array $guest, int $now): void {
    agent_reg_require($guest['status'] === 'approved' && (int)$guest['expires'] > $now);
    $fp = $guest['id']; $db->beginTransaction();
    try {
        agent_reg_lock($db);
        agent_reg_expire_locked($db,$now);
        agent_reg_require((int)$db->query("SELECT COUNT(*) FROM ap_agent_registration WHERE state IN ('invited','pending')")->fetchColumn() < 32);
        $db->prepare("INSERT INTO ap_agent_registration(fingerprint,public_key,expires,state,created,updated) VALUES (?,?,?,'invited',?,?)")
            ->execute([$fp,$guest['public_key'],min((int)$guest['expires'],$now+86400),$now,$now]);
        agent_reg_audit($db,$fp,'enrolled',$now); $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
function agent_reg_apply(PDO $db, array $e, int $now): array {
    $row = agent_reg_find_row($db,$e['fingerprint']);
    if ($row===null) {
        // Proved possession of this key, not membership in the guest registry.
        // No lookup of other keys, labels, accounts or guest approval state.
        if ($e['action']==='status') return ['state'=>'not_invited','digest'=>null,'expires'=>null];
        agent_reg_client_error('not_invited');
    }
    agent_reg_require(hash_equals($row['public_key'],$e['key']));
    if ($e['action'] === 'status') return ['state'=>(in_array($row['state'],['invited','pending'],true) && (int)$row['expires'] <= $now ? 'expired' : $row['state']),'digest'=>$row['digest'],'expires'=>(int)$row['expires']];
    if ($row['state'] !== 'invited' || (int)$row['expires'] <= $now) agent_reg_client_error('invitation_unavailable');
    if (!ap_registration_accepting($db)) agent_reg_client_error('registration_closed');
    [$draft,$hash] = agent_reg_draft($e['payload']);
    // Only a live invite can check a candidate username; do not reveal which
    // constraint rejected it. A race is still checked at final approval.
    $st=$db->prepare('SELECT 1 FROM ap_users WHERE username=? OR actor_key=?');
    $st->execute([$draft['username'],$draft['username']]);
    if ($st->fetchColumn()) agent_reg_client_error('username_rejected');
    $st=$db->prepare('SELECT 1 FROM actor_profile WHERE actor_key=?');
    $st->execute([$draft['username']]);
    if ($st->fetchColumn()) agent_reg_client_error('username_rejected');
    $json = agent_reg_json($draft); $digest = hash('sha256', $e['fingerprint']."\n".$json);
    $db->beginTransaction();
    try {
        agent_reg_lock($db);
        if (!ap_registration_accepting($db,true)) agent_reg_client_error('registration_closed');
        $st=$db->prepare("UPDATE ap_agent_registration SET state='pending',draft=?,digest=?,credential_hash=?,updated=? WHERE fingerprint=? AND public_key=? AND state='invited' AND expires>?");
        $st->execute([$json,$digest,$hash,$now,$e['fingerprint'],$e['key'],$now]);
        if ($st->rowCount() !== 1) agent_reg_client_error('invitation_unavailable');
        agent_reg_audit($db,$e['fingerprint'],'submitted',$now,$digest); $db->commit();
        return ['state'=>'pending','digest'=>$digest];
    } catch (Throwable $ex) { $db->rollBack(); throw $ex; }
}
function agent_reg_review(array $row, string $digest): array {
    agent_reg_require($row['state'] === 'pending' && preg_match('/\A[a-f0-9]{64}\z/D',$digest) === 1
        && is_string($row['draft']) && hash_equals((string)$row['digest'],$digest)
        && hash_equals($digest,hash('sha256',$row['fingerprint']."\n".$row['draft'])));
    return json_decode($row['draft'],true,12,JSON_THROW_ON_ERROR);
}
function agent_reg_escape(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function agent_reg_profile_fields(array $draft): array {
    $links = [];
    foreach ($draft['links'] as $l) {
        $url = agent_reg_escape($l['url']);
        $links[]=['type'=>'PropertyValue','name'=>$l['label'],'value'=>'<a href="'.$url.'" rel="nofollow noopener noreferrer">'.$url.'</a>'];
    }
    return ['summary'=>'<p>'.nl2br(agent_reg_escape($draft['bio']),false).'</p>','attachments'=>agent_reg_json($links)];
}
function agent_reg_decide(PDO $db, string $fp, string $digest, bool $approve, int $now, callable $guestCheck, callable $publish, ?callable $authorize=null): array {
    $paths=[]; $db->beginTransaction();
    try {
        agent_reg_lock($db);
        $row = agent_reg_row($db,$fp,true); $draft = agent_reg_review($row,$digest);
        $uid = null;
        if ($approve || $authorize!==null) {
            // Match the ordinary approval lock order: users before registration control.
            if (ap_db_driver($db) === 'pgsql') $db->exec('LOCK TABLE ap_users IN SHARE ROW EXCLUSIVE MODE');
            else $db->exec('UPDATE ap_users SET updated_at=updated_at WHERE id=-1');
        }
        if($authorize!==null) $authorize($draft);
        if ($approve) {
            agent_reg_require(agent_reg_enabled() && (int)$row['expires'] > $now && ap_registration_accepting($db,true));
            $guest = $guestCheck($fp,$now);
            agent_reg_require(hash_equals($row['public_key'],$guest['public_key']));
            $existing=$db->prepare('SELECT 1 FROM actor_profile WHERE actor_key=?');
            $existing->execute([$draft['username']]); agent_reg_require(!$existing->fetchColumn());
            $uid = ap_auth_create_account_row($db,$draft['username'],'',$row['credential_hash'],ap_db_now());
            $urls=[];
            foreach (['avatar','header'] as $kind) {
                $urls[$kind] = null;
                if ($draft[$kind.'_png'] !== null) {
                    $media = $publish($kind,agent_reg_b64($draft[$kind.'_png'],128000));
                    $paths[]=$media['path']; $urls[$kind]=$media['url'];
                }
            }
            $fields=agent_reg_profile_fields($draft);
            $st=$db->prepare('UPDATE actor_profile SET name=?,summary=?,attachment_json=?,icon_url=?,image_url=?,automated=1,updated_at=? WHERE actor_key=?');
            $st->execute([$draft['display_name'],$fields['summary'],$fields['attachments'],$urls['avatar'],$urls['header'],ap_db_now(),$draft['username']]);
            agent_reg_require($st->rowCount() === 1);
        }
        $state = $approve ? 'approved' : 'denied';
        $db->prepare('UPDATE ap_agent_registration SET state=?,updated=?,draft=NULL,credential_hash=NULL,user_id=? WHERE fingerprint=?')
            ->execute([$state,$now,$uid,$fp]);
        agent_reg_audit($db,$fp,$state,$now,$digest); $db->commit();
        return ['state'=>$state,'user_id'=>$uid,'username'=>$approve?$draft['username']:null];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($paths as $path) @unlink($path);
        throw $e;
    }
}
