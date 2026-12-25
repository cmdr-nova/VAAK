<?php
declare(strict_types=1);

// Local parity oracle for vaak-worker masto-route-report. Never load in HTTP.
/**
 * Merge the daily hashes for the last $days days into per-route rows.
 *
 * @param array<string,array<string,string>> $hashes day key => hash
 * @return array<string,array{n:int,ms:int,max:int,slow:int,cut:int,unknown:int,limited:int}>
 */
function ap_masto_route_stats_merge(array $hashes): array
{
    $rows = [];
    foreach ($hashes as $hash) {
        foreach ($hash as $f => $v) {
            $bar = strrpos((string) $f, '|');
            if ($bar === false) {
                continue;
            }
            $route = substr((string) $f, 0, $bar);
            $stat = substr((string) $f, $bar + 1);
            if (!in_array($stat, ['n', 'ms', 'max', 'slow', 'cut', 'unknown', 'limited'], true)) {
                continue;
            }
            $rows[$route] ??= ['n' => 0, 'ms' => 0, 'max' => 0, 'slow' => 0, 'cut' => 0, 'unknown' => 0, 'limited' => 0];
            $val = (int) $v;
            if ($stat === 'max') {
                $rows[$route]['max'] = max($rows[$route]['max'], $val);
            } else {
                $rows[$route][$stat] += $val;
            }
        }
    }
    return $rows;
}
