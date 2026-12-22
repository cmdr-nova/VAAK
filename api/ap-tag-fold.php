<?php
declare(strict_types=1);

/**
 * Fold a trailing wall of hashtags into one small "N hashtags" line that
 * opens on tap (a <details>, no script). PHP twin of
 * rust/vaak-worker/src/tag_fold.rs: keep the two in step. Only painting
 * changes; search, followed tags, trends and the Mastodon API keep the text.
 */

const VAAK_TAG_FOLD_MIN = 3;

function vaak_tag_fold(string $html): string
{
    $body = rtrim($html);
    $cut = vaak_tag_fold_tail_start($body);
    if ($cut === null) {
        return $html;
    }
    $count = vaak_tag_fold_count(substr($body, $cut));
    if ($count === null || $count === 0) {
        return $html;
    }
    // A wall often runs over several lines or paragraphs.
    while (($prev = vaak_tag_fold_tail_start(substr($body, 0, $cut))) !== null) {
        $n = vaak_tag_fold_count(substr($body, $prev, $cut - $prev));
        if ($n === null || trim(vaak_tag_fold_visible(substr($body, 0, $prev))) === '') {
            break;
        }
        $count += $n;
        $cut = $prev;
    }
    if ($count < VAAK_TAG_FOLD_MIN) {
        return $html;
    }
    $head = substr($body, 0, $cut);
    if (trim(vaak_tag_fold_visible($head)) === '') {
        return $html;
    }
    $head = vaak_tag_fold_strip_trailing_breaks($head);
    $tail = vaak_tag_fold_strip_leading_breaks(substr($body, $cut));
    if (!str_starts_with($tail, '<p') && str_ends_with($tail, '</p>')) {
        $head .= '</p>';
        $tail = '<p>' . $tail;
    }
    return $head . '<details class="tag-fold"><summary class="tag-fold__summary">' . $count
        . ' hashtags</summary><div class="tag-fold__tags">' . $tail . '</div></details>';
}

/** Where the last paragraph or line starts (never at 0). */
function vaak_tag_fold_tail_start(string $body): ?int
{
    $best = null;
    foreach (['<p>', '<p ', '<br', "\n"] as $needle) {
        $at = strrpos($body, $needle);
        if ($at !== false && $at > 0 && ($best === null || $at > $best)) {
            $best = $at;
        }
    }
    return $best;
}

function vaak_tag_fold_strip_trailing_breaks(string $s): string
{
    while (true) {
        $t = rtrim($s);
        $at = strrpos($t, '<br');
        if ($at === false || !str_ends_with($t, '>')) {
            return $t;
        }
        $rest = substr($t, $at);
        if (str_contains($rest, '</') || substr_count($rest, '>') !== 1) {
            return $t;
        }
        $s = substr($t, 0, $at);
    }
}

function vaak_tag_fold_strip_leading_breaks(string $s): string
{
    while (true) {
        $t = ltrim($s);
        if (!str_starts_with($t, '<br')) {
            return $t;
        }
        $end = strpos($t, '>');
        if ($end === false) {
            return $t;
        }
        $s = substr($t, $end + 1);
    }
}

/** Number of hashtags when the text is only hashtags, else null. */
function vaak_tag_fold_count(string $tail): ?int
{
    $words = preg_split('/\s+/u', trim(vaak_tag_fold_visible($tail)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $n = 0;
    foreach ($words as $word) {
        if (!str_starts_with($word, '#') || !preg_match('/^#[\p{L}\p{N}_#]+$/u', $word)) {
            return null;
        }
        $n += substr_count($word, '#');
    }
    return $n;
}

/** Text outside tags; block tags and breaks split words. */
function vaak_tag_fold_visible(string $html): string
{
    $out = preg_replace('~<\s*/?\s*(?:p|br|div|li)\b[^>]*>~i', ' ', $html) ?? $html;
    $out = preg_replace('~<[^>]*>~', '', $out) ?? $out;
    return str_replace(['&nbsp;', '&#32;'], ' ', $out);
}
