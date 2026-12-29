#!/usr/bin/env bash
# PHP smokes that need PostgreSQL, Redis, and the Rust shadow HTTP worker.
#
# CI runs this against throwaway postgres:16 and redis:7 service containers.
# Locally, point it at disposable instances only; it creates a schema in
# VAAK_CI_DB and writes fixture rows there.
#
# Inputs (CI defaults):
#   PGHOST, PGPORT, PGUSER     TCP connection used by psql and the schema steps
#   VAAK_CI_DB                 empty database to build (vaak_ci)
#   LIBRARY_FIXTURE_SOCKET     Unix socket directory of the same server, under
#                              /tmp/ (direct-partial-blocks and the Postgres copy
#                              of search-direct-undo use database "postgres")
#   VAAK_REDIS_DSN             Redis for PHP; the worker uses DB 0 and 1 on it
#   VAAK_WORKER_BIN            built vaak-worker binary
#
# Schema: .github/scripts/pg-ci-schema.php stages the legacy tables, then
# deploy/remote/migrate.php applies the PostgreSQL migrations as on deploy.
# recommendation-index-parallel-smoke.php then builds the recommendation
# indexes on this server with parallel maintenance workers forced on,
# including the invalid-index rebuild.
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
runner="${root}/api/bin/php-policy-test"

export PGHOST="${PGHOST:-127.0.0.1}"
export PGPORT="${PGPORT:-5432}"
export PGUSER="${PGUSER:-postgres}"
db="${VAAK_CI_DB:-vaak_ci}"
socket="${LIBRARY_FIXTURE_SOCKET:-/tmp/vaak-pg-socket}"
redis_dsn="${VAAK_REDIS_DSN:-redis://127.0.0.1:6379/0}"
worker_bin="${VAAK_WORKER_BIN:-${root}/rust/target/debug/vaak-worker}"
worker_port="${VAAK_CI_WORKER_PORT:-18787}"
work="$(mktemp -d)"

case "$PGHOST" in
  127.0.0.1|localhost) ;;
  *) echo "refusing non-loopback PGHOST ${PGHOST}" >&2; exit 2 ;;
esac
if [[ ! -S "${socket}/.s.PGSQL.${PGPORT}" ]]; then
  echo "no PostgreSQL socket at ${socket}/.s.PGSQL.${PGPORT}" >&2
  exit 2
fi
if [[ ! -x "$worker_bin" ]]; then
  echo "missing vaak-worker binary ${worker_bin}" >&2
  exit 127
fi
redis_hostport="${redis_dsn#redis://}"
redis_hostport="${redis_hostport%%/*}"

worker_pid=""
profile_pid=""
inbox_pid=""
stub_pid=""
fanout_pid=""
cleanup() {
  if [[ -n "$worker_pid" ]]; then
    kill "$worker_pid" 2>/dev/null || true
    wait "$worker_pid" 2>/dev/null || true
  fi
  for pid in "$profile_pid" "$inbox_pid" "$stub_pid" "$fanout_pid"; do
    if [[ -n "$pid" ]]; then
      kill "$pid" 2>/dev/null || true
      wait "$pid" 2>/dev/null || true
    fi
  done
  rm -rf "$work"
}
trap cleanup EXIT

VAAK_WORKER_BIN="$worker_bin" "$runner" api/bin/wafrn-catalog-smoke.php
VAAK_WORKER_BIN="$worker_bin" "$runner" api/bin/threads-wire-smoke.php

export AP_DB_DSN="pgsql:host=${PGHOST};port=${PGPORT};dbname=${db};user=${PGUSER}"
export VAAK_REDIS_DSN="$redis_dsn"
"$runner" api/bin/bsky-dm-status-redis-smoke.php
export LIBRARY_FIXTURE_SOCKET="$socket"

echo "==> schema"
if [[ -n "$(psql -tAc "SELECT 1 FROM pg_database WHERE datname = '${db}'" postgres)" ]]; then
  echo "database ${db} already exists; use an empty server" >&2
  exit 2
fi
psql -v ON_ERROR_STOP=1 -q -d postgres <<SQL
CREATE DATABASE ${db};
DO \$\$ BEGIN
  -- Additive migrations grant to the PHP-FPM role.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'www-data') THEN
    CREATE ROLE "www-data" LOGIN;
  END IF;
END \$\$;
SQL
# The scheduled follow warmer uses a separate connection and needs real
# relations. Keep its deliberate missing-column test outside the app schema.
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_follow_cache_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  FOLLOW_CACHE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_follow_cache_fixture" \
  "$runner" api/bin/bsky-followed-cache-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_bsky_prune_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  BSKY_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_bsky_prune_fixture" \
  "$runner" api/bin/bsky-cache-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_observations_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  BSKY_OBSERVATIONS_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_observations_fixture" \
  "$runner" api/bin/bsky-observations-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_sweep_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  BSKY_SWEEP_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_sweep_fixture" \
  "$runner" api/bin/bsky-gone-plan-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_preview_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  PREVIEW_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_preview_fixture" \
  "$runner" api/bin/preview-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_emoji_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  EMOJI_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_emoji_fixture" \
  "$runner" api/bin/emoji-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_projection_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  PROJECTION_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_projection_fixture" \
  "$runner" api/bin/notification-projection-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_key_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  STATUS_KEY_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_key_fixture" \
  "$runner" api/bin/masto-status-key-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_signal_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  SIGNAL_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_signal_fixture" \
  "$runner" api/bin/signal-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_home_expiry_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  HOME_EXPIRY_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_home_expiry_fixture" \
  "$runner" api/bin/home-suppression-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_soft_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  SOFT_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_soft_fixture" \
  "$runner" api/bin/soft-delete-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_oauth_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  OAUTH_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_oauth_fixture" \
  "$runner" api/bin/oauth-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_inbox_retention_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  INBOX_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_inbox_retention_fixture" \
  "$runner" api/bin/inbox-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_actor_retention_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  ACTOR_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_actor_retention_fixture" \
  "$runner" api/bin/actor-prune-rust-smoke.php
tmp_cache_fixture="$(mktemp -d "$work/vaak-tmp-fixture.XXXXXXXX")"
VAAK_WORKER_BIN="$worker_bin" "$runner" -d "sys_temp_dir=$tmp_cache_fixture" api/bin/tmp-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_ask_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  ASK_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_ask_fixture" \
  "$runner" api/bin/ask-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_archive_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  ARCHIVE_PRUNE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_archive_fixture" \
  "$runner" api/bin/cold-archive-prune-rust-smoke.php
psql -v ON_ERROR_STOP=1 -q -d postgres -c 'CREATE DATABASE vaak_move_fixture'
AP_DB_USER="$PGUSER" AP_DB_PASSWORD="${PGPASSWORD:-}" VAAK_WORKER_BIN="$worker_bin" \
  ARCHIVE_MOVE_TEST_DSN="pgsql:host=127.0.0.1;port=${PGPORT};dbname=vaak_move_fixture" \
  "$runner" api/bin/archive-move-rust-smoke.php
PROJECTION_WRITE_TEST_DSN="$AP_DB_DSN" "$runner" api/bin/notif-projection-batch-smoke.php
MAINTENANCE_TEST_PG_DSN="$AP_DB_DSN" "$runner" api/bin/maintenance-cache-smoke.php
VAAK_WORKER_BIN="$worker_bin" FOLLOW_FALLBACK_TEST_DSN="$AP_DB_DSN" "$runner" api/bin/follow-fallback-smoke.php
php .github/scripts/pg-ci-schema.php
printf 'AP_DB_DSN=%s\n' "$AP_DB_DSN" > "${work}/migrate.env"
VAAK_MIGRATE_ENV="${work}/migrate.env" php deploy/remote/migrate.php --api-root=api
# Schema probes are cached in Redis per release; drop the bootstrap snapshot.
php -r '$r = new Redis(); [$h, $p] = explode(":", $argv[1]) + [1 => 6379]; $r->connect($h, (int) $p); $r->flushAll();' "$redis_hostport"

# Owner 1 is the default owner of every *-client smoke and the worker.
psql -v ON_ERROR_STOP=1 -q -o /dev/null -d "$db" <<'SQL'
INSERT INTO ap_users (id, username, email, password_hash, actor_key, actor_id, is_admin, created_at, updated_at)
VALUES (1, 'ci_owner', 'ci-owner@vaak.test', 'unused', 'ci_owner', 'https://vaak.test/users/ci_owner', 1,
        '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z');
SELECT setval(pg_get_serial_sequence('ap_users', 'id'), 1);
INSERT INTO actor_profile (actor_key, name, summary, updated_at)
VALUES ('ci_owner', 'CI owner', '', '2026-01-01T00:00:00Z');
SQL

echo "==> api/bin/recommendation-index-parallel-smoke.php"
"$runner" api/bin/recommendation-index-parallel-smoke.php

echo "==> vaak-worker serve"
mkdir -p "${work}/worker"
# The worker refuses /shadow/* without a token; the PHP smokes send the same one.
export VAAK_SHADOW_HTTP_TOKEN="${VAAK_SHADOW_HTTP_TOKEN:-php-db-smokes-$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')}"
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=warn "$worker_bin" serve --bind "127.0.0.1:${worker_port}" &
worker_pid=$!
rust_url="http://127.0.0.1:${worker_port}"
for _ in $(seq 1 60); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${rust_url}/healthz"; then
    break
  fi
  if ! kill -0 "$worker_pid" 2>/dev/null; then
    echo "vaak-worker exited" >&2
    exit 1
  fi
  sleep 1
done

run() {
  echo "==> $*"
  "$@"
}

run "$runner" api/bin/normalize-fixture-smoke.php
run "$runner" api/bin/masto-home-tag-index-smoke.php
VAAK_DOWNRANK_DATABASE_URL="$AP_DB_DSN" run "$runner" api/bin/downrank-parity-smoke.php
VAAK_ADMIN_PARITY_DATABASE_URL="$AP_DB_DSN" VAAK_ADMIN_PARITY_RUST_URL="$rust_url" \
  run "$runner" api/bin/admin-safety-smoke.php
VAAK_LIBRARY_CLIENT_RUST_URL="$rust_url" run "$runner" api/bin/library-client-smoke.php
VAAK_PRIVATE_SURFACES_RUST_URL="$rust_url" run "$runner" api/bin/private-surfaces-client-smoke.php
VAAK_SEARCH_CONTRACT_RUST_URL="$rust_url" run "$runner" api/bin/search-parity-smoke.php
VAAK_SETTINGS_CLIENT_RUST_URL="$rust_url" run "$runner" api/bin/settings-client-smoke.php
VAAK_YOU_CLIENT_RUST_URL="$rust_url" run "$runner" api/bin/you-client-smoke.php
VAAK_YOU_INTEGRATIONS_RUST_URL="$rust_url" run "$runner" api/bin/you-integrations-client-smoke.php
run "$runner" api/bin/search-direct-undo-smoke.php
UNDO_FIXTURE_WIDTH=BIGINT run "$runner" api/bin/search-direct-undo-smoke.php
run "$runner" api/bin/direct-partial-blocks-smoke.php
run "$runner" api/bin/job-runner-smoke.php
run "$runner" api/bin/masto-request-budget-smoke.php

# Complete-profile routes stay unregistered on the worker above. This process
# gets a one-shot secret so the parity smoke can call them. The secret is not
# printed. The production budget default is 1000ms. A debug CI worker spent
# ~480ms before the old 250ms ceiling fired, so this process keeps the budget
# and raises it. The worker reads the variable; the smoke process cannot.
profile_port="${VAAK_CI_PROFILE_PORT:-18788}"
profile_secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
profile_budget_ms="${VAAK_PROFILE_COMPLETE_BUDGET_MS:-5000}"
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent \
  VAAK_PROFILE_COMPLETE_NATIVE=1 VAAK_PROFILE_COMPLETE_SECRET="$profile_secret" \
  VAAK_PROFILE_COMPLETE_BUDGET_MS="$profile_budget_ms" \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream-profile" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=debug "$worker_bin" serve --bind "127.0.0.1:${profile_port}" &
profile_pid=$!
profile_url="http://127.0.0.1:${profile_port}"
for _ in $(seq 1 60); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${profile_url}/healthz"; then
    break
  fi
  if ! kill -0 "$profile_pid" 2>/dev/null; then
    echo "profile vaak-worker exited" >&2
    exit 1
  fi
  sleep 1
done
VAAK_PROFILE_PARITY_RUST_URL="$profile_url" VAAK_PROFILE_COMPLETE_SECRET="$profile_secret" \
  VAAK_PROFILE_COMPLETE_BUDGET_MS="$profile_budget_ms" \
  run "$runner" api/bin/profile-complete-parity-smoke.php

# Rust inbox front door (cutover F2): its own worker with the switch on, and
# a php -S stand-in for the PHP inbox it forwards to.
stub_port="${VAAK_CI_INBOX_STUB_PORT:-18799}"
php -S "127.0.0.1:${stub_port}" api/bin/inbox-forward-stub-fixture.php >"${work}/stub.log" 2>&1 &
stub_pid=$!
inbox_port="${VAAK_CI_INBOX_PORT:-18798}"
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent \
  VAAK_INBOX_RUST_ACCEPT=1 VAAK_INBOX_RUST_KEY_FETCH=1 VAAK_INBOX_ROUTE_SHADOW=1 VAAK_INBOX_ROUTE_RELAY_SHADOW=100 VAAK_AP_SIGNING_KEY=/nonexistent VAAK_INBOX_PHP_URL="http://127.0.0.1:${stub_port}" \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream-inbox" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=warn "$worker_bin" serve --bind "127.0.0.1:${inbox_port}" &
inbox_pid=$!
inbox_url="http://127.0.0.1:${inbox_port}"
for _ in $(seq 1 60); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${inbox_url}/healthz"; then
    break
  fi
  if ! kill -0 "$inbox_pid" 2>/dev/null; then
    echo "inbox vaak-worker exited" >&2
    exit 1
  fi
  sleep 1
done
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-rust-accept-smoke.php
kill "$inbox_pid" 2>/dev/null || true
wait "$inbox_pid" 2>/dev/null || true

# Rust Delete routing (cutover F3 switch): a second worker with it on.
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent \
  VAAK_INBOX_RUST_ACCEPT=1 VAAK_INBOX_ROUTE_DELETE=1 VAAK_AP_SIGNING_KEY=/nonexistent VAAK_INBOX_PHP_URL="http://127.0.0.1:${stub_port}" \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream-inbox-route" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=warn "$worker_bin" serve --bind "127.0.0.1:${inbox_port}" &
inbox_pid=$!
for _ in $(seq 1 60); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${inbox_url}/healthz"; then
    break
  fi
  if ! kill -0 "$inbox_pid" 2>/dev/null; then
    echo "inbox route vaak-worker exited" >&2
    exit 1
  fi
  sleep 1
done
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-delete-smoke.php
kill "$inbox_pid" 2>/dev/null || true
wait "$inbox_pid" 2>/dev/null || true

# Rust Undo, mention-Delete, like, boost, follow and Create routing (cutover F4-F6, F8 switch): a third worker with them on.
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent \
  VAAK_INBOX_RUST_ACCEPT=1 VAAK_INBOX_ROUTE_DELETE=1 VAAK_INBOX_ROUTE_DELETE_MENTIONS=1 VAAK_INBOX_ROUTE_UNDO=1 VAAK_INBOX_ROUTE_LIKE=1 VAAK_INBOX_ROUTE_BOOST=1 VAAK_INBOX_ROUTE_FOLLOW=1 VAAK_INBOX_ROUTE_CREATE=1 VAAK_INBOX_ROUTE_CREATE_RELAYED=1 \
  VAAK_AP_SIGNING_KEY=/nonexistent VAAK_INBOX_PHP_URL="http://127.0.0.1:${stub_port}" \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream-inbox-undo" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=warn "$worker_bin" serve --bind "127.0.0.1:${inbox_port}" &
inbox_pid=$!
for _ in $(seq 1 60); do
  if php -r 'exit(@file_get_contents($argv[1]) === false ? 1 : 0);' "${inbox_url}/healthz"; then
    break
  fi
  if ! kill -0 "$inbox_pid" 2>/dev/null; then
    echo "inbox undo vaak-worker exited" >&2
    exit 1
  fi
  sleep 1
done
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-undo-smoke.php
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-like-smoke.php
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-boost-smoke.php
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-follow-smoke.php
VAAK_INBOX_RUST_URL="$inbox_url" run "$runner" api/bin/inbox-route-create-smoke.php

# Rust fan-out delivery (cutover D2): seed the queue, then a worker with the
# switch on works it. Nothing it is given resolves, so no request leaves CI.
run "$runner" api/bin/fanout-rust-delivery-smoke.php --seed
fanout_port="${VAAK_CI_FANOUT_PORT:-18797}"
VAAK_ENV_FILE=/nonexistent VAAK_PHYRIAN_BRIDGE_ENV_FILE=/nonexistent VAAK_FANOUT_DELIVERY_RUST=1 VAAK_FANOUT_SYNC_RUST=1 \
  VAAK_DATABASE_URL="postgresql://${PGUSER}@${PGHOST}:${PGPORT}/${db}" \
  VAAK_REDIS_URL="redis://${redis_hostport}/0" VAAK_REDIS_QUEUE_URL="redis://${redis_hostport}/1" \
  VAAK_JETSTREAM_STATE="${work}/worker/jetstream-fanout" VAAK_NOTIF_CACHE_DIR="${work}/worker" \
  RUST_LOG=warn "$worker_bin" serve --bind "127.0.0.1:${fanout_port}" &
fanout_pid=$!
run "$runner" api/bin/fanout-rust-delivery-smoke.php --check
kill "$fanout_pid" 2>/dev/null || true
wait "$fanout_pid" 2>/dev/null || true
fanout_pid=""

VAAK_SMOKE_DSN="$AP_DB_DSN" run "$runner" api/bin/banned-account-server-block-smoke.php
# Last: it empties the Nostr tables of this disposable database.
NOSTR_E2E_PG_DSN="$AP_DB_DSN" run "$runner" api/bin/nostr-trend-tags-smoke.php

echo "db smokes: 19 passed"
