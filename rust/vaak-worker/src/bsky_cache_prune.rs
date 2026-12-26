//! CLI only. PHP supplies the retention cutoffs and the identity of all six relations.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;
use tokio_postgres::Transaction;

// Claude: match ap_bsky_posts_prune. A preview counts existing orphans;
// applying removes posts first, so newly orphaned old rows go in the same pass.
// bsky_crossposts is a protection check only, never a deletion target.
const TARGETS: [(&str, &str); 5] = [
    ("bsky_posts", "x.seen_at < $1"),
    (
        "bsky_post_links",
        "x.seen_at < $1
        AND NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri=x.bsky_uri)
        AND NOT EXISTS (SELECT 1 FROM bsky_crossposts c WHERE c.bsky_uri=x.bsky_uri)",
    ),
    (
        "bsky_post_observations",
        "x.last_seen_at < $1
        AND NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri=x.bsky_uri)",
    ),
    ("bsky_post_gone", "x.deleted_at < $1"),
    (
        "bsky_post_gone_checks",
        "x.checked_at < $1
        OR NOT EXISTS (SELECT 1 FROM bsky_posts p WHERE p.bsky_uri=x.bsky_uri)",
    ),
];

fn valid_cutoff(value: &str, now: i64) -> bool {
    // Timestamps are compared as text. Accept only the maintenance timer's
    // canonical UTC format and enforce its minimum three-day retention.
    DateTime::parse_from_rfc3339(value).is_ok_and(|t| {
        t.with_timezone(&Utc)
            .to_rfc3339_opts(SecondsFormat::Secs, false)
            == value
            && t.timestamp() <= now - 3 * 86400
    })
}

async fn prune(
    tx: &Transaction<'_>,
    target: (&str, &str),
    cutoff: &str,
    limit: Option<i64>,
    targeted: bool,
    removed: &mut Vec<String>,
) -> Result<u64> {
    let (table, filter) = target;
    // Only constant identifiers enter the SQL. Limit the locked keys before
    // deleting. An observation belongs to one owner even when the URI is shared.
    if let Some(limit) = limit {
        let (keys, join) = if table == "bsky_post_observations" {
            (
                "x.bsky_uri,x.owner_user_id",
                " AND d.owner_user_id=b.owner_user_id",
            )
        } else {
            ("x.bsky_uri", "")
        };
        // After a complete orphan pass the only new work this batch creates
        // is for the post URIs we just removed. Preserve all other predicates.
        let narrow = if targeted {
            " AND x.bsky_uri=ANY($3)"
        } else {
            ""
        };
        let sql = format!(
            "WITH batch AS MATERIALIZED (
            SELECT {keys} FROM {table} x WHERE ({filter}){narrow}
            LIMIT $2 FOR UPDATE OF x SKIP LOCKED)
            DELETE FROM {table} d USING batch b WHERE d.bsky_uri=b.bsky_uri{join}"
        );
        if table == "bsky_posts" {
            for row in tx
                .query(&(sql + " RETURNING d.bsky_uri"), &[&cutoff, &limit])
                .await?
            {
                removed.push(row.try_get(0)?);
            }
            Ok(removed.len() as u64)
        } else if targeted {
            Ok(tx
                .execute(&sql, &[&cutoff, &limit, &removed.as_slice()])
                .await?)
        } else {
            Ok(tx.execute(&sql, &[&cutoff, &limit]).await?)
        }
    } else {
        let n: i64 = tx
            .query_one(
                &format!("SELECT count(*) FROM {table} x WHERE {filter}"),
                &[&cutoff],
            )
            .await?
            .try_get(0)?;
        Ok(n.try_into()?)
    }
}

pub async fn run(
    backend: i32,
    table: i64,
    sources: &str,
    cutoff: &str,
    sweep: &str,
    apply: bool,
    (batch, passes): (i64, u32),
) -> Result<()> {
    let mut db = connect(backend, table, "bsky_posts").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "adapter declined");
    let now = Utc::now().timestamp();
    ensure!(
        valid_cutoff(cutoff, now) && valid_cutoff(sweep, now),
        "invalid Bluesky retention cutoff"
    );
    let started = std::time::Instant::now();
    let mut totals = [0u64; 5];
    let mut full = [true; 5];
    let mut rounds = 0;
    loop {
        // Re-pin and recheck on every transaction, including after a schema change.
        let tx = db.build_transaction().read_only(!apply).start().await?;
        tx.batch_execute(
            "SET LOCAL lock_timeout='500ms';
        LOCK TABLE bsky_posts,bsky_post_links,bsky_crossposts,bsky_post_observations,
        bsky_post_gone,bsky_post_gone_checks IN ACCESS SHARE MODE",
        )
        .await?;
        let same: bool = tx
            .query_one(
                "SELECT 'bsky_posts'::regclass::oid::bigint=$1 AND
        concat_ws(',', 'bsky_post_links'::regclass::oid,'bsky_crossposts'::regclass::oid,
        'bsky_post_observations'::regclass::oid,'bsky_post_gone'::regclass::oid,
        'bsky_post_gone_checks'::regclass::oid)=$2",
                &[&table, &sources],
            )
            .await?
            .try_get(0)?;
        ensure!(same, "Bluesky cache relations differ from PHP");
        let mut counts = [0u64; 5];
        let mut removed = Vec::new();
        for (i, target) in TARGETS.iter().enumerate() {
            if !apply && i == 4 {
                continue;
            }
            // A post deletion can create new orphan links, observations and sweep
            // stamps. Otherwise leave exhausted tables alone for the rest of the run.
            if !full[i] && !(counts[0] > 0 && matches!(i, 1 | 2 | 4)) {
                continue;
            }
            counts[i] = prune(
                &tx,
                *target,
                if i == 4 { sweep } else { cutoff },
                apply.then_some(batch),
                !full[i],
                &mut removed,
            )
            .await?;
        }
        tx.commit().await?;
        rounds += 1;
        for i in 0..5 {
            totals[i] += counts[i];
            full[i] = apply && counts[i] == batch as u64;
        }
        if !full.contains(&true) || rounds >= passes || started.elapsed().as_secs() >= 8 {
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(25)).await;
    }
    let [posts, links, observations, gone, checks] = totals;
    send(
        json!({"done":{"posts":posts,"links":links,"observations":observations,"gone":gone,
        "checks":checks,"rounds":rounds,"limited":full.contains(&true)}}),
    )
}

#[test]
fn retention_bounds() {
    let day = 86400;
    let now = DateTime::parse_from_rfc3339("2026-12-26T00:00:00+00:00")
        .unwrap()
        .timestamp();
    assert!(valid_cutoff("2026-12-23T00:00:00+00:00", now));
    assert!(!valid_cutoff("2026-12-23T00:00:00+00:00", now - day));
    for bad in [
        "",
        "not-a-date",
        "2026-12-01T00:00:00Z",
        "2026-12-01T00:00:00-03:00",
        "2026-12-23T00:00:01+00:00",
    ] {
        assert!(!valid_cutoff(bad, now));
    }
}
