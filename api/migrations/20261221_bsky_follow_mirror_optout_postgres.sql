-- Opt-out for carrying VAAK follows over to Bluesky (api/ap-bsky.php,
-- ap_bsky_follow_mirror_reconcile and ap_bsky_follow_carry_enqueue).
-- Every account with Bluesky connected follows, on Bluesky, the local VAAK
-- accounts it follows here that have a Bluesky account. A row means this
-- user switched that off on ATmosphere. Replaces the older opt-in table
-- bsky_follow_carry_optin, which is no longer read.
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live. Re-running is a no-op once the table exists.
CREATE TABLE IF NOT EXISTS bsky_follow_mirror_optout (
    owner_user_id BIGINT PRIMARY KEY,
    disabled_at TEXT NOT NULL
);

GRANT SELECT, INSERT, UPDATE, DELETE ON bsky_follow_mirror_optout TO "www-data";
