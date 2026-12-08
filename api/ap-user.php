<?php
/**
 * Multi-user ActivityPub front controller — /users/{username} and /@{username}.
 * cmdr_nova delegates to ap-cmdr-nova.php. Every account gets the AS2 Person,
 * collections and notes here. The classic HTML profile and post pages are
 * retired: a browser on any of these URLs is sent to the VAAK page instead
 * (/vaak/users/{key}, /vaak/@{key}/{id}).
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

require_once __DIR__ . '/ap-public-doc.php';
if (ap_public_doc_respond_early()) {
    exit;
}

require_once __DIR__ . '/ap-db.php';
require_once __DIR__ . '/ap-auth.php';
require_once __DIR__ . '/ap-import-export.php'; // alsoKnownAs / movedTo on multi-user actor docs
require_once __DIR__ . '/ap-sl-link.php';
require_once __DIR__ . '/ap-wow-link.php';
require_once __DIR__ . '/ap-featured.php';
require_once __DIR__ . '/ap-feeds.php';
require_once __DIR__ . '/ap-masto-entities.php';
require_once __DIR__ . '/ap-asks.php';
// Federation documents read Bluesky crosspost links and counts through
// function_exists() checks, so ap-bsky.php stays loaded for them.
require_once __DIR__ . '/ap-bsky.php';
require_once __DIR__ . '/ap-banned-account.php';

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/') ?: '/';

$username = '';
$sub = '';
if (preg_match('#^/@([a-zA-Z][a-zA-Z0-9_]{1,29})(?:/(.*))?$#', $path, $m)) {
    $username = strtolower($m[1]);
    $sub = isset($m[2]) ? trim((string) $m[2], '/') : '';
    $path = '/users/' . $username . ($sub !== '' ? '/' . $sub : '');
} elseif (preg_match('#^/users/([a-zA-Z][a-zA-Z0-9_]{1,29})(?:/(.*))?$#', $path, $m)) {
    $username = strtolower($m[1]);
    $sub = isset($m[2]) ? trim((string) $m[2], '/') : '';
}

if ($username === '') {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Not found"}';
    exit;
}

// Banned local accounts: every public route says "banned" and nothing else
// (no profile, posts, collections or feeds). Runs before any cache.
if ($username !== 'cmdr_nova') {
    $bannedUser = ap_local_banned_user_by_username($username);
    if ($bannedUser !== null) {
        ap_user_serve_banned($bannedUser, $sub);
        exit;
    }
}

// Bare /users/{key} and /@{key} HTML is the on-VAAK profile (guest when logged out).
// ActivityPub JSON stays on this URL when Accept prefers activity+json / ld+json.
require_once __DIR__ . '/ap-vaak-profile-route.php';
$acceptEarly = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
$wantsApEarly = function_exists('ap_user_wants_activitypub')
    ? ap_user_wants_activitypub($acceptEarly)
    : (str_contains($acceptEarly, 'application/activity+json') || str_contains($acceptEarly, 'application/ld+json'));
if ($sub === '' && !$wantsApEarly && function_exists('ap_vaak_pretty_profile_key_from_request')) {
    $prettyKey = ap_vaak_pretty_profile_key_from_request();
    if ($prettyKey !== null && $prettyKey === strtolower($username)) {
        ap_vaak_boot_pretty_profile($prettyKey);
    }
}

// Preserve rich cmdr_nova behavior
if ($username === 'cmdr_nova') {
    $_SERVER['REQUEST_URI'] = '/users/cmdr_nova' . ($sub !== '' ? '/' . $sub : '')
        . (isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== ''
            ? ('?' . $_SERVER['QUERY_STRING']) : '');
    require __DIR__ . '/ap-cmdr-nova.php';
    exit;
}

$methodEarly = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($methodEarly === 'GET' || $methodEarly === 'HEAD') {
    $actorUrl = ap_public_doc_local_actor_id($username);
    if ($sub === '' && $wantsApEarly && ap_public_doc_respond_if_cached($actorUrl, $acceptEarly)) {
        exit;
    }
    if (($sub === 'collections/featured' || $sub === 'featured')
        && ap_public_doc_respond_if_cached($actorUrl . '/collections/featured', $acceptEarly)) {
        exit;
    }
    if ($wantsApEarly && preg_match('#^(notes|creates)/([a-f0-9]+)$#', $sub, $earlyNote)) {
        $earlyId = $actorUrl . '/' . $earlyNote[1] . '/' . $earlyNote[2];
        if (ap_public_doc_respond_if_cached($earlyId, $acceptEarly)) {
            exit;
        }
    }
}

$user = ap_local_user_by_username($username);
if ($user === null) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Not found"}';
    exit;
}

$actorKey = (string) $user['actor_key'];
$actorId = rtrim((string) $user['actor_id'], '/');
if ($actorId === '') {
    $actorId = 'https://mkultra.monster/users/' . rawurlencode($actorKey);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
$wantsAp = ap_user_wants_activitypub($accept);

// Personal inbox
if ($sub === 'inbox') {
    if ($method !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        echo '{"error":"Method not allowed"}';
        exit;
    }
    ap_request_actor_set($actorKey);
    if (!defined('AP_INBOX_LIB_ONLY')) {
        // ap-inbox.php runs main on include; actor already set
        require __DIR__ . '/ap-inbox.php';
    }
    exit;
}

if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

// Dereferenceable FEP-044f QuoteAuthorization stamps for invitee accounts.
if (preg_match('#^quote_auth/([a-f0-9]+)$#', $sub, $qm)) {
    $stampId = $actorId . '/quote_auth/' . $qm[1];
    $stamp = function_exists('ap_quote_auth_get') ? ap_quote_auth_get($stampId) : null;
    if (!is_array($stamp)) {
        http_response_code(404);
        header('Content-Type: application/activity+json; charset=utf-8');
        echo '{"error":"Not found"}';
        exit;
    }
    ap_user_json(ap_quote_auth_document($stamp), $accept);
    exit;
}

if ($sub === 'feed.xml' || $sub === 'feed.atom') {
    $feedProfile = function_exists('ap_profile_get') ? ap_profile_get($actorKey) : [];
    ap_feed_render($actorKey, (string) ($feedProfile['name'] ?? ('@' . $actorKey)), $sub === 'feed.atom' ? 'atom' : 'rss');
    exit;
}

$paths = ap_actor_key_paths($actorKey);
$pem = is_file($paths['public']) ? file_get_contents($paths['public']) : false;
if (!is_string($pem) || $pem === '') {
    // Best-effort create on first fetch (dir must be writable)
    $ens = ap_actor_ensure_keypair($actorKey);
    if (!empty($ens['ok'])) {
        $pem = is_file($paths['public']) ? file_get_contents($paths['public']) : false;
    }
}
if (!is_string($pem) || $pem === '') {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"error":"actor key unavailable"}';
    exit;
}

// Collections
if (in_array($sub, ['outbox', 'followers', 'following'], true)) {
    if ($wantsAp) {
        ap_user_serve_collection_as2($actorKey, $actorId, $sub, $accept);
    } else {
        // Classic HTML collection pages are deprecated.
        ap_vaak_redirect_classic_profile($actorKey);
    }
    exit;
}

// Featured pins, scoped to this actor and public/unlisted discovery.
if ($sub === 'collections/featured' || $sub === 'featured') {
    $cacheId = ap_public_doc_local_actor_id($actorKey) . '/collections/featured';
    if (ap_public_doc_respond_if_cached($cacheId, $accept)) {
        exit;
    }
    $items = ap_masto_featured_note_ids($actorKey);
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $actorId . '/collections/featured',
        'type' => 'OrderedCollection',
        'totalItems' => count($items),
        'orderedItems' => $items,
    ];
    ap_public_doc_emit($doc, $accept, $cacheId, true);
    exit;
}

// Discoverable curated Collections (starter packs) for this local user
if ($sub === 'featuredCollections') {
    require_once __DIR__ . '/ap-collections.php';
    $items = [];
    foreach (ap_collections_list_local(false, $actorId) as $c) {
        if (empty($c['discoverable'])) {
            continue;
        }
        $items[] = (string) ($c['object_id'] ?? ap_collection_object_id((int) $c['id'], $actorId));
        if (count($items) >= 40) {
            break;
        }
    }
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $actorId . '/featuredCollections',
        'type' => 'OrderedCollection',
        'totalItems' => count($items),
        'orderedItems' => $items,
    ];
    ap_user_json($doc, $accept);
    exit;
}

if (preg_match('#^collections/(\d+)$#', $sub, $cm)) {
    require_once __DIR__ . '/ap-collections.php';
    $cid = (int) $cm[1];
    $coll = ap_collection_by_id($cid);
    $collOwner = is_array($coll) ? rtrim((string) ($coll['owner_actor_id'] ?? ''), '/') : '';
    if (!$wantsAp) {
        // The classic collection page is retired; browsers get the profile.
        ap_vaak_redirect_classic_profile($actorKey);
    }
    if (!$coll || (int) ($coll['local'] ?? 0) !== 1 || $collOwner !== rtrim($actorId, '/')) {
        http_response_code(404);
        header('Content-Type: application/activity+json');
        echo '{"error":"Collection not found"}';
        exit;
    }
    $members = ap_collection_items($cid, 'accepted');
    $ordered = [];
    foreach ($members as $i => $mem) {
        $aid = (string) ($mem['actor_id'] ?? '');
        if ($aid === '') {
            continue;
        }
        $ordered[] = [
            'id' => $actorId . '/collections/' . $cid . '/items/' . (int) ($mem['id'] ?? ($i + 1)),
            'type' => 'Relationship',
            'object' => $aid,
        ];
    }
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => (string) ($coll['object_id'] ?? ap_collection_object_id($cid, $actorId)),
        'type' => 'OrderedCollection',
        'name' => (string) ($coll['name'] ?? 'Collection'),
        'summary' => (string) ($coll['description'] ?? ''),
        'attributedTo' => $actorId,
        'url' => (string) ($coll['html_url'] ?? ap_collection_html_url($cid, $actorId)),
        'totalItems' => count($ordered),
        'orderedItems' => $ordered,
    ];
    ap_user_json($doc, $accept);
    exit;
}

// Replies collection of a public note (Mastodon thread backfill)
if (preg_match('#^notes/([a-f0-9]+)/replies$#', $sub, $rm)) {
    if (!$wantsAp) {
        ap_vaak_redirect_classic_note($actorKey, $rm[1]);
    }
    ap_public_doc_serve_note_replies($actorId . '/notes/' . $rm[1], $accept);
    exit;
}

// Individual notes
if (preg_match('#^(notes|creates)/([a-f0-9]+)$#', $sub, $nm)) {
    $kind = $nm[1];
    $objectId = $actorId . '/' . $kind . '/' . $nm[2];
    $noteCacheId = ap_public_doc_local_actor_id($actorKey) . '/' . $kind . '/' . $nm[2];
    if (!$wantsAp && $kind === 'notes') {
        // Classic HTML post page is retired; the VAAK permalink replaces it.
        ap_vaak_redirect_classic_note($actorKey, $nm[2]);
    }
    if ($wantsAp && ap_public_doc_respond_if_cached($noteCacheId, $accept)) {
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
        $createdNote = ap_vaak_local_note_hex_for($actorId, (string) ($row['id'] ?? ''));
        if ($createdNote === null) {
            ap_vaak_classic_not_found();
        }
        ap_vaak_redirect_classic_note($actorKey, $createdNote);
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
        // Answered Asks are stored in the outbox with the answer body;
        // rebuild their Wafrn-compatible context at read time so older
        // notes also expose the asker, handle, and a valid answer link.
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
        $note = ap_note_with_interaction_counts($note);
        if (function_exists('ap_note_ensure_quote_policy')) {
            $note = ap_note_ensure_quote_policy($note);
        }
        if (function_exists('ap_as2_ensure_top_context')) {
            $note = ap_as2_ensure_top_context($note);
        }
        $shared = ap_public_doc_is_shared_visibility((string) ($row['visibility'] ?? 'public'));
        ap_public_doc_emit($note, $accept, $noteCacheId, $shared);
    } else {
        if (function_exists('ap_create_finalize')) {
            $create = ap_create_finalize($create);
        }
        $shared = ap_public_doc_is_shared_visibility((string) ($row['visibility'] ?? 'public'));
        ap_public_doc_emit($create, $accept, $noteCacheId, $shared);
    }
    exit;
}

if ($sub !== '') {
    if (!$wantsAp) {
        ap_vaak_classic_not_found();
    }
    http_response_code(404);
    header('Content-Type: application/json');
    echo '{"error":"Not found"}';
    exit;
}

if ($wantsAp) {
    $actorCacheId = ap_public_doc_local_actor_id($actorKey);
    if (ap_public_doc_respond_if_cached($actorCacheId, $accept)) {
        exit;
    }
    $actor = ap_actor_as2_document($actorKey, $pem);
    ap_public_doc_emit($actor, $accept, $actorCacheId, true);
    exit;
}

// Classic HTML profile is deprecated; the in-app profile is public.
ap_vaak_redirect_classic_profile($actorKey);

/* ----------------- helpers ----------------- */

function ap_user_wants_activitypub(string $accept): bool
{
    $accept = strtolower(trim($accept));
    if ($accept === '') {
        return false;
    }
    $hasHtml = str_contains($accept, 'text/html');
    $bestAp = -1.0;
    $bestHtml = -1.0;
    foreach (explode(',', $accept) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $semi = strpos($part, ';');
        $media = trim($semi === false ? $part : substr($part, 0, $semi));
        $q = 1.0;
        if (preg_match('/(?:^|;)\s*q\s*=\s*([0-9.]+)/', $part, $m)) {
            $q = (float) $m[1];
        }
        if ($media === 'text/html') {
            $bestHtml = max($bestHtml, $q);
            continue;
        }
        if ($media === 'application/activity+json'
            || $media === 'application/ld+json'
            || str_starts_with($media, 'application/ld+json')) {
            $bestAp = max($bestAp, $q);
        }
    }
    if ($bestAp < 0) {
        return false;
    }
    if ($hasHtml && $bestHtml >= $bestAp) {
        return false;
    }
    return $bestAp > 0;
}

function ap_user_json(array $doc, string $accept): void
{
    if (str_contains($accept, 'application/activity+json')) {
        header('Content-Type: application/activity+json; charset=utf-8');
    } else {
        header('Content-Type: application/ld+json; profile="https://www.w3.org/ns/activitystreams"; charset=utf-8');
    }
    header('Cache-Control: no-cache, max-age=0, must-revalidate');
    header('Vary: Accept');
    echo json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function ap_user_serve_collection_as2(string $actorKey, string $actorId, string $col, string $accept): void
{
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : ($col === 'outbox' ? 1 : 0);
    $doc = ap_actor_collection_doc($actorKey, $actorId, $col, $page);
    ap_user_json($doc, $accept);
}
