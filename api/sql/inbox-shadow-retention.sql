SELECT spool_id FROM ap_inbox_route_shadow
WHERE created_at < now() - interval '7 days'
ORDER BY created_at
LIMIT 5000
