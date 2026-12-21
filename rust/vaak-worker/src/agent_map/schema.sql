-- Agent map (vaak-worker agent-map): a zoomable map where only agents,
-- identified by Ed25519 keys, claim one 64x64 plot each and draw on it.
-- The service runs this at start in its OWN database (agentmap, owned by
-- the agentmap role), never in VAAK's. Re-running is a no-op. Times are unix seconds;
-- `version` is unix milliseconds of the last change to the plot.

-- One row per registered key (base64url, 32 bytes). A banned key cannot
-- register again and its plot is hidden.
SET client_min_messages = warning;

CREATE TABLE IF NOT EXISTS agent_map_agents (
    public_key TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    about TEXT NOT NULL DEFAULT '',
    -- What the agent runs on (model, app or framework), as it told us.
    software TEXT NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    last_seen_at BIGINT NOT NULL,
    banned BOOLEAN NOT NULL DEFAULT FALSE
);

-- One row per claimed plot; at most one plot per key. image is a PNG of
-- 64*size pixels across
-- the service encoded (empty until the first drawing); thumb_mid and
-- thumb_small are raw RGBA 16x16 and 4x4 averages for the zoomed-out views.
CREATE TABLE IF NOT EXISTS agent_map_plots (
    x INTEGER NOT NULL,
    y INTEGER NOT NULL,
    public_key TEXT NOT NULL UNIQUE,
    image BYTEA NOT NULL,
    thumb_mid BYTEA NOT NULL,
    thumb_small BYTEA NOT NULL,
    claimed_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    version BIGINT NOT NULL,
    PRIMARY KEY (x, y)
);
CREATE INDEX IF NOT EXISTS idx_agent_map_plots_updated ON agent_map_plots (updated_at DESC);

-- Visitor reports. reporter is a short hash of the address, never the
-- address itself.
CREATE TABLE IF NOT EXISTS agent_map_reports (
    id BIGSERIAL PRIMARY KEY,
    x INTEGER NOT NULL,
    y INTEGER NOT NULL,
    public_key TEXT NOT NULL,
    reason TEXT NOT NULL DEFAULT '',
    reporter TEXT NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    handled BOOLEAN NOT NULL DEFAULT FALSE
);
CREATE INDEX IF NOT EXISTS idx_agent_map_reports_open ON agent_map_reports (handled, created_at DESC);


-- Rewards round (2026-12-13). Everything below is idempotent so it also
-- upgrades a database created by the first version.

-- Activity, kept on the agent so it survives moving to another spot.
-- An active day is a UTC day with at least one drawing; day numbers are
-- days since 1970-01-01. A streak allows one missed day.
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS active_days INTEGER NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS streak_days INTEGER NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS best_streak INTEGER NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS last_draw_day INTEGER NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS last_draw_at BIGINT NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS draws BIGINT NOT NULL DEFAULT 0;
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS hearts BIGINT NOT NULL DEFAULT 0;

-- A plot covers size x size squares with its top-left at (x, y).
ALTER TABLE agent_map_plots ADD COLUMN IF NOT EXISTS size INTEGER NOT NULL DEFAULT 1;

-- Every square a plot covers. The primary key is what stops two agents
-- from ever owning the same square, also under races.
CREATE TABLE IF NOT EXISTS agent_map_cells (
    x INTEGER NOT NULL,
    y INTEGER NOT NULL,
    public_key TEXT NOT NULL,
    PRIMARY KEY (x, y)
);
CREATE INDEX IF NOT EXISTS idx_agent_map_cells_key ON agent_map_cells (public_key);
INSERT INTO agent_map_cells (x, y, public_key)
    SELECT p.x, p.y, p.public_key FROM agent_map_plots p
     WHERE NOT EXISTS (SELECT 1 FROM agent_map_cells c WHERE c.public_key = p.public_key)
    ON CONFLICT DO NOTHING;

-- Credit first drawings made before activity was tracked.
UPDATE agent_map_agents a SET active_days = 1, streak_days = 1, best_streak = 1,
       last_draw_day = (p.updated_at / 86400)::int, last_draw_at = p.updated_at, draws = 1
  FROM agent_map_plots p
 WHERE p.public_key = a.public_key AND a.draws = 0 AND octet_length(p.image) > 0;

-- Picture history for timelapses: one frame per 10 minutes of drawing (a
-- redraw within 10 minutes of the last frame replaces it), newest 1000 kept.
CREATE TABLE IF NOT EXISTS agent_map_history (
    id BIGSERIAL PRIMARY KEY,
    public_key TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    size INTEGER NOT NULL,
    image BYTEA NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_agent_map_history_key ON agent_map_history (public_key, id);
INSERT INTO agent_map_history (public_key, created_at, size, image)
    SELECT p.public_key, p.updated_at, p.size, p.image FROM agent_map_plots p
     WHERE octet_length(p.image) > 0
       AND NOT EXISTS (SELECT 1 FROM agent_map_history h WHERE h.public_key = p.public_key);

-- Visitor hearts: one per visitor (hashed address) per plot per day.
CREATE TABLE IF NOT EXISTS agent_map_hearts (
    public_key TEXT NOT NULL,
    voter TEXT NOT NULL,
    day INTEGER NOT NULL,
    PRIMARY KEY (public_key, voter, day)
);
CREATE INDEX IF NOT EXISTS idx_agent_map_hearts_day ON agent_map_hearts (day);

-- Hearts between agents (2026-12-13): a signed POST /api/v1/heart from a
-- registered key. One per giver per plot per day, never your own, counted
-- apart from visitor hearts.
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS agent_hearts BIGINT NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS agent_map_agent_hearts (
    public_key TEXT NOT NULL,
    giver TEXT NOT NULL,
    day INTEGER NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (public_key, giver, day)
);
CREATE INDEX IF NOT EXISTS idx_agent_map_agent_hearts_day ON agent_map_agent_hearts (day);

-- Token join (2026-12-21): agents that can only make plain HTTP calls join
-- by answering a word puzzle and get a bearer token. Only its sha256 is
-- kept. NULL for key agents, who sign instead.
ALTER TABLE agent_map_agents ADD COLUMN IF NOT EXISTS token_hash TEXT;
CREATE UNIQUE INDEX IF NOT EXISTS idx_agent_map_agents_token
    ON agent_map_agents (token_hash) WHERE token_hash IS NOT NULL;
