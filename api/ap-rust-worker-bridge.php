<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

/**
 * One Rust process per cron run. Only the CLI launcher invokes the adapter.
 * Null permits legacy fallback before the handshake. Once acknowledged, a
 * broken pipe must leave recovery to the next run, never a second writer.
 */
function ap_rust_worker_exchange(string $command, array $args, callable $apply): ?array
{
    $flag = match ($command) {
        'phyrian-sync-plan' => 'VAAK_RUST_PHYRIAN_SYNC_PLAN',
        'phyrian-decay' => 'VAAK_RUST_PHYRIAN_DECAY',
        'follow-fallback-rows' => 'VAAK_RUST_FOLLOW_ROWS',
        'follow-fallback-plan' => 'VAAK_RUST_FOLLOW_FALLBACK',
        'rss-due' => 'VAAK_RUST_RSS_DUE',
        'listenbrainz-poll', 'listenbrainz-due' => 'VAAK_RUST_LISTENBRAINZ',
        'blocklist-plan' => 'VAAK_RUST_BLOCKLIST_PLAN',
        'actor-prune' => 'VAAK_RUST_ACTOR_PRUNE',
        'session-prune' => 'VAAK_RUST_SESSION_PRUNE',
        'tmp-prune' => 'VAAK_RUST_TMP_PRUNE',
        'inbox-recover' => 'VAAK_RUST_INBOX_RECOVERY',
        'inbox-prune' => 'VAAK_RUST_INBOX_PRUNE',
        'emoji-prune' => 'VAAK_RUST_EMOJI_PRUNE',
        'notification-projection-prune' => 'VAAK_RUST_NOTIFICATION_PROJECTION_PRUNE',
        'masto-status-key-prune' => 'VAAK_RUST_MASTO_STATUS_KEY_PRUNE',
        'archive-move' => 'VAAK_RUST_ARCHIVE_MOVE',
        'oauth-revoked-prune', 'oauth-expired-prune' => 'VAAK_RUST_OAUTH_PRUNE',
        'deleted-mentions-prune', 'deleted-dms-prune' => 'VAAK_RUST_SOFT_DELETE_PRUNE',
        'cold-archive-prune' => 'VAAK_RUST_COLD_ARCHIVE_PRUNE',
        'home-exempt-prune', 'home-suppression-prune' => 'VAAK_RUST_HOME_SUPPRESSION_PRUNE',
        'ask-prune' => 'VAAK_RUST_ASK_PRUNE',
        'signal-prune' => 'VAAK_RUST_SIGNAL_PRUNE',
        'preview-prune' => 'VAAK_RUST_PREVIEW_PRUNE',
        'bsky-observation-refresh' => 'VAAK_RUST_BSKY_OBSERVATIONS',
        'bsky-cache-prune' => 'VAAK_RUST_BSKY_CACHE_PRUNE',
        'bsky-owner-page' => 'VAAK_RUST_BSKY_OWNER_PAGE',
        'bsky-warm-plan' => 'VAAK_RUST_BSKY_WARM_PLAN',
        'bsky-followed-cache' => 'VAAK_RUST_BSKY_FOLLOWED_CACHE',
        'bsky-retry-plan' => 'VAAK_RUST_BSKY_RETRY_PLAN',
        'bsky-gone-plan' => 'VAAK_RUST_BSKY_GONE_PLAN',
        'poll-tally-plan' => 'VAAK_RUST_POLL_TALLY_PLAN',
        'search-index' => 'VAAK_RUST_SEARCH_INDEX',
        'search-gaps' => 'VAAK_RUST_SEARCH_GAPS',
        'search-prune' => 'VAAK_RUST_SEARCH_PRUNE',
        'action-drain' => 'VAAK_RUST_ACTION_DRAIN',
        'publish-queue' => 'VAAK_RUST_PUBLISH_QUEUE',
        'scheduled-blog' => 'VAAK_RUST_SCHEDULED_BLOG',
        'local-post-plan' => 'VAAK_RUST_LOCAL_POST_PLAN',
        'scheduled-posts' => 'VAAK_RUST_SCHEDULED_POSTS',
        'media-batch-plan' => 'VAAK_RUST_MEDIA_BATCH',
        'media-warm-queue' => 'VAAK_RUST_MEDIA_WARM',
        'actor-refresh' => 'VAAK_RUST_ACTOR_REFRESH',
        'jetstream-wanted' => 'VAAK_RUST_JETSTREAM_WANTED',
        'jetstream-ingest' => 'VAAK_RUST_JETSTREAM_INGEST',
    };
    $bin = getenv('VAAK_WORKER_BIN') ?: '/usr/local/bin/vaak-worker';
    if (getenv($flag) === '0' || !is_executable($bin) || !function_exists('proc_open')) {
        return null;
    }
    $proc = proc_open([$bin, $command, ...$args], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($proc)) return null;
    $done = null;
    try {
        $read = [$pipes[1]];
        $write = $except = [];
        if (stream_select($read, $write, $except, 5) !== 1) {
            proc_terminate($proc);
            return null;
        }
        if (json_decode((string) fgets($pipes[1]), true) !== ['ready' => 1]) {
            error_log("[rust-worker] $command unavailable before handshake, using PHP");
            return null;
        }
        $reply = "ok\n";
        while (true) {
            if (fwrite($pipes[0], $reply) !== strlen($reply)) {
                throw new RuntimeException("$command acknowledgement lost");
            }
            $line = fgets($pipes[1]);
            if ($line === false) throw new RuntimeException("$command stopped without result");
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($message['done'] ?? null)) {
                $done = $message['done'];
                break;
            }
            if (!is_string($message['op'] ?? null)) throw new RuntimeException('Invalid worker operation');
            $reply = $apply($message) . "\n";
        }
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        $exit = proc_close($proc);
    }
    if ($exit !== 0) throw new RuntimeException("$command failed after dispatch");
    // Keep the existing Redis counter and adapter response shape. The metric
    // is best effort and must never cause a completed drain to run again.
    if (($done['backpressure'] ?? false) === true) {
        unset($done['backpressure']);
        if (function_exists('ap_redis_metric_inc')) ap_redis_metric_inc('worker_backpressure');
    }
    return $done;
}
