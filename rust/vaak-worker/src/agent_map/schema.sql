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

-- One row per claimed plot; at most one plot per key. image is a 64x64 PNG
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

