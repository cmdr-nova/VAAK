<?php
declare(strict_types=1);
/**
 * Local-only preview adapter. Reads trusted fixture/snapshot JSON on stdin.
 * Does not contact Bluesky, enqueue writes, or persist any output.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/ap-bsky-engagement.php';
if ($argc !== 2 || !ap_engagement_did($argv[1])) {
    fwrite(STDERR, "Usage: php bsky-engagement-preview.php EXPECTED_DID < private-snapshot.json\n");
    exit(2);
}
try {
    $input = stream_get_contents(STDIN, 4194305);
    if (!is_string($input) || strlen($input) > 4194304) {
        throw new RuntimeException('input size');
    }
    $data = json_decode($input, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !is_array($data['snapshot'] ?? null) || !is_array($data['history'] ?? null)) {
        throw new RuntimeException('input shape');
    }
    $plan = ap_engagement_preview($argv[1], $data['snapshot'], $data['history'], time());
    echo json_encode(['mode' => 'preview_only', 'proposals' => $plan], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Invalid or oversized private input\n");
    exit(2);
}
