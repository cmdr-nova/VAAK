<?php
declare(strict_types=1);

// Exercise real SQL against lookalike accounts, without federation or application bootstrap.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-db.php', [
    'ap_outbox_prefix_pattern', 'ap_mention_interaction_object_id',
    'ap_mention_soft_delete_interaction', 'ap_block_sever_following', 'ap_block_apply_side_effects', 'ap_block_undo_side_effects',
]);
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_at_uri_from_https', 'ap_bsky_cached_at_uri_for_web_url', 'ap_bsky_own_posts_backfill_maybe_enqueue',
]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_now(): string { return '2026-12-25T00:00:00Z'; }
function ap_bsky_crossposts_migrate(): void {}
function ap_bsky_own_posts_backfill_enqueue(int $owner, string $did): void { $GLOBALS['enqueued'][] = [$owner, $did]; }
function isolation_check(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    $GLOBALS['checks']++;
}
$checks = 0;
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE mentions(actor_id TEXT, object_id TEXT, deleted_at TEXT);
    CREATE TABLE followers(host TEXT);
    CREATE TABLE following(host TEXT, owner_actor_id TEXT, actor_id TEXT, follow_activity_id TEXT);
    CREATE TABLE ap_users(id INTEGER PRIMARY KEY, actor_key TEXT, actor_id TEXT);
    CREATE TABLE bsky_posts(bsky_uri TEXT, author_handle TEXT);
    CREATE TABLE bsky_crossposts(bsky_uri TEXT);
    CREATE TABLE bsky_actor_refresh_queue(owner_user_id INTEGER, actor_ref TEXT)');
preg_match('/CREATE TABLE IF NOT EXISTS ap_action_queue \(.*?\);/s',file_get_contents(dirname(__DIR__).'/ap-db.php'),$schema);
$db->exec($schema[0]);
$local = 'https://mkultra.monster/users/a_b';
$db->prepare('INSERT INTO ap_users VALUES(7,?,?)')->execute(['a_b',$local]);
$actor = 'https://remote.example/users/someone';
$note = 'https://mkultra.monster/users/a_b/notes/p!ct%20';
$insert = $db->prepare('INSERT INTO mentions VALUES(?,?,NULL)');
foreach ([$note, str_replace('a_b', 'axb', $note), str_replace('%', 'x', $note)] as $id) {
    $insert->execute([$actor, $id . '#like-legacy']);
}
$insert->execute([$actor . '2', $note . '#like-legacy']);
isolation_check(ap_mention_soft_delete_interaction($actor, $note, 'like') === 1, 'Undo affects a single row');
isolation_check($db->query('SELECT object_id FROM mentions WHERE deleted_at IS NOT NULL')->fetchColumn() === $note . '#like-legacy', 'literal Undo target');

foreach (['a_b.example', 'sub.a_b.example', 'axb.example', 'sub.axb.example'] as $host) {
    $db->prepare('INSERT INTO followers VALUES (?)')->execute([$host]);
    $db->prepare('INSERT INTO following VALUES (?,?,?,?)')->execute([$host,$local,"https://$host/u",$local.'/follows/1']);
    $insert->execute(["https://$host/u", 'object']);
}
$db->beginTransaction();
$result = ap_block_apply_side_effects('domain', 'a_b.example');
isolation_check($result['followers_removed'] === 2 && $result['following_removed'] === 2, 'moderation scope');
$db->commit();
$jobs = $db->query('SELECT * FROM ap_action_queue ORDER BY target_key')->fetchAll(PDO::FETCH_ASSOC);
isolation_check($result['unfollow_queued'] === 2 && array_column($jobs,'owner_user_id') === [7,7], 'queue owner');
isolation_check(json_decode($jobs[0]['payload_json'],true) === ['moderation_undo'=>$local,'follow_id'=>$local.'/follows/1'], 'Undo payload');
isolation_check(array_column($jobs, 'target_key') === ['https://a_b.example/u', 'https://sub.a_b.example/u'], 'unfollow scope');
isolation_check($result['mentions_hidden'] === 2, 'domain mention scope');
$db->exec("UPDATE mentions SET deleted_at='earlier' WHERE actor_id='https://axb.example/u'");
isolation_check(ap_block_undo_side_effects('domain', 'a_b.example')['mentions_restored'] === 2, 'unblock scope');
isolation_check($db->query("SELECT deleted_at FROM mentions WHERE actor_id='https://axb.example/u'")->fetchColumn() === 'earlier', 'unrelated mention remains hidden');

// A second block replaces an old revision only if the domain write commits.
$target = 'https://a_b.example/u';
$db->prepare('INSERT INTO following VALUES (?,?,?,?)')->execute(['a_b.example',$local,$target,$local.'/follows/2']);
$db->prepare('INSERT INTO following VALUES (?,?,?,?)')->execute(['a_b.example',$local,'https://bsky.app/profile/did:plc:fixture',null]);
$db->prepare('INSERT INTO following VALUES (?,?,?,?)')->execute(['a_b.example','https://mkultra.monster/users/axb',$target,null]);
$db->beginTransaction();
$retry = ap_block_apply_side_effects('domain','a_b.example');
isolation_check($retry['following_removed']===3 && $retry['unfollow_queued']===1, 'skip Bluesky and unknown owners');
$changed = $db->query('SELECT * FROM ap_action_queue WHERE revision=2')->fetch(PDO::FETCH_ASSOC);
isolation_check($changed['target_key']===$target && json_decode($changed['payload_json'],true)['follow_id']===$local.'/follows/2','replace follow revision');
$db->rollBack();
isolation_check($db->query('SELECT max(revision) FROM ap_action_queue')->fetchColumn()===1 &&
    $db->query("SELECT count(*) FROM following WHERE host='a_b.example'")->fetchColumn()===3,'rollback preserves follows and queue');

require_once __DIR__ . '/bsky-handle-fixture.php';
fixture_bsky_handle('user.example', 'did:plc:user');
foreach (['axb', 'a_b'] as $key) {
    $uri = "at://did:plc:user/app.bsky.feed.post/$key";
    $db->prepare('INSERT INTO bsky_crossposts VALUES (?)')->execute([$uri]);
    $db->prepare('INSERT INTO bsky_posts VALUES (?,?)')->execute([$uri, 'user.example']);
}
$url = 'https://bsky.app/profile/user.example/post/a_b';
isolation_check(ap_bsky_cached_at_uri_for_web_url($url) === $uri, 'cached post key');
isolation_check(ap_bsky_at_uri_from_https($url) === $uri, 'crosspost key');
$enqueued = [];
foreach (['__vaak_own_posts__:did:web:axb', '__vaak_own_posts__:did:web:a_b2', 'xxvaakxownxpostsxx:did:web:a_b'] as $ref) {
    $db->prepare('INSERT INTO bsky_actor_refresh_queue VALUES (7,?)')->execute([$ref]);
}
ap_bsky_own_posts_backfill_maybe_enqueue(7, 'did:web:a_b');
isolation_check($enqueued === [[7, 'did:web:a_b']], 'lookalike queue keys cannot suppress backfill');
foreach ([':cursor', ''] as $suffix) {
    $db->exec('DELETE FROM bsky_actor_refresh_queue');
    $db->prepare('INSERT INTO bsky_actor_refresh_queue VALUES (7,?)')->execute(['__vaak_own_posts__:did:web:a_b' . $suffix]);
    ap_bsky_own_posts_backfill_maybe_enqueue(7, 'did:web:a_b');
    isolation_check(count($enqueued) === 1, 'exact queue entry suppresses duplicate');
}
// Exercise the admin page's embedded SQL without initializing sessions or fetching timelines.
$admin = file_get_contents(dirname(__DIR__) . '/ap-admin.php');
preg_match_all('/"(SELECT \* FROM (?:outbox_notes|events)\s+WHERE [^"]+)"/', $admin, $matches);
$db->exec('CREATE TABLE outbox_notes(id TEXT, published TEXT, visibility TEXT, kind TEXT);
    CREATE TABLE events(id INTEGER PRIMARY KEY, actor_id TEXT, type TEXT, action_taken TEXT,
        summary TEXT, media_urls TEXT, spoiler_text TEXT, sensitive INTEGER, created_at TEXT)');
$home = 'https://mkultra.monster/users/a_b';
$neighbor = 'https://mkultra.monster/users/axb';
foreach ([$home, $neighbor] as $account) {
    $db->prepare('INSERT INTO outbox_notes VALUES (?,?,?,NULL)')->execute([$account . '/notes/private', '3', 'private']);
    $db->prepare('INSERT INTO outbox_notes VALUES (?,?,?,NULL)')->execute([$account . '/notes/public', '2', 'public']);
}
foreach ([$home, $home . '/', $neighbor, $home . '2'] as $account) {
    $db->prepare("INSERT INTO events(actor_id,type,action_taken,summary,created_at)
        VALUES (?,'Create','log','example','1')")->execute([$account]);
}
$tested = [];
foreach ($matches[1] as $sql) {
    $sql = preg_replace('/\s+/', ' ', $sql);
    if (str_contains($sql, "outbox_notes WHERE id LIKE ? ESCAPE '!'")) {
        $params = [ap_outbox_prefix_pattern($home . '/notes/')];
        if (str_contains($sql, 'published > ?')) {
            array_push($params, '1', 40);
        }
        $expected = [$home . '/notes/private', $home . '/notes/public'];
        $column = 'id';
    } elseif (str_contains($sql, "AND id NOT LIKE ? ESCAPE '!'")) {
        $params = [ap_outbox_prefix_pattern($home . '/')];
        $expected = [$neighbor . '/notes/public'];
        $column = 'id';
    } elseif (str_contains($sql, 'actor_id IS NULL OR actor_id NOT IN (?, ?)')) {
        $params = [$home, $home . '/', '2', '2', 10, 40];
        $expected = [$home . '2', $neighbor];
        $column = 'actor_id';
    } else {
        continue;
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    isolation_check(array_column($st->fetchAll(PDO::FETCH_ASSOC), $column) === $expected, $sql);
    $tested[] = $sql;
}
isolation_check(count($tested) === 5, 'Home seed, live updates, profile preload, local additions and feed extension');
echo "Literal account isolation passed $checks checks\n";
