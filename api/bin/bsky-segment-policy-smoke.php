<?php
declare(strict_types=1);
// Exercise the real splitter, reply chain and XRPC payloads without a live PDS.
require __DIR__ . '/migration-reference-functions.php';
require dirname(__DIR__) . '/ap-post-policy.php';
require dirname(__DIR__) . '/ap-bsky-delivery.php';
require_once dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');
reference_load(dirname(__DIR__) . '/ap-action-queue.php', ['ap_action_queue_make_tid']);
reference_load(dirname(__DIR__) . '/ap-bsky.php', [
    'ap_bsky_mirror_enqueue_now',
    'ap_bsky_crosspost_status', 'ap_bsky_crosspost_status_inner', 'ap_bsky_session_did',
    'ap_bsky_build_segment', 'ap_bsky_write_segment', 'ap_bsky_crosspost_retries_migrate',
    'ap_bsky_crosspost_retry_one', 'ap_bsky_crosspost_retry_mark_done', 'ap_bsky_crosspost_retry_enqueue',
    'ap_bsky_crosspost_should_retry', 'ap_bsky_crosspost_retry_backoff_sec',
    'ap_note_attach_bsky_proxy',
    'ap_bsky_split_thread_text', 'ap_bsky_grapheme_length', 'ap_bsky_reply_parent_did',
]);
require dirname(__DIR__) . '/ap-bsky-retry-effects.php';
const AP_BSKY_POST_GRAPHEME_LIMIT = 300;
const AP_BSKY_CROSSPOST_BUDGET_CLI = 180;
function ap_bsky_budget_begin(): void {}
function ap_bsky_budget_clear(): void {}
function ap_bsky_session_row($owner): ?array {
    return ap_db()->query('SELECT * FROM bsky_sessions WHERE owner_user_id = '.(int)$owner)->fetch() ?: null;
}
function ap_bsky_crosspost_by_note_id($note): ?array { return $GLOBALS['discovered'] ?? null; }
const NOTE = 'https://example.org/users/a/notes/abc';
const ROOT = ['uri' => 'at://did:plc:other/app.bsky.feed.post/root', 'cid' => 'remote'];
function ap_action_queue_bind_owner(int $owner): bool { return $owner === 1; }
function ap_ask_answer_for_note(string $note): ?array { return null; }
function ap_ask_by_id(string $id): ?array { return $GLOBALS['askRow'] ?? null; }
function ap_ask_bluesky_mirror_text(string $answer, array $ask): string { return $ask['question'].' / '.$answer; }
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_fix_utf8(string $s): string { return $s; }
function ap_bsky_build_facets(): array { return []; }
function ap_bsky_budget_exceeded(): bool { return false; }
function ap_bsky_access_token(): array {
    if ($GLOBALS['mode'] === 'before-plan') return ['ok'=>false, 'error'=>'Transient auth timeout'];
    return ['ok'=>true, 'access'=>'fixture-token-must-stay-out'];
}
function ap_bsky_mirror_text(string $s): string { return $s; }
function ap_bsky_resolve_strong_ref(): array { return ROOT; }
function ap_bsky_self_thread_tip_ref(array $ref): array { return $ref; }
function ap_bsky_reply_ref_for_parent(): array { return ['root' => ROOT, 'parent' => ROOT]; }
function ap_bsky_result_is_rate_limited(): bool { return false; }
function ap_bsky_crosspost_save($note, $uri): array { $GLOBALS['tip'] = $uri; return ['bsky_uri'=>$uri]; }
function ap_bsky_post_link_upsert(): ?array { return $GLOBALS['mode'] === 'mapping-error' ? null : ['ok'=>true]; }
function ap_bsky_maybe_sync_pin_after_crosspost(): void {}
// Link cards have their own smoke (bsky-link-card-smoke.php).
function ap_bsky_link_card_embed(): ?array { return null; }
function check_segment(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function ap_bsky_xrpc($host, $method, $verb, $query, $body): array {
    global $calls, $mode;
    $calls[] = [$method, $body];
    if ($mode === 'reject' || ($mode === 'reject-second' && count($calls) === 2)) {
        return ['ok' => false, 'error' => 'gate rejected'];
    }
    if ($mode === 'expire' && count($calls) === 1) return ['ok' => false, 'error' => 'ExpiredToken'];
    global $remote;
    if ($method === 'com.atproto.repo.getRecord') {
        if ($mode === 'offline') return ['ok'=>false, 'status'=>503, 'error'=>'offline'];
        $found = $remote[$query['collection']][$query['rkey']] ?? null;
        if (!$found) return ['ok'=>false, 'status'=>400, 'json'=>['error'=>'RecordNotFound']];
        if ($mode === 'mismatch') $found['value']['text'] = 'a different post';
        return ['ok'=>true, 'json'=>$found];
    }
    $writes = $body['writes'] ?? [['collection'=>$body['collection'],'rkey'=>$body['rkey'],'value'=>$body['record']]];
    $results = [];
    foreach ($writes as $write) {
        $key = $write['rkey'];
        $collection = $write['collection'];
        check_segment(!isset($remote[$collection][$key]), 'no duplicate create');
        $results[] = $remote[$collection][$key] = [
            'uri'=>"at://did:plc:owner/$collection/$key", 'cid'=>"cid-$key", 'value'=>$write['value'],
        ];
    }
    if ($mode === 'lost-second' && count($calls) === 2) return ['ok'=>false, 'error'=>'timed out'];
    if ($mode === 'wrong-target') $results[0]['uri'] = ROOT['uri'];
    if ($method === 'com.atproto.repo.applyWrites') {
        return ['ok'=>true, 'json'=>$mode === 'legacy' ? [] : ['results'=>$results]];
    }
    return ['ok'=>true, 'json'=>$results[0]];
}
function publish_segments(bool $nested, int $count): array {
    $GLOBALS['calls'] = $GLOBALS['remote'] = [];
    $GLOBALS['tip'] = $GLOBALS['discovered'] = null;
    ap_db()->exec('DELETE FROM bsky_delivery');
    ap_db()->exec('DELETE FROM bsky_crosspost_retries');
    ap_db()->prepare('UPDATE masto_statuses SET content_text = ?')->execute([str_repeat('x', 300 * $count)]);
    ap_db()->prepare('UPDATE outbox_notes SET in_reply_to = ?')->execute([$nested ? ROOT['uri'] : null]);
    return ap_bsky_crosspost_status(1, NOTE);
}
$fixture = tempnam(sys_get_temp_dir(), 'vaak-delivery-');
if (!$fixture) throw new RuntimeException('Temporary fixture unavailable');
register_shutdown_function(static function () use ($fixture) { unlink($fixture); });
$db = new PDO('sqlite:'.$fixture);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$sql = file_get_contents(dirname(__DIR__) . '/migrations/20261225_bsky_delivery_postgres.sql');
$migration = vaak_migrate_additive_plan(vaak_migrate_sql_statements($sql), 'bsky_delivery');
check_segment($migration['tables'] === ['bsky_delivery'], 'deploy allowlist accepts the journal');
foreach ($migration['statements'] as $statement) {
    if (str_starts_with($statement, 'CREATE TABLE')) {
        $db->exec($statement);
        $db->exec($statement);
    }
}
ap_bsky_crosspost_retries_migrate();
$db->exec("CREATE TABLE ap_users (id INTEGER, actor_id TEXT, disabled_at TEXT);
    INSERT INTO ap_users VALUES(1,'https://example.org/users/a',NULL);
    CREATE TABLE bsky_sessions (owner_user_id INTEGER,did TEXT,pds_host TEXT);
    INSERT INTO bsky_sessions VALUES(1,'did:plc:owner','https://test.invalid');
    CREATE TABLE masto_statuses (local_id INTEGER,note_id TEXT,visibility TEXT,content_text TEXT,spoiler_text TEXT,in_reply_to_local_id INTEGER);
    CREATE TABLE masto_media (local_id INTEGER,owner_user_id INTEGER,status_local_id INTEGER);
    CREATE TABLE masto_polls (note_id TEXT, status_local_id INTEGER);
    CREATE TABLE ap_publish_delivery_queue (id INTEGER PRIMARY KEY, payload_json TEXT, updated_at TEXT, status TEXT, claimed_at TEXT);
    INSERT INTO ap_publish_delivery_queue(id,status,claimed_at) VALUES(1,'processing','fixture');
    CREATE TABLE outbox_notes (id TEXT PRIMARY KEY, in_reply_to TEXT, raw_create_json TEXT, to_json TEXT, cc_json TEXT, visibility TEXT DEFAULT 'public')");
$db->prepare("INSERT INTO masto_statuses VALUES(1,?,'public','test','',NULL)")->execute([NOTE]);
$db->prepare('INSERT INTO outbox_notes(id,raw_create_json) VALUES (?,?)')
    ->execute([NOTE,json_encode(['object'=>['type'=>'Note','id'=>NOTE]])]);
$db->exec('CREATE TABLE post_interaction_policies (note_id TEXT PRIMARY KEY, owner_actor_id TEXT, reply_policy TEXT, quote_policy TEXT, created_at TEXT)');
$cases = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/bsky-segment-policy.json'), true, 512, JSON_THROW_ON_ERROR);
$mode = 'normal';
foreach ($cases as $case) {
    ap_post_policy_save(NOTE, 'https://example.org/users/a', $case, []);
    $n = count($case['segments']);
    $out = publish_segments($case['nested'], $n);
    check_segment($out['ok'] && count($calls) === $n && count(array_unique($out['uris'])) === $n, 'one write per segment');
    check_segment($out['uri'] === $out['uris'][0] && $tip === $out['uris'][$n - 1], 'root and tip');
    foreach ($calls as $i => [$method, $body]) {
        $expected = $case['segments'][$i];
        $open = $expected === 'open';
        check_segment($method === 'com.atproto.repo.' . ($open ? 'createRecord' : 'applyWrites'), 'write method');
        $post = $open ? $body['record'] : $body['writes'][0]['value'];
        check_segment(($post['fediverseId'] ?? null) === ($i === 0 ? NOTE : null), 'mirror marker');
        $root = $case['nested'] ? ROOT['uri'] : ($i ? $out['uri'] : null);
        check_segment(($post['reply']['root']['uri'] ?? null) === $root, 'thread root');
        check_segment(($post['reply']['parent']['uri'] ?? null) === ($i ? $out['uris'][$i - 1] : $root), 'parent');
        if ($open) continue;
        $actual = [];
        foreach ($body['writes'] as $j => $write) {
            check_segment($write['$type'] === 'com.atproto.repo.applyWrites#create'
                && $write['collection'] === $write['value']['$type']
                && 'at://' . $body['repo'] . '/app.bsky.feed.post/' . $write['rkey'] === $out['uris'][$i], 'same repo and record key');
            if (!$j) continue;
            $gate = $write['value'];
            check_segment($gate['post'] === $out['uris'][$i], 'gate target');
            if ($write['collection'] === 'app.bsky.feed.threadgate') {
                check_segment(in_array($gate['allow'], [[], [['$type' => 'app.bsky.feed.threadgate#followerRule']]], true), 'reply rule');
                $actual[] = $gate['allow'] === [] ? 'nobody' : 'followers';
            } else {
                check_segment($write['collection'] === 'app.bsky.feed.postgate'
                    && $gate['embeddingRules'] === [['$type' => 'app.bsky.feed.postgate#disableRule']], 'quote rule');
                $actual[] = 'noquote';
            }
        }
        check_segment(implode('+', $actual) === $expected, "segment $i controls");
    }
}
$mode = 'reject';
check_segment(!publish_segments(false, 3)['ok'] && count($calls) === 1 && $tip === null, 'no open fallback');
$mode = 'reject-second';
$partial = publish_segments(false, 3);
check_segment(!$partial['ok'] && $partial['posts'] === 1 && count($calls) === 2 && $tip === null,
    'partial thread stops without recording a completed mirror');
$mode = 'wrong-target';
check_segment(!publish_segments(false, 3)['ok'] && count($calls) === 1 && $tip === null, 'reject wrong PDS target');
$mode = 'expire';
check_segment(publish_segments(false, 1)['ok'] && $calls[0] === $calls[1], 'retry same transaction');
$mode = 'legacy';
check_segment(publish_segments(false, 1)['ok'] && $calls[1][0] === 'com.atproto.repo.getRecord', 'missing results');
$mode = 'normal';
$db->exec('DELETE FROM post_interaction_policies');
$db->exec('DELETE FROM outbox_notes');
check_segment(!empty(publish_segments(false, 1)['skipped']) && !$calls, 'missing Note stops');
$db->prepare('INSERT INTO outbox_notes(id,raw_create_json) VALUES (?, ?)')->execute([NOTE . '/', json_encode(['object' => [
    'type'=>'Note', 'id'=>NOTE, 'interactionPolicy' => ap_post_policy_interaction_doc(['reply_policy' => 'nobody'], null),
]])]);
check_segment(publish_segments(false, 2)['ok'] && $calls[0][0] === 'com.atproto.repo.applyWrites'
    && $calls[1][0] === 'com.atproto.repo.createRecord', 'account default frozen in Note');
echo "bsky-segment-policy: PASS\n";

foreach (json_decode(file_get_contents(dirname(__DIR__).'/fixtures/bsky-delivery.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
    try {
        $actual = ap_bsky_delivery_action($case['step'], $case['count'], $case['confirmed']);
    } catch (RuntimeException $e) {
        $actual = 'invalid';
    }
    check_segment($actual === $case['action'], 'delivery transition');
}
function retry_segments(string $scenario): array {
    $GLOBALS['calls'] = [];
    $GLOBALS['mode'] = $scenario;
    ap_db()->exec("UPDATE bsky_crosspost_retries SET next_attempt_at = '2000-01-01'");
    return ap_bsky_crosspost_retry_worker_run(1);
}
function post_count(): int { return count($GLOBALS['remote']['app.bsky.feed.post'] ?? []); }
$mode = 'lost-second';
$partial = publish_segments(false, 3);
$journal = ap_bsky_delivery_load(NOTE);
check_segment($partial['posts'] === 1 && post_count() === 2 && (int)$journal['step'] === 3, 'lost response after commit');
check_segment(!str_contains($journal['plan_json'], 'fixture-token-must-stay-out'), 'no tokens in journal');
// Reopen from disk. Only the remote server and the durable rows survive.
$db = null;
$db = new PDO('sqlite:'.$fixture);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
check_segment((int)ap_bsky_delivery_load(NOTE)['step'] === 3, 'reopened checkpoint');
check_segment($db->query('SELECT status FROM bsky_crosspost_retries')->fetchColumn() === 'pending', 'crash watchdog');
$discovered = ['bsky_uri'=>$partial['uris'][0]];
check_segment(ap_bsky_crosspost_retry_enqueue(NOTE, 1)['queued'], 'partial mapping still queued');
check_segment(retry_segments('offline')['failed'] === 1 && count($calls) === 1 && post_count() === 2, 'probe failure never creates');
check_segment(retry_segments('mismatch')['failed'] === 1 && count($calls) === 1 && post_count() === 2, 'conflicting record never overwritten');
check_segment(retry_segments('normal')['ok'] === 1 && post_count() === 3, 'resume through real worker');
check_segment(count($calls) === 2 && $calls[0][0] === 'com.atproto.repo.getRecord', 'reconcile second, create third only');
$posts = array_values($remote['app.bsky.feed.post']);
check_segment($posts[2]['value']['reply']['parent']['cid'] === $posts[1]['cid']
    && $posts[2]['value']['reply']['root']['uri'] === $posts[0]['uri'] && $tip === $posts[2]['uri'], 'recovered parent, root and tip');
check_segment(ap_bsky_delivery_load(NOTE)['plan_json'] === null, 'completed payload cleared');
$staleRejected = false;
try {
    ap_bsky_delivery_step($journal, 3, []);
} catch (RuntimeException $e) {
    $staleRejected = true;
}
check_segment($staleRejected && (int)ap_bsky_delivery_load(NOTE)['step'] === 6, 'stale worker cannot rewind');
check_segment($db->query('SELECT status FROM bsky_crosspost_retries')->fetchColumn() === 'done', 'worker done');
check_segment(json_decode($db->query('SELECT raw_create_json FROM outbox_notes')->fetchColumn(),true)['object']['blueskyUri'] === $posts[0]['uri'], 'AP points at root');
$calls = [];
$replayed = ap_bsky_crosspost_status(1,NOTE);
check_segment($replayed['uri'] === $posts[0]['uri'] && !$calls, 'duplicate delivery job reuses completion');
ap_post_policy_save(NOTE,'https://example.org/users/a',['reply'=>'followers','quote'=>'nobody'],[]);
$mode = 'reject-second';
publish_segments(true, 3);
$failedKey = $calls[1][1]['writes'][0]['rkey'];
check_segment(retry_segments('normal')['ok'] === 1 && post_count() === 3, 'definite absence allows retry');
check_segment($calls[1][1]['writes'][0]['rkey'] === $failedKey && count($remote['app.bsky.feed.postgate']) === 3,
    'same key and gates after retry');
check_segment($calls[2][1]['writes'][0]['value']['reply']['root'] === ROOT, 'nested remote root preserved');
$mode = 'lost-second';
publish_segments(false, 3);
$db->exec("UPDATE bsky_crosspost_retries SET status='processing', claimed_at='2000-01-01'");
check_segment(retry_segments('normal')['ok'] === 1 && post_count() === 3 && count($calls) === 3,
    'expired lease recovers post and verifies postgate');
$mode = 'mapping-error';
publish_segments(false, 2);
check_segment(post_count() === 2 && retry_segments('normal')['ok'] === 1 && !$calls, 'repair local mapping without republishing');
foreach (['visibility','account','edit'] as $reason) {
    $mode = 'lost-second';
    publish_segments(false, 3);
    $db->exec(match ($reason) {
        'visibility'=>"UPDATE masto_statuses SET visibility='private'",
        'account'=>"UPDATE bsky_sessions SET did='did:plc:different'",
        'edit'=>"UPDATE masto_statuses SET content_text='changed'",
    });
    check_segment(retry_segments('normal')['skipped'] === 1 && !$calls, 'no stale replay after '.$reason);
    $db->exec("UPDATE masto_statuses SET visibility='public', content_text='test'; UPDATE bsky_sessions SET did='did:plc:owner'");
}
$db->exec('DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries');
$calls = $remote = [];
$discovered = null;
$mode = 'reject';
$ask = 'at://did:plc:owner/net.wafrn.feed.ask/abc';
$askRow = ['owner_user_id'=>1, 'bsky_uri'=>$ask,'question'=>'original question'];
$db->exec("UPDATE masto_statuses SET content_text='original answer'");
$db->prepare('UPDATE outbox_notes SET in_reply_to=?, raw_create_json=?')->execute(['https://example.org/asks/1',
    json_encode(['object'=>['type'=>'Note','id'=>NOTE,'tag'=>[['type'=>'AskQuestion']]]])]);
ap_bsky_crosspost_status(1, NOTE);
$original = $calls[0][1]['writes'];
check_segment(retry_segments('normal')['ok'] === 1 && $calls[1][1]['writes'] === $original
    && $original[0]['value']['askUri'] === $ask, 'retry preserves Ask, record key, timestamp, and gates');
echo "bsky-delivery-recovery: PASS\n";

// Before the first record exists, ordinary queued delivery and the retry
// worker must derive exactly the same mirror from the committed Note.
require dirname(__DIR__).'/ap-publish-delivery.php';
require dirname(__DIR__).'/ap-publish-delivery-effects.php';
function ap_jobs_enqueue(string $kind): bool { $GLOBALS['wakes'][] = $kind; return true; }
function ap_home_recommendation_record_publication(): void { throw new LogicException('duplicate suggestion signal'); }
function ap_outbox_store(): void { throw new LogicException('duplicate local publication'); }
function ap_deliver_public_activity(): void { throw new LogicException('unexpected AP delivery'); }
function ap_timeline_fanout_local_status(): void { throw new LogicException('duplicate fanout'); }
$actor = 'https://example.org/users/a';
foreach (json_decode(file_get_contents(dirname(__DIR__).'/fixtures/bsky-mirror-route.json'), true, 512, JSON_THROW_ON_ERROR) as $case) {
    check_segment(ap_bsky_mirror_route($actor,$case['parent'],$case['quote'],$case['authorized'],$case['ask'])
        === $case['route'], 'shared mirror route');
}
$db->exec("DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries; DELETE FROM post_interaction_policies");
$calls = $remote = $wakes = [];
$mode = 'before-plan';
$job = ['owner_user_id'=>1, 'note_id'=>NOTE, 'id'=>1, 'claimed_at'=>'fixture'];
$payload = ['local_id'=>1, 'visibility'=>'public', 'content'=>'obsolete answer', 'fedi_done'=>true, 'skip_fedi'=>true];
$create = ['actor'=>$actor, 'object'=>['type'=>'Note', 'id'=>NOTE, 'attributedTo'=>$actor, 'tag'=>[['type'=>'AskQuestion']]]];
$db->prepare('UPDATE outbox_notes SET raw_create_json=?')->execute([json_encode($create)]);
check_segment(ap_publish_delivery_execute($job, $payload)['ok'] && !$calls && !ap_bsky_delivery_load(NOTE), 'queue before plan');
check_segment(retry_segments('normal')['ok'] === 1 && count($calls) === 1, 'retry before first record');
$record = $calls[0][1]['record'];
check_segment($record['text'] === 'original question / original answer' && $record['askUri'] === $ask
    && !isset($record['reply']), 'pre-plan retry preserves Ask and avoids stale queue content');
$db->exec('DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries');
$calls = $remote = [];
check_segment(ap_publish_delivery_execute($job,$payload+['skip_bsky'=>true])['ok'] && !$calls, 'skip mirror');
check_segment(ap_publish_delivery_execute($job,$payload)['ok'], 'ordinary queue success');
$initial = $calls[0][1]['record'];
unset($initial['createdAt'], $record['createdAt']);
check_segment($initial === $record, 'identical initial and retry records');
$db->exec('DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries');
$calls = $remote = [];
$askRow = null;
$create['object']['tag'] = [];
$create['object']['inReplyTo'] = ROOT['uri'];
$db->prepare('UPDATE outbox_notes SET raw_create_json=?, in_reply_to=NULL')->execute([json_encode($create)]);
check_segment(ap_bsky_mirror_enqueue_now(1, NOTE, 1)['queued'] && !$calls
    && $wakes === ['bsky-crosspost-retry'], 'web handoff has no PDS calls');
check_segment(retry_segments('normal')['ok'] === 1 && $calls[0][1]['record']['reply']['parent'] === ROOT,
    'remote reply without a local parent survives');
$db->exec('DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries');
$calls = $remote = [];
unset($create['object']['inReplyTo']);
$create['object']['quote'] = 'https://other.test/notes/a';
$db->prepare('UPDATE outbox_notes SET raw_create_json=?')->execute([json_encode($create)]);
check_segment(!empty(ap_bsky_crosspost_status(1,NOTE)['skipped']) && !$calls, 'pending quote held');
$create['object']['quoteAuthorization'] = 'https://other.test/auth/a';
$db->prepare('UPDATE outbox_notes SET raw_create_json=?')->execute([json_encode($create)]);
check_segment(ap_bsky_crosspost_status(1,NOTE)['ok'] && $calls[0][1]['record']['embed']['record'] === ROOT, 'approved quote retains target');
$calls = [];
unset($create['object']['quoteAuthorization']);
$db->prepare('UPDATE outbox_notes SET raw_create_json=?')->execute([json_encode($create)]);
check_segment((ap_bsky_crosspost_status(1,NOTE)['error'] ?? '') === 'Quote awaits Fediverse authorization'
    && !$calls, 'saved plan rechecks quote consent');
unset($create['object']['quote']);
$db->prepare('UPDATE outbox_notes SET raw_create_json=?')->execute([json_encode($create)]);
$db->exec('DELETE FROM bsky_delivery; DELETE FROM bsky_crosspost_retries; INSERT INTO masto_polls(status_local_id) VALUES(1)');
$calls = $remote = [];
check_segment(!empty(ap_bsky_crosspost_status(1,NOTE)['skipped']) && !$calls, 'legacy poll excluded');
$db->exec('DELETE FROM masto_polls; INSERT INTO masto_media VALUES(7,1,1),(9,2,1)');
$stored = ap_bsky_delivery_read(NOTE, 1, 'did:plc:owner');
$stored['object']['attachment'] = [['type'=>'Image']];
check_segment(ap_bsky_mirror_inputs(1, NOTE, $stored)['media'] === [7], 'media belongs to owner');
$db->exec("UPDATE outbox_notes SET raw_create_json='{}'");
try {
    ap_bsky_mirror_finish(NOTE, $stored, ['ok'=>true,'uri'=>ROOT['uri'],'cid'=>'cid']);
    throw new LogicException('stale stamp overwrote edit');
} catch (RuntimeException $e) {
    check_segment($db->query('SELECT raw_create_json FROM outbox_notes')->fetchColumn() === '{}','concurrent edit intact');
}
echo "bsky-mirror-inputs: PASS\n";
