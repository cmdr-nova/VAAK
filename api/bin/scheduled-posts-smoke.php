<?php
declare(strict_types=1);
// Actual queue, binder and actor helpers. Replace only the external publication.
if (PHP_SAPI !== 'cli') exit(1);
$dsn = getenv('SCHEDULED_POSTS_TEST_DSN') ?: 'sqlite::memory:';
$pg = $dsn !== 'sqlite::memory:';
if ($pg && (!preg_match('/^pgsql:host=127\.0\.0\.1;port=\d+;dbname=vaak_scheduled_fixture$/D', $dsn)
    || !is_executable(getenv('VAAK_WORKER_BIN') ?: ''))) {
    throw new RuntimeException('Expected disposable database and worker');
}
putenv('AP_DB_DSN='.$dsn);
putenv('VAAK_RUST_SCHEDULED_POSTS=1');
$db = new PDO($dsn, getenv('AP_DB_USER') ?: null, getenv('AP_DB_PASSWORD') ?: null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$crash = $argv[1] ?? '';
if ($crash !== '') {
    if (!$pg || !in_array($crash, ['before','after','blog-prepare','blog-before','blog-after'], true)
        || !hash_equals((string) $db->query('SELECT nonce FROM crash_fixture')->fetchColumn(), $argv[2] ?? '')) {
        throw new RuntimeException('Expected isolated crash fixture');
    }
} elseif ($pg && $db->query("SELECT count(*) FROM pg_class WHERE relnamespace='public'::regnamespace")->fetchColumn() != 0) {
    throw new RuntimeException('Empty fixture required');
}
$api = dirname(__DIR__);
require __DIR__.'/migration-reference-functions.php';
reference_load($api.'/ap-db.php', ['ap_normalize_visibility','ap_db_now','ap_request_actor_set','ap_request_actor_get','ap_db_session_bound',
    'ap_db_default_owner_user_id','ap_db_session_owner_user_id','ap_local_actor_id']);
reference_load($api.'/ap-db.php', ['ap_outbox_store','ap_db_driver','ap_db_last_insert_id','ap_fix_utf8',
    'ap_masto_status_register','ap_masto_status_by_note_id']);
function ap_create_finalize(array $create): array { return $create; }
function ap_home_recommendation_record_publication(array $note, array $create): void {}
reference_load($api.'/ap-action-queue.php', ['ap_action_queue_bind_owner']);
reference_load($api.'/ap-r2.php', ['ap_media_by_local_ids','ap_media_attach_to_status']);
reference_load($api.'/ap-queue.php', ['ap_queue_visibility','ap_queue_enqueue','ap_queue_get','ap_queue_get_owned','ap_queue_row_owned','ap_queue_owner_user_id',
    'ap_queue_cancel','ap_queue_update_content','ap_queue_retry']);
require $api.'/ap-scheduled-posts.php';
function ap_db(): PDO { return $GLOBALS['db']; }
function ap_actor_key_paths(string $key): array { return ['private'=>'fixture']; }
$checks = 0;
function scheduled_check(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
    $GLOBALS['checks']++;
}
$sent = [];
scheduled_check(!ap_queue_enqueue('direct', visibility:'direct')['ok'] && ap_queue_visibility('unknown')===null
    && ap_queue_visibility([])===null, 'reject unsupported audience before enqueue');
scheduled_check(ap_queue_visibility('followers_only')==='private' && ap_queue_visibility('local_only')==='local'
    && ap_queue_visibility('silent')==='unlisted' && ap_queue_visibility('public')==='public', 'supported aliases');
function ap_publish_status_text($content,$reply,$to,$media,$warning,$sensitive,$quote,$poll,$visibility,$beforeStore,$scheduledStore,$scheduledCover=null): array {
    if ($scheduledCover !== null) {
        scheduled_check(!$media && $scheduledCover['description']==='Teaser alt' && !ap_db()->inTransaction(), 'compose only reads source metadata');
        if ($GLOBALS['crash']==='prepare') exit(72);
    }
    $owner = ap_db_default_owner_user_id();
    $GLOBALS['sent'][] = [$content, $owner, ap_local_actor_id(), $visibility, $media];
    if ($content === 'first') {
        ap_db()->exec("UPDATE ap_post_queue SET scheduled_at='2099-01-01' WHERE id=2");
        ap_db()->exec("UPDATE ap_post_queue SET state='cancelled' WHERE id=3");
        scheduled_check(array_column(ap_media_by_local_ids([4,5]),'local_id') === [4], 'owner media filter');
    }
    if (str_ends_with($content, '?tab=blog&post=changed-cover')) {
        ap_db()->exec('UPDATE masto_media SET owner_user_id=2 WHERE local_id=30');
    }
    if (str_ends_with($content, '?tab=blog&post=lost-lease')) {
        ap_db()->exec("UPDATE vaak_blog_posts SET updated_at='2099-01-01T00:00:00Z' WHERE id=11;
            UPDATE vaak_blog_posts SET scheduled_at='2099-01-01T00:00:00Z' WHERE id=12");
    }
    if ($content === 'lost') ap_db()->exec("UPDATE ap_post_queue SET claimed_at='replacement' WHERE id=13");
    if ($content === 'throw') throw new RuntimeException('simulated interruption');
    if ($content === 'error') return ['ok'=>false, 'error'=>'temporary'];
    $id = ap_local_actor_id().'/notes/'.bin2hex(random_bytes(8));
    $scheduledStore($id, ['visibility'=>$visibility, 'content'=>$content],
        static function () use ($id,$visibility,$content,$media): int {
            $created = ap_db_now();
            ap_outbox_store(['id'=>$id,'create_id'=>$id.'/create','published'=>$created,'visibility'=>$visibility,
                'content'=>$content,'raw_create_json'=>json_encode(['actor'=>ap_local_actor_id()])]);
            $local = ap_masto_status_register($id,$id.'/create',$created,$content,null,'',false,$visibility);
            ap_media_attach_to_status($media,$local);
            if ($GLOBALS['crash']==='before') exit(73);
            return $local;
        });
    if ($GLOBALS['crash']==='after') exit(74);
    return ['ok'=>true, 'note_id'=>$id];
}
require_once $api.'/ap-scheduled-blog.php';
reference_load($api.'/ap-db.php', ['ap_blog_tags_decode']);
putenv('VAAK_RUST_SCHEDULED_BLOG=1');
if (str_starts_with($crash, 'blog-')) {
    $crash = substr($crash, 5);
    ap_blog_publish_due(1);
    throw new LogicException('Expected simulated blog worker exit');
}
if ($crash !== '') {
    ap_queue_worker_run(1);
    throw new LogicException('Expected simulated worker exit');
}
$sequence = $pg ? 'bigserial PRIMARY KEY' : 'integer PRIMARY KEY AUTOINCREMENT';
$db->exec("CREATE TABLE outbox_notes(id text PRIMARY KEY,create_id text,published text,content text,
        in_reply_to text,to_json text,cc_json text,raw_create_json text,kind text,visibility text);
    CREATE TABLE masto_statuses(local_id $sequence,note_id text UNIQUE,create_id text,published text,
        content_text text,in_reply_to_local_id integer,visibility text,spoiler_text text,sensitive integer);
    CREATE TABLE ap_publish_delivery_queue(note_id text PRIMARY KEY, owner_user_id integer, payload_json text,
        status text, priority integer, attempts integer, next_attempt_at text, created_at text, updated_at text);
    CREATE TABLE ap_queue_settings(id integer PRIMARY KEY, enabled integer);
    INSERT INTO ap_queue_settings VALUES (1,0);
    CREATE TABLE ap_users(id integer PRIMARY KEY,actor_key text,actor_id text,disabled_at text);
    INSERT INTO ap_users VALUES (1,'a_b','https://mkultra.monster/users/a_b',NULL),
        (2,'axb','https://mkultra.monster/users/axb',NULL),(3,'off','https://mkultra.monster/users/off','disabled');
    CREATE TABLE masto_media(local_id $sequence,owner_user_id integer,status_local_id integer,
        created_at text,s3_key text,public_url text,preview_url text,media_type text,mime text,file_size integer,
        width integer,height integer,blurhash text,description text);
    INSERT INTO masto_media(local_id,owner_user_id,status_local_id) VALUES (4,1,NULL),(5,2,NULL);
    CREATE TABLE ap_post_queue(id integer PRIMARY KEY, state text DEFAULT 'pending', position integer DEFAULT 1,
        created_at text DEFAULT '2000-01-01', updated_at text DEFAULT '2000-01-01', scheduled_at text DEFAULT '2000-01-01',
        claimed_at text, published_at text, published_note_id text, attempts integer DEFAULT 0, last_error text,
        content text, owner_user_id integer DEFAULT 1, owner_actor_id text DEFAULT 'https://mkultra.monster/users/a_b',
        visibility text DEFAULT 'private', media_ids_json text DEFAULT '[]');
    INSERT INTO ap_post_queue(id,content) VALUES (1,'first'),(2,'later'),(3,'cancel'),(4,'second'),
        (5,'mismatch'),(6,'disabled'),(7,'foreign'),(8,'missing'),(9,'direct'),(10,'error'),(11,'error'),
        (12,'stale'),(13,'lost'),(14,'live'),(15,'old'),(16,'old'),(17,'keep'),(18,'unscheduled');
    UPDATE ap_post_queue SET media_ids_json='[4]' WHERE id=1;
    UPDATE ap_post_queue SET owner_user_id=2,owner_actor_id='https://mkultra.monster/users/axb/',visibility='local' WHERE id=4;
    UPDATE ap_post_queue SET owner_user_id=2 WHERE id=5;
    UPDATE ap_post_queue SET owner_user_id=3,owner_actor_id='https://mkultra.monster/users/off' WHERE id=6;
    UPDATE ap_post_queue SET owner_actor_id='https://remote.test/users/a_b' WHERE id=7;
    UPDATE ap_post_queue SET owner_actor_id=NULL WHERE id=8;
    UPDATE ap_post_queue SET visibility='direct' WHERE id=9;
    UPDATE ap_post_queue SET attempts=4 WHERE id=11;
    UPDATE ap_post_queue SET state='publishing',claimed_at='2000-01-01' WHERE id=12;
    UPDATE ap_post_queue SET state='publishing',claimed_at='2099-01-01' WHERE id=14;
    UPDATE ap_post_queue SET state='published' WHERE id IN (15,17);
    UPDATE ap_post_queue SET state='cancelled' WHERE id=16;
    UPDATE ap_post_queue SET published_at='2099-01-01' WHERE id=17;
    UPDATE ap_post_queue SET scheduled_at=NULL WHERE id=18");
$stats = ap_queue_worker_run(20);
scheduled_check($stats['rust']===$pg && $stats['pruned']===2 && !$stats['claimed'] && !$stats['reclaimed'], 'disabled prune only');
scheduled_check(ap_queue_get(17)['state']==='published' && ap_queue_get(12)['state']==='publishing', 'recent history and disabled claims');
$db->exec("UPDATE ap_queue_settings SET enabled=1");
ap_action_queue_bind_owner(2);
$stats = ap_queue_worker_run(100);
scheduled_check($stats['claimed']===11 && $stats['reclaimed']===1 && $stats['published']===3
    && $stats['failed']===7 && $stats['lost']===1, 'worker results '.json_encode($stats));
scheduled_check(array_column($sent,0)===['first','second','error','error','stale','lost'], 'ordered effects, exclude unsafe rows');
scheduled_check($sent[0]===['first',1,'https://mkultra.monster/users/a_b','private',[4]],'first owner');
scheduled_check($sent[1]===['second',2,'https://mkultra.monster/users/axb','local',[]], 'second owner');
scheduled_check(ap_request_actor_get()['key']==='axb' && ap_db_default_owner_user_id()===2,'previous context restored');
foreach ([5,6,7,8,9] as $id) scheduled_check(ap_queue_get($id)['state']==='failed', 'unsafe owner or audience '.$id);
scheduled_check(ap_queue_get(2)['attempts']===0 && ap_queue_get(3)['attempts']===0,'reschedule and cancel beat claim');
scheduled_check(ap_queue_get(10)['state']==='pending' && strtotime(ap_queue_get(10)['scheduled_at'])>time()+100,'retry with delay');
scheduled_check(ap_queue_get(11)['state']==='failed' && ap_queue_get(11)['attempts']===5,'terminal fifth failure');
scheduled_check(ap_queue_get(13)['claimed_at']==='replacement' && ap_queue_get(13)['published_note_id']===null,'lost claim');
scheduled_check(ap_queue_get(14)['state']==='publishing' && ap_queue_get(18)['attempts']===0,'fresh lease and missing schedule');
scheduled_check(!ap_queue_cancel(14,1)['ok'] && !ap_queue_cancel(10,2)['ok'],'active and foreign cancellation denied');
try {
    ap_queue_publish_row(array_replace(ap_queue_get(1), ['content'=>'throw']));
    throw new LogicException('Expected interruption');
} catch (RuntimeException $e) {
    scheduled_check($e->getMessage()==='simulated interruption' && ap_db_default_owner_user_id()===2
        && ap_request_actor_get()['key']==='axb','exception restores owner');
}
scheduled_check((int) $db->query("SELECT count(*) FROM ap_post_queue q
    JOIN outbox_notes o ON o.id=q.published_note_id JOIN masto_statuses s ON s.note_id=o.id
    JOIN ap_publish_delivery_queue d ON d.note_id=o.id AND d.owner_user_id=q.owner_user_id
    WHERE q.state='published' AND s.visibility=q.visibility")->fetchColumn()===3,'all local writes commit together');
scheduled_check((int) $db->query("SELECT count(*) FROM outbox_notes")->fetchColumn()===3, 'lost worker wrote no extra note');
function stored_counts(): array {
    $counts=[];
    foreach (['outbox_notes','masto_statuses','ap_publish_delivery_queue'] as $table) {
        $counts[]=(int) ap_db()->query("SELECT count(*) FROM $table")->fetchColumn();
    }
    return $counts;
}
$db->exec("DELETE FROM ap_post_queue;
    INSERT INTO ap_post_queue(id,content,state,published_note_id,claimed_at) VALUES
    (40,'guard','publishing','existing','2000-01-01'),(41,'guard','pending','existing',NULL)");
scheduled_check(ap_queue_worker_run()['claimed']===0 && ap_queue_get(40)['state']==='publishing','never claim rows already linked to a note');
$db->exec("INSERT INTO ap_post_queue(id,content) VALUES (43,'missing-job')");
$db->exec($pg
    ? "CREATE FUNCTION skip_job() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RETURN NULL; END';
        CREATE TRIGGER skip_job BEFORE INSERT ON ap_publish_delivery_queue FOR EACH ROW EXECUTE FUNCTION skip_job()"
    : "CREATE TRIGGER skip_job BEFORE INSERT ON ap_publish_delivery_queue BEGIN SELECT RAISE(IGNORE); END");
try {
    ap_queue_worker_run(1);
    throw new LogicException('Expected missing delivery failure');
} catch (RuntimeException $e) {
    scheduled_check($e->getMessage()==='Scheduled delivery conflict' && stored_counts()===[3,3,3]
        && ap_queue_get(43)['state']==='publishing' && ap_queue_get(43)['published_note_id']===null,
        'missing delivery job rolls back publication');
}
$db->exec($pg ? 'DROP TRIGGER skip_job ON ap_publish_delivery_queue' : 'DROP TRIGGER skip_job');
$db->exec('DELETE FROM ap_post_queue WHERE id=43');
if ($pg) {
    $nonce=bin2hex(random_bytes(16));
    $db->exec("CREATE TABLE crash_fixture(nonce text); INSERT INTO crash_fixture VALUES ('$nonce');
        INSERT INTO masto_media(local_id,owner_user_id,status_local_id) VALUES (6,1,NULL);
        INSERT INTO ap_post_queue(id,content,media_ids_json) VALUES (42,'crash','[6]')");
    foreach (['before'=>73,'after'=>74] as $phase=>$code) {
        $child=proc_open([PHP_BINARY,__FILE__,$phase,$nonce], [STDIN,STDOUT,STDERR], $pipes);
        scheduled_check(proc_close($child)===$code, 'worker interrupted '.$phase.' commit');
        if ($phase==='before') {
            scheduled_check(stored_counts()===[3,3,3] && ap_queue_get(42)['state']==='publishing'
                && !$db->query("SELECT status_local_id FROM masto_media WHERE local_id=6")->fetchColumn(),
                'before commit all changes rolled back');
            $db->exec("UPDATE ap_post_queue SET claimed_at='2000-01-01' WHERE id=42");
        }
    }
    $saved=ap_queue_get(42);
    scheduled_check($saved['state']==='published' && (int) $saved['attempts']===2
        && stored_counts()===[4,4,4], 'after commit crash leaves one durable note and job');
    $job=$db->query("SELECT payload_json FROM ap_publish_delivery_queue WHERE note_id=".$db->quote($saved['published_note_id']))->fetchColumn();
    scheduled_check(json_decode($job,true)['local_id']===(int) $db->query("SELECT status_local_id FROM masto_media WHERE local_id=6")->fetchColumn(),
        'delivery references committed media status');
    scheduled_check(ap_queue_worker_run()['claimed']===0 && stored_counts()===[4,4,4], 'Rust restart never resends');
    putenv('VAAK_RUST_SCHEDULED_POSTS=0');
    scheduled_check(ap_queue_worker_run()['claimed']===0 && stored_counts()===[4,4,4], 'PHP restart never resends');
    putenv('VAAK_RUST_SCHEDULED_POSTS=1');
}
$db->exec("DELETE FROM ap_post_queue");
for ($i=1;$i<=24;$i++) $db->exec("INSERT INTO ap_post_queue(id,position) VALUES ($i,25-$i)");
$plan=ap_queue_due_plan($db,true,99);
scheduled_check($plan['ids']===range(24,5), 'plan ordering and cap');
if ($pg) {
    // Force a failure after Rust has pruned history, before it can commit.
    // A second PHP writer would prune the row again outside the transaction.
    $db->exec("INSERT INTO ap_post_queue(id,state) VALUES (25,'cancelled');
        UPDATE ap_post_queue SET state='publishing',claimed_at='2001-01-01' WHERE id=1;
        CREATE FUNCTION reject_reclaim() RETURNS trigger LANGUAGE plpgsql AS
            'BEGIN RAISE EXCEPTION ''expected scheduled recovery interruption''; END';
        CREATE TRIGGER reject_reclaim BEFORE UPDATE ON ap_post_queue FOR EACH ROW EXECUTE FUNCTION reject_reclaim()");
    try {
        ap_queue_due_plan($db,true,20);
        throw new LogicException('expected worker failure');
    } catch (RuntimeException $e) {
        scheduled_check(ap_queue_get(25)['state']==='cancelled' && ap_queue_get(1)['state']==='publishing',
            'post-handshake failure rolls back without PHP replay');
    }
    $db->exec('DROP TRIGGER reject_reclaim ON ap_post_queue');
    $retry=ap_queue_due_plan($db,true,99);
    scheduled_check($retry['pruned']===1 && $retry['reclaimed']===1 && $retry['ids']===$plan['ids'],
        'next pass recovers planning');
}
putenv('VAAK_RUST_SCHEDULED_POSTS=0');
$fallback=ap_queue_due_plan($db,true,99);
scheduled_check(!$fallback['rust'] && $fallback['ids']===$plan['ids'],'PHP pin parity');
putenv('VAAK_RUST_SCHEDULED_POSTS=1');
// Timer and real outbox writes, isolated from remote delivery.
$db->exec("CREATE TABLE vaak_blog_posts(id bigint PRIMARY KEY, owner_user_id bigint DEFAULT 1,
    actor_key text DEFAULT 'a_b', slug text, status text DEFAULT 'scheduled', note_id text,
    scheduled_at text DEFAULT '2000-01-01T00:00:00Z', updated_at text DEFAULT '2000-01-01T00:00:00Z',
    published_at text, cover_media_id bigint, cover_alt text, cover_teaser_media_id bigint, last_error text, teaser_visibility text DEFAULT 'private');
    INSERT INTO vaak_blog_posts(id,slug) VALUES (1,'article'),(2,'manual'),(3,'linked'),(4,'fresh'),
        (5,'recover'),(6,'disabled'),(7,'wrong'),(8,'silent'),(9,'future'),(10,'bad');
    INSERT INTO masto_media(local_id,owner_user_id,s3_key,public_url,media_type,mime,width,height,description)
        VALUES (20,1,'original','https://example.test/cover','image','image/png',640,480,'Original alt');
    UPDATE vaak_blog_posts SET cover_media_id=20,cover_alt='Teaser alt' WHERE id=1;
    UPDATE vaak_blog_posts SET status='publishing' WHERE id BETWEEN 2 AND 5;
    UPDATE vaak_blog_posts SET scheduled_at=NULL WHERE id=2;
    UPDATE vaak_blog_posts SET note_id='existing' WHERE id=3;
    UPDATE vaak_blog_posts SET updated_at='2025-12-31T23:50:00Z' WHERE id=4;
    UPDATE vaak_blog_posts SET owner_user_id=3,actor_key='off' WHERE id=6;
    UPDATE vaak_blog_posts SET actor_key='axb' WHERE id=7;
    UPDATE vaak_blog_posts SET teaser_visibility='none' WHERE id IN (5,8);
    UPDATE vaak_blog_posts SET scheduled_at='2099-01-01T00:00:00Z' WHERE id=9;
    UPDATE vaak_blog_posts SET teaser_visibility='unknown' WHERE id=10");
$now=strtotime('2026-01-01T00:00:00Z');
$blog=ap_scheduled_blog_plan($db,1,$now);
scheduled_check($blog['rust']===$pg && $blog['reclaimed']===1 && array_column($blog['due'],0)===[1], 'blog engine, cap and stale recovery');
scheduled_check((int)$db->query("SELECT count(*) FROM vaak_blog_posts WHERE status='publishing' AND id IN (2,3,4)")->fetchColumn()===3,
    'manual, linked and exact ten minute claims untouched');
$db->exec("UPDATE vaak_blog_posts SET updated_at='2099-01-01T00:00:00Z' WHERE id=4");
$planned=ap_scheduled_blog_plan($db,20,$now);
putenv('VAAK_RUST_SCHEDULED_BLOG=0');
scheduled_check(ap_scheduled_blog_plan($db,20,$now)['due']===$planned['due']
    && array_column($planned['due'],0)===[1,5,6,7,8,10], 'blog planner PHP parity');
putenv('VAAK_RUST_SCHEDULED_BLOG=1');
$before=stored_counts();
if ($pg) {
    foreach (['blog-prepare'=>72,'blog-before'=>73,'blog-after'=>74] as $phase=>$code) {
        $child=proc_open([PHP_BINARY,__FILE__,$phase,$nonce], [STDIN,STDOUT,STDERR], $pipes);
        scheduled_check(proc_close($child)===$code, 'blog interrupted '.$phase);
        if ($phase!=='blog-after') {
            scheduled_check((int)$db->query("SELECT count(*) FROM masto_media WHERE public_url IS NOT NULL")->fetchColumn()===1,
                'no temporary cover after '.$phase);
            scheduled_check(stored_counts()===$before && $db->query("SELECT status FROM vaak_blog_posts WHERE id=1")->fetchColumn()==='publishing',
                'interrupted blog rolled back');
            $db->exec("UPDATE vaak_blog_posts SET updated_at='2000-01-01T00:00:00Z' WHERE id=1");
            scheduled_check(ap_scheduled_blog_plan($db,1,$now)['reclaimed']===1, 'restart recovers article');
        }
    }
}
$stats=ap_blog_publish_due(20,$now);
scheduled_check($stats['failed']===3 && $stats['published']===($pg?2:3), 'disabled, mismatched and unknown audience blocked, silent articles published');
scheduled_check((int)$db->query("SELECT count(*) FROM vaak_blog_posts b JOIN outbox_notes o ON o.id=b.note_id
    JOIN ap_publish_delivery_queue q ON q.note_id=b.note_id WHERE b.id=1 AND b.status='published'
    AND o.kind='blog' AND o.visibility='private' AND q.owner_user_id=1")->fetchColumn()===1, 'blog linked to private teaser and delivery');
scheduled_check(ap_blog_publish_due(20,$now)['due']===0 && stored_counts()===array_map(fn($n)=>$n+1,$before),
    'restart does not duplicate teaser');
$copy=$db->query("SELECT m.*,s.local_id AS status_id,q.payload_json FROM vaak_blog_posts b
    JOIN masto_media m ON m.local_id=b.cover_teaser_media_id
    JOIN masto_statuses s ON s.note_id=b.note_id AND s.local_id=m.status_local_id
    JOIN ap_publish_delivery_queue q ON q.note_id=b.note_id WHERE b.id=1")->fetch();
scheduled_check($copy && $copy['s3_key']==='' && $copy['description']==='Teaser alt' && (int)$copy['width']===640
    && json_decode($copy['payload_json'],true)['media_local_ids']===[(int)$copy['local_id']], 'attached copy and job agree');
scheduled_check((int)$db->query("SELECT count(*) FROM masto_media WHERE local_id=20 AND s3_key='original'
    AND status_local_id IS NULL AND description='Original alt'")->fetchColumn()===1, 'original stays independent');
$db->exec("INSERT INTO vaak_blog_posts(id,slug,cover_media_id,cover_alt) VALUES (13,'rollback',20,'Teaser alt')");
$db->exec($pg
    ? "CREATE TRIGGER skip_job BEFORE INSERT ON ap_publish_delivery_queue FOR EACH ROW EXECUTE FUNCTION skip_job()"
    : "CREATE TRIGGER skip_job BEFORE INSERT ON ap_publish_delivery_queue BEGIN SELECT RAISE(IGNORE); END");
$counts=stored_counts();
scheduled_check(ap_blog_publish_due(1,$now)['failed']===1 && stored_counts()===$counts
    && (int)$db->query("SELECT count(*) FROM masto_media WHERE public_url IS NOT NULL")->fetchColumn()===2
    && (int)$db->query("SELECT count(*) FROM vaak_blog_posts WHERE id=13 AND status='draft' AND cover_teaser_media_id IS NULL")->fetchColumn()===1,
    'delivery failure after attachment rolls back copy and link');
$db->exec($pg ? 'DROP TRIGGER skip_job ON ap_publish_delivery_queue' : 'DROP TRIGGER skip_job');
$db->exec("INSERT INTO vaak_blog_posts(id,slug) VALUES (11,'lost-lease'),(12,'moved'); UPDATE vaak_blog_posts SET cover_media_id=20,cover_alt='Teaser alt' WHERE id=11");
$original=ap_request_actor_get();
$counts=stored_counts();
$race=ap_blog_publish_due(20,$now);
scheduled_check($race['lost']===1 && $race['due']===1 && stored_counts()===$counts
    && $db->query("SELECT status FROM vaak_blog_posts WHERE id=12")->fetchColumn()==='scheduled'
    && (int)$db->query("SELECT count(*) FROM masto_media WHERE public_url IS NOT NULL")->fetchColumn()===2
    && ap_request_actor_get()===$original, 'lease replacement and moved deadline prevent both writes, restore actor');
$db->exec("INSERT INTO masto_media(local_id,owner_user_id,s3_key,public_url,media_type,mime)
    VALUES (30,1,'changed','https://example.test/changed','image','image/png');
    INSERT INTO vaak_blog_posts(id,slug,cover_media_id,cover_alt) VALUES (14,'changed-cover',30,'Teaser alt')");
scheduled_check(ap_blog_publish_due(1,$now)['failed']===1 && stored_counts()===$counts
    && (int)$db->query("SELECT count(*) FROM masto_media WHERE public_url='https://example.test/changed'")->fetchColumn()===1,
    'ownership change during preparation rolls back the teaser');
putenv('VAAK_WORKER_BIN=/missing/worker');
scheduled_check(ap_queue_due_plan($db,true,0)['ids']===[24], 'missing worker minimum bound');
$missing=ap_scheduled_blog_plan($db,5,$now);
scheduled_check(!$missing['rust'] && !$missing['due'], 'missing blog worker uses safe planner');
$db->exec("INSERT INTO vaak_blog_posts(id,slug,cover_media_id,cover_alt) VALUES (15,'fallback',20,'Teaser alt')");
$fallback=ap_blog_publish_due(1,$now);
scheduled_check(!$fallback['rust'] && $fallback['published']===1
    && (int)$db->query("SELECT count(*) FROM vaak_blog_posts b JOIN masto_media m ON m.local_id=b.cover_teaser_media_id
        JOIN masto_statuses s ON s.local_id=m.status_local_id AND s.note_id=b.note_id
        WHERE b.id=15 AND m.owner_user_id=1 AND m.s3_key=''")->fetchColumn()===1, 'PHP fallback attaches its copy');
echo "Scheduled posts PASS ($checks checks)\n";
