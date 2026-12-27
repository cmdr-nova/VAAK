<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// Claude: daily cron only. Keep this rollback policy paired with tmp_prune.rs.
// Only the Bluesky fallback uses PHP's configured temporary directory.
function ap_tmp_cache_targets(): array
{
    $timeline = '/^bsky_[0-9]+_[0-9a-f]{20}_(head|c_[0-9a-f]{16})_m[01]\.json$/D';
    return [
        '/tmp/ap-inbox-keys' => '/^([a-f0-9]{64}\.(pem|neg|owner)|\.vaak-key-refresh-[A-Za-z0-9]{6})$/D',
        '/tmp/ap-inbox-rate' => '/^((relay_)?((?P<ip>[0-9a-fA-F.:]+)|unknown)|fetch_[a-f0-9]{64}|profile_refresh_[0-9]+)\.json$/D',
        '/var/lib/mkultra/ap/bsky-tl-cache' => $timeline,
        sys_get_temp_dir() . '/vaak-bsky-tl-cache' => $timeline,
    ];
}

function ap_tmp_cache_prune(int $now, bool $dryRun, ?array $directories = null): array
{
    if ($now <= 172800 || $now > time()) throw new InvalidArgumentException('Invalid cache cutoff');
    $targets = ap_tmp_cache_targets();
    if ($directories !== null) $targets = array_intersect_key($targets, array_flip($directories));
    $args = ['--now', (string) $now];
    if ($dryRun) $args[] = '--dry-run';
    foreach ($targets as $dir => $_) {
        $args[] = '--dir';
        $args[] = $dir;
    }
    if (!$targets) throw new InvalidArgumentException('No cache targets');
    require_once __DIR__ . '/ap-rust-worker-bridge.php';
    $out = ap_rust_worker_exchange('tmp-prune', $args, static fn () => throw new RuntimeException('Unexpected cache operation'));
    if ($out !== null) {
        foreach (['deleted', 'errors'] as $key) {
            if (!is_int($out[$key] ?? null) || $out[$key] < 0) throw new RuntimeException('Invalid cache result');
        }
        if ($out['deleted'] > 5000 * count($targets)) throw new RuntimeException('Invalid cache count');
        return ['rust', $out['deleted'], $out['errors']];
    }
    $deleted = $errors = 0;
    foreach ($targets as $dir => $pattern) {
        [$count, $failed] = ap_tmp_cache_rollback($dir, $pattern, $now - 48 * 3600, $dryRun);
        $deleted += $count;
        $errors += $failed;
    }
    return ['php', $deleted, $errors];
}

function ap_tmp_cache_rollback(string $dir, string $pattern, int $cutoff, bool $dryRun): array
{
    clearstatcache(true, $dir);
    $root = @lstat($dir);
    if (!$root) return [0, 0];
    if (($root['mode'] & 0170022) !== 0040000 || !function_exists('posix_geteuid')
        || $root['uid'] !== posix_geteuid() || !($dh = @opendir($dir))) return [0, 1];
    $deleted = $errors = 0;
    try {
        while ($deleted < 5000 && ($name = readdir($dh)) !== false) {
            if (!preg_match($pattern, $name, $matches)
                || (($matches['ip'] ?? '') !== '' && !filter_var($matches['ip'], FILTER_VALIDATE_IP))) continue;
            $path = $dir . '/' . $name;
            clearstatcache(true, $path);
            $before = @lstat($path);
            if (!$before || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1
                || $before['mtime'] > $cutoff || $before['uid'] !== $root['uid']) continue;
            $file = @fopen($path, 'rb');
            if (!$file) { $errors++; continue; }
            try {
                if (!flock($file, LOCK_EX | LOCK_NB)) continue;
                $locked = fstat($file);
                clearstatcache(true, $path);
                $current = @lstat($path);
                $parent = @lstat($dir);
                if (!$locked || !$current || !$parent || $parent['ino'] !== $root['ino'] || $parent['dev'] !== $root['dev']
                    || $locked['ino'] !== $before['ino'] || $locked['dev'] !== $before['dev']
                    || $current['ino'] !== $locked['ino'] || $current['dev'] !== $locked['dev']
                    || $current['nlink'] !== 1 || $current['mtime'] > $cutoff) continue;
                if ($dryRun || @unlink($path)) $deleted++;
                else $errors++;
            } finally {
                fclose($file);
            }
        }
    } finally {
        closedir($dh);
    }
    return [$deleted, $errors];
}
