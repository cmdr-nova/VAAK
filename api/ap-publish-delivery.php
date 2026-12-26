<?php
/** Durable at-least-once delivery for locally committed posts. */
declare(strict_types=1);

function ap_publish_delivery_enqueue(int $owner, string $noteId, array $payload): bool
{
    if ($owner < 1 || $noteId === '') return false;
    $now = gmdate('c');
    // Lower values run first: replies/mentions should reach their target
    // before bulk publication and backfill work.
    $priority = !empty($payload['in_reply_to']) ? 10 : (!empty($payload['quote_object_id']) ? 20 : 50);
    $db = ap_db();
    $st = $db->prepare("INSERT INTO ap_publish_delivery_queue
        (owner_user_id,note_id,payload_json,status,priority,attempts,next_attempt_at,created_at,updated_at)
        VALUES (?,?,?,'pending',?,0,?,?,?) ON CONFLICT(note_id) DO NOTHING");
    $st->execute([$owner, $noteId, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $priority, $now, $now, $now]);
    if (function_exists('ap_redis_queue_push')) {
        ap_redis_queue_push('publish-delivery', $noteId);
    }
    return true;
}

function ap_publish_delivery_wake_async(): void
{
    if (!function_exists('exec') || !function_exists('shell_exec')) return;
    $script = __DIR__ . '/ap-publish-delivery-worker.php';
    if (!is_file($script)) return;
    // The job runner, when it is up, replaces the pgrep + nohup below.
    if (function_exists('ap_jobs_enqueue') && ap_jobs_enqueue('publish-delivery')) return;
    $php = function_exists('ap_php_cli_binary') ? ap_php_cli_binary() : '/usr/bin/php';
    if ($php === '' || str_contains($php, 'php-fpm')) {
        $php = is_executable('/usr/bin/php8.3') ? '/usr/bin/php8.3' : '/usr/bin/php';
    }
    $running = trim((string) @shell_exec("pgrep -fc 'ap-publish-delivery-worker.php' 2>/dev/null"));
    if ((int) $running > 0) return;
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
        . ' --limit=10 >/dev/null 2>&1 </dev/null &';
    @exec($cmd);
}
