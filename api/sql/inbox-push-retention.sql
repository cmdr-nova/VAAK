-- Shared by Rust and the CLI fallback. Match idx_inbox_push_age.
SELECT id FROM ap_inbox_push
WHERE queued_at < now() - interval '1 day'
ORDER BY queued_at, id
LIMIT 500
