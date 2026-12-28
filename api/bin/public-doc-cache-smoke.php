<?php
declare(strict_types=1);

/**
 * Public ActivityPub documents, persistent Postgres sessions, and the
 * Bluesky-follow actor index. No Redis and no Postgres. Proves the Pleroma
 * note shape, 304 rules, the skip-scan, and that deploy builds
 * idx_events_action_actor concurrently outside the additive loop.
 */

require_once dirname(__DIR__) . '/ap-public-doc.php';
require_once dirname(__DIR__) . '/ap-bsky.php';
require_once dirname(__DIR__, 2) . '/deploy/remote/migrate.php';

$failures = [];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures[] = $label;
    }
};

$noteId = 'https://mkultra.monster/users/cmdr_nova/notes/bc15ca933555c8aa';
$at = 'at://did:plc:example/app.bsky.feed.post/abc';
$note = ap_as2_pleroma_document([
    'type' => 'Note',
    'id' => $noteId,
    'content' => '<p></p>',
    'url' => [
        'https://bsky.app/profile/example/post/abc',
        $noteId,
        ['type' => 'Link', 'rel' => 'alternate', 'href' => $at],
    ],
    'blueskyUri' => $at,
    'blueskyCid' => 'bafyrei',
    'attachment' => [[
        'type' => 'Document',
        'mediaType' => 'video/mp4',
        'url' => 'https://cdn.example/video.mp4',
    ]],
    'alsoKnownAs' => ['at://did:plc:example'],
]);
$check($note['url'] === $noteId, 'note url is the https id, not a list');
$check(($note['blueskyUri'] ?? '') === $at, 'blueskyUri stays on the note');
$check(($note['blueskyCid'] ?? '') === 'bafyrei', 'blueskyCid stays on the note');
$check(($note['content'] ?? '') === '<p>&#8203;</p>', 'empty media text is a zero-width space');
$check(($note['alsoKnownAs'][0] ?? '') === 'at://did:plc:example', 'alsoKnownAs at:// is left in place');
$check(($note['attachment'][0]['url'] ?? '') === 'https://cdn.example/video.mp4', 'attachment url stays https');
$check(!str_contains(json_encode($note['url']), 'at://'), 'url value has no at://');
$again = ap_as2_pleroma_document($note);
$check($again === $note, 'normalizer is idempotent');

$plain = ap_as2_pleroma_document([
    'type' => 'Note',
    'id' => $noteId,
    'content' => '<p>Hello</p>',
    'url' => $noteId,
    'attachment' => [['type' => 'Document', 'url' => 'https://cdn.example/a.jpg']],
]);
$check($plain['content'] === '<p>Hello</p>' && $plain['url'] === $noteId, 'captioned media keeps its text and https url');

$noMedia = ap_as2_pleroma_document([
    'type' => 'Note',
    'id' => $noteId,
    'content' => '<p></p>',
    'url' => $noteId,
]);
$check($noMedia['content'] === '<p></p>', 'empty text without media is unchanged');

$actor = ap_as2_pleroma_document([
    'type' => 'Person',
    'id' => 'https://mkultra.monster/users/cmdr_nova',
    'url' => 'https://mkultra.monster/users/cmdr_nova',
    'alsoKnownAs' => ['at://did:plc:example'],
    'attachment' => [['type' => 'PropertyValue', 'name' => 'Site', 'value' => 'https://example.com']],
]);
$check($actor['url'] === 'https://mkultra.monster/users/cmdr_nova', 'actor url stays the https id');
$check(!array_key_exists('alsoKnownAs', $actor), 'an actor at:// alias is not left on alsoKnownAs');
$check(($actor['blueskyDid'] ?? '') === 'at://did:plc:example', 'an actor at:// alias is kept on blueskyDid');
$check(($actor['attachment'][0]['value'] ?? '') === 'https://example.com', 'profile fields are not rewritten');
$kept = ap_as2_pleroma_document([
    'type' => 'Person',
    'id' => 'https://mkultra.monster/users/cmdr_nova',
    'alsoKnownAs' => ['https://example.com/users/other', 'at://did:plc:example'],
], false);
$check($kept['alsoKnownAs'] === ['https://example.com/users/other', 'at://did:plc:example'], 'non-Pleroma delivery keeps the at:// actor alias');
$check(!isset($kept['blueskyDid']), 'keeping the alias does not invent blueskyDid');
$check(ap_public_doc_is_pleroma_fetcher('Pleroma 2.6.0; https://example.test <a@example.test>'), 'a Pleroma fetcher is recognized');
$check(ap_public_doc_is_pleroma_fetcher('Akkoma 3.13.2; https://example.test'), 'an Akkoma fetcher is recognized');
$check(ap_public_doc_is_pleroma_fetcher('facebookexternalua'), 'the Threads fetcher gets the http(s)-only copy');
$check(!ap_public_doc_is_pleroma_fetcher('facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'), 'Facebook link previews still receive the at:// alias');
$check(!ap_public_doc_is_pleroma_fetcher('Wafrn/1.0'), 'Wafrn still receives the at:// alias');
$check(!ap_public_doc_is_pleroma_fetcher('Bridgy Fed (https://fed.brid.gy/)'), 'Bridgy Fed still receives the at:// alias');
$check(!ap_public_doc_is_pleroma_fetcher('Mastodon/4.3.0'), 'Mastodon still receives the at:// alias');
$check(!ap_public_doc_is_pleroma_fetcher('Misskey/2026.1.0'), 'Misskey still receives the at:// alias');
$check(!ap_public_doc_is_pleroma_fetcher(''), 'a missing user agent still receives the at:// alias');
$_SERVER['HTTP_USER_AGENT'] = 'Pleroma 2.6.0';
$pleromaKey = ap_public_doc_cache_key('https://mkultra.monster/users/cmdr_nova');
$_SERVER['HTTP_USER_AGENT'] = 'Wafrn/1.0';
$publicKey = ap_public_doc_cache_key('https://mkultra.monster/users/cmdr_nova');
unset($_SERVER['HTTP_USER_AGENT']);
$check($pleromaKey !== $publicKey, 'Pleroma and public actor documents do not share a cache entry');
$id = ap_public_doc_local_actor_id('cmdr_nova');
$localActor = [
    'type'=>'Service', 'id'=>$id, 'preferredUsername'=>'cmdr_nova', 'bot'=>true,
    'publicKey'=>['owner'=>$id,'id'=>$id.'#main-key','publicKeyPem'=>'fixture'],
    'inbox'=>$id.'/inbox', 'endpoints'=>['sharedInbox'=>'https://mkultra.monster/inbox'],
    'alsoKnownAs'=>['at://did:plc:example','https://old.example/users/test'],
    '_wafrn_asks'=>'2','_wafrn_allowAsksFrom'=>'mutuals','movedTo'=>'https://new.example/user',
    'manuallyApprovesFollowers'=>true,'discoverable'=>false,'indexable'=>false,
    'interactionPolicy'=>['canFeature'=>['automaticApproval'=>[$id],'manualApproval'=>[]]],
    'attachment'=>[['type'=>'PropertyValue','name'=>'Link','value'=>'example']],
];
$_SERVER['HTTP_USER_AGENT'] = 'facebookexternalua/1.1';
$metaAccept = 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"';
$metaHeaders = ap_public_doc_threads_actor_headers($id, $metaAccept, '"test"');
$check($metaHeaders === [
    'Content-Type: application/activity+json; charset=utf-8',
    'Cache-Control: private, no-store',
    'Vary: Accept, User-Agent, Signature',
    'ETag: W/"test"',
], 'Mastodon-compatible actor headers for the observed Threads request');
$check(ap_public_doc_threads_actor_headers($id, str_replace('; profile=', ';PROFILE = ', $metaAccept), '"test"') === $metaHeaders, 'parameter spacing and case');
foreach ([$noteId, $id.'/featured', $id.'/inbox', 'https://remote.example/users/test'] as $otherId) {
    $check(!ap_public_doc_threads_actor_headers($otherId, $metaAccept, '"test"'), 'no actor headers for '.$otherId);
}
foreach (['application/ld+json', 'application/ld+json; profile="other"', $metaAccept.';q=0', $metaAccept.', application/activity+json;q=0', 'text/html', '*/*'] as $otherAccept) {
    $check(!ap_public_doc_threads_actor_headers($id, $otherAccept, '"test"'), 'no override for '.$otherAccept);
}
foreach (['Mastodon', 'Pleroma', 'Akkoma', 'facebookexternalhit', 'Wafrn'] as $otherAgent) {
    $_SERVER['HTTP_USER_AGENT'] = $otherAgent;
    $check(!ap_public_doc_threads_actor_headers($id, $metaAccept, '"test"'), 'original headers for '.$otherAgent);
}
$_SERVER['HTTP_USER_AGENT'] = 'facebookexternalua/1.1';
$threadsKey = ap_public_doc_cache_key($id);
$check($threadsKey !== $publicKey && $threadsKey !== $pleromaKey, 'Threads has its own actor key');
$check(ap_public_doc_cache_key($noteId) === ap_public_doc_cache_key($noteId,true), 'no extra note variant');
$check(ap_public_doc_cache_key($id.'/featured') === ap_public_doc_cache_key($id.'/featured',true), 'no extra collection variant');
$threads = ap_as2_threads_document($localActor);
$check($threads['webfinger'] === 'cmdr_nova@mkultra.monster', 'canonical WebFinger account');
$check($threads['alsoKnownAs'] === ['https://old.example/users/test'], 'HTTP alias survives');
$check(!array_intersect(['bot','blueskyDid','_wafrn_asks','_wafrn_allowAsksFrom'],array_keys($threads)), 'no extra actor extensions');
foreach (['id','type','publicKey','inbox','endpoints','movedTo','manuallyApprovesFollowers','discoverable','indexable','interactionPolicy','attachment'] as $field) {
    $check($threads[$field] === $localActor[$field], 'preserved actor '.$field);
}
$check(isset($threads['@context'][2]['PropertyValue'],$threads['@context'][2]['automaticApproval']), 'explicit JSON-LD definitions');
$update = ['type'=>'Update','actor'=>$id,'object'=>$localActor,'to'=>[$id.'/followers']];
$check(ap_as2_threads_document($update) === array_replace($update,['object'=>$threads]), 'Update matches GET and retains audience');
$check(ap_as2_threads_document($threads) === $threads, 'normalization is idempotent');
$_SERVER['HTTP_USER_AGENT'] = 'facebookexternalhit/1.1';
$check(ap_public_doc_cache_key($id) === $publicKey, 'Facebook preview remains public');
unset($_SERVER['HTTP_USER_AGENT']);
$actorAgain = ap_as2_pleroma_document($actor);
$check($actorAgain === $actor, 'actor alias normalizer is idempotent');

$mixed = ap_as2_pleroma_document([
    'type' => 'Person',
    'id' => 'https://mkultra.monster/users/cmdr_nova',
    'alsoKnownAs' => [
        'https://example.com/users/other',
        'at://did:plc:example',
        'https://example.com/users/other',
        'did:plc:skip',
        ['href' => 'https://example.com/users/third'],
    ],
]);
$check($mixed['alsoKnownAs'] === ['https://example.com/users/other', 'https://example.com/users/third'], 'actor alsoKnownAs keeps unique https aliases');
$check(($mixed['blueskyDid'] ?? '') === 'at://did:plc:example', 'the first actor at:// alias becomes blueskyDid');

$onlyAt = ap_as2_pleroma_document([
    'type' => ['Service', 'Person'],
    'alsoKnownAs' => 'at://did:plc:example',
]);
$check(!array_key_exists('alsoKnownAs', $onlyAt), 'an actor with only an at:// alias omits alsoKnownAs');
$check(($onlyAt['blueskyDid'] ?? '') === 'at://did:plc:example', 'a single actor at:// string becomes blueskyDid');

$keptDid = ap_as2_pleroma_document([
    'type' => 'Group',
    'blueskyDid' => 'at://did:plc:keep',
    'alsoKnownAs' => ['at://did:plc:other'],
]);
$check(($keptDid['blueskyDid'] ?? '') === 'at://did:plc:keep', 'an existing blueskyDid is not replaced');
$check(!array_key_exists('alsoKnownAs', $keptDid), 'a replaced actor alias is still removed from alsoKnownAs');

$update = ap_as2_pleroma_document([
    'type' => 'Update',
    'object' => [
        'type' => 'Person',
        'alsoKnownAs' => ['https://example.com/users/other', 'at://did:plc:example'],
    ],
]);
$check(($update['object']['alsoKnownAs'] ?? null) === ['https://example.com/users/other'], 'a profile Update keeps the https actor alias');
$check(($update['object']['blueskyDid'] ?? '') === 'at://did:plc:example', 'a profile Update moves at:// off alsoKnownAs');
$check(($update['type'] ?? '') === 'Update', 'Update activities stay Update activities');

$follow = ['type' => 'Follow', 'object' => 'https://example.com/users/other'];
$check(ap_as2_pleroma_document($follow) === $follow, 'Follow delivery is unchanged');
$add = ['type' => 'Add', 'object' => $noteId, 'target' => 'https://mkultra.monster/users/cmdr_nova/collections/featured'];
$check(ap_as2_pleroma_document($add) === $add, 'Add pin delivery is unchanged');

$featured = ap_as2_pleroma_document([
    'type' => 'OrderedCollection',
    'id' => 'https://mkultra.monster/users/cmdr_nova/collections/featured',
    'orderedItems' => [$noteId],
]);
$check($featured['orderedItems'] === [$noteId], 'featured orderedItems stay note ids');

$check(ap_public_doc_is_shared_visibility('public'), 'public notes are cacheable');
$check(ap_public_doc_is_shared_visibility('unlisted'), 'unlisted notes are cacheable');
$check(ap_public_doc_is_shared_visibility(''), 'missing visibility stays on the public cache');
$check(!ap_public_doc_is_shared_visibility('private'), 'followers-only notes are not publicly cached');
$check(!ap_public_doc_is_shared_visibility('direct'), 'direct notes are not publicly cached');
$check(!ap_public_doc_is_shared_visibility('local'), 'local-only notes are not publicly cached');

$etag = '"abc"';
$modified = 'Thu, 16 Oct 2025 00:00:00 GMT';
$check(ap_public_doc_conditional_status($etag, $modified, '"abc"', null) === 304, 'matching If-None-Match is 304');
$check(ap_public_doc_conditional_status($etag, $modified, '*', 'Wed, 01 Jan 2020 00:00:00 GMT') === 304, 'If-None-Match star is 304');
$check(ap_public_doc_conditional_status($etag, $modified, 'W/"abc"', null) === 304, 'weak If-None-Match matches');
$check(ap_public_doc_conditional_status($etag, $modified, '"other"', $modified) === 200, 'a present If-None-Match wins over If-Modified-Since');
$check(ap_public_doc_conditional_status($etag, $modified, null, $modified) === 304, 'If-Modified-Since equal to Last-Modified is 304');
$check(ap_public_doc_conditional_status($etag, $modified, null, 'Wed, 01 Jan 2020 00:00:00 GMT') === 200, 'older If-Modified-Since is 200');
$check(ap_public_doc_conditional_status($etag, '', null, $modified) === 200, 'missing Last-Modified ignores If-Modified-Since');
$check(AP_PUBLIC_DOC_MAX_AGE === 60 && AP_PUBLIC_DOC_CACHE_TTL === 90, 'public cache is 60s and the server copy is 90s');
$check(str_starts_with(ap_public_doc_cache_key('https://mkultra.monster/users/cmdr_nova'), 'vaak:apdoc:v2:'), 'public documents use a new cache generation');
$check(ap_actor_updated_iso('') === null, 'missing profile updated_at omits actor updated');
$check(ap_actor_updated_iso('not-a-date') === null, 'unparseable profile updated_at omits actor updated');
$check(ap_actor_updated_iso('2026-10-21T07:31:23Z') === '2026-10-21T07:31:23Z', 'a real profile timestamp stays on actor updated');
$check(ap_public_doc_http_date('') === '', 'an empty timestamp does not invent Last-Modified');
$check(ap_public_doc_http_date('not-a-date') === '', 'an unparseable timestamp does not invent Last-Modified');
$check(ap_public_doc_http_date('2026-10-21T07:31:23Z') === 'Wed, 21 Oct 2026 07:31:23 GMT', 'a real timestamp becomes Last-Modified');
$check(ap_public_doc_last_modified(null, ['type' => 'OrderedCollection']) === '', 'featured without dates does not invent Last-Modified');
$check(
    ap_public_doc_last_modified(null, ['updated' => '2026-10-21T07:31:23Z', 'published' => '2018-01-01T00:00:00Z']) === 'Wed, 21 Oct 2026 07:31:23 GMT',
    'actor updated wins over published for Last-Modified'
);
$check(ap_public_doc_activityjson_wins('application/activity+json'), 'a Pleroma Accept uses the early cache');
$check(!ap_public_doc_activityjson_wins('text/html, application/activity+json'), 'an equal HTML and activity+json q does not use the early cache');
$check(ap_public_doc_activityjson_wins('application/activity+json, text/html;q=0.1'), 'a higher activity+json q uses the early cache');
$check(!ap_public_doc_activityjson_wins('application/ld+json; profile="https://www.w3.org/ns/activitystreams"'), 'ld+json alone is not the early cache');
$check(!ap_public_doc_activityjson_wins(''), 'a missing Accept is not the early cache');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/users/cmdr_nova';
$check(ap_public_doc_request_cache_id() === 'https://mkultra.monster/users/cmdr_nova', 'the actor URL is the actor cache id');
$_SERVER['REQUEST_URI'] = '/users/cmdr_nova/featured?page=1';
$check(ap_public_doc_request_cache_id() === 'https://mkultra.monster/users/cmdr_nova/collections/featured', 'the short featured URL uses the collection cache id');
$_SERVER['REQUEST_URI'] = '/@cmdr_nova/notes/bc15ca933555c8aa';
$check(ap_public_doc_request_cache_id() === 'https://mkultra.monster/users/cmdr_nova/notes/bc15ca933555c8aa', 'a pinned note URL is its cache id');
$_SERVER['REQUEST_URI'] = '/users/cmdr_nova/outbox';
$check(ap_public_doc_request_cache_id() === null, 'outbox is not a public document cache id');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/users/cmdr_nova';
$check(ap_public_doc_request_cache_id() === null, 'POST does not read the public document cache');
unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);

$proxy = ap_note_attach_bsky_proxy([
    'id' => $noteId,
    'type' => 'Note',
    'url' => $noteId,
    'content' => '<p></p>',
], $at, 'bafyrei');
$check(is_string($proxy['url'] ?? null) && str_starts_with((string) $proxy['url'], 'https://'), 'new Bluesky mirrors store an https url string');
$check(($proxy['blueskyUri'] ?? '') === $at, 'new Bluesky mirrors keep blueskyUri');
$check(!str_contains((string) json_encode($proxy['url']), 'at://'), 'new Bluesky mirrors do not put at:// in url');

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, action_taken TEXT, actor_id TEXT)');
$insert = $db->prepare('INSERT INTO events (action_taken, actor_id) VALUES (?, ?)');
foreach ([
    ['bsky_follow', 'https://bsky.app/profile/did:plc:b'],
    ['bsky_follow', 'https://bsky.app/profile/did:plc:b'],
    ['bsky_follow', 'https://bsky.app/profile/did:plc:a'],
    ['bsky_follow', null],
    ['other', 'https://bsky.app/profile/did:plc:z'],
    ['bsky_follow', 'https://bsky.app/profile/did:plc:a'],
] as $row) {
    $insert->execute($row);
}
$skip = ap_events_distinct_actor_ids_query($db, 'bsky_follow');
sort($skip);
$distinct = $db->query(
    "SELECT DISTINCT actor_id FROM events WHERE action_taken = 'bsky_follow' AND actor_id IS NOT NULL"
)->fetchAll(PDO::FETCH_COLUMN);
sort($distinct);
$check($skip === $distinct, 'skip-scan matches DISTINCT actor ids');
$check(ap_events_distinct_actor_ids_query($db, 'missing') === [], 'an unused action returns no actors');
$check(!in_array('https://bsky.app/profile/did:plc:z', $skip, true), 'other actions stay out of the follow set');

$root = dirname(__DIR__, 2);
$api = dirname(__DIR__);
$schema = (string) file_get_contents($api . '/ap-db.php');
$migrate = (string) file_get_contents($root . '/deploy/remote/migrate.php');
$indexSql = (string) file_get_contents($api . '/migrations/20261016_events_action_actor_postgres.sql');
$inbox = (string) file_get_contents($api . '/ap-inbox.php');
$entities = (string) file_get_contents($api . '/ap-masto-entities.php');
$spec = vaak_migrate_events_action_actor_index_spec();
$flatSql = preg_replace('/\s+/', ' ', $indexSql) ?: '';
$flatCreate = preg_replace('/\s+/', ' ', $spec['create']) ?: $spec['create'];
$check(str_contains($migrate, 'vaak_migrate_events_action_actor_indexes($lock)'), 'migrate.php builds the events index on its autocommit connection');
$check(str_starts_with($spec['create'], 'CREATE INDEX CONCURRENTLY '), 'events index is created concurrently');
$check(str_starts_with($spec['drop'], 'DROP INDEX CONCURRENTLY '), 'invalid events index is dropped concurrently');
$check($spec['create'] === 'CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_action_actor ON events (action_taken, actor_id) WHERE actor_id IS NOT NULL', 'events index matches the partial key');
$check(str_contains($flatSql, $flatCreate), 'SQL file matches the deploy statement');
$check(vaak_migrate_events_action_actor_index_statements('skip') === [], 'a valid events index issues no DDL');
$check(vaak_migrate_events_action_actor_index_statements('create') === [$spec['create']], 'first deploy only creates the events index');
$check(
    vaak_migrate_events_action_actor_index_statements('rebuild') === [$spec['drop'], $spec['create']],
    'an invalid events index is rebuilt concurrently'
);
$files = array_map('basename', vaak_migrate_deploy_sql_files($api));
$check(!in_array('20261016_events_action_actor_postgres.sql', $files, true), 'concurrent events index stays out of the additive loop');
$check(!preg_match('/CREATE\s+INDEX\b[^;]*idx_events_action_actor/', $schema), 'a page load does not build idx_events_action_actor');
$check(str_contains($schema, 'PDO::ATTR_PERSISTENT'), 'Postgres reuses connections');
$check(str_contains($schema, 'DISCARD ALL'), 'a reused session drops leftover state');
$check(str_contains($schema, 'ap_db_postgres_reset_session'), 'each request resets the Postgres session');
$check(str_contains($entities, 'ap_events_distinct_actor_ids('), 'suggestions use the skip-scan helper');
$check(
    substr_count($entities, "AND action_taken IN ('local_accept_followback', ?, 'nostr_follow')") === 2
        && substr_count($entities, 'AND (target_actor = ? OR target_actor = ?)') >= 2,
    'Bluesky follow notification lookups still filter on the target actor'
);
$check(str_contains($inbox, 'ap_as2_pleroma_document($activity, ap_as2_delivery_strips_actor_aliases($host))'), 'delivery keeps at:// aliases (except Threads) while still fixing note urls');
$check(!ap_as2_delivery_strips_actor_aliases('fed.brid.gy'), 'Bridgy deliveries keep the at:// alias');
$check(!ap_as2_delivery_strips_actor_aliases('app.wafrn.net'), 'Wafrn deliveries keep the at:// alias');
$check(ap_as2_delivery_strips_actor_aliases('threads.net') && ap_as2_delivery_strips_actor_aliases('www.threads.com'), 'Threads deliveries drop the at:// alias');
$userFront = (string) file_get_contents($api . '/ap-user.php');
$cmdrFront = (string) file_get_contents($api . '/ap-cmdr-nova.php');
$webfinger = (string) file_get_contents($api . '/ap-webfinger.php');
$hostMeta = (string) file_get_contents($api . '/ap-host-meta.php');
$userEarly = strpos($userFront, 'ap_public_doc_respond_early()');
$userDb = strpos($userFront, "require_once __DIR__ . '/ap-db.php'");
$cmdrEarly = strpos($cmdrFront, 'ap_public_doc_respond_early()');
$cmdrDb = strpos($cmdrFront, "require_once __DIR__ . '/ap-db.php'");
$fingerHit = strpos($webfinger, 'ap_redis_json_get');
$fingerDb = strpos($webfinger, "require_once __DIR__ . '/ap-db.php'");
$check($userEarly !== false && $userDb !== false && $userEarly < $userDb, 'user profiles answer a cache hit before loading the database');
$check($cmdrEarly !== false && $cmdrDb !== false && $cmdrEarly < $cmdrDb, 'cmdr_nova answers a cache hit before loading the database');
$check($fingerHit !== false && $fingerDb !== false && $fingerHit < $fingerDb, 'webfinger cache hits do not load the database');
$check(str_contains($webfinger, 'ap_public_doc_conditional_headers'), 'webfinger sends an ETag');
$check(str_contains($webfinger, 'max-age=' ) || str_contains($webfinger, ', 60)'), 'webfinger stays cacheable for 60 seconds');
$check(str_contains($hostMeta, 'ap_public_doc_conditional_headers'), 'host-meta sends an ETag');
$check(str_contains($hostMeta, '3600'), 'host-meta is cacheable for an hour');
$check(!str_contains($hostMeta, 'ap-db.php'), 'host-meta does not load the database');
$check(str_contains($schema, 'ap_actor_updated_iso('), 'actor documents omit updated when the profile timestamp is missing');

$linkedDid = 'did:plc:linkedaccount';
$session = ['did' => $linkedDid, 'handle' => 'linked.bsky.social'];
$check(ap_bsky_session_did($session) === $linkedDid, 'the mirror reads the DID from the linked session');
$check(ap_bsky_session_did(null) === '', 'a missing Bluesky session has no DID');
$check(ap_bsky_session_did(['did' => 'at://did:plc:nope']) === '', 'an at:// alias is not a session DID');
$served = ap_as2_pleroma_document([
    'type' => 'Person',
    'alsoKnownAs' => ['at://' . $linkedDid],
], true);
$check(ap_bsky_session_did($session) === $linkedDid, 'stripping the served actor alias does not change the linked DID');
$check(!array_key_exists('alsoKnownAs', $served), 'the Pleroma copy of that actor has no alsoKnownAs');
$cursor = 'appview-page-2';
$ref = ap_bsky_own_posts_backfill_ref($linkedDid, $cursor);
$parsed = ap_bsky_own_posts_backfill_parse($ref);
$check($parsed['did'] === $linkedDid && $parsed['cursor'] === $cursor, 'own-post backfill round-trips the session DID and cursor');
$check(ap_bsky_own_posts_backfill_parse(ap_bsky_own_posts_backfill_ref($linkedDid))['did'] === $linkedDid, 'the first backfill page keeps the session DID');
$check(ap_bsky_own_posts_backfill_parse('https://mkultra.monster/users/cmdr_nova')['did'] === '', 'an actor URL is not a backfill DID');
$bsky = (string) file_get_contents($api . '/ap-bsky.php');
$check(str_contains($bsky, 'ap_bsky_session_did($row)'), 'crosspost uses the session DID');
$actorWorker = (string) file_get_contents($api . '/ap-bsky-actor-effects.php');
$check(str_contains($actorWorker, 'ap_bsky_own_posts_backfill_parse($actorRef)'), 'the backfill worker parses the queued session DID');
$check(str_contains($bsky, 'ap_bsky_session_did(is_array($session) ? $session : null)'), 'notification hydration uses the session DID');
$jetstream = (string) file_get_contents($api . '/sql/jetstream-observers.sql');
$check(str_contains($jetstream, 's.did AS did') && str_contains($jetstream, 'FROM bsky_sessions s JOIN ap_users') && str_contains($jetstream, 'u.disabled_at IS NULL'), 'jetstream subscriptions come from linked sessions');
$check(!str_contains($indexSql, 'password') && !str_contains($indexSql, 'postgres://'), 'index file has no credentials');

final class EventsIndexTxPdo extends PDO
{
    public function inTransaction(): bool
    {
        return true;
    }
}
$blocked = false;
try {
    vaak_migrate_events_action_actor_indexes(new EventsIndexTxPdo('sqlite::memory:'));
} catch (RuntimeException $e) {
    $blocked = str_contains($e->getMessage(), 'events action actor index must not run inside a transaction');
}
$check($blocked, 'concurrent events index build refuses an open transaction');

if ($failures !== []) {
    fwrite(STDERR, "public-doc-cache-smoke failed\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "public-doc-cache-smoke ok checks={$checks}\n";
