//! Verified mirror candidates only. Drop the connection before grid I/O.
//! Claude: never send an avatar, snapshot or credential through this pipe.
use crate::worker_bridge as bridge;
use anyhow::{ensure, Result};
use serde_json::json;

const PLAN: &str = include_str!("../../../../api/sql/phyrian-sync-plan.sql");

pub async fn run(backend: i32, table: i64, owner: i64, limit: i64, force: bool) -> Result<()> {
    ensure!(owner >= 0, "invalid mirror owner");
    let db = bridge::connect(backend, table, "phyrian_bridge_links").await?;
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "mirror adapter declined");
    let rows = db
        .query(
            PLAN,
            &[&owner, &limit.clamp(1, 2000), &(force && owner > 0)],
        )
        .await?;
    let ids = rows
        .iter()
        .map(|row| row.try_get::<_, i64>(0))
        .collect::<Result<Vec<_>, _>>()?;
    bridge::send(json!({"done":{"ids":ids}}))
}
