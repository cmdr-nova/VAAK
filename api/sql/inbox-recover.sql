-- The interrupted attempt already counted at claim time. Never read the body.
WITH stale AS MATERIALIZED (
    SELECT id FROM ap_inbox_spool
    WHERE state = 'processing' AND claimed_at < now() - interval '10 minutes'
    ORDER BY claimed_at, id
    LIMIT 500 FOR UPDATE SKIP LOCKED
)
UPDATE ap_inbox_spool AS t
SET state = CASE WHEN attempts >= 5 THEN 'failed' ELSE 'pending' END,
    result = CASE WHEN attempts >= 5 THEN 'error: run ended while processing' ELSE result END,
    finished_at = CASE WHEN attempts >= 5 THEN now() END,
    claimed_at = NULL
FROM stale
WHERE t.id = stale.id AND t.state = 'processing'
  AND t.claimed_at < now() - interval '10 minutes'
