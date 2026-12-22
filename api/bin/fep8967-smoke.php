<?php
/**
 * FEP-8967 outbound link previews (api/ap-link-attach.php): the Link
 * attachment built from a stored card. No database needed.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/ap-link-preview.php';
require_once dirname(__DIR__) . '/ap-link-attach.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "fep8967: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

$card = [
    'url' => 'https://news.example/story',
    'title' => "  Big <b>news</b> &amp; more\n today ",
    'description' => 'What happened, in short.',
    'image' => 'https://news.example/cover.jpg',
    'provider_name' => 'News Example',
    'provider_url' => 'https://news.example/',
    'type' => 'link',
    'status' => 'ok',
];
$link = ap_link_preview_fep8967_link('https://news.example/story', $card);
$check(is_array($link), 'a stored card makes a Link');
$check(($link['type'] ?? '') === 'Link' && ($link['href'] ?? '') === 'https://news.example/story', 'Link type and href');
$check(!isset($link['url']), 'no url key, so media parsers skip it');
$check(($link['mediaType'] ?? '') === 'text/html', 'text/html, which Mastodon does not treat as media');
$check(($link['preview']['type'] ?? '') === 'Article', 'preview is an Article');
$check(($link['preview']['name'] ?? '') === 'Big news & more today', 'title is plain text: ' . json_encode($link['preview']['name'] ?? null));
$check(($link['preview']['summary'] ?? '') === 'What happened, in short.', 'summary');
$check(($link['preview']['image']['url']['href'] ?? '') === 'https://news.example/cover.jpg', 'image link');
$check(($link['preview']['attributedTo']['name'] ?? '') === 'News Example', 'provider');

$check(ap_link_preview_fep8967_link('https://news.example/story', ['status' => 'failed'] + $card) === null, 'failed fetch sends nothing');
$check(ap_link_preview_fep8967_link('https://news.example/story', ['title' => ''] + $card) === null, 'no title sends nothing');
$check(ap_link_preview_fep8967_link('http://news.example/story', $card) === null, 'http links send nothing');
$noImg = ap_link_preview_fep8967_link('https://news.example/story', ['image' => 'http://x/y.jpg', 'provider_url' => 'javascript:x'] + $card);
$check(!isset($noImg['preview']['image']) && !isset($noImg['preview']['attributedTo']['url']), 'only https image and provider links');
$check(ap_link_preview_fep8967_link('https://v.example/1', ['type' => 'video'] + $card)['preview']['type'] === 'Video', 'video cards are Video');

$media = ap_extract_media_urls(['attachment' => [$link]]);
$check($media === [], 'VAAK\'s own media parser ignores the Link');

putenv('VAAK_FEP8967_SEND=0');
$check(ap_note_link_preview_attachment('<p>https://news.example/story</p>') === null, 'VAAK_FEP8967_SEND=0 turns it off');

echo "fep8967: PASS ({$n} checks)\n";
