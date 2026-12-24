# Live engagement adapter: guarded initial rollout

This follow-up adds the live, authenticated collector, durable single-action
execution, and a private receipt projection. It is **not enabled by deploy**.
No inference calls, public endpoint, new tokens, report actions, DMs or
unfollow writes are introduced. The previous preview selector stays unchanged.

## Operator setup (after CI and deployment)

Provision /etc/vaak-engagement as root-owned non-writable by the service
user, with config.json root-owned mode 0640 and readable by that user.
Use one existing VAAK owner identity, never select it using request input:
username, integer owner_id, exact did, exact HTTPS pds, paused=false,
writes_enabled=false, follow_cutover_verified=false. The config contains no
credentials. Use the existing VAAK service environment (not a new token).
Provision /var/lib/vaak-engagement as a dedicated service-owned directory,
mode 0700, with a backed-up ledger; do not reinitialize an existing ledger.

As the VAAK service user using its normal service environment, run the source
CLI with --init once; --preview collects at most 40 timeline entries and 50
followers from the pinned PDS. It prints only proposal IDs, subjects and
interest labels. The PDS getSession must prove the linked DID. All current
local moderation data reads must succeed; no public AppView fallback. A
missing eligible candidate is not a reason to expand limits or relax checks.

Initial writes are individually reviewed. To approve exactly one proposal,
inspect its actual current post/profile, set writes_enabled=true and
approved_id to its displayed hash in the root-owned config with integer
approval_expires_at no more than five minutes away, then invoke
--apply-reviewed HASH once. Set writes_enabled=false and remove approval
afterward. Never run --apply-reviewed from a guest, model, HTTP endpoint, or
timer during rollout. The action must still be a fresh eligible proposal
with the same DID, subject and CID. Follow actions additionally require
follow_cutover_verified=true; leave false while the old grid adapter or
mirror could overlap.

The adapter deliberately uses the existing pinned PDS transport directly
for a single createRecord rather than the generic asynchronous queue,
whose retries could outlive approval or account binding. It checks for
overlapping pending queue work, locks the ledger and fsyncs a reservation
before the single attempt. It verifies the actual created own record using
getRecord and exact CID/subject. No automatic retry or deletion; uncertain
attempts halt all later writes pending operator reconciliation. A successful
HTTP response alone is not a receipt. Manual concurrent actions outside this
job cannot be globally locked; keep the initial rollout operator-driven.

## Private journal

The Python projection in api/bin/bsky-engagement-journal.py exposes
read_ledger(path, uid) and render_confirmed(ledger, expected_did, now).
Import it in the existing root-only, network-disabled social activity journal
after CI and deployment. Use the verified service UID and DID; preserve the
existing Luna and manual Shana receipt sources. Append only returned lines
under Shana. It validates shape and exact author/subject links, omits
unconfirmed attempts, raw post text, credentials and arbitrary Markdown.
No public route, no separate Obsidian secret or new sync mechanism.

## Further rollout prerequisites

The independent follow-back adapter currently overlaps with Bluesky follow
mirroring: disable only its overlapping follow behavior after verifying
scope, preserve replies, and then explicitly set follow_cutover_verified.
No managed follow absence observations are collected yet; the prior offline
policy supports review-only unfollow proposals, but live review collection
requires daily authenticated relationship observations for 15 consecutive
days. No automatic unfollow. Automated likes and reposts require additional
content-safety validation and a separately authorized scheduled write mode;
this PR only allows explicit, expiring owner approval of individual actions.
The journal projection must be wired into the existing Obsidian service
after deployment; no service or timer is installed by this patch.
