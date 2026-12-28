<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/ap-inbox-retention.php';
$dsn = getenv('INBOX_PRUNE_TEST_DSN') ?: '';
if (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_inbox_retention_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: '')) throw new RuntimeException('Disposable fixture and worker required');
putenv('AP_DB_DSN=' . $dsn);
putenv('VAAK_RUST_INBOX_PRUNE=1');
$open = static fn () => new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db = $open();
$writer = $open();
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$migrations = dirname(__DIR__) . '/migrations/';
$db->exec(file_get_contents($migrations . '20261029_inbox_spool_postgres.sql'));
$page = static fn (bool $shadow = false) => ap_inbox_retention_page($db, $shadow ? 'shadow' : 'spool');
$check($page(true) === ['absent',0] && $page() === ['idle',0], 'optional table and idle path');
$db->exec(file_get_contents($migrations . '20261104_inbox_route_shadow_postgres.sql'));
$insert = "INSERT INTO ap_inbox_spool(key_id,request_path,signature_path,activity_type,body,state,finished_at)
    SELECT '','','','','',state,now() - age FROM ";
foreach (['rust'=>1, 'pdo'=>0] as $path=>$enabled) {
    putenv("VAAK_RUST_INBOX_PRUNE=$enabled");
    $db->exec('TRUNCATE ap_inbox_spool,ap_inbox_route_shadow RESTART IDENTITY');
    $db->exec($insert . "(VALUES ('done',interval '8 days'),('dropped',interval '9 days'),
        ('failed',interval '31 days'),('failed',interval '29 days'),('pending',interval '90 days'),
        ('processing',interval '90 days'),('done',NULL),('done',interval '6 days'),
        ('other',interval '90 days'),('failed',interval '40 days')) f(state,age)");
    $db->exec("INSERT INTO ap_inbox_route_shadow VALUES (1,'',now()),(2,'',now()-interval '8 days')");
    $writer->beginTransaction();
    $writer->exec("UPDATE ap_inbox_spool SET state='pending', finished_at=NULL WHERE id=10");
    $check($page() === [$path,3], 'strict state windows, concurrent retry');
    $writer->commit();
    $check($db->query('SELECT id FROM ap_inbox_spool ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === range(4,10), 'surviving deliveries');
    $check($page(true) === [$path,1] && $db->query('SELECT spool_id FROM ap_inbox_route_shadow')->fetchColumn() === 1, 'independent shadow expiry');
    $check($page() === ['idle',0] && $page(true) === ['idle',0], 'idempotent');
    $db->exec($insert . "(SELECT 'done' AS state,interval '8 days' AS age FROM generate_series(1,5001)) f");
    $db->exec("INSERT INTO ap_inbox_route_shadow SELECT i,'',now()-interval '9 days' FROM generate_series(2,5002) i");
    foreach ([false,true] as $shadow) {
        $check($page($shadow) === [$path,5000] && $page($shadow) === [$path,1], 'one page per tick');
    }
}
putenv('VAAK_RUST_INBOX_PRUNE=1');
// PostgreSQL now() is frozen inside the caller transaction.
$db->beginTransaction();
$db->exec($insert . "(VALUES ('done',interval '7 days'),('failed',interval '30 days')) f(state,age)");
$db->exec("INSERT INTO ap_inbox_route_shadow VALUES (2,'',now()-interval '7 days')");
$check($page() === ['idle',0] && $page(true) === ['idle',0], 'strict boundaries');
$db->rollBack();
$db->exec($insert . "(VALUES ('done',interval '10 days')) f(state,age)");
$db->exec("INSERT INTO ap_inbox_route_shadow VALUES (2,'',now()-interval '8 days');
    CREATE SEQUENCE attempts;
    CREATE FUNCTION interrupt_cleanup() RETURNS trigger LANGUAGE plpgsql AS \$\$
    BEGIN
        IF nextval('attempts')=1 THEN RAISE EXCEPTION 'expected interruption'; END IF;
        RETURN NULL;
    END \$\$;
    CREATE TRIGGER interrupt BEFORE DELETE ON ap_inbox_spool FOR EACH STATEMENT EXECUTE FUNCTION interrupt_cleanup()");
ap_inbox_retention_tick($db);
$check($page(true) === ['idle',0] && $page() === ['rust',1], 'no replay, independent shadow and next tick recovery');
$check($db->query("SELECT count(*) FROM ap_inbox_spool WHERE state='pending'")->fetchColumn() === 2, 'pending retained');
echo "Inbox retention PostgreSQL PASS\n";

// Recovery owns only the abandoned attempt. Test the actual drain statements.
// The real router translates this signal to a dropped row.
final class ApInboxSpoolReject extends RuntimeException {}
$db->exec("CREATE TEMP TABLE followers(owner_actor_id text, actor_id text);
    CREATE TEMP TABLE ap_follow_requests(owner_actor_id text, actor_id text, status text, follow_activity_id text)");
$owner = 'https://local.invalid/users/a_b';
$actor = 'https://remote.invalid/users/b';
$unexpected = static fn () => throw new LogicException('unexpected replay');
$reject = static function (callable $run): void {
    try { $run(); } catch (ApInboxSpoolReject $e) { return; }
    throw new LogicException('expected superseded Follow');
};
[$claim, $finish, $retry] = ap_inbox_drain_statements($db);
$recover = static fn () => ap_inbox_recover_page($db);
$seed = "INSERT INTO ap_inbox_spool(key_id,request_path,signature_path,activity_type,body,state,attempts,claimed_at,result)
    SELECT '','','','','',state,n,now()-age,'prior' FROM ";
foreach (['rust'=>1,'pdo'=>0] as $path=>$enabled) {
    putenv("VAAK_RUST_INBOX_RECOVERY=$enabled");
    $db->exec('TRUNCATE ap_inbox_spool RESTART IDENTITY');
    $db->exec($seed . "(VALUES ('processing',4,interval '11 minutes'),('processing',5,interval '15 minutes'),
        ('processing',1,interval '9 minutes'),('processing',2,NULL),('done',1,interval '1 hour'),
        ('processing',3,interval '2 hours')) f(state,n,age)");
    $writer->beginTransaction();
    $writer->exec("UPDATE ap_inbox_spool SET state='done' WHERE id=6");
    $check($recover() === [$path,2], 'skip concurrent completion');
    $writer->commit();
    $check($db->query("SELECT count(*) FROM ap_inbox_spool WHERE
        (id=1 AND attempts=4 AND state='pending' AND claimed_at IS NULL AND finished_at IS NULL AND result='prior')
        OR (id=2 AND attempts=5 AND state='failed' AND claimed_at IS NULL AND finished_at IS NOT NULL AND result='error: run ended while processing')
        OR (id IN (3,4) AND state='processing') OR (id IN (5,6) AND state='done')")->fetchColumn() === 6, 'recovery state machine');
    $check($recover() === ['idle',0], 'no worker for an idle queue');
    $db->exec('TRUNCATE ap_inbox_spool RESTART IDENTITY');
    $db->exec($seed . "(VALUES ('pending',0,NULL::interval)) f(state,n,age)");
    $claim->execute();
    $first = $claim->fetch(PDO::FETCH_ASSOC);
    $db->exec('TRUNCATE followers, ap_follow_requests');
    $old = new ApInboxFollowProgress($db, $first);
    $write = static function () use ($db, $owner, $actor): bool {
        return $db->prepare('INSERT INTO followers VALUES (?,?)')->execute([$owner, $actor]);
    };
    try {
        $old->store($owner, $actor, null, false, static fn () => $write() && false);
        throw new LogicException('failed write committed');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'Could not store inbound Follow'
            && !$db->query('SELECT count(*) FROM followers')->fetchColumn(), 'rollback relationship');
    }
    $incoming = $old->store($owner, $actor, null, false, $write);
    $accept = $old->suffix('accept');
    $back = $old->suffix('back');
    $check($accept !== $back && $old->deliver('accept', static fn () => !$db->inTransaction()), 'send outside transaction');
    $check(!$old->deliver('back', static fn () => false), 'failed send remains eligible');
    $db->exec("UPDATE ap_inbox_spool SET claimed_at=now()-interval '11 minutes'");
    $check($recover() === [$path,1], 'requeue abandoned claim');
    $claim->execute();
    $second = $claim->fetch(PDO::FETCH_ASSOC);
    $check($second['attempts'] === 2, 'new attempt');
    try {
        $old->deliver('back', $unexpected);
        throw new LogicException('stale send');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'Lost inbox Follow claim', 'stale worker fenced before delivery');
    }
    $new = new ApInboxFollowProgress($db, $second);
    $reject(static fn () => $new->store($owner . '2', $actor, null, false, $unexpected));
    $reject(static fn () => $new->store($owner, $actor, null, true, $unexpected));
    $check($new->store($owner, $actor, null, false, $unexpected) === $incoming
        && $new->suffix('accept') === $accept && $new->suffix('back') === $back, 'stable IDs on recovery');
    $check($new->deliver('accept', $unexpected) && $new->deliver('back', static fn () => true), 'resume unfinished send');
    $db->exec('DELETE FROM followers');
    $reject(static fn () => $new->store($owner, $actor, null, false, $unexpected));
    $finish->execute(['done','stale',1,$first['attempts'],$first['claimed_at']]);
    $retry->execute(['pending','stale',30,'pending',1,$first['attempts'],$first['claimed_at']]);
    $check(!$finish->rowCount() && !$retry->rowCount(), 'reject stale completion and retry');
    $finish->execute(['done','new',1,2,$second['claimed_at']]);
    $retry->execute(['pending','late exception',30,'pending',1,2,$second['claimed_at']]);
    $check($finish->rowCount() === 1 && !$retry->rowCount(), 'shadow exception cannot reopen finished work');
    $db->exec($seed . "(VALUES ('pending',0,NULL::interval)) f(state,n,age)");
    $claim->execute();
    $manualRow = $claim->fetch(PDO::FETCH_ASSOC);
    $pending = new ApInboxFollowProgress($db, $manualRow);
    $pendingId = $pending->store($owner, $actor, null, true, static fn ($id) =>
        $db->prepare("INSERT INTO ap_follow_requests VALUES (?,?,'pending',?)")->execute([$owner, $actor, $id]));
    $check($pendingId !== $incoming && $pending->store($owner, $actor, null, true, $unexpected) === $pendingId, 'independent request');
    $db->exec("UPDATE ap_follow_requests SET status='rejected'");
    $reject(static fn () => $pending->store($owner, $actor, null, true, $unexpected));
    $finish->execute(['done','manual',$manualRow['id'],1,$manualRow['claimed_at']]);
    $db->exec($seed . "(SELECT 'processing' AS state,1 AS n,interval '12 minutes' AS age FROM generate_series(1,501)) f");
    $check($recover() === [$path,500] && $recover() === [$path,1], 'bounded recovery');
    $claim->execute();
    $row = $claim->fetch(PDO::FETCH_ASSOC);
    $retry->execute(['pending','transient',120,'pending',$row['id'],$row['attempts'],$row['claimed_at']]);
    $check($retry->rowCount() === 1, 'active claim retains retry path');
}
putenv('VAAK_RUST_INBOX_RECOVERY=1');
$db->beginTransaction();
$db->exec($seed . "(VALUES ('processing',3,interval '10 minutes')) f(state,n,age)");
$check($recover() === ['idle',0], 'exact ten-minute boundary survives');
$db->rollBack();
$db->exec($seed . "(VALUES ('processing',2,interval '20 minutes')) f(state,n,age)");
$db->exec("ALTER SEQUENCE attempts RESTART WITH 1;
    CREATE TRIGGER fail_recovery BEFORE UPDATE ON ap_inbox_spool FOR EACH STATEMENT EXECUTE FUNCTION interrupt_cleanup()");
ap_inbox_retention_tick($db);
$check($recover() === ['rust',1], 'an interrupted recovery waits for the next tick');
echo "Inbox claim recovery PostgreSQL PASS\n";

// Claude: shadow, spool and push retention must stay independent. Exercise
// the real binary against permanent tables so the OID handshake is tested.
$push = static fn () => ap_inbox_retention_page($db, 'push');
$check($push() === ['absent',0], 'pre-migration push table');
$db->exec(file_get_contents($migrations . '20261227_inbox_push_postgres.sql'));
$jobs = "INSERT INTO ap_inbox_push(spool_id,owner_user_id,source_kind,source_id,source_created,actor_id,push_type,queued_at,due_at,outcome)
    SELECT 0,7,CASE WHEN i%2=0 THEN 'bsky_dm' ELSE 'dm' END,i,'fixture','','dm',
        now()-interval '25 hours',CASE WHEN i%2=0 THEN now() END,CASE WHEN i%2=1 THEN 'done' END
    FROM generate_series(1,504) i";
foreach (['rust'=>1, 'pdo'=>0] as $path=>$enabled) {
    putenv("VAAK_RUST_INBOX_PRUNE=$enabled");
    $db->exec("TRUNCATE ap_inbox_push RESTART IDENTITY");
    $db->exec($jobs);
    $db->exec("UPDATE ap_inbox_push SET queued_at=now() WHERE id>502");
    $writer->beginTransaction();
    $writer->exec("UPDATE ap_inbox_push SET queued_at=now() WHERE id=1");
    $check($push() === [$path,500], 'locked oldest row skipped and page bounded');
    $writer->commit();
    $check($db->query('SELECT id FROM ap_inbox_push ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === [1,502,503,504], 'stable age and id order');
    $check($push() === [$path,1] && $push() === ['idle',0], 'tail page and idle');
    $db->beginTransaction();
    $db->exec("UPDATE ap_inbox_push SET queued_at=now()-interval '1 day'");
    $check($push() === ['idle',0], 'strict cutoff');
    $db->rollBack();
}
putenv('VAAK_RUST_INBOX_PRUNE=1');
$db->exec("UPDATE ap_inbox_push SET queued_at=now()-interval '2 days' WHERE id=1;
    ALTER SEQUENCE attempts RESTART WITH 1;
    CREATE TRIGGER fail_push BEFORE DELETE ON ap_inbox_push FOR EACH STATEMENT EXECUTE FUNCTION interrupt_cleanup()");
ap_inbox_retention_tick($db);
$check((int)$db->query('SELECT last_value FROM attempts')->fetchColumn() === 1, 'no fallback replay after acknowledged failure');
$check(ApInboxPush::claim($db) !== null, 'fresh delivery claim survives cleanup failure');
$check($push() === ['rust',1] && $push() === ['idle',0], 'retry on next housekeeping tick');
echo "Inbox push retention PostgreSQL PASS\n";
