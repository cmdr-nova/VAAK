<?php
declare(strict_types=1);
// Offline only. Compare the compiled parser with the retired PHP rules.
if (PHP_SAPI !== 'cli') exit(1);
$bin = getenv('VAAK_WORKER_BIN');
if (!$bin || !is_executable($bin)) throw new RuntimeException('Compiled worker required');
$bundled = file(dirname(__DIR__, 2).'/deploy/wafrn-friend-hosts.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$html = '';
foreach ($bundled as $name) $html .= '<a href="https://'.strtoupper($name).'/about">server</a>'.PHP_EOL;
$html .= 'https://join.wafrn.net/about https://mkultra.monster/about https://app.wafrn.net/about
    https://first.test/about https://FIRST.test/about https://bad_.test/about https://user@host.test/about
    https://host.test:443/about https://bad-.test/about http://plain.test/about https://last.example/about';
$hosts = [];
if (preg_match_all('~https://([^/"\'<>[:space:]]+)/about(?:["\'<>[:space:]]|$)~i', $html, $matches)) {
    foreach ($matches[1] as $host) {
        $host = strtolower(trim((string) $host));
        if ($host === '' || $host === 'app.wafrn.net' || $host === 'join.wafrn.net' || $host === 'mkultra.monster') continue;
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) $hosts[$host] = true;
    }
}

function check_catalog(string $html): array
{
    $command = [PHP_BINARY, dirname(__DIR__).'/ap-wafrn-friend-refresh.php', '--check-stdin'];
    $process = proc_open($command, [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot run launcher');
    fwrite($pipes[0], $html);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), $out, $error];
}
[$exit, $out, $error] = check_catalog($html);
if ($exit !== 0 || $out !== implode("\n", array_keys($hosts))."\n") {
    throw new RuntimeException('Catalog mismatch '.$error);
}
[$exit, $out] = check_catalog('empty');
if ($exit === 0 || $out !== '') throw new RuntimeException('Accepted empty catalog');
putenv('VAAK_WORKER_BIN=/missing/vaak-worker');
[$exit, $out] = check_catalog('');
if ($exit === 0 || $out !== '') throw new RuntimeException('Missing binary succeeded');
echo 'Wafrn catalog parity PASS ('.count($hosts).' hosts, empty and unavailable checks)'.PHP_EOL;
