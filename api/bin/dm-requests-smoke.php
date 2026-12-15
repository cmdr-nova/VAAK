<?php
declare(strict_types=1);

/**
 * Fediverse DM message requests (ap_dm_peer_gate): who counts as a request,
 * Accept/Decline, the unread badge, push, the Mastodon API and the DM rail.
 * SQLite only; no network and no bootstrap of ap-admin.php.
 */
require __DIR__ . '/migration-reference-functions.php';

$checks = 0;
$failures = [];
function dmr_check(bool $ok, string $label): void
{
    $GLOBALS['checks']++;
    if (!$ok) {
        $GLOBALS['failures'][] = $label;
    }
}

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function ap_db(): PDO
{
    return $GLOBALS['db'];
}
function ap_db_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}
function ap_db_default_owner_user_id(): int
{
    return 1;
}
function ap_db_owner_actor_id_for_user_id(int $id): string
{
    return 'https://mkultra.monster/users/nova';
}
function ap_is_blocked_actor(?string $actorId): bool
{
    return rtrim((string) $actorId, '/') === 'https://bad.test/users/blocked';
}
function ap_actor_is_followed(string $actorId, ?string $owner = null): bool
{
    return in_array(rtrim($actorId, '/'), $GLOBALS['following'], true);
}
function admin_avatar_img(?string $actorId, string $class = 'tweet-av', bool $hover = true): string
{
    return '<img>';
}
function actor_display_name_html(?string $actorId): string
{
    return h(basename((string) $actorId));
}
function actor_display_name(?string $actorId): string
{
    return basename((string) $actorId);
}
function actor_handle(?string $actorId): string
{
    return '@' . basename((string) $actorId);
}
function relative_time(mixed $iso): string
{
    return 'now';
}
function admin_mascot_empty(string $text): string
{
    return '<div class="empty">' . h($text) . '</div>';
}

$root = dirname(__DIR__, 2);
reference_load($root . '/api/ap-db.php', [
    'ap_dm_peer_key', 'ap_dm_requests_enabled', 'ap_dm_peer_states', 'ap_dm_outbound_peers',
    'ap_dm_gate_reset', 'ap_dm_peer_gate', 'ap_dm_peer_set_state', 'ap_dm_text_asks_for_money', 'ap_dm_peer_asks_for_money',
    'ap_dm_unread_summary', 'ap_dm_unread_count', 'ap_dm_conversations', 'ap_dm_by_id', 'ap_dm_list_recent',
]);
reference_load($root . '/api/ap-admin.php', ['admin_dm_conversation_list_html']);

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['db'] = $db;
$db->exec(<<<'SQL'
CREATE TABLE direct_messages (
    id INTEGER PRIMARY KEY, owner_user_id INTEGER, peer_actor_id TEXT, direction TEXT,
    content TEXT, object_id TEXT, created_at TEXT, read_at TEXT, deleted_at TEXT
);
SQL);
$GLOBALS['following'] = ['https://friend.test/users/pal'];

$scam = 'https://mastodon.example/users/aziza';
$pal = 'https://friend.test/users/pal';
$talked = 'https://other.test/users/chatty';
$local = 'https://mkultra.monster/users/luna';
$ins = $db->prepare('INSERT INTO direct_messages (owner_user_id, peer_actor_id, direction, content, object_id, created_at, read_at, deleted_at) VALUES (1, ?, ?, ?, ?, ?, ?, NULL)');
$n = 0;
$add = static function (string $peer, string $dir, string $text) use ($ins, &$n): void {
    $n++;
    $ins->execute([$peer, $dir, $text, $peer . '/dm/' . $n, gmdate('c', 1700000000 + $n * 60), $dir === 'out' ? 'x' : null]);
};
$add($scam, 'in', '<p>Could you please help me with a donation to buy a tent for my family?</p>');
$add($scam, 'in', '<p>Please share this post. My baby is crying from the cold. I beg you.</p>');
$add($pal, 'in', '<p>hey, lunch?</p>');
$add($talked, 'out', '<p>hi there</p>');
$add($talked, 'in', '<p>hello back</p>');
$add($local, 'in', '<p>yo</p>');

// ---- table missing: gate still works from the follow/outbound rule ----
dmr_check(ap_dm_peer_gate($scam) === 'request', 'stranger is a request even before the migration ran');
$db->exec('CREATE TABLE dm_peer_requests (owner_user_id INTEGER, peer_actor_id TEXT, state TEXT, updated_at TEXT, PRIMARY KEY (owner_user_id, peer_actor_id))');
ap_dm_gate_reset(1);

dmr_check(ap_dm_peer_gate($scam) === 'request', 'unfollowed stranger who only wrote in is a request');
dmr_check(ap_dm_peer_gate($pal) === 'open', 'someone the owner follows is open');
dmr_check(ap_dm_peer_gate($talked) === 'open', 'someone the owner wrote to is open');
dmr_check(ap_dm_peer_gate($local) === 'open', 'accounts on this server are never requests');
dmr_check(ap_dm_peer_gate($scam . '/') === 'request', 'trailing slash does not change the gate');

// ---- badge ----
$sum = ap_dm_unread_summary(1);
dmr_check($sum['count'] === 3, 'badge counts pal, chatty and luna only (got ' . $sum['count'] . ')');
dmr_check($sum['latest_id'] === 6, 'chime tip skips request ids');
dmr_check(ap_dm_unread_count(1) === 3, 'ap_dm_unread_count matches the summary');

// ---- conversations ----
$convos = ap_dm_conversations(40, 1);
$gates = [];
foreach ($convos as $c) {
    $gates[$c['peer_actor_id']] = $c['gate'];
}
dmr_check(($gates[$scam] ?? '') === 'request', 'conversation list marks the request');
dmr_check(($convos[count($convos) - 1]['peer_actor_id'] ?? '') === $scam, 'an unread request does not sort above open conversations');
$recentOpen = array_column(ap_dm_list_recent(50, 1, true), 'peer_actor_id');
dmr_check(!in_array($scam, $recentOpen, true) && in_array($pal, $recentOpen, true), 'open-only recent list (Mastodon direct timeline) drops requests');

// ---- rail html ----
$html = admin_dm_conversation_list_html($convos, '');
dmr_check(str_contains($html, '<details class="dm-requests">'), 'requests are folded into their own group');
dmr_check(str_contains($html, 'Message requests <span class="dm-requests-count">1</span>'), 'group shows the request count');
dmr_check(str_contains($html, 'dm-net-chip--warn'), 'money ask gets the warning chip');
$reqPos = strpos($html, 'dm-requests');
dmr_check($reqPos !== false && strpos($html, 'data-dm-peer="' . $scam . '"') > $reqPos, 'the request row sits inside the group');
dmr_check(str_contains(admin_dm_conversation_list_html($convos, $scam), '<details class="dm-requests" open>'), 'group opens when the request is the active thread');
$onlyReq = admin_dm_conversation_list_html([$convos[count($convos) - 1]], '');
dmr_check(!str_contains($onlyReq, 'No direct messages yet') && str_contains($onlyReq, 'dm-requests'), 'requests alone still render the group');

// ---- accept / decline ----
dmr_check(ap_dm_peer_set_state($scam, 'accepted', 1), 'accept stores');
dmr_check(ap_dm_peer_gate($scam) === 'open', 'accepted peer is open');
dmr_check(ap_dm_unread_summary(1)['count'] === 5, 'accepted request now counts');
dmr_check(ap_dm_peer_set_state($scam, 'declined', 1), 'decline stores');
dmr_check(ap_dm_peer_gate($scam) === 'declined', 'declined peer stays declined');
dmr_check(ap_dm_unread_summary(1)['count'] === 3, 'declined peer leaves the badge');
dmr_check((int) $db->query("SELECT COUNT(*) FROM direct_messages WHERE peer_actor_id = '$scam' AND read_at IS NULL")->fetchColumn() === 0, 'decline marks their messages read');
dmr_check(!in_array($scam, array_column(ap_dm_conversations(40, 1), 'peer_actor_id'), true), 'declined conversation leaves the list');
dmr_check(!ap_dm_peer_set_state($scam, 'banana', 1), 'unknown state is refused');
dmr_check(!ap_dm_peer_set_state('javascript:alert(1)', 'accepted', 1), 'non-https peer is refused');
$add($scam, 'out', '<p>ok</p>');
ap_dm_gate_reset(1);
dmr_check(ap_dm_peer_gate($scam) === 'open', 'replying after a decline reopens the conversation');
$db->exec("DELETE FROM direct_messages WHERE peer_actor_id = '$scam' AND direction = 'out'");
ap_dm_gate_reset(1);
dmr_check(ap_dm_peer_gate($scam) === 'declined', 'without a reply the decline holds');
ap_dm_peer_set_state($scam, 'accepted', 1);
dmr_check(ap_dm_peer_gate($scam) === 'open', 'accept after decline reopens');

// ---- switch ----
putenv('VAAK_DM_REQUESTS=0');
dmr_check(ap_dm_peer_gate('https://x.test/users/new') === 'open', 'VAAK_DM_REQUESTS=0 turns the gate off');
putenv('VAAK_DM_REQUESTS');

// ---- money hint ----
dmr_check(ap_dm_text_asks_for_money('Please help, donate to buy a tent for my family in Gaza'), 'tent donation plea is flagged');
dmr_check(ap_dm_text_asks_for_money('my campaign https://chuffed.org/project/x'), 'chuffed link is flagged');
dmr_check(ap_dm_text_asks_for_money('paypal.me/someone thanks'), 'paypal link is flagged');
dmr_check(!ap_dm_text_asks_for_money('Thinking about Gaza today, sending love to my family'), 'topic alone is not flagged');
dmr_check(!ap_dm_text_asks_for_money('Want to grab lunch?'), 'plain chat is not flagged');

// ---- wiring in the app (source checks) ----
$adminSrc = (string) file_get_contents($root . '/api/ap-admin.php');
$dbSrc = (string) file_get_contents($root . '/api/ap-db.php');
$entSrc = (string) file_get_contents($root . '/api/ap-masto-entities.php');
dmr_check(str_contains($adminSrc, "\$action === 'dm_request_action'"), 'Accept/Decline has its own POST handler');
dmr_check(!str_contains($adminSrc, "WHERE owner_user_id = ? AND direction = 'in' AND read_at IS NULL AND deleted_at IS NULL\n             ORDER BY id DESC LIMIT 1"), 'no raw unread-DM tip query bypasses the gate');
dmr_check(str_contains($dbSrc, "\$direction === 'in' && ap_dm_peer_gate(\$peer, \$ownerUserId) === 'open'"), 'push only fires for open conversations');
dmr_check(str_contains($entSrc, "ap_dm_list_recent(\$limit * 2, null, true)"), 'Mastodon direct timeline is open-only');
dmr_check(str_contains($entSrc, "if ((\$c['gate'] ?? 'open') !== 'open') {"), 'Mastodon conversations skip requests');

if ($failures) {
    fwrite(STDERR, "dm-requests: FAIL\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "dm-requests: PASS ({$checks} checks)\n";
