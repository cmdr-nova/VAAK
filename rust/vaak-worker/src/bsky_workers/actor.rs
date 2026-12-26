use anyhow::Result;
use chrono::{SecondsFormat, Utc};
use serde_json::{json, Value};
use std::time::{Duration, Instant};
use tokio_postgres::Client;

fn stamp(offset: i64) -> String {
    (Utc::now() + chrono::Duration::seconds(offset)).to_rfc3339_opts(SecondsFormat::Secs, false)
}

fn route(reference: &str) -> &'static str {
    if reference.starts_with("__vaak_sync__:") {
        "sync"
    } else if reference.starts_with("__vaak_own_posts__:") {
        "own_posts"
    } else if reference.starts_with("__vaak_profile_counts__:") {
        "counts"
    } else {
        "profile"
    }
}

async fn retry(
    db: &Client,
    owner: i64,
    reference: &str,
    lease: Option<&str>,
    attempts: i64,
    reason: &str,
) -> Result<&'static str> {
    let attempt = attempts + 1;
    let dead = attempt >= 8;
    let delay = (30_i64 << attempts.clamp(0, 7)).min(3600);
    let changed = db
        .execute(
            "UPDATE bsky_actor_refresh_queue SET status=$1, attempts=attempts+1,
        next_attempt_at=$2, locked_at=NULL, last_error=$3
        WHERE owner_user_id=$4::bigint AND actor_ref=$5 AND status='processing'
        AND locked_at IS NOT DISTINCT FROM $6 AND attempts=$7::bigint",
            &[
                &if dead { "failed" } else { "pending" },
                &stamp(delay),
                &reason,
                &owner,
                &reference,
                &lease,
                &attempts,
            ],
        )
        .await?;
    Ok(if changed == 0 {
        "superseded"
    } else if dead {
        "failed"
    } else {
        "retried"
    })
}

pub(super) async fn run(
    db: &Client,
    limit: usize,
    mut effect: impl FnMut(Value) -> Result<String>,
) -> Result<Value> {
    let mut stats =
        json!({"claimed":0,"succeeded":0,"failed":0,"retried":0,"superseded":0,"busy":false});
    // Reap in bounded chunks. Compare the original lease again before any write.
    for row in db.query("SELECT owner_user_id::bigint, actor_ref, locked_at, attempts::bigint
        FROM bsky_actor_refresh_queue WHERE status='processing' AND (locked_at IS NULL OR locked_at < $1)
        ORDER BY locked_at NULLS FIRST LIMIT 100", &[&stamp(-600)]).await? {
        retry(db,row.get(0),row.get(1),row.get(2),row.get(3),"Worker lease expired").await?;
    }
    let now = stamp(0);
    let jobs = db
        .query(
            "SELECT owner_user_id::bigint,actor_ref FROM bsky_actor_refresh_queue
        WHERE status='pending' AND next_attempt_at <= $1
        ORDER BY CASE WHEN actor_ref LIKE '!_!_vaak!_sync!_!_:%' ESCAPE '!' THEN 0 ELSE 1 END,
        queued_at, owner_user_id, actor_ref LIMIT $2",
            &[&now, &(limit.clamp(1, 15) as i64)],
        )
        .await?;
    let start = Instant::now();
    for row in jobs {
        if start.elapsed() >= Duration::from_secs(45) {
            stats["busy"] = json!(true);
            break;
        }
        let owner: i64 = row.get(0);
        let reference: &str = row.get(1);
        let lease = Utc::now().to_rfc3339_opts(SecondsFormat::Micros, false);
        let Some(claim) = db.query_opt("UPDATE bsky_actor_refresh_queue SET status='processing', locked_at=$1
            WHERE owner_user_id=$2::bigint AND actor_ref=$3 AND status='pending' AND next_attempt_at <= $4
            RETURNING attempts::bigint",&[&lease,&owner,&reference,&now]).await? else {continue};
        stats["claimed"] = json!(stats["claimed"].as_u64().unwrap() + 1);
        let ok = owner > 0
            && !reference.is_empty()
            && effect(json!({"op":route(reference),"owner":owner,"reference":reference}))? == "ok";
        let outcome = if ok {
            let n=db.execute("UPDATE bsky_actor_refresh_queue SET status='succeeded', attempts=0, locked_at=NULL, last_error=NULL
               WHERE owner_user_id=$1::bigint AND actor_ref=$2 AND status='processing' AND locked_at=$3",
               &[&owner,&reference,&lease]).await?;
            if n == 1 {
                "succeeded"
            } else {
                "superseded"
            }
        } else {
            retry(
                db,
                owner,
                reference,
                Some(&lease),
                claim.get(0),
                "Bluesky refresh failed",
            )
            .await?
        };
        stats[outcome] = json!(stats[outcome].as_u64().unwrap() + 1);
    }
    Ok(stats)
}
