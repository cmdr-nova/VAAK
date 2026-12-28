<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Only synthetic accounts, a migrated loopback database and offline XRPC.
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_notif_poll_fixture(;user=postgres)?$/D', $dsn)) {
    throw new RuntimeException('Use a disposable migrated notification fixture');
}
require __DIR__.'/migration-reference-functions.php';
require dirname(__DIR__).'/ap-bsky-notif-cli.php';
reference_load(dirname(__DIR__).'/ap-bsky.php', ['ap_bsky_connect','ap_bsky_session_row',
    'ap_bsky_budget_begin','ap_bsky_budget_clear','ap_bsky_budget_remaining']);
const AP_BSKY_NOTIF_REASONS = ['mention'];
const AP_BSKY_NOTIF_POLL_BUDGET = 45;
const AP_BSKY_DEFAULT_PDS = 'https://pds.invalid';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_column_exists(PDO $db, string $table, string $col): bool { return true; }
function ap_bsky_tab_enabled(): bool { return true; }
function ap_bsky_migrate(): void {}
function ap_net_host_is_public(string $host): bool { return true; }
function ap_auth_secret_encrypt(string $v): string { return 'fixture'; }
function ap_bsky_sync_profile_from_vaak(int $id): array { return ['ok'=>true]; }
function ap_bsky_own_posts_backfill_enqueue(...$args): void {}
function ap_bsky_access_token(int $uid, bool $refresh): array { return ['ok'=>true,'access'=>(string)$uid]; }
function ap_bsky_feed_hosts(string $pds): array { return [$pds]; }
function ap_bsky_xrpc($host,$method,$verb,$query,$body,$token,$timeout): array {
    global $events,$mode,$did;
    if ($method==='com.atproto.server.createSession') {
        return ['ok'=>true,'json'=>['accessJwt'=>'fixture','refreshJwt'=>'fixture','did'=>$did]];
    }
    if ($method==='app.bsky.notification.updateSeen') {
        $events[]="seen$token";
        return ['ok'=>true];
    }
    if ($method!=='app.bsky.notification.listNotifications') throw new LogicException('unexpected XRPC');
    $events[]="list$token";
    if ($mode==='throw' && $token==='11') throw new RuntimeException('private-fixture');
    if ($mode==='relink') ap_db()->exec("UPDATE bsky_sessions SET did='did:plc:changed' WHERE owner_user_id=11");
    return ['ok'=>true,'json'=>['cursor'=>'page2','notifications'=>[['reason'=>'mention'],['reason'=>'unknown']]]];
}
function ap_bsky_ingest_notifications($uid,$rows,$push): array {
    global $events,$mode;
    $events[]="ingest$uid-".count($rows).'-'.(int)$push;
    if ($mode==='disconnect') ap_db()->exec("UPDATE bsky_sessions SET did='did:plc:replacement' WHERE owner_user_id=11");
    return ['inserted'=>1,'pushed'=>(int)$push];
}
function ap_bsky_ingest_mention_thread_replies($uid,$push): array {
    $GLOBALS['events'][]="thread$uid";
    return [];
}
function ap_bsky_refresh_hide_set($uid,$force): array {
    $GLOBALS['events'][]="hide$uid";
    if ($uid===11) throw new RuntimeException('private-fixture');
    return ['ok'=>true,'cached'=>true];
}
$db = new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at,disabled_at)
    SELECT i,'poll'||i,'','poll'||i,'https://example.invalid/users/poll'||i,'','',CASE WHEN i=12 THEN 'disabled' END
    FROM generate_series(11,13) i");
$n=0;
$check=static function(bool $ok,string $label) use (&$n): void {
    if (!$ok) throw new LogicException($label);
    $n++;
};
$events=[];
$mode='';
foreach ([11,12,13,14] as $uid) {
    $did="did:plc:poll$uid";
    $check(ap_bsky_connect($uid,'initial','fixture')['ok'],'fixture connect');
}
$check(ap_bsky_poll_notifications(11)['ok'] && $events===['list11','ingest11-1-0','seen11'],'silent baseline and reason filter');
$did='did:plc:poll11';
$check(ap_bsky_connect(11,'renamed','fixture')['ok'] && ap_bsky_session_row(11)['notif_cursor']==='page2','same DID rename');
$events=[];
$check(ap_bsky_poll_notifications(11)['ok'] && $events===['list11','ingest11-1-1','thread11','seen11'],'incremental');
$did='did:plc:next';
$check(ap_bsky_connect(11,'different','fixture')['ok'],'reconnect');
$row=ap_bsky_session_row(11);
$check($row['notif_cursor']===null && $row['notif_seen_at']===null && $row['notif_polled_at']===null,'new DID reset');
foreach (['relink'=>['list11'],'disconnect'=>['list11','ingest11-1-0']] as $mode=>$want) {
    $events=[];
    $check(!ap_bsky_poll_notifications(11)['ok'] && $events===$want,'changed session '.$mode);
    $check(ap_bsky_session_row(11)['notif_polled_at']===null,'no stale checkpoint');
}
$events=[];
$mode='throw';
ap_bsky_notif_run($db,0,50);
$check($events===['list11','list13','ingest13-1-0','seen13','hide11','hide13'],'exceptions isolated, polls first');
$check(ap_bsky_budget_remaining()===null,'budget cleared');
$events=[];
ap_bsky_notif_run($db,12,50);
$check(!$events,'disabled manual target');
echo "Bluesky notification poll PASS ($n checks)\n";
