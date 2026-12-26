<?php
/** Refresh the trusted Wafrn friend-server catalog from the official directory. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Claude: systemd and ap-jobs both use this CLI path. Rust is the sole
// catalog writer. On failure leave the previous catalog for both readers.
$bin = getenv('VAAK_WORKER_BIN') ?: '/usr/local/bin/vaak-worker';
if (!is_executable($bin) || (!function_exists('pcntl_exec') && !function_exists('proc_open'))) {
    fwrite(STDERR, "Wafrn catalog worker unavailable, retaining prior catalog\n");
    exit(1);
}
$command = [$bin, 'wafrn-friend-refresh'];
if ($argc === 2 && $argv[1] === '--check-stdin') {
    $command[] = '--check-stdin';
} elseif ($argc !== 1) {
    exit(2);
}
// Preserve the supervised PID when pcntl is available.
if (function_exists('pcntl_exec')) {
    pcntl_exec($bin, array_slice($command, 1));
    exit(1);
}
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
if (!is_resource($process)) exit(1);
exit(proc_close($process) === 0 ? 0 : 1);
