<?php
declare(strict_types=1);
/**
 * Home live poll: when the Rust warm head misses, the slow PHP newer scan
 * runs at most once per gap per owner; no Redis, gap 0 or Axum polls off
 * keep the old every-poll fallback. Also checks the miss diagnostic header
 * text stays short and header-safe. Redis is stubbed.
 */
require __DIR__ . '/migration-reference-functions.php';
reference_load(dirname(__DIR__) . '/ap-admin.php', ['admin_tl_newer_pg_gap_secs', 'admin_tl_newer_pg_allowed']);
reference_load(dirname(__DIR__) . '/ap-masto-entities.php', ['ap_masto_home_since_diag', 'ap_masto_home_since_timeout_ms']);

final class GapRedisStub
{
    /** @var array<string,int> */
    public array $keys = [];
    public bool $throw = false;
    public function set(string $key, string $value, array $opts): bool
    {
        if ($this->throw) {
            throw new RuntimeException('down');
        }
        $now = time();
        if (isset($this->keys[$key]) && $this->keys[$key] > $now) {
            return false;
        }
        $this->keys[$key] = $now + (int) ($opts['ex'] ?? 0);
        return true;
    }
}
$GLOBALS['redis'] = new GapRedisStub();
function ap_redis_client(string $role): ?GapRedisStub { return $GLOBALS['redis']; }

$fail = [];
putenv('VAAK_HOME_NEWER_PG_GAP_SECS');
putenv('VAAK_HOME_NEWER_AXUM');
if (admin_tl_newer_pg_gap_secs() !== 300) $fail[] = 'default gap';
if (!admin_tl_newer_pg_allowed(1)) $fail[] = 'first miss runs PG';
if (admin_tl_newer_pg_allowed(1)) $fail[] = 'second miss in gap waits';
if (!admin_tl_newer_pg_allowed(12)) $fail[] = 'other owner has own gap';
$GLOBALS['redis']->keys['vaak:home-newer-pg:1'] = time() - 1;
if (!admin_tl_newer_pg_allowed(1)) $fail[] = 'gap expired runs PG';
putenv('VAAK_HOME_NEWER_PG_GAP_SECS=0');
if (!admin_tl_newer_pg_allowed(1) || !admin_tl_newer_pg_allowed(1)) $fail[] = 'gap 0 always runs';
putenv('VAAK_HOME_NEWER_PG_GAP_SECS=99999');
if (admin_tl_newer_pg_gap_secs() !== 900) $fail[] = 'gap clamp';
putenv('VAAK_HOME_NEWER_PG_GAP_SECS=60');
putenv('VAAK_HOME_NEWER_AXUM=0');
if (!admin_tl_newer_pg_allowed(1) || !admin_tl_newer_pg_allowed(1)) $fail[] = 'axum off always runs';
putenv('VAAK_HOME_NEWER_AXUM');
$GLOBALS['redis']->throw = true;
if (!admin_tl_newer_pg_allowed(3)) $fail[] = 'redis error runs PG';
$GLOBALS['redis'] = null;
if (!admin_tl_newer_pg_allowed(3) || !admin_tl_newer_pg_allowed(3)) $fail[] = 'no redis runs PG';

putenv('VAAK_HOME_NEWER_AXUM_TIMEOUT_MS');
if (ap_masto_home_since_timeout_ms() !== 2500) $fail[] = 'default timeout';
putenv('VAAK_HOME_NEWER_AXUM_TIMEOUT_MS=50');
if (ap_masto_home_since_timeout_ms() !== 300) $fail[] = 'timeout floor';
putenv('VAAK_HOME_NEWER_AXUM_TIMEOUT_MS');
if (ap_masto_home_since_diag() !== '') $fail[] = 'diag starts empty';
ap_masto_home_since_diag('html=404/31ms');
ap_masto_home_since_diag("json=404/9ms hydrate miss (ranked ok; PHP may PG-fallback)\r\nX-Evil: 1");
$diag = ap_masto_home_since_diag();
if ($diag !== 'html=404/31ms; json=404/9ms hydrate miss (ranked ok; PHP may PG-fallback) X-Evil: 1') $fail[] = 'diag text: ' . $diag;
if (preg_match('/[\r\n]/', $diag)) $fail[] = 'diag has newline';

if ($fail !== []) {
    fwrite(STDERR, "home-newer-pg-gap-smoke FAIL: " . implode(', ', $fail) . "\n");
    exit(1);
}
echo "home-newer-pg-gap-smoke ok\n";
