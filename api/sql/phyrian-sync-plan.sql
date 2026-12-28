-- Only a targeted force may bypass cooldown. A newer successful pull from
-- any path supersedes stale failure state without any extra request writes.
SELECT owner_user_id::bigint
FROM phyrian_bridge_links
WHERE status = 'verified' AND unlinked_at IS NULL AND owner_user_id > 0
  AND owner_user_id = COALESCE(NULLIF($1::bigint, 0), owner_user_id)
  AND ($3::boolean OR sync_failed_at IS NULL OR last_synced_at >= sync_failed_at
       OR sync_failed_at + make_interval(mins =>
          CASE sync_failures WHEN 1 THEN 10 WHEN 2 THEN 20
               WHEN 3 THEN 40 WHEN 4 THEN 80 ELSE 120 END) <= statement_timestamp())
-- Even if cron missed the entire cooldown, give older attempts priority.
ORDER BY greatest(last_synced_at, sync_failed_at) ASC NULLS FIRST, owner_user_id ASC
LIMIT $2::bigint
