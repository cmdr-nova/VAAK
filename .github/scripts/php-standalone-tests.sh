#!/usr/bin/env bash
# PHP (and two small drivers) that pass with no Postgres, Redis, or live worker.
#
# Not run here: smokes that need PostgreSQL, Redis, or the Rust shadow worker.
# .github/scripts/php-db-smokes.sh runs those in the CI "PHP database smokes" job:
#   normalize-fixture-smoke.php, admin-safety-smoke.php, downrank-parity-smoke.php
#   library-client-smoke.php, private-surfaces-client-smoke.php
#   search-parity-smoke.php, settings-client-smoke.php
#   you-client-smoke.php, you-integrations-client-smoke.php
#   direct-partial-blocks-smoke.php (PostgreSQL over a Unix socket)
#   search-direct-undo-smoke.php's PostgreSQL copy (LIBRARY_FIXTURE_SOCKET set;
#     the SQLite path below runs here too)
#   recommendation-index-parallel-smoke.php (PostgreSQL parallel index build)
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
runner="${root}/api/bin/php-policy-test"

if [[ ! -x "$runner" ]]; then
  echo "missing executable ${runner}" >&2
  exit 127
fi

# Real mbstring is required. php-policy-test refuses polyfills and a missing extension.
if ! php -r 'exit(extension_loaded("mbstring") ? 0 : 1);'; then
  echo "mbstring is not loaded; install the php-mbstring extension" >&2
  exit 1
fi
if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then
  echo "pdo_sqlite is not loaded" >&2
  exit 1
fi

php_tests=(
  api/bin/blog-service-smoke.php
  api/bin/mention-suggest-smoke.php
  api/bin/oauth-granular-scopes-smoke.php
  api/bin/masto-api-gaps-smoke.php
  api/bin/masto-status-keys-smoke.php
  api/bin/masto-request-budget-smoke.php
  api/bin/masto-account-statuses-smoke.php
  api/bin/job-runner-smoke.php
  api/bin/ap-collections-paging-smoke.php
  api/bin/ap-edit-reach-smoke.php
  api/bin/ap-poll-replies-smoke.php
  api/bin/oauth-api-key-smoke.php
  api/bin/bsky-muted-words-smoke.php
  api/bin/bsky-follow-sync-viewer-targets-smoke.php
  api/bin/bsky-author-reconcile-batch-smoke.php
  api/bin/bsky-deleted-posts-smoke.php
  api/bin/bsky-edit-and-links-smoke.php
  api/bin/suggestions-stale-refresh-smoke.php
  api/bin/session-early-release-smoke.php
  api/bin/settings-native-prefetch-smoke.php
  api/bin/home-newer-pg-gap-smoke.php
  api/bin/mentions-axum-timeout-smoke.php
  api/bin/bsky-block-follow-smoke.php
  api/bin/masto-timeline-paging-smoke.php
  api/bin/masto-timeline-page-cache-smoke.php
  api/bin/masto-home-swr-smoke.php
  api/bin/masto-home-preference-smoke.php
  api/bin/masto-home-side-reads-smoke.php
  api/bin/masto-home-tag-index-smoke.php
  api/bin/masto-hydrate-cost-smoke.php
  api/bin/tl-stale-refresh-smoke.php
  api/bin/webfinger-breaker-smoke.php
  api/bin/threads-follow-smoke.php
  api/bin/search-index-deferred-smoke.php
  api/bin/masto-search-mastodon-smoke.php
  api/bin/masto-search-decode-smoke.php
  api/bin/search-exact-tag-smoke.php
  api/bin/tl-last-good-smoke.php
  api/bin/tl-full-page-no-inline-rebuild-smoke.php
  api/bin/account-acct-key-error-smoke.php
  api/bin/avatar-refresh-smoke.php
  api/bin/post-media-warm-busy-smoke.php
  api/bin/remote-avatar-refresh-smoke.php
  api/bin/outbox-backfill-smoke.php
  api/bin/follow-notify-actor-name-smoke.php
  api/bin/notif-sender-resolve-smoke.php
  api/bin/quote-author-best-known-smoke.php
  api/bin/quote-media-placeholder-smoke.php
  api/bin/bite-queue-smoke.php
  api/bin/trend-tag-score-smoke.php
  api/bin/trends-network-smoke.php
  api/bin/follow-suggestion-exclusions-smoke.php
  api/bin/quote-url-glued-text-smoke.php
  api/bin/known-shared-inboxes-cache-smoke.php
  api/bin/instance-peers-smoke.php
  api/bin/actor-bot-doc-smoke.php
  api/bin/queue-media-draft-ref-smoke.php
  api/bin/scheduled-posts-smoke.php
  api/bin/local-boost-resolve-smoke.php
  api/bin/bsky-shadow-repost-smoke.php
  api/bin/bsky-hide-set-refresh-smoke.php
  api/bin/bsky-list-delete-sync-smoke.php
  api/bin/bsky-reply-parent-pending-smoke.php
  api/bin/bsky-observations-prune-smoke.php
  api/bin/cleanup-worker-rollback.php
  api/bin/maintenance-cache-smoke.php
  api/bin/session-prune-smoke.php
  api/bin/bsky-appview-takedown-smoke.php
  api/bin/bsky-self-thread-tip-smoke.php
  api/bin/bluemoji-facet-smoke.php
  api/bin/bsky-reply-strip-fedi-mentions-smoke.php
  api/bin/ask-authorization-smoke.php
  api/bin/bite-ingest-notify-smoke.php
  api/bin/notif-push-id-smoke.php
  api/bin/webpush-browser-subs-smoke.php
  api/bin/post-subscription-owner-smoke.php
  api/bin/deprioritize-queue-smoke.php
  api/bin/bg-saves-smoke.php
  api/bin/masto-context-no-as2-smoke.php
  api/bin/masto-acct-actor-memo-smoke.php
  api/bin/masto-search-card-cache-smoke.php
  api/bin/masto-search-fts-fast-smoke.php
  api/bin/bsky-thread-fragment-smoke.php
  api/bin/bsky-observation-refresh-smoke.php
  api/bin/classic-profile-redirect-smoke.php
  api/bin/guest-status-link-smoke.php
  api/bin/first-paint-after-shell-smoke.php
  api/bin/pretty-profile-lock-release-smoke.php
  api/bin/shell-static-assets-smoke.php
  api/bin/vaak-status-permalink-smoke.php
  api/bin/vaak-remote-profile-path-smoke.php
  api/bin/status-share-meta-smoke.php
  api/bin/profile-local-title-smoke.php
  api/bin/bsky-thread-no-federation-smoke.php
  api/bin/outbox-bsky-thread-smoke.php
  api/bin/bsky-thread-local-notify-smoke.php
  api/bin/cpu-index-smoke.php
  api/bin/deploy-canary-smoke.php
  api/bin/downrank-search-trends-smoke.php
  api/bin/bsky-notif-subject-backfill-smoke.php
  api/bin/bsky-notif-quote-reply-smoke.php
  api/bin/bsky-own-repost-profile-smoke.php
  api/bin/bsky-follow-carry-smoke.php
  api/bin/bsky-follow-mirror-smoke.php
  api/bin/bsky-engagement-policy-smoke.php
  api/bin/bsky-engagement-live-smoke.php
  api/bin/dm-workspace-smoke.php
  api/bin/dm-requests-smoke.php
  api/bin/bsky-dm-smoke.php
  api/bin/bsky-profile-cold-fill-smoke.php
  api/bin/remote-poll-smoke.php
  api/bin/reply-preview-smoke.php
  api/bin/remote-emoji-smoke.php
  api/bin/emoji-reactions-smoke.php
  api/bin/post-policy-smoke.php
  api/bin/bsky-segment-policy-smoke.php
  api/bin/fep8967-smoke.php
  api/bin/blocklist-sync-smoke.php
  api/bin/translate-smoke.php
  api/bin/ai-endpoint-guard-smoke.php
  api/bin/tag-fold-smoke.php
  api/bin/emoji-reaction-backfill-smoke.php
  api/bin/csp-smoke.php
  api/bin/reddit-json-feed-smoke.php
  api/bin/moltbook-feed-smoke.php
  api/bin/bsky-jetstream-media-smoke.php
  api/bin/jetstream-worker-smoke.php
  api/bin/bsky-backfill-no-federation-smoke.php
  api/bin/bsky-import-facets-smoke.php
  api/bin/bsky-import-media-smoke.php
  api/bin/bsky-import-actions-smoke.php
  api/bin/bsky-import-reply-parent-smoke.php
  api/bin/media-warm-lock-smoke.php
  api/bin/media-magick-coder-smoke.php
  api/bin/net-guard-smoke.php
  api/bin/model-media-smoke.php
  api/bin/net-guard-pin-smoke.php
  api/bin/masto-status-audience-smoke.php
  api/bin/dm-ask-parity-smoke.php
  api/bin/dm-reply-context-smoke.php
  api/bin/dm-media-smoke.php
  api/bin/follow-fallback-smoke.php
  api/bin/follow-repair-smoke.php
  api/bin/fanout-dead-host-smoke.php
  api/bin/fanout-lease-smoke.php
  api/bin/move-fanout-cap-smoke.php
  api/bin/fanout-sync-rust-smoke.php
  api/bin/fanout-actions-rust-smoke.php
  api/bin/publish-delivery-reaper-smoke.php
  api/bin/worker-lock-reaper-smoke.php
  api/bin/notif-paging-smoke.php
  api/bin/pachli-refresh-smoke.php
  api/bin/listenbrainz-smoke.php
  api/bin/nostr-smoke.php
  api/bin/home-bsky-index-smoke.php
  api/bin/bsky-feed-pin-uri-smoke.php
  api/bin/bsky-pin-split-root-smoke.php
  api/bin/bsky-link-card-smoke.php
  api/bin/bsky-profile-snapshot-smoke.php
  api/bin/signal-bsky-actor-smoke.php
  api/bin/home-signal-batch-smoke.php
  api/bin/list-picker-moderation-smoke.php
  api/bin/inbox-signature-smoke.php
  api/bin/inbox-key-refresh-smoke.php
  api/bin/inbox-ownership-smoke.php
  api/bin/inbox-flood-smoke.php
  api/bin/approval-network-smoke.php
  api/bin/inbox-quote-notify-dedupe-smoke.php
  api/bin/webpush-local-reply-dedupe-smoke.php
  api/bin/library-deletion-smoke.php
  api/bin/library-folder-capture.php
  api/bin/library-page-capture.php
  api/bin/library-privacy-capture.php
  api/bin/library-moderation-actions-smoke.php
  api/bin/library-privacy-admission-smoke.php
  api/bin/library-facts-independent-smoke.php
  api/bin/library-settings-durable-smoke.php
  api/bin/library-controller-action-smoke.php
  api/bin/library-native-bridge-test.php
  api/bin/profile-local-chrome-capture.php
  api/bin/profile-local-native-bridge-test.php
  api/bin/profile-remote-chrome-capture.php
  api/bin/profile-remote-native-bridge-test.php
  api/bin/profile-bsky-chrome-capture.php
  api/bin/profile-bsky-native-bridge-test.php
  api/bin/profile-guest-actions-capture.php
  api/bin/library-own-cw-smoke.php
  api/bin/migration-folder-reference-smoke.php
  api/bin/login-hardening-smoke.php
  api/bin/migration-php-reference-smoke.php
  api/bin/moderation-alias-cache-smoke.php
  api/bin/notif-bsky-subject-hydrate-smoke.php
  api/bin/notif-grouped-schema-smoke.php
  api/bin/notif-hidden-filter-smoke.php
  api/bin/notif-bsky-hide-list-smoke.php
  api/bin/masto-outbox-recovery-smoke.php
  api/bin/notif-deleted-undo-mute-smoke.php
  api/bin/masto-local-acct-smoke.php
  api/bin/notif-list-epoch-smoke.php
  api/bin/notif-projection-batch-smoke.php
  api/bin/notif-page-speed-smoke.php
  api/bin/notif-embed-audience-smoke.php
  api/bin/profile-instance-refresh-smoke.php
  api/bin/literal-account-isolation-smoke.php
  api/bin/bsky-record-owner-smoke.php
  api/bin/notif-db-page-parity-smoke.php
  api/bin/notif-reply-content-smoke.php
  api/bin/notif-reply-preview-smoke.php
  api/bin/phyrian-parity-smoke.php
  api/bin/phyrian-profile-card-smoke.php
  api/bin/phyrian-moments-smoke.php
  api/bin/phyrian-clans-smoke.php
  api/bin/phyrian-clans-migration-smoke.php
  api/bin/phyrian-tree-smoke.php
  api/bin/phyrian-grid-lineage-smoke.php
  api/bin/phyrian-sl-link-smoke.php
  api/bin/phyrian-rarity-smoke.php
  api/bin/pin-federation-behavior-smoke.php
  api/bin/public-doc-cache-smoke.php
  api/bin/pluraldawn-decode-smoke.php
  api/bin/menu-owner-reads-smoke.php
  api/bin/post-single-overflow-smoke.php
  api/bin/privacy-moderation-smoke.php
  api/bin/profile-native-first-paint-empty-test.php
  api/bin/profile-native-reply-test.php
  api/bin/profile-complete-fallback-cache-smoke.php
  api/bin/profile-reply-split-smoke.php
  api/bin/profile-posts-paging-smoke.php
  api/bin/profile-public-audience-smoke.php
  api/bin/quote-avatar-behavior-smoke.php
  api/bin/quote-target-count-smoke.php
  api/bin/recommendations-behavior-smoke.php
  api/bin/recommendation-bonus-smoke.php
  api/bin/recommendation-diversity-smoke.php
  api/bin/suggestion-scoring-smoke.php
  api/bin/interest-decay-smoke.php
  api/bin/recommendation-index-smoke.php
  api/bin/search-direct-undo-smoke.php
  api/bin/search-indexing-behavior-smoke.php
  api/bin/search-native-bridge-smoke.php
  api/bin/schema-probe-cache-smoke.php
  api/bin/search-quote-preview-boundary-smoke.php
  api/bin/settings-behavior-smoke.php
  api/bin/settings-parity-smoke.php
  api/bin/sidebar-signed-in-label-smoke.php
  api/bin/shadow-http-token-smoke.php
  api/bin/trends-response-cache-smoke.php
  api/bin/trending-open-ref-smoke.php
  api/bin/trend-sparkline-smoke.php
  api/bin/trend-numeric-tag-smoke.php
  api/bin/trend-post-media-smoke.php
  api/bin/trend-statuses-mixed-rank-smoke.php
  api/bin/timeline-newer-counter-smoke.php
  api/bin/timeline-cursor-smoke.php
  api/bin/timeline-head-handoff-smoke.php
  api/bin/timeline-quote-boost-smoke.php
  api/bin/quote-media-layout-smoke.php
  api/bin/wafrn-crosspost-smoke.php
  api/bin/interaction-twin-smoke.php
)

# Drivers for isolated PHP fixtures. They do not open Postgres or a worker.
other_tests=(
  api/bin/bsky-thread-http-smoke.py
  api/bin/privacy-audience-smoke.py
  api/bin/bsky-engagement-journal.py
)

for test in "${php_tests[@]}"; do
  echo "==> ${test}"
  "$runner" "$test"
done

echo "==> api/bin/search-native-callers-capture.php --check-only"
LIBRARY_FIXTURE_SOCKET='' VAAK_SEARCH_NATIVE_RENDER=0 "$runner" api/bin/search-native-callers-capture.php --check-only

if ! command -v python3 >/dev/null 2>&1; then
  echo "python3 is not on PATH" >&2
  exit 127
fi
for test in "${other_tests[@]}"; do
  echo "==> ${test}"
  python3 "$test"
done

if ! command -v node >/dev/null 2>&1; then
  echo "node is not on PATH" >&2
  exit 127
fi
node_tests=(
  api/bin/timeline-lookahead-regression.js
  api/bin/timeline-new-posts-poll-regression.js
  api/bin/notif-badge-poll-regression.js
  api/bin/notif-stream-nudge-regression.js
  api/bin/reply-no-reload-regression.js
  api/bin/edit-in-place-regression.js
  api/bin/reply-preview-regression.js
  api/bin/home-notifications-view-switch-regression.js
  api/bin/interaction-sync-regression.js
  api/bin/home-signal-dwell-regression.js
  api/bin/profile-end-label-regression.js
  api/bin/soft-nav-address-regression.js
  api/bin/paste-media-regression.js
  api/bin/home-feed-chip-regression.js
  api/bin/compose-quote-reset-regression.js
  api/bin/bsky-dm-status-regression.js
  api/bin/bsky-reply-no-mention-regression.js
  api/bin/search-refresh-leave-regression.js
)
for test in "${node_tests[@]}"; do
  echo "==> ${test}"
  node "$test"
done
echo "==> api/bin/notif-badge-poll-regression.js --without-abort-controller"
node api/bin/notif-badge-poll-regression.js --without-abort-controller

echo "standalone tests: $((${#php_tests[@]} + ${#other_tests[@]} + ${#node_tests[@]} + 2)) passed"
