<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(403); exit; }

/**
 * Client address for rate limits and logs.
 *
 * X-Forwarded-For is only read when the direct peer (REMOTE_ADDR) is a
 * trusted proxy: loopback by default, or the comma-separated addresses and
 * CIDR ranges in VAAK_TRUSTED_PROXIES. The header is then walked from the
 * right and the first address that is not itself a trusted proxy wins, so
 * entries the client wrote ahead of our proxy's own append are ignored.
 */
function ap_client_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $remote = is_string($remote) ? trim($remote) : '';
    if (!filter_var($remote, FILTER_VALIDATE_IP)) {
        return '0.0.0.0';
    }
    if (!ap_client_ip_is_trusted_proxy($remote)) {
        return $remote;
    }
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if (!is_string($xff) || trim($xff) === '') {
        return $remote;
    }
    $client = $remote;
    foreach (array_reverse(explode(',', $xff)) as $hop) {
        $hop = trim($hop);
        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            break;
        }
        $client = $hop;
        if (!ap_client_ip_is_trusted_proxy($hop)) {
            break;
        }
    }
    return $client;
}

/** @return list<string> */
function ap_client_ip_trusted_proxies(): array
{
    $raw = getenv('VAAK_TRUSTED_PROXIES');
    if ($raw === false || trim((string) $raw) === '') {
        $raw = $_SERVER['VAAK_TRUSTED_PROXIES'] ?? '';
    }
    $raw = trim((string) $raw);
    if ($raw === '') {
        return ['127.0.0.0/8', '::1/128', '::ffff:127.0.0.0/104'];
    }
    $out = [];
    foreach (preg_split('/[\s,]+/', $raw) ?: [] as $entry) {
        if ($entry !== '') {
            $out[] = $entry;
        }
    }
    return $out;
}

function ap_client_ip_is_trusted_proxy(string $ip): bool
{
    foreach (ap_client_ip_trusted_proxies() as $cidr) {
        if (ap_client_ip_in_cidr($ip, $cidr)) {
            return true;
        }
    }
    return false;
}

function ap_client_ip_in_cidr(string $ip, string $cidr): bool
{
    $net = $cidr;
    $bits = null;
    if (str_contains($cidr, '/')) {
        [$net, $len] = explode('/', $cidr, 2);
        if (!preg_match('/^[0-9]{1,3}$/', $len)) {
            return false;
        }
        $bits = (int) $len;
    }
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($net);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }
    $max = strlen($ipBin) * 8;
    $bits = $bits === null ? $max : $bits;
    if ($bits > $max) {
        return false;
    }
    $whole = intdiv($bits, 8);
    if (substr($ipBin, 0, $whole) !== substr($netBin, 0, $whole)) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xff << (8 - $rest)) & 0xff;
    return (ord($ipBin[$whole]) & $mask) === (ord($netBin[$whole]) & $mask);
}
