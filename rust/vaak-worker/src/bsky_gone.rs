//! Bluesky posts that were deleted after a timeline envelope was cached.
//!
//! PHP `ap_bsky_tombstone_uri` removes the `bsky_posts` row when a Jetstream
//! delete (or the stranger delete sweep) arrives, but Home/Local/Federated
//! hydrate envelopes (`vaak:timeline:v1:*`) are served for up to five minutes.
//! Every Bluesky card in those envelopes was built from a `bsky_posts` row, so
//! a card whose row is gone is a deleted post and is dropped on read.
//! `bsky_post_gone` remembers Jetstream deletes so a racing AppView read
//! cannot write the post back.

use std::collections::HashSet;

use anyhow::{Context, Result};
use serde_json::Value;
use tokio_postgres::Client;

/// The at:// URI of a Bluesky post card, or None for any other status.
fn bsky_post_uri(status: &Value) -> Option<&str> {
    let uri = status.get("uri").and_then(Value::as_str)?;
    (uri.starts_with("at://") && uri.contains("/app.bsky.feed.post/")).then_some(uri)
}

/// Drop Bluesky post cards (top level or boosted) whose cached row is gone.
/// Quoted posts are left alone: an uncached quote target is normal.
/// Returns how many statuses were dropped.
pub async fn drop_deleted(db: &Client, statuses: &mut Vec<Value>) -> Result<usize> {
    let mut uris: Vec<String> = Vec::new();
    for status in statuses.iter() {
        for candidate in [Some(status), status.get("reblog").filter(|v| v.is_object())] {
            if let Some(uri) = candidate.and_then(bsky_post_uri) {
                uris.push(uri.to_string());
            }
        }
    }
    if uris.is_empty() {
        return Ok(0);
    }
    uris.sort();
    uris.dedup();
    let rows = db
        .query("SELECT bsky_uri FROM bsky_posts WHERE bsky_uri = ANY($1)", &[&uris])
        .await
        .context("select bsky_posts for deleted-post filter")?;
    let live: HashSet<String> = rows.iter().map(|row| row.get::<_, String>(0)).collect();
    if live.len() == uris.len() {
        return Ok(0);
    }
    let before = statuses.len();
    statuses.retain(|status| {
        [Some(status), status.get("reblog").filter(|v| v.is_object())]
            .into_iter()
            .flatten()
            .filter_map(bsky_post_uri)
            .all(|uri| live.contains(uri))
    });
    Ok(before - statuses.len())
}

/// True when a Jetstream delete already named this post. A missing table
/// (PHP has not migrated yet) counts as not deleted.
pub async fn is_gone(db: &Client, uri: &str) -> bool {
    if !uri.starts_with("at://") {
        return false;
    }
    db.query_opt("SELECT 1 FROM bsky_post_gone WHERE bsky_uri = $1", &[&uri])
        .await
        .map(|row| row.is_some())
        .unwrap_or(false)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn only_bluesky_posts_are_candidates() {
        assert_eq!(
            bsky_post_uri(&json!({"uri":"at://did:plc:a/app.bsky.feed.post/3k"})),
            Some("at://did:plc:a/app.bsky.feed.post/3k")
        );
        assert_eq!(bsky_post_uri(&json!({"uri":"https://mkultra.monster/users/a/notes/1"})), None);
        assert_eq!(bsky_post_uri(&json!({"uri":"at://did:plc:a/app.bsky.feed.repost/3k"})), None);
        assert_eq!(bsky_post_uri(&json!({})), None);
    }

    /// Needs a disposable Postgres: VAAK_BSKY_GONE_TEST_DATABASE_URL.
    #[tokio::test]
    async fn drops_cards_whose_row_is_gone() {
        let Ok(url) = std::env::var("VAAK_BSKY_GONE_TEST_DATABASE_URL") else {
            return;
        };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "DROP TABLE IF EXISTS bsky_posts, bsky_post_gone;
             CREATE TABLE bsky_posts (bsky_uri TEXT PRIMARY KEY);
             INSERT INTO bsky_posts VALUES ('at://did:plc:a/app.bsky.feed.post/live');",
        )
        .await
        .unwrap();
        let live = "at://did:plc:a/app.bsky.feed.post/live";
        let gone = "at://did:plc:a/app.bsky.feed.post/gone";
        let mut statuses = vec![
            json!({"uri": live}),
            json!({"uri": gone}),
            json!({"uri": "https://mkultra.monster/users/a/notes/1"}),
            json!({"uri": "https://mkultra.monster/users/a/notes/2", "reblog": {"uri": gone}}),
            json!({"uri": live, "quote": {"quoted_status": {"uri": gone}}}),
        ];
        assert_eq!(drop_deleted(&db, &mut statuses).await.unwrap(), 2);
        let left: Vec<&str> = statuses.iter().map(|s| s["uri"].as_str().unwrap()).collect();
        assert_eq!(left, vec![live, "https://mkultra.monster/users/a/notes/1", live]);
        // Missing table: not gone. Then a remembered delete is gone.
        assert!(!is_gone(&db, gone).await);
        db.batch_execute(&format!(
            "CREATE TABLE bsky_post_gone (bsky_uri TEXT PRIMARY KEY, deleted_at TEXT NOT NULL);
             INSERT INTO bsky_post_gone VALUES ('{gone}', '2026-12-21T00:00:00Z');"
        ))
        .await
        .unwrap();
        assert!(is_gone(&db, gone).await);
        assert!(!is_gone(&db, live).await);
        db.batch_execute("DROP TABLE bsky_posts, bsky_post_gone").await.unwrap();
    }
}
