-- Per-post "who can reply" and "who can quote" (api/ap-post-policy.php),
-- picked in the composer or sent as quote_approval_policy over the Mastodon
-- API. No row = the account-wide setting (actor_profile.reply_policy /
-- quote_policy). Values: anyone | followers | nobody.
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live. Re-running is a no-op once the table exists.
CREATE TABLE IF NOT EXISTS post_interaction_policies (
    note_id TEXT PRIMARY KEY,
    owner_actor_id TEXT NOT NULL,
    reply_policy TEXT NOT NULL,
    quote_policy TEXT NOT NULL,
    created_at TEXT NOT NULL
);

GRANT SELECT, INSERT, UPDATE, DELETE ON post_interaction_policies TO "www-data";
