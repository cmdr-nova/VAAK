<?php
declare(strict_types=1);
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_xrpc','ap_bsky_parse_rate_limit_headers']);
const AP_BSKY_CONNECT_TIMEOUT = 2;
const AP_BSKY_DEFAULT_TIMEOUT = 6;
function ap_bsky_budget_exceeded(): bool { return false; }
function ap_bsky_effective_timeout($timeout) { return $timeout; }
function ap_net_host_is_public($host): bool { return true; }
function vaak_user_agent($name): string { return 'local fixture'; }
function ap_net_curl_exec($ch, $url, ...$args) {
    $GLOBALS['url'] = $url;
    return false; // Stop at the transport boundary.
}
$uris = ['at://did:plc:a/app.bsky.feed.post/a', 'at://did:plc:b/app.bsky.feed.post/b'];
foreach ([$uris, $uris[0]] as $input) {
    ap_bsky_xrpc('https://public.test','app.bsky.feed.getPosts','GET',['uris'=>$input]);
    $expected = implode('&',array_map(static fn ($u) => 'uris='.rawurlencode($u),(array)$input));
    if (parse_url($url,PHP_URL_QUERY)!==$expected) throw new RuntimeException('Invalid URI encoding');
}
echo "getPosts URL encoding PASS\n";
