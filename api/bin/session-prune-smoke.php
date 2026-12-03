<?php
declare(strict_types=1);
/**
 * ap_maintain_prune_sessions: old visitor sessions and expired ones go;
 * signed-in, account-switch and pending two-factor sessions stay until the
 * TTL; fresh files and files held by a request stay. Temp dir only.
 */
define('AP_MAINTAIN_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-maintain.php';

$dir = sys_get_temp_dir() . '/vaak-session-prune-' . getmypid();
@mkdir($dir, 0700, true);
$now = 1_800_000_000;
$day = 86400;
$ttl = 90 * $day;
$files = [
    'guest_old'     => ['_vaak_csrf|s:8:"abcdefgh";', 5 * $day, false],
    'guest_new'     => ['_vaak_csrf|s:8:"abcdefgh";', 3600, true],
    'signed_in'     => ['_vaak_csrf|s:8:"abcdefgh";vaak_user_id|i:3;_vaak_last_seen|i:1;', 30 * $day, true],
    'first_key'     => ['vaak_user_id|i:3;', 30 * $day, true],
    'after_array'   => ['x|a:1:{i:0;i:1;}vaak_account_ids|a:1:{i:0;i:3;}', 30 * $day, true],
    'two_factor'    => ['vaak_2fa_pending_user_id|i:3;', 10 * $day, true],
    'expired_login' => ['vaak_user_id|i:3;', 91 * $day, false],
    'value_only'    => ['draft|s:20:"about vaak_user_id|x";', 5 * $day, false],
    'empty'         => ['', 5 * $day, false],
];
foreach ($files as $name => [$body, $age]) {
    file_put_contents("$dir/sess_$name", $body);
    touch("$dir/sess_$name", $now - $age);
}
file_put_contents("$dir/not_a_session", 'x');
touch("$dir/not_a_session", $now - 100 * $day);

$fail = static function (string $m) use ($dir): never {
    fwrite(STDERR, "session-prune-smoke: FAIL: $m\n");
    exit(1);
};

$dry = ap_maintain_prune_sessions($dir, $now, $ttl, 2 * $day, true);
if ($dry['deleted'] !== 4 || count(glob("$dir/sess_*")) !== count($files)) {
    $fail('dry run: ' . json_encode($dry));
}

// A request holding the lock keeps its file.
$held = fopen("$dir/sess_guest_old", 'r');
flock($held, LOCK_EX);
$run = ap_maintain_prune_sessions($dir, $now, $ttl, 2 * $day, false);
flock($held, LOCK_UN);
fclose($held);
if ($run['deleted'] !== 3 || $run['busy'] !== 1) {
    $fail('locked run: ' . json_encode($run));
}
$run = ap_maintain_prune_sessions($dir, $now, $ttl, 2 * $day, false);
if ($run['deleted'] !== 1) {
    $fail('second run: ' . json_encode($run));
}
foreach ($files as $name => [, , $keep]) {
    if (is_file("$dir/sess_$name") !== $keep) {
        $fail("$name " . ($keep ? 'was deleted' : 'was kept'));
    }
}
if (!is_file("$dir/not_a_session")) {
    $fail('non-session file deleted');
}
array_map('unlink', glob("$dir/*"));
rmdir($dir);
echo "session-prune-smoke: PASS\n";
