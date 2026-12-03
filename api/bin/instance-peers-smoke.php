<?php
declare(strict_types=1);
/**
 * GET /api/v1/instance/peers lists every host VAAK has seen (remote_actors,
 * inbox senders, followers, following), drops the local host, junk host
 * values and server-blocked domains with their subdomains, keeps muted
 * domains, and caches the sorted list in Redis for an hour.
 * SQLite in memory, fake Redis, no network.
 */
$api = dirname(__DIR__);
require __DIR__ . '/migration-reference-functions.php';

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo = $GLOBALS['pdo'];
$pdo->exec('CREATE TABLE remote_actors (actor_id TEXT PRIMARY KEY, host TEXT)');
$pdo->exec('CREATE TABLE ap_inbox_host_seen (host TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE followers (actor_id TEXT PRIMARY KEY, host TEXT)');
// `following` left out on purpose: a missing table only shrinks the list.
$i = 0;
foreach (['Mastodon.Social', 'gts.example', 'mkultra.monster', null, 'bad host', '127.0.0.1', 'evil.example', 'cdn.evil.example', 'quiet.example'] as $h) {
    $pdo->prepare('INSERT INTO remote_actors (actor_id, host) VALUES (?, ?)')->execute(['https://x/' . $i++, $h]);
}
$pdo->exec("INSERT INTO ap_inbox_host_seen (host) VALUES ('akkoma.example'), ('gts.example')");
$pdo->exec("INSERT INTO followers (actor_id, host) VALUES ('https://p/1', 'pixelfed.example'), ('https://p/2', 'notevil.example')");

$GLOBALS['queries'] = 0;
$GLOBALS['redis'] = [];
$GLOBALS['ttl'] = [];
final class CountingPdo
{
    public function query(string $sql): PDOStatement
    {
        $GLOBALS['queries']++;
        return $GLOBALS['pdo']->query($sql);
    }
}
function ap_db(): CountingPdo { return new CountingPdo(); }
function ap_local_actor_id(): string { return 'https://mkultra.monster/users/cmdr_nova'; }
function ap_redis_json_get(string $key): ?array { return $GLOBALS['redis'][$key] ?? null; }
function ap_redis_json_set(string $key, array $value, int $ttl): bool { $GLOBALS['redis'][$key] = $value; $GLOBALS['ttl'][$key] = $ttl; return true; }
function ap_block_list_cached(): array
{
    return [
        ['scope' => 'domain', 'value' => 'evil.example', 'kind' => 'block'],
        ['scope' => 'domain', 'value' => 'quiet.example', 'kind' => 'mute'],
        ['scope' => 'actor', 'value' => 'https://akkoma.example/users/x', 'kind' => 'block'],
    ];
}

reference_load($api . '/ap-masto-entities.php', ['ap_masto_instance_peers']);

$failures = [];
$check = static function (bool $ok, string $label) use (&$failures): void {
    if (!$ok) {
        $failures[] = $label;
    }
};

$peers = ap_masto_instance_peers();
$want = ['akkoma.example', 'gts.example', 'mastodon.social', 'notevil.example', 'pixelfed.example', 'quiet.example'];
$check($peers === $want, 'sorted union, local/junk/blocked hosts dropped, muted kept: ' . json_encode($peers));
$check(($GLOBALS['ttl']['vaak:instance_peers:v1'] ?? 0) === 3600, 'list cached for an hour');
$check(($GLOBALS['redis']['vaak:instance_peers:v1']['peers'] ?? null) === $want, 'cache holds the same list');
$n = $GLOBALS['queries'];
$check(ap_masto_instance_peers() === $want && $GLOBALS['queries'] === $n, 'second call in the process does not query again');

if ($failures) {
    fwrite(STDERR, "instance-peers-smoke: FAIL\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "instance-peers-smoke: ok\n";
