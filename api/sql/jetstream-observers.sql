-- Shared subscription candidates, never a visibility grant. A linked account
-- observes its own DID. Follow rows do not confer ownership of the target.
SELECT s.owner_user_id, s.did AS owner_did, s.did AS did
FROM bsky_sessions s JOIN ap_users u ON u.id = s.owner_user_id
WHERE s.owner_user_id > 0 AND u.disabled_at IS NULL
UNION ALL
SELECT s.owner_user_id, s.did AS owner_did, g.target_did AS did
FROM bsky_graph_sync g
JOIN bsky_sessions s ON s.owner_user_id = g.owner_user_id
JOIN ap_users u ON u.id = s.owner_user_id
WHERE g.kind = 'follow' AND s.owner_user_id > 0 AND u.disabled_at IS NULL
  AND (g.bsky_uri IS NULL OR g.bsky_uri = ''
       OR substr(g.bsky_uri, 1, length(s.did) + 6) = 'at://' || s.did || '/')
