SELECT s.owner_user_id
FROM bsky_sessions s
JOIN ap_users u ON u.id = s.owner_user_id
WHERE s.owner_user_id > 0 AND u.disabled_at IS NULL AND s.did LIKE 'did:_%'
