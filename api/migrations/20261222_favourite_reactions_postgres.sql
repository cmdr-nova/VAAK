-- Emoji reactions this account sent (api/ap-reactions.php). VAAK reacts the
-- way Misskey does: a Like carrying the emoji in `content` and
-- `_misskey_reaction`, so Mastodon still sees a like. A row sits beside the
-- account's masto_favourites row for the same post; no row = a plain like.
-- deploy/remote/migrate.php applies this file as the schema owner before the
-- release goes live. Re-running is a no-op once the table exists.
CREATE TABLE IF NOT EXISTS masto_favourite_reactions (
    owner_user_id BIGINT NOT NULL,
    status_id TEXT NOT NULL,
    object_id TEXT NOT NULL DEFAULT '',
    emoji TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    PRIMARY KEY (owner_user_id, status_id)
);
CREATE INDEX IF NOT EXISTS idx_masto_favourite_reactions_object ON masto_favourite_reactions (owner_user_id, object_id);

GRANT SELECT, INSERT, UPDATE, DELETE ON masto_favourite_reactions TO "www-data";
