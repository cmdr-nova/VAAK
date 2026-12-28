-- One job per notification incarnation. No push bodies, endpoints or credentials.
CREATE TABLE IF NOT EXISTS ap_inbox_push (
    id BIGSERIAL PRIMARY KEY,
    spool_id BIGINT NOT NULL,
    owner_user_id BIGINT NOT NULL,
    source_kind TEXT NOT NULL,
    source_id BIGINT NOT NULL,
    source_created TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    push_type TEXT NOT NULL,
    queued_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    due_at TIMESTAMPTZ DEFAULT now(),
    attempts INTEGER NOT NULL DEFAULT 0,
    outcome TEXT,
    sent JSONB NOT NULL DEFAULT '{}',
    UNIQUE (owner_user_id, source_kind, source_id, source_created)
);
CREATE INDEX IF NOT EXISTS idx_inbox_push_due ON ap_inbox_push (due_at,id) WHERE due_at IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_inbox_push_age ON ap_inbox_push (queued_at,id);
GRANT SELECT, INSERT, UPDATE, DELETE ON ap_inbox_push TO "www-data";
GRANT USAGE, SELECT ON SEQUENCE ap_inbox_push_id_seq TO "www-data";
