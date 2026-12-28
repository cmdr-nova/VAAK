//! CLI only. Leave each row unclaimed until PHP is ready to publish it.
//! A slow PDS must not consume the leases of later entries in this batch.
use crate::{queue_budget::Queue, worker_bridge as bridge};
use anyhow::{ensure, Result};
use chrono::{Duration, SecondsFormat, Utc};
use serde_json::json;

pub async fn run(backend: i32, table: i64, limit: usize) -> Result<()> {
    let db = bridge::connect(backend, table, "bsky_crosspost_retries").await?;
    let (limit, backpressure) = Queue::Crossposts.budget(&db, limit, true).await?;
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "retry adapter declined");

    let clock = Utc::now();
    let now = clock.to_rfc3339_opts(SecondsFormat::Secs, false);
    let stale = (clock - Duration::seconds(600)).to_rfc3339_opts(SecondsFormat::Secs, false);
    db.execute(
        "WITH expired AS (
            SELECT id FROM bsky_crosspost_retries
            WHERE status='processing' AND claimed_at < $2
            ORDER BY claimed_at, id LIMIT 100 FOR UPDATE SKIP LOCKED
         )
         UPDATE bsky_crosspost_retries r SET status='pending', claimed_at=NULL,
           next_attempt_at=$1, updated_at=$1, last_error='Worker lease expired'
         FROM expired WHERE r.id=expired.id",
        &[&now, &stale],
    )
    .await?;
    let rows = db
        .query(
            "SELECT id::bigint FROM bsky_crosspost_retries
         WHERE status='pending' AND next_attempt_at <= $1
           AND rtrim(note_id, '/') <> '' AND note_id NOT LIKE '%//'
           AND (SELECT other.id FROM bsky_crosspost_retries other
                WHERE other.note_id = CASE WHEN bsky_crosspost_retries.note_id LIKE '%/'
                    THEN rtrim(bsky_crosspost_retries.note_id, '/')
                    ELSE bsky_crosspost_retries.note_id || '/' END) IS NULL
         ORDER BY next_attempt_at, id LIMIT $2",
            &[&now, &(limit as i64)],
        )
        .await?;
    let ids: Vec<i64> = rows.iter().map(|row| row.get(0)).collect();
    bridge::send(json!({"done":{"ids":ids,"backpressure":backpressure}}))
}
