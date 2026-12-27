<?php
declare(strict_types=1);
/**
 * ap_maintain_prune_sessions: old visitor sessions and expired ones go;
 * signed-in, account-switch and pending two-factor sessions stay until the
 * TTL; fresh files and files held by a request stay. Temp dir only.
 */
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
    'guest_boundary' => ['', 2 * $day, true],
    'guest_aged' => ['_vaak_last_seen|i:123;_vaak_cookie_touched|i:1;_vaak_csrf|s:2:"ab";', 2 * $day + 1, false],
    'ttl_boundary' => ['vaak_user_id|i:3;', $ttl, true],
    'ttl_aged' => ['vaak_account_ids|a:0:{}', $ttl + 1, false],
    'oauth_2fa' => ['vaak_oauth_2fa|a:0:{}', 7 * $day, true],
    'authorize' => ['vaak_authorize_uri|s:1:"x";', 3 * $day, true],
    'new_field' => ['future_pending_login|b:1;', 5 * $day, true],
    'alternate' => ['a:1:{s:12:"vaak_user_id";i:3;}', 5 * $day, true],
    'malformed' => ['_vaak_csrf|s:4:"ab";', 5 * $day, true],
    'large' => [str_repeat('_vaak_last_seen|i:1;', 3500), 5 * $day, true],
    'late_login' => [str_repeat('_vaak_last_seen|i:1;', 3500) . 'vaak_user_id|i:3;', 5 * $day, true],
    'empty'         => ['', 5 * $day, false],
];
// The Rust unit test consumes exactly these synthetic cases in its own directory.
if (($argv[1] ?? '') === '--cases') {
    echo json_encode($files, JSON_THROW_ON_ERROR);
    exit;
}
define('AP_MAINTAIN_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-maintain.php';
$dir = sys_get_temp_dir() . '/vaak-session-prune-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) throw new RuntimeException('Need a fresh session fixture');
foreach ($files as $name => [$body, $age]) {
    file_put_contents("$dir/sess_$name", $body);
    touch("$dir/sess_$name", $now - $age);
}
file_put_contents("$dir/not_a_session", 'x');
touch("$dir/not_a_session", $now - 100 * $day);
symlink("$dir/not_a_session", "$dir/sess_link");
link("$dir/not_a_session", "$dir/sess_alias");

$fail = static function (string $m) use ($dir): never {
    fwrite(STDERR, "session-prune-smoke: FAIL: $m\n");
    exit(1);
};

$dry = ap_maintain_prune_sessions($dir, $now, $ttl, 2 * $day, true);
if ($dry['deleted'] !== 6 || $dry['errors'] || count(glob("$dir/sess_*")) !== count($files) + 2) {
    $fail('dry run: ' . json_encode($dry));
}

// A request holding the lock keeps its file.
$held = fopen("$dir/sess_guest_old", 'r');
flock($held, LOCK_EX);
$run = ap_maintain_prune_sessions($dir, $now, $ttl, 2 * $day, false);
flock($held, LOCK_UN);
fclose($held);
if ($run['deleted'] !== 5 || $run['busy'] !== 1) {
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
if (!is_file("$dir/not_a_session") || !is_link("$dir/sess_link") || !is_file("$dir/sess_alias")) {
    $fail('non-session file deleted');
}
array_map('unlink', glob("$dir/*"));
rmdir($dir);
echo "session-prune-smoke: PASS\n";
