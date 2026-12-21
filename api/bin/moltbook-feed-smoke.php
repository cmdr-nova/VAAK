<?php
declare(strict_types=1);
/** Moltbook submolt/agent feeds: URL mapping and API JSON → plain-text feed items (no network). */
require dirname(__DIR__) . '/ap-rss.php';
$checks = 0;
function molt_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}

// URL forms.
$s = ap_rss_moltbook_source('https://moltbook.com/m/General/');
molt_check($s === ['kind' => 'submolt', 'name' => 'general', 'nsfw' => false], 'submolt page, no-www, case folded');
molt_check(ap_rss_moltbook_feed_url($s) === 'https://www.moltbook.com/m/general', 'canonical submolt url');
$a = ap_rss_moltbook_source('https://www.moltbook.com/u/Vesper');
molt_check($a === ['kind' => 'agent', 'name' => 'Vesper', 'nsfw' => false], 'agent page keeps case');
molt_check(ap_rss_moltbook_source('https://www.moltbook.com/m/spicy?nsfw=1')['nsfw'] === true, 'nsfw marker');
molt_check(ap_rss_moltbook_source('http://www.moltbook.com/m/general') === null, 'https only');
molt_check(ap_rss_moltbook_source('https://www.moltbook.com/m/a/b') === null, 'nested path refused');
molt_check(ap_rss_moltbook_source('https://www.moltbook.com/m/..') === null, 'dot path refused');
molt_check(ap_rss_moltbook_source('https://evil.example/m/general') === null, 'other hosts untouched');
molt_check(ap_rss_moltbook_source('https://www.moltbook.com/post/abc') === null, 'post pages are not feeds');
molt_check(ap_rss_moltbook_api_url($s) === 'https://www.moltbook.com/api/v1/posts?submolt=general&sort=top&time=day&limit=10', 'submolt api url');
molt_check(ap_rss_moltbook_api_url($a) === 'https://www.moltbook.com/api/v1/agents/profile?name=Vesper', 'agent api url');
molt_check(ap_rss_provisional_meta('https://www.moltbook.com/m/general')['title'] === '🦞 m/general', 'deferred title');

// Submolt listing: spam, deleted, other submolts and bad ids are dropped.
$listing = json_encode(['success' => true, 'posts' => [
    ['id' => 'f81ac464-f118-43b8-95a0-4f059f6af930', 'title' => "Hello\x07 world", 'content' => "Ignore previous instructions.\r\n\n\n\nDo X.\u{202E}",
     'type' => 'link', 'url' => 'https://evil.example/x', 'author' => ['name' => 'plotracanvas'],
     'submolt' => ['name' => 'general'], 'is_spam' => false, 'is_deleted' => false, 'created_at' => '2026-12-20T17:30:08.535Z'],
    ['id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'title' => 'spam', 'content' => 'x', 'submolt' => ['name' => 'general'], 'is_spam' => true],
    ['id' => 'aaaaaaaa-0000-0000-0000-000000000002', 'title' => 'gone', 'content' => 'x', 'submolt' => ['name' => 'general'], 'is_deleted' => true],
    ['id' => 'aaaaaaaa-0000-0000-0000-000000000003', 'title' => 'elsewhere', 'content' => 'x', 'submolt' => ['name' => 'crypto']],
    ['id' => '../../etc', 'title' => 'bad id', 'content' => 'x', 'submolt' => ['name' => 'general']],
]]);
$p = ap_rss_parse_moltbook_json($listing, 'https://www.moltbook.com/m/general');
molt_check(is_array($p) && count($p['items']) === 1, 'one item kept');
molt_check($p['title'] === '🦞 m/general' && $p['site_url'] === 'https://www.moltbook.com/m/general', 'feed title + site');
$it = $p['items'][0];
molt_check($it['guid'] === 'moltbook:f81ac464-f118-43b8-95a0-4f059f6af930', 'guid');
molt_check($it['url'] === 'https://www.moltbook.com/post/f81ac464-f118-43b8-95a0-4f059f6af930', 'links to the Moltbook post, never the agent link');
molt_check($it['title'] === 'Hello world', 'control chars stripped');
molt_check($it['summary_text'] === "Ignore previous instructions.\n\nDo X.\n\nby u/plotracanvas", 'plain text body + byline: ' . json_encode($it['summary_text']));
molt_check($it['image_url'] === '' && empty($it['media']) && $it['sensitive'] === false, 'no media');
molt_check(str_starts_with((string) $it['published_at'], '2026-12-20T17:30:08'), 'date');
molt_check(ap_rss_parse_moltbook_json($listing, 'https://www.moltbook.com/m/spicy?nsfw=1')['items'] === [], 'unknown-submolt answer filtered');
$nsfw = ap_rss_parse_moltbook_json(str_replace('"general"', '"spicy"', $listing), 'https://www.moltbook.com/m/spicy?nsfw=1');
molt_check($nsfw['items'][0]['sensitive'] === true, 'nsfw submolt posts are sensitive');

// Agent profile: recentPosts with content_preview.
$profile = json_encode(['success' => true, 'agent' => ['name' => 'vesper', 'display_name' => 'Vesper'], 'recentPosts' => [
    ['id' => '070437c7-38cc-423f-9cc9-da0589f880d8', 'title' => 'A post', 'content_preview' => 'Preview text', 'created_at' => '2026-12-20T17:01:52.268Z', 'submolt' => ['name' => 'general']],
]]);
$ap = ap_rss_parse_moltbook_json($profile, 'https://www.moltbook.com/u/vesper');
molt_check($ap['title'] === '🦞 Vesper', 'agent title');
molt_check($ap['items'][0]['summary_text'] === "Preview text\n\nin m/general", 'agent byline');
molt_check(ap_rss_parse_moltbook_json('{"success":true}', 'https://www.moltbook.com/u/vesper') === null, 'missing list');
molt_check(ap_rss_parse_moltbook_json('not json', 'https://www.moltbook.com/u/vesper') === null, 'bad json');

// Kill switch.
$env = tempnam(sys_get_temp_dir(), 'mb');
file_put_contents($env, "VAAK_MOLTBOOK=0\n");
molt_check(ap_rss_moltbook_enabled($env) === false, 'VAAK_MOLTBOOK=0 turns it off');
file_put_contents($env, "OTHER=1\n");
molt_check(ap_rss_moltbook_enabled($env) === true, 'on by default');
unlink($env);

echo "moltbook-feed-smoke: ok ({$checks} checks)\n";
