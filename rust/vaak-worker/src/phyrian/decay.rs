//! The timer owns persistence for offline players. PHP retains lazy reads.
//! The SQL is also the pre-handshake rollback path for older binaries.
use super::{DAILY_DECAY, DECAY_GRACE_SECS};
use crate::worker_bridge as bridge;
use anyhow::{ensure, Result};
use serde_json::json;

const DECAY: &str = include_str!("../../../../api/sql/phyrian-decay.sql");

pub async fn run(backend: i32, table: i64, links: i64, limit: i64) -> Result<()> {
    let db = bridge::connect(backend, table, "phyrian_players").await?;
    let oid: i64 = db
        .query_one("SELECT 'phyrian_bridge_links'::regclass::oid::bigint", &[])
        .await?
        .try_get(0)?;
    ensure!(oid == links, "bridge link relation mismatch");
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "decay adapter declined");
    let row = db
        .query_one(
            DECAY,
            &[&limit.clamp(1, 2000), &DECAY_GRACE_SECS, &DAILY_DECAY],
        )
        .await?;
    let scanned: i64 = row.try_get("scanned")?;
    let changed: i64 = row.try_get("changed")?;
    bridge::send(json!({"done":{"scanned":scanned,"changed":changed}}))
}
