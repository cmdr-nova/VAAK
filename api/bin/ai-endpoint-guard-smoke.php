<?php
/**
 * ap_ai_endpoint_prepare (api/ap-net-guard.php): an account's own AI API
 * root (alt text) stays off VAAK's network. Literal addresses only, no DNS.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/ap-net-guard.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "ai-endpoint-guard: FAIL $why\n");
        exit(1);
    }
    $n++;
};
$prep = static function (string $url): ?string {
    $ch = curl_init();
    $r = ap_ai_endpoint_prepare($ch, $url);
    curl_close($ch);
    return $r;
};

putenv('VAAK_AI_PRIVATE_HOSTS');
$check($prep('https://8.8.8.8/v1/chat/completions') === null, 'public literal address allowed');
$check($prep('http://8.8.8.8/v1/chat/completions') !== null, 'plain http refused');
$check($prep('ftp://8.8.8.8/v1') !== null, 'other schemes refused');
$check($prep('https://user:pw@8.8.8.8/v1') !== null, 'userinfo refused');
$check($prep('https://127.0.0.1/v1/chat/completions') !== null, 'loopback refused');
$check($prep('https://10.0.0.5/v1/chat/completions') !== null, 'private range refused');
$check($prep('https://169.254.169.254/latest') !== null, 'link-local metadata refused');
$check($prep('https://[::1]/v1') !== null, 'IPv6 loopback refused');
$check($prep('https://localhost/v1') !== null, 'localhost refused');
$check($prep('https://shana.local/v1') !== null, '.local refused without allow list');
$check($prep('not a url') !== null, 'garbage refused');

putenv('VAAK_AI_PRIVATE_HOSTS=10.0.0.5, Shana.Local ');
$check(ap_ai_private_hosts() === ['10.0.0.5', 'shana.local'], 'allow list parsed and lowered');
$check($prep('https://10.0.0.5/v1/chat/completions') === null, 'listed private address allowed');
$check($prep('https://shana.local/v1') === null, 'listed private name allowed');
$check($prep('https://10.0.0.6/v1') !== null, 'unlisted private address still refused');
$check($prep('http://10.0.0.5/v1') !== null, 'listed host still https only');
putenv('VAAK_AI_PRIVATE_HOSTS');

echo "ai-endpoint-guard: PASS ($n checks)\n";
