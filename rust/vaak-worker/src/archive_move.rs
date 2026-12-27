//! Scheduled cold copies only. No payloads cross the CLI bridge.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;

const PAGE: i64 = 250;

struct Source {
    table: &'static str,
    clock: &'static str,
    eligible: &'static str,
    required: &'static str,
    composite: bool,
}

fn source(name: &str) -> Result<Source> {
    let table = match name {
        "events" => "events",
        "ap_publish_delivery_queue" => "ap_publish_delivery_queue",
        "ap_fanout_delivery_queue" => "ap_fanout_delivery_queue",
        "ap_media_warm_queue" => "ap_media_warm_queue",
        "bsky_actor_refresh_queue" => "bsky_actor_refresh_queue",
        _ => anyhow::bail!("unknown archive source"),
    };
    let composite = table == "bsky_actor_refresh_queue";
    let events = table == "events";
    Ok(Source {
        table,
        clock: if events {
            "created_at"
        } else if composite {
            "queued_at"
        } else {
            "updated_at"
        },
        eligible: match table {
            "events" => "COALESCE(s.actor_id,'') NOT LIKE 'https://mkultra.monster/users/%'",
            "ap_fanout_delivery_queue" => "s.status IN ('succeeded','failed','resolved')",
            _ => "s.status IN ('succeeded','failed')",
        },
        required: if events { "TRUE" } else { "s.status='failed'" },
        composite,
    })
}

impl Source {
    // Claude: lock one page in primary-key order. An existing copy only
    // covers the same payload. Refresh jobs can reuse an owner/actor pair.
    // Keep conflicting sources and advance past them without overwriting history.
    fn statements(&self) -> (String, String) {
        let Self {
            table,
            clock,
            eligible,
            required,
            composite,
        } = self;
        let (key, primary, secondary, identity, join) = if *composite {
            (
                "s.owner_user_id, s.actor_ref",
                "s.owner_user_id",
                "s.actor_ref",
                "s.owner_user_id::text || ':' || s.actor_ref",
                "s.owner_user_id=p.k AND s.actor_ref=p.ref",
            )
        } else {
            ("s.id", "s.id", "''::text", "s.id::text", "s.id=p.k")
        };
        let descending = if *composite {
            "s.owner_user_id DESC, s.actor_ref DESC"
        } else {
            "s.id DESC"
        };
        let high = format!(
            "SELECT {primary}::bigint, {secondary} FROM {table} s ORDER BY {descending} LIMIT 1"
        );
        let range = if *composite {
            "(s.owner_user_id,s.actor_ref) > ($2::bigint,$3::text) AND (s.owner_user_id,s.actor_ref) <= ($4::bigint,$5::text)"
        } else {
            "s.id > $2::bigint AND s.id <= $3::bigint"
        };
        let sql = format!(
            r#"
WITH picked AS MATERIALIZED (
    SELECT {primary}::bigint AS k, {secondary} AS ref, {identity} AS sid,
           s.{clock} AS occurred, CASE WHEN {required} THEN row_to_json(s)::text END AS payload
    FROM {table} s WHERE {range} AND s.{clock} < $1 AND {eligible}
    ORDER BY {key} LIMIT {PAGE} FOR UPDATE OF s SKIP LOCKED
), prior AS MATERIALIZED (
    SELECT a.source_id, a.occurred_at = p.occurred AND a.payload_json::jsonb = p.payload::jsonb AS same
    FROM picked p JOIN ap_cold_archive a ON a.source_table='{table}' AND a.source_id=p.sid
    WHERE p.payload IS NOT NULL FOR SHARE OF a
), copied AS (
    INSERT INTO ap_cold_archive(source_table,source_id,occurred_at,payload_json,archived_at)
    SELECT '{table}',p.sid,p.occurred,p.payload,
           to_char(statement_timestamp() AT TIME ZONE 'UTC','YYYY-MM-DD"T"HH24:MI:SS"+00:00"')
    FROM picked p WHERE p.payload IS NOT NULL
      AND NOT EXISTS (SELECT FROM prior WHERE source_id=p.sid)
    RETURNING source_id, source_table, occurred_at, payload_json
), removed AS (
    DELETE FROM {table} s USING picked p WHERE {join}
      AND (p.payload IS NULL OR EXISTS (SELECT FROM copied c
           WHERE c.source_table='{table}' AND c.source_id=p.sid AND c.occurred_at=p.occurred
             AND c.payload_json=p.payload)
           OR p.sid IN (SELECT source_id FROM prior WHERE same))
    RETURNING 1
)
SELECT k, ref, (SELECT count(*) FROM picked), (SELECT count(*) FROM removed),
       (SELECT count(*) FROM prior WHERE NOT same)
FROM picked ORDER BY k DESC, ref DESC LIMIT 1"#
        );
        (high, sql)
    }
}

pub async fn run(
    name: &str,
    backend: i32,
    table: i64,
    archive: i64,
    now: i64,
    days: u32,
) -> Result<()> {
    let src = source(name)?;
    ensure!(
        now > 0 && now <= Utc::now().timestamp(),
        "invalid maintenance time"
    );
    let min = if name == "events" { 3 } else { 1 };
    ensure!((min..=90).contains(&days), "invalid source retention");
    let cutoff = DateTime::<Utc>::from_timestamp(now - i64::from(days) * 86400, 0)
        .context("invalid cutoff")?
        .to_rfc3339_opts(SecondsFormat::Secs, false);
    let mut db = connect(backend, table, src.table).await?;
    db.batch_execute("SET lock_timeout='500ms'; SET statement_timeout='3s'")
        .await?;
    let identity =
        "SELECT $1::text::regclass::oid::bigint=$2 AND 'ap_cold_archive'::regclass::oid::bigint=$3";
    ensure!(
        db.query_one(identity, &[&name, &table, &archive])
            .await?
            .get::<_, bool>(0),
        "archive relation mismatch"
    );
    let lock = format!(
        "LOCK TABLE {}, ap_cold_archive IN ROW EXCLUSIVE MODE",
        src.table
    );
    let (high, sql) = src.statements();
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "archive declined");
    let mut cursor = (i64::MIN, String::new());
    let mut upper: Option<(i64, String)> = None;
    let (mut deleted, mut conflicts) = (0i64, 0i64);
    loop {
        let tx = db.transaction().await?;
        tx.batch_execute(&lock).await?;
        ensure!(
            tx.query_one(identity, &[&name, &table, &archive])
                .await?
                .get::<_, bool>(0),
            "archive relation changed"
        );
        if upper.is_none() {
            let Some(row) = tx.query_opt(&high, &[]).await? else {
                tx.commit().await?;
                break;
            };
            upper = Some((row.get(0), row.get(1)));
        }
        let end = upper.as_ref().context("missing upper key")?;
        let row = if src.composite {
            tx.query_opt(&sql, &[&cutoff, &cursor.0, &cursor.1, &end.0, &end.1])
                .await
        } else {
            tx.query_opt(&sql, &[&cutoff, &cursor.0, &end.0]).await
        }
        .map_err(|err| {
            // PostgreSQL error details can include a complete failed row.
            anyhow::anyhow!(
                "archive page failed ({})",
                err.code().map_or("database", |c| c.code())
            )
        })?;
        let Some(row) = row else {
            tx.commit().await?;
            break;
        };
        let (picked, moved, held): (i64, i64, i64) = (row.get(2), row.get(3), row.get(4));
        ensure!(picked == moved + held, "archive page incomplete");
        cursor = (row.get(0), row.get(1));
        tx.commit().await?;
        deleted += moved;
        conflicts += held;
        if picked < PAGE {
            break;
        }
    }
    send(json!({"done":{"deleted":deleted,"conflicts":conflicts}}))
}
