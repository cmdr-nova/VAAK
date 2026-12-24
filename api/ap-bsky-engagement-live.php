<?php
declare(strict_types=1);

/** Trusted CLI-only orchestration; no HTTP route or model entry point. */
require_once __DIR__ . '/ap-bsky-engagement.php';

function ap_engagement_binding(array $config, array $session, int $id): bool
{
    return $id > 0 && $id === ($config['owner_id'] ?? null)
        && ap_engagement_did($config['did'] ?? null)
        && ($session['did'] ?? null) === $config['did']
        && is_string($config['pds'] ?? null)
        && preg_match('~^https://[a-z0-9.-]+$~D', $config['pds']) === 1
        && rtrim((string)($session['pds_host'] ?? ''), '/') === $config['pds'];
}

function ap_engagement_proposal_id(string $owner, array $proposal): string
{
    return hash('sha256', json_encode([$owner, $proposal['kind'], $proposal['target'], $proposal['cid'] ?? null], JSON_THROW_ON_ERROR));
}

function ap_engagement_collection(string $kind): ?string
{
    return ['like' => 'app.bsky.feed.like', 'boost' => 'app.bsky.feed.repost', 'follow' => 'app.bsky.graph.follow'][$kind] ?? null;
}

/** A receipt is valid only if the exact own record and strong subject match. */
function ap_engagement_receipt(array $attempt, string $owner, array $created, array $verified): bool
{
    $kind = $attempt['kind'] ?? '';
    $collection = is_string($kind) ? ap_engagement_collection($kind) : null;
    $key = $attempt['rkey'] ?? null;
    if ($collection === null || !ap_engagement_did($owner) || !is_string($key)
        || !preg_match('/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/D', $key)) return false;
    $uri = 'at://' . $owner . '/' . $collection . '/' . $key;
    $value = $verified['value'] ?? null;
    if (($created['uri'] ?? null) !== $uri || ($verified['uri'] ?? null) !== $uri
        || !ap_engagement_cid($created['cid'] ?? null) || ($created['cid'] ?? null) !== ($verified['cid'] ?? null)
        || !is_array($value) || ($value['$type'] ?? null) !== $collection
        || ($value['createdAt'] ?? null) !== ($attempt['created_at'] ?? null)) return false;
    if ($kind === 'follow') return ($value['subject'] ?? null) === ($attempt['target'] ?? null);
    return ($value['subject']['uri'] ?? null) === ($attempt['target'] ?? null)
        && ($value['subject']['cid'] ?? null) === ($attempt['cid'] ?? null);
}

/** Strictly bounded ledger; never accept state from a request or a remote model. */
function ap_engagement_ledger_valid(array $ledger, string $owner): bool
{
    if (($ledger['version'] ?? null) !== 1 || ($ledger['owner_did'] ?? null) !== $owner
        || !is_array($ledger['attempts'] ?? null) || count($ledger['attempts']) > 10000) return false;
    $seen = [];
    foreach ($ledger['attempts'] as $a) {
        if (!is_array($a) || !is_string($a['kind'] ?? null) || ap_engagement_collection($a['kind']) === null
            || !ap_engagement_did($a['author_did'] ?? null)
            || !is_int($a['at'] ?? null) || $a['at'] < 0 || $a['at'] > time()
            || !is_string($a['target'] ?? null)
            || !in_array($a['state'] ?? null, ['reserved', 'uncertain', 'confirmed'], true)
            || !is_string($a['rkey'] ?? null) || !preg_match('/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/D', $a['rkey'])
            || isset($seen[$a['rkey']])) return false;
        if ($a['kind'] === 'follow' ? $a['target'] !== $a['author_did']
            : (!ap_engagement_post_uri($a['target'], $a['author_did']) || !ap_engagement_cid($a['cid'] ?? null))) return false;
        if (ap_engagement_time($a['created_at'] ?? null) !== $a['at']) return false;
        if (!in_array($a['origin'] ?? 'owner-reviewed engagement', ['owner-reviewed engagement','autonomous'], true)
            || (($a['origin'] ?? null) === 'autonomous' && $a['kind'] === 'follow')) return false;
        if ($a['state'] === 'confirmed' && !ap_engagement_cid($a['receipt_cid'] ?? null)) return false;
        $seen[$a['rkey']] = true;
    }
    return true;
}

/**
 * Deliberately narrow positive statement grammar for unattended engagement.
 * Full-string matches only: no free-form clauses, mentions, quotations, links,
 * emoji, attachments or user supplied instructions. This is not a general
 * semantic safety classifier; anything outside the grammar remains review-only.
 */
function ap_engagement_autonomous_text(mixed $text): bool
{
    if (!is_string($text) || strlen($text) > 140 || ap_engagement_topic($text) === null) return false;
    $topics = '(?:OpenSim|virtual worlds|VRChat|Blender|pixel art|3D modeling|3D modelling|game development|open source|Linux|procedural art|the indie web|indieweb|the fediverse|ActivityPub|webmention|personal websites)';
    return preg_match('/\A(?:I (?:love|enjoy|am learning|am exploring|am working with) '.$topics.'|I am building (?:a virtual world|a virtual world in OpenSim|a personal website|an open source project)|I am (?:making pixel art|learning Blender|building in OpenSim|writing about the indie web)|I made (?:some pixel art|a virtual world|a Blender model|a personal website)|My (?:OpenSim|Blender|Linux|pixel art|open source) project is (?:coming along|making progress|finished|working well))[.!]?\z/iD', $text) === 1;
}

function ap_engagement_autonomous_snapshot(array $snapshot): array
{
    if (!is_array($snapshot['feed'] ?? null) || count($snapshot['feed']) > 50) {
        $snapshot['feed'] = [];
    } else {
        $snapshot['feed'] = array_values(array_filter($snapshot['feed'], static function ($item) {
            return is_array($item) && ap_engagement_autonomous_text($item['post']['record']['text'] ?? null);
        }));
    }
    // No automated follows/unfollows. The existing grid job remains the writer.
    $snapshot['followers'] = [];
    $snapshot['managed_follows'] = [];
    return $snapshot;
}

function ap_engagement_autonomous_proposals(array $config, array $snapshot, array $ledger, int $now): array
{
    $owner = $config['did'] ?? null;
    if (!is_string($owner) || !ap_engagement_ledger_valid($ledger, $owner)) return [];
    $out = ap_engagement_preview($owner, ap_engagement_autonomous_snapshot($snapshot),
        ['owner_did'=>$owner,'complete'=>true,'attempts'=>$ledger['attempts']],$now);
    return array_values(array_filter($out, static fn($p) => in_array($p['kind'], ['like','boost'], true)));
}

/**
 * Execute exactly one previously reviewed proposal, or one internally selected
 * strict-grammar proposal when the root-owned autonomous policy is enabled. Caller holds exclusive
 * ledger lock throughout. Persist reservation before external write. No
 * retries after an uncertain outcome, no deletes and no arbitrary XRPC.
 */
function ap_engagement_apply_reviewed(
    array $config, array $snapshot, array &$ledger, string $approved,
    callable $save, callable $recheck, callable $create, callable $read, callable $keygen,
    bool $autonomous = false
): string {
    $owner = $config['did'] ?? '';
    if (!is_string($owner) || !ap_engagement_did($owner) || ($config['writes_enabled'] ?? null) !== true
        || ($config['paused'] ?? null) !== false || !preg_match('/^[a-f0-9]{64}$/D', $approved)
        || !ap_engagement_ledger_valid($ledger, $owner)) return 'blocked';
    if ($autonomous) {
        if (($config['autonomous_enabled'] ?? null) !== true) return 'blocked';
        $first = ap_engagement_autonomous_proposals($config, $snapshot, $ledger, time())[0] ?? null;
        if (!is_array($first) || !hash_equals(ap_engagement_proposal_id($owner, $first), $approved)) return 'not_eligible';
        $snapshot = ap_engagement_autonomous_snapshot($snapshot);
    } elseif (($config['approved_id'] ?? null) !== $approved
        || !is_int($config['approval_expires_at'] ?? null) || $config['approval_expires_at'] < time()
        || $config['approval_expires_at'] > time() + 300) return 'blocked';
    foreach ($ledger['attempts'] as $a) if ($a['state'] !== 'confirmed') return 'uncertain_previous_attempt';
    $history = ['owner_did' => $owner, 'complete' => true, 'attempts' => $ledger['attempts']];
    $proposal = null;
    foreach (ap_engagement_preview($owner, $snapshot, $history, time()) as $p) {
        if (ap_engagement_collection($p['kind']) !== null && hash_equals(ap_engagement_proposal_id($owner, $p), $approved)) $proposal = $p;
    }
    if ($proposal === null || ($autonomous && !in_array($proposal['kind'], ['like','boost'], true)) || ($proposal['kind'] === 'follow' && ($config['follow_cutover_verified'] ?? null) !== true)) return 'not_eligible';
    // Callback must re-read authoritative viewer/record, moderation and owner
    // binding; no cached proposal may authorize an action.
    if ($recheck($proposal) !== true) return 'recheck_failed';
    $at = time();
    // Re-evaluate daily budget and freshness after the network recheck.
    $still = false;
    foreach (ap_engagement_preview($owner, $snapshot, $history, $at) as $p) {
        if (hash_equals(ap_engagement_proposal_id($owner, $p), $approved)) $still = true;
    }
    if (!$still || (!$autonomous && $config['approval_expires_at'] < time())) return 'expired';
    $rkey = $keygen();
    if (!is_string($rkey) || !preg_match('/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/D', $rkey)) return 'blocked';
    foreach ($ledger['attempts'] as $a) if ($a['rkey'] === $rkey) return 'blocked';
    $attempt = $proposal + ['at' => $at, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $at), 'rkey' => $rkey, 'state' => 'reserved',
        'origin' => $autonomous ? 'autonomous' : 'owner-reviewed engagement'];
    unset($attempt['status']);
    $ledger['attempts'][] = $attempt;
    $index = count($ledger['attempts']) - 1;
    $save($ledger); // must throw on failure, before any outbound call
    try {
        $created = $create($attempt);
        $verified = is_array($created) ? $read($attempt) : null;
        if (is_array($created) && is_array($verified) && ap_engagement_receipt($attempt, $owner, $created, $verified)) {
            $ledger['attempts'][$index]['state'] = 'confirmed';
            $ledger['attempts'][$index]['receipt_cid'] = $verified['cid'];
            $save($ledger);
            return 'confirmed';
        }
    } catch (Throwable $e) {
        // Deliberately omit raw exceptions/remote content from output.
    }
    $ledger['attempts'][$index]['state'] = 'uncertain';
    unset($ledger['attempts'][$index]['receipt_cid']);
    $save($ledger);
    return 'uncertain';
}

/** Private receipt projection for Obsidian; no raw text, preferences or secrets. */
function ap_engagement_journal(array $ledger, string $owner, int $now): array
{
    if (!ap_engagement_ledger_valid($ledger, $owner)) throw new RuntimeException('invalid ledger');
    $out = [];
    foreach (array_reverse($ledger['attempts']) as $a) {
        if ($a['state'] !== 'confirmed' || $a['at'] < $now - 30 * 86400 || $a['at'] > $now) continue;
        $out[] = ['kind' => $a['kind'], 'subject_uri' => $a['target'], 'author_did' => $a['author_did'],
            'timestamp_utc' => $a['created_at'], 'record_uri' => 'at://' . $owner . '/' . ap_engagement_collection($a['kind']) . '/' . $a['rkey'],
            'receipt_cid' => $a['receipt_cid'], 'origin' => $a['origin'] ?? 'owner-reviewed engagement'];
        if (count($out) >= 60) break;
    }
    return $out;
}
