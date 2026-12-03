#!/usr/bin/env bash
# Stale opcache file-cache entries go; entries whose script exists stay.
set -Eeuo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
t="$(mktemp -d)"; trap 'rm -rf "$t"' EXIT
mkdir -p "$t/src/live" "$t/cache/abc123"
echo '<?php' > "$t/src/live/a.php"
mkdir -p "$t/cache/abc123$t/src/live" "$t/cache/abc123$t/src/old-release/api"
echo x > "$t/cache/abc123$t/src/live/a.php.bin"
echo xx > "$t/cache/abc123$t/src/old-release/api/b.php.bin"
out="$("$here/vaak-opcache-file-cache-prune.sh" --dry-run "$t/cache")"
[[ "$out" == *"removed=1 kept=1"* ]] || { echo "FAIL dry: $out"; exit 1; }
[[ -f "$t/cache/abc123$t/src/old-release/api/b.php.bin" ]] || { echo "FAIL: dry run deleted"; exit 1; }
out="$("$here/vaak-opcache-file-cache-prune.sh" "$t/cache")"
[[ "$out" == *"removed=1 kept=1"* ]] || { echo "FAIL run: $out"; exit 1; }
[[ -f "$t/cache/abc123$t/src/live/a.php.bin" ]] || { echo "FAIL: live entry deleted"; exit 1; }
[[ ! -e "$t/cache/abc123$t/src/old-release" ]] || { echo "FAIL: stale dir left"; exit 1; }
echo "test_opcache_file_cache_prune: PASS"
