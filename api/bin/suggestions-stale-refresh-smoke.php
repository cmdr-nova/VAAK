<?php
declare(strict_types=1);
/**
 * Suggestions: a fresh Redis list is served as is; a stale one (inside the
 * stale window) is served at once and rebuilt after the response, once per
 * request; an expired one or a new invalidation generation rebuilds inline.
 * No Redis or database: both are stubbed.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', ['ap_masto_suggestions_cached_page', 'ap_masto_suggestions_v2', 'ap_masto_suggestions_v2_store', 'ap_masto_suggestions_fresh_secs', 'ap_masto_suggestions_stale_secs']);
function ap_masto_suggestions_can_defer(): bool { return true; }
function ap_db_masto_owner_user_id(): int { return 1; }
$GLOBALS['gen'] = '1';
function ap_redis_generation(string $k): string { return str_ends_with($k, ':1') ? $GLOBALS['gen'] : '0'; }
function ap_redis_generation_token(string $g): string { return $g; }
$GLOBALS['redis'] = [];
function ap_redis_json_get(string $k): ?array { return $GLOBALS['redis'][$k] ?? null; }
function ap_redis_json_set(string $k, array $v, int $ttl): bool { $GLOBALS['redis'][$k] = $v; $GLOBALS['ttl'] = $ttl; return true; }
function ap_redis_lock(string $k, int $t): bool { $GLOBALS['locks'][] = $k; return true; }
function ap_redis_unlock(string $k): void {}
$tmp = sys_get_temp_dir() . '/sugg-smoke-' . getmypid();
@mkdir($tmp);
function ap_masto_suggestions_cache_path(int $o, int $l): string { return $GLOBALS['tmpdir'] . "/s-$o-$l.json"; }
$GLOBALS['tmpdir'] = $tmp;
$GLOBALS['builds'] = 0;
function ap_masto_suggestions_v2_uncached(int $limit, string $gen = ''): array {
    if (!empty($GLOBALS['failBuild'])) throw new RuntimeException('fixture failure');
    $GLOBALS['builtGen'][] = $gen;
    $GLOBALS['builds']++; return [['account' => ['id' => 'build' . $GLOBALS['builds']]]]; }
putenv('VAAK_SUGGESTIONS_FRESH_SECS=600');
putenv('VAAK_SUGGESTIONS_STALE_SECS=3600');
$key = 'vaak:recommend:v1:suggestions:1:0:1:12';
$fail = [];
$id = static fn (array $items): string => (string) ($items[0]['account']['id'] ?? '');

require_once dirname(__DIR__) . '/ap-nostr.php';
function ap_db(): PDO { return $GLOBALS['policyDb']; }
$policyDb = new PDO('sqlite::memory:');
$policyDb->exec("CREATE TABLE nostr_mutes(owner_user_id int,pubkey text,on_nostr int,hidden_vaak int);
    CREATE TABLE nostr_blocks(pubkey text);
    CREATE TABLE masto_lists(id int,owner_user_id int,list_kind text,bsky_moderation_action text);
    CREATE TABLE masto_list_accounts(list_id int,actor_id text)");
$pk = str_repeat('a',64);
$GLOBALS['redis'][$key] = ['created_at'=>time(),'items'=>[
    ['account'=>['uri'=>'https://mostr.pub/users/'.$pk]],['account'=>['id'=>'other']]]];
if (count(ap_masto_suggestions_v2(12)) !== 2) $fail[] = 'empty policy';
$policyDb->exec("INSERT INTO nostr_blocks VALUES('$pk')");
if ($id(ap_masto_suggestions_v2(12)) !== 'other') $fail[] = 'cached Nostr block';
$policyDb->exec("DROP TABLE nostr_blocks");
if ($id(ap_masto_suggestions_v2(12)) !== 'other') $fail[] = 'cached Nostr outage';
unset($GLOBALS['redis'][$key]);

// 1. Nothing cached: inline build.
if ($id(ap_masto_suggestions_v2(12)) !== 'build1' || $GLOBALS['builds'] !== 1) $fail[] = 'cold build';
if (($GLOBALS['ttl'] ?? 0) !== 4200) $fail[] = 'ttl ' . ($GLOBALS['ttl'] ?? 0);
// 2. Fresh: served, no build.
if ($id(ap_masto_suggestions_v2(12)) !== 'build1' || $GLOBALS['builds'] !== 1) $fail[] = 'fresh hit';
// 3. Stale (20 min old, file also old): stale served now, rebuild deferred.
$GLOBALS['redis'][$key]['created_at'] = time() - 1200;
file_put_contents(ap_masto_suggestions_cache_path(1, 12), json_encode(['created_at' => time() - 1200, 'items' => []]));
if ($id(ap_masto_suggestions_v2(12)) !== 'build1' || $GLOBALS['builds'] !== 1) $fail[] = 'stale not served';
ap_masto_suggestions_v2(12); // same request: only one deferred rebuild
// 4. New invalidation generation: stale copy unreachable, inline build. A
// fresh file written under the old generation (it still lists who was just
// followed) must not be served either.
file_put_contents(ap_masto_suggestions_cache_path(1, 12), json_encode(['created_at' => time(), 'gen' => '0:1', 'items' => [['account' => ['id' => 'old-file']]]]));
$GLOBALS['gen'] = '2';
if ($id(ap_masto_suggestions_v2(12)) !== 'build2' || $GLOBALS['builds'] !== 2) $fail[] = 'generation bump must rebuild inline';
$GLOBALS['gen'] = '1';
// 5. Past fresh + stale (generation 2 list, 5000 s old): inline build.
$GLOBALS['gen'] = '2';
$GLOBALS['redis']['vaak:recommend:v1:suggestions:1:0:2:12']['created_at'] = time() - 5000;
@unlink(ap_masto_suggestions_cache_path(1, 12));
if ($id(ap_masto_suggestions_v2(12)) !== 'build3' || $GLOBALS['builds'] !== 3) $fail[] = 'expired must rebuild inline';

// A failed refresh must not resurrect a card from a previous generation.
file_put_contents(ap_masto_suggestions_cache_path(1, 13), json_encode(['created_at'=>time(), 'gen'=>'0:1', 'items'=>[['account'=>['id'=>'dismissed']]]]));
$GLOBALS['failBuild'] = true;
try {
    ap_masto_suggestions_v2(13);
    $fail[] = 'old file served across generation on failure';
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'fixture failure') throw $e;
}
$GLOBALS['failBuild'] = false;
register_shutdown_function(static function () use (&$fail, $tmp): void {
    if ($GLOBALS['builtGen'] !== ['0:1','0:2','0:2','0:1']) $fail[] = 'generation lost on rebuild';
    // The one deferred rebuild (generation 1, step 3) runs after the response.
    if ($GLOBALS['builds'] !== 4) $fail[] = 'deferred rebuild count ' . $GLOBALS['builds'];
    if (count($GLOBALS['locks'] ?? []) !== 1) $fail[] = 'locks ' . count($GLOBALS['locks'] ?? []);
    if (($GLOBALS['redis']['vaak:recommend:v1:suggestions:1:0:1:12']['items'][0]['account']['id'] ?? '') !== 'build4') $fail[] = 'deferred rebuild not stored';
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
    if ($fail !== []) {
        fwrite(STDERR, implode("\n", $fail) . "\n");
        exit(1);
    }
    echo "suggestions-stale-refresh-smoke: ok\n";
});
