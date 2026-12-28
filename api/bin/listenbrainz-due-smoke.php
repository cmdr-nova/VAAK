<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__).'/ap-listenbrainz.php';
require_once dirname(__DIR__).'/ap-listenbrainz-poll.php';
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_listen_fixture(;user=postgres)?$/D', $dsn)) {
    throw new LogicException('Use a fresh local migrated vaak_listen_fixture');
}
$db = new PDO($dsn, 'postgres', null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) throw new LogicException($why);
    $n++;
};
$bin = getenv('VAAK_WORKER_BIN');
$check(is_executable($bin), 'compiled worker required');
$check(!$db->query('SELECT count(*) FROM ap_listenbrainz_links')->fetchColumn(), 'empty fixture required');
$save = static function ($row,$result) use ($db) {
    ap_listenbrainz_store_poll($db, (int)$row['owner_user_id'], $row['lb_username'], $result['update'], $row['revision']);
};
$never = static function () { throw new LogicException('unexpected request'); };
$pause = static fn () => null;
$check(ap_listenbrainz_run_due($db, 20, 100, $never, $never, $pause)==='rust', 'empty plan');
foreach (['rust','pdo'] as $engine) {
    putenv('VAAK_RUST_LISTENBRAINZ='.($engine==='rust'?'1':'0'));
    $db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at,disabled_at)
        SELECT i,'lb'||i,'','lb'||i,'https://fixture.invalid/users/lb'||i,'','',CASE WHEN i=7 THEN 'disabled' END
        FROM generate_series(1,8) i;
        INSERT INTO ap_listenbrainz_links(owner_user_id,lb_username,created_at,updated_at,next_fetch_at)
        SELECT i,'user'||i,'','',CASE WHEN i=8 THEN 101 WHEN i=2 THEN 99 ELSE 100 END
        FROM generate_series(1,9) i");
    $paths = [];
    $get = static function ($path) use ($db,&$paths) {
        $paths[] = $path;
        if ($path === '/1/user/user2/playing-now') {
            $db->exec("UPDATE ap_users SET disabled_at='disabled' WHERE id=1;
                UPDATE ap_listenbrainz_links SET lb_username='renamed' WHERE owner_user_id=3;
                DELETE FROM ap_listenbrainz_links WHERE owner_user_id IN (2,4);
                INSERT INTO ap_listenbrainz_links(owner_user_id,lb_username,created_at,updated_at)
                VALUES(2,'user2','','')");
        }
        return ['status'=>200,'reset_in'=>0,'error'=>'','json'=>['payload'=>['listens'=>[
            ['track_metadata'=>['track_name'=>'Track']]]]]];
    };
    $check(ap_listenbrainz_run_due($db,5,100,$get,$save,$pause)===$engine,'engine');
    $check($paths===['/1/user/user2/playing-now','/1/user/user5/playing-now'],'order, limit and stale owners');
    $check($db->query("SELECT owner_user_id FROM ap_listenbrainz_links WHERE playing_track='Track'")->fetchAll(PDO::FETCH_COLUMN)===[5], 'same-name relink drops result');
    $calls = 0;
    $idle = static function () use (&$calls) {
        $calls++;
        return ['status'=>200,'reset_in'=>0,'error'=>'','json'=>['payload'=>['listens'=>[]]]];
    };
    $wait = static function () use ($db,&$calls) {
        if ($calls===1) $db->exec("UPDATE ap_users SET disabled_at='disabled' WHERE id=2");
    };
    ap_listenbrainz_run_due($db,1,100,$idle,$never,$wait);
    $check($calls===1,'disable during pause skips recent listens');
    $check(!$db->query('SELECT failures FROM ap_listenbrainz_links WHERE owner_user_id=2')->fetchColumn(),'disabled write dropped');
    $limited = static function () use (&$calls) {
        $calls++;
        return ['status'=>429,'reset_in'=>30,'error'=>'','json'=>null];
    };
    ap_listenbrainz_run_due($db,100,100,$limited,$save,$pause);
    $check($calls===2,'429 stops batch');
    $db->exec("UPDATE ap_listenbrainz_links SET next_fetch_at=101 WHERE owner_user_id IN (3,6)");
    $check(ap_listenbrainz_run_due($db,100,100,$never,$never,$pause)===$engine,'ignore future, disabled and orphan links');
    $db->exec('DELETE FROM ap_listenbrainz_links WHERE owner_user_id BETWEEN 1 AND 9;
               DELETE FROM ap_users WHERE id BETWEEN 1 AND 8');
}
putenv('VAAK_RUST_LISTENBRAINZ=1');
putenv('VAAK_WORKER_BIN=/missing/worker');
$check(ap_listenbrainz_run_due($db,1,100,$never,$never,$pause)==='pdo','missing binary');
echo "ListenBrainz due PASS ($n checks)\n";
