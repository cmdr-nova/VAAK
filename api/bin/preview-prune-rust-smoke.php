<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('PREVIEW_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_preview_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_PREVIEW_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$now = 1704067200;
$db->exec("CREATE TABLE link_preview_cards (url text PRIMARY KEY, expires_at text NOT NULL);
    CREATE INDEX idx_link_preview_expires ON link_preview_cards(expires_at);
    INSERT INTO link_preview_cards VALUES ('equal','2024-01-01T00:00:00+00:00'),
        ('live','2024-01-01T00:00:01+00:00'), ('refresh','2023-01-01T00:00:00+00:00');
    INSERT INTO link_preview_cards SELECT i::text,'2023-12-31T23:59:59+00:00' FROM generate_series(1,10001) i");
$remaining = static fn () => ap_maintain_cache_prune($db,$now,true, 'preview-prune');
$check($remaining() === 10002, 'dry run includes full backlog');
$writer = $open();
$writer->beginTransaction();
$writer->exec("UPDATE link_preview_cards SET expires_at='2025-01-01T00:00:00+00:00' WHERE url='refresh'");
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === 10000 && $remaining() === 2, 'cap and dry run');
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === 1 && $remaining() === 1, 'skip in-flight refresh');
putenv('VAAK_RUST_PREVIEW_PRUNE=0');
$check(ap_maintain_cache_prune($db,$now,false, 'preview-prune') === 0 && $remaining() === 1, 'rollback skips locked rows');
putenv('VAAK_RUST_PREVIEW_PRUNE=1');
$writer->commit();
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === 0, 'idempotent');
$check($db->query('SELECT url FROM link_preview_cards ORDER BY url')->fetchAll(PDO::FETCH_COLUMN)
    === ['equal','live','refresh'], 'expiry boundary and refreshed row');
$db->exec("CREATE TEMP TABLE link_preview_cards (LIKE public.link_preview_cards)");
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === null, 'reject mismatched relation');
$db->exec('DROP TABLE pg_temp.link_preview_cards');
$db->exec(<<<'SQL'
INSERT INTO link_preview_cards SELECT i::text,'2023-12-31T23:59:59+00:00' FROM generate_series(1,501) i;
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected preview interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON link_preview_cards FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    ap_maintain_cache_prune($db,$now,false, 'preview-prune');
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $remaining() === 1, 'no PHP replay after partial commit');
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === 1, 'later retry');
$db->exec("INSERT INTO link_preview_cards VALUES ('old','2023-01-01T00:00:00+00:00')");
$db->beginTransaction();
$check(ap_maintain_cache_prune_native($db,$now, 'preview-prune') === null && ap_maintain_cache_prune($db,$now,false, 'preview-prune') === 1, 'stay on caller transaction');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check(ap_maintain_cache_prune($db,$now,false, 'preview-prune') === 1 && $remaining() === 0, 'missing binary rollback');
echo "PostgreSQL preview prune PASS\n";
