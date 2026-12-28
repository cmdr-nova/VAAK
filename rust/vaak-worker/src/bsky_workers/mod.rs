//! CLI bridge. One long-lived PHP parent owns authenticated API calls, local
//! import, notification and cache effects. No HTTP endpoint or per-job spawn.
//! A lost pipe is not an acknowledgement. Leave the lease/segment for recovery.
mod actor;
mod ingest;
mod schedule;
mod sweep;
pub(crate) mod wanted;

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

pub async fn refresh(
    limit: usize,
    backend: i32,
    table: i64,
    sources: Option<&str>,
    backpressure: bool,
) -> Result<()> {
    let mut db = connect(backend, table, "bsky_actor_refresh_queue").await?;
    if let Some(expected) = sources {
        let actual: String = db
            .query_one(
                "SELECT concat_ws(',', 'bsky_sessions'::regclass::oid, 'ap_users'::regclass::oid)",
                &[],
            )
            .await?
            .try_get(0)?;
        ensure!(actual == expected, "actor schedule relations differ");
    }
    ready()?;
    let (limit, pressured) = crate::queue_budget::Queue::Actors
        .budget(&db, limit, backpressure)
        .await?;
    let mut scheduled = None;
    if let Some(expected) = sources {
        // A failed page is retried on the next timer. Do not starve the drain.
        match schedule::run(&mut db, table, expected).await {
            Ok(count) => scheduled = Some(count),
            Err(error) => {
                // Do not log database detail or a queue row.
                let code = error
                    .downcast_ref::<tokio_postgres::Error>()
                    .and_then(|e| e.code())
                    .map(|s| s.code())
                    .unwrap_or("local");
                eprintln!("[actor-refresh] sync schedule deferred code={code}");
            }
        }
    }
    let mut stats = actor::run(&db, limit, request).await?;
    if sources.is_some() {
        stats["scheduled"] = json!(scheduled);
    }
    if pressured {
        stats["backpressure"] = json!(true);
    }
    send(&json!({"done":stats}))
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
