<?php
declare(strict_types=1);
/**
 * Remote profiles get /vaak/@user@host and /vaak/@handle paths.
 * Parsing, request rewrite, acct lookup and the reverse map, with stubbed
 * cache and database. No network.
 */
$root = dirname(__DIR__, 2);
$checks = 0;
function rpp_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['checks']++;
}

// Stubs the route file calls through function_exists().
$GLOBALS['rpp_acct_cache'] = [];
$GLOBALS['rpp_rows'] = [];
$GLOBALS['rpp_resolve_calls'] = 0;
$GLOBALS['rpp_events'] = [];
$GLOBALS['rpp_bsky'] = [];
function ap_remote_actor_acct_get(string $acct): ?string
{
    return $GLOBALS['rpp_acct_cache'][strtolower($acct)] ?? null;
}
function ap_remote_actor_acct_put(string $acct, string $actorId): void
{
    $GLOBALS['rpp_acct_cache'][strtolower($acct)] = $actorId;
}
function ap_remote_actor_id_by_acct(string $username, string $host): ?string
{
    foreach ($GLOBALS['rpp_rows'] as $row) {
        if (strtolower($row['username']) === strtolower($username) && strtolower($row['host']) === strtolower($host)) {
            return $row['actor_id'];
        }
    }
    return null;
}
function ap_resolve_actor_ref(string $input): ?string
{
    $GLOBALS['rpp_resolve_calls']++;
    return $input === '@fresh@new.example' ? 'https://new.example/users/fresh' : null;
}
function ap_remote_actor_username_is_placeholder(?string $username): bool
{
    return $username === null || $username === '' || $username === 'user' || str_starts_with((string) $username, 'did:');
}
final class RppStatement
{
    private array $out = [];
    public function __construct(private string $sql)
    {
    }
    public function execute(array $params): bool
    {
        $this->out = [];
        $sql = $this->sql;
        if (str_contains($sql, 'FROM remote_actors')) {
            foreach ($GLOBALS['rpp_rows'] as $row) {
                if (in_array($row['actor_id'], $params, true)) {
                    $this->out[] = ['username' => $row['username'], 'host' => $row['host']];
                    break;
                }
            }
        } elseif (str_contains($sql, 'object_id LIKE')) {
            [$actor, $like] = $params;
            $suffix = str_replace(['\\_', '\\%', '\\\\'], ['_', '%', '\\'], substr($like, 1));
            foreach ($GLOBALS['rpp_events'] as $ev) {
                if ($ev['actor_id'] === $actor && str_ends_with($ev['object_id'], $suffix)) {
                    $this->out[] = [$ev['object_id']];
                }
            }
        } elseif (str_contains($sql, 'SELECT actor_id FROM events')) {
            foreach ($GLOBALS['rpp_events'] as $ev) {
                if (in_array($ev['object_id'], $params, true)) {
                    $this->out[] = [$ev['actor_id']];
                    break;
                }
            }
        } elseif (str_contains($sql, 'SELECT did FROM bsky_actor_profiles')) {
            foreach ($GLOBALS['rpp_bsky'] as $p) {
                if (in_array($p['actor_ref'], $params, true)) {
                    $this->out[] = [$p['did']];
                    break;
                }
            }
        } elseif (str_contains($sql, 'SELECT profile_json FROM bsky_actor_profiles')) {
            foreach ($GLOBALS['rpp_bsky'] as $p) {
                if ($p['did'] === $params[0]) {
                    $this->out[] = [json_encode(['handle' => $p['handle']])];
                    break;
                }
            }
        }
        return true;
    }
    public function fetch(): array|false
    {
        return $this->out[0] ?? false;
    }
    public function fetchColumn(): mixed
    {
        return isset($this->out[0]) ? array_values($this->out[0])[0] : false;
    }
    public function fetchAll(int $mode = 0): array
    {
        return array_map(static fn ($r) => array_values($r)[0], $this->out);
    }
}
final class RppDb
{
    public function prepare(string $sql): RppStatement
    {
        return new RppStatement($sql);
    }
}
function ap_db(): RppDb
{
    return new RppDb();
}

require $root . '/api/ap-vaak-profile-route.php';

// Ref shapes.
$t = ap_vaak_profile_ref_target('meeeeeoooaaawawawa@app.wafrn.net');
rpp_check(($t['kind'] ?? '') === 'acct' && $t['acct'] === 'meeeeeoooaaawawawa@app.wafrn.net', 'user@host is an acct');
$t = ap_vaak_profile_ref_target('@Alice@Social.Example');
rpp_check(($t['kind'] ?? '') === 'acct' && $t['host'] === 'social.example' && $t['user'] === 'Alice', 'leading @ dropped, host lowercased, user case kept');
$t = ap_vaak_profile_ref_target('alice.bsky.social');
rpp_check(($t['kind'] ?? '') === 'bsky' && $t['actor'] === 'https://bsky.app/profile/alice.bsky.social', 'a dotted name is a Bluesky handle');
$t = ap_vaak_profile_ref_target('did:plc:fw7c3e7je7tlc6ak4r3c5y7n');
rpp_check(($t['kind'] ?? '') === 'bsky' && $t['actor'] === 'https://bsky.app/profile/did:plc:fw7c3e7je7tlc6ak4r3c5y7n', 'a DID is a Bluesky profile');
$t = ap_vaak_profile_ref_target('Shana_Flux');
rpp_check(($t['kind'] ?? '') === 'local' && $t['key'] === 'shana_flux', 'a bare key is local');
$t = ap_vaak_profile_ref_target('cmdr_nova@mkultra.monster');
rpp_check(($t['kind'] ?? '') === 'local' && $t['key'] === 'cmdr_nova', 'own host is local');
rpp_check(ap_vaak_profile_ref_target('a b@x.example') === null, 'spaces are refused');
rpp_check(ap_vaak_profile_ref_target('x@y') === null, 'a host needs a dot');
rpp_check(ap_vaak_profile_ref_target('') === null, 'empty is refused');
rpp_check(ap_vaak_profile_ref_target('../etc') === null, 'path tricks are refused');
rpp_check(ap_vaak_profile_ref_target('a"b.example') === null, 'quotes are refused');

// Request rewrite (non-redirect branches).
$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@meeeeeoooaaawawawa@app.wafrn.net'];
$_GET = [];
ap_vaak_apply_remote_profile_request();
rpp_check(($_GET['view'] ?? '') === 'remote_profile', 'path sets the profile view');
rpp_check(($_GET['vaak_profile_acct'] ?? '') === 'meeeeeoooaaawawawa@app.wafrn.net', 'acct handed to the app for lookup');
rpp_check(($_GET['from'] ?? '') === 'home', 'from defaults to home');
rpp_check(($_GET['next_path'] ?? '') === '/vaak/@meeeeeoooaaawawawa@app.wafrn.net', 'signed-out login returns here');
rpp_check(!isset($_GET['actor']), 'no actor guessed for an acct');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/index.php?vaak_profile_ref=alice.bsky.social&tab=media'];
$_GET = ['vaak_profile_ref' => 'alice.bsky.social', 'tab' => 'media'];
ap_vaak_apply_remote_profile_request();
rpp_check(($_GET['actor'] ?? '') === 'https://bsky.app/profile/alice.bsky.social', 'Caddy rewrite param gives the Bluesky actor');
rpp_check(!isset($_GET['vaak_profile_ref']), 'rewrite param removed');
rpp_check(($_GET['tab'] ?? '') === 'media', 'tab kept');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@alice@social.example?actor=https%3A%2F%2Fother.example%2Fu%2Fbob&partial=1'];
$_GET = ['actor' => 'https://other.example/u/bob', 'partial' => '1'];
ap_vaak_apply_remote_profile_request();
rpp_check(($_GET['actor'] ?? '') === 'https://other.example/u/bob' && !isset($_GET['vaak_profile_acct']), 'explicit actor wins');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@shana_flux/eb1e9cc40f1996e6'];
$_GET = [];
ap_vaak_apply_remote_profile_request();
rpp_check($_GET === [], 'two-segment post permalinks are left alone');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/?view=home'];
$_GET = ['view' => 'home'];
ap_vaak_apply_remote_profile_request();
rpp_check($_GET === ['view' => 'home'], 'plain app URLs are left alone');

// Acct lookup order: cache, remote_actors, WebFinger (only when allowed).
$GLOBALS['rpp_rows'] = [
    ['actor_id' => 'https://app.wafrn.net/fediverse/blog/meeeeeoooaaawawawa', 'username' => 'meeeeeoooaaawawawa', 'host' => 'app.wafrn.net'],
    ['actor_id' => 'https://moved.example/users/old', 'username' => 'old', 'host' => 'moved.example'],
    ['actor_id' => 'https://moved.example/users/old-2', 'username' => 'old', 'host' => 'moved.example'],
    ['actor_id' => 'https://odd.example/users/x', 'username' => 'user', 'host' => 'odd.example'],
];
rpp_check(
    ap_vaak_remote_profile_actor_for_acct('meeeeeoooaaawawawa@app.wafrn.net', false)
        === 'https://app.wafrn.net/fediverse/blog/meeeeeoooaaawawawa',
    'remote_actors finds a known acct'
);
$GLOBALS['rpp_acct_cache']['cached@c.example'] = 'https://c.example/u/cached';
rpp_check(ap_vaak_remote_profile_actor_for_acct('cached@c.example', false) === 'https://c.example/u/cached', 'acct cache first');
rpp_check(ap_vaak_remote_profile_actor_for_acct('fresh@new.example', false) === null, 'no WebFinger without permission');
rpp_check($GLOBALS['rpp_resolve_calls'] === 0, 'no resolve call when not allowed');
rpp_check(ap_vaak_remote_profile_actor_for_acct('fresh@new.example', true) === 'https://new.example/users/fresh', 'WebFinger on a miss');
rpp_check(($GLOBALS['rpp_acct_cache']['fresh@new.example'] ?? '') === 'https://new.example/users/fresh', 'WebFinger answer cached');
rpp_check(ap_vaak_remote_profile_actor_for_acct('alice.bsky.social', true) === null, 'a handle is not an acct');

// Reverse map and the address-bar path.
rpp_check(
    ap_vaak_remote_profile_pretty_path('https://app.wafrn.net/fediverse/blog/meeeeeoooaaawawawa', ['from' => 'home', 'refresh' => '1'])
        === '/vaak/@meeeeeoooaaawawawa@app.wafrn.net?refresh=1',
    'the Wafrn example gets /vaak/@user@host; from=home dropped'
);
rpp_check(
    ap_vaak_remote_profile_pretty_path('https://app.wafrn.net/fediverse/blog/meeeeeoooaaawawawa/', ['from' => 'search', 'tab' => 'media'])
        === '/vaak/@meeeeeoooaaawawawa@app.wafrn.net?from=search&tab=media',
    'trailing slash ignored; other params kept'
);
rpp_check(ap_vaak_remote_profile_pretty_path('https://moved.example/users/old-2') === null, 'an acct that resolves to another row keeps the query form');
rpp_check(ap_vaak_remote_profile_pretty_path('https://odd.example/users/x') === null, 'placeholder usernames keep the query form');
rpp_check(ap_vaak_remote_profile_pretty_path('https://unknown.example/users/z') === null, 'unknown actors keep the query form');
rpp_check(ap_vaak_remote_profile_pretty_path('https://mkultra.monster/users/cmdr_nova') === null, 'local actors use /vaak/users/{key}');
rpp_check(ap_vaak_remote_profile_pretty_path('https://bsky.app/profile/Alice.bsky.social') === '/vaak/@alice.bsky.social', 'Bluesky handle path, lowercased');
rpp_check(
    ap_vaak_remote_profile_pretty_path('https://bsky.app/profile/did%3Aplc%3Afw7c3e7je7tlc6ak4r3c5y7n')
        === '/vaak/@did:plc:fw7c3e7je7tlc6ak4r3c5y7n',
    'encoded DID decoded'
);

// The app wires it up.
$admin = (string) file_get_contents($root . '/api/ap-admin.php');
rpp_check(str_contains($admin, "ap_vaak_remote_profile_actor_for_acct((string) \$_GET['vaak_profile_acct'], true)"), 'app resolves the acct before reading actor');
rpp_check(str_contains($admin, '$earlyRemoteCanon = ap_vaak_remote_profile_pretty_path($earlyActor, $earlyRemoteQ);'), 'hard loads of the query form redirect');
rpp_check(str_contains($admin, "header('X-VAAK-Profile-Href: ' . \$shellHref);"), 'profile shell names its pretty path');
$index = (string) file_get_contents($root . '/vaak/index.php');
rpp_check(str_contains($index, 'ap_vaak_apply_remote_profile_request();'), 'front controller applies the path');
$js09 = (string) file_get_contents($root . '/api/assets/app/vaak-09.js');
rpp_check(str_contains($js09, "res.headers.get('X-VAAK-Profile-Href')"), 'soft-nav pushes the pretty path');
rpp_check(str_contains($js09, "'&vaak_profile_ref=' + encodeURIComponent(target.ref)"), 'soft-nav opens a pretty link by ref');


// Remote and Bluesky posts.
$GLOBALS['rpp_rows'][] = ['actor_id' => 'https://mastodon.social/users/hellyeahbot', 'username' => 'hellyeahbot', 'host' => 'mastodon.social'];
$GLOBALS['rpp_events'] = [
    ['actor_id' => 'https://app.wafrn.net/fediverse/blog/meeeeeoooaaawawawa', 'object_id' => 'https://app.wafrn.net/fediverse/post/5b2c-aa_1'],
    ['actor_id' => 'https://mastodon.social/users/hellyeahbot', 'object_id' => 'https://mastodon.social/users/hellyeahbot/statuses/117750603755956367'],
    ['actor_id' => 'https://moved.example/users/old', 'object_id' => 'https://moved.example/a/77'],
    ['actor_id' => 'https://moved.example/users/old', 'object_id' => 'https://moved.example/b/77'],
];
$GLOBALS['rpp_rows'][] = ['actor_id' => 'https://dup.example/users/d', 'username' => 'd', 'host' => 'dup.example'];
$GLOBALS['rpp_events'][] = ['actor_id' => 'https://dup.example/users/d', 'object_id' => 'https://dup.example/a/9'];
$GLOBALS['rpp_events'][] = ['actor_id' => 'https://dup.example/users/d', 'object_id' => 'https://dup.example/b/9'];
$GLOBALS['rpp_bsky'] = [['actor_ref' => 'alice.bsky.social', 'did' => 'did:plc:alice', 'handle' => 'alice.bsky.social']];

$mastoPost = 'https://mastodon.social/users/hellyeahbot/statuses/117750603755956367';
rpp_check(
    ap_vaak_remote_status_pretty_path($mastoPost, ['from' => 'home'])
        === '/vaak/@hellyeahbot@mastodon.social/117750603755956367',
    'the Mastodon post from the screenshot gets /vaak/@user@host/{id}'
);
rpp_check(
    ap_vaak_remote_status_pretty_path('https://mastodon.social/users/hellyeahbot/statuses/1', ['from' => 'local'])
        === '/vaak/@hellyeahbot@mastodon.social/1?from=local',
    'an uncached Mastodon post still maps by its shape; other from kept'
);
rpp_check(
    ap_vaak_remote_status_pretty_path('https://app.wafrn.net/fediverse/post/5b2c-aa_1')
        === '/vaak/@meeeeeoooaaawawawa@app.wafrn.net/5b2c-aa_1',
    'a Wafrn post maps through its Create event (underscore is not a wildcard)'
);
rpp_check(ap_vaak_remote_status_pretty_path('https://app.wafrn.net/fediverse/post/unknown') === null, 'an unknown non-Mastodon post keeps the query form');
rpp_check(ap_vaak_remote_status_pretty_path('https://dup.example/a/9') === null, 'two posts ending in the same id keep the query form');
rpp_check(ap_vaak_remote_status_pretty_path('https://mkultra.monster/users/cmdr_nova/notes/abc') === null, 'local notes keep their own permalink');
rpp_check(
    ap_vaak_remote_status_pretty_path('at://did:plc:alice/app.bsky.feed.post/3kabc')
        === '/vaak/@alice.bsky.social/3kabc',
    'a Bluesky at:// post uses the cached handle'
);
rpp_check(
    ap_vaak_remote_status_pretty_path('https://bsky.app/profile/did:plc:nohandle/post/3kxyz')
        === '/vaak/@did:plc:nohandle/3kxyz',
    'no cached handle: the DID path'
);

rpp_check(ap_vaak_remote_status_ref_shape('shana_flux', 'abc') === null, 'local keys are not remote post refs');
rpp_check(ap_vaak_remote_status_ref_shape('a@b.example', 'x/y') === null, 'ids are one segment');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@hellyeahbot@mastodon.social/117750603755956367'];
$_GET = [];
ap_vaak_apply_remote_profile_request();
rpp_check($_GET === [], 'a post path is not a profile path');
ap_vaak_apply_remote_status_request();
rpp_check(($_GET['view'] ?? '') === 'status' && ($_GET['vaak_status_acct'] ?? '') === 'hellyeahbot@mastodon.social'
    && ($_GET['vaak_status_post_id'] ?? '') === '117750603755956367', 'post path hands acct + id to the app');
ap_vaak_resolve_remote_status_hints(false);
rpp_check(($_GET['object'] ?? '') === $mastoPost, 'acct + id resolve back to the same object');
rpp_check(!isset($_GET['vaak_status_acct']) && !isset($_GET['vaak_status_post_id']), 'hints removed');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@meeeeeoooaaawawawa@app.wafrn.net/5b2c-aa_1'];
$_GET = [];
ap_vaak_apply_remote_status_request();
ap_vaak_resolve_remote_status_hints(false);
rpp_check(($_GET['object'] ?? '') === 'https://app.wafrn.net/fediverse/post/5b2c-aa_1', 'Wafrn post path resolves');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/index.php?vaak_rstatus_ref=alice.bsky.social&vaak_rstatus_id=3kabc'];
$_GET = ['vaak_rstatus_ref' => 'alice.bsky.social', 'vaak_rstatus_id' => '3kabc'];
ap_vaak_apply_remote_status_request();
ap_vaak_resolve_remote_status_hints(false);
rpp_check(($_GET['object'] ?? '') === 'https://bsky.app/profile/did:plc:alice/post/3kabc', 'Bluesky handle path resolves to the DID URL');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/@shana_flux/eb1e9cc40f1996e6'];
$_GET = [];
ap_vaak_apply_remote_status_request();
rpp_check($_GET === [], 'local post permalinks are left to their own route');

$admin = (string) file_get_contents($root . '/api/ap-admin.php');
rpp_check(str_contains($admin, "header('X-VAAK-Status-Href: ' . \$shellStatusHref);"), 'status shell names its short path');
rpp_check(str_contains($admin, '$earlyStatusCanon = ap_vaak_remote_status_pretty_path($earlyStatusObject, $earlyStatusQ);'), 'hard loads of a remote post redirect');
$js09 = (string) file_get_contents($root . '/api/assets/app/vaak-09.js');
rpp_check(str_contains($js09, "res.headers.get('X-VAAK-Status-Href')"), 'soft-nav pushes the post short path');

// Bluesky feeds and DM threads.
$GLOBALS['rpp_bsky'][] = ['actor_ref' => 'feeds.example.com', 'did' => 'did:plc:feeds', 'handle' => 'feeds.example.com'];
rpp_check(
    ap_vaak_pretty_feed_path('at://did:plc:feeds/app.bsky.feed.generator/whats-hot') === '/vaak/feed/@feeds.example.com/whats-hot',
    'custom feed uses the creator handle'
);
rpp_check(
    ap_vaak_pretty_feed_path('at://did:plc:unknown/app.bsky.graph.list/3kl') === '/vaak/list/@did:plc:unknown/3kl',
    'list feed, DID when no handle'
);
rpp_check(ap_vaak_pretty_feed_path('following') === null, 'built-in feeds keep ?view=bluesky');
rpp_check(ap_vaak_pretty_dm_path('https://mastodon.social/users/hellyeahbot') === '/vaak/dms/@hellyeahbot@mastodon.social', 'DM with a remote account');
rpp_check(ap_vaak_pretty_dm_path('https://mkultra.monster/users/Shana_Flux') === '/vaak/dms/@shana_flux', 'DM with a local account');
rpp_check(ap_vaak_pretty_dm_path('https://unknown.example/u/x') === null, 'unknown peer keeps the query form');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/feed/@feeds.example.com/whats-hot'];
$_GET = [];
ap_vaak_apply_remote_profile_request();
ap_vaak_apply_remote_status_request();
rpp_check($_GET === [], 'feed paths are not profile or post paths');
ap_vaak_apply_pretty_app_request();
rpp_check(($_GET['view'] ?? '') === 'bluesky', 'feed path opens the Bluesky view');
ap_vaak_resolve_pretty_app_hints(1);
rpp_check(($_GET['feed'] ?? '') === 'at://did:plc:feeds/app.bsky.feed.generator/whats-hot', 'feed path maps back to the feed URI');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/index.php?vaak_app_kind=list&vaak_app_ref=did:plc:unknown&vaak_app_id=3kl'];
$_GET = ['vaak_app_kind' => 'list', 'vaak_app_ref' => 'did:plc:unknown', 'vaak_app_id' => '3kl'];
ap_vaak_apply_pretty_app_request();
ap_vaak_resolve_pretty_app_hints(1);
rpp_check(($_GET['feed'] ?? '') === 'at://did:plc:unknown/app.bsky.graph.list/3kl', 'Caddy rewrite params give the list URI');
rpp_check(!isset($_GET['vaak_app_kind']) && !isset($_GET['vaak_feed_ref']), 'hint params removed');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/dms/@hellyeahbot@mastodon.social'];
$_GET = [];
ap_vaak_apply_pretty_app_request();
rpp_check(($_GET['view'] ?? '') === 'dms' && ($_GET['vaak_dm_acct'] ?? '') === 'hellyeahbot@mastodon.social', 'DM path hands the acct to the app');
ap_vaak_resolve_pretty_app_hints(1);
rpp_check(($_GET['peer'] ?? '') === 'https://mastodon.social/users/hellyeahbot', 'DM path maps back to the peer');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/dms/@shana_flux'];
$_GET = [];
ap_vaak_apply_pretty_app_request();
rpp_check(($_GET['peer'] ?? '') === 'https://mkultra.monster/users/shana_flux', 'local DM path needs no lookup');

$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/vaak/dms/@x@y.example?peer=https%3A%2F%2Fz.example%2Fu%2Fz'];
$_GET = ['peer' => 'https://z.example/u/z'];
ap_vaak_apply_pretty_app_request();
ap_vaak_resolve_pretty_app_hints(1);
rpp_check(($_GET['peer'] ?? '') === 'https://z.example/u/z', 'an explicit peer wins over the path');

rpp_check(
    (function () { $_SERVER = ['REQUEST_URI' => '/vaak/feed/@a.example/bad id']; $_GET = []; return ap_vaak_pretty_app_from_request(); })() === null,
    'bad rkeys are refused'
);

$admin = (string) file_get_contents($root . '/api/ap-admin.php');
rpp_check(str_contains($admin, "header('X-VAAK-View-Href: ' . \$shellFeedHref);"), 'Bluesky shell names the feed short path');
rpp_check(str_contains($admin, 'data-dm-href="'), 'DM workspace names its short path');
$js02 = (string) file_get_contents($root . '/api/assets/app/vaak-02.js');
rpp_check(str_contains($js02, "next.getAttribute('data-dm-href') || href"), 'DM swaps push the short path');

echo "vaak-remote-profile-path-smoke: {$checks} checks ok\n";
