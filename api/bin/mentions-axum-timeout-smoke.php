<?php
declare(strict_types=1);
/**
 * Mentions fill: the Rust painter timeout is configurable and clamped, and
 * the miss reason kept for X-VAAK-Mentions-Axum is short and header-safe.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', ['admin_mentions_html_axum_timeout_ms', 'admin_mentions_html_axum_miss']);
$fail = [];
putenv('VAAK_MENTIONS_HTML_AXUM_TIMEOUT_MS');
if (admin_mentions_html_axum_timeout_ms() !== 4000) $fail[] = 'default';
putenv('VAAK_MENTIONS_HTML_AXUM_TIMEOUT_MS=10');
if (admin_mentions_html_axum_timeout_ms() !== 300) $fail[] = 'floor';
putenv('VAAK_MENTIONS_HTML_AXUM_TIMEOUT_MS=99999');
if (admin_mentions_html_axum_timeout_ms() !== 10000) $fail[] = 'ceiling';
putenv('VAAK_MENTIONS_HTML_AXUM_TIMEOUT_MS=2500');
if (admin_mentions_html_axum_timeout_ms() !== 2500) $fail[] = 'set';
if (admin_mentions_html_axum_miss() !== '') $fail[] = 'starts empty';
admin_mentions_html_axum_miss("timeout/4001ms\r\nX-Evil: 1");
if (admin_mentions_html_axum_miss() !== 'timeout/4001msX-Evil1') $fail[] = 'sanitize: ' . admin_mentions_html_axum_miss();
if ($fail !== []) {
    fwrite(STDERR, 'mentions-axum-timeout-smoke FAIL: ' . implode(', ', $fail) . "\n");
    exit(1);
}
echo "mentions-axum-timeout-smoke ok\n";
