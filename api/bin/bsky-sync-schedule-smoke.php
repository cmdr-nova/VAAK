<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_sync_fixture(;user=postgres)?$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable migrated fixture and real worker required');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db = $open();
require __DIR__.'/migration-reference-functions.php';
$api = dirname(__DIR__);
reference_load($api.'/ap-bsky.php',['ap_bsky_actor_refresh_migrate','ap_bsky_background_sync_enqueue','ap_bsky_follow_sync_enqueue','ap_bsky_session_row']);
require $api.'/ap-rust-worker-bridge.php';
require $api.'/ap-bsky-actor-effects.php';
function ap_db(): PDO { return $GLOBALS['db']; }
// Provision the optional tables from their original DDL on this fixture only.
if (!ap_bsky_actor_refresh_migrate($db)) throw new RuntimeException('missing actor fixture');
function ap_bsky_reconcile_own_reposts(int $owner): array {
    $GLOBALS['calls'][] = $owner;
    return ['ok'=>true];
}
$checks=0;
$check=static function(bool $ok,string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
$check(!$db->query('SELECT 1 FROM bsky_sessions LIMIT 1')->fetchColumn()
    && !$db->query('SELECT 1 FROM bsky_actor_refresh_queue LIMIT 1')->fetchColumn(),'empty database required');
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at,disabled_at)
    SELECT i,'sync'||i,'','sync'||i,'https://example.invalid/users/sync'||i,'','',CASE WHEN i=152 THEN 'disabled' END
    FROM generate_series(101,153) i;
    INSERT INTO bsky_sessions(owner_user_id,handle,did,access_jwt_enc,refresh_jwt_enc,connected_at,updated_at)
    SELECT i,'sync.invalid',CASE WHEN i=153 THEN '' ELSE 'did:plc:sync'||i END,'fixture','fixture','',''
    FROM generate_series(101,154) i");
$now=gmdate('c');
$old=gmdate('c',time()-1200);
$seed=static function() use($db,$now,$old): void {
    $db->exec("DELETE FROM bsky_actor_refresh_queue WHERE owner_user_id BETWEEN 101 AND 154;
        INSERT INTO bsky_actor_refresh_queue (owner_user_id,actor_ref,status,queued_at,next_attempt_at,attempts,locked_at,last_error)
        VALUES (101,'__vaak_sync__:reposts','pending','$old','$old',0,NULL,NULL),
        (102,'__vaak_sync__:lists','processing','$old','$old',3,'$now','preserve'),
        (102,'__vaak_sync__:follows','pending','$old','2999',4,NULL,'delay'),
        (103,'__vaak_sync__:lists','failed','$now','$now',8,'expired','previous failure'),
        (103,'__vaak_sync__:reposts','succeeded','$old','$old',0,NULL,NULL),
        (104,'__vaak_sync__:reposts','succeeded','$now','$now',0,NULL,NULL),
        (104,'__vaak_sync__:lists','succeeded','$now','$now',0,NULL,NULL),
        (104,'__vaak_sync__:follows','succeeded','$now','$now',0,NULL,NULL),
        (105,'__vaak_sync__:bookmarks','failed','$old','$old',8,NULL,'manual')");
};
$snapshot=static fn () => $db->query("SELECT owner_user_id,actor_ref,status,attempts,locked_at,last_error,
    next_attempt_at='2999' AS delayed FROM bsky_actor_refresh_queue ORDER BY owner_user_id,actor_ref")->fetchAll();
foreach ([0,1] as $native) {
    putenv("VAAK_RUST_ACTOR_REFRESH=$native");
    $seed();
    $calls=[];
    $stats=ap_bsky_actor_refresh_worker_run(1);
    $check((int)!empty($stats['rust'])===$native && $calls===[101],'engine and claim limit');
    $rows=$snapshot();
    $check(count($rows)===154 && end($rows)['owner_user_id']===151,'51 eligible owners, no orphan or disabled');
    $check((int)$db->query("SELECT count(*) FROM bsky_actor_refresh_queue WHERE status='pending' AND attempts=0 AND last_error IS NULL")->fetchColumn()===147,'due jobs reset');
    if (!$native) $expected=$rows;
    else {
        $check($rows===$expected,'PHP and Rust queue parity');
        $check(($stats['scheduled'] ?? null)===147,'scheduled count');
    }
}
// Reserve one known local effect ahead of new work on every drain.
$reserve=static fn () => $db->exec("UPDATE bsky_actor_refresh_queue SET status='pending',queued_at='$old',next_attempt_at='$old'
    WHERE owner_user_id=101 AND actor_ref='__vaak_sync__:reposts'");
$reserve();
$stats=ap_bsky_actor_refresh_worker_run(1);
$check($stats['scheduled']===0,'repeat coalesces pending and fresh work');
$db->exec("UPDATE bsky_actor_refresh_queue SET queued_at='$old' WHERE owner_user_id=104 AND actor_ref='__vaak_sync__:lists'");
$writer=$open();
$writer->beginTransaction();
$writer->exec("UPDATE bsky_actor_refresh_queue SET status='processing', locked_at='$now'
    WHERE owner_user_id=104 AND actor_ref='__vaak_sync__:lists'");
$reserve();
$stats=ap_bsky_actor_refresh_worker_run(1);
$writer->commit();
$check($stats['scheduled']===0 && $stats['succeeded']===1,'skip row locked by manual refresh');
$reserve();
$check(ap_bsky_actor_refresh_worker_run(1)['scheduled']===0,'live lease survives next tick');
$db->exec("UPDATE bsky_actor_refresh_queue SET status='failed' WHERE owner_user_id=151;
    CREATE FUNCTION stop_schedule() RETURNS trigger LANGUAGE plpgsql AS \$\$
    BEGIN IF NEW.owner_user_id=151 THEN RAISE EXCEPTION 'fixture'; END IF; RETURN NEW; END \$\$;
    CREATE TRIGGER stop_schedule BEFORE UPDATE ON bsky_actor_refresh_queue FOR EACH ROW EXECUTE FUNCTION stop_schedule()");
$reserve();
$stats=ap_bsky_actor_refresh_worker_run(1);
$check(array_key_exists('scheduled',$stats) && $stats['scheduled']===null && $stats['succeeded']===1,'scheduler failure does not block drain');
$db->exec('DROP TRIGGER stop_schedule ON bsky_actor_refresh_queue');
$reserve();
$check(ap_bsky_actor_refresh_worker_run(1)['scheduled']===3,'next tick recovers rolled-back page');
// Test the periodic entry point without enqueueing real follows. A change
// after selection must take effect before the second owner's callback.
reference_load($api.'/ap-action-queue-worker.php',['ap_bsky_follow_mirror_reconcile_all']);
function ap_bsky_follow_mirror_reconcile(int $owner): array {
    $GLOBALS['visited'][]=$owner;
    if ($owner===101) ap_db()->exec("UPDATE ap_users SET disabled_at='now' WHERE id=102");
    return ['follow'=>0,'unfollow'=>0];
}
foreach ([1,0] as $native) {
    putenv("VAAK_RUST_BSKY_OWNER_PAGE=$native");
    $visited=[];
    $db->exec('UPDATE ap_users SET disabled_at=NULL WHERE id=102');
    $mirror=ap_bsky_follow_mirror_reconcile_all();
    $check($mirror['owners']===50 && $visited===[101,...range(103,151)],'mirror skips mid-page disable and continues past page boundary');
}
echo "Bluesky sync scheduling PASS ($checks checks)\n";
