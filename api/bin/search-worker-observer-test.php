<?php
declare(strict_types=1);
// Claude: identical HTML alone can mean PHP silently rendered both sides.
// Observe the real bridge return inside the two otherwise unchanged callers.
// reference_load keeps declarations already loaded by this test.
function observed_search_batch(...$args): ?array
{
    $result = ap_search_native_render_batch(...$args);
    if (!empty($GLOBALS['worker_late_block'])) {
        caller_assert($result!==null && !str_contains($result['accounts'],'page2')
            && str_contains($result['accounts'],'@page1@remote.test'),'Rust failed late block recovery');
        return $result;
    }
    if (!empty($GLOBALS['worker_expect_fallback'])) {
        caller_assert($result===null && !empty($GLOBALS['vaak_search_native_attempted']),'Expected renderer refusal');
        $GLOBALS['worker_fallback_calls']++;
        return null;
    }
    if (!empty($GLOBALS['worker_collecting'])) {
        if (ap_search_native_enabled() && !$result) throw new RuntimeException('Mixed render fell back');
        return $result;
    }
    if ($args[0] !== [] && ap_search_native_enabled()) {
        $case = $GLOBALS['name'];
        $visible = in_array($case, ['current_account_following', 'current_account_other_owner'], true);
        $expected = $visible || in_array($case,['current_account_blocked','current_account_muted'],true);
        if (empty($GLOBALS['vaak_search_native_attempted']) || ($result !== null) !== $expected) {
            throw new RuntimeException("Unexpected Search bridge outcome for $case");
        }
        if ($expected && !$visible && $result['accounts']!=='') throw new RuntimeException('Hidden row leaked');
        if ($visible && !str_contains($result['accounts'], 'alice@remote.test')) {
            throw new RuntimeException('Rust returned no account row');
        }
        $GLOBALS['search_worker_counts'][$GLOBALS['width']][$case][] = $expected;
    }
    return $result;
}

$admin = file_get_contents(dirname(__DIR__).'/ap-admin.php');
foreach (['admin_search_render_sections','admin_search_page_fragment'] as $fn) {
    if (!preg_match('/^function '.$fn.'\(.*?^}/ms', $admin, $match)) throw new RuntimeException($fn);
    $code = str_replace('ap_search_native_render_batch(', 'observed_search_batch(', $match[0], $count);
    if ($count !== 1) throw new RuntimeException("Bridge call changed in $fn");
    eval($code);
}
// Use the real admin_search_run dispatch. Stop at PHP-only bootstrap so a
// collector refusal cannot turn into an apparently successful native test.
if (!preg_match('/^function admin_search_run\(.*?^}/ms', $admin, $match)) throw new RuntimeException('collector missing');
$code = str_replace('function admin_search_run(', 'function worker_search_run(', $match[0]);
$boundary = strpos($code,'require_once');
if ($boundary===false) throw new RuntimeException('Search collector fallback boundary moved');
eval(substr($code,0,$boundary).'throw new RuntimeException("Native collector fell back to PHP");}');
// Exercise the full PHP collector after a timeout. Preload the dependencies
// below so the declarations can run without a second application bootstrap.
foreach (['admin_search_run','admin_search_account_section'] as $fn) {
    if (!preg_match('/^function '.$fn.'\(.*?^}/ms', $admin, $match)) throw new RuntimeException($fn);
    $code=preg_replace('/^ +require_once .*;$/m','',$match[0]);
    eval(str_replace('function admin_search_run(', 'function offline_search_run(', $code));
}
unset($admin, $fn, $match, $code, $count, $boundary);

// Exercise nonempty tags and a cached public post with separate source proofs.
// The caller supplies selection. Rust must independently re-admit and paint it.
function verify_worker_sections(array $cases): void
{
    $api = dirname(__DIR__);
    reference_load($api.'/ap-db.php',['ap_db_masto_owner_user_id','ap_fix_utf8']);
    reference_load($api.'/ap-masto-entities.php',[
        'ap_masto_normalize_tag_name','ap_masto_tag_entity','ap_masto_tag_is_following',
        'ap_masto_search_hashtags','ap_masto_search_exact_tag_query','ap_masto_search_exact_tag_first',
        'ap_masto_search_tag_in_painted_trends','ap_masto_search_bsky_tag_in_trend_window',
    ]);
    $case = $cases['mixed_type_all'];
    $post = $case['rows']['statuses'][0];
    $GLOBALS['acceptance_window'] = ['statuses'=>[$post]];
    caller_restore($case['context']);
    ap_db()->exec("INSERT INTO outbox_notes(id,content,visibility,published,to_json,cc_json)
        VALUES('https://mkultra.monster/users/fixture/notes/998','#rust #rustlang','public','2026-10-01','[]','[]');
        INSERT INTO masto_followed_tags(owner_user_id,name) VALUES(1,'rust')");
    $tags = ap_masto_search_hashtags('rust',20);
    if (array_column($tags,'name')!==['rust','rustlang'] || !$tags[0]['following'] || $tags[1]['following']) {
        throw new RuntimeException('Missing current PHP hashtag contributors or follow state');
    }
    $components = ['query'=>'rust','section'=>'hashtags','limit'=>20,'offset'=>0,'account_sources'=>[]];
    $render = ap_search_native_render_batch([], $tags, [], null, $components);
    ob_start();
    foreach ($tags as $tag) admin_search_render_hashtag($tag);
    $expected = ob_get_clean();
    if (!$expected || ($render['hashtags'] ?? null) !== $expected) throw new RuntimeException('Native tag render failed');
    ap_db()->exec("DELETE FROM outbox_notes WHERE id='https://mkultra.monster/users/fixture/notes/998'");
    if (ap_search_native_render_batch([], $tags, [], null, $components)!==null) throw new RuntimeException('Withdrawn tag rendered');
    echo "Rust tags matched both PHP rows and refused withdrawn contributors\n";

    // Cache the same viewer flags as a Mastodon status, before source binding.
    reference_load($api.'/ap-masto-entities.php',[
        'ap_masto_apply_interaction_flags','ap_masto_search_sanitize_statuses','ap_masto_search_fill_account',
    ]);
    $post = ap_masto_search_sanitize_statuses([ap_masto_apply_interaction_flags($post)])[0];
    $dir = sys_get_temp_dir().'/vaak-search-cache';
    if (!is_dir($dir)) mkdir($dir,0700);
    $query = 'fixture';
    $file = $dir.'/s_'.hash('sha256',"mf3|1|$query|1|121|80").'.json';
    $bytes = json_encode(['have_statuses'=>true,'statuses'=>[$post]],JSON_THROW_ON_ERROR);
    $stream = fopen($file,'xb');
    if (!$stream || fwrite($stream,$bytes)!==strlen($bytes)) throw new RuntimeException('Fixture cache write failed');
    fclose($stream);
    $collector = ['normalized_query'=>$query,'resolve'=>true,'cache_location'=>'temporary',
        'cache_sha256'=>hash('sha256',$bytes),'offset'=>0,'limit'=>20,'selected_ordinals'=>[0]];
    $native = caller_capture_once(static function() use ($post,$collector) {
        $result = ap_search_native_render_batch([],[],[$post],$collector);
        if (empty($result['statuses'])) throw new RuntimeException('No native Search status');
        echo $result['statuses'];
    });
    $php = caller_capture_once(static function() use ($post) {
        admin_render_masto_status_card($post, [], 'search', false, true);
    });
    $pair = ['case'=>'public_post','width'=>$GLOBALS['width'],'php'=>$php,'native'=>$native,'equal'=>$php===$native];
    file_put_contents(sys_get_temp_dir().'/search-posts.jsonl',json_encode($pair,JSON_THROW_ON_ERROR)."\n",FILE_APPEND);
    // The cache remains unchanged while the database withdraws access.
    $update = ap_db()->prepare("UPDATE events SET visibility=? WHERE type='Create' AND object_id=?");
    $update->execute(['private',$post['uri']]);
    if ($update->rowCount()!==1 || ap_search_native_render_batch([],[],[$post],$collector)!==null) {
        throw new RuntimeException('Stale public post accepted after private transition');
    }
    $update->execute(['public',$post['uri']]);
    unlink($file);
    if (ap_search_native_render_batch([],[],[$post],$collector)!==null) throw new RuntimeException('Missing cache accepted');
    echo "Rust public status rendered, then refused private visibility and missing cache\n";
    verify_mixed_search();
}

// Simulate another process holding the index maintenance lock. The real
// PostgreSQL index writer below has already committed the test event.
function ap_redis_lock(string $key, int $ttl): bool { return false; }

function verify_mixed_search(): void
{
    $db=ap_db();
    $width=$GLOBALS['width'];
    putenv('VAAK_SEARCH_NATIVE_COLLECT_URL='.getenv('SEARCH_COLLECT_URL_'.$width));
    require_once dirname(__DIR__).'/ap-search-fts.php';
    $db->exec("ALTER TABLE events ADD created_at TEXT; ALTER TABLE ap_blocks ADD created_at TEXT;
        ALTER TABLE remote_actors ADD display_name TEXT;
        ALTER TABLE remote_actors ADD updated_at TEXT;
        ALTER TABLE masto_account_actors ADD updated_at TEXT;
        CREATE UNIQUE INDEX mapping_fixture ON masto_account_actors(account_id);
        ALTER TABLE bsky_posts ADD raw_json TEXT;
        UPDATE remote_actors SET display_name='Alice',updated_at='2026-10-01' WHERE username='alice';
        INSERT INTO remote_media_cache VALUES('https://remote.test/users/alice','header','https://mkultra.monster/img/avatar/default.webp');
        DELETE FROM masto_account_actors;
        DELETE FROM events;
        INSERT INTO events(id,actor_id,object_id,type,action_taken,summary,visibility,created_at)
        VALUES(998,'https://remote.test/users/alice','https://remote.test/users/alice/statuses/998','Create','log','Mixed Search #alice','public','2026-10-01T00:00:00+00:00')");
    ap_search_fts_migrate($db);
    // The production availability probe explicitly checks public.ap_search_docs.
    // This view points to the current disposable schema and drops with it.
    $db->exec('CREATE VIEW public.ap_search_docs AS SELECT * FROM ap_search_docs');
    ap_search_fts_index_event_row($db->query('SELECT * FROM events WHERE id=998')->fetch());
    ap_search_fts_meta_set('backfill_phase','done');
    caller_assert((int)$db->query('SELECT count(*) FROM ap_search_docs')->fetchColumn()===1,'FTS index write');

    reference_load(dirname(__DIR__).'/ap-nostr.php',['ap_nostr_search_visible']);
    putenv('VAAK_NOSTR=0');
    $paint=static function() {
        admin_search_render_page('alice','',false,ap_following_id_set(vaak_actor_id(),1,true));
    };
    foreach (['mixed','mixed_networks'] as $name) {
        $withBluesky=$name==='mixed_networks';
        if ($withBluesky) add_bluesky_search_row();
        $GLOBALS['worker_collecting']=true;
        $native=caller_capture_once($paint);
        $GLOBALS['worker_collecting']=false;
        $bundle=$GLOBALS['collected_window'];
        $uris=array_column($bundle['statuses'],'uri');
        $bsky='at://did:plc:fixture/app.bsky.feed.post/abc123';
        caller_assert(array_column($bundle['accounts'],'uri')===['https://remote.test/users/alice']
            && array_column($bundle['hashtags'],'name')===['alice']
            && in_array('https://remote.test/users/alice/statuses/998',$uris,true)
            && count($uris)===($withBluesky?2:1)
            && in_array($bsky,$uris,true)===$withBluesky
            && $bundle['_native_collector']['selected_ordinals']===array_keys($uris),'Wrong mixed sources');
        if ($withBluesky) {
            $row=$bundle['statuses'][array_search($bsky,$uris,true)];
            caller_assert($row['source']==='bluesky' && $row['author_did']==='did:plc:fixture'
                && str_contains($native['html'],'Alice from Bluesky'),'Lost Bluesky origin');
        }
        // Hold selection fixed and compare the whole page to the PHP renderer.
        $GLOBALS['search_caller_window']=$bundle;
        putenv('VAAK_SEARCH_NATIVE_RENDER=0');
        $php=caller_capture_once($paint);
        putenv('VAAK_SEARCH_NATIVE_RENDER=1');
        foreach (['alice@remote.test','search-tag','Mixed Search'] as $marker) {
            caller_assert(str_contains($native['html'],$marker),"Missing mixed HTML $marker");
        }
        $pair=['case'=>$name,'width'=>$width,'php'=>$php,'native'=>$native,'equal'=>$php===$native];
        file_put_contents(sys_get_temp_dir().'/search-posts.jsonl',json_encode($pair,JSON_THROW_ON_ERROR)."\n",FILE_APPEND);
    }

    $db->exec("INSERT INTO ap_user_blocks(owner_user_id,scope,value) VALUES(1,'actor','https://remote.test/users/alice')");
    $mixedBlocked=ap_search_native_render_batch($bundle['accounts'],$bundle['hashtags'],$bundle['statuses'],
        $bundle['_native_collector'],$bundle['_native_components']);
    caller_assert($mixedBlocked===null,'Mixed Search must revalidate all sections after a block');
    $db->exec("DELETE FROM ap_user_blocks WHERE owner_user_id=1 AND scope='actor' AND value='https://remote.test/users/alice'");

    // Neutral collector flags must never suppress a real change after selection.
    $db->prepare('INSERT INTO masto_bookmarks(owner_user_id,status_id,object_id) VALUES(1,?,?)')->execute([$bsky,$bsky]);
    $stale=ap_search_native_render_batch($bundle['accounts'],$bundle['hashtags'],$bundle['statuses'],
        $bundle['_native_collector'],$bundle['_native_components']);
    caller_assert($stale===null,'Stale Bluesky bookmark accepted');
    verify_account_pages();
    verify_host_discovery($width);
    verify_host_pages($width);
    verify_exact_discovery($width);
    verify_name_window($width);
    echo "Mixed Search and account pages rendered $width\n";
}

function verify_account_pages(): void
{
    $db=ap_db();
    $db->exec("INSERT INTO remote_actors(actor_id,username,host,display_name,updated_at)
        SELECT 'https://remote.test/users/page'||n,'page'||n,'remote.test','Page '||n,lpad(n::text,2,'0')
        FROM generate_series(1,12) n;
        INSERT INTO remote_media_cache(actor_id,kind,public_url)
        SELECT actor_id,kind,'https://mkultra.monster/img/avatar/default.webp'
        FROM remote_actors CROSS JOIN (VALUES('avatar'),('header')) k(kind) WHERE username LIKE 'page%'");
    $GLOBALS['worker_collecting']=true;
    foreach ([0,10] as $offset) {
        $page=admin_search_page_fragment('page','accounts',false,$offset,10);
        $users=array_column($GLOBALS['collected_window']['accounts'],'username');
        $expected=array_map(static fn($n)=>'page'.$n,$offset===0?range(12,3):[2,1]);
        caller_assert($users===$expected && $page['has_more']===($offset===0)
            && str_contains($page['html'],'data-offset="'.($offset+count($users)).'"')
            && substr_count($page['html'],'class="search-account"')===count($users),'Account paging mismatch');
        foreach ($users as $user) caller_assert(str_contains($page['html'],'@'.$user.'@remote.test'),'Missing account');
    }
    $GLOBALS['worker_collecting']=false;
    $GLOBALS['search_caller_window']=$GLOBALS['collected_window'];
    $db->exec("INSERT INTO ap_user_blocks(owner_user_id,scope,value) VALUES(1,'actor','https://remote.test/users/page2');
        INSERT INTO fixture_blocks(owner_user_id,scope,value) VALUES(1,'actor','https://remote.test/users/page2')");
    $GLOBALS['worker_late_block']=true;
    $page=admin_search_page_fragment('page','accounts',false,10,10);
    unset($GLOBALS['worker_late_block']);
    caller_assert(!str_contains($page['html'],'page2') && str_contains($page['html'],'@page1@remote.test')
        && str_contains($page['html'],'data-offset="12"'),'Late account block or cursor mismatch');
    verify_search_fallbacks($page);
}

function add_bluesky_search_row(): void
{
    $db=ap_db();
    $db->exec("ALTER TABLE bsky_posts ADD author_did TEXT;
        ALTER TABLE masto_favourites ADD id BIGINT;
        ALTER TABLE masto_favourites ADD like_activity_id TEXT;
        CREATE TABLE bsky_favourite_cache(owner_user_id BIGINT,favourite_uri TEXT,post_json TEXT);
        CREATE TABLE bsky_bookmark_cache(owner_user_id BIGINT,bookmark_uri TEXT);
        CREATE TABLE ap_action_queue(owner_user_id BIGINT,platform TEXT,action_kind TEXT,target_key TEXT,status TEXT,confirmed_state BIGINT,receipt_json TEXT,id BIGSERIAL,updated_at TEXT);
        ALTER TABLE bsky_posts ADD author_handle TEXT;
        ALTER TABLE bsky_posts ADD author_display TEXT;
        ALTER TABLE bsky_posts ADD author_avatar TEXT;
        ALTER TABLE actor_profile ADD COLUMN IF NOT EXISTS downranking_enabled INTEGER DEFAULT 1;
        CREATE TABLE ap_home_suppression(owner_user_id INTEGER,actor_id TEXT,suppressed_until TEXT);
        CREATE TABLE ap_home_downrank_terms(id INTEGER,phrase TEXT,category TEXT,enabled INTEGER)");
    $author=['did'=>'did:plc:fixture','handle'=>'alice.bsky.test','displayName'=>'BSky Alice','avatar'=>'https://bsky.test/avatar.png'];
    $uri='at://did:plc:fixture/app.bsky.feed.post/abc123';
    $post=['uri'=>$uri,'cid'=>'bafyreifixture0123456789','author'=>$author,
        'record'=>['text'=>'Alice from Bluesky','createdAt'=>gmdate('c',time()-36*3600)]];
    $db->prepare('INSERT INTO bsky_posts(bsky_uri,raw_json,text,published_at,indexed_at,author_did,author_handle,author_display,author_avatar)
        VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uri,json_encode($post,JSON_THROW_ON_ERROR),$post['record']['text'],
        $post['record']['createdAt'],$post['record']['createdAt'],...array_values($author)]);
    // The ordinary PHP event writer excludes bsky_post. Seed a ranked row
    // also visible to the recent-post scan to catch duplicate source slots.
    $db->prepare("INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body) VALUES('bsky_post',999,?,?,?)")
        ->execute([$uri,$post['record']['createdAt'],$post['record']['text']]);
}

function verify_search_fallbacks(array $recovered): void
{
    $GLOBALS['worker_expect_fallback']=true;
    $GLOBALS['worker_fallback_calls']=0;
    $render=getenv('VAAK_SEARCH_NATIVE_URL');
    $collect=getenv('VAAK_SEARCH_NATIVE_COLLECT_URL');
    $offline=getenv('SEARCH_OFFLINE_BASE');
    try {
        putenv('VAAK_SEARCH_NATIVE_URL='.$offline.'/render');
        putenv('VAAK_SEARCH_NATIVE_COLLECT_URL='.$offline.'/collect');
        caller_assert(ap_search_native_collect('page','accounts',false,10,10)===null,'Offline collector returned results');
        load_search_discovery();
        // Start selection with a fresh request's policy after the late block.
        caller_assert(ap_search_refresh_current_policy(1),'Offline policy refresh failed');
        $fresh=offline_search_run('page','accounts',false,10,10);
        caller_assert(array_column($fresh['accounts'],'username')===['page1'],'Offline PHP selection mismatch '.json_encode(array_column($fresh['accounts'],'username')));
        $fallback=admin_search_page_fragment('page','accounts',false,10,10);
        caller_assert($fallback===$recovered,'Offline PHP page differed from Rust recovery');

        // Claude: two independent web Search deadlines. Keep real wall-clock
        // probes out of Mastodon request paths and ordinary fast smoke tests.
        $width=$GLOBALS['width'];
        putenv('VAAK_SEARCH_NATIVE_COLLECT_URL='.getenv('SEARCH_SLOW_COLLECT_'.$width));
        $start=hrtime(true);
        $slow=offline_search_run('page','accounts',false,10,10);
        $collection=(hrtime(true)-$start)/1e9;
        caller_assert($slow===$fresh && $collection>=9.75 && $collection<12.5,
            "Unexpected collector timeout or PHP selection ($collection seconds)");
        putenv('VAAK_SEARCH_NATIVE_URL='.getenv('SEARCH_SLOW_RENDER_'.$width));
        $start=hrtime(true);
        $slowPage=admin_search_page_fragment('page','accounts',false,10,10);
        $rendering=(hrtime(true)-$start)/1e9;
        caller_assert($slowPage===$recovered && $rendering>=2.75 && $rendering<5.5,
            "Unexpected render timeout or PHP output ($rendering seconds)");
        printf("%s PHP fallback after %.3fs collect and %.3fs render\n",$width,$collection,$rendering);
    } finally {
        putenv('VAAK_SEARCH_NATIVE_URL='.$render);
        putenv('VAAK_SEARCH_NATIVE_COLLECT_URL='.$collect);
    }

    // Replay a selected DTO after eviction. The mapping alone cannot grant access.
    $window=&$GLOBALS['search_caller_window'];
    $account=$window['accounts'][1];
    $provider=$window['_native_components']['account_sources'][1];
    $window['accounts']=[$account];
    $window['_native_components']['account_sources']=[$provider];
    $db=ap_db();
    $db->prepare('DELETE FROM remote_actors WHERE actor_id=?')->execute([$provider]);
    $db->prepare("INSERT INTO following(owner_user_id,owner_actor_id,actor_id,host,followed_at) VALUES(1,?,?,'remote.test','now')")
        ->execute([vaak_actor_id(),$provider]);
    // Claude: /users/name can switch from handle-derived to URI-derived ID
    // after eviction. Even a live discovery row cannot rescue the old ID.
    foreach (['evicted','missing','current','withdrawn'] as $state) {
        if ($state==='missing') {
            $account['id']=ap_masto_remote_account_id($provider);
            $window['accounts']=[$account];
            $db->prepare('INSERT INTO masto_account_actors(account_id,actor_id) VALUES(?,?)')
                ->execute([$account['id'],$provider]);
        }
        $hash=hash('sha256',json_encode($account,JSON_THROW_ON_ERROR));
        if ($state==='current' || $state==='evicted') {
            $GLOBALS['vaak_search_account_witnesses'][$hash]=['provider'=>$provider,
                'source'=>['actor_id'=>$provider,'table'=>'following','owner_actor_id'=>vaak_actor_id()]];
        } elseif ($state==='withdrawn') {
            $db->prepare('DELETE FROM following WHERE actor_id=?')->execute([$provider]);
        }
        unset($GLOBALS['ap_relset_memo']);
        ap_follow_lists_cache_gen(true);
        $html=admin_search_page_fragment('page','accounts',false,10,10)['html'];
        caller_assert(str_contains($html,'data-offset="11"')
            && str_contains($html,'@page1@remote.test')===($state==='current'),"Cold account mismatch $state");
        if ($state==='evicted') unset($GLOBALS['vaak_search_account_witnesses'][$hash]);
    }
    caller_assert($GLOBALS['worker_fallback_calls']===6,'Missing PHP fallback');
    unset($GLOBALS['worker_expect_fallback'],$GLOBALS['vaak_search_account_witnesses'][$hash]);
}

// Capture the async warming boundary without launching a remote fetch or a job.
function ap_remote_actor_warm_async(string $actorId, bool $force=false): void
{
    $GLOBALS['search_warm_requests'][]=$actorId;
}

function load_search_discovery(): void
{
    $api=dirname(__DIR__);
    reference_load($api.'/ap-admin.php',['vaak_is_local_url','admin_search_our_hosts','admin_search_host_is_ours','admin_search_account_results']);
    reference_load($api.'/ap-db.php',['ap_fix_utf8','ap_db_now','ap_remote_actor_flat_put','ap_remote_actor_get','ap_remote_actors_prefetch',
        'ap_remote_actors_flat_prefetch','ap_remote_actor_label','ap_remote_actor_ensure',
        'ap_remote_actor_normalize_username','ap_remote_actor_username_is_placeholder',
        'ap_remote_actor_id_is_unfederated_local','ap_remote_actor_icon_miss_until','ap_remote_actor_icon_miss_path']);
    reference_load($api.'/ap-masto-entities.php',['ap_masto_search_accounts','ap_masto_search_query_parts',
        'ap_masto_search_like_escape_sql','ap_masto_search_budget_left','ap_masto_search_budget_allows',
        'ap_masto_remote_account','ap_masto_account_actor_remember','ap_masto_account_actor_remember_now',
        'ap_masto_local_api_acct']);
}

function verify_host_discovery(string $width): void
{
    // Unique host per width keeps request-local identity memoization independent.
    $host=strtolower($width).'.discovery.test';
    $actor='https://'.$host.'/users/cold_reader';
    $db=ap_db();
    $db->prepare("INSERT INTO following(owner_user_id,owner_actor_id,actor_id,host,followed_at) VALUES(1,?,?,?,'now')")
        ->execute([vaak_actor_id(),$actor,$host]);
    $db->exec("CREATE TABLE IF NOT EXISTS followers(owner_actor_id TEXT,actor_id TEXT,host TEXT);
        ALTER TABLE followers ADD COLUMN IF NOT EXISTS host TEXT, ADD COLUMN IF NOT EXISTS owner_actor_id TEXT;
        ALTER TABLE events ADD COLUMN IF NOT EXISTS host TEXT;
        CREATE TABLE ap_media_warm_queue(job_type TEXT,target_key TEXT,media_kind TEXT,status TEXT,
            attempts INTEGER,max_attempts INTEGER,next_attempt_at TEXT,created_at TEXT,updated_at TEXT,
            claimed_at TEXT,last_error TEXT,UNIQUE(job_type,target_key,media_kind))");
    $GLOBALS['search_warm_requests']=[];
    $bundle=worker_search_run($host,'accounts',false,10,0);
    caller_assert(array_column($bundle['accounts'],'uri')===[$actor]
        && $bundle['_native_components']['account_sources']===[$actor]
        && $GLOBALS['search_warm_requests']===[],'Expected native host discovery without PHP hydration');
    $hash=hash('sha256',json_encode($bundle['accounts'][0],JSON_THROW_ON_ERROR));
    $witness=$GLOBALS['vaak_search_account_witnesses'][$hash] ?? [];
    caller_assert(($witness['provider'] ?? null)===$actor && ($witness['source'] ?? null)==
        ['table'=>'following','owner_actor_id'=>vaak_actor_id(),'actor_id'=>$actor,'host'=>$host],'Missing discovery witness');
    $GLOBALS['search_caller_window']=$bundle;
    $GLOBALS['worker_expect_fallback']=true;
    $GLOBALS['worker_fallback_calls']=0;
    foreach ([true,false] as $current) {
        if (!$current) $db->prepare('DELETE FROM following WHERE actor_id=?')->execute([$actor]);
        $page=admin_search_page_fragment($host,'accounts',false,0,10);
        caller_assert(str_contains($page['html'],'@cold_reader@'.$host)===$current
            && str_contains($page['html'],'data-offset="1"'),'Host discovery revalidation mismatch');
    }
    caller_assert($GLOBALS['worker_fallback_calls']===2,'Expected two cold renderer refusals');
    unset($GLOBALS['worker_expect_fallback']);
}

// Only DNS and the remote HTTP responses are fixtures here. Use the real
// resolver, JRD parser, actor persistence, account mapper and Rust renderer.
function ap_host_resolves_public(string $host): bool
{
    return $host===($GLOBALS['fixture_webfinger_host'] ?? null);
}
function ap_http_curl_get_ex(string $url,array $headers,int $timeout): array
{
    $host=$GLOBALS['fixture_webfinger_host'];
    $acct='acct:exact_reader@'.$host;
    caller_assert($url==='https://'.$host.'/.well-known/webfinger?resource='.rawurlencode($acct),'Unexpected WebFinger target');
    $GLOBALS['fixture_fetches'][]='webfinger';
    return ['status'=>200,'body'=>json_encode(['subject'=>$acct,'links'=>[
        ['rel'=>'self','type'=>'text/html','href'=>'https://'.$host.'/wrong'],
        ['rel'=>'self','type'=>'application/activity+json','href'=>'https://'.$host.'/users/exact_reader']
    ]],JSON_THROW_ON_ERROR)];
}
function ap_fetch_as2_object(string $url): array
{
    caller_assert($url==='https://'.$GLOBALS['fixture_webfinger_host'].'/users/exact_reader','Unexpected actor target');
    $GLOBALS['fixture_fetches'][]='actor';
    return ['id'=>$url,'type'=>'Person','preferredUsername'=>'exact_reader','name'=>'Exact Reader'];
}

function verify_exact_discovery(string $width): void
{
    $api=dirname(__DIR__);
    reference_load($api.'/ap-admin.php',['admin_search_local_account','admin_search_host_is_our_typo']);
    reference_load($api.'/ap-inbox.php',['ap_resolve_actor_ref','ap_http_user_agent','ap_webfinger_should_skip',
        'ap_webfinger_miss_secs','ap_webfinger_note_success']);
    reference_load($api.'/ap-db.php',['ap_remote_actor_id_by_acct','ap_remote_actor_needs_refresh',
        'ap_remote_actor_host_fetch_allowed','ap_remote_actor_store_doc','ap_remote_actor_as2_media_url',
        'ap_remote_actor_did_twin_media','ap_remote_actor_doc_dids','ap_remote_actor_icon_miss_set',
        'ap_remote_actor_upsert','ap_remote_actor_notifications_refresh',
        'ap_db_execute_retry','ap_db_is_locked_exception']);
    $db=ap_db();
    $db->exec("CREATE UNIQUE INDEX discovery_actor ON remote_actors(actor_id);
        ALTER TABLE remote_actors ADD COLUMN IF NOT EXISTS icon_source_url TEXT,
            ADD COLUMN IF NOT EXISTS image_source_url TEXT, ADD COLUMN IF NOT EXISTS summary TEXT,
            ADD COLUMN IF NOT EXISTS profile_json TEXT");
    $host=$GLOBALS['fixture_webfinger_host']=strtolower($width).'.finger.test';
    $actor='https://'.$host.'/users/exact_reader';
    $GLOBALS['fixture_fetches']=[];
    caller_assert(ap_remote_actor_id_by_acct('exact_reader',$host)===null,'Expected cold handle');
    $plain=worker_search_run('@exact_reader@'.$host,'accounts',false,10,0);
    caller_assert($plain['accounts']===[] && $GLOBALS['fixture_fetches']===[],'Lookup fetched without resolve');
    $GLOBALS['worker_collecting']=true;
    foreach (['cold','cached'] as $state) {
        $page=admin_search_page_fragment('@exact_reader@'.$host,'accounts',true,0,10);
        caller_assert($GLOBALS['fixture_fetches']===['webfinger','actor']
            && ap_remote_actor_id_by_acct('exact_reader',$host)===$actor
            && $GLOBALS['collected_window']['_native_components']['account_sources']===[$actor]
            && str_contains($page['html'],'@exact_reader@'.$host)
            && substr_count($page['html'],'class="search-account"')===1,"Exact discovery failed $state");
    }
    $GLOBALS['worker_collecting']=false;
}

// Compare independent PHP and Rust collection (including the one-row lookahead).
// A single host spans cache, both relationship directions and public events.
function verify_host_pages(string $width): void
{
    $db=ap_db();
    $host=strtolower($width).'.browse.test';
    $base='https://'.$host.'/users/';
    $owner=vaak_actor_id();
    $other='https://mkultra.monster/users/other';
    $cache=$db->prepare('INSERT INTO remote_actors(actor_id,username,host,display_name,updated_at) VALUES(?,?,?,?,?)');
    foreach (['blocked','muted','first','second'] as $i=>$name) {
        $cache->execute([$base.$name,$name,$host,$name,(string)(9-$i)]);
    }
    // Same numeric account under another provider URI.
    $cache->execute(['https://'.$host.'/ap/users/99','first',$host,'First alias','1']);
    // The PHP reference helper reads fixture_mutes. Rust reads ap_mutes.
    $db->prepare("INSERT INTO fixture_blocks(owner_user_id,scope,value) VALUES(1,'actor',?)")->execute([$base.'blocked']);
    $db->prepare('INSERT INTO fixture_mutes(owner_user_id,actor_id) VALUES(1,?)')->execute([$base.'muted']);
    search_caller_sync_policy();
    caller_assert(ap_search_refresh_current_policy(1),'Cannot refresh host policy');
    $following=$db->prepare("INSERT INTO following(owner_user_id,owner_actor_id,actor_id,host,followed_at) VALUES(?,?,?,?,'now')");
    foreach (['first','third'] as $name) $following->execute([1,$owner,$base.$name,$host]);
    $following->execute([2,$other,$base.'unrelated',$host]);
    $following->execute([1,$owner,'https://another.test/users/wrong_host',$host]);
    $followers=$db->prepare('INSERT INTO followers(owner_actor_id,actor_id,host) VALUES(?,?,?)');
    foreach (['third','fourth'] as $name) $followers->execute([$owner,$base.$name,$host]);
    $followers->execute([$other,$base.'other_follower',$host]);
    $event=$db->prepare("INSERT INTO events(id,actor_id,host,visibility,action_taken,type) VALUES(?,?,?,?,?,'Create')");
    foreach (['fifth','fifth','fourth','private','deleted'] as $i=>$name) {
        $event->execute([3000+$i,$base.$name,$host,$name==='private'?'private':'public',$name==='deleted'?'deleted':'log']);
    }
    $expected=['first','second','third','fourth','fifth'];
    foreach ([strtoupper($host),'@'.$host,'https://www.'.$host.'/'] as $index=>$query) {
        $offset=$index*2;
        $native=worker_search_run($query,'accounts',false,2,$offset);
        $accounts=$native['accounts'];
        $sources=$native['_native_components']['account_sources'];
        $names=array_column($accounts,'username');
        caller_assert($names===array_slice($expected,$offset,2) && $native['has_more']['accounts']===($offset<4),
            "Host window $offset mismatch ".json_encode($names));
        caller_assert(ap_search_current_accounts($accounts,1,$sources)===$accounts,"Host proof failed at $offset");
        if ($offset===0) {
            $queued=$db->prepare("SELECT target_key FROM ap_media_warm_queue WHERE target_key LIKE ? ORDER BY target_key");
            $queued->execute(['https://'.$host.'/%']);
            caller_assert($queued->fetchAll(PDO::FETCH_COLUMN)===[$base.'first',$base.'second'],'Hidden, duplicate or off-page media warm');
            $paint=ap_search_native_render_batch($accounts,[],[],null,$native['_native_components']);
            caller_assert($paint!==null && substr_count($paint['accounts'],'class="search-account"')===2,'Cached host paint failed');
        }
        if ($offset===2) {
            $db->prepare('DELETE FROM followers WHERE actor_id=?')->execute([$base.'fourth']);
            caller_assert(ap_search_current_accounts($accounts,1,$sources)===[$accounts[0]],
                'A different event replaced the withdrawn follower proof');
            $followers->execute([$owner,$base.'fourth',$host]);
        }
        if ($offset===4) {
            $db->exec("UPDATE events SET visibility='private' WHERE id=3001");
            caller_assert(ap_search_current_accounts($accounts,1,$sources)===[],'Private event still granted discovery');
            $db->exec("UPDATE events SET visibility='public' WHERE id=3001");
        }
        $php=admin_search_account_section($query,false,2,$offset);
        caller_assert($php['sources']===$sources && $php['more']===$native['has_more']['accounts']
            && array_column($php['accounts'],'id')===array_column($accounts,'id'),
            "PHP host parity failed at $offset ".json_encode($php['sources']));
    }
    // With resolution enabled the host may be a linked Bluesky handle.
    // A negative handoff check guards the network-capable PHP branch.
    $resolved=ap_search_native_post('collect',['protocol_version'=>1,'owner_id'=>1,'query'=>$host,
        'query_lower'=>$host,'section'=>'accounts','resolve'=>true,'limit'=>10,'offset'=>0,'cache_ttl'=>45],10000);
    caller_assert(($resolved['accounts_php'] ?? false)===true,'Host resolve handoff diverged');
    echo "Host pages, deduplication and visibility passed $width\n";
}

// Ordinary People queries share the host browser's effect boundary. Start
// on page two so earlier results cannot have pre-populated the warm queue.
function verify_name_window(string $width): void
{
    $db = ap_db();
    $host = strtolower($width).'.names.test';
    $base = 'https://'.$host.'/users/';
    $insert = $db->prepare('INSERT INTO remote_actors(actor_id,username,host,display_name,updated_at) VALUES(?,?,?,?,?)');
    foreach (['blocked','muted','prior','prior2','selected','selected2','lookahead','later'] as $i => $name) {
        $insert->execute([$base.$name,$name,$host,'WindowNeedle '.$name,(string)(9-$i)]);
    }
    $db->prepare("INSERT INTO fixture_blocks(owner_user_id,scope,value) VALUES(1,'actor',?)")->execute([$base.'blocked']);
    $db->prepare('INSERT INTO fixture_mutes(owner_user_id,actor_id) VALUES(1,?)')->execute([$base.'muted']);
    search_caller_sync_policy();
    caller_assert(ap_search_refresh_current_policy(1),'Cannot refresh name policy');
    $native = worker_search_run('WindowNeedle','accounts',false,2,2);
    $expected = [$base.'selected',$base.'selected2'];
    caller_assert($native['_native_components']['account_sources'] === $expected && $native['has_more']['accounts'],
        'Incorrect name search page');
    $queued = $db->prepare('SELECT target_key FROM ap_media_warm_queue WHERE target_key LIKE ? ORDER BY target_key');
    $queued->execute(['https://'.$host.'/%']);
    caller_assert($queued->fetchAll(PDO::FETCH_COLUMN) === $expected,'Unexpected name search warm queue');
    $php = admin_search_account_section('WindowNeedle',false,2,2);
    caller_assert($php['sources'] === $expected && $php['more']
        && array_column($php['accounts'],'id') === array_column($native['accounts'],'id'),'Name search parity');
}
