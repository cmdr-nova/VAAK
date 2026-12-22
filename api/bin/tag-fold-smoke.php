<?php
declare(strict_types=1);
// Same cases as rust/vaak-worker/src/tag_fold.rs tests.
require_once __DIR__ . '/../ap-tag-fold.php';

$fail = 0;
$check = static function (string $name, bool $ok, string $out = '') use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : "\n     " . $out) . "\n";
    if (!$ok) { $fail++; }
};
$tag = '<a href="?view=search&amp;q=%23cats" class="mention hashtag">#<span>cats</span></a>';

$out = vaak_tag_fold("<p>My cat sat on a laptop.</p><p>$tag #dogs #pets #caturday</p>");
$check('trailing paragraph', str_starts_with($out, '<p>My cat sat on a laptop.</p><details class="tag-fold">') && str_contains($out, '>4 hashtags</summary>') && str_ends_with($out, '</p></div></details>'), $out);

$out = vaak_tag_fold('<p>Sunset over the bay<br><br>#photo #sunset #sea</p>');
$check('last line after break', $out === '<p>Sunset over the bay</p><details class="tag-fold"><summary class="tag-fold__summary">3 hashtags</summary><div class="tag-fold__tags"><p>#photo #sunset #sea</p></div></details>', $out);

$out = vaak_tag_fold("New track is out!\n\n#music #synthwave #newmusic #indie\n");
$check('plain text', str_starts_with($out, 'New track is out!<details') && str_contains($out, '>4 hashtags<'), $out);

foreach ([
    '<p>Hello</p><p>#one #two</p>',
    '<p>Hello</p><p>#one #two and some words</p>',
    '<p>#one #two #three #four</p>',
    '#one #two #three',
    'Just text, no tags at all.',
    '<p>Ends with a link</p><p><a href="https://x.test">x.test</a></p>',
    '<p>#a #b</p><p>#c #d</p>',
] as $html) {
    $check('unchanged: ' . $html, vaak_tag_fold($html) === $html, vaak_tag_fold($html));
}

$out = vaak_tag_fold("Look\n#a#b #c");
$check('tags without spaces', str_contains($out, '>3 hashtags<'), $out);

$out = vaak_tag_fold("<p>Hello world</p><p style=\"margin-top:0.45em\">$tag #b #c</p>");
$check('paragraph with attributes', str_starts_with($out, '<p>Hello world</p><details class="tag-fold">') && str_contains($out, '>3 hashtags<'), $out);

$out = vaak_tag_fold('<p>Hello world</p><p style="x">#a #b<br>#c #d</p>');
$check('wall over lines', str_starts_with($out, '<p>Hello world</p><details') && str_contains($out, '>4 hashtags<') && str_contains($out, '#a #b<br>#c #d</p></div>'), $out);

$out = vaak_tag_fold('<p>Hello world<br>#a #b</p><p>#c #d</p>');
$check('wall over paragraphs', $out === '<p>Hello world</p><details class="tag-fold"><summary class="tag-fold__summary">4 hashtags</summary><div class="tag-fold__tags"><p>#a #b</p><p>#c #d</p></div></details>', $out);

$out = vaak_tag_fold("Hello\n\n#a #b\n\n#c");
$check('blank line inside wall', str_starts_with($out, 'Hello<details') && str_contains($out, '>3 hashtags<'), $out);

$out = vaak_tag_fold("Grüße\n#café #日本 #ok_1");
$check('unicode tags', str_contains($out, '>3 hashtags<'), $out);

echo $fail === 0 ? "PASS tag-fold-smoke\n" : "FAIL tag-fold-smoke ($fail)\n";
exit($fail === 0 ? 0 : 1);
