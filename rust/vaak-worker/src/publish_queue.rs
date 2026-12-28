//! The PHP parent owns the launcher lock and all network
//! effects. Only a row ID and its claim timestamp cross the pipe to PHP.
use crate::worker_bridge::{connect, exchange, read, send};
use anyhow::{ensure, Result};
use chrono::{SecondsFormat, Utc};
use serde::Deserialize;
use serde_json::json;

#[derive(Deserialize)]
struct Outcome {
    ok: bool,
    error: String,
}

fn stamp(offset: i64) -> String {
    (Utc::now() + chrono::Duration::seconds(offset)).to_rfc3339_opts(SecondsFormat::Secs, false)
}

fn failure(attempts: i32) -> (&'static str, i64) {
    let state = if attempts >= 11 { "failed" } else { "pending" };
    (state, (15_i64 << attempts.clamp(0, 8)).min(3600))
}

pub async fn run(backend: i32, table: i64, limit: usize, backpressure: bool) -> Result<()> {
    let db = connect(backend, table, "ap_publish_delivery_queue").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let (limit, pressured) = crate::queue_budget::Queue::Publications
        .budget(&db, limit, backpressure)
        .await?;
    let now = stamp(0);
    db.execute(
        "UPDATE ap_publish_delivery_queue SET
          status=CASE WHEN attempts>=11 THEN 'failed' ELSE 'pending' END,
          attempts=CASE WHEN attempts>=11 THEN attempts ELSE attempts+1 END,
          last_error=CASE WHEN attempts>=11 THEN 'Worker lease repeatedly expired'
                          ELSE 'Worker lease expired; retrying' END,
          claimed_at=NULL, updated_at=$1
         WHERE id IN (SELECT id FROM ap_publish_delivery_queue
           WHERE status='processing' AND (claimed_at IS NULL OR claimed_at < $2)
           ORDER BY claimed_at NULLS FIRST,id LIMIT 100 FOR UPDATE SKIP LOCKED)",
        &[&now, &stamp(-600)],
    )
    .await?;
    // Snapshot only IDs. Never hold a transaction across delivery or preclaim
    // the rest of the batch if the parent exits while sending one post.
    let jobs = db
        .query(
            "SELECT id::bigint FROM ap_publish_delivery_queue
         WHERE status='pending' AND next_attempt_at <= $1
         ORDER BY priority,next_attempt_at,id LIMIT $2",
            &[&now, &(limit.clamp(1, 50) as i64)],
        )
        .await?;
    let mut stats = json!({"claimed":0,"succeeded":0,"retried":0,"failed":0,"superseded":0});
    for job in jobs {
        let id: i64 = job.try_get(0)?;
        let lease = Utc::now().to_rfc3339_opts(SecondsFormat::Micros, false);
        let Some(row)=db.query_opt(
            "UPDATE ap_publish_delivery_queue SET status='processing', claimed_at=$1, updated_at=$2
             WHERE id=$3 AND status='pending' AND next_attempt_at <= $4 RETURNING attempts::integer",
            &[&lease,&stamp(0),&id,&now]).await? else {continue};
        let attempts: i32 = row.try_get(0)?;
        let reply: Outcome =
            serde_json::from_value(exchange(json!({"op":"deliver","id":id,"lease":lease}))?)?;
        let (status, delay) = if reply.ok {
            ("succeeded", None)
        } else {
            let (state, seconds) = failure(attempts);
            (state, Some(stamp(seconds)))
        };
        let error = (!reply.ok).then_some(reply.error);
        let changed=db.execute(
            "UPDATE ap_publish_delivery_queue SET status=$1,attempts=attempts+$2,
             next_attempt_at=COALESCE($3,next_attempt_at),claimed_at=NULL,last_error=$4,updated_at=$5
             WHERE id=$6 AND status='processing' AND claimed_at=$7",
            &[&status,&i32::from(!reply.ok),&delay,&error,&stamp(0),&id,&lease]).await?;
        let key = if changed == 0 {
            "superseded"
        } else if status == "pending" {
            "retried"
        } else {
            status
        };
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
    fn publication_backoff_and_terminal_boundary() {
        assert_eq!(failure(0), ("pending", 15));
        assert_eq!(failure(1), ("pending", 30));
        assert_eq!(failure(7), ("pending", 1920));
        assert_eq!(failure(10), ("pending", 3600));
        assert_eq!(failure(11), ("failed", 3600));
    }
}
