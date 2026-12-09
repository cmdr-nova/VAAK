<?php
// Test job for job-runner-smoke.php. Arg: "<mode>:<tag>".
declare(strict_types=1);
[$mode, $tag] = array_pad(explode(':', (string) ($argv[1] ?? ''), 2), 2, '');
$dir = (string) getenv('JOB_SMOKE_DIR');
if ($dir === '' || !is_dir($dir)) {
    exit(3);
}
file_put_contents($dir . '/' . $tag . '.started', (string) getmypid());
if ($mode === 'fail') {
    exit(1);
}
if ($mode === 'sleep') {
    // A grandchild in the same session: the time limit has to kill it too.
    $child = (int) trim((string) shell_exec('sleep 60 >/dev/null 2>&1 & echo $!'));
    file_put_contents($dir . '/' . $tag . '.child', (string) $child);
    sleep(60);
}
file_put_contents($dir . '/' . $tag . '.done', '1');
exit(0);
