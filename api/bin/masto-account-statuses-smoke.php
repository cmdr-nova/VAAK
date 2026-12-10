#!/usr/bin/env php
<?php
/**
 * Profile posts route (api/ap-masto-account-statuses.php) with stubbed data:
 * max_id pages forward without repeats or gaps (also inside one second),
 * filters still fill the page, followers-only/direct posts need the audience
 * check, and a full page of posts asks only for newer boosts.
 */
declare(strict_types=1);

$api = dirname(__DIR__);
require_once $api . '/ap-masto-account-statuses.php';

$checks = 0;
function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $GLOBALS['checks']++;
}

// 150 local posts, three per second, newest first. Every 4th is a reply,
// every 5th has media, every 7th is followers-only, every 11th direct.
$GLOBALS['rows'] = [];
$base = strtotime('2026-12-01T00:00:00Z');
for ($i = 1; $i <= 150; $i++) {
    $sec = $base + intdiv($i, 3);
    $GLOBALS['rows'][] = [
        'local_id' => $i,
        'published' => gmdate('c', $sec),
        'sec' => $sec,
        'reply' => $i % 4 === 0,
        'media' => $i % 5 === 0,
        'visibility' => $i % 11 === 0 ? 'direct' : ($i % 7 === 0 ? 'private' : 'public'),
    ];
}
usort($GLOBALS['rows'], static fn ($a, $b) => [$b['sec'], $b['local_id']] <=> [$a['sec'], $a['local_id']]);
$GLOBALS['recent_calls'] = 0;
$GLOBALS['boost_not_before'] = 'unset';
$GLOBALS['audience'] = static fn (array $s, int $viewer): bool => $viewer === 1;

function ap_masto_status_id_for(int $sec, int $localId, int $type = 0): string
{
    return (string) ($sec * 1000000000 + $type * 100000000 + $localId);
}

function ap_masto_statuses_recent(int $limit = 40, ?string $before = null, ?string $after = null, ?string $actorKey = null, bool $x = false): array
{
    $GLOBALS['recent_calls']++;
    $out = [];
    foreach ($GLOBALS['rows'] as $r) {
        if ($before !== null && $r['published'] >= $before) {
            continue;
        }
        $out[] = $r;
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function ap_masto_status_from_row(array $r): array
{
    return [
        'id' => ap_masto_status_id_for($r['sec'], $r['local_id']),
        'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', $r['sec']),
        'in_reply_to_id' => $r['reply'] ? '1' : null,
        'media_attachments' => $r['media'] ? [['id' => 'm']] : [],
        'visibility' => $r['visibility'],
    ];
}

function ap_masto_status_created_at_by_id(int $id): ?string
{
    return gmdate('Y-m-d\TH:i:s.000\Z', intdiv($id, 1000000000));
}

function ap_visibility_status_audience_allowed(array $status, int $viewer): bool
{
    return ($GLOBALS['audience'])($status, $viewer);
}

function ap_masto_own_reblogs_as_statuses(int $limit = 40, ?string $maxId = null, ?int $owner = null, ?string $notBefore = null): array
{
    $GLOBALS['boost_not_before'] = $notBefore;
    $sec = strtotime('2026-12-01T00:00:10Z');
    return [[
        'id' => ap_masto_status_id_for($sec, 1, 4),
        'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', $sec),
        'visibility' => 'public',
        'reblog' => ['id' => '5'],
    ]];
}

// Request parsing.
$req = ap_masto_account_statuses_request(['limit' => '500', 'exclude_replies' => 'true', 'max_id' => 'abc', 'pinned' => '0']);
check($req['limit'] === 80 && $req['exclude_replies'] && !$req['pinned'] && $req['max_id'] === null, 'request parse');
check(ap_masto_account_statuses_link_query($req) === ['exclude_replies' => 'true'], 'link query keeps only set flags');
check(ap_masto_account_statuses_request([])['limit'] === 40, 'default limit');

// Cursor helpers.
check(ap_masto_account_statuses_below(['id' => '99'], '100'), 'shorter id is below');
check(!ap_masto_account_statuses_below(['id' => '100'], '100'), 'cursor itself is not below');
check(ap_masto_account_statuses_below(['id' => 'x'], '100'), 'non-numeric id passes');
check(ap_masto_account_statuses_before(ap_masto_status_id_for($base, 5)) === gmdate('c', $base + 1), 'before is one second past the id');

// Viewer 1 (the author) pages the Posts tab: exclude_replies, no boosts.
$all = [];
$maxId = null;
$pages = 0;
do {
    $q = ['limit' => '20', 'exclude_replies' => 'true', 'exclude_reblogs' => 'true'];
    if ($maxId !== null) {
        $q['max_id'] = $maxId;
    }
    $page = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request($q), 1);
    foreach ($page as $s) {
        check($s['in_reply_to_id'] === null, 'no replies on Posts tab');
        $all[] = $s['id'];
    }
    $maxId = $page !== [] ? (string) end($page)['id'] : null;
    $pages++;
} while ($page !== [] && $pages < 20);
$want = [];
foreach ($GLOBALS['rows'] as $r) {
    if (!$r['reply']) {
        $want[] = ap_masto_status_id_for($r['sec'], $r['local_id']);
    }
}
check(count($all) === count(array_unique($all)), 'no repeated posts across pages');
check($all === $want, 'pages cover every post in order, none skipped inside a second');

// Another viewer: no followers-only or direct posts unless the audience check allows.
$other = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request(['limit' => '80', 'exclude_reblogs' => 'true']), 2);
check($other !== [], 'other viewer sees posts');
foreach ($other as $s) {
    check($s['visibility'] === 'public', 'other viewer sees only public');
}
$GLOBALS['audience'] = static fn (array $s, int $viewer): bool => $s['visibility'] === 'private';
$follower = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request(['limit' => '80', 'exclude_reblogs' => 'true']), 2);
$vis = array_unique(array_column($follower, 'visibility'));
sort($vis);
check($vis === ['private', 'public'], 'audience check lets a follower see followers-only, never direct');
check(ap_masto_account_statuses_allowed(['visibility' => 'unlisted'], 0), 'unlisted is open');
check(!ap_masto_account_statuses_allowed(['visibility' => 'direct'], 0), 'no viewer, no direct');

// only_media fills the page from several windows.
$GLOBALS['audience'] = static fn (array $s, int $viewer): bool => true;
$GLOBALS['recent_calls'] = 0;
$media = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request(['limit' => '25', 'only_media' => 'true']), 1);
check(count($media) === 25, 'only_media fills the page (' . count($media) . ')');
check($GLOBALS['recent_calls'] > 1, 'only_media read more than one window');
check($GLOBALS['boost_not_before'] === 'unset', 'only_media asks for no boosts');

// Boosts: a full page passes its oldest post time; a short page asks for all.
$full = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request(['limit' => '10']), 1);
check(count($full) === 10, 'full page with boosts');
check(is_string($GLOBALS['boost_not_before']) && $GLOBALS['boost_not_before'] !== '', 'full page limits boosts by time');
$short = ap_masto_account_statuses_local('nova', 1, ap_masto_account_statuses_request(['limit' => '80', 'max_id' => ap_masto_status_id_for($base + 12, 0)]), 1);
check($GLOBALS['boost_not_before'] === null, 'short page asks for all older boosts');
$ids = array_column($short, 'id');
check(in_array(ap_masto_status_id_for(strtotime('2026-12-01T00:00:10Z'), 1, 4), $ids, true), 'boost below cursor is mixed in');
$sorted = $ids;
usort($sorted, static fn ($a, $b) => strcmp((string) $b, (string) $a));
check($ids === $sorted, 'mixed page is newest first');

echo "masto-account-statuses-smoke: {$checks} checks ok\n";
