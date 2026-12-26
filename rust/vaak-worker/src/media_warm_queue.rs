//! Queue ownership only. Never keep a database transaction open while PHP
//! downloads remote media. A lost acknowledgement leaves one expiring claim.
use crate::worker_bridge::{connect, exchange, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{SecondsFormat, Utc};
use serde::Deserialize;
use serde_json::json;
use std::time::{Duration, Instant};

#[derive(Deserialize)]
struct Outcome {
    ok: bool,
    error: String,
}

fn stamp(seconds: i64) -> String {
    (Utc::now() + chrono::Duration::seconds(seconds)).to_rfc3339_opts(SecondsFormat::Secs, false)
}

fn transition(result: &Outcome, attempts: i32, max: i32) -> (&'static str, i32, Option<i64>) {
    if result.ok {
        ("succeeded", 0, None)
    } else if result.error == "Download slot busy" {
        ("pending", attempts, Some(20))
    } else if attempts.saturating_add(1) >= max.max(1) {
        ("failed", attempts.saturating_add(1), Some(0))
    } else {
        (
            "pending",
            attempts + 1,
            Some((30_i64 << attempts.clamp(0, 7)).min(3600)),
        )
    }
}

pub async fn run(backend: i32, table: i64, limit: usize, budget: u64) -> Result<()> {
    let db = connect(backend, table, "ap_media_warm_queue").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let start = Instant::now();
    let budget = Duration::from_secs(budget.min(240));
    let mut stats = json!({"claimed":0,"succeeded":0,"retried":0,"failed":0,"superseded":0});
    db.execute(
        "UPDATE ap_media_warm_queue SET status='pending', claimed_at=NULL, updated_at=$1
        WHERE id IN (SELECT id FROM ap_media_warm_queue WHERE status='processing'
        AND (claimed_at IS NULL OR claimed_at < $2) ORDER BY claimed_at NULLS FIRST,id
        LIMIT 100 FOR UPDATE SKIP LOCKED)",
        &[&stamp(0), &stamp(-900)],
    )
    .await?;
    loop {
        let now = stamp(0);
        let mut claimed = false;
        for _ in 0..limit.clamp(1, 10) {
            if !budget.is_zero() && start.elapsed() >= budget {
                break;
            }
            let lease = Utc::now().to_rfc3339_opts(SecondsFormat::Micros, false);
            let Some(row)=db.query_opt("UPDATE ap_media_warm_queue SET status='processing',claimed_at=$1,updated_at=$2
                WHERE id=(SELECT id FROM ap_media_warm_queue WHERE status='pending' AND next_attempt_at <= $3
                ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED)
                RETURNING id::bigint,job_type,target_key,media_kind,attempts::integer,max_attempts::integer",
                &[&lease,&stamp(0),&now]).await? else {break};
            claimed = true;
            let id: i64 = row.try_get(0)?;
            let job: &str = row.try_get(1)?;
            let target: &str = row.try_get(2)?;
            let kind: &str = row.try_get(3)?;
            let reply = exchange(
                json!({"op":"warm","job_type":job,"target_key":target,"media_kind":kind}),
            )?;
            let result: Outcome =
                serde_json::from_value(reply).context("invalid warm acknowledgement")?;
            let (status, attempts, delay) = transition(&result, row.try_get(4)?, row.try_get(5)?);
            let error = match (result.ok, result.error.as_str()) {
                (true, "") => None,
                (false, "") => Some("Media warm failed."),
                (_, msg) => Some(msg),
            };
            let changed=db.execute("UPDATE ap_media_warm_queue SET status=$1,attempts=$2,
                next_attempt_at=COALESCE($3,next_attempt_at),claimed_at=NULL,last_error=$4,updated_at=$5
                WHERE id=$6 AND status='processing' AND claimed_at=$7",
                &[&status,&attempts,&delay.map(stamp),&error,&stamp(0),&id,&lease]).await?;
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
        if !claimed || start.elapsed() >= budget {
            break;
        }
    }
    send(json!({"done":stats}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn busy_does_not_exhaust_retries() {
        let mut result = Outcome {
            ok: false,
            error: "Download slot busy".into(),
        };
        assert_eq!(transition(&result, 7, 8), ("pending", 7, Some(20)));
        result.error.clear();
        assert_eq!(transition(&result, 7, 8), ("failed", 8, Some(0)));
        assert_eq!(transition(&result, 0, 8), ("pending", 1, Some(30)));
        assert_eq!(transition(&result, 9, 12), ("pending", 10, Some(3600)));
        result.ok = true;
        assert_eq!(transition(&result, 7, 8), ("succeeded", 0, None));
    }
}
