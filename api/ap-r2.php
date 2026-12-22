<?php
/**
 * Cloudflare R2 (S3-compatible) uploads for mkultra.monster media.
 * Credentials: /etc/mkultra/r2.env (not in web root).
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-version.php';

require_once __DIR__ . '/ap-net-guard.php';

function ap_r2_config(): ?array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg ?: null;
    }
    $path = '/etc/mkultra/r2.env';
    if (!is_readable($path)) {
        $cfg = false;
        return null;
    }
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $out[trim($k)] = trim($v);
    }
    foreach (['S3_BUCKET', 'S3_ENDPOINT', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'S3_HOSTNAME'] as $req) {
        if (empty($out[$req])) {
            $cfg = false;
            return null;
        }
    }
    $cfg = $out;
    return $cfg;
}

/**
 * AWS Signature V4 PUT Object to R2 (path-style).
 *
 * @return array{ok:bool,error?:string,key?:string,public_url?:string,etag?:string}
 */
function ap_r2_put_object(string $key, string $body, string $contentType): array
{
    $cfg = ap_r2_config();
    if ($cfg === null) {
        return ['ok' => false, 'error' => 'R2 is not configured on this server'];
    }
    $prefix = (string) ($cfg['S3_KEY_PREFIX'] ?? 'mkultra/');
    if ($prefix !== '' && !str_starts_with($key, $prefix)) {
        $key = ltrim($prefix, '/') . ltrim($key, '/');
    }
    $key = ltrim($key, '/');
    if ($key === '' || str_contains($key, '..')) {
        return ['ok' => false, 'error' => 'Invalid object key'];
    }

    $bucket = $cfg['S3_BUCKET'];
    $region = $cfg['S3_REGION'] !== '' ? $cfg['S3_REGION'] : 'auto';
    $endpoint = rtrim($cfg['S3_ENDPOINT'], '/');
    $access = $cfg['AWS_ACCESS_KEY_ID'];
    $secret = $cfg['AWS_SECRET_ACCESS_KEY'];
    $hostPub = $cfg['S3_ALIAS_HOST'] ?? $cfg['S3_HOSTNAME'];

    $endpointHost = parse_url($endpoint, PHP_URL_HOST);
    if (!is_string($endpointHost) || $endpointHost === '') {
        return ['ok' => false, 'error' => 'Bad S3 endpoint'];
    }

    // Path-style: https://endpoint/bucket/key
    $urlPath = '/' . rawurlencode($bucket) . '/' . str_replace('%2F', '/', rawurlencode($key));
    // rawurlencode encodes slashes — fix path segments
    $urlPath = '/' . $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    $host = $endpointHost;
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $payloadHash = hash('sha256', $body);
    $contentLength = (string) strlen($body);

    $canonicalHeaders =
        "content-length:{$contentLength}\n" .
        "content-type:{$contentType}\n" .
        "host:{$host}\n" .
        "x-amz-content-sha256:{$payloadHash}\n" .
        "x-amz-date:{$amzDate}\n";
    $signedHeaders = 'content-length;content-type;host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "PUT\n{$urlPath}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
    $algorithm = 'AWS4-HMAC-SHA256';
    $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign = "{$algorithm}\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);
    $authorization = "{$algorithm} Credential={$access}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

    $url = $endpoint . $urlPath;
    $headers = [
        'Host: ' . $host,
        'Content-Type: ' . $contentType,
        'Content-Length: ' . $contentLength,
        'x-amz-content-sha256: ' . $payloadHash,
        'x-amz-date: ' . $amzDate,
        'Authorization: ' . $authorization,
    ];
    // cURL provides reliable status/error reporting for large video PUTs;
    // the stream wrapper can return an empty status after its short timeout.
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_FAILONERROR => false,
            ]);
            $resp = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($status >= 200 && $status < 300) {
                $publicUrl = 'https://' . $hostPub . '/' . $key;
                return [
                    'ok' => true,
                    'key' => $key,
                    'public_url' => $publicUrl,
                    'etag' => null,
                ];
            }
            $detail = $status > 0 ? ('HTTP ' . $status) : ($curlError !== '' ? $curlError : 'no response');
            error_log('[ap-r2] cURL put fail ' . $detail . ' body=' . substr((string) $resp, 0, 300));
            return ['ok' => false, 'error' => 'R2 upload failed (' . $detail . ')'];
        }
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'PUT',
            'header' => implode("\r\n", $headers) . "\r\n",
            'content' => $body,
            'timeout' => 300,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $statusLine = '';
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', (string) $line, $m)) {
            $statusLine = (string) $line;
        }
    }
    $ok = $statusLine !== '' && (bool) preg_match('/\s(200|201|204)\s/', $statusLine);
    if (!$ok) {
        $detail = trim($statusLine) !== '' ? trim($statusLine) : 'no response (timeout or network error)';
        error_log('[ap-r2] put fail status=' . $detail . ' body=' . substr((string) $resp, 0, 300));
        return ['ok' => false, 'error' => 'R2 upload failed (' . $detail . ')'];
    }
    $publicUrl = 'https://' . $hostPub . '/' . $key;
    return [
        'ok' => true,
        'key' => $key,
        'public_url' => $publicUrl,
        'etag' => null,
    ];
}

/** Upload cap for .glb 3D models; ap-model-proxy.php relays up to the same size. */
const AP_MEDIA_MODEL_MAX_BYTES = 30 * 1024 * 1024;

/** True for a whole glTF 2.0 binary: 12-byte header "glTF", version 2, total length. */
function ap_model_is_glb(string $body): bool
{
    if (strlen($body) < 20 || substr($body, 0, 4) !== 'glTF') {
        return false;
    }
    $head = unpack('Vversion/Vlength', substr($body, 4, 8));
    if (!is_array($head) || (int) $head['version'] !== 2) {
        return false;
    }
    return (int) $head['length'] === strlen($body);
}

/**
 * @return array{ok:bool,error?:string,local_id?:int,attachment?:array}
 */
function ap_media_ingest_upload(array $file, ?string $description = null): array
{
    $ownerUserId = ap_db_default_owner_user_id();
    if ($ownerUserId < 1) {
        return ['ok' => false, 'error' => 'Not signed in'];
    }
    $uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        $errMsg = match ($uploadErr) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE
                => 'File too large for the server (video max 100MB, images 25MB, audio 20MB).',
            UPLOAD_ERR_PARTIAL => 'Upload was interrupted — try again on Wi‑Fi.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE
                => 'Server could not store the upload. Try again in a moment.',
            UPLOAD_ERR_EXTENSION => 'Upload blocked by the server.',
            default => 'Upload failed (code ' . $uploadErr . ').',
        };
        return ['ok' => false, 'error' => $errMsg];
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        // CLI/test only — never accept arbitrary paths over HTTP
        if (PHP_SAPI !== 'cli' || $tmp === '' || !is_file($tmp)) {
            return ['ok' => false, 'error' => 'Missing upload tempfile'];
        }
    }
    $size = (int) ($file['size'] ?? filesize($tmp));
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp) ?: ((string) ($file['type'] ?? 'application/octet-stream'));
    $mime = strtolower($mime);

    // WebM is a container: finfo often labels audio-only MediaRecorder
    // output as video/webm. Inspect the streams before choosing federation
    // metadata so voice recordings are not published as silent video files.
    if ($mime === 'video/webm' && trim((string) shell_exec('command -v ffprobe')) !== '') {
        $streams = trim((string) shell_exec('ffprobe -v error -show_entries stream=codec_type -of csv=p=0 ' . escapeshellarg($tmp) . ' 2>/dev/null'));
        if ($streams !== '' && !preg_match('/(^|\n)video(\n|$)/', $streams) && preg_match('/(^|\n)audio(\n|$)/', $streams)) {
            $mime = 'audio/webm';
        }
    }

    // glTF binary 3D models (.glb), shared the way Wafrn does. finfo knows
    // them on newer libmagic; older ones say application/octet-stream.
    if ($mime === 'model/gltf-binary' || (string) @file_get_contents($tmp, false, null, 0, 4) === 'glTF') {
        $mime = 'model/gltf-binary';
    }

    $kind = 'unknown';
    $max = 0;
    if ($mime === 'model/gltf-binary') {
        // Masto API type "unknown": apps show a link, VAAK paints a viewer.
        $kind = 'unknown';
        $max = AP_MEDIA_MODEL_MAX_BYTES;
        $probe = $size > 0 && $size <= $max ? (string) @file_get_contents($tmp) : '';
        if (!ap_model_is_glb($probe)) {
            return ['ok' => false, 'error' => $size > $max
                ? 'File too large (max ' . (int) ($max / 1024 / 1024) . 'MB)'
                : 'Unsupported 3D model: upload a glTF binary (.glb) file'];
        }
    } elseif (str_starts_with($mime, 'image/') || in_array($mime, ['image/heic', 'image/heif', 'image/heic-sequence'], true)) {
        $kind = 'image';
        $max = 25 * 1024 * 1024;
        $allowedImg = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence', 'image/avif'];
        // Some iPhones send HEIC as application/octet-stream; sniff by extension
        $origName = strtolower((string) ($file['name'] ?? ''));
        if ($mime === 'application/octet-stream' && preg_match('/\.(heic|heif)$/', $origName)) {
            $mime = 'image/heic';
        }
        if (!in_array($mime, $allowedImg, true)) {
            return ['ok' => false, 'error' => 'Unsupported image type (' . $mime . ')'];
        }
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            // Convert HEIC/unusual formats to JPEG via GD if possible, else reject clearly
            $converted = ap_media_convert_to_jpeg($tmp);
            if ($converted === null) {
                return ['ok' => false, 'error' => 'Unsupported image type (' . $mime . '). Try JPEG/PNG, or disable “High Efficiency” in iPhone camera settings.'];
            }
            $tmp = $converted['path'];
            $bodyOverride = $converted['body'];
            $mime = 'image/jpeg';
            $size = strlen($bodyOverride);
        }
        // Still images → WebP so they fit VAAK/Bluesky size caps. Keep animated GIFs.
        if ($mime !== 'image/gif' || !ap_media_gif_is_animated($tmp)) {
            $webp = ap_media_convert_to_webp($tmp);
            $wlen = is_array($webp) ? strlen($webp['body']) : 0;
            if ($wlen > 0 && ($wlen < $size || $size > 980 * 1024)) {
                $tmp = $webp['path'];
                $bodyOverride = $webp['body'];
                $mime = 'image/webp';
                $size = $wlen;
            }
        }
    } elseif (str_starts_with($mime, 'video/')) {
        $kind = 'video';
        $max = 100 * 1024 * 1024;
        if (!in_array($mime, ['video/mp4', 'video/webm', 'video/quicktime'], true)) {
            return ['ok' => false, 'error' => 'Unsupported video type'];
        }
    } elseif (str_starts_with($mime, 'audio/')) {
        $kind = 'audio';
        $max = 20 * 1024 * 1024;
        $allowedAudio = ['audio/mpeg', 'audio/mp3', 'audio/ogg', 'audio/mp4', 'audio/aac', 'audio/webm', 'audio/wav', 'audio/x-wav', 'audio/flac'];
        if (!in_array($mime, $allowedAudio, true)) {
            return ['ok' => false, 'error' => 'Unsupported audio type'];
        }
    } else {
        return ['ok' => false, 'error' => 'Unsupported media type'];
    }
    if ($size <= 0 || $size > $max) {
        return ['ok' => false, 'error' => 'File too large (max ' . (int) ($max / 1024 / 1024) . 'MB)'];
    }

    if ($kind === 'audio' && trim((string) shell_exec('command -v ffprobe')) !== '') {
        $probe = trim((string) shell_exec('ffprobe -v error -show_entries format=duration -of default=nw=1:nk=1 ' . escapeshellarg($tmp) . ' 2>/dev/null'));
        if ($probe !== '' && is_numeric($probe) && (float) $probe > 60.5) {
            return ['ok' => false, 'error' => 'Audio recordings must be one minute or shorter'];
        }
    }

    // Normalize browser recordings (usually WebM/Opus) to MP3 for reliable
    // playback across Mastodon, Wafrn, Safari, and other fediverse clients.
    if ($kind === 'audio' && $mime !== 'audio/mpeg' && trim((string) shell_exec('command -v ffmpeg')) !== '') {
        $converted = ap_media_audio_to_mp3($tmp);
        if ($converted === null) {
            return ['ok' => false, 'error' => 'Could not encode audio for federation'];
        }
        $tmp = $converted['path'];
        $bodyOverride = $converted['body'];
        $mime = 'audio/mpeg';
        $size = strlen($bodyOverride);
    }

    $ext = match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg', 'audio/mp3' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/webm' => 'webm',
        'audio/wav', 'audio/x-wav' => 'wav',
        'audio/flac' => 'flac',
        'model/gltf-binary' => 'glb',
        default => 'bin',
    };
    $body = isset($bodyOverride) ? $bodyOverride : file_get_contents($tmp);
    if (!is_string($body) || $body === '') {
        return ['ok' => false, 'error' => 'Could not read upload'];
    }

    $width = null;
    $height = null;
    $previewUrl = null;
    if ($kind === 'image') {
        $info = @getimagesizefromstring($body);
        if (is_array($info)) {
            $width = (int) ($info[0] ?? 0) ?: null;
            $height = (int) ($info[1] ?? 0) ?: null;
        }
    }

    $key = 'media/' . gmdate('Y/m/d') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
    $put = ap_r2_put_object($key, $body, $mime);
    if (empty($put['ok'])) {
        return ['ok' => false, 'error' => $put['error'] ?? 'Upload failed'];
    }
    if ($kind === 'video') {
        $posterBody = ap_media_video_poster_body($tmp);
        if ($posterBody !== null) {
            $posterKey = preg_replace('/\.[a-z0-9]+$/i', '-preview.jpg', $key) ?: ($key . '-preview.jpg');
            $posterPut = ap_r2_put_object($posterKey, $posterBody, 'image/jpeg');
            if (!empty($posterPut['ok']) && !empty($posterPut['public_url'])) {
                $previewUrl = (string) $posterPut['public_url'];
            }
        }
    }

    $desc = $description !== null ? mb_substr(trim(ap_fix_utf8($description)), 0, 1500) : null;
    if ($desc === '') {
        $desc = null;
    }

    ap_db()->prepare(
        'INSERT INTO masto_media (owner_user_id, created_at, s3_key, public_url, preview_url, media_type, mime, file_size, width, height, description)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $ownerUserId,
        ap_db_now(),
        $put['key'],
        $put['public_url'],
        $previewUrl ?: $put['public_url'],
        $kind,
        $mime,
        $size,
        $width,
        $height,
        $desc,
    ]);
    $localId = ap_db_last_insert_id('masto_media', 'local_id');
    $row = ap_media_by_local_id($localId);
    return [
        'ok' => true,
        'local_id' => $localId,
        'attachment' => $row ? ap_masto_media_entity($row) : null,
    ];
}

/** @return array{path:string,body:string}|null */
function ap_media_audio_to_mp3(string $path): ?array
{
    if ($path === '' || !is_file($path) || trim((string) shell_exec('command -v ffmpeg')) === '') {
        return null;
    }
    $out = tempnam(sys_get_temp_dir(), 'ap-audio');
    if ($out === false) {
        return null;
    }
    $mp3 = $out . '.mp3';
    @unlink($out);
    $cmd = 'ffmpeg -hide_banner -loglevel error -y -i ' . escapeshellarg($path)
        . ' -vn -codec:a libmp3lame -b:a 128k ' . escapeshellarg($mp3) . ' 2>/dev/null';
    exec($cmd, $ignored, $status);
    if ($status !== 0 || !is_file($mp3)) {
        @unlink($mp3);
        return null;
    }
    $body = file_get_contents($mp3);
    @unlink($mp3);
    return is_string($body) && $body !== '' ? ['path' => $path, 'body' => $body] : null;
}

/**
 * Generate a small representative JPEG for local video attachments.
 *
 * The literal first frame is often a black/fade-in frame. The thumbnail
 * filter chooses a representative frame from the opening segment instead,
 * while the fallback still handles very short or unusual videos.
 */
function ap_media_video_poster_body(string $path): ?string
{
    if ($path === '' || !is_file($path) || trim((string) shell_exec('command -v ffmpeg')) === '') {
        return null;
    }
    $out = tempnam(sys_get_temp_dir(), 'ap-poster');
    if ($out === false) {
        return null;
    }
    @unlink($out);
    $out .= '.jpg';
    $filter = 'thumbnail=30,scale=min(1280\,iw):-2';
    $cmd = 'ffmpeg -nostdin -y -ss 0.5 -i ' . escapeshellarg($path)
        . ' -map 0:v:0 -an -sn -frames:v 1 -vf ' . escapeshellarg($filter)
        . ' -q:v 5 ' . escapeshellarg($out) . ' 2>/dev/null';
    exec($cmd, $unused, $code);
    if ($code !== 0 || !is_file($out)) {
        // Some short/variable-frame-rate files cannot satisfy thumbnail=50.
        $fallback = 'ffmpeg -nostdin -y -ss 1.0 -i ' . escapeshellarg($path)
            . ' -map 0:v:0 -an -sn -frames:v 1 -vf ' . escapeshellarg('scale=min(1280\,iw):-2')
            . ' -q:v 5 ' . escapeshellarg($out) . ' 2>/dev/null';
        exec($fallback, $unused, $code);
    }
    if ($code !== 0 || !is_file($out)) {
        $fallback = 'ffmpeg -nostdin -y -ss 0.1 -i ' . escapeshellarg($path)
            . ' -map 0:v:0 -an -sn -frames:v 1 -vf ' . escapeshellarg('scale=min(1280\,iw):-2')
            . ' -q:v 5 ' . escapeshellarg($out) . ' 2>/dev/null';
        exec($fallback, $unused, $code);
    }
    $body = ($code === 0 && is_file($out)) ? @file_get_contents($out) : false;
    @unlink($out);
    return is_string($body) && $body !== '' ? $body : null;
}

/**
 * ImageMagick input argument with the decoder pinned to the sniffed raster type.
 *
 * Without a coder prefix ImageMagick picks the decoder from the file's bytes, so a
 * file that only claims to be an image can reach SVG, MVG, MSL, PostScript, or text
 * coders and their external delegates. Anything outside this list returns null.
 */
function ap_media_magick_input(string $path): ?string
{
    $mime = strtolower((string) ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: ''));
    $coder = match ($mime) {
        'image/jpeg' => 'jpeg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' => 'heic',
        'image/avif' => 'avif',
        default => null,
    };
    if ($coder === null) {
        return null;
    }
    return escapeshellarg($coder . ':' . $path . '[0]');
}

/**
 * Best-effort convert HEIC/other to JPEG. Returns null if unsupported.
 * @return array{path:string,body:string}|null
 */
function ap_media_convert_to_jpeg(string $path): ?array
{
    // Prefer ImageMagick if available (handles HEIC when libheif is installed)
    $out = tempnam(sys_get_temp_dir(), 'apjpg');
    if ($out === false) {
        return null;
    }
    @unlink($out);
    $out .= '.jpg';
    $input = ap_media_magick_input($path);
    if ($input === null) {
        return null;
    }
    $cmd = 'magick ' . $input . ' -auto-orient -quality 88 ' . escapeshellarg($out)
        . ' 2>/dev/null';
    if (trim((string) shell_exec('command -v magick')) === '') {
        $cmd = 'convert ' . $input . ' -auto-orient -quality 88 ' . escapeshellarg($out)
            . ' 2>/dev/null';
        if (trim((string) shell_exec('command -v convert')) === '') {
            return null;
        }
    }
    exec($cmd, $o, $code);
    if ($code !== 0 || !is_file($out)) {
        @unlink($out);
        // GD fallback only works for formats GD can load (not HEIC)
        $data = @file_get_contents($path);
        if (!is_string($data)) {
            return null;
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            return null;
        }
        ob_start();
        imagejpeg($img, null, 88);
        imagedestroy($img);
        $jpeg = ob_get_clean();
        if (!is_string($jpeg) || $jpeg === '') {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'apjpg');
        if ($tmp === false) {
            return null;
        }
        file_put_contents($tmp, $jpeg);
        return ['path' => $tmp, 'body' => $jpeg];
    }
    $jpeg = file_get_contents($out);
    if (!is_string($jpeg) || $jpeg === '') {
        @unlink($out);
        return null;
    }
    return ['path' => $out, 'body' => $jpeg];
}

function ap_media_gif_is_animated(string $path): bool
{
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $chunk = (string) fread($fh, 1024 * 256);
    fclose($fh);
    // Netscape application extension, or more than one graphic-control block.
    if (str_contains($chunk, 'NETSCAPE2.0')) {
        return true;
    }
    return substr_count($chunk, "\x21\xF9\x04") > 1;
}

/**
 * Convert a still image to WebP (max edge 2048, aim ≤980KB for Bluesky blobs).
 *
 * @return array{path:string,body:string}|null
 */
function ap_media_convert_to_webp(string $path): ?array
{
    $maxBytes = 980 * 1024;
    $maxEdge = 2048;
    $out = tempnam(sys_get_temp_dir(), 'apwebp');
    if ($out === false) {
        return null;
    }
    @unlink($out);
    $out .= '.webp';
    $magick = trim((string) shell_exec('command -v magick'));
    $convert = $magick !== '' ? 'magick' : trim((string) shell_exec('command -v convert'));
    $best = null;
    $input = ap_media_magick_input($path);
    if ($convert !== '' && $input !== null) {
        foreach ([80, 72, 62, 52] as $q) {
            $cmd = $convert . ' ' . $input . ' -auto-orient -resize '
                . escapeshellarg($maxEdge . 'x' . $maxEdge . '>')
                . ' -quality ' . (int) $q . ' ' . escapeshellarg($out) . ' 2>/dev/null';
            exec($cmd, $unused, $code);
            if ($code !== 0 || !is_file($out)) {
                continue;
            }
            $body = @file_get_contents($out);
            if (!is_string($body) || $body === '') {
                @unlink($out);
                continue;
            }
            $best = $body;
            if (strlen($body) <= $maxBytes) {
                break;
            }
        }
        if (is_string($best) && $best !== '') {
            file_put_contents($out, $best);
            return ['path' => $out, 'body' => $best];
        }
        @unlink($out);
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
        return null;
    }
    $data = @file_get_contents($path);
    if (!is_string($data) || $data === '') {
        return null;
    }
    $img = @imagecreatefromstring($data);
    if ($img === false) {
        return null;
    }
    if (function_exists('imagepalettetotruecolor')) {
        @imagepalettetotruecolor($img);
    }
    if (function_exists('imagealphablending') && function_exists('imagesavealpha')) {
        @imagealphablending($img, true);
        @imagesavealpha($img, true);
    }
    $w = imagesx($img);
    $h = imagesy($img);
    if ($w > $maxEdge || $h > $maxEdge) {
        $scale = min($maxEdge / max(1, $w), $maxEdge / max(1, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $resized = imagecreatetruecolor($nw, $nh);
        if ($resized !== false) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
            imagefilledrectangle($resized, 0, 0, $nw, $nh, $transparent);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $img = $resized;
        }
    }
    foreach ([80, 72, 62, 52] as $q) {
        ob_start();
        $ok = imagewebp($img, null, $q);
        $encoded = ob_get_clean();
        if (!$ok || !is_string($encoded) || $encoded === '') {
            continue;
        }
        $best = $encoded;
        if (strlen($encoded) <= $maxBytes) {
            break;
        }
    }
    imagedestroy($img);
    if (!is_string($best) || $best === '') {
        return null;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'apwebp');
    if ($tmp === false) {
        return null;
    }
    file_put_contents($tmp, $best);
    return ['path' => $tmp, 'body' => $best];
}

function ap_media_by_local_id(int $id): ?array
{
    $ownerUserId = ap_db_default_owner_user_id();
    $scoped = ap_db_session_bound();
    $st = ap_db()->prepare(
        $scoped
            ? 'SELECT * FROM masto_media WHERE local_id = ? AND owner_user_id = ?'
            : 'SELECT * FROM masto_media WHERE local_id = ?'
    );
    $st->execute($scoped ? [$id, $ownerUserId] : [$id]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

/** @param list<int> $ids */
function ap_media_by_local_ids(array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
    if (!$ids) {
        return [];
    }
    $place = implode(',', array_fill(0, count($ids), '?'));
    $scoped = ap_db_session_bound();
    $sql = "SELECT * FROM masto_media WHERE local_id IN ($place)";
    $params = $ids;
    if ($scoped) {
        $sql .= ' AND owner_user_id = ?';
        $params[] = ap_db_default_owner_user_id();
    }
    $st = ap_db()->prepare($sql . ' ORDER BY local_id ASC');
    $st->execute($params);
    return $st->fetchAll();
}

function ap_media_attach_to_status(array $mediaIds, int $statusLocalId): void
{
    if (!$mediaIds) {
        return;
    }
    $place = implode(',', array_fill(0, count($mediaIds), '?'));
    $params = $mediaIds;
    array_unshift($params, $statusLocalId);
    $sql = "UPDATE masto_media SET status_local_id = ? WHERE local_id IN ($place) AND status_local_id IS NULL";
    if (ap_db_session_bound()) {
        $sql .= ' AND owner_user_id = ?';
        $params[] = ap_db_default_owner_user_id();
    }
    ap_db()->prepare($sql)
        ->execute($params);
}

function ap_masto_media_entity(array $row): array
{
    $type = (string) ($row['media_type'] ?? 'unknown');
    $meta = new stdClass();
    if ($type === 'image' && !empty($row['width']) && !empty($row['height'])) {
        $meta = [
            'original' => [
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
                'size' => ((int) $row['width']) . 'x' . ((int) $row['height']),
                'aspect' => ((int) $row['height']) > 0 ? ((int) $row['width']) / ((int) $row['height']) : 1,
            ],
            'small' => [
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
                'size' => ((int) $row['width']) . 'x' . ((int) $row['height']),
                'aspect' => ((int) $row['height']) > 0 ? ((int) $row['width']) / ((int) $row['height']) : 1,
            ],
        ];
    }
    return [
        'id' => (string) ((int) $row['local_id']),
        'type' => $type,
        'url' => (string) $row['public_url'],
        'preview_url' => (string) ($row['preview_url'] ?: $row['public_url']),
        'remote_url' => null,
        'preview_remote_url' => null,
        'text_url' => null,
        'meta' => $meta,
        'description' => $row['description'],
        'blurhash' => $row['blurhash'],
    ];
}

/**
 * Where a "see the 3D model" link should send people: the VAAK permalink
 * (/vaak/@key/id) for a local note, not the old /users/{key}/notes/{id} page.
 * Other URLs come back unchanged.
 */
function ap_note_model_view_url(string $postUrl): string
{
    if (!function_exists('ap_vaak_local_note_parts')) {
        require_once __DIR__ . '/ap-vaak-status-route.php';
    }
    $parts = ap_vaak_local_note_parts($postUrl);
    if ($parts === null) {
        return $postUrl;
    }
    return 'https://mkultra.monster/vaak/@' . $parts['key'] . '/' . $parts['id'];
}

/**
 * Wafrn-compatible 3D model notice (Wafrn PR 1036). Servers that cannot show a
 * .glb get a link to the post in the content; the `3DModelNotice` tag names
 * that exact HTML so servers that show the model (Wafrn, VAAK) strip it again.
 * $note must already carry its attachments.
 */
function ap_note_add_model_notice(array $note, string $postUrl): array
{
    $hasModel = false;
    foreach ((array) ($note['attachment'] ?? []) as $att) {
        if (is_array($att) && strtolower((string) ($att['mediaType'] ?? '')) === 'model/gltf-binary') {
            $hasModel = true;
            break;
        }
    }
    if (!$hasModel || !str_starts_with($postUrl, 'https://')) {
        return $note;
    }
    $postUrl = ap_note_model_view_url($postUrl);
    $host = (string) (parse_url($postUrl, PHP_URL_HOST) ?? '');
    $notice = '<p><a href="' . htmlspecialchars($postUrl, ENT_QUOTES, 'UTF-8') . '">View this post on '
        . htmlspecialchars($host, ENT_QUOTES, 'UTF-8') . ' to see the 3D model</a></p>';
    $content = is_string($note['content'] ?? null) ? $note['content'] : '';
    if (!str_contains($content, $notice)) {
        $note['content'] = $content . $notice;
        if (isset($note['contentMap']) && is_array($note['contentMap'])) {
            foreach ($note['contentMap'] as $lang => $html) {
                if (is_string($html) && !str_contains($html, $notice)) {
                    $note['contentMap'][$lang] = $html . $notice;
                }
            }
        }
    }
    $tags = isset($note['tag']) && is_array($note['tag']) ? $note['tag'] : [];
    if (isset($tags['type'])) {
        $tags = [$tags];
    }
    foreach ($tags as $tag) {
        if (is_array($tag) && ($tag['type'] ?? '') === '3DModelNotice') {
            return $note;
        }
    }
    $tags[] = ['type' => '3DModelNotice', 'representation' => $notice];
    $note['tag'] = $tags;
    return $note;
}

/** ActivityPub attachment objects from masto_media rows. */
function ap_media_as2_attachments(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $mime = (string) ($row['mime'] ?? 'application/octet-stream');
        $url = (string) ($row['public_url'] ?? '');
        if ($url === '') {
            continue;
        }
        $type = str_starts_with($mime, 'image/')
            ? 'Image'
            : (str_starts_with($mime, 'audio/') ? 'Audio' : 'Document');
        $att = [
            'type' => $type,
            'mediaType' => $mime,
            'url' => $url,
        ];
        $preview = trim((string) ($row['preview_url'] ?? ''));
        if ($type === 'Document' && str_starts_with($preview, 'https://') && $preview !== $url) {
            $att['thumbnail'] = [
                'type' => 'Image',
                'mediaType' => 'image/jpeg',
                'url' => $preview,
            ];
        }
        // Mastodon expects a named attachment and handles remote audio more
        // consistently when a thumbnail is available. Keep this fallback
        // deterministic for recordings that have no uploaded artwork.
        if ($type === 'Audio') {
            $att['name'] = 'Audio recording';
            $att['summary'] = 'Audio recording';
            $audioArt = [
                'type' => 'Image',
                'mediaType' => 'image/jpeg',
                'url' => 'https://mkultra.monster/api/assets/audio-post-default.jpg',
            ];
            // Mastodon uses AS2 `icon` for remote audio artwork (rather than
            // the `thumbnail` property used by some other implementations).
            $att['icon'] = $audioArt;
            $att['thumbnail'] = $audioArt;
        }
        // Alt text: Mastodon clients use media description; AS2 Image uses name
        // (and summary as a widely understood fallback).
        $desc = trim((string) ($row['description'] ?? ''));
        if ($desc !== '') {
            $att['name'] = $desc;
            $att['summary'] = $desc;
        }
        if (!empty($row['width'])) {
            $att['width'] = (int) $row['width'];
        }
        if (!empty($row['height'])) {
            $att['height'] = (int) $row['height'];
        }
        $out[] = $att;
    }
    return $out;
}

/**
 * Normalize an object key the same way a delete does, without reading R2
 * credentials or sending a request.
 */
function ap_r2_normalize_object_key(string $key, string $prefix = 'mkultra/'): string
{
    if ($prefix !== '' && !str_starts_with($key, $prefix)) {
        $key = ltrim($prefix, '/') . ltrim($key, '/');
    }
    return ltrim($key, '/');
}

/**
 * Scheduled cleanup may delete remote cache objects. Local post media is
 * allowed only when the caller passes an explicit retention flag.
 *
 * @return 'cache'|'local'|'refuse'
 */
function ap_r2_cleanup_key_decision(string $key, bool $allowLocalMedia = false, string $prefix = 'mkultra/'): string
{
    $key = ap_r2_normalize_object_key($key, $prefix);
    if ($key === '' || str_contains($key, '..')) {
        return 'refuse';
    }
    if (str_starts_with($key, 'mkultra/cache/')) {
        return 'cache';
    }
    if ($allowLocalMedia && str_starts_with($key, 'mkultra/media/')) {
        return 'local';
    }
    return 'refuse';
}

/**
 * AWS Signature V4 DELETE Object from R2.
 *
 * @return array{ok:bool,error?:string}
 */
function ap_r2_delete_object(string $key, bool $allowLocalMedia = false): array
{
    $cfg = ap_r2_config();
    if ($cfg === null) {
        return ['ok' => false, 'error' => 'R2 is not configured on this server'];
    }
    $prefix = (string) ($cfg['S3_KEY_PREFIX'] ?? 'mkultra/');
    $decision = ap_r2_cleanup_key_decision($key, $allowLocalMedia, $prefix);
    if ($decision === 'refuse') {
        return ['ok' => false, 'error' => 'Refusing to delete key outside allowed media prefixes'];
    }
    $key = ap_r2_normalize_object_key($key, $prefix);

    $bucket = $cfg['S3_BUCKET'];
    $region = $cfg['S3_REGION'] !== '' ? $cfg['S3_REGION'] : 'auto';
    $endpoint = rtrim($cfg['S3_ENDPOINT'], '/');
    $access = $cfg['AWS_ACCESS_KEY_ID'];
    $secret = $cfg['AWS_SECRET_ACCESS_KEY'];
    $endpointHost = parse_url($endpoint, PHP_URL_HOST);
    if (!is_string($endpointHost) || $endpointHost === '') {
        return ['ok' => false, 'error' => 'Bad S3 endpoint'];
    }

    $urlPath = '/' . $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    $host = $endpointHost;
    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $payloadHash = hash('sha256', '');
    $canonicalHeaders =
        "host:{$host}\n" .
        "x-amz-content-sha256:{$payloadHash}\n" .
        "x-amz-date:{$amzDate}\n";
    $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "DELETE\n{$urlPath}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
    $algorithm = 'AWS4-HMAC-SHA256';
    $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign = "{$algorithm}\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);
    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);
    $authorization = "{$algorithm} Credential={$access}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

    $url = $endpoint . $urlPath;
    $headers = [
        'Host: ' . $host,
        'x-amz-content-sha256: ' . $payloadHash,
        'x-amz-date: ' . $amzDate,
        'Authorization: ' . $authorization,
    ];
    $ctx = stream_context_create([
        'http' => [
            'method' => 'DELETE',
            'header' => implode("\r\n", $headers) . "\r\n",
            'timeout' => 30,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $statusLine = $http_response_header[0] ?? '';
    $ok = is_string($statusLine) && preg_match('/\s(200|204)\s/', $statusLine);
    if (!$ok) {
        // 404 = already gone — treat as success for cleanup
        if (is_string($statusLine) && preg_match('/\s404\s/', $statusLine)) {
            return ['ok' => true];
        }
        error_log('[ap-r2] delete fail status=' . $statusLine . ' body=' . substr((string) $resp, 0, 200));
        return ['ok' => false, 'error' => 'R2 delete failed (' . trim($statusLine) . ')'];
    }
    return ['ok' => true];
}

/**
 * Extract https media URL from ActivityPub icon/image field.
 */
function ap_as2_media_url(mixed $node, ?string $baseActorUrl = null): ?string
{
    if (is_array($node) && array_is_list($node)) {
        foreach ($node as $item) {
            $found = ap_as2_media_url($item, $baseActorUrl);
            if (is_string($found) && $found !== '') {
                return $found;
            }
        }
        return null;
    }
    if (is_string($node)) {
        return function_exists('ap_account_media_resolve')
            ? ap_account_media_resolve($node, $baseActorUrl)
            : ap_profile_sanitize_https_url($node);
    }
    if (!is_array($node)) {
        return null;
    }
    if (isset($node['url'])) {
        if (is_string($node['url'])) {
            return ap_as2_media_url($node['url'], $baseActorUrl);
        }
        if (is_array($node['url'])) {
            // list of Link objects or single
            if (isset($node['url']['href'])) {
                return ap_as2_media_url($node['url']['href'], $baseActorUrl);
            }
            foreach ($node['url'] as $u) {
                if (is_string($u)) {
                    $s = ap_as2_media_url($u, $baseActorUrl);
                    if ($s) {
                        return $s;
                    }
                }
                if (is_array($u) && isset($u['href']) && is_string($u['href'])) {
                    $s = ap_as2_media_url($u['href'], $baseActorUrl);
                    if ($s) {
                        return $s;
                    }
                }
            }
        }
    }
    if (isset($node['href']) && is_string($node['href'])) {
        return ap_as2_media_url($node['href'], $baseActorUrl);
    }
    return null;
}

/**
 * GET one remote image with curl pinned to the guard's addresses, following
 * up to 3 redirects (each hop re-pinned). Reads at most $maxBytes + 1 bytes so the caller can tell an
 * oversized file from a complete one.
 *
 * @return array{status:int,body:string,content_type:string,refused:bool}
 */
function ap_remote_media_http_get(string $url, float $timeoutSec, int $maxBytes, string $accept): array
{
    $out = ['status' => 0, 'body' => '', 'content_type' => 'application/octet-stream', 'refused' => false];
    $ch = curl_init();
    if ($ch === false) {
        return $out;
    }
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT_MS => (int) (min(4.0, $timeoutSec) * 1000),
        CURLOPT_TIMEOUT_MS => (int) ($timeoutSec * 1000),
        CURLOPT_HTTPHEADER => [
            'Accept: ' . $accept,
            'User-Agent: ' . vaak_user_agent('Media'),
        ],
        CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buf, $maxBytes): int {
            $buf .= $data;
            return strlen($buf) > $maxBytes ? 0 : strlen($data);
        },
        // Each redirect hop is its own response. Drop the previous hop's
        // body (a short 301 page) so it is not glued onto the image.
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$buf): int {
            if (str_starts_with($line, 'HTTP/')) {
                $buf = '';
            }
            return strlen($line);
        },
    ]);
    // Follow up to 3 redirects, each hop re-checked by the outbound guard.
    // Instances that keep media in object storage (GoToSocial, Akkoma)
    // answer the attachment URL with a 301 to the bucket; without this every
    // one of them failed with "Remote media HTTP 301" and stayed hotlinked.
    $ok = ap_net_curl_exec($ch, $url, 3);
    if ($ok === false && strlen($buf) <= $maxBytes) {
        // Timeout or reset mid-transfer: never hand a truncated image to the
        // converter as if it were whole. An oversized read keeps its extra
        // byte so callers still report "too large".
        $buf = '';
    }
    $out['refused'] = $ok === false && ap_net_last_refusal() !== '';
    $out['status'] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    if (is_string($ctype) && $ctype !== '') {
        $out['content_type'] = strtolower(trim(explode(';', $ctype, 2)[0]));
    }
    curl_close($ch);
    $out['body'] = substr($buf, 0, $maxBytes + 1);
    return $out;
}

/**
 * Download a remote image with SSRF protections. Max 2MB.
 *
 * @return array{ok:bool,error?:string,body?:string,content_type?:string}
 */
function ap_remote_media_download(string $url, float $timeoutSec = 4.0): array
{
    $url = ap_profile_sanitize_https_url($url);
    if ($url === null) {
        return ['ok' => false, 'error' => 'Invalid media URL'];
    }
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return ['ok' => false, 'error' => 'Bad host'];
    }
    $providerCircuit = 'media:' . strtolower($host);
    if (function_exists('ap_provider_circuit_allow')
        && !ap_provider_circuit_allow($providerCircuit)) {
        return ['ok' => false, 'error' => 'Remote media host temporarily unavailable', 'circuit_open' => true];
    }
    $fail = static function (string $message, bool $trip = true) use ($providerCircuit): array {
        if ($trip && function_exists('ap_provider_circuit_failure')) {
            ap_provider_circuit_failure($providerCircuit, 45);
        }
        return ['ok' => false, 'error' => $message];
    };
    // Reuse inbox SSRF guard when available
    if (function_exists('ap_host_resolves_public') && !ap_host_resolves_public($host)) {
        return $fail('Host not public');
    }
    $timeoutSec = max(1.0, min(10.0, $timeoutSec));
    // No redirects: a redirect is a harder SSRF bounce.
    $res = ap_remote_media_http_get($url, $timeoutSec, 2 * 1024 * 1024, 'image/*,*/*');
    if ($res['refused']) {
        return $fail('Host not public');
    }
    $body = $res['body'];
    if ($body === '') {
        return $fail('Download failed');
    }
    if (strlen($body) > 2 * 1024 * 1024) {
        return $fail('Remote media too large', false);
    }
    $statusCode = $res['status'];
    if ($statusCode !== 200) {
        return $fail('Remote media HTTP ' . $statusCode, $statusCode === 0 || $statusCode >= 500 || $statusCode === 429);
    }
    $ctype = $res['content_type'];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $sniff = $finfo->buffer($body) ?: $ctype;
    $sniff = strtolower($sniff);
    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($sniff, $allowed, true)) {
        return $fail('Unsupported image type (' . $sniff . ')', false);
    }
    if (function_exists('ap_provider_circuit_success')) {
        ap_provider_circuit_success($providerCircuit);
    }
    return ['ok' => true, 'body' => $body, 'content_type' => $sniff];
}

/** Download a remote post image with the larger attachment limit. */
function ap_remote_post_media_download(string $url, float $timeoutSec = 6.0): array
{
    $url = ap_profile_sanitize_https_url($url);
    if ($url === null) return ['ok' => false, 'error' => 'Invalid media URL'];
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '' || (function_exists('ap_host_resolves_public') && !ap_host_resolves_public($host))) {
        return ['ok' => false, 'error' => 'Host not public'];
    }
    $providerCircuit = 'media:' . strtolower($host);
    if (function_exists('ap_provider_circuit_allow')
        && !ap_provider_circuit_allow($providerCircuit)) {
        return ['ok' => false, 'error' => 'Remote media host temporarily unavailable', 'circuit_open' => true];
    }
    $fail = static function (string $message, bool $trip = true) use ($providerCircuit): array {
        if ($trip && function_exists('ap_provider_circuit_failure')) {
            ap_provider_circuit_failure($providerCircuit, 45);
        }
        return ['ok' => false, 'error' => $message];
    };
    $res = ap_remote_media_http_get($url, max(1.0, min(15.0, $timeoutSec)), 8 * 1024 * 1024, 'image/*');
    if ($res['refused']) {
        return ['ok' => false, 'error' => 'Host not public'];
    }
    $body = $res['body'];
    if ($body === '') {
        return $fail('Remote image too large or unavailable');
    }
    if (strlen($body) > 8 * 1024 * 1024) {
        return $fail('Remote image too large or unavailable', false);
    }
    $statusCode = $res['status'];
    if ($statusCode !== 200) {
        return $fail('Remote media HTTP ' . $statusCode, $statusCode === 0 || $statusCode >= 500 || $statusCode === 429);
    }
    $sniff = strtolower((string) ((new finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: ''));
    if (!in_array($sniff, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true)) {
        return $fail('Unsupported image type', false);
    }
    if (function_exists('ap_provider_circuit_success')) {
        ap_provider_circuit_success($providerCircuit);
    }
    return ['ok' => true, 'body' => $body, 'content_type' => $sniff];
}

function ap_remote_post_media_get(string $sourceUrl): ?array
{
    try {
        $st = ap_db()->prepare('SELECT * FROM remote_post_media_cache WHERE source_url = ? LIMIT 1');
        $st->execute([$sourceUrl]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function ap_remote_post_media_touch(string $sourceUrl): void
{
    try {
        ap_db()->prepare('UPDATE remote_post_media_cache SET last_used_at = ? WHERE source_url = ?')
            ->execute([ap_db_now(), $sourceUrl]);
    } catch (Throwable $e) {
        // Cache touches are best-effort and never block media rendering.
    }
}

/** Return a cached URL immediately, or queue a background warm on a miss. */
function ap_remote_post_media_resolve(string $sourceUrl): string
{
    $sourceUrl = ap_profile_sanitize_https_url($sourceUrl) ?: '';
    if ($sourceUrl === '') return '';
    $cached = ap_remote_post_media_get($sourceUrl);
    if (is_array($cached) && !empty($cached['public_url'])) {
        // last_used_at only feeds the cleanup cron, which works in days. An
        // UPDATE per image on every timeline page was a write on the read path.
        $used = strtotime((string) ($cached['last_used_at'] ?? ''));
        if ($used === false || $used < time() - 6 * 3600) {
            ap_remote_post_media_touch($sourceUrl);
        }
        return (string) $cached['public_url'];
    }
    if (ap_media_warm_enqueue_post($sourceUrl)) {
        ap_media_warm_worker_nudge();
    }
    return $sourceUrl;
}

function ap_remote_post_media_ensure(string $sourceUrl): ?string
{
    $GLOBALS['ap_media_last_error'] = '';
    $sourceUrl = ap_profile_sanitize_https_url($sourceUrl) ?: '';
    if ($sourceUrl === '') return null;
    $lock = @fopen(sys_get_temp_dir() . '/vaak-post-media-' . hash('sha256', $sourceUrl) . '.lock', 'c+');
    // Another download holds this URL or host. Without a cached copy that is
    // not a success: report busy so the worker retries instead of marking the
    // job done with nothing cached (ON CONFLICT would never queue it again).
    $busy = static function () use ($sourceUrl): ?string {
        $public = (string) (ap_remote_post_media_get($sourceUrl)['public_url'] ?? '');
        if ($public !== '') return $public;
        $GLOBALS['ap_media_last_error'] = 'Download slot busy';
        return null;
    };
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        return $busy();
    }
    $slot = ap_remote_media_download_slot((string) (parse_url($sourceUrl, PHP_URL_HOST) ?: 'unknown'));
    if ($slot === null) {
        flock($lock, LOCK_UN);
        fclose($lock);
        return $busy();
    }
    try {
        $cached = ap_remote_post_media_get($sourceUrl);
        if (is_array($cached) && !empty($cached['public_url'])
            && (time() - (strtotime((string) ($cached['fetched_at'] ?? '')) ?: 0)) < 14 * 86400) {
            ap_remote_post_media_touch($sourceUrl);
            return (string) $cached['public_url'];
        }
        // Background job only: give slow remote servers the full 15 s. The
        // 6 s default timed out large originals on every retry.
        $dl = ap_remote_post_media_download($sourceUrl, 15.0);
        if (empty($dl['ok'])) throw new RuntimeException((string) ($dl['error'] ?? 'download failed'));
        $body = (string) $dl['body'];
        $type = (string) $dl['content_type'];
        $originalSize = strlen($body);
        $tmp = tempnam(sys_get_temp_dir(), 'vaak-post-media');
        if ($tmp === false || file_put_contents($tmp, $body) === false) throw new RuntimeException('temporary media write failed');
        $converted = null;
        if (in_array($type, ['image/jpeg', 'image/png'], true) && !ap_media_gif_is_animated($tmp)) {
            $converted = ap_media_convert_to_webp($tmp);
            if (is_array($converted) && strlen((string) ($converted['body'] ?? '')) < $originalSize) {
                $body = (string) $converted['body'];
                $type = 'image/webp';
            }
        }
        @unlink($tmp);
        if (is_array($converted) && !empty($converted['path'])) @unlink((string) $converted['path']);
        $ext = match ($type) {
            'image/png' => 'png', 'image/gif' => 'gif', 'image/avif' => 'avif', 'image/webp' => 'webp', default => 'jpg'
        };
        $key = 'cache/post-media/' . hash('sha256', $sourceUrl) . '.' . $ext;
        $put = ap_r2_put_object($key, $body, $type);
        if (empty($put['ok'])) throw new RuntimeException((string) ($put['error'] ?? 'R2 upload failed'));
        if (is_array($cached) && !empty($cached['s3_key']) && $cached['s3_key'] !== ($put['key'] ?? '')) {
            ap_r2_delete_object((string) $cached['s3_key']);
        }
        $now = ap_db_now();
        ap_db()->prepare(
            'INSERT INTO remote_post_media_cache (source_url, s3_key, public_url, content_type, byte_size, original_byte_size, fetched_at, last_used_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(source_url) DO UPDATE SET s3_key=excluded.s3_key, public_url=excluded.public_url,
             content_type=excluded.content_type, byte_size=excluded.byte_size, original_byte_size=excluded.original_byte_size,
             fetched_at=excluded.fetched_at, last_used_at=excluded.last_used_at'
        )->execute([$sourceUrl, $put['key'], $put['public_url'], $type, strlen($body), $originalSize, $now, $now]);
        return (string) $put['public_url'];
    } catch (Throwable $e) {
        $GLOBALS['ap_media_last_error'] = substr($e->getMessage(), 0, 400);
        error_log('[ap-r2] post media warm: ' . $e->getMessage());
        return null;
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
        ap_remote_media_download_slot_release($slot);
    }
}

/**
 * Acquire one process-wide media-download slot plus one slot for the remote
 * host. This keeps a single busy instance from consuming all workers while
 * preserving the existing per-URL lock below. The lock files are ephemeral
 * coordination only; PostgreSQL/R2 remain authoritative.
 *
 * @return array{global:resource,host:resource}|null
 */
function ap_remote_media_download_slot(string $host): ?array
{
    $host = strtolower(preg_replace('/[^a-z0-9.-]/', '', $host) ?: 'unknown');
    $base = sys_get_temp_dir() . '/vaak-media-slots';
    if (!is_dir($base)) @mkdir($base, 0700, true);
    $hostLock = @fopen($base . '/host-' . hash('sha256', $host) . '.lock', 'c+');
    if ($hostLock === false || !flock($hostLock, LOCK_EX | LOCK_NB)) {
        if (is_resource($hostLock)) fclose($hostLock);
        return null;
    }
    $globalLock = null;
    for ($i = 0; $i < 4; $i++) {
        $candidate = @fopen($base . '/slot-' . $i . '.lock', 'c+');
        if ($candidate !== false && flock($candidate, LOCK_EX | LOCK_NB)) {
            $globalLock = $candidate;
            break;
        }
        if (is_resource($candidate)) fclose($candidate);
    }
    if (!is_resource($globalLock)) {
        flock($hostLock, LOCK_UN);
        fclose($hostLock);
        return null;
    }
    return ['global' => $globalLock, 'host' => $hostLock];
}

/** @param array{global:resource,host:resource}|null $slot */
function ap_remote_media_download_slot_release(?array $slot): void
{
    if (!is_array($slot)) return;
    foreach (['global', 'host'] as $key) {
        if (isset($slot[$key]) && is_resource($slot[$key])) {
            flock($slot[$key], LOCK_UN);
            fclose($slot[$key]);
        }
    }
}

/** A stored remote_actors image URL, or null when none is usable. */
function ap_remote_media_known_source(?array $meta, string $field, string $actorId): ?string
{
    $url = is_array($meta) ? ($meta[$field] ?? null) : null;
    if (!is_string($url) || trim($url) === '') {
        return null;
    }
    $url = function_exists('ap_account_media_resolve')
        ? ap_account_media_resolve($url, $actorId)
        : ap_profile_sanitize_https_url($url);
    return is_string($url) && $url !== '' ? $url : null;
}

/**
 * Ensure avatar or header for an actor is cached in R2.
 * Returns public R2 URL on success, or null.
 */
function ap_remote_media_ensure(string $actorId, string $kind = 'avatar', bool $force = false): ?string
{
    $actorId = rtrim(trim($actorId), '/');
    $kind = $kind === 'header' ? 'header' : 'avatar';
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return null;
    }
    if (str_contains($actorId, 'mkultra.monster')) {
        return null;
    }

    $cached = ap_remote_media_get($actorId, $kind);
    $meta = ap_remote_actor_get($actorId);
    $sourceWanted = $kind === 'header'
        ? ($meta['image_source_url'] ?? null)
        : ($meta['icon_source_url'] ?? null);

    // Fresh cache with same source → reuse
    if ($cached && !$force) {
        $age = time() - (strtotime((string) $cached['fetched_at']) ?: 0);
        $sameSource = ($sourceWanted === null || $sourceWanted === '' || $sourceWanted === ($cached['source_url'] ?? null));
        if ($sameSource && $age < 7 * 86400) {
            ap_remote_media_touch($actorId, $kind);
            return (string) $cached['public_url'];
        }
    }

    // Need actor doc for source URLs / preferredUsername
    if (!function_exists('ap_fetch_actor_doc')) {
        if (!defined('AP_INBOX_LIB_ONLY')) {
            define('AP_INBOX_LIB_ONLY', true);
        }
        require_once __DIR__ . '/ap-inbox.php';
    }
    $doc = ap_fetch_actor_doc($actorId);
    if (is_array($doc)) {
        $username = null;
        if (isset($doc['preferredUsername']) && is_string($doc['preferredUsername'])) {
            $username = $doc['preferredUsername'];
        }
        $display = null;
        if (isset($doc['name']) && is_string($doc['name'])) {
            $display = $doc['name'];
        }
        $host = parse_url($actorId, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : null;
        $iconSrc = ap_as2_media_url($doc['icon'] ?? null, $actorId);
        $imageSrc = ap_as2_media_url($doc['image'] ?? null, $actorId);
        // No icon in the document (Wafrn): ap_remote_actor_ensure may have
        // stored the linked Bluesky account's avatar instead; use that.
        if ($iconSrc === null) {
            $iconSrc = ap_remote_media_known_source($meta, 'icon_source_url', $actorId);
            $imageSrc ??= ap_remote_media_known_source($meta, 'image_source_url', $actorId);
        }
        ap_remote_actor_upsert($actorId, [
            'username' => $username,
            'display_name' => $display,
            'host' => $host,
            'icon_source_url' => $iconSrc,
            'image_source_url' => $imageSrc,
        ]);
        // Same document, so the display name's custom emoji too.
        if (function_exists('ap_remote_emoji_ingest_actor_doc')) {
            ap_remote_emoji_ingest_actor_doc($actorId, $doc);
        }
    } else {
        // The actor document did not come back this time (timeout, rate
        // limit, a host that refuses this fetch). The warmer just ran
        // ap_remote_actor_ensure, so remote_actors usually already knows the
        // image URLs: download those instead of giving up with no avatar.
        $iconSrc = ap_remote_media_known_source($meta, 'icon_source_url', $actorId);
        $imageSrc = ap_remote_media_known_source($meta, 'image_source_url', $actorId);
        if ($iconSrc === null && $imageSrc === null) {
            if ($cached) {
                ap_remote_media_touch($actorId, $kind);
                return (string) $cached['public_url'];
            }
            return null;
        }
    }

    $source = $kind === 'header' ? $imageSrc : $iconSrc;
    if ($source === null) {
        // Headers often missing — fall back to avatar for header slot
        if ($kind === 'header' && $iconSrc !== null) {
            $source = $iconSrc;
        } else {
            if ($cached) {
                ap_remote_media_touch($actorId, $kind);
                return (string) $cached['public_url'];
            }
            return null;
        }
    }

    // Same source already cached
    if ($cached && ($cached['source_url'] ?? '') === $source && !$force) {
        ap_remote_media_touch($actorId, $kind);
        return (string) $cached['public_url'];
    }

    // Avoid retry storms when a remote host repeatedly serves broken media,
    // and serialize fetches for the same actor/source across PHP workers.
    $negativePath = sys_get_temp_dir() . '/vaak-media-negative-' . hash('sha256', $actorId . '|' . $kind . '|' . $source);
    if (!$force && is_file($negativePath) && ((int) @file_get_contents($negativePath)) > time()) {
        return $cached ? (string) $cached['public_url'] : $source;
    }
    $host = (string) (parse_url($source, PHP_URL_HOST) ?: 'unknown');
    $slot = ap_remote_media_download_slot($host);
    if ($slot === null) {
        return $cached ? (string) $cached['public_url'] : $source;
    }
    $lockPath = sys_get_temp_dir() . '/vaak-media-fetch-' . hash('sha256', $actorId . '|' . $kind . '|' . $source) . '.lock';
    $lock = @fopen($lockPath, 'c+');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        ap_remote_media_download_slot_release($slot);
        return $cached ? (string) $cached['public_url'] : $source;
    }
    try {
        if (!$force && is_file($negativePath) && ((int) @file_get_contents($negativePath)) > time()) {
            return $cached ? (string) $cached['public_url'] : $source;
        }

        $dl = ap_remote_media_download($source, 4.0);
        if (empty($dl['ok'])) {
            @file_put_contents($negativePath, (string) (time() + 300), LOCK_EX);
            if ($cached) {
                ap_remote_media_touch($actorId, $kind);
                return (string) $cached['public_url'];
            }
            return $source;
        }

        $ext = match ($dl['content_type']) {
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => 'jpg',
    };
    $hash = substr(hash('sha256', $actorId . '|' . $kind . '|' . $source), 0, 24);
    $key = 'cache/' . $kind . '/' . $hash . '.' . $ext;
        $put = ap_r2_put_object($key, (string) $dl['body'], (string) $dl['content_type']);
        if (empty($put['ok'])) {
            @file_put_contents($negativePath, (string) (time() + 300), LOCK_EX);
            return $source; // remote URL fallback
        }

    // Replace old object if key changed
    if ($cached && !empty($cached['s3_key']) && $cached['s3_key'] !== ($put['key'] ?? '')) {
        ap_r2_delete_object((string) $cached['s3_key']);
    }

    $now = ap_db_now();
    ap_db()->prepare(
        'INSERT INTO remote_media_cache (actor_id, kind, source_url, s3_key, public_url, content_type, byte_size, fetched_at, last_used_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(actor_id, kind) DO UPDATE SET
           source_url = excluded.source_url,
           s3_key = excluded.s3_key,
           public_url = excluded.public_url,
           content_type = excluded.content_type,
           byte_size = excluded.byte_size,
           fetched_at = excluded.fetched_at,
           last_used_at = excluded.last_used_at'
    )->execute([
        $actorId,
        $kind,
        $source,
        $put['key'],
        $put['public_url'],
        $dl['content_type'],
        strlen((string) $dl['body']),
        $now,
        $now,
    ]);

        @unlink($negativePath);
        return (string) $put['public_url'];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        ap_remote_media_download_slot_release($slot);
    }
}

/**
 * Media kind of a forced actor-media job ("Refresh profile"): the worker
 * downloads avatar and header again even when a cached copy exists.
 */
const AP_MEDIA_WARM_FORCE_KIND = 'avatar_header_force';

/** Enqueue a durable remote actor-media warm, coalescing duplicate requests. */
function ap_media_warm_enqueue_actor(string $actorId, bool $force = false): bool
{
    $actorId = rtrim(trim($actorId), '/');
    if ($actorId === '' || !str_starts_with($actorId, 'https://')) {
        return false;
    }
    $kind = $force ? AP_MEDIA_WARM_FORCE_KIND : 'avatar_header';
    if (ap_redis_client('queue') !== null
        && !ap_redis_lock('media-warm:actor:' . ($force ? 'force:' : '') . hash('sha256', $actorId), 20)) {
        return false;
    }
    try {
        $now = gmdate('c');
        $db = ap_db();
        $st = $db->prepare(
            "INSERT INTO ap_media_warm_queue
             (job_type, target_key, media_kind, status, attempts, max_attempts, next_attempt_at, created_at, updated_at)
             VALUES ('actor_media', ?, ?, 'pending', 0, 8, ?, ?, ?)
             ON CONFLICT(job_type, target_key, media_kind) DO NOTHING"
        );
        $st->execute([$actorId, $kind, $now, $now, $now]);
        // A completed/failed row becomes eligible again when a caller asks
        // for a fresh warm; an in-flight row remains untouched and coalesced.
        $up = $db->prepare(
            "UPDATE ap_media_warm_queue
             SET status = 'pending', attempts = 0, next_attempt_at = ?,
                 claimed_at = NULL, last_error = NULL, updated_at = ?
             WHERE job_type = 'actor_media' AND target_key = ? AND media_kind = ?
               AND status IN ('succeeded', 'failed')"
        );
        $up->execute([$now, $now, $actorId, $kind]);
        return true;
    } catch (Throwable $e) {
        error_log('[ap-media-warm] enqueue: ' . $e->getMessage());
        return false;
    }
}

/** Queue a remote post image warm, coalescing duplicate source URLs. */
function ap_media_warm_enqueue_post(string $sourceUrl): bool
{
    $sourceUrl = ap_profile_sanitize_https_url($sourceUrl) ?: '';
    if ($sourceUrl === '') return false;
    if (ap_redis_client('queue') !== null
        && !ap_redis_lock('media-warm:post:' . hash('sha256', $sourceUrl), 20)) {
        return false;
    }
    try {
        $now = gmdate('c');
        $db = ap_db();
        $st = $db->prepare(
            "INSERT INTO ap_media_warm_queue
             (job_type, target_key, media_kind, status, attempts, max_attempts, next_attempt_at, created_at, updated_at)
             VALUES ('post_media', ?, 'image', 'pending', 0, 5, ?, ?, ?)
             ON CONFLICT(job_type, target_key, media_kind) DO NOTHING"
        );
        $st->execute([$sourceUrl, $now, $now, $now]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('[ap-media-warm] post enqueue: ' . $e->getMessage());
        return false;
    }
}

function ap_media_warm_worker_nudge(): void
{
    $script = __DIR__ . '/ap-media-warm-worker.php';
    if (!is_file($script)) return;
    // The job runner, when it is up, starts the worker instead (one at a time).
    if (function_exists('ap_jobs_enqueue') && ap_jobs_enqueue('media-warm')) return;
    // flock(1) holds the lock for the worker's whole life. A second nudge
    // exits immediately and does not start another PHP process. Do not take
    // the lock in this process: releasing it before the child starts is what
    // let copies stack.
    $override = getenv('VAAK_MEDIA_WARM_LOCK');
    $lockPath = is_string($override) && $override !== ''
        ? $override
        : sys_get_temp_dir() . '/vaak-media-warm-worker.lock';
    $php = function_exists('ap_php_cli_binary') ? ap_php_cli_binary() : '/usr/bin/php';
    $cmd = 'flock -n -E 2 ' . escapeshellarg($lockPath)
        . ' env VAAK_MEDIA_WARM_LOCKED=1 '
        . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --limit=3';
    @exec('nohup ' . $cmd . ' >/dev/null 2>&1 </dev/null &');
}

/**
 * Queue a background warm of avatar/header for an actor.
 * The database row survives PHP/VPS restarts; a worker is nudged immediately
 * but cron also drains pending/retry rows when no request is active.
 */
function ap_remote_media_warm_async(string $actorId, bool $force = false): void
{
    if (function_exists('ap_feature_enabled') && !ap_feature_enabled('remote_media_warm', true)) {
        return;
    }
    if (!ap_media_warm_enqueue_actor($actorId, $force)) {
        return;
    }
    ap_media_warm_worker_nudge();
}

if (!function_exists('ap_media_warm_lock_path')) {
    function ap_media_warm_lock_path(): string
    {
        $override = getenv('VAAK_MEDIA_WARM_LOCK');
        if (is_string($override) && $override !== '') {
            return $override;
        }
        return sys_get_temp_dir() . '/vaak-media-warm-worker.lock';
    }
}

/** Run a bounded batch of durable remote actor-media jobs. */
function ap_media_warm_worker_run(int $limit = 3): array
{
    $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0];
    $limit = max(1, min(10, $limit));
    // The CLI entry holds this lock with flock(1) before any of this file is
    // loaded. Take it here only for an in-process caller that did not.
    $lock = null;
    if (getenv('VAAK_MEDIA_WARM_LOCKED') !== '1') {
        $lock = @fopen(ap_media_warm_lock_path(), 'c+');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return $stats + ['busy' => 1];
        }
    }
    try {
        $db = ap_db();
        $now = gmdate('c');
        $stale = gmdate('c', time() - 900);
        $db->prepare("UPDATE ap_media_warm_queue SET status = 'pending', claimed_at = NULL, updated_at = ?
                      WHERE status = 'processing' AND claimed_at < ?")->execute([$now, $stale]);
        $st = $db->prepare("SELECT * FROM ap_media_warm_queue
                            WHERE status = 'pending' AND next_attempt_at <= ?
                            ORDER BY next_attempt_at, id LIMIT ?");
        $st->bindValue(1, $now);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll() ?: [] as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) continue;
            $claimedAt = gmdate('c');
            $claim = $db->prepare("UPDATE ap_media_warm_queue SET status = 'processing', claimed_at = ?, updated_at = ?
                                   WHERE id = ? AND status = 'pending'");
            $claim->execute([$claimedAt, $claimedAt, $id]);
            if ($claim->rowCount() !== 1) continue;
            $stats['claimed']++;
            $ok = false;
            $error = '';
            try {
                $target = trim((string) ($row['target_key'] ?? ''));
                if ($target === '' || !str_starts_with($target, 'https://')) {
                    throw new RuntimeException('Invalid media target.');
                }
                if ((string) ($row['job_type'] ?? '') === 'post_media') {
                    $ok = ap_remote_post_media_ensure($target) !== null;
                    if (!$ok && trim((string) ($GLOBALS['ap_media_last_error'] ?? '')) !== '') {
                        $error = (string) $GLOBALS['ap_media_last_error'];
                    }
                } else {
                    $actor = rtrim($target, '/');
                    $forceMedia = (string) ($row['media_kind'] ?? '') === AP_MEDIA_WARM_FORCE_KIND;
                    if ($forceMedia) $GLOBALS['ap_remote_actor_force_refresh'] = true;
                    try {
                        if (function_exists('ap_remote_actor_ensure')) ap_remote_actor_ensure($actor, true);
                    } finally {
                        if ($forceMedia) unset($GLOBALS['ap_remote_actor_force_refresh']);
                    }
                    $avatar = ap_remote_media_ensure($actor, 'avatar', $forceMedia);
                    $header = ap_remote_media_ensure($actor, 'header', $forceMedia);
                    // An actor may legitimately publish neither image. Treat a
                    // completed lookup as success so it is not retried forever.
                    $ok = true;
                    if (!$avatar && !$header) $error = 'Actor has no cached avatar/header.';
                }
            } catch (Throwable $e) {
                $error = substr($e->getMessage(), 0, 400);
            }
            // Busy slot from ap_remote_post_media_ensure: retry soon without
            // spending one of the job's attempts.
            if (!$ok && $error === 'Download slot busy') {
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = 'pending', next_attempt_at = ?,
                                   claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ?");
                $u->execute([gmdate('c', time() + 20), $error, gmdate('c'), $id]);
                $stats['retried']++;
                continue;
            }
            $attempt = (int) ($row['attempts'] ?? 0) + 1;
            $max = max(1, (int) ($row['max_attempts'] ?? 8));
            if ($ok) {
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = 'succeeded', attempts = 0,
                                   claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ?");
                $u->execute([$error !== '' ? $error : null, gmdate('c'), $id]);
                $stats['succeeded']++;
            } else {
                $dead = $attempt >= $max;
                $status = $dead ? 'failed' : 'pending';
                $delay = min(3600, 30 * (2 ** max(0, min(7, $attempt - 1))));
                $u = $db->prepare("UPDATE ap_media_warm_queue SET status = ?, attempts = ?,
                                   next_attempt_at = ?, claimed_at = NULL, last_error = ?, updated_at = ? WHERE id = ?");
                $u->execute([$status, $attempt, gmdate('c', time() + ($dead ? 0 : $delay)), $error !== '' ? $error : 'Media warm failed.', gmdate('c'), $id]);
                $stats[$dead ? 'failed' : 'retried']++;
            }
        }
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
    return $stats;
}

/**
 * @return array{avatar:string,header:string}
 */
function ap_remote_media_account_urls(string $actorId): array
{
    // Never sync-fetch during timeline/API requests — Ice Cubes hammers
    // home+public+local together and 3 sync R2 ingests × 5 FPM workers
    // starved the pool (truncated/empty federated responses). Warm async only.
    $fallback = defined('AP_REMOTE_AVATAR_FALLBACK')
        ? AP_REMOTE_AVATAR_FALLBACK
        : 'https://mkultra.monster/img/avatar/default.jpg';
    $actorId = rtrim(trim($actorId), '/');

    // Suggestions / mentions often store https://host/@user while media + remote_actors
    // are keyed on /users/user — try both (and known aliases) before falling back.
    $lookupIds = [$actorId];
    if (preg_match('~^(https://[^/]+)/@([^/?#]+)$~', $actorId, $m)) {
        $lookupIds[] = $m[1] . '/users/' . rawurlencode(rawurldecode($m[2]));
    } elseif (preg_match('~^(https://[^/]+)/users/([^/?#]+)$~', $actorId, $m)) {
        $lookupIds[] = $m[1] . '/@' . rawurlencode(rawurldecode($m[2]));
    }
    if (function_exists('ap_masto_actor_id_aliases')) {
        foreach (ap_masto_actor_id_aliases($actorId) as $alias) {
            $alias = rtrim((string) $alias, '/');
            if ($alias !== '' && str_starts_with($alias, 'https://')) {
                $lookupIds[] = $alias;
            }
        }
    }
    $lookupIds = array_values(array_unique($lookupIds));

    $avatar = null;
    $header = null;
    $warmId = $actorId;

    // Skip last_used_at touches on the timeline hot path — cron cleanup + warm
    // batch already refresh usage; per-row UPDATEs fought inbox writers (locks).
    foreach ($lookupIds as $lid) {
        if ($avatar === null) {
            $cachedA = ap_remote_media_get($lid, 'avatar');
            if ($cachedA) {
                $candidate = ap_account_media_resolve((string) ($cachedA['public_url'] ?? ''));
                if (is_string($candidate) && $candidate !== '') {
                    $avatar = $candidate;
                    $warmId = $lid;
                }
            }
        }
        if ($header === null) {
            $cachedH = ap_remote_media_get($lid, 'header');
            if ($cachedH) {
                $candidate = ap_account_media_resolve((string) ($cachedH['public_url'] ?? ''));
                if (is_string($candidate) && $candidate !== '') {
                    $header = $candidate;
                    $warmId = $lid;
                }
            }
        }
        if ($avatar !== null && $header !== null) {
            break;
        }
    }

    if ($avatar === null || $header === null) {
        // Don't block the request — use known remote source URLs and warm R2 async
        foreach ($lookupIds as $lid) {
            $meta = ap_remote_actor_get($lid);
            if (!is_array($meta)) {
                continue;
            }
            if ($avatar === null && !empty($meta['icon_source_url'])) {
                $avatar = ap_account_media_resolve($meta['icon_source_url'], $lid);
                $warmId = $lid;
            }
            if ($header === null && !empty($meta['image_source_url'])) {
                $header = ap_account_media_resolve($meta['image_source_url'], $lid);
                $warmId = $lid;
            }
            if ($avatar !== null && ($header !== null || !empty($meta['icon_source_url']))) {
                break;
            }
        }
        if ($header === null && $avatar !== null) {
            $header = $avatar;
        }
        // Many accounts have no header at all, so this ran for them on every
        // card: two queue writes and a worker spawn each time. From the
        // timeline path, ask for one warm per actor per hour.
        $hotGate = !function_exists('ap_redis_client') || ap_redis_client('queue') === null || !function_exists('ap_redis_lock')
            || ap_redis_lock('media-warm:hot:' . hash('sha256', $warmId), 3600);
        if ($hotGate) {
            ap_remote_media_warm_async($warmId);
        }
    }

    // Re-sanitize R2/public URLs too (defense in depth for timeline JSON).
    // A Mastodon /system/accounts path on this host is not a file we can serve.
    $avatar = ap_account_media_resolve(is_string($avatar) ? $avatar : null) ?: $fallback;
    $header = ap_account_media_resolve(is_string($header) ? $header : null) ?: $avatar;
    return ['avatar' => $avatar, 'header' => $header];
}

/**
 * Purge remote media unused for N days. CLI/cron.
 *
 * @return array{scanned:int,deleted:int,errors:int}
 */
function ap_remote_media_cleanup(int $unusedDays = 7, int $limit = 200): array
{
    $rows = ap_remote_media_expired($unusedDays, $limit);
    $deleted = 0;
    $errors = 0;
    foreach ($rows as $row) {
        $key = (string) ($row['s3_key'] ?? '');
        // Remote avatar/header cache only. Local post media uses mkultra/media/
        // and must never be swept by this scheduled cleanup.
        if ($key !== '' && !str_starts_with(ltrim($key, '/'), 'mkultra/cache/')) {
            $errors++;
            error_log('[ap-r2] refusing remote cleanup key outside mkultra/cache/: ' . $key);
            continue;
        }
        if ($key !== '') {
            $res = ap_r2_delete_object($key);
            if (empty($res['ok'])) {
                $errors++;
                continue;
            }
        }
        ap_remote_media_delete_row((int) $row['id']);
        $deleted++;
    }
    return ['scanned' => count($rows), 'deleted' => $deleted, 'errors' => $errors];
}

/** Purge unused cached remote post images without touching local uploads. */
function ap_remote_post_media_cleanup(int $unusedDays = 30, int $limit = 200, int $maxMb = 4096, int $maxHostMb = 1024): array
{
    $deleted = 0; $errors = 0; $rows = []; $bytesDeleted = 0; $hostEvictions = 0; $warnings = [];
    $limit = max(1, min(1000, $limit));
    $budget = max(128, $maxMb) * 1024 * 1024;
    $hostBudget = max(64, min($maxMb, $maxHostMb)) * 1024 * 1024;
    $hostOf = static function (array $row): string {
        $host = parse_url((string) ($row['source_url'] ?? ''), PHP_URL_HOST);
        return is_string($host) && $host !== '' ? strtolower($host) : 'unknown';
    };
    try {
        $cutoff = gmdate('c', time() - max(1, $unusedDays) * 86400);
        $st = ap_db()->prepare('SELECT * FROM remote_post_media_cache WHERE last_used_at < ? ORDER BY last_used_at ASC LIMIT ?');
        $st->bindValue(1, $cutoff);
        $st->bindValue(2, max(1, min(1000, $limit)), PDO::PARAM_INT);
        $st->execute(); $rows = $st->fetchAll() ?: [];
        $remove = static function (array $row) use (&$deleted, &$errors, &$bytesDeleted): bool {
            $key = (string) ($row['s3_key'] ?? '');
            $normalized = ap_r2_normalize_object_key($key);
            if ($key !== '' && (ap_r2_cleanup_key_decision($key) !== 'cache' || !str_contains($normalized, 'cache/post-media/'))) { $errors++; return false; }
            if ($key !== '') { $result = ap_r2_delete_object($key); if (empty($result['ok'])) { $errors++; return false; } }
            ap_db()->prepare('DELETE FROM remote_post_media_cache WHERE id = ?')->execute([(int) ($row['id'] ?? 0)]);
            $deleted++;
            $bytesDeleted += max(0, (int) ($row['byte_size'] ?? 0));
            return true;
        };
        foreach ($rows as $row) $remove($row);
        // Age is the normal policy; the byte budget is a hard upper bound for
        // installations with a busy public timeline.
        // Enforce a per-source-host budget first so one image host cannot
        // crowd every other remote source out of the cache.
        if ($deleted < $limit && $hostBudget > 0) {
            $all = ap_db()->query('SELECT * FROM remote_post_media_cache ORDER BY last_used_at ASC')->fetchAll() ?: [];
            $hostBytes = [];
            foreach ($all as $row) {
                if (!is_array($row)) continue;
                $host = $hostOf($row);
                $hostBytes[$host] = ($hostBytes[$host] ?? 0) + max(0, (int) ($row['byte_size'] ?? 0));
            }
            foreach ($all as $row) {
                if ($deleted >= $limit || !is_array($row)) break;
                $host = $hostOf($row);
                if (($hostBytes[$host] ?? 0) <= $hostBudget) continue;
                if ($remove($row)) {
                    $hostBytes[$host] -= max(0, (int) ($row['byte_size'] ?? 0));
                    $hostEvictions++;
                }
            }
        }
        while ($deleted < $limit) {
            $total = (int) (ap_db()->query('SELECT COALESCE(SUM(byte_size), 0) FROM remote_post_media_cache')->fetchColumn() ?: 0);
            if ($total <= $budget) {
                if ($total >= (int) floor($budget * 0.9)) {
                    $warnings[] = 'remote post-media cache is above 90% of its global byte budget';
                }
                break;
            }
            $old = ap_db()->query('SELECT * FROM remote_post_media_cache ORDER BY last_used_at ASC LIMIT 1')->fetch();
            if (!is_array($old) || !$remove($old)) break;
        }
        $remainingTotal = (int) (ap_db()->query('SELECT COALESCE(SUM(byte_size), 0) FROM remote_post_media_cache')->fetchColumn() ?: 0);
        if ($remainingTotal >= (int) floor($budget * 0.9)
            && !in_array('remote post-media cache is above 90% of its global byte budget', $warnings, true)) {
            $warnings[] = $remainingTotal > $budget
                ? 'remote post-media cache remains above its global byte budget after this cleanup pass'
                : 'remote post-media cache is above 90% of its global byte budget';
        }
    } catch (Throwable $e) {
        $errors++; error_log('[ap-r2] post media cleanup: ' . $e->getMessage());
    }
    return [
        'scanned' => count($rows),
        'deleted' => $deleted,
        'errors' => $errors,
        'bytes_deleted' => $bytesDeleted,
        'host_evictions' => $hostEvictions,
        'quota_bytes' => $budget,
        'warnings' => array_values(array_unique($warnings)),
    ];
}
