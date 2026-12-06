#!/usr/bin/env php
<?php
/**
 * Token apps that ask Mastodon's granular scopes (write:statuses,
 * write:media, read:statuses ...) instead of plain read/write must be let
 * through the routes those scopes cover. A write:statuses token was refused
 * on POST /api/v1/statuses because the route only took plain "write".
 */
declare(strict_types=1);

require __DIR__ . '/migration-reference-functions.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$api = dirname(__DIR__);
reference_load($api . '/ap-db.php', ['ap_oauth_scopes_allow']);

// Matching rules stay strict: parent covers child, never the reverse.
check(ap_oauth_scopes_allow('write', 'write:statuses'), 'write covers write:statuses');
check(!ap_oauth_scopes_allow('write:statuses', 'write'), 'write:statuses does not cover write');
check(!ap_oauth_scopes_allow('write:media', 'write:statuses'), 'media scope does not cover statuses');

$src = (string) file_get_contents($api . '/ap-mastodon.php');

/** The first ap_masto_require_token(...) call after the route matcher. */
function scope_call_after(string $src, string $routeNeedle): string
{
    $at = strpos($src, $routeNeedle);
    if ($at === false) {
        throw new RuntimeException('route not found: ' . $routeNeedle);
    }
    if (!preg_match('/ap_masto_require_token\(([^;]*)\);/', $src, $m, 0, $at)) {
        throw new RuntimeException('no scope check after: ' . $routeNeedle);
    }
    return $m[1];
}

$routes = [
    "if (\$path === '/api/v1/statuses' && \$method === 'POST')" => 'write:statuses',
    "if ((\$path === '/api/v1/media' || \$path === '/api/v2/media') && \$method === 'POST')" => 'write:media',
    "preg_match('#^/api/v1/media/(\\d+)\$#', \$path, \$mm) && (\$method === 'PUT'" => 'write:media',
    "preg_match('#^/api/v1/statuses/(\\d+)\$#', \$path, \$em) && (\$method === 'PUT'" => 'write:statuses',
    "preg_match('#^/api/v1/statuses/(\\d+)\$#', \$path, \$m) && \$method === 'DELETE'" => 'write:statuses',
    "preg_match('#^/api/v1/statuses/(\\d+)/(reblog|unreblog)\$#'" => 'write:statuses',
    "preg_match('#^/api/v1/vaak/blog(?:/" => 'write:statuses',
    "if (\$path === '/api/v1/timelines/home' && \$method === 'GET')" => 'read:statuses',
    "if (\$path === '/api/v1/notifications' && \$method === 'GET')" => 'read:notifications',
];
foreach ($routes as $needle => $scope) {
    $args = scope_call_after($src, $needle);
    check(str_contains($args, "'" . $scope . "'"), $needle . ' accepts ' . $scope);
}

// No route is left that takes only plain "write".
check(!str_contains($src, "ap_masto_require_token('write');"), 'no write route without a granular scope');

echo "oauth granular scopes smoke: {$checks} checks ok\n";
