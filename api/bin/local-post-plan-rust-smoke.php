<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/ap-local-post-plan.php';
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_local_post_plan_fixture(;user=postgres)?$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Require a disposable migrated planning database and real worker');
$db = new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    if (!$ok) throw new LogicException($label);
    $n++;
};
$now = strtotime('2026-12-27T12:00:00Z');
$base = 'https://mkultra.monster/users/';
$actor = 'plan_a';
$db->beginTransaction();
$db->exec("INSERT INTO actor_profile(actor_key,name,summary,updated_at,auto_delete_posts_7d)
    SELECT 'plan' || i,'','','',1 FROM generate_series(1,34) i;
    INSERT INTO actor_profile(actor_key,name,summary,updated_at,auto_delete_posts_7d)
    VALUES ('plan_a','','','',1),('planxa','','','',0),('Plan_A','','','',1),('plan_b','','','',1);
    INSERT INTO ap_users(username,password_hash,actor_key,actor_id,created_at,updated_at)
    VALUES ('plan_a','','plan_a','https://mkultra.monster/users/plan_a','','')");
$add = $db->prepare("INSERT INTO masto_statuses(local_id,note_id,published,content_text) VALUES (?,?,?,'private fixture')");
$old = '2026-12-14T11:00:00Z';
foreach (['plan_a','planxa','plan_a2','plan_b','plan1','plan33'] as $i=>$key) {
    $add->execute([100+$i, $base.$key.'/notes/test', $old]);
}
$add->execute([110,'https://other.invalid/users/plan_a/notes/test',$old]);
$add->execute([111,$base.'plan_a/notesX/wrong',$old]);
$add->execute([112,$base.'plan_a/notes/exact',gmdate('c',$now-604800)]);
$add->execute([113,$base.'plan_a/notes/old',gmdate('c',$now-604801)]);
$add->execute([114,$base.'plan_a/notes/recent',gmdate('c',$now-30)]);
for ($i=200;$i<=250;$i++) $add->execute([$i,$base."plan_b/notes/$i",$old]);
$db->commit();
$expected = ['plan_a'=>[100,113], 'planxa'=>[], 'plan_b'=>[103,...range(200,248)]];
$keys = array_keys($expected);
foreach (['rust'=>1, 'pdo'=>0] as $path=>$on) {
    putenv("VAAK_RUST_LOCAL_POST_PLAN=$on");
    $check(ap_local_post_page($db,$keys,$now) === [$path,$expected], "$path namespace, consent, order, age and cap");
    $all = iterator_to_array(ap_local_post_candidates($db,$now));
    $check(($all['plan1'] ?? []) === [104] && ($all['plan33'] ?? []) === [105]
        && ($all['plan_a'] ?? []) === [100,113] && count($all) === 4, "$path multiple pages");
}
putenv('VAAK_RUST_LOCAL_POST_PLAN=1');
$due = static fn ($id=100) => ap_local_post_still_due($db,$actor,$id,$now);
$check($due() && $due(113) && !$due(112) && !$due(114),'strict time window');
$check(!$due(101) && !$due(102) && !$due(110) && !$due(111),'owner isolation');
$check(!ap_local_post_still_due($db,'plan_b',103,$now),'orphaned profile');
foreach ([
    "UPDATE actor_profile SET auto_delete_posts_7d=0 WHERE actor_key='plan_a'",
    "UPDATE ap_users SET disabled_at='now' WHERE actor_key='plan_a'",
    "UPDATE ap_users SET actor_id='https://other.invalid/users/plan_a' WHERE actor_key='plan_a'",
    "UPDATE masto_statuses SET note_id='https://mkultra.monster/users/planxa/notes/changed' WHERE local_id=100",
    "UPDATE masto_statuses SET published='2026-12-20T11:50:00-01:00' WHERE local_id=100",
    "UPDATE masto_statuses SET published='2026-02-30T01:00:00Z' WHERE local_id=100",
    "UPDATE masto_statuses SET published='' WHERE local_id=100",
    "DELETE FROM masto_statuses WHERE local_id=100",
] as $sql) {
    $db->beginTransaction();
    $db->exec($sql);
    $check(!$due(), 'changed or invalid status must be skipped');
    $db->rollBack();
}
$db->beginTransaction();
$check(ap_local_post_page($db,$keys,$now) === ['pdo',$expected], 'stay on caller transaction');
$db->rollBack();
// Exercise the real signing context with a stub in place of federation.
require_once dirname(__DIR__) . '/ap-db.php';
ap_request_actor_set('previous');
$stats = ['retention_deleted'=>0, 'retention_errors'=>0];
$log = static fn ($text) => throw new LogicException($text);
$called = [];
$db->beginTransaction();
ap_local_post_apply($db,$actor,[101,100,113],$now,$stats,$log,
    static function ($id) use ($db,&$called): array {
        $called[] = [ap_request_actor_get()['key'],$id];
        $db->exec("UPDATE actor_profile SET auto_delete_posts_7d=0 WHERE actor_key='plan_a'");
        return ['ok'=>true];
    });
$db->rollBack();
$check($called === [['plan_a',100]] && $stats['retention_deleted'] === 1, 'live opt-out stops remaining work');
$check(ap_request_actor_get()['key'] === 'previous', 'restore signing context');
try {
    ap_local_post_apply($db,$actor,[100],$now,$stats,$log,static fn ($id) => throw new RuntimeException('interrupted'));
    throw new LogicException('expected interruption');
} catch (RuntimeException $e) {
    $check($e->getMessage() === 'interrupted' && ap_request_actor_get()['key'] === 'previous','restore actor on interruption');
}
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
$check(ap_local_post_page($db,$keys,$now) === ['pdo',$expected], 'missing worker');
$check((int)$db->query("SELECT count(*) FROM masto_statuses WHERE content_text='private fixture'")->fetchColumn() === 62, 'read-only planning');
echo "local post plan PostgreSQL PASS ($n checks)\n";
