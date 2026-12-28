<?php
declare(strict_types=1);
// Empty disposable PostgreSQL only. The HTTP effect is a local 304 stub.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('AP_DB_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_rss_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) {
    throw new RuntimeException('Set a loopback vaak_rss_fixture DSN and VAAK_WORKER_BIN');
}
$db = new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD') ?: null);
if ($db->query("SELECT to_regclass('rss_feeds')")->fetchColumn() !== null) {
    throw new RuntimeException('Use an empty RSS fixture');
}
require __DIR__ . '/migration-reference-functions.php';
require dirname(__DIR__) . '/ap-rss-due.php';
reference_load(dirname(__DIR__).'/ap-rss.php', [
    'ap_rss_migrate', 'ap_rss_feed_by_id', 'ap_rss_refresh_feed', 'ap_rss_refresh_loaded_feed',
]);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_column_exists(): bool { return false; }
function ap_rss_reddit_json_url(): ?string { return null; }
function ap_rss_moltbook_source(): ?array { return null; }
function ap_rss_http_get($url, $etag, $modified): array {
    $GLOBALS['requests'][] = [$url, $etag, $modified];
    return ['status'=>304];
}
function rss_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
$checks = 0;
$requests = [];
ap_rss_migrate();
putenv('VAAK_RUST_RSS_DUE=1');
[$pid,$oid] = $db->query("SELECT pg_backend_pid(), 'rss_feeds'::regclass::oid")->fetch(PDO::FETCH_NUM);
function rss_native(int $limit, int $age): array {
    global $pid, $oid;
    $plan = ap_rust_worker_exchange('rss-due', [
        '--backend', (string)$pid, '--table', (string)$oid, '--limit', (string)$limit, '--min-age', (string)$age,
    ], static fn() => throw new RuntimeException('Unexpected effect'));
    if (!$plan || array_keys($plan) !== ['ids']) throw new RuntimeException('Expected native ID-only plan');
    return $plan['ids'];
}
rss_check(rss_native(20,10) === [], 'empty plan');
$db->exec("INSERT INTO rss_feeds(owner_user_id,feed_url,enabled,last_fetched_at,last_error,etag,last_modified)
    SELECT owner_id,'https://example.invalid/?private='||token,enabled,
           now()-make_interval(mins => age),err,'tag','modified'
    FROM (VALUES (1,1,true,60,''),(1,2,true,NULL,''),(2,2,true,NULL,''),
        (1,4,true,6,'error'),(1,5,true,4,'error'),(1,6,true,9,''),
        (1,7,false,NULL,''),(1,8,true,60,''),(1,9,true,30,'error')) f(owner_id,token,enabled,age,err)");
$expected = [2,3,9,4,1,8];
rss_check(rss_native(20,10) === $expected, 'priority, ties, same URL across owners and disabled exclusion');
rss_check(ap_rss_poll_ids(20,10) === $expected, 'adapter order');
foreach ([[20,10],[0,0],[100,200],[50,3],[4,10]] as [$limit,$age]) {
    $ids = rss_native($limit,$age);
    putenv('VAAK_RUST_RSS_DUE=0');
    rss_check(ap_rss_poll_ids($limit,$age) === $ids, 'rollback parity');
    putenv('VAAK_RUST_RSS_DUE=1');
}
$db->exec("UPDATE rss_feeds SET enabled=false WHERE id=2;
           UPDATE rss_feeds SET last_fetched_at=now() WHERE id=9;
           DELETE FROM rss_feeds WHERE id=4");
foreach ([2,9,4] as $id) rss_check(ap_rss_poll_due_row($id,10) === null, 'stale plan');
rss_check(!ap_rss_refresh_feed(3,1)['ok'] && !$requests, 'scoped lookup before fetch');
$row = ap_rss_poll_due_row(3,10);
rss_check(ap_rss_refresh_loaded_feed($row,false)['unchanged'] &&
    $requests === [[$row['feed_url'],'tag','modified']], 'conditional request');
rss_check(ap_rss_refresh_feed(3,2,true)['unchanged'] && $requests[1] === [$row['feed_url'],'',''], 'manual force');
rss_check(rss_native(20,10) === [1,8], '304 refreshed');
$db->exec("INSERT INTO rss_feeds(owner_user_id,feed_url) SELECT 1,'https://example.invalid/'||n FROM generate_series(1,60) n");
rss_check(count(rss_native(99,10)) === 50, 'maximum batch');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
rss_check(ap_rss_poll_ids(2,10) === [10,11], 'unavailable worker');
echo "RSS polling passed ($checks checks)\n";
