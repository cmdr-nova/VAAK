<?php
declare(strict_types=1);

// Use real menu and recommendation code with two owners in one request.
// A stale shell identity must not decide whose follow graph is read.
require_once __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-db.php', ['ap_db_owner_actor_id_for_user_id']);
reference_load(dirname(__DIR__) . '/ap-admin.php', [
    'block_quick_actions', 'admin_home_owner_actor', 'admin_home_foaf_actor_weights',
    'admin_report_href', 'h',
]);

final class MenuDatabase extends PDO
{
    public int $ownerReads = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'SELECT actor_id FROM ap_users')) $this->ownerReads++;
        return parent::prepare($query, $options);
    }
}

function ap_db(): MenuDatabase { return $GLOBALS['db']; }
function ap_auth_csrf_token(): string { return 'fixture'; }
function vaak_actor_id(): string { return $GLOBALS['vaak_actor_id']; }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['cache'][$key] ?? null; }
function ap_redis_json_set(string $key, array $weights, int $ttl): void { $GLOBALS['cache'][$key] = $weights; }
function menu_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

$db = new MenuDatabase('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE ap_users(id INTEGER PRIMARY KEY, actor_id TEXT);
    CREATE TABLE following(owner_actor_id TEXT, actor_id TEXT);
    CREATE TABLE events(type TEXT, action_taken TEXT, created_at TEXT, actor_id TEXT, target_actor TEXT)");
$owners = [1 => 'https://local.test/users/a_b', 2 => 'https://local.test/users/axb'];
$GLOBALS['vaak_actor_id'] = $owners[1];
foreach ($owners as $id => $actor) {
    $follow = "https://remote.test/friend$id";
    $db->prepare('INSERT INTO ap_users VALUES (?,?)')->execute([$id, $actor . '/']);
    $db->prepare('INSERT INTO following VALUES (?,?)')->execute([$actor, $follow]);
    foreach ([$actor, $follow, "https://remote.test/discovery$id"] as $target) {
        $db->prepare("INSERT INTO events VALUES ('Announce','log',?,?,?)")->execute([gmdate('c'), $follow, $target]);
    }
}
$GLOBALS['vaak_guest_profile'] = true;
menu_check(block_quick_actions($owners[2], 'local.test', 'home', 2) === '' && !$db->ownerReads, 'guest needs no owner read');
unset($GLOBALS['vaak_guest_profile']);
foreach ([2, 1, 2] as $id) {
    menu_check(block_quick_actions($owners[$id], 'local.test', 'home', $id) === '', 'own account must have no personal menu');
    for ($i = 0; $i < 20; $i++) {
        $menu = block_quick_actions("https://remote.test/$i", 'remote.test', 'home', $id);
        menu_check(str_contains($menu, 'user_block_add') && str_contains($menu, 'mute_remote'), 'remote controls retained');
    }
}
echo "Owner reads for 60 remote menus and self checks: {$db->ownerReads}\n";
menu_check($db->ownerReads === 2, 'one owner read per account');
$GLOBALS['cache']['vaak:recommend:v1:foaf:2'] = ['https://remote.test/discovery1' => 1.0];
foreach ([2, 1, 2] as $id) {
    menu_check(admin_home_foaf_actor_weights($id) === ["https://remote.test/discovery$id" => 1.0], 'isolate cold and cached suggestions');
}
menu_check($db->ownerReads === 2, 'recommendations reuse the owner read');
menu_check(admin_home_foaf_actor_weights(99) === [], 'missing owner never borrows the shell identity');
$db->exec("INSERT INTO ap_users VALUES(99,'https://local.test/users/restored')");
menu_check(block_quick_actions('https://local.test/users/restored', 'local.test', 'home', 99) === '', 'an empty lookup can recover');
menu_check($db->ownerReads === 4, 'the failed lookup was retried');
unset($GLOBALS['cache']);
menu_check(admin_home_foaf_actor_weights(2) === ['https://remote.test/discovery2' => 1.0], 'cold read ignores the stale shell actor');
echo "menu-owner-reads passed\n";
