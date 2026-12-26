<?php
declare(strict_types=1);
/**
 * A local reply in a Bluesky-origin thread notifies the local parent and any
 * locally mentioned user, and does not queue ActivityPub delivery or fan-out.
 * SQLite in memory; no network.
 */
$api = getenv('VAAK_BSKY_THREAD_API') ?: dirname(__DIR__);
if (!function_exists('reference_load')) {
    require __DIR__ . '/migration-reference-functions.php';
}
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');

if (!defined('LOCAL_ACTOR')) {
    define('LOCAL_ACTOR', 'https://mkultra.monster/users/shana_flux');
}

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$GLOBALS['pdo']->exec('CREATE TABLE remote_actors (actor_id TEXT, username TEXT, host TEXT, updated_at TEXT)');
$GLOBALS['pdo']->exec('CREATE TABLE outbox_notes (
    id TEXT PRIMARY KEY, in_reply_to TEXT, raw_create_json TEXT, published TEXT, visibility TEXT
)');
$GLOBALS['pdo']->exec('CREATE TABLE mentions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL,
    owner_actor_id TEXT,
    created_at TEXT,
    activity_id TEXT,
    object_id TEXT,
    actor_id TEXT,
    type TEXT,
    content TEXT,
    in_reply_to TEXT,
    deleted_at TEXT,
    media_urls TEXT,
    activity_type TEXT,
    spoiler_text TEXT NOT NULL DEFAULT \'\',
    sensitive INTEGER NOT NULL DEFAULT 0,
    ask_actor TEXT NOT NULL DEFAULT \'\',
    ask_question TEXT NOT NULL DEFAULT \'\',
    ask_answer TEXT NOT NULL DEFAULT \'\',
    UNIQUE(owner_user_id, object_id)
)');
$GLOBALS['pdo']->exec('CREATE TABLE ap_notification_projection (
    owner_user_id INTEGER NOT NULL,
    notification_id TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, notification_id)
)');
$GLOBALS['pdo']->exec('CREATE TABLE ap_publish_delivery_queue (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER,
    note_id TEXT UNIQUE,
    payload_json TEXT,
    status TEXT,
    priority INTEGER,
    attempts INTEGER,
    next_attempt_at TEXT,
    created_at TEXT,
    updated_at TEXT
)');
$GLOBALS['pdo']->exec('CREATE TABLE ap_fanout_delivery_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_key TEXT)');
$GLOBALS['pdo']->exec("INSERT INTO remote_actors VALUES
    ('https://example.social/users/alice', 'alice', 'example.social', '2026-10-18')");
$GLOBALS['pdo']->exec("INSERT INTO ap_notification_projection VALUES (1, 'stale'), (4, 'stale')");

$users = [
    'https://mkultra.monster/users/cmdr_nova' => ['id' => 1, 'actor_id' => 'https://mkultra.monster/users/cmdr_nova', 'actor_key' => 'cmdr_nova'],
    'https://mkultra.monster/users/shana_flux' => ['id' => 2, 'actor_id' => 'https://mkultra.monster/users/shana_flux', 'actor_key' => 'shana_flux'],
    'https://mkultra.monster/users/ada' => ['id' => 4, 'actor_id' => 'https://mkultra.monster/users/ada', 'actor_key' => 'ada'],
];
$parent = 'https://mkultra.monster/users/cmdr_nova/notes/imported';
$GLOBALS['pdo']->prepare('INSERT INTO outbox_notes (id, in_reply_to, raw_create_json, published, visibility) VALUES (?,?,?,?,?)')
    ->execute([$parent, null, '{"object":{"vaakOrigin":"bluesky"}}', '2026-10-19T00:00:00Z', 'public']);

function ap_db(): PDO { return $GLOBALS['pdo']; }
function ap_db_now(): string { return '2026-10-27T00:00:00Z'; }
function ap_fix_utf8(string $value): string { return $value; }
function ap_log(string $message): void { $GLOBALS['logs'][] = $message; }
function ap_short(string $value): string { return $value; }
function ap_local_actor_id(): string { return 'https://mkultra.monster/users/shana_flux'; }
function ap_local_user_by_actor_id(string $actorId): ?array
{
    return $GLOBALS['users'][rtrim($actorId, '/')] ?? null;
}
function ap_local_user_by_username(string $username): ?array
{
    foreach ($GLOBALS['users'] as $user) {
        if ($user['actor_key'] === strtolower($username)) {
            return $user;
        }
    }
    return null;
}
function ap_db_owner_user_id_for_actor(string $actor): int
{
    $user = ap_local_user_by_actor_id($actor);
    return is_array($user) ? (int) $user['id'] : 0;
}
function ap_user_is_blocked(?string $actor, ?string $host, int $owner): bool { return false; }
function ap_media_by_local_ids(array $ids): array { return $ids===[7] ? [['local_id'=>7]] : []; }
function ap_media_attach_to_status(array $ids, int $status): void {
    notify_check($ids===[7] && $status===42 && ap_db()->inTransaction(), 'scheduled media attached within commit');
}
reference_load($api.'/ap-r2.php', ['ap_media_as2_attachments','ap_note_add_model_notice']);
function ap_normalize_visibility(string $visibility): string { return $visibility !== '' ? $visibility : 'public'; }
function ap_plain_text_to_html(string $text): string { return '<p>' . htmlspecialchars($text, ENT_QUOTES) . '</p>'; }
function ap_note_interaction_policy_for_actor(string $key): array { return []; }
function ap_create_finalize(array $create): array { return $create; }
function ap_outbox_store(array $note): void
{
    ap_db()->prepare('INSERT INTO outbox_notes (id, in_reply_to, raw_create_json, published, visibility) VALUES (?,?,?,?,?)')
        ->execute([
            $note['id'] ?? '',
            $note['in_reply_to'] ?? null,
            $note['raw_create_json'] ?? '',
            $note['published'] ?? ap_db_now(),
            $note['visibility'] ?? 'public',
        ]);
}
function ap_masto_status_register(string $noteId, string $createId, string $published, string $text, ?int $replyLocalId, string $spoiler, bool $sensitive, string $visibility): int
{
    if (ap_db()->inTransaction()) {
        ap_db()->prepare('UPDATE outbox_notes SET create_id=? WHERE id=?')->execute([$createId,$noteId]);
        ap_db()->prepare('INSERT INTO masto_statuses VALUES(42,?,?,?)')->execute([$noteId,$createId,$visibility]);
    }
    return 42;
}
function ap_metrics_record(mixed ...$args): void {}
function ap_timeline_fanout_local_status(int $owner, array $entry, array $views): void {}
function ap_masto_mention_from_actor(string $actorId): array
{
    $actorId = rtrim($actorId, '/');
    if (preg_match('#^https://mkultra\.monster/users/([A-Za-z0-9_]+)$#', $actorId, $m)) {
        return ['id' => '1', 'username' => $m[1], 'url' => $actorId, 'acct' => $m[1]];
    }
    $user = basename($actorId);
    $host = (string) parse_url($actorId, PHP_URL_HOST);
    return ['id' => '9', 'username' => $user, 'url' => $actorId, 'acct' => $user . '@' . $host];
}
function ap_deliver_public_activity(array $activity, array $extra = [], bool $pending = false): array
{
    ap_db()->prepare('INSERT INTO ap_fanout_delivery_queue (activity_key) VALUES (?)')->execute(['public']);
    return ['delivered' => 1, 'queued' => 1, 'bridgy' => true];
}
function ap_deliver_followers_activity(array $activity, array $extra = []): array
{
    ap_db()->prepare('INSERT INTO ap_fanout_delivery_queue (activity_key) VALUES (?)')->execute(['followers']);
    return ['delivered' => 1, 'queued' => 1, 'bridgy' => false];
}
function ap_deliver_fanout_background(array $activity, array $inboxes, string $keyId, string $priv): bool
{
    ap_db()->prepare('INSERT INTO ap_fanout_delivery_queue (activity_key) VALUES (?)')->execute(['fanout']);
    return true;
}
function ap_bsky_crosspost_status(mixed ...$args): array
{
    $GLOBALS['bsky_mirrors'][] = $args;
    return ['ok' => true, 'skipped' => true, 'error' => 'fixture'];
}
function ap_bsky_local_note_id_for_at_uri(string $uri, int $owner = 0, bool $allowFetch = true): ?string
{
    return null;
}

$GLOBALS['users'] = $users;
$GLOBALS['logs'] = [];
$GLOBALS['bsky_mirrors'] = [];

reference_load(__DIR__ . '/bsky-thread-local-notify-backfill.php', ['ap_bsky_thread_local_notify_backfill']);
reference_load($api . '/ap-masto-entities.php', [
    'ap_masto_content_with_mentions',
    'ap_masto_repair_at_hash_tags',
    'ap_masto_unglue_bare_handles',
    'ap_masto_unglue_host_mentions',
    'ap_masto_resolve_bare_username',
    'ap_masto_resolve_bsky_handle_actor',
    'ap_masto_linkify_hashtags_escaped',
    'ap_masto_tag_url',
]);
reference_load($api . '/ap-db.php', [
    'ap_mention_store',
    'ap_notification_projection_invalidate_owner',
]);
reference_load($api . '/ap-inbox.php', [
    'ap_reply_parent_is_bluesky_side',
    'ap_publish_local_actor_from_note',
    'ap_publish_local_reply_recipient_actors',
    'ap_publish_notify_local_reply_participants',
    'ap_publish_status_text',
]);

$checks = 0;
function notify_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

$reserved = [];
$result = ap_publish_status_text(
    '@ada @kryptospider.bsky.social @alice@example.social hello',
    $parent,
    null,
    [],
    '',
    false,
    null,
    null,
    'public',
    static function (string $object, string $kind) use (&$reserved): void {
        $st = ap_db()->prepare('SELECT 1 FROM outbox_notes WHERE id = ?');
        $st->execute([$object]);
        notify_check(!$st->fetchColumn(), 'reserve before outbox persistence');
        $reserved[] = [$object, $kind];
    }
);
notify_check($reserved === [[$result['note_id'], 'status']], 'reserve the published object once');
notify_check(!empty($result['ok']), 'bluesky-thread reply publishes');
$noteId = (string) ($result['note_id'] ?? '');
notify_check(str_starts_with($noteId, 'https://mkultra.monster/users/shana_flux/notes/'), 'reply is a local note');

$owners = ap_db()->query('SELECT owner_user_id, actor_id, activity_type, in_reply_to FROM mentions ORDER BY owner_user_id')->fetchAll();
notify_check(array_column($owners, 'owner_user_id') === [1, 4], 'parent author and the local mention each get one mentions row');
notify_check($owners[0]['actor_id'] === 'https://mkultra.monster/users/shana_flux', 'notification actor is the replier');
notify_check($owners[0]['activity_type'] === 'Create' && $owners[0]['in_reply_to'] === $parent, 'notification is a reply to the bluesky-origin parent');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM ap_publish_delivery_queue')->fetchColumn() === 0, 'publish delivery queue stays empty');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM ap_fanout_delivery_queue')->fetchColumn() === 0, 'fan-out delivery queue stays empty');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM ap_notification_projection')->fetchColumn() === 0, 'notification projection is cleared for the Rust list');

$stored = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id = ?');
$stored->execute([$noteId]);
$create = json_decode((string) $stored->fetchColumn(), true);
$tags = is_array($create['object']['tag'] ?? null) ? $create['object']['tag'] : [];
$hrefs = [];
foreach ($tags as $tag) {
    if (is_array($tag) && strcasecmp((string) ($tag['type'] ?? ''), 'Mention') === 0) {
        $hrefs[] = (string) ($tag['href'] ?? '');
    }
}
sort($hrefs);
notify_check($hrefs === ['https://mkultra.monster/users/ada'], 'only the local mention stays on the note');
notify_check(!str_contains(json_encode($create['to'] ?? []) . json_encode($create['cc'] ?? []), 'example.social'), 'remote mention is not addressed');
notify_check(!str_contains(json_encode($create), 'bsky.app'), 'bluesky handle is not an ActivityPub address');
notify_check($GLOBALS['bsky_mirrors'] !== [], 'bluesky mirror still runs without a delivery queue');

$gap = 'https://mkultra.monster/users/shana_flux/notes/oldgap';
ap_db()->prepare('INSERT INTO outbox_notes (id, in_reply_to, raw_create_json, published, visibility) VALUES (?,?,?,?,?)')->execute([
    $gap,
    $parent,
    json_encode([
        'id' => $gap . '/create',
        'type' => 'Create',
        'actor' => 'https://mkultra.monster/users/shana_flux',
        'object' => [
            'id' => $gap,
            'type' => 'Note',
            'content' => '<p><span class="h-card"><a href="https://mkultra.monster/users/ada" class="u-url mention">@ada</a></span> later</p>',
            'inReplyTo' => $parent,
        ],
    ]),
    '2026-10-20T00:00:00Z',
    'public',
]);
$dry = ap_bsky_thread_local_notify_backfill(false, '2026-10-18T00:00:00Z', 50);
$dryIds = array_column($dry['missing'], 'note_id');
notify_check(in_array($gap, $dryIds, true), 'dry run lists the reply that has no local notification');
notify_check(!in_array($noteId, $dryIds, true), 'dry run skips the reply that already notified its local recipients');
notify_check($dry['applied'] === 0, 'dry run inserts nothing');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM mentions WHERE object_id = ' . ap_db()->quote($gap))->fetchColumn() === 0, 'dry run leaves the mentions table unchanged');
$applied = ap_bsky_thread_local_notify_backfill(true, '2026-10-18T00:00:00Z', 50);
notify_check($applied['applied'] === 1, 'apply repairs the missing reply');
$repaired = ap_db()->query('SELECT owner_user_id FROM mentions WHERE object_id = ' . ap_db()->quote($gap) . ' ORDER BY owner_user_id')->fetchAll(PDO::FETCH_COLUMN);
notify_check(array_map('intval', $repaired) === [1, 4], 'apply writes the parent and the local mention');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM ap_publish_delivery_queue')->fetchColumn() === 0, 'repair does not queue delivery');
notify_check((int) ap_db()->query('SELECT COUNT(*) FROM ap_fanout_delivery_queue')->fetchColumn() === 0, 'repair does not queue fan-out');

// The scheduled path commits the mirror job with the Note. It must neither
// mirror inline as well nor turn that job into an ActivityPub delivery.
function ap_db_session_owner_user_id(): int { return 2; }
function ap_jobs_enqueue(string $name): bool { return true; }
function ap_redis_queue_push(string $queue, string $id): bool {
    $GLOBALS['wake'][] = [$queue, $id, ap_db()->inTransaction()];
    return true;
}
require_once $api.'/ap-scheduled-posts.php';
ap_db()->exec("ALTER TABLE outbox_notes ADD COLUMN create_id TEXT;
    CREATE TABLE masto_statuses(local_id INTEGER PRIMARY KEY,note_id TEXT,create_id TEXT,visibility TEXT);
    CREATE TABLE ap_post_queue(id INTEGER PRIMARY KEY,state TEXT,owner_user_id INTEGER,owner_actor_id TEXT,
        claimed_at TEXT,attempts INTEGER,published_note_id TEXT,published_at TEXT,updated_at TEXT,last_error TEXT);
    INSERT INTO ap_post_queue VALUES (1,'publishing',2,'https://mkultra.monster/users/shana_flux','lease',1,NULL,NULL,NULL,NULL)");
$row = ap_db()->query('SELECT * FROM ap_post_queue')->fetch();
$mirrors = count($GLOBALS['bsky_mirrors']);
$scheduled = ap_publish_status_text('scheduled reply', $parent, mediaLocalIds:[7], scheduledStore:
    static fn(string $id,array $payload,callable $store): int => ap_queue_store_claim($row,$id,$payload,$store));
$job = ap_db()->query('SELECT * FROM ap_publish_delivery_queue')->fetch();
$payload = json_decode($job['payload_json'],true);
notify_check($scheduled['ok'] && $job['note_id']===$scheduled['note_id'] && $job['owner_user_id']===2, 'scheduled reply queued once');
notify_check($payload['skip_fedi'] && !$payload['skip_bsky'] && $payload['local_id']===42, 'mirror only');
notify_check($GLOBALS['wake']===[['publish-delivery',$job['note_id'],false]], 'wake only after commit');
notify_check(count($GLOBALS['bsky_mirrors'])===$mirrors && (int) ap_db()->query('SELECT COUNT(*) FROM ap_fanout_delivery_queue')->fetchColumn()===0,
    'no duplicate inline delivery');

// Exercise the real composer with an in-memory cover. Stop before wake-up.
$cover = ['owner_user_id'=>2, 'local_id'=>99, 'public_url'=>'https://example.test/cover',
    'mime'=>'image/png', 'description'=>'Cover alt', 'width'=>640, 'height'=>480];
try {
    ap_publish_status_text('scheduled cover', $parent, scheduledStore:
        static function (string $id, array $payload, callable $store): int {
            notify_check($payload['media_local_ids']===[], 'source cover ID never reaches delivery');
            ap_db()->beginTransaction();
            try {
                ap_db()->exec('DELETE FROM masto_statuses');
                $store();
                $read = ap_db()->prepare('SELECT raw_create_json FROM outbox_notes WHERE id=?');
                $read->execute([$id]);
                $image = json_decode($read->fetchColumn(), true)['object']['attachment'][0];
                notify_check($image['url']==='https://example.test/cover' && $image['name']==='Cover alt'
                    && $image['width']===640 && $image['height']===480, 'scheduled AS2 cover and alt text');
            } finally {
                ap_db()->rollBack();
            }
            throw new ScheduledPostClaimLost();
        }, scheduledCover:$cover);
    throw new LogicException('Expected interrupted cover fixture');
} catch (ScheduledPostClaimLost $e) {}
echo "bsky-thread-local-notify-smoke: {$checks} checks passed\n";
