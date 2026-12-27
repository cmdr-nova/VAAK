SELECT id FROM ap_inbox_spool
WHERE finished_at < now() - interval '7 days'
  AND (state IN ('done', 'dropped')
       OR (state = 'failed' AND finished_at < now() - interval '30 days'))
ORDER BY finished_at
LIMIT 5000
