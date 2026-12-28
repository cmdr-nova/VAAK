//! Background avatar/header candidate discovery. The adapter owns the
//! account-scoped follow list, metadata checks and guarded HTTP/R2 effects.
use crate::worker_bridge as bridge;
use anyhow::{ensure, Result};
use serde_json::json;
use std::collections::HashSet;
use tokio_postgres::Client;

async fn recent(db: &Client, limit: i64) -> Result<Vec<String>> {
    // A complete top-N in the newest window is also the global top-N.
    // Group raw IDs before canonicalization, matching the original LIMIT.
    let window = db
        .query_one(
            "WITH newest AS MATERIALIZED (
            SELECT id, actor_id, type FROM events ORDER BY id DESC LIMIT 4096
         ), ranked AS (
            SELECT actor_id, max(id) AS latest FROM newest
            WHERE type IN ('Create','Announce') AND actor_id <> ''
            GROUP BY actor_id ORDER BY latest DESC LIMIT $1
         )
         SELECT ARRAY(SELECT actor_id::text FROM ranked ORDER BY latest DESC),
                (SELECT count(*) FROM newest)",
            &[&limit],
        )
        .await?;
    let ids: Vec<String> = window.try_get(0)?;
    if ids.len() == limit as usize || window.try_get::<_, i64>(1)? < 4096 {
        return Ok(ids);
    }
    // Bursty or mostly unrelated activity can hide a qualifying older actor.
    let all = db
        .query(
            "SELECT actor_id FROM events WHERE type IN ('Create','Announce') AND actor_id <> ''
         GROUP BY actor_id ORDER BY max(id) DESC LIMIT $1",
            &[&limit],
        )
        .await?;
    Ok(all.iter().map(|r| r.get(0)).collect())
}

pub async fn run(backend: i32, table: i64, actors: i64, events: i64, cutoff: &str) -> Result<()> {
    let db = bridge::connect(backend, table, "events").await?;
    let oid: i64 = db
        .query_one("SELECT 'remote_actors'::regclass::oid::bigint", &[])
        .await?
        .get(0);
    ensure!(oid == actors, "actor relation mismatch");
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "media adapter declined");
    let mut ids = recent(&db, events.clamp(20, 500)).await?;
    let missing = db
        .query(
            "SELECT actor_id FROM remote_actors WHERE icon_source_url IS NULL OR icon_source_url=''
         ORDER BY updated_at DESC, actor_id LIMIT 80",
            &[],
        )
        .await?;
    let stale = db
        .query(
            "SELECT actor_id FROM remote_actors WHERE updated_at < $1
         ORDER BY updated_at, actor_id LIMIT 200",
            &[&cutoff],
        )
        .await?;
    ids.extend(
        missing
            .iter()
            .chain(&stale)
            .filter_map(|r| r.get::<_, Option<String>>(0)),
    );
    let mut seen = HashSet::new();
    ids.retain(|id| seen.insert(id.clone()));
    bridge::send(json!({"done":{"actors":ids}}))
}
