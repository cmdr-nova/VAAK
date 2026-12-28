//! Read-only seven-day retention planner. Never fetch content, sign or delete.
use crate::worker_bridge::{connect, exchange, read, send};
use anyhow::{ensure, Result};
use chrono::{DateTime, Duration, SecondsFormat, Utc};
use serde_json::json;

pub async fn run(backend: i32, table: i64, profiles: i64, now: i64) -> Result<()> {
    let mut db = connect(backend, table, "masto_statuses").await?;
    let cutoff = DateTime::<Utc>::from_timestamp(now, 0)
        .and_then(|t| t.checked_sub_signed(Duration::days(7)))
        .ok_or_else(|| anyhow::anyhow!("invalid retention time"))?
        .to_rfc3339_opts(SecondsFormat::Secs, false);
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    // Keep profile names off argv. Finish all DB work before PHP starts delivery.
    let keys: Vec<String> = serde_json::from_value(exchange(json!({"op":"actors"}))?)?;
    ensure!(
        keys.len() <= 32
            && keys.iter().all(|s| !s.is_empty()
                && s.bytes()
                    .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == b'_')),
        "invalid actor page"
    );
    let tx = db.build_transaction().read_only(true).start().await?;
    tx.batch_execute("LOCK TABLE actor_profile, masto_statuses IN ACCESS SHARE MODE")
        .await?;
    let same:bool = tx.query_one("SELECT 'masto_statuses'::regclass::oid::bigint=$1 AND 'actor_profile'::regclass::oid::bigint=$2", &[&table,&profiles]).await?.get(0);
    ensure!(same, "retention relations changed");

    // One pass per page even on databases whose default collation cannot
    // use a prefix range. The extracted key is only a join hint. Require the
    // full literal local namespace too, including any underscores.
    let rows = tx.query(r#"
        SELECT actor_key, local_id::bigint
        FROM (
            SELECT p.actor_key, s.local_id, row_number() OVER
                (PARTITION BY p.actor_key ORDER BY s.published, s.local_id) AS position
            FROM masto_statuses s
            JOIN actor_profile p ON p.actor_key = split_part(s.note_id, '/', 5)
            WHERE p.actor_key = ANY($1::text[]) AND p.auto_delete_posts_7d=1
              AND starts_with(s.note_id, 'https://mkultra.monster/users/' || p.actor_key || '/notes/')
              AND s.published < $2
        ) ranked
        WHERE position <= 50 ORDER BY actor_key, position
    "#, &[&keys,&cutoff]).await?;
    let mut ids = Vec::with_capacity(rows.len());
    for row in rows {
        ids.push((row.try_get::<_, String>(0)?, row.try_get::<_, i64>(1)?));
    }
    tx.commit().await?;
    send(json!({"done":{"rows":ids}}))
}
