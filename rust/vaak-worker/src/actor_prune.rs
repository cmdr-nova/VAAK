//! Daily cache retention. Never mutate the relationship graph or account IDs.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::json;
use tokio_postgres::error::SqlState;

const FILTER: &str = include_str!("../../../api/sql/remote-actor-retention.sql");
const SOURCES: &str = "SELECT 'remote_actors'::regclass::oid::bigint = $1 AND
    concat_ws(',', 'following'::regclass::oid, 'followers'::regclass::oid,
        'ap_follow_requests'::regclass::oid, 'masto_account_actors'::regclass::oid) = $2";

pub async fn run(backend: i32, table: i64, sources: &str, now: i64, days: u32) -> Result<()> {
    ensure!(
        (14..=365).contains(&days) && now > 0 && now <= Utc::now().timestamp(),
        "invalid actor retention"
    );
    let cutoff = DateTime::<Utc>::from_timestamp(now - i64::from(days) * 86400, 0)
        .unwrap()
        .to_rfc3339_opts(SecondsFormat::Secs, false);
    let mut db = connect(backend, table, "remote_actors").await?;
    db.batch_execute("SET lock_timeout='100ms'; SET statement_timeout='2s'; SET idle_in_transaction_session_timeout='1s'")
        .await?;
    let filter = FILTER.replace('?', "$1");
    let select = format!(
        "SELECT ra.updated_at, ra.actor_id FROM remote_actors ra
        WHERE (ra.updated_at, ra.actor_id) > ($2, $3) AND {filter}
        ORDER BY ra.updated_at, ra.actor_id LIMIT 100 FOR UPDATE OF ra SKIP LOCKED"
    );
    let delete =
        format!("DELETE FROM remote_actors AS ra WHERE ra.actor_id = ANY($2::text[]) AND {filter}");
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "actor cleanup declined");
    let (mut stamp, mut actor) = (String::new(), String::new());
    let mut deleted = 0;
    let mut deferred = false;
    for _ in 0..50 {
        let tx = db.transaction().await?;
        // Pin all five relations before comparing against the scheduler.
        tx.batch_execute("SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
            LOCK TABLE remote_actors IN ROW EXCLUSIVE MODE;
            LOCK TABLE following, followers, ap_follow_requests, masto_account_actors IN ACCESS SHARE MODE").await?;
        let same: bool = tx.query_one(SOURCES, &[&table, &sources]).await?.get(0);
        ensure!(same, "actor retention relations changed");
        let rows = tx.query(&select, &[&cutoff, &stamp, &actor]).await?;
        let Some(last) = rows.last() else { break };
        stamp = last.get(0);
        actor = last.get(1);
        let ids: Vec<&str> = rows.iter().map(|row| row.get(1)).collect();
        // Claude: do the scan before the short write fence. Defer immediately
        // if a follow or account mapping is in flight. READ COMMITTED gives
        // the final predicate a new snapshot after the fence is acquired.
        if let Err(e)=tx.batch_execute("SET LOCAL statement_timeout='100ms';
            LOCK TABLE following, followers, ap_follow_requests, masto_account_actors IN SHARE MODE NOWAIT").await {
            if e.code()==Some(&SqlState::LOCK_NOT_AVAILABLE) {
                tx.rollback().await?;
                deferred=true;
                break;
            }
            return Err(e.into());
        }
        let count = tx.execute(&delete, &[&cutoff, &ids]).await?;
        tx.commit().await?;
        deleted += count;
        if rows.len() < 100 {
            break;
        }
    }
    send(json!({"done":{"deleted":deleted,"deferred":deferred}}))
}
