//! Cron only. Return local owner IDs, never credentials or timeline content.
use crate::worker_bridge::{connect, read, send};
use anyhow::{ensure, Result};
use serde_json::json;
use tokio_postgres::IsolationLevel;

const OWNERS: &str = include_str!("../../../api/sql/bsky-warm-owners.sql");

// Claude: advance by the whole slice. For a stable set of N owners the
// first N slots in consecutive ticks visit every owner exactly once.
fn offset(total: i64, limit: i64, tick: i64) -> i64 {
    if total <= limit {
        0
    } else {
        (i128::from(tick) * i128::from(limit) % i128::from(total)) as i64
    }
}

pub enum Plan {
    Rotate { limit: i64, tick: i64 },
    Page { after: i64, through: i64 },
}

pub async fn run(backend: i32, table: i64, users: i64, plan: Plan) -> Result<()> {
    let mut db = connect(backend, table, "bsky_sessions").await?;
    send(json!({"ready":1}))?;
    ensure!(read()?.trim() == "ok", "warm plan declined");
    let tx = db
        .build_transaction()
        .isolation_level(IsolationLevel::RepeatableRead)
        .read_only(true)
        .start()
        .await?;
    tx.batch_execute("LOCK TABLE bsky_sessions, ap_users IN ACCESS SHARE MODE")
        .await?;
    let same: bool = tx.query_one(
        "SELECT 'bsky_sessions'::regclass::oid::bigint = $1 AND 'ap_users'::regclass::oid::bigint = $2",
        &[&table, &users],
    ).await?.try_get(0)?;
    ensure!(same, "warm relations changed");
    let result = match plan {
        Plan::Rotate { limit, tick } => rotate(&tx, limit, tick).await?,
        Plan::Page { after, through } => {
            // Claude: both notification phases visit every eligible owner.
            // The initial upper bound prevents chasing new sign-ups forever.
            ensure!(after >= 0 && through >= after, "invalid owner range");
            let sql = format!(
                "{OWNERS} AND s.owner_user_id > $1 AND s.owner_user_id <= $2
                ORDER BY s.owner_user_id LIMIT 50"
            );
            let mut ids = Vec::new();
            for row in tx.query(&sql, &[&after, &through]).await? {
                ids.push(row.try_get::<_, i64>(0)?);
            }
            json!({"ids":ids})
        }
    };
    tx.commit().await?;
    send(json!({"done":result}))
}

async fn rotate(
    tx: &tokio_postgres::Transaction<'_>,
    limit: i64,
    tick: i64,
) -> Result<serde_json::Value> {
    ensure!((1..=50).contains(&limit) && tick >= 0, "invalid warm plan");
    let total: i64 = tx
        .query_one(&format!("SELECT count(*) FROM ({OWNERS}) eligible"), &[])
        .await?
        .try_get(0)?;
    let start = offset(total, limit, tick);
    let size = limit.min(total);
    let sql = format!("{OWNERS} ORDER BY s.owner_user_id LIMIT $1 OFFSET $2");
    let mut ids = Vec::new();
    for from in [start, 0_i64] {
        let take = size - ids.len() as i64;
        if take == 0 {
            break;
        }
        for row in tx.query(&sql, &[&take, &from]).await? {
            ids.push(row.try_get::<_, i64>(0)?);
        }
    }
    ensure!(ids.len() as i64 == size, "incomplete warm plan");
    Ok(json!({"ids":ids,"total":total,"offset":start}))
}

#[cfg(test)]
mod tests {
    use super::offset;

    #[test]
    fn covers_each_owner_before_repeating() {
        for n in 1..=105 {
            for limit in 1..=50 {
                let mut seen = vec![false; n as usize];
                for slot in 0..n {
                    let tick = 101 + slot / limit;
                    let owner = (offset(n, limit, tick) + slot % limit) % n;
                    assert!(!seen[owner as usize]);
                    seen[owner as usize] = true;
                }
            }
        }
        assert_eq!(offset(0, 2, 17), 0);
        assert_eq!(offset(7, 2, 3), 6);
    }
}
