<?php
declare(strict_types=1);
/**
 * Per-post reply and quote controls (api/ap-post-policy.php): values,
 * the Note interactionPolicy, the stored choice, and the Bluesky
 * threadgate/postgate records. No network; SQLite in memory.
 */
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function ap_db(): PDO { return $GLOBALS['db']; }
require dirname(__DIR__) . '/ap-post-policy.php';

$fails = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) {
        $fails++;
        fwrite(STDERR, "FAIL: $what\n");
    }
};
$public = 'https://www.w3.org/ns/activitystreams#Public';
$followers = 'https://www.w3.org/ns/activitystreams#Followers';

$check(ap_post_policy_normalize('Followers') === 'followers', 'case folded');
$check(ap_post_policy_normalize('public') === 'anyone', 'Mastodon public = anyone');
$check(ap_post_policy_normalize('') === null && ap_post_policy_normalize('everyone') === null && ap_post_policy_normalize(['nobody']) === null, 'unknown = account default');

ap_post_policy_pending_set(['reply' => '', 'quote' => '']);
$check(ap_post_policy_pending() === null, 'two defaults set nothing');
ap_post_policy_pending_set(['reply' => 'nobody', 'quote' => '']);
$pending = ap_post_policy_pending();
$check($pending === ['reply' => 'nobody', 'quote' => null], 'one choice kept, other left to the account');

$doc = ap_post_policy_interaction_doc(['reply_policy' => 'anyone', 'quote_policy' => 'followers'], $pending);
$check($doc['canReply']['automaticApproval'] === [], 'reply: only me');
$check($doc['canQuote']['automaticApproval'] === [$followers], 'quote: account setting');
$doc = ap_post_policy_interaction_doc([], ['reply' => null, 'quote' => 'anyone']);
$check($doc['canReply']['automaticApproval'] === [$public] && $doc['canQuote']['automaticApproval'] === [$public], 'missing account setting = anyone');
ap_post_policy_pending_set(null);
$check(ap_post_policy_pending() === null, 'cleared after publish');

ap_db()->exec('CREATE TABLE post_interaction_policies (note_id TEXT PRIMARY KEY, owner_actor_id TEXT NOT NULL,
    reply_policy TEXT NOT NULL, quote_policy TEXT NOT NULL, created_at TEXT NOT NULL)');
$note = 'https://mkultra.monster/users/luna/notes/abc';
ap_post_policy_save($note . '/', 'https://mkultra.monster/users/luna/', ['reply' => 'followers', 'quote' => null], ['quote_policy' => 'nobody']);
$check(ap_post_policy_for_note($note) === ['reply' => 'followers', 'quote' => 'nobody'], 'stored with the account setting filled in');
$check(ap_post_policy_for_note('https://mkultra.monster/users/luna/notes/other') === null, 'other posts follow the account');
ap_post_policy_save('not-a-url', 'x', ['reply' => 'nobody'], []);
$check((int) ap_db()->query('SELECT COUNT(*) FROM post_interaction_policies')->fetchColumn() === 1, 'bad note id not stored');

$at = 'at://did:plc:abc123/app.bsky.feed.post/3lxyz';
$recs = ap_post_policy_bsky_records($at, ['reply' => 'followers', 'quote' => 'followers'], false);
$check(count($recs) === 2, 'threadgate and postgate');
$check($recs[0]['collection'] === 'app.bsky.feed.threadgate' && $recs[0]['record']['post'] === $at
    && $recs[0]['record']['allow'] === [['$type' => 'app.bsky.feed.threadgate#followerRule']], 'followers can reply on Bluesky');
$check($recs[1]['collection'] === 'app.bsky.feed.postgate'
    && $recs[1]['record']['embeddingRules'] === [['$type' => 'app.bsky.feed.postgate#disableRule']], 'no follower quotes on Bluesky: quotes off');
$recs = ap_post_policy_bsky_records($at, ['reply' => 'nobody', 'quote' => 'anyone'], false);
$check(count($recs) === 1 && $recs[0]['record']['allow'] === [], 'only me: nobody can reply');
$check(ap_post_policy_bsky_records($at, ['reply' => 'nobody', 'quote' => 'anyone'], true) === [], 'no threadgate on a reply');
$check(ap_post_policy_bsky_records('at://did:plc:abc/app.bsky.feed.like/1', ['reply' => 'nobody', 'quote' => 'nobody'], false) === [], 'only posts');

if ($fails > 0) {
    fwrite(STDERR, "post-policy: FAIL ($fails of $checks)\n");
    exit(1);
}
echo "post-policy: PASS ($checks checks)\n";
