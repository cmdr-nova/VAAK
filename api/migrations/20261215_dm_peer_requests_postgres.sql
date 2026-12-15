-- Fediverse DM message requests (api/ap-db.php ap_dm_peer_gate). One row per
-- owner and peer once the owner pressed Accept or Decline on a request.
-- Peers without a row fall back to the rule: open if the owner follows them,
-- has sent them a DM, or they are on this server; otherwise a request.
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live; re-running is a no-op.
CREATE TABLE IF NOT EXISTS dm_peer_requests (
    owner_user_id BIGINT NOT NULL,
    peer_actor_id TEXT NOT NULL,
    state TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (owner_user_id, peer_actor_id)
);
GRANT SELECT, INSERT, UPDATE, DELETE ON dm_peer_requests TO "www-data";
