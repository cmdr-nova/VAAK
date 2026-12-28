//! Periodic collection sync only. Manual refresh and profile jobs keep their
//! existing paths. No token, activity, handle or DID crosses the worker pipe.
use anyhow::{ensure, Result};
use chrono::{DateTime, NaiveDateTime, SecondsFormat, Utc};
use tokio_postgres::Client;

const OWNERS: &str = include_str!("../../../../api/sql/bsky-warm-owners.sql");
const TASKS: [(&str, i64); 3] = [
    ("__vaak_sync__:reposts", 300),
    ("__vaak_sync__:lists", 900),
    ("__vaak_sync__:follows", 600),
];

fn due(status: Option<&str>, queued: Option<&str>, now: i64, cooldown: i64) -> bool {
    match status {
        None | Some("failed") => true,
        Some("succeeded") => {
            let stamp = queued.unwrap_or_default().trim();
            let last = DateTime::parse_from_rfc3339(stamp)
                .map(|t| t.timestamp())
                .or_else(|_| {
                    NaiveDateTime::parse_from_str(stamp, "%Y-%m-%d %H:%M:%S")
                        .map(|t| t.and_utc().timestamp())
                })
                .unwrap_or(0);
            last <= now - cooldown
        }
        _ => false,
    }
}

pub(super) async fn run(db: &mut Client, table: i64, sources: &str) -> Result<u64> {
    let now = Utc::now();
    let stamp = now.to_rfc3339_opts(SecondsFormat::Secs, false);
    let tasks: Vec<&str> = TASKS.iter().map(|(name, _)| *name).collect();
    let page = format!("WITH owners AS MATERIALIZED (
        {OWNERS} AND s.owner_user_id > $1::bigint AND s.owner_user_id <= $2::bigint
        ORDER BY s.owner_user_id LIMIT 50)
        SELECT o.owner_user_id::bigint,t.ordinality,q.status,q.queued_at
        FROM owners o CROSS JOIN unnest($3::text[]) WITH ORDINALITY t(ref,ordinality)
        LEFT JOIN bsky_actor_refresh_queue q ON q.owner_user_id=o.owner_user_id AND q.actor_ref=t.ref
        ORDER BY o.owner_user_id,t.ordinality");
    // Claude: never replace a manual refresh, delayed retry or live lease.
    // Recheck the exact observed terminal row and current owner at write time.
    let write = format!("WITH due AS MATERIALIZED (
        SELECT d.* FROM unnest($1::bigint[], $2::text[], $3::text[], $4::text[])
          d(owner,ref,prior,stamp) JOIN ({OWNERS}) active ON active.owner_user_id=d.owner
    ), available AS MATERIALIZED (
        SELECT q.owner_user_id,q.actor_ref FROM bsky_actor_refresh_queue q
        JOIN due d ON q.owner_user_id=d.owner AND q.actor_ref=d.ref
        WHERE q.status=d.prior AND q.queued_at=d.stamp AND q.status IN ('failed','succeeded')
        FOR UPDATE OF q SKIP LOCKED
    ), renewed AS (
        UPDATE bsky_actor_refresh_queue q SET status='pending',queued_at=$5,next_attempt_at=$5,
            attempts=0,locked_at=NULL,last_error=NULL FROM available a
        WHERE q.owner_user_id=a.owner_user_id AND q.actor_ref=a.actor_ref RETURNING 1
    ), added AS (
        INSERT INTO bsky_actor_refresh_queue(owner_user_id,actor_ref,status,queued_at,next_attempt_at,attempts)
        SELECT owner,ref,'pending',$5,$5,0 FROM due WHERE prior IS NULL ORDER BY owner,ref
        ON CONFLICT (owner_user_id,actor_ref) DO NOTHING RETURNING 1
    ) SELECT (SELECT count(*) FROM renewed)+(SELECT count(*) FROM added)");
    let mut after = 0i64;
    let mut through = None;
    let mut scheduled = 0u64;
    loop {
        let tx = db.transaction().await?;
        tx.batch_execute(
            "SET LOCAL lock_timeout='500ms'; SET LOCAL statement_timeout='3s';
            LOCK TABLE bsky_sessions, ap_users IN ACCESS SHARE MODE;
            LOCK TABLE bsky_actor_refresh_queue IN ROW EXCLUSIVE MODE",
        )
        .await?;
        let same: bool = tx
            .query_one(
                "SELECT 'bsky_actor_refresh_queue'::regclass::oid::bigint=$1
            AND concat_ws(',', 'bsky_sessions'::regclass::oid, 'ap_users'::regclass::oid)=$2",
                &[&table, &sources],
            )
            .await?
            .try_get(0)?;
        ensure!(same, "actor schedule relations changed");
        let high: i64 = match through {
            Some(id) => id,
            None => tx
                .query_one(
                    "SELECT coalesce(max(owner_user_id),0)::bigint FROM bsky_sessions",
                    &[],
                )
                .await?
                .try_get(0)?,
        };
        through = Some(high);
        let rows = tx.query(&page, &[&after, &high, &tasks]).await?;
        let mut owners = Vec::new();
        let mut refs = Vec::new();
        let mut statuses = Vec::new();
        let mut times = Vec::new();
        for row in &rows {
            after = row.try_get(0)?;
            let (name, cooldown) = TASKS[row.try_get::<_, i64>(1)? as usize - 1];
            let status: Option<&str> = row.try_get(2)?;
            let queued: Option<&str> = row.try_get(3)?;
            if due(status, queued, now.timestamp(), cooldown) {
                owners.push(after);
                refs.push(name);
                statuses.push(status);
                times.push(queued);
            }
        }
        if !owners.is_empty() {
            let n: i64 = tx
                .query_one(&write, &[&owners, &refs, &statuses, &times, &stamp])
                .await?
                .try_get(0)?;
            scheduled += n as u64;
        }
        tx.commit().await?;
        if rows.len() < 50 * TASKS.len() || after >= high {
            break;
        }
    }
    Ok(scheduled)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn respects_status_and_cooldown_boundaries() {
        for (_, seconds) in TASKS {
            let last = 1735689600;
            for stamp in [
                "2025-01-01T00:00:00+00:00",
                "2025-01-01T01:00:00+01:00",
                "2025-01-01 00:00:00",
            ] {
                assert!(!due(
                    Some("succeeded"),
                    Some(stamp),
                    last + seconds - 1,
                    seconds
                ));
                assert!(due(Some("succeeded"), Some(stamp), last + seconds, seconds));
            }
            for status in ["processing", "pending", "unknown"] {
                assert!(!due(Some(status), None, last, seconds));
            }
            assert!(due(Some("failed"), None, last, seconds));
            assert!(due(None, None, last, seconds));
        }
    }
}
