#!/usr/bin/env php
<?php
/**
 * Personal API keys (Settings > Security): a key carries only the scopes
 * ticked, is bound to its owner, works as a Bearer token, may never expire,
 * is stored hashed, and revoking it stops it. Runs on in-memory SQLite.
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
reference_load($api . '/ap-db.php', [
    'ap_oauth_api_key_scope_choices', 'ap_oauth_api_key_default_scopes', 'ap_oauth_api_key_create',
    'ap_oauth_token_lookup', 'ap_oauth_scopes_allow', 'ap_oauth_token_revoke_by_id',
]);

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE oauth_apps (id INTEGER PRIMARY KEY AUTOINCREMENT, client_name TEXT NOT NULL, client_id TEXT NOT NULL UNIQUE,
    client_secret_hash TEXT NOT NULL, redirect_uris TEXT NOT NULL, scopes TEXT NOT NULL, website TEXT, created_at TEXT NOT NULL)');
$db->exec('CREATE TABLE oauth_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, access_token_hash TEXT NOT NULL UNIQUE, client_id TEXT NOT NULL,
    scopes TEXT NOT NULL, created_at TEXT NOT NULL, revoked_at TEXT, expires_at TEXT, refresh_token_hash TEXT, refresh_expires_at TEXT, user_id INTEGER)');
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_now(): string { return gmdate('c'); }
function ap_db_last_insert_id(string $table): int { return (int) ap_db()->lastInsertId(); }
function ap_fix_utf8(string $s): string { return mb_convert_encoding($s, 'UTF-8', 'UTF-8'); }
function ap_db_cmdr_nova_user_id(): int { return 1; }

// Every offered scope is one an API route really checks.
$src = (string) file_get_contents($api . '/ap-mastodon.php');
preg_match_all('/ap_masto_require_token\(([^;]*)\);/', $src, $calls);
$checked = [];
foreach ($calls[1] as $args) {
    preg_match_all("/'([a-z:]+)'/", $args, $m);
    foreach ($m[1] as $sc) {
        $checked[$sc] = true;
    }
}
foreach (array_keys(ap_oauth_api_key_scope_choices()) as $sc) {
    check(isset($checked[$sc]), 'offered scope is checked by a route: ' . $sc);
}

// Default key: post-only, granular, never expires.
$k = ap_oauth_api_key_create(7, "  posting\nagent ", ap_oauth_api_key_default_scopes(), 0);
check(!empty($k['ok']), 'default key created');
check($k['scopes'] === 'read:accounts write:statuses write:media', 'granular scopes kept as ticked');
check($k['expires_at'] === null, 'never-expiring key has no expiry');
check(str_starts_with($k['token'], 'vaak_') && strlen($k['token']) === 69, 'key shape');
$row = ap_oauth_token_lookup('Bearer ' . $k['token']);
check(is_array($row) && (int) $row['user_id'] === 7, 'key looks up as its owner');
check($row['refresh_token_hash'] === null, 'no refresh token');
check(ap_oauth_scopes_allow($row['scopes'], 'write:statuses'), 'can post');
check(ap_oauth_scopes_allow($row['scopes'], 'write:media'), 'can upload');
check(!ap_oauth_scopes_allow($row['scopes'], 'write'), 'not full write');
check(!ap_oauth_scopes_allow($row['scopes'], 'write:follows'), 'cannot follow');
check(!ap_oauth_scopes_allow($row['scopes'], 'read:statuses'), 'cannot read timelines');
check((int) $db->query("SELECT COUNT(*) FROM oauth_tokens WHERE access_token_hash = " . $db->quote($k['token']))->fetchColumn() === 0, 'plaintext never stored');
$app = $db->query('SELECT * FROM oauth_apps WHERE client_id = ' . $db->quote((string) $row['client_id']))->fetch();
check($app['client_name'] === 'API key: posting agent', 'name cleaned and labelled');
check($app['redirect_uris'] === 'urn:ietf:wg:oauth:2.0:oob', 'out-of-band app');

// Unknown scopes are dropped; parent swallows its children.
$k2 = ap_oauth_api_key_create(7, 'x', ['write', 'write:media', 'admin:write', 'follow', 'read:statuses'], 30);
check(!empty($k2['ok']) && $k2['scopes'] === 'write read:statuses', 'scopes filtered: ' . ($k2['scopes'] ?? ''));
check(is_string($k2['expires_at']) && abs(strtotime($k2['expires_at']) - (time() + 30 * 86400)) < 5, '30-day expiry');

// Refusals.
check(empty(ap_oauth_api_key_create(7, 'x', ['admin:read', 'push'], 0)['ok']), 'no valid scope refused');
check(empty(ap_oauth_api_key_create(7, 'x', [], 0)['ok']), 'empty scopes refused');
check(empty(ap_oauth_api_key_create(7, '   ', ['write:statuses'], 0)['ok']), 'blank name refused');
check(empty(ap_oauth_api_key_create(7, 'x', ['write:statuses'], 12)['ok']), 'odd expiry refused');
check(empty(ap_oauth_api_key_create(0, 'x', ['write:statuses'], 0)['ok']), 'no owner refused');
check(empty(ap_oauth_api_key_create(7, 'x', [['write']], 0)['ok']), 'nested array refused');

// Expired key stops working.
$db->exec("UPDATE oauth_tokens SET expires_at = '2000-01-01T00:00:00+00:00' WHERE id = " . (int) $k2['id']);
check(ap_oauth_token_lookup($k2['token']) === null, 'expired key refused');

// Only the owner can revoke; then it stops working.
check(!ap_oauth_token_revoke_by_id((int) $k['id'], 8), 'other user cannot revoke');
check(ap_oauth_token_revoke_by_id((int) $k['id'], 7), 'owner revokes');
check(ap_oauth_token_lookup($k['token']) === null, 'revoked key refused');

echo "oauth api key smoke: {$checks} checks passed\n";
