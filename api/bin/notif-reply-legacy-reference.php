<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Claude: reproduce historical stored replies for both regression fixtures.
// Live API replies must never prepend this excerpt to authored content.
function ap_masto_reply_parent_preview(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $single = preg_replace('/\s+/u', ' ', trim($text));
    if (!is_string($single)) $single = preg_replace('/[\r\n\t\v\f ]+/', ' ', trim($text)) ?? '';
    $single = function_exists('mb_substr') ? mb_substr($single, 0, 140) : substr($single, 0, 140);
    // Protect this normalized teaser from the formatter's subsequent entity decode.
    return htmlspecialchars($single, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
