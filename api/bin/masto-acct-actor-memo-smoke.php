<?php
declare(strict_types=1);
/**
 * Ice Cubes Home spent 15-38 s in the merge step (2026-12-23): card building
 * defers the account_id -> actor_id write to shutdown, so the merge's lookup
 * for a fresh account missed the table and scanned every remote actor, once
 * per post. The lookup now sees pairs remembered earlier in the request,
 * answers each id once per request, and caches scan misses. No database.
 */
$checks = 0;
function memo_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    $GLOBALS['checks']++;
}

$GLOBALS['scans'] = 0;
$GLOBALS['table_reads'] = 0;
$GLOBALS['redis'] = [];
$GLOBALS['table'] = [];
$GLOBALS['remembered_now'] = [];

final class MemoStmt
{
    public function __construct(private string $sql) {}
    private array $args = [];
    public function execute(array $args): bool { $this->args = $args; return true; }
    public function fetch()
    {
        $GLOBALS['table_reads']++;
        $aid = $GLOBALS['table'][$this->args[0] ?? ''] ?? null;
        return $aid === null ? false : ['actor_id' => $aid];
    }
}
final class MemoScan
{
    public function fetchAll(): array
    {
        $GLOBALS['scans']++;
        return [['actor_id' => 'https://a.example/users/alice'], ['actor_id' => 'https://b.example/users/bob']];
    }
}
final class MemoDb
{
    public function prepare(string $sql): MemoStmt { return new MemoStmt($sql); }
    public function query(string $sql): MemoScan { return new MemoScan(); }
}
function ap_db(): MemoDb { return new MemoDb(); }
function ap_masto_actor_id_aliases(string $a): array { return [$a]; }
function ap_following_list(): array { return []; }
function ap_followers_list(): array { return []; }
function ap_dm_conversations(int $n): array { return []; }
function ap_masto_remote_account_acct_key(string $a): ?string { return $a; }
function ap_redis_json_get(string $k): ?array { return $GLOBALS['redis'][$k] ?? null; }
function ap_redis_json_set(string $k, array $v, int $ttl): bool { $GLOBALS['redis'][$k] = $v; return true; }
function ap_masto_account_actor_remember_now(string $a, string $b): void { $GLOBALS['remembered_now'][] = [$a, $b]; }

$src = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
foreach (['ap_masto_remote_account_id', 'ap_masto_account_actor_remember', 'ap_masto_actor_id_from_account_id', 'ap_masto_acct_actor_miss_secs'] as $name) {
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(.*?^}/ms', $src, $m)) {
        throw new RuntimeException('missing ' . $name);
    }
    eval($m[0]);
}

// Inside a Mastodon API request.
$GLOBALS['ap_masto_req'] = ['t0' => hrtime(true)];
$fresh = ap_masto_remote_account_id('https://c.example/users/carol');
ap_masto_account_actor_remember($fresh, 'https://c.example/users/carol');
memo_check($GLOBALS['remembered_now'] === [], 'the write still waits for shutdown');
for ($i = 0; $i < 20; $i++) {
    memo_check(ap_masto_actor_id_from_account_id($fresh) === 'https://c.example/users/carol', 'fresh account resolves before its write lands');
}
memo_check($GLOBALS['scans'] === 0, 'fresh account never scans remote actors');

$alice = ap_masto_remote_account_id('https://a.example/users/alice');
memo_check(ap_masto_actor_id_from_account_id($alice) === 'https://a.example/users/alice', 'scan still finds a known actor');
$scansBefore = $GLOBALS['scans'];
memo_check(ap_masto_actor_id_from_account_id($alice) === 'https://a.example/users/alice', 'scan hit is remembered');
memo_check($GLOBALS['scans'] === $scansBefore, 'second lookup does not scan again');

$GLOBALS['table']['999'] = 'https://d.example/users/dave';
$reads = $GLOBALS['table_reads'];
memo_check(ap_masto_actor_id_from_account_id('999') === 'https://d.example/users/dave', 'stored pair resolves');
ap_masto_actor_id_from_account_id('999');
memo_check($GLOBALS['table_reads'] === $reads + 1, 'stored pair is read once per request');

$scansBefore = $GLOBALS['scans'];
memo_check(ap_masto_actor_id_from_account_id('123') === null, 'unknown id stays unresolved');
memo_check($GLOBALS['scans'] === $scansBefore + 1, 'unknown id scans once');
memo_check((($GLOBALS['redis']['vaak:masto:acct-actor-miss:v1:123'] ?? [])['miss'] ?? 0) === 1, 'miss is cached in Redis');

// A later request (fresh memo) skips the scan on the cached miss,
// but a pair stored since then still wins.
unset($GLOBALS['ap_masto_req']);
ap_masto_actor_id_from_account_id('reset-memo');
$GLOBALS['ap_masto_req'] = ['t0' => hrtime(true)];
$scansBefore = $GLOBALS['scans'];
memo_check(ap_masto_actor_id_from_account_id('123') === null, 'cached miss stays unresolved');
memo_check($GLOBALS['scans'] === $scansBefore, 'cached miss does not scan');
$GLOBALS['table']['123'] = 'https://e.example/users/erin';
unset($GLOBALS['ap_masto_req']);
memo_check(ap_masto_actor_id_from_account_id('123') === 'https://e.example/users/erin', 'stored pair beats the cached miss');

// Outside a request (CLI workers) nothing is memoized.
$reads = $GLOBALS['table_reads'];
ap_masto_actor_id_from_account_id('999');
ap_masto_actor_id_from_account_id('999');
memo_check($GLOBALS['table_reads'] === $reads + 2, 'CLI lookups read fresh each time');

// The Home merge asks for the author's actor only when Deprioritize is on.
preg_match('/^function ap_masto_timeline_home_merged\(.*?^}/ms', $src, $fn);
memo_check(str_contains($fn[0] ?? '', '$actorUrl = $deprioSet ? $statusActorUrl($status) : \'\';'), 'merge skips actor lookups without Deprioritize');

echo "masto-acct-actor-memo: {$checks} checks ok\n";
