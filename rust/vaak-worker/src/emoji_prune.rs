//! Scheduled remote emoji cache retention. No network access or media deletion.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;

const PAGE: i64 = 500;
const PASSES: usize = 20;

// Claude: host can be a domain or a Bluesky DID. Keep the complete identity
// and the two independent clocks. Never remove an entire host's catalog.
const EMOJI: &str = "WITH stale AS MATERIALIZED (
    SELECT host, shortcode FROM remote_custom_emojis WHERE updated_at < $1
    ORDER BY updated_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM remote_custom_emojis e USING stale s
WHERE e.host=s.host AND e.shortcode=s.shortcode AND e.updated_at < $1";
const META: &str = "WITH stale AS MATERIALIZED (
    SELECT host FROM remote_emoji_host_meta WHERE fetched_at < $1
    ORDER BY fetched_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM remote_emoji_host_meta m USING stale s
WHERE m.host=s.host AND m.fetched_at < $1";

fn cutoff(now: i64, days: u32) -> Result<String> {
    ensure!(
        now > 0 && now <= Utc::now().timestamp() && (7..=180).contains(&days),
        "invalid emoji retention"
    );
    Ok(
        DateTime::<Utc>::from_timestamp(now - i64::from(days) * 86400, 0)
            .context("invalid emoji time")?
            .to_rfc3339_opts(SecondsFormat::Secs, false),
    )
}

pub async fn run(backend: i32, table: i64, meta: i64, now: i64, days: u32) -> Result<()> {
    let stamp = cutoff(now, days)?;
    let mut db = connect(backend, table, "remote_custom_emojis").await?;
    db.batch_execute("SET lock_timeout='500ms'; SET statement_timeout='2s'")
        .await?;
    let matches = "SELECT 'remote_custom_emojis'::regclass::oid::bigint = $1
                         AND 'remote_emoji_host_meta'::regclass::oid::bigint = $2";
    ensure!(
        db.query_one(matches, &[&table, &meta])
            .await?
            .get::<_, bool>(0),
        "emoji relations differ from PHP"
    );
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "emoji prune declined");

    let mut counts = [0_u64; 2];
    let mut active = [true; 2];
    for _ in 0..PASSES {
        let tx = db.transaction().await?;
        tx.batch_execute(
            "LOCK TABLE remote_custom_emojis, remote_emoji_host_meta IN ROW EXCLUSIVE MODE",
        )
        .await?;
        ensure!(
            tx.query_one(matches, &[&table, &meta])
                .await?
                .get::<_, bool>(0),
            "emoji relations changed"
        );
        for (i, sql) in [EMOJI, META].iter().enumerate() {
            if active[i] {
                let n = tx.execute(*sql, &[&stamp, &PAGE]).await?;
                counts[i] += n;
                active[i] = n == PAGE as u64;
            }
        }
        tx.commit().await?;
        if !active.contains(&true) {
            break;
        }
    }
    send(json!({"done":{"emoji":counts[0],"meta":counts[1]}}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn matches_php_utc_retention() {
        assert_eq!(cutoff(1706659200, 30).unwrap(), "2024-01-01T00:00:00+00:00");
        for days in [7, 180] {
            assert!(cutoff(1706659200, days).is_ok());
        }
        for days in [6, 181] {
            assert!(cutoff(1706659200, days).is_err());
        }
        assert!(cutoff(i64::MAX, 30).is_err());
    }
}
