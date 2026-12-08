<?php
declare(strict_types=1);
/**
 * Ask authorization (Wafrn 2026.11 asks rework): who-may-ask values, the
 * follow rule, inbound ActivityPub Asks, outbound pre-check, and Bluesky
 * net.wafrn.feed.ask commits. In-memory SQLite; no network.
 */
$api = getenv('VAAK_ASK_AUTH_API') ?: dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE followers (owner_actor_id TEXT, actor_id TEXT)');
$pdo->exec("CREATE TABLE following (owner_actor_id TEXT, actor_id TEXT, follow_state TEXT NOT NULL DEFAULT 'unknown')");
$pdo->exec('CREATE TABLE bsky_graph (owner_user_id INTEGER, kind TEXT, did TEXT)');
$GLOBALS['profiles'] = ['cmdr_nova' => ['asks_enabled' => true], 'shana_flux' => ['asks_enabled' => false]];
$GLOBALS['users'] = [
    'https://mkultra.monster/users/cmdr_nova' => ['id' => 1, 'actor_key' => 'cmdr_nova'],
    'https://mkultra.monster/users/shana_flux' => ['id' => 7, 'actor_key' => 'shana_flux'],
];
$GLOBALS['sessions'] = ['did:plc:cmdr' => [1], 'did:plc:shana' => [7]];
$GLOBALS['blocked'] = [];
function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_db_driver(): string { return 'sqlite'; }
function ap_db_now(): string { return gmdate('c'); }
function ap_column_exists(PDO $db, string $t, string $c): bool { foreach ($db->query("PRAGMA table_info($t)") as $r) if ($r['name'] === $c) return true; return false; }
function ap_as_id(mixed $v): ?string { return is_string($v) ? $v : (is_array($v) && is_string($v['id'] ?? null) ? $v['id'] : null); }
function ap_local_user_by_actor_id(string $a): ?array { return $GLOBALS['users'][rtrim($a, '/')] ?? null; }
function ap_profile_get(string $k): array { return $GLOBALS['profiles'][$k] ?? []; }
function ap_is_blocked_actor(?string $a): bool { return in_array($a, $GLOBALS['blocked'], true); }
function ap_user_block_find(?string $a, ?string $h, int $o): ?array { return null; }
function ap_following_has_state(PDO $db): bool { return true; }
function ap_db_owner_actor_id_for_user_id(int $id): string { foreach ($GLOBALS['users'] as $a => $u) if ($u['id'] === $id) return $a; return ''; }
function ap_bsky_jetstream_own_session_owners(string $did): array { return $GLOBALS['sessions'][$did] ?? []; }
function ap_bsky_graph_sync_get(int $o, string $k, string $d): ?array { $st = ap_db()->prepare('SELECT * FROM bsky_graph WHERE owner_user_id=? AND kind=? AND did=?'); $st->execute([$o, $k, $d]); $r = $st->fetch(); return is_array($r) ? $r : null; }
function ap_bsky_hide_did_set(int $o): array { return []; }

reference_load($api . '/ap-asks.php', [
    'ap_asks_migrate', 'ap_ask_allow_values', 'ap_ask_normalize_allow', 'ap_ask_allow_from', 'ap_ask_allow_from_save',
    'ap_ask_allow_permits', 'ap_ask_allow_sentence', 'ap_ask_ap_follow_edges', 'ap_ask_bsky_follow_edges',
    'ap_ask_owner_accepts_asks', 'ap_wafrn_ask_allow_from_actor', 'ap_ask_parse_subject_did',
    'ap_ask_bsky_ingest_commit', 'ap_ask_store_inbound',
]);

$checks = 0;
function ask_check(bool $c, string $m): void { if (!$c) throw new RuntimeException($m); $GLOBALS['checks']++; }

// Values and the rule.
ask_check(ap_ask_normalize_allow('') === 'anyone', 'unset reads anyone');
ask_check(ap_ask_normalize_allow('FOLLOWERS') === 'followers', 'case folded');
ask_check(ap_ask_normalize_allow('friends') === 'mutuals', 'unknown reads strictest');
ask_check(ap_ask_allow_permits('anyone', false, false, false), 'anyone admits anonymous');
ask_check(!ap_ask_allow_permits('followers', true, true, false), 'anonymous fails any other rule');
ask_check(ap_ask_allow_permits('following', false, true) && !ap_ask_allow_permits('following', true, false), 'following = asked follows asker');
ask_check(ap_ask_allow_permits('followers', true, false) && !ap_ask_allow_permits('followers', false, true), 'followers = asker follows asked');
ask_check(ap_ask_allow_permits('mutuals', true, true) && !ap_ask_allow_permits('mutuals', true, false), 'mutuals = both');
ask_check(ap_ask_parse_subject_did('at://did:plc:abc/') === 'did:plc:abc' && ap_ask_parse_subject_did('did:web:x.y') === 'did:web:x.y', 'subject forms');
ask_check(ap_ask_parse_subject_did('https://evil') === null && ap_ask_parse_subject_did(['x']) === null, 'bad subject');
ask_check(ap_wafrn_ask_allow_from_actor(['_wafrn_allowAsksFrom' => 'mutuals']) === 'mutuals' && ap_wafrn_ask_allow_from_actor([]) === 'anyone', 'actor field read');

// Settings save.
ask_check(ap_ask_allow_from(1) === 'anyone', 'default anyone');
ask_check(empty(ap_ask_allow_from_save(1, 'friends')['ok']), 'invalid value refused');
$saved = ap_ask_allow_from_save(1, 'followers');
ask_check(!empty($saved['ok']) && !empty($saved['changed']) && ap_ask_allow_from(1) === 'followers', 'saved followers');
ask_check(empty(ap_ask_allow_from_save(1, 'followers')['changed']), 'same value is not a change');
ask_check(ap_ask_allow_from(7) === 'anyone', 'other accounts keep their own setting');

// Inbound ActivityPub Asks.
$cmdr = 'https://mkultra.monster/users/cmdr_nova';
$alice = 'https://wafrn.example/fediverse/blog/alice';
$n = 0;
$ask = static function (string $actor, string $target, int $owner) use (&$n): bool {
    $n++;
    return ap_ask_store_inbound(['id' => $actor . '/asks/' . $n, 'type' => 'AskQuestion', 'actor' => $actor, 'object' => $target, 'target' => $target, 'content' => 'q' . $n], $owner, $target);
};
ask_check(!$ask($alice, $cmdr, 1), 'followers rule refuses a stranger');
$pdo->prepare('INSERT INTO followers VALUES (?, ?)')->execute([$cmdr, $alice]);
ask_check($ask($alice, $cmdr, 1), 'followers rule admits a follower');
ap_ask_allow_from_save(1, 'mutuals');
ask_check(!$ask($alice, $cmdr, 1), 'mutuals refuses a one-way follower');
$pdo->prepare("INSERT INTO following VALUES (?, ?, 'pending')")->execute([$cmdr, $alice]);
ask_check(!$ask($alice, $cmdr, 1), 'pending follow is not a follow');
$pdo->exec("UPDATE following SET follow_state = 'accepted'");
ask_check($ask($alice, $cmdr, 1), 'mutuals admits a mutual');
ask_check(!$ask($cmdr, $cmdr, 1), 'no self ask');
ask_check(!$ask($alice, 'https://mkultra.monster/users/shana_flux', 7), 'asks turned off');
ask_check(!$ask($alice, $cmdr, 7), 'ask must land on its target owner');
$GLOBALS['blocked'] = [$alice];
ask_check(!$ask($alice, $cmdr, 1), 'blocked actor refused');
$GLOBALS['blocked'] = [];

// Bluesky asks.
ap_ask_allow_from_save(1, 'followers');
$rec = ['$type' => 'net.wafrn.feed.ask', 'subject' => 'at://did:plc:cmdr', 'question' => '<b>hi</b> there', 'createdAt' => '2026-12-08T00:00:00Z'];
$r = ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '3kask1', $rec);
ask_check(!empty($r['ok']) && empty($r['stored']), 'bluesky stranger refused under followers');
$pdo->prepare('INSERT INTO bsky_graph VALUES (1, ?, ?)')->execute(['follower', 'did:plc:bob']);
$r = ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '3kask1', $rec);
ask_check((int) ($r['stored'] ?? 0) === 1, 'bluesky follower stored');
$row = $pdo->query("SELECT * FROM ap_asks WHERE bsky_uri = 'at://did:plc:bob/net.wafrn.feed.ask/3kask1'")->fetch();
ask_check(is_array($row) && $row['question'] === 'hi there' && $row['asker_actor'] === 'https://bsky.app/profile/did:plc:bob'
    && (int) $row['owner_user_id'] === 1 && str_starts_with($row['ask_id'], 'https://mkultra.monster/received-asks/bsky/'), 'bluesky ask row');
$r = ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '3kask1', $rec);
ask_check(empty($r['stored']), 'replayed commit stored once');
ask_check(empty(ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '3kask2', ['subject' => 'did:plc:nobody', 'question' => 'x'])['stored']), 'not for a VAAK account');
ask_check(empty(ap_ask_bsky_ingest_commit('did:plc:cmdr', 'create', '3kask3', ['subject' => 'did:plc:cmdr', 'question' => 'x'])['stored']), 'no self ask on bluesky');
ask_check(empty(ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '3kask4', ['subject' => 'did:plc:shana', 'question' => 'x'])['stored']), 'bluesky ask to account with asks off');
ask_check(empty(ap_ask_bsky_ingest_commit('did:plc:bob', 'create', '../x', $rec)['stored']), 'bad rkey');
$r = ap_ask_bsky_ingest_commit('did:plc:bob', 'delete', '3kask1', []);
ask_check((int) ($r['removed'] ?? 0) === 1, 'bluesky delete removes unanswered ask');

fwrite(STDOUT, "ask-authorization-smoke: {$checks} checks ok\n");
