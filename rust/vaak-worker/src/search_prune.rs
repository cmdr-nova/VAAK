//! Scheduled cleanup only. Never mutate source rows or the event-index cursor.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use serde_json::json;

const DELETE_MISSING: [&str; 4] = [
    "DELETE FROM ap_search_docs d WHERE d.source = 'event'
        AND NOT EXISTS (SELECT 1 FROM events e WHERE e.id = d.source_pk)",
    "DELETE FROM ap_search_docs d WHERE d.source = 'mention'
        AND NOT EXISTS (SELECT 1 FROM mentions m WHERE m.id = d.source_pk AND m.deleted_at IS NULL)",
    "DELETE FROM ap_search_docs d WHERE d.source = 'status'
        AND NOT EXISTS (SELECT 1 FROM masto_statuses s WHERE s.local_id = d.source_pk)",
    "DELETE FROM ap_search_docs d WHERE d.source = 'bsky_post'
        AND NOT EXISTS (SELECT 1 FROM bsky_posts b WHERE b.bsky_uri = d.object_id)",
];

pub async fn run(backend: i32, table: i64, sources: &str) -> Result<()> {
    let mut db = connect(backend, table, "ap_search_docs").await?;
    send(json!({"ready": 1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let tx = db.transaction().await?;
    // Pin names through commit. ACCESS SHARE allows ordinary reads and writes.
    // A different search_path could otherwise make live documents look orphaned.
    tx.batch_execute(
        "LOCK TABLE ap_search_docs, events, mentions, masto_statuses, bsky_posts
        IN ACCESS SHARE MODE",
    )
    .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'ap_search_docs'::regclass::oid::bigint = $1 AND
         concat_ws(',', 'events'::regclass::oid, 'mentions'::regclass::oid,
                   'masto_statuses'::regclass::oid, 'bsky_posts'::regclass::oid) = $2",
            &[&table, &sources],
        )
        .await?
        .get(0);
    ensure!(same, "Search source relations differ from PHP");
    let mut dropped = 0;
    for sql in DELETE_MISSING {
        dropped += tx.execute(sql, &[]).await?;
    }
    tx.commit().await?;
    send(json!({"done": {"dropped": dropped}}))
}
