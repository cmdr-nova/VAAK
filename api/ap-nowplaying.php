<?php
/**
 * Composer "Now playing" button: what the signed-in account is listening to
 * on ListenBrainz, as text to drop into a post. The Rust worker looks it up
 * (/internal/nowplaying/compose, rust/vaak-worker/src/nowplaying.rs), live
 * with the stored profile snapshot as fallback.
 */

declare(strict_types=1);

require_once __DIR__ . '/ap-blog.php';

/**
 * @return array{ok:bool,text?:string,reason?:string}|null null when the worker can't answer
 */
function ap_nowplaying_compose(int $ownerId): ?array
{
    if ($ownerId < 1 || !function_exists('curl_init')) {
        return null;
    }
    $secret = (string) getenv('VAAK_ADMIN_READ_SECRET');
    if (strlen($secret) < 32) {
        return null;
    }
    $url = (string) (getenv('VAAK_NOWPLAYING_URL') ?: 'http://127.0.0.1:8787/internal/nowplaying/compose');
    if (function_exists('ap_admin_native_url_allowed') && !ap_admin_native_url_allowed($url, '/internal/nowplaying/compose')) {
        return null;
    }
    try {
        $body = ap_blog_worker_post($url, json_encode(['protocol_version' => 1, 'owner_id' => $ownerId], JSON_THROW_ON_ERROR), $secret, 65536, 7000);
        if ($body === null) {
            return null;
        }
        $reply = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($reply) || ($reply['protocol_version'] ?? null) !== 1) {
        return null;
    }
    if (!empty($reply['ok']) && is_string($reply['text'] ?? null) && $reply['text'] !== '') {
        return ['ok' => true, 'text' => mb_substr($reply['text'], 0, 600)];
    }
    $reason = (string) ($reply['reason'] ?? 'nothing');
    return ['ok' => false, 'reason' => in_array($reason, ['not_linked', 'nothing'], true) ? $reason : 'nothing'];
}
