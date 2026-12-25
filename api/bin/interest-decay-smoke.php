<?php
declare(strict_types=1);

// All fixtures are connection-local. No application bootstrap or live account reads.
require dirname(__DIR__).'/ap-signals.php';
require __DIR__.'/migration-reference-functions.php';
reference_load(dirname(__DIR__).'/ap-admin.php', ['admin_home_favourite_actor_weights']);
function ap_db(): PDO { return $GLOBALS['db']; }
function verify_decay(bool $pass, string $label): void {
    if (!$pass) throw new RuntimeException($label);
}
$db = new PDO(getenv('VAAK_INTEREST_TEST_DSN') ?: 'sqlite::memory:');
$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$id = $driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY';
$now = 1800000000;
$cases = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/recommendations/interest-decay.json'),
    true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as [$days,$expected]) {
    verify_decay(abs(ap_interest_retention($days * 86400) - $expected) < 1e-9, "curve day $days");
}
foreach (['favourite'=>'masto_favourites','boost'=>'masto_reblogs','mention'=>'mentions'] as $kind=>$table) {
    $actor = $kind === 'mention' ? 'actor_id' : 'target_actor';
    $db->exec("CREATE TEMP TABLE $table (id $id, owner_user_id BIGINT, $actor TEXT, created_at TEXT, deleted_at TEXT)");
    $db->exec("CREATE INDEX test_{$table}_time ON $table(owner_user_id,created_at DESC)");
    $insert = $db->prepare("INSERT INTO $table(owner_user_id,$actor,created_at,deleted_at) VALUES(?,?,?,?)");
    foreach ($cases as [$days,$expected]) {
        $created = gmdate('c', $now - $days * 86400);
        $insert->execute([7,"https://test/$days/",$created,null]);
        $insert->execute([8,"https://test/$days/",$created,null]);
    }
    $insert->execute([7,'expired',gmdate('c',$now - 141*86400),null]);
    $insert->execute([7,'bad','unknown',null]);
    if ($kind === 'mention') $insert->execute([7,'deleted',gmdate('c',$now),'gone']);
    $weights = ap_interest_actor_weights($db,7,$kind,$now);
    verify_decay(count($weights) === count($cases), "$kind cutoff, malformed or deleted");
    foreach ($cases as [$days,$expected]) {
        verify_decay(abs(($weights["https://test/$days"] ?? -1) - $expected) < 1e-9,"$kind day $days");
    }
    verify_decay(ap_interest_actor_weights($db,0,$kind,$now) === [], "$kind guest");
    foreach ([0,14,28] as $days) $insert->execute([9,'recent/',gmdate('c',$now-$days*86400),null]);
    for ($i=0; $i<12; $i++) $insert->execute([9,'old',gmdate('c',$now-56*86400),null]);
    verify_decay(ap_interest_actor_weights($db,9,$kind,$now,1) === ['recent'=>1.75], "$kind decay before top cutoff");
}
$db->exec("INSERT INTO masto_favourites(owner_user_id,target_actor,created_at)
    WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<2001)
    SELECT 10, CASE WHEN i=1 THEN 'outside' ELSE 'inside' END, '2027-01-15T08:00:00+00:00' FROM n");
verify_decay(ap_interest_actor_weights($db,10,'favourite',$now) === ['inside'=>2000.0], 'input cap');
$st = $db->prepare('UPDATE masto_favourites SET created_at=? WHERE owner_user_id=10');
$st->execute([gmdate('c')]);
verify_decay(admin_home_favourite_actor_weights(10) === ['inside'=>64.0], 'Home score cap');
echo "interest-decay ($driver): PASS\n";
