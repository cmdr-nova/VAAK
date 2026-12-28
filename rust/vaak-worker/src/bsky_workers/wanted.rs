//! Build the shared Jetstream filter. PHP owns the single publisher lock and
//! final rename. No DIDs, tokens or per-account graph data on the CLI pipe.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use regex::Regex;
use serde_json::json;
use std::fs::OpenOptions;
use std::io::{BufWriter, Write};
use std::path::PathBuf;

const OBSERVERS: &str = include_str!("../../../../api/sql/jetstream-observers.sql");

pub async fn run(backend: i32, table: i64, sources: &str, stage: &str) -> Result<()> {
    ensure!(
        stage.len() == 32 && stage.bytes().all(|b| b.is_ascii_hexdigit()),
        "invalid stage"
    );
    let mut db = connect(backend, table, "bsky_sessions").await?;
    let tx = db.build_transaction().read_only(true).start().await?;
    tx.batch_execute("LOCK TABLE bsky_sessions, ap_users, bsky_graph_sync IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'bsky_sessions'::regclass::oid::bigint=$1 AND
        concat_ws(',', 'ap_users'::regclass::oid, 'bsky_graph_sync'::regclass::oid)=$2",
            &[&table, &sources],
        )
        .await?
        .try_get(0)?;
    ensure!(same, "Jetstream sources changed");
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "refresh declined");
    let dir = std::env::var_os("VAAK_JETSTREAM_STATE")
        .filter(|d| !d.is_empty())
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("/var/lib/mkultra/ap/jetstream"));
    let mut options = OpenOptions::new();
    options.write(true).create_new(true);
    #[cfg(unix)]
    std::os::unix::fs::OpenOptionsExt::mode(&mut options, 0o600);
    let mut out = BufWriter::new(options.open(dir.join(format!(".wanted-{stage}.tmp")))?);
    // One snapshot across pages, byte order matching the Python shard selector.
    let sql = format!(
        r#"DECLARE wanted NO SCROLL CURSOR FOR
        SELECT owner_did,did FROM ({OBSERVERS}) edges ORDER BY did COLLATE "C""#
    );
    tx.batch_execute(&sql).await?;
    let valid = Regex::new(r"^did:[a-z]+:[a-zA-Z0-9._:%-]*[a-zA-Z0-9._-]$")?;
    let mut previous = String::new();
    let mut count = 0u64;
    out.write_all(b"[")?;
    loop {
        let rows = tx.query("FETCH FORWARD 512 FROM wanted", &[]).await?;
        for row in &rows {
            let owner: &str = row.try_get(0)?;
            let did: &str = row.try_get(1)?;
            if did == previous
                || did.len() > 2048
                || owner.len() > 2048
                || !valid.is_match(did)
                || !valid.is_match(owner)
            {
                continue;
            }
            if count > 0 {
                out.write_all(b",")?;
            }
            serde_json::to_writer(&mut out, did)?;
            previous.clear();
            previous.push_str(did);
            count += 1;
        }
        if rows.len() < 512 {
            break;
        }
    }
    tx.commit().await?;
    out.write_all(b"]\n")?;
    out.flush()?;
    out.get_ref().sync_all()?;
    send(json!({"done":{"count":count,"bytes":out.get_ref().metadata()?.len()}}))
}
