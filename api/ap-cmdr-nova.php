<?php
/**
 * Live local actor @cmdr_nova@mkultra.monster
 * ActivityPub actor, collections, notes and inbox for the cmdr_nova account.
 * The classic HTML profile and post pages are retired: a browser on any of
 * these URLs is sent to the VAAK page instead (/vaak/users/cmdr_nova,
 * /vaak/@cmdr_nova/{id}), the same as every other account (ap-user.php).
 */
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
require_once __DIR__ . '/ap-csp.php';
ap_csp_send_headers('app');

const CMDR_ACTOR_ID = 'https://mkultra.monster/users/cmdr_nova';
const CMDR_PUB = '/etc/mkultra/ap-inbox/cmdr_nova_public.pem';

require_once __DIR__ . '/ap-public-doc.php';
if (ap_public_doc_respond_early()) {
    exit;
}

require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-asks.php';
require_once __DIR__ . '/ap-collections.php';
require_once __DIR__ . '/ap-import-export.php'; // alsoKnownAs / movedTo on actor doc
require_once __DIR__ . '/ap-link-preview.php';
require_once __DIR__ . '/ap-featured.php'; // Profile Featured accounts tab
require_once __DIR__ . '/ap-sl-link.php';
require_once __DIR__ . '/ap-wow-link.php';
require_once __DIR__ . '/ap-feeds.php';
// Federation documents read Bluesky crosspost links and counts through
// function_exists() checks, so ap-bsky.php stays loaded for them.
require_once __DIR__ . '/ap-bsky.php';

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';
if ($path === '/@cmdr_nova') {
    $path = '/users/cmdr_nova';
}

$pem = is_file(CMDR_PUB) ? file_get_contents(CMDR_PUB) : false;
if (!is_string($pem) || $pem === '') {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"error":"actor key unavailable"}';
    exit;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
// Prefer HTML for normal browser navigations. Only serve ActivityPub JSON when
// explicitly asked (activity+json / ld+json AS profile). Do NOT treat bare
// application/json as AP — browsers/extensions often send that and then show
// a "Pretty-print" JSON view instead of the public profile HTML.
$wantsAp = ap_cmdr_wants_activitypub($accept);

// Bare /users/cmdr_nova and /@cmdr_nova HTML → on-VAAK profile (Caddy sends this
// file directly). ActivityPub JSON stays here. Notes/inbox/feeds stay here.
require_once __DIR__ . '/ap-vaak-profile-route.php';
if (
    !$wantsAp
    && ($method === 'GET' || $method === 'HEAD')
    && ($path === '/users/cmdr_nova' || $path === '/users/cmdr_nova/')
    && function_exists('ap_vaak_pretty_profile_key_from_request')
    && ap_vaak_pretty_profile_key_from_request() === 'cmdr_nova'
) {
    ap_vaak_boot_pretty_profile('cmdr_nova');
}

if (preg_match('#^/users/cmdr_nova/inbox$#', $path)) {
    if ($method !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo '{"error":"Method not allowed"}';
        exit;
    }
    require __DIR__ . '/ap-inbox.php';
    exit;
}

if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

if ($path === '/users/cmdr_nova/feed.xml' || $path === '/users/cmdr_nova/feed.atom') {
    $profile = function_exists('ap_profile_get') ? ap_profile_get('cmdr_nova') : [];
    ap_feed_render('cmdr_nova', (string) ($profile['name'] ?? '@cmdr_nova'), str_ends_with($path, '.atom') ? 'atom' : 'rss');
    exit;
}

if (!$wantsAp && strtolower((string) ($_GET['format'] ?? '')) === 'jekyll') {
    $slug = trim((string) ($_GET['post'] ?? ''));
    $post = $slug !== '' ? ap_blog_post_get('cmdr_nova', $slug, true) : null;
    if (!is_array($post)) {
        http_response_code(404);
        exit('Blog post not found');
    }
    $yaml = static function (string $value): string {
        return '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', '\\n'], $value) . '"';
    };
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9_-]+/i', '-', $slug) . '.md"');
    echo "---\nlayout: post\ntitle: " . $yaml((string) ($post['title'] ?? ''))
        . "\ncategory: " . $yaml((string) ($post['category'] ?? ''))
        . "\ntags: [" . implode(', ', array_map($yaml, (array) ($post['tags'] ?? []))) . "]\ndate: "
        . $yaml((string) ($post['published_at'] ?? $post['created_at'] ?? '')) . "\n---\n\n"
        . (string) ($post['body_markdown'] ?? '');
    exit;
}

if (preg_match('#^/users/cmdr_nova/(outbox|followers|following)$#', $path, $m)) {
    $col = $m[1];

    // Classic HTML followers / following / outbox pages are deprecated.
    if (!$wantsAp) {
        ap_vaak_redirect_classic_profile('cmdr_nova');
    }

    // Same paged collections as every other account (ap_actor_collection_doc).
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : ($col === 'outbox' ? 1 : 0);
    $doc = ap_actor_collection_doc('cmdr_nova', CMDR_ACTOR_ID, $col, $page);
    ap_cmdr_json($doc, $accept);
    exit;
}

// Mastodon-style pinned posts (featured collection of Notes)
if ($path === '/users/cmdr_nova/collections/featured' || $path === '/users/cmdr_nova/featured') {
    $cacheId = CMDR_ACTOR_ID . '/collections/featured';
    if (ap_public_doc_respond_if_cached($cacheId, $accept)) {
        exit;
    }
    $items = ap_masto_featured_note_ids('cmdr_nova');
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $cacheId,
        'type' => 'OrderedCollection',
        'totalItems' => count($items),
        'orderedItems' => $items,
    ];
    ap_public_doc_emit($doc, $accept, $cacheId, true);
    exit;
}

// Featured collections list (discoverable locals) — AS2 OrderedCollection
if ($path === '/users/cmdr_nova/featuredCollections') {
    $items = [];
    foreach (ap_collections_list_local(false, CMDR_ACTOR_ID) as $c) {
        if (empty($c['discoverable'])) {
            continue;
        }
        $items[] = (string) ($c['object_id'] ?? ap_collection_object_id((int) $c['id'], CMDR_ACTOR_ID));
        if (count($items) >= 40) {
            break;
        }
    }
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => CMDR_ACTOR_ID . '/featuredCollections',
        'type' => 'OrderedCollection',
        'totalItems' => count($items),
        'orderedItems' => $items,
    ];
    ap_cmdr_json($doc, $accept);
    exit;
}

// Single collection: HTML page or AS2 FeaturedCollection-ish doc
if (preg_match('#^/users/cmdr_nova/collections/(\d+)$#', $path, $cm)) {
    $cid = (int) $cm[1];
    $coll = ap_collection_by_id($cid);
    $collOwner = is_array($coll) ? rtrim((string) ($coll['owner_actor_id'] ?? ''), '/') : '';
    if (!$wantsAp) {
        // The classic collection page is retired; browsers get the profile.
        ap_vaak_redirect_classic_profile('cmdr_nova');
    }
    if (!$coll || (int) ($coll['local'] ?? 0) !== 1 || $collOwner !== rtrim(CMDR_ACTOR_ID, '/')) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo '{"error":"Collection not found"}';
        exit;
    }
    $members = ap_collection_items($cid, 'accepted');
    if ($wantsAp) {
        $ordered = [];
        foreach ($members as $i => $mem) {
            $aid = (string) ($mem['actor_id'] ?? '');
            if ($aid === '') {
                continue;
            }
            $ordered[] = [
                'id' => CMDR_ACTOR_ID . '/collections/' . $cid . '/items/' . (int) ($mem['id'] ?? ($i + 1)),
                'type' => 'FeaturedItem',
                'featuredObject' => $aid,
                'featuredObjectType' => 'Person',
                'published' => (string) ($mem['added_at'] ?? $coll['created_at'] ?? ''),
            ];
        }
        $doc = [
            '@context' => [
                'https://www.w3.org/ns/activitystreams',
                'https://w3id.org/fep/7aa9',
                [
                    'Hashtag' => 'as:Hashtag',
                    'sensitive' => 'as:sensitive',
                    'discoverable' => 'https://joinmastodon.org/ns#discoverable',
                    'FeaturedCollection' => 'https://w3id.org/fep/7aa9#FeaturedCollection',
                    'FeaturedItem' => 'https://w3id.org/fep/7aa9#FeaturedItem',
                    'featuredObject' => ['@id' => 'https://w3id.org/fep/7aa9#featuredObject', '@type' => '@id'],
                    'featuredObjectType' => 'https://w3id.org/fep/7aa9#featuredObjectType',
                ],
            ],
            'type' => 'FeaturedCollection',
            'id' => (string) ($coll['object_id'] ?? ap_collection_object_id($cid)),
            'name' => (string) ($coll['name'] ?? ''),
            'summary' => (string) ($coll['description'] ?? ''),
            'attributedTo' => CMDR_ACTOR_ID,
            'sensitive' => !empty($coll['sensitive']),
            'discoverable' => !empty($coll['discoverable']),
            'url' => (string) ($coll['html_url'] ?? ap_collection_html_url($cid)),
            'totalItems' => count($ordered),
            'orderedItems' => $ordered,
            'published' => (string) ($coll['created_at'] ?? ''),
            'updated' => (string) ($coll['updated_at'] ?? ''),
        ];
        if (!empty($coll['tag_name'])) {
            $doc['topic'] = [
                'type' => 'Hashtag',
                'name' => '#' . ltrim((string) $coll['tag_name'], '#'),
            ];
        }
        ap_cmdr_json($doc, $accept);
        exit;
    }
    exit;
}

// Public stats for homepage hero hydration
if ($path === '/users/cmdr_nova/stats') {
    // Homepage hydration only needs a tiny aggregate payload. Keep it briefly
    // cached so visitors do not each rebuild AP + Bluesky counts.
    $statsCache = sys_get_temp_dir() . '/vaak-cmdr-nova-stats.json';
    if (is_file($statsCache) && (time() - (int) @filemtime($statsCache)) < 45) {
        $cachedStats = @file_get_contents($statsCache);
        if (is_string($cachedStats) && $cachedStats !== '') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: public, max-age=30, stale-while-revalidate=120');
            echo $cachedStats;
            exit;
        }
    }
    $site = ap_site_content_counts();
    $compose = ap_compose_post_count();
    $apFollowers = count(ap_followers_list(CMDR_ACTOR_ID));
    $apFollowing = count(ap_following_list(CMDR_ACTOR_ID));
    $combined = function_exists('ap_profile_combined_follow_counts')
        ? ap_profile_combined_follow_counts('cmdr_nova', $apFollowers, $apFollowing, false)
        : [
            'followers' => $apFollowers,
            'following' => $apFollowing,
            'ap_followers' => $apFollowers,
            'ap_following' => $apFollowing,
            'bsky_followers' => 0,
            'bsky_following' => 0,
            'bsky_handle' => (function_exists('ap_profile_bsky_handle') ? ap_profile_bsky_handle('cmdr_nova') : null),
        ];
    $statsJson = json_encode([
        'posts' => ap_public_post_count(),
        'blog_posts' => (int) $site['blog_posts'],
        'notes' => (int) $site['notes'],
        'compose' => $compose,
        // Combined AP + connected Bluesky totals (HTML profile / homepage).
        'followers' => (int) $combined['followers'],
        'following' => (int) $combined['following'],
        'ap_followers' => (int) ($combined['ap_followers'] ?? $apFollowers),
        'ap_following' => (int) ($combined['ap_following'] ?? $apFollowing),
        'bsky_followers' => (int) ($combined['bsky_followers'] ?? 0),
        'bsky_following' => (int) ($combined['bsky_following'] ?? 0),
        'bsky_handle' => $combined['bsky_handle'] ?? null,
    ], JSON_UNESCAPED_SLASHES);
    if (is_string($statsJson)) {
        @file_put_contents($statsCache, $statsJson, LOCK_EX);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=30, stale-while-revalidate=120');
    echo is_string($statsJson) ? $statsJson : '{}';
    exit;
}

// FEP-044f QuoteAuthorization stamps
if (preg_match('#^/users/cmdr_nova/quote_auth/([a-f0-9]+)$#', $path, $qm)) {
    $stampId = CMDR_ACTOR_ID . '/quote_auth/' . $qm[1];
    $row = ap_quote_auth_get($stampId);
    if (!$row) {
        http_response_code(404);
        header('Content-Type: application/activity+json');
        echo '{"error":"Not found"}';
        exit;
    }
    ap_cmdr_json(ap_quote_auth_document($row), $accept !== '' ? $accept : 'application/activity+json');
    exit;
}

// Public Announce activities (boosts) — remotes fetch these after inbox delivery
if (preg_match('#^/users/cmdr_nova/announces/([a-f0-9]+)$#', $path, $am)) {
    $announceId = CMDR_ACTOR_ID . '/announces/' . $am[1];
    $row = function_exists('ap_masto_reblog_row_by_announce_id')
        ? ap_masto_reblog_row_by_announce_id($announceId)
        : null;
    $activity = is_array($row) && function_exists('ap_masto_announce_activity_from_row')
        ? ap_masto_announce_activity_from_row($row)
        : null;
    if ($activity === null) {
        http_response_code(404);
        header('Content-Type: application/activity+json');
        echo '{"error":"Not found"}';
        exit;
    }
    ap_cmdr_json($activity, $accept !== '' ? $accept : 'application/activity+json');
    exit;
}

// Replies collection of a public note (Mastodon thread backfill)
if (preg_match('#^/users/cmdr_nova/notes/([a-f0-9]+)/replies$#', $path, $rm)) {
    if (!$wantsAp) {
        ap_vaak_redirect_classic_note('cmdr_nova', $rm[1]);
    }
    ap_public_doc_serve_note_replies(CMDR_ACTOR_ID . '/notes/' . $rm[1], $accept);
    exit;
}

// Individual Note / Create objects (shared links from Ice Cubes / Mastodon quotes)
if (preg_match('#^/users/cmdr_nova/(notes|creates)/([a-f0-9]+)$#', $path, $nm)) {
    $kind = $nm[1];
    $hex = $nm[2];
    $objectId = CMDR_ACTOR_ID . '/' . $kind . '/' . $hex;
    if (!$wantsAp && $kind === 'notes') {
        // Classic HTML post page is retired; the VAAK permalink replaces it.
        ap_vaak_redirect_classic_note('cmdr_nova', $hex);
    }
    if ($wantsAp && ap_public_doc_respond_if_cached($objectId, $accept)) {
        exit;
    }
    $row = null;
    if ($kind === 'notes') {
        $st = ap_db()->prepare('SELECT * FROM outbox_notes WHERE id = ?');
        $st->execute([$objectId]);
        $row = $st->fetch();
    } else {
        $st = ap_db()->prepare('SELECT * FROM outbox_notes WHERE create_id = ?');
        $st->execute([$objectId]);
        $row = $st->fetch();
    }
    if (!$row) {
        if (!$wantsAp) {
            ap_vaak_classic_not_found();
        }
        http_response_code(404);
        header('Content-Type: application/activity+json');
        echo '{"error":"Not found"}';
        exit;
    }
    if (!$wantsAp) {
        // A Create id: send the browser to the note it wraps.
        $createdNote = ap_vaak_local_note_hex_for(CMDR_ACTOR_ID, (string) ($row['id'] ?? ''));
        if ($createdNote === null) {
            ap_vaak_classic_not_found();
        }
        ap_vaak_redirect_classic_note('cmdr_nova', $createdNote);
    }
    $create = json_decode((string) ($row['raw_create_json'] ?? ''), true);
    if (!is_array($create)) {
        http_response_code(500);
        echo '{"error":"Corrupt note"}';
        exit;
    }
    if ($kind === 'notes') {
        $note = $create['object'] ?? null;
        if (!is_array($note)) {
            http_response_code(404);
            echo '{"error":"Not found"}';
            exit;
        }
        $askContext = function_exists('ap_ask_answer_for_note')
            ? ap_ask_answer_for_note((string) ($row['id'] ?? $objectId)) : null;
        if (is_array($askContext) && function_exists('ap_ask_representation_html')) {
            $askQuestion = trim((string) ($askContext['question'] ?? ''));
            $askerActor = rtrim(trim((string) ($askContext['asker_actor'] ?? '')), '/');
            if ($askQuestion !== '' && $askerActor !== '') {
                $oldRep = '';
                foreach ((array) ($note['tag'] ?? []) as $tag) {
                    if (is_array($tag) && ($tag['type'] ?? '') === 'AskQuestion') {
                        $oldRep = (string) ($tag['representation'] ?? '');
                        break;
                    }
                }
                $rep = ap_ask_representation_html((string) ($row['id'] ?? $objectId), $askQuestion, $askerActor);
                $visible = (string) ($note['content'] ?? '');
                if ($oldRep !== '') $visible = str_replace($oldRep, '', $visible);
                $note['content'] = $rep . ltrim($visible);
                foreach ((array) ($note['tag'] ?? []) as $index => $tag) {
                    if (is_array($tag) && ($tag['type'] ?? '') === 'AskQuestion') {
                        $note['tag'][$index]['representation'] = $rep;
                    }
                }
            }
        }
        // Standalone Note: quote policy + top-level @context only (no nested ctx)
        $note = ap_note_with_interaction_counts($note);
        $note = ap_note_ensure_quote_policy($note);
        $note = ap_as2_ensure_top_context($note);
        $shared = ap_public_doc_is_shared_visibility((string) ($row['visibility'] ?? 'public'));
        ap_public_doc_emit($note, $accept, $objectId, $shared);
    } else {
        // Create: context only on the activity; object must not nest @context
        // (nested @context made Bridgy Fed see content/published/url as arrays)
        $create = ap_create_finalize($create);
        $shared = ap_public_doc_is_shared_visibility((string) ($row['visibility'] ?? 'public'));
        ap_public_doc_emit($create, $accept, $objectId, $shared);
    }
    exit;
}

if ($path !== '/users/cmdr_nova') {
    if (!$wantsAp) {
        ap_vaak_classic_not_found();
    }
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Not found"}';
    exit;
}

if (!$wantsAp) {
    // Classic HTML profile is deprecated; the in-app profile is public.
    ap_vaak_redirect_classic_profile('cmdr_nova');
}

if (ap_public_doc_respond_if_cached(CMDR_ACTOR_ID, $accept)) {
    exit;
}
$actor = ap_cmdr_actor_document($pem);
ap_public_doc_emit($actor, $accept, CMDR_ACTOR_ID, true);
exit;

/**
 * True when the client explicitly wants ActivityPub JSON.
 * Browser navigations (Accept: text/html,…) get HTML even if application/json
 * also appears in the Accept list.
 *
 * Important: Bridgy Fed sends
 *   Accept: application/activity+json, …, text/html; charset=utf-8; q=0.5
 * q may appear after other parameters — parse the whole media-range, not just
 * ";q=" immediately after the type (that bug made HTML look like q=1.0).
 */
function ap_cmdr_wants_activitypub(string $accept): bool
{
    $accept = strtolower(trim($accept));
    if ($accept === '') {
        return false;
    }

    $score = static function (string $haystack, string $type): float {
        $best = -1.0;
        foreach (explode(',', $haystack) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // media-type is before the first ";"
            $semi = strpos($part, ';');
            $media = trim($semi === false ? $part : substr($part, 0, $semi));
            if ($media !== $type) {
                continue;
            }
            $q = 1.0;
            if (preg_match('/(?:^|;)\s*q\s*=\s*([0-9.]+)/', $part, $m)) {
                $q = (float) $m[1];
            }
            if ($q > $best) {
                $best = $q;
            }
        }
        return $best;
    };

    $htmlQ = $score($accept, 'text/html');
    $xhtmlQ = $score($accept, 'application/xhtml+xml');
    $browserQ = max($htmlQ, $xhtmlQ);

    $activityQ = $score($accept, 'application/activity+json');
    $ldQ = -1.0;
    // Prefer ld+json only when the AS profile is present, or when HTML isn't.
    if (str_contains($accept, 'application/ld+json') && str_contains($accept, 'activitystreams')) {
        $ldQ = $score($accept, 'application/ld+json');
    } elseif (str_contains($accept, 'application/ld+json') && $browserQ < 0) {
        $ldQ = $score($accept, 'application/ld+json');
    }
    $apQ = max($activityQ, $ldQ);

    if ($apQ < 0 && $browserQ < 0) {
        // No explicit preference — default HTML for GETs from unknown clients
        return false;
    }
    if ($apQ < 0) {
        return false;
    }
    if ($browserQ < 0) {
        return true;
    }
    // Prefer higher q. On a tie, prefer AP if activity+json is present without
    // an explicit html q-boost (Bridgy: activity+json q=1 vs html q=0.5).
    return $apQ > $browserQ;
}

function ap_cmdr_json(array $doc, string $accept): void
{
    if (str_contains($accept, 'application/activity+json')) {
        header('Content-Type: application/activity+json; charset=utf-8');
    } else {
        header('Content-Type: application/ld+json; profile="https://www.w3.org/ns/activitystreams"; charset=utf-8');
    }
    // Avoid sticky caches flipping HTML↔JSON for the same URL
    header('Cache-Control: no-cache, max-age=0, must-revalidate');
    header('Vary: Accept');
    echo json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
