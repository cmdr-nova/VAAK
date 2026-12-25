<?php
declare(strict_types=1);

// Exercise the production PHP profile admission and buffered renderer with a
// stale public card. Stub only session, status construction and presentation.
require_once __DIR__ . '/migration-reference-functions.php';
require_once dirname(__DIR__) . '/ap-visibility.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', [
    'admin_profile_row_card_html', 'admin_try_render_outbox_shared_card',
    'admin_outbox_status_current_allowed', 'admin_outbox_current_public_status',
    'admin_render_local_self_thread', 'admin_outbox_is_bsky_import', 'admin_render_outbox_card',
]);

function ap_db(): PDO { return $GLOBALS['db']; }
function admin_owner_user_id(): int { return $GLOBALS['viewer']; }
function ap_db_owner_actor_id_for_user_id(int $id): string {
    return $id === 1 ? 'https://mkultra.monster/users/alice' : 'https://mkultra.monster/users/bob';
}
function vaak_actor_id(): string { return ''; }
function vaak_actor_key(): string { return ''; }
function ap_visibility_ordinary_status_hidden(array $status, int $owner): bool { return $GLOBALS['hidden']; }
function ap_masto_status_by_note_id(string $id): array { return ['id'=>$id]; }
function ap_masto_status_from_row(array $row): array { return $GLOBALS['card']; }
function admin_render_masto_status_card(array $status): void {
    echo '<article>fixture</article>';
    if ($GLOBALS['withdraw']) ap_db()->exec("UPDATE outbox_notes SET visibility='private'");
}
function verify_profile(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}

$checks = 0;
$hidden = $withdraw = false;
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE events (id INTEGER, object_id TEXT, type TEXT, action_taken TEXT, visibility TEXT, actor_id TEXT);
    CREATE TABLE outbox_notes (id TEXT PRIMARY KEY, visibility TEXT, to_json TEXT, cc_json TEXT);
    CREATE TABLE mentions (owner_user_id INTEGER, object_id TEXT, deleted_at TEXT, activity_type TEXT);
    CREATE TABLE followers (owner_actor_id TEXT, actor_id TEXT)');
$author = ap_db_owner_actor_id_for_user_id(1);
$id = $author . '/notes/1';
$row = ['id'=>$id, 'visibility'=>'public'];
$card = ['id'=>'1', 'uri'=>$id, 'visibility'=>'public', 'account'=>['uri'=>$author]];
$db->prepare("INSERT INTO outbox_notes VALUES (?, 'public', '[]', '[]')")->execute([$id]);
$db->prepare('INSERT INTO followers VALUES (?, ?)')->execute([$author, ap_db_owner_actor_id_for_user_id(2)]);
$set = $db->prepare('UPDATE outbox_notes SET visibility=?');
foreach ([0, 1, 2] as $viewer) {
    $set->execute(['public']);
    verify_profile(admin_profile_row_card_html($row, []) === '<article>fixture</article>', "public $viewer");
    $hidden = true;
    verify_profile(admin_profile_row_card_html($row, []) === '', "moderation $viewer");
    $hidden = false;
    $withdraw = true;
    verify_profile(admin_profile_row_card_html($row, []) === '', "withdrawn during paint $viewer");
    $withdraw = false;
    verify_profile(ap_visibility_status_audience_allowed($card, $viewer) === ($viewer !== 0), "personal read $viewer");
    $GLOBALS['ap_visibility_audience_memo'][$viewer][$id] = ['ready'=>true, 'visibility'=>'public'];
    foreach (['private', 'direct', 'local', 'unlisted', 'followers_only'] as $vis) {
        $set->execute([$vis]);
        verify_profile(admin_profile_row_card_html($row, []) === '', "profile $viewer $vis");
        $import = $row + ['raw_create_json'=>'{"object":{"vaakOrigin":"bluesky"}}'];
        verify_profile(admin_profile_row_card_html($import, []) === '', "import fallback $viewer $vis");
        foreach (['quote', 'reblog', 'vaak_quote_preview'] as $field) {
            $parent = ['visibility'=>'public', $field=>($field === 'quote' ? ['quoted_status'=>$card] : $card)];
            verify_profile(admin_outbox_status_current_allowed($parent, 'remote_profile') === ($vis === 'unlisted'),
                "nested $field $viewer $vis");
        }
    }
    unset($GLOBALS['ap_visibility_audience_memo'][$viewer]);
}
$viewer = 1;
$set->execute(['private']);
verify_profile(admin_outbox_status_current_allowed($card, 'home'), 'own Home retains personal access');
$db->exec('DELETE FROM outbox_notes');
verify_profile(admin_profile_row_card_html($row, []) === '', 'deleted note');
$db->exec('DROP TABLE outbox_notes');
verify_profile(admin_profile_row_card_html($row, []) === '', 'unavailable audience store');
echo "profile-public-audience: $checks passed\n";
