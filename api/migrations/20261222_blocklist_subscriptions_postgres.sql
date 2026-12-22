-- Server block-list subscriptions (api/ap-blocklist-sync.php, Admin > Block
-- lists). A subscription is a shared domain block list (Mastodon CSV export
-- or one domain per line) that VAAK keeps in step with ap_blocks.
-- blocklist_subscription_entries records which ap_blocks rows a list added,
-- so a sync or an unsubscribe only ever removes those, never a block an admin
-- made by hand.
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live. Re-running is a no-op once the tables exist.
CREATE TABLE IF NOT EXISTS blocklist_subscriptions (
    id BIGSERIAL PRIMARY KEY,
    url TEXT NOT NULL UNIQUE,
    apply_as TEXT NOT NULL DEFAULT 'list',
    enabled SMALLINT NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL,
    last_synced_at TEXT,
    last_status TEXT,
    last_count INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS blocklist_subscription_entries (
    subscription_id BIGINT NOT NULL,
    domain TEXT NOT NULL,
    kind TEXT NOT NULL,
    added_at TEXT NOT NULL,
    PRIMARY KEY (subscription_id, domain)
);

CREATE INDEX IF NOT EXISTS idx_blocklist_entries_domain ON blocklist_subscription_entries (domain);

GRANT SELECT, INSERT, UPDATE, DELETE ON blocklist_subscriptions TO "www-data";
GRANT USAGE, SELECT ON SEQUENCE blocklist_subscriptions_id_seq TO "www-data";
GRANT SELECT, INSERT, UPDATE, DELETE ON blocklist_subscription_entries TO "www-data";
