<?php
declare(strict_types=1);

/**
 * 3D model attachments (.glb, the way Wafrn shares them): ingest keeps the
 * URL, painters show a viewer card instead of a broken image, local uploads
 * federate as Document + model/gltf-binary, and the file relay refuses what
 * it should. No database, no network.
 */

require_once __DIR__ . '/admin-shell-source.php';
require_once __DIR__ . '/migration-reference-functions.php';
require_once dirname(__DIR__) . '/ap-r2.php';
require_once dirname(__DIR__) . '/ap-model-proxy.php';

$api = dirname(__DIR__);
function ap_db_default_owner_user_id(): int
{
    return 1;
}
$failures = [];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $label;
    }
};

reference_load($api . '/ap-db.php', [
    'ap_profile_sanitize_https_url',
    'ap_vaak_own_media_host',
    'ap_media_is_model',
    'ap_extract_media_urls',
]);
reference_load($api . '/ap-admin.php', [
    'h',
    'admin_media_is_video',
    'admin_guess_video_poster_url',
    'admin_media_is_image_poster_url',
    'admin_media_is_audio',
    'admin_media_is_model',
    'admin_media_model_cell_html',
    'admin_media_row_html',
]);

/** Smallest valid glTF 2.0 binary: header + one JSON chunk. */
function model_smoke_glb(): string
{
    $json = '{"asset":{"version":"2.0"}}';
    $json .= str_repeat(' ', (4 - strlen($json) % 4) % 4);
    $chunk = pack('V', strlen($json)) . 'JSON' . $json;
    return 'glTF' . pack('V', 2) . pack('V', 12 + strlen($chunk)) . $chunk;
}

// What Wafrn sends (packages/backend/utils/activitypub/postToJSONLD.ts).
$wafrnNote = [
    'type' => 'Note',
    'content' => '<p>Table</p>',
    'attachment' => [[
        'type' => 'Document',
        'mediaType' => 'model/gltf-binary',
        'url' => 'https://new.media.wafrn.net/uploads/1796732325382_table.glb',
        'sensitive' => false,
        'name' => 'A low poly 3D model of a table',
    ]],
];
$urls = ap_extract_media_urls($wafrnNote);
$check($urls === ['https://new.media.wafrn.net/uploads/1796732325382_table.glb'], 'Wafrn .glb Document is kept in media_urls');
$pdf = ap_extract_media_urls(['attachment' => [['type' => 'Document', 'mediaType' => 'application/pdf', 'url' => 'https://h.example/a.pdf']]]);
$check($pdf === [], 'other Documents (PDF) are still skipped');

$check(ap_media_is_model('https://h.example/x/Chair.GLB'), '.GLB sniffed as a model');
$check(ap_media_is_model('https://h.example/x/file', 'model/gltf-binary'), 'model/gltf-binary sniffed as a model');
$check(!ap_media_is_model('https://h.example/x/photo.jpg', 'image/jpeg'), 'images are not models');

// Painter: the same markup Rust library_card::model_cell emits.
$row = admin_media_row_html([
    ['url' => 'https://new.media.wafrn.net/uploads/t.glb', 'type' => 'unknown'],
    ['url' => 'https://cdn.example/obj', 'mediaType' => 'model/gltf-binary', 'description' => 'Chair'],
]);
$expected = '<div class="media-row media-count-2">'
    . '<div class="media-model-card" data-model-src="https://new.media.wafrn.net/uploads/t.glb" role="group" aria-label="3D model"><a class="media-model-link" href="https://new.media.wafrn.net/uploads/t.glb" target="_blank" rel="noopener noreferrer">View 3D model</a></div>'
    . '<div class="media-model-card" data-model-src="https://cdn.example/obj" role="group" aria-label="Chair"><a class="media-model-link" href="https://cdn.example/obj" target="_blank" rel="noopener noreferrer">View 3D model</a></div>'
    . '</div>';
$check($row === $expected, 'PHP model cells match the Rust library card markup');
$check(!admin_media_is_image_poster_url('https://h.example/t.glb'), 'a .glb is never an image poster');
$xss = admin_media_row_html([['url' => 'https://h.example/a.glb?"><script>', 'description' => '"><img onerror=x>']]);
$check(!str_contains($xss, '<script>') && !str_contains($xss, '<img onerror'), 'model URL and alt text are escaped');

// Outbound: what Wafrn expects back.
$as2 = ap_media_as2_attachments([[
    'public_url' => 'https://media.example/mkultra/media/2026/12/08/abc.glb',
    'preview_url' => 'https://media.example/mkultra/media/2026/12/08/abc.glb',
    'mime' => 'model/gltf-binary',
    'description' => 'Low poly ship',
]]);
$check(($as2[0]['type'] ?? '') === 'Document', 'local model federates as Document');
$check(($as2[0]['mediaType'] ?? '') === 'model/gltf-binary', 'local model keeps model/gltf-binary');
$check(($as2[0]['name'] ?? '') === 'Low poly ship', 'alt text goes out as name');
$check(!isset($as2[0]['thumbnail']), 'no fake image thumbnail for a model');

// glTF validation (uploads and the relay).
$glb = model_smoke_glb();
$check(ap_model_is_glb($glb), 'minimal glTF 2.0 binary is accepted');
$check(!ap_model_is_glb(substr($glb, 0, -4)), 'truncated glb is refused');
$check(!ap_model_is_glb('glTF' . pack('V', 1) . pack('V', 20) . str_repeat("\0", 8)), 'glTF 1.0 is refused');
$check(!ap_model_is_glb("\x89PNG\r\n\x1a\n" . str_repeat("\0", 20)), 'a PNG is not a model');

// Upload: a .glb goes through ap_media_ingest_upload's model branch.
$tmp = tempnam(sys_get_temp_dir(), 'glb');
file_put_contents($tmp, substr($glb, 0, 16));
$bad = ap_media_ingest_upload(['name' => 'broken.glb', 'type' => 'model/gltf-binary', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 16]);
$check(empty($bad['ok']) && str_contains((string) ($bad['error'] ?? ''), '.glb'), 'broken glb upload is refused with a clear message');
@unlink($tmp);

// Relay decisions.
$d = ap_model_request_decision('https://new.media.wafrn.net/uploads/t.glb', 0);
$check(!$d['ok'] && $d['status'] === 403, 'logged-out visitors cannot relay other servers\' models');
$d = ap_model_request_decision('https://new.media.wafrn.net/uploads/t.glb', 7);
$check($d['ok'] && !$d['own'], 'signed-in accounts can relay remote models');
$d = ap_model_request_decision('https://mkultra.monster/img/x.glb', 0);
$check($d['ok'] && $d['own'], 'VAAK\'s own media is relayed for anyone');
$d = ap_model_request_decision('http://new.media.wafrn.net/t.glb', 7);
$check(!$d['ok'] && $d['status'] === 400, 'plain http is refused');
$d = ap_model_request_decision('https://user:pw@h.example/t.glb', 7);
$check(!$d['ok'], 'credentials in the URL are refused');

// Shell wiring.
$admin = (string) file_get_contents($api . '/ap-admin.php');
$check(str_contains($admin, "admin_static_asset_url('app/vaak-25.js')"), 'shell loads vaak-25.js');
$check(str_contains($admin, 'id="compose-media-input" accept="image/*,video/mp4,video/webm,video/quicktime,audio/*,.glb,model/gltf-binary"'), 'composer accepts .glb');
$front = (string) file_get_contents(dirname($api) . '/vaak/index.php');
$check(str_contains($front, "ap_model_proxy_handle((string) \$_GET['model_file'], \$modelViewerId)"), 'front controller answers ?model_file=');
$js = (string) file_get_contents($api . '/assets/app/vaak-25.js');
$check(str_contains($js, "'/api/assets/model-viewer-4.4.0.min.js'") && is_file($api . '/assets/model-viewer-4.4.0.min.js'), 'viewer library is self-hosted');

if ($failures !== []) {
    fwrite(STDERR, "model-media-smoke: " . count($failures) . " of {$checks} checks failed\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "model-media-smoke: {$checks} checks passed\n";
