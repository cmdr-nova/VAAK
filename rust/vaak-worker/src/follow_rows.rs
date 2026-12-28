//! Timer-only PostgreSQL reader. PHP supplies normalized hosts over stdin.
//! Keep the pure follow_fallback planner independent of database access.
use crate::worker_bridge as bridge;
use anyhow::{ensure, Result};
use serde::Deserialize;
use serde_json::json;
use std::collections::HashSet;

#[derive(Deserialize)]
struct Request {
    hosts: Vec<String>,
    per_host: i64,
    pending_before: String,
}

pub async fn run(backend: i32, table: i64) -> Result<()> {
    let db = bridge::connect(backend, table, "following").await?;
    bridge::send(json!({"ready":1}))?;
    ensure!(bridge::read()?.trim() == "ok", "follow adapter declined");
    let request: Request = serde_json::from_value(bridge::exchange(json!({"op":"hosts"}))?)?;
    ensure!(
        request.hosts.len() <= 64 && (1..=50).contains(&request.per_host),
        "invalid follow limits"
    );

    // LIMIT belongs inside LATERAL. A busy host must not take the next
    // host's slots. Pending follows outside the host window still qualify.
    let rows = db
        .query(
            "SELECT f.owner_actor_id, f.actor_id, f.host, f.follow_state, f.state_at, f.followed_at
         FROM unnest($1::text[]) WITH ORDINALITY AS h(host, pos)
         CROSS JOIN LATERAL (
            SELECT owner_actor_id, actor_id, host, follow_state, state_at, followed_at
            FROM following WHERE host=h.host
            ORDER BY follow_state, owner_actor_id, actor_id LIMIT $2
         ) AS f
         ORDER BY h.pos, f.follow_state, f.owner_actor_id, f.actor_id",
            &[&request.hosts, &request.per_host],
        )
        .await?;
    let pending = if request.pending_before.is_empty() {
        Vec::new()
    } else {
        db.query(
            "SELECT owner_actor_id, actor_id, host, follow_state, state_at, followed_at
             FROM following WHERE follow_state='pending' AND state_at <= $1
             ORDER BY state_at, owner_actor_id, actor_id LIMIT 50",
            &[&request.pending_before],
        )
        .await?
    };
    let mut seen = HashSet::new();
    let mut output = Vec::new();
    for row in rows.iter().chain(&pending) {
        let owner: &str = row.try_get(0)?;
        let actor: &str = row.try_get(1)?;
        let pair = (owner.trim_end_matches('/'), actor.trim_end_matches('/'));
        if (pair.0.is_empty() && pair.1.is_empty()) || !seen.insert(pair) {
            continue;
        }
        output.push(json!({
            "owner_actor_id": owner, "actor_id": actor,
            "host": row.try_get::<_,Option<&str>>(2)?,
            "follow_state": row.try_get::<_,Option<&str>>(3)?,
            "state_at": row.try_get::<_,Option<&str>>(4)?,
            "followed_at": row.try_get::<_,Option<&str>>(5)?,
        }));
    }
    bridge::send(json!({"done":{"rows":output}}))
}
