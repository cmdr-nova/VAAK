<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Run the real launcher, worker, fallback and observer query against a fresh
// migrated loopback copy. No live providers or production state directory.
$dsn = getenv('AP_DB_DSN') ?: '';
$worker = getenv('VAAK_WORKER_BIN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_jet_filter_fixture(;user=postgres)?$/D', $dsn)
    || !is_executable($worker)) throw new RuntimeException('Disposable migrated fixture and real worker required');
$api = dirname(__DIR__);
require_once $api.'/ap-bsky.php';
$db = new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$dir = sys_get_temp_dir().'/vaak-wanted-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
putenv('VAAK_JETSTREAM_STATE='.$dir);
putenv('VAAK_REDIS_ENABLED=0');
$file = $dir.'/wanted-dids.json';
register_shutdown_function(static function () use ($dir) {
    foreach (array_merge(glob("$dir/*"),glob("$dir/.wanted-*.tmp")) as $path) unlink($path);
    rmdir($dir);
});
$n = 0;
$check = static function (bool $ok, string $why) use (&$n) {
    if (!$ok) throw new LogicException($why);
    $n++;
};
$run = static function (string $mode, bool $success=true) use ($api,$dir,$worker,$check): string {
    putenv('VAAK_RUST_JETSTREAM_WANTED='.($mode==='pdo' ? '0' : '1'));
    putenv('VAAK_WORKER_BIN='.match($mode) {
        'missing'=>"$dir/missing", 'interrupted'=>"$dir/interrupted", default=>$worker,
    });
    $p = proc_open([PHP_BINARY,$api.'/ap-bsky-jetstream-wanted.php'], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $out=stream_get_contents($pipes[1]);
    $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status=proc_close($p);
    $check(($status===0)===$success, "$mode exit=$status $err");
    $check(!str_contains($out.$err,'did:') && !str_contains($out.$err,'private-token'), 'aggregate diagnostics only');
    return trim($out);
};
$check($run('rust')==='wanted-dids=0 engine=rust' && file_get_contents($file)==="[]\n",'empty snapshot');
$db->exec("INSERT INTO ap_users(id,username,password_hash,actor_key,actor_id,created_at,updated_at,disabled_at)
    SELECT i,'jet'||i,'','jet'||i,'https://fixture.invalid/users/jet'||i,'','',CASE WHEN i=103 THEN 'disabled' END
    FROM generate_series(101,105) i;
    INSERT INTO bsky_sessions(owner_user_id,handle,did,access_jwt_enc,refresh_jwt_enc,connected_at,updated_at)
    SELECT i,'fixture.invalid',CASE WHEN i=105 THEN 'did:bad' ELSE 'did:plc:jet'||i END,'private-token','private-token','',''
    FROM generate_series(101,106) i WHERE i<>104;
    INSERT INTO bsky_graph_sync(owner_user_id,kind,target_did,bsky_uri,updated_at) VALUES
    (101,'follow','did:plc:jet102',NULL,''),
    (101,'follow','did:web:shared.test','at://did:plc:jet101/app.bsky.graph.follow/r1',''),
    (102,'follow','did:web:shared.test','',''),
    (102,'follow','did:plc:stale','at://did:plc:jet1020/app.bsky.graph.follow/r2',''),
    (102,'follower','did:plc:follower',NULL,''),
    (102,'block','did:plc:block',NULL,''),
    (102,'follow','did:plc:slash/bad',NULL,''),
    (102,'follow','did:plc:'||repeat('x',2048),NULL,''),
    (103,'follow','did:plc:disabled',NULL,''),
    (104,'follow','did:plc:unlinked',NULL,''),
    (105,'follow','did:plc:malformed',NULL,''),
    (106,'follow','did:plc:orphan',NULL,'');
    INSERT INTO bsky_graph_sync(owner_user_id,kind,target_did,updated_at)
    SELECT 101,'follow','did:plc:item'||i,'' FROM generate_series(1,1050) i");
$expected=['did:plc:jet101','did:plc:jet102','did:web:shared.test'];
for ($i=1;$i<=1050;$i++) $expected[]='did:plc:item'.$i;
sort($expected,SORT_STRING);
$golden=json_encode($expected,JSON_THROW_ON_ERROR)."\n";
foreach (['pdo','rust','missing'] as $mode) {
    $engine=$mode==='rust' ? 'rust' : 'pdo';
    $check($run($mode)==="wanted-dids=1053 engine=$engine",'selected engine');
    clearstatcache(true,$file);
    $check(file_get_contents($file)===$golden && (fileperms($file)&0777)===0600,'sorted filter and permissions');
}
$owners=ap_bsky_jetstream_observer_ids('did:web:shared.test',$db);
sort($owners);
$check($owners===[101,102],'two observers');
$check(!ap_bsky_jetstream_observer_ids('did:plc:stale',$db),'wrong repo');
$db->exec("UPDATE ap_users SET disabled_at='now' WHERE id=101");
$check(ap_bsky_jetstream_observer_ids('did:web:shared.test',$db)===[102],'live owner recheck');
$check(!ap_bsky_jetstream_own_session_owners('did:plc:jet101',$db),'disabled owner');
$lock=fopen($dir.'/wanted.lock','c');
flock($lock,LOCK_EX);
$check($run('rust')==='wanted-dids busy' && file_get_contents($file)===$golden,'overlap');
fclose($lock);
file_put_contents("$dir/interrupted", '#!'.PHP_BINARY."\n".'<?php
echo json_encode(["ready"=>1]).PHP_EOL;
fgets(STDIN);
file_put_contents(getenv("VAAK_JETSTREAM_STATE")."/.wanted-".end($argv).".tmp","[");
exit(1);');
chmod("$dir/interrupted",0700);
$run('interrupted',false);
$check(file_get_contents($file)===$golden && !glob("$dir/.wanted-*.tmp"),'no replay or partial file');
$check($run('rust')==='wanted-dids=2 engine=rust' && json_decode(file_get_contents($file),true)
    ===['did:plc:jet102','did:web:shared.test'],'shared target remains');
$db->exec('DELETE FROM bsky_sessions WHERE owner_user_id=102');
$check($run('rust')==='wanted-dids=0 engine=rust' && file_get_contents($file)==="[]\n",'last owner disconnected');
echo "Jetstream filter PASS ($n checks)\n";
