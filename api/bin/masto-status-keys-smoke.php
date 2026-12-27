<?php
declare(strict_types=1);
// Actual API dispatch and database lookups, with isolated publish and OAuth adapters.
require __DIR__ . '/migration-reference-functions.php';
require dirname(__DIR__) . '/ap-masto-idempotency.php';
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');
reference_load(dirname(__DIR__).'/ap-mastodon.php', [
    'ap_masto_api', 'ap_masto_input', 'ap_masto_is_filters_path',
]);
reference_load(dirname(__DIR__).'/ap-inbox.php', ['ap_dm_send', 'ap_dm_build_activity']);
reference_load(dirname(__DIR__).'/ap-db.php', [
    'ap_dm_activity_audience_is_direct',
    'ap_masto_status_by_note_id', 'ap_masto_status_by_local_id', 'ap_dm_by_id', 'ap_dm_by_object_id',
]);
final class KeyResponse extends RuntimeException {
    public function __construct(public array $body, int $status) { parent::__construct('', $status); }
}
function ap_masto_json(array $body, int $status = 200): never { throw new KeyResponse($body, $status); }
function ap_masto_require_token(string ...$scopes): void {
    if (!$GLOBALS['allowed'] || !in_array('write:statuses', $scopes, true)) ap_masto_json([], 403);
}
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_masto_status_from_dm(array $row): array { return $row; }
function ap_masto_status_from_row(array $row): array { return $row; }
function ap_is_blocked_actor(string $peer): bool { return $GLOBALS['blocked']; }
function ap_publish_status_text(...$args): array {
    if ($args[0] === '') return ['ok'=>false];
    $note = $GLOBALS['vaak_actor_id'].'/notes/'.bin2hex(random_bytes(8));
    if ($args[9]) $args[9]($note, 'status');
    ap_db()->prepare('INSERT INTO outbox_notes (id) VALUES (?)')->execute([$note]);
    ap_db()->prepare('INSERT INTO masto_statuses (note_id,content_text) VALUES (?,?)')->execute([$note,$args[0]]);
    return ['ok'=>true, 'local_id'=>ap_db()->lastInsertId()];
}
function ap_local_actor_id(): string { return $GLOBALS['vaak_actor_id']; }
function ap_db_default_owner_user_id(): int { return $GLOBALS['vaak_owner_id']; }
function ap_fix_utf8(string $s): string { return $s; }
function ap_plain_text_to_html(string $s): string { return htmlspecialchars($s); }
function ap_resolve_actor_ref(string $s): string { return 'https://example.org/users/somebody'; }
function ap_dm_peer_key(string $peer): string { return $peer; }
function ap_dm_local_recipient(): array { return ['id'=>7]; }
function ap_dm_attachments_for_store(): array { return []; }
function ap_dm_media_items(): array { return []; }
function ap_dm_deliver_local(): bool { $GLOBALS['delivered']++; return true; }
function ap_log(string $s): void {}
function ap_short(string $s): string { return $s; }
function ap_dm_store(array $row): array {
    ap_db()->prepare("INSERT INTO direct_messages(owner_user_id,object_id,direction,peer_actor_id,created_at) VALUES (?,?,?,?,?)")
        ->execute([$row['owner_user_id'],$row['object_id'],$row['direction'],$row['peer_actor_id'],$row['created_at']]);
    return ['ok'=>true, 'id'=>ap_db()->lastInsertId()];
}
function check_key(bool $v, string $label): void {
    if (!$v) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function submit_key(int $owner, string $key, array $body, int $expected = 200): array {
    $GLOBALS['vaak_actor_id'] = "https://mkultra.monster/users/user$owner";
    $GLOBALS['vaak_owner_id'] = $owner;
    $_SERVER['HTTP_IDEMPOTENCY_KEY'] = $key;
    $_POST = $body;
    try {
        ap_masto_api('POST', '/api/v1/statuses');
    } catch (KeyResponse $response) {
        check_key($response->getCode() === $expected, "expected $expected, received ".$response->getCode());
        return $response->body;
    }
    throw new RuntimeException('route returned without a response');
}
$checks = $delivered = 0;
$blocked = false;
$allowed = true;
$api = dirname(__DIR__);
$fixture = tempnam(sys_get_temp_dir(), 'vaak-status-key-');
if (!$fixture) throw new RuntimeException('fixture unavailable');
register_shutdown_function(static function () use ($fixture) { unlink($fixture); });
$db = new PDO('sqlite:'.$fixture);
$plan = vaak_migrate_additive_plan(vaak_migrate_sql_statements(
    file_get_contents($api.'/migrations/20261225_masto_status_keys_postgres.sql')), 'status keys');
check_key($plan['tables'] === ['masto_status_keys'], 'deploy runner accepts migration');
foreach ($plan['statements'] as $sql) {
    if (str_starts_with($sql,'CREATE ')) { $db->exec($sql); $db->exec($sql); }
}
$db->exec('CREATE TABLE masto_statuses(local_id INTEGER PRIMARY KEY, note_id TEXT UNIQUE, content_text TEXT);
    CREATE TABLE outbox_notes(id TEXT PRIMARY KEY);
    CREATE TABLE direct_messages(id INTEGER PRIMARY KEY, owner_user_id INTEGER, object_id TEXT,
        direction TEXT, peer_actor_id TEXT, deleted_at TEXT, created_at TEXT)');
foreach (json_decode(file_get_contents($api.'/fixtures/masto-status-keys.json'),true,512,JSON_THROW_ON_ERROR) as $case) {
    check_key(ap_masto_key_action(100+$case['age'],100,3700,$case['same'],$case['done']) === $case['action'], 'shared key decision');
}
$input = ['status'=>'first post', 'media_ids'=>[1,2], 'visibility'=>'private'];
$first = submit_key(1,'example-header',$input);
$db = new PDO('sqlite:'.$fixture);
check_key(submit_key(1,'example-header',array_reverse($input,true)) === $first, 'replay after restart');
check_key((int)$db->query('SELECT count(*) FROM outbox_notes')->fetchColumn() === 1, 'only one publish');
$stored = json_encode($db->query('SELECT * FROM masto_status_keys')->fetchAll());
check_key(!str_contains($stored,'example-header') && !str_contains($stored,'first post'), 'no raw key or body');
submit_key(1,'example-header',['status'=>'different'],409);
submit_key(1,'example-header',['media_ids'=>[2,1]]+$input,409);
$allowed = false;
submit_key(1,'example-header',$input,403);
$allowed = true;
check_key(submit_key(2,'example-header',$input)['note_id'] !== $first['note_id'], 'account isolation');
$db->exec("UPDATE masto_statuses SET content_text='edited' WHERE local_id=1");
check_key(submit_key(1,'example-header',$input)['content_text'] === 'edited','render current edit');
$db->prepare('DELETE FROM outbox_notes WHERE id=?')->execute([$first['note_id']]);
submit_key(1,'example-header',$input,404);
$db->exec('UPDATE masto_status_keys SET expires_at=0 WHERE owner_user_id=1');
check_key(submit_key(1,'example-header',$input)['note_id'] !== $first['note_id'], 'expired reservation replaced');
submit_key(1,'bad',['status'=>''],422);
submit_key(1,'bad',$input);
$dm = ['status'=>'@somebody@example.org hi', 'visibility'=>'direct'];
$sent = submit_key(1,'direct',$dm);
check_key(submit_key(1,'direct',$dm) === $sent, 'outgoing DM replay');
$blocked = true;
submit_key(1,'direct',$dm,404);
$blocked = false;
$db->exec("UPDATE direct_messages SET deleted_at='deleted'");
submit_key(1,'direct',$dm,404);
check_key((int)$db->query('SELECT count(*) FROM direct_messages')->fetchColumn() === 1 && $delivered === 1,'one DM and delivery');
$_SERVER['HTTP_IDEMPOTENCY_KEY'] = 'concurrent';
$winner = ApMastoStatusKey::start($input);
$other = new PDO('sqlite:'.$fixture);
$loser = ApMastoStatusKey::start($input);
$note = $vaak_actor_id.'/notes/abc';
$winner->claim($note,'status');
$db = $other;
try {
    $loser->claim($vaak_actor_id.'/notes/def','status');
    throw new RuntimeException('concurrent publish admitted');
} catch (KeyResponse $response) {
    check_key($response->getCode() === 409,'atomic claim');
}
submit_key(1,'concurrent',$input,409);
$db->prepare('INSERT INTO outbox_notes(id) VALUES(?)')->execute([$note]);
$db->prepare('INSERT INTO masto_statuses(note_id) VALUES(?)')->execute([$note]);
$db->prepare('UPDATE masto_status_keys SET created_at=created_at-61 WHERE object_id=?')->execute([$note]);
check_key(submit_key(1,'concurrent',$input)['note_id'] === $note,'interrupted completion recovered');
require_once $api . '/ap-maintain-cache.php';
$at = time();
$db->prepare('UPDATE masto_status_keys SET expires_at=? WHERE owner_user_id=2')->execute([$at]);
check_key(ap_maintain_cache_prune($db,$at,true,'masto-status-key-prune') === 1, 'dry run includes exact expiry');
check_key(ap_maintain_cache_prune($db,$at,false,'masto-status-key-prune') === 1, 'remove expired owner only');
check_key(ap_maintain_cache_prune($db,$at,false,'masto-status-key-prune') === 0, 'cleanup idempotent');
check_key(submit_key(1,'concurrent',$input)['note_id'] === $note,'live incomplete reservation still recovers');
submit_key(1,'direct',$dm,404);
check_key($delivered === 1, 'no DM redelivery after cleanup');
$db->exec('DROP TABLE masto_status_keys');
submit_key(1,'cannot-write',$input,503);
check_key(submit_key(1,'',$input)['note_id'] !== submit_key(1,'',$input)['note_id'], 'unkeyed path unchanged');
echo "masto-status-keys: PASS ($checks checks)\n";
