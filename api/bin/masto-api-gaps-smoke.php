#!/usr/bin/env php
<?php
/**
 * Mastodon API gap routes (api/ap-masto-gaps.php): each route checks a scope,
 * runs before the catch-all `[]`, PATCH multipart bodies parse, and
 * update_credentials changes only the fields the app sent.
 */
declare(strict_types=1);

require __DIR__ . '/migration-reference-functions.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$api = dirname(__DIR__);
$gaps = $api . '/ap-masto-gaps.php';
reference_load($gaps, [
    'ap_masto_gap_parse_multipart',
    'ap_masto_gap_bool',
    'ap_masto_gap_lookup',
    'ap_masto_gap_update_credentials',
]);

// Multipart: text fields, PHP-style nesting, files to temp files.
$b = 'XyZ';
$raw = "--$b\r\nContent-Disposition: form-data; name=\"display_name\"\r\n\r\nNova\r\n"
    . "--$b\r\nContent-Disposition: form-data; name=\"fields_attributes[0][name]\"\r\n\r\nSite\r\n"
    . "--$b\r\nContent-Disposition: form-data; name=\"fields_attributes[0][value]\"\r\n\r\nhttps://example.com\r\n"
    . "--$b\r\nContent-Disposition: form-data; name=\"locked\"\r\n\r\ntrue\r\n"
    . "--$b\r\nContent-Disposition: form-data; name=\"avatar\"; filename=\"a.png\"\r\nContent-Type: image/png\r\n\r\nPNGDATA\r\n"
    . "--$b--\r\n";
$parsed = ap_masto_gap_parse_multipart($raw, $b);
check(($parsed['display_name'] ?? null) === 'Nova', 'text field parsed');
check(($parsed['fields_attributes'][0]['value'] ?? null) === 'https://example.com', 'nested field parsed');
$avatar = $parsed['_files']['avatar'] ?? null;
check(is_array($avatar) && !empty($avatar['_vaak_parsed']) && $avatar['size'] === 7, 'file part kept');
check(is_file((string) $avatar['tmp_name']) && file_get_contents((string) $avatar['tmp_name']) === 'PNGDATA', 'file bytes written');
check(str_starts_with(basename((string) $avatar['tmp_name']), 'vaak-masto-up-'), 'temp name prefix the upload check trusts');

check(ap_masto_gap_bool('true') && ap_masto_gap_bool('1') && ap_masto_gap_bool(true), 'truthy values');
check(!ap_masto_gap_bool('false') && !ap_masto_gap_bool('0') && !ap_masto_gap_bool(null), 'falsy values');

// Lookup refuses malformed input before any database or network work.
foreach (['', '@', 'a b', 'x@y/z', 'javascript:alert(1)', str_repeat('a', 400)] as $bad) {
    check(ap_masto_gap_lookup($bad) === null, 'lookup refuses ' . substr($bad, 0, 20));
}

// update_credentials: partial save keeps name/bio/fields it was not sent.
$GLOBALS['vaak_actor_key'] = 'tester';
$GLOBALS['saved_fields'] = null;
function ap_profile_get(string $k): array
{
    return ['name' => 'Old Name', 'summary' => '<p>Old bio</p>', 'attachment' => [['name' => 'A', 'value' => 'B']]];
}
function ap_profile_save(array $fields, string $k): array
{
    $GLOBALS['saved_fields'] = $fields;
    return ['ok' => true];
}
function ap_profile_store_uploaded_image(array $file, string $kind, bool $parsed = false): array
{
    return ['ok' => $parsed, 'url' => 'https://example.com/' . $kind . '.png'];
}
function ap_publish_profile_update(string $k, bool $bg): array
{
    return ['ok' => true];
}
$res = ap_masto_gap_update_credentials(['bot' => 'true']);
$f = $GLOBALS['saved_fields'];
check(!empty($res['ok']) && $f['name'] === 'Old Name' && $f['summary'] === '<p>Old bio</p>', 'untouched name and bio kept');
check($f['automated'] === true && !array_key_exists('manually_approves', $f), 'only sent toggles change');
check(!array_key_exists('attachment', $f) && !array_key_exists('icon_url', $f), 'fields and avatar left alone');
ap_masto_gap_update_credentials($parsed);
$f = $GLOBALS['saved_fields'];
check($f['name'] === 'Nova' && $f['manually_approves'] === true, 'multipart PATCH applied');
check($f['attachment'] === [['name' => 'Site', 'value' => 'https://example.com']], 'fields_attributes mapped');
check($f['icon_url'] === 'https://example.com/avatar.png', 'avatar stored');

// Every route checks a scope, and the dispatcher reaches them before the catch-all.
$src = (string) file_get_contents($gaps);
$routes = [
    '/source$#' => 'read:statuses',
    '(reblogged_by|favourited_by)$#' => 'read:statuses',
    "'/api/v1/accounts/lookup'" => 'read:accounts',
    "'/api/v1/accounts/update_credentials'" => 'write:accounts',
    '/remove_from_followers$#' => 'write:follows',
    "\$path === '/api/v1/follow_requests' && \$method === 'GET'" => 'read:follows',
    '/(authorize|reject)$#' => 'write:follows',
    "'/api/v1/reports'" => 'write:reports',
    "if (\$method === 'GET') {\n            ap_masto_require_token('read', 'read:blocks'" => 'read:blocks',
    "if (\$method === 'POST' || \$method === 'DELETE') {" => 'write:blocks',
    "'/api/v1/accounts/familiar_followers'" => 'read:follows',
    "/featured_tags$#'" => 'read:accounts',
    '/api/v1/media/(\\d+)$#' => 'write:media',
    "if (\$method === 'GET') {\n            ap_masto_require_token('read', 'read:statuses');\n            if (\$id > 0)" => 'read:statuses',
    "if (\$id > 0 && in_array(\$method, ['DELETE', 'PUT'], true)) {" => 'write:statuses',
];
foreach ($routes as $needle => $scope) {
    $at = strpos($src, $needle);
    check($at !== false, 'route present: ' . $needle);
    check((bool) preg_match('/ap_masto_require_token\(([^;]*)\);/', $src, $m, 0, (int) $at) && str_contains($m[1], "'" . $scope . "'"), $needle . ' needs ' . $scope);
}
$masto = (string) file_get_contents($api . '/ap-mastodon.php');
$gapAt = strpos($masto, 'if (ap_masto_gap_routes($method, $path))');
$catchAt = strpos($masto, '// Catch-all empty arrays');
check($gapAt !== false && $catchAt !== false && $gapAt < $catchAt, 'gap routes run before the catch-all');
check(str_contains($masto, "require_once __DIR__ . '/ap-masto-gaps.php';"), 'gap file loaded');

// Queued posts read as Mastodon ScheduledStatus entities.
reference_load($gaps, ['ap_masto_gap_scheduled_entity']);
$sched = ap_masto_gap_scheduled_entity(['id' => 7, 'scheduled_at' => '2026-12-09T15:00:00+00:00', 'content' => 'later', 'visibility' => 'unlisted', 'spoiler_text' => '', 'sensitive' => 0, 'media_ids_json' => '[]']);
check($sched['id'] === '7' && $sched['scheduled_at'] === '2026-12-09T15:00:00.000Z', 'scheduled id and time');
check($sched['params']['text'] === 'later' && $sched['params']['visibility'] === 'unlisted' && $sched['params']['media_ids'] === null && $sched['media_attachments'] === [], 'scheduled params');
check(str_contains($src, "ap_queue_cancel(\$id, \$ownerId)") && str_contains($src, "status_local_id']) || ap_queue_media_still_referenced("), 'cancel and media delete stay owner and attachment safe');
check(str_contains((string) file_get_contents($api . '/ap-queue.php'), 'function ap_queue_cancel(int $id, ?int $ownerUserId = null)'), 'queue cancel takes the token owner');

echo "masto-api-gaps-smoke ok ({$checks} checks)\n";
