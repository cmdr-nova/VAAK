//! Only the timer sees this plan. Recheck the exact deadline when claiming.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;

fn due(value: &str, now: DateTime<Utc>) -> bool {
    DateTime::parse_from_rfc3339(value).is_ok_and(|t| t <= now)
}

pub async fn run(backend: i32, table: i64, limit: i64, now: i64) -> Result<()> {
    let now = DateTime::from_timestamp(now, 0).ok_or_else(|| anyhow::anyhow!("invalid timer"))?;
    let cutoff = now - chrono::Duration::minutes(10);
    let mut db = connect(backend, table, "vaak_blog_posts").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let tx = db.transaction().await?;
    tx.batch_execute("LOCK TABLE vaak_blog_posts IN ROW EXCLUSIVE MODE")
        .await?;
    ensure!(
        tx.query_one(
            "SELECT 'vaak_blog_posts'::regclass::oid::bigint = $1",
            &[&table]
        )
        .await?
        .get::<_, bool>(0),
        "blog table changed"
    );
    let mut candidates = Vec::new();
    for row in tx
        .query(
            "SELECT id::bigint,scheduled_at FROM vaak_blog_posts
        WHERE status='scheduled' AND scheduled_at<>'' AND COALESCE(note_id,'')=''
        ORDER BY scheduled_at,id LIMIT 50",
            &[],
        )
        .await?
    {
        let deadline: String = row.try_get(1)?;
        if due(&deadline, now) {
            candidates.push((row.try_get::<_, i64>(0)?, deadline));
            if candidates.len() >= limit.clamp(1, 20) as usize {
                break;
            }
        }
    }
    // A recovered article waits until the next tick, as in the old timer.
    let mut reclaimed = 0;
    let stamp = now.to_rfc3339_opts(SecondsFormat::Secs, false);
    for row in tx
        .query(
            "SELECT id::bigint, scheduled_at, updated_at FROM vaak_blog_posts
        WHERE status='publishing' AND scheduled_at<>'' AND COALESCE(note_id,'')=''
        ORDER BY updated_at,id LIMIT 50",
            &[],
        )
        .await?
    {
        let touched: String = row.try_get(2)?;
        if DateTime::parse_from_rfc3339(&touched).is_ok_and(|t| t < cutoff) {
            reclaimed+=tx.execute("UPDATE vaak_blog_posts SET status='scheduled',updated_at=$1
                WHERE id=$2 AND status='publishing' AND scheduled_at=$3 AND updated_at=$4 AND COALESCE(note_id,'')=''",
                &[&stamp,&row.try_get::<_,i64>(0)?,&row.try_get::<_,String>(1)?,&touched]).await?;
        }
    }
    tx.commit().await?;
    send(json!({"done":{"due":candidates,"reclaimed":reclaimed}}))
}

#[test]
fn deadlines() {
    let now = "2026-12-26T00:00:00Z".parse().unwrap();
    assert!(due("2026-12-26T01:00:00+01:00", now));
    assert!(!due("2026-12-26T00:00:00.000001Z", now));
    assert!(!due("tomorrow", now));
}
