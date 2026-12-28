<?php
declare(strict_types=1);
/**
 * Mastodon API search (/api/v2/search) behaves like Mastodon's SearchService
 * for what Ice Cubes sends:
 *  - a post link (quote embeds, tapped links) resolves to that one post,
 *    never a text search; a profile link to that one account, never an
 *    instance browse that hands back a random account from the same host;
 *  - offset pages each section after the mute/block filter;
 *  - optional sources stop once the time budget is spent, and a cut-short
 *    answer is not cached;
 *  - "local" visibility reads as unlisted (Ice Cubes knows four values).
 * Only the search functions are loaded; storage and network are stubbed.
 */
require __DIR__ . '/migration-reference-functions.php';
$api = dirname(__DIR__);

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    $GLOBALS['checks']++;
}

// ---- stubs (storage, network, filters) ----
$GLOBALS['calls'] = ['accounts' => 0, 'hashtags' => 0, 'statuses' => 0, 'fetch_status' => 0, 'fetch_actor' => 0];
$GLOBALS['cache'] = [];
$GLOBALS['stored_events'] = [];
$GLOBALS['hidden_ids'] = [];
function ap_fix_utf8(string $s): string { return $s; }
function ap_db_masto_owner_user_id(): int { return 1; }
function ap_redis_json_get(string $k): mixed { return $GLOBALS['cache'][$k] ?? null; }
function ap_redis_json_set(string $k, mixed $v, int $ttl): void { $GLOBALS['cache'][$k] = $v; }
function ap_redis_search_ttl(): int { return 45; }
function ap_search_filter_bundle(array $b, int $owner, int $limit): array
{
    foreach (['accounts', 'statuses'] as $section) {
        $b[$section] = array_values(array_filter(
            $b[$section] ?? [],
            static fn($row) => !in_array((string) ($row['id'] ?? ''), $GLOBALS['hidden_ids'], true)
        ));
        $b[$section] = array_slice($b[$section], 0, $limit);
    }
    $b['hashtags'] = array_slice($b['hashtags'] ?? [], 0, $limit);
    return $b;
}
function ap_masto_search_accounts(string $q, bool $resolve, int $limit): array
{
    $GLOBALS['calls']['accounts']++;
    $out = [];
    for ($i = 1; $i <= min($limit, 50); $i++) {
        $out[] = ['id' => (string) $i, 'username' => "u$i", 'acct' => "u$i@host.example"];
    }
    return $out;
}
function ap_masto_search_hashtags(string $q, int $limit): array { $GLOBALS['calls']['hashtags']++; return [['name' => 'linux', 'url' => 'https://mkultra.monster/tags/linux']]; }
function ap_masto_search_statuses(string $q, int $limit): array
{
    $GLOBALS['calls']['statuses']++;
    if (!empty($GLOBALS['spend_budget'])) {
        ap_masto_search_budget_allows(1e9);
    }
    return [['id' => '900', 'visibility' => 'local', 'account' => ['id' => '1']]];
}
function ap_masto_search_sanitize_accounts(array $a): array { return $a; }
function ap_masto_search_sanitize_statuses(array $s): array { return $s; }
function ap_masto_mention_target_object_id(string $o): string { return rtrim($o, '/'); }
function ap_masto_status_by_note_id(string $u): ?array { return null; }
function ap_event_by_object_id(string $u): ?array { return $GLOBALS['stored_events'][$u] ?? null; }
function ap_masto_status_from_event(array $row): ?array { return ['id' => $row['sid'], 'uri' => $row['object_id'], 'visibility' => 'public', 'account' => ['id' => '7']]; }
function ap_masto_resolve_pasted_status_url(string $u): ?string
{
    $GLOBALS['calls']['fetch_status']++;
    $canon = 'https://remote.example/users/al/statuses/55';
    $GLOBALS['stored_events'][$canon] = ['sid' => '3000055', 'object_id' => $canon];
    return $canon;
}
function ap_fetch_as2_object(string $u): ?array { return null; }
function ap_resolve_actor_ref(string $h): ?string { $GLOBALS['calls']['fetch_actor']++; return 'https://remote.example/users/al'; }
function ap_fetch_actor_doc(string $a): ?array { return null; }
function ap_remote_actor_id_by_acct(string $u, string $h): ?string { return null; }
function ap_local_user_by_username(string $k): ?array { return $k === 'cmdr_nova' ? ['actor_id' => 'https://mkultra.monster/users/cmdr_nova'] : null; }
function ap_masto_remote_account(string $actor): array { return ['id' => 'acct:' . $actor, 'username' => basename($actor), 'acct' => basename($actor), 'url' => $actor]; }
function ap_db(): PDO
{
    static $db = null;
    if ($db === null) {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE remote_actors (actor_id TEXT PRIMARY KEY)');
        $db->exec('CREATE TABLE mentions (id INTEGER, object_id TEXT, owner_user_id INTEGER, deleted_at TEXT)');
    }
    return $db;
}

// Records the slow-log stage names search marks (ap-masto-request.php).
function ap_masto_stage(string $name): void { $GLOBALS['search_stages_seen'][] = $name; }
reference_load($api . '/ap-masto-entities.php', [
    'ap_masto_search', 'ap_masto_search_max_offset', 'ap_masto_search_page', 'ap_masto_search_limited',
    'ap_masto_search_budget_start', 'ap_masto_search_budget_end', 'ap_masto_search_api_mode',
    'ap_masto_search_budget_left', 'ap_masto_search_budget_allows', 'ap_masto_search_budget_spent',
    'ap_masto_search_url_query', 'ap_masto_search_url', 'ap_masto_search_stored_status',
    'ap_masto_search_status_for_url', 'ap_masto_search_actor_for_url', 'ap_masto_search_remember_actor',
    'ap_masto_url_looks_like_status', 'ap_masto_search_query_parts', 'ap_masto_api_visibility',
]);

$run = static fn(string $q, ?string $type = null, bool $resolve = true, int $limit = 20, int $offset = 0): array
    => ap_masto_search_limited(static fn(): array => ap_masto_search($q, $type, $resolve, $limit, $offset));

// URL classification
check(ap_masto_search_url_query('https://mastodon.social/@Gargron'), 'profile link is a URL query');
check(!ap_masto_search_url_query('https://misskey.io/'), 'bare instance link stays an instance browse');
check(!ap_masto_search_url_query('linux'), 'plain text is not a URL query');

// Post link, already stored under its Mastodon object id: no fetch, no text search.
$GLOBALS['stored_events']['https://remote.example/users/al/statuses/42'] = ['sid' => '3000042', 'object_id' => 'https://remote.example/users/al/statuses/42'];
$r = $run('https://remote.example/@al/42', 'statuses');
check(count($r['statuses']) === 1 && $r['statuses'][0]['id'] === '3000042', 'web post link finds the stored /users/al/statuses/42 copy');
check($GLOBALS['calls']['fetch_status'] === 0 && $GLOBALS['calls']['statuses'] === 0, 'stored post: no fetch and no full-text search');
check($r['accounts'] === [] && $r['hashtags'] === [], 'post link returns only the post');

// Post link we do not have: fetched only with resolve.
$r = $run('https://remote.example/@al/55', 'statuses', false);
check($r['statuses'] === [] && $GLOBALS['calls']['fetch_status'] === 0, 'without resolve an unknown post is not fetched');
$r = $run('https://remote.example/@al/55', 'statuses', true);
check(count($r['statuses']) === 1 && $r['statuses'][0]['id'] === '3000055', 'with resolve the post is fetched and returned');

// Profile link: that one account, not accounts on the same host.
$r = $run('https://remote.example/@al', 'accounts');
check(count($r['accounts']) === 1 && $r['accounts'][0]['url'] === 'https://remote.example/users/al', 'profile link resolves that account');
check($GLOBALS['calls']['accounts'] === 0, 'profile link does not run the fuzzy account search');
$r = $run('https://vaak.monster/@cmdr_nova', 'accounts', false);
check(($r['accounts'][0]['url'] ?? '') === 'https://mkultra.monster/users/cmdr_nova', 'own profile link maps to the local account without network');

// Paging: offset counts rows after the filter.
$GLOBALS['hidden_ids'] = ['2'];
$p1 = $run('al', 'accounts', true, 5, 0);
$p2 = $run('al', 'accounts', true, 5, 5);
check(array_column($p1['accounts'], 'id') === ['1', '3', '4', '5', '6'], 'page one skips the hidden account');
check(array_column($p2['accounts'], 'id') === ['7', '8', '9', '10', '11'], 'offset 5 continues after page one');
$GLOBALS['hidden_ids'] = [];

// Visibility normalisation.
$r = $run('linux', 'statuses');
check(($r['statuses'][0]['visibility'] ?? '') === 'unlisted', 'local-only posts read as unlisted');

// Budget: a cut-short search is not cached; a full one is.
$GLOBALS['cache'] = [];
$GLOBALS['spend_budget'] = true;
$run('kernel', null);
check($GLOBALS['cache'] === [], 'a search cut short by the budget is not cached');
$GLOBALS['spend_budget'] = false;
$run('kernel', null);
check(count($GLOBALS['cache']) === 1, 'a complete search is cached');
check(!ap_masto_search_api_mode(), 'budget ends after the search');
check(ap_masto_search_budget_left() === INF, 'no budget outside the API search (web Search unchanged)');

$seen = $GLOBALS['search_stages_seen'] ?? [];
check(in_array('search_cache_miss', $seen, true) && in_array('search_accounts', $seen, true)
    && in_array('search_statuses', $seen, true) && in_array('search_filter', $seen, true), 'search marks its stages for the slow log');
check((bool) preg_grep('/^search_type_/', $seen), 'search records the type asked for');

echo "masto-search-mastodon-smoke ok ($checks checks)\n";
