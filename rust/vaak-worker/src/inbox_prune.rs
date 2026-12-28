//! Background inbox housekeeping only. Never read delivery bodies or actor data.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use serde_json::json;

pub enum Task {
    Spool,
    Shadow,
    Push,
    Recover,
}

pub async fn run(backend: i32, table: i64, task: Task) -> Result<()> {
    // Claude: PHP checks the same candidate SQL before starting a worker.
    // Re-select under row locks here so a concurrent retry can never be
    // removed based on a stale result from the PHP preflight.
    let (relation, retention) = match task {
        Task::Shadow => (
            "ap_inbox_route_shadow",
            Some((
                "spool_id",
                include_str!("../../../api/sql/inbox-shadow-retention.sql"),
            )),
        ),
        Task::Push => (
            "ap_inbox_push",
            Some((
                "id",
                include_str!("../../../api/sql/inbox-push-retention.sql"),
            )),
        ),
        Task::Spool => (
            "ap_inbox_spool",
            Some((
                "id",
                include_str!("../../../api/sql/inbox-spool-retention.sql"),
            )),
        ),
        Task::Recover => ("ap_inbox_spool", None),
    };
    let mut db = connect(backend, table, relation).await?;
    db.batch_execute("SET lock_timeout='500ms'; SET statement_timeout='2s'")
        .await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "inbox cleanup declined");
    let tx = db.transaction().await?;
    tx.batch_execute(&format!("LOCK TABLE {relation} IN ROW EXCLUSIVE MODE"))
        .await?;
    let oid: i64 = tx
        .query_one("SELECT $1::text::regclass::oid::bigint", &[&relation])
        .await?
        .get(0);
    ensure!(oid == table, "inbox relation changed");
    let result = match retention {
        None => {
            // Claude: independent from expiry. Only reset abandoned claims.
            let sql = include_str!("../../../api/sql/inbox-recover.sql");
            let recovered = tx.execute(sql, &[]).await?;
            json!({"recovered":recovered})
        }
        Some((key, candidates)) => {
            let sql = format!(
                "WITH stale AS MATERIALIZED ({candidates} FOR UPDATE SKIP LOCKED)
                 DELETE FROM {relation} t USING stale s WHERE t.{key}=s.{key}"
            );
            let deleted = tx.execute(&sql, &[]).await?;
            json!({"deleted":deleted})
        }
    };
    tx.commit().await?;
    send(json!({"done":result}))
}
