<?php
declare(strict_types=1);
// Exercise the actual PHP candidate builder and affinity pass, with local rows only.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-recommendations.php', ['ap_home_recommendation_bonus']);
reference_load(dirname(__DIR__) . '/ap-admin.php', [
    'admin_home_cached_recommendation_items', 'admin_home_apply_favourite_rank',
    'admin_home_strip_self_weights', 'admin_home_item_preference_actor',
    'admin_home_item_hashtags', 'admin_home_extract_hashtags',
]);

function ap_db(): PDO { return $GLOBALS['db']; }
function admin_home_owner_actor(): string { return 'https://local.test/me'; }
function admin_home_favourite_actor_weights(): array { return $GLOBALS['weights']; }
function admin_home_signal_actor_weights(): array { return []; }
function admin_home_favourite_tag_weights(): array { return $GLOBALS['tags']; }
function ap_home_recommendation_interacted_objects(): array { return []; }
function admin_timeline_row_hidden(): bool { return false; }
function admin_timeline_item_muted_by_words(): bool { return false; }
function check_bonus(bool $pass, string $message): void {
    if (!$pass) throw new RuntimeException($message);
}

$cases = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/recommendations/bonus-seconds.json'),
    true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as [$score, $expected]) {
    check_bonus(ap_home_recommendation_bonus($score) === $expected, "score $score");
}
foreach ([NAN, INF, -INF] as $invalid) check_bonus(ap_home_recommendation_bonus($invalid) === 0, 'invalid score');

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE events(id INTEGER PRIMARY KEY, type, actor_id, object_id, summary,
    media_urls, created_at TEXT, action_taken, spoiler_text, sensitive, visibility, host, in_reply_to)');
$created = time() - 2400;
$insert = $db->prepare("INSERT INTO events (type, actor_id, object_id, summary, created_at, action_taken, visibility)
    VALUES ('Create', ?, ?, '#art', ?, 'log', 'public')");
$weights = [];
$tags = ['art'=>2];
foreach (['low'=>0.4, 'threshold'=>0.5, 'high'=>6, 'cap'=>64] as $name => $weight) {
    $actor = "https://test/$name";
    $weights[$actor] = $weight;
    $insert->execute([$actor, "$actor/post", gmdate('c', $created)]);
}
$items = admin_home_cached_recommendation_items([], 7);
check_bonus(count($items) === 3, 'eligibility threshold');
$ranked = admin_home_apply_favourite_rank($items, 7);
check_bonus(array_column($ranked, 'sort') === [$created+1800, $created+900, $created+397],
    'one bonus per recommendation, including author and hashtag signals');
$follow = $ranked[1];
$follow['home_source'] = 'fediverse';
$follow['sort'] = $created;
check_bonus(admin_home_apply_favourite_rank([$follow], 7)[0]['sort'] > $created, 'follow affinity retained');
$tags = [];
$weights = ['https://test/high'=>-1];
check_bonus(admin_home_apply_favourite_rank([$ranked[1]], 7)[0]['sort'] === $created+840, 'penalty retained');
echo "recommendation-bonus: PASS\n";
