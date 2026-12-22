<?php
/** emoji_backfill_parse (api/bin/emoji-reaction-backfill.php): which spooled deliveries carry a reaction. */
declare(strict_types=1);

require __DIR__ . '/emoji-reaction-backfill.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "emoji-reaction-backfill: FAIL $why\n");
        exit(1);
    }
    $n++;
};
$like = ['type' => 'Like', 'id' => 'https://mk.example/l/1', 'actor' => 'https://mk.example/users/a', 'object' => 'https://x.example/n/1'];
$r = emoji_backfill_parse(json_encode($like + ['_misskey_reaction' => '🔥', 'content' => '🔥']));
$check($r !== null && $r['emoji'] === '🔥' && $r['activity_id'] === $like['id'], 'Misskey like with an emoji');
$r = emoji_backfill_parse(json_encode(['type' => 'EmojiReact', 'content' => ':blobcat:'] + $like));
$check($r !== null && $r['emoji'] === ':blobcat:', 'EmojiReact with a custom shortcode');
$r = emoji_backfill_parse(json_encode(['actor' => ['id' => 'https://mk.example/users/b'], 'content' => '👏'] + $like));
$check($r !== null && $r['actor'] === 'https://mk.example/users/b', 'embedded actor object');
$check(emoji_backfill_parse(json_encode($like)) === null, 'plain like has no reaction');
$check(emoji_backfill_parse(json_encode(['content' => 'this is a whole sentence'] + $like)) === null, 'text content is not a reaction');
$check(emoji_backfill_parse(json_encode(['type' => 'Announce', 'content' => '🔥'] + $like)) === null, 'other types ignored');
$check(emoji_backfill_parse(json_encode(['id' => ''] + $like + ['content' => '🔥'])) === null, 'no id, no match');
$check(emoji_backfill_parse('not json') === null, 'bad body ignored');
echo "emoji-reaction-backfill: PASS ($n checks)\n";
