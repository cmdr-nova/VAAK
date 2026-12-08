<?php
/**
 * WebFinger for mkultra.monster.
 * Local: any active ap_users username @ mkultra.monster.
 * Everything else (including val3r1e@mkultra.monster) → Bridgy Fed.
 */
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

require_once __DIR__ . '/ap-public-doc.php';

$resource = (string) ($_GET['resource'] ?? '');
$resource = trim(rawurldecode($resource));
$norm = strtolower($resource);
$wfCacheKey = 'vaak:webfinger:v2:' . hash('sha256', $norm);
$wfCached = ap_redis_json_get($wfCacheKey);
if (is_array($wfCached) && isset($wfCached['subject'], $wfCached['links'])) {
    ap_webfinger_emit($wfCached);
    exit;
}

require_once __DIR__ . '/ap-db.php';

$username = null;

// acct:user@mkultra.monster. The old mask host is accepted as input.
// The subject and actor URL stay on mkultra.monster.
// cmdr-nova is an input alias for cmdr_nova.
if (preg_match('/^acct:([a-z0-9_-]+)@(?:mkultra\.monster|vaak\.monster|www\.vaak\.monster)$/i', $norm, $m)) {
    $candidate = str_replace('-', '_', $m[1]);
    if ($candidate === 'cmdr_nova' || preg_match('/^[a-z][a-z0-9_]{1,29}$/', $candidate)) {
        $username = $candidate;
    }
}

// https://mkultra.monster/users/{user} or /@{user}
if ($username === null) {
    if (preg_match('#^https://mkultra\.monster/(?:vaak/)?users/([a-zA-Z][a-zA-Z0-9_]{1,29})/?$#', $resource, $m)
        || preg_match('#^https://mkultra\.monster/@([a-zA-Z][a-zA-Z0-9_]{1,29})/?$#', $resource, $m)
        || preg_match('#^https://(?:www\.)?vaak\.monster/(?:vaak/)?users/([a-zA-Z][a-zA-Z0-9_]{1,29})/?$#', $resource, $m)
    ) {
        $username = strtolower($m[1]);
    }
}

$localUser = null;
if ($username !== null) {
    // cmdr_nova always local even if row missing mid-migrate
    if ($username === 'cmdr_nova') {
        $localUser = ['username' => 'cmdr_nova', 'actor_key' => 'cmdr_nova'];
        try {
            $row = ap_local_user_by_username('cmdr_nova');
            if ($row !== null) {
                $localUser = $row;
            }
        } catch (Throwable $e) {
            // keep stub
        }
    } else {
        try {
            $localUser = ap_local_user_by_username($username);
        } catch (Throwable $e) {
            $localUser = null;
        }
    }
}

// A banned local account still resolves to its own (suspended) actor so
// remote servers show it as banned instead of following the Bridgy fallback.
if ($localUser === null && $username !== null && function_exists('ap_local_banned_user_by_username')) {
    $localUser = ap_local_banned_user_by_username($username);
}

if ($localUser === null) {
    $q = $resource !== '' ? ('?resource=' . rawurlencode($resource)) : '';
    header('Location: https://fed.brid.gy/.well-known/webfinger' . $q, true, 302);
    exit;
}

$actorKey = (string) ($localUser['actor_key'] ?? $username);
$actor = 'https://mkultra.monster/users/' . rawurlencode($actorKey);
$subject = 'acct:' . $actorKey . '@mkultra.monster';
$aliases = [
    $actor,
    'https://mkultra.monster/@' . rawurlencode($actorKey),
];
$jrd = [
    'subject' => $subject,
    'aliases' => $aliases,
    'links' => [
        [
            'rel' => 'http://webfinger.net/rel/profile-page',
            'type' => 'text/html',
            'href' => $actor,
        ],
        [
            'rel' => 'self',
            'type' => 'application/activity+json',
            'href' => $actor,
        ],
        [
            'rel' => 'self',
            'type' => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
            'href' => $actor,
        ],
        // Remote follow / interact: other servers send their users here
        // (Mastodon's OStatus subscribe template, still how it does remote follow).
        [
            'rel' => 'http://ostatus.org/schema/1.0/subscribe',
            'template' => 'https://mkultra.monster/authorize_interaction?uri={uri}',
        ],
    ],
];

ap_redis_json_set($wfCacheKey, $jrd, 300);

ap_webfinger_emit($jrd);

function ap_webfinger_emit(array $jrd): void
{
    header('Access-Control-Allow-Origin: *');
    $body = json_encode($jrd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($body) || $body === '') {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":"encode failed"}';
        return;
    }
    ap_public_doc_conditional_headers($body, 'application/jrd+json; charset=utf-8', 60);
}
