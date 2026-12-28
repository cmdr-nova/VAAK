<?php
/**
 * One reply, one push. A local reply to another local account is stored and
 * pushed at compose time (ap_publish_notify_local_reply_participants), then the
 * same Create comes back through our own shared inbox when the recipient follows
 * the author. That second copy must refresh the row, not buzz the phone again.
 * Also: push bodies are plain text, so HTML entities ("you&#039;re") are decoded.
 * No database and no network.
 */
declare(strict_types=1);

define('AP_INBOX_LIB_ONLY', true);
require_once dirname(__DIR__) . '/ap-inbox.php';
require_once dirname(__DIR__) . '/ap-webpush.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "webpush-local-reply-dedupe: {$why}\n");
        exit(1);
    }
    $n++;
};

// Ice Cubes glues "🔊 quoted" straight onto quote bodies; give it a separator.
$ice = ['endpoint' => 'https://icecubesrelay.fly.dev/push/abc/def'];
$web = ['endpoint' => 'https://web.push.apple.com/QXYZ'];
$check(ap_webpush_body_for_subscription($ice, 'quote', 'post text') === ': post text', 'Ice Cubes quote body gets a separator');
$check(ap_webpush_body_for_subscription($web, 'quote', 'post text') === 'post text', 'other clients keep the quote body as is');
$check(ap_webpush_body_for_subscription($ice, 'mention', 'post text') === 'post text', 'Ice Cubes mention body unchanged');
$check(ap_webpush_body_for_subscription($ice, 'reblog', 'post text') === 'post text', 'Ice Cubes boost body unchanged');
$check(ap_webpush_body_for_subscription($ice, 'quote', '') === '', 'empty quote body stays empty');

// Push body text.
$check(ap_webpush_plain_body('<p>Haha, Cmdr, you&#039;re a master</p>') === "Haha, Cmdr, you're a master", 'numeric entity decoded');
$check(ap_webpush_plain_body('Tom &amp; Jerry &quot;hi&quot;') === 'Tom & Jerry "hi"', 'named entities decoded');
$check(ap_webpush_plain_body('<p>one</p><p>two<br>three</p>') === 'one two three', 'paragraphs and breaks become spaces');
$check(ap_webpush_plain_body('a &lt;b&gt; c') === 'a <b> c', 'escaped angle brackets stay as text, decoded once');
$check(ap_webpush_plain_body('&amp;#039;') === '&#039;', 'entities decode only once');
$check(ap_webpush_plain_body("  spaced\n\n out  ") === 'spaced out', 'whitespace collapsed');

// Without a database the live-row check must fail open (push still sent).
$check(function_exists('ap_mention_row_live'), 'ap_mention_row_live exists');
$check(ap_mention_row_live(0, 'https://mkultra.monster/users/shana_flux/notes/x') === false, 'no owner → not live');
$check(ap_mention_row_live(5, '') === false, 'no object → not live');

$inbox = (string) file_get_contents(dirname(__DIR__) . '/ap-inbox.php');
$check(str_contains($inbox, '&& !$mentionRowExisted) {'), 'inbox push is skipped when the owner already had a live row');
$check(!str_contains($inbox, '$quoteRowExisted'), 'old quote-only guard replaced by the general one');
$check(str_contains($inbox, "if (!\$alreadyStored && function_exists('ap_webpush_notify_event'))"), 'local reply path skips push for an already stored row');
$check(!str_contains($inbox, "prepare('SELECT id, created_at FROM mentions WHERE object_id = ? LIMIT 1')"), 'inbox push id lookup is scoped to the owner');
$drain = (string) file_get_contents(__DIR__ . '/inbox-spool-drain.php');
$check(!str_contains($drain, "WHERE object_id = ? LIMIT 1"), 'spool drain push id lookup is scoped to the owner');

// The guard must be read before ap_mention_store writes the row.
$guard = strpos($inbox, '$mentionRowExisted = function_exists');
$store = strpos($inbox, "'activity_type' => \$storeActivityType,");
$check($guard !== false && $store !== false && $guard < $store, 'inbox guard is computed before the store');
$local = strpos($inbox, '$alreadyStored = function_exists');
$localStore = strpos($inbox, "'activity_type' => 'Create',", (int) $local);
$check($local !== false && $localStore !== false && $local < $localStore, 'local reply guard is computed before the store');

echo "webpush-local-reply-dedupe-smoke: {$n} checks passed\n";
