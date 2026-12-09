//! Timeline ranked fan-out (0.6.73) — Rust primary via Redis queue.
//!
//! Queue: `vaak:queue:timeline_fanout` (Redis DB1). PHP enqueues; this worker
//! prepends into `vaak:timeline:ranked:v2:{epoch}:{sha256}`, invalidates Home hydrate, and
//! optionally warms ranked→hydrate envelopes for small Home fan-outs.
//!
//! Job `op` values:
//! - `home_followers` — AP Create/Announce/Quote* → local followers' Home
//! - `home_bsky` — new Bluesky post → observers' Home
//! - `public_feed` — public firehose → active owners' Federated (+ Local)
//! - `owner_status` — local compose/boost → one owner's views
//! - `owner_rewarm` — a Home ranking preference changed (Deprioritize):
//!   rebuild that owner's Home ranked list, then drop its hydrate and HTML
//!   fragments so the next paint uses it

use std::collections::{HashMap, HashSet};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use anyhow::{Context, Result};
use serde::{Deserialize, Serialize};
use serde_json::{json, Map, Value};
use tokio_postgres::Client;

use crate::config::Config;
use crate::hidden;
use crate::home_hydrate_ranked;
use crate::redis_util;
use crate::timeline;

pub const QUEUE_NAME: &str = "timeline_fanout";
const RANKED_TTL_SECS: u64 = 600;
/// Match ranked-warm MAX_TIMELINE (0.7.25 deep Home scroll).
const MAX_RANKED: usize = 400;
const ACTIVE_OWNERS_CACHE_KEY: &str = "vaak:timeline:active-owners:v1";
const ACTIVE_OWNERS_TTL_SECS: u64 = 60;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct FanoutJob {
    pub op: String,
    #[serde(default)]
    pub k: String,
    #[serde(default)]
    pub id: String,
    #[serde(default)]
    pub s: String,
    #[serde(default)]
    pub actor: String,
    #[serde(default)]
    pub type_name: String,
    #[serde(default, rename = "type")]
    pub type_alt: String,
    #[serde(default)]
    pub visibility: String,
    #[serde(default)]
    pub owner: i64,
    #[serde(default)]
    pub views: Vec<String>,
    #[serde(default)]
    pub hydrate: bool,
    #[serde(default)]
    pub ts: i64,
}

#[derive(Debug, Default)]
pub struct FanoutStats {
    pub touched_owners: usize,
    pub prepended_keys: usize,
    pub skipped: usize,
}

fn env_flag_default_true(name: &str) -> bool {
    match std::env::var(name) {
        Ok(v) if !v.trim().is_empty() => {
            !matches!(v.trim().to_ascii_lowercase().as_str(), "0" | "false" | "off" | "no")
        }
        _ => true,
    }
}

fn ingest_enabled() -> bool {
    env_flag_default_true("VAAK_HOME_FANOUT_INGEST")
}

fn max_recipients() -> usize {
    std::env::var("VAAK_HOME_FANOUT_INGEST_MAX")
        .ok()
        .and_then(|s| s.parse().ok())
        .unwrap_or(64)
        .clamp(1, 128)
}

fn rewarm_max() -> usize {
    std::env::var("VAAK_HOME_FANOUT_INGEST_REWARM_MAX")
        .ok()
        .and_then(|s| s.parse().ok())
        .unwrap_or(4)
        .clamp(0, 32)
}

fn ranked_redis_key(epoch: &str, logical: &str) -> String {
    crate::redis_util::ranked_redis_key(epoch, logical)
}

fn owner_index_key(owner: i64) -> String {
    format!("vaak:timeline:owner-index:v1:{}", owner.max(0))
}

/// Parity with PHP `ap_timeline_home_hydrate_redis_key` (null since, empty x).
fn home_hydrate_redis_key(owner: i64, limit: i64) -> String {
    timeline::home_timeline_redis_key(owner.max(0), limit, None)
}

fn norm_actor(s: &str) -> String {
    s.trim().trim_end_matches('/').to_string()
}

fn actor_is_local(actor: &str) -> bool {
    norm_actor(actor).starts_with("https://mkultra.monster/users/")
}

fn job_type(job: &FanoutJob) -> &str {
    if !job.type_name.is_empty() {
        &job.type_name
    } else {
        &job.type_alt
    }
}

fn now_unix() -> i64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs() as i64)
        .unwrap_or(0)
}

/// Drop only the first-page hydrate windows. Deeper scroll envelopes stay
/// until the next full rebuild, so one new post does not rebuild six heads.
async fn invalidate_home_hydrate_head(
    cache: &mut redis::aio::MultiplexedConnection,
    owner: i64,
) -> Result<bool> {
    let key40 = home_hydrate_redis_key(owner, 40);
    let warm40: bool = redis::cmd("EXISTS")
        .arg(&key40)
        .query_async(cache)
        .await
        .unwrap_or(0i64)
        > 0;
    let mut keys = vec![home_hydrate_redis_key(owner, 15)];
    if warm40 {
        keys.push(key40);
    }
    let mut cmd = redis::cmd("DEL");
    for k in &keys {
        cmd.arg(k);
    }
    let _: Result<i64, _> = cmd.query_async(cache).await;
    Ok(warm40)
}

async fn maybe_spawn_home_hydrate_warm(cfg: &Config, owner: i64, warm40: bool) {
    if !env_flag_default_true("VAAK_HOME_HYDRATE_WARM") {
        return;
    }
    let cfg = cfg.clone();
    tokio::spawn(async move {
        let limits: &[i64] = if warm40 { &[15, 40] } else { &[15] };
        match home_hydrate_ranked::warm_owner(&cfg, owner, limits).await {
            Ok(report) => tracing::debug!(
                owner,
                n = report.materialised_n,
                ms = report.ms,
                "fanout hydrate ranked warm ok"
            ),
            Err(e) => tracing::warn!(
                owner,
                error = %format!("{e:#}"),
                "fanout hydrate ranked warm failed"
            ),
        }
    });
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum PlaceMode {
    /// Local and Federated stay chronological. Home uses this until every
    /// existing row carries the ranker's sort.
    Front,
    /// Insert by the same descending sort the Home rebuild stored.
    BySort,
}

fn row_sort(row: &Value) -> Option<i64> {
    row.get("sort").and_then(|v| v.as_i64())
}

fn row_object(row: &Value) -> String {
    row.get("o")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .trim_end_matches('/')
        .to_string()
}

fn copy_ranked_row(row: &Value) -> Option<Value> {
    let rk = row.get("k").and_then(|v| v.as_str()).unwrap_or("").trim();
    let rid = row
        .get("id")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .trim_end_matches('/');
    if rk.is_empty() || rid.is_empty() {
        return None;
    }
    let mut item = json!({"k": rk, "id": rid});
    if let Some(s) = row.get("s").and_then(|v| v.as_str()).map(str::trim) {
        if !s.is_empty() {
            item["s"] = json!(s);
        }
    }
    if row.get("t").and_then(|v| v.as_i64()).unwrap_or(0) != 0 {
        item["t"] = json!(1);
    }
    if let Some(sort) = row_sort(row) {
        item["sort"] = json!(sort);
    }
    let object = row_object(row);
    if !object.is_empty() {
        item["o"] = json!(object);
    }
    Some(item)
}

/// Place one ranked row. Returns the rewritten list. A k:id or object twin
/// that is already present is left where the ranker put it.
fn place_ranked_rows(
    old: &[Value],
    new_entry: Value,
    mode: PlaceMode,
    max_ranked: usize,
) -> Vec<Value> {
    let new_k = new_entry.get("k").and_then(|v| v.as_str()).unwrap_or("");
    let new_id = new_entry.get("id").and_then(|v| v.as_str()).unwrap_or("");
    let new_key = format!("{new_k}:{new_id}");
    let new_object = row_object(&new_entry);
    let mut copied = Vec::with_capacity(old.len());
    let mut seen = HashSet::new();
    let mut already = false;
    for row in old {
        let Some(item) = copy_ranked_row(row) else {
            continue;
        };
        let rk = item.get("k").and_then(|v| v.as_str()).unwrap_or("");
        let rid = item.get("id").and_then(|v| v.as_str()).unwrap_or("");
        if !seen.insert(format!("{rk}:{rid}")) {
            continue;
        }
        let object = row_object(&item);
        if format!("{rk}:{rid}") == new_key || (!new_object.is_empty() && object == new_object) {
            already = true;
        }
        copied.push(item);
    }
    if already {
        copied.truncate(max_ranked);
        return copied;
    }
    // Pre-deploy lists have no sort at all, so keep the old front insert.
    // A mixed list (RSS rows have no sort) still places by the rows that do.
    let mode = if mode == PlaceMode::BySort
        && (copied.is_empty() || copied.iter().any(|row| row_sort(row).is_some()))
    {
        PlaceMode::BySort
    } else {
        PlaceMode::Front
    };
    let mut ranked = Vec::with_capacity(copied.len().saturating_add(1).min(max_ranked));
    if mode == PlaceMode::BySort {
        let new_sort = row_sort(&new_entry).unwrap_or(0);
        let mut inserted = false;
        for row in copied {
            if !inserted && row_sort(&row).unwrap_or(0) < new_sort {
                ranked.push(new_entry.clone());
                inserted = true;
            }
            ranked.push(row);
            if ranked.len() >= max_ranked {
                break;
            }
        }
        if !inserted && ranked.len() < max_ranked {
            ranked.push(new_entry);
        }
    } else {
        ranked.push(new_entry);
        for row in copied {
            ranked.push(row);
            if ranked.len() >= max_ranked {
                break;
            }
        }
    }
    ranked.truncate(max_ranked);
    ranked
}

#[derive(Debug, Default)]
struct HomeRankWeights {
    algorithm: bool,
    /// Algorithm and downranking both on (written by the Home rebuild).
    downranking: bool,
    actors: HashMap<String, f64>,
    deprioritized: HashSet<String>,
}

async fn load_home_rank_weights(
    cache: &mut redis::aio::MultiplexedConnection,
    owner: i64,
) -> HomeRankWeights {
    let key = crate::ranked_warm::home_rank_weights_key(owner);
    let Ok(Some(value)) = redis_util::json_get(cache, &key).await else {
        return HomeRankWeights::default();
    };
    let mut weights = HomeRankWeights {
        algorithm: value.get("algorithm").and_then(|v| v.as_bool()).unwrap_or(false),
        downranking: value.get("downranking").and_then(|v| v.as_bool()).unwrap_or(false),
        ..HomeRankWeights::default()
    };
    if let Some(map) = value.get("actors").and_then(|v| v.as_object()) {
        for (actor, weight) in map {
            if let Some(n) = weight.as_f64().or_else(|| weight.as_i64().map(|i| i as f64)) {
                weights.actors.insert(actor.clone(), n);
            }
        }
    }
    if let Some(list) = value.get("deprioritized").and_then(|v| v.as_array()) {
        for actor in list {
            if let Some(actor) = actor.as_str() {
                let actor = actor.trim().trim_end_matches('/').to_ascii_lowercase();
                if !actor.is_empty() {
                    weights.deprioritized.insert(actor);
                }
            }
        }
    }
    weights
}

fn lookup_actor_weight(actors: &HashMap<String, f64>, actor: &str) -> f64 {
    let actor = actor.trim().trim_end_matches('/');
    if actor.is_empty() {
        return 0.0;
    }
    if let Some(weight) = actors.get(actor) {
        return *weight;
    }
    if let Some(did) = actor.strip_prefix("https://bsky.app/profile/") {
        if let Some(weight) = actors.get(did) {
            return *weight;
        }
    }
    if let Some(rest) = actor.strip_prefix("did:") {
        let profile = format!("https://bsky.app/profile/did:{rest}");
        if let Some(weight) = actors.get(&profile) {
            return *weight;
        }
    }
    0.0
}

/// Same placement the Home rebuild would give this author at `created`.
fn home_placement_sort(weights: &HomeRankWeights, actor: &str, created: i64) -> i64 {
    let now = now_unix();
    let created = if created > 0 { created } else { now };
    let mut sort = created;
    let actor_key = actor.trim().trim_end_matches('/').to_ascii_lowercase();
    if !actor_key.is_empty() && weights.deprioritized.contains(&actor_key) {
        sort -= 6 * 3600;
    }
    if !weights.algorithm {
        return sort;
    }
    let count = lookup_actor_weight(&weights.actors, actor);
    if count == 0.0 || sort < (now - 172800) || sort > (now + 300) {
        return sort;
    }
    sort + crate::ranked_warm::affinity_bonus(count, 0)
}

async fn prepend_owner(
    cache: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    entry_k: &str,
    entry_id: &str,
    entry_s: &str,
    views: &[&str],
    home_sort: Option<i64>,
) -> Result<usize> {
    let owner = owner.max(0);
    let entry_k = entry_k.trim();
    let entry_id = entry_id.trim().trim_end_matches('/');
    if owner < 1 || entry_k.is_empty() || entry_id.is_empty() {
        return Ok(0);
    }
    let want: HashSet<&str> = views
        .iter()
        .copied()
        .filter(|v| matches!(*v, "home" | "local" | "feed"))
        .collect();
    if want.is_empty() {
        return Ok(0);
    }

    let index_key = owner_index_key(owner);
    let logicals = match redis_util::json_get(cache, &index_key).await? {
        Some(Value::Array(arr)) => arr,
        _ => return Ok(0),
    };

    let new_entry = json!({
        "k": entry_k,
        "id": entry_id,
        "s": if entry_s.is_empty() { entry_k } else { entry_s },
    });

    let prefix_home = format!("v13_home_u{owner}_");
    let prefix_local = format!("v13_local_u{owner}_");
    let prefix_feed = format!("v13_feed_u{owner}_");
    let ranked_epoch = redis_util::generation(cache, redis_util::RANKED_EPOCH_KEY).await?;
    let mut touched = 0usize;

    for logical_v in logicals {
        let logical = match logical_v.as_str() {
            Some(s) if !s.is_empty() => s,
            _ => continue,
        };
        let view = if want.contains("home") && logical.starts_with(&prefix_home) {
            "home"
        } else if want.contains("local") && logical.starts_with(&prefix_local) {
            "local"
        } else if want.contains("feed") && logical.starts_with(&prefix_feed) {
            "feed"
        } else {
            continue;
        };

        let env = match redis_util::ranked_json_get(cache, &ranked_epoch, logical).await? {
            Some(v) => v,
            None => continue,
        };
        let old_ranked = match env.get("ranked").and_then(|r| r.as_array()) {
            Some(a) => a.clone(),
            None => continue,
        };
        let mode = if view == "home" {
            PlaceMode::BySort
        } else {
            PlaceMode::Front
        };
        let mut entry = new_entry.clone();
        if view == "home" {
            if let Some(sort) = home_sort {
                entry["sort"] = json!(sort);
            }
        }
        let cap = if view == "home" {
            crate::ranked_warm::HOME_MAX_TIMELINE
        } else {
            MAX_RANKED
        };
        let ranked = place_ranked_rows(&old_ranked, entry, mode, cap);

        let mut source_counts: HashMap<String, i64> = HashMap::new();
        for row in &ranked {
            let source = row
                .get("s")
                .and_then(|v| v.as_str())
                .or_else(|| row.get("k").and_then(|v| v.as_str()))
                .unwrap_or("unknown");
            let source = if source.is_empty() { "unknown" } else { source };
            *source_counts.entry(source.to_string()).or_insert(0) += 1;
        }
        let mut sc_obj = Map::new();
        let mut keys: Vec<_> = source_counts.keys().cloned().collect();
        keys.sort();
        for k in keys {
            sc_obj.insert(k.clone(), json!(source_counts[&k]));
        }

        let now = now_unix();
        let payload = json!({
            "ts": now,
            "warm_ts": now,
            "source": env.get("source").and_then(|v| v.as_str()).unwrap_or("vaak-fanout-prepend"),
            "ranked": ranked,
            "stage_meta": {
                "ranked_count": ranked.len(),
                "source_counts": Value::Object(sc_obj),
                "fanout": if view == "home" { "sort" } else { "prepend" },
                "fanout_src": "vaak-worker",
            },
        });
        let redis_key = ranked_redis_key(&ranked_epoch, logical);
        redis_util::json_set(cache, &redis_key, &payload, RANKED_TTL_SECS).await?;
        if let Err(err) = redis_util::last_good_set(cache, logical, &payload).await {
            tracing::warn!(%err, "timeline fan-out: last good copy failed");
        }
        touched += 1;
    }
    Ok(touched)
}

async fn local_follower_owner_ids(db: &Client, actor_id: &str, limit: i64) -> Result<Vec<i64>> {
    let actor = norm_actor(actor_id);
    if actor.is_empty() || !actor.starts_with("https://") {
        return Ok(vec![]);
    }
    let actor_slash = format!("{actor}/");
    let rows = db
        .query(
            "SELECT DISTINCT owner_actor_id FROM following
             WHERE actor_id = $1 OR actor_id = $2
             LIMIT $3",
            &[&actor, &actor_slash, &limit],
        )
        .await
        .context("select following for fanout")?;
    let mut owner_actors = Vec::new();
    for row in rows {
        let oa: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
        let oa = norm_actor(&oa);
        if oa.starts_with("https://mkultra.monster/users/") {
            owner_actors.push(oa);
        }
    }
    if owner_actors.is_empty() {
        return Ok(vec![]);
    }
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    for oa in owner_actors {
        let row = db
            .query_opt(
                "SELECT id FROM ap_users WHERE rtrim(actor_id, '/') = $1 LIMIT 1",
                &[&oa],
            )
            .await?;
        if let Some(r) = row {
            let uid: i64 = r.get(0);
            if uid > 0 && seen.insert(uid) {
                ids.push(uid);
            }
        }
        if ids.len() as i64 >= limit {
            break;
        }
    }
    Ok(ids)
}

/// Owners who follow the fediverse account behind a Bluesky twin.
async fn home_bsky_twin_owners(db: &Client, uri: &str, did: &str) -> Result<HashSet<i64>> {
    let mut out = HashSet::new();
    let fedi = crate::wafrn_crosspost::bsky_fediverse_id(db, uri).await?;
    if fedi.is_empty() {
        return Ok(out);
    }
    for actor in crate::wafrn_crosspost::twin_fedi_actors(db, did, &fedi).await? {
        out.extend(local_follower_owner_ids(db, &actor, max_recipients() as i64).await?);
    }
    Ok(out)
}

async fn bsky_observer_ids(db: &Client, did: &str, limit: i64) -> Result<Vec<i64>> {
    let did = did.trim();
    if !did.starts_with("did:") {
        return Ok(vec![]);
    }
    let rows = db
        .query(
            "SELECT DISTINCT owner_user_id::bigint FROM (
                SELECT owner_user_id FROM bsky_graph_sync
                 WHERE kind = 'follow' AND target_did = $1
                UNION
                SELECT owner_user_id FROM bsky_sessions WHERE did = $1
             ) t
             WHERE owner_user_id IS NOT NULL AND owner_user_id > 0
             LIMIT $2",
            &[&did, &limit],
        )
        .await
        .context("select bsky observers")?;
    let mut ids = Vec::new();
    let mut seen = HashSet::new();
    for row in rows {
        let uid: i64 = row.get(0);
        if uid > 0 && seen.insert(uid) {
            ids.push(uid);
        }
    }
    Ok(ids)
}

async fn bsky_hidden_dids(db: &Client, owner: i64) -> Result<HashSet<String>> {
    let mut out = HashSet::new();
    let rows = db
        .query(
            "SELECT did FROM bsky_hide_dids WHERE owner_user_id = $1",
            &[&owner],
        )
        .await;
    let rows = match rows {
        Ok(r) => r,
        Err(_) => return Ok(out), // table may be mid-migrate
    };
    for row in rows {
        let d: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
        let d = d.trim().to_string();
        if !d.is_empty() {
            out.insert(d);
        }
    }
    Ok(out)
}

async fn active_owner_ids(
    db: &Client,
    cache: &mut redis::aio::MultiplexedConnection,
    limit: i64,
) -> Result<Vec<i64>> {
    if let Ok(Some(Value::Array(arr))) = redis_util::json_get(cache, ACTIVE_OWNERS_CACHE_KEY).await
    {
        let mut ids = Vec::new();
        for v in arr {
            if let Some(n) = v.as_i64() {
                if n > 0 {
                    ids.push(n);
                }
            }
            if ids.len() as i64 >= limit {
                break;
            }
        }
        if !ids.is_empty() {
            return Ok(ids);
        }
    }

    let rows = db
        .query("SELECT id FROM ap_users ORDER BY id ASC", &[])
        .await
        .context("select ap_users for active owners")?;
    let mut ids = Vec::new();
    for row in rows {
        let uid: i64 = row.get(0);
        if uid < 1 {
            continue;
        }
        let key = owner_index_key(uid);
        let exists: bool = redis::cmd("EXISTS")
            .arg(&key)
            .query_async(cache)
            .await
            .unwrap_or(0i64)
            > 0;
        if exists {
            ids.push(uid);
        }
        if ids.len() as i64 >= limit {
            break;
        }
    }
    if !ids.is_empty() {
        let arr: Vec<Value> = ids.iter().map(|i| json!(*i)).collect();
        let _ = redis_util::json_set(
            cache,
            ACTIVE_OWNERS_CACHE_KEY,
            &Value::Array(arr),
            ACTIVE_OWNERS_TTL_SECS,
        )
        .await;
    }
    Ok(ids)
}

/// How long the worker loop reuses an owner's mutes and blocks. Fan-out only
/// decides which cached Home lists get a new row. Every page render loads
/// fresh moderation and filters again, so a block still hides a post at once.
const HIDDEN_TTL: Duration = Duration::from_secs(30);

/// Per-owner moderation sets for fan-out. `ttl` zero loads every time.
pub struct HiddenCache {
    ttl: Duration,
    entries: HashMap<i64, (Instant, hidden::HiddenSets)>,
    empty: hidden::HiddenSets,
}

impl HiddenCache {
    pub fn new(ttl: Duration) -> Self {
        Self { ttl, entries: HashMap::new(), empty: hidden::HiddenSets::default() }
    }

    /// Same fail-open behavior as before: a failed load hides nothing and is
    /// not cached, so the next job retries it.
    async fn get(&mut self, db: &Client, owner: i64) -> &hidden::HiddenSets {
        let fresh = self.entries.get(&owner).is_some_and(|(at, _)| at.elapsed() < self.ttl);
        if !fresh {
            match hidden::load_hidden_sets(db, owner).await {
                Ok(sets) if !self.ttl.is_zero() => {
                    self.entries.insert(owner, (Instant::now(), sets));
                }
                Ok(sets) => {
                    self.empty = sets;
                    return &self.empty;
                }
                Err(_) => {
                    self.entries.remove(&owner);
                    self.empty = hidden::HiddenSets::default();
                    return &self.empty;
                }
            }
        }
        self.entries.get(&owner).map(|(_, sets)| sets).unwrap_or(&self.empty)
    }
}

/// The fields the Home rebuild ranks an event by (`fetch_home_events`).
struct FanoutEventText {
    pref_actor: String,
    summary: String,
    visibility: String,
    object_id: String,
}

async fn fanout_event_text(db: &Client, id: &str) -> Option<FanoutEventText> {
    let id: i64 = id.parse().ok()?;
    let row = db
        .query_opt(
            "SELECT COALESCE(type, ''), COALESCE(actor_id, ''), COALESCE(target_actor, ''),
                    COALESCE(summary, ''), COALESCE(visibility, ''), COALESCE(object_id, '')
             FROM events WHERE id = $1",
            &[&id],
        )
        .await
        .ok()??;
    let event_type: String = row.get(0);
    let actor = row.get::<_, String>(1).trim_end_matches('/').to_string();
    let target = row.get::<_, String>(2).trim_end_matches('/').to_string();
    // Boosts rank by the boosted author, same as the rebuild.
    let pref_actor = if event_type.eq_ignore_ascii_case("announce") && !target.is_empty() { target } else { actor };
    Some(FanoutEventText {
        pref_actor,
        summary: row.get(3),
        visibility: row.get(4),
        object_id: row.get::<_, String>(5).trim_end_matches('/').to_string(),
    })
}

async fn fanout_bsky_text(db: &Client, uri: &str) -> String {
    db.query_opt("SELECT COALESCE(text, '') FROM bsky_posts WHERE bsky_uri = $1", &[&uri])
        .await
        .ok()
        .flatten()
        .map(|row| row.get::<_, String>(0))
        .unwrap_or_default()
}

async fn process_home_followers(
    cfg: &Config,
    db: &Client,
    cache: &mut redis::aio::MultiplexedConnection,
    hidden_cache: &mut HiddenCache,
    job: &FanoutJob,
) -> Result<FanoutStats> {
    let mut stats = FanoutStats::default();
    let actor = norm_actor(&job.actor);
    let id = job.id.trim().trim_end_matches('/');
    let k = if job.k.is_empty() { "event" } else { job.k.as_str() };
    let s = if job.s.is_empty() { "fediverse" } else { job.s.as_str() };
    if actor.is_empty() || id.is_empty() {
        stats.skipped += 1;
        return Ok(stats);
    }
    let owners = local_follower_owner_ids(db, &actor, max_recipients() as i64).await?;
    if owners.is_empty() {
        return Ok(stats);
    }
    let do_rewarm = rewarm_max() > 0 && owners.len() <= rewarm_max();
    // Read once, only when some owner has downranking on.
    let mut event_text: Option<Option<FanoutEventText>> = None;
    for owner in &owners {
        if hidden_cache.get(db, *owner).await.is_hidden(&actor) {
            stats.skipped += 1;
            continue;
        }
        let weights = load_home_rank_weights(cache, *owner).await;
        let mut sort = home_placement_sort(&weights, &actor, job.ts);
        if weights.algorithm && weights.downranking {
            if event_text.is_none() {
                event_text = Some(fanout_event_text(db, id).await);
            }
            if let Some(Some(ev)) = event_text.as_ref() {
                sort -= crate::ranked_warm::fanout_downrank_penalty(
                    db, *owner, &ev.pref_actor, &ev.summary, &ev.visibility, &ev.object_id,
                )
                .await;
            }
        }
        let n = prepend_owner(cache, *owner, k, id, s, &["home"], Some(sort)).await?;
        if n > 0 {
            stats.touched_owners += 1;
            stats.prepended_keys += n;
        }
        let warm40 = invalidate_home_hydrate_head(cache, *owner).await?;
        if do_rewarm {
            maybe_spawn_home_hydrate_warm(cfg, *owner, warm40).await;
        }
    }
    tracing::info!(
        op = "home_followers",
        typ = %job_type(job),
        event = %id,
        actor = %actor,
        owners = owners.len(),
        touched = stats.touched_owners,
        "timeline fanout"
    );
    let _ = cfg;
    Ok(stats)
}

async fn process_home_bsky(
    cfg: &Config,
    db: &Client,
    cache: &mut redis::aio::MultiplexedConnection,
    hidden_cache: &mut HiddenCache,
    job: &FanoutJob,
) -> Result<FanoutStats> {
    let mut stats = FanoutStats::default();
    let did = job.actor.trim();
    let uri = job.id.trim();
    let k = if job.k.is_empty() { "bsky" } else { job.k.as_str() };
    let s = if job.s.is_empty() { "bluesky" } else { job.s.as_str() };
    if !did.starts_with("did:") || !uri.starts_with("at://") {
        stats.skipped += 1;
        return Ok(stats);
    }
    let mirrors = crate::home_bsky_mirrors::flags(db, &[uri.to_owned()]).await?;
    if mirrors.get(uri).map(|flag| flag.mirror || flag.note_id.is_some()).unwrap_or(false) {
        stats.skipped += 1;
        return Ok(stats);
    }
    let owners = bsky_observer_ids(db, did, max_recipients() as i64).await?;
    if owners.is_empty() {
        return Ok(stats);
    }
    let do_rewarm = rewarm_max() > 0 && owners.len() <= rewarm_max();
    let bsky_profile = format!("https://bsky.app/profile/{did}");
    // Wafrn-style dual-publish: the record's fediverseId names a fediverse
    // post. Owners who follow that fediverse account get the ActivityPub copy
    // through their own fan-out, so the Bluesky twin never enters their Home.
    let twin_owners = home_bsky_twin_owners(db, uri, did).await.unwrap_or_default();
    let mut bsky_text: Option<String> = None;
    for owner in &owners {
        if twin_owners.contains(owner) {
            stats.skipped += 1;
            continue;
        }
        if crate::home_bsky_mirrors::own_did(db, *owner).await?.as_deref() == Some(did) {
            stats.skipped += 1;
            continue;
        }
        let hide = bsky_hidden_dids(db, *owner).await.unwrap_or_default();
        if hide.contains(did) {
            stats.skipped += 1;
            continue;
        }
        if hidden_cache.get(db, *owner).await.is_hidden(&bsky_profile) {
            stats.skipped += 1;
            continue;
        }
        let weights = load_home_rank_weights(cache, *owner).await;
        let mut sort = home_placement_sort(&weights, did, job.ts);
        // Older rank weights only list the profile URL the menu saved.
        if !weights.deprioritized.contains(&did.to_ascii_lowercase())
            && weights.deprioritized.contains(&bsky_profile.to_ascii_lowercase())
        {
            sort -= 6 * 3600;
        }
        if weights.algorithm && weights.downranking {
            if bsky_text.is_none() {
                bsky_text = Some(fanout_bsky_text(db, uri).await);
            }
            if let Some(text) = bsky_text.as_deref().filter(|t| !t.trim().is_empty()) {
                sort -= crate::ranked_warm::fanout_downrank_penalty(
                    db, *owner, &bsky_profile, text, "public", uri,
                )
                .await;
            }
        }
        let n = prepend_owner(cache, *owner, k, uri, s, &["home"], Some(sort)).await?;
        if n > 0 {
            stats.touched_owners += 1;
            stats.prepended_keys += n;
        }
        let warm40 = invalidate_home_hydrate_head(cache, *owner).await?;
        if do_rewarm {
            maybe_spawn_home_hydrate_warm(cfg, *owner, warm40).await;
        }
    }
    tracing::info!(
        op = "home_bsky",
        uri = %uri,
        did = %did,
        owners = owners.len(),
        touched = stats.touched_owners,
        "timeline fanout"
    );
    Ok(stats)
}

async fn process_public_feed(
    cfg: &Config,
    db: &Client,
    cache: &mut redis::aio::MultiplexedConnection,
    hidden_cache: &mut HiddenCache,
    job: &FanoutJob,
) -> Result<FanoutStats> {
    let mut stats = FanoutStats::default();
    let actor = norm_actor(&job.actor);
    let id = job.id.trim().trim_end_matches('/');
    let k = if job.k.is_empty() { "event" } else { job.k.as_str() };
    let s = if job.s.is_empty() { "fediverse" } else { job.s.as_str() };
    let vis = job.visibility.trim().to_ascii_lowercase();
    if actor.is_empty() || id.is_empty() || (!vis.is_empty() && vis != "public") {
        stats.skipped += 1;
        return Ok(stats);
    }
    let owners = active_owner_ids(db, cache, max_recipients() as i64).await?;
    if owners.is_empty() {
        return Ok(stats);
    }
    let mut views = vec!["feed"];
    if actor_is_local(&actor) {
        views.push("local");
    }
    for owner in &owners {
        if hidden_cache.get(db, *owner).await.is_hidden(&actor) {
            stats.skipped += 1;
            continue;
        }
        let n = prepend_owner(cache, *owner, k, id, s, &views, None).await?;
        if n > 0 {
            stats.touched_owners += 1;
            stats.prepended_keys += n;
        }
    }
    tracing::info!(
        op = "public_feed",
        typ = %job_type(job),
        event = %id,
        actor = %actor,
        views = %views.join("+"),
        owners = owners.len(),
        touched = stats.touched_owners,
        "timeline fanout"
    );
    let _ = cfg;
    Ok(stats)
}

async fn process_owner_status(
    cfg: &Config,
    cache: &mut redis::aio::MultiplexedConnection,
    job: &FanoutJob,
) -> Result<FanoutStats> {
    let mut stats = FanoutStats::default();
    let owner = job.owner;
    let id = job.id.trim().trim_end_matches('/');
    let k = job.k.trim();
    let s = if job.s.is_empty() { k } else { job.s.as_str() };
    if owner < 1 || k.is_empty() || id.is_empty() {
        stats.skipped += 1;
        return Ok(stats);
    }
    let views: Vec<&str> = if job.views.is_empty() {
        vec!["home", "local"]
    } else {
        job.views
            .iter()
            .map(|v| v.as_str())
            .filter(|v| matches!(*v, "home" | "local" | "feed"))
            .collect()
    };
    if views.is_empty() {
        stats.skipped += 1;
        return Ok(stats);
    }
    let home_sort = if views.contains(&"home") {
        // owner_status is always the owner's own compose or boost.
        let weights = load_home_rank_weights(cache, owner).await;
        let created = if job.ts > 0 { job.ts } else { now_unix() };
        Some(crate::ranked_warm::own_post_sort(created, now_unix(), weights.algorithm))
    } else {
        None
    };
    let n = prepend_owner(cache, owner, k, id, s, &views, home_sort).await?;
    if n > 0 {
        stats.touched_owners = 1;
        stats.prepended_keys = n;
    }
    let wants_home = views.contains(&"home");
    if wants_home || job.hydrate {
        let warm40 = invalidate_home_hydrate_head(cache, owner).await?;
        maybe_spawn_home_hydrate_warm(cfg, owner, warm40).await;
    }
    tracing::info!(
        op = "owner_status",
        owner,
        k,
        id,
        views = %views.join("+"),
        touched_keys = n,
        "timeline fanout"
    );
    Ok(stats)
}

/// Home hydrate limits PHP `ap_timeline_home_hydrate_invalidate_owner` drops.
const HOME_HYDRATE_LIMITS: [i64; 8] = [15, 40, 50, 80, 160, 240, 20, 30];

/// Inline on purpose: toggles are rare, and the CLI (`run_once_cli`) must
/// not exit before the rebuild lands.
async fn process_owner_rewarm(cfg: &Config, job: &FanoutJob) -> Result<FanoutStats> {
    if job.owner < 1 {
        return Ok(FanoutStats {
            skipped: 1,
            ..Default::default()
        });
    }
    owner_rewarm(cfg, job.owner).await?;
    Ok(FanoutStats {
        touched_owners: 1,
        ..Default::default()
    })
}

async fn owner_rewarm(cfg: &Config, owner: i64) -> Result<()> {
    let started = Instant::now();
    let summary = crate::ranked_warm::warm_owner(cfg, owner, "home").await?;
    let mut cache = redis_util::connect(&cfg.redis_url).await?;
    let mut del = redis::cmd("DEL");
    for limit in HOME_HYDRATE_LIMITS {
        del.arg(home_hydrate_redis_key(owner, limit));
    }
    let _: Result<i64, _> = del.query_async(&mut cache).await;
    // Page body and soft-nav shell share one per-owner generation.
    let _ = redis_util::bump_generation(&mut cache, &redis_util::fragment_tl_epoch_key(owner)).await;
    maybe_spawn_home_hydrate_warm(cfg, owner, true).await;
    tracing::info!(
        op = "owner_rewarm",
        owner,
        ms = started.elapsed().as_millis() as u64,
        summary = %summary,
        "timeline fanout"
    );
    Ok(())
}

pub async fn process_job(cfg: &Config, job: &FanoutJob) -> Result<FanoutStats> {
    // The ingest switch gates post fan-out, not preference rebuilds.
    if job.op != "owner_rewarm" && !ingest_enabled() {
        return Ok(FanoutStats {
            skipped: 1,
            ..Default::default()
        });
    }
    let db = crate::db::connect(&cfg.database_url).await?;
    let mut cache = redis_util::connect(&cfg.redis_url).await?;
    let mut hidden_cache = HiddenCache::new(Duration::ZERO);
    dispatch_job(cfg, &db, &mut cache, &mut hidden_cache, job).await
}

/// Postgres and Redis connections the worker loop keeps between jobs.
/// A job error drops both, and the next job reconnects.
struct LoopConnections {
    db: Option<Client>,
    cache: Option<redis::aio::MultiplexedConnection>,
}

impl LoopConnections {
    async fn run(&mut self, cfg: &Config, hidden_cache: &mut HiddenCache, job: &FanoutJob) -> Result<FanoutStats> {
        if job.op != "owner_rewarm" && !ingest_enabled() {
            return Ok(FanoutStats {
                skipped: 1,
                ..Default::default()
            });
        }
        if self.db.as_ref().is_none_or(Client::is_closed) {
            self.db = Some(crate::db::connect(&cfg.database_url).await?);
        }
        if self.cache.is_none() {
            self.cache = Some(redis_util::connect(&cfg.redis_url).await?);
        }
        let (Some(db), Some(cache)) = (self.db.as_ref(), self.cache.as_mut()) else {
            unreachable!("connections were just opened");
        };
        let result = dispatch_job(cfg, db, cache, hidden_cache, job).await;
        if result.is_err() {
            self.db = None;
            self.cache = None;
        }
        result
    }
}

async fn dispatch_job(
    cfg: &Config,
    db: &Client,
    cache: &mut redis::aio::MultiplexedConnection,
    hidden_cache: &mut HiddenCache,
    job: &FanoutJob,
) -> Result<FanoutStats> {
    match job.op.as_str() {
        "home_followers" => process_home_followers(cfg, db, cache, hidden_cache, job).await,
        "home_bsky" => process_home_bsky(cfg, db, cache, hidden_cache, job).await,
        "public_feed" => process_public_feed(cfg, db, cache, hidden_cache, job).await,
        "owner_status" => process_owner_status(cfg, cache, job).await,
        "owner_rewarm" => process_owner_rewarm(cfg, job).await,
        other => {
            tracing::warn!(op = %other, "unknown timeline fanout op");
            Ok(FanoutStats {
                skipped: 1,
                ..Default::default()
            })
        }
    }
}

pub async fn run_once_cli(cfg: &Config, raw_json: &str) -> Result<()> {
    let job: FanoutJob = serde_json::from_str(raw_json).context("parse fanout job")?;
    let stats = process_job(cfg, &job).await?;
    println!(
        "{}",
        serde_json::to_string_pretty(&json!({
            "ok": true,
            "op": job.op,
            "touched_owners": stats.touched_owners,
            "prepended_keys": stats.prepended_keys,
            "skipped": stats.skipped,
            "source": "vaak-worker",
        }))?
    );
    Ok(())
}

pub async fn run_worker_loop(cfg: &Config) -> Result<()> {
    tracing::info!(queue = QUEUE_NAME, "timeline-fanout worker starting");
    let mut q = redis_util::connect(&cfg.redis_queue_url).await?;
    let mut last_depth_log = Instant::now() - Duration::from_secs(60);
    let mut connections = LoopConnections { db: None, cache: None };
    let mut hidden_cache = HiddenCache::new(HIDDEN_TTL);
    loop {
        if last_depth_log.elapsed() >= Duration::from_secs(60) {
            let depth = redis_util::queue_llen(&mut q, QUEUE_NAME).await.unwrap_or(0);
            tracing::info!(depth, "timeline-fanout queue");
            last_depth_log = Instant::now();
        }
        match redis_util::queue_brpop(&mut q, QUEUE_NAME, 5.0).await {
            Ok(Some(item)) => {
                let job: FanoutJob = match serde_json::from_str(&item) {
                    Ok(j) => j,
                    Err(e) => {
                        tracing::warn!(error = %e, %item, "bad timeline fanout job");
                        continue;
                    }
                };
                match connections.run(cfg, &mut hidden_cache, &job).await {
                    Ok(stats) => tracing::debug!(
                        op = %job.op,
                        touched = stats.touched_owners,
                        keys = stats.prepended_keys,
                        "fanout ok"
                    ),
                    Err(e) => tracing::warn!(op = %job.op, error = %e, "fanout failed"),
                }
            }
            Ok(None) => {}
            Err(e) => {
                tracing::warn!(error = %e, "timeline-fanout BRPOP failed; reconnecting");
                tokio::time::sleep(Duration::from_secs(2)).await;
                q = redis_util::connect(&cfg.redis_queue_url).await?;
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn home_insert_uses_sort_between_existing_rows() {
        let old = vec![
            json!({"k":"event","id":"1","s":"fediverse","sort": 200, "o":"https://example.test/a"}),
            json!({"k":"event","id":"2","s":"fediverse","sort": 100}),
        ];
        let new_entry = json!({"k":"event","id":"3","s":"fediverse","sort": 150});
        let out = place_ranked_rows(&old, new_entry, PlaceMode::BySort, MAX_RANKED);
        assert_eq!(out[0]["id"], "1");
        assert_eq!(out[1]["id"], "3");
        assert_eq!(out[2]["id"], "2");
        assert_eq!(out[2]["sort"], 100);
        assert_eq!(out[0]["o"], "https://example.test/a");
    }

    #[test]
    fn home_insert_places_around_unsorted_rss_rows() {
        let old = vec![
            json!({"k":"event","id":"1","s":"fediverse","sort": 200}),
            json!({"k":"rss","id":"9","s":"rss"}),
            json!({"k":"event","id":"2","s":"fediverse","sort": 100}),
        ];
        let new_entry = json!({"k":"event","id":"3","s":"fediverse","sort": 150});
        let out = place_ranked_rows(&old, new_entry, PlaceMode::BySort, MAX_RANKED);
        let ids: Vec<_> = out.iter().filter_map(|row| row.get("id").and_then(|v| v.as_str())).collect();
        assert_eq!(ids, vec!["1", "3", "9", "2"]);
    }

    #[test]
    fn home_insert_stays_at_front_until_rows_have_sort() {
        let old = vec![json!({"k":"event","id":"1","s":"fediverse"})];
        let new_entry = json!({"k":"event","id":"2","s":"fediverse","sort": 50});
        let out = place_ranked_rows(&old, new_entry, PlaceMode::BySort, MAX_RANKED);
        assert_eq!(out[0]["id"], "2");
        assert_eq!(out[1]["id"], "1");
    }

    #[test]
    fn home_insert_skips_object_twin() {
        let old = vec![json!({"k":"event","id":"1","s":"fediverse","o":"https://example.test/n/1","sort": 10})];
        let new_entry = json!({"k":"bsky","id":"at://did/app.bsky.feed.post/1","s":"bluesky","o":"https://example.test/n/1","sort": 99});
        let out = place_ranked_rows(&old, new_entry, PlaceMode::BySort, MAX_RANKED);
        assert_eq!(out.len(), 1);
        assert_eq!(out[0]["k"], "event");
    }

    /// Needs a throwaway Postgres: VAAK_FANOUT_FIXTURE_DB=host=/tmp/... dbname=...
    #[tokio::test]
    async fn hidden_cache_reuses_sets_until_ttl() {
        let Ok(url) = std::env::var("VAAK_FANOUT_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "DROP TABLE IF EXISTS ap_mutes, ap_user_blocks, ap_blocks, ap_muted_words;
             CREATE TABLE ap_mutes (owner_user_id BIGINT, actor_id TEXT);
             CREATE TABLE ap_user_blocks (owner_user_id BIGINT, scope TEXT, value TEXT);
             CREATE TABLE ap_blocks (scope TEXT, value TEXT, kind TEXT);
             CREATE TABLE ap_muted_words (owner_user_id BIGINT, phrase TEXT);",
        )
        .await
        .unwrap();
        let actor = "https://blocked.example/users/a";
        let mut cached = HiddenCache::new(Duration::from_secs(60));
        let mut uncached = HiddenCache::new(Duration::ZERO);
        assert!(!cached.get(&db, 7).await.is_hidden(actor));
        db.execute("INSERT INTO ap_mutes VALUES (7, $1)", &[&actor]).await.unwrap();
        assert!(!cached.get(&db, 7).await.is_hidden(actor), "within the TTL the cached sets are reused");
        assert!(uncached.get(&db, 7).await.is_hidden(actor), "a zero TTL reloads every call");
        assert!(!cached.get(&db, 8).await.is_hidden(actor), "sets are per owner");
        cached.entries.get_mut(&7).unwrap().0 -= Duration::from_secs(61);
        assert!(cached.get(&db, 7).await.is_hidden(actor), "an expired entry reloads");
        db.batch_execute("DROP TABLE ap_mutes").await.unwrap();
        cached.entries.clear();
        assert!(!cached.get(&db, 7).await.is_hidden(actor), "a failed load hides nothing");
        assert!(cached.entries.is_empty(), "a failed load is not cached");
        db.batch_execute("DROP TABLE ap_user_blocks, ap_blocks, ap_muted_words").await.unwrap();
    }

    #[test]
    fn placement_sort_matches_rebuild_bonus_cap() {
        let mut weights = HomeRankWeights {
            algorithm: true,
            ..HomeRankWeights::default()
        };
        weights.actors.insert("https://example.test/users/a".into(), 64.0);
        let now = now_unix();
        let sort = home_placement_sort(&weights, "https://example.test/users/a", now - 60);
        assert!(sort > now - 60);
        assert!(sort - (now - 60) <= 1800);
    }
}
