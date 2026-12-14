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
    'ap_fix_utf8',
    'ap_plain_unglue_mentions',
    'ap_plain_expand_bare_mentions_from_urls',
    'ap_plain_unglue_hashtags',
    'ap_html_to_plain_text',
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

reference_load($api . '/ap-inbox.php', ['ap_as2_strip_model_notice', 'ap_as2_text_summary']);
reference_load($api . '/ap-masto-entities.php', ['ap_masto_event_needs_model_backfill']);
reference_load($api . '/ap-bsky.php', ['ap_bsky_media_rows_have_model', 'ap_bsky_text_with_model_link']);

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
    . '<div class="media-model-card" data-model-src="https://new.media.wafrn.net/uploads/t.glb" role="group" aria-label="3D model"><span class="media-model-link">3D model</span></div>'
    . '<div class="media-model-card" data-model-src="https://cdn.example/obj" role="group" aria-label="Chair"><span class="media-model-link">3D model</span></div>'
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

// Wafrn PR 1036: notice paragraph + 3DModelNotice tag.
$notice = '<p><a href="https://app.wafrn.net/fediverse/post/01a2557c">View this post on app.wafrn.net to see the 3D model</a></p>';
$noticeNote = $wafrnNote;
$noticeNote['content'] = '<p>Here you go, 3d model</p>' . $notice;
$noticeNote['tag'] = [['type' => 'Mention', 'href' => 'https://gabboman.xyz/u/g'], ['type' => '3DModelNotice', 'representation' => $notice]];
$check(ap_as2_text_summary($noticeNote) === '<p>Here you go, 3d model</p>', 'Wafrn 3D model notice is dropped when VAAK keeps the model');
$noModel = $noticeNote;
$noModel['attachment'] = [];
$check(str_contains((string) ap_as2_text_summary($noModel), 'to see the 3D model'), 'notice stays when there is no model to show');
$check(ap_masto_event_needs_model_backfill(['summary' => "Here you go, 3d model\n\nView this post on app.wafrn.net to see the 3D model", 'media_urls' => '[]']), 'pre-#519 rows are flagged for refetch');
$check(!ap_masto_event_needs_model_backfill(['summary' => 'View this post on app.wafrn.net to see the 3D model', 'media_urls' => '["https://new.media.wafrn.net/uploads/a.glb"]']), 'rows that kept the model are not refetched');
$check(!ap_masto_event_needs_model_backfill(['summary' => 'just text', 'media_urls' => '[]']), 'ordinary rows are not refetched');

// Outgoing posts carry the same notice + tag, so Wafrn strips it and
// Mastodon users get a link.
$outNote = ap_note_add_model_notice([
    'content' => '<p>my ship</p>',
    'tag' => [['type' => 'Hashtag', 'name' => '#3d']],
    'attachment' => $as2,
], 'https://mkultra.monster/users/cmdr_nova/notes/abc');
$outNotice = '<p><a href="https://mkultra.monster/vaak/@cmdr_nova/abc">View this post on mkultra.monster to see the 3D model</a></p>';
$check($outNote['content'] === '<p>my ship</p>' . $outNotice, 'outgoing model post gets the Wafrn notice');
$check(end($outNote['tag']) === ['type' => '3DModelNotice', 'representation' => $outNotice], 'outgoing model post names the notice in a 3DModelNotice tag');
$check(ap_as2_text_summary($outNote) === '<p>my ship</p>', 'VAAK strips its own notice on the way back in');
$again = ap_note_add_model_notice($outNote, 'https://mkultra.monster/users/cmdr_nova/notes/abc');
$check($again === $outNote, 'adding the notice twice changes nothing');
$plain = ap_note_add_model_notice(['content' => '<p>x</p>', 'attachment' => [['type' => 'Image', 'mediaType' => 'image/webp', 'url' => 'https://m.example/a.webp']]], 'https://mkultra.monster/users/a/notes/b');
$check($plain['content'] === '<p>x</p>' && !isset($plain['tag']), 'posts without a model are untouched');

// Bluesky mirror: no model embed there, so the text links back to the VAAK post.
$post = 'https://mkultra.monster/vaak/@cmdr_nova/123';
$check(ap_note_model_view_url('https://mkultra.monster/users/cmdr_nova/notes/123') === $post, 'model link uses the /vaak/@ permalink, not the old notes page');
$check(ap_note_model_view_url('https://app.wafrn.net/fediverse/post/1') === 'https://app.wafrn.net/fediverse/post/1', 'non-local URLs are left alone');
$check(ap_bsky_text_with_model_link('hi', 'https://mkultra.monster/users/cmdr_nova/notes/123') === "hi\n\nView the 3D model on VAAK: " . $post, 'bsky: note id becomes the permalink');
$check(ap_bsky_media_rows_have_model([['mime' => 'model/gltf-binary', 'public_url' => 'https://m.example/a.glb']]), 'bsky: model row detected by mime');
$check(ap_bsky_media_rows_have_model([['mime' => '', 'url' => 'https://m.example/a.GLB?x=1']]), 'bsky: model row detected by extension');
$check(!ap_bsky_media_rows_have_model([['mime' => 'image/png', 'public_url' => 'https://m.example/a.png']]), 'bsky: image row is not a model');
$check(ap_bsky_text_with_model_link('hello', $post) === "hello\n\nView the 3D model on VAAK: " . $post, 'bsky: link appended after text');
$check(ap_bsky_text_with_model_link('', $post) === 'View the 3D model on VAAK: ' . $post, 'bsky: model-only post becomes the link');
$check(ap_bsky_text_with_model_link('see ' . $post, $post) === 'see ' . $post, 'bsky: link not doubled');
$check(ap_bsky_text_with_model_link('hi', '') === 'hi', 'bsky: no link without a post URL');
$bskySrc = (string) file_get_contents($api . '/ap-bsky.php');
$check(str_contains($bskySrc, 'ap_bsky_media_rows_have_model($mediaRows)'), 'bsky: crosspost appends the model link');

// Guest local profile cards (PHP fallback of Rust profile_raw::raw_media).
$check(str_contains($admin = (string) file_get_contents($api . '/ap-admin.php'), "|| admin_media_is_model(\$url, \$mt)\n                ) {"), 'guest profile cards keep 3D models');

// Painters' HTML-to-text drops Wafrn's notice (remote profiles, quotes).
$waffy = '<p>first 3d waffy <a class="hashtag" href="https://gabboman.xyz/tags/came">#came</a></p><p><a href="https://gabboman.xyz/fediverse/post/1">View this post on gabboman.xyz to see the 3D model</a></p>';
$check(!str_contains(ap_html_to_plain_text($waffy), 'View this post'), 'html-to-plain drops the Wafrn model notice');
$check(str_contains(ap_html_to_plain_text($waffy), 'first 3d waffy'), 'html-to-plain keeps the post text');
// A host with a digit after a dot stays whole; a glued next word still splits.
$check(ap_plain_unglue_mentions('@ai6yr@m.ai6yr.org Yes') === '@ai6yr@m.ai6yr.org Yes', 'unglue keeps hosts like m.ai6yr.org whole');
$check(ap_plain_unglue_mentions('@a@example.comHello') === '@a@example.com Hello', 'unglue still splits a glued capitalized word');
$check(ap_plain_unglue_mentions('@a@example.com2nd') === '@a@example.com 2nd', 'unglue still splits a glued digit');
$check(ap_plain_unglue_mentions('@a@hachyderm.exchange') === '@a@hachyderm.exchange', 'unglue keeps long TLDs');
$check(str_contains((string) file_get_contents($api . '/assets/app/vaak-03.js'), '[contenteditable="true"], .media-model-card, model-viewer'), 'quote cards ignore clicks in the 3D viewer');

// Shell wiring.
$admin = (string) file_get_contents($api . '/ap-admin.php');
$check(str_contains($admin, "admin_static_asset_url('app/vaak-25.js')"), 'shell loads vaak-25.js');
$check(str_contains($admin, 'id="compose-media-input" accept="image/*,video/mp4,video/webm,video/quicktime,audio/*,.glb,model/gltf-binary"'), 'composer accepts .glb');
$front = (string) file_get_contents(dirname($api) . '/vaak/index.php');
$check(str_contains($front, "ap_model_proxy_handle((string) \$_GET['model_file'], \$modelViewerId)"), 'front controller answers ?model_file=');
$js = (string) file_get_contents($api . '/assets/app/vaak-25.js');
$check(!str_contains($js, 'badge.href') && str_contains($js, "createElement('span')"), 'the 3D badge is a label, not a download link');
$check(str_contains($js, "'/api/assets/model-viewer-4.4.0.min.js'") && is_file($api . '/assets/model-viewer-4.4.0.min.js'), 'viewer library is self-hosted');

if ($failures !== []) {
    fwrite(STDERR, "model-media-smoke: " . count($failures) . " of {$checks} checks failed\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "model-media-smoke: {$checks} checks passed\n";
