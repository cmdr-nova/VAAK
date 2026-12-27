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

// Claude: daily cleanup only. A second viewer can suppress the same actor
// until a different time. Skip concurrent refreshes and recheck expiration.
const HOME_SUPPRESSIONS: &str = "WITH expired AS MATERIALIZED (
    SELECT owner_user_id, actor_id FROM ap_home_suppression WHERE suppressed_until < $1
    ORDER BY suppressed_until LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_home_suppression s USING expired e
WHERE s.owner_user_id=e.owner_user_id AND s.actor_id=e.actor_id AND s.suppressed_until < $1";

// Independent of expiry. Only delete the exact composite keys locked in this
// page. The underscore in cmdr_nova is literal in this PostgreSQL regex.
const HOME_EXEMPT: &str = "WITH exempt AS MATERIALIZED (
    SELECT owner_user_id, actor_id FROM ap_home_suppression
    WHERE lower(actor_id) LIKE 'https://mkultra.monster/users/%'
       OR lower(actor_id) LIKE 'https://mkultra.monster/@%'
       OR lower(actor_id) ~ '/(users/|@)cmdr_nova/?$'
    ORDER BY owner_user_id, actor_id LIMIT $1 FOR UPDATE SKIP LOCKED
)
DELETE FROM ap_home_suppression s USING exempt e
WHERE s.owner_user_id=e.owner_user_id AND s.actor_id=e.actor_id";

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

// Claude: daily OAuth cleanup only. Recently revoked rows stay in the
// grace period even if expired. Never select token hashes or touch oauth_apps.
const OAUTH_REVOKED: &str = "WITH expired AS MATERIALIZED (
    SELECT id FROM oauth_tokens WHERE revoked_at < $1 AND id <= $3::bigint
    ORDER BY revoked_at LIMIT $2 FOR UPDATE SKIP LOCKED
)
DELETE FROM oauth_tokens t USING expired e
WHERE t.id=e.id AND t.revoked_at < $1";

// The login path treats blank expiries as open-ended. A refresh hash
// without an expiry can still renew. Keep the indexed range comparison,
// then normalize legacy SQLite UTC timestamps before deciding to delete.
const OAUTH_EXPIRED_FILTER: &str = "revoked_at IS NULL AND expires_at < $1
    AND (expires_at LIKE '____-__-__T__:__:__+00:00'
         OR (expires_at LIKE '____-__-__ __:__:__'
             AND replace(expires_at,' ','T') || '+00:00' < $1))
    AND ((refresh_expires_at IS NULL AND refresh_token_hash IS NULL)
         OR (refresh_expires_at LIKE '____-__-__T__:__:__+00:00' AND refresh_expires_at < $1))";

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
    HomeSuppression,
    HomeExempt,
    NotificationProjection,
    MastoStatusKey,
    Signal,
    Ask,
    ColdArchive(u32),
    DeletedMentions(u32),
    DeletedDms(u32),
    OauthRevoked(u32),
    OauthExpired,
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
        Target::OauthRevoked(days) | Target::DeletedMentions(days) | Target::DeletedDms(days) => {
            ensure!((7..=180).contains(&days), "invalid retention days");
            i64::from(days) * 86400
        }
        Target::ColdArchive(days) => {
            ensure!((30..=1825).contains(&days), "invalid archive retention");
            i64::from(days) * 86400
        }
        Target::Ask => 2 * 86400,
        Target::Signal => 90 * 86400,
        Target::Preview | Target::HomeSuppression | Target::HomeExempt | Target::OauthExpired => 0,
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
    // Claude: use the row primary key, never the federated object ID which
    // can occur under several owners. No message bodies or actor IDs leave SQL.
    let soft_delete;
    let oauth_expired;
    let (relation, delete) = match target {
        Target::DeletedMentions(_) | Target::DeletedDms(_) => {
            let name = if matches!(target, Target::DeletedMentions(_)) {
                "mentions"
            } else {
                "direct_messages"
            };
            soft_delete = format!(
                "WITH expired AS MATERIALIZED (
                    SELECT id FROM {name} WHERE deleted_at IS NOT NULL AND deleted_at < $1
                    AND id <= $3::bigint ORDER BY deleted_at LIMIT $2 FOR UPDATE SKIP LOCKED
                 )
                 DELETE FROM {name} d USING expired e
                 WHERE d.id=e.id AND d.deleted_at IS NOT NULL AND d.deleted_at < $1"
            );
            (name, soft_delete.as_str())
        }
        Target::OauthRevoked(_) => ("oauth_tokens", OAUTH_REVOKED),
        Target::OauthExpired => {
            oauth_expired = format!(
                "WITH expired AS MATERIALIZED (
                    SELECT id FROM oauth_tokens WHERE {OAUTH_EXPIRED_FILTER} AND id <= $3::bigint
                    ORDER BY expires_at LIMIT $2 FOR UPDATE SKIP LOCKED
                 )
                 DELETE FROM oauth_tokens WHERE id IN (SELECT id FROM expired)
                 AND {OAUTH_EXPIRED_FILTER}"
            );
            ("oauth_tokens", oauth_expired.as_str())
        }
        Target::ColdArchive(_) => ("ap_cold_archive", ARCHIVE),
        Target::Ask => ("ap_asks", ASKS),
        Target::Signal => ("ap_user_signals", SIGNALS),
        Target::Preview => ("link_preview_cards", PREVIEWS),
        Target::HomeExempt => ("ap_home_suppression", HOME_EXEMPT),
        Target::HomeSuppression => ("ap_home_suppression", HOME_SUPPRESSIONS),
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
                | Target::OauthRevoked(_) | Target::OauthExpired
                | Target::DeletedMentions(_) | Target::DeletedDms(_)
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
        } else if matches!(target, Target::HomeExempt) {
            tx.execute(delete, &[&PAGE]).await?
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
    fn retention_window_uses_the_maintenance_clock() {
        for target in [Target::OauthRevoked, Target::DeletedMentions, Target::DeletedDms] {
            for days in [7, 30, 137, 180] {
                let now = 1704067200 + i64::from(days) * 86400;
                assert_eq!(
                    cutoff(target(days), now).unwrap(),
                    Cutoff::Iso("2024-01-01T00:00:00+00:00".into())
                );
            }
            for days in [0, 6, 181, u32::MAX] {
                assert!(cutoff(target(days), 1704067200).is_err());
            }
        }
    }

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
