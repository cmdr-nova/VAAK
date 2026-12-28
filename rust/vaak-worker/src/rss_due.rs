//! Background RSS scheduling. Only numeric IDs cross the adapter boundary.
//! PHP rechecks eligibility before each guarded HTTP fetch.
use crate::worker_bridge as bridge;
use anyhow::{ensure, Result};
use serde_json::json;

pub async fn run(backend: i32, table: i64, limit: i64, min_age: i32) -> Result<()> {
    let db = bridge::connect(backend, table, "rss_feeds").await?;
    let age = min_age.clamp(1, 180);
    let retry = age.min(5);
    let limit = limit.clamp(1, 50);
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "RSS adapter declined");
    // Use the database clock for both selection and the adapter's recheck.
    let rows = db
        .query(
            "SELECT id::bigint FROM rss_feeds
         WHERE enabled AND (last_fetched_at IS NULL OR
           last_fetched_at < NOW() - make_interval(mins =>
             CASE WHEN COALESCE(last_error,'') <> '' THEN $1::int ELSE $2::int END))
         ORDER BY CASE WHEN last_fetched_at IS NULL THEN 0
                       WHEN COALESCE(last_error,'') <> '' THEN 1 ELSE 2 END,
                  last_fetched_at NULLS FIRST, id
         LIMIT $3",
            &[&retry, &age, &limit],
        )
        .await?;
    let ids = rows
        .iter()
        .map(|r| r.try_get::<_, i64>(0))
        .collect::<Result<Vec<_>, _>>()?;
    bridge::send(json!({"done":{"ids":ids}}))
}
