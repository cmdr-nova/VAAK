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
 * Ice Cubes showed a new follower (or the sender of a first like/boost) as
 * the server name. Since the Rust inbox routes Follow/Like/Announce, nobody
 * stored the sender's actor document, so the push title and the
 * GET /api/v1/notifications/{id} answer Ice Cubes fetches for that push
 * carried the host placeholder, and Ice Cubes kept it. Push and the single
 * notification endpoint now resolve an unknown sender first.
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
$GLOBALS['fixture_fetches'] = [];
$GLOBALS['fixture_docs'] = [];

function ap_remote_actor_get(string $actorId): ?array
{
    $actorId = rtrim($actorId, '/');
    $memo = &$GLOBALS['ap_remote_actor_memo'];
    if (is_array($memo) && array_key_exists($actorId, $memo)) {
        return $memo[$actorId];
    }
    return $memo[$actorId] = ($GLOBALS['fixture_rows'][$actorId] ?? null);
}
function ap_masto_is_local_actor_url(string $a): bool { return str_starts_with($a, 'https://mkultra.monster/users/'); }
function ap_remote_actor_id_is_unfederated_local(string $a): bool { return false; }
function ap_remote_actor_icon_miss_until(string $a): int { return 0; }
function ap_remote_actor_icon_miss_set(string $a, int $s): void {}
function ap_remote_actor_needs_refresh(?array $row, int $now, bool $force, int $miss): bool
{
    return !is_array($row) || ap_remote_actor_username_is_placeholder($row['username'] ?? null);
}
function ap_remote_actor_host_fetch_allowed(string $a): bool { return true; }
function ap_fetch_as2_object(string $a): ?array
{
    $GLOBALS['fixture_fetches'][] = $a;
    return $GLOBALS['fixture_docs'][$a] ?? null;
}
function ap_remote_actor_store_doc(string $a, array $doc): void
{
    $row = ['actor_id' => $a, 'username' => $doc['preferredUsername'] ?? null, 'display_name' => $doc['name'] ?? null, 'host' => parse_url($a, PHP_URL_HOST)];
    $GLOBALS['fixture_rows'][$a] = $row;
    $GLOBALS['ap_remote_actor_memo'][$a] = $row;
}

vaak_eval_functions($root . '/ap-db.php', [
    'ap_remote_actor_username_is_placeholder',
    'ap_remote_actor_ensure',
    'ap_remote_actor_resolve_now',
]);

$actor = 'https://mastodon.social/ap/users/115123456789012345';

// 1) A timeline paint (no fetch) memoizes the missing/placeholder row first,
//    as the long-lived inbox drain does between jobs.
$GLOBALS['fixture_rows'][$actor] = ['actor_id' => $actor, 'username' => '115123456789012345', 'host' => 'mastodon.social'];
ap_remote_actor_ensure($actor, false);
$check($GLOBALS['fixture_fetches'] === [], 'non-fetching ensure does not fetch');

// 2) Resolving the sender fetches despite the placeholder memo.
$GLOBALS['fixture_docs'][$actor] = ['id' => $actor, 'preferredUsername' => 'HopeForGaza', 'name' => 'Hope'];
$row = ap_remote_actor_resolve_now($actor);
$check($GLOBALS['fixture_fetches'] === [$actor], 'unknown sender is fetched once');
$check(is_array($row) && ($row['username'] ?? '') === 'HopeForGaza', 'resolve returns the real handle');

// 3) Known senders cost no fetch.
ap_remote_actor_resolve_now($actor);
$check(count($GLOBALS['fixture_fetches']) === 1, 'resolved sender is not fetched again');
$known = 'https://example.social/users/alice';
$GLOBALS['fixture_rows'][$known] = ['actor_id' => $known, 'username' => 'alice', 'host' => 'example.social'];
ap_remote_actor_resolve_now($known);
$check(count($GLOBALS['fixture_fetches']) === 1, 'actor with a real handle is not fetched');

// 4) Bluesky, Nostr and local senders never trigger an AS2 fetch.
ap_remote_actor_resolve_now('https://bsky.app/profile/did:plc:abc');
ap_remote_actor_resolve_now('https://njump.me/npub1xyz');
$check(ap_remote_actor_resolve_now('https://mkultra.monster/users/cmdr_nova') === null, 'local actor is skipped');
ap_remote_actor_resolve_now('not a url');
$check(count($GLOBALS['fixture_fetches']) === 1, 'bsky/nostr/local/garbage do not fetch');

// 5) A row the warm worker fixed meanwhile is re-read, not served from the stale memo.
$late = 'https://mastodon.social/ap/users/115999999999999999';
$GLOBALS['ap_remote_actor_memo'][$late] = null;
$GLOBALS['fixture_rows'][$late] = ['actor_id' => $late, 'username' => 'latecomer', 'host' => 'mastodon.social'];
$row = ap_remote_actor_resolve_now($late);
$check(($row['username'] ?? '') === 'latecomer' && count($GLOBALS['fixture_fetches']) === 1, 'fresh row read without a fetch');

// 6) A dead host is not hammered: the negative cache holds for repeat calls.
$dead = 'https://gone.example/ap/users/123456789';
ap_remote_actor_resolve_now($dead);
ap_remote_actor_resolve_now($dead);
$check(count(array_keys($GLOBALS['fixture_fetches'], $dead, true)) === 1, 'failed fetch is not retried at once');

echo "notif-sender-resolve-smoke: {$n} checks ok\n";
