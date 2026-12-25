<?php
declare(strict_types=1);

// Count actual preference SQL in the production cache helpers. A cache hit
// exits, so run each path in its own process and report at shutdown.
if ($argc === 1) {
    foreach (['redis'=>1, 'file'=>1, 'miss'=>1, 'refresh'=>1, 'scroll'=>0,
              'wait'=>1, 'mismatch'=>1, 'public'=>0, 'warmer'=>1, 'switch'=>3] as $case=>$expected) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$case.' 2>&1', $output, $code);
        $actual = implode("\n", $output);
        $body = in_array($case, ['redis','file'], true) ? '[{"id":"42"}]' : '';
        if ($code || $actual !== $body."reads=$expected") {
            throw new RuntimeException("$case expected $body reads=$expected, got $actual");
        }
        echo "$case reads=$expected\n";
    }
    exit;
}
require __DIR__.'/migration-reference-functions.php';
$functions = ['ap_masto_home_algorithm_enabled','ap_masto_timeline_cache_try','ap_masto_timeline_cache_store',
    'ap_masto_timeline_cache_key','ap_masto_home_head_cached_since','ap_masto_timeline_body_drop_deleted_bsky'];
$source = dirname(__DIR__).'/ap-mastodon.php';
$functions[] = 'ap_masto_home_cache_options';
reference_load($source, $functions);
class PreferenceDb extends PDO {
    public int $reads = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (str_contains($query, 'algorithm_enabled')) $this->reads++;
        return parent::prepare($query, $options);
    }
}
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_masto_owner_user_id(): int { return $GLOBALS['owner']; }
function ap_masto_timeline_cache_dir(): string { return $GLOBALS['dir']; }
function ap_masto_timeline_base_url(string $path): string { return 'https://test.invalid'.$path; }
function ap_masto_home_stale_secs(): int { return 600; }
function ap_redis_json_set(string $key, array $value, int $ttl): void { $GLOBALS['redis'][$key]=$value; }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['redis'][$key] ?? null; }
function verify_preference(bool $ok): void { if (!$ok) throw new RuntimeException('preference mismatch'); }

$db = new PreferenceDb('sqlite::memory:');
$db->exec("CREATE TABLE ap_users(id INTEGER, actor_key TEXT);
    CREATE TABLE actor_profile(actor_key TEXT, algorithm_enabled INTEGER);
    INSERT INTO ap_users VALUES (1,'one'),(2,'two');
    INSERT INTO actor_profile VALUES ('one',0)");
$owner = 1;
$dir = sys_get_temp_dir().'/vaak-pref-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
register_shutdown_function(static function () use ($db,$dir): void {
    foreach (glob($dir.'/tl_*') as $file) unlink($file);
    rmdir($dir);
    echo "reads=$db->reads";
});
$case = $argv[1];
$path = '/api/v1/timelines/'.($case === 'public' ? 'public' : 'home');
$max = $case === 'scroll' ? '13' : null;
$since = $case === 'refresh' ? '37' : null;
$options = static fn() => ap_masto_home_cache_options($max);
if ($case === 'switch') {
    verify_preference($options()['algorithm_enabled'] === false);
    $owner = 2;
    verify_preference($options()['algorithm_enabled'] === true);
    $owner = 1;
    $db->exec("UPDATE actor_profile SET algorithm_enabled=1");
    verify_preference($options()['algorithm_enabled'] === true);
    exit;
}
$page = [['id'=>'42']];
if ($case === 'warmer') {
    ap_masto_timeline_cache_store($page,$path,40,null,null);
    verify_preference($redis[ap_masto_timeline_cache_key($path,40,null)]['algorithm_enabled'] === false);
    exit;
}
if (in_array($case,['redis','file','mismatch'],true)) {
    ap_masto_timeline_cache_store($page,$path,40,null,null,['mode'=>'chrono-v3']);
    if ($case === 'file') $redis = [];
    if ($case === 'mismatch') {
        $redis[array_key_first($redis)]['algorithm_enabled'] = true;
        file_put_contents(glob($dir.'/*.algorithm')[0], 'on');
    }
    $db->reads = 0;
}
$extra = $case === 'public' ? ['local'=>true] : $options();
verify_preference(!ap_masto_timeline_cache_try($path,40,$max,$since,$extra));
if ($case === 'mismatch') {
    verify_preference(ap_masto_home_head_cached_since(40,$extra,0) === null);
    exit;
}
if ($case === 'wait') {
    for ($i=0; $i<5; $i++) verify_preference(ap_masto_home_head_cached_since(40,$extra,0) === null);
}
ap_masto_timeline_cache_store($page,$path,40,$max,$since,$extra);
if ($case === 'wait') verify_preference(ap_masto_home_head_cached_since(40,$extra,0) === $page);
