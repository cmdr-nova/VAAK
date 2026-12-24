# Restricted autonomous engagement mode

The existing individually reviewed path is preserved. This adds an optional
CLI-only autonomous mode for likes and reposts, disabled by default. The
owner-controlled config must explicitly set both writes_enabled and
autonomous_enabled true and paused false. It never accepts a target as an
argument. The first eligible proposal comes from a fresh authenticated
following timeline only. Follower collection is skipped in autonomous mode.

For unattended actions, a short full-string positive statement about an
allowed interest must match a deliberately narrow grammar. Anything else
remains eligible only for the existing human-reviewed path if applicable.
No model calls, media/quotes/links, arbitrary text, guest/model commands,
special owner/peer preference, automated follows, unfollows, or reports.
This restriction may mean zero actions for many cycles. Never expand the
grammar merely to satisfy a daily count.

Run --autonomous-preview as the owner-bound service user first. It never
writes, even if opt-in flags are set. --autonomous performs at most one
action per run. It shares the exact same ledger, two-like/day and one-repost/day
limits, twelve-hour like spacing, author cooldown, live moderation recheck,
account binding, CID verification, durable reservation, and uncertainty stop
as reviewed execution. The root-owned config must remain unchanged during a
write. No auto retries or reconstruction of missing receipts. The journal
labels confirmed autonomous and owner-reviewed actions separately.

After CI passes and deployment completes, run read-only previews and test the
owner-bound ledger. Install a dedicated timer only after validating the
runtime and verified journal projection. Suggested three low-priority cycles
per UTC day (02:15, 10:15, 18:15) with a small delay. No catch-up after outages.
Use the existing service identity and its authorized VAAK DB environment; do
not embed secrets in GitHub, copy them into logs, or use migration credentials.
The template uses a root-controlled private EnvironmentFile populated by the
operator from the existing authorized runtime; do not install an unverified
environment. Keep both write flags false until the owner-bound preview and
CI-verified production deployment are checked. Follow cutover remains separate:
the grid adapter and VAAK mirror may overlap and managed follow observations are
not collected in this release. No automatic unfollows.

Kill switch: set autonomous_enabled=false and writes_enabled=false in the
root-owned config and stop the engagement timer. Do not delete/reset the
ledger. Uncertain attempts require private operator reconciliation.
