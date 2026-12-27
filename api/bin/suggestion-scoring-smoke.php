<?php
declare(strict_types=1);

require __DIR__ . '/migration-reference-functions.php';
require dirname(__DIR__) . '/ap-signals.php';
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', ['ap_masto_suggestions_v2_uncached']);

function ap_db(): PDO { return $GLOBALS['db']; }
function ap_redis_json_get(string $key): ?array {
    $GLOBALS['lookups'][] = $key;
    if (!empty($GLOBALS['redisDown'])) throw new RuntimeException('simulated Redis failure');
    return $GLOBALS['data'][$key] ?? null;
}
function ap_db_driver(): string { return 'sqlite'; }
function ap_db_masto_owner_user_id(): int { return 7; }
function ap_masto_session_actor_id(): string { return 'https://local.test/me'; }
function ap_masto_suggestion_dismissed_set(): array { return []; }
function ap_following_list(): array { return []; }
function ap_masto_suggestion_exclusions(): array { return ['exclude'=>[], 'hidden'=>['https://test/hidden'=>true]]; }
function ap_masto_is_local_actor_url(string $actor): bool { return false; }
function ap_masto_suggestion_keys_hit(array $set, string $actor): bool { return isset($set[$actor]); }
function ap_masto_suggestion_cross_keys(): array { return []; }
function ap_masto_suggestion_account(string $actor): array { return ['uri'=>$actor, 'url'=>$actor]; }
function verify_score(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE ap_user_signals (id INTEGER PRIMARY KEY, owner_user_id INTEGER,
    signal_type TEXT, weight REAL, metadata_json TEXT, created_at TEXT);
    CREATE TABLE events (actor_id TEXT, type TEXT, action_taken TEXT, created_at TEXT, visibility TEXT)');
$now = time();
$insert = $db->prepare('INSERT INTO ap_user_signals VALUES(NULL,?,?,?,?,?)');
$add = static function (string $name, string $kind, float $base = 1, int $days = 0, int $owner = 7)
    use ($insert, $now): void {
    $insert->execute([$owner, $kind, $base, json_encode(['target_actor'=>"https://test/$name/"]),
        gmdate('c', $now - $days * 86400)]);
};
$cases = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/recommendations/signal-weights.json'),
    true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as $i => [$kind, $base, $expected]) $add("case$i", $kind, $base);
$scores = ap_signal_suggestion_scores($db, 7, $now);
foreach ($cases as $i => [$kind, $base, $expected]) {
    verify_score(abs(($scores["https://test/case$i"] ?? INF) - $expected) < 1e-9, $kind);
}

$db->exec('DELETE FROM ap_user_signals');
$add('liked', 'like', 1, 30);
$add('wrong-owner', 'like', 1, 0, 8);
$add('expired', 'like', 1, 91);
$add('old-click', 'click', 1, 15);
$add('undo', 'like', -1);
for ($i = 0; $i < 2100; $i++) $add('scroll', 'impression');
$scores = ap_signal_suggestion_scores($db, 7, $now);
verify_score(count($scores) === 2 && abs($scores['https://test/liked'] - 1.4 * (0.5 ** (30 / 14))) < 1e-9
    && abs($scores['https://test/scroll'] + 6) < 1e-9, 'owner, windows, undo and scroll isolation');
verify_score(ap_signal_suggestion_scores($db, 0, $now) === [], 'guest');

$add('hidden', 'like');
$add('read', 'dwell', 4);
$add('clicked', 'click');
$add('fatigue', 'impression');
$add('mixed', 'click');
foreach (['fatigue','fresh','mixed'] as $name) {
    $db->prepare("INSERT INTO events VALUES(?, 'Create', '', ?, 'public')")->execute(["https://test/$name", gmdate('c')]);
}
$items = ap_masto_suggestions_v2_uncached();
verify_score(array_column(array_column($items, 'account'), 'uri') === array_map(
    static fn($name) => "https://test/$name", ['mixed','fresh','fatigue','read','liked','clicked']
), 'final ranking, hidden account and impression-only exclusion');
verify_score($items[2]['sources'] === ['global'] && $items[0]['source'] === 'recent_interactions', 'source labels');

require_once dirname(__DIR__) . '/ap-maintain-cache.php';
$add('boundary', 'like', 1, 90);
$before = ap_signal_suggestion_scores($db, 7, $now);
verify_score(isset($before['https://test/boundary']), '90-day boundary contributes');
verify_score(ap_maintain_cache_prune($db,$now,true,'signal-prune') === 1, 'count history beyond 90 days');
verify_score(ap_maintain_cache_prune($db,$now,false,'signal-prune') === 1, 'remove only expired history');
verify_score(ap_signal_suggestion_scores($db, 7, $now) === $before, 'retention preserves scoring and decay');
$oldClick = $db->prepare("SELECT count(*) FROM ap_user_signals WHERE signal_type='click' AND created_at=?");
$oldClick->execute([gmdate('c', $now - 15 * 86400)]);
verify_score((int)$oldClick->fetchColumn() === 1,
    '15-day click remains stored outside passive scoring window');

// Real card order after mixing the three historical sources and live signals.
$db->exec('DELETE FROM ap_user_signals; DELETE FROM events;
    CREATE TABLE masto_favourites(id INTEGER PRIMARY KEY, owner_user_id INTEGER, target_actor TEXT, created_at TEXT);
    CREATE TABLE masto_reblogs(id INTEGER PRIMARY KEY, owner_user_id INTEGER, target_actor TEXT, created_at TEXT);
    CREATE TABLE mentions(id INTEGER PRIMARY KEY, owner_user_id INTEGER, actor_id TEXT, created_at TEXT, deleted_at TEXT)');
$old = gmdate('c', $now - 56 * 86400);
$today = gmdate('c', $now);
$fav = $db->prepare('INSERT INTO masto_favourites VALUES(NULL,7,?,?)');
for ($i=0; $i<8; $i++) $fav->execute(['https://test/old', $old]);
$fav->execute(['https://test/new', $today]);
$db->prepare("INSERT INTO masto_reblogs VALUES(NULL,7,'https://test/repost',?)")->execute([$today]);
$db->prepare("INSERT INTO mentions VALUES(NULL,7,'https://test/mention',?,NULL)")->execute([$today]);
$add('signal','like');
$items = ap_masto_suggestions_v2_uncached();
verify_score(array_column(array_column($items, 'account'), 'uri') === array_map(
    static fn($name) => "https://test/$name", ['repost','new','mention','old','signal']
), 'historical source multipliers and decay');
// Rust ranking is optional. A valid result skips historical SQL but must
// still pass owner, source, alias and moderation checks in PHP.
$db->prepare("INSERT INTO events VALUES(?, 'Create', '', ?, 'direct')")->execute(['https://test/private',$today]);
verify_score(ap_masto_suggestions_v2_uncached() === $items, 'private events never supply global actors');
$key = 'vaak:recommend:v1:candidates:7:4:9';
$native = ['owner'=>7,'created_at'=>time(),'gen'=>'4:9','candidates'=>[
    ['actor'=>'https://test/hidden','score'=>9,'sources'=>['global']],
    ['actor'=>'https://test/native','score'=>5,'sources'=>['recent_interactions','past_interactions']],
]];
$data = [$key=>$native];
putenv('VAAK_ACCOUNT_SUGGESTIONS=shadow');
verify_score(ap_masto_suggestions_v2_uncached(10,'4:9') === $items, 'shadow always serves PHP');
putenv('VAAK_ACCOUNT_SUGGESTIONS=rust');
$cards = ap_masto_suggestions_v2_uncached(10,'4:9');
verify_score(count($cards) === 1 && $cards[0]['account']['uri'] === 'https://test/native'
    && $cards[0]['source'] === 'past_interactions', 'native cutover and hidden actor');
verify_score(ap_masto_suggestions_v2_uncached(10,'4:10') === $items, 'generation change falls back');
foreach (['owner'=>8, 'gen'=>'4:3', 'created_at'=>time()-610, 'candidates'=>[['actor'=>'bad']]] as $field=>$bad) {
    $data[$key] = [$field=>$bad] + $native;
    verify_score(ap_masto_suggestions_v2_uncached(10,'4:9') === $items, "reject $field");
}
$data[$key] = $native;
$redisDown = true;
verify_score(ap_masto_suggestions_v2_uncached(10,'4:9') === $items, 'Redis failure falls back');
$redisDown = false;
$lookups = [];
putenv('VAAK_ACCOUNT_SUGGESTIONS=php');
verify_score(ap_masto_suggestions_v2_uncached(10,'4:9') === $items && !$lookups, 'rollback avoids native reads');
foreach (json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/recommendations/global-weight.json'), true, 512, JSON_THROW_ON_ERROR) as [$count, $weight]) {
    verify_score(abs(ap_account_global_weight($count) - $weight) < 1e-10, "public volume $count");
}
$public = $db->prepare("INSERT INTO events VALUES(?, 'Create', 'log', ?, 'public')");
for ($i=0; $i<100; $i++) $public->execute([$i%2 ? 'https://test/busy/' : 'https://test/busy', $today]);
$scored = ap_account_suggestion_php_scores(7, $now);
verify_score($scored['https://test/busy']['score'] === ap_account_global_weight(100)
    && $scored['https://test/busy']['score'] < $scored['https://test/new']['score'],
    'trailing slash aliases share one volume bonus below a fresh favourite');
verify_score(array_column(array_column(ap_masto_suggestions_v2_uncached(3), 'account'), 'uri')
    === ['https://test/repost','https://test/new','https://test/busy'], 'personal interest beats public volume');
echo "suggestion-scoring: PASS\n";
