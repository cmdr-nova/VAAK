-- Claude: atomically create an inbound message and, only on first insert, its
-- private alert. A duplicate never reopens a tombstone or promotes a request.
WITH stored AS (
    INSERT INTO direct_messages (owner_user_id,owner_actor_id,created_at,activity_id,object_id,
        peer_actor_id,direction,content,in_reply_to,media_urls,read_at,deleted_at,attachments_json)
    VALUES ($1,$2,$3,$4,$5,$6,'in',$7,$8,$9,$10,NULL,$11)
    ON CONFLICT (owner_user_id,object_id) DO NOTHING
    RETURNING id, owner_user_id, created_at, read_at
), queued AS (
    INSERT INTO ap_inbox_push (spool_id,owner_user_id,source_kind,source_id,source_created,actor_id,push_type)
    SELECT $12::bigint,owner_user_id,'dm',id,created_at,$13::text,'dm'
    FROM stored WHERE read_at IS NULL AND $14::integer = 1
)
SELECT id FROM stored
