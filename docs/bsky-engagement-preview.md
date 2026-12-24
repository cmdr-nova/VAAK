# Owner-scoped Bluesky engagement preview

This is stage one: an offline, no-inference selector, with no scheduled job,
network access, action queue calls, or account changes. Existing follow-back,
posting, moderation and messaging jobs are unchanged.

Use the CLI only with a private trusted snapshot and ledger, never a guest,
model, public endpoint, or user-supplied document:

    php api/bin/bsky-engagement-preview.php EXPECTED_DID < private-snapshot.json

The input is an object with snapshot and history. Both bind to the expected
owner DID. The snapshot includes owner_verified, moderation_verified, paused,
observed_at (Unix seconds), feed (up to 50 ATProto timeline items), followers
(up to 100 authenticated follower profile views), and managed_follows (up to
100 records). A managed follow has an actor view, origin engagement_confirmed,
and fifteen ordered daily observations with day (UTC Unix day), complete,
and follows_us. History has complete and attempts (kind, author_did, target,
at in Unix seconds). These flags are trusted adapter assertions, not evidence
that the CLI itself verified the account or network. Never pass raw public
content as the envelope. Preserve the history across restarts.

The proposal output contains only action, owner-independent subject reference,
topic and status, not raw content or credentials. It never claims an action
was submitted. Limits: two likes/day with twelve hours between attempts, one
boost/day, two follow proposals/day, seven days between actions toward the
same author, no duplicate subject. Only recent top-level text posts in the
following feed are eligible. Followers need an interest match and a verified
reciprocal viewer relation. No manual follow is ever proposed for removal.
Unfollow review requires a verified managed follow and fifteen complete
consecutive UTC-day observations of absence; incomplete or renewed
relationships suppress the proposal. Topic matching is deliberately narrow
and insufficient as a standalone content-safety classifier for live actions.

Before enabling:
- Bind the trusted snapshot collector to one configured VAAK user and immutable
  DID, verify authenticated viewer state, complete moderation/hidden-author
  filtering and fresh evidence. Check the existing VAAK-to-Bluesky follow
  mirror and Shana's separate grid follow-back adapter; no overlapping writers.
- Keep owner policy, history and journal private; report only verified receipts.
  Do not save credentials or raw posts in Obsidian.
- Add a single-flight durable reservation ledger, execution-time DID and
  policy recheck, explicit pause/kill switch, expiry, deduplication and stable
  idempotency keys. Use the existing owner-scoped queue and confirm actual
  PDS record receipts; never treat optimistic frontend state as success.
- Validate actual post content/context on recheck. No automatic unfollows;
  preserve manual and externally created relationships. Human review remains
  separate from all moderation/reporting flows.
- Run synthetic and private read-only previews before any scheduled writes.
  CI passing this PR certifies the preview only, not the live collector,
  writer, or Obsidian integration.

No changes to Rubedo's generic daemon, OpenSim, private brain routing, or
LunaPrime are needed for this preview. The owning account layer is VAAK.
