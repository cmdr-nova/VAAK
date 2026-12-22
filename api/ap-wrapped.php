<?php
/**
 * VAAK Wrapped: the signed-in account's year in review.
 *
 * The page is painted by the Rust worker (/internal/wrapped/render, see
 * rust/vaak-worker/src/wrapped.rs). PHP only passes the owner, the year and
 * the browser's UTC offset (cookie vaak_tz, set by vaak-03.js), and shows a
 * short notice when the worker can't answer.
 */

declare(strict_types=1);

require_once __DIR__ . '/ap-blog.php';

/** The year the page shows: ?year= when it is a sane one, else the current year. */
function ap_wrapped_year(mixed $raw, int $nowYear): int
{
    $y = is_string($raw) && preg_match('/^\d{4}$/', $raw) ? (int) $raw : 0;
    return ($y >= 2018 && $y <= $nowYear) ? $y : $nowYear;
}

/** Browser offset in minutes (JavaScript getTimezoneOffset), 0 when unknown. */
function ap_wrapped_tz_offset(mixed $raw): int
{
    if (!is_string($raw) || !preg_match('/^-?\d{1,4}$/', $raw)) {
        return 0;
    }
    $n = (int) $raw;
    return abs($n) <= 14 * 60 ? $n : 0;
}

/** The Wrapped page body from the worker, or null when it can't paint one. */
function ap_wrapped_native_page(int $ownerId, int $year, int $tzOffsetMin): ?string
{
    if ($ownerId < 1 || !function_exists('curl_init')) {
        return null;
    }
    $secret = (string) getenv('VAAK_ADMIN_READ_SECRET');
    if (strlen($secret) < 32) {
        return null;
    }
    $url = (string) (getenv('VAAK_WRAPPED_URL') ?: 'http://127.0.0.1:8787/internal/wrapped/render');
    if (function_exists('ap_admin_native_url_allowed') && !ap_admin_native_url_allowed($url, '/internal/wrapped/render')) {
        return null;
    }
    $payload = [
        'protocol_version' => 1,
        'owner_id' => $ownerId,
        'year' => $year,
        'tz_offset_min' => $tzOffsetMin,
    ];
    try {
        $body = ap_blog_worker_post($url, json_encode($payload, JSON_THROW_ON_ERROR), $secret, 2097152, 9000);
        if ($body === null) {
            return null;
        }
        $reply = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return null;
    }
    return (is_array($reply) && ($reply['protocol_version'] ?? null) === 1 && is_string($reply['html'] ?? null)) ? $reply['html'] : null;
}
