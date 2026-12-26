//! CLI maintenance only. Never launch on a preview miss.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;

const PAGE: i64 = 500;
const PASSES: usize = 20;

// Claude: compare the indexed text column directly with PHP's gmdate('c').
// SKIP LOCKED leaves in-flight refreshes for a later run. No URL crosses the pipe.
const DELETE: &str = "WITH expired AS MATERIALIZED (
    SELECT url FROM link_preview_cards WHERE expires_at < $1
    ORDER BY expires_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM link_preview_cards c USING expired e
WHERE c.url=e.url AND c.expires_at < $1";

fn cutoff(now: i64) -> Result<String> {
    ensure!(
        now > 0 && now <= Utc::now().timestamp(),
        "invalid preview cutoff"
    );
    Ok(DateTime::<Utc>::from_timestamp(now, 0)
        .context("invalid preview time")?
        .to_rfc3339_opts(SecondsFormat::Secs, false))
}

pub async fn run(backend: i32, table: i64, now: i64) -> Result<()> {
    let stamp = cutoff(now)?;
    let mut db = connect(backend, table, "link_preview_cards").await?;
    db.batch_execute("SET lock_timeout='500ms'; SET statement_timeout='2s'")
        .await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "preview prune declined");
    let mut deleted = 0;
    for _ in 0..PASSES {
        let tx = db.transaction().await?;
        tx.batch_execute("LOCK TABLE link_preview_cards IN ROW EXCLUSIVE MODE")
            .await?;
        let oid: i64 = tx
            .query_one("SELECT 'link_preview_cards'::regclass::oid::bigint", &[])
            .await?
            .get(0);
        ensure!(oid == table, "preview relation changed");
        let count = tx.execute(DELETE, &[&stamp, &PAGE]).await?;
        tx.commit().await?;
        deleted += count;
        if count < PAGE as u64 {
            break;
        }
    }
    send(json!({"done":{"deleted":deleted}}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn matches_php_utc_and_rejects_future() {
        assert_eq!(cutoff(1704067200).unwrap(), "2024-01-01T00:00:00+00:00");
        assert!(cutoff(i64::MAX).is_err());
        assert!(cutoff(0).is_err());
    }
}
