//! Select only posts outside Jetstream coverage. No cache writes here.
//! PHP retains the guarded AppView call and validates the whole response.
use anyhow::{Context, Result};
use chrono::{DateTime, SecondsFormat, Utc};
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
        if !did.starts_with("did:") || !uri.starts_with(&format!("at://{did}/app.bsky.feed.post/"))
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
