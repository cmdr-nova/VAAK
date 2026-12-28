#!/usr/bin/env bash
# Build a VAAK release tree from this checkout plus a CI-built worker binary.
# The tree is what production swaps in. It contains PHP api/, the vaak front
# end, the worker binary, and the migration CLI. It does not contain docs,
# Rust sources, replay fixtures, or the Jekyll blog.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BINARY=""
REVISION=""
OUTPUT=""

usage() {
  echo "usage: assemble-release.sh --binary PATH --revision SHA --output DIR" >&2
  echo "       assemble-release.sh --self-test" >&2
  exit 2
}

while [[ $# -gt 0 ]]; do
  case "$1" in
    --binary) BINARY="${2:-}"; shift 2 ;;
    --revision) REVISION="${2:-}"; shift 2 ;;
    --output) OUTPUT="${2:-}"; shift 2 ;;
    --self-test) SELF_TEST=1; shift ;;
    *) usage ;;
  esac
done

# Operational CLIs ship. Smoke, capture, and harness scripts stay in git only.
# A hand-maintained allowlist dropped new api/bin scripts (PR #196) while
# ap-inbox.php still deployed.
bin_ships() {
  local base="$1"
  case "$base" in
    # Claude: two retired stubs and the PHP reference for vaak-worker
    # masto-route-report. Keep notif-projection-fill.php for cold owners.
    ranked-warm.php|notif-list-warm.php|masto-route-report.php)
      return 1 ;;
    *smoke*|*test*|*reference*|*capture*|*review*|*parity*|*independent*|*fixture*|*regression*|*harness*)
      return 1 ;;
  esac
  case "$base" in
    *-backfill.php|*-cleanup.php|*-warm.php|repair-*.php|deploy-canary.php|notif-projection-fill.php|nostr-notif-ingest.php|phyrian-decay.php|phyrian-sync.php|inbox-spool-drain.php|job-runner.php|agent-registration-admin.php)
      return 0 ;;
  esac
  return 1
}

build_bin_allow() {
  BIN_ALLOW=()
  local path base
  for path in "${ROOT}/api/bin/"*.php; do
    base="$(basename "$path")"
    if bin_ships "$base"; then
      BIN_ALLOW+=("$base")
    fi
  done
  [[ ${#BIN_ALLOW[@]} -gt 0 ]] || { echo "no production api/bin scripts selected" >&2; return 1; }
}

assemble() {
  local binary="$1" revision="$2" output="$3"
  build_bin_allow
  [[ -f "$binary" ]] || { echo "missing binary: $binary" >&2; return 1; }
  [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { echo "revision must be a 40-character sha" >&2; return 1; }
  [[ -n "$output" && "$output" != "/" ]] || { echo "output directory required" >&2; return 1; }
  rm -rf "$output"
  mkdir -p "$output/api/bin" "$output/api/deploy" "$output/bin" "$output/vaak"

  local include=()
  local name
  for name in "${BIN_ALLOW[@]}"; do
    include+=(--include "bin/${name}")
  done

  rsync -a \
    --include 'bin/' \
    "${include[@]}" \
    --exclude 'bin/*' \
    --exclude 'fixtures' \
    --exclude 'fixtures/**' \
    --exclude '*.sqlite' \
    --exclude '*.sqlite-*' \
    --exclude '.gts-config.php' \
    --exclude 'sl_visitors.json' \
    --exclude 'test-gts.php' \
    --exclude '__pycache__/' \
    "${ROOT}/api/" "${output}/api/"
  rsync -a "${ROOT}/vaak/" "${output}/vaak/"

  cp -a "${ROOT}/deploy/ap-bsky-jetstream.py" "${output}/api/deploy/ap-bsky-jetstream.py"
  cp -a "${ROOT}/deploy/ap-bsky-jetstream-requirements.txt" "${output}/api/deploy/ap-bsky-jetstream-requirements.txt"
  cp -a "${ROOT}/deploy/wafrn-friend-hosts.txt" "${output}/api/deploy/wafrn-friend-hosts.txt"
  mkdir -p "${output}/api/deploy/agent-registration"
  cp -a "${ROOT}/ops/agent-registration/notice.py" "${ROOT}/ops/agent-registration/read-projection.py" "${output}/api/deploy/agent-registration/"
  cp -a "${ROOT}/deploy/remote/migrate.php" "${output}/migrate.php"
  install -m 0755 "$binary" "${output}/bin/vaak-worker"

  local version
  version="$(sed -n "s/^const VAAK_VERSION = '\\([^']*\\)';/\\1/p" "${output}/api/ap-version.php")"
  [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "bad version in release: $version" >&2; return 1; }
  printf '%s\n' "$version" > "${output}/VERSION"
  printf '%s\n' "$revision" > "${output}/REVISION"

  [[ ! -e "${output}/docs" ]] || { echo "release leaked docs/" >&2; return 1; }
  [[ ! -e "${output}/api/fixtures" ]] || { echo "release leaked fixtures/" >&2; return 1; }
  [[ ! -e "${output}/api/bin/library-client-smoke.php" ]] || { echo "release leaked replay tooling" >&2; return 1; }
  [[ -f "${output}/api/bin/home-timeline-warm.php" ]] || { echo "missing production CLI" >&2; return 1; }
  [[ -f "${output}/vaak/index.php" ]] || { echo "missing vaak front controller" >&2; return 1; }
  for name in bin/phyrian-decay.php ap-phyrian.php sql/phyrian-decay.sql bin/phyrian-sync.php ap-phyrian-sync-plan.php sql/phyrian-sync-plan.sql; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing Phyrian worker file ${name}" >&2; return 1; }
  done
  for name in ap-quote-inline.php ap-jobs.php ap-job-runner.php bin/job-runner.php ap-wafrn-friend-refresh.php ap-follow-state.php ap-follow-fallback.php ap-follow-fallback-worker.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing job runner file ${name}" >&2; return 1; }
  done
  for name in ap-maintain.php ap-local-post-plan.php ap-maintain-cache.php ap-actor-retention.php sql/remote-actor-retention.sql ap-tmp-retention.php ap-inbox-retention.php ap-inbox-follow-progress.php ap-inbox-effects.php ap-inbox-push.php ap-dm-push.php ap-bsky-chat-push.php sql/dm-inbound.sql sql/inbox-push.sql sql/inbox-push-retention.sql sql/inbox-spool-retention.sql sql/inbox-recover.sql sql/inbox-shadow-retention.sql ap-retention.php ap-action-queue-worker.php ap-bsky.php ap-bsky-tl-warm.php ap-bsky-notif-poll.php ap-bsky-notif-cli.php ap-bsky-warm-plan.php sql/bsky-warm-owners.sql ap-bsky-observations-cli.php ap-search-fts.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing maintenance file ${name}" >&2; return 1; }
  done
  for name in threads-actor-context.json ap-fanout-host.php ap-fanout-worker-effects.php ap-fanout-delivery-worker.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing fanout file ${name}" >&2; return 1; }
  done
  for name in ap-queue.php ap-queue-publish.php ap-scheduled-posts.php ap-scheduled-blog.php ap-blog.php ap-action-queue.php ap-action-queue-worker.php ap-action-queue-effects.php ap-publish-delivery.php ap-publish-delivery-worker.php ap-publish-delivery-effects.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing queue file ${name}" >&2; return 1; }
  done
  for name in ap-r2.php ap-media-warm-batch.php ap-media-batch-plan.php ap-media-warm-worker.php ap-media-warm-effects.php ap-rust-worker-bridge.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing media warm file ${name}" >&2; return 1; }
  done
  for name in ap-blocklist-sync.php ap-blocklist-sync-worker.php ap-blocklist-plan-cli.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing block list file ${name}" >&2; return 1; }
  done
  for name in ap-rss.php ap-rss-due.php ap-rss-poll.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing RSS file ${name}" >&2; return 1; }
  done
  for name in ap-listenbrainz.php ap-listenbrainz-poll.php ap-listenbrainz-worker.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing ListenBrainz file ${name}" >&2; return 1; }
  done
  for name in ap-actor-refresh-worker.php ap-poll-tally-worker.php ap-bsky-jetstream-worker.php ap-bsky-jetstream-wanted.php sql/jetstream-observers.sql ap-rust-worker-bridge.php ap-bsky-actor-effects.php ap-bsky-retry-effects.php ap-bsky-crosspost-retry.php ap-bsky-jetstream-effects.php ap-bsky-gone-sweep.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing Bluesky worker file ${name}" >&2; return 1; }
  done
  # agents.mkultra.monster advertises the separate VAAK registration endpoint.
  # Keep both the signed gateway and its owner review center in the release.
  for name in agent-registration.php ap-agent-registration.php agent-registration-center.php ap-agent-registration-center.php; do
    [[ -f "${output}/api/${name}" ]] || { echo "missing agent registration file ${name}" >&2; return 1; }
  done
  # Activation rsync --delete removes anything absent from the release.
  for name in vaak/sw.js vaak/manifest.webmanifest api/fediverse-comments.php api/fediverse-trends.php api/eternal-sightings.php; do
    [[ -f "${output}/${name}" ]] || { echo "missing public file ${name}" >&2; return 1; }
  done
  echo "assembled ${output} version=${version} revision=${revision}"
}

self_test() {
  local tmp binary
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' RETURN
  binary="${tmp}/vaak-worker"
  printf '#!/bin/sh\necho vaak-worker\n' > "$binary"
  chmod 0755 "$binary"
  local sha
  sha="$(printf 'a%.0s' {1..40})"
  assemble "$binary" "$sha" "${tmp}/out"
  [[ -f "${tmp}/out/api/ap-version.php" ]]
  [[ ! -e "${tmp}/out/api/bin/ranked-warm.php" ]]
  [[ ! -e "${tmp}/out/api/bin/notif-list-warm.php" ]]
  [[ ! -e "${tmp}/out/api/bin/masto-route-report.php" ]]
  [[ -f "${tmp}/out/api/bin/notif-projection-fill.php" ]]
  [[ -f "${tmp}/out/api/bin/bsky-jetstream-media-backfill.php" ]]
  [[ -f "${tmp}/out/api/bin/bsky-notif-quote-backfill.php" ]]
  [[ -f "${tmp}/out/api/bin/bsky-notif-subject-backfill.php" ]]
  [[ -f "${tmp}/out/api/bin/bsky-thread-local-notify-backfill.php" ]]
  [[ -f "${tmp}/out/api/bin/notif-deleted-target-cleanup.php" ]]
  [[ -f "${tmp}/out/api/bin/deploy-canary.php" ]]
  [[ -f "${tmp}/out/api/bin/agent-registration-admin.php" ]]
  [[ ! -e "${tmp}/out/api/bin/agent-registration-smoke.php" ]]
  [[ -f "${tmp}/out/api/deploy/agent-registration/notice.py" ]]
  [[ -f "${tmp}/out/api/deploy/agent-registration/read-projection.py" ]]
  [[ ! -e "${tmp}/out/api/deploy/agent-registration/test_notice.py" ]]
  [[ -f "${tmp}/out/api/bin/repair-remote-avatar-urls.php" ]]
  [[ -f "${tmp}/out/api/bin/repair-silent-follows.php" ]]
  [[ ! -e "${tmp}/out/api/bin/timeline-older-explain.php" ]]
  [[ ! -e "${tmp}/out/api/bin/deploy-canary-smoke.php" ]]
  [[ ! -e "${tmp}/out/api/bin/bsky-notif-subject-backfill-smoke.php" ]]
  [[ ! -e "${tmp}/out/api/bin/bsky-thread-local-notify-smoke.php" ]]
  [[ ! -e "${tmp}/out/api/bin/library-client-smoke.php" ]]
  [[ ! -e "${tmp}/out/api/bin/admin-native-http-consumer.php" ]]
  [[ ! -e "${tmp}/out/api/fixtures" ]]
  [[ -f "${tmp}/out/api/deploy/ap-bsky-jetstream.py" ]]
  [[ -f "${tmp}/out/vaak/index.php" ]]
  [[ -x "${tmp}/out/bin/vaak-worker" ]]
  [[ -f "${tmp}/out/migrate.php" ]]
  [[ -f "${tmp}/out/api/migrations/20261014_phyrian_clans_postgres.sql" ]]
  [[ -f "${tmp}/out/api/ap-phyrian-lineage-sync.php" ]]
  [[ -f "${tmp}/out/api/bin/phyrian-sync.php" ]]
  [[ ! -e "${tmp}/out/api/bin/phyrian-lookup-fixture.php" ]]
  [[ -f "${tmp}/out/api/migrations/20261019_phyrian_grid_lineage_postgres.sql" ]]
  [[ -f "${tmp}/out/api/migrations/20261021_bsky_follow_carry_postgres.sql" ]]
  [[ -f "${tmp}/out/api/migrations/20261026_ml_shadow_scorecard_postgres.sql" ]]
  [[ ! -e "${tmp}/out/docs" ]]
  echo "assemble_self_test_ok"
}

if [[ "${SELF_TEST:-0}" == "1" ]]; then
  self_test
  exit 0
fi

[[ -n "$BINARY" && -n "$REVISION" && -n "$OUTPUT" ]] || usage
assemble "$BINARY" "$REVISION" "$OUTPUT"
