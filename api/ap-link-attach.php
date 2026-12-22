<?php
/**
 * FEP-8967: send a post's link preview with the post, so receiving servers
 * (Mastodon 4.5+ and others) can show the card without each fetching the
 * page. https://codeberg.org/fediverse/fep/src/branch/main/fep/8967/fep-8967.md
 *
 * Only a stored card is used (link_preview_cards): publishing never waits on
 * the linked site. The composer warms the card while the post is written
 * (?ajax=link_preview_warm), so it is usually there by the time it's sent.
 */

declare(strict_types=1);

/**
 * The FEP-8967 Link attachment for the first link in a post, or null when
 * there is no link or no usable stored card (then a fetch is queued).
 *
 * @return array<string,mixed>|null
 */
function ap_note_link_preview_attachment(string $contentHtml): ?array
{
    if (getenv('VAAK_FEP8967_SEND') === '0') {
        return null;
    }
    if (!function_exists('ap_link_preview_cache_get')) {
        // ap-link-preview.php pulls in ap-db.php. A caller that declared its
        // own ap_db() (declaration-only smokes) has no card store: send none.
        if (function_exists('ap_db') && !in_array(realpath(__DIR__ . '/ap-db.php'), get_included_files(), true)) {
            return null;
        }
        require_once __DIR__ . '/ap-link-preview.php';
    }
    $url = ap_link_preview_extract_url($contentHtml);
    if ($url === null) {
        return null;
    }
    $card = ap_link_preview_cache_get($url);
    if ($card === null) {
        ap_link_preview_warm_async($url);
        return null;
    }
    return ap_link_preview_fep8967_link($url, $card);
}

/**
 * @param array<string,mixed> $card a link_preview_cards row (ap_link_preview_cache_get)
 * @return array<string,mixed>|null
 */
function ap_link_preview_fep8967_link(string $href, array $card): ?array
{
    if (($card['status'] ?? 'ok') !== 'ok' || !str_starts_with(strtolower($href), 'https://')) {
        return null;
    }
    $clean = static function (mixed $v, int $max): string {
        $s = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
        return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
    };
    $title = $clean($card['title'] ?? '', 300);
    if ($title === '') {
        return null;
    }
    $preview = [
        'type' => ($card['type'] ?? '') === 'video' ? 'Video' : 'Article',
        'name' => $title,
    ];
    $summary = $clean($card['description'] ?? '', 500);
    if ($summary !== '') {
        $preview['summary'] = $summary;
    }
    $image = (string) ($card['image'] ?? '');
    if (str_starts_with($image, 'https://') && strlen($image) <= 2000) {
        $preview['image'] = ['type' => 'Image', 'url' => ['type' => 'Link', 'href' => $image]];
    }
    $provider = $clean($card['provider_name'] ?? '', 120);
    $providerUrl = (string) ($card['provider_url'] ?? '');
    if ($provider !== '') {
        $by = ['type' => 'Organization', 'name' => $provider];
        if (str_starts_with($providerUrl, 'https://')) {
            $by['url'] = ['type' => 'Link', 'href' => $providerUrl];
        }
        $preview['attributedTo'] = $by;
    }
    return [
        'type' => 'Link',
        'href' => $href,
        'mediaType' => 'text/html',
        'preview' => $preview,
    ];
}
