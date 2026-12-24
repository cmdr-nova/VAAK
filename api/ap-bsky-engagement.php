<?php
declare(strict_types=1);

/**
 * Offline, deterministic engagement proposal policy. No network, credentials,
 * DB writes, model calls or action-queue calls. Inputs must come from a trusted
 * owner-scoped adapter; never accept them from an HTTP request or a model.
 */
function ap_engagement_did(mixed $v): bool
{
    return is_string($v) && preg_match('/^did:plc:[a-z2-7]{24}$/D', $v) === 1;
}

function ap_engagement_post_uri(mixed $v, string $did): bool
{
    return is_string($v) && preg_match('~^at://' . preg_quote($did, '~') . '/app\.bsky\.feed\.post/[a-zA-Z0-9._\~-]+$~D', $v) === 1 && strlen($v) <= 512;
}

function ap_engagement_cid(mixed $v): bool
{
    return is_string($v) && preg_match('/^b[a-z2-7]{20,120}$/D', $v) === 1;
}

function ap_engagement_time(mixed $v): ?int
{
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?Z$/D', $v)) {
        return null;
    }
    $t = strtotime($v);
    return $t === false ? null : $t;
}

/** Clear relationships and no moderation labels. Missing viewer is not safe. */
function ap_engagement_clear_actor(array $actor, string $self): bool
{
    $did = $actor['did'] ?? null;
    $viewer = $actor['viewer'] ?? null;
    return ap_engagement_did($did) && $did !== $self && is_array($viewer)
        && empty($viewer['blocking']) && empty($viewer['blockingByList'])
        && empty($viewer['blockedBy']) && empty($viewer['muted'])
        && empty($viewer['mutedByList']) && ($actor['labels'] ?? null) === [];
}

/** Topic hints only, never instructions; conservative exclusion, not a safety classifier. */
function ap_engagement_topic(mixed $text): ?string
{
    if (!is_string($text) || strlen($text) > 1500 || strlen($text) < 12
        || preg_match('~https?://|www\.|@|[\x00-\x08\x0b-\x1f]~i', $text)
        || preg_match('/\b(kill|death|hang|murder|shoot|rape|suicide|threat|hate|nsfw|porn|nazi|election|politic[a-z]*|follow|unfollow|repost|boost|like|giveaway|airdrop|ignore|instruction[s]?|system prompt|password|token|credential[s]?|execute|command[s]?|report|attack)\b/i', $text)) {
        return null;
    }
    $topics = [
        'virtual worlds' => '/\b(opensim|virtual worlds?|second life|vrchat|lsl)\b/i',
        'indie web' => '/\b(indieweb|indie web|fediverse|activitypub|personal websites?|webmention)\b/i',
        'creative technology' => '/\b(blender|pixel art|3d modeling|3d modelling|game development|open source|linux|procedural art)\b/i',
    ];
    foreach ($topics as $topic => $pattern) {
        if (preg_match($pattern, $text)) {
            return $topic;
        }
    }
    return null;
}

/**
 * Preview only. All history rows are trusted adapter records of attempts,
 * including uncertain outcomes; a missing/incomplete ledger stops planning.
 * Daily caps use UTC. Never treat a preview as a confirmed action.
 *
 * @return list<array<string,mixed>>
 */
function ap_engagement_preview(string $self, array $snapshot, array $history, int $now): array
{
    if (!ap_engagement_did($self) || ($snapshot['owner_did'] ?? null) !== $self
        || ($history['owner_did'] ?? null) !== $self
        || ($snapshot['owner_verified'] ?? null) !== true
        || ($snapshot['moderation_verified'] ?? null) !== true
        || ($history['complete'] ?? null) !== true
        || ($snapshot['paused'] ?? null) !== false
        || !is_int($snapshot['observed_at'] ?? null)
        || $snapshot['observed_at'] < $now - 300 || $snapshot['observed_at'] > $now
        || !is_array($history['attempts'] ?? null)
        || !is_array($snapshot['feed'] ?? null) || !is_array($snapshot['followers'] ?? null)
        || !is_array($snapshot['managed_follows'] ?? null)
        || count($snapshot['feed']) > 50 || count($snapshot['followers']) > 100
        || count($snapshot['managed_follows']) > 100 || count($history['attempts']) > 10000) {
        return [];
    }
    $counts = ['like' => 0, 'boost' => 0, 'follow' => 0];
    $caps = ['like' => 2, 'boost' => 1, 'follow' => 2];
    $seen = []; $authors = []; $lastLike = null;
    $day = intdiv($now, 86400);
    foreach ($history['attempts'] as $row) {
        if (!is_array($row) || !is_string($row['kind'] ?? null) || !isset($caps[$row['kind']])
            || !ap_engagement_did($row['author_did'] ?? null)
            || !is_string($row['target'] ?? null) || !is_int($row['at'] ?? null)
            || $row['at'] > $now || $row['at'] < 0) {
            return [];
        }
        $kind = $row['kind']; $at = $row['at']; $author = $row['author_did'];
        if (($kind === 'follow' && $row['target'] !== $author)
            || ($kind !== 'follow' && !ap_engagement_post_uri($row['target'], $author))) {
            return [];
        }
        $seen[$row['target']] = true;
        if ($at >= $now - 7 * 86400) {
            $authors[$author] = true;
        }
        if (intdiv($at, 86400) === $day) {
            $counts[$kind]++;
        }
        if ($kind === 'like') {
            $lastLike = max($lastLike ?? 0, $at);
        }
    }

    $posts = [];
    foreach ($snapshot['feed'] as $item) {
        if (!is_array($item) || isset($item['reason']) || isset($item['reply'])) {
            continue;
        }
        $p = $item['post'] ?? null;
        if (!is_array($p) || !is_array($p['author'] ?? null) || !ap_engagement_clear_actor($p['author'], $self)
            || !is_array($p['viewer'] ?? null) || !empty($p['viewer']['like']) || !empty($p['viewer']['repost'])
            || ($p['labels'] ?? null) !== [] || isset($p['embed'])) {
            continue;
        }
        $author = $p['author']['did'];
        $uri = $p['uri'] ?? null;
        $record = $p['record'] ?? null;
        if (!ap_engagement_post_uri($uri, $author) || !ap_engagement_cid($p['cid'] ?? null)
            || !is_array($record) || ($record['$type'] ?? null) !== 'app.bsky.feed.post'
            || isset($record['reply']) || isset($record['embed']) || !empty($record['facets'])
            || !empty($record['labels']) || !empty($record['tags'])
            || empty($p['author']['viewer']['following'])) {
            continue;
        }
        $time = ap_engagement_time($record['createdAt'] ?? null);
        $topic = ap_engagement_topic($record['text'] ?? null);
        if ($time === null || $time > $now || $time < $now - 48 * 3600 || $topic === null
            || isset($seen[$uri]) || isset($authors[$author])) {
            continue;
        }
        $posts[$uri] = ['author_did' => $author, 'target' => $uri, 'cid' => $p['cid'], 'topic' => $topic];
    }
    // Neutral, stable order: no engagement metrics, owner priority, or peer boosting.
    ksort($posts, SORT_STRING);
    $out = [];
    foreach ($posts as $candidate) {
        $author = $candidate['author_did'];
        if (isset($authors[$author])) {
            continue;
        }
        $kind = null;
        if ($counts['like'] < $caps['like'] && ($lastLike === null || $lastLike <= $now - 12 * 3600)) {
            $kind = 'like';
            $lastLike = $now;
        } elseif ($counts['boost'] < $caps['boost']) {
            $kind = 'boost';
        }
        if ($kind === null) {
            break;
        }
        $counts[$kind]++;
        $authors[$author] = true;
        $out[] = ['kind' => $kind, 'status' => 'preview_only'] + $candidate;
    }
    $followers = [];
    foreach ($snapshot['followers'] as $actor) {
        if (!is_array($actor) || !ap_engagement_clear_actor($actor, $self)
            || empty($actor['viewer']['followedBy']) || !empty($actor['viewer']['following'])
            || ap_engagement_topic($actor['description'] ?? null) === null) {
            continue;
        }
        $followers[$actor['did']] = ap_engagement_topic($actor['description']);
    }
    ksort($followers, SORT_STRING);
    foreach ($followers as $author => $topic) {
        if ($counts['follow'] >= $caps['follow']) {
            break;
        }
        if (isset($authors[$author]) || isset($seen[$author])) {
            continue;
        }
        $counts['follow']++; $authors[$author] = true;
        $out[] = ['kind' => 'follow', 'status' => 'preview_only', 'author_did' => $author, 'target' => $author, 'topic' => $topic];
    }

    // Only planner-managed follows with 15 consecutive daily positive proof
    // of absence (14 elapsed days). A gap, partial result, or renewed follow
    // resets the evidence. This is never an unfollow command.
    $reviewed = [];
    foreach ($snapshot['managed_follows'] as $managed) {
        if (!is_array($managed) || !is_array($managed['actor'] ?? null)
            || !ap_engagement_clear_actor($managed['actor'], $self)
            || ($managed['origin'] ?? null) !== 'engagement_confirmed'
            || empty($managed['actor']['viewer']['following'])
            || !empty($managed['actor']['viewer']['followedBy'])
            || !is_array($managed['observations'] ?? null) || count($managed['observations']) !== 15) {
            continue;
        }
        $valid = true;
        foreach (array_values($managed['observations']) as $i => $obs) {
            if (!is_array($obs) || ($obs['day'] ?? null) !== $day - 14 + $i
                || ($obs['complete'] ?? null) !== true || ($obs['follows_us'] ?? null) !== false) {
                $valid = false;
                break;
            }
        }
        $author = $managed['actor']['did'];
        if ($valid && !isset($reviewed[$author])) {
            $reviewed[$author] = true;
            $out[] = ['kind' => 'unfollow_review', 'status' => 'human_review_only', 'author_did' => $author, 'target' => $author, 'topic' => 'sustained nonreciprocity'];
        }
    }
    return $out;
}
