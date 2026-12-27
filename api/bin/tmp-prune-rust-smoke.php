<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-tmp-retention.php';
// Run only inside a newly allocated private parent. Never sweep a host cache.
$parent = sys_get_temp_dir();
$dir = $parent . '/vaak-bsky-tl-cache';
if (!str_starts_with(basename($parent), 'vaak-tmp-fixture.') || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')
    || !mkdir($dir, 0700)) throw new RuntimeException('Fresh temporary root and real worker required');
function check_tmp(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$now = time() - 10;
$cutoff = $now - 48 * 3600;
$path = static fn (int $id) => "$dir/bsky_{$id}_0123456789abcdefabcd_head_m0.json";
$cursor = "$dir/bsky_9_0123456789abcdefabcd_c_0123456789abcdef_m1.json";
$run = static fn (bool $dry=false) => ap_tmp_cache_prune($now, $dry, [$dir]);
foreach (['rust'=>1, 'php'=>0] as $engine => $enabled) {
    putenv("VAAK_RUST_TMP_PRUNE=$enabled");
    foreach ([$path(1), $path(2), $path(3), $cursor, "$dir/unrelated.json", "$dir/sess_example"] as $file) {
        touch($file, $cutoff);
    }
    touch($path(2), $cutoff + 1);
    $lock = fopen($path(3), 'rb');
    check_tmp(flock($lock, LOCK_EX | LOCK_NB), 'test lock');
    if ($enabled) {
        symlink("$dir/unrelated.json", $path(4));
        link("$dir/unrelated.json", $path(5));
        mkdir($path(6));
        touch($path(6) . '/nested', $cutoff);
        touch($path(6), $cutoff);
    }
    check_tmp($run(true) === [$engine,2,0] && is_file($path(1)) && is_file($cursor), 'read-only dry run');
    check_tmp($run() === [$engine,2,0], 'head and cursor at exact boundary');
    clearstatcache();
    check_tmp(!file_exists($path(1)) && !file_exists($cursor) && is_file($path(2)) && is_file($path(3))
        && is_link($path(4)) && is_file($path(5)) && is_file($path(6).'/nested')
        && is_file("$dir/unrelated.json") && is_file("$dir/sess_example"), 'preserve unrelated, fresh, busy and linked files');
    fclose($lock);
    check_tmp($run() === [$engine,1,0] && $run() === [$engine,0,0], 'unlocked next pass');
    touch($path(7), $cutoff);
    chmod($dir, 0777);
    check_tmp($run() === [$engine,0,1] && is_file($path(7)), 'unsafe permissions');
    chmod($dir, 0700);
    rename($dir, "$parent/real");
    symlink("$parent/real", $dir);
    check_tmp($run() === [$engine,0,1] && is_file($path(7)), 'symlink root');
    unlink($dir);
    rename("$parent/real", $dir);
    check_tmp($run() === [$engine,1,0], 'restored safe directory');
    for ($id=100; $id<=5100; $id++) touch($path($id), $cutoff);
    check_tmp($run() === [$engine,5000,0] && $run() === [$engine,1,0], 'bounded backlog');
}
$patterns = ap_tmp_cache_targets();
foreach (['/tmp/ap-inbox-keys'=>[str_repeat('b',64).'.owner',str_repeat('b',64).'.neg',str_repeat('b',64).'.pem'],
          '/tmp/ap-inbox-rate'=>['192.0.2.1.json','relay_2001:db8::1.json','fetch_'.str_repeat('b',64).'.json','profile_refresh_1.json']] as $kind=>$names) {
    foreach ($names as $name) touch("$dir/$name", $cutoff);
    touch("$dir/dead.beef.json", $cutoff);
    check_tmp(ap_tmp_cache_rollback($dir, $patterns[$kind], $cutoff, false) === [count($names),0], 'inbox rollback');
}
// Remove only this fixture's known leftovers, never recurse through links.
unlink($path(6).'/nested');
rmdir($path(6));
foreach ([$path(2),$path(4),$path(5),"$dir/unrelated.json","$dir/sess_example","$dir/dead.beef.json"] as $file) unlink($file);
check_tmp(rmdir($dir), 'fixture empty');
echo "Temporary cache retention PASS\n";
