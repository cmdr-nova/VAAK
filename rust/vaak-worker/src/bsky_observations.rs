//! Owner/post observation writes shared with PHP `ap_bsky_post_observation_touch`
//! and `ap_bsky_post_observations_refresh_batch`.
//!
//! A row whose `last_seen_at` is inside the fresh window is not rewritten.
//! The bulk statement only considers posts seen inside that window, in batches,
//! and the conflict `WHERE` drops a no-op update. Scheduled maintenance calls
//! [`run`]. Rust upserts call [`touch`].

use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, Duration, SecondsFormat, Utc};
use serde_json::json;
use tokio_postgres::Client;

pub const OBSERVATION_FRESH_SECS: i64 = 600;

pub const TOUCH_SQL: &str = "\
INSERT INTO bsky_post_observations (bsky_uri, owner_user_id, first_seen_at, last_seen_at)
VALUES ($1, $2, $3, $3)
ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE
SET last_seen_at = excluded.last_seen_at
WHERE bsky_post_observations.last_seen_at < $4";

/// One page of the PHP `INSERT … SELECT … LIMIT` sync. `$1` is the stamp,
/// `$2` the cutoff, `$3` the exclusive uri cursor, `$4` the batch size.
pub const REFRESH_SQL: &str = "\
INSERT INTO bsky_post_observations (bsky_uri, owner_user_id, first_seen_at, last_seen_at)
SELECT p.bsky_uri, p.owner_user_id, COALESCE(p.seen_at, $1), COALESCE(p.seen_at, $1)
FROM bsky_posts p
WHERE p.owner_user_id IS NOT NULL
  AND p.seen_at >= $2
  AND p.bsky_uri > $3
  AND NOT EXISTS (
    SELECT 1 FROM bsky_post_observations o
    WHERE o.bsky_uri = p.bsky_uri
      AND o.owner_user_id = p.owner_user_id
      AND o.last_seen_at >= $2
  )
ORDER BY p.bsky_uri
LIMIT $4
ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE
SET last_seen_at = excluded.last_seen_at
WHERE bsky_post_observations.last_seen_at < excluded.last_seen_at
  AND bsky_post_observations.last_seen_at < $2
RETURNING bsky_uri";

/// Match PHP `gmdate('c')` in UTC: `2026-10-15T23:30:00+00:00`.
pub fn observation_stamp(when: DateTime<Utc>) -> String {
    when.to_rfc3339_opts(SecondsFormat::Secs, true)
        .replace('Z', "+00:00")
}

pub async fn touch(db: &Client, uri: &str, owner: i64) -> Result<u64> {
    if owner < 1 || !uri.starts_with("at://") {
        return Ok(0);
    }
    let instant = Utc::now();
    let now = observation_stamp(instant);
    let cutoff = observation_stamp(instant - Duration::seconds(OBSERVATION_FRESH_SECS));
    db.execute(TOUCH_SQL, &[&uri, &owner, &now, &cutoff])
        .await
        .context("touch bsky_post_observations")
}

/// Claude: only the maintenance timer hands off bulk writes. Recheck both
/// relations each page. Committed pages are already fresh if the job restarts.
pub async fn run(
    backend: i32,
    table: i64,
    posts: i64,
    now: i64,
    batch: i64,
    passes: u32,
) -> Result<()> {
    let instant = DateTime::from_timestamp(now, 0).context("invalid observation clock")?;
    let stamp = observation_stamp(instant);
    let cutoff = observation_stamp(
        instant
            .checked_sub_signed(Duration::seconds(OBSERVATION_FRESH_SECS))
            .context("invalid observation cutoff")?,
    );
    let mut db = connect(backend, table, "bsky_post_observations").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");

    // MAX uses the same database collation as ORDER BY and the exclusive
    // cursor. RETURNING order is unspecified. Keep all post URIs off the pipe.
    let sql =
        format!("WITH refreshed AS ({REFRESH_SQL}) SELECT count(*),max(bsky_uri) FROM refreshed");
    let mut cursor = String::new();
    let mut written = 0i64;
    for _ in 0..passes {
        let tx = db.transaction().await?;
        tx.batch_execute(
            "SET LOCAL lock_timeout='500ms';
            LOCK TABLE bsky_posts,bsky_post_observations IN ACCESS SHARE MODE",
        )
        .await?;
        let same: bool = tx
            .query_one(
                "SELECT 'bsky_post_observations'::regclass::oid::bigint=$1
            AND 'bsky_posts'::regclass::oid::bigint=$2",
                &[&table, &posts],
            )
            .await?
            .try_get(0)?;
        ensure!(same, "observation relations differ from PHP");
        let row = tx
            .query_one(&sql, &[&stamp, &cutoff, &cursor, &batch])
            .await?;
        let count: i64 = row.try_get(0)?;
        let last: Option<String> = row.try_get(1)?;
        tx.commit().await?;
        written += count;
        if count < batch {
            break;
        }
        cursor = last.context("missing observation cursor")?;
    }
    send(json!({"done":{"written":written}}))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn stamp_matches_php_gmdate_c() {
        let when = DateTime::parse_from_rfc3339("2026-10-15T23:30:00+00:00")
            .unwrap()
            .with_timezone(&Utc);
        assert_eq!(observation_stamp(when), "2026-10-15T23:30:00+00:00");
    }

    #[test]
    fn touch_and_refresh_skip_fresh_rows() {
        assert_eq!(OBSERVATION_FRESH_SECS, 600);
        for sql in [TOUCH_SQL, REFRESH_SQL] {
            assert!(sql.contains("ON CONFLICT (bsky_uri, owner_user_id) DO UPDATE"));
            assert!(sql.contains("SET last_seen_at = excluded.last_seen_at"));
            assert!(sql.contains("bsky_post_observations.last_seen_at <"));
        }
        assert!(REFRESH_SQL.contains("p.seen_at >= $2"));
        assert!(REFRESH_SQL.contains("p.bsky_uri > $3"));
        assert!(REFRESH_SQL.contains("LIMIT $4"));
        assert!(REFRESH_SQL.contains("NOT EXISTS"));
        assert!(REFRESH_SQL.contains("RETURNING bsky_uri"));
        assert!(TOUCH_SQL.contains("WHERE bsky_post_observations.last_seen_at < $4"));
    }
}
