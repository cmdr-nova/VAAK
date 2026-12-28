//! The PHP parent holds the queue lock and persists the result before it
//! acknowledges a job. Neither action payloads nor receipts cross the pipe.
use crate::worker_bridge::{connect, exchange, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{SecondsFormat, Utc};
use serde_json::json;

fn retry(attempts: i64, maximum: i64) -> (bool, i64) {
    (
        attempts.saturating_add(1) >= maximum.max(1),
        (15_i64 << attempts.clamp(0, 8)).min(3600),
    )
}

pub async fn run(backend: i32, table: i64, limit: usize, backpressure: bool) -> Result<()> {
    let db = connect(backend, table, "ap_action_queue").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let (limit, pressured) = crate::queue_budget::Queue::Actions
        .budget(&db, limit, backpressure)
        .await?;
    let start = Utc::now();
    let now = start.to_rfc3339_opts(SecondsFormat::Secs, false);
    let stale =
        (start - chrono::Duration::seconds(600)).to_rfc3339_opts(SecondsFormat::Secs, false);
    db.execute(
        "UPDATE ap_action_queue SET status='pending', claimed_at=NULL, updated_at=$1
         WHERE id IN (SELECT id FROM ap_action_queue WHERE status='processing'
          AND (claimed_at IS NULL OR claimed_at < $2)
          ORDER BY claimed_at NULLS FIRST,id LIMIT 100 FOR UPDATE SKIP LOCKED)",
        &[&now, &stale],
    )
    .await?;
    // Snapshot the revision too. A second click must wait for the next
    // pass instead of running twice or claiming an obsolete intent.
    let jobs = db
        .query(
            "SELECT id::bigint,revision::bigint FROM ap_action_queue
         WHERE status='pending' AND next_attempt_at <= $1
         ORDER BY next_attempt_at,id LIMIT $2",
            &[&now, &(limit.clamp(1, 50) as i64)],
        )
        .await?;
    let mut stats = json!({"claimed":0,"succeeded":0,"retried":0,"failed":0,"superseded":0});
    for job in jobs {
        let id: i64 = job.try_get(0)?;
        let revision: i64 = job.try_get(1)?;
        let lease = Utc::now().to_rfc3339_opts(SecondsFormat::Micros, false);
        let Some(row) = db
            .query_opt(
                "UPDATE ap_action_queue SET status='processing', claimed_at=$1, updated_at=$2
             WHERE id=$3 AND revision=$4::bigint AND status='pending' AND next_attempt_at <= $5
             RETURNING attempts::bigint, max_attempts::bigint",
                &[
                    &lease,
                    &Utc::now().to_rfc3339_opts(SecondsFormat::Secs, false),
                    &id,
                    &revision,
                    &now,
                ],
            )
            .await?
        else {
            continue;
        };
        let (terminal, delay) = retry(row.try_get(0)?, row.try_get(1)?);
        let reply = exchange(
            json!({"op":"action","id":id,"revision":revision,"lease":lease,"terminal":terminal,"delay":delay}),
        )?;
        let key = reply.as_str().context("missing action outcome")?;
        ensure!(
            matches!(key, "succeeded" | "retried" | "failed" | "superseded"),
            "invalid action outcome"
        );
        for k in ["claimed", key] {
            stats[k] = json!(stats[k].as_u64().unwrap() + 1);
        }
    }
    if pressured {
        stats["backpressure"] = json!(true);
    }
    send(json!({"done":stats}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn retry_respects_per_row_maximum_and_hour_cap() {
        assert_eq!(retry(0, 12), (false, 15));
        assert_eq!(retry(1, 2), (true, 30));
        assert_eq!(retry(7, 12), (false, 1920));
        assert_eq!(retry(10, 12), (false, 3600));
        assert_eq!(retry(11, 12), (true, 3600));
        assert_eq!(retry(0, 0), (true, 15));
    }
}
