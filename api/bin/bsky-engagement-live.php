<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
umask(0077);
define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-bsky.php';
require_once dirname(__DIR__) . '/ap-action-queue.php';
require_once dirname(__DIR__) . '/ap-lists.php';
require_once dirname(__DIR__) . '/ap-bsky-engagement-live.php';

const ENGAGEMENT_CONFIG = '/etc/vaak-engagement/config.json';
const ENGAGEMENT_DIR = '/var/lib/vaak-engagement';

function engagement_read_private(string $path, int $uid, int $max, bool $config = false): array
{
    if (is_link($path)) throw new RuntimeException('symlink');
    $f = fopen($path, 'rb');
    if ($f === false) throw new RuntimeException('open');
    try {
        $st = fstat($f); $ls = lstat($path);
        if (!$st || !$ls || $st['ino'] !== $ls['ino'] || $st['dev'] !== $ls['dev']
            || ($st['mode'] & 0170000) !== 0100000 || $st['uid'] !== $uid
            || ($st['mode'] & ($config ? 0027 : 0077)) !== 0 || $st['size'] > $max) throw new RuntimeException('permissions');
        $raw = stream_get_contents($f, $max + 1);
        if (!is_string($raw) || strlen($raw) > $max) throw new RuntimeException('size');
        $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($result)) throw new RuntimeException('shape');
        return $result;
    } finally { fclose($f); }
}

function engagement_save(array $state): void
{
    $path = tempnam(ENGAGEMENT_DIR, '.ledger-');
    if ($path === false) throw new RuntimeException('temp');
    try {
        $f = fopen($path, 'wb');
        if ($f === false) throw new RuntimeException('write');
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        try {
            if (fwrite($f, $json) !== strlen($json) || !fflush($f) || !fsync($f)) throw new RuntimeException('persist');
        } finally { fclose($f); }
        if (!rename($path, ENGAGEMENT_DIR . '/ledger.json')) throw new RuntimeException('rename');
        // Sync the directory as well so the reservation survives an OS crash.
        $dir = fopen(ENGAGEMENT_DIR, 'r');
        if ($dir === false) throw new RuntimeException('directory sync');
        try { if (!fsync($dir)) throw new RuntimeException('directory sync'); } finally { fclose($dir); }
    } finally { if (is_file($path)) unlink($path); }
}

function engagement_owner(array $config): array
{
    $name = $config['username'] ?? null;
    if (!is_string($name)) throw new RuntimeException('config');
    $user = ap_local_user_by_username($name);
    $id = (int)($user['id'] ?? 0);
    $row = ap_bsky_session_row($id);
    if (!is_array($row) || !ap_engagement_binding($config, $row, $id) || !ap_action_queue_bind_owner($id)) throw new RuntimeException('identity');
    return [$id, $row];
}

function engagement_xrpc(array $config, int $id, string $ns, array $query = [], ?array $body = null): ?array
{
    if (!in_array($ns, ['com.atproto.server.getSession', 'app.bsky.feed.getTimeline', 'app.bsky.graph.getFollowers',
        'app.bsky.feed.getPosts', 'app.bsky.actor.getProfile', 'com.atproto.repo.createRecord', 'com.atproto.repo.getRecord'], true)) return null;
    if (($body !== null) !== ($ns === 'com.atproto.repo.createRecord')) return null;
    $session = ap_bsky_session_row($id);
    if (!is_array($session) || !ap_engagement_binding($config, $session, $id)) return null;
    $tok = ap_bsky_access_token($id, false);
    $session = ap_bsky_session_row($id);
    if (empty($tok['ok']) || !is_array($session) || !ap_engagement_binding($config, $session, $id)) return null;
    // Never fall back to public AppView or a different host with this token.
    $who = ap_bsky_xrpc($config['pds'], 'com.atproto.server.getSession', 'GET', null, null, $tok['access'], 5);
    if (empty($who['ok']) || ($who['json']['did'] ?? null) !== $config['did']) return null;
    if ($ns === 'com.atproto.server.getSession') return $who['json'];
    $result = ap_bsky_xrpc($config['pds'], $ns, $body === null ? 'GET' : 'POST', $query, $body, $tok['access'], 8);
    return !empty($result['ok']) && is_array($result['json'] ?? null) ? $result['json'] : null;
}

/** Direct SQL reads fail closed; shared policy helpers handle aliases. */
function engagement_moderation(int $id): array
{
    if (!ap_search_refresh_current_policy($id)) throw new RuntimeException('moderation');
    $hidden = [];
    $st = ap_db()->prepare('SELECT did FROM bsky_hide_dids WHERE owner_user_id=?');
    $st->execute([$id]);
    foreach ($st->fetchAll() as $r) $hidden[(string)$r['did']] = true;
    foreach (ap_lists_moderation_members($id) as $r) {
        foreach ([$r['actor_id'], $r['bsky_did']] as $ref) if ($ref !== '') $hidden[(string)$ref] = true;
    }
    $st = ap_db()->prepare('SELECT phrase FROM ap_muted_words WHERE owner_user_id=?');
    $st->execute([$id]); $phrases = [];
    foreach ($st->fetchAll() as $r) {
        $phrase = ap_muted_words_normalize_haystack((string)$r['phrase']);
        if ($phrase !== '') $phrases[] = $phrase;
    }
    return [$hidden, $phrases];
}

function engagement_allowed(array $actor, string $text, int $id, array $policy): bool
{
    $did = $actor['did'] ?? null; $handle = $actor['handle'] ?? null;
    if (!ap_engagement_did($did) || !is_string($handle) || !preg_match('/^[a-zA-Z0-9.-]+$/D', $handle)) return false;
    [$hidden, $phrases] = $policy;
    foreach ([$did, 'https://bsky.app/profile/'.$did, 'https://bsky.app/profile/'.$handle] as $ref) {
        if (isset($hidden[$ref]) || ap_is_blocked_actor($ref) || ap_is_globally_muted_actor($ref, $handle)
            || ap_user_is_blocked($ref, $handle, $id) || ap_is_muted_actor($ref, $id)) return false;
    }
    $text = ap_muted_words_normalize_haystack($text);
    foreach ($phrases as $phrase) if (mb_strpos($text, $phrase, 0, 'UTF-8') !== false) return false;
    return true;
}

function engagement_snapshot(array $config, int $id, bool $includeFollowers = true): array
{
    $moderation = engagement_moderation($id);
    $feed = engagement_xrpc($config, $id, 'app.bsky.feed.getTimeline', ['limit'=>40]);
    $followers = $includeFollowers ? engagement_xrpc($config, $id, 'app.bsky.graph.getFollowers', ['actor'=>$config['did'],'limit'=>50])
        : ['followers'=>[], 'subject'=>['did'=>$config['did']]];
    if (!is_array($feed['feed'] ?? null) || !is_array($followers['followers'] ?? null)
        || count($feed['feed']) > 40 || count($followers['followers']) > 50
        || ($followers['subject']['did'] ?? null) !== $config['did']) throw new RuntimeException('feed');
    $filtered = []; $follows = [];
    foreach ($feed['feed'] as $item) {
        $p = $item['post'] ?? null;
        if (is_array($p) && is_array($p['author'] ?? null) && is_string($p['record']['text'] ?? null)
            && engagement_allowed($p['author'], $p['record']['text'], $id, $moderation)) $filtered[] = $item;
    }
    foreach ($followers['followers'] as $a) {
        if (is_array($a) && is_string($a['description'] ?? null)
            && engagement_allowed($a, $a['description'], $id, $moderation)) $follows[] = $a;
    }
    return ['owner_did'=>$config['did'],'owner_verified'=>true,'moderation_verified'=>true,
        'paused'=>($config['paused'] ?? true), 'observed_at'=>time(),'feed'=>$filtered,
        'followers'=>$follows,'managed_follows'=>[]];
}

function engagement_recheck(array $config, int $id, array $p, bool $autonomous = false): bool
{
    if (engagement_read_private(ENGAGEMENT_CONFIG, 0, 4096, true) !== $config) return false;
    [$currentId] = engagement_owner($config); if ($currentId !== $id) return false;
    $policy = engagement_moderation($id);
    // Avoid racing existing queued work; no automatic coalescing or retries.
    $st = ap_db()->prepare("SELECT COUNT(*) FROM ap_action_queue WHERE owner_user_id=? AND platform='bsky' AND target_key=? AND status IN ('pending','processing')");
    $st->execute([$id,$p['target']]); if ((int)$st->fetchColumn() !== 0) return false;
    $snap = ['owner_did'=>$config['did'],'owner_verified'=>true,'moderation_verified'=>true,
        'paused'=>false,'observed_at'=>time(),'feed'=>[],'followers'=>[],'managed_follows'=>[]];
    if ($p['kind'] === 'follow') {
        if ($autonomous) return false;
        $a = engagement_xrpc($config,$id,'app.bsky.actor.getProfile',['actor'=>$p['target']]);
        if (!is_array($a) || !is_string($a['description']??null) || !engagement_allowed($a,$a['description'],$id,$policy)) return false;
        $snap['followers'] = [$a];
    } else {
        $res = engagement_xrpc($config,$id,'app.bsky.feed.getPosts',['uris'=>$p['target']]);
        $post = $res['posts'][0] ?? null;
        if (!is_array($post) || ($post['cid']??null)!==$p['cid'] || !is_array($post['author']??null)
            || !is_string($post['record']['text']??null) || !engagement_allowed($post['author'],$post['record']['text'],$id,$policy)) return false;
        if ($autonomous && !ap_engagement_autonomous_text($post['record']['text'])) return false;
        $snap['feed'] = [['post'=>$post]];
    }
    // Reuse policy to revalidate content, identities and viewer state. For
    // boost the single candidate would otherwise be offered a like first.
    $fake = ['owner_did'=>$config['did'],'complete'=>true,'attempts'=>[]];
    $eligible = ap_engagement_preview($config['did'],$snap,$fake,time());
    foreach ($eligible as $x) if ($x['target']===$p['target'] && $x['author_did']===$p['author_did']
        && ($x['cid']??null)===($p['cid']??null) && $x['topic']===$p['topic']) return true;
    return false;
}

try {
    if ($argc < 2 || $argc > 3 || !in_array($argv[1], ['--init','--preview','--apply-reviewed','--journal','--autonomous-preview','--autonomous'], true)
        || (($argv[1] === '--apply-reviewed') !== ($argc === 3))) throw new RuntimeException('usage');
    $parent = lstat(dirname(ENGAGEMENT_CONFIG));
    if (!$parent || ($parent['mode']&0170000)!==0040000 || $parent['uid']!==0 || ($parent['mode']&0022)!==0) throw new RuntimeException('config directory');
    $cfg = engagement_read_private(ENGAGEMENT_CONFIG, 0, 4096, true);
    $uid = posix_geteuid();
    $st = lstat(ENGAGEMENT_DIR);
    if ($uid === 0 || !$st || ($st['mode']&0170000)!==0040000 || ($st['mode']&0077)!==0 || $st['uid']!==$uid) throw new RuntimeException('state directory');
    $lockpath = ENGAGEMENT_DIR.'/lock';
    if (is_link($lockpath)) throw new RuntimeException('lock');
    $lock = fopen($lockpath,'c+b');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
    [$id] = engagement_owner($cfg);
    $file = ENGAGEMENT_DIR.'/ledger.json';
    if ($argv[1] === '--init') {
        if (file_exists($file) || is_link($file)) throw new RuntimeException('already initialized');
        engagement_save(['version'=>1,'owner_did'=>$cfg['did'],'attempts'=>[]]); echo "initialized\n"; exit;
    }
    $ledger = engagement_read_private($file,$uid,8388608);
    if (!ap_engagement_ledger_valid($ledger,$cfg['did'])) throw new RuntimeException('ledger');
    if ($argv[1] === '--journal') {
        echo json_encode(['owner_did'=>$cfg['did'],'receipts'=>ap_engagement_journal($ledger,$cfg['did'],time())],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
        exit;
    }
    $auto = in_array($argv[1], ['--autonomous-preview','--autonomous'], true);
    if ($argv[1] === '--autonomous' && (($cfg['writes_enabled']??null)!==true || ($cfg['autonomous_enabled']??null)!==true || ($cfg['paused']??null)!==false)) {
        echo "autonomous_disabled\n"; exit;
    }
    $snapshot = engagement_snapshot($cfg,$id,!$auto);
    $autoPlan = $auto ? ap_engagement_autonomous_proposals($cfg,$snapshot,$ledger,time()) : [];
    if ($argv[1] === '--autonomous-preview') {
        echo json_encode(['mode'=>'autonomous-preview','proposals'=>$autoPlan], JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL; exit;
    }
    if ($argv[1] === '--autonomous' && $autoPlan === []) { echo "no_eligible_proposal\n"; exit; }
    if ($argv[1] === '--preview') {
        $out = [];
        foreach (ap_engagement_preview($cfg['did'],$snapshot,['owner_did'=>$cfg['did'],'complete'=>true,'attempts'=>$ledger['attempts']],time()) as $p) {
            $p['approval_id']=ap_engagement_proposal_id($cfg['did'],$p); $out[]=$p;
        }
        echo json_encode(['mode'=>'preview','proposals'=>$out],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL; exit;
    }
    $approved = $auto ? ap_engagement_proposal_id($cfg['did'],$autoPlan[0]) : $argv[2];
    $status = ap_engagement_apply_reviewed($cfg,$snapshot,$ledger,$approved,
        'engagement_save', fn($p)=>engagement_recheck($cfg,$id,$p,$auto),
        function($a) use($cfg,$id,$auto) {
            // Check kill switch once more immediately before sending.
            if (engagement_read_private(ENGAGEMENT_CONFIG,0,4096,true)!==$cfg || ($cfg['paused']??null)!==false
                || ($cfg['writes_enabled']??null)!==true || ($auto ? (($cfg['autonomous_enabled']??null)!==true || !in_array($a['kind'],['like','boost'],true)) : (($cfg['approval_expires_at']??0)<time()))) return null;
            $collection=ap_engagement_collection($a['kind']);
            $record=['$type'=>$collection,'subject'=>$a['kind']==='follow'?$a['target']:['uri'=>$a['target'],'cid'=>$a['cid']], 'createdAt'=>$a['created_at']];
            return engagement_xrpc($cfg,$id,'com.atproto.repo.createRecord',[],['repo'=>$cfg['did'],'collection'=>$collection,'rkey'=>$a['rkey'],'record'=>$record]);
        },
        fn($a)=>engagement_xrpc($cfg,$id,'com.atproto.repo.getRecord',['repo'=>$cfg['did'],'collection'=>ap_engagement_collection($a['kind']),'rkey'=>$a['rkey']]),
        fn()=>ap_action_queue_make_tid(random_int(0,1023)),$auto);
    echo $status.PHP_EOL; exit($status==='confirmed'?0:1);
} catch(Throwable $e) {
    fwrite(STDERR,"Engagement blocked; check private operator configuration, identity, policy, and ledger.\n"); exit(1);
}
