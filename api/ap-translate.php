<?php
/**
 * Translate a post through the Rust worker's /internal/translate
 * (rust/vaak-worker/src/translate.rs), with the caller's own AI endpoint:
 * the API key, base URL and model they set for AI alt text (Settings >
 * Profile > AI settings). A local model such as Shana works as well as a
 * hosted one. VAAK has no shared key: people without AI settings don't get
 * the Translate action. VAAK_TRANSLATE=0 turns translation off for everyone.
 */

declare(strict_types=1);

require_once __DIR__ . '/ap-blog.php';
require_once __DIR__ . '/ap-auth.php';

function ap_translate_enabled(): bool
{
    return getenv('VAAK_TRANSLATE') !== '0';
}

/**
 * The account's AI endpoint, or null when it has no API key saved.
 *
 * @return array{api_root:string,api_key:string,model:string}|null
 */
function ap_translate_user_endpoint(int $ownerId): ?array
{
    if ($ownerId < 1 || !function_exists('ap_auth_user_by_id')) {
        return null;
    }
    $user = ap_auth_user_by_id($ownerId);
    if (!is_array($user)) {
        return null;
    }
    $key = ap_auth_user_get_xai_key($user);
    if (!is_string($key) || $key === '') {
        return null;
    }
    $root = rtrim(trim((string) ($user['ai_api_root'] ?? '')), '/');
    return [
        'api_root' => $root !== '' ? $root : 'https://api.openai.com/v1',
        'api_key' => $key,
        'model' => trim((string) ($user['ai_model'] ?? '')),
    ];
}

/** True when this account can translate (feature on and AI settings saved). */
function ap_translate_available(int $ownerId): bool
{
    return ap_translate_enabled() && ap_translate_user_endpoint($ownerId) !== null;
}

/**
 * @return array{ok:bool,text?:string,target?:string,reason?:string}
 */
function ap_translate_text(int $ownerId, string $text, string $target): array
{
    $text = trim($text);
    if (!ap_translate_enabled() || $ownerId < 1) {
        return ['ok' => false, 'reason' => 'off'];
    }
    if ($text === '' || mb_strlen($text) > 4000) {
        return ['ok' => false, 'reason' => 'too_long'];
    }
    if (!preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,4})?$/', $target)) {
        $target = 'en';
    }
    $secret = (string) getenv('VAAK_ADMIN_READ_SECRET');
    if (strlen($secret) < 32) {
        return ['ok' => false, 'reason' => 'unavailable'];
    }
    $endpoint = ap_translate_user_endpoint($ownerId);
    if ($endpoint === null) {
        return ['ok' => false, 'reason' => 'no_endpoint'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'reason' => 'unavailable'];
    }
    $url = (string) (getenv('VAAK_TRANSLATE_URL') ?: 'http://127.0.0.1:8787/internal/translate');
    if (function_exists('ap_admin_native_url_allowed') && !ap_admin_native_url_allowed($url, '/internal/translate')) {
        return ['ok' => false, 'reason' => 'unavailable'];
    }
    try {
        $payload = json_encode([
            'protocol_version' => 1, 'owner_id' => $ownerId, 'text' => $text, 'target' => $target,
        ] + $endpoint, JSON_THROW_ON_ERROR);
        // The model can take a while; the worker gives up first (30 s default).
        $body = ap_blog_worker_post($url, $payload, $secret, 262144, 65000);
        $reply = $body === null ? null : json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $reply = null;
    }
    if (!is_array($reply) || ($reply['protocol_version'] ?? null) !== 1) {
        return ['ok' => false, 'reason' => 'unavailable'];
    }
    if (!empty($reply['ok']) && is_string($reply['text'] ?? null)) {
        return ['ok' => true, 'text' => $reply['text'], 'target' => (string) ($reply['target'] ?? $target)];
    }
    $reason = (string) ($reply['reason'] ?? 'unavailable');
    return ['ok' => false, 'reason' => in_array($reason, ['off', 'no_endpoint', 'rate_limited', 'unavailable'], true) ? $reason : 'unavailable'];
}

/** Post HTML to the plain text a model translates (paragraphs and breaks kept). */
function ap_translate_plain_from_html(string $html): string
{
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
    $html = preg_replace('#</p>\s*<p[^>]*>#i', "\n\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
}

/** Plain text back to simple post HTML for Mastodon clients. */
function ap_translate_html_from_plain(string $text): string
{
    $out = [];
    foreach (preg_split("/\n{2,}/", trim($text)) ?: [] as $para) {
        $out[] = '<p>' . nl2br(htmlspecialchars($para, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false) . '</p>';
    }
    return implode('', $out);
}
