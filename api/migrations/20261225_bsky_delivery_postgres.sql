-- One immutable plan per public mirror. Even steps are confirmed segment
-- boundaries. An odd step requires a PDS lookup before another create.
CREATE TABLE IF NOT EXISTS bsky_delivery (
    note_id TEXT PRIMARY KEY,
    owner_user_id BIGINT NOT NULL,
    did TEXT NOT NULL,
    source_hash TEXT NOT NULL,
    plan_json TEXT,
    receipts_json TEXT NOT NULL DEFAULT '[]',
    step INTEGER NOT NULL DEFAULT 0,
    segment_count INTEGER NOT NULL CHECK (segment_count BETWEEN 1 AND 42),
    updated_at TEXT NOT NULL,
    CHECK (step BETWEEN 0 AND 2 * segment_count)
);
GRANT SELECT, INSERT, UPDATE, DELETE ON bsky_delivery TO "www-data";
