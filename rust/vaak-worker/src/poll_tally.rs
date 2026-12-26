//! Bounded read-only scan. Only identifiers leave PostgreSQL for the PHP
//! launcher. The sender rechecks current visibility and the stored Question.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use chrono::DateTime;
use serde_json::json;

fn recently_closed(expires: &str, now: i64) -> bool {
    DateTime::parse_from_rfc3339(expires)
        .is_ok_and(|end| (now.saturating_sub(21600)..=now).contains(&end.timestamp()))
}

pub async fn run(backend: i32, table: i64, now: i64) -> Result<()> {
    let db = connect(backend, table, "masto_polls").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    db.batch_execute("SET statement_timeout = '2s'; SET default_transaction_read_only = on")
        .await?;
    let rows=db.query(
        "SELECT p.local_id::bigint,p.expires_at FROM
          (SELECT local_id,status_local_id,note_id,expires_at FROM masto_polls ORDER BY local_id DESC LIMIT 200) p
         JOIN masto_statuses s ON s.local_id=p.status_local_id AND s.note_id=p.note_id
         WHERE s.visibility IN ('public','unlisted','private') ORDER BY p.local_id DESC",&[]).await?;
    let mut ids = Vec::new();
    for row in rows {
        let id: i64 = row.try_get(0)?;
        if id > 0 && recently_closed(row.try_get(1)?, now) {
            ids.push(id);
        }
    }
    send(json!({"done":{"closed":ids}}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn inclusive_six_hour_window() {
        let now = DateTime::parse_from_rfc3339("2026-12-25T12:00:00Z")
            .unwrap()
            .timestamp();
        for stamp in ["2026-12-25T12:00:00Z", "2026-12-25T07:00:00+01:00"] {
            assert!(recently_closed(stamp, now));
        }
        for stamp in [
            "",
            "invalid",
            "2026-12-25T12:00:01Z",
            "2026-12-25T05:59:59Z",
        ] {
            assert!(!recently_closed(stamp, now));
        }
    }
}
