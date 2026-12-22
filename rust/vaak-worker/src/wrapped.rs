//! VAAK Wrapped: one account's year in review, across the fediverse, Bluesky
//! and Nostr.
//!
//! PHP owns the session and calls `/internal/wrapped/render` (admin-read
//! token) with the signed-in owner, the year and the browser's UTC offset.
//! Everything here is read-only:
//! - own posts: `outbox_notes` under the owner's actor id
//! - what came back: `mentions` (likes, boosts, quotes, replies, emoji
//!   reactions and zaps from every network land there, owner-scoped)
//! - new followers: `events` Follow rows aimed at the owner
//! - what the owner gave: `masto_favourites` / `masto_reblogs`
//! - top artists: ListenBrainz public stats, when the account linked one
//!
//! The share button fills the composer with a short summary; nothing is
//! posted until the owner sends it.
use anyhow::{bail, Result};
use axum::{body::Bytes, http::{HeaderMap, StatusCode}, response::{IntoResponse, Response}};
use chrono::{Datelike, Duration, NaiveDate, TimeZone, Timelike, Utc};
use serde::Deserialize;
use serde_json::json;
use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::{LazyLock, Mutex};
use std::time::Instant;

use crate::blog::esc;

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Request {
    protocol_version: u8,
    owner_id: i64,
    year: i32,
    /// JavaScript `getTimezoneOffset()`: minutes to add to local time for UTC.
    #[serde(default)]
    tz_offset_min: i32,
}

pub(crate) async fn render_route(cfg: &crate::config::Config, headers: HeaderMap, bytes: Bytes) -> Response {
    if !crate::admin_read::token_ok(&headers) {
        return StatusCode::UNAUTHORIZED.into_response();
    }
    let Ok(req) = serde_json::from_slice::<Request>(&bytes) else {
        return StatusCode::BAD_REQUEST.into_response();
    };
    if req.protocol_version != 1 || req.owner_id < 1 || !(2018..=2100).contains(&req.year) || req.tz_offset_min.abs() > 14 * 60 {
        return StatusCode::BAD_REQUEST.into_response();
    }
    match render(cfg, &req).await {
        Ok(html) => (StatusCode::OK, axum::Json(json!({"protocol_version": 1, "html": html}))).into_response(),
        Err(e) => {
            tracing::info!(error = %e, "wrapped render failed");
            (StatusCode::UNPROCESSABLE_ENTITY, axum::Json(json!({"fallback": true}))).into_response()
        }
    }
}

#[derive(Default, Debug, Clone, Copy, PartialEq)]
pub(crate) struct Received {
    likes: i64,
    boosts: i64,
    quotes: i64,
    replies: i64,
    reactions: i64,
    zaps: i64,
}

impl Received {
    fn total(&self) -> i64 { self.likes + self.boosts + self.quotes + self.replies + self.reactions + self.zaps }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub(crate) enum Network { Fediverse, Bluesky, Nostr }

impl Network {
    fn label(self) -> &'static str {
        match self { Network::Fediverse => "Fediverse", Network::Bluesky => "Bluesky", Network::Nostr => "Nostr" }
    }
}

/// Which network a `mentions` row came from (same tests as PHP
/// `ap_masto_mention_is_bluesky` / `ap_masto_mention_is_nostr`).
pub(crate) fn network_of(activity_id: &str, actor_id: &str, object_id: &str) -> Network {
    if activity_id.starts_with("nostr:") || actor_id.starts_with("https://njump.me/") || object_id.starts_with("https://njump.me/") {
        return Network::Nostr;
    }
    if activity_id.starts_with("at://") || actor_id.starts_with("https://bsky.app/") || object_id.starts_with("https://bsky.app/") || object_id.starts_with("bsky:") || actor_id.starts_with("did:") {
        return Network::Bluesky;
    }
    Network::Fediverse
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Kind { Like, Boost, Quote, Reply, Reaction, Zap }

/// What one `mentions` row is, or None for rows Wrapped doesn't count
/// (follows, bites, updates, plain mentions that aren't replies).
pub(crate) fn kind_of(activity_type: &str, object_id: &str, in_reply_to: &str) -> Option<Kind> {
    let a = activity_type.to_ascii_lowercase();
    if a == "zap" || object_id.contains("#zap-") {
        return Some(Kind::Zap);
    }
    if a == "emojireact" || object_id.contains("#emojireact-") {
        return Some(Kind::Reaction);
    }
    if a == "like" || object_id.contains("#like-") {
        return Some(Kind::Like);
    }
    if a == "announce" || object_id.contains("#reblog-") {
        return Some(Kind::Boost);
    }
    if a == "quote" || a == "quotepost" || object_id.contains("#quote-") {
        return Some(Kind::Quote);
    }
    if !in_reply_to.is_empty() && matches!(a.as_str(), "create" | "mention" | "") {
        return Some(Kind::Reply);
    }
    None
}

/// Local time of an ISO timestamp (stored as text) for a browser offset.
pub(crate) fn local_time(iso: &str, tz_offset_min: i32) -> Option<chrono::NaiveDateTime> {
    let t = chrono::DateTime::parse_from_rfc3339(iso.trim()).ok()?;
    Some((t.with_timezone(&Utc) - Duration::minutes(tz_offset_min as i64)).naive_utc())
}

/// Longest run of consecutive days with at least one post.
pub(crate) fn longest_streak(days: &HashSet<NaiveDate>) -> i64 {
    let mut best = 0i64;
    for d in days {
        if days.contains(&(*d - Duration::days(1))) {
            continue;
        }
        let mut n = 1i64;
        let mut next = *d + Duration::days(1);
        while days.contains(&next) {
            n += 1;
            next += Duration::days(1);
        }
        best = best.max(n);
    }
    best
}

fn plain(html: &str) -> String {
    let text = crate::html_entities::decode(&crate::hashtags::strip_tags(html));
    text.split_whitespace().collect::<Vec<_>>().join(" ")
}

fn excerpt(text: &str, max: usize) -> String {
    if text.chars().count() <= max {
        return text.to_string();
    }
    let cut: String = text.chars().take(max).collect();
    format!("{}…", cut.trim_end())
}

fn fmt_n(n: i64) -> String {
    let s = n.abs().to_string();
    let mut out = String::new();
    for (i, c) in s.chars().enumerate() {
        if i > 0 && (s.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(c);
    }
    if n < 0 { format!("-{out}") } else { out }
}

struct Person { actor: String, name: String, handle: String, avatar: String, count: i64 }
struct TopPost { id: String, text: String, r: Received }

struct Data {
    year: i32,
    actor_key: String,
    posts: i64,
    replies_written: i64,
    received: Received,
    by_network: BTreeMap<Network, i64>,
    followers_new: i64,
    likes_given: i64,
    boosts_given: i64,
    months: [i64; 12],
    hours: [i64; 24],
    weekdays: [i64; 7],
    streak: i64,
    active_days: i64,
    tags: Vec<(String, i64)>,
    top_posts: Vec<TopPost>,
    people: Vec<Person>,
    artists: Vec<(String, i64)>,
    years: Vec<i32>,
}

/// Text bounds a day wider than the year each side; rows are then kept by
/// their local time, so a post at 11 PM on Dec 31 stays in its own year.
fn year_bounds(year: i32) -> Result<(String, String)> {
    let start = Utc.with_ymd_and_hms(year, 1, 1, 0, 0, 0).single().ok_or_else(|| anyhow::anyhow!("wrapped year"))?;
    let end = Utc.with_ymd_and_hms(year + 1, 1, 1, 0, 0, 0).single().ok_or_else(|| anyhow::anyhow!("wrapped year"))?;
    Ok(((start - Duration::days(1)).format("%Y-%m-%d").to_string(), (end + Duration::days(1)).format("%Y-%m-%d").to_string()))
}

async fn collect(cfg: &crate::config::Config, req: &Request) -> Result<Data> {
    let db = crate::db::connect(&cfg.database_url).await?;
    let Some(user) = db
        .query_opt("SELECT rtrim(actor_id,'/'), actor_key FROM ap_users WHERE id=$1 AND disabled_at IS NULL", &[&req.owner_id])
        .await?
    else {
        bail!("wrapped owner");
    };
    let actor: String = user.get(0);
    let actor_key: String = user.get(1);
    if !actor.starts_with("https://") {
        bail!("wrapped actor");
    }
    let tz = req.tz_offset_min;
    let in_year = |iso: &str| local_time(iso, tz).filter(|t| t.year() == req.year);
    let (lo, hi) = year_bounds(req.year)?;
    let prefix_notes = format!("{actor}/notes/%");
    let prefix_statuses = format!("{actor}/statuses/%");

    // Own posts.
    let rows = db
        .query(
            "SELECT id, published, content, COALESCE(in_reply_to,'') FROM outbox_notes
              WHERE (id LIKE $1 OR id LIKE $2) AND published >= $3 AND published < $4
                AND COALESCE(kind,'compose') <> 'blog'",
            &[&prefix_notes, &prefix_statuses, &lo, &hi],
        )
        .await?;
    let mut posts = 0i64;
    let mut replies_written = 0i64;
    let mut months = [0i64; 12];
    let mut hours = [0i64; 24];
    let mut weekdays = [0i64; 7];
    let mut days = HashSet::new();
    let mut tag_counts: HashMap<String, i64> = HashMap::new();
    let mut own_text: HashMap<String, String> = HashMap::new();
    for r in &rows {
        let id: String = r.get(0);
        let published: String = r.get(1);
        let Some(t) = in_year(&published) else { continue };
        let content: String = r.get(2);
        let reply_to: String = r.get(3);
        posts += 1;
        if !reply_to.is_empty() {
            replies_written += 1;
        }
        months[t.month0() as usize] += 1;
        hours[t.hour() as usize] += 1;
        weekdays[t.weekday().num_days_from_monday() as usize] += 1;
        days.insert(t.date());
        for tag in crate::hashtags::extract(&content) {
            *tag_counts.entry(tag).or_default() += 1;
        }
        own_text.insert(id.trim_end_matches('/').to_string(), content);
    }

    // What came back.
    let rows = db
        .query(
            "SELECT COALESCE(activity_type,''), COALESCE(activity_id,''), COALESCE(actor_id,''), COALESCE(object_id,''),
                    COALESCE(in_reply_to,''), created_at
               FROM mentions
              WHERE owner_user_id=$1 AND deleted_at IS NULL AND created_at >= $2 AND created_at < $3",
            &[&req.owner_id, &lo, &hi],
        )
        .await?;
    let mut received = Received::default();
    let mut by_network: BTreeMap<Network, i64> = BTreeMap::new();
    let mut per_post: HashMap<String, Received> = HashMap::new();
    let mut per_actor: HashMap<String, i64> = HashMap::new();
    for r in &rows {
        let created: String = r.get(5);
        if in_year(&created).is_none() {
            continue;
        }
        let (atype, aid, who, object, reply_to): (String, String, String, String, String) = (r.get(0), r.get(1), r.get(2), r.get(3), r.get(4));
        let who = who.trim_end_matches('/').to_string();
        if who.is_empty() || who == actor {
            continue;
        }
        let Some(kind) = kind_of(&atype, &object, &reply_to) else { continue };
        let target = match kind {
            Kind::Reply => reply_to.trim_end_matches('/').to_string(),
            _ => object.split('#').next().unwrap_or("").trim_end_matches('/').to_string(),
        };
        let slot = |r: &mut Received| match kind {
            Kind::Like => r.likes += 1,
            Kind::Boost => r.boosts += 1,
            Kind::Quote => r.quotes += 1,
            Kind::Reply => r.replies += 1,
            Kind::Reaction => r.reactions += 1,
            Kind::Zap => r.zaps += 1,
        };
        slot(&mut received);
        *by_network.entry(network_of(&aid, &who, &object)).or_default() += 1;
        *per_actor.entry(who).or_default() += 1;
        if target.starts_with(&format!("{actor}/")) {
            slot(per_post.entry(target).or_default());
        }
    }

    let followers_new: i64 = db
        .query_one(
            "SELECT COUNT(DISTINCT actor_id)::bigint FROM events
              WHERE type='Follow' AND rtrim(COALESCE(target_actor,''),'/')=$1 AND created_at >= $2 AND created_at < $3",
            &[&actor, &format!("{}-01-01", req.year), &format!("{}-01-01", req.year + 1)],
        )
        .await
        .map(|r| r.get(0))
        .unwrap_or(0);
    let year_lo = format!("{}-01-01", req.year);
    let year_hi = format!("{}-01-01", req.year + 1);
    let likes_given: i64 = db
        .query_one("SELECT COUNT(*)::bigint FROM masto_favourites WHERE owner_user_id=$1 AND created_at >= $2 AND created_at < $3", &[&req.owner_id, &year_lo, &year_hi])
        .await
        .map(|r| r.get(0))
        .unwrap_or(0);
    let boosts_given: i64 = db
        .query_one("SELECT COUNT(*)::bigint FROM masto_reblogs WHERE owner_user_id=$1 AND created_at >= $2 AND created_at < $3", &[&req.owner_id, &year_lo, &year_hi])
        .await
        .map(|r| r.get(0))
        .unwrap_or(0);

    // Top posts: likes + 2 x (boosts, replies, quotes), like Trending.
    let mut ranked: Vec<(String, Received)> = per_post.into_iter().collect();
    ranked.sort_by(|a, b| score(&b.1).cmp(&score(&a.1)).then_with(|| a.0.cmp(&b.0)));
    ranked.truncate(5);
    let missing: Vec<String> = ranked.iter().filter(|(id, _)| !own_text.contains_key(id)).map(|(id, _)| id.clone()).collect();
    if !missing.is_empty() {
        for r in db.query("SELECT rtrim(id,'/'), content FROM outbox_notes WHERE rtrim(id,'/') = ANY($1)", &[&missing]).await.unwrap_or_default() {
            own_text.insert(r.get(0), r.get(1));
        }
    }
    let top_posts = ranked
        .into_iter()
        .map(|(id, r)| TopPost { text: own_text.get(&id).map(|c| plain(c)).unwrap_or_default(), id, r })
        .collect();

    // People who showed up most.
    let mut people: Vec<(String, i64)> = per_actor.into_iter().collect();
    people.sort_by(|a, b| b.1.cmp(&a.1).then_with(|| a.0.cmp(&b.0)));
    people.truncate(8);
    let ids: Vec<String> = people.iter().flat_map(|(a, _)| [a.clone(), format!("{a}/")]).collect();
    let mut cached: HashMap<String, (String, String, String, String)> = HashMap::new();
    for r in db
        .query(
            "SELECT rtrim(actor_id,'/'), COALESCE(display_name,''), COALESCE(username,''), COALESCE(host,''), COALESCE(icon_source_url,'')
               FROM remote_actors WHERE actor_id = ANY($1)",
            &[&ids],
        )
        .await
        .unwrap_or_default()
    {
        cached.insert(r.get(0), (r.get(1), r.get(2), r.get(3), r.get(4)));
    }
    let people = people
        .into_iter()
        .map(|(a, count)| {
            let (name, user, host, icon) = cached.get(&a).cloned().unwrap_or_default();
            let handle = if user.is_empty() { a.clone() } else if host.is_empty() || user.contains('.') && host == "bsky.app" { format!("@{user}") } else { format!("@{user}@{host}") };
            Person { name: if name.trim().is_empty() { handle.clone() } else { name }, handle, avatar: if icon.starts_with("https://") { icon } else { String::new() }, actor: a, count }
        })
        .collect();

    let mut tags: Vec<(String, i64)> = tag_counts.into_iter().collect();
    tags.sort_by(|a, b| b.1.cmp(&a.1).then_with(|| a.0.cmp(&b.0)));
    tags.truncate(10);

    let lb: Option<String> = db
        .query_opt("SELECT lb_username FROM ap_listenbrainz_links WHERE owner_user_id=$1", &[&req.owner_id])
        .await
        .ok()
        .flatten()
        .map(|r| r.get(0));
    let artists = match lb {
        Some(u) if !u.trim().is_empty() => top_artists(u.trim(), req.year).await,
        _ => Vec::new(),
    };

    let mut years: Vec<i32> = db
        .query(
            "SELECT DISTINCT substr(published,1,4) FROM outbox_notes WHERE (id LIKE $1 OR id LIKE $2) AND published ~ '^[0-9]{4}-'",
            &[&prefix_notes, &prefix_statuses],
        )
        .await
        .unwrap_or_default()
        .into_iter()
        .filter_map(|r| r.get::<_, String>(0).parse().ok())
        .collect();
    years.sort_unstable_by(|a, b| b.cmp(a));

    Ok(Data {
        year: req.year,
        actor_key,
        posts,
        replies_written,
        received,
        by_network,
        followers_new,
        likes_given,
        boosts_given,
        months,
        hours,
        weekdays,
        streak: longest_streak(&days),
        active_days: days.len() as i64,
        tags,
        top_posts,
        people,
        artists,
        years,
    })
}

fn score(r: &Received) -> i64 { r.likes + r.reactions + r.zaps + 2 * (r.boosts + r.replies + r.quotes) }

/// ListenBrainz ranges are relative to today: `this_year` for the current
/// year, `year` for the one before. Older years have no public stat.
fn lb_range(year: i32, now_year: i32) -> Option<&'static str> {
    if year == now_year { Some("this_year") } else if year == now_year - 1 { Some("year") } else { None }
}

type Artists = Vec<(String, i64)>;
static LB_CACHE: LazyLock<Mutex<HashMap<String, (Instant, Artists)>>> = LazyLock::new(|| Mutex::new(HashMap::new()));

async fn top_artists(user: &str, year: i32) -> Vec<(String, i64)> {
    let Some(range) = lb_range(year, Utc::now().year()) else { return Vec::new() };
    if user.len() > 64 || !user.bytes().all(|b| b.is_ascii_alphanumeric() || b"_-.".contains(&b)) {
        return Vec::new();
    }
    let key = format!("{user}|{range}");
    if let Some((at, v)) = LB_CACHE.lock().ok().and_then(|c| c.get(&key).cloned()) {
        if at.elapsed().as_secs() < 6 * 3600 {
            return v;
        }
    }
    let url = format!("https://api.listenbrainz.org/1/stats/user/{user}/artists?range={range}&count=5");
    let client = match reqwest::Client::builder().timeout(std::time::Duration::from_millis(2500)).build() {
        Ok(c) => c,
        Err(_) => return Vec::new(),
    };
    let out: Vec<(String, i64)> = match client.get(&url).header("User-Agent", "VAAK Wrapped (+https://github.com/cmdr-nova/VAAK)").send().await {
        Ok(resp) if resp.status().is_success() => resp
            .json::<serde_json::Value>()
            .await
            .ok()
            .and_then(|v| v.pointer("/payload/artists").and_then(|a| a.as_array()).cloned())
            .unwrap_or_default()
            .iter()
            .filter_map(|a| Some((a.get("artist_name")?.as_str()?.to_string(), a.get("listen_count")?.as_i64()?)))
            .take(5)
            .collect(),
        _ => Vec::new(),
    };
    if let Ok(mut c) = LB_CACHE.lock() {
        c.insert(key, (Instant::now(), out.clone()));
    }
    out
}

const MONTHS: [&str; 12] = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const DAYS: [&str; 7] = ["Mondays", "Tuesdays", "Wednesdays", "Thursdays", "Fridays", "Saturdays", "Sundays"];

fn hour_label(h: usize) -> String {
    match h {
        0 => "midnight".into(),
        12 => "noon".into(),
        1..=11 => format!("{h} AM"),
        _ => format!("{} PM", h - 12),
    }
}

fn bars(values: &[i64], labels: &[String], class: &str) -> String {
    let max = values.iter().copied().max().unwrap_or(0).max(1);
    let mut h = format!(r#"<div class="wrapped-bars {class}" role="img" aria-label="{}">"#, esc(&labels.iter().zip(values).map(|(l, v)| format!("{l}: {v}")).collect::<Vec<_>>().join(", ")));
    for (v, l) in values.iter().zip(labels) {
        let pct = (*v as f64 / max as f64 * 100.0).round() as i64;
        h.push_str(&format!(r#"<div class="wrapped-bar" title="{}: {}"><span style="height:{}%"></span><b>{}</b></div>"#, esc(l), fmt_n(*v), pct.max(if *v > 0 { 4 } else { 0 }), esc(l)));
    }
    h.push_str("</div>");
    h
}

/// The share text the composer gets.
fn share_text(d: &Data) -> String {
    let mut parts = vec![format!("My {} on VAAK:", d.year), format!("📝 {} posts", fmt_n(d.posts))];
    if d.received.likes + d.received.reactions > 0 {
        parts.push(format!("❤️ {} likes", fmt_n(d.received.likes + d.received.reactions)));
    }
    if d.received.boosts > 0 {
        parts.push(format!("🔁 {} boosts", fmt_n(d.received.boosts)));
    }
    if d.followers_new > 0 {
        parts.push(format!("👋 {} new followers", fmt_n(d.followers_new)));
    }
    if d.streak > 1 {
        parts.push(format!("🔥 {}-day posting streak", d.streak));
    }
    if let Some((t, _)) = d.tags.first() {
        parts.push(format!("Top tag: #{t}"));
    }
    if let Some((a, _)) = d.artists.first() {
        parts.push(format!("🎵 Most played: {a}"));
    }
    format!("{}\n\n#VAAKWrapped", parts.join("\n"))
}

fn paint(d: &Data) -> String {
    let mut h = String::from(r#"<section class="wrapped" aria-labelledby="wrapped-title">"#);
    h.push_str(&format!(
        r#"<header class="wrapped-hero"><p class="wrapped-kicker">VAAK Wrapped</p><h1 id="wrapped-title">Your {}</h1><p class="meta">Everything that happened on @{} across the fediverse, Bluesky and Nostr.</p>"#,
        d.year,
        esc(&d.actor_key)
    ));
    if d.years.len() > 1 {
        h.push_str(r#"<nav class="wrapped-years" aria-label="Pick a year">"#);
        for y in &d.years {
            if *y == d.year {
                h.push_str(&format!(r#"<span class="active" aria-current="page">{y}</span>"#));
            } else {
                h.push_str(&format!(r#"<a href="/vaak/?view=wrapped&amp;year={y}">{y}</a>"#));
            }
        }
        h.push_str("</nav>");
    }
    h.push_str("</header>");

    if d.posts == 0 && d.received.total() == 0 {
        h.push_str(r#"<div class="empty">Nothing here for this year yet. Post something and come back!</div></section>"#);
        return h;
    }

    h.push_str(r#"<div class="stat-grid wrapped-stats">"#);
    for (n, l) in [
        (d.posts, "posts"),
        (d.received.likes + d.received.reactions, "likes &amp; reactions"),
        (d.received.boosts, "boosts"),
        (d.received.replies, "replies to you"),
        (d.received.quotes, "quotes"),
        (d.followers_new, "new followers"),
        (d.active_days, "days you posted"),
        (d.streak, "day best streak"),
    ] {
        h.push_str(&format!(r#"<div class="stat"><div class="n">{}</div><div class="l">{l}</div></div>"#, fmt_n(n)));
    }
    h.push_str("</div>");
    if d.received.zaps > 0 {
        h.push_str(&format!(r#"<p class="meta wrapped-note">⚡ {} zaps on Nostr too.</p>"#, fmt_n(d.received.zaps)));
    }
    if d.likes_given + d.boosts_given > 0 {
        h.push_str(&format!(
            r#"<p class="meta wrapped-note">You gave back {} likes and {} boosts. You wrote {} replies.</p>"#,
            fmt_n(d.likes_given),
            fmt_n(d.boosts_given),
            fmt_n(d.replies_written)
        ));
    }

    // Where the love came from.
    let net_total: i64 = d.by_network.values().sum();
    if net_total > 0 {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>Where it came from</h3><div class="wrapped-split">"#);
        for (n, c) in &d.by_network {
            let pct = (*c as f64 / net_total as f64 * 100.0).round() as i64;
            h.push_str(&format!(
                r#"<div class="wrapped-split-row wrapped-net-{}"><span>{}</span><span class="wrapped-split-bar"><i style="width:{}%"></i></span><b>{}%</b></div>"#,
                n.label().to_ascii_lowercase(),
                n.label(),
                pct.max(1),
                pct
            ));
        }
        h.push_str("</div></div>");
    }

    if !d.top_posts.is_empty() {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>Your biggest posts</h3><ol class="wrapped-posts">"#);
        for p in &d.top_posts {
            let href = crate::library::actions::in_app_status_href(&p.id, "wrapped");
            let text = if p.text.is_empty() { "(media post)".to_string() } else { excerpt(&p.text, 180) };
            let mut bits = Vec::new();
            if p.r.likes + p.r.reactions > 0 { bits.push(format!("❤️ {}", fmt_n(p.r.likes + p.r.reactions))); }
            if p.r.boosts > 0 { bits.push(format!("🔁 {}", fmt_n(p.r.boosts))); }
            if p.r.replies > 0 { bits.push(format!("💬 {}", fmt_n(p.r.replies))); }
            if p.r.quotes > 0 { bits.push(format!("❝ {}", fmt_n(p.r.quotes))); }
            h.push_str(&format!(r#"<li><a href="{}">{}</a><span class="meta">{}</span></li>"#, esc(&href), esc(&text), bits.join(" · ")));
        }
        h.push_str("</ol></div>");
    }

    if !d.people.is_empty() {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>Your people</h3><p class="meta">Who liked, boosted and replied the most.</p><ul class="wrapped-people">"#);
        for p in &d.people {
            let href = format!("/vaak/?view=remote_profile&actor={}", crate::library::actions::query(&p.actor));
            let face = if p.avatar.is_empty() {
                r#"<span class="wrapped-face wrapped-face-empty" aria-hidden="true"></span>"#.to_string()
            } else {
                format!(r#"<img class="wrapped-face" src="{}" alt="" loading="lazy" referrerpolicy="no-referrer">"#, esc(&p.avatar))
            };
            h.push_str(&format!(
                r#"<li><a href="{}">{face}<span class="wrapped-who"><b>{}</b><span class="meta">{}</span></span><span class="wrapped-count">{}</span></a></li>"#,
                esc(&href),
                esc(&p.name),
                esc(&p.handle),
                fmt_n(p.count)
            ));
        }
        h.push_str("</ul></div>");
    }

    if d.posts > 0 {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>Your rhythm</h3>"#);
        let busiest_month = d.months.iter().enumerate().max_by_key(|(i, v)| (**v, -(*i as i64))).map(|(i, _)| i).unwrap_or(0);
        let busiest_hour = d.hours.iter().enumerate().max_by_key(|(i, v)| (**v, -(*i as i64))).map(|(i, _)| i).unwrap_or(0);
        let busiest_day = d.weekdays.iter().enumerate().max_by_key(|(i, v)| (**v, -(*i as i64))).map(|(i, _)| i).unwrap_or(0);
        h.push_str(&format!(
            r#"<p>Busiest month: <b>{}</b>. You post most on <b>{}</b>, and around <b>{}</b>.</p>"#,
            MONTHS[busiest_month],
            DAYS[busiest_day],
            hour_label(busiest_hour)
        ));
        let month_labels: Vec<String> = MONTHS.iter().map(|m| m.to_string()).collect();
        h.push_str(&bars(&d.months, &month_labels, "wrapped-months"));
        let hour_labels: Vec<String> = (0..24).map(|i| if i % 6 == 0 { hour_label(i) } else { String::new() }).collect();
        h.push_str(&bars(&d.hours, &hour_labels, "wrapped-hours"));
        h.push_str("</div>");
    }

    if !d.tags.is_empty() {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>Your hashtags</h3><div class="wrapped-tags">"#);
        for (t, n) in &d.tags {
            h.push_str(&format!(
                r#"<a class="tag" href="/vaak/?view=tags&amp;tag={}">#{} <span class="meta">{}</span></a>"#,
                crate::library::actions::query(t),
                esc(t),
                fmt_n(*n)
            ));
        }
        h.push_str("</div></div>");
    }

    if !d.artists.is_empty() {
        h.push_str(r#"<div class="side-card wrapped-card"><h3>🎵 On repeat</h3><ol class="wrapped-artists">"#);
        for (a, n) in &d.artists {
            h.push_str(&format!(r#"<li><b>{}</b> <span class="meta">{} listens</span></li>"#, esc(a), fmt_n(*n)));
        }
        h.push_str(r#"</ol><p class="meta">From ListenBrainz.</p></div>"#);
    }

    h.push_str(&format!(
        r#"<div class="wrapped-share"><button type="button" class="btn btn-primary" data-vaak-compose-text="{}">Share your Wrapped</button><span class="meta">Opens the composer. Nothing posts until you send it.</span></div>"#,
        esc(&share_text(d))
    ));
    h.push_str("</section>");
    h
}

async fn render(cfg: &crate::config::Config, req: &Request) -> Result<String> {
    let d = collect(cfg, req).await?;
    Ok(paint(&d))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn kinds_follow_the_mentions_row_shapes() {
        assert_eq!(kind_of("Like", "https://x/n/1#like-abc", ""), Some(Kind::Like));
        assert_eq!(kind_of("", "https://x/n/1#reblog-abc", ""), Some(Kind::Boost));
        assert_eq!(kind_of("Quote", "https://y/p/2", ""), Some(Kind::Quote));
        assert_eq!(kind_of("Create", "https://y/p/2", "https://x/n/1"), Some(Kind::Reply));
        assert_eq!(kind_of("Create", "https://y/p/2", ""), None);
        assert_eq!(kind_of("EmojiReact", "https://x/n/1#emojireact-1", ""), Some(Kind::Reaction));
        assert_eq!(kind_of("zap", "note1#zap-21s9", ""), Some(Kind::Zap));
        assert_eq!(kind_of("Follow", "https://y/f/1", ""), None);
    }

    #[test]
    fn networks_match_php_prefix_tests() {
        assert_eq!(network_of("at://did:plc:a/app.bsky.feed.like/1", "https://bsky.app/profile/did:plc:a", ""), Network::Bluesky);
        assert_eq!(network_of("nostr:abc", "", ""), Network::Nostr);
        assert_eq!(network_of("https://m.test/a/1", "https://m.test/users/a", "https://x/n/1#like-1"), Network::Fediverse);
    }

    #[test]
    fn local_time_shifts_by_browser_offset() {
        // New York in winter: getTimezoneOffset() = 300.
        let t = local_time("2027-01-01T03:30:00+00:00", 300).unwrap();
        assert_eq!((t.year(), t.month(), t.day(), t.hour()), (2026, 12, 31, 22));
        assert!(local_time("not a date", 0).is_none());
    }

    #[test]
    fn streak_counts_consecutive_days() {
        let d = |m, day| NaiveDate::from_ymd_opt(2026, m, day).unwrap();
        let days: HashSet<NaiveDate> = [d(1, 1), d(1, 2), d(1, 3), d(2, 1), d(2, 2)].into_iter().collect();
        assert_eq!(longest_streak(&days), 3);
        assert_eq!(longest_streak(&HashSet::new()), 0);
    }

    #[test]
    fn numbers_get_thousands_separators() {
        assert_eq!(fmt_n(0), "0");
        assert_eq!(fmt_n(1234567), "1,234,567");
        assert_eq!(fmt_n(999), "999");
    }

    #[test]
    fn lb_ranges_only_cover_recent_years() {
        assert_eq!(lb_range(2026, 2026), Some("this_year"));
        assert_eq!(lb_range(2025, 2026), Some("year"));
        assert_eq!(lb_range(2024, 2026), None);
    }

    #[test]
    fn paint_escapes_people_and_posts() {
        let d = Data {
            year: 2026,
            actor_key: "alice".into(),
            posts: 2,
            replies_written: 1,
            received: Received { likes: 3, ..Default::default() },
            by_network: [(Network::Fediverse, 3)].into_iter().collect(),
            followers_new: 1,
            likes_given: 0,
            boosts_given: 0,
            months: [0; 12],
            hours: [0; 24],
            weekdays: [0; 7],
            streak: 2,
            active_days: 2,
            tags: vec![("rust".into(), 2)],
            top_posts: vec![TopPost { id: "https://mkultra.monster/users/alice/notes/1".into(), text: "<script>x</script>".into(), r: Received { likes: 3, ..Default::default() } }],
            people: vec![Person { actor: "https://m.test/users/b".into(), name: "<b>Bob</b>".into(), handle: "@b@m.test".into(), avatar: String::new(), count: 3 }],
            artists: vec![],
            years: vec![2026, 2025],
        };
        let h = paint(&d);
        assert!(!h.contains("<script>"));
        assert!(h.contains("&lt;b&gt;Bob&lt;/b&gt;"));
        assert!(h.contains("/vaak/@alice/1"));
        assert!(h.contains("data-vaak-compose-text="));
        assert!(h.contains("#VAAKWrapped"));
        assert!(h.contains(r#"href="/vaak/?view=wrapped&amp;year=2025""#));
    }
}
