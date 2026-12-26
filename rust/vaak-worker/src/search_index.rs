//! Scheduled event indexing only. Never advance event_index_id separately
//! from the documents it covers, even on retry or concurrent cron runs.
use crate::{
    library::body::fix_utf8,
    worker_bridge::{connect, read, send},
};
use anyhow::{ensure, Result};
use regex::Regex;
use serde_json::json;
use std::{collections::HashSet, sync::OnceLock};
use tokio_postgres::Client;

fn trim(s: &str) -> &str {
    s.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b'])
}

pub(crate) fn normalize(summary: &str, spoiler: &str) -> String {
    static SPACE: OnceLock<Regex> = OnceLock::new();
    static TAG: OnceLock<Regex> = OnceLock::new();
    let plain = fix_utf8(summary);
    let warning = fix_utf8(spoiler);
    let combined = format!("{}\n{}", trim(&warning), trim(&plain));
    let decoded = crate::html_entities::decode(&combined);
    let folded = SPACE
        .get_or_init(|| Regex::new(r"\s+").unwrap())
        .replace_all(&decoded, " ");
    let mut body: String = trim(&folded).chars().take(8000).collect();
    let mut seen = HashSet::new();
    let mut suffix = String::new();
    for tag in TAG
        .get_or_init(|| Regex::new(r"#([\p{L}\p{N}_]{1,100})").unwrap())
        .captures_iter(&body)
    {
        let key = crate::search::php_lowercase(&tag[1]);
        if seen.insert(key.clone()) {
            suffix.push_str(" htag_");
            suffix.push_str(&key);
        }
    }
    body.push_str(&suffix);
    trim(&body).to_owned()
}

async fn index_batch(db: &mut Client, table: i64, sources: &str, limit: i64) -> Result<usize> {
    let tx = db.transaction().await?;
    tx.batch_execute("LOCK TABLE ap_search_docs, events, ap_search_meta IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx
        .query_one(
            "SELECT 'ap_search_docs'::regclass::oid::bigint = $1 AND
         concat_ws(',', 'events'::regclass::oid, 'ap_search_meta'::regclass::oid) = $2",
            &[&table, &sources],
        )
        .await?
        .get(0);
    ensure!(same, "Search index relations differ from PHP");
    tx.execute(
        "INSERT INTO ap_search_meta(key,value) VALUES ('event_index_id','0')
        ON CONFLICT(key) DO NOTHING",
        &[],
    )
    .await?;
    let stored: String = tx
        .query_one(
            "SELECT value FROM ap_search_meta WHERE key='event_index_id' FOR UPDATE",
            &[],
        )
        .await?
        .try_get(0)?;
    // Replay from zero on malformed or overflowing metadata. Never guess ahead.
    let cursor = stored
        .parse::<i64>()
        .ok()
        .filter(|n| *n >= 0 && n.to_string() == stored)
        .unwrap_or(0);
    let rows = tx
        .query(
            "SELECT id::bigint, summary, spoiler_text, object_id, created_at
        FROM events WHERE id > $1::bigint
        AND type IN ('Create','Announce','Update','Quote','QuotePost')
        AND action_taken IN ('log','local_observe','compose','local_fav_update')
        AND summary IS NOT NULL AND summary <> '' ORDER BY id LIMIT $2",
            &[&cursor, &limit],
        )
        .await?;
    let mut ids = Vec::new();
    let mut objects = Vec::new();
    let mut dates = Vec::new();
    let mut bodies = Vec::new();
    let mut empty = Vec::new();
    let mut last = cursor;
    for row in &rows {
        last = row.try_get::<_, i64>(0)?;
        let body = normalize(
            row.try_get(1)?,
            row.try_get::<_, Option<&str>>(2)?.unwrap_or_default(),
        );
        if body.is_empty() {
            empty.push(last);
            continue;
        }
        ids.push(last);
        objects.push(
            row.try_get::<_, Option<&str>>(3)?
                .filter(|s| !s.is_empty())
                .map(|s| s.trim_end_matches('/')),
        );
        dates.push(
            row.try_get::<_, Option<String>>(4)?
                .filter(|s| !s.is_empty())
                .unwrap_or_else(|| {
                    chrono::Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, false)
                }),
        );
        bodies.push(body);
    }
    if !empty.is_empty() {
        tx.execute(
            "DELETE FROM ap_search_docs WHERE source='event' AND source_pk=ANY($1::bigint[])",
            &[&empty],
        )
        .await?;
    }
    if !ids.is_empty() {
        let written = tx
            .execute(
                "INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body)
            SELECT 'event', * FROM unnest($1::bigint[], $2::text[], $3::text[], $4::text[])
            ON CONFLICT(source,source_pk) DO UPDATE SET object_id=excluded.object_id,
            created_at=excluded.created_at, body=excluded.body",
                &[&ids, &objects, &dates, &bodies],
            )
            .await?;
        ensure!(written == ids.len() as u64, "incomplete Search batch");
    }
    if stored != last.to_string() {
        let saved = tx
            .execute(
                "UPDATE ap_search_meta SET value=$1 WHERE key='event_index_id'",
                &[&last.to_string()],
            )
            .await?;
        ensure!(saved == 1, "cursor write skipped");
    }
    tx.commit().await?;
    Ok(rows.len())
}

pub async fn run(backend: i32, table: i64, sources: &str, batch: i64, passes: usize) -> Result<()> {
    let mut db = connect(backend, table, "ap_search_docs").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let limit = batch.clamp(100, 5000);
    let mut indexed = 0;
    for _ in 0..passes.clamp(1, 400) {
        match index_batch(&mut db, table, sources, limit).await {
            Ok(n) => {
                indexed += n;
                if n < limit as usize {
                    break;
                }
            }
            Err(err) => {
                // Do not put document text or SQL error details in cron logs.
                let code = err
                    .downcast_ref::<tokio_postgres::Error>()
                    .and_then(|e| e.code())
                    .map(|s| s.code())
                    .unwrap_or("worker");
                eprintln!("[search-index] batch failed ({code}), retry from committed cursor");
                return send(json!({"done":{"indexed":indexed,"failed":true}}));
            }
        }
    }
    send(json!({"done":{"indexed":indexed,"failed":false}}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn normalize_for_search() {
        assert_eq!(
            normalize("  café &amp; #Tea  #tea #ΟΣ", "⚠\nCW"),
            "⚠ CW café & #Tea #tea #ΟΣ htag_tea htag_ος"
        );
        assert_eq!(normalize("&#32; \t", ""), "");
        assert_eq!(normalize("cafÃ©", ""), "café");
        let text = "🍵".repeat(8000);
        assert_eq!(normalize(&format!("{text}#extra"), ""), text);
    }
}
