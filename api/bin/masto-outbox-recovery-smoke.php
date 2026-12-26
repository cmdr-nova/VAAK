<?php
declare(strict_types=1);

// Real recovery and registration functions, isolated tables, no bootstrap or network.
require_once __DIR__ . '/migration-reference-functions.php';
final class RecoveryPdo extends PDO
{
    public int $prepares = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->prepares++;
        return parent::prepare($query, $options);
    }
}
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_masto_lookup_status_by_object_url(string $id, int $depth): ?array { return null; }
function ap_masto_status_from_row(array $row): array { return $row; }
function ap_masto_status_from_as2_note(array $note, string $id): ?array { return ['rendered' => $id]; }
function ap_masto_resolve_status_interaction(int $id): array { return ['status' => ['id' => $id]]; }
function ap_masto_status_from_reblog(array $row, array $original): array { return $original; }

$api = dirname(__DIR__);
reference_load($api . '/ap-db.php', [
    'ap_db_driver', 'ap_db_last_insert_id', 'ap_fix_utf8', 'ap_normalize_visibility',
    'ap_note_addressed_public', 'ap_masto_public_outbox_note', 'ap_masto_register_outbox_row',
    'ap_masto_status_register', 'ap_masto_status_by_note_id', 'ap_masto_reblog_rows',
]);
reference_load($api . '/ap-masto-entities.php', [
    'ap_masto_strip_announce_fragment', 'ap_masto_mention_target_object_id', 'ap_masto_notification_prefetched_status',
    'ap_masto_resolve_our_liked_status', 'ap_masto_own_reblogs_as_statuses',
]);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$dsn = getenv('MASTO_RECOVERY_TEST_PG_DSN') ?: 'sqlite::memory:';
if ($dsn !== 'sqlite::memory:' && !str_starts_with($dsn, 'pgsql:')) {
    throw new InvalidArgumentException('Expected disposable PostgreSQL fixture');
}
$db = new RecoveryPdo($dsn);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pk = 'INTEGER PRIMARY KEY';
if (ap_db_driver() === 'pgsql') {
    $db->exec('SET search_path TO pg_temp, pg_catalog');
    $pk = 'BIGSERIAL PRIMARY KEY';
}
$db->exec('CREATE TEMP TABLE outbox_notes (id TEXT PRIMARY KEY, kind TEXT, visibility TEXT,
    content TEXT, create_id TEXT, published TEXT, raw_create_json TEXT, to_json TEXT, cc_json TEXT)');
$db->exec("CREATE TEMP TABLE masto_statuses (local_id $pk, note_id TEXT UNIQUE, create_id TEXT,
    published TEXT, content_text TEXT, in_reply_to_local_id INTEGER, visibility TEXT, spoiler_text TEXT, sensitive INTEGER)");
$db->exec('CREATE TEMP TABLE direct_messages (object_id TEXT PRIMARY KEY, deleted_at TEXT)');
$db->exec('CREATE TEMP TABLE masto_reblogs (owner_user_id INTEGER, status_id TEXT, object_id TEXT, created_at TEXT)');
$db->exec("INSERT INTO masto_reblogs VALUES (1,'17','remote','2025-01-01'),(2,'18','other','2025-01-01'),
    (1,'bsky-repost-1','https://bsky.app/','2026-01-01'),(1,'nostr:1','nostr:1','2026-01-01'),(1,'19','old','2020-01-01')");
$check(ap_masto_own_reblogs_as_statuses(40, null, 1, '2024-01-01') === [['id' => 17]], 'only recent persisted boosts for this owner');
$base = 'https://mkultra.monster/users/a_b/notes/';
$insert = $db->prepare('INSERT INTO outbox_notes VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$add = static function (string $id, string $kind = 'compose', string $visibility = 'public',
    string $raw = '', string $to = '[]', string $cc = '[]') use ($insert): void {
    $insert->execute([$id, $kind, $visibility, '<p>Rock &amp;   roll</p>', 'create', '2026-01-01', $raw, $to, $cc]);
};
$recover = static function (string $id) use ($db, $check): int {
    $db->prepares = 0;
    $row = ap_masto_resolve_our_liked_status(rtrim($id, '/') . '#like-123');
    $check(($row['note_id'] ?? '') === $id && $row['content_text'] === 'Rock & roll', 'exact share and normalized content');
    return $db->prepares;
};
$add($base . 'one', 'blog');
$small = $recover($base . 'one');
$db->beginTransaction();
for ($i = 0; $i < 1000; $i++) {
    $add("https://mkultra.monster/users/axb/notes/$i");
}
$db->commit();
$add($base . '99/', 'note');
$large = $recover($base . '99/');
$check($large === $small && $large <= 9, 'fixed prepare budget despite 1,000 unrelated posts');
$check($recover($base . 'one') === 1, 'registered target takes one lookup');
foreach (['private','direct','local','unlisted','unknown'] as $v) {
    $add($base . $v, 'note', $v);
    $check(ap_masto_resolve_our_liked_status($base . $v) === null, "skip $v");
}
$add($base . 'dm');
$db->prepare('INSERT INTO direct_messages VALUES (?, ?)')->execute([$base . 'dm/', '2026-01-01']);
$add($base . 'addressed', to: '["actor"]');
$add($base . 'cc', cc: '["as:Public"]');
$add($base . 'raw', raw: '{"to":["Public"],"object":{"to":["actor"]}}');
$add($base . 'other', raw: '{"object":{"id":"https://other.test/n"}}');
$add($base . 'malformed', raw: '{');
$add($base . 'poll', 'poll');
foreach (['dm', 'addressed', 'cc', 'raw', 'other', 'malformed', 'poll'] as $key) {
    $check(ap_masto_resolve_our_liked_status($base . $key) === null, "skip $key");
}
$add($base . 'as2', raw: '{"object":{"to":["as:Public"]}}');
$check(ap_masto_resolve_our_liked_status($base . 'as2') === ['rendered' => $base . 'as2'], 'public AS2 renders without registration');
$check((int) $db->query('SELECT COUNT(*) FROM masto_statuses')->fetchColumn() === 2, 'no unrelated or restricted rows registered');
echo "masto-outbox-recovery PASS ($checks checks, $small/$large prepares)\n";
