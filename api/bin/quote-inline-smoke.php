<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_quote_fixture;user=postgres$/D', getenv('AP_DB_DSN') ?: '')) {
    throw new RuntimeException('Requires a local migrated vaak_quote_fixture');
}
putenv('VAAK_FEATURE_REMOTE_MEDIA_WARM=0');
define('AP_ADMIN_LIB_ONLY', true);
require dirname(__DIR__).'/ap-admin.php';
require dirname(__DIR__).'/ap-quote-inline.php';
$checks = 0;
function inline_check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
    ++$GLOBALS['checks'];
}
$db=ap_db();
$db->beginTransaction();
ap_asks_migrate();
$db->exec("ALTER TABLE masto_list_accounts ADD COLUMN IF NOT EXISTS bsky_did text;
ALTER TABLE masto_lists ADD COLUMN IF NOT EXISTS bsky_moderation_action text, ADD COLUMN IF NOT EXISTS list_kind text;
CREATE TABLE IF NOT EXISTS bsky_actor_profiles(actor_ref text PRIMARY KEY, did text, profile_json text, updated_at text)");
$vaakOwnerId=$GLOBALS['vaak_owner_id']=71001;
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at)
    VALUES (71001,'qreader','fixture','qreader','https://mkultra.monster/users/qreader','2026','2026')");
$GLOBALS['vaak_user']=ap_auth_user_by_id(71001);
$GLOBALS['vaak_actor_key']='qreader';
$GLOBALS['vaak_actor_id']='https://mkultra.monster/users/qreader';
$url='https://remote.invalid/users/q/statuses/711';
$bsky='https://bsky.app/profile/did:plc:qfixture/post/3abcd';
$at='at://did:plc:qfixture/app.bsky.feed.post/3abcd';
inline_check(admin_inline_quotes([$url,$bsky],71001,'home')===[null,null], 'cold cache');
$db->prepare("INSERT INTO events(id,created_at,type,actor_id,object_id,host,summary,visibility,action_taken)
    VALUES (71322,?,'Create','https://remote.invalid/users/q',?,'remote.invalid','Fed fixture text','public','log')")
    ->execute([gmdate('c'),$url]);
$post=['uri'=>$at,'vaak_labels_at'=>time(),'author'=>['did'=>'did:plc:qfixture','displayName'=>'Quote','handle'=>'quote.invalid'],
    'record'=>['text'=>'Bluesky fixture text','createdAt'=>gmdate('c')]];
$db->prepare("INSERT INTO bsky_posts(bsky_uri,author_did,raw_json,seen_at,updated_at) VALUES (?,'did:plc:qfixture',?,?,?)")
    ->execute([$at,json_encode($post),gmdate('c'),gmdate('c')]);
$cards=admin_inline_quotes([$url,$bsky],71001,'home');
inline_check(str_contains((string)$cards[0],'Fed fixture text'), 'Fediverse warmed');
inline_check(str_contains((string)$cards[1],'Bluesky fixture text'), 'Bluesky warmed');
inline_check(admin_inline_quote_status($url,71002)===null,'viewer mismatch');
$GLOBALS['ap_bsky_hide_did_cache'][71001]=['did:plc:qfixture'=>true];
inline_check(admin_inline_quote_status($bsky,71001)===null,'hidden author');
unset($GLOBALS['ap_bsky_hide_did_cache'][71001]);
inline_check(admin_inline_quote_status($url,0)===null,'guest');
inline_check(admin_inline_quote_status('http://remote.invalid/notes/foo',71001)===null,'HTTP');
inline_check(count(admin_inline_quotes(array_fill(0,6,$url),71001,'home'))===4, 'batch cap');
$db->exec("UPDATE events SET spoiler_text='Warning' WHERE id=71322");
$cw=admin_inline_quotes([$url],71001,'home')[0];
inline_check(str_contains((string)$cw,'<details class="cw-gate">') && str_contains($cw,'Warning'), 'content warning');
$db->exec("UPDATE events SET visibility='direct' WHERE id=71322");
inline_check(admin_inline_quote_status($url,71001)===null,'direct');
$db->exec("UPDATE events SET visibility='public', action_taken='deleted' WHERE id=71322");
inline_check(admin_inline_quote_status($url,71001)===null,'deleted');
$post['labels']=[['val'=>'porn']];
$db->prepare("UPDATE bsky_posts SET raw_json=? WHERE bsky_uri=?")->execute([json_encode($post),$at]);
$sens=admin_inline_quotes([$bsky],71001,'home')[0];
inline_check(str_contains((string)$sens,'<details class="cw-gate">') && str_contains($sens,'Bluesky fixture text'),'sensitive labels fold behind a warning');
$post['labels']=[['val'=>'!hide']];
$db->prepare("UPDATE bsky_posts SET raw_json=? WHERE bsky_uri=?")->execute([json_encode($post),$at]);
inline_check(admin_inline_quote_status($bsky,71001)===null,'hidden labels');
$post['labels']=[];
$post['author']['labels']=[['val'=>'!no-unauthenticated']];
$db->prepare("UPDATE bsky_posts SET raw_json=? WHERE bsky_uri=?")->execute([json_encode($post),$at]);
inline_check(str_contains((string)admin_inline_quotes([$bsky],71001,'home')[0],'Bluesky fixture text'),'logged-out-only author label');
$GLOBALS['vaak_guest_profile']=true;
$guestSt=['uri'=>$at,'url'=>$bsky,'content'=>'<p>Bluesky fixture text</p>','created_at'=>gmdate('c'),'account'=>['acct'=>'quote.invalid','display_name'=>'Quote'],'media_attachments'=>[]];
inline_check(!str_contains(admin_feed_quote_embed_html($guestSt,'status',['url'=>$bsky]),'Bluesky fixture text'),'guest never sees logged-out-only author');
$GLOBALS['vaak_guest_profile']=false;
unset($post['author']['labels']);
unset($post['labels']);
$post['author']['did']='did:plc:other';
$db->prepare("UPDATE bsky_posts SET raw_json=? WHERE bsky_uri=?")->execute([json_encode($post),$at]);
inline_check(admin_inline_quote_status($bsky,71001)===null,'DID mismatch');
$db->rollBack();
echo "Inline quotes passed ($checks checks)\n";
