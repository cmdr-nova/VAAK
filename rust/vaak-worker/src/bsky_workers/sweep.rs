//! Select only posts outside Jetstream coverage. Only write check timestamps.
//! PHP retains the guarded AppView call and validates the whole response.
use anyhow::{ensure, Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
use serde_json::{json, Value};
use tokio_postgres::Client;

const WINDOW: i64 = 172800;
const POINTS: [i64; 5] = [300, 1800, 10800, 43200, 129600];

fn due(published: i64, checked: Option<i64>, now: i64) -> bool {
    let age = now.saturating_sub(published);
    age <= WINDOW
        && POINTS
            .iter()
            .rev()
            .find(|&&p| p <= age)
            .is_some_and(|p| checked.is_none_or(|c| c < published + p))
}

fn timestamp(s: &str) -> Option<i64> {
    DateTime::parse_from_rfc3339(s)
        .ok()
        .map(|date| date.timestamp())
}

pub(super) async fn plan(db: &Client, now: i64, limit: usize) -> Result<Vec<String>> {
    let since = DateTime::<Utc>::from_timestamp(now.saturating_sub(WINDOW + 86400), 0)
        .context("invalid sweep time")?
        .to_rfc3339_opts(SecondsFormat::Secs, false);
    let rows = db.query(
        "SELECT p.bsky_uri, p.author_did, COALESCE(p.published_at,p.indexed_at,''), c.checked_at
         FROM bsky_posts p LEFT JOIN bsky_post_gone_checks c ON c.bsky_uri=p.bsky_uri
         WHERE p.seen_at >= $1
           AND NOT EXISTS (SELECT 1 FROM bsky_sessions s WHERE s.did=p.author_did)
           AND NOT EXISTS (SELECT 1 FROM bsky_graph_sync g
                           WHERE g.kind='follow' AND g.target_did=p.author_did)
         ORDER BY p.seen_at DESC, p.bsky_uri LIMIT 3000", &[&since]).await?;
    let mut result = Vec::new();
    for row in rows {
        let uri: &str = row.try_get(0)?;
        let Some(did) = row.try_get::<_, Option<&str>>(1)? else {
            continue;
        };
        let Some(key) = uri.strip_prefix(&format!("at://{did}/app.bsky.feed.post/")) else {
            continue;
        };
        if !did.starts_with("did:")
            || did.len() == 4
            || did.contains('/')
            || key.is_empty()
            || key.contains('/')
            || uri.chars().any(char::is_whitespace)
        {
            continue;
        }
        let Some(published) = timestamp(row.try_get(2)?) else {
            continue;
        };
        let checked = row.try_get::<_, Option<&str>>(3)?.and_then(timestamp);
        if due(published, checked, now) {
            result.push(uri.to_owned());
            if result.len() >= limit.clamp(1, 100) {
                break;
            }
        }
    }
    Ok(result)
}

#[derive(serde::Deserialize)]
#[serde(tag = "status", rename_all = "lowercase", deny_unknown_fields)]
enum Confirmation {
    Stop,
    Failed,
    Checked { found: Vec<String>, removed: usize },
}

pub(super) async fn run(db: &Client, now: i64, limit: usize) -> Result<Value> {
    let stamp = DateTime::<Utc>::from_timestamp(now, 0)
        .context("invalid sweep time")?
        .to_rfc3339_opts(SecondsFormat::Secs, false);
    let mut checked = 0;
    let mut removed = 0;
    let mut failed = 0;
    for chunk in plan(db, now, limit).await?.chunks(25) {
        // Claude: no open transaction during AppView I/O. PHP alone validates
        // the entire reply and applies tombstones. Never infer absence on EOF.
        let reply = crate::worker_bridge::exchange(json!({"op":"confirm","uris":chunk}))?;
        match serde_json::from_value(reply)? {
            Confirmation::Stop => break,
            Confirmation::Failed => failed += chunk.len(),
            Confirmation::Checked {
                found,
                removed: count,
            } => {
                let missing: Vec<_> = chunk.iter().filter(|uri| !found.contains(uri)).collect();
                ensure!(
                    found.len() + missing.len() == chunk.len()
                        && found.iter().all(|uri| chunk.contains(uri))
                        && count <= missing.len(),
                    "invalid sweep confirmation"
                );
                // Disjoint keys in one atomic statement. A slower sweep must
                // neither overwrite nor delete a newer UTC checkpoint.
                db.execute(
                    "WITH cleared AS (
                    DELETE FROM bsky_post_gone_checks WHERE bsky_uri = ANY($1::text[])
                      AND checked_at <= $2
                )
                INSERT INTO bsky_post_gone_checks (bsky_uri, checked_at)
                SELECT uri, $2 FROM unnest($3::text[]) AS batch(uri) ORDER BY uri
                ON CONFLICT (bsky_uri) DO UPDATE SET checked_at = excluded.checked_at
                WHERE bsky_post_gone_checks.checked_at < excluded.checked_at",
                    &[&missing, &stamp, &found],
                )
                .await?;
                checked += chunk.len();
                removed += count;
            }
        }
    }
    Ok(json!({"checked":checked,"removed":removed,"failed":failed}))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn sweep_boundaries() {
        let t = 1_800_000_000;
        assert!(!due(t, None, t - 1));
        for point in POINTS {
            assert!(!due(t, Some(t + point - 1), t + point - 1));
            assert!(due(t, Some(t + point - 1), t + point));
            assert!(!due(t, Some(t + point), t + point));
        }
        assert!(due(t, None, t + WINDOW));
        assert!(!due(t, None, t + WINDOW + 1));
        assert_eq!(
            timestamp("2026-01-01T00:00:00.123Z"),
            timestamp("2026-01-01T01:00:00+01:00")
        );
        assert_eq!(timestamp("bad"), None);
    }
}
