-- Parameters in order: batch limit, grace seconds, daily loss.
-- Match time()/strtotime() at whole-second precision, including across DST.
WITH settings AS (
    SELECT $1::bigint AS batch_size, $2::bigint AS grace, $3::bigint AS loss,
           floor(extract(epoch FROM statement_timestamp()))::bigint AS stamp
), due AS (
    SELECT p.owner_user_id, p.resonance AS before_value, anchor.base,
           (s.stamp - anchor.base) / 86400 AS days, s.loss
    FROM phyrian_players p
    CROSS JOIN settings s
    CROSS JOIN LATERAL (
        SELECT greatest(
            floor(extract(epoch FROM coalesce(p.imprinted_at, p.created_at)))::bigint + s.grace,
            floor(extract(epoch FROM p.last_decay_at))::bigint
        ) AS base
    ) anchor
    WHERE p.status = 'imprinted' AND btrim(p.strain, E' \t\n\r\013') <> ''
      AND s.stamp - anchor.base >= 86400
      AND NOT EXISTS (
          SELECT 1 FROM phyrian_bridge_links l WHERE l.owner_user_id = p.owner_user_id
          AND l.status = 'verified' AND l.unlinked_at IS NULL
      )
    ORDER BY anchor.base, p.owner_user_id
    LIMIT (SELECT batch_size FROM settings)
    FOR UPDATE OF p SKIP LOCKED
), applied AS (
    UPDATE phyrian_players p
    SET resonance = greatest(0, due.before_value - due.days * due.loss),
        last_decay_at = to_timestamp(due.base + due.days * 86400),
        updated_at = NOW()
    FROM due WHERE p.owner_user_id = due.owner_user_id
    RETURNING p.resonance <> due.before_value AS changed
)
SELECT count(*) AS scanned, count(*) FILTER (WHERE changed) AS changed FROM applied
