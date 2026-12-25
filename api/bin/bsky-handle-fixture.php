<?php
declare(strict_types=1);

// Disposable databases only. Exercise the real profile check with fresh public evidence.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_post_handle_confirmed']);
function fixture_bsky_handle(string $handle, string $did, ?string $ref = null, int $age = 0): void
{
    $db = ap_db();
    $db->exec('CREATE TEMP TABLE IF NOT EXISTS bsky_actor_profiles (actor_ref TEXT PRIMARY KEY, did TEXT, profile_json TEXT, updated_at TEXT)');
    $db->prepare('INSERT INTO bsky_actor_profiles VALUES (?,?,?,?) ON CONFLICT(actor_ref) DO UPDATE SET did=excluded.did, profile_json=excluded.profile_json, updated_at=excluded.updated_at')
        ->execute([$ref ?? $handle, $did, json_encode(compact('did', 'handle')), gmdate('c', time() - $age)]);
}
