<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/ap-rust-worker-bridge.php';

// Claude handoff: this runs only from the actor refresh timer. The read-only
// planner never decides the audience. Revalidate in ap_poll_tally_publish.
function ap_poll_tally_closed_plan(PDO $db, int $now): array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' && getenv('VAAK_RUST_POLL_TALLY_PLAN') !== '0') {
        $identity = $db->query("SELECT pg_backend_pid(), 'masto_polls'::regclass::oid")->fetch(PDO::FETCH_NUM);
        $plan = ap_rust_worker_exchange('poll-tally-plan', [
            '--backend', (string) $identity[0], '--table', (string) $identity[1], '--now', (string) $now,
        ], static fn () => throw new RuntimeException('Unexpected poll operation'));
        if ($plan !== null) return $plan;
    }
    $rows = $db->query("SELECT p.local_id, p.expires_at FROM
        (SELECT local_id, status_local_id, note_id, expires_at FROM masto_polls ORDER BY local_id DESC LIMIT 200) p
        JOIN masto_statuses s ON s.local_id=p.status_local_id AND s.note_id=p.note_id
        WHERE s.visibility IN ('public','unlisted','private') ORDER BY p.local_id DESC");
    $closed = [];
    foreach ($rows as $row) {
        $stamp = (string) $row['expires_at'];
        if (!preg_match('/^\d{4}-\d\d-\d\d[Tt ]\d\d:\d\d:\d\d(?:\.\d+)?(?:[zZ]|[+-]\d\d:\d\d)$/D', $stamp)) continue;
        $end = strtotime($stamp);
        $id = (int) $row['local_id'];
        if ($id > 0 && $end !== false && $end <= $now && $end >= $now - 21600) $closed[] = $id;
    }
    return ['closed'=>$closed];
}

/** Send up to $limit final and $limit held updates in a timer run. */
function ap_poll_tally_flush(int $limit = 10): array
{
    $out = ['dirty'=>0, 'closed'=>0];
    if (getenv('VAAK_POLL_TALLY_UPDATES') === '0') return $out;
    $redis = function_exists('ap_redis_client') ? ap_redis_client('cache') : null;
    if (!$redis instanceof Redis) return $out;
    $now = time();
    $limit = max(1, min(10, $limit));
    $dirty = 'vaak:poll_tally:dirty';
    $closed = ap_poll_tally_closed_plan(ap_db(), $now)['closed'];
    // One bounded read for polls already processed in the last six hours.
    $keys = array_map(static fn ($id) => 'vaak:poll_tally:closed:' . $id, $closed);
    $seen = $keys ? $redis->mGet($keys) : [];
    $attempts = 0;
    foreach ($closed as $index => $id) {
        if ($attempts >= $limit) break;
        $key = $keys[$index];
        if (!empty($seen[$index])) continue;
        // Reserve briefly. A crash or failed publish must not suppress the
        // final update for seven days. Only the reservation owner may finish.
        $token = bin2hex(random_bytes(16));
        if (!$redis->set($key, $token, ['nx','ex'=>180])) continue;
        $attempts++;
        if (ap_poll_tally_publish($id, 'closed')) {
            $redis->eval("if redis.call('GET',KEYS[1]) ~= ARGV[1] then return 0 end
                redis.call('SET',KEYS[1],'1','EX',604800)
                return redis.call('ZREM',KEYS[2],ARGV[2])", [$key,$dirty,$token,(string) $id], 2);
            $out['closed']++;
        }
    }
    $cutoff = $now - AP_POLL_TALLY_GAP_SECS;
    // Closed polls waiting their turn must not crowd out open ones.
    $due = $redis->zRangeByScore($dirty, '-inf', (string) $cutoff, ['limit'=>[0,$limit+count($closed)]]);
    $attempts = 0;
    foreach (is_array($due) ? $due : [] as $member) {
        $id = (int) $member;
        if ($attempts >= $limit) break;
        if ($id < 1 || (string) $id !== (string) $member) {
            $redis->zRem($dirty, (string) $member);
            continue;
        }
        $index = array_search($id, $closed, true);
        if ($index !== false) {
            if (($seen[$index] ?? null) === '1') $redis->zRem($dirty, (string) $member);
            continue;
        }
        // Leave the entry due again after the gap if this worker crashes.
        // A concurrent vote replaces the token and prevents cleanup.
        $token = bin2hex(random_bytes(16));
        $recent = 'vaak:poll_tally:recent:' . $id;
        $claim = $redis->eval("local score=redis.call('ZSCORE',KEYS[1],ARGV[1])
            if not score or tonumber(score)>tonumber(ARGV[2]) then return 0 end
            if redis.call('EXISTS',KEYS[2])==1 then
                redis.call('ZREM',KEYS[1],ARGV[1])
                return 0
            end
            redis.call('SET',KEYS[3],ARGV[4],'EX',ARGV[3])
            redis.call('ZADD',KEYS[1],ARGV[5],ARGV[1])
            return 1", [$dirty,'vaak:poll_tally:closed:'.$id,$recent,
                (string) $member,(string) $cutoff,(string) AP_POLL_TALLY_GAP_SECS,$token,(string) time()], 3);
        if (!$claim) continue;
        $attempts++;
        if (ap_poll_tally_publish($id, 'held')) $out['dirty']++;
        $redis->eval("if redis.call('GET',KEYS[1]) ~= ARGV[1] then return 0 end
            redis.call('SET',KEYS[1],'1','KEEPTTL')
            return redis.call('ZREM',KEYS[2],ARGV[2])", [$recent,$dirty,$token,(string) $id], 2);
    }
    return $out;
}
