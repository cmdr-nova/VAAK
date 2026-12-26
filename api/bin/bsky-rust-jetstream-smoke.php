<?php
declare(strict_types=1);

// Run the real binary and PHP effects with local recorders instead of network services.
if (!is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Set VAAK_WORKER_BIN');
require_once dirname(__DIR__) . '/ap-rust-worker-bridge.php';
require_once dirname(__DIR__) . '/ap-bsky-jetstream-effects.php';
$root = sys_get_temp_dir() . '/vaak-jet-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
mkdir("$root/incoming");
mkdir("$root/processing");
putenv("VAAK_JETSTREAM_STATE=$root");
putenv('VAAK_RUST_JETSTREAM_INGEST=1');
register_shutdown_function(static function () use ($root): void {
    foreach (['incoming','processing','failed'] as $dir) {
        if (is_file("$root/$dir")) unlink("$root/$dir");
        if (!is_dir("$root/$dir")) continue;
        foreach (glob("$root/$dir/*") ?: [] as $file) unlink($file);
        rmdir("$root/$dir");
    }
    rmdir($root);
});
$calls = [];
$checks = 0;
function check_jet(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
function ap_bsky_jetstream_observer_ids(string $did): array { return [7,8]; }
function ap_bsky_jetstream_backfill_own($did,$collection,$action,$uri,$commit): void { $GLOBALS['calls'][] = ['own',$uri]; }
function ap_bsky_post_upsert_from_feed_item($post,$owner): void { $GLOBALS['calls'][] = ['post',$post['record']['text']]; }
function ap_bsky_post_observation_touch($uri,$owner): void { $GLOBALS['calls'][] = ['observe',$owner]; }
function ap_bsky_actor_refresh_enqueue($owner,$did,$force): void { $GLOBALS['calls'][] = ['profile',$owner,$force]; }
function ap_bsky_record_embed_looks_media($embed): bool { return false; }
function ap_bsky_post_preview_warm_enqueue($uri,$owner): void { $GLOBALS['calls'][] = ['warm',$owner]; }
function ap_bsky_tombstone_uri($uri,$owner,$post): void { $GLOBALS['calls'][] = ['delete',$post]; }
function ap_mention_soft_delete_at_uri($uri): void { $GLOBALS['calls'][] = ['undo_like',$uri]; }
function ap_notification_dismiss_follow_object($uri): void { $GLOBALS['calls'][] = ['undo_follow',$uri]; }
function ap_bsky_author_feed_refresh_enqueue($owner,$did,$delay): void { $GLOBALS['calls'][] = ['repost',$owner,$delay]; }
function ap_ask_bsky_ingest_commit($did,$action,$rkey,$record): array {
    $GLOBALS['calls'][] = ['ask',$rkey]; return ['ok'=>true,'stored'=>true];
}
function ap_db(): PDO { return $GLOBALS['db']; }
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE bsky_post_observations (bsky_uri TEXT)');
$db->exec("INSERT INTO bsky_post_observations VALUES ('at://did:plc:test/app.bsky.feed.post/key')");
$events = [];
foreach ([
    ['net.wafrn.feed.ask','create'], ['app.bsky.feed.post','create'],
    ['app.bsky.feed.like','delete'], ['app.bsky.graph.follow','delete'],
    ['app.bsky.feed.repost','create'], ['app.bsky.feed.repost','delete'],
    ['app.bsky.feed.post','delete'], ['app.bsky.feed.post','update'],
] as [$collection,$operation]) {
    $events[] = ['did'=>'did:plc:test','commit'=>[
        'collection'=>$collection,'operation'=>$operation,'rkey'=>'key',
        'record'=>['text'=>"one\ntwo 🦋",'embed'=>['$type'=>'app.bsky.embed.record']],
    ]];
}
foreach ($events as $event) ap_bsky_jetstream_ingest_event($event);
$legacy = $calls;
$calls = [];
$db->exec("INSERT INTO bsky_post_observations VALUES ('at://did:plc:test/app.bsky.feed.post/key')");
$lines = array_map(static fn ($e) => json_encode($e, JSON_THROW_ON_ERROR) . "\n", $events);
file_put_contents("$root/processing/a.jsonl", $lines[0]);
file_put_contents("$root/incoming/a.jsonl", implode('', array_slice($lines,1)));
file_put_contents("$root/incoming/b.jsonl.part", $lines[0]);
$apply = static function (array $msg): string {
    $event = json_decode(base64_decode($msg['event'],true),true,512,JSON_THROW_ON_ERROR);
    $status = ap_bsky_jetstream_ingest_event($event, $msg['op']);
    return !empty($status['ok']) ? 'ok' : 'failed';
};
$run = static fn (callable $apply) => ap_rust_worker_exchange('jetstream-ingest', [], $apply);
$stats = $run($apply);
check_jet($stats['processed'] === 8 && $calls === $legacy, 'all routes match PHP in order, including same-name segment recovery');
check_jet($calls[0] === ['ask','key'] && $calls[1][0] === 'own', 'ask handled outside own imports');
check_jet(in_array(['warm',7],$calls,true) && in_array(['profile',8,true],$calls,true), 'quote warming and observer refresh');
check_jet((int) $db->query('SELECT count(*) FROM bsky_post_observations')->fetchColumn() === 0, 'delete clears observations');
check_jet(is_file("$root/incoming/b.jsonl.part"), 'unpublished files untouched');

file_put_contents("$root/incoming/c.jsonl", $lines[0]);
try {
    $run(static function (): string { throw new RuntimeException('disconnect'); });
    throw new RuntimeException('missing adapter failure');
} catch (RuntimeException $e) {
    check_jet($e->getMessage() === 'disconnect' && is_file("$root/processing/c.jsonl"), 'disconnect keeps unacknowledged segment');
}
check_jet($run($apply)['processed'] === 1, 'resume after lost pipe');
file_put_contents("$root/failed", 'not a directory');
file_put_contents("$root/incoming/d.jsonl", "broken\n" . $lines[0]);
try {
    $run($apply);
    throw new RuntimeException('quarantine did not fail');
} catch (RuntimeException $e) {
    check_jet(is_file("$root/processing/d.jsonl"), 'quarantine failure keeps source');
}
unlink("$root/failed");
$result = $run($apply);
check_jet($result['failed'] === 1 && $result['processed'] === 1 && file_get_contents("$root/failed/d.jsonl") === "broken\n", 'quarantine malformed input and continue');
echo "bsky-rust-jetstream PASS ($checks checks)\n";
