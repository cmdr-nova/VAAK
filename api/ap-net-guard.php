<?php
/**
 * Outbound fetch guard shared by every remote URL fetch.
 *
 * A host is public only when every A and AAAA answer is a public unicast
 * address. IPv6 forms that carry an IPv4 address (mapped, compatible, NAT64,
 * 6to4) are judged by that IPv4 address. Unresolvable hosts are not public.
 *
 * Checking a name and then letting curl resolve it again leaves a gap: the
 * second answer can differ from the one that was checked. Callers that fetch
 * pin the handle to the vetted addresses with ap_net_curl_pin(), or use
 * ap_net_curl_exec(), which also re-checks and re-pins every redirect hop.
 */
declare(strict_types=1);

function ap_net_ip_is_public(string $ip): bool
{
    $ip = trim($ip, " \t[]");
    $pct = strpos($ip, '%');
    if ($pct !== false) {
        $ip = substr($ip, 0, $pct);
    }
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    if (strlen($bin) === 16) {
        $embedded = null;
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || str_starts_with($bin, str_repeat("\0", 12))) {
            $embedded = substr($bin, 12, 4); // ::ffff:a.b.c.d and ::a.b.c.d
        } elseif (str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
            $embedded = substr($bin, 12, 4); // NAT64 64:ff9b::/96
        } elseif (str_starts_with($bin, "\x20\x02")) {
            $embedded = substr($bin, 2, 4); // 6to4 2002::/16
        }
        if ($embedded !== null) {
            return ap_net_ip_is_public((string) inet_ntop($embedded));
        }
        $first = ord($bin[0]);
        $second = ord($bin[1]);
        if ($first === 0xff) {
            return false; // multicast
        }
        // filter_var's reserved ranges differ between PHP 8.3 point releases,
        // so the private and documentation blocks are checked here as well.
        if (($first & 0xfe) === 0xfc) {
            return false; // fc00::/7 unique local
        }
        if ($first === 0xfe && ($second & 0xc0) === 0x80) {
            return false; // fe80::/10 link-local
        }
        if ($first === 0xfe && ($second & 0xc0) === 0xc0) {
            return false; // fec0::/10 site-local
        }
        if ($first === 0x20 && $second === 0x01 && ord($bin[2]) === 0x0d && ord($bin[3]) === 0xb8) {
            return false; // 2001:db8::/32 documentation
        }
        if ($first === 0x20 && $second === 0x01 && ord($bin[2]) === 0x00 && (ord($bin[3]) & 0xf0) === 0x10) {
            return false; // 2001:10::/28 ORCHID
        }
        if ($first === 0x01 && $second === 0x00 && substr($bin, 2, 6) === str_repeat("\0", 6)) {
            return false; // 100::/64 discard
        }
    } else {
        $n = unpack('N', $bin)[1];
        $blocked = [
            ['0.0.0.0', 8], ['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15],
            ['224.0.0.0', 4], ['240.0.0.0', 4],
        ];
        foreach ($blocked as [$net, $bits]) {
            $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xffffffff;
            if (($n & $mask) === (unpack('N', (string) inet_pton($net))[1] & $mask)) {
                return false;
            }
        }
    }
    return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

function ap_net_host_is_public(string $host): bool
{
    return ap_net_host_public_ips($host) !== null;
}

/**
 * The addresses $host resolves to, when every one of them is public.
 * Null when the name is refused, unresolvable, or has any non-public answer.
 * A literal address is returned as itself.
 *
 * @return list<string>|null
 */
function ap_net_host_public_ips(string $host): ?array
{
    $host = strtolower(trim($host, " \t[]."));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return null;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return ap_net_ip_is_public($host) ? [$host] : null;
    }
    static $memo = [];
    if (isset($memo[$host]) && $memo[$host][1] > time()) {
        return $memo[$host][0];
    }
    $ips = [];
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    if (is_array($records)) {
        foreach ($records as $rec) {
            $ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }
    }
    if ($ips === []) {
        $fallback = @gethostbynamel($host);
        if (is_array($fallback)) {
            $ips = $fallback;
        }
    }
    $ips = array_values(array_unique($ips));
    $ok = $ips !== [];
    foreach ($ips as $ip) {
        if (!ap_net_ip_is_public($ip)) {
            $ok = false;
            break;
        }
    }
    $memo[$host] = [$ok ? $ips : null, time() + 60];
    return $memo[$host][0];
}

/**
 * CURLOPT_RESOLVE entry ("host:port:addr[,addr]") for a URL, or null when the
 * URL is not http(s) or its host is not public. A literal-address URL gives
 * an empty string: curl connects to it without resolving.
 */
function ap_net_resolve_entry(string $url): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') {
        return null;
    }
    $host = strtolower(trim($parts['host'], '[]'));
    $ips = ap_net_host_public_ips($host);
    if ($ips === null) {
        return null;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return '';
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    return ap_net_format_resolve($host, $port, $ips);
}

/** @param list<string> $ips */
function ap_net_format_resolve(string $host, int $port, array $ips): string
{
    $addrs = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $ips);
    return $host . ':' . $port . ':' . implode(',', $addrs);
}

/**
 * Pin a curl handle to the vetted addresses for $url so curl does not
 * resolve the name again. False when the host is not public; the caller
 * must not run the request then.
 */
function ap_net_curl_pin(CurlHandle $ch, string $url): bool
{
    // A cache-only request (Home, notifications) starts no remote fetch.
    if (!empty($GLOBALS['ap_req_remote_off'])) {
        ap_req_net_note('skipped', $url);
        $GLOBALS['ap_net_last_refusal'] = 'request answers from cache only';
        return false;
    }
    // A request that is out of time starts no new remote fetch.
    if (!ap_req_deadline_clamp($ch)) {
        $GLOBALS['ap_net_last_refusal'] = 'request deadline reached';
        return false;
    }
    $entry = ap_net_resolve_entry($url);
    if ($entry === null) {
        return false;
    }
    if ($entry !== '') {
        curl_setopt($ch, CURLOPT_RESOLVE, [$entry]);
    }
    // DNS can take a while; clamp again with what is left.
    if (!ap_req_deadline_clamp($ch)) {
        $GLOBALS['ap_net_last_refusal'] = 'request deadline reached';
        return false;
    }
    ap_req_net_note('fetched', $url);
    return true;
}

/*
 * Cache-only requests. Mastodon answers Home and notifications from its own
 * database and never waits on another server while it builds them. VAAK's
 * hydrate could still fetch a missing quote, actor or preview on the way,
 * which is how a Home head build reached 8-9 s with deadline_cut=1
 * (2026-12-15). While this is on, ap_net_curl_pin refuses every remote
 * fetch: the card is built from what VAAK already has, and the background
 * warm jobs fill the rest. A refused fetch says nothing about the remote
 * host, so failure caches treat it like a deadline cut
 * (ap_req_deadline_was_cut()).
 */

/** Turn cache-only on or off for the rest of this request. */
function ap_req_remote_off(bool $off): void
{
    $GLOBALS['ap_req_remote_off'] = $off;
}

/**
 * Count one remote fetch that started (fetched) or was refused as
 * cache-only (skipped), with the PHP function that asked for it, so a slow
 * line can name it. Only the host is kept, never the path.
 */
function ap_req_net_note(string $kind, string $url): void
{
    $net = &$GLOBALS['ap_req_net'];
    if (!is_array($net)) {
        $net = ['fetched' => 0, 'skipped' => 0, 'by' => []];
    }
    $net[$kind] = (int) ($net[$kind] ?? 0) + 1;
    if (count($net['by']) >= 6) {
        return;
    }
    $caller = '';
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
        $fn = (string) ($frame['function'] ?? '');
        if ($fn === '' || str_starts_with($fn, 'ap_net_') || str_starts_with($fn, 'ap_req_')
            || str_starts_with($fn, 'curl_') || $fn === '{closure}') {
            continue;
        }
        $caller = $fn;
        break;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $key = ($kind === 'skipped' ? 'skip:' : '') . ($caller !== '' ? $caller : '?') . '@' . $host;
    $net['by'][$key] = (int) ($net['by'][$key] ?? 0) + 1;
}

/** " net=fetched:N,skipped:N net_by=fn@host*2,..." or '' when none. */
function ap_req_net_summary(): string
{
    $net = $GLOBALS['ap_req_net'] ?? null;
    if (!is_array($net) || ((int) ($net['fetched'] ?? 0) + (int) ($net['skipped'] ?? 0)) === 0) {
        return '';
    }
    $by = [];
    foreach ((array) ($net['by'] ?? []) as $key => $n) {
        $key = preg_replace('/[^A-Za-z0-9_:@.\-]/', '_', (string) $key) ?? '';
        $by[] = $key . ((int) $n > 1 ? '*' . (int) $n : '');
    }
    return ' net=fetched:' . (int) ($net['fetched'] ?? 0) . ',skipped:' . (int) ($net['skipped'] ?? 0)
        . ($by !== [] ? ' net_by=' . implode(',', $by) : '');
}

/*
 * Request deadline. A Mastodon API GET gets one time budget
 * (ap-mastodon.php starts it). Remote fetches made while it runs are pinned
 * here, so this is the one place that sees all of them:
 *   - with no time left, no new fetch starts (ap_net_curl_pin refuses it);
 *   - in the last VAAK_MASTO_DEADLINE_CLAMP_MS a fetch is cut to the time
 *     that is left (before that, each caller's own timeout applies).
 * The app gets what VAAK already has instead of waiting on a slow server,
 * which is what Mastodon does when it answers from its own database.
 * A fetch cut by the deadline says nothing about the remote host, so the
 * failure caches (WebFinger miss, host breakers, icon misses) skip it:
 * see ap_req_deadline_was_cut().
 */

/** Start the budget for this request. 0 or less turns it off. */
function ap_req_deadline_start(int $budgetMs): void
{
    $GLOBALS['ap_req_deadline_cut'] = false;
    // A new budget (request start, or background work after the response)
    // may fetch again.
    $GLOBALS['ap_req_remote_off'] = false;
    $GLOBALS['ap_req_deadline_at'] = $budgetMs > 0 ? hrtime(true) + $budgetMs * 1000000 : null;
}

/** Milliseconds left, or null when no deadline runs. */
function ap_req_deadline_left_ms(): ?int
{
    $at = $GLOBALS['ap_req_deadline_at'] ?? null;
    if (!is_int($at)) {
        return null;
    }
    return intdiv($at - hrtime(true), 1000000);
}

/** True once the deadline refused or shortened a fetch in this request. */
function ap_req_deadline_was_cut(): bool
{
    return !empty($GLOBALS['ap_req_deadline_cut'])
        || (int) (($GLOBALS['ap_req_net']['skipped'] ?? 0)) > 0;
}

/** Window at the end of the budget in which fetches are cut short. */
function ap_req_deadline_clamp_window_ms(): int
{
    $raw = trim((string) getenv('VAAK_MASTO_DEADLINE_CLAMP_MS'));
    return $raw !== '' && ctype_digit($raw) ? (int) $raw : 4000;
}

/**
 * Fit a curl handle to the time left. False means the request is out of
 * time and the fetch must not start. No deadline: always true, handle
 * untouched.
 */
function ap_req_deadline_clamp(CurlHandle $ch): bool
{
    $left = ap_req_deadline_left_ms();
    if ($left === null) {
        return true;
    }
    if ($left < 250) {
        $GLOBALS['ap_req_deadline_cut'] = true;
        return false;
    }
    if ($left < ap_req_deadline_clamp_window_ms()) {
        $GLOBALS['ap_req_deadline_cut'] = true;
        // Millisecond timeouts need NOSIGNAL, or libcurl rounds them to 1 s.
        curl_setopt($ch, CURLOPT_NOSIGNAL, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $left);
    }
    return true;
}

/**
 * curl_exec() for a guarded URL. The handle is pinned before each request.
 * Redirects are followed here, never by curl: at most $maxRedirects hops,
 * each one checked and pinned again. Only http(s) hops are considered, and
 * the handle's CURLOPT_PROTOCOLS still applies, so an https-only handle
 * refuses an http hop. With $crossHost false a redirect
 * to another host is returned as-is, so credentials in the request headers
 * stay with the host they were meant for.
 *
 * Returns what curl_exec() returned for the last request, or false when a
 * hop was refused (ap_net_last_refusal() then says why). curl_getinfo()
 * describes the last request that ran.
 */
function ap_net_curl_exec(CurlHandle $ch, string $url, int $maxRedirects = 0, bool $crossHost = true): string|bool
{
    $GLOBALS['ap_net_last_refusal'] = '';
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    $firstHost = strtolower((string) parse_url($url, PHP_URL_HOST));
    for ($hop = 0; ; $hop++) {
        curl_setopt($ch, CURLOPT_URL, $url);
        if (!ap_net_curl_pin($ch, $url)) {
            if (ap_net_last_refusal() === '') {
                $GLOBALS['ap_net_last_refusal'] = $hop === 0 ? 'host is not public' : 'redirect host is not public';
            }
            return false;
        }
        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $next = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        if ($result === false || $status < 300 || $status >= 400 || $next === '' || $hop >= $maxRedirects) {
            return $result;
        }
        if (!$crossHost && strtolower((string) parse_url($next, PHP_URL_HOST)) !== $firstHost) {
            return $result;
        }
        $url = $next;
    }
}

function ap_net_last_refusal(): string
{
    return (string) ($GLOBALS['ap_net_last_refusal'] ?? '');
}

/**
 * Hosts an admin lets an account's AI endpoint use at private addresses
 * (VAAK_AI_PRIVATE_HOSTS, comma separated, e.g. a model box on the LAN).
 * The Rust translate route reads the same variable.
 *
 * @return list<string>
 */
function ap_ai_private_hosts(): array
{
    $out = [];
    foreach (explode(',', (string) getenv('VAAK_AI_PRIVATE_HOSTS')) as $h) {
        $h = strtolower(trim($h, " \t[]."));
        if ($h !== '') {
            $out[] = $h;
        }
    }
    return $out;
}

/**
 * Get a curl handle ready to call an account's own AI endpoint (alt text).
 * The URL comes from the account's settings, so it must not reach VAAK's
 * own network: https only, no user:pass@, no redirects, and the host
 * pinned to public addresses unless the admin listed it in
 * VAAK_AI_PRIVATE_HOSTS. Null when ready, else the reason it was refused.
 */
function ap_ai_endpoint_prepare(CurlHandle $ch, string $url): ?string
{
    $parts = parse_url($url);
    $host = is_array($parts) ? strtolower(trim((string) ($parts['host'] ?? ''), '[]')) : '';
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || $host === '') {
        return 'The AI API root must be an https URL.';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return 'The AI API root must not contain a user name or password.';
    }
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    if (in_array($host, ap_ai_private_hosts(), true)) {
        return null;
    }
    $entry = ap_net_resolve_entry($url);
    if ($entry === null) {
        return 'The AI API host is not a public address. An admin can allow it with VAAK_AI_PRIVATE_HOSTS.';
    }
    if ($entry !== '') {
        curl_setopt($ch, CURLOPT_RESOLVE, [$entry]);
    }
    return null;
}
