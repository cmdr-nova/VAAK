<?php
declare(strict_types=1);
/**
 * Emoji reactions (api/ap-reactions.php): what counts as an emoji, reading
 * one from incoming Misskey/Akkoma/Wafrn activities, and the account's own
 * reaction rows. No network; SQLite in memory.
 */
stream_wrapper_unregister('http');
stream_wrapper_unregister('https');
$GLOBALS['db'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function ap_db(): PDO { return $GLOBALS['db']; }
require dirname(__DIR__) . '/ap-reactions.php';

$fails = 0;
$checks = 0;
$check = static function (bool $ok, string $what) use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) {
        $fails++;
        fwrite(STDERR, "FAIL: $what\n");
    }
};

foreach (['🔥', '❤️', '👍🏽', '👩‍💻', '🇺🇦', '#️⃣', '🏳️‍🌈'] as $e) {
    $check(ap_reaction_emoji_normalize($e) === $e, "emoji accepted: $e");
}
$check(ap_reaction_emoji_normalize(' 🔥 ') === '🔥', 'emoji trimmed');
foreach (['', 'nice', '🔥🔥 lol', '<b>🔥</b>', ':blobcat:', '1', str_repeat('🔥', 20), "\xff"] as $e) {
    $check(ap_reaction_emoji_normalize($e) === null, 'refused: ' . bin2hex($e));
}
$check(ap_reaction_emoji_normalize(['🔥']) === null, 'arrays refused');
$check(ap_reaction_shortcode_normalize(':blob_cat:') === ':blob_cat:', 'shortcode accepted');
$check(ap_reaction_shortcode_normalize(':blobcat@misskey.test:') === ':blobcat:', 'remote shortcode loses its host');
$check(ap_reaction_shortcode_normalize(':<img>:') === null, 'shortcode with markup refused');

$check(ap_reaction_from_activity(['type' => 'Like', 'content' => '🔥', '_misskey_reaction' => '🔥']) === '🔥', 'Misskey like with emoji');
$check(ap_reaction_from_activity(['type' => 'Like', '_misskey_reaction' => ':blobcat:']) === ':blobcat:', 'Misskey custom emoji');
$check(ap_reaction_from_activity(['type' => 'EmojiReact', 'content' => '<p>🎉</p>']) === '🎉', 'EmojiReact content with markup around it');
$check(ap_reaction_from_activity(['type' => 'Like']) === null, 'plain like');
$check(ap_reaction_from_activity(['type' => 'Like', 'content' => 'great post!']) === null, 'text is not a reaction');

ap_db()->exec('CREATE TABLE masto_favourite_reactions (owner_user_id INTEGER NOT NULL, status_id TEXT NOT NULL,
    object_id TEXT NOT NULL DEFAULT \'\', emoji TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (owner_user_id, status_id))');
ap_masto_favourite_set_emoji(3, '101', 'https://m.test/notes/1', '🔥');
$check(ap_masto_favourite_emoji(3, '101') === '🔥', 'own reaction stored');
$check(ap_masto_favourite_emoji(4, '101') === '', 'another account does not see it');
ap_masto_favourite_set_emoji(3, '101', 'https://m.test/notes/1', '🎉');
$check(ap_masto_favourite_emoji(3, '101') === '🎉', 'changing the emoji replaces it');
ap_masto_favourite_set_emoji(3, '101', 'https://m.test/notes/1', '');
$check(ap_masto_favourite_emoji(3, '101') === '', 'a plain like or unlike drops it');
ap_masto_favourite_set_emoji(0, '101', '', '🔥');
$check((int) ap_db()->query('SELECT COUNT(*) FROM masto_favourite_reactions')->fetchColumn() === 0, 'no owner, no row');

if ($fails > 0) {
    fwrite(STDERR, "emoji-reactions: FAIL ($fails of $checks)\n");
    exit(1);
}
echo "emoji-reactions: PASS ($checks checks)\n";
