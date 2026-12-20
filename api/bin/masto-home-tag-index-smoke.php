<?php
declare(strict_types=1);
/**
 * Ice Cubes Home followed-tag rows through the search docs' htag_ tokens
 * (ap_masto_followed_tag_event_rows_indexed, api/ap-masto-entities.php),
 * run against real PostgreSQL: a swallowed SQL error would silently fall
 * back to the slow scan, so the query itself is executed here.
 * Uses its own schema (dropped at the end) with tables named like the real
 * ones and search_path set to it only, so it touches no data and the real
 * tables cannot answer in its place.
 * DSN: MASTO_TAG_INDEX_PG_DSN, else AP_DB_DSN (pgsql only). Without one it
 * checks the tsquery builder only.
 */

require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', [
    'ap_masto_followed_tag_tsquery',
    'ap_masto_followed_tag_event_rows_indexed',
]);

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

check(ap_masto_followed_tag_tsquery(['caturday', 'café', 'x', '___', 'a;b', 'caturday']) === 'htag_caturday | htag_café',
    'tsquery keeps only indexable tags: ' . var_export(ap_masto_followed_tag_tsquery(['caturday', 'café', 'x', '___', 'a;b']), true));
check(ap_masto_followed_tag_tsquery(['x', '!!']) === null, 'no indexable tag -> null');

$dsn = (string) (getenv('MASTO_TAG_INDEX_PG_DSN') ?: getenv('AP_DB_DSN') ?: '');
if (!str_starts_with($dsn, 'pgsql:')) {
    echo "masto_home_tag_index_smoke_ok checks={$checks} pg=0\n";
    exit(0);
}
$pdo = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function ap_db(): PDO { return $GLOBALS['pdo']; }
$schema = 'tag_index_smoke_' . getmypid();
$pdo->exec("CREATE SCHEMA {$schema}");
register_shutdown_function(static function () use ($pdo, $schema): void {
    $pdo->exec("DROP SCHEMA IF EXISTS {$schema} CASCADE");
});
$pdo->exec("SET search_path TO {$schema}");
$pdo->exec("CREATE TABLE events (id BIGINT PRIMARY KEY, type TEXT, actor_id TEXT, summary TEXT, action_taken TEXT, object_id TEXT, host TEXT, created_at TEXT)");
$pdo->exec("CREATE TABLE ap_search_docs (id BIGSERIAL PRIMARY KEY, source TEXT NOT NULL, source_pk BIGINT NOT NULL, object_id TEXT, created_at TEXT NOT NULL, body TEXT NOT NULL,
    body_tsv tsvector GENERATED ALWAYS AS (to_tsvector('simple', body)) STORED)");
$now = gmdate('Y-m-d\TH:i:s.000\Z');
$old = gmdate('Y-m-d\TH:i:s.000\Z', time() - 30 * 86400);
$rows = [
    // id, type, summary, action, doc created_at, doc body tags
    [1, 'Create', 'Hello #Caturday', 'log', $now, 'hello caturday htag_caturday'],
    [2, 'Create', 'Café time #café', 'log', $now, 'café time htag_café'],
    [3, 'Create', 'No tags here', 'log', $now, 'no tags here'],
    [4, 'Create', 'Old #caturday', 'log', $old, 'old htag_caturday'],
    [5, 'Create', 'Dropped #caturday', 'forward_dropped', $now, 'dropped htag_caturday'],
    [6, 'Like', '#caturday like', 'log', $now, 'like htag_caturday'],
    [7, 'Announce', 'Boosted #dogs', 'local_observe', $now, 'boosted htag_dogs'],
];
$ev = $pdo->prepare('INSERT INTO events (id, type, actor_id, summary, action_taken, object_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
$doc = $pdo->prepare("INSERT INTO ap_search_docs (source, source_pk, created_at, body) VALUES ('event', ?, ?, ?)");
foreach ($rows as [$id, $type, $summary, $action, $at, $body]) {
    $ev->execute([$id, $type, 'https://remote.example/users/a', $summary, $action, 'https://remote.example/notes/' . $id, $at]);
    $doc->execute([$id, $at, $body]);
}
// An outbox doc pointing at id 1 must not join in a second time.
$pdo->exec("INSERT INTO ap_search_docs (source, source_pk, created_at, body) VALUES ('outbox', 3, '{$now}', 'htag_caturday')");

$got = ap_masto_followed_tag_event_rows_indexed(['caturday', 'café', 'dogs'], 60);
check(is_array($got), 'index query ran (null means the SQL failed)');
$ids = array_map(static fn (array $r): int => (int) $r['id'], $got);
check($ids === [7, 2, 1], 'tagged, recent, logged Create/Announce only, newest id first: ' . json_encode($ids));
check(isset($got[0]['summary'], $got[0]['actor_id'], $got[0]['object_id']), 'full event rows come back');
check(ap_masto_followed_tag_event_rows_indexed(['caturday'], 60) !== null
    && array_map(static fn (array $r): int => (int) $r['id'], ap_masto_followed_tag_event_rows_indexed(['caturday'], 60)) === [1], 'single tag');
check(ap_masto_followed_tag_event_rows_indexed(['x'], 60) === [], 'no indexable tag -> no rows, no scan');
putenv('VAAK_MASTO_HOME_TAG_INDEX=0');
check(ap_masto_followed_tag_event_rows_indexed(['caturday'], 60) === null, 'switch off -> caller scans');
putenv('VAAK_MASTO_HOME_TAG_INDEX');
$pdo->exec('DROP TABLE ap_search_docs');
check(ap_masto_followed_tag_event_rows_indexed(['caturday'], 60) === null, 'no index table -> caller scans');

echo "masto_home_tag_index_smoke_ok checks={$checks} pg=1\n";
