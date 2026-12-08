<?php
declare(strict_types=1);
/**
 * Once a request releases the session lock early, reading the signed-in user,
 * the CSRF token or the account list must not take the lock again (that
 * queued the browser's other requests, e.g. a Settings click, behind slow
 * work). A write path (ap_auth_start_session) still reopens it.
 * No database: the user lookup and bootstrap are stubbed.
 */
require __DIR__ . '/migration-reference-functions.php';
const AP_AUTH_SESSION_NAME = 'vaak_sess';
const AP_AUTH_CSRF_KEY = '_vaak_csrf';
const AP_AUTH_SESSION_TTL = 7776000;
const AP_AUTH_COOKIE_REFRESH_EVERY = 86400;
reference_load(dirname(__DIR__) . '/ap-auth.php', [
    'ap_auth_session_write_close', 'ap_auth_start_session',
    'ap_auth_csrf_token', 'ap_auth_csrf_ok', 'ap_auth_current_user',
]);
function ap_auth_bootstrap(): void {}
function ap_auth_touch_session_cookie(): void {}
function ap_auth_cookie_params(): array { return ['lifetime' => 0, 'path' => '/', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']; }
function ap_auth_user_by_id(int $id): ?array { return ['id' => $id]; }
$dir = sys_get_temp_dir() . '/vaak-sess-smoke-' . getmypid();
@mkdir($dir, 0700, true);
function ap_auth_session_save_path(): string { return $GLOBALS['dir']; }
$fail = [];
session_id('smoke' . getmypid());
ap_auth_start_session();
$_SESSION['vaak_user_id'] = 7;
$token = ap_auth_csrf_token();
$file = $dir . '/sess_' . session_id();
$locked = static function () use ($file): bool {
    $fh = fopen($file, 'c');
    $free = flock($fh, LOCK_EX | LOCK_NB);
    if ($free) flock($fh, LOCK_UN);
    fclose($fh);
    return !$free;
};
if (!$locked()) $fail[] = 'open session should hold the lock';
ap_auth_session_write_close();
if ($locked()) $fail[] = 'released session still locked';
if ((int) ((ap_auth_current_user() ?? [])['id'] ?? 0) !== 7) $fail[] = 'current user unreadable after release';
if (!ap_auth_csrf_ok($token)) $fail[] = 'csrf check failed after release';
if (ap_auth_csrf_token() !== $token) $fail[] = 'csrf token changed after release';
if (session_status() === PHP_SESSION_ACTIVE || $locked()) $fail[] = 'a read reopened the session';
ap_auth_start_session();
if (session_status() !== PHP_SESSION_ACTIVE) $fail[] = 'write path did not reopen the session';
session_write_close();
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);
if ($fail) { fwrite(STDERR, "FAIL: " . implode('; ', $fail) . "\n"); exit(1); }
echo "session early release smoke ok\n";
