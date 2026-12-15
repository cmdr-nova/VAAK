<?php
declare(strict_types=1);
/**
 * Background saves (api/ap-bg-saves.php + api/assets/app/vaak-24.js):
 * failure notices only keep same-origin admin URLs and plain form fields,
 * drop the CSRF token, refuse actions that must not run in the background,
 * and the browser's exclusion list matches the server's. No Redis needed.
 */
require_once dirname(__DIR__) . '/ap-bg-saves.php';

$checks = 0;
function bg_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

$fields = json_encode([['action', 'follow_tag'], ['return_view', 'tags'], ['tag', 'linux'], ['csrf', 'secret']]);
$row = vaak_bg_failure_clean([
    'id' => 'abcdef0123456789abcdef01', 'url' => '?view=tags', 'label' => "Follow\n #linux",
    'error' => 'Could not reach VAAK.', 'attempts' => '5', 'fields' => $fields,
]);
bg_check(is_array($row), 'a normal follow_tag failure is kept');
bg_check($row['action'] === 'follow_tag', 'action read from fields');
bg_check($row['label'] === 'Follow #linux', 'label whitespace folded');
bg_check(!in_array(['csrf', 'secret'], $row['fields'], true), 'csrf token is never stored');
bg_check(count($row['fields']) === 3, 'other fields kept in order');
bg_check($row['attempts'] === 5, 'attempts kept');

bg_check(vaak_bg_url_ok('/vaak/?view=settings&tab=privacy'), '/vaak/? url ok');
bg_check(!vaak_bg_url_ok('https://evil.example/?view=tags'), 'absolute url refused');
bg_check(!vaak_bg_url_ok('//evil.example/?x'), 'protocol-relative url refused');
bg_check(!vaak_bg_url_ok('/api/other.php?x=1'), 'other paths refused');
bg_check(!vaak_bg_url_ok(''), 'empty url refused');

$bad = static fn(array $over): ?array => vaak_bg_failure_clean(array_merge([
    'id' => 'abcdef0123456789abcdef01', 'url' => '?view=tags', 'fields' => $fields,
], $over));
bg_check($bad(['id' => 'x']) === null, 'short id refused');
bg_check($bad(['id' => '../../etc/passwd/aaaa']) === null, 'odd id refused');
bg_check($bad(['fields' => '{"a":1}']) === null, 'fields must be pairs');
bg_check($bad(['fields' => json_encode([['tag', 'x']])]) === null, 'fields need an action');
bg_check($bad(['fields' => json_encode([['action', 'change_password'], ['x', 'y']])]) === null, 'excluded action refused');
bg_check($bad(['fields' => str_repeat('a', VAAK_BG_FAIL_FIELDS_MAX_BYTES + 1)]) === null, 'oversized fields refused');
bg_check($bad(['fields' => json_encode([['action', 'follow_tag'], ['tag', ['nested']]])]) === null, 'non-string values refused');

bg_check(vaak_bg_job_id_ok(str_repeat('a1', 12)), '24-char hex job id ok');
bg_check(!vaak_bg_job_id_ok('a b'), 'spaces refused');

// The browser and the server must agree on what never runs in the background.
$js = (string) file_get_contents(dirname(__DIR__) . '/assets/app/vaak-24.js');
bg_check(preg_match('/const EXCLUDED = new Set\(\[(.*?)\]\);/s', $js, $m) === 1, 'EXCLUDED list found in vaak-24.js');
preg_match_all("/'([a-z0-9_]+)'/", $m[1], $jsNames);
$jsList = $jsNames[1];
$phpList = vaak_bg_excluded_actions();
sort($jsList);
sort($phpList);
bg_check($jsList === $phpList, 'vaak-24.js EXCLUDED matches vaak_bg_excluded_actions()');

$admin = (string) file_get_contents(dirname(__DIR__) . '/ap-admin.php');
bg_check(str_contains($admin, "admin_static_asset_url('app/vaak-24.js')"), 'shell loads vaak-24.js');
bg_check(str_contains($admin, 'vaak_bg_job_claim('), 'POST handler claims background jobs');
bg_check(str_contains($admin, 'vaak_bg_save_answer('), 'background saves answer JSON instead of painting the page');
bg_check(str_contains($js, "new CustomEvent('vaak:bg-saved'"), 'vaak-24.js announces finished saves');
$trendsJs = (string) file_get_contents(dirname(__DIR__) . '/assets/app/vaak-11.js');
bg_check(str_contains($trendsJs, "addEventListener('vaak:bg-saved'"), 'Trending refreshes after a background save, not on submit');
// Excluded actions keep the full page: the helper returns without answering.
ob_start();
vaak_bg_save_answer('change_password', 'x', null);
vaak_bg_save_answer('', 'x', null);
bg_check(ob_get_clean() === '', 'excluded or empty actions get no JSON answer');
$pill = (string) file_get_contents(dirname(__DIR__) . '/assets/app/vaak-22.js');
bg_check(str_contains($pill, 'window.vaakBgEligible(form'), 'Saving… pill skips background saves');

echo "bg-saves-smoke: {$checks} checks ok\n";
