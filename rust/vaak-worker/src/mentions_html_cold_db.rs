//! Cold warm-list Mentions fill read from the database (no PHP hand-off).
//!
//! Ignored in CI. Needs local Postgres and Redis:
//! `MENTIONS_COLD_DATABASE='host=/var/run/postgresql dbname=notifcold' MENTIONS_COLD_REDIS=redis://127.0.0.1:6399/14 \
//!  cargo test --bin vaak-worker mentions_html_cold_db -- --ignored --nocapture --test-threads=1`

use super::mentions_html_fill;
use crate::config::Config;

const OWNER: i64 = 7;

fn cfg(database_url: &str, redis_url: &str) -> Config {
    Config {
        database_url: database_url.to_string(),
        redis_url: redis_url.to_string(),
        redis_queue_url: redis_url.to_string(),
        jetstream_state: std::path::PathBuf::from("/tmp"),
        default_owner_id: OWNER,
        bsky_public_api: "https://public.api.bsky.app".to_string(),
        notif_cache_dir: std::path::PathBuf::from("/tmp"),
        phyrian_mutation_token: None,
        phyrian_bridge_url: "https://strains.example.invalid".to_string(),
        phyrian_bridge_secret: None,
    }
}

#[tokio::test]
#[ignore = "local Postgres and Redis cold Mentions fill"]
async fn mentions_html_cold_db() {
    let database_url = std::env::var("MENTIONS_COLD_DATABASE")
        .unwrap_or_else(|_| "host=/var/run/postgresql dbname=notifcold".into());
    let redis_url = std::env::var("MENTIONS_COLD_REDIS").unwrap_or_else(|_| "redis://127.0.0.1:6399/14".into());
    let db = crate::db::connect(&database_url).await.expect("postgres");
    db.batch_execute(super::notif_page_bench::SCHEMA).await.expect("schema");
    db.batch_execute(EXTRA_SCHEMA).await.expect("extra schema");
    db.batch_execute(SEED).await.expect("seed");
    let mut redis = crate::redis_util::connect(&redis_url).await.expect("redis");
    let _: () = redis::cmd("FLUSHDB").query_async(&mut redis).await.expect("flush");
    let cfg = cfg(&database_url, &redis_url);

    // No warm envelope at all: the old code answered None (PHP repaint).
    let t = std::time::Instant::now();
    let first = mentions_html_fill(&cfg, OWNER, 12, &[], None).await.expect("cold fill").expect("cold miss");
    eprintln!("cold fill {} ms source={} count={} has_more={} next={}", t.elapsed().as_millis(), first.source, first.count, first.has_more, first.next_max_id);
    if std::env::var("MENTIONS_COLD_SHOW").is_ok() { eprintln!("{}", first.html); }
    assert_eq!(first.source, "axum-mentions-html:vaak-worker-db:cold");
    assert!(first.count >= 3, "three seeded mentions, got {}", first.count);
    for marker in ["COLD-MENTION-ONE", "COLD-MENTION-TWO", "COLD-MENTION-THREE"] {
        assert!(first.html.contains(marker), "missing {marker}\n{}", first.html);
    }
    assert!(!first.tip_id.is_empty(), "tip id for mark-read");
    assert!(first.html.contains(&format!("data-notif-id=\"{}\"", first.tip_id)), "newest card carries its id");

    // The page was cached under the current epoch: the next open is a Redis hit.
    let again = mentions_html_fill(&cfg, OWNER, 12, &[], None).await.expect("warm fill").expect("warm miss");
    assert_eq!(again.source, "axum-mentions-html:vaak-worker-db:exact-raw");
    assert_eq!(again.html, first.html);

    // A new notification bumps the epoch: cold again, and it shows up.
    db.batch_execute(NEW_MENTION).await.expect("new mention");
    let _: () = redis::cmd("INCR").arg(format!("vaak:notifications:epoch:v1:{OWNER}")).query_async(&mut redis).await.expect("bump");
    let fresh = mentions_html_fill(&cfg, OWNER, 12, &[], None).await.expect("fresh fill").expect("fresh miss");
    assert_eq!(fresh.source, "axum-mentions-html:vaak-worker-db:cold");
    assert!(fresh.html.contains("COLD-MENTION-FOUR"), "new mention painted");

    // Scroll past a small page reads older rows from the database too.
    let small = mentions_html_fill(&cfg, OWNER, 2, &[], None).await.expect("small").expect("small miss");
    assert!(small.has_more, "older rows remain");
    let older = mentions_html_fill(&cfg, OWNER, 2, &[], Some(&small.next_max_id)).await.expect("older").expect("older miss");
    assert!(older.count >= 1);
    assert!(!older.html.contains("COLD-MENTION-FOUR"), "scroll repeated the head");

    // Rollback switch: a cold list goes back to PHP.
    let _: () = redis::cmd("INCR").arg(format!("vaak:notifications:epoch:v1:{OWNER}")).query_async(&mut redis).await.expect("bump");
    std::env::set_var("VAAK_MENTIONS_HTML_DB", "0");
    let off = mentions_html_fill(&cfg, OWNER, 12, &[], None).await.expect("off");
    std::env::remove_var("VAAK_MENTIONS_HTML_DB");
    assert!(off.is_none(), "rollback switch hands the miss to PHP");
}

const EXTRA_SCHEMA: &str = r#"
ALTER TABLE ap_users ADD COLUMN username TEXT;
ALTER TABLE mentions ADD COLUMN created_at TEXT, ADD COLUMN activity_id TEXT, ADD COLUMN type TEXT,
  ADD COLUMN owner_actor_id TEXT, ADD COLUMN actor_id TEXT, ADD COLUMN content TEXT, ADD COLUMN in_reply_to TEXT,
  ADD COLUMN media_urls TEXT, ADD COLUMN spoiler_text TEXT, ADD COLUMN sensitive BOOLEAN;
ALTER TABLE events ADD COLUMN created_at TEXT, ADD COLUMN target_actor TEXT;
CREATE TABLE IF NOT EXISTS masto_polls (local_id BIGINT, expires_at TEXT, note_id TEXT, voters_json TEXT, status_local_id BIGINT);
"#;

const SEED: &str = r#"
INSERT INTO ap_users (id, actor_id, actor_key, disabled_at, username) VALUES
  (7, 'https://mkultra.monster/users/viewer', 'viewer', NULL, 'viewer');
INSERT INTO actor_profile (actor_key, name, icon_url, automated, discoverable, indexable, vanity_verified, auto_unblur_sensitive) VALUES
  ('viewer', 'Viewer', 'https://cdn.example/avatars/viewer.webp', 0, 1, 1, 0, 0);
INSERT INTO mentions (id, owner_user_id, object_id, deleted_at, activity_type, created_at, activity_id, type, owner_actor_id, actor_id, content) VALUES
  (101, 7, 'https://remote.test/notes/one', NULL, 'Create', '2026-12-08T10:01:00+00:00', 'https://remote.test/act/1', 'Note', 'https://mkultra.monster/users/viewer', 'https://remote.test/users/amy', '<p>@viewer COLD-MENTION-ONE</p>'),
  (102, 7, 'https://remote.test/notes/two', NULL, 'Create', '2026-12-08T10:02:00+00:00', 'https://remote.test/act/2', 'Note', 'https://mkultra.monster/users/viewer', 'https://remote.test/users/amy', '<p>@viewer COLD-MENTION-TWO</p>'),
  (103, 7, 'https://remote.test/notes/three', NULL, 'Create', '2026-12-08T10:03:00+00:00', 'https://remote.test/act/3', 'Note', 'https://mkultra.monster/users/viewer', 'https://remote.test/users/bo', '<p>@viewer COLD-MENTION-THREE</p>');
"#;

const NEW_MENTION: &str = r#"
INSERT INTO mentions (id, owner_user_id, object_id, deleted_at, activity_type, created_at, activity_id, type, owner_actor_id, actor_id, content) VALUES
  (104, 7, 'https://remote.test/notes/four', NULL, 'Create', '2026-12-08T10:04:00+00:00', 'https://remote.test/act/4', 'Note', 'https://mkultra.monster/users/viewer', 'https://remote.test/users/bo', '<p>@viewer COLD-MENTION-FOUR</p>');
"#;
