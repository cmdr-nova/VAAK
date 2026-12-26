//! CLI bridge. One long-lived PHP parent owns authenticated API calls, local
//! import, notification and cache effects. No HTTP endpoint or per-job spawn.
//! A lost pipe is not an acknowledgement. Leave the lease/segment for recovery.
mod actor;
mod ingest;
mod sweep;

use crate::worker_bridge::connect;
use anyhow::{ensure, Result};
use serde_json::{json, Value};
use std::io::{self, Write};

fn send(data: &Value) -> Result<()> {
    let mut out = io::stdout().lock();
    serde_json::to_writer(&mut out, data)?;
    out.write_all(b"\n")?;
    out.flush()?;
    Ok(())
}

fn request(data: Value) -> Result<String> {
    send(&data)?;
    let mut line = String::new();
    ensure!(
        io::stdin().read_line(&mut line)? > 0,
        "adapter disconnected"
    );
    let reply = line.trim();
    ensure!(
        matches!(reply, "ok" | "failed" | "ignored"),
        "invalid adapter acknowledgement"
    );
    Ok(reply.to_owned())
}

fn ready() -> Result<()> {
    ensure!(request(json!({"ready":1}))? == "ok", "adapter declined");
    Ok(())
}

pub async fn refresh(limit: usize, backend: i32, table: i64) -> Result<()> {
    let db = connect(backend, table, "bsky_actor_refresh_queue").await?;
    ready()?;
    send(&json!({"done":actor::run(&db,limit,request).await?}))
}

pub fn ingest() -> Result<()> {
    ready()?;
    let dir = std::env::var_os("VAAK_JETSTREAM_STATE")
        .filter(|v| !v.is_empty())
        .unwrap_or_else(|| "/var/lib/mkultra/ap/jetstream".into());
    send(&json!({"done":ingest::run(std::path::Path::new(&dir), request)?}))
}

pub async fn gone_plan(
    backend: i32,
    table: i64,
    now: i64,
    limit: usize,
    sources: Option<&str>,
) -> Result<()> {
    let db = connect(backend, table, "bsky_posts").await?;
    if let Some(sources) = sources {
        db.batch_execute("SET statement_timeout = '2s'; SET lock_timeout = '500ms'")
            .await?;
        let actual: String = db
            .query_one(
                "SELECT concat_ws(',', 'bsky_graph_sync'::regclass::oid,
            'bsky_sessions'::regclass::oid, 'bsky_post_gone_checks'::regclass::oid)",
                &[],
            )
            .await?
            .get(0);
        ensure!(actual == sources, "sweep relations do not match PHP");
        ready()?;
        return send(&json!({"done":sweep::run(&db, now, limit).await?}));
    }
    ready()?;
    db.batch_execute("SET statement_timeout = '2s'; SET default_transaction_read_only = on")
        .await?;
    let due = sweep::plan(&db, now, limit).await?;
    send(&json!({"done":{"due":due}}))
}
