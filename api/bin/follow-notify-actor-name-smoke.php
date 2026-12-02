#!/usr/bin/env php
<?php
declare(strict_types=1);

function vaak_extract_function(string $source, string $name): string
{
    if (!preg_match('/^function ' . preg_quote($name, '/') . '\(/m', $source, $m, PREG_OFFSET_CAPTURE)) {
        throw new RuntimeException('missing ' . $name);
    }
    $start = (int) $m[0][1];
    $line = strrpos(substr($source, 0, $start), "\n");
    $start = $line === false ? 0 : $line + 1;
    $len = strlen($source);
    $i = strpos($source, '{', $start);
    if ($i === false) {
        throw new RuntimeException('no body ' . $name);
    }
    $depth = 0;
    $state = '';
    for ($j = $i; $j < $len; $j++) {
        $c = $source[$j];
        $next = $j + 1 < $len ? $source[$j + 1] : '';
        if ($state === '') {
            if ($c === "'" || $c === '"') {
                $state = $c;
                continue;
            }
            if ($c === '/' && $next === '/') {
                $state = 'line';
                continue;
            }
            if ($c === '/' && $next === '*') {
                $state = 'block';
                $j++;
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $start, $j - $start + 1);
                }
            }
        } elseif ($state === 'line') {
            if ($c === "\n") {
                $state = '';
            }
        } elseif ($state === 'block') {
            if ($c === '*' && $next === '/') {
                $state = '';
                $j++;
            }
        } else {
            if ($c === '\\') {
                $j++;
                continue;
            }
            if ($c === $state) {
                $state = '';
            }
        }
    }
    throw new RuntimeException('unclosed ' . $name);
}

function vaak_eval_functions(string $path, array $names): void
{
    $source = (string) file_get_contents($path);
    foreach ($names as $name) {
        eval(vaak_extract_function($source, $name));
    }
}

/*
 * "followed you" showed the server name (e.g. "mastodon.social") for Mastodon
 * followers whose actor id is /ap/users/{snowflake}: remote_actors had no
 * username for that id yet, so ap_remote_actor_label fell back to the host,
 * and the notification caches kept that name after a warm fixed the row.
 * Now inbound Follow stores the follower document it already fetched, and a
 * row that turns from placeholder into a real handle drops the notification
 * caches of owners who heard from that actor recently.
 */
$root = dirname(__DIR__);
$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    $n++;
    if (!$ok) {
        throw new RuntimeException($label);
    }
};

$GLOBALS['fixture_rows'] = [];
$GLOBALS['fixture_invalidated'] = [];
$GLOBALS['fixture_warms'] = [];
$GLOBALS['fixture_pdo'] = new PDO('sqlite::memory:');
$GLOBALS['fixture_pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['fixture_pdo']->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, created_at TEXT, type TEXT, actor_id TEXT, target_actor TEXT)');
$GLOBALS['fixture_pdo']->exec('CREATE TABLE mentions (id INTEGER PRIMARY KEY, created_at TEXT, actor_id TEXT, owner_user_id INTEGER)');

function ap_db(): PDO { return $GLOBALS['fixture_pdo']; }
function ap_remote_actor_get(string $actorId): ?array { return $GLOBALS['fixture_rows'][rtrim($actorId, '/')] ?? null; }
function ap_remote_actor_upsert(string $actorId, array $fields): void
{
    $old = $GLOBALS['fixture_rows'][$actorId] ?? [];
    foreach ($fields as $k => $v) {
        if ($v !== null) {
            $old[$k] = $v;
        }
    }
    $GLOBALS['fixture_rows'][$actorId] = $old;
}
function ap_remote_actor_as2_media_url($v, string $base): ?string { return is_array($v) && is_string($v['url'] ?? null) ? $v['url'] : null; }
function ap_remote_actor_did_twin_media(array $doc): array { return ['avatar' => null, 'banner' => null]; }
function ap_remote_actor_icon_miss_clear(string $a): void {}
function ap_remote_actor_icon_miss_set(string $a, int $s): void {}
function ap_remote_actor_ensure(string $a, bool $f = true): ?array { return ap_remote_actor_get($a); }
function ap_remote_actor_warm_async(string $a, bool $force = false): void { $GLOBALS['fixture_warms'][] = $a; }
function ap_db_owner_user_id_for_actor(?string $a): int { return $a === 'https://mkultra.monster/users/cmdr_nova' ? 1 : 0; }
function ap_notification_projection_invalidate_owner(int $owner): void { $GLOBALS['fixture_invalidated'][] = $owner; }

vaak_eval_functions($root . '/ap-db.php', [
    'ap_remote_actor_username_is_placeholder',
    'ap_remote_actor_normalize_username',
    'ap_remote_actor_label',
    'ap_remote_actor_store_doc',
    'ap_remote_actor_notifications_refresh',
]);

$actor = 'https://mastodon.social/ap/users/115123456789012345';
$owner = 'https://mkultra.monster/users/cmdr_nova';

// 1) The bug: a snowflake actor with no row is labelled with its host.
$label = ap_remote_actor_label($actor);
$check($label['display_name'] === 'mastodon.social', 'unknown snowflake actor falls back to the host (the old symptom)');
$check($GLOBALS['fixture_warms'] === [$actor], 'the fallback queues a warm');

// 2) Storing the follower document gives the real name and handle at once.
$now = gmdate('c');
ap_db()->prepare('INSERT INTO events (created_at, type, actor_id, target_actor) VALUES (?, ?, ?, ?)')
    ->execute([$now, 'Follow', $actor, $owner]);
$doc = [
    'id' => $actor,
    'type' => 'Person',
    'preferredUsername' => 'HopeForGaza',
    'name' => 'HopeForGaza',
    'icon' => ['type' => 'Image', 'url' => 'https://files.mastodon.social/a.png'],
];
ap_remote_actor_store_doc($actor, $doc);
$label = ap_remote_actor_label($actor);
$check($label['display_name'] === 'HopeForGaza', 'stored doc gives the real display name');
$check($label['acct'] === 'HopeForGaza@mastodon.social', 'stored doc gives the real handle');
$check(isset($GLOBALS['fixture_rows']['https://mastodon.social/users/HopeForGaza']), 'the /users/{name} twin is seeded too');

// 3) The placeholder-to-real upgrade drops the owner's notification caches.
$check($GLOBALS['fixture_invalidated'] === [1], 'owner with a recent follow from the actor gets caches dropped');

// 4) A refresh of an already-named actor does not churn caches.
$GLOBALS['fixture_invalidated'] = [];
ap_remote_actor_store_doc($actor, $doc);
$check($GLOBALS['fixture_invalidated'] === [], 'no cache drop when the row already had a handle');

// 5) Mentions owners count too; old events do not.
$other = 'https://mastodon.social/ap/users/115999999999999999';
ap_db()->prepare('INSERT INTO mentions (created_at, actor_id, owner_user_id) VALUES (?, ?, ?)')->execute([$now, $other, 7]);
ap_db()->prepare('INSERT INTO events (created_at, type, actor_id, target_actor) VALUES (?, ?, ?, ?)')
    ->execute([gmdate('c', time() - 3 * 86400), 'Follow', $other, $owner]);
ap_remote_actor_store_doc($other, ['type' => 'Person', 'preferredUsername' => 'someone', 'name' => 'Some One']);
$check($GLOBALS['fixture_invalidated'] === [7], 'mention owner refreshed, three-day-old follow ignored');

// 6) Inbound Follow stores the follower document it already fetched.
$inbox = (string) file_get_contents($root . '/ap-inbox.php');
$accept = vaak_extract_function($inbox, 'ap_local_accept_and_follow_back');
$check(str_contains($accept, 'ap_remote_actor_store_doc($follower, $followerDoc);'), 'Follow stores the follower doc');
$check(strpos($accept, 'ap_remote_actor_store_doc(') < strpos($accept, 'manually_approves'), 'stored before the pending-request branch');

echo "follow-notify-actor-name-smoke ok checks={$n}\n";
