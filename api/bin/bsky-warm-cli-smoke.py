"""Run the real cron entry and timeline fallback against offline dependencies."""
from pathlib import Path
import shutil
import subprocess
import tempfile

api = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as root:
    tmp = Path(root)
    for name in ('ap-bsky-tl-warm.php', 'ap-bsky-warm-plan.php', 'ap-rust-worker-bridge.php'):
        shutil.copy(api / name, tmp)
    (tmp / 'sql').mkdir()
    shutil.copy(api / 'sql/bsky-warm-owners.sql', tmp / 'sql')
    (tmp / 'ap-worker-lock.php').write_text("""<?php
function ap_worker_lock_take(...$args) { return ['lock'=>tmpfile(),'busy'=>'']; }
function ap_worker_lock_alarm(...$args) {}
""")
    (tmp / 'ap-db.php').write_text("""<?php
function ap_db() {
    static $db;
    if (!$db) {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE ap_users(id INTEGER,disabled_at TEXT);
            INSERT INTO ap_users VALUES (1,NULL),(2,'disabled');
            CREATE TABLE bsky_sessions(owner_user_id INTEGER,did TEXT);
            INSERT INTO bsky_sessions VALUES (1,'did:plc:first'),(2,'did:plc:disabled')");
    }
    return $db;
}
""")
    lib = (api / 'ap-bsky.php').read_text()
    start = lib.index('function ap_bsky_get_timeline(')
    end = lib.index('\n}', start) + 2
    (tmp / 'ap-bsky.php').write_text("""<?php
const AP_BSKY_DEFAULT_PDS = 'fixture';
function ap_bsky_tab_enabled() { return true; }
function ap_bsky_posts_migrate() {}
function ap_bsky_access_token(...$args) { return ['ok'=>true,'access'=>'fixture']; }
function ap_bsky_session_row($id) { return []; }
function ap_bsky_feed_hosts($pds) { return ['fixture']; }
function change_link() { ap_db()->exec("UPDATE bsky_sessions SET did='did:plc:second'"); }
function ap_bsky_xrpc(...$args) {
    echo "@home ";
    if (getenv('CASE_NAME')==='relink') change_link();
    $empty = in_array(getenv('CASE_NAME'), ['empty','author']);
    return ['ok'=>true,'json'=>['feed'=>$empty ? [] : [['post'=>1]]]];
}
function ap_bsky_get_author_feed(...$args) {
    echo "@author ";
    return ['ok'=>true,'feed'=>getenv('CASE_NAME')==='author' ? [['post'=>2]] : []];
}
function ap_bsky_feed_sample_tick($uid,$dry) {
    echo "@sample ";
    if (getenv('CASE_NAME')==='sample') change_link();
    return [];
}
function ap_bsky_index_feed_item($item,$uid) {
    echo "@index ";
    if (getenv('CASE_NAME')==='index') change_link();
}
function ap_bsky_tl_cache_key($uid,...$args) { return $uid; }
function ap_bsky_tl_cache_put($key,$feed,$cursor,$source) { echo "@cache-$key-$source "; }
function ap_bsky_schedule_hide_refresh($uid) { echo "@hide "; }
""" + lib[start:end])

    def check(case, args, expected):
        import os
        result = subprocess.run(['php', str(tmp / 'ap-bsky-tl-warm.php'), '--sleep-ms=0', *args],
                                check=True, text=True, capture_output=True,
                                env=dict(os.environ, CASE_NAME=case))
        actual = [word[1:] for word in result.stdout.split() if word.startswith('@')]
        if actual != expected.split() or 'errors=0' not in result.stdout:
            raise AssertionError((case, result.stdout, result.stderr))

    check('default', [], 'home sample index cache-1-home hide')
    check('empty', [], 'home author sample cache-1-home hide')
    check('author', [], 'home author sample index cache-1-author hide')
    check('disabled', ['--user=2'], '')
    check('dry', ['--dry-run'], 'home sample')
    check('no-sample', ['--no-feed-sample'], 'home index cache-1-home hide')
    check('relink', [], 'home')
    check('sample', [], 'home sample')
    check('index', [], 'home sample index')
    print('Bluesky warmer CLI PASS (9 offline scenarios)')
