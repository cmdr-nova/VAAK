<?php
/**
 * Same-origin relay for 3D model files (glTF binary, .glb).
 *
 * <model-viewer> fetches the model with fetch(), so the file must come back
 * with CORS headers. Wafrn's media host, VAAK's own R2 bucket and most
 * fediverse media hosts send none, so vaak-25.js asks for
 * /vaak/?model_file=<https url> instead and this file answers it.
 *
 * Limits, so this is not an open relay:
 *  - VAAK's own media hosts (our R2 bucket, mkultra.monster) are served to
 *    anyone, so logged-out visitors of public post pages see local models.
 *  - Any other host needs a signed-in VAAK account.
 *  - Only real glTF 2.0 binaries (magic "glTF", version 2, length matches)
 *    are passed on, up to AP_MODEL_MAX_BYTES, as model/gltf-binary.
 *  - Every fetch goes through the outbound guard (public hosts only, each
 *    redirect re-checked), and requests are rate limited per account or IP.
 * Answers are kept on disk for a week so a model in a busy thread is fetched
 * once, not once per viewer.
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-r2.php';

const AP_MODEL_MAX_BYTES = AP_MEDIA_MODEL_MAX_BYTES;
const AP_MODEL_CACHE_TTL = 7 * 86400;
const AP_MODEL_CACHE_MAX_BYTES = 1024 * 1024 * 1024;

/** Hosts whose files VAAK itself stored: our R2 bucket and the site. */
function ap_model_own_host(string $host): bool
{
    $host = strtolower(rtrim($host, '.'));
    if ($host === '') {
        return false;
    }
    if (function_exists('ap_vaak_own_media_host') && ap_vaak_own_media_host($host)) {
        return true;
    }
    $cfg = function_exists('ap_r2_config') ? ap_r2_config() : null;
    if (is_array($cfg)) {
        foreach (['S3_ALIAS_HOST', 'S3_HOSTNAME'] as $k) {
            $h = strtolower(trim((string) ($cfg[$k] ?? '')));
            $h = (string) (parse_url(str_contains($h, '://') ? $h : 'https://' . $h, PHP_URL_HOST) ?? '');
            if ($h !== '' && $h === $host) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Decide whether a request may use the relay.
 *
 * @return array{ok:bool,status:int,error?:string,url?:string,own?:bool}
 */
function ap_model_request_decision(string $raw, int $viewerUserId): array
{
    $url = function_exists('ap_profile_sanitize_https_url') ? ap_profile_sanitize_https_url($raw) : null;
    if ($url === null) {
        return ['ok' => false, 'status' => 400, 'error' => 'Bad model URL'];
    }
    $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
    $own = ap_model_own_host($host);
    if (!$own && $viewerUserId < 1) {
        return ['ok' => false, 'status' => 403, 'error' => 'Sign in to view models from other servers'];
    }
    return ['ok' => true, 'status' => 200, 'url' => $url, 'own' => $own];
}

function ap_model_cache_dir(): string
{
    $dir = sys_get_temp_dir() . '/vaak-model-cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/** Drop week-old files, then the oldest until the folder fits the cap. */
function ap_model_cache_prune(string $dir, int $now): void
{
    $files = [];
    $total = 0;
    foreach (glob($dir . '/*.glb') ?: [] as $f) {
        $m = (int) @filemtime($f);
        $s = (int) @filesize($f);
        if ($now - $m > AP_MODEL_CACHE_TTL) {
            @unlink($f);
            continue;
        }
        $files[] = [$m, $s, $f];
        $total += $s;
    }
    if ($total <= AP_MODEL_CACHE_MAX_BYTES) {
        return;
    }
    usort($files, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    foreach ($files as [$m, $s, $f]) {
        if ($total <= AP_MODEL_CACHE_MAX_BYTES) {
            break;
        }
        @unlink($f);
        $total -= $s;
    }
}

/** @return never */
function ap_model_fail(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
}

/**
 * Answer /vaak/?model_file=<url>. Call after the session is read; the caller
 * passes the signed-in account id (0 when logged out).
 *
 * @return never
 */
function ap_model_proxy_handle(string $raw, int $viewerUserId): void
{
    $decision = ap_model_request_decision($raw, $viewerUserId);
    if (!$decision['ok']) {
        ap_model_fail($decision['status'], (string) ($decision['error'] ?? 'Refused'));
    }
    $url = (string) $decision['url'];
    $bucket = $viewerUserId > 0
        ? 'model-file:user:' . $viewerUserId
        : 'model-file:ip:' . (function_exists('ap_auth_login_ip') ? ap_auth_login_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (function_exists('ap_redis_rate_count')) {
        $hits = ap_redis_rate_count($bucket, 600);
        if ($hits !== null && $hits > ($viewerUserId > 0 ? 240 : 60)) {
            header('Retry-After: 120');
            ap_model_fail(429, 'Too many model requests, try again in a few minutes');
        }
    }

    $dir = ap_model_cache_dir();
    $path = $dir . '/' . hash('sha256', $url) . '.glb';
    $now = time();
    $body = null;
    if (is_file($path) && $now - (int) @filemtime($path) < AP_MODEL_CACHE_TTL) {
        $cached = @file_get_contents($path);
        if (is_string($cached) && ap_model_is_glb($cached)) {
            $body = $cached;
        }
    }
    if ($body === null) {
        $res = ap_remote_media_http_get($url, 20.0, AP_MODEL_MAX_BYTES, 'model/gltf-binary,application/octet-stream;q=0.8,*/*;q=0.5');
        if ($res['refused']) {
            ap_model_fail(403, 'Host not public');
        }
        if (strlen($res['body']) > AP_MODEL_MAX_BYTES) {
            ap_model_fail(413, 'Model too large (max ' . (int) (AP_MODEL_MAX_BYTES / 1024 / 1024) . 'MB)');
        }
        if ($res['status'] !== 200 || $res['body'] === '') {
            ap_model_fail(502, 'Model unavailable (' . (int) $res['status'] . ')');
        }
        if (!ap_model_is_glb($res['body'])) {
            ap_model_fail(415, 'Not a glTF binary model');
        }
        $body = $res['body'];
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $body) === strlen($body)) {
            @rename($tmp, $path);
        } else {
            @unlink($tmp);
        }
        if (random_int(1, 50) === 1) {
            ap_model_cache_prune($dir, $now);
        }
    }

    header('Content-Type: model/gltf-binary');
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: inline; filename="model.glb"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . ($decision['own'] ? 'public' : 'private') . ', max-age=86400');
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
        echo $body;
    }
    exit;
}
