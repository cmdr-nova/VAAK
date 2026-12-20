<?php
declare(strict_types=1);
/**
 * Cheaper Ice Cubes status cards (profile of a Home head build, 2026-12-20):
 * - favourited/bookmarked answered from the owner's whole list loaded once
 *   per request (same answer as the per-status queries; writes drop it;
 *   lists over VAAK_MASTO_FLAG_SET_MAX fall back to the queries);
 * - mention accounts are built light (no avatar/header lookups);
 * - account/actor pair writes wait until after the API answer;
 * - partial index for the per-card Ask lookup by object_id.
 * SQLite in memory; no Redis.
 */

require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-db.php', [
    'ap_masto_object_id_lookup_keys',
    'ap_masto_owner_flag_set',
    'ap_masto_owner_flag_set_forget',
    'ap_masto_owner_flag_set_has',
    'ap_masto_status_is_favourited',
    'ap_masto_status_is_bookmarked',
]);

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

$GLOBALS['pdo'] = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS['queries'] = 0;
final class CountingPdo
{
    public function prepare(string $sql): PDOStatement
    {
        $GLOBALS['queries']++;
        return $GLOBALS['pdo']->prepare($sql);
    }
}
function ap_db(): object { return new CountingPdo(); }
function ap_db_default_owner_user_id(): int { return 1; }
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE masto_favourites (owner_user_id INTEGER, status_id TEXT, object_id TEXT)');
$pdo->exec('CREATE TABLE masto_bookmarks (owner_user_id INTEGER, status_id TEXT, object_id TEXT)');
$pdo->exec("INSERT INTO masto_favourites VALUES (1, '111', 'https://a.example/notes/1'), (1, '222', 'https://a.example/notes/2/'), (2, '333', 'https://a.example/notes/3')");
$pdo->exec("INSERT INTO masto_bookmarks VALUES (1, '444', 'https://a.example/notes/4')");

// Reference answers with the per-status queries (set off).
putenv('VAAK_MASTO_FLAG_SET_MAX=0');
$cases = [
    ['111', ''], ['', 'https://a.example/notes/1'], ['999', 'https://a.example/notes/1/'],
    ['999', 'https://a.example/notes/2'], ['333', 'https://a.example/notes/3'], ['999', 'https://a.example/notes/9'],
];
$want = [];
foreach ($cases as [$sid, $oid]) {
    unset($GLOBALS['ap_masto_flag_memo']);
    ap_masto_owner_flag_set_forget();
    $want[] = [ap_masto_status_is_favourited($sid, 1, $oid !== '' ? $oid : null), ap_masto_status_is_bookmarked($sid, 1, $oid !== '' ? $oid : null)];
}
check($want[0][0] && $want[1][0] && $want[2][0] && $want[3][0] && !$want[4][0] && !$want[5][0], 'reference answers');
putenv('VAAK_MASTO_FLAG_SET_MAX');

// Same answers from the loaded lists, two queries for the whole page.
unset($GLOBALS['ap_masto_flag_memo']);
ap_masto_owner_flag_set_forget();
$GLOBALS['queries'] = 0;
foreach ($cases as $i => [$sid, $oid]) {
    $got = [ap_masto_status_is_favourited($sid, 1, $oid !== '' ? $oid : null), ap_masto_status_is_bookmarked($sid, 1, $oid !== '' ? $oid : null)];
    check($got === $want[$i], "case {$i} matches the per-status queries");
}
check($GLOBALS['queries'] === 2, 'one query per list for the whole page: ' . $GLOBALS['queries']);
check(ap_masto_status_is_bookmarked('444', 1, null) && !ap_masto_status_is_favourited('444', 1, null), 'bookmark list separate from favourites');
check(!ap_masto_status_is_favourited('333', 1, null), 'another owner\'s favourite never counts');

// A write in this request makes the next read reload.
$pdo->exec("INSERT INTO masto_favourites VALUES (1, '555', 'https://a.example/notes/5')");
ap_masto_owner_flag_set_forget();
check(ap_masto_status_is_favourited('555', 1, null), 'reload after a write');

// Too long a list: per-status queries again.
putenv('VAAK_MASTO_FLAG_SET_MAX=2');
ap_masto_owner_flag_set_forget();
unset($GLOBALS['ap_masto_flag_memo']);
check(ap_masto_owner_flag_set('masto_favourites', 1) === null, 'list over the cap is not loaded');
check(ap_masto_status_is_favourited('111', 1, null), 'over the cap still answers');
putenv('VAAK_MASTO_FLAG_SET_MAX');

$db = (string) file_get_contents(dirname(__DIR__) . '/ap-db.php');
foreach (['ap_masto_favourite_add', 'ap_masto_favourite_remove', 'ap_masto_bookmark_add', 'ap_masto_bookmark_remove'] as $fn) {
    $body = substr($db, strpos($db, 'function ' . $fn . '('));
    $body = substr($body, 0, strpos($body, "\nfunction "));
    check(str_contains($body, 'ap_masto_owner_flag_set_forget();'), "{$fn} drops the loaded lists");
}

$ent = (string) file_get_contents(dirname(__DIR__) . '/ap-masto-entities.php');
$mention = substr($ent, strpos($ent, 'function ap_masto_mention_from_actor('));
$mention = substr($mention, 0, strpos($mention, "\nfunction "));
check(str_contains($mention, 'ap_masto_remote_account($actorId, false, true)'), 'mentions build light accounts');
$acct = substr($ent, strpos($ent, 'function ap_masto_remote_account('));
$acct = substr($acct, 0, strpos($acct, "\nfunction "));
check(substr_count($acct, '!$light && ') === 2 && str_contains($acct, "\$memoKey .= ':light';"), 'light skips avatar/header and has its own memo');
$rem = substr($ent, strpos($ent, 'function ap_masto_account_actor_remember('));
$rem = substr($rem, 0, strpos($rem, "\nfunction "));
check(str_contains($rem, "empty(\$GLOBALS['ap_masto_req']['done'])") && str_contains($rem, 'register_shutdown_function'), 'pair writes wait for the answer');
$mig = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/remote/migrate.php');
check(str_contains($mig, "idx_mentions_ask_object ON mentions (object_id) WHERE deleted_at IS NULL AND ask_question <> ''"), 'ask lookup index spec');

echo "masto_hydrate_cost_smoke_ok checks={$checks}\n";
