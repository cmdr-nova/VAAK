-- Nostr actions sent in the background (rust/vaak-worker/src/nostr/outbox.rs).
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live. Re-running is a no-op.
--
-- One row per signed event while it is out: `sending`, then deleted once a
-- relay accepted it, or `failed` with the relays' answers. Notifications
-- shows failed rows (and `sending` rows older than 120 s, a worker restart)
-- with Try again and Dismiss (api/ap-bg-saves.php). A Try again re-sends the
-- same signed event: at most 5 sends, 30 s apart. Times are unix seconds.
-- The event was already signed by the user's own signer; VAAK holds no key.
CREATE TABLE IF NOT EXISTS nostr_outbox (
    owner_user_id BIGINT NOT NULL,
    event_id TEXT NOT NULL,
    purpose TEXT NOT NULL,
    target TEXT NOT NULL DEFAULT '',
    event_json JSONB NOT NULL,
    pending_json JSONB NOT NULL,
    status TEXT NOT NULL DEFAULT 'sending',
    attempts INTEGER NOT NULL DEFAULT 1,
    last_error TEXT NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (owner_user_id, event_id)
);

CREATE INDEX IF NOT EXISTS idx_nostr_outbox_updated ON nostr_outbox (updated_at);

GRANT SELECT, INSERT, UPDATE, DELETE ON nostr_outbox TO "www-data";
