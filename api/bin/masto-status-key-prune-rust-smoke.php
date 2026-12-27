<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-maintain-cache.php';
$dsn = getenv('STATUS_KEY_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_key_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_MASTO_STATUS_KEY_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER'), getenv('AP_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
require dirname(__DIR__, 2) . '/deploy/remote/migrate.php';
require dirname(__DIR__) . '/ap-masto-idempotency.php';
function ap_db(): PDO { return $GLOBALS['writer']; }
function ap_masto_json(array $body, int $status = 200): never {
    throw new RuntimeException('Unexpected publishing response', $status);
}
$plan = vaak_migrate_additive_plan(vaak_migrate_sql_statements(
    file_get_contents(dirname(__DIR__).'/migrations/20261225_masto_status_keys_postgres.sql')), 'status keys');
foreach ($plan['statements'] as $sql) {
    if (str_starts_with($sql, 'CREATE ')) $db->exec($sql);
}
$now = time();
$command = 'masto-status-key-prune';
$dry = static fn () => ap_maintain_cache_prune($db, $now, true, $command);
$apply = static fn () => ap_maintain_cache_prune($db, $now, false, $command);
$native = static fn () => ap_maintain_cache_prune_native($db, $now, $command);
$seed = static function (int $n) use ($db,$now) {
    $db->exec("INSERT INTO masto_status_keys
        SELECT 4,i::text,'input','obj','status',$now-3700,$now-100,1 FROM generate_series(1,$n) i");
};
$insert = $db->prepare('INSERT INTO masto_status_keys VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
foreach ([
    [1,'shared','status',0,1], [2,'shared','status',1,1],
    [1,'live','dm',1,0], [1,'old','dm',-1,0], [3,'renew','status',-300,1],
] as [$owner,$key,$kind,$offset,$done]) {
    $insert->execute([$owner,hash('sha256',$key),'input','original',$kind,$now+$offset-3600,$now+$offset,$done]);
}
$seed(10000);
$check($dry() === 10003, 'dry run includes exact expiry and full backlog');

// Use the real request-side claim on a second connection. The old version
// remains visible to the sweep until this transaction commits.
$writer = $open();
$writer->beginTransaction();
$vaak_owner_id = 3;
$vaak_actor_id = 'https://local.test/users/three';
$_SERVER['HTTP_IDEMPOTENCY_KEY'] = 'renew';
$guard = ApMastoStatusKey::start(['status'=>'new']);
$object = $vaak_actor_id . '/notes/new';
$guard->claim($object,'status');
$check($native() === 10000 && $dry() === 3, 'page budget');
$check($native() === 2 && $dry() === 1, 'locked renewal skipped');
putenv('VAAK_RUST_MASTO_STATUS_KEY_PRUNE=0');
$check($apply() === 0 && $dry() === 1, 'PHP rollback skips locked renewal');
putenv('VAAK_RUST_MASTO_STATUS_KEY_PRUNE=1');
$writer->commit();
$check($native() === 0, 'renewal survives');
$check($db->query('SELECT owner_user_id,object_id FROM masto_status_keys ORDER BY owner_user_id')
    ->fetchAll(PDO::FETCH_KEY_PAIR) === [1=>'original',2=>'original',3=>$object], 'same key across owners and active DM');
try {
    ApMastoStatusKey::start(['status'=>'new']);
    throw new RuntimeException('duplicate request admitted');
} catch (RuntimeException $e) {
    $check($e->getCode() === 409, 'uncompleted claim still busy');
}
$guard->complete();
$check((int)$db->query('SELECT completed FROM masto_status_keys WHERE owner_user_id=3')->fetchColumn() === 1, 'claim completion retained');
$db->exec('CREATE TEMP TABLE masto_status_keys (LIKE public.masto_status_keys)');
$check($native() === null, 'private table mismatch');
$db->exec('DROP TABLE pg_temp.masto_status_keys');
$seed(501);
$db->exec(<<<'SQL'
CREATE SEQUENCE pages;
CREATE FUNCTION stop_second() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF nextval('pages') = 2 THEN RAISE EXCEPTION 'expected status key interruption'; END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER stop_second BEFORE DELETE ON masto_status_keys FOR EACH STATEMENT EXECUTE FUNCTION stop_second();
SQL);
$failed = false;
try {
    $apply();
} catch (RuntimeException $e) {
    $failed = str_contains($e->getMessage(), 'stopped without result');
}
$check($failed && $dry() === 1, 'no replay after committed page');
$check($native() === 1, 'later retry');
$seed(501);
$db->beginTransaction();
$check($native() === null && $apply() === 501, 'stay on caller transaction');
$db->rollBack();
putenv('VAAK_WORKER_BIN=/nonexistent/vaak-worker');
$check($apply() === 501 && $dry() === 0, 'worker unavailable');
echo "PostgreSQL Mastodon status key cleanup PASS\n";
