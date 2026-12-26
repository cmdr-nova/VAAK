//! Timer-only planning for ap_post_queue. No content crosses the pipe.
//! The PHP publisher must recheck the deadline and state at claim time.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use chrono::{Duration, SecondsFormat, Utc};
use serde_json::json;

pub async fn run(backend: i32, table: i64, limit: i64, enabled: bool) -> Result<()> {
    let mut db = connect(backend, table, "ap_post_queue").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let tx = db.transaction().await?;
    tx.batch_execute("LOCK TABLE ap_post_queue IN ROW EXCLUSIVE MODE")
        .await?;
    ensure!(
        tx.query_one(
            "SELECT 'ap_post_queue'::regclass::oid::bigint = $1",
            &[&table]
        )
        .await?
        .get::<_, bool>(0),
        "scheduled queue changed"
    );
    let now = Utc::now();
    let stamp = |age: Duration| (now - age).to_rfc3339_opts(SecondsFormat::Secs, false);
    let pruned = tx
        .execute(
            "DELETE FROM ap_post_queue
        WHERE state IN ('published','cancelled')
        AND COALESCE(published_at,updated_at,created_at)<$1",
            &[&stamp(Duration::hours(72))],
        )
        .await?;
    let mut reclaimed = 0;
    let mut ids = Vec::new();
    if enabled {
        let current = stamp(Duration::zero());
        reclaimed = tx
            .execute(
                "UPDATE ap_post_queue SET state='pending',claimed_at=NULL,updated_at=$1
            WHERE state='publishing' AND published_note_id IS NULL AND claimed_at < $2",
                &[&current, &stamp(Duration::minutes(10))],
            )
            .await?;
        for row in tx
            .query(
                "SELECT id::bigint FROM ap_post_queue
            WHERE state='pending' AND published_note_id IS NULL AND scheduled_at <= $1
            ORDER BY scheduled_at,position,id LIMIT $2",
                &[&current, &limit.clamp(1, 20)],
            )
            .await?
        {
            ids.push(row.try_get::<_, i64>(0)?);
        }
    }
    tx.commit().await?;
    send(json!({"done":{"pruned":pruned,"reclaimed":reclaimed,"ids":ids}}))
}
