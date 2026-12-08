<?php
/**
 * Settings > Profile asks the worker for its native sections in parallel.
 * Starts a fake worker (python3) that takes 400 ms per section, prefetches three
 * sections, and checks they finish in about one wait (not three), that each
 * body is painted from the prefetch with no second request, and that a reply
 * bound to the wrong owner is still refused.
 *
 * Usage: php api/bin/settings-native-prefetch-smoke.php
 */
declare(strict_types=1);

$fail = static function (string $why): never { fwrite(STDERR, "FAIL: {$why}\n"); exit(1); };

$dir = sys_get_temp_dir() . '/vaak-prefetch-' . getmypid();
@mkdir($dir);
$log = $dir . '/hits.log';
file_put_contents($log, '');
$router = $dir . '/worker.py';
// A threaded fake worker: PHP's built-in server serves one request at a time.
file_put_contents($router, <<<'PY'
import json, os, sys, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_POST(self):
        req = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        with open(os.environ['PREFETCH_LOG'], 'a') as f: f.write(req['view'] + '\n')
        time.sleep(0.4)
        binding = {k: req[k] for k in ('owner_id', 'view', 'mode', 'offset', 'approvals_enabled', 'viewer_admin')}
        if req['view'] == 'settings_featured': binding['owner_id'] = 999
        body = json.dumps({'protocol_version': 1, 'ok': True, 'request_binding': binding, 'source_count': 0, 'rows': [], 'html': '<p>' + req['view'] + '</p>'}).encode()
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(body))); self.end_headers(); self.wfile.write(body)
ThreadingHTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
PY);

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$cmd = sprintf('PREFETCH_LOG=%s exec python3 -I %s %d', escapeshellarg($log), escapeshellarg($router), $port);
$server = proc_open($cmd, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(static function () use ($server, $dir): void { proc_terminate($server); array_map('unlink', glob($dir . '/*') ?: []); @rmdir($dir); });
for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $port); if ($c) { fclose($c); break; } usleep(100000); }

putenv('VAAK_ADMIN_READ_NATIVE=1');
putenv('VAAK_ADMIN_READ_SECRET=' . str_repeat('s', 40));
putenv('VAAK_SETTINGS_ACCOUNTS_NATIVE=1');
putenv('VAAK_ADMIN_READ_URL=http://127.0.0.1:' . $port . '/internal/admin/read');
function ap_auth_current_user(): array { return ['id' => 7]; }
function admin_owner_user_id(): int { return 7; }
function ap_auth_is_admin(array $u): bool { return false; }
function ap_auth_csrf_token(): string { return 'csrf'; }
function ap_registration_approvals_enabled(): bool { return false; }
require __DIR__ . '/../ap-admin-native.php';

$t = microtime(true);
ap_settings_native_prefetch(['settings_follow_requests', 'settings_mutes', 'settings_featured', 'settings_mutes'], false);
$ms = (microtime(true) - $t) * 1000;
if ($ms > 1000) $fail(sprintf('three sections took %.0f ms; they ran one after another', $ms));

if (ap_settings_native_body('settings_follow_requests', false) !== '<p>settings_follow_requests</p>') $fail('follow requests body');
if (ap_settings_native_body('settings_mutes', false) !== '<p>settings_mutes</p>') $fail('mutes body');
if (ap_settings_native_body('settings_featured', false) !== null) $fail('reply bound to another owner was painted');
$hits = array_filter(explode("\n", (string) file_get_contents($log)));
sort($hits);
if ($hits !== ['settings_featured', 'settings_follow_requests', 'settings_mutes']) $fail('worker hits: ' . implode(',', $hits));
// Sections that were not prefetched still take the single-read path.
if (ap_settings_native_body('settings_lists', false) !== null) $fail('lists flag is off, must stay in PHP');
echo sprintf("ok (3 sections in %.0f ms)\n", $ms);
