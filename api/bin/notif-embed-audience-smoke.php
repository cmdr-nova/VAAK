<?php
declare(strict_types=1);

// Use the canonical PHP painter and the isolated SQLite card fixture.
putenv('VAAK_LIBRARY_NATIVE_RENDER=0');
ob_start();
require __DIR__ . '/migration-card-reference-capture.php';
ob_end_clean();

$audiences = [
    'public' => 'Public',
    'unlisted' => 'Silent public',
    'private' => 'Followers-only',
    'local' => 'Local only',
    'direct' => 'Direct',
    'bluesky' => 'Public',
    'rss' => null,
];
foreach ($audiences as $kind => $label) {
    $nested = array_replace($cases['plain'], match ($kind) {
        'rss' => ['source' => 'rss', 'vaak_rss_item_id' => 11, 'id' => 'rss:11', 'uri' => 'rss:11'],
        'bluesky' => ['source' => 'bluesky', 'uri' => 'at://did:plc:fixture/app.bsky.feed.post/abc123'],
        default => ['visibility' => $kind],
    });
    ob_start();
    admin_render_masto_status_card($nested, [], 'notifications', false, true, true);
    $html = ob_get_clean();
    if (!str_contains($html, 'tweet-embed-nohd')
        || substr_count($html, 'tweet-embed-chips') !== ($label === null ? 0 : 1)
        || ($label !== null && !str_contains($html, 'title="Audience">' . $label . '</span>'))) {
        throw new RuntimeException("Unexpected nested card audience for $kind");
    }
}
// Force the PHP fallback and record any attempt to persist rendered HTML.
$GLOBALS['admin_notif_inline_cards'] = true;
$GLOBALS['embed_store'] = new class {
    public int $writes = 0;
    public function setex(string $key, int $ttl, string $value): bool {
        if (str_starts_with($key, 'vaak:notif-embed:')) $this->writes++;
        return true;
    }
};
if (!function_exists('ap_redis_client')) {
    function ap_redis_client(string $purpose): object { return $GLOBALS['embed_store']; }
}
$render = static function (array $status): string {
    ob_start();
    $handled = admin_notif_try_embed_status_card($status, [], true);
    $html = (string) ob_get_clean();
    if (!$handled) throw new RuntimeException('nested card was not handled');
    return $html;
};
$card = $cases['plain'];
$first = $render($card);
if ($first === '' || $render($card) !== $first || empty($GLOBALS['admin_notif_embed_cache_stats']['hit_memo'])) {
    throw new RuntimeException('expected request-local reuse');
}
$GLOBALS['ap_visibility_audience_memo'][0][$card['uri']] = ['ready' => true, 'local_missing' => true];
if ($render($card) !== '') throw new RuntimeException('withdrawn card leaked from the memo');
if ($GLOBALS['embed_store']->writes !== 0) throw new RuntimeException('unexpected shared HTML write');
echo "notif-embed-audience: 7 audience cases plus reuse, withdrawal and Redis checks passed\n";
