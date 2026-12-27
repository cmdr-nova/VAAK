-- Shared by the Rust worker, dry run and PHP rollback. A handle match can
-- only veto deletion. It never links, renames or merges two identities.
ra.updated_at < ?
AND NOT EXISTS (
    WITH protected AS NOT MATERIALIZED (
        SELECT rtrim(actor_id, '/') AS actor_key FROM following
        UNION ALL SELECT rtrim(actor_id, '/') FROM followers
        UNION ALL SELECT rtrim(actor_id, '/') FROM ap_follow_requests WHERE status = 'pending'
        UNION ALL SELECT rtrim(actor_id, '/') FROM masto_account_actors
    )
    SELECT 1 FROM protected WHERE actor_key = rtrim(ra.actor_id, '/')
    UNION ALL
    SELECT 1 FROM remote_actors twin
    JOIN protected p ON p.actor_key = rtrim(twin.actor_id, '/')
    WHERE ra.host <> '' AND ra.username <> ''
      AND lower(COALESCE(twin.host, '')) = lower(COALESCE(ra.host, ''))
      AND lower(COALESCE(twin.username, '')) = lower(COALESCE(ra.username, ''))
      AND twin.actor_id <> ra.actor_id
)
