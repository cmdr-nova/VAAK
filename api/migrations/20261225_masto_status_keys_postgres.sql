-- Account-scoped POST /api/v1/statuses reservations. No raw headers or cached responses.
CREATE TABLE IF NOT EXISTS masto_status_keys (
    owner_user_id BIGINT NOT NULL,
    key_hash TEXT NOT NULL,
    input_hash TEXT NOT NULL,
    object_id TEXT NOT NULL,
    kind TEXT NOT NULL CHECK (kind IN ('status', 'dm')),
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    completed INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (owner_user_id, key_hash)
);
CREATE INDEX IF NOT EXISTS idx_masto_status_keys_expiry ON masto_status_keys (expires_at);
GRANT SELECT, INSERT, UPDATE, DELETE ON masto_status_keys TO "www-data";
