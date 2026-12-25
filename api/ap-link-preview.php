<?php
/**
 * Open Graph / YouTube link preview cards (cached).
 * Used by Mastodon Status.card, admin UI, AP note HTML, homepage.
 */
declare(strict_types=1);

require_once __DIR__ . '/ap-db.php';

/**
 * Normalize and extract the first eligible https URL from plain text or HTML.
 */
function ap_link_preview_extract_url(string $textOrHtml, bool $skipLocalNotes = true): ?string
{
    $urls = ap_link_preview_extract_all_urls($textOrHtml, $skipLocalNotes);
    return $urls[0] ?? null;
}

/**
 * All eligible https URLs from plain text or HTML (deduped, normalized).
 *
 * @return list<string>
 */
function ap_link_preview_extract_all_urls(string $textOrHtml, bool $skipLocalNotes = true): array
{
    $plain = trim(html_entity_decode(strip_tags($textOrHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($plain === '') {
        return [];
    }
    if (!preg_match_all('#https://[^\s<>"\']+#iu', $plain, $m)) {
        return [];
    }
    $localPrefix = 'https://mkultra.monster/users/cmdr_nova/notes/';
    $out = [];
    $seen = [];
    foreach ($m[0] as $raw) {
        // Keep only ASCII URL characters (drops trailing emoji / smart punctuation)
        $url = (string) $raw;
        if (preg_match('#^(https://[\x21-\x7E]+)#', $url, $um)) {
            $url = $um[1];
        }
        $url = rtrim($url, '.,);]!?\'"');
        // Split glued absolute URLs (e.g. article URL + http://techmeme.com/… in one token)
        if (preg_match('#^(https://.+?)(?=https?://)#i', $url, $cut)) {
            $url = $cut[1];
        }
        $url = rtrim($url, '.,);]!?\'"/');
        if (!str_starts_with(strtolower($url), 'https://')) {
            continue;
        }
        if ($skipLocalNotes && str_starts_with($url, $localPrefix)) {
            continue;
        }
        // Skip obvious direct media files (attachments already shown)
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        if (preg_match('/\.(jpe?g|png|gif|webp|mp4|webm|mov|m4v|mp3|ogg|wav|pdf|glb|gltf)(\?|$)/', $path)) {
            continue;
        }
        $norm = ap_link_preview_canonicalize_url(ap_link_preview_normalize_url($url));
        if ($norm === '' || isset($seen[$norm])) {
            continue;
        }
        // Reject hosts with non-DNS junk (belt-and-suspenders after emoji strip)
        $host = (string) (parse_url($norm, PHP_URL_HOST) ?: '');
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/i', $host)) {
            continue;
        }
        $seen[$norm] = true;
        $out[] = $norm;
    }
    return $out;
}

function ap_link_preview_normalize_url(string $url): string
{
    $url = trim($url);
    // Glued second absolute URL (article + tracker) → keep the first
    if (preg_match('#^(https?://.+?)(?=https?://)#i', $url, $cut)) {
        $url = rtrim($cut[1], '.,);]!?\'"/');
    }
    // Expand youtu.be → watch URL for consistent cache keys
    if (preg_match('~^https?://(?:www\.)?youtu\.be/([A-Za-z0-9_-]{6,})~i', $url, $m)) {
        return 'https://www.youtube.com/watch?v=' . $m[1];
    }
    if (preg_match('~^https?://(?:www\.)?youtube\.com/shorts/([A-Za-z0-9_-]{6,})~i', $url, $m)) {
        return 'https://www.youtube.com/watch?v=' . $m[1];
    }
    if (preg_match('~^https?://(?:www\.)?youtube\.com/watch\?([^#]+)~i', $url, $m)) {
        parse_str($m[1], $q);
        if (!empty($q['v']) && is_string($q['v'])) {
            return 'https://www.youtube.com/watch?v=' . $q['v'];
        }
    }
    return $url;
}

/**
 * Strip tracking params / fragments so the same article collapses in trends.
 */
function ap_link_preview_canonicalize_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return $url;
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    if (str_starts_with($host, 'www.')) {
        $host = substr($host, 4);
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '/' && str_ends_with($path, '/')) {
        $path = rtrim($path, '/');
    }
    $query = '';
    if (!empty($parts['query']) && is_string($parts['query'])) {
        parse_str($parts['query'], $q);
        if (is_array($q)) {
            foreach (array_keys($q) as $k) {
                $lk = strtolower((string) $k);
                if (str_starts_with($lk, 'utm_') || in_array($lk, ['fbclid', 'gclid', 'mc_cid', 'mc_eid', 'ref', 'ref_src'], true)) {
                    unset($q[$k]);
                }
            }
            if ($q) {
                ksort($q);
                $query = '?' . http_build_query($q);
            }
        }
    }
    return $scheme . '://' . $host . $path . $query;
}

function ap_link_preview_youtube_id(string $url): ?string
{
    $url = ap_link_preview_normalize_url($url);
    if (preg_match('~^https://www\.youtube\.com/watch\?v=([A-Za-z0-9_-]{6,})~', $url, $m)) {
        return $m[1];
    }
    return null;
}

/** Build a useful YouTube card without waiting on oEmbed. */
function ap_link_preview_youtube_fallback(string $url): ?array
{
    $id = ap_link_preview_youtube_id($url);
    if ($id === null) {
        return null;
    }
    return [
        'url' => 'https://www.youtube.com/watch?v=' . $id,
        'title' => 'YouTube video',
        'description' => null,
        'image' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
        'provider_name' => 'YouTube',
        'provider_url' => 'https://www.youtube.com/',
        'type' => 'video',
        'status' => 'ok',
    ];
}

/**
 * SSRF-safe URL check (scheme + host resolution).
 */
function ap_link_preview_url_allowed(string $url): bool
{
    if (!str_starts_with(strtolower($url), 'https://') && !str_starts_with(strtolower($url), 'http://')) {
        return false;
    }
    if (strlen($url) > 2000) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !is_string($parts['host'])) {
        return false;
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    if ($port !== null && $port !== 80 && $port !== 443) {
        return false;
    }
    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return false;
    }
    // Every A and AAAA answer must be public; unresolvable hosts are refused.
    return ap_net_host_is_public(strtolower($parts['host']));
}

/**
 * @return array{url:string,title:?string,description:?string,image:?string,provider_name:?string,provider_url:?string,type:string,status:string}|null
 */
function ap_link_preview_cache_get(string $url): ?array
{
    $url = ap_link_preview_normalize_url($url);
    try {
        $st = ap_db()->prepare('SELECT * FROM link_preview_cards WHERE url = ?');
        $st->execute([$url]);
        $row = $st->fetch();
        if (!is_array($row)) {
            return null;
        }
        $exp = (string) ($row['expires_at'] ?? '');
        if ($exp !== '' && strtotime($exp) !== false && strtotime($exp) < time()) {
            return null; // expired → refetch
        }
        return [
            'url' => (string) $row['url'],
            'title' => $row['title'] !== null ? (string) $row['title'] : null,
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'image' => $row['image'] !== null ? (string) $row['image'] : null,
            'provider_name' => $row['provider_name'] !== null ? (string) $row['provider_name'] : null,
            'provider_url' => $row['provider_url'] !== null ? (string) $row['provider_url'] : null,
            'type' => (string) ($row['type'] ?? 'link'),
            'status' => (string) ($row['status'] ?? 'ok'),
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * @param array{url:string,title?:?string,description?:?string,image?:?string,provider_name?:?string,provider_url?:?string,type?:string,status?:string} $card
 */
function ap_link_preview_cache_put(array $card, int $ttlSeconds): void
{
    $url = ap_link_preview_normalize_url((string) ($card['url'] ?? ''));
    if ($url === '') {
        return;
    }
    $now = ap_db_now();
    $expires = gmdate('c', time() + max(60, $ttlSeconds));
    try {
        ap_db()->prepare(
            'INSERT INTO link_preview_cards
             (url, title, description, image, provider_name, provider_url, type, status, fetched_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(url) DO UPDATE SET
               title = excluded.title,
               description = excluded.description,
               image = excluded.image,
               provider_name = excluded.provider_name,
               provider_url = excluded.provider_url,
               type = excluded.type,
               status = excluded.status,
               fetched_at = excluded.fetched_at,
               expires_at = excluded.expires_at'
        )->execute([
            $url,
            isset($card['title']) ? mb_substr((string) $card['title'], 0, 500) : null,
            isset($card['description']) ? mb_substr((string) $card['description'], 0, 1000) : null,
            isset($card['image']) ? mb_substr((string) $card['image'], 0, 800) : null,
            isset($card['provider_name']) ? mb_substr((string) $card['provider_name'], 0, 200) : null,
            isset($card['provider_url']) ? mb_substr((string) $card['provider_url'], 0, 400) : null,
            (string) ($card['type'] ?? 'link'),
            (string) ($card['status'] ?? 'ok'),
            $now,
            $expires,
        ]);
    } catch (Throwable $e) {
        // ignore cache write failures
    }
}

/**
 * Resolve a redirect Location against the current request URL.
 */
function ap_link_preview_resolve_redirect(string $fromUrl, string $location): ?string
{
    $location = trim($location);
    if ($location === '') {
        return null;
    }
    if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
        $next = $location;
    } elseif (str_starts_with($location, '//')) {
        $scheme = parse_url($fromUrl, PHP_URL_SCHEME) ?: 'https';
        $next = $scheme . ':' . $location;
    } else {
        $parts = parse_url($fromUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? (':' . $parts['port']) : '');
        if (str_starts_with($location, '/')) {
            $next = $origin . $location;
        } else {
            $path = (string) ($parts['path'] ?? '/');
            $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
            $next = $origin . $dir . $location;
        }
    }
    $next = ap_link_preview_normalize_url($next);
    if ($next === '' || !ap_link_preview_url_allowed($next)) {
        return null;
    }
    return $next;
}

/**
 * Human title guess from a URL path slug when OG fetch is blocked/unavailable.
 * e.g. /story/meta-failed-to-catch-… → "Meta Failed To Catch…"
 */
function ap_link_preview_title_from_url(string $url): ?string
{
    $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
    $path = rawurldecode($path);
    $segments = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
    if (!$segments) {
        return null;
    }
    // Prefer the last meaningful segment (article slug), skip boring tails.
    $skip = ['index.html', 'index.htm', 'amp', 'amp.html'];
    $slug = '';
    for ($i = count($segments) - 1; $i >= 0; $i--) {
        $cand = strtolower($segments[$i]);
        if (in_array($cand, $skip, true) || preg_match('/^\d+$/', $cand)) {
            continue;
        }
        $slug = $segments[$i];
        break;
    }
    if ($slug === '') {
        return null;
    }
    $slug = preg_replace('/\.(html?|php|aspx?)$/i', '', $slug) ?? $slug;
    $slug = str_replace(['-', '_', '+'], ' ', $slug);
    $slug = preg_replace('/\s+/', ' ', trim($slug)) ?? '';
    if (strlen($slug) < 8) {
        return null;
    }
    // Title-case lightly; keep short all-caps tokens (DHS, AI, LGBTQ).
    $words = explode(' ', $slug);
    $out = [];
    foreach ($words as $w) {
        if ($w === '') {
            continue;
        }
        if (strlen($w) <= 4 && strtoupper($w) === $w) {
            $out[] = $w;
        } else {
            $out[] = mb_strtoupper(mb_substr($w, 0, 1)) . mb_strtolower(mb_substr($w, 1));
        }
    }
    $title = implode(' ', $out);
    if (mb_strlen($title) > 120) {
        $title = mb_substr($title, 0, 117) . '…';
    }
    return $title !== '' ? $title : null;
}

function ap_link_preview_http_get(string $url, int $timeoutSec = 4, int $maxBytes = 524288): ?string
{
    if (!ap_link_preview_url_allowed($url)) {
        return null;
    }
    // Manual redirects only — each Location is SSRF-checked (never CURLOPT_FOLLOWLOCATION).
    $current = ap_link_preview_normalize_url($url);
    $maxHops = 5;
    for ($hop = 0; $hop <= $maxHops; $hop++) {
        if ($current === '' || !ap_link_preview_url_allowed($current)) {
            return null;
        }
        $providerHost = strtolower((string) (parse_url($current, PHP_URL_HOST) ?: ''));
        $providerCircuit = $providerHost !== '' ? 'preview:' . $providerHost : '';
        if ($providerCircuit !== '' && function_exists('ap_provider_circuit_allow')
            && !ap_provider_circuit_allow($providerCircuit)) {
            return null;
        }
        $ch = curl_init($current);
        if ($ch === false) {
            if ($providerCircuit !== '' && function_exists('ap_provider_circuit_failure')) {
                ap_provider_circuit_failure($providerCircuit);
            }
            return null;
        }
        $buf = '';
        $headers = '';
        $previewStarted = microtime(true);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$headers): int {
                $headers .= $header;
                return strlen($header);
            },
            CURLOPT_CONNECTTIMEOUT => min(4, $timeoutSec),
            CURLOPT_TIMEOUT => $timeoutSec,
            // Identifiable, but browser-compatible enough to clear soft bot walls.
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; mkultra.monster-link-preview/1.1; +https://mkultra.monster)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buf, $maxBytes): int {
                $buf .= $data;
                if (strlen($buf) > $maxBytes) {
                    return 0; // abort
                }
                return strlen($data);
            },
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8',
                'Accept-Language: en-US,en;q=0.8',
            ],
        ]);
        // Pin to the addresses ap_link_preview_url_allowed() just checked.
        if (!ap_net_curl_pin($ch, $current)) {
            curl_close($ch);
            return null;
        }
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (function_exists('ap_timing_record')) {
            ap_timing_record('link_preview.http', (microtime(true) - $previewStarted) * 1000.0);
        }
        if ($providerCircuit !== '' && function_exists('ap_provider_circuit_failure')
            && ($ok === false || $code === 429 || $code >= 500)) {
            ap_provider_circuit_failure($providerCircuit);
        } elseif ($providerCircuit !== '' && function_exists('ap_provider_circuit_success')
            && $code >= 200 && $code < 500) {
            ap_provider_circuit_success($providerCircuit);
        }
        if ($code >= 300 && $code < 400) {
            if ($hop >= $maxHops) {
                return null;
            }
            if (!preg_match('/^Location:\s*(.+)$/im', $headers, $lm)) {
                return null;
            }
            $next = ap_link_preview_resolve_redirect($current, trim($lm[1]));
            if ($next === null || $next === $current) {
                return null;
            }
            $current = $next;
            continue;
        }
        if ($ok === false || $code < 200 || $code >= 400 || $buf === '') {
            return null;
        }
        return $buf;
    }
    return null;
}

/**
 * @return array{url:string,title:?string,description:?string,image:?string,provider_name:?string,provider_url:?string,type:string,status:string}|null
 */
function ap_link_preview_fetch_youtube(string $url): ?array
{
    $id = ap_link_preview_youtube_id($url);
    if ($id === null) {
        return null;
    }
    $fallback = ap_link_preview_youtube_fallback($url);
    $watch = 'https://www.youtube.com/watch?v=' . $id;
    $oembedUrl = 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($watch);
    $json = ap_link_preview_http_get($oembedUrl, 4, 65536);
    $title = null;
    $author = null;
    if (is_string($json)) {
        $data = json_decode($json, true);
        if (is_array($data)) {
            $title = isset($data['title']) ? (string) $data['title'] : null;
            $author = isset($data['author_name']) ? (string) $data['author_name'] : null;
        }
    }
    $fallback['title'] = $title ?: $fallback['title'];
    $fallback['description'] = $author !== null && $author !== '' ? $author : null;
    return $fallback;
}

/** Canonical open.spotify.com item URL, or null for anything else. */
function ap_link_preview_spotify_url(string $url): ?string
{
    $url = ap_link_preview_normalize_url($url);
    if (!preg_match('~^https://open\.spotify\.com/(?:intl-[a-z]{2}(?:-[a-z]{2})?/)?(album|track|playlist|artist|episode|show)/([A-Za-z0-9]{10,40})(?:[/?#]|$)~i', $url, $m)) {
        return null;
    }
    return 'https://open.spotify.com/' . strtolower($m[1]) . '/' . $m[2];
}

/**
 * Spotify pages are client-rendered (no og:image), so use their oEmbed for
 * the title and cover art. Null when oEmbed fails; callers fall back to OG.
 */
function ap_link_preview_fetch_spotify(string $url): ?array
{
    $canonical = ap_link_preview_spotify_url($url);
    if ($canonical === null) {
        return null;
    }
    $json = ap_link_preview_http_get('https://open.spotify.com/oembed?url=' . rawurlencode($canonical), 4, 65536);
    $data = is_string($json) ? json_decode($json, true) : null;
    $title = is_array($data) && isset($data['title']) ? trim((string) $data['title']) : '';
    if ($title === '') {
        return null;
    }
    $image = isset($data['thumbnail_url']) ? (string) $data['thumbnail_url'] : '';
    return [
        'url' => $canonical,
        'title' => $title,
        'description' => null,
        'image' => str_starts_with($image, 'https://') ? $image : null,
        'provider_name' => 'Spotify',
        'provider_url' => 'https://open.spotify.com/',
        'type' => 'link',
        'status' => 'ok',
    ];
}

/**
 * Parse basic OG / twitter meta tags from HTML.
 *
 * @return array{url:string,title:?string,description:?string,image:?string,provider_name:?string,provider_url:?string,type:string,status:string}|null
 */
function ap_link_preview_fetch_og(string $url): ?array
{
    $html = ap_link_preview_http_get($url, 5, 524288);
    if ($html === null || $html === '') {
        return null;
    }
    $getMeta = static function (string $html, string $prop) : ?string {
        $propEsc = preg_quote($prop, '#');
        // property="og:…" content="…"
        if (preg_match('#<meta[^>]+(?:property|name)=["\']' . $propEsc . '["\'][^>]+content=["\']([^"\']+)["\'][^>]*>#i', $html, $m)
            || preg_match('#<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\']' . $propEsc . '["\'][^>]*>#i', $html, $m)) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return null;
    };
    $title = $getMeta($html, 'og:title') ?? $getMeta($html, 'twitter:title');
    if ($title === null && preg_match('#<title[^>]*>([^<]+)</title>#i', $html, $tm)) {
        $title = html_entity_decode(trim($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $desc = $getMeta($html, 'og:description') ?? $getMeta($html, 'twitter:description') ?? $getMeta($html, 'description');
    $image = $getMeta($html, 'og:image') ?? $getMeta($html, 'twitter:image') ?? $getMeta($html, 'twitter:image:src');
    $site = $getMeta($html, 'og:site_name');
    $ogUrl = $getMeta($html, 'og:url') ?? $url;
    $ogType = strtolower((string) ($getMeta($html, 'og:type') ?? 'website'));
    $type = (str_contains($ogType, 'video')) ? 'video' : 'link';

    if ($image !== null && $image !== '' && !str_starts_with($image, 'https://') && !str_starts_with($image, 'http://')) {
        // Resolve relative image against page URL
        $base = parse_url($url);
        if (is_array($base) && !empty($base['scheme']) && !empty($base['host'])) {
            if (str_starts_with($image, '//')) {
                $image = $base['scheme'] . ':' . $image;
            } elseif (str_starts_with($image, '/')) {
                $image = $base['scheme'] . '://' . $base['host'] . $image;
            } else {
                $image = $base['scheme'] . '://' . $base['host'] . '/' . ltrim($image, '/');
            }
        }
    }
    if ($image !== null && !str_starts_with((string) $image, 'https://')) {
        $image = null; // only hotlink https images
    }

    $host = parse_url($url, PHP_URL_HOST);
    $provider = $site ?: (is_string($host) ? $host : null);
    $providerUrl = is_string($host) ? ('https://' . $host . '/') : null;

    if (($title === null || $title === '') && ($image === null || $image === '')) {
        return null;
    }

    return [
        'url' => is_string($ogUrl) && str_starts_with($ogUrl, 'http') ? $ogUrl : $url,
        'title' => $title,
        'description' => $desc,
        'image' => $image,
        'provider_name' => $provider,
        'provider_url' => $providerUrl,
        'type' => $type,
        'status' => 'ok',
    ];
}

/**
 * Resolve a preview card for a URL (cache → YouTube → OG).
 *
 * @return array{url:string,title:?string,description:?string,image:?string,provider_name:?string,provider_url:?string,type:string,status:string}|null
 */
function ap_link_preview_for_url(string $url, bool $allowFetch = true): ?array
{
    $url = ap_link_preview_normalize_url($url);
    if ($url === '') {
        return null;
    }
    // Cards are only stored for URLs that passed the check below when they
    // were fetched, so reading one back needs no DNS lookup (that lookup ran
    // for every linked post on every timeline page).
    $cached = ap_link_preview_cache_get($url);
    if ($cached !== null) {
        return ($cached['status'] ?? '') === 'ok' ? $cached : null;
    }
    if (!ap_link_preview_url_allowed($url)) {
        return null;
    }
    if (!$allowFetch) {
        // YouTube thumbnails are deterministic and do not require a network
        // request; render the fallback while metadata warms asynchronously.
        return ap_link_preview_youtube_fallback($url);
    }

    $card = null;
    if (ap_link_preview_youtube_id($url) !== null) {
        $card = ap_link_preview_fetch_youtube($url);
    }
    if ($card === null && ap_link_preview_spotify_url($url) !== null) {
        $card = ap_link_preview_fetch_spotify($url);
    }
    if ($card === null) {
        $card = ap_link_preview_fetch_og($url);
    }
    if ($card === null) {
        // Short fail TTL — many "fails" are soft blocks/redirects that recover.
        ap_link_preview_cache_put([
            'url' => $url,
            'title' => null,
            'description' => null,
            'image' => null,
            'provider_name' => null,
            'provider_url' => null,
            'type' => 'link',
            'status' => 'fail',
        ], 2 * 3600);
        return null;
    }
    ap_link_preview_cache_put($card, 7 * 86400);
    // Cards keyed by their canonical URL (og:url, Spotify, YouTube) would
    // never be found again under the requested URL, refetching every view.
    if (ap_link_preview_normalize_url((string) ($card['url'] ?? '')) !== $url) {
        ap_link_preview_cache_put(array_merge($card, ['url' => $url]), 7 * 86400);
    }
    return $card;
}

/**
 * Mastodon PreviewCard entity (or null).
 *
 * @param array<string,mixed>|null $card
 * @return array<string,mixed>|null
 */
function ap_masto_preview_card(?array $card): ?array
{
    if ($card === null || ($card['status'] ?? 'ok') !== 'ok') {
        return null;
    }
    $url = (string) ($card['url'] ?? '');
    if ($url === '') {
        return null;
    }
    $type = (string) ($card['type'] ?? 'link');
    if (!in_array($type, ['link', 'photo', 'video', 'rich'], true)) {
        $type = 'link';
    }
    $isVideo = $type === 'video';
    return [
        'url' => $url,
        'title' => (string) ($card['title'] ?? ''),
        'description' => (string) ($card['description'] ?? ''),
        'type' => $type,
        'author_name' => '',
        'author_url' => '',
        'provider_name' => (string) ($card['provider_name'] ?? ''),
        'provider_url' => (string) ($card['provider_url'] ?? ''),
        'html' => '',
        'width' => $isVideo ? 480 : 0,
        'height' => $isVideo ? 270 : 0,
        'image' => function_exists('ap_masto_https_media_url')
            ? ap_masto_https_media_url($card['image'] ?? null, null)
            : (isset($card['image']) && is_string($card['image']) && str_starts_with($card['image'], 'https://') ? $card['image'] : null),
        'embed_url' => '',
        'blurhash' => null,
        'language' => null,
        'published_at' => null,
        'authors' => [],
    ];
}

/**
 * HTML fragment for admin / AP profile note pages.
 *
 * @param bool $interactive When false, render a <div> (safe inside outer <a class="post"> list cards).
 */
function ap_link_preview_html(?array $card, bool $interactive = true): string
{
    $entity = ap_masto_preview_card($card);
    if ($entity === null) {
        return '';
    }
    $url = htmlspecialchars((string) $entity['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = htmlspecialchars((string) $entity['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $desc = htmlspecialchars((string) $entity['description'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $provider = htmlspecialchars((string) $entity['provider_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $image = isset($entity['image']) && is_string($entity['image']) && str_starts_with($entity['image'], 'https://')
        ? htmlspecialchars($entity['image'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        : '';
    $descHtml = $desc !== '' ? '<div class="link-card__desc">' . $desc . '</div>' : '';
    $provHtml = $provider !== '' ? '<div class="link-card__provider">' . $provider . '</div>' : '';

    // YouTube gets a full-width 16:9 click-to-play card (fills the post column).
    $youtubeId = ap_link_preview_youtube_id((string) $entity['url']);
    if ($youtubeId !== null) {
        $safeId = htmlspecialchars($youtubeId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $thumb = $image !== ''
            ? $image
            : htmlspecialchars('https://i.ytimg.com/vi/' . rawurlencode($youtubeId) . '/hqdefault.jpg', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $thumbInner = '<img src="' . $thumb . '" alt="" loading="lazy" referrerpolicy="no-referrer">'
            . '<span class="youtube-link-card__play-icon" aria-hidden="true">▶</span>';
        if ($interactive) {
            $play = '<button type="button" class="youtube-link-card__play" data-youtube-play aria-label="Play YouTube video">'
                . $thumbInner
                . '</button>';
            $open = '<a class="youtube-link-card__open" href="' . $url . '" target="_blank" rel="nofollow noopener noreferrer">Open on YouTube</a>';
        } else {
            // Profile outbox list wraps each post in <a class="post">. Nested
            // <button>/<a> make browsers close that outer link early, so the
            // card detaches and bleeds into the next post. Keep this static.
            $play = '<span class="youtube-link-card__thumb" aria-hidden="true">'
                . $thumbInner
                . '</span>';
            $open = '<span class="youtube-link-card__open">YouTube</span>';
        }
        $inner = $play
            . '<div class="link-card__body">'
            . $provHtml
            . '<div class="link-card__title">' . ($title !== '' ? $title : 'YouTube video') . '</div>'
            . $descHtml
            . $open
            . '</div>';
        $static = $interactive ? '' : ' link-card--static';
        return '<div class="link-card youtube-link-card youtube-link-card--wide' . $static . '" data-youtube-id="' . $safeId . '" data-youtube-url="' . $url . '">' . $inner . '</div>';
    }

    $imgHtml = $image !== ''
        ? '<div class="link-card__media"><img src="' . $image . '" alt="" loading="lazy" referrerpolicy="no-referrer"></div>'
        : '';
    $titleHtml = $title !== '' ? $title : $url;
    $inner = $imgHtml
        . '<div class="link-card__body">'
        . $provHtml
        . '<div class="link-card__title">' . $titleHtml . '</div>'
        . $descHtml
        . '</div>';
    if ($interactive) {
        return '<a class="link-card" href="' . $url . '" target="_blank" rel="nofollow noopener noreferrer">'
            . $inner . '</a>';
    }
    // Non-interactive: profile outbox list wraps each post in <a class="post">
    return '<div class="link-card link-card--static" data-url="' . $url . '">' . $inner . '</div>';
}

/** Shared click-to-play behavior for YouTube preview cards. */
function ap_link_preview_youtube_script(): string
{
    return <<<'HTML'
<script>
(function () {
  if (window.__vaakYoutubeCardsBound) return;
  window.__vaakYoutubeCardsBound = true;
  document.addEventListener('click', function (event) {
    var play = event.target && event.target.closest ? event.target.closest('[data-youtube-play]') : null;
    if (!play) return;
    var card = play.closest('[data-youtube-id]');
    if (!card) return;
    var id = card.getAttribute('data-youtube-id') || '';
    if (!/^[A-Za-z0-9_-]{6,}$/.test(id) || card.getAttribute('data-youtube-loaded') === '1') return;
    event.preventDefault();
    event.stopPropagation();
    var frame = document.createElement('iframe');
    frame.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(id) + '?autoplay=1&playsinline=1&rel=0';
    frame.title = 'YouTube video';
    frame.loading = 'lazy';
    frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
    frame.allowFullscreen = true;
    frame.style.cssText = 'display:block;width:100%;height:100%;min-height:220px;border:0;background:#000';
    var shell = document.createElement('div');
    shell.style.cssText = 'position:relative;width:100%;aspect-ratio:16/9;background:#000';
    shell.appendChild(frame);
    card.replaceChildren(shell);
    card.setAttribute('data-youtube-loaded', '1');
    card.classList.add('youtube-link-card--loaded');
  });
})();
</script>
HTML;
}

/**
 * Resolve card for a status from its text (and optional skip if media present).
 *
 * @return array<string,mixed>|null Mastodon PreviewCard
 */
function ap_link_preview_card_for_status_text(string $textOrHtml, bool $hasMedia = false, bool $allowFetch = true): ?array
{
    if ($hasMedia) {
        return null;
    }
    $url = ap_link_preview_extract_url($textOrHtml);
    if ($url === null) {
        return null;
    }
    return ap_masto_preview_card(ap_link_preview_for_url($url, $allowFetch));
}

/** Queue one link-preview fetch so inbound/post requests do not wait on remote DNS/HTTP. */
function ap_link_preview_warm_async(string $url): void
{
    $url = trim($url);
    if ($url === '' || !str_starts_with(strtolower($url), 'https://') || !filter_var($url, FILTER_VALIDATE_URL)) {
        return;
    }
    $script = __DIR__ . '/ap-link-preview-warm.php';
    if (!is_file($script)) {
        return;
    }
    // Timeline pages call this for every linked post without a usable card,
    // including links whose fetch already failed. Each call ran pgrep and
    // could start a PHP process. A stored row (ok or failed) needs no warm,
    // and one URL is queued at most every 10 minutes.
    if (function_exists('ap_link_preview_cache_get') && ap_link_preview_cache_get($url) !== null) {
        return;
    }
    if (function_exists('ap_redis_client') && ap_redis_client('queue') !== null && function_exists('ap_redis_lock')
        && !ap_redis_lock('lp-warm:v1:' . hash('sha256', $url), 600)) {
        return;
    }
    // The job runner, when it is up, replaces the pgrep + nohup below.
    if (function_exists('ap_jobs_enqueue') && ap_jobs_enqueue('link-preview-warm', [$url])) {
        return;
    }
    $lockPath = sys_get_temp_dir() . '/vaak-lp-' . hash('sha256', $url) . '.lock';
    $lock = @fopen($lockPath, 'c+');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        return;
    }
    $running = trim((string) @shell_exec("pgrep -fc 'ap-link-preview-warm\\.php' 2>/dev/null"));
    if ($running !== '' && ctype_digit($running) && (int) $running >= 3) {
        flock($lock, LOCK_UN);
        fclose($lock);
        return;
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    $php = function_exists('ap_php_cli_binary') ? ap_php_cli_binary() : '/usr/bin/php';
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
        . ' ' . escapeshellarg($url) . ' >/dev/null 2>&1 </dev/null &';
    @exec($cmd);
}

/**
 * Whether $url is linked from one of cmdr_nova's recent public notes. The
 * public HTTP handler only previews those, so visitors cannot make the
 * server fetch arbitrary URLs.
 */
function ap_link_preview_url_in_site_notes(string $url, int $scan = 100): bool
{
    $want = ap_link_preview_canonicalize_url(ap_link_preview_normalize_url($url));
    if ($want === '') {
        return false;
    }
    $st = ap_db()->prepare(
        "SELECT content FROM outbox_notes
         WHERE id LIKE ? ESCAPE '!' AND COALESCE(visibility, 'public') = 'public'
         ORDER BY published DESC LIMIT " . max(1, min(500, $scan))
    );
    $st->execute([ap_outbox_prefix_pattern('https://mkultra.monster/users/cmdr_nova/notes/')]);
    foreach ($st->fetchAll() as $row) {
        if (in_array($want, ap_link_preview_extract_all_urls((string) ($row['content'] ?? ''), false), true)) {
            return true;
        }
    }
    return false;
}

// Direct HTTP hits: GET ?url= for the homepage's latest-note card
// (assets/js/ap-site-latest.js). Cache-first and limited to links in
// cmdr_nova's own public notes; misses warm in the background.
if (PHP_SAPI !== 'cli'
    && isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    $miss = static function (int $code, string $cache): void {
        http_response_code($code);
        header('Cache-Control: ' . $cache);
        echo '{}';
        exit;
    };
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        $miss(405, 'no-store');
    }
    $url = trim((string) ($_GET['url'] ?? ''));
    if ($url === '' || strlen($url) > 2000 || !str_starts_with(strtolower($url), 'https://')) {
        $miss(400, 'no-store');
    }
    try {
        if (!ap_link_preview_url_in_site_notes($url)) {
            $miss(404, 'public, max-age=300');
        }
        $card = ap_masto_preview_card(ap_link_preview_for_url($url, false));
        if ($card === null || !str_starts_with((string) $card['url'], 'https://')) {
            ap_link_preview_warm_async(ap_link_preview_normalize_url($url));
            $miss(404, 'no-store');
        }
        header('Cache-Control: public, max-age=600');
        echo json_encode([
            'url' => $card['url'],
            'title' => $card['title'],
            'description' => $card['description'],
            'provider_name' => $card['provider_name'],
            'image' => $card['image'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[ap-link-preview] public: ' . $e->getMessage());
        $miss(500, 'no-store');
    }
    exit;
}
