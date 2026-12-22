<?php
/**
 * Translate via Shana (api/ap-translate.php): switch, input checks and the
 * plain text <-> post HTML helpers. No worker or model needed.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/ap-translate.php';

$n = 0;
$check = static function (bool $ok, string $why) use (&$n): void {
    if (!$ok) {
        fwrite(STDERR, "translate: FAIL {$why}\n");
        exit(1);
    }
    $n++;
};

putenv('VAAK_TRANSLATE=0');
$check(!ap_translate_enabled(), 'VAAK_TRANSLATE=0 turns it off');
$check(ap_translate_text(1, 'hola', 'en') === ['ok' => false, 'reason' => 'off'], 'off answers off');

putenv('VAAK_TRANSLATE');
$check(ap_translate_enabled(), 'on by default (each account brings its own AI settings)');
$check(ap_translate_user_endpoint(0) === null, 'no account, no endpoint');
$check((ap_translate_text(0, 'hola', 'en')['reason'] ?? '') === 'off', 'no owner, no translation');
$check((ap_translate_text(1, '   ', 'en')['reason'] ?? '') === 'too_long', 'empty text refused');
$check((ap_translate_text(1, str_repeat('a', 4001), 'en')['reason'] ?? '') === 'too_long', 'over 4000 characters refused');
putenv('VAAK_ADMIN_READ_SECRET=short');
$check((ap_translate_text(1, 'hola', 'en')['reason'] ?? '') === 'unavailable', 'no worker secret = unavailable');

$plain = ap_translate_plain_from_html('<p>Hola <a href="https://x.test/@a">@a</a><br>¿qué tal?</p><p>Dos &amp; tres</p><script>x</script>');
$check($plain === "Hola @a\n¿qué tal?\n\nDos & tres", 'post HTML to plain text: ' . json_encode($plain));
$html = ap_translate_html_from_plain("Hi <b>@a</b>\nhow are you?\n\nTwo & three");
$check($html === '<p>Hi &lt;b&gt;@a&lt;/b&gt;<br>' . "\n" . 'how are you?</p><p>Two &amp; three</p>', 'model text is escaped back into HTML: ' . $html);

echo "translate: PASS ({$n} checks)\n";
