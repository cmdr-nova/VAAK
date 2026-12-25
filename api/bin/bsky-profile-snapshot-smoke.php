<?php
declare(strict_types=1);

// Profile render fallback. Only the owner-scoped metadata row is available.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_graph_sync_profile_counts']);

function ap_db(): PDO {
    static $db;
    return $db ??= new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
function ap_bsky_graph_sync_migrate(): void {}

ap_db()->exec('CREATE TABLE bsky_graph_sync (owner_user_id INTEGER, kind TEXT, target_did TEXT, bsky_uri TEXT)');
$insert = ap_db()->prepare('INSERT INTO bsky_graph_sync VALUES (?, ?, ?, ?)');
$insert->execute([1, 'follow', 'did:plc:test', '{}']);
$insert->execute([1, 'meta', 'graph_sync_v1', json_encode([
    'followers' => 8, 'profile_followers' => 11, 'following' => 3, 'profile_following' => 1,
])]);
$insert->execute([2, 'meta', 'graph_sync_v1', '{"followers":0,"following":0}']);
$insert->execute([3, 'meta', 'graph_sync_v1', 'invalid']);
$insert->execute([4, 'meta', 'other', '{}']);

$first = ap_bsky_graph_sync_profile_counts(1);
if (($first['followers'] ?? null) !== 11 || ($first['following'] ?? null) !== 3
    || $first['edge_followers'] !== 8 || $first['edge_following'] !== 3) {
    throw new RuntimeException('Profile totals must never fall below the synced edge counts');
}
$second = ap_bsky_graph_sync_profile_counts(2);
if (empty($second['ok']) || $second['followers'] !== 0 || $second['following'] !== 0) {
    throw new RuntimeException('A zero snapshot must remain valid for its own account');
}
foreach ([0, 3, 4, 5] as $owner) {
    if (ap_bsky_graph_sync_profile_counts($owner) !== null) {
        throw new RuntimeException("Expected no usable snapshot for owner {$owner}");
    }
}
echo "bsky-profile-snapshot: 6 cases passed\n";
