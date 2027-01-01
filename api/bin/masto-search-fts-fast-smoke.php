<?php
declare(strict_types=1);
/**
 * Ice Cubes searches on every keystroke. On prod (2027-01-01) the prefix
 * "lin*" matched 18.9k posts and took 11 s, and ranking every match of
 * "linux*" cost about 0.7 s of 1 s, so searches hit the 2 s statement limit.
 * Inside a Mastodon API search only a last word of 4+ letters stays a prefix,
 * and hits come newest first without ts_rank_cd. Web Search is unchanged.
 * Set SEARCH_FTS_FAST_PG_DSN to also run the SQL on Postgres.
 */
$checks = 0;
function fast_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    $GLOBALS['checks']++;
}
function ap_fix_utf8(?string $s): string { return (string) $s; }
function ap_db_masto_owner_user_id(): int { return 1; }

$api = dirname(__DIR__);
$src = (string) file_get_contents($api . '/ap-search-fts.php') . "\n" . (string) file_get_contents($api . '/ap-masto-entities.php');
foreach (['ap_search_fts_match_query', 'ap_search_fts_api_fast', 'ap_search_fts_api_prefix_min', 'ap_search_fts_postgres_query',
    'ap_search_fts_ranked_hits', 'ap_masto_search_api_mode', 'ap_masto_search_budget_start', 'ap_masto_search_budget_end'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}/ms', $src, $m)) {
        throw new RuntimeException('missing ' . $name);
    }
    eval($m[0]);
}

// Web Search: every word a prefix, as before.
fast_check(ap_search_fts_match_query('lin') === 'lin*', 'web Search keeps short prefixes');
fast_check(ap_search_fts_match_query('linux kernel') === 'linux* AND kernel*', 'web Search keeps every prefix');

ap_masto_search_budget_start(4.0);
fast_check(ap_search_fts_api_fast(), 'fast mode inside a Mastodon API search');
fast_check(ap_search_fts_match_query('lin') === 'lin', 'API: a short last word is a whole word');
fast_check(ap_search_fts_match_query('linu') === 'linu*', 'API: a 4-letter last word stays a prefix');
fast_check(ap_search_fts_match_query('linux kern') === 'linux AND kern*', 'API: only the last word is a prefix');
fast_check(ap_search_fts_match_query('#linux', 'linux') === 'htag_linux OR linux', 'API: tag queries unchanged');
putenv('VAAK_MASTO_SEARCH_PREFIX_MIN=3');
fast_check(ap_search_fts_match_query('lin') === 'lin*', 'VAAK_MASTO_SEARCH_PREFIX_MIN lowers the prefix length');
putenv('VAAK_MASTO_SEARCH_PREFIX_MIN');
putenv('VAAK_MASTO_SEARCH_FTS_FAST=0');
fast_check(!ap_search_fts_api_fast() && ap_search_fts_match_query('lin') === 'lin*', 'VAAK_MASTO_SEARCH_FTS_FAST=0 restores the old query');
putenv('VAAK_MASTO_SEARCH_FTS_FAST');
ap_masto_search_budget_end();
fast_check(!ap_search_fts_api_fast(), 'fast mode ends with the API search');

$dsn = getenv('SEARCH_FTS_FAST_PG_DSN');
if (is_string($dsn) && $dsn !== '') {
    $pdo = new PDO($dsn, getenv('SEARCH_FTS_FAST_PG_USER') ?: null, getenv('SEARCH_FTS_FAST_PG_PASS') ?: null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $GLOBALS['pdo'] = $pdo;
    function ap_db(): PDO { return $GLOBALS['pdo']; }
    $pdo->exec('DROP SCHEMA IF EXISTS fts_fast CASCADE; CREATE SCHEMA fts_fast; SET search_path = fts_fast');
    $pdo->exec("CREATE TABLE ap_search_docs (id serial PRIMARY KEY, source text, source_pk bigint, object_id text, created_at timestamptz, body text, body_tsv tsvector)");
    $pdo->exec('CREATE TABLE events (id bigint PRIMARY KEY, actor_id text)');
    $pdo->exec('CREATE TABLE mentions (id bigint PRIMARY KEY, deleted_at timestamptz)');
    $pdo->exec('CREATE TABLE masto_statuses (local_id bigint PRIMARY KEY)');
    $pdo->exec('CREATE TABLE bsky_posts (bsky_uri text PRIMARY KEY)');
    $pdo->exec('CREATE TABLE ap_users (id bigint, actor_key text, actor_id text)');
    $pdo->exec('CREATE TABLE actor_profile (actor_key text, indexable bigint)');
    $docs = [[1, 'linux kernel news', '2026-12-01'], [2, 'lin is a name', '2026-12-30'], [3, 'linux desktop', '2026-12-31'], [4, 'linear algebra', '2026-12-29']];
    foreach ($docs as [$id, $body, $at]) {
        $pdo->prepare("INSERT INTO events (id, actor_id) VALUES (?, 'https://a.example/users/x')")->execute([$id]);
        $pdo->prepare("INSERT INTO ap_search_docs (source, source_pk, object_id, created_at, body, body_tsv)
            VALUES ('event', ?, ?, ?, ?, to_tsvector('simple', ?))")->execute([$id, 'https://a.example/notes/' . $id, $at, $body, $body]);
    }
    ap_masto_search_budget_start(4.0);
    $ids = static fn(string $q): array => array_map(static fn($h) => $h['source_pk'],
        ap_search_fts_ranked_hits((string) ap_search_fts_match_query($q), '', 10, 'fedi', true));
    fast_check($ids('lin') === [2], 'Postgres: "lin" matches the whole word only');
    fast_check($ids('linu') === [3, 1], 'Postgres: "linu" is a prefix, newest first');
    fast_check($ids('linux desk') === [3], 'Postgres: whole first word, prefix last word');
    ap_masto_search_budget_end();
    fast_check(count(ap_search_fts_ranked_hits('lin*', '', 10, 'fedi', true)) === 4, 'Postgres: web Search still ranks every prefix match');
    $pdo->exec('DROP SCHEMA fts_fast CASCADE');
}

echo "masto-search-fts-fast: {$checks} checks ok\n";
