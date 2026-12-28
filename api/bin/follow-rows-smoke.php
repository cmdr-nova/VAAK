<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_follow_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Expected fresh local follow fixture');
require dirname(__DIR__).'/ap-follow-fallback-worker.php';
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
$db->exec("CREATE TABLE following(owner_actor_id text NOT NULL, actor_id text NOT NULL, host text,
    follow_state text NOT NULL, state_at text, followed_at text NOT NULL, PRIMARY KEY(owner_actor_id,actor_id));
    CREATE INDEX host_state ON following(host,follow_state);
    CREATE INDEX pending_at ON following(follow_state,state_at)");
function follow_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
$checks = 0;
putenv('VAAK_RUST_FOLLOW_FALLBACK=1');
putenv('VAAK_RUST_FOLLOW_ROWS=1');
follow_check(ap_follow_fallback_native_rows($db, [], '', 50) === [], 'empty native pass');
$db->exec("INSERT INTO following VALUES
    ('a','https://one.test/u','one.test','pending','2001','2000'),
    ('b','https://one.test/u','one.test','accepted',NULL,'2000'),
    ('a','https://one.test/u/','one.test','pending','2001','2000'),
    ('a','https://two.test/u','two.test','accepted',NULL,'2000'),
    ('a','https://other.test/u','other.test','pending','2002','2000'),
    ('a','https://other.test/new','other.test','pending','2999','2000')");
$rows=ap_follow_fallback_native_rows($db,['two.test','one.test'],'2002',50);
follow_check(array_column($rows,'host')===['two.test','one.test','one.test','other.test'], 'host order and pending cutoff');
follow_check(array_column($rows,'owner_actor_id')===['a','b','a','a'], 'same actor across owners and slash variants');
$db->exec("INSERT INTO following SELECT 'owner','https://h'||h||'.test/'||i,'h'||h||'.test','accepted',NULL,'2000'
    FROM generate_series(1,65) h CROSS JOIN generate_series(1,51) i");
function follow_canonical(array $rows): array {
    foreach ($rows as &$row) ksort($row);
    return $rows;
}
$hosts=array_map(fn($n)=>"h$n.test",range(1,65));
$rows=ap_follow_fallback_native_rows($db,array_slice($hosts,0,64),'2002',50);
follow_check(count($rows)===3202 && !in_array('h65.test',array_column($rows,'host'),true), 'independent caps');
follow_check(follow_canonical(ap_follow_fallback_load_rows($db,$hosts,'2002'))===follow_canonical($rows), 'adapter');
$db->exec("CREATE TABLE ap_inbox_host_seen(host text PRIMARY KEY,last_seen_at text NOT NULL);
    CREATE TABLE ap_follow_fallback_state(actor_id text PRIMARY KEY,next_attempt_at text,etag text);
    INSERT INTO ap_inbox_host_seen SELECT 'h'||n||'.test','2026-12-01T00:00:00Z' FROM generate_series(1,65) n;
    INSERT INTO ap_inbox_host_seen VALUES ('other.test','2026-12-02T01:00:00+01:00');
    INSERT INTO ap_follow_fallback_state SELECT actor_id,'2026-12-03T00:00:00Z','private'
        FROM following WHERE owner_actor_id='owner';
    INSERT INTO ap_follow_fallback_state VALUES ('https://other.test/u',NULL,'private'),
        ('https://one.test/u','bad timestamp','private');
    UPDATE following SET host='HTTPS://OTHER.TEST:443/path' WHERE actor_id='https://other.test/u'");
$batch = [];
$loaded = ap_follow_fallback_load_rows($db,$hosts,'2002',50,$batch);
follow_check(isset($batch['groups']), 'native timing read');
[$hostKeys,$actorKeys] = $batch['groups'];
follow_check(count($batch['actors'])===3200 && count($batch['hosts'])===65, 'full window and pending host, null and invalid timestamps');
follow_check($batch['hosts']['other.test']===strtotime('2026-12-02T00:00:00Z'), 'pending URL normalization and timezone');
foreach (['hosts'=>$hostKeys,'actors'=>$actorKeys] as $kind=>$keys) {
    $expected=ap_follow_fallback_times($db,array_keys($keys),$kind==='hosts');
    $actual=$batch[$kind];
    ksort($expected);
    ksort($actual);
    follow_check($actual===$expected, $kind.' PHP parity');
}
follow_check(!isset($batch['actors']['https://h65.test/1']), 'out-of-window state excluded');
$db->beginTransaction();
ap_follow_fallback_load_rows($db,$hosts,'2002',50,$batch);
follow_check($batch===[], 'transaction keeps timing reads on adapter and clears previous batch');
$db->rollBack();
$db->exec("UPDATE following SET host='other.test' WHERE actor_id='https://other.test/u'");
putenv('VAAK_RUST_FOLLOW_ROWS=0');
follow_check(follow_canonical(ap_follow_fallback_load_rows($db,$hosts,'2002'))===follow_canonical($rows), 'PHP parity');
putenv('VAAK_RUST_FOLLOW_ROWS=1');
$worker = getenv('VAAK_WORKER_BIN');
putenv('VAAK_WORKER_BIN=/missing/worker');
follow_check(follow_canonical(ap_follow_fallback_load_rows($db,$hosts,'2002'))===follow_canonical($rows), 'missing worker');
putenv('VAAK_WORKER_BIN=' . $worker);
$db->exec('CREATE TEMP TABLE ap_inbox_host_seen(host text PRIMARY KEY,last_seen_at text NOT NULL)');
ap_follow_fallback_load_rows($db,$hosts,'2002',50,$batch);
follow_check($batch===[], 'temporary state stays on own connection');
echo "Follow rows passed ($checks checks)\n";
