<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Exercise the real projection helpers on a connection-private table only.
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', [
    'ap_notification_projection_write', 'ap_notification_projection_payload',
    'ap_notification_projection_read', 'ap_notification_projection_item',
]);

final class ProjectionStatement extends PDOStatement
{
    public static array $writes = [];
    protected function __construct() {}
    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->queryString, 'INSERT INTO ap_notification_projection')) {
            self::$writes[] = count($params);
        }
        return parent::execute($params);
    }
}

$dsn = getenv('PROJECTION_WRITE_TEST_DSN') ?: 'sqlite::memory:';
if ($dsn !== 'sqlite::memory:' && !str_starts_with($dsn, 'pgsql:')) throw new RuntimeException('Fixture DSN required');
$db = new PDO($dsn, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_STATEMENT_CLASS => [ProjectionStatement::class],
    PDO::ATTR_EMULATE_PREPARES => false,
]);
function ap_db(): PDO { return $GLOBALS['db']; }
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') $db->exec('SET search_path TO pg_temp, pg_catalog');
$db->exec("CREATE TEMP TABLE ap_notification_projection (
    owner_user_id bigint NOT NULL, notification_id text NOT NULL, notification_type text NOT NULL,
    actor_id text NOT NULL, status_id text NOT NULL, payload_json text NOT NULL,
    created_at text NOT NULL, updated_at text NOT NULL,
    CHECK(notification_id <> 'reject'), PRIMARY KEY(owner_user_id, notification_id))");

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
$rows = static fn ($owner) => $db->query("SELECT notification_id, notification_type, actor_id, status_id,
    payload_json, created_at, updated_at FROM ap_notification_projection WHERE owner_user_id = $owner ORDER BY notification_id")
    ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
ap_notification_projection_write(0, [['id'=>'1']]);
ap_notification_projection_write(1, [null, [], ['id'=>' '], ['id'=>'invalid','content'=>"\xff"]]);
$check(ProjectionStatement::$writes === [], 'no writes for invalid owners or empty payloads');

$page = [];
for ($i=1; $i<=81; $i++) {
    $page[] = ['id'=>(string)$i, 'type'=>'mention', 'account'=>['id'=>'actor'],
        'created_at'=>gmdate('c',1700000000+$i), 'status'=>['id'=>"post-$i", 'content'=>"user's :wave: 🐈"]];
}
ap_notification_projection_write(7, $page);
$check(ProjectionStatement::$writes === [640], 'one execute for first 80 notifications');
$first = $rows(7);
$check(count($first) === 80 && !isset($first[81]), 'bounded input');
$check(count(array_unique(array_column($first,'updated_at'))) === 1, 'one page timestamp');
$read = ap_notification_projection_read(7,80,['mention'],[]);
$check($read === array_reverse(array_slice($page,0,80)), 'original ordering, payload and version stripping');

// Rust consumes the exact stored JSON, including the private version marker.
if (($argv[1] ?? '') === '--export-page') {
    $raw = $db->query('SELECT payload_json FROM ap_notification_projection WHERE owner_user_id=7
        ORDER BY created_at DESC, notification_id DESC')->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode(['stored'=>$raw, 'expected'=>$read], JSON_THROW_ON_ERROR);
    exit(0);
}

$last = ['id'=>'1', 'type'=>'follow', 'account'=>['id'=>'new'], 'status'=>['id'=>'new-status'], 'created_at'=>''];
ap_notification_projection_write(7, [
    ['id'=>' 1 ', 'type'=>'mention'], ['id'=>'01'], $last, ['id'=>'1','content'=>"\xff"],
]);
$updated = $rows(7);
$check(ProjectionStatement::$writes === [640,16], 'duplicate IDs collapsed before PostgreSQL upsert');
$check(isset($updated['01']) && $updated[1]['notification_type'] === 'follow'
    && $updated[1]['actor_id'] === 'new' && $updated[1]['status_id'] === 'new-status'
    && $updated[1]['created_at'] === $updated[1]['updated_at']
    && $updated[1]['payload_json'] === ap_notification_projection_payload($last), 'last valid item wins');
ap_notification_projection_write(8, [$page[0]]);
$check($rows(8)[1]['actor_id'] === 'actor' && $rows(7) === $updated, 'same ID owned separately');
ap_notification_projection_write(9, array_merge(array_fill(0,80,['id'=>'dup']), [['id'=>'outside']]));
$check(array_keys($rows(9)) === ['dup'], 'cap precedes deduplication');

$db->beginTransaction();
ap_notification_projection_write(7, [$page[0]]);
$check($db->inTransaction() && $rows(7)[1]['actor_id'] === 'actor', 'caller owns transaction');
$db->rollBack();
$check($rows(7) === $updated, 'caller rollback preserved');
$before = count(ProjectionStatement::$writes);
ap_notification_projection_write(7, [$page[0], ['id'=>'reject'], ['id'=>'after']]);
$check(count(ProjectionStatement::$writes) === $before+1 && $rows(7) === $updated, 'failed batch atomic, no replay');
echo "Notification projection batch PASS ($checks checks)\n";
