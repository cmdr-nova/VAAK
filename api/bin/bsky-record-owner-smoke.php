<?php
declare(strict_types=1);

// No network or credentials. Identity resolution is recorded and deterministic.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_at_uri_from_https', 'ap_bsky_cached_at_uri_for_web_url',
    'ap_bsky_at_uri_from_any_url', 'ap_bsky_post_preview_from_url',
    'ap_bsky_feed_item_from_any_url', 'ap_bsky_local_note_id_for_at_uri',
    'ap_bsky_crosspost_by_uri', 'ap_bsky_subject_post_preview_text',
]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_resolve_handle_did(string $handle, int $owner, bool $allowSession = true): ?string {
    if ($allowSession) throw new RuntimeException('stale session shortcut');
    $GLOBALS['calls'][] = [$handle, $owner];
    return $handle === 'alice.example' ? 'did:plc:current' : null;
}
function owner_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE bsky_posts(bsky_uri TEXT PRIMARY KEY, author_handle TEXT);
    CREATE TABLE bsky_crossposts(bsky_uri TEXT, note_id TEXT)');
$checks = 0;
$calls = [];
$key = 'key_A-1';
$suffix = '/app.bsky.feed.post/' . $key;
$alice = 'at://did:plc:alice' . $suffix;
$bob = 'at://did:plc:bob' . $suffix;
$url = 'https://bsky.app/profile/alice.example/post/' . $key;
$db->prepare('INSERT INTO bsky_crossposts VALUES (?,?)')->execute([$bob, 'wrong-note']);
$insert = $db->prepare('INSERT INTO bsky_posts VALUES (?,?)');
$insert->execute([$bob, 'bob.example']);
$insert->execute([str_replace('key_A', 'keyxA', $alice), 'alice.example']);
$insert->execute([strtolower($alice), 'alice.example']);
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'no other author, wildcard or case-insensitive key');
owner_check(ap_bsky_at_uri_from_any_url('https://bsky.brid.gy/r/' . $url, false) === null, 'wrapped cache miss');
owner_check(ap_bsky_local_note_id_for_at_uri($url, 7, false) === null, 'no borrowed local twin');
owner_check(ap_bsky_crosspost_by_uri($url) === null, 'crosspost misses stay local');
owner_check(ap_bsky_post_preview_from_url($url) === null, 'no borrowed preview');
owner_check(ap_bsky_feed_item_from_any_url($url) === null, 'no borrowed feed item');
owner_check($calls === [], 'paint misses have no identity IO');
owner_check(ap_bsky_at_uri_from_https($url, 7) === 'at://did:plc:current' . $suffix, 'resolve requested author');
owner_check($calls === [['alice.example', 7]], 'owner forwarded once');
owner_check(ap_bsky_at_uri_from_https(str_replace('alice.example', 'unknown.test', $url)) === null, 'identity unavailable');
$calls = [];
require_once __DIR__ . '/bsky-handle-fixture.php';
$insert->execute([$alice, 'ALICE.EXAMPLE']);
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'historical post alone is insufficient');
fixture_bsky_handle('alice.example', 'did:plc:alice', null, 86460);
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'expired alias');
fixture_bsky_handle('alice.example', 'did:plc:alice');
fixture_bsky_handle('alice.example', 'did:plc:new', 'https://bsky.app/profile/alice.example');
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'reassigned handle overrides old post');
owner_check(ap_bsky_subject_post_preview_text($url, 7) === '' && $calls === [], 'Ice Cubes notification miss stays offline');
owner_check(ap_bsky_at_uri_from_https($url, 7) === 'at://did:plc:current' . $suffix, 'recheck bypasses stale login');
$calls = [];
$db->exec("DELETE FROM bsky_actor_profiles WHERE actor_ref LIKE 'https://%'");
fixture_bsky_handle('renamed.test', 'did:plc:alice', 'did:plc:alice');
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'DID profile reports rename');
fixture_bsky_handle('alice.example', 'did:plc:alice', 'did:plc:alice');

owner_check(ap_bsky_at_uri_from_https($url . '?ref=1') === $alice, 'exact handle beats same-key crosspost');
owner_check(ap_bsky_at_uri_from_any_url('https://bsky.brid.gy/convert/ap/' . $alice, false) === $alice, 'full Bridgy key');
owner_check(ap_bsky_cached_at_uri_for_web_url(str_replace('alice.example', 'did%3Aplc%3Abob', $url)) === $bob, 'encoded DID');
owner_check(ap_bsky_at_uri_from_https($url . '/other') === null, 'reject extra path');
owner_check(ap_bsky_at_uri_from_https($url . '%2Fother') === null, 'reject decoded separator');
$insert->execute(['at://did:plc:former' . $suffix, 'alice.example']);
owner_check(ap_bsky_cached_at_uri_for_web_url($url) === null, 'ambiguous handle');
owner_check($calls === [], 'direct and ambiguous paint paths stay offline');
owner_check(ap_bsky_at_uri_from_https($url) === 'at://did:plc:current' . $suffix, 'ambiguous handle requires resolution');
echo "Bluesky ownership passed $checks checks\n";
