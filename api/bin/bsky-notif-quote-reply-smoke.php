<?php
/** A Bluesky reply or mention that quotes a post keeps the quoted post's URI. */
declare(strict_types=1);

require __DIR__ . '/migration-reference-functions.php';
reference_load(__DIR__ . '/bsky-notif-quote-backfill.php', ['ap_bsky_notification_quotes_backfill']);
reference_load(dirname(__DIR__) . '/ap-bsky.php', ['ap_bsky_record_quoted_post_uri']);

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$own = 'at://did:plc:dame/app.bsky.feed.post/3own';
check(ap_bsky_record_quoted_post_uri(['text' => 'for sure!',
    'embed' => ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => $own, 'cid' => 'bafy']]]) === $own, 'record quote');
check(ap_bsky_record_quoted_post_uri(['text' => 'look',
    'embed' => ['$type' => 'app.bsky.embed.recordWithMedia',
        'record' => ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => $own, 'cid' => 'bafy']],
        'media' => ['$type' => 'app.bsky.embed.images', 'images' => []]]]) === $own, 'recordWithMedia quote');
check(ap_bsky_record_quoted_post_uri(['text' => 'feed',
    'embed' => ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => 'at://did:plc:x/app.bsky.feed.generator/cool']]]) === null, 'feed generator is not a quote');
check(ap_bsky_record_quoted_post_uri(['text' => 'list',
    'embed' => ['$type' => 'app.bsky.embed.record', 'record' => ['uri' => 'at://did:plc:x/app.bsky.graph.list/l1']]]) === null, 'list is not a quote');
check(ap_bsky_record_quoted_post_uri(['text' => 'pics',
    'embed' => ['$type' => 'app.bsky.embed.images', 'images' => []]]) === null, 'images only');
check(ap_bsky_record_quoted_post_uri(['text' => 'plain']) === null, 'no embed');
check(ap_bsky_record_quoted_post_uri(['embed' => ['$type' => 'app.bsky.embed.record',
    'record' => ['uri' => 'at://did:plc:x/app.bsky.feed.post/../evil']]]) === null, 'dot segments refused');

// Ingest writes the quote line for mention/reply rows, not only reason=quote.
$src = (string) file_get_contents(dirname(__DIR__) . '/ap-bsky.php');
check(str_contains($src, "ap_bsky_record_quoted_post_uri(\$record)"), 'mention row reads the record embed');
check(str_contains($src, "ap_bsky_record_quoted_post_uri(\$notif['record'])"), 'ingest warms the quoted post');

// Exercise the CLI declaration without bootstrapping a real account or AppView.
require_once dirname(__DIR__) . '/ap-bsky-urls.php';
const AP_BSKY_PUBLIC_API = 'https://fixture.invalid';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_bsky_xrpc($host, $method, $verb, $params): array
{
    check($method === 'app.bsky.feed.getPosts' && $params['uris'] === $GLOBALS['reply'], 'only eligible rows fetched');
    return ['ok'=>true, 'json'=>['posts'=>[['uri'=>$params['uris'], 'record'=>[
        'embed'=>['$type'=>'app.bsky.embed.record', 'record'=>['uri'=>$GLOBALS['own']]],
    ]]]]];
}
function ap_bsky_notification_subjects_warm(int $owner, array $notifs): int
{
    $GLOBALS['warmed'][] = $owner;
    return count($notifs);
}
function ap_notification_projection_invalidate_owner(int $owner): void { $GLOBALS['invalidated'][] = $owner; }

$dsn = getenv('BSKY_QUOTE_TEST_PG_DSN');
$db = $dsn ? new PDO($dsn, getenv('PGUSER'), getenv('PGPASSWORD')) : new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TEMPORARY TABLE mentions (id INTEGER PRIMARY KEY, owner_user_id INTEGER, activity_type TEXT,
    activity_id TEXT, created_at TEXT, deleted_at TEXT, content TEXT)');
$reply = 'at://did:plc:author/app.bsky.feed.post/reply';
$insert = $db->prepare("INSERT INTO mentions VALUES (?, ?, 'Create', ?, ?, ?, 'reply')");
foreach ([[1,7,null], [2,8,null], [3,7,'deleted']] as [$id,$owner,$deleted]) {
    $insert->execute([$id, $owner, $reply, gmdate('c'), $deleted]);
}
$warmed = $invalidated = [];
$content = static fn() => ap_db()->query('SELECT content FROM mentions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$dry = ap_bsky_notification_quotes_backfill(7, 7, 50, true);
check($dry['ids'] === [1] && $dry['updated'] === 0, 'dry run selects only the active owner row');
check($content() === ['reply','reply','reply'] && !$warmed && !$invalidated, 'dry run leaves storage and caches alone');
$applied = ap_bsky_notification_quotes_backfill(7, 7, 50, false);
check($applied['updated'] === 1 && $content() === [
    "reply\n\n↪ QT https://bsky.app/profile/did:plc:dame/post/3own", 'reply', 'reply'
], 'only the intended notification changes');
check(ap_bsky_notification_quotes_backfill(7, 7, 50, false)['rows'] === 0, 'second run skips repaired rows');
check($warmed === [7] && $invalidated === [7], 'only the affected owner refreshed once');

echo "bsky-notif-quote-reply-smoke PASS {$checks} checks\n";
