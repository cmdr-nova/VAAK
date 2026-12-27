<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
$dsn = getenv('OAUTH_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_oauth_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_OAUTH_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$writer = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
// Exercise the real Security entry point with the same clock as Rust.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-db.php', ['ap_oauth_tokens_purge_stale']);
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_db_now(): string { return gmdate('c', $GLOBALS['now']); }
$now = 1704067200;
$old = '2023-12-01T00:00:00+00:00';
$exact = gmdate('c', $now);
$later = gmdate('c', $now + 1);
$grace = gmdate('c', $now - 7 * 86400);
$rev = 'oauth-revoked-prune';
$exp = 'oauth-expired-prune';
$native = static fn ($cmd) => ap_maintain_cache_prune_native($db, $now, $cmd, $cmd === $rev ? 7 : null);
$apply = static fn ($cmd, $dry=false) => ap_maintain_cache_prune($db, $now, $dry, $cmd, $cmd === $rev ? 7 : null);
$db->exec("CREATE TABLE oauth_tokens (id BIGSERIAL PRIMARY KEY, revoked_at text, expires_at text,
    refresh_expires_at text, refresh_token_hash text)");
foreach (['expired','revoked'] as $type) {
    foreach (vaak_migrate_cpu_index_statements("idx_oauth_tokens_{$type}_retention", 'create') as $sql) $db->exec($sql);
}
// A registration with no remaining tokens must survive either purge mode.
$db->exec("CREATE TABLE oauth_apps (client_id text PRIMARY KEY);
    INSERT INTO oauth_apps VALUES ('reconnect')");
$seed = static function () use ($db, $old, $exact, $later, $grace): void {
    $db->exec("TRUNCATE oauth_tokens RESTART IDENTITY");
    $db->exec("INSERT INTO oauth_tokens(revoked_at,expires_at,refresh_expires_at,refresh_token_hash) VALUES
        ('$old','$later','$later','present'),(NULL,'$old',NULL,NULL),(NULL,'$old','$old','present'),
        (NULL,'2023-12-31 23:59:59',NULL,NULL),
        ('$grace','$old',NULL,NULL),('$exact','$old',NULL,NULL),(NULL,NULL,NULL,NULL),
        (NULL,'$exact',NULL,NULL),(NULL,'$old','$exact','present'),(NULL,'$old','$later','present'),
        (NULL,'$later','$old','present'),(NULL,'$old',NULL,'present'),(NULL,'',NULL,NULL),
        (NULL,'$old','','present'),(NULL,'2024-01-01 00:00:01',NULL,NULL)");
};
foreach ([1,0] as $enabled) {
    putenv("VAAK_RUST_OAUTH_PRUNE=$enabled");
    $seed();
    $check($apply($rev,true) === 1 && $apply($exp,true) === 3, 'dry-run counts');
    $run = $enabled ? $native : $apply;
    $check($run($rev) === 1 && $run($exp) === 3, 'purge counts');
    $check($db->query('SELECT id FROM oauth_tokens ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === range(5,15),
        'renewable, open-ended, legacy, grace and boundary sessions retained');
}
foreach ([false, true] as $immediate) {
    $seed();
    $db->beginTransaction();
    $result = ap_oauth_tokens_purge_stale(7, $immediate);
    $check($result === ['ok'=>true, 'revoked_deleted'=>$immediate ? 3 : 1,
        'expired_deleted'=>3, 'apps_deleted'=>0], 'Security counts');
    $check($db->query('SELECT id FROM oauth_tokens ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        === range($immediate ? 7 : 5, 15), 'Security retains the same unrevoked sessions as Rust');
    $check($db->query('SELECT client_id FROM oauth_apps')->fetchColumn() === 'reconnect', 'durable registration');
    $db->rollBack();
    $check($apply($exp,true) === 3, 'caller owns transaction');
}
$check(ap_oauth_tokens_purge_stale()['expired_deleted'] === 3, 'manual cleanup after rollback');
putenv('VAAK_RUST_OAUTH_PRUNE=1');
$db->exec("INSERT INTO oauth_tokens(expires_at) VALUES ('$old')");
$writer->beginTransaction();
$writer->exec("UPDATE oauth_tokens SET expires_at='$later' WHERE id=16");
$check($native($exp) === 0 && $apply($exp,true) === 1, 'skip concurrent renewal');
$db->exec("SET statement_timeout='2s'");
$check(ap_oauth_tokens_purge_stale(7, true)['expired_deleted'] === 0, 'Security skips in-flight renewal');
$writer->commit();
$db->exec("RESET statement_timeout");
$check($apply($exp,true) === 0, 'renewed token retained');
$db->exec("INSERT INTO oauth_tokens(expires_at) SELECT '$old' FROM generate_series(1,501)");
$check(ap_oauth_tokens_purge_stale()['expired_deleted'] === 501, 'Security drains multiple pages');
$db->exec("INSERT INTO oauth_tokens(expires_at) SELECT '$old' FROM generate_series(1,501);
    CREATE SEQUENCE pages;
    CREATE FUNCTION interrupt_page() RETURNS trigger LANGUAGE plpgsql AS \$\$
    BEGIN
        IF nextval('pages')=2 THEN RAISE EXCEPTION 'expected interruption'; END IF;
        RETURN NULL;
    END \$\$;
    CREATE TRIGGER interrupt BEFORE DELETE ON oauth_tokens FOR EACH STATEMENT EXECUTE FUNCTION interrupt_page()");
$failed = false;
try {
    $apply($exp);
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $apply($exp,true) === 1, 'no replay after page one');
$check($native($exp) === 1 && $apply($exp,true) === 0, 'next run recovers');
$db->exec("INSERT INTO oauth_tokens(revoked_at) SELECT '$old' FROM generate_series(1,10001)");
$check($native($rev) === 10001, 'drain initial revoked backlog');
echo "OAuth PostgreSQL retention PASS\n";
