#!/usr/bin/env bash
# Push new agent map reports to a phone through the same ntfy topic as VAAK's
# integrity alerts. Runs as root from agent-map-report-alert.timer; reads the
# map only through its own admin CLI as the agentmap user, so the map service
# itself stays sandboxed (it has no outside network access).
#
# Config: VAAK_ALERT_NTFY_URL (and optional VAAK_ALERT_NTFY_TOKEN) from
# /etc/mkultra/vaak-alert.env, parsed, never sourced. No URL: does nothing.
# State: the last report id already announced, in
# /var/lib/agent-map-alert/last-id. A failed push is retried next run.
set -uo pipefail

ENV_FILE="${VAAK_ALERT_ENV_FILE:-/etc/mkultra/vaak-alert.env}"
STATE_DIR="${AGENT_MAP_ALERT_STATE_DIR:-/var/lib/agent-map-alert}"
STATE="${STATE_DIR}/last-id"
BIN="${AGENT_MAP_BIN:-/usr/local/bin/vaak-worker}"
MAP_URL="${AGENT_MAP_URL:-https://agents.mkultra.monster}"

conf() {
  [[ -r "${ENV_FILE}" ]] || return 0
  sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "${ENV_FILE}" | tail -1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}
url="$(conf VAAK_ALERT_NTFY_URL)"
token="$(conf VAAK_ALERT_NTFY_TOKEN)"
[[ -n "${url}" ]] || exit 0
[[ "${url}" =~ ^https://[^[:space:]]+$ ]] || { echo "agent_map_alert_bad_url" >&2; exit 0; }

last=0
[[ -r "${STATE}" ]] && read -r last <"${STATE}"
[[ "${last}" =~ ^[0-9]+$ ]] || last=0

out="$(runuser -u agentmap -- "${BIN}" agent-map-admin new-reports "${last}" 2>/dev/null)" || {
  echo "agent_map_alert_query_failed" >&2; exit 0; }
read -r max count <<<"$(printf '%s\n' "${out}" | head -1)"
[[ "${max}" =~ ^[0-9]+$ && "${count}" =~ ^[0-9]+$ ]] || exit 0
(( count > 0 )) || { mkdir -p "${STATE_DIR}"; echo "${max}" >"${STATE}"; exit 0; }

lines="$(printf '%s\n' "${out}" | tail -n +2 | awk -F'\t' '{ r = ($3 == "" ? "(no reason given)" : $3); print $1 "  " $2 ": " r }')"
more=""
(( count > 5 )) && more=$'\n'"…and $((count - 5)) more"
body="${lines}${more}

Review: sudo -u agentmap vaak-worker agent-map-admin reports"
first_xy="$(printf '%s\n' "${out}" | sed -n 2p | cut -f1)"

args=(-fsS --max-time 15 --retry 2 -o /dev/null
  -H "Title: Agent map: ${count} new report(s)" -H "Priority: 4" -H "Tags: triangular_flag_on_post"
  --data-binary @-)
[[ "${first_xy}" =~ ^[0-9]+,[0-9]+$ ]] && args+=(-H "Click: ${MAP_URL}/#${first_xy}")
[[ -n "${token}" ]] && args+=(-H "Authorization: Bearer ${token}")

if printf '%s\n' "${body}" | curl "${args[@]}" "${url}"; then
  mkdir -p "${STATE_DIR}"
  echo "${max}" >"${STATE}.tmp.$$" && mv -f "${STATE}.tmp.$$" "${STATE}"
  echo "agent_map_alert_sent ${count}"
else
  echo "agent_map_alert_send_failed" >&2
fi
