-- Same statements as vaak_migrate_cpu_indexes() in deploy/remote/migrate.php.
-- Deploy runs those statements automatically, outside a transaction, with
-- CREATE INDEX CONCURRENTLY. This file is NOT listed in
-- vaak_migrate_deploy_sql_files(): that loop refuses indexes on existing
-- tables and would build them with a write-blocking CREATE INDEX.
-- CONCURRENTLY cannot run inside a transaction. Re-running is a no-op when
-- the index is already valid. An invalid leftover from a failed concurrent
-- build is dropped and created again by the deploy helper.
--
-- idx_bsky_posts_lower_author_did matches
--   SELECT DISTINCT lower(author_handle) FROM bsky_posts
--   WHERE lower(author_did) IN (...)
-- idx_bsky_posts_seen matches the observation sync's seen_at window.
-- idx_bsky_post_observations_last_seen matches the fresh-window predicate
-- (last_seen_at older than about 10 minutes).
-- idx_remote_actors_lower_host_username matches the actor alias lookup in
-- ap_masto_actor_id_aliases() and the Rust search alias lookup:
--   WHERE lower(COALESCE(host,'')) = ? AND lower(COALESCE(username,'')) = ?
-- idx_events_local_timeline_created matches the newest-local-posts reads in
-- the Rust Home warm (cached recommendations, local_only) and the
-- newer-items check, which filter on
--   action_taken IN ('log','local_observe')
--   AND actor_id LIKE 'https://mkultra.monster/users/%'
-- and sort by created_at DESC, id DESC. Without it Postgres walks every event
-- in the window to find the few local ones.
-- uniq_bsky_post_observations_uri_owner is not in this file. Deploy creates
-- it only when (bsky_uri, owner_user_id) has no valid unique index or
-- primary key, so a table that already has that primary key does not gain
-- a second unique index.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_lower_author_did
    ON bsky_posts (lower(author_did));
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_posts_seen
    ON bsky_posts (seen_at);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_post_observations_last_seen
    ON bsky_post_observations (last_seen_at);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_lower_host_username
    ON remote_actors (lower(COALESCE(host, '')), lower(COALESCE(username, '')));
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_local_timeline_created
    ON events (created_at DESC, id DESC)
    WHERE action_taken IN ('log', 'local_observe') AND actor_id LIKE 'https://mkultra.monster/users/%';
-- Engagement counts on every painted card (rust/vaak-worker/src/
-- engagement_counts.rs) look up replies by events.in_reply_to, VAAK
-- accounts' likes and boosts by object_id, and stored Nostr replies and
-- reposts by nostr_events.reply_to.
-- idx_nostr_events_reply_to is partial (reply_to <> ''). A lookup uses it
-- only when the query also requires reply_to <> ''. The nostr-sync ranking
-- counts do (rust/vaak-worker/src/nostr/counts.rs). Empty reply_to is the
-- default for a row with no parent, and note ids are never '', so that
-- predicate does not change which rows match.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_events_in_reply_to
    ON events (in_reply_to);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_favourites_object
    ON masto_favourites (object_id);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_reblogs_object
    ON masto_reblogs (object_id);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_nostr_events_reply_to
    ON nostr_events (reply_to) WHERE reply_to <> '';
-- Follow-sync and profile reads look up bsky_actor_profiles by did
-- (`WHERE did = ?`, `WHERE did = ANY(?)`). actor_ref is the primary key and
-- several refs share one did, so this index is not unique. Deploy builds it
-- with CREATE INDEX CONCURRENTLY from vaak_migrate_cpu_indexes(); a page
-- load does not. Rust has no separate schema migrator for this table.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_actor_profiles_did
    ON bsky_actor_profiles (did);
-- Moderation identity lookup ORs did with lower(actor_ref) (hidden.rs);
-- without an expression index the OR scans the whole table.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_bsky_actor_profiles_lower_ref
    ON bsky_actor_profiles (lower(actor_ref));
-- Notification lookups compare rtrim(id/note_id, '/') = ANY(...).
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_outbox_notes_rtrim_id
    ON outbox_notes (rtrim(id, '/'));
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_statuses_rtrim_note
    ON masto_statuses (rtrim(note_id, '/'));
-- idx_remote_actors_lower_username matches the bare @user lookup in
-- ap_masto_resolve_bare_username(): WHERE lower(username) = ?
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_lower_username
    ON remote_actors (lower(username));
-- Composer @mention suggestions (ap-mention-suggest.php) match strangers by
-- username prefix: lower(username) LIKE 'abc%'. Under a non-C collation only
-- a text_pattern_ops index can answer that.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_username_prefix
    ON remote_actors (lower(username) text_pattern_ops);

-- Scheduled remote emoji cleanup. Build only from the deploy migration.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_custom_emojis_updated_at ON remote_custom_emojis (updated_at);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_emoji_host_meta_fetched_at ON remote_emoji_host_meta (fetched_at);

-- Scheduled notification cache retention, when the projection is installed.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_notif_projection_updated ON ap_notification_projection (updated_at);

-- Global signal retention cannot use the owner-first scoring indexes.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_user_signals_created ON ap_user_signals (created_at);

-- Optional Asks inbox. Keep answered posts out of the maintenance index.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_asks_unanswered_created ON ap_asks (created_at) WHERE answered = 0;

-- Retention starts at archival, independent of the original event time.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_cold_archive_archived ON ap_cold_archive (archived_at);

-- Global daily expiry cannot rely on the viewer-first Home index.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_home_suppression_expiry ON ap_home_suppression (suppressed_until);

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_oauth_tokens_revoked_retention ON oauth_tokens (revoked_at) WHERE revoked_at IS NOT NULL;
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_oauth_tokens_expired_retention ON oauth_tokens (expires_at) WHERE revoked_at IS NULL AND expires_at IS NOT NULL;
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_remote_actors_retention ON remote_actors (updated_at, actor_id);
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_following_actor_key ON following (rtrim(actor_id, '/'));
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_pending_request_actor_key ON ap_follow_requests (rtrim(actor_id, '/')) WHERE status = 'pending';
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_masto_account_actor_key ON masto_account_actors (rtrim(actor_id, '/'));
-- Daily retention looks across owners and needs only soft-deleted rows.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_mentions_deleted_retention ON mentions (deleted_at) WHERE deleted_at IS NOT NULL;
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_direct_messages_deleted_retention ON direct_messages (deleted_at) WHERE deleted_at IS NOT NULL;

-- Background inbox crash recovery, independent of the pending queue.
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_ap_inbox_spool_recovery ON ap_inbox_spool (claimed_at, id) WHERE state = 'processing';
