<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/** Ingest one filtered Jetstream commit into the shared canonical cache. */
function ap_bsky_jetstream_ingest_event(array $event, ?string $route = null): array
{
    $did = trim((string) ($event['did'] ?? ''));
    $commit = is_array($event['commit'] ?? null) ? $event['commit'] : [];
    $collection = trim((string) ($commit['collection'] ?? ''));
    $action = trim((string) ($commit['operation'] ?? $commit['action'] ?? ''));
    $rkey = trim((string) ($commit['rkey'] ?? ''));
    if (!str_starts_with($did, 'did:') || $collection === '' || $rkey === '') {
        return ['ok' => false, 'ignored' => true, 'error' => 'Invalid Jetstream commit'];
    }
    // Only classify locally when the Rust binary declined before startup.
    $route ??= match (true) {
        $collection === 'net.wafrn.feed.ask' => 'ask',
        $collection === 'app.bsky.feed.post' && $action === 'create' => 'post',
        $collection === 'app.bsky.feed.like' && $action === 'delete' => 'undo_like',
        $collection === 'app.bsky.graph.follow' && $action === 'delete' => 'undo_follow',
        in_array($collection, ['app.bsky.feed.post', 'app.bsky.feed.repost'], true) && $action === 'delete' => 'delete',
        $collection === 'app.bsky.feed.repost' && $action === 'create' => 'repost',
        default => 'observe',
    };
    // Wafrn Asks on Bluesky come from the asks-only stream (any DID).
    if ($route === 'ask') {
        if (!function_exists('ap_ask_bsky_ingest_commit')) {
            require_once __DIR__ . '/ap-asks.php';
        }
        $askRecord = is_array($commit['record'] ?? null) ? $commit['record'] : [];
        $askResult = ap_ask_bsky_ingest_commit($did, $action, $rkey, $askRecord);
        if (!empty($askResult['ok']) && empty($askResult['stored']) && empty($askResult['removed'])) {
            $askResult['ignored'] = true;
        }
        return $askResult;
    }
    $uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
    $owners = ap_bsky_jetstream_observer_ids($did);
    // Own AppView commits land in VAAK here. The import and sync workers do
    // not enqueue ActivityPub delivery.
    ap_bsky_jetstream_backfill_own($did, $collection, $action, $uri, $commit);
    if ($route === 'post') {
        $record = is_array($commit['record'] ?? null) ? $commit['record'] : [];
        $post = [
            'uri' => $uri,
            'cid' => (string) ($commit['cid'] ?? ''),
            'author' => ['did' => $did],
            'record' => $record,
        ];
        ap_bsky_post_upsert_from_feed_item($post, null);
        foreach ($owners as $owner) {
            ap_bsky_post_observation_touch($uri, (int) $owner);
            if (function_exists('ap_bsky_actor_refresh_enqueue')) {
                ap_bsky_actor_refresh_enqueue((int) $owner, $did, true);
            }
        }
        // Media and cached quotes paint from the record; queue the AppView view
        // for labels and quotes that were not cached.
        $recEmbedType = (string) ($record['embed']['$type'] ?? '');
        if (ap_bsky_record_embed_looks_media(is_array($record['embed'] ?? null) ? $record['embed'] : null)
            || $recEmbedType === 'app.bsky.embed.record') {
            ap_bsky_post_preview_warm_enqueue($uri, (int) ($owners[0] ?? 0));
        }
        return ['ok' => true, 'type' => 'post', 'owners' => count($owners)];
    }
    if ($route === 'undo_like' && function_exists('ap_mention_soft_delete_at_uri')) {
        ap_mention_soft_delete_at_uri($uri);
    }
    if ($route === 'undo_follow' && function_exists('ap_notification_dismiss_follow_object')) {
        ap_notification_dismiss_follow_object($uri);
    }
    if ($route === 'delete') {
        ap_bsky_tombstone_uri($uri, null, $collection === 'app.bsky.feed.post');
        try {
            ap_db()->prepare('DELETE FROM bsky_post_observations WHERE bsky_uri = ?')->execute([$uri]);
        } catch (Throwable $e) { /* optional relation cleanup */ }
        return ['ok' => true, 'type' => 'delete', 'owners' => count($owners)];
    }
    // Reposts/likes/follows still reconcile through the account-scoped workers;
    // enqueue recent author refreshes for observers without blocking the stream.
    if ($route === 'repost') {
        foreach ($owners as $owner) ap_bsky_author_feed_refresh_enqueue((int) $owner, $did, 60);
    }
    return ['ok' => true, 'ignored' => true, 'owners' => count($owners)];
}
