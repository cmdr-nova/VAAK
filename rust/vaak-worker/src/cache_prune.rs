//! CLI maintenance only. Never launch on a cache miss.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;

const PAGE: i64 = 500;
const PASSES: usize = 20;

// Claude: compare the indexed text column directly with PHP's gmdate('c').
// SKIP LOCKED leaves in-flight refreshes for a later run. No URL crosses the pipe.
const PREVIEWS: &str = "WITH expired AS MATERIALIZED (
    SELECT url FROM link_preview_cards WHERE expires_at < $1
    ORDER BY expires_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM link_preview_cards c USING expired e
WHERE c.url=e.url AND c.expires_at < $1";

// Claude: retention is independent of notification reads and invalidation.
// A notification ID alone cannot identify a row. Never select the payload.
const PROJECTIONS: &str = "WITH expired AS MATERIALIZED (
    SELECT owner_user_id, notification_id FROM ap_notification_projection WHERE updated_at < $1
    ORDER BY updated_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_notification_projection p USING expired e
WHERE p.owner_user_id=e.owner_user_id AND p.notification_id=e.notification_id AND p.updated_at < $1";

// Claude: mirror ap_masto_key_action's inclusive Unix expiry. An unfinished
// publication has the same protection as a completed one. Never follow object_id.
const STATUS_KEYS: &str = "WITH expired AS MATERIALIZED (
    SELECT owner_user_id, key_hash FROM masto_status_keys WHERE expires_at <= $1
    ORDER BY expires_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM masto_status_keys k USING expired e
WHERE k.owner_user_id=e.owner_user_id AND k.key_hash=e.key_hash AND k.expires_at <= $1";

// Claude: account suggestions include the exact 90-day boundary. The 14-day
// passive scoring window is independent of retention. Never group by target.
const SIGNALS: &str = "WITH expired AS MATERIALIZED (
    SELECT id FROM ap_user_signals WHERE created_at < $1 AND id <= $3::bigint
    ORDER BY created_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_user_signals s USING expired e
WHERE s.id=e.id AND s.created_at < $1";

// Claude: unanswered Asks expire after 48 hours. Skip a concurrent answer
// and recheck both predicates at deletion. Never read private question text.
const ASKS: &str = "WITH expired AS MATERIALIZED (
    SELECT id FROM ap_asks WHERE answered = 0 AND created_at < $1 AND id <= $3::bigint
    ORDER BY created_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_asks a USING expired e
WHERE a.id=e.id AND a.answered = 0 AND a.created_at < $1";

// Claude: the retention clock starts when the copy was archived. The
// source event may be much older. Never read payloads or follow source IDs.
const ARCHIVE: &str = "WITH expired AS MATERIALIZED (
    SELECT id FROM ap_cold_archive WHERE archived_at < $1 AND id <= $3::bigint
    ORDER BY archived_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_cold_archive a USING expired e
WHERE a.id=e.id AND a.archived_at < $1";

#[derive(Clone, Copy)]
pub enum Target {
    Preview,
    NotificationProjection,
    MastoStatusKey,
    Signal,
    Ask,
    ColdArchive(u32),
}

#[derive(Debug, PartialEq)]
enum Cutoff {
    Iso(String),
    Unix(i64),
}

fn cutoff(target: Target, now: i64) -> Result<Cutoff> {
    ensure!(
        now > 0 && now <= Utc::now().timestamp(),
        "invalid maintenance cutoff"
    );
    let age = match target {
        Target::ColdArchive(days) => {
            ensure!((30..=1825).contains(&days), "invalid archive retention");
            i64::from(days) * 86400
        }
        Target::Ask => 2 * 86400,
        Target::Signal => 90 * 86400,
        Target::Preview => 0,
        Target::NotificationProjection => 30 * 86400,
        Target::MastoStatusKey => return Ok(Cutoff::Unix(now)),
    };
    Ok(Cutoff::Iso(
        DateTime::<Utc>::from_timestamp(now - age, 0)
            .context("invalid maintenance time")?
            .to_rfc3339_opts(SecondsFormat::Secs, false),
    ))
}

pub async fn run(target: Target, backend: i32, table: i64, now: i64) -> Result<()> {
    let value = cutoff(target, now)?;
    let stamp: &(dyn tokio_postgres::types::ToSql + Sync) = match &value {
        Cutoff::Unix(seconds) => seconds,
        Cutoff::Iso(text) => text,
    };
    let (relation, delete) = match target {
        Target::ColdArchive(_) => ("ap_cold_archive", ARCHIVE),
        Target::Ask => ("ap_asks", ASKS),
        Target::Signal => ("ap_user_signals", SIGNALS),
        Target::Preview => ("link_preview_cards", PREVIEWS),
        Target::NotificationProjection => ("ap_notification_projection", PROJECTIONS),
        Target::MastoStatusKey => ("masto_status_keys", STATUS_KEYS),
    };
    let lock = format!("LOCK TABLE {relation} IN ROW EXCLUSIVE MODE");
    let mut db = connect(backend, table, relation).await?;
    db.batch_execute("SET lock_timeout='500ms'; SET statement_timeout='2s'")
        .await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "cache prune declined");
    let mut deleted = 0;
    let mut initial_max_id: Option<i64> = None;
    let mut pages = 0;
    loop {
        let tx = db.transaction().await?;
        tx.batch_execute(&lock).await?;
        let oid: i64 = tx
            .query_one("SELECT $1::text::regclass::oid::bigint", &[&relation])
            .await?
            .get(0);
        ensure!(oid == table, "cache relation changed");
        // Drain expired history and private Asks from the starting backlog even if
        // larger than the rebuildable cache budget, without chasing new IDs.
        let count = if matches!(
            target,
            Target::Signal | Target::Ask | Target::ColdArchive(_)
        ) {
            let high = match initial_max_id {
                Some(id) => id,
                None => tx
                    .query_one(
                        &format!("SELECT COALESCE(MAX(id),0)::bigint FROM {relation}"),
                        &[],
                    )
                    .await?
                    .get(0),
            };
            initial_max_id = Some(high);
            tx.execute(delete, &[stamp, &PAGE, &high]).await?
        } else {
            tx.execute(delete, &[stamp, &PAGE]).await?
        };
        tx.commit().await?;
        deleted += count;
        pages += 1;
        if count < PAGE as u64 || (pages >= PASSES && initial_max_id.is_none()) {
            break;
        }
    }
    send(json!({"done":{"deleted":deleted}}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn archive_retention_uses_whole_utc_days() {
        for days in [30, 90, 137, 1825] {
            let now = 1451606400 + i64::from(days) * 86400;
            assert_eq!(
                cutoff(Target::ColdArchive(days), now).unwrap(),
                Cutoff::Iso("2016-01-01T00:00:00+00:00".into())
            );
        }
        for days in [0, 29, 1826, u32::MAX] {
            assert!(cutoff(Target::ColdArchive(days), 1704067200).is_err());
        }
    }

    #[test]
    fn matches_php_utc_and_rejects_future() {
        assert_eq!(
            cutoff(Target::Preview, 1704067200).unwrap(),
            Cutoff::Iso("2024-01-01T00:00:00+00:00".into())
        );
        assert_eq!(
            cutoff(Target::NotificationProjection, 1706659200).unwrap(),
            Cutoff::Iso("2024-01-01T00:00:00+00:00".into())
        );
        assert!(cutoff(Target::NotificationProjection, i64::MAX).is_err());
        assert_eq!(
            cutoff(Target::MastoStatusKey, 1704067200).unwrap(),
            Cutoff::Unix(1704067200)
        );
        assert!(cutoff(Target::MastoStatusKey, i64::MAX).is_err());
        assert_eq!(
            cutoff(Target::Signal, 1711843200).unwrap(),
            Cutoff::Iso("2024-01-01T00:00:00+00:00".into())
        );
        assert_eq!(
            cutoff(Target::Ask, 1704240000).unwrap(),
            Cutoff::Iso("2024-01-01T00:00:00+00:00".into())
        );
        assert!(cutoff(Target::Preview, 0).is_err());
    }
}
