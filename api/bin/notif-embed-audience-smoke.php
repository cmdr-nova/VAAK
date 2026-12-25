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
echo "notif-embed-audience: 7 cases passed\n";
