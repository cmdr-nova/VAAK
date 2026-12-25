<?php
declare(strict_types=1);
// No database or network helpers. Exercise the same windows as the Rust worker.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', [
    'admin_home_diverse_ranked', 'admin_tl_rank_entry', 'admin_tl_rank_from_timeline',
    'admin_home_item_preference_actor', 'admin_home_extract_hashtags',
]);
$cases = json_decode(file_get_contents(dirname(__DIR__).'/fixtures/recommendations/diversity.json'),
    true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as $case) {
    $items = [];
    foreach ($case['authors'] as $i => $author) {
        $text = $case['texts'][$i] ?? '';
        $bsky = str_starts_with($author, 'did:');
        $items[] = [
            'kind' => $bsky ? 'bsky' : 'event',
            'sort' => 100 - $i,
            'home_source' => $author === 'follow' ? 'following' : 'recommendation',
            'row' => $bsky ? ['post'=>[
                'uri'=>"at://$author/app.bsky.feed.post/$i",
                'author'=>['did'=>$author], 'record'=>['text'=>$text],
            ]] : ['id'=>$i+1, 'actor_id'=>$author === 'follow' ? 'https://one.test/a' : $author, 'summary'=>$text],
        ];
    }
    $expected = array_values(array_diff_key($items, array_flip($case['skip'])));
    $ranked = admin_home_diverse_ranked(admin_tl_rank_from_timeline($items), $items);
    if ($items !== $expected || $ranked !== admin_tl_rank_from_timeline($expected)) {
        throw new RuntimeException($case['name']);
    }
}
// A previous window ending in two suggestions must yield to the next follow.
$items = [
    ['kind'=>'event','row'=>['id'=>1],'home_source'=>'recommendation'],
    ['kind'=>'event','row'=>['id'=>2],'home_source'=>'following'],
    ['kind'=>'event','row'=>['id'=>3],'home_source'=>'recommendation'],
];
$ranked = admin_home_diverse_ranked(admin_tl_rank_from_timeline($items), $items, 2);
if (array_column($ranked, 'id') !== ['2','3']) throw new RuntimeException('cursor boundary');
echo "recommendation-diversity: PASS\n";
