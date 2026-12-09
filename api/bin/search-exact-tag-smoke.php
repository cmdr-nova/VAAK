<?php
declare(strict_types=1);
/**
 * Searching a tag that trends from Bluesky lists that tag first in Tags
 * (Mastodon's ensure_exact_match), even though the Tags scan never reads
 * bsky_posts. Mirrors search_collect.rs exact_tag_query / exact_tag_first /
 * bsky_tag_in_trend_window.
 */
$source = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
foreach (['ap_masto_normalize_tag_name', 'ap_masto_search_exact_tag_query', 'ap_masto_search_exact_tag_first', 'ap_masto_search_bsky_tag_in_trend_window'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?^\}\n/ms', $source, $match)) {
        fwrite(STDERR, "$fn not found\n");
        exit(1);
    }
    eval($match[0]);
}
function ap_fix_utf8(string $s): string
{
    return $s;
}
function ap_db(): PDO
{
    static $db = null;
    if ($db === null) {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Postgres functions the query uses.
        $db->sqliteCreateFunction('strpos', static fn($h, $n) => ($p = mb_strpos((string) $h, (string) $n)) === false ? 0 : $p + 1, 2);
        $db->sqliteCreateFunction('lower', static fn($s) => mb_strtolower((string) $s), 1);
        $db->exec('CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY, indexed_at TEXT, published_at TEXT, text TEXT)');
    }
    return $db;
}

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $GLOBALS['checks']++;
}

check(ap_masto_search_exact_tag_query('#aiイラスト') === 'aiイラスト', 'unicode tag query');
check(ap_masto_search_exact_tag_query('  #RustLang ') === 'rustlang', 'case and spaces');
check(ap_masto_search_exact_tag_query('rust lang') === null, 'two words are not one tag');
check(ap_masto_search_exact_tag_query('#c++') === null, 'punctuation is not a tag');
check(ap_masto_search_exact_tag_query('#2024') === null, 'all-digit tags stay out');
check(ap_masto_search_exact_tag_query('#') === null, 'empty');
check(ap_masto_search_exact_tag_first(['rustlang', 'rust', 'rustacean'], 'rust', 80) === ['rust', 'rustlang', 'rustacean'], 'moves exact to front once');
check(ap_masto_search_exact_tag_first(['rustlang', 'rustacean'], 'ru', 2) === ['ru', 'rustlang'], 'prepends and caps');

$now = gmmktime(12, 0, 0, 12, 9, 2026);
$ins = ap_db()->prepare('INSERT INTO bsky_posts VALUES (?,?,?,?)');
$ins->execute(['at://a/1', '2026-12-09T10:00:00Z', '2026-12-09T09:00:00+00:00', 'Sketch #AIイラスト done']);
$ins->execute(['at://a/2', '2026-11-20T10:00:00Z', '2026-11-20T09:00:00+00:00', 'Old #oldtag post']);
$ins->execute(['at://a/3', '2026-12-08T10:00:00Z', '2026-12-08T09:00:00+00:00', 'Long #catsofvaak post']);
check(ap_masto_search_bsky_tag_in_trend_window('aiイラスト', $now), 'Bluesky tag in the trends window counts');
check(!ap_masto_search_bsky_tag_in_trend_window('oldtag', $now), 'outside the 7-day window does not');
check(!ap_masto_search_bsky_tag_in_trend_window('cats', $now), 'a longer tag is not the exact tag');
ap_db()->exec('DROP TABLE bsky_posts');
check(!ap_masto_search_bsky_tag_in_trend_window('aiイラスト', $now), 'no bsky_posts table fails closed');

echo "search-exact-tag-smoke ok ($checks checks)\n";
