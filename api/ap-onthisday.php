<?php
/**
 * "On this day": the signed-in account's posts from today's date in earlier
 * years. Painted by the Rust worker (/internal/onthisday/render, see
 * rust/vaak-worker/src/onthisday.rs): `card` for the right rail (loaded after
 * the page by vaak-03.js), `page` for You > On this day.
 */

declare(strict_types=1);

require_once __DIR__ . '/ap-wrapped.php';

/** The worker's HTML for one mode, or null when it can't answer. */
function ap_onthisday_native(int $ownerId, int $tzOffsetMin, string $mode): ?string
{
    if ($ownerId < 1 || !in_array($mode, ['card', 'page'], true) || !function_exists('curl_init')) {
        return null;
    }
    $secret = (string) getenv('VAAK_ADMIN_READ_SECRET');
    if (strlen($secret) < 32) {
        return null;
    }
    $url = (string) (getenv('VAAK_ONTHISDAY_URL') ?: 'http://127.0.0.1:8787/internal/onthisday/render');
    if (function_exists('ap_admin_native_url_allowed') && !ap_admin_native_url_allowed($url, '/internal/onthisday/render')) {
        return null;
    }
    $payload = ['protocol_version' => 1, 'owner_id' => $ownerId, 'tz_offset_min' => $tzOffsetMin, 'mode' => $mode];
    try {
        $body = ap_blog_worker_post($url, json_encode($payload, JSON_THROW_ON_ERROR), $secret, 1048576, 4000);
        if ($body === null) {
            return null;
        }
        $reply = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return null;
    }
    return (is_array($reply) && ($reply['protocol_version'] ?? null) === 1 && is_string($reply['html'] ?? null)) ? $reply['html'] : null;
}
