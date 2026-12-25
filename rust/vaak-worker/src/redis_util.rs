//! Redis helpers (cache DB + queue DB).

use anyhow::{Context, Result};
use redis::AsyncCommands;
use sha2::{Digest, Sha256};

/// Server generation baked into `vaak:timeline:ranked:v2:{epoch}:{sha256}`.
pub const RANKED_EPOCH_KEY: &str = "vaak:timeline:ranked:epoch:v1";

pub fn fragment_tl_epoch_key(owner: i64) -> String {
    format!("vaak:fragment:tl:epoch:v1:{}", owner.max(0))
}

pub fn notification_list_index_key(owner: i64) -> String {
    format!("vaak:notifications:v4:index:{}", owner.max(0))
}

pub fn notification_unread_epoch_key(owner: i64) -> String {
    format!("vaak:notifications:unread-epoch:v1:{}", owner.max(0))
}

/// PHP `ap_redis_generation_token`: a non-decimal read is not generation 0.
pub fn generation_token(raw: &str) -> &str {
    if !raw.is_empty() && raw.bytes().all(|b| b.is_ascii_digit()) {
        raw
    } else {
        "x"
    }
}

/// PHP `ap_redis_ranked_key`. `epoch` is the decimal generation, or "" when the
/// read failed (token `x`, so a reconnect cannot alias generation 0).
pub fn ranked_redis_key(epoch: &str, logical: &str) -> String {
    format!(
        "vaak:timeline:ranked:v2:{}:{}",
        generation_token(epoch),
        ranked_digest(logical)
    )
}

/// Key written before the generation segment existed (`vaak:timeline:ranked:v2:{sha256}`).
pub fn ranked_legacy_key(logical: &str) -> String {
    format!("vaak:timeline:ranked:v2:{}", ranked_digest(logical))
}

fn ranked_digest(logical: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(logical.as_bytes());
    hex::encode(hasher.finalize())
}

/// Keys a reader may use, newest first.
///
/// Generation 0 means the counter has never been bumped. Lists written by
/// 0.85.0 still live at the legacy key, and treating that as a miss makes
/// ranked-warm rebuild every view on the deploy that introduced the segment.
/// A real INCR (generation 1+) must not fall back, or invalidation would
/// keep serving the list it just retired.
pub fn ranked_read_keys(epoch: &str, logical: &str) -> Vec<String> {
    let current = ranked_redis_key(epoch, logical);
    if generation_token(epoch) != "0" {
        return vec![current];
    }
    let legacy = ranked_legacy_key(logical);
    if legacy == current {
        vec![current]
    } else {
        vec![current, legacy]
    }
}

pub async fn ranked_json_get(
    conn: &mut redis::aio::MultiplexedConnection,
    epoch: &str,
    logical: &str,
) -> Result<Option<serde_json::Value>> {
    for key in ranked_read_keys(epoch, logical) {
        if let Some(value) = json_get(conn, &key).await? {
            return Ok(Some(value));
        }
    }
    Ok(None)
}

pub async fn ranked_touch(
    conn: &mut redis::aio::MultiplexedConnection,
    epoch: &str,
    logical: &str,
    ttl_secs: u64,
) -> Result<i64> {
    let mut lived = 0i64;
    for key in ranked_read_keys(epoch, logical) {
        let n: i64 = redis::cmd("EXPIRE")
            .arg(&key)
            .arg(ttl_secs.max(1))
            .query_async(conn)
            .await
            .with_context(|| format!("EXPIRE {key}"))?;
        if n > 0 {
            lived = n;
            break;
        }
    }
    Ok(lived)
}

/// Absent key is generation 0. A transport error is returned so the caller
/// does not read or write generation 0 by mistake.
pub async fn generation(conn: &mut redis::aio::MultiplexedConnection, key: &str) -> Result<String> {
    let raw: Option<String> = redis::cmd("GET")
        .arg(key)
        .query_async(conn)
        .await
        .with_context(|| format!("redis GET {key}"))?;
    match raw {
        Some(value) if !value.is_empty() && value.bytes().all(|b| b.is_ascii_digit()) => Ok(value),
        _ => Ok("0".into()),
    }
}

/// PHP `ap_redis_generation_bump`: INCR plus a 30-day expiry.
pub async fn bump_generation(conn: &mut redis::aio::MultiplexedConnection, key: &str) -> Result<()> {
    let _: i64 = redis::cmd("INCR")
        .arg(key)
        .query_async(conn)
        .await
        .with_context(|| format!("redis INCR {key}"))?;
    let _: i64 = redis::cmd("EXPIRE")
        .arg(key)
        .arg(86_400i64 * 30)
        .query_async(conn)
        .await
        .with_context(|| format!("redis EXPIRE {key}"))?;
    Ok(())
}

/// SADD a notification list key so embed lookup is O(pages for that owner).
pub async fn remember_notification_page(
    conn: &mut redis::aio::MultiplexedConnection,
    key: &str,
    ttl_secs: i64,
) -> Result<()> {
    let Some(rest) = key.strip_prefix("vaak:notifications:v4:") else {
        return Ok(());
    };
    let Some(owner) = rest.split(':').next() else {
        return Ok(());
    };
    if owner.is_empty() || !owner.bytes().all(|b| b.is_ascii_digit()) {
        return Ok(());
    }
    let index = format!("vaak:notifications:v4:index:{owner}");
    let _: i64 = redis::cmd("SADD")
        .arg(&index)
        .arg(key)
        .query_async(conn)
        .await
        .with_context(|| format!("redis SADD {index}"))?;
    let _: i64 = redis::cmd("EXPIRE")
        .arg(&index)
        .arg(ttl_secs.max(1))
        .query_async(conn)
        .await
        .unwrap_or(0);
    Ok(())
}

pub async fn connect(redis_url: &str) -> Result<redis::aio::MultiplexedConnection> {
    let client = redis::Client::open(redis_url).context("parse redis url")?;
    // redis 1.0 defaults these to 1s and 500ms. 0.27 left both unset, and
    // queue workers block in BRPOP for 5s. Restore the unlimited timeouts.
    let config = redis::AsyncConnectionConfig::new()
        .set_connection_timeout(None)
        .set_response_timeout(None);
    client
        .get_multiplexed_async_connection_with_config(&config)
        .await
        .context("connect redis")
}

/// Seconds a "last good" ranked list stays readable: PHP
/// `admin_tl_last_good_secs`, `VAAK_TL_LAST_GOOD_SECS` (default 7 days, the
/// window Mastodon keeps an idle account's Home). 0 turns the copy off.
pub fn last_good_ttl_secs() -> u64 {
    parse_last_good_secs(std::env::var("VAAK_TL_LAST_GOOD_SECS").ok().as_deref())
}

fn parse_last_good_secs(raw: Option<&str>) -> u64 {
    let raw = raw.map(str::trim).unwrap_or("");
    if raw.is_empty() || !raw.bytes().all(|b| b.is_ascii_digit()) {
        return 604_800;
    }
    raw.parse().unwrap_or(604_800)
}

/// PHP `admin_tl_last_good_key`: one slot per owner, view and Home algorithm
/// mode, outside the ranked generation, so a follow change or a server-wide
/// clear still finds the previous list. `None` for keys that are not
/// `v{N}_{home|local|feed}_u{owner}_a{mode}_...`.
pub fn last_good_key(logical: &str) -> Option<String> {
    let mut parts = logical.splitn(5, '_');
    let version = parts.next()?;
    let view = parts.next()?;
    let owner = parts.next()?;
    let mode = parts.next()?;
    parts.next()?;
    let version_ok = version.len() > 1
        && version.starts_with('v')
        && version[1..].bytes().all(|b| b.is_ascii_digit());
    if !version_ok || !matches!(view, "home" | "local" | "feed") {
        return None;
    }
    let owner: i64 = owner
        .strip_prefix('u')
        .filter(|d| !d.is_empty() && d.bytes().all(|b| b.is_ascii_digit()))?
        .parse()
        .ok()?;
    let mode = mode
        .strip_prefix('a')
        .filter(|m| !m.is_empty() && m.bytes().all(|b| b.is_ascii_lowercase()))?;
    if owner < 1 {
        return None;
    }
    Some(format!("vaak:timeline:last-good:v1:{owner}:{view}:a{mode}"))
}

/// Copy a ranked payload just written to its exact key into the owner's last
/// good slot (PHP `admin_tl_last_good_put`).
pub async fn last_good_set(
    conn: &mut redis::aio::MultiplexedConnection,
    logical: &str,
    payload: &serde_json::Value,
) -> Result<()> {
    let ttl = last_good_ttl_secs();
    let Some(key) = last_good_key(logical).filter(|_| ttl > 0) else {
        return Ok(());
    };
    let mut value = payload.clone();
    if let Some(obj) = value.as_object_mut() {
        obj.insert("logical".to_string(), serde_json::Value::String(logical.to_string()));
    }
    json_set(conn, &key, &value, ttl).await
}

pub async fn json_set(
    conn: &mut redis::aio::MultiplexedConnection,
    key: &str,
    value: &serde_json::Value,
    ttl_secs: u64,
) -> Result<()> {
    let payload = serde_json::to_string(value)?;
    let _: () = redis::cmd("SET")
        .arg(key)
        .arg(payload)
        .arg("EX")
        .arg(ttl_secs)
        .query_async(conn)
        .await
        .with_context(|| format!("redis SET {key}"))?;
    Ok(())
}

pub async fn get_string(
    conn: &mut redis::aio::MultiplexedConnection,
    key: &str,
) -> Result<Option<String>> {
    let raw: Option<String> = conn.get(key).await.with_context(|| format!("redis GET {key}"))?;
    Ok(raw)
}

pub async fn json_get(
    conn: &mut redis::aio::MultiplexedConnection,
    key: &str,
) -> Result<Option<serde_json::Value>> {
    let raw: Option<String> = conn.get(key).await.with_context(|| format!("redis GET {key}"))?;
    match raw {
        None => Ok(None),
        Some(s) => Ok(serde_json::from_str(&s).ok()),
    }
}

/// MGET with the same miss rule as `json_get`: a missing key and a value that
/// does not parse as JSON are both `None`.
pub async fn json_mget(
    conn: &mut redis::aio::MultiplexedConnection,
    keys: &[String],
) -> Result<Vec<Option<serde_json::Value>>> {
    if keys.is_empty() {
        return Ok(Vec::new());
    }
    let raws: Vec<Option<String>> = redis::cmd("MGET")
        .arg(keys)
        .query_async(conn)
        .await
        .context("redis MGET")?;
    Ok(raws.into_iter().map(|raw| raw.and_then(|s| serde_json::from_str(&s).ok())).collect())
}

/// SCAN in batches of 100 and DEL each batch.
///
/// Production invalidation does not call this. Notification pages, timeline
/// fragments, and ranked lists use a generation counter. This remains so a
/// test can delete the private prefix it created.
pub async fn delete_pattern(conn: &mut redis::aio::MultiplexedConnection, pattern: &str) -> Result<usize> {
    let mut cursor: u64 = 0;
    let mut deleted = 0usize;
    loop {
        let (next, keys): (u64, Vec<String>) = redis::cmd("SCAN")
            .arg(cursor)
            .arg("MATCH")
            .arg(pattern)
            .arg("COUNT")
            .arg(100)
            .query_async(conn)
            .await
            .with_context(|| format!("redis SCAN {pattern}"))?;
        if !keys.is_empty() {
            let n: usize = redis::cmd("DEL").arg(&keys).query_async(conn).await.unwrap_or(0);
            deleted += n;
        }
        if next == 0 {
            return Ok(deleted);
        }
        cursor = next;
    }
}

/// PHP `ap_redis_lock` shape: key `vaak:lock:{name}` SET NX EX.
pub async fn lock(
    conn: &mut redis::aio::MultiplexedConnection,
    name: &str,
    ttl_secs: u64,
    holder: &str,
) -> Result<bool> {
    let key = format!("vaak:lock:{name}");
    let ok: Option<String> = redis::cmd("SET")
        .arg(&key)
        .arg(holder)
        .arg("NX")
        .arg("EX")
        .arg(ttl_secs.max(1))
        .query_async(conn)
        .await
        .with_context(|| format!("redis LOCK {key}"))?;
    Ok(ok.as_deref() == Some("OK"))
}

pub async fn unlock(conn: &mut redis::aio::MultiplexedConnection, name: &str, holder: &str) -> Result<()> {
    let key = format!("vaak:lock:{name}");
    let cur: Option<String> = conn.get(&key).await.ok().flatten();
    if cur.as_deref() == Some(holder) {
        let _: () = conn.del(&key).await.unwrap_or(());
    }
    Ok(())
}

/// PHP `ap_redis_queue_push` → `vaak:queue:{name}` LPUSH + EXPIRE 86400.
pub async fn queue_push(
    conn: &mut redis::aio::MultiplexedConnection,
    queue: &str,
    item: &str,
) -> Result<()> {
    let key = format!("vaak:queue:{queue}");
    let _: () = conn.lpush(&key, item).await.with_context(|| format!("LPUSH {key}"))?;
    let _: () = conn.expire(&key, 86400).await.unwrap_or(());
    Ok(())
}

/// BRPOP one item from `vaak:queue:{queue}`. Returns None on timeout.
pub async fn queue_brpop(
    conn: &mut redis::aio::MultiplexedConnection,
    queue: &str,
    timeout_secs: f64,
) -> Result<Option<String>> {
    let key = format!("vaak:queue:{queue}");
    let row: Option<(String, String)> = redis::cmd("BRPOP")
        .arg(&key)
        .arg(timeout_secs)
        .query_async(conn)
        .await
        .with_context(|| format!("BRPOP {key}"))?;
    Ok(row.map(|(_, item)| item))
}

/// Non-blocking RPOP from `vaak:queue:{queue}`.
pub async fn queue_rpop(
    conn: &mut redis::aio::MultiplexedConnection,
    queue: &str,
) -> Result<Option<String>> {
    let key = format!("vaak:queue:{queue}");
    let item: Option<String> = conn.rpop(&key, None).await.with_context(|| format!("RPOP {key}"))?;
    Ok(item)
}

pub async fn queue_llen(conn: &mut redis::aio::MultiplexedConnection, queue: &str) -> Result<i64> {
    let key = format!("vaak:queue:{queue}");
    let n: i64 = conn.llen(&key).await.unwrap_or(0);
    Ok(n)
}

#[cfg(test)]
mod tests {
    use super::*;
    use redis::AsyncCommands;
    use std::time::{Duration, Instant};

    #[test]
    fn last_good_window_defaults_to_a_week() {
        assert_eq!(parse_last_good_secs(None), 604_800);
        assert_eq!(parse_last_good_secs(Some("")), 604_800);
        assert_eq!(parse_last_good_secs(Some("-5")), 604_800);
        assert_eq!(parse_last_good_secs(Some(" 3600 ")), 3600);
        assert_eq!(parse_last_good_secs(Some("0")), 0);
    }

    #[test]
    fn last_good_key_matches_php() {
        assert_eq!(
            last_good_key("v13_home_u1_aon_73c8dea2").as_deref(),
            Some("vaak:timeline:last-good:v1:1:home:aon")
        );
        assert_eq!(
            last_good_key("v13_local_u12_ana_e3b0c442").as_deref(),
            Some("vaak:timeline:last-good:v1:12:local:ana")
        );
        assert_eq!(
            last_good_key("v13_feed_u3_aoff_x").as_deref(),
            Some("vaak:timeline:last-good:v1:3:feed:aoff")
        );
        for bad in [
            "",
            "v13_home_u0_aon_x",
            "v13_home_u1_aon",
            "v13_bsky_u1_aon_x",
            "x13_home_u1_aon_x",
            "v13_home_uX_aon_x",
            "v13_home_u1_on_x",
            "v13_home_u1_a1_x",
            "v13_home_u1_fixture_1_2",
        ] {
            assert_eq!(last_good_key(bad), None, "{bad}");
        }
    }

    #[test]
    fn ranked_key_includes_generation() {
        let absent = ranked_redis_key("0", "v13_home_u1_a");
        let next = ranked_redis_key("4", "v13_home_u1_a");
        let unreadable = ranked_redis_key("", "v13_home_u1_a");
        assert!(absent.starts_with("vaak:timeline:ranked:v2:0:"));
        assert!(next.starts_with("vaak:timeline:ranked:v2:4:"));
        assert!(unreadable.starts_with("vaak:timeline:ranked:v2:x:"));
        assert_ne!(absent, next);
        assert_eq!(generation_token("12"), "12");
        assert_eq!(generation_token(""), "x");
        assert_eq!(generation_token("nope"), "x");
    }

    /// 0.86.0 looked only at `v2:{epoch}:{hash}`. Production lists were still
    /// at `v2:{hash}`, so every view looked empty the moment the new worker
    /// started and Local HTML had nothing to paint.
    #[test]
    fn generation_zero_still_reads_the_pre_epoch_ranked_key() {
        let logical = "v13_local_u1_follows";
        let keys = ranked_read_keys("0", logical);
        assert_eq!(keys.len(), 2, "{keys:?}");
        assert!(keys[0].starts_with("vaak:timeline:ranked:v2:0:"));
        assert_eq!(keys[1], ranked_legacy_key(logical));
        assert!(!keys[1].contains(":0:"));
        let bumped = ranked_read_keys("1", logical);
        assert_eq!(bumped, vec![ranked_redis_key("1", logical)]);
        assert!(!bumped.iter().any(|key| key == &ranked_legacy_key(logical)));
        let unreadable = ranked_read_keys("", logical);
        assert_eq!(unreadable, vec![ranked_redis_key("", logical)]);
    }

    fn redis_test_url() -> Option<String> {
        match std::env::var("VAAK_TEST_REDIS_URL") {
            Ok(url) if !url.trim().is_empty() => Some(url),
            _ if std::env::var_os("CI").is_some() => {
                panic!("VAAK_TEST_REDIS_URL is required when CI is set");
            }
            _ => None,
        }
    }

    /// Commands the worker actually sends, against a real Redis.
    /// `VAAK_TEST_REDIS_URL` points at a disposable database (CI uses DB 15).
    #[tokio::test]
    async fn production_commands_round_trip_on_redis() {
        let Some(url) = redis_test_url() else {
            return;
        };
        let mut conn = connect(&url).await.expect("connect");
        let prefix = format!(
            "vaak:redis17:{}:{}",
            std::process::id(),
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        );
        let outcome = exercise(&mut conn, &prefix).await;
        let _ = delete_pattern(&mut conn, &format!("{prefix}*")).await;
        // Lock and queue helpers store keys outside the test prefix.
        let _: Result<i64, _> = redis::cmd("DEL")
            .arg(format!("vaak:lock:{prefix}:lock"))
            .arg(format!("vaak:queue:{prefix}-q"))
            .query_async(&mut conn)
            .await;
        outcome.expect("redis command exercise");
    }

    async fn exercise(conn: &mut redis::aio::MultiplexedConnection, prefix: &str) -> Result<()> {
        let key = format!("{prefix}:json");
        let value = serde_json::json!({"n": 1, "s": "ok"});
        json_set(conn, &key, &value, 60).await?;
        assert_eq!(json_get(conn, &key).await?, Some(value));
        assert_eq!(json_get(conn, &format!("{prefix}:missing")).await?, None);
        let ttl: i64 = redis::cmd("TTL").arg(&key).query_async(conn).await?;
        assert!(ttl > 0 && ttl <= 60, "ttl {ttl}");

        let lock_name = format!("{prefix}:lock");
        assert!(lock(conn, &lock_name, 30, "holder-a").await?);
        assert!(!lock(conn, &lock_name, 30, "holder-b").await?);
        unlock(conn, &lock_name, "holder-b").await?;
        assert!(!lock(conn, &lock_name, 30, "holder-b").await?);
        unlock(conn, &lock_name, "holder-a").await?;
        assert!(lock(conn, &lock_name, 30, "holder-a").await?);

        let nx = format!("{prefix}:nx");
        let first: Option<String> = redis::cmd("SET")
            .arg(&nx)
            .arg("holder-a")
            .arg("NX")
            .arg("EX")
            .arg(30u64)
            .query_async(conn)
            .await?;
        assert_eq!(first.as_deref(), Some("OK"));
        let second: Option<String> = redis::cmd("SET")
            .arg(&nx)
            .arg("holder-b")
            .arg("NX")
            .arg("EX")
            .arg(30u64)
            .query_async(conn)
            .await?;
        assert_eq!(second, None);

        let exists_key = format!("{prefix}:exists");
        let _: () = redis::cmd("SET")
            .arg(&exists_key)
            .arg("1")
            .arg("EX")
            .arg(30u64)
            .query_async(conn)
            .await?;
        let present: i64 = redis::cmd("EXISTS").arg(&exists_key).query_async(conn).await?;
        let absent: i64 = redis::cmd("EXISTS")
            .arg(format!("{prefix}:nope"))
            .query_async(conn)
            .await?;
        assert!(present > 0 && absent == 0);

        let scan_a = format!("{prefix}:scan:a");
        let scan_b = format!("{prefix}:scan:b");
        let keep = format!("{prefix}:keep");
        for k in [&scan_a, &scan_b, &keep] {
            json_set(conn, k, &serde_json::json!("x"), 60).await?;
        }
        let removed = delete_pattern(conn, &format!("{prefix}:scan:*")).await?;
        assert!(removed >= 2, "deleted {removed}");
        assert!(json_get(conn, &scan_a).await?.is_none());
        assert!(json_get(conn, &keep).await?.is_some());

        let matched: Vec<String> = redis::cmd("KEYS")
            .arg(format!("{prefix}:keep"))
            .query_async(conn)
            .await?;
        assert_eq!(matched, vec![keep]);

        let counter = format!("{prefix}:counter");
        let n: i64 = redis::cmd("INCR").arg(&counter).query_async(conn).await?;
        let _: i64 = redis::cmd("EXPIRE").arg(&counter).arg(30i64).query_async(conn).await?;
        assert_eq!(n, 1);
        let by: i64 = redis::cmd("INCRBY")
            .arg(format!("{prefix}:by"))
            .arg(1i64)
            .query_async(conn)
            .await?;
        let _: i64 = redis::cmd("EXPIRE")
            .arg(format!("{prefix}:by"))
            .arg(30i64)
            .query_async(conn)
            .await?;
        assert_eq!(by, 1);

        let hash = format!("{prefix}:hash");
        let _: redis::Value = redis::cmd("HINCRBY")
            .arg(&hash)
            .arg("count")
            .arg(1i64)
            .query_async(conn)
            .await?;
        let _: redis::Value = redis::cmd("HINCRBYFLOAT")
            .arg(&hash)
            .arg("total_ms")
            .arg("1.500")
            .query_async(conn)
            .await?;
        let max: Option<String> = redis::cmd("HGET")
            .arg(&hash)
            .arg("max_ms")
            .query_async(conn)
            .await?;
        assert_eq!(max, None);
        let _: redis::Value = redis::cmd("HSET")
            .arg(&hash)
            .arg("max_ms")
            .arg("1.500")
            .query_async(conn)
            .await?;
        let _: i64 = redis::cmd("EXPIRE").arg(&hash).arg(30i64).query_async(conn).await?;

        let queue = format!("{prefix}-q");
        queue_push(conn, &queue, "first").await?;
        queue_push(conn, &queue, "second").await?;
        assert_eq!(queue_llen(conn, &queue).await?, 2);
        assert_eq!(queue_rpop(conn, &queue).await?, Some("first".to_string()));
        let popped = queue_brpop(conn, &queue, 1.0).await?;
        assert_eq!(popped.as_deref(), Some("second"));
        let started = Instant::now();
        assert_eq!(queue_brpop(conn, &queue, 0.8).await?, None);
        let waited = started.elapsed();
        assert!(
            waited >= Duration::from_millis(700),
            "BRPOP returned in {waited:?}; a 500ms client timeout would have failed it"
        );

        let sample = format!("{prefix}:samples");
        let _: i64 = redis::cmd("LPUSH")
            .arg(&sample)
            .arg("1.500")
            .query_async(conn)
            .await?;
        let _: redis::Value = redis::cmd("LTRIM")
            .arg(&sample)
            .arg(0i64)
            .arg(255i64)
            .query_async(conn)
            .await?;
        let _: i64 = redis::cmd("EXPIRE").arg(&sample).arg(30i64).query_async(conn).await?;

        // Shared HTML writes are retired. Exercise the indexed JSON lookup
        // that PHP and Rust notification pages still supply to the renderer.
        let owner = chrono::Utc::now().timestamp_micros();
        let epoch = crate::notif_list::list_epoch(conn, owner).await.expect("list epoch");
        let page = crate::notif_list::notifications_list_redis_key(owner, 20, None, None, &[], &[], &epoch);
        let uri = "https://remote.test/posts/42";
        let envelope = serde_json::json!({"items": [
            {"status": null},
            {"status": {"uri": "https://remote.test/boost", "reblog": {"uri": uri, "id": "42"}}}
        ]});
        json_set(conn, &page, &envelope, 60).await?;
        remember_notification_page(conn, &page, 60).await?;
        let lookup = crate::notif_embed::find_status_in_notif_envelopes;
        assert_eq!(lookup(conn, owner, uri).await?.unwrap()["id"], "42");
        assert_eq!(lookup(conn, owner, "https://remote.test/boost/").await?.unwrap(), envelope["items"][1]["status"]);
        assert!(lookup(conn, owner + 1, uri).await?.is_none());
        let epoch_key = format!("vaak:notifications:epoch:v1:{owner}");
        let _: () = conn.set_ex(&epoch_key, "1", 60).await?;
        assert!(lookup(conn, owner, uri).await?.is_none());
        let _: i64 = redis::cmd("DEL")
            .arg(&page)
            .arg(notification_list_index_key(owner))
            .arg(&epoch_key)
            .query_async(conn)
            .await?;

        let del_a = format!("{prefix}:del:a");
        let del_b = format!("{prefix}:del:b");
        json_set(conn, &del_a, &serde_json::json!(1), 60).await?;
        json_set(conn, &del_b, &serde_json::json!(1), 60).await?;
        let deleted: i64 = redis::cmd("DEL")
            .arg(&del_a)
            .arg(&del_b)
            .query_async(conn)
            .await?;
        assert_eq!(deleted, 2);

        // MultiplexedConnection does not reconnect. A killed socket must
        // surface an error so the fan-out and thin-media loops can dial again.
        let mut other = connect(&std::env::var("VAAK_TEST_REDIS_URL").expect("url")).await?;
        let id: i64 = redis::cmd("CLIENT").arg("ID").query_async(&mut other).await?;
        let killed: i64 = redis::cmd("CLIENT")
            .arg("KILL")
            .arg("ID")
            .arg(id)
            .query_async(conn)
            .await?;
        assert_eq!(killed, 1);
        let after: Result<Option<String>, _> = other.get(format!("{prefix}:missing")).await;
        assert!(after.is_err(), "killed connection returned {after:?}");
        Ok(())
    }
}
