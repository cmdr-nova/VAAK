<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-bsky-warm-plan.php';
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_warm_plan_fixture(;user=postgres)?$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable PostgreSQL and real worker required');
$db = new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    if (!$ok) throw new LogicException($label);
    $n++;
};
$compare = static function (int $limit, int $tick, array $expected, int $offset, int $total) use ($db,$check): void {
    foreach (['rust'=>1,'pdo'=>0] as $path=>$flag) {
        putenv("VAAK_RUST_BSKY_WARM_PLAN=$flag");
        $check(ap_bsky_warm_plan($db,$limit,$tick) === [$path,$expected,$offset,$total], "$path tick=$tick limit=$limit");
        $check(!$db->inTransaction(), 'no transaction during remote work');
    }
    putenv('VAAK_RUST_BSKY_WARM_PLAN=1');
};
$compare(2,10,[],0,0);
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at,disabled_at)
    SELECT i,'warm'||i,'','warm'||i,'https://example.invalid/users/warm'||i,'','',CASE WHEN i=102 THEN 'disabled' END
    FROM generate_series(101,108) i;
    INSERT INTO bsky_sessions(owner_user_id,handle,did,access_jwt_enc,refresh_jwt_enc,connected_at,updated_at)
    SELECT i,'warm.invalid',CASE WHEN i=103 THEN '' ELSE 'did:plc:warm'||i END,'fixture','fixture','',''
    FROM generate_series(101,109) i WHERE i<>108");
$eligible = [101,104,105,106,107];
$compare(2,0,[101,104],0,5);
$compare(2,1,[105,106],2,5);
$compare(2,2,[107,101],4,5);
$compare(2,3,[104,105],1,5);
$compare(5,3,$eligible,0,5);
$compare(50,1,$eligible,0,5);
$compare(1,4,[107],4,5);
$check(iterator_to_array(ap_bsky_warm_targets($db,0,2,2),false) === [107,101],'cron');
$check(iterator_to_array(ap_bsky_warm_targets($db,104,2,2),false) === [104],'manual user');
foreach ([102,103,108,109] as $id) $check(ap_bsky_warm_identity($db,$id) === null,'inactive owner');
$did = ap_bsky_warm_identity($db,101);
$check($did === 'did:plc:warm101','active link');
$db->beginTransaction();
$db->exec("UPDATE bsky_sessions SET did='did:plc:new' WHERE owner_user_id=101");
$check(ap_bsky_warm_identity($db,101)!==$did,'relink');
$db->exec("UPDATE ap_users SET disabled_at='now' WHERE id=101");
$check(ap_bsky_warm_identity($db,101)===null,'disabled after planning');
$check(ap_bsky_warm_plan($db,2,0)===['pdo',[104,105],0,4] && $db->inTransaction(),'caller transaction');
$db->rollBack();
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at)
    SELECT i,'warm'||i,'','warm'||i,'https://example.invalid/users/warm'||i,'','' FROM generate_series(201,300) i;
    INSERT INTO bsky_sessions(owner_user_id,handle,did,access_jwt_enc,refresh_jwt_enc,connected_at,updated_at)
    SELECT i,'warm.invalid','did:plc:warm'||i,'fixture','fixture','','' FROM generate_series(201,300) i");
$all = [...$eligible,...range(201,300)];
foreach (['rust'=>1,'pdo'=>0] as $path=>$flag) {
    putenv("VAAK_RUST_BSKY_OWNER_PAGE=$flag");
    $check(ap_bsky_owner_page($db,0,300)===[$path,array_slice($all,0,50)],'first page');
    $check(ap_bsky_owner_page($db,245,300)===[$path,range(246,295)],'middle page');
    $check(ap_bsky_owner_page($db,295,300)===[$path,range(296,300)],'tail page');
    $check(ap_bsky_owner_page($db,300,300)===[$path,[]],'empty page');
    $check(iterator_to_array(ap_bsky_active_owners($db,297),false)===array_slice($all,0,-3),'initial high bound');
    $check(iterator_to_array(ap_bsky_warm_targets($db,0,0,1),false)===$all,'paged all mode');
    $check(!$db->inTransaction(), 'snapshot released');
}
putenv('VAAK_RUST_BSKY_OWNER_PAGE=1');
$compare(50,2,[...range(296,300),...array_slice($all,0,45)],100,105);
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
$check(ap_bsky_owner_page($db,0,105)===['pdo',[101,104,105]],'missing page worker');
$check(ap_bsky_warm_plan($db,2,1)===['pdo',[105,106],2,105],'unavailable worker');
echo "Bluesky warm plan PASS ($n checks)\n";
