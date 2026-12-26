//! Historical repair has its own descending cursor. New events cannot
//! indefinitely push old holes out of reach. Never replace a live document.
use crate::{
    search_index::normalize,
    worker_bridge::{connect, read, send},
};
use anyhow::{ensure, Result};
use serde_json::json;
use tokio_postgres::Transaction;

fn position(raw: &str) -> i64 {
    raw.parse::<i64>()
        .ok()
        .filter(|n| *n > 0 && n.to_string() == raw)
        .unwrap_or(0)
}

async fn cursor(tx: &Transaction<'_>, apply: bool) -> Result<i64> {
    if apply {
        tx.execute(
            "INSERT INTO ap_search_meta(key,value) VALUES ('event_gap_before','0')
            ON CONFLICT(key) DO NOTHING",
            &[],
        )
        .await?;
    }
    let sql = if apply {
        "SELECT value FROM ap_search_meta WHERE key='event_gap_before' FOR UPDATE"
    } else {
        "SELECT value FROM ap_search_meta WHERE key='event_gap_before'"
    };
    Ok(tx
        .query_opt(sql, &[])
        .await?
        .map(|r| position(r.get(0)))
        .unwrap_or(0))
}

pub async fn run(backend: i32, table: i64, sources: &str, batch: i64, apply: bool) -> Result<()> {
    let mut db = connect(backend, table, "ap_search_docs").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let tx = db.build_transaction().read_only(!apply).start().await?;
    tx.batch_execute("SET LOCAL lock_timeout='250ms'; SET LOCAL statement_timeout='3s';
        LOCK TABLE ap_search_docs, events, ap_search_meta, outbox_notes, masto_statuses, mentions IN ACCESS SHARE MODE").await?;
    let same:bool=tx.query_one("SELECT 'ap_search_docs'::regclass::oid::bigint=$1 AND
        concat_ws(',', 'events'::regclass::oid, 'ap_search_meta'::regclass::oid,
        'outbox_notes'::regclass::oid, 'masto_statuses'::regclass::oid, 'mentions'::regclass::oid)=$2",
        &[&table,&sources]).await?.get(0);
    ensure!(same, "Search repair relations differ from PHP");
    let before = cursor(&tx, apply).await?;
    let head = tx
        .query_opt(
            "SELECT value FROM ap_search_meta WHERE key='event_index_id'",
            &[],
        )
        .await?
        .map(|r| position(r.get(0)))
        .unwrap_or(0);
    let top = if before > 0 {
        head.min(before - 1)
    } else {
        head
    };
    let limit = batch.clamp(1, 5000);
    // Bound raw primary keys before applying eligibility or the missing-doc
    // predicate. An almost complete index must not cause a full history scan.
    let window = tx
        .query(
            "SELECT id::bigint FROM events WHERE id>0 AND id<=$1::bigint
        ORDER BY id DESC LIMIT $2",
            &[&top, &(limit + 1)],
        )
        .await?;
    let scanned = window.len().min(limit as usize);
    let low = if scanned == 0 {
        0
    } else {
        window[scanned - 1].get::<_, i64>(0)
    };
    let mut next = if window.len() > scanned { low } else { 0 };
    let mut examined = scanned;
    let mut ids = Vec::new();
    let mut keys = Vec::new();
    let mut versions = Vec::new();
    let mut dates = Vec::new();
    let mut bodies = Vec::new();
    if low > 0 {
        // Only public, unambiguous objects. Deletion evidence and newer
        // versions take precedence over an older public summary.
        let sql = "SELECT e.id::bigint,e.summary,e.spoiler_text,rtrim(e.object_id,'/'),e.created_at,e.xmin::text
            FROM events e WHERE e.id BETWEEN $1::bigint AND $2::bigint
            AND e.visibility='public' AND e.type IN ('Create','Update','Quote','QuotePost','Announce')
            AND e.action_taken IN ('log','local_observe','compose','local_fav_update')
            AND e.summary<>'' AND e.created_at<>'' AND e.object_id ~ '^https://[^/[:space:]]+/[^[:space:]]+$'
            AND NOT EXISTS (SELECT 1 FROM ap_search_docs d WHERE d.source='event' AND d.source_pk=e.id)
            AND NOT EXISTS (SELECT 1 FROM events x WHERE rtrim(x.object_id,'/')=rtrim(e.object_id,'/')
                AND (x.type IN ('Delete','Tombstone') OR x.action_taken='deleted'
                  OR (x.type IN ('Create','Update','Quote','QuotePost','Announce') AND
                    (x.visibility IS DISTINCT FROM 'public' OR (x.id>e.id AND x.type IN ('Create','Update'))))))
            AND NOT EXISTS (SELECT 1 FROM outbox_notes o WHERE o.id IN (rtrim(e.object_id,'/'),rtrim(e.object_id,'/')||'/')
                AND o.visibility IS DISTINCT FROM 'public')
            AND NOT EXISTS (SELECT 1 FROM masto_statuses s WHERE s.note_id IN (rtrim(e.object_id,'/'),rtrim(e.object_id,'/')||'/')
                AND s.visibility IS DISTINCT FROM 'public')
            AND (e.object_id NOT LIKE 'https://mkultra.monster/users/%/notes/%' OR EXISTS (
                SELECT 1 FROM outbox_notes o WHERE o.id IN (rtrim(e.object_id,'/'),rtrim(e.object_id,'/')||'/')
                AND o.visibility='public'))
            ORDER BY e.id DESC LIMIT 250";
        let rows = tx.query(sql, &[&low, &top]).await?;
        if rows.len() == 250 {
            let last: i64 = rows.last().unwrap().get(0);
            if last > low {
                next = last;
                examined = window
                    .iter()
                    .take_while(|r| r.get::<_, i64>(0) >= last)
                    .count();
            }
        }
        for row in rows {
            let body = normalize(
                row.try_get(1)?,
                row.try_get::<_, Option<&str>>(2)?.unwrap_or_default(),
            );
            if body.is_empty() {
                continue;
            }
            ids.push(row.try_get::<_, i64>(0)?);
            versions.push(row.try_get::<_, String>(5)?);
            keys.push(row.try_get::<_, String>(3)?);
            dates.push(row.try_get::<_, String>(4)?);
            bodies.push(body);
        }
    }
    let mut found = 0i64;
    let mut repaired = 0u64;
    if !ids.is_empty() {
        // ap_mention_soft_delete also removes Search documents by URL.
        // Check all candidates together, including owner-specific #suffixes.
        let candidates = "WITH candidates AS (
            SELECT * FROM unnest($1::bigint[],$2::text[],$3::text[],$4::text[],$5::text[]) c(pk,obj,stamp,body,version)
        ), safe AS (
            SELECT c.* FROM candidates c WHERE NOT EXISTS (
              SELECT 1 FROM mentions m WHERE m.deleted_at IS NOT NULL
              AND rtrim(split_part(m.object_id,'#',1),'/')=rtrim(split_part(c.obj,'#',1),'/'))
        )";
        // Recheck the exact source revision immediately before insertion.
        // Do not lock events while normalizing text or checking tombstones.
        // Busy or changed sources can be revisited on the next sweep.
        let sql = if apply {
            format!(
                "{candidates}, current_rows AS (
                SELECT s.* FROM safe s JOIN events e ON e.id=s.pk AND e.xmin::text=s.version
                ORDER BY s.pk FOR SHARE OF e SKIP LOCKED
                ), added AS (
                INSERT INTO ap_search_docs(source,source_pk,object_id,created_at,body)
                SELECT 'event',pk,obj,stamp,body FROM current_rows ORDER BY pk
                ON CONFLICT(source,source_pk) DO NOTHING RETURNING 1)
                SELECT count(*),(SELECT count(*) FROM added) FROM safe"
            )
        } else {
            format!("{candidates} SELECT count(*),0::bigint FROM safe")
        };
        let result = tx
            .query_one(&sql, &[&ids, &keys, &dates, &bodies, &versions])
            .await?;
        found = result.get(0);
        repaired = result.get::<_, i64>(1) as u64;
    }
    if apply {
        ensure!(
            tx.execute(
                "UPDATE ap_search_meta SET value=$1 WHERE key='event_gap_before'",
                &[&next.to_string()]
            )
            .await?
                == 1,
            "gap cursor skipped"
        );
    }
    tx.commit().await?;
    send(
        json!({"done":{"scanned":examined,"missing":found,"repaired":repaired,"complete":next==0}}),
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn invalid_positions_do_not_authorize_forward_scans() {
        for text in ["", "-5", "09", " 4", "99999999999999999999999"] {
            assert_eq!(position(text), 0);
        }
        assert_eq!(position("42"), 42);
    }
}
