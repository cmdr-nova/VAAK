//! Home / Local / Federated **ranked** warm (loading-plan slice 2 → native).
//!
//! - **Home:** rebuilds `vaak:timeline:ranked:v2:{epoch}:{sha256(logical)}` + owner
//!   index from Postgres (follow events, own outbox, FoF/cold-start
//!   recommendations, favourite/toxicity nudges when algorithm on, Bluesky
//!   merge, RSS spacing). Source `vaak-worker-native`. Flag
//!   `VAAK_RANKED_NATIVE_HOME=1` (default on; `0` skips Home warm).
//! - After a non-empty Home/Local/Federated ranked write, fire-and-forget Rust
//!   ranked→hydrate (`home_hydrate_ranked`) so Axum HTML hits `vaak:timeline:v1:*`
//!   (Home 0.7.15; Local/Federated 0.7.20). Cooldown ~60s; disable with
//!   `VAAK_HOME_HYDRATE_WARM=0` / `VAAK_PUBLIC_HYDRATE_WARM=0`.
//! - **Local / Federated:** outbox+local boosts / firehose events with v13 key
//!   parity. Flag `VAAK_RANKED_NATIVE_LOCAL_FEED=1` (default on; `0` skips).
//! - Empty timelines soft-skip (no Redis write). PHP `bin/ranked-warm.php` is
//!   retired; HTML soft-nav still uses in-process `admin_tl_lean_ranked_warm`,
//!   which is the cold path for an account this loop is not prewarming.
//! - `--owner-id 0` prewarms only accounts active inside
//!   `VAAK_RANKED_WARM_ACTIVE_SECS` (default 86400). `0` keeps every
//!   non-disabled account. Activity is read from data that is already written:
//!   the PHP session stamp `_vaak_last_seen`, `ap_user_signals.created_at`
//!   (Home impressions, clicks, dwells, and interactions), a non-revoked
//!   OAuth token created or refreshed in the window (`expires_at` is issued
//!   at `now + 90 days`, matching `ap_oauth_token_ttl_seconds`), or an
//!   `outbox_notes.published` post. A positive `--owner-id`, account-switch,
//!   and fan-out rewarm always build that account. A failed activity read
//!   warms every account rather than dropping them.
//! - The loop skips a view when that owner's inputs are unchanged. Home uses a
//!   watermark over followed actors and the owner's own posts, not the global
//!   events id, so a remote firehose insert does not rebuild every Home.
//!   Local and Federated still follow the tables they actually read. Idle
//!   ticks only refresh Redis TTLs for accounts that were actually built.
//! - `VAAK_RANKED_WARM_INPUT_MARKER` (default on) replaces that table-stat
//!   watermark with a per-owner/view marker of the rows the rebuild reads
//!   (max ids and set hashes from indexed lookups). Ingest timestamps are
//!   bucketed to five minutes, and Bluesky `updated_at` is not part of the
//!   hash, so a jetstream like or a Nostr reaction does not rebuild Home.
//!   The marker is stored next to the ranked cache. A view is skipped when
//!   the marker matches, the ranked key is still present, and the last build
//!   is younger than `VAAK_RANKED_WARM_MAX_AGE_SECS` (default 600) so
//!   time-decay scores still move. A changed marker still waits out
//!   `VAAK_RANKED_WARM_MIN_REBUILD_SECS` (default 180; per-view overrides
//!   `_HOME`, `_LOCAL`, `_FEED`; `0` disables the floor). The max-age cap
//!   still forces a rebuild. Set the marker flag to `0` to restore the
//!   table-stat watermark. PHP `bin/ranked-warm.php` stays retired.
//!   `admin_tl_lean_ranked_warm` is the on-demand cold fill for a missing
//!   cache, so it always builds.
//!
//!
//! Cache key parity with PHP `admin_tl_cache_key` (v13).

use std::collections::{BTreeMap, HashMap, HashSet};
use std::time::{Duration, Instant};

use anyhow::{bail, Context, Result};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio_postgres::Client;

use crate::config::Config;
use crate::hidden;
use crate::home_hydrate_ranked;
use crate::notif;
use crate::redis_util;

pub(crate) const CACHE_VERSION: &str = "v13";
// Home mix guardrails. Followed accounts on both networks all contribute
// their recent posts (PER_ACTOR_CAP). RSS stays a smaller later-page share.
// Ranking, hashtags, the federated floor, and blocks still apply.
const HOME_RSS_MAX_RATIO: f64 = 0.28;
const HOME_FOLLOWED_TAG_CAP: usize = 72;
pub(crate) const HOME_TTL_SECS: u64 = 600;
/// When a follow graph has fewer than this many posts from the last two days,
/// fill the rest with recent public federated posts.
pub(crate) const HOME_FLOOR_MIN_FRESH: usize = 40;
pub(crate) const HOME_FLOOR_FRESH_SECS: i64 = 48 * 3600;
const HOME_FLOOR_TARGET: usize = 80;
const HOME_FLOOR_PER_ACTOR: usize = 2;
const HOME_FLOOR_PER_HOST: usize = 3;
/// Own outbox rows older than this are history, not a Home head.
const HOME_OWN_MAX_AGE_SECS: i64 = 7 * 24 * 3600;
/// Deep Home scroll head (0.7.25). Was 160 — scrolling past ~100–200 hit End of timeline.
/// Local and Federated only. Home uses HOME_MAX_TIMELINE so followed posts are not sampled away.
const MAX_TIMELINE: usize = 400;
/// Every followed account's recent posts, plus hashtags, the floor, and own notes.
/// Fan-out uses the same ceiling so a new post does not chop the follow set back down.
pub(crate) const HOME_MAX_TIMELINE: usize = 16_000;
pub(crate) const PER_ACTOR_CAP: usize = 25;
/// The head always keeps at least this much recent time, even when one loud
/// account fills its per-author page faster than that.
const HOME_HEAD_MIN_DEPTH_SECS: i64 = 6 * 3600;

fn env_flag_default_true(name: &str) -> bool {
    match std::env::var(name) {
        Ok(v) if !v.trim().is_empty() => {
            !matches!(v.trim().to_ascii_lowercase().as_str(), "0" | "false" | "off" | "no")
        }
        _ => true,
    }
}

/// `VAAK_HOME_BURST_SPREAD=0` turns author burst spreading off.
pub(crate) fn burst_spread_enabled() -> bool {
    env_flag_default_true("VAAK_HOME_BURST_SPREAD")
}

fn native_home_enabled() -> bool {
    env_flag_default_true("VAAK_RANKED_NATIVE_HOME")
}

fn native_local_feed_enabled() -> bool {
    env_flag_default_true("VAAK_RANKED_NATIVE_LOCAL_FEED")
}

/// After ranked Home write: materialize hydrate from ranked (RSS/Bluesky/fedi).
async fn maybe_spawn_home_hydrate_warm(
    redis: &mut redis::aio::MultiplexedConnection,
    cfg: &Config,
    owner_user_id: i64,
) -> String {
    home_hydrate_ranked::maybe_warm_after_ranked(redis, cfg, owner_user_id).await
}

fn parse_views(views: &str) -> Vec<&'static str> {
    let mut out = Vec::new();
    let raw = if views.trim().is_empty() {
        "home,local,feed"
    } else {
        views
    };
    for part in raw.split(',') {
        match part.trim().to_ascii_lowercase().as_str() {
            "home" if !out.contains(&"home") => out.push("home"),
            "local" if !out.contains(&"local") => out.push("local"),
            "feed" if !out.contains(&"feed") => out.push("feed"),
            _ => {}
        }
    }
    if out.is_empty() {
        out.extend(["home", "local", "feed"]);
    }
    out
}

fn ranked_redis_key(epoch: &str, logical: &str) -> String {
    crate::redis_util::ranked_redis_key(epoch, logical)
}

fn owner_index_key(owner: i64) -> String {
    format!("vaak:timeline:owner-index:v1:{}", owner.max(0))
}

/// Weights the Home rebuild already computed. Live fan-out reads this so a
/// new post is inserted with the same author bonus the next rebuild would use.
pub(crate) fn home_rank_weights_key(owner: i64) -> String {
    format!("vaak:home:rank-weights:v1:{}", owner.max(0))
}

/// Author/tag nudge shared by the Home rebuild and the live fan-out insert.
/// Clamped to the same −300..=1800 seconds as the favourite pass.
pub(crate) fn affinity_bonus(actor_weight: f64, tag_count: i32) -> i64 {
    let author_bonus = if actor_weight > 0.0 {
        (600.0 * (1.0 + actor_weight).log2()).round() as i64
    } else {
        (60.0 * actor_weight).round() as i64
    };
    let author_bonus = author_bonus.max(-300);
    let tag_bonus = if tag_count > 0 {
        (300.0 * (1.0 + tag_count as f64).log2()).round() as i64
    } else {
        0
    };
    (author_bonus + tag_bonus).clamp(-300, 1800)
}

pub(crate) use vaak_types::recommendation::bonus_seconds as recommendation_bump;

/// How long the viewer's own new post stays lifted to the top of Home.
pub(crate) const OWN_POST_FRESH_SECS: i64 = 1800;
/// One second past the largest author/tag bonus and recommendation bump, so a
/// boosted item created before the viewer's own post cannot sit above it.
const OWN_POST_LIFT_SECS: i64 = 1801;

/// Home placement for the viewer's own post or boost. With the algorithm on,
/// other items can be nudged up to 30 minutes ahead of their real time, which
/// buried a fresh own post under them. A post younger than
/// [`OWN_POST_FRESH_SECS`] is ranked as if it had the maximum nudge; older own
/// posts keep their real time.
pub(crate) fn own_post_sort(created: i64, now: i64, algorithm_on: bool) -> i64 {
    if algorithm_on && created >= now - OWN_POST_FRESH_SECS && created <= now + 300 {
        created + OWN_POST_LIFT_SECS
    } else {
        created
    }
}

/// Tracks how far back a per-author capped read is complete.
///
/// Home reads each followed account's newest [`PER_ACTOR_CAP`] posts. A quiet
/// account's 25 posts can reach back months while a busy one's cover a day, so
/// the merged list is only complete down to the newest point where a capped
/// author stops. Below that the head held nothing but quiet accounts' old
/// posts, and the older pages carried on from the oldest of them: scrolling
/// jumped from yesterday to two months ago and skipped everything between.
#[derive(Default)]
pub(crate) struct CapCoverage {
    per_author: HashMap<String, (usize, i64)>,
}

impl CapCoverage {
    /// One raw row from a per-author capped read, before any filter drops it.
    pub(crate) fn see(&mut self, author: &str, ts: i64) {
        let author = norm_author(author);
        if author.is_empty() || ts <= 0 {
            return;
        }
        let entry = self.per_author.entry(author).or_insert((0, i64::MAX));
        entry.0 += 1;
        entry.1 = entry.1.min(ts);
    }

    /// Oldest time the read is complete back to, or None when no author hit
    /// the cap (every followed post is already in the list).
    pub(crate) fn boundary(&self) -> Option<i64> {
        self.per_author
            .values()
            .filter(|(n, _)| *n >= PER_ACTOR_CAP)
            .map(|(_, oldest)| *oldest)
            .max()
    }
}

/// Where the ranked Home head stops. Rows older than this are left to the
/// keyset older pages (timeline_older.rs), which read every follow in time
/// order. Never newer than [`HOME_HEAD_MIN_DEPTH_SECS`] ago.
pub(crate) fn home_head_horizon(boundaries: &[Option<i64>], now: i64) -> Option<i64> {
    let coverage = boundaries.iter().flatten().copied().max()?;
    Some(coverage.min(now - HOME_HEAD_MIN_DEPTH_SECS))
}

/// Drop ranked rows placed below `horizon`. They come back, in order, on the
/// older pages once the head is used up.
fn trim_ranked_below(ranked: &mut Vec<Value>, horizon: i64) {
    if !ranked.iter().any(|row| ranked_row_sort(row) >= horizon) {
        return;
    }
    ranked.retain(|row| {
        let sort = ranked_row_sort(row);
        sort <= 0 || sort >= horizon
    });
}

/// Whether `actor` is the Home owner: their fediverse actor, their Bluesky
/// DID or that DID's bsky.app profile URL. Case and a trailing `/` ignored.
fn is_self_actor(actor: &str, self_actor: &str, own_did: Option<&str>) -> bool {
    let actor = norm_author(actor);
    if actor.is_empty() {
        return false;
    }
    if actor == norm_author(self_actor) {
        return true;
    }
    match own_did.map(norm_author).filter(|d| d.starts_with("did:")) {
        Some(did) => actor == did || actor == format!("https://bsky.app/profile/{did}"),
        None => false,
    }
}

/// The viewer's own account never earns affinity on their own Home: replying
/// in their own threads or liking their own posts is not a taste signal, and
/// a self weight floated older own posts and replies back above new posts.
fn strip_self_weights(weights: &mut HashMap<String, f64>, self_actor: &str, own_did: Option<&str>) {
    weights.retain(|actor, _| !is_self_actor(actor, self_actor, own_did));
}

/// PHP `admin_tl_cache_key` for Home.
fn cache_key_home(owner: i64, algorithm_on: bool, following_actor_ids: &[String]) -> String {
    let mut parts = following_actor_ids.to_vec();
    parts.sort();
    let joined = parts.join("|");
    let mut hasher = Sha256::new();
    hasher.update(joined.as_bytes());
    let fp = hex::encode(hasher.finalize());
    let algo = if algorithm_on { "on" } else { "off" };
    format!(
        "{CACHE_VERSION}_home_u{owner}_a{algo}_{}",
        &fp[..24.min(fp.len())]
    )
}

/// PHP `admin_tl_cache_key('local')` — follow-set independent; algo mode `na`.
fn cache_key_local(owner: i64) -> String {
    let mut hasher = Sha256::new();
    hasher.update(b"");
    let fp = hex::encode(hasher.finalize());
    format!(
        "{CACHE_VERSION}_local_u{owner}_ana_{}",
        &fp[..24.min(fp.len())]
    )
}

/// PHP `admin_tl_cache_key('feed')` — following fingerprint; algo mode `na`.
fn cache_key_feed(owner: i64, following_actor_ids: &[String]) -> String {
    let mut parts = following_actor_ids.to_vec();
    parts.sort();
    let joined = parts.join("|");
    let mut hasher = Sha256::new();
    hasher.update(joined.as_bytes());
    let fp = hex::encode(hasher.finalize());
    format!(
        "{CACHE_VERSION}_feed_u{owner}_ana_{}",
        &fp[..24.min(fp.len())]
    )
}

fn reblog_is_bsky(status_id: &str, object_id: &str) -> bool {
    let status = status_id.trim().to_ascii_lowercase();
    let object = object_id.trim().to_ascii_lowercase();
    status.starts_with("bsky-repost-")
        || object.starts_with("https://bsky.app/")
        || object.contains("bsky.mkultra.monster/")
}

fn parse_ts(s: &str) -> i64 {
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(s) {
        return dt.timestamp();
    }
    for fmt in [
        "%Y-%m-%d %H:%M:%S%.f%z",
        "%Y-%m-%dT%H:%M:%S%.f%z",
        "%Y-%m-%d %H:%M:%S%z",
        "%Y-%m-%d %H:%M:%S+00",
    ] {
        if let Ok(dt) = chrono::DateTime::parse_from_str(s, fmt) {
            return dt.timestamp();
        }
    }
    // "2026-10-04 16:20:15+00:00" sometimes without colon in offset
    if let Ok(dt) = chrono::NaiveDateTime::parse_from_str(&s.replace('T', " ")[..19.min(s.len())], "%Y-%m-%d %H:%M:%S") {
        return dt.and_utc().timestamp();
    }
    0
}

async fn load_owner(
    db: &Client,
    owner_user_id: i64,
) -> Result<(String, String)> {
    let row = db
        .query_opt(
            "SELECT actor_id, COALESCE(actor_key, username, '') FROM ap_users WHERE id = $1 LIMIT 1",
            &[&owner_user_id],
        )
        .await
        .context("select ap_users")?;
    let Some(row) = row else {
        bail!("owner {owner_user_id} missing");
    };
    let actor_id: String = row
        .try_get::<_, Option<String>>(0)?
        .unwrap_or_default()
        .trim_end_matches('/')
        .to_string();
    let actor_key: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
    if !actor_id.starts_with("https://") {
        bail!("owner {owner_user_id} has no actor_id");
    }
    Ok((actor_id, actor_key))
}

async fn load_algorithm_enabled(db: &Client, actor_key: &str) -> Result<bool> {
    if actor_key.is_empty() {
        return Ok(true);
    }
    let row = db
        .query_opt(
            "SELECT algorithm_enabled::integer FROM actor_profile WHERE actor_key = $1 LIMIT 1",
            &[&actor_key],
        )
        .await
        .context("select actor_profile.algorithm_enabled")?;
    Ok(match row {
        Some(r) => {
            let v: Option<i32> = r.try_get(0).ok().flatten();
            // Missing column / null → default on (PHP parity).
            v.map(|n| n != 0).unwrap_or(true)
        }
        None => true,
    })
}

/// All following actor URLs for cache-key fingerprint (PHP `admin_tl_cache_key`
/// includes every non-empty actor_id, including Bluesky profile URLs).
async fn load_following_actor_ids(db: &Client, owner_actor_id: &str) -> Result<Vec<String>> {
    let rows = db
        .query(
            "SELECT actor_id FROM following WHERE owner_actor_id = $1 OR owner_actor_id = $2",
            &[&owner_actor_id, &format!("{owner_actor_id}/")],
        )
        .await
        .context("select following")?;
    let mut out = Vec::new();
    let mut seen = HashSet::new();
    for row in rows {
        let aid: String = row
            .try_get::<_, Option<String>>(0)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if aid.is_empty() {
            continue;
        }
        if seen.insert(aid.clone()) {
            out.push(aid);
        }
    }
    Ok(out)
}

/// AP-only follows used to seed Home events (skip Bluesky profile URLs).
fn ap_following_for_events(following: &[String]) -> Vec<String> {
    following
        .iter()
        .filter(|a| a.starts_with("https://") && !a.contains("bsky.app/"))
        .cloned()
        .collect()
}

async fn load_followed_tags(db: &Client, owner: i64) -> Vec<String> {
    if owner < 1 {
        return Vec::new();
    }
    let rows = db
        .query(
            "SELECT name FROM masto_followed_tags
             WHERE owner_user_id = $1 ORDER BY followed_at DESC LIMIT 128",
            &[&owner],
        )
        .await
        .unwrap_or_default();
    let mut tags = Vec::new();
    let mut seen = HashSet::new();
    for row in rows {
        let tag: String = row
            .try_get::<_, Option<String>>(0)
            .ok()
            .flatten()
            .unwrap_or_default()
            .to_string();
        let tag = crate::hashtags::normalize_name(&tag);
        if !tag.is_empty() && seen.insert(tag.clone()) {
            tags.push(tag);
        }
    }
    tags
}

#[derive(Debug, Clone)]
struct TimelineItem {
    kind: String,
    sort: i64,
    id: String,
    source: String,
    actor_id: String,
    /// Author used for preference / suppression (Announce → target_actor).
    pref_actor: String,
    summary: String,
    visibility: String,
    object_id: String,
    #[allow(dead_code)]
    event_type: String,
}

impl TimelineItem {
    fn event(
        id: String,
        sort: i64,
        actor_id: String,
        pref_actor: String,
        summary: String,
        visibility: String,
        object_id: String,
        event_type: String,
        source: &str,
    ) -> Self {
        Self {
            kind: "event".into(),
            sort,
            id,
            source: source.into(),
            actor_id,
            pref_actor,
            summary,
            visibility,
            object_id,
            event_type,
        }
    }

    fn outbox(id: String, sort: i64, actor_id: String, summary: String) -> Self {
        Self {
            kind: "outbox".into(),
            sort,
            id: id.clone(),
            source: "local".into(),
            actor_id: actor_id.clone(),
            pref_actor: actor_id,
            summary,
            visibility: "public".into(),
            object_id: id,
            event_type: String::new(),
        }
    }

    fn boost(id: String, sort: i64, owner: String) -> Self {
        Self {
            kind: "boost".into(),
            sort,
            id,
            source: "boost".into(),
            actor_id: owner.clone(),
            pref_actor: owner,
            summary: String::new(),
            visibility: "public".into(),
            object_id: String::new(),
            event_type: String::new(),
        }
    }
}

fn is_empty_private_stub(visibility: &str, summary: &str, media_urls: &str) -> bool {
    let vis = visibility.trim().to_ascii_lowercase();
    if vis != "followers" && vis != "direct" && vis != "private" {
        return false;
    }
    summary.trim().is_empty() && media_urls.trim().is_empty()
}

async fn fetch_home_events(
    db: &Client,
    following: &[String],
    self_actor: &str,
    hidden: &hidden::HiddenSets,
    coverage: &mut CapCoverage,
) -> Result<Vec<TimelineItem>> {
    let mut actor_ids: Vec<String> = Vec::new();
    let mut seen = HashSet::new();
    for a in following {
        let a = a.trim_end_matches('/');
        if a.is_empty() || hidden.is_hidden(a) {
            continue;
        }
        if seen.insert(a.to_string()) {
            actor_ids.push(a.to_string());
        }
    }
    if !self_actor.is_empty() {
        let s = self_actor.trim_end_matches('/');
        if seen.insert(s.to_string()) {
            actor_ids.push(s.to_string());
        }
    }
    if actor_ids.is_empty() {
        return Ok(Vec::new());
    }

    let mut items = Vec::new();
    let mut per_actor: HashMap<String, usize> = HashMap::new();
    let per_actor_limit = PER_ACTOR_CAP as i64;
    // One global LIMIT across a chunk kept the loudest accounts and dropped
    // everyone else. Each follow gets its own recent page instead.
    for chunk in actor_ids.chunks(80) {
        let rows = db
            .query(
                "SELECT e.id, e.type, e.actor_id, e.summary, e.media_urls, e.created_at,
                        e.visibility, e.object_id, e.target_actor
                 FROM unnest($1::text[]) AS f(actor_id)
                 JOIN LATERAL (
                   SELECT id, type, actor_id, summary, media_urls, created_at, visibility,
                          COALESCE(object_id, '') AS object_id,
                          COALESCE(target_actor, '') AS target_actor
                   FROM events
                   WHERE actor_id IN (f.actor_id, f.actor_id || '/')
                     AND type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
                     AND action_taken = ANY(ARRAY['log','local_observe'])
                     AND (
                       type <> 'Announce'
                       OR COALESCE(summary, '') <> ''
                       OR COALESCE(media_urls, '') NOT IN ('', '[]')
                       OR (
                         COALESCE(object_id, '') <> ''
                         AND EXISTS (
                           SELECT 1 FROM events original
                           WHERE original.type = 'Create'
                             AND original.action_taken = ANY(ARRAY['log','local_observe'])
                             AND original.object_id = events.object_id
                         )
                       )
                     )
                   ORDER BY created_at DESC, id DESC
                   LIMIT $2
                 ) e ON true",
                &[&chunk, &per_actor_limit],
            )
            .await
            .context("select home follow events")?;
        for row in rows {
            let id: i64 = row.get(0);
            let event_type: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
            let actor: String = row
                .try_get::<_, Option<String>>(2)?
                .unwrap_or_default()
                .trim_end_matches('/')
                .to_string();
            let created: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
            // Count every row the per-author LIMIT returned, kept or not.
            coverage.see(&actor, parse_ts(&created));
            if actor.is_empty() || hidden.is_hidden(&actor) {
                continue;
            }
            let summary: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
            let media: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
            let visibility: String = row.try_get::<_, Option<String>>(6)?.unwrap_or_default();
            let object_id: String = row
                .try_get::<_, Option<String>>(7)?
                .unwrap_or_default()
                .trim_end_matches('/')
                .to_string();
            let target_actor: String = row
                .try_get::<_, Option<String>>(8)?
                .unwrap_or_default()
                .trim_end_matches('/')
                .to_string();
            // A boost is still hidden when the boosted author is blocked or
            // muted, even if the booster themselves is followed. PHP applies
            // this rule to the underlying object; do the same before ranking.
            if event_type.eq_ignore_ascii_case("announce")
                && !target_actor.is_empty()
                && hidden.is_hidden(&target_actor)
            {
                continue;
            }
            if is_empty_private_stub(&visibility, &summary, &media) {
                continue;
            }
            let n = *per_actor.get(&actor).unwrap_or(&0);
            if n >= PER_ACTOR_CAP {
                continue;
            }
            per_actor.insert(actor.clone(), n + 1);
            let pref = if event_type.eq_ignore_ascii_case("announce") && !target_actor.is_empty() {
                target_actor
            } else {
                actor.clone()
            };
            items.push(TimelineItem::event(
                id.to_string(),
                parse_ts(&created),
                actor,
                pref,
                summary,
                visibility,
                object_id,
                event_type,
                "fediverse",
            ));
        }
    }
    Ok(items)
}

/// Followed-tag candidates by plain scan, newest first. `$1` is the RFC 3339
/// cut-off. The Announce clause keeps boosts that carry their own body or
/// whose original Create is cached, as the timeline painter needs one.
const FOLLOWED_TAG_SCAN_SQL: &str = "SELECT id, type, actor_id, summary, media_urls, created_at, visibility,
                    COALESCE(object_id, ''), COALESCE(target_actor, '')
             FROM events
             WHERE type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
               AND action_taken = ANY(ARRAY['log','local_observe'])
               AND created_at >= $1
               AND (
                 type <> 'Announce'
                 OR COALESCE(summary, '') <> ''
                 OR COALESCE(media_urls, '') NOT IN ('', '[]')
                 OR (
                   COALESCE(object_id, '') <> ''
                   AND EXISTS (
                     SELECT 1 FROM events original
                     WHERE original.type = 'Create'
                       AND original.action_taken = ANY(ARRAY['log','local_observe'])
                       AND original.object_id = events.object_id
                   )
                 )
               )
             ORDER BY created_at DESC, id DESC
             LIMIT 600";

/// Same rows, found through `ap_search_docs.body_tsv`. `$2` is the tsquery
/// from [`followed_tag_tsquery`].
const FOLLOWED_TAG_INDEXED_SQL: &str = "WITH hits AS (
        SELECT d.source_pk FROM ap_search_docs d
        WHERE d.source = 'event'
          AND d.body_tsv @@ to_tsquery('simple', $2)
          AND d.created_at >= $1
        ORDER BY d.created_at DESC
        LIMIT 600
     )
     SELECT id, type, actor_id, summary, media_urls, created_at, visibility,
            COALESCE(object_id, ''), COALESCE(target_actor, '')
     FROM events
     JOIN hits ON hits.source_pk = events.id
     WHERE type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
       AND action_taken = ANY(ARRAY['log','local_observe'])
       AND created_at >= $1
       AND (
         type <> 'Announce'
         OR COALESCE(summary, '') <> ''
         OR COALESCE(media_urls, '') NOT IN ('', '[]')
         OR (
           COALESCE(object_id, '') <> ''
           AND EXISTS (
             SELECT 1 FROM events original
             WHERE original.type = 'Create'
               AND original.action_taken = ANY(ARRAY['log','local_observe'])
               AND original.object_id = events.object_id
           )
         )
       )
     ORDER BY created_at DESC, id DESC
     LIMIT 600";

/// `htag_a | htag_b` for the tags [`extract_hashtags`] can ever match
/// (Unicode letters, numbers and `_`, 2 to 64 long). None when no tag qualifies.
fn followed_tag_tsquery(tags: &[String]) -> Option<String> {
    let mut parts: Vec<String> = Vec::new();
    for tag in tags {
        // Letters, numbers and `_` only, so nothing here can be a tsquery
        // operator. `htag_café` parses as the phrase `htag <-> café`, the same
        // way the indexer's `htag_café` token was parsed into the tsvector.
        let tag = crate::hashtags::normalize_name(tag);
        if !(2..=64).contains(&tag.chars().count())
            || tag.trim_matches('_').is_empty()
        {
            continue;
        }
        let part = format!("htag_{tag}");
        if !parts.contains(&part) {
            parts.push(part);
        }
    }
    (!parts.is_empty()).then(|| parts.join(" | "))
}

/// Add recent cached Fediverse events matching the user's followed hashtags.
/// This is deliberately bounded and cache-only; it never performs remote work.
async fn fetch_followed_tag_events(
    db: &Client,
    tags: &[String],
    hidden: &hidden::HiddenSets,
) -> Result<Vec<TimelineItem>> {
    if tags.is_empty() {
        return Ok(Vec::new());
    }
    let since = (chrono::Utc::now() - chrono::Duration::days(14)).to_rfc3339();
    // Index path: the search docs carry an `htag_<tag>` token per hashtag
    // (ap_search_fts_normalize_body), so the GIN index finds tagged posts
    // directly. The old path read the newest 600 events of every kind and
    // filtered tags afterwards, which was slow and missed any tagged post
    // older than those 600 rows. It stays as the fallback for a box without
    // ap_search_docs.
    let rows = match followed_tag_tsquery(tags) {
        Some(tsquery) => match db.query(FOLLOWED_TAG_INDEXED_SQL, &[&since, &tsquery]).await {
            Ok(rows) => rows,
            Err(e) => {
                tracing::debug!(error = %e, "followed tag index query failed; scanning events");
                db.query(FOLLOWED_TAG_SCAN_SQL, &[&since])
                    .await
                    .context("select followed hashtag events")?
            }
        },
        None => return Ok(Vec::new()),
    };
    let wanted: HashSet<&str> = tags.iter().map(String::as_str).collect();
    let mut out = Vec::new();
    for row in rows {
        if out.len() >= HOME_FOLLOWED_TAG_CAP {
            break;
        }
        let id: i64 = row.get(0);
        let event_type: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        let actor = row
            .try_get::<_, Option<String>>(2)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if actor.is_empty() || hidden.is_hidden(&actor) {
            continue;
        }
        let summary = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
        if !extract_hashtags(&summary)
            .iter()
            .any(|tag| wanted.contains(tag.as_str()))
        {
            continue;
        }
        let media = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
        let created = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
        let visibility = row.try_get::<_, Option<String>>(6)?.unwrap_or_default();
        if !matches!(visibility.as_str(), "public" | "unlisted" | "") {
            continue;
        }
        let object_id = row
            .try_get::<_, Option<String>>(7)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        let target_actor = row
            .try_get::<_, Option<String>>(8)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if event_type.eq_ignore_ascii_case("announce")
            && !target_actor.is_empty()
            && hidden.is_hidden(&target_actor)
        {
            continue;
        }
        let pref = if event_type.eq_ignore_ascii_case("announce") && !target_actor.is_empty() {
            target_actor
        } else {
            actor.clone()
        };
        out.push(TimelineItem::event(
            id.to_string(),
            parse_ts(&created),
            actor,
            pref,
            summary,
            visibility,
            object_id,
            event_type,
            "fediverse",
        ));
        let _ = media; // Media is hydrated from the canonical event row later.
    }
    Ok(out)
}

async fn fetch_own_outbox(db: &Client, self_actor: &str) -> Result<Vec<TimelineItem>> {
    let self_actor = self_actor.trim_end_matches('/');
    if !self_actor.starts_with("https://mkultra.monster/users/") {
        return Ok(Vec::new());
    }
    let note_prefix = format!("{self_actor}/notes/");
    let rows = db
        .query(
            "SELECT id, published, COALESCE(content, '')
             FROM outbox_notes
             WHERE id ^@ $1
             ORDER BY published DESC
             LIMIT 40",
            &[&note_prefix],
        )
        .await
        .context("select own outbox")?;
    let mut items = Vec::new();
    for row in rows {
        let id: String = row
            .try_get::<_, Option<String>>(0)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if id.is_empty() {
            continue;
        }
        let published: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        let content: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        items.push(TimelineItem::outbox(
            id,
            parse_ts(&published),
            self_actor.to_string(),
            content,
        ));
    }
    let own_cutoff = chrono::Utc::now().timestamp() - HOME_OWN_MAX_AGE_SECS;
    items.retain(|item| item.sort >= own_cutoff);
    Ok(items)
}

/// Recent public posts from other servers. Used when this account's follows
/// have not posted enough in the last two days, so Home does not freeze on
/// one local account or on the viewer's own old notes.
async fn fetch_federated_floor(
    db: &Client,
    hidden: &hidden::HiddenSets,
) -> Result<Vec<TimelineItem>> {
    let since = (chrono::Utc::now() - chrono::Duration::hours(48)).to_rfc3339();
    let rows = db
        .query(
            "SELECT id, actor_id, COALESCE(object_id,''), COALESCE(summary,''),
                    created_at, COALESCE(visibility,'public'), COALESCE(host,'')
             FROM events
             WHERE type = 'Create'
               AND action_taken = ANY(ARRAY['log','local_observe'])
               AND created_at >= $1
               AND visibility = ANY(ARRAY['public','unlisted'])
               AND actor_id NOT LIKE 'https://mkultra.monster/users/%'
             ORDER BY created_at DESC, id DESC
             LIMIT 500",
            &[&since],
        )
        .await
        .context("select federated home floor")?;
    let mut out = Vec::new();
    let mut per_actor: HashMap<String, usize> = HashMap::new();
    let mut per_host: HashMap<String, usize> = HashMap::new();
    for row in rows {
        if out.len() >= HOME_FLOOR_TARGET {
            break;
        }
        let (id, actor, object_id, summary, created, visibility, host) = parse_reco_row(&row)?;
        if actor.is_empty() || hidden.is_hidden(&actor) {
            continue;
        }
        let host = if host.is_empty() {
            host_of_actor(&actor)
        } else {
            host.to_ascii_lowercase()
        };
        if *per_actor.get(&actor).unwrap_or(&0) >= HOME_FLOOR_PER_ACTOR {
            continue;
        }
        if !host.is_empty() && *per_host.get(&host).unwrap_or(&0) >= HOME_FLOOR_PER_HOST {
            continue;
        }
        *per_actor.entry(actor.clone()).or_insert(0) += 1;
        if !host.is_empty() {
            *per_host.entry(host).or_insert(0) += 1;
        }
        out.push(TimelineItem::event(
            id.to_string(),
            parse_ts(&created),
            actor.clone(),
            actor,
            summary,
            visibility,
            object_id,
            "Create".into(),
            "federated",
        ));
    }
    Ok(out)
}

fn rank_from_timeline(items: Vec<TimelineItem>) -> Vec<Value> {
    rank_from_timeline_capped(items, Some(MAX_TIMELINE))
}

fn rank_from_timeline_capped(mut items: Vec<TimelineItem>, max_items: Option<usize>) -> Vec<Value> {
    items.sort_by(|a, b| b.sort.cmp(&a.sort));
    if let Some(max_items) = max_items {
        if items.len() > max_items {
            items.truncate(max_items);
        }
    }
    // Quote-boost dual publish: same actor Create/Quote + Announce of one
    // object_id → keep the Create/Quote card, drop the self-Announce.
    let mut create_keys: HashSet<String> = HashSet::new();
    for it in &items {
        if it.kind != "event" {
            continue;
        }
        let et = it.event_type.to_ascii_lowercase();
        if !matches!(et.as_str(), "create" | "quote" | "quotepost" | "update") {
            continue;
        }
        let actor = it.actor_id.trim_end_matches('/');
        let oid = it.object_id.trim_end_matches('/');
        if actor.is_empty() || oid.is_empty() {
            continue;
        }
        create_keys.insert(format!("{actor}\n{oid}"));
        if let Some(parent) = oid.strip_suffix("/QuotePost") {
            let parent = parent.trim_end_matches('/');
            if !parent.is_empty() {
                create_keys.insert(format!("{actor}\n{parent}"));
            }
        }
    }
    let mut out = Vec::new();
    let mut seen = HashSet::new();
    for it in items {
        if it.kind == "event"
            && it.event_type.eq_ignore_ascii_case("announce")
            && !create_keys.is_empty()
        {
            let actor = it.actor_id.trim_end_matches('/');
            let oid = it.object_id.trim_end_matches('/');
            if !actor.is_empty() && !oid.is_empty() {
                let key = format!("{actor}\n{oid}");
                if create_keys.contains(&key) {
                    continue;
                }
                if let Some(parent) = oid.strip_suffix("/QuotePost") {
                    let parent = parent.trim_end_matches('/');
                    if !parent.is_empty()
                        && create_keys.contains(&format!("{actor}\n{parent}"))
                    {
                        continue;
                    }
                }
            }
        }
        let dedupe = format!("{}:{}", it.kind, it.id.trim_end_matches('/'));
        if !seen.insert(dedupe) {
            continue;
        }
        let mut entry = serde_json::Map::new();
        entry.insert("k".into(), json!(it.kind));
        entry.insert("id".into(), json!(it.id));
        entry.insert("s".into(), json!(it.source));
        // `sort` is the placement the poller and the live insert both read.
        // `o` is the object identity used to collapse event/outbox/Bluesky twins.
        entry.insert("sort".into(), json!(it.sort));
        let object = it.object_id.trim().trim_end_matches('/');
        if !object.is_empty() {
            entry.insert("o".into(), json!(object));
        }
        out.push(Value::Object(entry));
    }
    out
}

async fn load_own_did(db: &Client, owner: i64) -> Result<Option<String>> {
    // Soft-fail if session table missing / empty.
    let exists: bool = db
        .query_one(
            "SELECT EXISTS (
               SELECT 1 FROM information_schema.tables
               WHERE table_schema = current_schema()
                 AND table_name = 'bsky_sessions'
             )",
            &[],
        )
        .await
        .map(|r| r.get(0))
        .unwrap_or(false);
    if !exists {
        return Ok(None);
    }
    let row = db
        .query_opt(
            "SELECT did FROM bsky_sessions WHERE owner_user_id = $1::bigint LIMIT 1",
            &[&owner],
        )
        .await?;
    Ok(row.and_then(|r| {
        r.try_get::<_, Option<String>>(0)
            .ok()
            .flatten()
            .filter(|d| d.starts_with("did:"))
    }))
}

struct BskyKey {
    // Provenance comes from selection, never inferred from engagement or sort.
    recommended: bool,
    uri: String,
    fedi: String,
    author_did: String,
    author_handle: String,
    text: String,
    /// Top-level external URL or YouTube id. Empty for quotes and plain text.
    external: String,
    indexed_at: i64,
    sort: i64,
}

/// Hint for `bsky_external_repeat_token`. Only a top-level `embed.external`
/// counts: `embed.record` (and `recordWithMedia`, whose type contains
/// `embed.record`) must stay so a quoted YouTube URL does not drop the comment.
/// The CASE looks at the type prefix; the substring then reads the full embed.
const BSKY_EXTERNAL_HINT_SQL: &str = r#"COALESCE(CASE
  WHEN left(COALESCE(p.embed_json, ''), 180) LIKE '%embed.external%'
   AND left(COALESCE(p.embed_json, ''), 180) NOT LIKE '%embed.record%'
  THEN COALESCE(
    substring(p.embed_json from '(?i)youtube\.com/watch\?v=([A-Za-z0-9_-]{6,20})'),
    substring(p.embed_json from '(?i)youtu\.be/([A-Za-z0-9_-]{6,20})'),
    substring(p.embed_json from '(?i)youtube\.com/shorts/([A-Za-z0-9_-]{6,20})'),
    substring(p.embed_json from '(?i)youtube\.com/embed/([A-Za-z0-9_-]{6,20})'),
    substring(p.embed_json from '(?i)youtube-nocookie\.com/embed/([A-Za-z0-9_-]{6,20})'),
    substring(p.embed_json from '"uri"[[:space:]]*:[[:space:]]*"(https?://[^"]+)"')
  )
  ELSE ''
END, '')"#;

fn bsky_key_from_row(row: &tokio_postgres::Row) -> Result<Option<BskyKey>> {
    let uri: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
    if !uri.starts_with("at://") {
        return Ok(None);
    }
    let fedi: String = row
        .try_get::<_, Option<String>>(1)?
        .unwrap_or_default()
        .trim()
        .trim_end_matches('/')
        .to_string();
    let author_did: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
    let author_handle: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
    let text: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
    let indexed_raw: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
    let external: String = row.try_get::<_, Option<String>>(6)?.unwrap_or_default();
    Ok(Some(BskyKey {
        recommended: false,
        uri,
        fedi,
        author_did,
        author_handle,
        text,
        external,
        indexed_at: parse_ts(&indexed_raw),
        sort: 0,
    }))
}

async fn fetch_bsky_keys(
    db: &Client,
    owner: i64,
    exclude_did: Option<&str>,
    coverage: &mut CapCoverage,
) -> Result<Vec<BskyKey>> {
    let per_actor = PER_ACTOR_CAP as i64;
    // Home Bluesky is the owner's follow graph. bsky_post_observations also
    // records suggested posts, and those were taking the recent slots on
    // accounts with a smaller follow list. Read the newest posts per followed
    // DID. There is no global LIMIT: a 120-row cap dropped the rest of the graph.
    let rows = if let Some(did) = exclude_did.filter(|d| d.starts_with("did:")) {
        let sql = format!(
            "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), COALESCE(p.author_did, ''),
                    COALESCE(p.author_handle, ''), COALESCE(p.text, ''),
                    COALESCE(p.indexed_at::text, ''), {BSKY_EXTERNAL_HINT_SQL}
             FROM bsky_graph_sync g
             JOIN LATERAL (
               SELECT bsky_uri, author_did, author_handle, text, indexed_at, updated_at, embed_json
               FROM bsky_posts
               WHERE author_did = g.target_did
                 AND text IS NOT NULL
               ORDER BY indexed_at DESC
               LIMIT $3
             ) p ON true
             LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
             WHERE g.owner_user_id = $1
               AND g.kind = 'follow'
               AND g.target_did <> $2
             ORDER BY p.indexed_at DESC, p.updated_at DESC"
        );
        db.query(&sql, &[&owner, &did, &per_actor]).await
    } else {
        let sql = format!(
            "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), COALESCE(p.author_did, ''),
                    COALESCE(p.author_handle, ''), COALESCE(p.text, ''),
                    COALESCE(p.indexed_at::text, ''), {BSKY_EXTERNAL_HINT_SQL}
             FROM bsky_graph_sync g
             JOIN LATERAL (
               SELECT bsky_uri, author_did, author_handle, text, indexed_at, updated_at, embed_json
               FROM bsky_posts
               WHERE author_did = g.target_did
                 AND text IS NOT NULL
               ORDER BY indexed_at DESC
               LIMIT $2
             ) p ON true
             LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
             WHERE g.owner_user_id = $1
               AND g.kind = 'follow'
             ORDER BY p.indexed_at DESC, p.updated_at DESC"
        );
        db.query(&sql, &[&owner, &per_actor]).await
    }
    .context("select bsky home rank keys")?;
    let mut out = Vec::new();
    for row in rows {
        let did: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        let indexed: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
        coverage.see(&did, parse_ts(&indexed));
        if let Some(key) = bsky_key_from_row(&row)? {
            out.push(key);
        }
    }
    Ok(out)
}

async fn fetch_bsky_followed_tag_keys(
    db: &Client,
    owner: i64,
    exclude_did: Option<&str>,
    tags: &[String],
) -> Result<Vec<BskyKey>> {
    if owner < 1 || tags.is_empty() {
        return Ok(Vec::new());
    }
    let sql = format!(
        "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), COALESCE(p.author_did, ''),
                COALESCE(p.author_handle, ''), COALESCE(p.text, ''),
                COALESCE(p.indexed_at::text, ''), {BSKY_EXTERNAL_HINT_SQL}
         FROM bsky_posts p
         LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
         WHERE EXISTS (
           SELECT 1 FROM bsky_post_observations o
           WHERE o.bsky_uri = p.bsky_uri AND o.owner_user_id = $1
         )
           AND p.text IS NOT NULL
           AND p.indexed_at::timestamptz >= NOW() - INTERVAL '14 days'
         ORDER BY p.indexed_at DESC, p.updated_at DESC
         LIMIT 400"
    );
    let rows = db
        .query(&sql, &[&owner])
        .await
        .context("select bsky followed hashtag keys")?;
    let wanted: HashSet<&str> = tags.iter().map(String::as_str).collect();
    let mut out = Vec::new();
    for row in rows {
        let Some(key) = bsky_key_from_row(&row)? else {
            continue;
        };
        if exclude_did.is_some_and(|excluded| key.author_did == excluded)
            || !extract_hashtags(&key.text)
                .iter()
                .any(|tag| wanted.contains(tag.as_str()))
        {
            continue;
        }
        out.push(key);
    }
    Ok(out)
}

fn bsky_actor_weight(key: &BskyKey, actor_weights: &HashMap<String, f64>) -> f64 {
    let mut actor = actor_weights.get(&key.author_did).copied().unwrap_or(0.0);
    if !key.author_handle.is_empty() {
        actor = actor.max(
            actor_weights
                .get(&format!("https://bsky.app/profile/{}", key.author_handle))
                .copied()
                .unwrap_or(0.0),
        );
    }
    if key.author_did.starts_with("did:") {
        actor = actor.max(
            actor_weights
                .get(&format!("https://bsky.app/profile/{}", key.author_did))
                .copied()
                .unwrap_or(0.0),
        );
    }
    actor
}

fn bsky_tag_count(key: &BskyKey, tag_weights: &HashMap<String, i32>) -> i32 {
    extract_hashtags(&key.text)
        .iter()
        .map(|tag| *tag_weights.get(tag).unwrap_or(&0))
        .max()
        .unwrap_or(0)
}

/// Indexed time plus the same capped author/tag bonus follows get.
/// Empty weights leave the SQL `indexed_at` order alone.
fn stamp_bsky_sort(
    keys: &mut [BskyKey],
    actor_weights: &HashMap<String, f64>,
    tag_weights: &HashMap<String, i32>,
) {
    let rank = !actor_weights.is_empty() || !tag_weights.is_empty();
    let now = chrono::Utc::now().timestamp();
    for key in keys.iter_mut() {
        let created = key.indexed_at;
        if !rank || created <= 0 {
            key.sort = created.max(0);
            continue;
        }
        let count = bsky_actor_weight(key, actor_weights);
        let tag_count = bsky_tag_count(key, tag_weights);
        if (count == 0.0 && tag_count < 1) || created < (now - 172800) || created > (now + 300) {
            key.sort = created;
            continue;
        }
        key.sort = created + affinity_bonus(count, tag_count);
    }
    if rank {
        keys.sort_by(|a, b| b.sort.cmp(&a.sort).then(b.indexed_at.cmp(&a.indexed_at)));
    }
}

/// Every key a Bluesky author can be stored under in ap_deprioritized_actors
/// or the rank weights: the DID and its bsky.app profile URLs.
fn bsky_author_keys(key: &BskyKey) -> Vec<String> {
    let mut out = Vec::new();
    let did = key.author_did.trim().to_ascii_lowercase();
    if did.starts_with("did:") {
        out.push(format!("https://bsky.app/profile/{did}"));
        out.push(did);
    }
    let handle = key.author_handle.trim().trim_start_matches('@').to_ascii_lowercase();
    if !handle.is_empty() && !handle.starts_with("did:") {
        out.push(format!("https://bsky.app/profile/{handle}"));
    }
    out
}

/// Deprioritize on Home moves a Bluesky author back six hours, the same as
/// `apply_deprioritized_rank` does for fediverse authors.
fn apply_bsky_deprioritized(keys: &mut [BskyKey], actors: &HashSet<String>) {
    if actors.is_empty() {
        return;
    }
    for key in keys.iter_mut() {
        if bsky_author_keys(key).iter().any(|k| actors.contains(k)) {
            key.sort -= 6 * 3600;
        }
    }
}

/// PHP parity (`Cap deprioritized authors to ~1 in 5 Home slots`): the six
/// hour shift alone leaves a flooding author's run of posts back to back, so
/// keep at most one deprioritized card per five, with four others between.
fn cap_deprioritized(ranked: Vec<Value>, deprioritized_ids: &HashSet<String>) -> Vec<Value> {
    if deprioritized_ids.is_empty() {
        return ranked;
    }
    let mut capped = Vec::with_capacity(ranked.len());
    let mut emitted = 0usize;
    let mut since = 0usize;
    for row in ranked {
        let id = row.get("id").and_then(|v| v.as_str()).unwrap_or("");
        if deprioritized_ids.contains(id) {
            if since < 4 && !capped.is_empty() {
                continue;
            }
            if (emitted + 1) as f64 / (capped.len() + 1) as f64 > 0.2 {
                continue;
            }
            emitted += 1;
            since = 0;
        } else {
            since += 1;
        }
        capped.push(row);
    }
    capped
}

/// The toxicity downrank, run over Bluesky posts through the same
/// suppression state fediverse authors use.
async fn apply_bsky_toxicity_downrank(db: &Client, owner: i64, keys: &mut [BskyKey]) -> Result<()> {
    let mut items: Vec<TimelineItem> = keys
        .iter()
        .map(|key| {
            let actor = format!("https://bsky.app/profile/{}", key.author_did.trim());
            TimelineItem::event(
                key.uri.clone(),
                key.sort,
                actor.clone(),
                actor,
                key.text.clone(),
                "public".into(),
                key.uri.clone(),
                "Create".into(),
                "bluesky",
            )
        })
        .collect();
    apply_toxicity_downrank(db, owner, &mut items).await?;
    for (key, item) in keys.iter_mut().zip(items) {
        key.sort = item.sort;
    }
    Ok(())
}

/// Nostr notes go through the same toxicity downrank, keyed by author as
/// `nostr:{pubkey}` (Admin > Downranked names them from their profile).
/// Keys linked to VAAK accounts are exempt, like local accounts.
async fn apply_nostr_toxicity_downrank(db: &Client, owner: i64, keys: &mut Vec<crate::nostr::home::NostrKey>) -> Result<()> {
    let local: HashSet<String> = db
        .query("SELECT pubkey FROM nostr_links", &[])
        .await
        .context("nostr linked keys")?
        .iter()
        .map(|r| r.get(0))
        .collect();
    let mut items: Vec<TimelineItem> = keys
        .iter()
        .map(|key| {
            // An empty actor is skipped by apply_toxicity_downrank.
            let actor = if local.contains(&key.author) { String::new() } else { format!("nostr:{}", key.author) };
            let object = format!("nostr:{}", key.note);
            TimelineItem::event(key.id.clone(), key.sort, actor.clone(), actor, key.text.clone(), "public".into(), object, "Create".into(), "nostr")
        })
        .collect();
    apply_toxicity_downrank(db, owner, &mut items).await?;
    for (key, item) in keys.iter_mut().zip(items) {
        key.sort = item.sort;
    }
    keys.sort_by(|a, b| b.sort.cmp(&a.sort));
    Ok(())
}

/// Nostr authors the owner engaged with on VAAK: likes (nostr_reactions)
/// and reposts or quotes (nostr_shares), keyed `nostr:{pubkey}` and weighted
/// and decayed like the matching `ap_user_signals` rows.
async fn load_nostr_actor_weights(db: &Client, owner: i64) -> HashMap<String, f64> {
    if owner < 1 || !crate::nostr::sync::tables_ready(db).await {
        return HashMap::new();
    }
    let now = chrono::Utc::now().timestamp();
    let since = now - SIGNAL_EXPLICIT_DAYS * 86_400;
    let rows = db
        .query(
            "SELECT e.pubkey, x.created_at, x.w FROM (
                 (SELECT note_id, created_at, 1.4::float8 AS w FROM nostr_reactions
                  WHERE owner_user_id = $1 AND created_at >= $2 ORDER BY created_at DESC LIMIT 1000)
                 UNION ALL
                 (SELECT note_id, created_at, 1.2::float8 FROM nostr_shares
                  WHERE owner_user_id = $1 AND created_at >= $2 ORDER BY created_at DESC LIMIT 1000)
             ) x JOIN nostr_events e ON e.id = x.note_id",
            &[&owner, &since],
        )
        .await
        .unwrap_or_else(|e| {
            tracing::debug!(error = %e, owner, "nostr actor weights unavailable");
            Vec::new()
        });
    nostr_weights_from(rows.iter().map(|r| (r.get::<_, String>(0), r.get::<_, i64>(1), r.get::<_, f64>(2))), now)
}

fn nostr_weights_from(rows: impl Iterator<Item = (String, i64, f64)>, now: i64) -> HashMap<String, f64> {
    let mut weights = HashMap::new();
    for (pubkey, created, w) in rows {
        if pubkey.is_empty() {
            continue;
        }
        let age = (now - created).max(0) as f64;
        let delta = w * (-age / (14.0 * 86400.0)).exp();
        let entry = weights.entry(format!("nostr:{pubkey}")).or_insert(0.0);
        *entry = (*entry + delta).clamp(-3.0, 24.0);
    }
    weights
}

/// Bluesky's `stamp_bsky_sort` for Nostr: notes from the last 48 hours by
/// authors the owner engages with move up by the same affinity bonus.
fn stamp_nostr_affinity(keys: &mut [crate::nostr::home::NostrKey], weights: &HashMap<String, f64>, now: i64) {
    if weights.is_empty() {
        return;
    }
    for key in keys.iter_mut() {
        let w = weights.get(&format!("nostr:{}", key.author)).copied().unwrap_or(0.0);
        if w == 0.0 || key.sort < now - 172_800 || key.sort > now + 300 {
            continue;
        }
        key.sort += affinity_bonus(w, 0);
    }
}

async fn load_own_nostr_pubkey(db: &Client, owner: i64) -> Option<String> {
    db.query_opt("SELECT pubkey FROM nostr_links WHERE owner_user_id = $1", &[&owner])
        .await
        .ok()
        .flatten()
        .map(|r| r.get::<_, String>(0))
}

fn apply_nostr_burst_spread(keys: &mut [crate::nostr::home::NostrKey], own: Option<&str>) {
    let now = chrono::Utc::now().timestamp();
    let exempt: HashSet<String> = own.map(str::to_string).into_iter().filter(|a| !a.is_empty()).collect();
    let entries: Vec<(String, i64)> = keys.iter().map(|k| (k.author.clone(), k.sort)).collect();
    for (key, shift) in keys.iter_mut().zip(burst_shifts(&entries, &exempt, now)) {
        key.sort -= shift;
    }
}

const BSKY_RECOMMENDATION_MAX: usize = 4;
/// Of those slots, how many may go to posts the background sampler pulled
/// from the owner's saved feeds (PHP ap_bsky_feed_sample_tick).
const BSKY_FEED_PICK_MAX: usize = 2;
/// A sampled feed post counts as if the owner had a light affinity for it, so
/// strangers from a feed they chose clear the 1.5 bar on their own.
const BSKY_FEED_PICK_SCORE: f64 = 1.5;

/// AT-URIs the background sampler took from the owner's saved feeds
/// (`vaak:bsky:feedpicks:v1:{owner}`, written by PHP). Empty on any miss.
async fn load_bsky_feed_picks(cfg: &Config, owner: i64) -> HashSet<String> {
    let Ok(mut redis) = redis_util::connect(&cfg.redis_url).await else {
        return HashSet::new();
    };
    let key = format!("vaak:bsky:feedpicks:v1:{owner}");
    let doc = redis_util::json_get(&mut redis, &key).await.ok().flatten();
    feed_picks_from_doc(doc.as_ref())
}

fn feed_picks_from_doc(doc: Option<&Value>) -> HashSet<String> {
    doc.and_then(|d| d.get("items"))
        .and_then(|v| v.as_array())
        .map(|items| {
            items
                .iter()
                .filter_map(|it| it.get("uri").and_then(|u| u.as_str()))
                .filter(|u| u.starts_with("at://did:") && u.contains("/app.bsky.feed.post/"))
                .map(str::to_string)
                .collect()
        })
        .unwrap_or_default()
}

/// Bluesky posts the owner has seen in their Bluesky feeds from accounts they
/// don't follow, scored like fediverse recommendations: author and hashtag
/// affinity, at least 1.5, one post per author.
async fn fetch_bsky_recommendation_keys(
    db: &Client,
    owner: i64,
    exclude_did: Option<&str>,
    hidden: &hidden::HiddenSets,
    deprioritized: &HashSet<String>,
    actor_weights: &HashMap<String, f64>,
    tag_weights: &HashMap<String, i32>,
    feed_picks: &HashSet<String>,
) -> Result<Vec<BskyKey>> {
    if owner < 1 || (actor_weights.is_empty() && tag_weights.is_empty() && feed_picks.is_empty()) {
        return Ok(Vec::new());
    }
    let sql = format!(
        "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), COALESCE(p.author_did, ''),
                COALESCE(p.author_handle, ''), COALESCE(p.text, ''),
                COALESCE(p.indexed_at::text, ''), {BSKY_EXTERNAL_HINT_SQL}
         FROM bsky_posts p
         LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
         WHERE EXISTS (
           SELECT 1 FROM bsky_post_observations o
           WHERE o.bsky_uri = p.bsky_uri AND o.owner_user_id = $1::bigint
         )
           AND NOT EXISTS (
             SELECT 1 FROM bsky_graph_sync g
             WHERE g.owner_user_id = $1::bigint AND g.kind = 'follow' AND g.target_did = p.author_did
           )
           AND p.text IS NOT NULL
           AND COALESCE(p.reply_parent, '') = ''
           AND p.indexed_at::timestamptz >= NOW() - INTERVAL '7 days'
         ORDER BY p.indexed_at DESC, p.updated_at DESC
         LIMIT 160"
    );
    let mut rows = db
        .query(&sql, &[&owner])
        .await
        .context("select bsky recommendation keys")?;
    if !feed_picks.is_empty() {
        // Sampled feed posts may be older than the newest 160 observations.
        let picks: Vec<String> = feed_picks.iter().cloned().collect();
        let pick_sql = format!(
            "SELECT p.bsky_uri, COALESCE(l.fediverse_id, ''), COALESCE(p.author_did, ''),
                    COALESCE(p.author_handle, ''), COALESCE(p.text, ''),
                    COALESCE(p.indexed_at::text, ''), {BSKY_EXTERNAL_HINT_SQL}
             FROM bsky_posts p
             LEFT JOIN bsky_post_links l ON l.bsky_uri = p.bsky_uri
             WHERE p.bsky_uri = ANY($2::text[])
               AND NOT EXISTS (
                 SELECT 1 FROM bsky_graph_sync g
                 WHERE g.owner_user_id = $1::bigint AND g.kind = 'follow' AND g.target_did = p.author_did
               )
               AND p.text IS NOT NULL
               AND COALESCE(p.reply_parent, '') = ''
               AND p.indexed_at::timestamptz >= NOW() - INTERVAL '7 days'"
        );
        match db.query(&pick_sql, &[&owner, &picks]).await {
            Ok(extra) => rows.extend(extra),
            Err(e) => tracing::debug!(owner, error = %e, "bsky feed picks unavailable"),
        }
        // One recency order across both sets, newest first.
        rows.sort_by(|a, b| {
            let at = |r: &tokio_postgres::Row| parse_ts(&r.try_get::<_, String>(5).unwrap_or_default());
            at(b).cmp(&at(a))
        });
    }
    let muted = load_muted_phrases(db, owner).await;
    let mut seen_authors = HashSet::new();
    let mut seen_uris = HashSet::new();
    let mut picked_from_feeds = 0usize;
    let mut out = Vec::new();
    for row in rows {
        if out.len() >= BSKY_RECOMMENDATION_MAX {
            break;
        }
        let Some(mut key) = bsky_key_from_row(&row)? else {
            continue;
        };
        if !seen_uris.insert(key.uri.clone()) {
            continue;
        }
        if exclude_did.is_some_and(|did| key.author_did == did)
            || bsky_author_hidden(hidden, &key.author_did, &key.author_handle)
            || bsky_author_keys(&key).iter().any(|k| deprioritized.contains(k))
            || text_matches_muted(&key.text, &muted)
            || seen_authors.contains(&key.author_did)
        {
            continue;
        }
        let mut score = bsky_actor_weight(&key, actor_weights);
        for tag in extract_hashtags(&key.text) {
            score += tag_weights.get(&tag).copied().unwrap_or(0) as f64 * 0.5;
        }
        let from_feed = score < 1.5 && feed_picks.contains(&key.uri);
        if from_feed {
            if picked_from_feeds >= BSKY_FEED_PICK_MAX {
                continue;
            }
            score += BSKY_FEED_PICK_SCORE;
        }
        if score < 1.5 {
            continue;
        }
        if from_feed {
            picked_from_feeds += 1;
        }
        key.recommended = true;
        key.sort = key.indexed_at + recommendation_bump(score);
        seen_authors.insert(key.author_did.clone());
        out.push(key);
    }
    Ok(out)
}

/// Drop a later post when the same author already contributed the same
/// external link. Call after `stamp_bsky_sort` so the higher-ranked copy stays.
/// The SQL per-author LIMIT can still spend a slot on the duplicate; that is
/// cheaper than letting Home paint the same video twice.
fn collapse_repeated_external_posts(keys: &mut Vec<BskyKey>) {
    let mut seen = HashSet::new();
    keys.retain(|key| {
        let Some(token) =
            home_hydrate_ranked::bsky_external_repeat_token(&key.author_did, &key.external)
        else {
            return true;
        };
        seen.insert(token)
    });
}

fn bsky_author_hidden(hidden: &hidden::HiddenSets, author_did: &str, author_handle: &str) -> bool {
    // A blocked fediverse actor's Bridgy Fed account is only known by handle.
    let handle = author_handle.trim();
    if !handle.is_empty() && hidden.is_hidden(&format!("https://bsky.app/profile/{handle}")) {
        return true;
    }
    let did = author_did.trim();
    if did.is_empty() || !did.starts_with("did:") {
        return false;
    }
    // PHP ap_bsky_filter_hidden_authors checks DID + bsky.app/profile/{did}.
    if hidden.is_hidden(did) {
        return true;
    }
    if hidden.is_hidden(&format!("https://bsky.app/profile/{did}")) {
        return true;
    }
    false
}

/// Bridgy Fed copies of posts already ranked natively (the Bluesky post, or
/// the fediverse note it links to) leave the ranked list. Events and outbox
/// rows are keyed by their object (`o`), Bluesky rows by their AT URI.
async fn collapse_bridgy_twins(db: &Client, ranked: &mut Vec<Value>) -> Result<()> {
    let ids: Vec<String> = ranked
        .iter()
        .map(|row| {
            let id = row.get("id").and_then(Value::as_str).unwrap_or("");
            row.get("o")
                .and_then(Value::as_str)
                .filter(|o| !o.is_empty())
                .unwrap_or(id)
                .to_string()
        })
        .collect();
    if !ids
        .iter()
        .any(|id| crate::wafrn_crosspost::bridgy_convert_at_uri(id).is_some())
    {
        return Ok(());
    }
    let links = crate::wafrn_crosspost::bridgy_links(db, &ids).await?;
    let drop = crate::wafrn_crosspost::bridgy_twin_drops(&ids, &links);
    let mut index = 0;
    ranked.retain(|_| {
        index += 1;
        !drop.contains(&(index - 1))
    });
    Ok(())
}

fn ranked_row_sort(row: &Value) -> i64 {
    row.get("sort").and_then(|v| v.as_i64()).unwrap_or(0)
}

fn merge_bsky_ranked(
    ranked: Vec<Value>,
    bsky: &[BskyKey],
    hidden: &hidden::HiddenSets,
) -> Vec<Value> {
    let mut seen_fedi = HashSet::new();
    let mut seen_bsky = HashSet::new();
    for row in &ranked {
        let k = row.get("k").and_then(|v| v.as_str()).unwrap_or("");
        let id = row.get("id").and_then(|v| v.as_str()).unwrap_or("");
        if id.is_empty() {
            continue;
        }
        if k == "event" || k == "outbox" {
            let id_key = crate::wafrn_crosspost::post_identity(id);
            if !id_key.is_empty() {
                seen_fedi.insert(id_key);
            }
        } else if k == "bsky" {
            seen_bsky.insert(id.to_string());
        }
        if let Some(object) = row.get("o").and_then(|v| v.as_str()) {
            let object = crate::wafrn_crosspost::post_identity(object);
            if !object.is_empty() {
                seen_fedi.insert(object);
            }
        }
    }
    let mut queued: Vec<Value> = Vec::new();
    for key in bsky {
        if seen_bsky.contains(&key.uri) {
            continue;
        }
        let fedi = crate::wafrn_crosspost::post_identity(&key.fedi);
        if !fedi.is_empty() && seen_fedi.contains(&fedi) {
            continue;
        }
        if bsky_author_hidden(hidden, &key.author_did, &key.author_handle) {
            continue;
        }
        let entry = crate::home_discovery::ranked_bsky(
            &key.uri, &key.fedi, key.sort, key.recommended,
        );
        queued.push(entry);
        seen_bsky.insert(key.uri.clone());
        if !fedi.is_empty() {
            seen_fedi.insert(fedi);
        }
    }
    if queued.is_empty() {
        return ranked;
    }
    if ranked.is_empty() {
        return queued;
    }
    // Higher placement sort wins. Both follow graphs are kept; a share cap
    // used to drop Bluesky once it passed ~60% of the list.
    let mut out = Vec::with_capacity(ranked.len() + queued.len());
    let mut fi = 0usize;
    let mut bi = 0usize;
    while fi < ranked.len() && bi < queued.len() {
        if ranked_row_sort(&queued[bi]) >= ranked_row_sort(&ranked[fi]) {
            out.push(queued[bi].clone());
            bi += 1;
        } else {
            out.push(ranked[fi].clone());
            fi += 1;
        }
    }
    out.extend(queued.iter().skip(bi).cloned());
    out.extend(ranked.iter().skip(fi).cloned());
    out
}

async fn fetch_rss_keys(db: &Client, owner: i64, limit: i64) -> Result<Vec<String>> {
    let limit = limit.clamp(1, 24);
    let owner_i32 = i32::try_from(owner).unwrap_or(0);
    if owner_i32 < 1 {
        return Ok(Vec::new());
    }
    let exists: bool = db
        .query_one(
            "SELECT EXISTS (
               SELECT 1 FROM information_schema.tables
               WHERE table_schema = current_schema()
                 AND table_name = 'rss_items'
             )",
            &[],
        )
        .await
        .map(|r| r.get(0))
        .unwrap_or(false);
    if !exists {
        return Ok(Vec::new());
    }
    let rows = db
        .query(
            "SELECT i.id, i.feed_id, COALESCE(i.url, '')
             FROM rss_items i
             JOIN rss_feeds f ON f.id = i.feed_id
             WHERE f.owner_user_id = $1 AND f.enabled IS TRUE
               AND (i.published_at IS NULL OR i.published_at >= NOW() - INTERVAL '14 days')
             ORDER BY COALESCE(i.published_at, i.ingested_at) DESC, i.id DESC
             LIMIT 120",
            &[&owner_i32],
        )
        .await
        .with_context(|| format!("select rss home keys owner={owner}"))?;
    let mut by_feed: HashMap<i64, String> = HashMap::new();
    let mut seen_url = HashSet::new();
    for row in rows {
        let id: i64 = row.try_get(0).unwrap_or(0);
        let feed_id: i64 = row.try_get(1).unwrap_or(0);
        if id < 1 || feed_id < 1 {
            continue;
        }
        let url: String = row
            .try_get::<_, Option<String>>(2)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if by_feed.contains_key(&feed_id) {
            continue;
        }
        if !url.is_empty() && !seen_url.insert(url) {
            continue;
        }
        by_feed.insert(feed_id, id.to_string());
        if by_feed.len() as i64 >= limit {
            break;
        }
    }
    // Deterministic shuffle by owner+hour (PHP crc32 + mt_rand Fisher–Yates).
    let mut keys: Vec<String> = by_feed.into_values().collect();
    let seed_s = format!(
        "{}|{}",
        owner,
        chrono::Utc::now().format("%Y-%m-%d-%H")
    );
    let seed = php_crc32(seed_s.as_bytes()) as u64;
    // Approximate PHP mt_rand with a seeded LCG (order need not be bit-identical).
    let mut state = seed | 1;
    for i in (1..keys.len()).rev() {
        state = state.wrapping_mul(6364136223846793005).wrapping_add(1);
        let j = (state as usize) % (i + 1);
        keys.swap(i, j);
    }
    Ok(keys)
}

/// PHP `crc32()` (IEEE) for RSS shuffle seed parity.
fn php_crc32(data: &[u8]) -> u32 {
    let mut crc: u32 = 0xFFFF_FFFF;
    for &b in data {
        crc ^= u32::from(b);
        for _ in 0..8 {
            let mask = (!(crc & 1)).wrapping_add(1); // 0 or 0xFFFF_FFFF
            crc = (crc >> 1) ^ (0xEDB8_8320 & mask);
        }
    }
    !crc
}

fn flush_rss(
    out: &mut Vec<Value>,
    queued: &[Value],
    qi: &mut usize,
    rss_emitted: &mut usize,
    since_rss: &mut usize,
    tail_emitted: usize,
) {
    while *qi < queued.len() {
        if *since_rss < 2 && !out.is_empty() {
            break;
        }
        if (*rss_emitted + 1) as f64 / (tail_emitted + *rss_emitted + 1) as f64 > HOME_RSS_MAX_RATIO {
            break;
        }
        out.push(queued[*qi].clone());
        *qi += 1;
        *rss_emitted += 1;
        *since_rss = 0;
    }
}

fn queue_rss_after_first_page(ranked: Vec<Value>, rss_ids: &[String], first_page: usize) -> Vec<Value> {
    if rss_ids.is_empty() {
        return ranked;
    }
    let mut seen = HashSet::new();
    for row in &ranked {
        if row.get("k").and_then(|v| v.as_str()) == Some("rss") {
            if let Some(id) = row.get("id").and_then(|v| v.as_str()) {
                seen.insert(id.to_string());
            }
        }
    }
    let queued: Vec<Value> = rss_ids
        .iter()
        .filter(|id| !id.is_empty() && *id != "0" && !seen.contains(*id))
        .map(|id| json!({"k": "rss", "id": id, "s": "rss"}))
        .collect();
    if queued.is_empty() {
        return ranked;
    }
    if ranked.is_empty() {
        return queued.into_iter().take(24).collect();
    }
    let first_page = first_page.min(ranked.len());
    let mut out: Vec<Value> = ranked[..first_page].to_vec();
    let mut qi = 0usize;
    let mut rss_emitted = 0usize;
    let mut since_rss = 2usize;
    let mut tail_emitted = 0usize;
    flush_rss(
        &mut out,
        &queued,
        &mut qi,
        &mut rss_emitted,
        &mut since_rss,
        tail_emitted,
    );
    for item in &ranked[first_page..] {
        out.push(item.clone());
        if item.get("k").and_then(|v| v.as_str()) == Some("rss") {
            rss_emitted += 1;
            since_rss = 0;
        } else {
            tail_emitted += 1;
            since_rss += 1;
        }
        flush_rss(
            &mut out,
            &queued,
            &mut qi,
            &mut rss_emitted,
            &mut since_rss,
            tail_emitted,
        );
    }
    out
}

fn source_counts(ranked: &[Value]) -> Value {
    let mut map = serde_json::Map::new();
    for entry in ranked {
        let source = entry
            .get("s")
            .and_then(|v| v.as_str())
            .or_else(|| entry.get("k").and_then(|v| v.as_str()))
            .unwrap_or("unknown");
        let n = map.get(source).and_then(|v| v.as_u64()).unwrap_or(0) + 1;
        map.insert(source.to_string(), json!(n));
    }
    Value::Object(map)
}

async fn write_home_rank_weights(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    algorithm_on: bool,
    downranking_on: bool,
    actor_weights: &HashMap<String, f64>,
    tag_weights: &HashMap<String, i32>,
    deprioritized: &HashSet<String>,
) -> Result<()> {
    let mut deprioritized_actors: Vec<_> = deprioritized.iter().cloned().collect();
    deprioritized_actors.sort();
    let payload = json!({
        "algorithm": algorithm_on,
        // Live fan-out reads this so a new post gets the same toxicity
        // downrank a full rebuild would give it (algorithm and downranking on).
        "downranking": downranking_on,
        "actors": serde_json::to_value(actor_weights).unwrap_or_else(|_| json!({})),
        "tags": serde_json::to_value(tag_weights).unwrap_or_else(|_| json!({})),
        "deprioritized": deprioritized_actors,
    });
    redis_util::json_set(
        redis,
        &home_rank_weights_key(owner),
        &payload,
        HOME_TTL_SECS,
    )
    .await?;
    Ok(())
}

async fn write_ranked_cache(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    logical: &str,
    ranked: &[Value],
    source: &str,
) -> Result<()> {
    if ranked.is_empty() {
        bail!("refusing to write empty ranked cache");
    }
    let ranked_epoch = redis_util::generation(redis, redis_util::RANKED_EPOCH_KEY).await?;
    let redis_key = ranked_redis_key(&ranked_epoch, logical);
    let now = chrono::Utc::now().timestamp();
    let payload = json!({
        "ts": now,
        "warm_ts": now,
        "source": source,
        "ranked": ranked,
        "stage_meta": {
            "ranked_count": ranked.len(),
            "source_counts": source_counts(ranked),
        },
    });
    redis_util::json_set(redis, &redis_key, &payload, HOME_TTL_SECS).await?;
    if let Err(err) = redis_util::last_good_set(redis, logical, &payload).await {
        tracing::warn!(owner, %err, "ranked-warm: last good copy failed");
    }

    let index_key = owner_index_key(owner);
    let mut keys: Vec<String> = match redis_util::json_get(redis, &index_key).await? {
        Some(Value::Array(arr)) => arr
            .into_iter()
            .filter_map(|v| v.as_str().map(str::to_string))
            .collect(),
        _ => Vec::new(),
    };
    if !keys.iter().any(|k| k == logical) {
        keys.push(logical.to_string());
    }
    if keys.len() > 32 {
        keys = keys.split_off(keys.len() - 32);
    }
    redis_util::json_set(redis, &index_key, &json!(keys), HOME_TTL_SECS).await?;
    Ok(())
}

/// Instance Local: public outbox notes (incl. Bluesky-native imports) + local masto_reblogs.
async fn fetch_local_timeline(db: &Client) -> Result<Vec<TimelineItem>> {
    let mut items = Vec::new();
    let note_rows = db
        .query(
            "SELECT id, published
             FROM outbox_notes
             WHERE id LIKE 'https://mkultra.monster/users/%/notes/%'
               AND COALESCE(visibility, 'public') = 'public'
             ORDER BY published DESC
             LIMIT 160",
            &[],
        )
        .await
        .context("select local outbox_notes")?;
    for row in note_rows {
        let id: String = row
            .try_get::<_, Option<String>>(0)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if id.is_empty() {
            continue;
        }
        let published: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        // Bluesky-native posts imported onto a local profile stay in Local:
        // the importer never creates one for a VAAK mirror, so no doubles.
        let actor = id
            .rsplit_once("/notes/")
            .map(|(prefix, _)| prefix.to_string())
            .unwrap_or_default();
        items.push(TimelineItem::outbox(
            id,
            parse_ts(&published),
            actor,
            String::new(),
        ));
    }

    let rb_rows = db
        .query(
            "SELECT status_id, COALESCE(object_id, ''), created_at, COALESCE(owner_actor_id, '')
             FROM masto_reblogs
             WHERE owner_actor_id LIKE 'https://mkultra.monster/users/%'
             ORDER BY created_at DESC
             LIMIT 80",
            &[],
        )
        .await
        .context("select local masto_reblogs")?;
    for row in rb_rows {
        let status_id: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
        let object_id: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        if status_id.trim().is_empty() || reblog_is_bsky(&status_id, &object_id) {
            continue;
        }
        let created: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        let owner: String = row
            .try_get::<_, Option<String>>(3)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        items.push(TimelineItem::boost(
            status_id,
            parse_ts(&created),
            owner,
        ));
    }
    Ok(items)
}

/// Federated firehose events (Create/Announce/Quote), owner mute/block filtered.
async fn fetch_federated_events(
    db: &Client,
    hidden: &hidden::HiddenSets,
) -> Result<Vec<TimelineItem>> {
    let rows = db
        .query(
            "SELECT id, actor_id, summary, media_urls, created_at, visibility
             FROM events
             WHERE type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
               AND action_taken = ANY(ARRAY['log','local_observe'])
               AND COALESCE(visibility, 'public') = 'public'
             ORDER BY created_at DESC, id DESC
             LIMIT 160",
            &[],
        )
        .await
        .context("select federated events")?;
    let mut items = Vec::new();
    for row in rows {
        let id: i64 = row.get(0);
        let actor: String = row
            .try_get::<_, Option<String>>(1)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if actor.is_empty() || hidden.is_hidden(&actor) {
            continue;
        }
        let summary: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        let media: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
        let created: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
        let visibility: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
        if is_empty_private_stub(&visibility, &summary, &media) {
            continue;
        }
        items.push(TimelineItem::event(
            id.to_string(),
            parse_ts(&created),
            actor.clone(),
            actor,
            summary,
            visibility,
            String::new(),
            String::new(),
            "fediverse",
        ));
    }
    Ok(items)
}

async fn load_downranking_enabled(db: &Client, actor_key: &str) -> Result<bool> {
    if actor_key.is_empty() {
        return Ok(true);
    }
    let row = db
        .query_opt(
            "SELECT downranking_enabled::integer FROM actor_profile WHERE actor_key = $1 LIMIT 1",
            &[&actor_key],
        )
        .await
        .context("select actor_profile.downranking_enabled")?;
    Ok(match row {
        Some(r) => {
            let v: Option<i32> = r.try_get(0).ok().flatten();
            v.map(|n| n != 0).unwrap_or(true)
        }
        None => true,
    })
}

fn strip_tags_lower(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut in_tag = false;
    for ch in text.chars() {
        match ch {
            '<' => in_tag = true,
            '>' => in_tag = false,
            _ if !in_tag => out.push(ch),
            _ => {}
        }
    }
    out.to_ascii_lowercase()
}

fn extract_hashtags(text: &str) -> Vec<String> {
    crate::hashtags::extract(text)
}

/// Letters, numbers, and underscores keep going as one token.
/// Hyphens and apostrophes still separate words, matching PHP
/// `admin_home_phrase_matches_text`.
fn phrase_char_continues_word(ch: char) -> bool {
    ch.is_alphabetic() || ch.is_numeric() || ch == '_'
}

fn char_eq_fold(a: char, b: char) -> bool {
    a == b || a.eq_ignore_ascii_case(&b) || a.to_lowercase().eq(b.to_lowercase())
}

fn strip_tags_keep_case(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut in_tag = false;
    for ch in text.chars() {
        match ch {
            '<' => in_tag = true,
            '>' => in_tag = false,
            _ if !in_tag => out.push(ch),
            _ => {}
        }
    }
    out
}

/// Drop a complete hashtag token. The `#` has to start a token, same as PHP.
fn strip_hashtags_for_downrank(text: &str) -> String {
    let chars: Vec<char> = text.chars().collect();
    let mut out = String::new();
    let mut i = 0usize;
    while i < chars.len() {
        if chars[i] == '#' {
            let boundary = i == 0 || !phrase_char_continues_word(chars[i - 1]);
            if boundary {
                let mut j = i + 1;
                while j < chars.len() && phrase_char_continues_word(chars[j]) {
                    j += 1;
                }
                if j > i + 1 {
                    out.push(' ');
                    i = j;
                    continue;
                }
            }
        }
        out.push(chars[i]);
        i += 1;
    }
    out
}

fn phrase_matches_text(text: &str, phrase: &str) -> bool {
    phrase_matches_chars(&downrank_search_chars(text), phrase)
}

/// The text side of [`phrase_matches_text`]: tags and whole hashtags
/// removed, as chars. Built once per post, not once per term.
fn downrank_search_chars(text: &str) -> Vec<char> {
    strip_hashtags_for_downrank(&strip_tags_keep_case(text)).chars().collect()
}

fn phrase_matches_chars(search_chars: &[char], phrase: &str) -> bool {
    let phrase = {
        let p = strip_tags_keep_case(phrase);
        p.split_whitespace().collect::<Vec<_>>().join(" ")
    };
    if phrase.is_empty() {
        return false;
    }
    // The regex crate cannot compile look-around, and the old fallback was
    // `contains`, which treated a listed word as a hit inside a longer word.
    // Scan for the whole phrase with token boundaries instead.
    let phrase_chars: Vec<char> = phrase.chars().collect();
    let n = phrase_chars.len();
    if n == 0 || n > search_chars.len() {
        return false;
    }
    for i in 0..=search_chars.len() - n {
        let window = &search_chars[i..i + n];
        if !window
            .iter()
            .zip(phrase_chars.iter())
            .all(|(got, want)| char_eq_fold(*got, *want))
        {
            continue;
        }
        let before_ok = i == 0 || !phrase_char_continues_word(search_chars[i - 1]);
        let after = i + n;
        let after_ok = after == search_chars.len() || !phrase_char_continues_word(search_chars[after]);
        if before_ok && after_ok {
            return true;
        }
    }
    false
}

/// Built-in toxicity patterns, compiled once per process. Compiling them on
/// every call cost three regex builds per Home candidate.
fn builtin_toxicity_patterns() -> &'static [(&'static str, regex::Regex)] {
    static PATTERNS: std::sync::OnceLock<Vec<(&'static str, regex::Regex)>> = std::sync::OnceLock::new();
    PATTERNS.get_or_init(|| {
        [
            (
                "direct_abuse",
                r"(?i)\b(?:fuck\s+you|suck\s+my\s+dick|go\s+fuck\s+yourself)\b",
            ),
            ("ai_slogan", r"(?i)\b(?:slop|ai\s+trash|clanker)\b"),
            (
                "misogyny",
                r"(?i)\b(?:women\s+belong\s+in\s+the\s+kitchen|women\s+are\s+property|go\s+back\s+to\s+the\s+kitchen)\b",
            ),
        ]
        .into_iter()
        .filter_map(|(cat, pat)| regex::Regex::new(pat).ok().map(|re| (cat, re)))
        .collect()
    })
}

pub(crate) fn toxicity_categories(text: &str, admin_terms: &[(String, String)]) -> Vec<String> {
    let lower = strip_tags_lower(text);
    if lower.trim().is_empty() {
        return Vec::new();
    }
    let mut matches = Vec::new();
    for (cat, re) in builtin_toxicity_patterns() {
        if re.is_match(&lower) {
            matches.push((*cat).to_string());
        }
    }
    if !admin_terms.is_empty() {
        let search_chars = downrank_search_chars(&lower);
        for (phrase, category) in admin_terms {
            if phrase_matches_chars(&search_chars, phrase) {
                matches.push(category.clone());
            }
        }
    }
    matches.sort();
    matches.dedup();
    matches
}

pub(crate) async fn load_downrank_terms(db: &Client) -> Result<Vec<(String, String)>> {
    let rows = db
        .query(
            "SELECT phrase, category FROM ap_home_downrank_terms
             WHERE enabled = 1 ORDER BY id ASC LIMIT 500",
            &[],
        )
        .await
        .unwrap_or_default();
    let mut out = Vec::new();
    for row in rows {
        let phrase: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
        let phrase = phrase.split_whitespace().collect::<Vec<_>>().join(" ");
        if phrase.is_empty() || phrase.chars().count() > 120 {
            continue;
        }
        let category: String = row.try_get::<_, Option<String>>(1)?.unwrap_or_default();
        let category: String = category
            .chars()
            .filter(|c| c.is_ascii_alphanumeric() || *c == '_' || *c == '-')
            .collect();
        let category = if category.is_empty() {
            "custom".into()
        } else {
            category.to_ascii_lowercase()
        };
        out.push((phrase, category));
    }
    Ok(out)
}

async fn load_deprioritized_actors(db: &Client, owner: i64) -> HashSet<String> {
    if owner < 1 {
        return HashSet::new();
    }
    let rows = db
        .query(
            "SELECT actor_id FROM ap_deprioritized_actors WHERE owner_user_id = $1",
            &[&owner],
        )
        .await
        .unwrap_or_default();
    rows.into_iter()
        .filter_map(|row| row.try_get::<_, Option<String>>(0).ok().flatten())
        .map(|actor| actor.trim().trim_end_matches('/').to_ascii_lowercase())
        .filter(|actor| !actor.is_empty())
        .collect()
}

/// PHP parity: Home-only Deprioritize shifts an author's sort timestamp back
/// six hours. It remains a soft rank adjustment; Local/Federated are untouched.
fn apply_deprioritized_rank(timeline: &mut [TimelineItem], actors: &HashSet<String>) {
    if actors.is_empty() {
        return;
    }
    const PENALTY_SECS: i64 = 6 * 3600;
    for item in timeline.iter_mut() {
        let actor = item
            .pref_actor
            .as_str()
            .trim()
            .trim_end_matches('/')
            .to_ascii_lowercase();
        if !actor.is_empty() && actors.contains(&actor) {
            item.sort -= PENALTY_SECS;
        }
    }
}

async fn load_suppression_map(
    db: &Client,
    owner: i64,
    now: i64,
) -> Result<HashMap<String, (i32, i64)>> {
    let rows = db
        .query(
            "SELECT actor_id, score::integer, suppressed_until
             FROM ap_home_suppression WHERE owner_user_id = $1::bigint AND suppressed_until > $2",
            &[
                &owner,
                &chrono::DateTime::from_timestamp(now, 0)
                    .context("invalid ranking time")?
                    .to_rfc3339_opts(chrono::SecondsFormat::Secs, false),
            ],
        )
        .await
        .unwrap_or_default();
    let mut out = HashMap::new();
    for row in rows {
        let actor: String = row
            .try_get::<_, Option<String>>(0)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if actor.is_empty() {
            continue;
        }
        let score: i32 = row.try_get::<_, Option<i32>>(1)?.unwrap_or(0).max(0);
        let until_s: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
        let until = parse_ts(&until_s);
        out.insert(actor, (score, until));
    }
    Ok(out)
}

/// Local mkultra.monster accounts (and admin cmdr_nova) never enter temporary
/// Home downranking — mirrors PHP `admin_home_downrank_actor_exempt`.
fn downrank_actor_exempt(actor: &str) -> bool {
    let actor = actor.trim().trim_end_matches('/');
    if actor.is_empty() {
        return true;
    }
    let lower = actor.to_ascii_lowercase();
    if lower.starts_with("https://mkultra.monster/users/")
        || lower.starts_with("https://mkultra.monster/@")
    {
        return true;
    }
    if lower == "cmdr_nova" || lower == "cmdr_nova@mkultra.monster" {
        return true;
    }
    // Path/handle forms even if host shape drifts.
    let path = lower.rsplit('/').next().unwrap_or("");
    path == "cmdr_nova" || path == "@cmdr_nova"
}

// Claude: expire the penalty, not the bounded replay history. Only maintenance
// or an explicit clear removes the row. Match admin_home_record_suppression.
fn suppression_object_id(value: &str) -> &str {
    let id = value.trim().trim_end_matches('/');
    if id.len() <= 2048 {
        return id;
    }
    id.char_indices()
        .nth(2048)
        .map_or(id, |(end, _)| &id[..end])
}

fn next_suppression(score: i32, until: i64, now: i64) -> (i32, i64) {
    let next = if until > now {
        (score.clamp(0, 8) + 1).min(8)
    } else {
        1
    };
    (next, until.max(now + 3600 * i64::from(next)))
}

async fn record_suppression(
    db: &Client,
    owner: i64,
    actor: &str,
    categories: &[String],
    object_id: &str,
    now: i64,
) -> Result<(i32, i64)> {
    let actor = actor.trim().trim_end_matches('/');
    let object = suppression_object_id(object_id);
    if owner < 1 || downrank_actor_exempt(actor) || categories.is_empty() || object.is_empty() {
        return Ok((0, 0));
    }

    // A concurrent warmer or fan-out can append evidence between SELECT and
    // write. Retry one collision without adding a round trip to ordinary writes.
    for _ in 0..2 {
        let existing = db.query_opt(
            "SELECT score::integer, suppressed_until, categories_json, seen_object_ids_json, last_object_id
             FROM ap_home_suppression WHERE owner_user_id = $1::bigint AND actor_id = $2",
            &[&owner, &actor],
        ).await?;
        let mut score = 0i32;
        let mut until = 0;
        let mut cats = Vec::<String>::new();
        let saved: Vec<String>;
        let mut seen = Vec::new();
        let mut prior_until = "";
        let mut prior_seen = "";
        if let Some(row) = &existing {
            prior_until = row.try_get(1)?;
            prior_seen = row.try_get(3)?;
            until = parse_ts(prior_until);
            if until > now {
                score = row.try_get::<_, i32>(0)?.clamp(0, 8);
                cats = serde_json::from_str(row.try_get(2)?).unwrap_or_default();
            }
            saved = serde_json::from_str(prior_seen).unwrap_or_default();
            seen = saved
                .iter()
                .map(|s| suppression_object_id(s))
                .filter(|s| !s.is_empty())
                .collect();
            let last = suppression_object_id(row.try_get(4)?);
            if !last.is_empty() && !seen.contains(&last) {
                seen.push(last);
            }
            if seen.contains(&object) {
                return Ok((score, until));
            }
        }
        // Retain insertion order. Sorting IDs could evict the new ID immediately.
        seen.push(object);
        if seen.len() > 256 {
            seen.drain(..seen.len() - 256);
        }
        (score, until) = next_suppression(score, until, now);
        for cat in categories {
            if !cats.contains(cat) {
                cats.push(cat.clone());
            }
        }
        let cats_json = serde_json::to_string(&cats)?;
        let seen_json = serde_json::to_string(&seen)?;
        let until_s = chrono::DateTime::from_timestamp(until, 0)
            .context("invalid suppression expiry")?
            .to_rfc3339();
        let now_s = chrono::Utc::now().to_rfc3339();
        let written = if existing.is_some() {
            db.execute(
                "UPDATE ap_home_suppression SET score=$3::integer, categories_json=$4, suppressed_until=$5,
                 last_object_id=$6, seen_object_ids_json=$7, updated_at=$8
                 WHERE owner_user_id=$1::bigint AND actor_id=$2 AND suppressed_until=$9 AND seen_object_ids_json=$10",
                &[&owner, &actor, &score, &cats_json, &until_s, &object, &seen_json, &now_s, &prior_until, &prior_seen],
            ).await?
        } else {
            db.execute(
                "INSERT INTO ap_home_suppression
                 (owner_user_id, actor_id, score, categories_json, suppressed_until, last_object_id, seen_object_ids_json, updated_at)
                 VALUES ($1::bigint,$2,$3::integer,$4,$5,$6,$7,$8)
                 ON CONFLICT (owner_user_id, actor_id) DO NOTHING",
                &[&owner, &actor, &score, &cats_json, &until_s, &object, &seen_json, &now_s],
            ).await?
        };
        if written == 1 {
            return Ok((score, until));
        }
    }
    anyhow::bail!("concurrent suppression updates")
}

async fn apply_toxicity_downrank(
    db: &Client,
    owner: i64,
    timeline: &mut [TimelineItem],
) -> Result<()> {
    if owner < 1 {
        return Ok(());
    }
    let terms = load_downrank_terms(db).await.unwrap_or_default();
    let now = chrono::Utc::now().timestamp();
    let mut states = load_suppression_map(db, owner, now)
        .await
        .unwrap_or_default();
    for item in timeline.iter_mut() {
        // Empty visibility defaults to public (PHP `$row['visibility'] ?? 'public'`).
        let vis = {
            let v = item.visibility.trim().to_ascii_lowercase();
            if v.is_empty() {
                "public".to_string()
            } else {
                v
            }
        };
        if vis != "public" && vis != "unlisted" {
            continue;
        }
        let actor = if !item.pref_actor.is_empty() {
            item.pref_actor.clone()
        } else {
            item.actor_id.clone()
        };
        let actor = actor.trim().trim_end_matches('/').to_string();
        if actor.is_empty() || downrank_actor_exempt(&actor) {
            continue;
        }
        let cats = toxicity_categories(&item.summary, &terms);
        if !cats.is_empty() {
            let object = if item.object_id.trim().is_empty() {
                &item.id
            } else {
                &item.object_id
            };
            if !suppression_object_id(object).is_empty() {
                if let Ok(state) = record_suppression(db, owner, &actor, &cats, object, now).await {
                    states.insert(actor.clone(), state);
                }
            }
        }
        if let Some((score, until)) = states.get(&actor) {
            if *until > now {
                let penalty = (1800 * (*score).max(1) as i64).min(12 * 3600);
                item.sort -= penalty;
            }
        }
    }
    Ok(())
}

/// Seconds a live fan-out placement should drop for one new post, using the
/// same rule as `apply_toxicity_downrank` on a full Home rebuild: a match
/// records suppression for the author, and an author under active
/// suppression is pushed down. Without this a new post sat at its
/// un-penalized spot until the next full rebuild.
pub(crate) async fn fanout_downrank_penalty(
    db: &Client,
    owner: i64,
    actor: &str,
    text: &str,
    visibility: &str,
    object_id: &str,
) -> i64 {
    let mut items = [TimelineItem::event(
        object_id.to_string(),
        0,
        actor.to_string(),
        actor.to_string(),
        text.to_string(),
        visibility.to_string(),
        object_id.to_string(),
        "Create".into(),
        "fanout",
    )];
    match apply_toxicity_downrank(db, owner, &mut items).await {
        Ok(()) => (-items[0].sort).max(0),
        Err(e) => {
            tracing::debug!(owner, error = %format!("{e:#}"), "fanout downrank skipped");
            0
        }
    }
}

async fn load_favourite_actor_weights(db: &Client, owner: i64) -> HashMap<String, f64> {
    favourite_weights_at(db, owner, chrono::Utc::now().timestamp()).await
}

async fn favourite_weights_at(db: &Client, owner: i64, now: i64) -> HashMap<String, f64> {
    if owner < 1 {
        return HashMap::new();
    }
    use crate::account_suggestions::{history, History};
    let rows = history(db, owner, now, History::Favourite, 64)
        .await
        .unwrap_or_else(|e| {
            tracing::warn!(owner, error = %e, "historical favourite weights unavailable");
            Vec::new()
        });
    let mut weights = HashMap::new();
    for (actor, score) in rows {
        if !actor.is_empty() && score > 0.0 {
            weights.insert(actor, score.min(64.0));
        }
    }
    weights
}

/// Passive signals (one row per post seen, clicked or dwelt on) share
/// `ap_user_signals` with likes, boosts and replies. Read them with separate
/// caps, the way Twitter's user-signal-service caps each signal type, so a
/// long scroll session cannot push weeks of explicit actions out of a single
/// newest-N window. Explicit rows keep the 90-day retention window; passive
/// rows are weighted at -0.03..0.3 with the same 14-day decay, so 14 days
/// covers nearly all of their effect.
const SIGNAL_PASSIVE_KINDS: [&str; 3] = ["impression", "click", "dwell"];
const SIGNAL_EXPLICIT_DAYS: i64 = 90;
const SIGNAL_PASSIVE_DAYS: i64 = 14;
const SIGNAL_ACTOR_WEIGHTS_SQL: &str = "(SELECT signal_type, weight::float8, metadata_json, created_at::text
        FROM ap_user_signals
        WHERE owner_user_id = $1 AND created_at >= $2
          AND NOT (lower(signal_type) = ANY($4::text[]))
        ORDER BY id DESC LIMIT 2000)
     UNION ALL
     (SELECT signal_type, weight::float8, metadata_json, created_at::text
        FROM ap_user_signals
        WHERE owner_user_id = $1 AND created_at >= $3
          AND lower(signal_type) = ANY($4::text[])
        ORDER BY id DESC LIMIT 500)";

/// Author DID of `at://did:.../collection/rkey`, or "" for anything else.
pub(crate) fn signal_did_from_at_uri(uri: &str) -> String {
    let Some(rest) = uri.trim().strip_prefix("at://") else {
        return String::new();
    };
    let Some((did, tail)) = rest.split_once('/') else {
        return String::new();
    };
    let ok_prefix = did.starts_with("did:plc:") || did.starts_with("did:web:");
    let ok_chars = did
        .chars()
        .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | ':' | '%' | '-'));
    if ok_prefix && ok_chars && did.len() > 8 && !tail.is_empty() {
        did.to_string()
    } else {
        String::new()
    }
}

async fn load_signal_actor_weights(db: &Client, owner: i64) -> HashMap<String, f64> {
    if owner < 1 {
        return HashMap::new();
    }
    let since_s = (chrono::Utc::now() - chrono::Duration::days(SIGNAL_EXPLICIT_DAYS)).to_rfc3339();
    let passive_since_s =
        (chrono::Utc::now() - chrono::Duration::days(SIGNAL_PASSIVE_DAYS)).to_rfc3339();
    let passive: Vec<&str> = SIGNAL_PASSIVE_KINDS.to_vec();
    let rows = db
        .query(SIGNAL_ACTOR_WEIGHTS_SQL, &[&owner, &since_s, &passive_since_s, &passive])
        .await
        .unwrap_or_else(|e| {
            tracing::debug!(error = %e, owner, "signal actor weights unavailable");
            Vec::new()
        });
    let now = chrono::Utc::now().timestamp();
    let mut weights = HashMap::new();
    for row in rows {
        let base: f64 = row
            .try_get::<_, Option<f64>>(1)
            .ok()
            .flatten()
            .or_else(|| {
                row.try_get::<_, Option<i32>>(1)
                    .ok()
                    .flatten()
                    .map(|n| n as f64)
            })
            .unwrap_or(0.0);
        if base <= 0.0 {
            continue;
        }
        let kind: String = row
            .try_get::<_, Option<String>>(0)
            .ok()
            .flatten()
            .unwrap_or_default()
            .to_ascii_lowercase();
        let meta_raw: String = row
            .try_get::<_, Option<String>>(2)
            .ok()
            .flatten()
            .unwrap_or_else(|| "{}".into());
        let meta: Value = serde_json::from_str(&meta_raw).unwrap_or(json!({}));
        let mut actor = meta
            .get("target_actor")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim_end_matches('/')
            .to_string();
        if actor.is_empty() {
            actor = meta
                .get("author_did")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .trim_end_matches('/')
                .to_string();
        }
        if actor.is_empty() {
            if let Some(handle) = meta.get("author_handle").and_then(|v| v.as_str()) {
                let handle = handle.trim().trim_start_matches('@');
                if !handle.is_empty() {
                    actor = format!("https://bsky.app/profile/{handle}");
                }
            }
        }
        if actor.is_empty() {
            // Older Bluesky like/repost/bookmark rows carry only the post
            // AT-URI; its authority is the author DID (PHP ap_signal_meta_actor).
            actor = meta
                .get("uri")
                .and_then(|v| v.as_str())
                .map(signal_did_from_at_uri)
                .unwrap_or_default();
        }
        if actor.is_empty() {
            continue;
        }
        let created: String = row
            .try_get::<_, Option<String>>(3)
            .ok()
            .flatten()
            .unwrap_or_default();
        let age = (now - parse_ts(&created)).max(0) as f64;
        let decay = (-age / (14.0 * 86400.0)).exp();
        let delta = base * vaak_types::signal::multiplier(&kind) * decay;
        let entry = weights.entry(actor).or_insert(0.0);
        *entry = (*entry + delta).clamp(-3.0, 24.0);
    }
    weights
}

async fn load_favourite_tag_weights(db: &Client, owner: i64) -> HashMap<String, i32> {
    if owner < 1 {
        return HashMap::new();
    }
    let fav_rows = db
        .query(
            "SELECT status_id, object_id FROM masto_favourites
             WHERE owner_user_id = $1 ORDER BY created_at DESC LIMIT 200",
            &[&owner],
        )
        .await
        .unwrap_or_default();
    let mut object_ids = Vec::new();
    let mut status_ids: Vec<i32> = Vec::new();
    let mut seen_oid = HashSet::new();
    for row in fav_rows {
        let oid: String = row
            .try_get::<_, Option<String>>(1)
            .ok()
            .flatten()
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        if !oid.is_empty() && seen_oid.insert(oid.clone()) {
            object_ids.push(oid);
        }
        if let Ok(Some(sid_s)) = row.try_get::<_, Option<String>>(0) {
            if let Ok(sid) = sid_s.parse::<i32>() {
                if sid > 0 && sid < 2_000_000 {
                    status_ids.push(sid);
                }
            }
        }
    }
    let mut texts = Vec::new();
    for chunk in object_ids.chunks(80) {
        if chunk.is_empty() {
            continue;
        }
        if let Ok(rows) = db
            .query(
                "SELECT summary FROM events WHERE object_id = ANY($1)",
                &[&chunk],
            )
            .await
        {
            for row in rows {
                let s: String = row
                    .try_get::<_, Option<String>>(0)
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                if !s.is_empty() {
                    texts.push(s);
                }
            }
        }
        if let Ok(rows) = db
            .query(
                "SELECT content FROM outbox_notes WHERE id = ANY($1)",
                &[&chunk],
            )
            .await
        {
            for row in rows {
                let s: String = row
                    .try_get::<_, Option<String>>(0)
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                if !s.is_empty() {
                    texts.push(s);
                }
            }
        }
    }
    if !status_ids.is_empty() {
        if let Ok(rows) = db
            .query(
                "SELECT content_text FROM masto_statuses WHERE local_id = ANY($1)",
                &[&status_ids],
            )
            .await
        {
            for row in rows {
                let s: String = row
                    .try_get::<_, Option<String>>(0)
                    .ok()
                    .flatten()
                    .unwrap_or_default();
                if !s.is_empty() {
                    texts.push(s);
                }
            }
        }
    }
    let mut weights = HashMap::new();
    for text in texts {
        for tag in extract_hashtags(&text) {
            let e = weights.entry(tag).or_insert(0);
            *e = (*e + 1).min(32);
        }
    }
    let mut pairs: Vec<_> = weights.into_iter().collect();
    pairs.sort_by(|a, b| b.1.cmp(&a.1));
    pairs.truncate(32);
    pairs.into_iter().collect()
}

fn host_of_actor(actor: &str) -> String {
    actor
        .strip_prefix("https://")
        .or_else(|| actor.strip_prefix("http://"))
        .and_then(|rest| rest.split('/').next())
        .unwrap_or("")
        .to_ascii_lowercase()
}

pub(crate) async fn load_muted_phrases(db: &Client, owner: i64) -> Vec<String> {
    if owner < 1 {
        return Vec::new();
    }
    let rows = db
        .query(
            "SELECT phrase FROM ap_muted_words WHERE owner_user_id = $1 LIMIT 200",
            &[&owner],
        )
        .await
        .unwrap_or_default();
    let mut out = Vec::new();
    for row in rows {
        let phrase: String = row
            .try_get::<_, Option<String>>(0)
            .ok()
            .flatten()
            .unwrap_or_default();
        let phrase = phrase.trim().to_ascii_lowercase();
        if !phrase.is_empty() {
            out.push(phrase);
        }
    }
    out
}

pub(crate) fn text_matches_muted(text: &str, phrases: &[String]) -> bool {
    if phrases.is_empty() {
        return false;
    }
    let lower = strip_tags_lower(text);
    if lower.trim().is_empty() {
        return false;
    }
    phrases.iter().any(|p| !p.is_empty() && lower.contains(p))
}

/// Friends-of-follows from cached Announces (PHP `admin_home_foaf_actor_weights`).
async fn load_foaf_actor_weights(
    db: &Client,
    owner: i64,
    owner_actor: &str,
    following: &[String],
    hidden: &hidden::HiddenSets,
) -> HashMap<String, f64> {
    if owner < 1 || following.is_empty() {
        return HashMap::new();
    }
    let owner_actor = owner_actor.trim_end_matches('/');
    let follows: HashSet<String> = following
        .iter()
        .filter(|a| a.starts_with("https://") && !a.contains("bsky.app/"))
        .map(|a| a.trim_end_matches('/').to_string())
        .collect();
    if follows.is_empty() {
        return HashMap::new();
    }
    let since = (chrono::Utc::now() - chrono::Duration::days(7)).to_rfc3339();
    let mut counts: HashMap<String, f64> = HashMap::new();
    let follow_list: Vec<String> = follows.iter().cloned().collect();
    for chunk in follow_list.chunks(40) {
        let mut actors = Vec::with_capacity(chunk.len() * 2);
        for aid in chunk {
            actors.push(aid.clone());
            actors.push(format!("{aid}/"));
        }
        let rows = match db
            .query(
                "SELECT target_actor, COUNT(*)::bigint AS c
                 FROM events
                 WHERE type = 'Announce'
                   AND action_taken = ANY(ARRAY['log','local_observe'])
                   AND created_at >= $1
                   AND actor_id = ANY($2)
                   AND target_actor IS NOT NULL AND target_actor <> ''
                 GROUP BY target_actor",
                &[&since, &actors],
            )
            .await
        {
            Ok(r) => r,
            Err(_) => continue,
        };
        for row in rows {
            let actor: String = row
                .try_get::<_, Option<String>>(0)
                .ok()
                .flatten()
                .unwrap_or_default()
                .trim_end_matches('/')
                .to_string();
            let c: i64 = row.try_get::<_, Option<i64>>(1).ok().flatten().unwrap_or(0);
            if c < 1
                || actor.is_empty()
                || !actor.starts_with("https://")
                || follows.contains(&actor)
                || actor == owner_actor
                || actor.contains("bsky.app/")
                || actor.contains("relay.fedi.buzz/")
                || hidden.is_hidden(&actor)
            {
                continue;
            }
            *counts.entry(actor).or_insert(0.0) += c as f64;
        }
    }
    let mut pairs: Vec<_> = counts.into_iter().collect();
    pairs.sort_by(|a, b| b.1.partial_cmp(&a.1).unwrap_or(std::cmp::Ordering::Equal));
    pairs.truncate(40);
    pairs
        .into_iter()
        .map(|(a, c)| (a, c.min(64.0)))
        .collect()
}

struct RecoState<'a> {
    timeline: &'a mut Vec<TimelineItem>,
    /// The viewer: their own posts are never recommended back to them.
    self_actor: &'a str,
    hidden: &'a hidden::HiddenSets,
    muted: &'a [String],
    seen_objects: HashSet<String>,
    seen_rec_actors: HashSet<String>,
    seen_hosts: HashMap<String, usize>,
    cold_start: bool,
    max_added: usize,
    added: usize,
}

impl RecoState<'_> {
    fn try_add(
        &mut self,
        row_id: i64,
        actor: String,
        object_id: String,
        summary: String,
        created: String,
        visibility: String,
        host: String,
        score: f64,
        budget: usize,
    ) -> bool {
        if self.added >= budget.min(self.max_added) {
            return false;
        }
        let object = {
            let o = object_id.trim_end_matches('/');
            if o.is_empty() {
                row_id.to_string()
            } else {
                o.to_string()
            }
        };
        if object.is_empty() || self.seen_objects.contains(&object) {
            return false;
        }
        if actor.is_empty() || self.hidden.is_hidden(&actor) || is_self_actor(&actor, self.self_actor, None) {
            return false;
        }
        if text_matches_muted(&summary, self.muted) {
            return false;
        }
        if self.cold_start && self.seen_rec_actors.contains(&actor) {
            return false;
        }
        let host = if host.is_empty() {
            host_of_actor(&actor)
        } else {
            host.to_ascii_lowercase()
        };
        if self.cold_start && !host.is_empty() && *self.seen_hosts.get(&host).unwrap_or(&0) >= 2 {
            return false;
        }
        if !self.cold_start && score < 1.5 {
            return false;
        }
        let mut sort = parse_ts(&created);
        sort += recommendation_bump(score);
        self.timeline.push(TimelineItem::event(
            row_id.to_string(),
            sort,
            actor.clone(),
            actor.clone(),
            summary,
            visibility,
            object.clone(),
            "Create".into(),
            "recommendation",
        ));
        self.seen_objects.insert(object);
        if self.cold_start {
            self.seen_rec_actors.insert(actor);
            if !host.is_empty() {
                *self.seen_hosts.entry(host).or_insert(0) += 1;
            }
        }
        self.added += 1;
        true
    }
}

fn parse_reco_row(row: &tokio_postgres::Row) -> Result<(i64, String, String, String, String, String, String)> {
    let id: i64 = row.get(0);
    let actor: String = row
        .try_get::<_, Option<String>>(1)?
        .unwrap_or_default()
        .trim_end_matches('/')
        .to_string();
    let object_id: String = row.try_get::<_, Option<String>>(2)?.unwrap_or_default();
    let summary: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
    let created: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
    let visibility: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
    let host: String = row.try_get::<_, Option<String>>(6)?.unwrap_or_default();
    Ok((id, actor, object_id, summary, created, visibility, host))
}

/// PHP `admin_home_cached_recommendation_items` — bounded FoF / preference fill.
async fn apply_cached_recommendations(
    db: &Client,
    owner: i64,
    owner_actor: &str,
    following: &[String],
    hidden: &hidden::HiddenSets,
    timeline: &mut Vec<TimelineItem>,
    actor_weights: &HashMap<String, f64>,
    tag_weights: &HashMap<String, i32>,
) -> Result<()> {
    if owner < 1 {
        return Ok(());
    }
    let cold_start = actor_weights.is_empty() && tag_weights.is_empty();
    let max_added: usize = if cold_start { 10 } else { 12 };
    let muted = load_muted_phrases(db, owner).await;
    let mut seen_objects: HashSet<String> = HashSet::new();
    for item in timeline.iter() {
        let oid = if !item.object_id.is_empty() {
            item.object_id.clone()
        } else {
            item.id.clone()
        };
        if !oid.is_empty() {
            seen_objects.insert(oid.trim_end_matches('/').to_string());
        }
    }
    let since = (chrono::Utc::now() - chrono::Duration::days(7)).to_rfc3339();
    let mut state = RecoState {
        timeline,
        self_actor: owner_actor,
        hidden,
        muted: &muted,
        seen_objects,
        seen_rec_actors: HashSet::new(),
        seen_hosts: HashMap::new(),
        cold_start,
        max_added,
        added: 0,
    };

    if cold_start {
        let foaf = load_foaf_actor_weights(db, owner, owner_actor, following, hidden).await;
        let foaf_budget = max_added.min(4);
        if !foaf.is_empty() {
            let mut foaf_actors: Vec<_> = foaf.keys().cloned().collect();
            foaf_actors.sort_by(|a, b| {
                foaf.get(b)
                    .unwrap_or(&0.0)
                    .partial_cmp(foaf.get(a).unwrap_or(&0.0))
                    .unwrap_or(std::cmp::Ordering::Equal)
            });
            foaf_actors.truncate(24);
            let mut lookup = Vec::new();
            for fa in &foaf_actors {
                lookup.push(fa.clone());
                lookup.push(format!("{fa}/"));
            }
            if let Ok(rows) = db
                .query(
                    "SELECT id, actor_id, COALESCE(object_id,''), COALESCE(summary,''),
                            created_at, COALESCE(visibility,'public'), COALESCE(host,'')
                     FROM events
                     WHERE type = 'Create'
                       AND action_taken = ANY(ARRAY['log','local_observe'])
                       AND created_at >= $1
                       AND visibility = ANY(ARRAY['public','unlisted'])
                       AND actor_id = ANY($2)
                     ORDER BY created_at DESC, id DESC
                     LIMIT 80",
                    &[&since, &lookup],
                )
                .await
            {
                let candidates: Vec<String> = rows.iter().map(|r| r.get::<_, String>(2)).collect();
                state.seen_objects.extend(crate::recommendations::interacted_objects(db, owner, &candidates).await?);
                for row in rows {
                    if state.added >= foaf_budget {
                        break;
                    }
                    let (id, actor, object_id, summary, created, visibility, host) =
                        parse_reco_row(&row)?;
                    let score = 1.0 + foaf.get(&actor).copied().unwrap_or(0.0);
                    state.try_add(
                        id, actor, object_id, summary, created, visibility, host, score, foaf_budget,
                    );
                }
            }
        }
        for (local_only, limit) in [(true, 80i64), (false, 120i64)] {
            if state.added >= max_added {
                break;
            }
            let rows = if local_only {
                db.query(
                    "SELECT id, actor_id, COALESCE(object_id,''), COALESCE(summary,''),
                            created_at, COALESCE(visibility,'public'), COALESCE(host,'')
                     FROM events
                     WHERE type = 'Create'
                       AND action_taken = ANY(ARRAY['log','local_observe'])
                       AND created_at >= $1
                       AND visibility = ANY(ARRAY['public','unlisted'])
                       AND actor_id LIKE 'https://mkultra.monster/users/%'
                     ORDER BY created_at DESC, id DESC
                     LIMIT $2",
                    &[&since, &limit],
                )
                .await
            } else {
                db.query(
                    "SELECT id, actor_id, COALESCE(object_id,''), COALESCE(summary,''),
                            created_at, COALESCE(visibility,'public'), COALESCE(host,'')
                     FROM events
                     WHERE type = 'Create'
                       AND action_taken = ANY(ARRAY['log','local_observe'])
                       AND created_at >= $1
                       AND visibility = ANY(ARRAY['public','unlisted'])
                     ORDER BY created_at DESC, id DESC
                     LIMIT $2",
                    &[&since, &limit],
                )
                .await
            };
            if let Ok(rows) = rows {
                let candidates: Vec<String> = rows.iter().map(|r| r.get::<_, String>(2)).collect();
                state.seen_objects.extend(crate::recommendations::interacted_objects(db, owner, &candidates).await?);
                for row in rows {
                    if state.added >= max_added {
                        break;
                    }
                    let (id, actor, object_id, summary, created, visibility, host) =
                        parse_reco_row(&row)?;
                    state.try_add(
                        id, actor, object_id, summary, created, visibility, host, 1.0, max_added,
                    );
                }
            }
        }
    } else if let Ok(rows) = db
        .query(
            "SELECT id, actor_id, COALESCE(object_id,''), COALESCE(summary,''),
                    created_at, COALESCE(visibility,'public'), COALESCE(host,'')
             FROM events
             WHERE type = 'Create'
               AND action_taken = ANY(ARRAY['log','local_observe'])
               AND created_at >= $1
               AND visibility = ANY(ARRAY['public','unlisted'])
             ORDER BY created_at DESC, id DESC
             LIMIT 160",
            &[&since],
        )
        .await
    {
        let candidates: Vec<String> = rows.iter().map(|r| r.get::<_, String>(2)).collect();
        state.seen_objects.extend(crate::recommendations::interacted_objects(db, owner, &candidates).await?);
        for row in rows {
            if state.added >= max_added {
                break;
            }
            let (id, actor, object_id, summary, created, visibility, host) = parse_reco_row(&row)?;
            let mut score = actor_weights.get(&actor).copied().unwrap_or(0.0);
            for tag in extract_hashtags(&summary) {
                score += tag_weights.get(&tag).copied().unwrap_or(0) as f64 * 0.5;
            }
            state.try_add(
                id, actor, object_id, summary, created, visibility, host, score, max_added,
            );
        }
    }

    if state.added > 0 {
        tracing::debug!(
            owner,
            added = state.added,
            cold_start,
            "native home recommendations added"
        );
    }
    Ok(())
}

fn apply_favourite_rank(
    timeline: &mut Vec<TimelineItem>,
    actor_weights: &HashMap<String, f64>,
    tag_weights: &HashMap<String, i32>,
    self_actor: &str,
) {
    if actor_weights.is_empty() && tag_weights.is_empty() {
        return;
    }
    let now = chrono::Utc::now().timestamp();
    for item in timeline.iter_mut() {
        // The viewer's own posts, boosts and boosted-back posts keep their
        // real time (own_post_sort lifts only the fresh ones).
        if is_self_actor(&item.actor_id, self_actor, None) || is_self_actor(&item.pref_actor, self_actor, None) {
            continue;
        }
        let actor = if !item.pref_actor.is_empty() {
            item.pref_actor.as_str()
        } else {
            item.actor_id.as_str()
        };
        let count = if actor.is_empty() {
            0.0
        } else {
            *actor_weights.get(actor).unwrap_or(&0.0)
        };
        let mut tag_count = 0i32;
        for tag in extract_hashtags(&item.summary) {
            tag_count = tag_count.max(*tag_weights.get(&tag).unwrap_or(&0));
        }
        let created = item.sort;
        if (count == 0.0 && tag_count < 1)
            || created < (now - 172800)
            || created > (now + 300)
        {
            continue;
        }
        let bonus = affinity_bonus(count, tag_count);
        // Recommendations already scored author/tag affinity. A second
        // lift can exceed the 30-minute cap. Keep negative adjustments.
        if bonus > 0 && item.source == "recommendation" {
            continue;
        }
        if bonus != 0 {
            item.sort = created + bonus;
        }
    }
}

/// Author burst spreading, adapted from the author-diversity discount in
/// Twitter's home-mixer (`(1 - floor) * decay^n + floor`, decay 0.5, floor
/// 0.25). Home is ordered by time, so the multiplier becomes a backwards time
/// shift of up to [`BURST_MAX_SHIFT_SECS`].
///
/// An author's posts less than [`BURST_CLUSTER_GAP_SECS`] apart form one
/// cluster and move together, so a self-thread posted in one go stays
/// grouped. For each cluster, `n` is how many newer clusters the same author
/// has within [`BURST_WINDOW_SECS`]: the newest stays put and earlier ones in
/// the burst step back, which keeps the author's own order. Posts older than
/// 48 hours, posts with no author and the owner's own posts are untouched.
const BURST_CLUSTER_GAP_SECS: i64 = 5 * 60;
const BURST_WINDOW_SECS: i64 = 3 * 3600;
const BURST_MAX_SHIFT_SECS: f64 = 2.0 * 3600.0;
const BURST_DECAY: f64 = 0.5;
const BURST_FLOOR: f64 = 0.25;

fn burst_shift_secs(n: usize) -> i64 {
    if n == 0 {
        return 0;
    }
    let mult = (1.0 - BURST_FLOOR) * BURST_DECAY.powi(n.min(32) as i32) + BURST_FLOOR;
    ((1.0 - mult) * BURST_MAX_SHIFT_SECS).round() as i64
}

/// `entries[i] = (author key, sort)`. Returns how many seconds to subtract
/// from each entry's sort. Empty author keys are never shifted.
fn burst_shifts(entries: &[(String, i64)], exempt: &HashSet<String>, now: i64) -> Vec<i64> {
    let mut shifts = vec![0i64; entries.len()];
    let mut by_author: HashMap<&str, Vec<usize>> = HashMap::new();
    for (i, (author, sort)) in entries.iter().enumerate() {
        if author.is_empty() || exempt.contains(author) || *sort < now - 172_800 {
            continue;
        }
        by_author.entry(author.as_str()).or_default().push(i);
    }
    for idxs in by_author.values_mut() {
        if idxs.len() < 2 {
            continue;
        }
        // Newest first.
        idxs.sort_by(|a, b| entries[*b].1.cmp(&entries[*a].1));
        // Clusters: (newest sort in cluster, member indexes).
        let mut clusters: Vec<(i64, Vec<usize>)> = Vec::new();
        let mut last_sort = i64::MAX;
        for &i in idxs.iter() {
            let sort = entries[i].1;
            match clusters.last_mut() {
                Some((_, members)) if last_sort - sort <= BURST_CLUSTER_GAP_SECS => members.push(i),
                _ => clusters.push((sort, vec![i])),
            }
            last_sort = sort;
        }
        for c in 0..clusters.len() {
            let start = clusters[c].0;
            let n = clusters[..c]
                .iter()
                .filter(|(newer, _)| newer - start <= BURST_WINDOW_SECS)
                .count();
            let shift = burst_shift_secs(n);
            if shift > 0 {
                for &i in &clusters[c].1 {
                    shifts[i] = shift;
                }
            }
        }
    }
    shifts
}

fn norm_author(actor: &str) -> String {
    actor.trim().trim_end_matches('/').to_ascii_lowercase()
}

fn apply_burst_spread(timeline: &mut [TimelineItem], self_actor: &str) {
    let now = chrono::Utc::now().timestamp();
    let exempt: HashSet<String> = [norm_author(self_actor)].into_iter().filter(|a| !a.is_empty()).collect();
    let entries: Vec<(String, i64)> = timeline
        .iter()
        .map(|it| {
            let author = if it.kind == "boost" {
                String::new()
            } else if !it.pref_actor.is_empty() {
                norm_author(&it.pref_actor)
            } else {
                norm_author(&it.actor_id)
            };
            (author, it.sort)
        })
        .collect();
    for (item, shift) in timeline.iter_mut().zip(burst_shifts(&entries, &exempt, now)) {
        item.sort -= shift;
    }
}

fn apply_bsky_burst_spread(keys: &mut [BskyKey], own_did: Option<&str>) {
    let now = chrono::Utc::now().timestamp();
    let exempt: HashSet<String> = own_did.map(norm_author).into_iter().filter(|a| !a.is_empty()).collect();
    let entries: Vec<(String, i64)> = keys.iter().map(|k| (norm_author(&k.author_did), k.sort)).collect();
    for (key, shift) in keys.iter_mut().zip(burst_shifts(&entries, &exempt, now)) {
        key.sort -= shift;
    }
}

/// Wall-clock split of one rebuild for the log line, as `inputs:12,fedi:340,...`
/// (ms since the previous mark), so a slow Home rebuild shows which stage
/// the time went to.
struct Stages {
    last: Instant,
    parts: Vec<(&'static str, u128)>,
}

impl Stages {
    fn new() -> Self {
        Self { last: Instant::now(), parts: Vec::new() }
    }

    fn mark(&mut self, name: &'static str) {
        let now = Instant::now();
        self.parts.push((name, now.duration_since(self.last).as_millis()));
        self.last = now;
    }

    fn summary(&self) -> String {
        self.parts.iter().map(|(name, ms)| format!("{name}:{ms}")).collect::<Vec<_>>().join(",")
    }
}

/// Native Home ranked rebuild (no PHP).
pub async fn warm_home_native(cfg: &Config, owner_user_id: i64) -> Result<String> {
    let started = Instant::now();
    let mut stages = Stages::new();
    let db = crate::db::connect(&cfg.database_url).await?;
    let (actor_id, actor_key) = load_owner(&db, owner_user_id).await?;
    let algorithm_on = load_algorithm_enabled(&db, &actor_key).await?;
    let downranking_on = load_downranking_enabled(&db, &actor_key).await?;
    let following = load_following_actor_ids(&db, &actor_id).await?;
    let logical = cache_key_home(owner_user_id, algorithm_on, &following);
    let hidden = hidden::load_timeline_hidden_sets(&db, owner_user_id).await?;
    let ap_following = ap_following_for_events(&following);
    let followed_tags = load_followed_tags(&db, owner_user_id).await;
    stages.mark("inputs");

    let mut fedi_coverage = CapCoverage::default();
    let mut timeline =
        fetch_home_events(&db, &ap_following, &actor_id, &hidden, &mut fedi_coverage).await?;
    timeline.extend(fetch_followed_tag_events(&db, &followed_tags, &hidden).await?);
    timeline.extend(fetch_own_outbox(&db, &actor_id).await?);
    if algorithm_on {
        let fresh_cutoff = chrono::Utc::now().timestamp() - HOME_FLOOR_FRESH_SECS;
        let fresh_follows = timeline
            .iter()
            .filter(|item| item.source == "fediverse" && item.sort >= fresh_cutoff)
            .count();
        if fresh_follows < HOME_FLOOR_MIN_FRESH {
            match fetch_federated_floor(&db, &hidden).await {
                Ok(floor) => timeline.extend(floor),
                Err(e) => tracing::warn!(
                    owner = owner_user_id,
                    error = %format!("{e:#}"),
                    "native home federated floor skipped"
                ),
            }
        }
    }
    stages.mark("fedi");
    let deprioritized = load_deprioritized_actors(&db, owner_user_id).await;
    apply_deprioritized_rank(&mut timeline, &deprioritized);

    let own_did = load_own_did(&db, owner_user_id).await?;
    let mut actor_weights = HashMap::new();
    let mut tag_weights = HashMap::new();
    if algorithm_on {
        // Match PHP order: recommendations → toxicity → favourite.
        actor_weights = load_favourite_actor_weights(&db, owner_user_id).await;
        // VAAK_HOME_SHADOW_ACTORS: the shadow model's account weights replace
        // the live signal formula for listed owners. Falls back to live.
        let shadow = if crate::ml_ranker::serving_enabled_for(owner_user_id) {
            crate::ml_ranker::serving_actor_weights(cfg, &db, owner_user_id).await
        } else {
            None
        };
        let signal_weights = match shadow {
            Some(weights) => weights,
            None => load_signal_actor_weights(&db, owner_user_id).await,
        };
        for (actor, weight) in signal_weights {
            let entry = actor_weights.entry(actor).or_insert(0.0);
            *entry = (*entry + weight).min(64.0);
        }
        strip_self_weights(&mut actor_weights, &actor_id, own_did.as_deref());
        tag_weights = load_favourite_tag_weights(&db, owner_user_id).await;
        stages.mark("weights");
        if let Err(e) = apply_cached_recommendations(
            &db,
            owner_user_id,
            &actor_id,
            &following,
            &hidden,
            &mut timeline,
            &actor_weights,
            &tag_weights,
        )
        .await
        {
            tracing::warn!(
                owner = owner_user_id,
                error = %format!("{e:#}"),
                "native home recommendations skipped"
            );
        }
        stages.mark("recs");
        if downranking_on {
            if let Err(e) = apply_toxicity_downrank(&db, owner_user_id, &mut timeline).await {
                tracing::warn!(
                    owner = owner_user_id,
                    error = %format!("{e:#}"),
                    "native home toxicity downrank skipped"
                );
            }
        }
        apply_favourite_rank(&mut timeline, &actor_weights, &tag_weights, &actor_id);
        if burst_spread_enabled() {
            apply_burst_spread(&mut timeline, &actor_id);
        }
    }

    // Remember which cards are deprioritized before ranking drops the actor.
    let mut deprioritized_ids: HashSet<String> = if deprioritized.is_empty() {
        HashSet::new()
    } else {
        timeline
            .iter()
            .filter(|item| {
                let actor = item.pref_actor.trim().trim_end_matches('/').to_ascii_lowercase();
                !actor.is_empty() && deprioritized.contains(&actor)
            })
            .map(|item| item.id.clone())
            .collect()
    };
    // Score only recommendation rows. No author or text goes in the ranked cache.
    let mut diversity = crate::home_diversity::Candidates::new();
    // After every nudge above: the viewer's own fresh posts go on top.
    let now = chrono::Utc::now().timestamp();
    for item in timeline.iter_mut() {
        if item.source == "recommendation" {
            diversity.insert(item.id.clone(), crate::home_diversity::Keys::new(&item.actor_id, &item.summary));
        }
        if item.kind == "outbox" && item.actor_id.trim_end_matches('/') == actor_id.trim_end_matches('/') {
            item.sort = own_post_sort(item.sort, now, algorithm_on);
        }
    }
    let mut ranked = rank_from_timeline_capped(timeline, None);
    stages.mark("rank");

    let mut bsky_coverage = CapCoverage::default();
    let mut bsky =
        fetch_bsky_keys(&db, owner_user_id, own_did.as_deref(), &mut bsky_coverage).await?;
    if !followed_tags.is_empty() {
        let mut existing: HashSet<String> = bsky.iter().map(|row| row.uri.clone()).collect();
        for row in fetch_bsky_followed_tag_keys(
            &db,
            owner_user_id,
            own_did.as_deref(),
            &followed_tags,
        )
        .await?
        {
            if existing.insert(row.uri.clone()) {
                bsky.push(row);
            }
        }
    }
    stages.mark("bsky_keys");
    let uris: Vec<String> = bsky.iter().map(|row| row.uri.clone()).collect();
    let mirrors = crate::home_bsky_mirrors::flags(&db, &uris).await?;
    bsky.retain(|row| !mirrors.get(&row.uri).map(|flag| flag.mirror || flag.note_id.is_some()).unwrap_or(false));
    stages.mark("bsky");
    // Algorithm-off leaves both maps empty, so this keeps indexed_at order.
    stamp_bsky_sort(&mut bsky, &actor_weights, &tag_weights);
    // Bluesky gets the same treatment as fediverse posts above: Deprioritize,
    // recommendations and the toxicity downrank.
    apply_bsky_deprioritized(&mut bsky, &deprioritized);
    // Live fan-out only knows a Bluesky author's DID, while the menu saves the
    // handle profile URL. Publish the DID forms too so new posts stay down.
    let mut weight_deprioritized = deprioritized.clone();
    for key in &bsky {
        if bsky_author_keys(key).iter().any(|k| deprioritized.contains(k)) {
            deprioritized_ids.insert(key.uri.clone());
            weight_deprioritized.extend(bsky_author_keys(key));
        }
    }
    if algorithm_on {
        let existing: HashSet<String> = bsky.iter().map(|row| row.uri.clone()).collect();
        let feed_picks = load_bsky_feed_picks(cfg, owner_user_id).await;
        match fetch_bsky_recommendation_keys(
            &db,
            owner_user_id,
            own_did.as_deref(),
            &hidden,
            &deprioritized,
            &actor_weights,
            &tag_weights,
            &feed_picks,
        )
        .await
        {
            Ok(recs) => {
                let uris: Vec<String> = recs.iter().map(|row| row.uri.clone()).collect();
                let mirrors = crate::home_bsky_mirrors::flags(&db, &uris).await?;
                bsky.extend(recs.into_iter().filter(|row| {
                    !existing.contains(&row.uri)
                        && !mirrors.get(&row.uri).map(|flag| flag.mirror || flag.note_id.is_some()).unwrap_or(false)
                }));
            }
            Err(e) => tracing::warn!(
                owner = owner_user_id,
                error = %format!("{e:#}"),
                "native home bluesky recommendations skipped"
            ),
        }
        if downranking_on {
            if let Err(e) = apply_bsky_toxicity_downrank(&db, owner_user_id, &mut bsky).await {
                tracing::warn!(
                    owner = owner_user_id,
                    error = %format!("{e:#}"),
                    "native home bluesky toxicity downrank skipped"
                );
            }
        }
    }
    stages.mark("bsky_recs");
    if algorithm_on && burst_spread_enabled() {
        apply_bsky_burst_spread(&mut bsky, own_did.as_deref());
    }
    bsky.sort_by(|a, b| b.sort.cmp(&a.sort).then(b.indexed_at.cmp(&a.indexed_at)));
    collapse_repeated_external_posts(&mut bsky);
    // Wafrn-style dual-publish from an account the owner follows on the
    // fediverse: the ActivityPub copy is the one Home keeps. Fan-out already
    // skips these; without this a rebuild re-added the Bluesky copy whenever
    // it was indexed before the fediverse copy arrived, and both showed.
    let twin_rows: Vec<(String, String, String)> = bsky
        .iter()
        .filter(|key| !key.fedi.is_empty())
        .map(|key| (key.uri.clone(), key.author_did.clone(), key.fedi.clone()))
        .collect();
    if !twin_rows.is_empty() {
        match crate::wafrn_crosspost::followed_twin_uris(&db, &following, &twin_rows).await {
            Ok(twins) if !twins.is_empty() => bsky.retain(|key| !twins.contains(&key.uri)),
            Ok(_) => {}
            Err(e) => tracing::warn!(
                owner = owner_user_id,
                error = %format!("{e:#}"),
                "native home wafrn twin skip failed"
            ),
        }
    }
    for key in bsky.iter().filter(|key| key.recommended) {
        diversity.insert(key.uri.clone(), crate::home_diversity::Keys::new(&key.author_did, &key.text));
    }
    ranked = merge_bsky_ranked(ranked, &bsky, &hidden);
    stages.mark("bsky_merge");
    // Opt-in Nostr follows (Settings > Profile npub link). Read-only notes,
    // placed by post time like unweighted Bluesky posts.
    let muted_phrases = load_muted_phrases(&db, owner_user_id).await;
    match crate::nostr::home::fetch_keys(&db, owner_user_id, |text: &str| text_matches_muted(text, &muted_phrases)).await {
        Ok(mut keys) => {
            // Same ranking help Bluesky gets: author affinity from the
            // owner's Nostr likes and reposts, then burst spread.
            if algorithm_on {
                let weights = load_nostr_actor_weights(&db, owner_user_id).await;
                stamp_nostr_affinity(&mut keys, &weights, chrono::Utc::now().timestamp());
            }
            if algorithm_on && downranking_on {
                if let Err(e) = apply_nostr_toxicity_downrank(&db, owner_user_id, &mut keys).await {
                    tracing::warn!(
                        owner = owner_user_id,
                        error = %format!("{e:#}"),
                        "native home nostr toxicity downrank skipped"
                    );
                }
            }
            if algorithm_on && burst_spread_enabled() {
                let own = load_own_nostr_pubkey(&db, owner_user_id).await;
                apply_nostr_burst_spread(&mut keys, own.as_deref());
            }
            keys.sort_by_key(|k| std::cmp::Reverse(k.sort));
            ranked = crate::nostr::home::merge_ranked(ranked, &keys);
        }
        Err(e) => tracing::warn!(
            owner = owner_user_id,
            error = %format!("{e:#}"),
            "native home nostr merge skipped"
        ),
    }
    stages.mark("nostr");
    // VAAK boosts and quotes of Nostr notes by accounts the owner follows
    // (and the owner's own), like RSS boosts but on Home too.
    match crate::nostr::share::home_boost_keys(&db, owner_user_id, true, i64::MAX, 120).await {
        Ok(keys) => ranked = crate::nostr::share::merge_home_boosts(ranked, &keys),
        Err(e) => tracing::warn!(
            owner = owner_user_id,
            error = %format!("{e:#}"),
            "native home nostr boosts skipped"
        ),
    }
    if let Err(e) = collapse_bridgy_twins(&db, &mut ranked).await {
        tracing::warn!(
            owner = owner_user_id,
            error = %format!("{e:#}"),
            "native home bridgy twin collapse skipped"
        );
    }

    stages.mark("twins");
    // Stop the head where every follow is still complete; older pages take
    // over from there in time order.
    let horizon = home_head_horizon(
        &[fedi_coverage.boundary(), bsky_coverage.boundary()],
        chrono::Utc::now().timestamp(),
    );
    if let Some(horizon) = horizon {
        trim_ranked_below(&mut ranked, horizon);
    }
    ranked = cap_deprioritized(ranked, &deprioritized_ids);

    // Claude: shadow only compares budgets. Both modes reuse this single
    // moderated candidate pass, network split, dedup and diversity filter.
    let mut discovery_added = 0usize;
    let now = chrono::Utc::now().timestamp();
    let discovery = algorithm_on.then(|| {
        crate::home_discovery::adaptive::Plan::load(owner_user_id, &ranked, now)
    });
    if let Some(want) = discovery.as_ref().map(|plan| plan.want).filter(|n| *n > 0) {
        let since = crate::home_discovery::window_start(horizon, now);
        let bsky_follows = crate::timeline_older::followed_bsky_dids(&db, owner_user_id).await;
        let viewer = crate::home_discovery::Viewer {
            head: crate::home_discovery::head_keys(&ranked),
            following: crate::home_discovery::following_set(&following, &bsky_follows),
            self_actor: &actor_id,
            own_did: own_did.as_deref(),
            hidden: &hidden,
            deprioritized: &deprioritized,
            muted: &muted_phrases,
        };
        // Ask each side for the whole target so one can cover the other.
        let fedi = crate::home_discovery::fediverse(&db, &viewer, since, want, parse_ts, text_matches_muted)
            .await
            .unwrap_or_else(|e| {
                tracing::warn!(owner = owner_user_id, error = %format!("{e:#}"), "native home discovery fediverse skipped");
                Vec::new()
            });
        let bsky_picks = crate::home_discovery::bluesky(
            &db, &viewer, since, want, parse_ts, text_matches_muted, bsky_author_hidden,
        )
        .await
        .unwrap_or_else(|e| {
            tracing::warn!(owner = owner_user_id, error = %format!("{e:#}"), "native home discovery bluesky skipped");
            Vec::new()
        });
        let selected = crate::home_discovery::select(want, viewer.head, fedi, bsky_picks);
        for pick in &selected {
            if let Some(id) = pick.row["id"].as_str() {
                diversity.insert(id.to_owned(), crate::home_diversity::Keys::new(&pick.author, &pick.text));
            }
        }
        let (merged, added) = crate::home_discovery::merge_selected(ranked, selected);
        ranked = merged;
        discovery_added = added;
    }
    stages.mark("discovery");

    if algorithm_on {
        match fetch_rss_keys(&db, owner_user_id, 32).await {
            Ok(rss) => ranked = queue_rss_after_first_page(ranked, &rss, 5),
            Err(e) => tracing::warn!(
                owner = owner_user_id,
                error = %format!("{e:#}"),
                "native home rss merge skipped"
            ),
        }
    }
    stages.mark("rss");
    let diversity_skipped = crate::home_diversity::apply(&mut ranked, &diversity);
    if ranked.len() > HOME_MAX_TIMELINE {
        ranked.truncate(HOME_MAX_TIMELINE);
    }

    stages.mark("diversity");
    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    if let Err(e) = write_home_rank_weights(
        &mut redis,
        owner_user_id,
        algorithm_on,
        algorithm_on && downranking_on,
        &actor_weights,
        &tag_weights,
        &weight_deprioritized,
    )
    .await
    {
        tracing::warn!(
            owner = owner_user_id,
            error = %format!("{e:#}"),
            "native home rank-weight cache skipped"
        );
    }

    if ranked.is_empty() {
        // Parity with Local/Federated: empty accounts skip without PHP fallback.
        let ms = started.elapsed().as_millis();
        return Ok(format!(
            "owner={owner_user_id} view=home key={logical} ranked=0 ms={ms} source=vaak-worker-native skipped=empty algo={} downrank={}",
            if algorithm_on { "on" } else { "off" },
            if downranking_on { "on" } else { "off" },
        ));
    }

    write_ranked_cache(
        &mut redis,
        owner_user_id,
        &logical,
        &ranked,
        "vaak-worker-native",
    )
    .await?;

    stages.mark("write");
    let hydrate = maybe_spawn_home_hydrate_warm(&mut redis, cfg, owner_user_id).await;

    let ms = started.elapsed().as_millis();
    let counts = source_counts(&ranked);
    let trial = discovery.map(|plan| plan.report(&ranked)).unwrap_or_default();
    Ok(format!(
        "owner={owner_user_id} view=home key={logical} ranked={} ms={ms} source=vaak-worker-native algo={} downrank={} counts={counts} discovery={discovery_added}{trial} diversity_skipped={diversity_skipped} {hydrate} stages={}",
        ranked.len(),
        if algorithm_on { "on" } else { "off" },
        if downranking_on { "on" } else { "off" },
        stages.summary(),
    ))
}

/// Native Local ranked rebuild (instance outbox + boosts).
pub async fn warm_local_native(cfg: &Config, owner_user_id: i64) -> Result<String> {
    let started = Instant::now();
    let db = crate::db::connect(&cfg.database_url).await?;
    // Touch owner so we fail fast on missing users (parity with PHP bind).
    let _ = load_owner(&db, owner_user_id).await?;
    let logical = cache_key_local(owner_user_id);
    let timeline = fetch_local_timeline(&db).await?;
    let ranked = rank_from_timeline(timeline);
    if ranked.is_empty() {
        // PHP lean warm returns without writing — do not fall back to PHP.
        let ms = started.elapsed().as_millis();
        return Ok(format!(
            "owner={owner_user_id} view=local key={logical} ranked=0 ms={ms} source=vaak-worker-native skipped=empty"
        ));
    }
    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    write_ranked_cache(
        &mut redis,
        owner_user_id,
        &logical,
        &ranked,
        "vaak-worker-native",
    )
    .await?;
    let hydrate =
        home_hydrate_ranked::maybe_warm_after_ranked_view(&mut redis, cfg, owner_user_id, "local")
            .await;
    let ms = started.elapsed().as_millis();
    let counts = source_counts(&ranked);
    Ok(format!(
        "owner={owner_user_id} view=local key={logical} ranked={} ms={ms} source=vaak-worker-native counts={counts} {hydrate}",
        ranked.len()
    ))
}

/// Native Federated ranked rebuild (firehose events + mute/block filter).
pub async fn warm_feed_native(cfg: &Config, owner_user_id: i64) -> Result<String> {
    let started = Instant::now();
    let db = crate::db::connect(&cfg.database_url).await?;
    let (actor_id, _) = load_owner(&db, owner_user_id).await?;
    let following = load_following_actor_ids(&db, &actor_id).await?;
    let logical = cache_key_feed(owner_user_id, &following);
    let hidden = hidden::load_timeline_hidden_sets(&db, owner_user_id).await?;
    let timeline = fetch_federated_events(&db, &hidden).await?;
    let mut ranked = rank_from_timeline(timeline);
    // PHP Federated collapsed native + Bridgy Fed copies of one post.
    if let Err(e) = collapse_bridgy_twins(&db, &mut ranked).await {
        tracing::warn!(
            owner = owner_user_id,
            error = %format!("{e:#}"),
            "native federated bridgy twin collapse skipped"
        );
    }
    if ranked.is_empty() {
        let ms = started.elapsed().as_millis();
        return Ok(format!(
            "owner={owner_user_id} view=feed key={logical} ranked=0 ms={ms} source=vaak-worker-native skipped=empty"
        ));
    }
    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    write_ranked_cache(
        &mut redis,
        owner_user_id,
        &logical,
        &ranked,
        "vaak-worker-native",
    )
    .await?;
    let hydrate =
        home_hydrate_ranked::maybe_warm_after_ranked_view(&mut redis, cfg, owner_user_id, "feed")
            .await;
    let ms = started.elapsed().as_millis();
    let counts = source_counts(&ranked);
    Ok(format!(
        "owner={owner_user_id} view=feed key={logical} ranked={} ms={ms} source=vaak-worker-native counts={counts} {hydrate}",
        ranked.len()
    ))
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct TableTicks {
    ins: i64,
    upd: i64,
    del: i64,
}

#[derive(Clone, Debug, PartialEq, Eq)]
struct OwnerWarmMark {
    /// Newest timeline event id from this owner or someone they follow.
    follow_event_id: i64,
    /// `max(published):count` of this owner's own outbox notes.
    own_post_stamp: String,
    /// Followed tags, or fewer than the Home floor of fresh follow posts.
    /// Public events outside the follow graph can change that Home.
    global_events_relevant: bool,
}

#[derive(Clone, Debug, PartialEq, Eq)]
struct WarmInputs {
    stats_readable: bool,
    /// Newest event id. Federated uses it. Home uses it only when
    /// [`OwnerWarmMark::global_events_relevant`] is set.
    feed_event_id: i64,
    tables: BTreeMap<String, TableTicks>,
    owners: BTreeMap<i64, OwnerWarmMark>,
}

/// Home mixes the public floor until a follow graph has this many recent posts,
/// and followed tags read the public window. Either one makes a remote event
/// relevant to that owner.
fn home_global_events_relevant(fresh_follow_events: i64, followed_tags: bool) -> bool {
    followed_tags || fresh_follow_events < HOME_FLOOR_MIN_FRESH as i64
}

fn observation_actor_keys(self_actor: &str, following: &[String]) -> Vec<String> {
    let mut keys = Vec::new();
    let mut seen = HashSet::new();
    let mut push = |raw: &str| {
        let trimmed = raw.trim().trim_end_matches('/').to_string();
        if trimmed.is_empty() {
            return;
        }
        if seen.insert(trimmed.clone()) {
            keys.push(trimmed.clone());
        }
        let slashed = format!("{trimmed}/");
        if seen.insert(slashed.clone()) {
            keys.push(slashed);
        }
    };
    push(self_actor);
    for actor in ap_following_for_events(following) {
        push(&actor);
    }
    keys
}

struct StoredWarm {
    token: String,
    logical: Option<String>,
    built_at: std::time::Instant,
}

/// Home inputs that change every minute whether or not this owner's Home
/// would: Jetstream writes every observed Bluesky post, the Nostr relay
/// archives every event, sessions refresh tokens, RSS polls rewrite items.
/// New posts from followed Bluesky accounts already reach Home through the
/// live `home_bsky` fan-out, so a change here only forces a rebuild once
/// [`HOME_CHURN_MIN_SECS`] have passed since the last one. Every other
/// input (follows, blocks, mutes, own posts, favourites) still rebuilds on
/// the next tick.
const HOME_CHURN_TABLES: &[&str] = &[
    "bsky_posts",
    "bsky_post_observations",
    "bsky_post_links",
    "bsky_sessions",
    "nostr_events",
    "rss_items",
    "masto_statuses",
];
const HOME_CHURN_MIN_SECS: u64 = 300;
/// Separates the exact part of a warm token from its churn part.
const CHURN_SEP: &str = "|churn:";

fn view_input_tables(view: &str) -> &'static [&'static str] {
    match view {
        "local" => &["outbox_notes", "masto_reblogs"],
        "feed" => &[
            "events",
            "following",
            "ap_mutes",
            "ap_user_blocks",
            "ap_blocks",
            "ap_muted_words",
            "bsky_hide_dids",
        ],
        "home" => &[
            "events",
            "following",
            "outbox_notes",
            "actor_profile",
            "ap_users",
            "ap_mutes",
            "ap_user_blocks",
            "ap_blocks",
            "ap_muted_words",
            "bsky_hide_dids",
            "masto_followed_tags",
            "ap_deprioritized_actors",
            "masto_favourites",
            "ap_user_signals",
            "bsky_posts",
            "bsky_graph_sync",
            "bsky_post_links",
            "bsky_post_observations",
            "bsky_crossposts",
            "bsky_sessions",
            "rss_items",
            "rss_feeds",
            "nostr_links",
            "nostr_follows",
            "nostr_events",
            "ap_home_downrank_terms",
            "ap_home_suppression",
            "masto_statuses",
            "followers",
        ],
        _ => &[],
    }
}

fn view_required_tables(view: &str) -> &'static [&'static str] {
    match view {
        "home" | "feed" => &["events"],
        "local" => &["outbox_notes", "masto_reblogs"],
        _ => &[],
    }
}

fn all_warm_tables() -> Vec<String> {
    let mut names = Vec::new();
    for view in ["home", "local", "feed"] {
        for name in view_input_tables(view) {
            if !names.iter().any(|have: &String| have == name) {
                names.push((*name).to_string());
            }
        }
    }
    names.sort();
    names
}

fn events_token_part(view: &str, inputs: &WarmInputs, global_events_relevant: bool) -> Option<String> {
    let ticks = inputs.tables.get("events")?;
    if view == "home" && !global_events_relevant {
        // Inserts of other people's events move n_tup_ins and the global max
        // id. Edits and deletes are rarer and can change a followed row
        // without a new id, so they still invalidate Home.
        return Some(format!("events_maint={}:{}", ticks.upd, ticks.del));
    }
    Some(format!(
        "events={}:{}:{}",
        ticks.ins, ticks.upd, ticks.del
    ))
}

/// Stable fingerprint of the rows a view reads. None means "do not skip".
fn view_warm_token(view: &str, inputs: &WarmInputs, owner: i64, hour_bucket: i64) -> Option<String> {
    if !inputs.stats_readable || view_input_tables(view).is_empty() {
        return None;
    }
    if view_required_tables(view)
        .iter()
        .any(|name| !inputs.tables.contains_key(*name))
    {
        return None;
    }
    let mut parts = Vec::new();
    let mut home_global = false;
    if view == "home" {
        let mark = inputs.owners.get(&owner)?;
        home_global = mark.global_events_relevant;
        parts.push(format!("follow_events={}", mark.follow_event_id));
        parts.push(format!("own_posts={}", mark.own_post_stamp));
        if home_global {
            parts.push(format!("feed_events={}", inputs.feed_event_id));
        }
        // Home ranking and the federated floor depend on the clock. An hour
        // bucket keeps that freshness without rebuilding every idle minute.
        parts.push(format!("hour={hour_bucket}"));
    }
    if view == "feed" {
        parts.push(format!("feed_events={}", inputs.feed_event_id));
    }
    if view == "home" || view == "feed" {
        parts.push(events_token_part(view, inputs, home_global)?);
    }
    let mut churn = Vec::new();
    for name in view_input_tables(view) {
        if *name == "events" {
            continue;
        }
        let part = match inputs.tables.get(*name) {
            Some(ticks) => format!("{name}={}:{}:{}", ticks.ins, ticks.upd, ticks.del),
            None => format!("{name}=-"),
        };
        if view == "home" && HOME_CHURN_TABLES.contains(name) {
            churn.push(part);
        } else {
            parts.push(part);
        }
    }
    let mut token = parts.join(";");
    if !churn.is_empty() {
        token.push_str(CHURN_SEP);
        token.push_str(&churn.join(";"));
    }
    Some(token)
}

fn warm_should_skip(previous: Option<&str>, token: Option<&str>) -> bool {
    match (previous, token) {
        (Some(prev), Some(next)) => !prev.is_empty() && prev == next,
        _ => false,
    }
}

/// Like [`warm_should_skip`], but a token whose only change is in its churn
/// part still skips until the last build is [`HOME_CHURN_MIN_SECS`] old.
fn warm_should_skip_aged(previous: Option<&str>, token: Option<&str>, built_secs_ago: u64) -> bool {
    if warm_should_skip(previous, token) {
        return true;
    }
    let (Some(prev), Some(next)) = (previous, token) else { return false };
    if prev.is_empty() || built_secs_ago >= HOME_CHURN_MIN_SECS {
        return false;
    }
    match (prev.split_once(CHURN_SEP), next.split_once(CHURN_SEP)) {
        (Some((prev_exact, _)), Some((next_exact, _))) => prev_exact == next_exact,
        _ => false,
    }
}

fn summary_field(line: &str, name: &str) -> Option<String> {
    let prefix = format!("{name}=");
    line.split_whitespace()
        .find_map(|part| part.strip_prefix(&prefix).map(str::to_string))
}

fn warm_line_logical(line: &str) -> Option<String> {
    if line.contains("skipped=") {
        return None;
    }
    let logical = summary_field(line, "key")?;
    if logical.is_empty() { None } else { Some(logical) }
}

async fn load_warm_inputs(db: &Client) -> Result<WarmInputs> {
    let names = all_warm_tables();
    let rows = db
        .query(
            "SELECT relname, COALESCE(n_tup_ins, 0), COALESCE(n_tup_upd, 0), COALESCE(n_tup_del, 0)
             FROM pg_stat_user_tables
             WHERE schemaname = current_schema() AND relname = ANY($1::text[])",
            &[&names],
        )
        .await
        .context("ranked-warm change stats")?;
    let mut tables = BTreeMap::new();
    for row in rows {
        let name: String = row.get(0);
        tables.insert(
            name,
            TableTicks {
                ins: row.get(1),
                upd: row.get(2),
                del: row.get(3),
            },
        );
    }
    let feed_event_id: i64 = db
        .query_one("SELECT COALESCE(MAX(id), 0) FROM events", &[])
        .await
        .context("ranked-warm events watermark")?
        .get(0);
    Ok(WarmInputs {
        stats_readable: !tables.is_empty(),
        feed_event_id,
        tables,
        owners: BTreeMap::new(),
    })
}

async fn load_one_owner_mark(db: &Client, owner: i64) -> Result<OwnerWarmMark> {
    let (actor_id, _) = load_owner(db, owner).await?;
    let following = load_following_actor_ids(db, &actor_id).await?;
    let keys = observation_actor_keys(&actor_id, &following);
    let follow_event_id: i64 = if keys.is_empty() {
        0
    } else {
        db.query_one(
            "SELECT COALESCE(MAX(id), 0) FROM events
             WHERE actor_id = ANY($1::text[])
               AND type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
               AND action_taken = ANY(ARRAY['log','local_observe'])",
            &[&keys],
        )
        .await
        .context("ranked-warm follow watermark")?
        .get(0)
    };
    let cutoff = (chrono::Utc::now() - chrono::Duration::seconds(HOME_FLOOR_FRESH_SECS)).to_rfc3339();
    let fresh_limit = HOME_FLOOR_MIN_FRESH as i64;
    let fresh_follow_events: i64 = if keys.is_empty() {
        0
    } else {
        db.query_one(
            "SELECT COUNT(*) FROM (
                SELECT 1 FROM events
                WHERE actor_id = ANY($1::text[])
                  AND type = ANY(ARRAY['Create','Announce','Quote','QuotePost'])
                  AND action_taken = ANY(ARRAY['log','local_observe'])
                  AND created_at >= $2
                LIMIT $3
            ) fresh",
            &[&keys, &cutoff, &fresh_limit],
        )
        .await
        .context("ranked-warm fresh follow count")?
        .get(0)
    };
    let note_prefix = format!("{}/notes/", actor_id.trim_end_matches('/'));
    let own = db
        .query_one(
            "SELECT COALESCE(MAX(published), ''), COUNT(*) FROM outbox_notes WHERE id ^@ $1",
            &[&note_prefix],
        )
        .await
        .context("ranked-warm own posts watermark")?;
    let published: String = own.get(0);
    let count: i64 = own.get(1);
    let followed_tags = match db
        .query_one(
            "SELECT COUNT(*) FROM masto_followed_tags WHERE owner_user_id = $1",
            &[&owner],
        )
        .await
    {
        Ok(row) => row.get::<_, i64>(0) > 0,
        // Unknown tags can still change Home. Keep the public watermark.
        Err(_) => true,
    };
    Ok(OwnerWarmMark {
        follow_event_id,
        own_post_stamp: format!("{published}:{count}"),
        global_events_relevant: home_global_events_relevant(fresh_follow_events, followed_tags),
    })
}

async fn load_owner_marks(db: &Client, owners: &[i64]) -> BTreeMap<i64, OwnerWarmMark> {
    let mut out = BTreeMap::new();
    for &owner in owners {
        if owner < 1 {
            continue;
        }
        match load_one_owner_mark(db, owner).await {
            Ok(mark) => {
                out.insert(owner, mark);
            }
            Err(e) => tracing::debug!(owner, error = %e, "ranked-warm owner watermark skipped"),
        }
    }
    out
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum WarmKeyKind {
    /// Missing ranked JSON means the timeline aged out and must be rebuilt.
    Ranked,
    /// Owner index and rank weights. A miss does not force a rebuild.
    Optional,
    /// Hydrate envelopes are written asynchronously after the ranked key.
    /// A miss should spawn that fill again, not rebuild the ranked timeline.
    Hydrate,
}

struct WarmTouch {
    rebuild_ranked: bool,
    hydrate_missing: bool,
}

fn warm_touch_outcome(results: impl IntoIterator<Item = (WarmKeyKind, i64)>) -> WarmTouch {
    let mut outcome = WarmTouch {
        rebuild_ranked: false,
        hydrate_missing: false,
    };
    for (kind, existed) in results {
        if existed > 0 {
            continue;
        }
        match kind {
            WarmKeyKind::Ranked => outcome.rebuild_ranked = true,
            WarmKeyKind::Optional => {}
            WarmKeyKind::Hydrate => outcome.hydrate_missing = true,
        }
    }
    outcome
}

/// (redis key, ttl seconds, how a miss is handled).
fn warm_cache_keys(epoch: &str, view: &str, owner: i64, logical: &str) -> Vec<(String, u64, WarmKeyKind)> {
    let mut keys = vec![
        (ranked_redis_key(epoch, logical), HOME_TTL_SECS, WarmKeyKind::Ranked),
        (owner_index_key(owner), HOME_TTL_SECS, WarmKeyKind::Optional),
    ];
    if view == "home" {
        keys.push((home_rank_weights_key(owner), HOME_TTL_SECS, WarmKeyKind::Optional));
    }
    let hydrate = match view {
        "local" | "feed" => env_flag_default_true("VAAK_PUBLIC_HYDRATE_WARM"),
        _ => env_flag_default_true("VAAK_HOME_HYDRATE_WARM"),
    };
    if hydrate {
        for limit in crate::home_hydrate_ranked::DEFAULT_LIMITS {
            keys.push((
                crate::timeline::timeline_hydrate_redis_key(view, owner, limit, None),
                crate::home_hydrate_ranked::HOME_HYDRATE_TTL_SECS,
                WarmKeyKind::Hydrate,
            ));
        }
    }
    keys
}

/// Refresh TTLs for a view that did not change.
async fn touch_warm_ttl(
    conn: &mut redis::aio::MultiplexedConnection,
    view: &str,
    owner: i64,
    logical: &str,
) -> Result<WarmTouch> {
    let ranked_epoch = redis_util::generation(conn, redis_util::RANKED_EPOCH_KEY).await?;
    let mut results = Vec::new();
    for (key, ttl, kind) in warm_cache_keys(&ranked_epoch, view, owner, logical) {
        let n: i64 = if kind == WarmKeyKind::Ranked {
            redis_util::ranked_touch(conn, &ranked_epoch, logical, ttl).await?
        } else {
            redis::cmd("EXPIRE")
                .arg(&key)
                .arg(ttl.max(1))
                .query_async(conn)
                .await
                .with_context(|| format!("EXPIRE {key}"))?
        };
        results.push((kind, n));
    }
    Ok(warm_touch_outcome(results))
}

async fn warm_one_view(cfg: &Config, owner_user_id: i64, view: &str) -> Result<String> {
    match view {
        "home" if native_home_enabled() => warm_home_native(cfg, owner_user_id).await,
        "home" => Ok(format!(
            "owner={owner_user_id} view=home skipped=flag-off flag=VAAK_RANKED_NATIVE_HOME"
        )),
        "local" if native_local_feed_enabled() => warm_local_native(cfg, owner_user_id).await,
        "local" => Ok(format!(
            "owner={owner_user_id} view=local skipped=flag-off flag=VAAK_RANKED_NATIVE_LOCAL_FEED"
        )),
        "feed" if native_local_feed_enabled() => warm_feed_native(cfg, owner_user_id).await,
        "feed" => Ok(format!(
            "owner={owner_user_id} view=feed skipped=flag-off flag=VAAK_RANKED_NATIVE_LOCAL_FEED"
        )),
        _ => Ok(String::new()),
    }
}

pub async fn warm_owner(cfg: &Config, owner_user_id: i64, views: &str) -> Result<String> {
    let mut lines = Vec::new();
    for view in parse_views(views) {
        let line = warm_one_view(cfg, owner_user_id, view).await?;
        if !line.is_empty() {
            lines.push(line);
        }
    }
    Ok(lines.join("\n"))
}

pub async fn run_once(cfg: &Config, owner_user_id: i64, views: &str) -> Result<()> {
    let body = warm_owner(cfg, owner_user_id, views).await?;
    println!("{body}");
    Ok(())
}

/// How far back the multi-account loop looks for an existing activity stamp.
/// `0` disables the filter. Unset, blank, or unparseable values use 24 hours.
const DEFAULT_ACTIVE_WINDOW_SECS: i64 = 24 * 3600;
/// Access-token lifetime in `ap_oauth_token_ttl_seconds`. A refresh or browser
/// touch rewrites `expires_at` to now plus this, so the stamp of that write is
/// `expires_at` minus this lifetime. No extra column is updated on token use.
const OAUTH_ACCESS_TTL_SECS: i64 = 90 * 86400;
/// PHP `ap_auth_session_save_path`. Overridable for a relocated session dir.
const DEFAULT_SESSION_DIR: &str = "/var/lib/mkultra/ap/sessions";
const SESSION_READ_MAX: u64 = 256 * 1024;
/// Session clocks a few minutes ahead of this host still count as current.
const SESSION_FUTURE_SLACK_SECS: i64 = 300;

fn parse_active_window_secs(raw: Option<&str>) -> i64 {
    match raw.map(str::trim).filter(|v| !v.is_empty()) {
        Some(v) => v
            .parse::<i64>()
            .ok()
            .filter(|n| *n >= 0)
            .unwrap_or(DEFAULT_ACTIVE_WINDOW_SECS),
        None => DEFAULT_ACTIVE_WINDOW_SECS,
    }
}

fn ranked_warm_active_window_secs() -> i64 {
    parse_active_window_secs(
        std::env::var("VAAK_RANKED_WARM_ACTIVE_SECS")
            .ok()
            .as_deref(),
    )
}

fn unix_to_rfc3339(unix: i64) -> String {
    chrono::DateTime::<chrono::Utc>::from_timestamp(unix.max(0), 0)
        .map(|stamp| stamp.to_rfc3339())
        .unwrap_or_else(|| "1970-01-01T00:00:00+00:00".to_string())
}

fn token_expires_cutoff_unix(now: i64, window_secs: i64) -> i64 {
    now.saturating_sub(window_secs)
        .saturating_add(OAUTH_ACCESS_TTL_SECS)
}

/// Keep `owners` order. A database hit or a live web session is enough.
fn retain_ranked_warm_owners(
    owners: &[i64],
    db_active: &HashSet<i64>,
    session_active: &HashSet<i64>,
) -> Vec<i64> {
    owners
        .iter()
        .copied()
        .filter(|id| db_active.contains(id) || session_active.contains(id))
        .collect()
}

fn skip_php_serialized(body: &[u8], i: usize) -> Option<usize> {
    if body.get(i..i + 2) == Some(b"N;") {
        return Some(i + 2);
    }
    if body.get(i..i + 2) == Some(b"b:") {
        return Some(i + 4);
    }
    if body.get(i..i + 2) == Some(b"i:") || body.get(i..i + 2) == Some(b"d:") {
        let semi = body[i + 2..].iter().position(|byte| *byte == b';')?;
        return Some(i + 2 + semi + 1);
    }
    if body.get(i..i + 2) == Some(b"s:") {
        let rest = &body[i + 2..];
        let colon = rest.iter().position(|byte| *byte == b':')?;
        let len: usize = std::str::from_utf8(&rest[..colon]).ok()?.parse().ok()?;
        let quote = i + 2 + colon + 1;
        if body.get(quote) != Some(&b'"') {
            return None;
        }
        let end = quote + 1 + len;
        if body.get(end) != Some(&b'"') || body.get(end + 1) != Some(&b';') {
            return None;
        }
        return Some(end + 2);
    }
    if body.get(i..i + 2) == Some(b"a:") {
        let rest = &body[i + 2..];
        let colon = rest.iter().position(|byte| *byte == b':')?;
        let count: usize = std::str::from_utf8(&rest[..colon]).ok()?.parse().ok()?;
        let mut next = i + 2 + colon + 1;
        if body.get(next) != Some(&b'{') {
            return None;
        }
        next += 1;
        for _ in 0..count {
            next = skip_php_serialized(body, next)?;
            next = skip_php_serialized(body, next)?;
        }
        if body.get(next) != Some(&b'}') {
            return None;
        }
        return Some(next + 1);
    }
    None
}

/// Integer fields from a PHP session file (`key|i:N;...`). String and array
/// values are skipped by their declared length so a copied stamp inside a
/// string cannot become a user id.
fn php_session_ints(body: &[u8]) -> HashMap<String, i64> {
    let mut out = HashMap::new();
    let mut i = 0;
    while i < body.len() {
        let Some(bar) = body[i..].iter().position(|byte| *byte == b'|') else {
            break;
        };
        let key = String::from_utf8_lossy(&body[i..i + bar]).into_owned();
        let value = i + bar + 1;
        if body.get(value..value + 2) == Some(b"i:") {
            if let Some(semi) = body[value + 2..].iter().position(|byte| *byte == b';') {
                if let Ok(number) = std::str::from_utf8(&body[value + 2..value + 2 + semi])
                    .unwrap_or("")
                    .parse::<i64>()
                {
                    out.insert(key, number);
                }
            }
        }
        i = match skip_php_serialized(body, value) {
            Some(next) => next,
            None => break,
        };
    }
    out
}

fn session_active_owner_ids(dir: &std::path::Path, now: i64, window_secs: i64) -> HashSet<i64> {
    let mut active = HashSet::new();
    if window_secs <= 0 {
        return active;
    }
    let Ok(entries) = std::fs::read_dir(dir) else {
        return active;
    };
    let cutoff = now.saturating_sub(window_secs);
    let latest = now.saturating_add(SESSION_FUTURE_SLACK_SECS);
    for entry in entries.flatten() {
        let Some(name) = entry.file_name().to_str().map(str::to_string) else {
            continue;
        };
        if !name.starts_with("sess_") {
            continue;
        }
        let Ok(meta) = entry.metadata() else {
            continue;
        };
        if !meta.is_file() || meta.len() > SESSION_READ_MAX {
            continue;
        }
        // The session file is rewritten when `_vaak_last_seen` is. Skip files
        // the filesystem has not touched inside the window.
        if let Some(modified) = meta.modified().ok().and_then(|stamp| {
            stamp
                .duration_since(std::time::UNIX_EPOCH)
                .ok()
                .map(|d| d.as_secs() as i64)
        }) {
            if modified < cutoff.saturating_sub(SESSION_FUTURE_SLACK_SECS) || modified > latest {
                continue;
            }
        }
        let Ok(bytes) = std::fs::read(entry.path()) else {
            continue;
        };
        let fields = php_session_ints(&bytes);
        let (Some(&user), Some(&seen)) =
            (fields.get("vaak_user_id"), fields.get("_vaak_last_seen"))
        else {
            continue;
        };
        if user > 0 && seen >= cutoff && seen <= latest {
            active.insert(user);
        }
    }
    active
}

fn session_dir() -> std::path::PathBuf {
    std::path::PathBuf::from(
        std::env::var("VAAK_AUTH_SESSION_PATH").unwrap_or_else(|_| DEFAULT_SESSION_DIR.to_string()),
    )
}

/// Accounts in `owners` with a recent Home/API/post/session stamp.
/// Reads only. `window_secs == 0` returns `owners` unchanged.
pub(crate) async fn filter_ranked_warm_owners(
    db: &Client,
    owners: &[i64],
    window_secs: i64,
) -> Result<Vec<i64>> {
    if window_secs == 0 || owners.is_empty() {
        return Ok(owners.to_vec());
    }
    let now = chrono::Utc::now().timestamp();
    let cutoff = unix_to_rfc3339(now.saturating_sub(window_secs));
    let expires_cutoff = unix_to_rfc3339(token_expires_cutoff_unix(now, window_secs));
    let ids = owners.to_vec();
    let rows = db
        .query(
            "SELECT u.id::bigint
             FROM ap_users u
             WHERE u.disabled_at IS NULL
               AND u.id::bigint = ANY($1::bigint[])
               AND (
                 EXISTS (
                   SELECT 1 FROM ap_user_signals s
                   WHERE s.owner_user_id::bigint = u.id::bigint
                     AND s.created_at >= $2
                 )
                 OR EXISTS (
                   SELECT 1 FROM outbox_notes n
                   WHERE n.published >= $2
                     AND n.id ^@ (rtrim(u.actor_id, '/') || '/notes/')
                 )
                 OR EXISTS (
                   SELECT 1 FROM oauth_tokens t
                   WHERE t.user_id::bigint = u.id::bigint
                     AND t.revoked_at IS NULL
                     AND (
                       t.created_at >= $2
                       OR (t.expires_at IS NOT NULL AND t.expires_at >= $3)
                     )
                 )
               )
             ORDER BY u.id::bigint ASC",
            &[&ids, &cutoff, &expires_cutoff],
        )
        .await
        .context("ranked-warm activity")?;
    let db_active: HashSet<i64> = rows.iter().map(|row| row.get(0)).collect();
    let session_active = session_active_owner_ids(&session_dir(), now, window_secs);
    Ok(retain_ranked_warm_owners(
        owners,
        &db_active,
        &session_active,
    ))
}

enum MarkerOutcome {
    Skip {
        reason: &'static str,
    },
    Rebuild {
        reason: &'static str,
        marker: Option<String>,
    },
}

/// Input-marker skip. A failed read rebuilds and does not store a fingerprint.
async fn apply_input_marker(
    cfg: &Config,
    db: Option<&Client>,
    redis: &mut Option<redis::aio::MultiplexedConnection>,
    shared: Option<&crate::ranked_warm_marker::SharedInputs>,
    owner: i64,
    view: &str,
    max_age: u64,
    min_rebuild: u64,
) -> MarkerOutcome {
    use crate::ranked_warm_marker::{
        age_secs, changed_components, decide, load_view_marker, marker_ttl_secs, parse_stored,
        redis_key, MarkerDecision,
    };
    let (Some(db), Some(shared)) = (db, shared) else {
        return MarkerOutcome::Rebuild {
            reason: "unavailable",
            marker: None,
        };
    };
    if redis.is_none() {
        *redis = redis_util::connect(&cfg.redis_url).await.ok();
    }
    if redis.is_none() {
        return MarkerOutcome::Rebuild {
            reason: "unavailable",
            marker: None,
        };
    }
    let marker = load_view_marker(db, redis.as_mut(), owner, view, shared)
        .await
        .ok();
    let stored = match redis.as_mut() {
        Some(conn) => redis_util::json_get(conn, &redis_key(owner, view))
            .await
            .ok()
            .flatten()
            .and_then(|value| parse_stored(&value)),
        None => None,
    };
    let now = chrono::Utc::now().timestamp();
    let built_secs_ago = stored
        .as_ref()
        .map(|row| age_secs(row.built_at, now))
        .unwrap_or(u64::MAX);
    let cache_present = match stored.as_ref().filter(|row| !row.logical.is_empty()) {
        Some(row) => match redis.as_mut() {
            Some(conn) => {
                let ranked_epoch = redis_util::generation(conn, redis_util::RANKED_EPOCH_KEY)
                    .await
                    .unwrap_or_else(|_| "x".into());
                let mut alive = false;
                for key in redis_util::ranked_read_keys(&ranked_epoch, &row.logical) {
                    let exists: i64 = redis::cmd("EXISTS")
                        .arg(&key)
                        .query_async(conn)
                        .await
                        .unwrap_or(0);
                    if exists > 0 {
                        alive = true;
                        break;
                    }
                }
                alive
            }
            None => false,
        },
        None => false,
    };
    let previous_marker = stored.as_ref().map(|row| row.marker.clone());
    let decision = decide(
        stored.as_ref().map(|row| row.marker.as_str()),
        marker.as_deref(),
        cache_present,
        built_secs_ago,
        max_age,
        min_rebuild,
    );
    let skip_reason = match decision {
        MarkerDecision::Rebuild(reason) => {
            if reason == "changed" {
                if let (Some(previous), Some(next)) = (previous_marker.as_deref(), marker.as_deref())
                {
                    let parts = changed_components(previous, next);
                    if !parts.is_empty() {
                        tracing::info!(
                            owner,
                            view,
                            reason,
                            parts = %parts,
                            "ranked-warm fingerprint"
                        );
                    }
                }
            }
            return MarkerOutcome::Rebuild { reason, marker };
        }
        MarkerDecision::Skip(reason) => reason,
    };
    let Some(logical) = stored.map(|row| row.logical) else {
        return MarkerOutcome::Rebuild {
            reason: "cache_miss",
            marker,
        };
    };
    let touch = match redis.as_mut() {
        Some(conn) => touch_warm_ttl(conn, view, owner, &logical).await.ok(),
        None => None,
    };
    let Some(touch) = touch else {
        return MarkerOutcome::Rebuild {
            reason: "cache_miss",
            marker,
        };
    };
    if touch.rebuild_ranked {
        return MarkerOutcome::Rebuild {
            reason: "cache_miss",
            marker,
        };
    }
    if let Some(conn) = redis.as_mut() {
        let _: Result<i64, _> = redis::cmd("EXPIRE")
            .arg(redis_key(owner, view))
            .arg(marker_ttl_secs(max_age))
            .query_async(conn)
            .await;
        if touch.hydrate_missing {
            let _ = home_hydrate_ranked::maybe_warm_after_ranked_view(conn, cfg, owner, view).await;
        }
    }
    MarkerOutcome::Skip { reason: skip_reason }
}

pub async fn run_loop(
    cfg: &Config,
    owner_user_id: i64,
    interval_secs: u64,
    views: &str,
) -> Result<()> {
    let interval = Duration::from_secs(interval_secs.max(30));
    let views_owned = views.to_string();
    let mut memory: HashMap<(i64, String), StoredWarm> = HashMap::new();
    let mut warned_stats = false;
    let mut warned_owner = false;
    let mut warned_activity = false;
    let mut warned_marker = false;
    let mut last_active: Option<Vec<i64>> = None;
    loop {
        let marker_on = crate::ranked_warm_marker::enabled();
        let max_age = crate::ranked_warm_marker::max_age_secs();
        let (owners, inputs, db_hold): (Vec<i64>, Option<WarmInputs>, Option<Client>) = if owner_user_id > 0 {
            match crate::db::connect(&cfg.database_url).await {
                Ok(db) => {
                    let inputs = if marker_on {
                        None
                    } else {
                        let mut inputs = load_warm_inputs(&db).await.ok();
                        if let Some(inputs) = inputs.as_mut() {
                            inputs.owners = load_owner_marks(&db, &[owner_user_id]).await;
                        }
                        inputs
                    };
                    (vec![owner_user_id], inputs, Some(db))
                }
                Err(e) => {
                    tracing::error!(error = %e, "ranked-warm loop: db connect failed");
                    (vec![owner_user_id], None, None)
                }
            }
        } else {
            match crate::db::connect(&cfg.database_url).await {
                Ok(db) => {
                    let owners = match notif::list_local_owner_ids(&db).await {
                        Ok(ids) if !ids.is_empty() => ids,
                        Ok(_) => {
                            tracing::warn!("ranked-warm loop: no local ap_users; sleeping");
                            vec![]
                        }
                        Err(e) => {
                            tracing::error!(error = %e, "ranked-warm loop: list owners failed");
                            vec![]
                        }
                    };
                    let window_secs = ranked_warm_active_window_secs();
                    let owners = if owners.is_empty() {
                        owners
                    } else {
                        match filter_ranked_warm_owners(&db, &owners, window_secs).await {
                            Ok(active) => {
                                let skipped = owners.len().saturating_sub(active.len());
                                if last_active.as_deref() != Some(active.as_slice()) {
                                    tracing::info!(
                                        active = active.len(),
                                        skipped,
                                        window_secs,
                                        "ranked-warm activity window"
                                    );
                                    last_active = Some(active.clone());
                                }
                                active
                            }
                            Err(e) => {
                                if !warned_activity {
                                    tracing::warn!(
                                        error = %e,
                                        "ranked-warm activity filter unavailable; warming every account"
                                    );
                                    warned_activity = true;
                                }
                                last_active = None;
                                owners
                            }
                        }
                    };
                    let inputs = if marker_on || owners.is_empty() {
                        None
                    } else {
                        match load_warm_inputs(&db).await {
                            Ok(mut inputs) => {
                                inputs.owners = load_owner_marks(&db, &owners).await;
                                Some(inputs)
                            }
                            Err(_) => None,
                        }
                    };
                    (owners, inputs, Some(db))
                }
                Err(e) => {
                    tracing::error!(error = %e, "ranked-warm loop: db connect failed");
                    (vec![], None, None)
                }
            }
        };
        if !marker_on && inputs.is_none() && !owners.is_empty() && !warned_stats {
            tracing::warn!("ranked-warm loop: change watermark unavailable; warming every view");
            warned_stats = true;
        }
        if !marker_on
            && inputs.as_ref().is_some_and(|inputs| inputs.owners.is_empty())
            && !owners.is_empty()
            && parse_views(&views_owned).iter().any(|view| *view == "home")
            && !warned_owner
        {
            tracing::warn!("ranked-warm loop: owner watermark unavailable; warming home");
            warned_owner = true;
        }
        let shared = if marker_on {
            match db_hold.as_ref() {
                Some(db) => match crate::ranked_warm_marker::load_shared(db).await {
                    Ok(shared) => Some(shared),
                    Err(e) => {
                        if !warned_marker {
                            tracing::warn!(error = %e, "ranked-warm input marker unavailable; rebuilding");
                            warned_marker = true;
                        }
                        None
                    }
                },
                None => None,
            }
        } else {
            None
        };
        let hour = chrono::Utc::now().timestamp().div_euclid(3600);
        let mut skipped = 0usize;
        let mut warmed = 0usize;
        let mut redis = None;
        let mut marker_counts = crate::ranked_warm_marker::MarkerCounts::default();
        for owner in owners.iter().copied() {
            for view in parse_views(&views_owned) {
                let key = (owner, view.to_string());
                let mut pending_marker: Option<String> = None;
                if marker_on {
                    match apply_input_marker(
                        cfg,
                        db_hold.as_ref(),
                        &mut redis,
                        shared.as_ref(),
                        owner,
                        view,
                        max_age,
                        crate::ranked_warm_marker::min_rebuild_secs(view),
                    )
                    .await
                    {
                        MarkerOutcome::Skip { reason } => {
                            marker_counts.record_skip(reason);
                            tracing::debug!(owner, view, reason, "ranked-warm skipped");
                            continue;
                        }
                        MarkerOutcome::Rebuild { reason, marker } => {
                            marker_counts.record_rebuild(reason);
                            pending_marker = marker;
                            tracing::debug!(owner, view, reason, "ranked-warm rebuilding");
                        }
                    }
                } else {
                    let token = inputs
                        .as_ref()
                        .and_then(|inputs| view_warm_token(view, inputs, owner, hour));
                    let previous_token = memory.get(&key).map(|state| state.token.clone());
                    let previous_logical = memory.get(&key).and_then(|state| state.logical.clone());
                    let built_secs_ago = memory
                        .get(&key)
                        .map(|state| state.built_at.elapsed().as_secs())
                        .unwrap_or(u64::MAX);
                    if warm_should_skip_aged(previous_token.as_deref(), token.as_deref(), built_secs_ago)
                    {
                        if let Some(logical) = previous_logical {
                            if redis.is_none() {
                                redis = redis_util::connect(&cfg.redis_url).await.ok();
                            }
                            let touch = match redis.as_mut() {
                                Some(conn) => touch_warm_ttl(conn, view, owner, &logical).await.ok(),
                                None => None,
                            };
                            if let Some(touch) = touch {
                                if !touch.rebuild_ranked {
                                    if touch.hydrate_missing {
                                        if let Some(conn) = redis.as_mut() {
                                            let _ = home_hydrate_ranked::maybe_warm_after_ranked_view(
                                                conn, cfg, owner, view,
                                            )
                                            .await;
                                        }
                                    }
                                    skipped += 1;
                                    tracing::debug!(owner, view, "ranked-warm skipped unchanged");
                                    continue;
                                }
                            }
                        } else {
                            skipped += 1;
                            tracing::debug!(owner, view, "ranked-warm skipped unchanged");
                            continue;
                        }
                    }
                    pending_marker = token;
                }
                let legacy_token = if marker_on { None } else { pending_marker.clone() };
                match warm_one_view(cfg, owner, view).await {
                    Ok(line) => {
                        if line.is_empty() {
                            continue;
                        }
                        if marker_on {
                            if let (Some(marker), Some(logical)) =
                                (pending_marker.as_deref(), warm_line_logical(&line))
                            {
                                if redis.is_none() {
                                    redis = redis_util::connect(&cfg.redis_url).await.ok();
                                }
                                if let Some(conn) = redis.as_mut() {
                                    let now = chrono::Utc::now().timestamp();
                                    let _ = redis_util::json_set(
                                        conn,
                                        &crate::ranked_warm_marker::redis_key(owner, view),
                                        &crate::ranked_warm_marker::stored_value(marker, &logical, now),
                                        crate::ranked_warm_marker::marker_ttl_secs(max_age),
                                    )
                                    .await;
                                }
                            }
                        } else if line.contains("skipped=flag-off") {
                            memory.remove(&key);
                        } else if let Some(token) = legacy_token {
                            memory.insert(
                                key,
                                StoredWarm {
                                    token,
                                    logical: warm_line_logical(&line),
                                    built_at: std::time::Instant::now(),
                                },
                            );
                        } else {
                            memory.remove(&key);
                        }
                        warmed += 1;
                        tracing::info!(owner, summary = %line, "ranked-warm ok");
                    }
                    Err(e) => tracing::error!(owner, view, error = %e, "ranked-warm failed"),
                }
            }
        }
        if marker_on && !owners.is_empty() {
            tracing::info!(
                skipped = marker_counts.skipped,
                rebuilt = marker_counts.rebuilt,
                cold = marker_counts.cold,
                changed = marker_counts.changed,
                cache_miss = marker_counts.cache_miss,
                stale = marker_counts.stale,
                unavailable = marker_counts.unavailable,
                min_interval = marker_counts.min_interval,
                max_age_secs = max_age,
                min_rebuild_secs = crate::ranked_warm_marker::min_rebuild_secs("home"),
                "ranked-warm marker"
            );
        } else if warmed == 0 && skipped > 0 {
            tracing::info!(skipped, "ranked-warm idle");
        }
        tokio::time::sleep(interval).await;
    }
}

#[cfg(test)]
mod tests {
    #[tokio::test]
    #[ignore = "requires PROFILE_TEST_DATABASE_URL for temporary tables"]
    async fn literal_home_owner_outbox() -> anyhow::Result<()> {
        let url = std::env::var("PROFILE_TEST_DATABASE_URL")?;
        let (db, connection) = tokio_postgres::connect(&url, tokio_postgres::NoTls).await?;
        tokio::spawn(connection);
        db.batch_execute("CREATE TEMP TABLE outbox_notes(id text, published text, content text);
            INSERT INTO outbox_notes VALUES
            ('https://mkultra.monster/users/a_b/notes/ok',now()::text,'mine'),
            ('https://mkultra.monster/users/axb/notes/no',now()::text,'other')").await?;
        db.execute("UPDATE outbox_notes SET published=$1", &[&chrono::Utc::now().to_rfc3339()]).await?;
        let actor = "https://mkultra.monster/users/a_b";
        let rows = super::fetch_own_outbox(&db, actor).await?;
        assert_eq!(rows.len(), 1);
        assert_eq!(rows[0].id, format!("{actor}/notes/ok"));
        Ok(())
    }

    #[test]
    fn own_fresh_post_outranks_max_nudged_older_items() {
        let now = 1_800_000_000;
        let own = now - 400;
        // Another item created a second before, with the largest bonus.
        let nudged = (own - 1) + affinity_bonus(1e9, 100).max(recommendation_bump(1e9));
        assert!(own_post_sort(own, now, true) > nudged);
        // Algorithm off and older own posts keep real time.
        assert_eq!(own_post_sort(own, now, false), own);
        assert_eq!(own_post_sort(now - OWN_POST_FRESH_SECS - 1, now, true), now - OWN_POST_FRESH_SECS - 1);
    }

    use super::*;

    fn sample_mark(global: bool) -> OwnerWarmMark {
        OwnerWarmMark {
            follow_event_id: 10,
            own_post_stamp: "2026-10-15T00:00:00+00:00:2".into(),
            global_events_relevant: global,
        }
    }

    fn sample_inputs() -> WarmInputs {
        let mut tables = BTreeMap::new();
        for name in ["events", "outbox_notes", "masto_reblogs", "following"] {
            tables.insert(name.to_string(), TableTicks { ins: 1, upd: 0, del: 0 });
        }
        let mut owners = BTreeMap::new();
        owners.insert(1, sample_mark(false));
        owners.insert(2, sample_mark(false));
        WarmInputs {
            stats_readable: true,
            feed_event_id: 10,
            tables,
            owners,
        }
    }

    #[test]
    fn unchanged_watermark_skips_only_that_view() {
        let inputs = sample_inputs();
        let home = view_warm_token("home", &inputs, 1, 5);
        let local = view_warm_token("local", &inputs, 1, 5);
        let feed = view_warm_token("feed", &inputs, 1, 5);
        assert!(warm_should_skip(home.as_deref(), home.as_deref()));
        assert_ne!(home, local);
        assert_ne!(home, feed);
        let mut bumped = inputs.clone();
        bumped.feed_event_id = 11;
        bumped.tables.get_mut("events").unwrap().ins = 50;
        assert_eq!(view_warm_token("home", &bumped, 1, 5), home);
        assert_eq!(view_warm_token("home", &bumped, 2, 5), view_warm_token("home", &inputs, 2, 5));
        assert_ne!(view_warm_token("feed", &bumped, 1, 5), feed);
        assert_eq!(view_warm_token("local", &bumped, 1, 5), local);
        bumped.owners.get_mut(&1).unwrap().follow_event_id = 11;
        assert_ne!(view_warm_token("home", &bumped, 1, 5), home);
        assert_eq!(view_warm_token("home", &bumped, 2, 5), view_warm_token("home", &inputs, 2, 5));
        bumped.owners.get_mut(&2).unwrap().own_post_stamp = "2026-10-15T01:00:00+00:00:3".into();
        assert_ne!(view_warm_token("home", &bumped, 2, 5), view_warm_token("home", &inputs, 2, 5));
        assert_eq!(view_warm_token("feed", &inputs, 2, 5), feed);
        let before_delete = view_warm_token("home", &bumped, 1, 5);
        bumped.tables.get_mut("events").unwrap().del = 1;
        assert_ne!(view_warm_token("home", &bumped, 1, 5), before_delete);
        bumped.tables.get_mut("masto_reblogs").unwrap().ins = 4;
        assert_ne!(view_warm_token("local", &bumped, 1, 5), local);
        assert_ne!(view_warm_token("home", &inputs, 1, 6), home);
        assert_eq!(view_warm_token("local", &inputs, 1, 6), local);
        assert_eq!(view_warm_token("feed", &inputs, 1, 6), feed);
    }

    #[test]
    fn quiet_home_still_tracks_public_events() {
        let mut inputs = sample_inputs();
        inputs.owners.get_mut(&1).unwrap().global_events_relevant = true;
        let home = view_warm_token("home", &inputs, 1, 5);
        inputs.feed_event_id = 12;
        assert_ne!(view_warm_token("home", &inputs, 1, 5), home);
        assert_eq!(view_warm_token("home", &inputs, 2, 5), view_warm_token("home", &sample_inputs(), 2, 5));
        assert!(home_global_events_relevant(39, false));
        assert!(!home_global_events_relevant(40, false));
        assert!(home_global_events_relevant(40, true));
    }

    #[test]
    fn missing_owner_mark_does_not_skip_home() {
        let mut inputs = sample_inputs();
        inputs.owners.remove(&1);
        assert!(view_warm_token("home", &inputs, 1, 5).is_none());
        assert!(view_warm_token("feed", &inputs, 1, 5).is_some());
        assert!(view_warm_token("local", &inputs, 1, 5).is_some());
        let keys = observation_actor_keys(
            "https://mkultra.monster/users/ada/",
            &[
                "https://remote.example/users/bob".into(),
                "https://bsky.app/profile/skip.bsky.social".into(),
            ],
        );
        assert!(keys.contains(&"https://mkultra.monster/users/ada".to_string()));
        assert!(keys.contains(&"https://mkultra.monster/users/ada/".to_string()));
        assert!(keys.contains(&"https://remote.example/users/bob".to_string()));
        assert!(!keys.iter().any(|key| key.contains("bsky.app")));
    }

    #[test]
    fn missing_events_stats_do_not_skip() {
        let mut inputs = sample_inputs();
        inputs.tables.remove("events");
        assert!(view_warm_token("home", &inputs, 1, 1).is_none());
        assert!(view_warm_token("feed", &inputs, 1, 1).is_none());
        assert!(view_warm_token("local", &inputs, 1, 1).is_some());
        inputs.stats_readable = false;
        assert!(view_warm_token("local", &inputs, 1, 1).is_none());
        assert!(!warm_should_skip(None, Some("x")));
        assert!(!warm_should_skip(Some("x"), None));
        assert!(!warm_should_skip(Some(""), Some("")));
    }

    #[test]
    fn home_churn_waits_but_real_changes_rebuild_at_once() {
        let mut inputs = sample_inputs();
        inputs.tables.insert("bsky_posts".into(), TableTicks { ins: 100, upd: 0, del: 0 });
        inputs.tables.insert("ap_mutes".into(), TableTicks { ins: 1, upd: 0, del: 0 });
        let before = view_warm_token("home", &inputs, 1, 5);
        assert!(before.as_deref().is_some_and(|t| t.contains(CHURN_SEP) && t.contains("bsky_posts=100")));
        let mut churned = inputs.clone();
        churned.tables.get_mut("bsky_posts").unwrap().ins = 900;
        let after = view_warm_token("home", &churned, 1, 5);
        assert_ne!(before, after);
        assert!(warm_should_skip_aged(before.as_deref(), after.as_deref(), 60), "churn alone waits");
        assert!(!warm_should_skip_aged(before.as_deref(), after.as_deref(), HOME_CHURN_MIN_SECS), "churn rebuilds once old enough");
        let mut muted = churned.clone();
        muted.tables.get_mut("ap_mutes").unwrap().ins = 2;
        let muted_token = view_warm_token("home", &muted, 1, 5);
        assert!(!warm_should_skip_aged(before.as_deref(), muted_token.as_deref(), 0), "a new mute rebuilds right away");
        assert!(!warm_should_skip_aged(None, after.as_deref(), 0));
        // Local and Federated keep exact tokens.
        assert!(!view_warm_token("local", &inputs, 1, 5).unwrap().contains(CHURN_SEP));
        assert!(!view_warm_token("feed", &inputs, 1, 5).unwrap().contains(CHURN_SEP));
    }

    #[test]
    fn missing_hydrate_does_not_rebuild_ranked() {
        let ranked_only = warm_touch_outcome([
            (WarmKeyKind::Ranked, 1),
            (WarmKeyKind::Optional, 0),
            (WarmKeyKind::Hydrate, 0),
        ]);
        assert!(!ranked_only.rebuild_ranked);
        assert!(ranked_only.hydrate_missing);
        let aged_out = warm_touch_outcome([(WarmKeyKind::Ranked, 0), (WarmKeyKind::Hydrate, 1)]);
        assert!(aged_out.rebuild_ranked);
        let idle = warm_touch_outcome([
            (WarmKeyKind::Ranked, 1),
            (WarmKeyKind::Optional, 1),
            (WarmKeyKind::Hydrate, 1),
        ]);
        assert!(!idle.rebuild_ranked && !idle.hydrate_missing);
    }

    #[test]
    fn empty_warm_does_not_keep_a_redis_key() {
        let empty = "owner=1 view=local key=v13_local_u1_ana_abc ranked=0 ms=3 source=vaak-worker-native skipped=empty";
        assert!(warm_line_logical(empty).is_none());
        let written = "owner=1 view=home key=v13_home_u1_aon_abc ranked=4 ms=8 source=vaak-worker-native algo=on";
        assert_eq!(warm_line_logical(written).as_deref(), Some("v13_home_u1_aon_abc"));
    }

    #[test]
    fn active_window_defaults_to_one_day_and_zero_disables_it() {
        assert_eq!(parse_active_window_secs(None), 24 * 3600);
        assert_eq!(parse_active_window_secs(Some("")), 24 * 3600);
        assert_eq!(parse_active_window_secs(Some("  ")), 24 * 3600);
        assert_eq!(parse_active_window_secs(Some("nope")), 24 * 3600);
        assert_eq!(parse_active_window_secs(Some("-5")), 24 * 3600);
        assert_eq!(parse_active_window_secs(Some("3600")), 3600);
        assert_eq!(parse_active_window_secs(Some("0")), 0);
        let now = 1_700_000_000;
        assert_eq!(
            token_expires_cutoff_unix(now, 86_400),
            now - 86_400 + OAUTH_ACCESS_TTL_SECS
        );
        let cutoff = unix_to_rfc3339(now - 86_400);
        let expires_cutoff = unix_to_rfc3339(token_expires_cutoff_unix(now, 86_400));
        assert!(cutoff < unix_to_rfc3339(now));
        assert!(expires_cutoff > unix_to_rfc3339(now));
        // A refresh writes expires_at = touch + 90 days. That lands on the
        // cutoff only when the touch itself is inside the window.
        let fresh = unix_to_rfc3339(now - 3600 + OAUTH_ACCESS_TTL_SECS);
        let stale = unix_to_rfc3339(now - 3 * 86_400 + OAUTH_ACCESS_TTL_SECS);
        assert!(fresh >= expires_cutoff);
        assert!(stale < expires_cutoff);
    }

    #[test]
    fn idle_accounts_drop_out_and_a_session_keeps_one_in() {
        let owners = [1, 2, 14];
        let db_active = HashSet::from([2]);
        let session_active = HashSet::from([14, 99]);
        assert_eq!(
            retain_ranked_warm_owners(&owners, &db_active, &session_active),
            vec![2, 14]
        );
        assert!(retain_ranked_warm_owners(&owners, &HashSet::new(), &HashSet::new()).is_empty());
    }

    #[test]
    fn php_session_stamp_ignores_a_forged_id_inside_a_string() {
        let now = 1_700_000_000_i64;
        let forged = "vaak_user_id|i:99;";
        let body = format!(
            "prefs|a:1:{{s:4:\"skin\";s:4:\"dark\";}}vaak_user_id|i:4;_vaak_last_seen|i:{now};note|s:{}:\"{forged}\";",
            forged.len()
        );
        let fields = php_session_ints(body.as_bytes());
        assert_eq!(fields.get("vaak_user_id"), Some(&4));
        assert_eq!(fields.get("_vaak_last_seen"), Some(&now));
        let dir = std::env::temp_dir().join(format!(
            "vaak-ranked-warm-sessions-{}-{}",
            std::process::id(),
            now_unix_for_test()
        ));
        std::fs::create_dir_all(&dir).unwrap();
        let live = dir.join("sess_live");
        std::fs::write(&live, &body).unwrap();
        touch_unix(&live, now);
        let stale_seen = now - 86_400 - 5;
        let stale = dir.join("sess_stale");
        std::fs::write(
            &stale,
            format!("vaak_user_id|i:8;_vaak_last_seen|i:{stale_seen};"),
        )
        .unwrap();
        touch_unix(&stale, stale_seen);
        std::fs::write(
            dir.join("not-a-session"),
            format!("vaak_user_id|i:3;_vaak_last_seen|i:{now};"),
        )
        .unwrap();
        let active = session_active_owner_ids(&dir, now, 86_400);
        assert_eq!(active, HashSet::from([4]));
        let _ = std::fs::remove_dir_all(&dir);
    }

    fn touch_unix(path: &std::path::Path, unix: i64) {
        let file = std::fs::OpenOptions::new().write(true).open(path).unwrap();
        let stamp = std::time::UNIX_EPOCH + std::time::Duration::from_secs(unix.max(0) as u64);
        file.set_modified(stamp).unwrap();
    }

    fn now_unix_for_test() -> u128 {
        std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map(|d| d.as_nanos())
            .unwrap_or(0)
    }

    #[test]
    fn home_key_matches_php_fixture() {
        // api/bin/first-paint-after-shell-smoke.php pins the same literal:
        // PHP admin_tl_cache_key must find the key this worker writes.
        let key = cache_key_home(1, true, &["https://b.example/users/y".into(), "https://a.example/users/x".into()]);
        assert_eq!(key, "v13_home_u1_aon_73c8dea2f8ebbc4876e1037b");
    }

    #[test]
    fn home_cache_key_shape() {
        let key = cache_key_home(1, true, &["https://example.com/users/a".into()]);
        assert!(key.starts_with("v13_home_u1_aon_"));
        assert_eq!(key.len(), "v13_home_u1_aon_".len() + 24);
    }

    #[test]
    fn home_cache_key_matches_php_hash_prefix() {
        // PHP: substr(hash('sha256', 'https://example.com/users/a'), 0, 24)
        let key = cache_key_home(1, true, &["https://example.com/users/a".into()]);
        let mut hasher = Sha256::new();
        hasher.update(b"https://example.com/users/a");
        let fp = hex::encode(hasher.finalize());
        assert_eq!(key, format!("v13_home_u1_aon_{}", &fp[..24]));
    }

    #[test]
    fn local_cache_key_empty_follow_set() {
        let key = cache_key_local(1);
        assert_eq!(key, "v13_local_u1_ana_e3b0c44298fc1c149afbf4c8");
    }

    #[test]
    fn feed_cache_key_includes_following_fingerprint() {
        let key = cache_key_feed(1, &["https://example.com/users/a".into()]);
        let mut hasher = Sha256::new();
        hasher.update(b"https://example.com/users/a");
        let fp = hex::encode(hasher.finalize());
        assert_eq!(key, format!("v13_feed_u1_ana_{}", &fp[..24]));
    }

    #[test]
    fn bsky_reblog_filter() {
        assert!(reblog_is_bsky("bsky-repost-abc", ""));
        assert!(reblog_is_bsky("x", "https://bsky.app/profile/x/post/1"));
        assert!(!reblog_is_bsky("123", "https://mastodon.social/users/a/statuses/1"));
    }

    #[test]
    fn hashtag_and_phrase_match() {
        assert_eq!(extract_hashtags("Hello #Fediverse and #Art!"), vec!["fediverse", "art"]);
        assert!(phrase_matches_text("you are a retard for this", "retard"));
        assert!(!phrase_matches_text("tagged #retard in bio", "retard"));
        assert!(phrase_matches_text("please kill yourself now", "kill yourself"));
        assert!(!phrase_matches_text("this is retardation", "retard"));
        assert!(!phrase_matches_text("killing yourself now", "kill yourself"));
        assert!(!phrase_matches_text("classic passage and a cocktail", "ass"));
        assert!(!phrase_matches_text("classic passage and a cocktail", "cock"));
        assert!(!phrase_matches_text("grape and therapist and transparent", "rape"));
        assert!(!phrase_matches_text("grape and therapist and transparent", "trans"));
        assert!(phrase_matches_text("trans rights", "trans"));
        assert!(phrase_matches_text("Cat.", "cat"));
        assert!(!phrase_matches_text("bobcat and category", "cat"));
        assert!(!phrase_matches_text("cat2 and cat_video", "cat"));
        assert!(phrase_matches_text("<b>Retard</b>", "retard"));
    }

    #[test]
    fn deprioritize_is_home_only_six_hour_soft_penalty() {
        let actor = "https://remote.example/users/loud".to_string();
        let mut timeline = vec![TimelineItem::event(
            "1".into(),
            100_000,
            actor.clone(),
            actor.clone(),
            "hello".into(),
            "public".into(),
            "https://remote.example/notes/1".into(),
            "Create".into(),
            "home",
        )];
        let mut set = HashSet::new();
        set.insert(actor);
        apply_deprioritized_rank(&mut timeline, &set);
        assert_eq!(timeline[0].sort, 100_000 - 6 * 3600);
    }

    #[test]
    fn deprioritized_flood_keeps_one_in_five_slots() {
        let row = |id: &str| json!({"k": "bsky", "id": id, "s": "bluesky"});
        let mut ranked = Vec::new();
        let mut dep = HashSet::new();
        for i in 0..12 {
            let id = format!("at://loud/{i}");
            dep.insert(id.clone());
            ranked.push(row(&id));
        }
        for i in 0..12 {
            ranked.push(row(&format!("at://friend/{i}")));
        }
        let capped = cap_deprioritized(ranked, &dep);
        let ids: Vec<&str> = capped.iter().map(|r| r["id"].as_str().unwrap()).collect();
        let loud: Vec<usize> = ids
            .iter()
            .enumerate()
            .filter(|(_, id)| id.starts_with("at://loud/"))
            .map(|(i, _)| i)
            .collect();
        // A run of twelve back-to-back posts no longer leads Home.
        assert!(!ids[0].starts_with("at://loud/"), "{ids:?}");
        assert!(loud.len() <= 3, "{ids:?}");
        assert!(loud.windows(2).all(|w| w[1] - w[0] >= 5), "{ids:?}");
        assert_eq!(ids.iter().filter(|id| id.starts_with("at://friend/")).count(), 12);
    }

    #[test]
    fn deprioritized_handle_url_matches_bluesky_did_forms() {
        let key = BskyKey {
            recommended: false,
            uri: "at://did:plc:loud/app.bsky.feed.post/1".into(),
            fedi: String::new(),
            author_did: "did:plc:loud".into(),
            author_handle: "Loud.bsky.social".into(),
            text: String::new(),
            external: String::new(),
            indexed_at: 0,
            sort: 0,
        };
        let keys = bsky_author_keys(&key);
        assert!(keys.contains(&"https://bsky.app/profile/loud.bsky.social".to_string()));
        assert!(keys.contains(&"did:plc:loud".to_string()));
        assert!(keys.contains(&"https://bsky.app/profile/did:plc:loud".to_string()));
    }

    #[test]
    fn suppression_boundary_and_active_cap() {
        let now = 1700000000;
        for until in [now - 1, now] {
            assert_eq!(next_suppression(8, until, now), (1, now + 3600));
        }
        assert_eq!(next_suppression(1, now + 1, now), (2, now + 7200));
        assert_eq!(next_suppression(8, now + 86400, now), (8, now + 86400));
        assert_eq!(
            suppression_object_id(" https://example.test/a_b/ "),
            "https://example.test/a_b"
        );
    }

    #[tokio::test]
    #[ignore = "requires PROFILE_TEST_DATABASE_URL for temporary tables"]
    async fn suppression_replay_across_expiry() -> anyhow::Result<()> {
        let url = std::env::var("PROFILE_TEST_DATABASE_URL")?;
        let (db, connection) = tokio_postgres::connect(&url, tokio_postgres::NoTls).await?;
        tokio::spawn(connection);
        db.batch_execute("CREATE TEMP TABLE ap_home_downrank_terms(id integer, enabled integer, phrase text, category text)").await?;
        let actor = "https://remote.example/users/test";
        let now = chrono::Utc::now().timestamp();
        let old = vec!["old".to_owned()];
        let fresh = vec!["ai_slogan".to_owned()];
        for ty in ["integer", "bigint"] {
            db.batch_execute(&format!("CREATE TEMP TABLE ap_home_suppression (
                owner_user_id {ty}, actor_id text, score {ty}, categories_json text, suppressed_until text,
                last_object_id text, seen_object_ids_json text, updated_at text, PRIMARY KEY(owner_user_id, actor_id))")).await?;
            let first = record_suppression(&db, 1, actor, &old, "a", now - 3600).await?;
            assert_eq!(first, (1, now));
            db.batch_execute(
                "UPDATE pg_temp.ap_home_suppression SET score=8, seen_object_ids_json='[]'",
            )
            .await?;
            assert_eq!(
                record_suppression(&db, 1, actor, &fresh, "a/", now).await?,
                (0, now)
            );
            assert_eq!(
                fanout_downrank_penalty(&db, 1, actor, "slop", "public", "a").await,
                0
            );
            assert_eq!(
                record_suppression(&db, 1, actor, &fresh, "b", now).await?,
                (1, now + 3600)
            );
            assert_eq!(
                record_suppression(&db, 1, actor, &old, "a", now + 1).await?,
                (1, now + 3600)
            );
            let row = db
                .query_one(
                    "SELECT categories_json, seen_object_ids_json FROM pg_temp.ap_home_suppression",
                    &[],
                )
                .await?;
            assert_eq!(row.get::<_, &str>(0), r#"["ai_slogan"]"#);
            assert_eq!(row.get::<_, &str>(1), r#"["a","b"]"#);
            assert_eq!(
                fanout_downrank_penalty(&db, 1, actor, "clean", "public", "other").await,
                1800
            );
            let mut items = ["b", "c", "c", "d"].map(|id| {
                TimelineItem::event(
                    id.into(),
                    0,
                    actor.into(),
                    actor.into(),
                    "slop".into(),
                    "public".into(),
                    id.into(),
                    "Create".into(),
                    "test",
                )
            });
            apply_toxicity_downrank(&db, 1, &mut items).await?;
            assert_eq!(items.map(|item| item.sort), [-1800, -3600, -3600, -5400]);
            assert_eq!(
                fanout_downrank_penalty(&db, 2, actor, "slop", "unlisted", "c").await,
                1800
            );
            assert_eq!(
                fanout_downrank_penalty(&db, 1, actor, "slop", "direct", "private").await,
                0
            );

            let full = serde_json::to_string(&(0..256).map(|n| format!("z{n}")).collect::<Vec<_>>())?;
            db.execute("UPDATE pg_temp.ap_home_suppression SET seen_object_ids_json=$1, last_object_id='z255' WHERE owner_user_id=1", &[&full]).await?;
            let later = now + 86400;
            let (one, two) = tokio::join!(
                record_suppression(&db, 1, actor, &fresh, "a", later),
                record_suppression(&db, 1, actor, &fresh, "a", later)
            );
            assert_eq!(one?, (1, later + 3600));
            assert_eq!(two?, (1, later + 3600));
            let saved = db.query_one("SELECT seen_object_ids_json FROM pg_temp.ap_home_suppression WHERE owner_user_id=1", &[]).await?;
            let ids: Vec<String> = serde_json::from_str(saved.get(0))?;
            assert_eq!(ids.len(), 256);
            assert_eq!((&ids[0][..], &ids[255][..]), ("z1", "a"));
            db.batch_execute("DROP TABLE pg_temp.ap_home_suppression")
                .await?;
        }
        Ok(())
    }

    #[test]
    fn downrank_skips_local_and_admin() {
        assert!(downrank_actor_exempt("https://mkultra.monster/users/cmdr_nova"));
        assert!(downrank_actor_exempt("https://mkultra.monster/users/alice/"));
        assert!(downrank_actor_exempt("https://mkultra.monster/@bob"));
        assert!(downrank_actor_exempt("cmdr_nova@mkultra.monster"));
        assert!(!downrank_actor_exempt("https://infosec.exchange/users/geeknik"));
        assert!(!downrank_actor_exempt("https://example.com/users/cmdr_nova_fan"));
    }

    #[test]
    fn toxicity_matches_php_builtins_and_admin_terms_case_insensitively() {
        let builtins = toxicity_categories("This is an AI SLOP rant: GO FUCK YOURSELF", &[]);
        assert!(builtins.contains(&"ai_slogan".to_string()));
        assert!(builtins.contains(&"direct_abuse".to_string()));

        let manual = toxicity_categories(
            "Please stop using My Added Phrase here",
            &[("my added phrase".into(), "custom".into())],
        );
        assert_eq!(manual, vec!["custom".to_string()]);
    }

    fn bsky_key(uri: &str, did: &str, indexed_at: i64, sort: i64) -> BskyKey {
        BskyKey {
            recommended: false,
            uri: uri.into(),
            fedi: String::new(),
            author_did: did.into(),
            author_handle: String::new(),
            text: String::new(),
            external: String::new(),
            indexed_at,
            sort,
        }
    }

    #[test]
    fn recommendation_bump_caps_at_thirty_minutes() {
        assert_eq!(recommendation_bump(0.0), 0);
        assert_eq!(recommendation_bump(1.0), 300);
        assert_eq!(recommendation_bump(64.0), 1800);
        assert_eq!(recommendation_bump(10_000.0), 1800);
    }

    #[test]
    fn rank_rows_keep_sort_and_object() {
        let items = vec![TimelineItem::event(
            "42".into(),
            1_700_000_000,
            "https://example.com/users/a".into(),
            "https://example.com/users/a".into(),
            "hello".into(),
            "public".into(),
            "https://example.com/notes/1".into(),
            "Create".into(),
            "fediverse",
        )];
        let ranked = rank_from_timeline(items);
        assert_eq!(ranked[0]["sort"], json!(1_700_000_000));
        assert_eq!(ranked[0]["o"], json!("https://example.com/notes/1"));
        assert_eq!(ranked[0]["k"], json!("event"));
    }

    #[test]
    fn deprioritize_reaches_bluesky_authors_by_did_or_handle() {
        let mut keys = vec![
            bsky_key("at://did:plc:a/app.bsky.feed.post/1", "did:plc:a", 1_000_000, 1_000_000),
            bsky_key("at://did:plc:b/app.bsky.feed.post/2", "did:plc:b", 1_000_000, 1_000_000),
            bsky_key("at://did:plc:c/app.bsky.feed.post/3", "did:plc:c", 1_000_000, 1_000_000),
        ];
        keys[1].author_handle = "Bee.bsky.social".into();
        let actors: HashSet<String> = [
            "https://bsky.app/profile/did:plc:a".to_string(),
            "https://bsky.app/profile/bee.bsky.social".to_string(),
        ]
        .into_iter()
        .collect();
        apply_bsky_deprioritized(&mut keys, &actors);
        assert_eq!(keys[0].sort, 1_000_000 - 6 * 3600);
        assert_eq!(keys[1].sort, 1_000_000 - 6 * 3600);
        assert_eq!(keys[2].sort, 1_000_000);
    }

    #[test]
    fn bluesky_fresh_post_outranks_stale_favourite() {
        let now = chrono::Utc::now().timestamp();
        let mut keys = vec![
            bsky_key("at://did:high/app.bsky.feed.post/old", "did:high", now - 6 * 3600, 0),
            bsky_key("at://did:low/app.bsky.feed.post/new", "did:low", now - 60, 0),
        ];
        let mut actors = HashMap::new();
        actors.insert("did:high".into(), 64.0);
        actors.insert("did:low".into(), 1.0);
        stamp_bsky_sort(&mut keys, &actors, &HashMap::new());
        assert_eq!(keys[0].author_did, "did:low");
        assert!(keys[0].sort > keys[1].sort);
        assert!(keys[0].sort - (now - 60) <= 1800);
    }

    #[test]
    fn scored_and_discovery_bluesky_picks_keep_their_reason() {
        let rows: Vec<Value> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/bluesky.json"
        )).unwrap();
        let uri = rows[0]["id"].as_str().unwrap();
        let mut key = bsky_key(uri, "did:plc:test", 90, 90);
        let hidden = hidden::HiddenSets::default();
        assert_eq!(merge_bsky_ranked(vec![], std::slice::from_ref(&key), &hidden)[0], rows[1]);
        key.sort = 100;
        key.recommended = true;
        assert_eq!(merge_bsky_ranked(vec![], &[key], &hidden)[0], rows[0]);
        let discovery = crate::home_discovery::ranked_bsky(uri, "", 100, true);
        assert_eq!(discovery, rows[0]);
        let head = vec![rows[1].clone()];
        let chosen = crate::home_discovery::select(
            1, crate::home_discovery::head_keys(&head), vec![],
            vec![crate::home_discovery::Pick { row: discovery, author: "did:plc:test".into(), text: String::new() }],
        );
        let (merged, added) = crate::home_discovery::merge_selected(head, chosen);
        assert_eq!(added, 0);
        assert_eq!(merged[0], rows[1]);
    }

    #[test]
    fn merge_bsky_keeps_every_followed_post() {
        let hidden = hidden::HiddenSets::default();
        let fresh = merge_bsky_ranked(
            vec![json!({"k":"event","id":"1","s":"fediverse","sort": 1_700_000_100})],
            &[bsky_key("at://did:x/app.bsky.feed.post/1", "did:x", 1_700_000_000, 1_700_000_000)],
            &hidden,
        );
        assert_eq!(fresh[0]["k"], json!("event"));

        let lead = merge_bsky_ranked(
            vec![json!({"k":"event","id":"1","s":"fediverse","sort": 1_700_000_100})],
            &[bsky_key("at://did:x/app.bsky.feed.post/1", "did:x", 1_700_000_200, 1_700_000_200)],
            &hidden,
        );
        assert_eq!(lead[0]["k"], json!("bsky"));
        assert_eq!(lead.len(), 2);

        let fedi: Vec<Value> = (0..2)
            .map(|i| json!({"k":"event","id": format!("{i}"), "s":"fediverse","sort": 1_000 - i}))
            .collect();
        let bsky: Vec<BskyKey> = (0..8)
            .map(|i| bsky_key(&format!("at://did:x/app.bsky.feed.post/{i}"), "did:x", 2_000 - i, 2_000 - i))
            .collect();
        let merged = merge_bsky_ranked(fedi, &bsky, &hidden);
        let bsky_n = merged
            .iter()
            .filter(|row| row.get("k").and_then(|v| v.as_str()) == Some("bsky"))
            .count();
        assert_eq!(merged.len(), 10);
        assert_eq!(bsky_n, 8, "followed Bluesky posts must stay in the mix");
        assert!(merged[..8].iter().all(|row| row["k"] == json!("bsky")));

        let only = merge_bsky_ranked(
            Vec::new(),
            &[bsky_key("at://did:x/app.bsky.feed.post/only", "did:x", 50, 50)],
            &hidden,
        );
        assert_eq!(only.len(), 1);
    }

    #[test]
    fn collapse_repeated_external_keeps_the_higher_ranked_copy() {
        let mut first = bsky_key("at://did:rosa/app.bsky.feed.post/a", "did:rosa", 200, 200);
        first.external = "7t1U1fcEODc".into();
        let mut second = bsky_key("at://did:rosa/app.bsky.feed.post/b", "did:rosa", 199, 199);
        second.external = "https://www.youtube.com/watch?v=7t1U1fcEODc&is=abc".into();
        let mut other_video = bsky_key("at://did:rosa/app.bsky.feed.post/c", "did:rosa", 198, 198);
        other_video.external = "JyECrGp-Sw8".into();
        let mut other_author = bsky_key("at://did:other/app.bsky.feed.post/d", "did:other", 197, 197);
        other_author.external = "7t1U1fcEODc".into();
        let quote = bsky_key("at://did:rosa/app.bsky.feed.post/q", "did:rosa", 196, 196);
        let mut keys = vec![first, second, other_video, other_author, quote];
        collapse_repeated_external_posts(&mut keys);
        let uris: Vec<&str> = keys.iter().map(|key| key.uri.as_str()).collect();
        assert_eq!(
            uris,
            vec![
                "at://did:rosa/app.bsky.feed.post/a",
                "at://did:rosa/app.bsky.feed.post/c",
                "at://did:other/app.bsky.feed.post/d",
                "at://did:rosa/app.bsky.feed.post/q",
            ]
        );
    }

    #[test]
    fn merge_bsky_drops_fediverse_twin() {
        let hidden = hidden::HiddenSets::default();
        let mut twin = bsky_key("at://did:x/app.bsky.feed.post/1", "did:x", 50, 50);
        twin.fedi = "https://example.com/notes/1".into();
        let merged = merge_bsky_ranked(
            vec![json!({
                "k":"event",
                "id":"9",
                "s":"fediverse",
                "sort": 40,
                "o":"https://example.com/notes/1"
            })],
            &[twin],
            &hidden,
        );
        assert_eq!(merged.len(), 1);
        assert_eq!(merged[0]["k"], json!("event"));
    }

    #[test]
    fn merge_does_not_interleave_week_old_posts_into_a_fresh_bluesky_head() {
        let hidden = hidden::HiddenSets::default();
        let now = chrono::Utc::now().timestamp();
        let fedi = vec![json!({
            "k": "event",
            "id": "old",
            "s": "fediverse",
            "sort": now - 13 * 24 * 3600
        })];
        let bsky: Vec<BskyKey> = (0..4)
            .map(|i| {
                bsky_key(
                    &format!("at://did:x/app.bsky.feed.post/{i}"),
                    "did:x",
                    now - i * 60,
                    now - i * 60,
                )
            })
            .collect();
        let merged = merge_bsky_ranked(fedi, &bsky, &hidden);
        assert_eq!(merged.len(), 5);
        assert!(merged[..4].iter().all(|row| row["k"] == json!("bsky")));
        assert_eq!(merged[4]["id"], json!("old"));
    }

    #[test]
    fn favourite_bonus_bounds() {
        let mut items = vec![TimelineItem::event(
            "1".into(),
            chrono::Utc::now().timestamp() - 60,
            "https://example.com/u/a".into(),
            "https://example.com/u/a".into(),
            "hi #art".into(),
            "public".into(),
            String::new(),
            "Create".into(),
            "fediverse",
        )];
        let mut actors = HashMap::new();
        actors.insert("https://example.com/u/a".into(), 8.0);
        let mut tags = HashMap::new();
        tags.insert("art".into(), 4);
        let before = items[0].sort;
        let mut recommended = items[0].clone();
        recommended.source = "recommendation".into();
        recommended.sort = chrono::Utc::now().timestamp() - 1800 + recommendation_bump(10.0);
        let expected = recommended.sort;
        items.push(recommended);
        apply_favourite_rank(&mut items, &actors, &tags, "https://mkultra.monster/users/me");
        assert_eq!(items[1].sort, expected);
        items[1].sort = before;
        actors.insert("https://example.com/u/a".into(), -1.0);
        apply_favourite_rank(&mut items, &actors, &HashMap::new(), "https://mkultra.monster/users/me");
        assert_eq!(items[1].sort, before - 60);
        assert!(items[0].sort > before);
        assert!(items[0].sort - before <= 1800);
    }

    #[test]
    fn own_posts_get_no_affinity_bonus() {
        let me = "https://mkultra.monster/users/me";
        let now = chrono::Utc::now().timestamp();
        // Own reply from 3 hours ago, plus another account's boost of it.
        let own = TimelineItem::outbox("n1".into(), now - 3 * 3600, me.into(), "hi #art".into());
        let boosted_back = TimelineItem::event(
            "2".into(),
            now - 3 * 3600,
            "https://example.com/u/a".into(),
            format!("{me}/"),
            "hi #art".into(),
            "public".into(),
            String::new(),
            "Announce".into(),
            "fediverse",
        );
        let mut items = vec![own, boosted_back];
        let mut actors = HashMap::new();
        actors.insert(me.to_string(), 24.0);
        actors.insert("https://example.com/u/a".into(), 24.0);
        let mut tags = HashMap::new();
        tags.insert("art".into(), 4);
        apply_favourite_rank(&mut items, &actors, &tags, me);
        assert!(items.iter().all(|item| item.sort == now - 3 * 3600));
        // An old own post is not lifted by own_post_sort either.
        assert_eq!(own_post_sort(items[0].sort, now, true), now - 3 * 3600);
    }

    #[test]
    fn self_weights_are_stripped() {
        let me = "https://mkultra.monster/users/me";
        let mut weights: HashMap<String, f64> = [
            (format!("{me}/"), 9.0),
            ("did:plc:abc".to_string(), 4.0),
            ("https://bsky.app/profile/did:plc:abc".to_string(), 4.0),
            ("https://example.com/u/a".to_string(), 3.0),
        ]
        .into_iter()
        .collect();
        strip_self_weights(&mut weights, me, Some("did:plc:abc"));
        assert_eq!(weights.len(), 1);
        assert!(weights.contains_key("https://example.com/u/a"));
        assert!(!is_self_actor("", me, None));
    }

    #[test]
    fn php_crc32_known_vector() {
        // PHP: sprintf('%u', crc32('1|2026-10-04-16')) → 3395297329
        assert_eq!(php_crc32(b"1|2026-10-04-16"), 3_395_297_329);
        assert_eq!(php_crc32(b"123456789"), 3_421_780_262);
    }
}

#[cfg(test)]
mod followed_tag_tests {
    use super::*;

    #[test]
    fn tsquery_keeps_only_tags_the_matcher_can_see() {
        let tags: Vec<String> = ["Cats", "#cats", "my_tag", "x", "Café", "日本語", "___", "a b", "dogs|x", "!&"]
            .iter().map(|s| s.to_string()).collect();
        // Operators and spaces are stripped like PHP ap_masto_normalize_tag_name.
        assert_eq!(
            followed_tag_tsquery(&tags).as_deref(),
            Some("htag_cats | htag_my_tag | htag_café | htag_日本語 | htag_ab | htag_dogsx")
        );
        assert_eq!(followed_tag_tsquery(&["é".to_string()]), None);
    }

    /// Runs where a disposable fixture database is configured; skipped otherwise.
    /// Temp tables shadow the real ones, so nothing outside the session changes.
    #[tokio::test]
    async fn indexed_path_finds_tagged_posts_older_than_the_newest_600() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "CREATE TEMP TABLE events (id BIGINT PRIMARY KEY, type TEXT, actor_id TEXT, summary TEXT,
                media_urls TEXT, created_at TEXT, visibility TEXT, object_id TEXT, target_actor TEXT,
                action_taken TEXT);
             CREATE TEMP TABLE ap_search_docs (id BIGSERIAL PRIMARY KEY, source TEXT, source_pk BIGINT,
                object_id TEXT, created_at TEXT, body TEXT,
                body_tsv tsvector GENERATED ALWAYS AS (to_tsvector('simple', body)) STORED);",
        ).await.unwrap();
        let now = chrono::Utc::now();
        let old = (now - chrono::Duration::hours(3)).to_rfc3339();
        db.execute(
            "INSERT INTO events VALUES (1,'Create','https://r.test/users/a','Look #Cats','[]',$1,'public','https://r.test/n/1','','log')",
            &[&old],
        ).await.unwrap();
        db.execute(
            "INSERT INTO ap_search_docs (source,source_pk,object_id,created_at,body) VALUES ('event',1,'https://r.test/n/1',$1,'Look #Cats htag_cats')",
            &[&old],
        ).await.unwrap();
        // 700 newer untagged posts push the tagged one out of a plain newest-600 scan.
        for i in 0..700i64 {
            let ts = (now - chrono::Duration::seconds(i)).to_rfc3339();
            db.execute(
                "INSERT INTO events VALUES ($1,'Create','https://r.test/users/b','plain','[]',$2,'public','','','log')",
                &[&(i + 10), &ts],
            ).await.unwrap();
        }
        let hidden = hidden::HiddenSets::default();
        let items = fetch_followed_tag_events(&db, &["cats".to_string()], &hidden).await.unwrap();
        assert_eq!(items.len(), 1, "the tagged post is found through the index");
        let scan = db.query(FOLLOWED_TAG_SCAN_SQL, &[&(now - chrono::Duration::days(14)).to_rfc3339()]).await.unwrap();
        assert!(scan.iter().all(|r| r.get::<_, i64>(0) != 1), "the old scan missed it");
    }

    /// Non-ASCII followed tags used to be skipped by the tsquery builder and
    /// cut short by the matcher (`#café` read as `caf`), so they never reached Home.
    #[tokio::test]
    async fn unicode_followed_tags_reach_home() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "CREATE TEMP TABLE events (id BIGINT PRIMARY KEY, type TEXT, actor_id TEXT, summary TEXT,
                media_urls TEXT, created_at TEXT, visibility TEXT, object_id TEXT, target_actor TEXT,
                action_taken TEXT);
             CREATE TEMP TABLE ap_search_docs (id BIGSERIAL PRIMARY KEY, source TEXT, source_pk BIGINT,
                object_id TEXT, created_at TEXT, body TEXT,
                body_tsv tsvector GENERATED ALWAYS AS (to_tsvector('simple', body)) STORED);",
        ).await.unwrap();
        let ts = (chrono::Utc::now() - chrono::Duration::hours(1)).to_rfc3339();
        // Bodies as ap_search_fts_normalize_body writes them: text plus htag_<mb_strtolower(tag)>.
        let rows = [
            (1i64, "Morning <a>#Café</a>", "Morning #Café htag_café"),
            (2, "今日は #日本語", "今日は #日本語 htag_日本語"),
            (3, "Just #cafe", "Just #cafe htag_cafe"),
        ];
        for (id, summary, body) in rows {
            db.execute(
                "INSERT INTO events VALUES ($1,'Create','https://r.test/users/a',$2,'[]',$3,'public',$4,'','log')",
                &[&id, &summary, &ts, &format!("https://r.test/n/{id}")],
            ).await.unwrap();
            db.execute(
                "INSERT INTO ap_search_docs (source,source_pk,object_id,created_at,body) VALUES ('event',$1,$2,$3,$4)",
                &[&id, &format!("https://r.test/n/{id}"), &ts, &body],
            ).await.unwrap();
        }
        let hidden = hidden::HiddenSets::default();
        let tags = ["café".to_string(), "日本語".to_string()];
        let mut ids: Vec<String> = fetch_followed_tag_events(&db, &tags, &hidden)
            .await
            .unwrap()
            .into_iter()
            .map(|it| it.object_id)
            .collect();
        ids.sort();
        assert_eq!(ids, vec!["https://r.test/n/1", "https://r.test/n/2"], "#cafe is a different tag");
    }
}

#[cfg(test)]
mod signal_window_tests {
    use super::*;

    #[tokio::test]
    async fn historical_favourites_match_php() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute("CREATE TEMP TABLE masto_favourites (
            id BIGSERIAL PRIMARY KEY, owner_user_id BIGINT, target_actor TEXT, created_at TEXT
        )").await.unwrap();
        let now = 1_800_000_000;
        let cases: Vec<(i64, f64)> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/interest-decay.json"
        )).unwrap();
        for (days, _) in &cases {
            let when = chrono::DateTime::from_timestamp(now - days * 86400, 0).unwrap().to_rfc3339();
            db.execute("INSERT INTO masto_favourites(owner_user_id,target_actor,created_at)
                VALUES (7,$1,$2), (8,$1,$2)", &[&format!("actor{days}/"), &when]).await.unwrap();
        }
        db.batch_execute("INSERT INTO masto_favourites(owner_user_id,target_actor,created_at)
            VALUES (7,'old','2000-01-01T00:00:00Z'),(7,'invalid','unknown')").await.unwrap();
        let weights = favourite_weights_at(&db, 7, now).await;
        assert_eq!(weights.len(), cases.len());
        for (days, expected) in cases {
            assert!((weights[&format!("actor{days}")] - expected).abs() < 1e-9);
        }
    }

    /// Runs where a disposable fixture database is configured; skipped otherwise.
    #[tokio::test]
    async fn impressions_do_not_push_likes_out_of_the_window() {
        let Ok(url) = std::env::var("LIBRARY_FIXTURE_DB") else { return };
        let db = crate::db::connect(&url).await.unwrap();
        db.batch_execute(
            "CREATE TEMP TABLE ap_user_signals (id BIGSERIAL PRIMARY KEY, owner_user_id BIGINT NOT NULL,
                platform TEXT NOT NULL, signal_type TEXT NOT NULL, target_key TEXT NOT NULL,
                weight REAL NOT NULL DEFAULT 1, metadata_json TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL);",
        ).await.unwrap();
        let now = chrono::Utc::now();
        // Older likes first (lower ids), then a long scroll session of impressions.
        let liked = (now - chrono::Duration::days(3)).to_rfc3339();
        for i in 0..5i64 {
            db.execute(
                "INSERT INTO ap_user_signals (owner_user_id,platform,signal_type,target_key,weight,metadata_json,created_at)
                 VALUES (7,'fedi','like',$1,1,'{\"target_actor\":\"https://r.test/users/fav\"}',$2)",
                &[&format!("https://r.test/n/{i}"), &liked],
            ).await.unwrap();
        }
        let seen = (now - chrono::Duration::hours(1)).to_rfc3339();
        db.execute(
            "INSERT INTO ap_user_signals (owner_user_id,platform,signal_type,target_key,weight,metadata_json,created_at)
             SELECT 7,'fedi','impression','https://r.test/s/' || g,1,'{\"target_actor\":\"https://r.test/users/other\"}',$1
             FROM generate_series(1,2500) g",
            &[&seen],
        ).await.unwrap();
        let weights = load_signal_actor_weights(&db, 7).await;
        let fav = *weights.get("https://r.test/users/fav").unwrap_or(&0.0);
        assert!(fav > 5.0, "five likes still count after 2500 newer impressions: {fav}");
        let other = *weights.get("https://r.test/users/other").unwrap_or(&0.0);
        // Passive rows are capped at 500: 500 x -0.03 ~= -15, clamped to -3.
        assert!(other < 0.0 && other >= -3.0, "impressions still add fatigue: {other}");
    }
}

#[cfg(test)]
mod burst_spread_tests {
    use super::*;

    fn e(author: &str, sort: i64) -> (String, i64) {
        (author.to_string(), sort)
    }

    #[test]
    fn shift_curve_matches_decay_and_floor() {
        assert_eq!(burst_shift_secs(0), 0);
        assert_eq!(burst_shift_secs(1), 2700); // x0.625 -> 45 min
        assert_eq!(burst_shift_secs(2), 4050); // x0.4375 -> 67.5 min
        assert!(burst_shift_secs(40) <= 5400 && burst_shift_secs(40) >= 5399); // floor 0.25 -> 90 min
    }

    #[test]
    fn newest_stays_and_earlier_posts_in_a_burst_step_back() {
        let now = 1_000_000;
        // Four separate posts 20 minutes apart, plus another author.
        let entries = vec![
            e("a", now - 60),
            e("a", now - 60 - 1200),
            e("a", now - 60 - 2400),
            e("a", now - 60 - 3600),
            e("b", now - 600),
        ];
        let shifts = burst_shifts(&entries, &HashSet::new(), now);
        assert_eq!(shifts, vec![0, 2700, 4050, burst_shift_secs(3), 0]);
        // The author's own order is kept.
        let sorted: Vec<i64> = entries.iter().zip(&shifts).map(|((_, s), d)| s - d).collect();
        assert!(sorted[0] > sorted[1] && sorted[1] > sorted[2] && sorted[2] > sorted[3]);
    }

    #[test]
    fn a_thread_posted_in_one_go_moves_together() {
        let now = 1_000_000;
        // Newer standalone post, then a 3-post thread a bit earlier, 1 minute apart.
        let entries = vec![
            e("a", now - 100),
            e("a", now - 2000),
            e("a", now - 2060),
            e("a", now - 2120),
        ];
        let shifts = burst_shifts(&entries, &HashSet::new(), now);
        assert_eq!(shifts, vec![0, 2700, 2700, 2700]);
    }

    #[test]
    fn spaced_out_posts_self_and_old_posts_are_untouched() {
        let now = 1_000_000;
        let entries = vec![
            e("a", now - 60),
            e("a", now - 60 - 4 * 3600), // outside the 3 h window
            e("me", now - 60),
            e("me", now - 120 - 600),
            e("c", now - 200_000),
            e("c", now - 200_100),
            e("", now - 10),
            e("", now - 20),
        ];
        let exempt: HashSet<String> = ["me".to_string()].into_iter().collect();
        assert_eq!(burst_shifts(&entries, &exempt, now), vec![0; 8]);
    }
}

#[cfg(test)]
mod signal_at_uri_tests {
    use super::signal_did_from_at_uri;

    #[test]
    fn bluesky_post_uri_yields_author_did() {
        assert_eq!(
            signal_did_from_at_uri("at://did:plc:abc123xyz/app.bsky.feed.post/3kq2"),
            "did:plc:abc123xyz"
        );
        assert_eq!(
            signal_did_from_at_uri("at://did:web:feed.example.com/app.bsky.feed.post/x"),
            "did:web:feed.example.com"
        );
    }

    #[test]
    fn other_shapes_yield_nothing() {
        for bad in ["", "https://r.test/n/1", "at://did:plc:abc", "at://alice.bsky.social/app.bsky.feed.post/x", "at://did:plc:a b/x/y"] {
            assert_eq!(signal_did_from_at_uri(bad), "", "{bad}");
        }
    }
}

#[cfg(test)]
mod feed_pick_tests {
    use super::feed_picks_from_doc;
    use serde_json::json;

    #[test]
    fn reads_post_uris_only() {
        let doc = json!({"items": [
            {"uri": "at://did:plc:a/app.bsky.feed.post/1", "feed": "at://did:plc:f/app.bsky.feed.generator/x"},
            {"uri": "at://did:plc:a/app.bsky.feed.like/2"},
            {"uri": "https://example.com/x"},
            {"nope": 1}
        ]});
        let got = feed_picks_from_doc(Some(&doc));
        assert_eq!(got.len(), 1);
        assert!(got.contains("at://did:plc:a/app.bsky.feed.post/1"));
        assert!(feed_picks_from_doc(None).is_empty());
        assert!(feed_picks_from_doc(Some(&json!({"items": "x"}))).is_empty());
    }
}

#[cfg(test)]
mod nostr_rank_tests {
    use super::*;
    use crate::nostr::home::NostrKey;

    fn key(id: &str, author: &str, sort: i64) -> NostrKey {
        NostrKey { id: id.into(), sort, author: author.into(), text: String::new(), note: id.into() }
    }

    #[test]
    fn nostr_likes_and_reposts_become_decayed_author_weights() {
        let now = 1_800_000_000;
        let w = nostr_weights_from(
            vec![("aa".to_string(), now, 1.4), ("aa".to_string(), now, 1.2), ("bb".to_string(), now - 28 * 86_400, 1.4), (String::new(), now, 1.4)].into_iter(),
            now,
        );
        assert!((w["nostr:aa"] - 2.6).abs() < 1e-9);
        assert!(w["nostr:bb"] < 0.2, "four weeks old fades");
        assert_eq!(w.len(), 2);
    }

    #[test]
    fn affinity_lifts_only_recent_notes_by_liked_authors() {
        let now = 1_800_000_000;
        let weights: HashMap<String, f64> = [("nostr:aa".to_string(), 2.6)].into_iter().collect();
        let mut keys = vec![key("1", "aa", now - 600), key("2", "bb", now - 600), key("3", "aa", now - 3 * 86_400)];
        stamp_nostr_affinity(&mut keys, &weights, now);
        assert_eq!(keys[0].sort, now - 600 + affinity_bonus(2.6, 0));
        assert!(keys[0].sort > now - 600);
        assert_eq!(keys[1].sort, now - 600, "no engagement, no lift");
        assert_eq!(keys[2].sort, now - 3 * 86_400, "older than 48 hours, no lift");
    }

    #[test]
    fn a_nostr_burst_is_spread_but_the_owner_is_exempt() {
        let now = chrono::Utc::now().timestamp();
        let mut keys: Vec<NostrKey> = (0..6).map(|i| key(&format!("a{i}"), "aa", now - 600 * i)).collect();
        keys.extend((0..6).map(|i| key(&format!("m{i}"), "me", now - 600 * i)));
        let before: Vec<i64> = keys.iter().map(|k| k.sort).collect();
        apply_nostr_burst_spread(&mut keys, Some("me"));
        assert!(keys[..6].iter().zip(&before[..6]).any(|(k, b)| k.sort < *b), "busy author pushed down");
        assert!(keys[6..].iter().zip(&before[6..]).all(|(k, b)| k.sort == *b), "own notes untouched");
    }
}

#[cfg(test)]
mod head_horizon_tests {
    use super::*;

    const DAY: i64 = 86_400;

    fn row(id: &str, sort: i64) -> Value {
        json!({"k": "event", "id": id, "s": "fediverse", "sort": sort})
    }

    #[test]
    fn coverage_is_the_newest_point_a_capped_author_stops() {
        let now = 1_800_000_000;
        let mut cov = CapCoverage::default();
        // Busy account: 25 posts over the last day. Complete back to 1 day ago.
        for i in 0..PER_ACTOR_CAP as i64 {
            cov.see("https://a.example/users/busy/", now - i * (DAY / 25));
        }
        // Quiet account: 25 posts over the last 60 days. Complete back to 60 days.
        for i in 0..PER_ACTOR_CAP as i64 {
            cov.see("https://b.example/users/quiet", now - i * (60 * DAY / 25));
        }
        // Account under the cap is complete all the way down.
        cov.see("https://c.example/users/rare", now - 300 * DAY);
        let busy_oldest = now - 24 * (DAY / 25);
        assert_eq!(cov.boundary(), Some(busy_oldest));
    }

    #[test]
    fn no_capped_author_means_no_horizon() {
        let mut cov = CapCoverage::default();
        cov.see("https://c.example/users/rare", 1_000);
        assert_eq!(cov.boundary(), None);
        assert_eq!(home_head_horizon(&[cov.boundary(), None], 2_000_000_000), None);
    }

    #[test]
    fn horizon_keeps_at_least_six_hours_of_head() {
        let now = 1_800_000_000;
        // A bot filled 25 posts in the last hour.
        assert_eq!(
            home_head_horizon(&[Some(now - 3600), None], now),
            Some(now - HOME_HEAD_MIN_DEPTH_SECS)
        );
        // Bluesky stops 3 days back, fediverse 2 days back: the newer wins.
        assert_eq!(
            home_head_horizon(&[Some(now - 2 * DAY), Some(now - 3 * DAY)], now),
            Some(now - 2 * DAY)
        );
    }

    #[test]
    fn trim_drops_the_sparse_old_tail_only() {
        let now = 1_800_000_000;
        let mut ranked = vec![
            row("1", now - 60),
            row("2", now - DAY),
            row("3", now - 40 * DAY),
            row("4", now - 60 * DAY),
        ];
        trim_ranked_below(&mut ranked, now - 2 * DAY);
        let ids: Vec<&str> = ranked.iter().map(|r| r["id"].as_str().unwrap()).collect();
        assert_eq!(ids, vec!["1", "2"]);
    }

    #[test]
    fn trim_never_empties_the_head() {
        let now = 1_800_000_000;
        let mut ranked = vec![row("1", now - 40 * DAY), row("2", now - 60 * DAY)];
        trim_ranked_below(&mut ranked, now - DAY);
        assert_eq!(ranked.len(), 2);
    }
}
