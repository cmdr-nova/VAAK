#!/usr/bin/env bash
# Drop PHP opcache file-cache entries whose source script no longer exists.
#
# opcache.file_cache stores <dir>/<system id>/<absolute script path>.bin and
# never removes anything. Every VAAK release lives under a new path, so the
# deploy cache kept a compiled copy of every release ever activated (4.3 GB on
# 2026-12-03). Entries for scripts that still exist are left alone; deleting
# one is harmless anyway (PHP recompiles and writes it again).
#
# Install (root):
#   install -m 0755 deploy/vaak-opcache-file-cache-prune.sh /usr/local/sbin/
#   echo '40 3 * * * root /usr/local/sbin/vaak-opcache-file-cache-prune.sh >> /var/log/mkultra/vaak-opcache-prune.log 2>&1' > /etc/cron.d/mkultra-opcache-prune
# Usage: vaak-opcache-file-cache-prune.sh [--dry-run] [cache dir ...]
set -Eeuo pipefail

dry=0
if [[ "${1:-}" == "--dry-run" ]]; then dry=1; shift; fi
roots=("$@")
(( ${#roots[@]} )) || roots=(/var/cache/php-opcache-deploy /var/cache/php-opcache-cli)

for root in "${roots[@]}"; do
  [[ -d "$root" ]] || continue
  removed=0; kept=0; bytes=0
  for sysdir in "$root"/*/; do
    [[ -d "$sysdir" ]] || continue
    sysdir="${sysdir%/}"
    # find prints size and path, so the loop forks nothing per file.
    while IFS=$'\t' read -r -d '' size bin; do
      src="${bin#"$sysdir"}"
      src="${src%.bin}"
      if [[ -e "$src" ]]; then
        kept=$((kept + 1))
        continue
      fi
      bytes=$((bytes + size))
      removed=$((removed + 1))
      (( dry )) || rm -f -- "$bin"
    done < <(find "$sysdir" -xdev -type f -name '*.bin' -printf '%s\t%p\0')
    (( dry )) || find "$sysdir" -xdev -mindepth 1 -type d -empty -delete
  done
  printf '[%s]%s opcache_prune root=%s removed=%d kept=%d freed_mb=%d\n' \
    "$(date -u +%FT%TZ)" "$( (( dry )) && echo ' dry-run')" "$root" "$removed" "$kept" "$((bytes / 1048576))"
done
