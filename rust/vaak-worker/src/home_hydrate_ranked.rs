//! Timeline hydrate from ranked IDs (Rust-native).
//!
//! Walks `vaak:timeline:ranked:v2:*` for an owner, materializes Mastodon-shaped
//! status JSON, then writes PHP-compatible `vaak:timeline:v1:*` envelopes for
//! limits 15/40/50/80/160/240 (0.7.25 deep Home scroll).
//!
//! Views:
//! - home: rss / bsky / event / outbox (Announce→reblog)
//! - local: outbox / boost (`masto_reblogs`)
//! - feed: event only
//!
//! Replaces `bin/home-timeline-warm.php` chronological merge which dropped the
//! ranked RSS/Bluesky mix on Home.

use std::collections::{HashMap, HashSet};
use std::time::Instant;

use anyhow::{bail, Context, Result};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio_postgres::Client;

use crate::config::Config;
use crate::redis_util;
use crate::timeline;

pub(crate) const HOME_HYDRATE_TTL_SECS: u64 = 300;
/// Remote / unknown fallback — `default.jpg` 404s on disk; use webp.
const DEFAULT_AVATAR: &str = "https://mkultra.monster/img/avatar/default.webp";
/// Local mkultra accounts without actor_profile.icon_url.
const LOCAL_DEFAULT_AVATAR: &str = "https://mkultra.monster/img/avatar/local-default.webp";
const LOCAL_ACTOR_PREFIX: &str = "https://mkultra.monster/users/";
/// 50 = Ice Cubes (0.7.21); 160/240 = deep HTML scroll past the old 80-head (0.7.25).
pub(crate) const DEFAULT_LIMITS: [i64; 6] = [15, 40, 50, 80, 160, 240];
const MAX_HYDRATE_LIMIT: i64 = 240;

#[derive(Debug, Clone)]
pub struct WarmReport {
    pub owner_user_id: i64,
    pub ranked_n: usize,
    pub materialised_n: usize,
    pub stored: Vec<(i64, usize)>,
    pub kinds: HashMap<String, usize>,
    pub ms: u128,
    pub source: &'static str,
    pub note: String,
}

fn env_flag_default_true(name: &str) -> bool {
    match std::env::var(name) {
        Ok(v) if !v.trim().is_empty() => {
            !matches!(
                v.trim().to_ascii_lowercase().as_str(),
                "0" | "false" | "off" | "no"
            )
        }
        _ => true,
    }
}

fn esc(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for c in s.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#39;"),
            _ => out.push(c),
        }
    }
    out
}

fn urlencoding_encode(s: &str) -> String {
    let mut out = String::with_capacity(s.len() * 2);
    for b in s.bytes() {
        match b {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => {
                out.push(b as char)
            }
            _ => out.push_str(&format!("%{b:02X}")),
        }
    }
    out
}

fn plain_to_html(plain: &str) -> String {
    let t = plain.trim();
    if t.is_empty() {
        return String::new();
    }
    format!("<p>{}</p>", esc(t).replace('\n', "<br>"))
}

/// Render Bluesky rich-text link facets without losing the visible label.
///
/// Bluesky permits a post to display a shortened label (for example
/// `bsky.app/profile/did:...`) while the facet carries the complete target
/// URI.  The old plain-text materializer discarded that facet, leaving a
/// truncated, non-clickable string in native Home cards.
fn bsky_text_to_html(plain: &str, raw_json: &str) -> String {
    let text = plain.trim();
    if text.is_empty() {
        return String::new();
    }
    let Ok(raw) = serde_json::from_str::<Value>(raw_json) else {
        return plain_to_html(text);
    };
    let facets = raw
        .get("record")
        .and_then(|v| v.get("facets"))
        .or_else(|| raw.get("facets"))
        .and_then(|v| v.as_array());
    let Some(facets) = facets else {
        return plain_to_html(text);
    };

    let bytes = text.as_bytes();
    let mut links: Vec<(usize, usize, String)> = Vec::new();
    for facet in facets {
        let start = facet
            .get("index")
            .and_then(|v| v.get("byteStart"))
            .and_then(|v| v.as_u64())
            .map(|n| n as usize);
        let end = facet
            .get("index")
            .and_then(|v| v.get("byteEnd"))
            .and_then(|v| v.as_u64())
            .map(|n| n as usize);
        let uri = facet
            .get("features")
            .and_then(|v| v.as_array())
            .and_then(|features| {
                features.iter().find_map(|feature| {
                    let kind = feature.get("$type").and_then(|v| v.as_str()).unwrap_or("");
                    if kind.ends_with("#link") {
                        feature.get("uri").and_then(|v| v.as_str())
                    } else {
                        None
                    }
                })
            });
        let (Some(start), Some(end), Some(uri)) = (start, end, uri) else {
            continue;
        };
        if !uri.starts_with("http") || uri.contains("...") || uri.contains('…') {
            continue;
        }
        let mut end = end;
        if end > bytes.len() {
            if start < bytes.len() && end - bytes.len() <= 32 {
                end = bytes.len();
            } else {
                continue;
            }
        }
        if start >= end || !text.is_char_boundary(start) || !text.is_char_boundary(end) {
            continue;
        }
        links.push((start, end, uri.to_string()));
    }
    if links.is_empty() {
        return plain_to_html(text);
    }
    links.sort_by_key(|(start, _, _)| *start);
    let mut out = String::new();
    let mut cursor = 0usize;
    for (start, end, uri) in links {
        if start < cursor {
            continue;
        }
        out.push_str(&esc(&text[cursor..start]).replace('\n', "<br>"));
        out.push_str(&format!(
            "<a class=\"ext-link\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">{}</a>",
            esc(&uri),
            esc(&text[start..end]).replace('\n', "<br>")
        ));
        cursor = end;
    }
    out.push_str(&esc(&text[cursor..]).replace('\n', "<br>"));
    format!("<p>{out}</p>")
}

/// Convert Bluesky mention facets into Mastodon-compatible mention objects.
/// The visible facet text is the best available handle until the DID has been
/// hydrated; retaining it still lets reply composers address the full chain.
fn bsky_mentions_from_raw(text: &str, raw_json: &str) -> Vec<Value> {
    let Ok(raw) = serde_json::from_str::<Value>(raw_json) else {
        return Vec::new();
    };
    let facets = raw
        .get("record")
        .and_then(|v| v.get("facets"))
        .or_else(|| raw.get("facets"))
        .and_then(|v| v.as_array());
    let Some(facets) = facets else { return Vec::new(); };
    let bytes = text.as_bytes();
    let mut out = Vec::new();
    let mut seen = std::collections::HashSet::new();
    for facet in facets {
        let start = facet.get("index").and_then(|v| v.get("byteStart")).and_then(Value::as_u64).map(|n| n as usize);
        let end = facet.get("index").and_then(|v| v.get("byteEnd")).and_then(Value::as_u64).map(|n| n as usize);
        let did = facet.get("features").and_then(Value::as_array).and_then(|features| {
            features.iter().find_map(|feature| {
                let kind = feature.get("$type").and_then(Value::as_str).unwrap_or("");
                if kind.ends_with("#mention") { feature.get("did").and_then(Value::as_str) } else { None }
            })
        });
        let (Some(start), Some(end), Some(did)) = (start, end, did) else { continue; };
        if start >= end || end > bytes.len() || !text.is_char_boundary(start) || !text.is_char_boundary(end) { continue; }
        let visible = text[start..end].trim().trim_start_matches('@').trim();
        if visible.is_empty() || !seen.insert(visible.to_ascii_lowercase()) { continue; }
        out.push(json!({
            "id": did,
            "username": visible,
            "acct": visible,
            "url": format!("https://bsky.app/profile/{did}"),
            "uri": format!("https://bsky.app/profile/{did}"),
        }));
    }
    out
}

fn truncate_chars(s: &str, max: usize) -> String {
    let mut out = String::new();
    for (i, c) in s.chars().enumerate() {
        if i >= max {
            out.push('…');
            break;
        }
        out.push(c);
    }
    out
}

/// Normalize Postgres `timestamptz::text` (e.g. `2026-10-05 08:43:15+02`) into
/// something chrono/RFC3339 can parse. Ice Cubes rejects non-ISO `created_at`.
fn normalize_pg_timestamptz(raw: &str) -> String {
    let mut s = raw.trim().replace(' ', "T");
    // "+02" / "-05" → "+02:00" / "-05:00"
    if s.len() >= 3 {
        let bytes = s.as_bytes();
        let n = bytes.len();
        if (bytes[n - 3] == b'+' || bytes[n - 3] == b'-')
            && bytes[n - 2].is_ascii_digit()
            && bytes[n - 1].is_ascii_digit()
        {
            s.push_str(":00");
        } else if n >= 5
            && (bytes[n - 5] == b'+' || bytes[n - 5] == b'-')
            && bytes[n - 4].is_ascii_digit()
            && bytes[n - 3].is_ascii_digit()
            && bytes[n - 2].is_ascii_digit()
            && bytes[n - 1].is_ascii_digit()
            && bytes[n - 3] != b':'
        {
            // "+0200" → "+02:00"
            let head = s[..n - 2].to_string();
            let tail = s[n - 2..].to_string();
            s = format!("{head}:{tail}");
        }
    }
    s
}

fn format_time(raw: &str) -> String {
    let raw = raw.trim();
    if raw.is_empty() {
        return chrono::Utc::now().format("%Y-%m-%dT%H:%M:%S.000Z").to_string();
    }
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(raw) {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    let cleaned = normalize_pg_timestamptz(raw);
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(&cleaned) {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    if let Ok(dt) = chrono::DateTime::parse_from_str(raw, "%Y-%m-%d %H:%M:%S%z") {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    if let Ok(dt) = chrono::DateTime::parse_from_str(&cleaned, "%Y-%m-%dT%H:%M:%S%z") {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    if let Ok(dt) = chrono::DateTime::parse_from_str(&format!("{raw}+00"), "%Y-%m-%d %H:%M:%S%z") {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    // Last resort: never emit a non-ISO timestamp (Ice Cubes decode fails hard).
    chrono::Utc::now()
        .format("%Y-%m-%dT%H:%M:%S.000Z")
        .to_string()
}

fn snowflake_id(iso: &str, db_id: i64, type_code: i64) -> String {
    let t = chrono::DateTime::parse_from_rfc3339(&format_time(iso))
        .map(|d| d.timestamp())
        .or_else(|_| {
            chrono::DateTime::parse_from_str(iso, "%Y-%m-%d %H:%M:%S%z").map(|d| d.timestamp())
        })
        .unwrap_or_else(|_| chrono::Utc::now().timestamp());
    let id = t * 1_000_000_000 + ((type_code % 10) * 100_000_000) + (db_id % 100_000_000);
    id.to_string()
}

fn announce_inner_synth_id(iso: &str, object_id: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(object_id.trim_end_matches('/').as_bytes());
    let hex = hex::encode(hasher.finalize());
    let slot = i64::from_str_radix(&hex[..8], 16).unwrap_or(0).abs() % 100_000_000;
    snowflake_id(iso, slot, 8)
}

fn host_from_url(url: &str) -> String {
    let lower = url.trim();
    let rest = lower
        .strip_prefix("https://")
        .or_else(|| lower.strip_prefix("http://"))
        .unwrap_or("");
    let host = rest.split(['/', '?', '#']).next().unwrap_or("");
    let host = host.split('@').next_back().unwrap_or(host);
    let host = host.split(':').next().unwrap_or(host);
    host.to_ascii_lowercase()
}

/// Mastodon API `acct` for a local account is the bare username. Remote stays
/// `user@domain`. `None` means the caller keeps its existing acct (Bluesky,
/// placeholders, and web `@user@host` handles). Mirrors PHP
/// `ap_masto_local_api_acct`. Does not read the actor path as a handle.
pub(crate) fn local_api_acct(username: &str, host: &str, actor_id: &str) -> Option<String> {
    let username = username.trim().trim_start_matches('@');
    let username = username.split('@').next().unwrap_or("").trim();
    let host = host.trim().to_ascii_lowercase();
    let local_host = matches!(
        host.as_str(),
        "mkultra.monster" | "www.mkultra.monster" | "vaak.monster" | "www.vaak.monster"
    );
    if !local_host && !local_actor_url(actor_id) {
        return None;
    }
    if username.is_empty() || username_is_placeholder(username) {
        return None;
    }
    Some(username.to_string())
}

fn local_actor_url(actor: &str) -> bool {
    let actor = actor.trim().trim_end_matches('/');
    let Some(rest) = [
        "https://mkultra.monster/users/",
        "https://www.mkultra.monster/users/",
        "https://vaak.monster/users/",
        "https://www.vaak.monster/users/",
    ]
    .iter()
    .find_map(|prefix| actor.strip_prefix(*prefix)) else {
        return false;
    };
    let key = rest.split('/').next().unwrap_or("");
    !key.is_empty() && key.chars().all(|c| c.is_ascii_alphanumeric() || c == '_')
}

/// Mastodon `/ap/users/{snowflake}`, DID leftovers, and empty cache rows are
/// not handles. PHP `ap_remote_actor_username_is_placeholder` uses the same rule.
fn username_is_placeholder(username: &str) -> bool {
    let username = username.trim().trim_start_matches('@');
    if username.is_empty() || username.eq_ignore_ascii_case("user") {
        return true;
    }
    let lower = username.to_ascii_lowercase();
    if lower.starts_with("did:") || lower.starts_with("did%3a") {
        return true;
    }
    username.len() >= 6 && username.chars().all(|c| c.is_ascii_digit())
}

/// Visible username, display name, and acct for a remote actor.
/// The actor URL's host wins over a boost row's host, so a girlcock.club
/// author is never labeled `@snowflake@chaosfem.tw` just because that server
/// boosted them. Numeric path ids stay off the card until preferredUsername
/// is known.
fn label_account_fields(
    actor_id: &str,
    username: &str,
    display: &str,
    host_hint: &str,
) -> (String, String, String) {
    let url_host = host_from_url(actor_id);
    let host = if !url_host.is_empty() {
        url_host
    } else {
        host_hint.trim().to_ascii_lowercase()
    };
    let raw = username.trim().trim_start_matches('@');
    let from_path = actor_id
        .rsplit('/')
        .next()
        .unwrap_or("")
        .trim()
        .trim_start_matches('@');
    let candidate = if raw.is_empty() { from_path } else { raw };
    let placeholder = username_is_placeholder(candidate);
    let username = if placeholder {
        "user".to_string()
    } else {
        candidate.to_string()
    };
    let display_trim = display.trim();
    let display = if !display_trim.is_empty() && !username_is_placeholder(display_trim) {
        display_trim.to_string()
    } else if placeholder {
        if host.is_empty() {
            "user".to_string()
        } else {
            host.clone()
        }
    } else {
        username.clone()
    };
    let acct = if let Some(bare) = local_api_acct(&username, &host, actor_id) {
        bare
    } else if placeholder && !host.is_empty() {
        host.clone()
    } else if host.is_empty() {
        username.clone()
    } else {
        format!("{username}@{host}")
    };
    (username, display, acct)
}

fn favicon_for_url(url: &str) -> String {
    let host = host_from_url(url);
    let host = host.strip_prefix("www.").unwrap_or(&host);
    if host.is_empty()
        || !host
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '.' || c == '-')
    {
        return String::new();
    }
    format!("https://icons.duckduckgo.com/ip3/{host}.ico")
}

fn upgrade_rss_image(url: &str) -> String {
    let url = url.trim();
    if !url.to_ascii_lowercase().starts_with("https://") {
        return String::new();
    }
    if let Some(caps) = regex_lite_preview_redd(url) {
        return format!("https://i.redd.it/{}{}", caps.0, caps.1);
    }
    url.to_string()
}

fn regex_lite_preview_redd(url: &str) -> Option<(String, String)> {
    // preview.redd.it/<id>.<ext>?… → i.redd.it/<id>.<ext>
    let lower = url.to_ascii_lowercase();
    if !lower.contains("preview.redd.it/") {
        return None;
    }
    let after = url.split("preview.redd.it/").nth(1)?;
    let name = after.split(['?', '#']).next()?;
    let (id, ext) = name.split_once('.')?;
    if id.is_empty() || ext.is_empty() {
        return None;
    }
    if !id.chars().all(|c| c.is_ascii_alphanumeric()) {
        return None;
    }
    Some((id.to_string(), format!(".{ext}")))
}

fn rss_acct(feed_title: &str) -> String {
    let lower = feed_title.to_ascii_lowercase();
    let cleaned: String = lower
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || *c == '.' || *c == '_' || *c == '-')
        .collect();
    let trimmed = cleaned.chars().take(30).collect::<String>();
    if trimmed.is_empty() {
        "rss".into()
    } else {
        trimmed
    }
}

fn empty_account(id: &str, username: &str, acct: &str, display: &str, url: &str, avatar: &str) -> Value {
    let owned = crate::actor_warm::account_media_url(avatar, url);
    let av = owned.as_deref().unwrap_or(DEFAULT_AVATAR);
    json!({
        "id": id,
        "username": username,
        "acct": acct,
        "display_name": display,
        "locked": false,
        "bot": false,
        "discoverable": false,
        "group": false,
        "created_at": chrono::Utc::now().format("%Y-%m-%dT%H:%M:%S.000Z").to_string(),
        "note": "",
        "url": url,
        "uri": url,
        "avatar": av,
        "avatar_static": av,
        "header": "",
        "header_static": "",
        "followers_count": 0,
        "following_count": 0,
        "statuses_count": 0,
        "last_status_at": Value::Null,
        "emojis": [],
        "fields": [],
    })
}

fn base_status(
    id: &str,
    created_at: &str,
    content: &str,
    uri: &str,
    url: &str,
    account: Value,
    media: Vec<Value>,
    card: Option<Value>,
) -> Value {
    // Every timeline card starts from the shared typed shape in vaak-types.
    let mut st = vaak_types::TimelineStatus::base(id, created_at, content, uri, url, account);
    let (typed_media, bad) = vaak_types::TimelineStatus::media_from_values(media);
    for e in bad {
        tracing::warn!(%uri, error = %e, "media dropped: not a timeline shape");
    }
    st.media_attachments = typed_media;
    if let Some(c) = card {
        match serde_json::from_value(c) {
            Ok(c) => st.card = Some(c),
            Err(e) => tracing::warn!(%uri, error = %e, "card dropped: not a timeline shape"),
        }
    }
    st.to_value()
}

/// Mastodon `/original/*.mp4` → `/small/*.png` still (Ice Cubes + lean poster).
fn guess_masto_video_preview(url: &str) -> Option<String> {
    static RE: std::sync::OnceLock<Option<regex::Regex>> = std::sync::OnceLock::new();
    let re = RE
        .get_or_init(|| {
            regex::Regex::new(r"(?i)^(https://.+)/original/([^/?#]+)\.(mp4|m4v|mov|webm)([?#].*)?$").ok()
        })
        .as_ref()?;
    let c = re.captures(url)?;
    Some(format!("{}/small/{}.png", &c[1], &c[2]))
}

fn media_from_urls(urls_json: &str, status_id: &str) -> Vec<Value> {
    let Ok(decoded) = serde_json::from_str::<Value>(urls_json) else {
        return Vec::new();
    };
    let Some(arr) = decoded.as_array() else {
        return Vec::new();
    };
    let mut out = Vec::new();
    for u in arr {
        if out.len() >= 4 {
            break;
        }
        let clean = u.as_str().unwrap_or("").trim();
        if !clean.to_ascii_lowercase().starts_with("https://") {
            continue;
        }
        let sniffed = crate::notif_embed::media_kind_from_url(clean);
        let is_audio = sniffed == "audio";
        let is_video = sniffed == "video";
        // 3D models (.glb) are Mastodon "unknown": painters key off the URL.
        let is_model = sniffed == "model";
        let mtype = if is_audio {
            "audio"
        } else if is_video {
            "video"
        } else if is_model {
            "unknown"
        } else {
            "image"
        };
        // Never set preview_url to the playable file itself — browsers ignore
        // non-image <video poster> and an mp3 is not an <img>.
        let preview = if is_video {
            guess_masto_video_preview(clean).unwrap_or_default()
        } else if is_audio || is_model {
            String::new()
        } else {
            clean.to_string()
        };
        // Attachment ids are local to the emitted list.  Do not leak gaps
        // when malformed/non-HTTPS URLs are skipped (PHP/Mastodon clients
        // expect stable 1..N attachment slots).
        out.push(json!({
            "id": format!("{status_id}{}", out.len() + 1),
            "type": mtype,
            "url": clean,
            "preview_url": if preview.starts_with("https://") {
                Value::String(preview)
            } else if is_video || is_audio || is_model {
                Value::Null
            } else {
                Value::String(clean.into())
            },
            "remote_url": clean,
            "description": Value::Null,
            "blurhash": Value::Null,
        }));
    }
    out
}

fn bsky_https_url(at_uri: &str, handle: &str) -> String {
    let actor = if !handle.is_empty() {
        handle
    } else if let Some(did) = at_uri.strip_prefix("at://") {
        did.split('/').next().unwrap_or(at_uri)
    } else {
        at_uri
    };
    let rkey = at_uri
        .rsplit('/')
        .next()
        .filter(|s| !s.is_empty() && *s != at_uri)
        .unwrap_or("");
    if rkey.is_empty() || at_uri.matches('/').count() < 3 {
        return format!("https://bsky.app/profile/{actor}");
    }
    format!("https://bsky.app/profile/{actor}/post/{rkey}")
}

fn bsky_reply_parent_uri(raw_json: &str) -> String {
    let Ok(raw) = serde_json::from_str::<Value>(raw_json) else {
        return String::new();
    };
    raw.get("record")
        .and_then(|r| r.get("reply"))
        .and_then(|r| r.get("parent"))
        .and_then(|p| p.get("uri"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim_end_matches('/')
        .to_string()
}

/// at:// of the post a Bluesky record quotes (`app.bsky.embed.record`, or the
/// record half of `recordWithMedia`), from the stored record embed.
fn bsky_record_quote_uri(raw_json: &str) -> Option<String> {
    if !raw_json.contains("app.bsky.feed.post/") {
        return None;
    }
    let raw: Value = serde_json::from_str(raw_json).ok()?;
    let embed = raw.get("record")?.get("embed").filter(|v| v.is_object())?;
    let etype = embed.get("$type").and_then(Value::as_str).unwrap_or("");
    let strong_ref = match etype {
        "app.bsky.embed.record" => embed.get("record"),
        "app.bsky.embed.recordWithMedia" => embed.get("record").and_then(|r| r.get("record")),
        _ => None,
    }?;
    let uri = strong_ref.get("uri").and_then(Value::as_str)?.trim();
    let (did, path) = uri.strip_prefix("at://")?.split_once('/')?;
    let rkey = path.strip_prefix("app.bsky.feed.post/")?;
    let ok = did.starts_with("did:")
        && !rkey.is_empty()
        && rkey.chars().all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | ':' | '~' | '-'))
        && did.chars().all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | ':' | '%' | '-'));
    ok.then(|| uri.to_string())
}

fn bsky_media_and_card(embed_json: &str, status_id: &str) -> (Vec<Value>, Option<Value>) {
    let Ok(embed) = serde_json::from_str::<Value>(embed_json) else {
        return (Vec::new(), None);
    };
    if !embed.is_object() {
        return (Vec::new(), None);
    }
    let etype = embed
        .get("$type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    let mut sources = vec![&embed];
    if etype.contains("recordwithmedia") {
        if let Some(media) = embed.get("media") {
            sources.push(media);
        }
    }

    let mut media = Vec::new();
    let mut card = None;

    // Bluesky record embeds can point at graph lists or Starter Packs rather
    // than another post. Preserve that semantic type for the shared VAAK
    // painter instead of degrading it to a generic Bluesky-post card.
    if etype.contains("record#view") || etype.contains("embed.record") {
        let record = embed.get("record").unwrap_or(&Value::Null);
        let record_uri = record
            .get("uri")
            .and_then(|v| v.as_str())
            .or_else(|| record.get("record").and_then(|r| r.get("uri")).and_then(|v| v.as_str()))
            .unwrap_or("")
            .trim();
        let kind = if record_uri.contains("/app.bsky.graph.starterpack/") {
            Some("starter_pack")
        } else if record_uri.contains("/app.bsky.graph.list/") {
            Some("list")
        } else {
            None
        };
        if let Some(kind) = kind {
            card = Some(json!({
                "url": "",
                "title": if kind == "starter_pack" { "Bluesky Starter Pack" } else { "Bluesky List" },
                "description": if kind == "starter_pack" { "A starter pack shared from Bluesky" } else { "A list shared from Bluesky" },
                "provider_name": "VAAK collection",
                "vaak_collection_kind": kind,
                "vaak_collection_uri": record_uri,
            }));
        }
    }

    for source in sources {
        if media.len() >= 4 {
            break;
        }
        let image_list = source
            .get("items")
            .and_then(|v| v.as_array())
            .filter(|a| !a.is_empty())
            .or_else(|| source.get("images").and_then(|v| v.as_array()));
        if let Some(list) = image_list {
            for image in list {
                if media.len() >= 4 {
                    break;
                }
                let url = image
                    .get("fullsize")
                    .or_else(|| image.get("url"))
                    .or_else(|| image.get("thumb"))
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .trim();
                if !url.starts_with("https://") {
                    continue;
                }
                let preview = image
                    .get("thumb")
                    .or_else(|| image.get("thumbnail"))
                    .and_then(|v| v.as_str())
                    .unwrap_or(url);
                media.push(json!({
                    "id": format!("{status_id}#media-{}", media.len() + 1),
                    "type": "image",
                    "url": url,
                    "preview_url": preview,
                    "remote_url": url,
                    "description": image.get("alt").and_then(|v| v.as_str()).unwrap_or(""),
                    "blurhash": Value::Null,
                }));
            }
        }

        let video = source.get("video").unwrap_or(source);
        let playlist = video
            .get("playlist")
            .or_else(|| video.get("url"))
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim();
        let src_type = source
            .get("$type")
            .and_then(|v| v.as_str())
            .unwrap_or(&etype)
            .to_ascii_lowercase();
        if playlist.starts_with("https://")
            && (src_type.contains("video")
                || source.get("playlist").is_some()
                || source.get("video").is_some())
        {
            let preview = video
                .get("thumbnail")
                .or_else(|| video.get("thumb"))
                .and_then(|v| v.as_str())
                .unwrap_or("");
            media.push(json!({
                "id": format!("{status_id}#media-{}", media.len() + 1),
                "type": "video",
                "url": playlist,
                "preview_url": if preview.starts_with("https://") { Value::String(preview.into()) } else { Value::Null },
                "remote_url": playlist,
                "description": "",
                "blurhash": Value::Null,
            }));
        }

        if let Some(ext) = source.get("external").filter(|v| v.is_object()) {
            let uri = ext.get("uri").and_then(|v| v.as_str()).unwrap_or("").trim();
            if !uri.starts_with("http") {
                continue;
            }
            static MEDIA_RE: std::sync::OnceLock<Option<regex::Regex>> = std::sync::OnceLock::new();
            let looks_media = MEDIA_RE
                .get_or_init(|| regex::Regex::new(r"(?i)\.(gif|png|jpe?g|webp|mp4|webm)(\?|#|$)").ok())
                .as_ref()
                .map(|re| re.is_match(uri))
                .unwrap_or(false)
                || uri.contains("tenor.com/")
                || uri.contains("giphy.com/")
                || uri.contains("klipy.com/");
            if looks_media {
                let thumb = ext.get("thumb").and_then(|v| v.as_str()).unwrap_or("");
                let thumb = if thumb.starts_with("https://") { thumb } else { "" };
                // PHP ap_masto_animated_media_from_url parity: Klipy GIF links
                // (Bluesky's GIF picker) carry ?mp4=ID, and only that sibling
                // MP4 plays in a <video>. A bare .gif stays an animated image.
                let (play, preview, kind, mime) = crate::search_collect::bsky::animated_media(uri, thumb);
                let kind = if mime == Some("image/gif") || kind == "image" {
                    if play.split(['?', '#']).next().unwrap_or("").to_ascii_lowercase().ends_with(".gif") { "image" } else { "gifv" }
                } else {
                    kind
                };
                // With no Bluesky thumbnail the helper falls back to the GIF
                // link as poster, which Klipy doesn't serve to browsers: a
                // black box. No poster lets the painter's #t=0.001 first-frame
                // trick draw the MP4's opening frame instead.
                let preview = if kind == "gifv" && thumb.is_empty() { String::new() } else { preview };
                media.push(json!({
                    "id": format!("{status_id}#media-{}", media.len() + 1),
                    "type": kind,
                    "url": play,
                    "preview_url": if preview.is_empty() { Value::Null } else { Value::String(preview) },
                    "mediaType": mime,
                    "remote_url": uri,
                    "description": ext.get("title").and_then(|v| v.as_str()).unwrap_or("GIF"),
                    "blurhash": Value::Null,
                }));
            } else if card.is_none() && media.is_empty() {
                let host = host_from_url(uri);
                let title = ext
                    .get("title")
                    .and_then(|v| v.as_str())
                    .map(str::trim)
                    .filter(|s| !s.is_empty())
                    .unwrap_or(&host);
                let desc = ext
                    .get("description")
                    .and_then(|v| v.as_str())
                    .unwrap_or("");
                let thumb = ext.get("thumb").and_then(|v| v.as_str()).unwrap_or("");
                card = Some(json!({
                    "url": uri,
                    "title": title,
                    "description": truncate_chars(desc, 280),
                    "image": if thumb.starts_with("https://") { Value::String(thumb.into()) } else { Value::Null },
                    "type": "link",
                    "provider_name": host,
                }));
            }
        }
    }

    (media, card)
}

fn ranked_redis_key(epoch: &str, logical: &str) -> String {
    crate::redis_util::ranked_redis_key(epoch, logical)
}

/// Collect ranked logical keys for a view from the owner index.
///
/// - home: contains `_home_` or `home` (legacy index entries)
/// - local: contains `_local_`
/// - feed: contains `_feed_` (index may list several follow fingerprints)
fn collect_view_logicals(index: Option<&Value>, view: &str) -> Vec<String> {
    let Some(arr) = index.and_then(|v| v.as_array()) else {
        return Vec::new();
    };
    let mut out = Vec::new();
    let mut first = None;
    for v in arr {
        let Some(s) = v.as_str() else { continue };
        if first.is_none() {
            first = Some(s.to_string());
        }
        let hit = match view {
            "local" => s.contains("_local_"),
            "feed" => s.contains("_feed_"),
            _ => s.contains("_home_") || s.contains("home"),
        };
        if hit && !out.iter().any(|x| x == s) {
            out.push(s.to_string());
        }
    }
    // Home previously fell back to the first index entry.
    if out.is_empty() && (view == "home" || view.is_empty()) {
        if let Some(f) = first {
            out.push(f);
        }
    }
    out
}

#[allow(dead_code)]
fn pick_view_logical(index: Option<&Value>, view: &str) -> Option<String> {
    collect_view_logicals(index, view).into_iter().next()
}

#[allow(dead_code)]
fn pick_home_logical(index: Option<&Value>) -> Option<String> {
    pick_view_logical(index, "home")
}

fn normalize_view(view: &str) -> &'static str {
    match view.trim().to_ascii_lowercase().as_str() {
        "local" => "local",
        "feed" => "feed",
        _ => "home",
    }
}

fn reblog_is_bsky_native(status_id: &str, object_id: &str) -> bool {
    let sid = status_id.trim().to_ascii_lowercase();
    let oid = object_id.trim().to_ascii_lowercase();
    sid.starts_with("bsky-repost-")
        || oid.starts_with("https://bsky.app/")
        || oid.contains("bsky.mkultra.monster/")
}

fn reblog_is_rss_local(status_id: &str, object_id: &str) -> bool {
    let sid = status_id.trim().to_ascii_lowercase();
    let oid = object_id.trim().to_ascii_lowercase();
    sid.starts_with("rss:")
        || sid.starts_with("rss-boost:")
        || sid.starts_with("rss-quote:")
        || sid.starts_with("rss-quote-boost:")
        || sid.starts_with("local:rss-boost:")
        || sid.starts_with("local:rss-quote:")
        || oid.starts_with("rss:")
        || oid.starts_with("rss-boost:")
        || oid.starts_with("rss-quote:")
        || oid.starts_with("rss-quote-boost:")
}

fn rss_item_id_from_key(value: &str) -> Option<i64> {
    for marker in [
        "rss-quote-boost:",
        "rss-quote:",
        "rss-boost:",
        "local:rss-quote:",
        "local:rss-boost:",
        "rss:",
    ] {
        if let Some(pos) = value.to_ascii_lowercase().find(marker) {
            let digits = value[pos + marker.len()..]
                .chars()
                .take_while(|c| c.is_ascii_digit())
                .collect::<String>();
            if let Ok(id) = digits.parse::<i64>() {
                if id > 0 {
                    return Some(id);
                }
            }
        }
    }
    None
}

struct RankedEntry {
    kind: String,
    id: String,
    source: String,
}

struct RssRow {
    id: i64,
    feed_id: i64,
    url: String,
    title: String,
    summary_text: String,
    image_url: String,
    published_at: String,
    feed_title: String,
    feed_favicon: String,
    feed_site_url: String,
    feed_url: String,
    /// `rss_items.media_json` (Reddit video/gif/gallery); '' on older schemas.
    media_json: String,
    sensitive: bool,
    spoiler_text: String,
}

#[derive(Clone, Debug, Default)]
pub(crate) struct BskyRow {
    pub(crate) uri: String,
    pub(crate) author_did: String,
    pub(crate) author_handle: String,
    pub(crate) author_display: String,
    pub(crate) author_avatar: String,
    pub(crate) indexed_at: String,
    pub(crate) published_at: String,
    pub(crate) text: String,
    pub(crate) embed_json: String,
    pub(crate) raw_json: String,
    pub(crate) like_count: i64,
    pub(crate) repost_count: i64,
    pub(crate) reply_count: i64,
}

const BSKY_SENSITIVE_LABELS: &[&str] = &[
    "porn",
    "sexual",
    "nudity",
    "graphic-media",
    "sexual-cartoon",
    "sexual-figurative",
    "nsfw",
    "self-harm",
    "sensitive",
];

fn bsky_label_vals_from_json(raw: &Value) -> Vec<String> {
    let mut out = Vec::new();
    let mut push_list = |labels: &Value| {
        let list = if let Some(values) = labels.get("values").and_then(|v| v.as_array()) {
            values.as_slice()
        } else if let Some(arr) = labels.as_array() {
            arr.as_slice()
        } else {
            return;
        };
        for lab in list {
            let val = if let Some(s) = lab.as_str() {
                s.to_ascii_lowercase()
            } else {
                lab.get("val")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .to_ascii_lowercase()
            };
            let val = val.trim().to_string();
            if !val.is_empty() && !out.iter().any(|x| x == &val) {
                out.push(val);
            }
        }
    };
    if let Some(labels) = raw.get("labels") {
        push_list(labels);
    }
    // A viewRecord (quoted post) keeps its record under `value`.
    if let Some(record) = raw.get("record").or_else(|| raw.get("value")) {
        if let Some(labels) = record
            .get("labels")
            .or_else(|| record.get("selfLabels"))
        {
            push_list(labels);
        }
    }
    // Account labels (Bluesky moderation marks whole accounts `porn` etc.);
    // those authors' posts often carry no post label of their own.
    if let Some(labels) = raw.get("author").and_then(|a| a.get("labels")) {
        push_list(labels);
    }
    out
}

fn bsky_is_sensitive(raw_json: &str) -> bool {
    let Ok(raw) = serde_json::from_str::<Value>(raw_json) else {
        return false;
    };
    let sens: std::collections::HashSet<&str> = BSKY_SENSITIVE_LABELS.iter().copied().collect();
    bsky_label_vals_from_json(&raw)
        .iter()
        .any(|v| sens.contains(v.as_str()))
}

fn bsky_cid_from_raw(raw_json: &str) -> String {
    serde_json::from_str::<Value>(raw_json)
        .ok()
        .and_then(|v| {
            v.get("cid")
                .and_then(|c| c.as_str())
                .map(str::to_string)
        })
        .unwrap_or_default()
}

fn bsky_viewer_flags(raw_json: &str) -> (bool, bool, bool, String, String) {
    let Ok(raw) = serde_json::from_str::<Value>(raw_json) else {
        return (false, false, false, String::new(), String::new());
    };
    let viewer = raw.get("viewer").cloned().unwrap_or(Value::Null);
    let like = viewer
        .get("like")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let repost = viewer
        .get("repost")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let bookmarked = viewer
        .get("bookmarked")
        .and_then(|v| v.as_bool())
        .unwrap_or(false)
        || viewer
            .get("bookmark")
            .and_then(|v| v.as_bool())
            .unwrap_or(false)
        || viewer.get("bookmark").and_then(|v| v.as_str()).is_some();
    (!like.is_empty(), !repost.is_empty(), bookmarked, like, repost)
}

#[derive(Clone)]
struct EventRow {
    id: i64,
    event_type: String,
    actor_id: String,
    object_id: String,
    summary: String,
    media_urls: String,
    created_at: String,
    sensitive: bool,
    spoiler_text: String,
    host: String,
    target_actor: String,
    in_reply_to: String,
    ask_actor: String,
    ask_question: String,
    ask_answer: String,
}

struct ActorRow {
    actor_id: String,
    username: String,
    display_name: String,
    host: String,
    icon: String,
    emojis: Value,
    /// The cached actor document says Service or Application (Mastodon's
    /// "bot" accounts, Misskey/Sharkey `isBot`, most feed bridges).
    bot: bool,
}

/// ActivityStreams actor types that mean an automated account.
pub(crate) fn actor_doc_is_bot(profile: &Value) -> bool {
    let is_bot_type = |v: &Value| matches!(v.as_str(), Some("Service" | "Application"));
    let typed = match profile.get("type") {
        Some(Value::Array(types)) => types.iter().any(is_bot_type),
        Some(t) => is_bot_type(t),
        None => false,
    };
    typed || profile.get("isBot").and_then(Value::as_bool).unwrap_or(false)
}

#[derive(Clone, Default)]
struct OutboxRow {
    id: String,
    published: String,
    content: String,
    in_reply_to: String,
    /// JSON array of https media URLs (from masto_media / Create attachments).
    media_urls: String,
    sensitive: bool,
    spoiler_text: String,
    ask_actor: String,
    ask_question: String,
    ask_answer: String,
    quote_object: String,
}

/// Extract the canonical quoted-object URL from an ActivityPub/ActivityJSON
/// Create payload. Quote metadata is stored in `outbox_notes.raw_create_json`;
/// it is deliberately not duplicated in `masto_statuses`.
fn quote_target_from_raw_create(raw: &str) -> String {
    let Ok(value) = serde_json::from_str::<Value>(raw) else {
        return String::new();
    };
    let object = value.get("object").unwrap_or(&value);
    for key in ["quote", "quoteUri", "quoteUrl", "_misskey_quote"] {
        let Some(candidate) = object.get(key) else { continue };
        let target = candidate
            .as_str()
            .map(str::to_string)
            .or_else(|| candidate.get("id").and_then(Value::as_str).map(str::to_string))
            .or_else(|| candidate.get("url").and_then(Value::as_str).map(str::to_string))
            .unwrap_or_default();
        if target.starts_with("https://") || target.starts_with("http://") || target.starts_with("at://") {
            return target.trim_end_matches('/').to_string();
        }
    }
    String::new()
}

#[derive(Clone, Default)]
struct AskContext {
    actor: String,
    question: String,
    answer: String,
}

#[derive(Clone, Default)]
struct LocalProfile {
    display_name: String,
    icon_url: String,
    vanity_verified: bool,
    automated: bool,
    discoverable: bool,
    indexable: bool,
}

#[derive(Clone)]
struct BoostRow {
    id: i64,
    #[allow(dead_code)]
    owner_user_id: i64,
    owner_actor_id: String,
    status_id: String,
    boost_status_id: String,
    object_id: String,
    target_actor: String,
    announce_activity_id: String,
    created_at: String,
}

/// Moltbook submolt/agent feeds (api/ap-rss.php ap_rss_moltbook_source):
/// agent-written text that VAAK only displays.
fn is_moltbook_feed(feed_url: &str) -> bool {
    let l = feed_url.trim().to_ascii_lowercase();
    l.starts_with("https://www.moltbook.com/m/") || l.starts_with("https://www.moltbook.com/u/")
}

fn materialize_rss(row: &RssRow) -> Value {
    let status_id = format!("rss:{}", row.id);
    let feed_title = if row.feed_title.trim().is_empty() {
        "RSS"
    } else {
        row.feed_title.trim()
    };
    let title = row.title.trim();
    let summary = row.summary_text.trim();
    let mut body_parts = Vec::new();
    if !title.is_empty() {
        body_parts.push(title.to_string());
    }
    if !summary.is_empty() && summary != title {
        body_parts.push(truncate_chars(summary, 500));
    }
    let plain = body_parts.join("\n\n");
    let content = plain_to_html(&plain);
    let image = upgrade_rss_image(&row.image_url);
    let url = row.url.trim();
    let mut media = crate::library::rss::stored_media(&status_id, &row.media_json);
    let media_forward = media.is_empty() && !image.is_empty() && summary.is_empty();
    if media_forward {
        media.push(json!({
            "id": format!("{status_id}-img"),
            "type": "image",
            "url": image,
            "preview_url": image,
            "remote_url": image,
            "mediaType": "image/*",
            "description": Value::Null,
            "blurhash": Value::Null,
        }));
    }
    let card = if media.is_empty() && url.starts_with("http") {
        let host = host_from_url(url);
        Some(json!({
            "url": url,
            "title": if title.is_empty() { host.clone() } else { title.to_string() },
            "description": summary,
            "type": "link",
            "author_name": feed_title,
            "author_url": "",
            "provider_name": host,
            "provider_url": if host.is_empty() { String::new() } else { format!("https://{host}/") },
            "html": "",
            "width": 0,
            "height": 0,
            "image": if image.starts_with("https://") { Value::String(image.clone()) } else { Value::Null },
            "embed_url": "",
            "blurhash": Value::Null,
        }))
    } else {
        None
    };
    let link_fav = favicon_for_url(url);
    let avatar = if link_fav.starts_with("http") {
        link_fav
    } else if row.feed_favicon.starts_with("http") {
        row.feed_favicon.clone()
    } else {
        DEFAULT_AVATAR.into()
    };
    let acct = rss_acct(feed_title);
    let account_url = if !row.feed_site_url.is_empty() {
        row.feed_site_url.as_str()
    } else {
        row.feed_url.as_str()
    };
    let mut account = empty_account(
        &format!("rss-feed:{}", row.feed_id),
        &acct,
        feed_title,
        feed_title,
        account_url,
        &avatar,
    );
    let moltbook = is_moltbook_feed(&row.feed_url);
    account["bot"] = json!(true);
    account["note"] = json!(if moltbook {
        "Moltbook (posts written by AI agents)"
    } else {
        "RSS feed"
    });
    account["uri"] = json!(row.feed_url);
    let created = format_time(if row.published_at.is_empty() {
        ""
    } else {
        &row.published_at
    });
    let uri = if url.is_empty() { status_id.as_str() } else { url };
    let mut st = base_status(
        &status_id,
        &created,
        &content,
        uri,
        uri,
        account,
        media,
        card,
    );
    // Source NSFW/spoiler flags go through VAAK's own sensitive-media gate.
    st["sensitive"] = json!(row.sensitive);
    st["spoiler_text"] = json!(row.spoiler_text.trim());
    if moltbook {
        st["application"] = json!({"name": "Moltbook", "website": "https://www.moltbook.com/"});
        st["tags"] = json!([]);
    } else {
        st["application"] = json!({"name": "RSS", "website": Value::Null});
        st["tags"] = json!([{"name": "RSS", "url": ""}]);
    }
    st["vaak_rss_item_id"] = json!(row.id);
    st["vaak_rss_feed_id"] = json!(row.feed_id);
    st["source"] = json!("rss");
    st
}

/// Same author posting the same external link twice (a Bluesky client
/// double-submit, usually a YouTube video a second apart) should occupy one
/// Home slot. Pure quote embeds are not external posts: a quoted YouTube URL
/// nested inside `embed.record` must not collapse the comment.
pub(crate) fn bsky_external_repeat_token(author_did: &str, hint: &str) -> Option<String> {
    let author = author_did.trim();
    let hint = hint.trim();
    if author.is_empty() || hint.is_empty() {
        return None;
    }
    let target = if hint.starts_with('{') {
        outer_external_uri(hint)?
    } else {
        hint.to_string()
    };
    let token = if let Some(id) = youtube_id_in(&target) {
        format!("yt:{id}")
    } else if target.starts_with("http://") || target.starts_with("https://") {
        let norm = normalize_external_url(&target);
        if norm.is_empty() {
            return None;
        }
        norm
    } else if looks_like_youtube_id(&target) {
        format!("yt:{target}")
    } else {
        return None;
    };
    Some(format!("{author}|{token}"))
}

fn outer_external_uri(embed_json: &str) -> Option<String> {
    let embed: Value = serde_json::from_str(embed_json).ok()?;
    let etype = embed
        .get("$type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    if etype.contains("record") && !etype.contains("external") && !etype.contains("recordwithmedia")
    {
        return None;
    }
    let external = if etype.contains("recordwithmedia") {
        embed.get("media").and_then(|media| media.get("external"))
    } else {
        embed.get("external")
    }?;
    let uri = external.get("uri").and_then(|v| v.as_str()).unwrap_or("").trim();
    if uri.starts_with("http://") || uri.starts_with("https://") {
        Some(uri.to_string())
    } else {
        None
    }
}

fn youtube_id_in(text: &str) -> Option<String> {
    let lower = text.to_ascii_lowercase();
    for marker in [
        "watch?v=",
        "youtu.be/",
        "youtube.com/shorts/",
        "youtube.com/embed/",
        "youtube-nocookie.com/embed/",
    ] {
        let Some(pos) = lower.find(marker) else {
            continue;
        };
        let rest = &text[pos + marker.len()..];
        let id: String = rest
            .chars()
            .take_while(|c| c.is_ascii_alphanumeric() || *c == '_' || *c == '-')
            .collect();
        if looks_like_youtube_id(&id) {
            return Some(id);
        }
    }
    None
}

fn looks_like_youtube_id(id: &str) -> bool {
    (6..=20).contains(&id.len())
        && id
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '-')
}

fn normalize_external_url(url: &str) -> String {
    let url = url.trim();
    let Some((base, query)) = url.split_once('?') else {
        return url.trim_end_matches('/').to_string();
    };
    let mut kept = Vec::new();
    for pair in query.split('&') {
        let key = pair.split('=').next().unwrap_or("").to_ascii_lowercase();
        if key.is_empty()
            || key == "is"
            || key == "si"
            || key == "feature"
            || key == "fbclid"
            || key.starts_with("utm_")
        {
            continue;
        }
        kept.push(pair);
    }
    kept.sort_unstable();
    if kept.is_empty() {
        base.trim_end_matches('/').to_string()
    } else {
        format!("{}?{}", base.trim_end_matches('/'), kept.join("&"))
    }
}

/// Bluesky quote posts store the quoted record on `embed`. Home was painting
/// only the comment. Lists and starter packs stay on the collection-card path.
fn bsky_quote_status_from_embed(embed_json: &str) -> Option<Value> {
    let embed: Value = serde_json::from_str(embed_json).ok()?;
    if !embed.is_object() {
        return None;
    }
    let etype = embed
        .get("$type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    if !etype.contains("record") {
        return None;
    }
    let record = embed.get("record").filter(|v| v.is_object())?;
    let record = if etype.contains("recordwithmedia") {
        record.get("record").filter(|v| v.is_object()).unwrap_or(record)
    } else if record.get("record").is_some_and(|inner| {
        inner.get("author").is_some() || inner.get("value").is_some() || inner.get("text").is_some()
    }) {
        record.get("record").unwrap_or(record)
    } else {
        record
    };
    let vtype = record
        .get("$type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    if vtype.contains("generatorview")
        || vtype.contains("listview")
        || vtype.contains("starterpack")
        || vtype.contains("labelerview")
    {
        return None;
    }
    let uri = record
        .get("uri")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .to_string();
    if uri.contains("/app.bsky.graph.list/") || uri.contains("/app.bsky.graph.starterpack/") {
        return None;
    }
    let unavailable = vtype.contains("notfound") || vtype.contains("blocked") || vtype.contains("detached")
        || quoted_view_is_hollow(record);
    if !unavailable && !uri.starts_with("at://") {
        return None;
    }
    let value = record.get("value").filter(|v| v.is_object()).unwrap_or(record);
    let value_type = value
        .get("$type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    if !unavailable && !value_type.is_empty() && !value_type.contains("feed.post") {
        return None;
    }
    let author = record.get("author").filter(|v| v.is_object());
    let handle = author
        .and_then(|a| a.get("handle"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let did = author
        .and_then(|a| a.get("did"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let mut display = author
        .and_then(|a| a.get("displayName"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .to_string();
    let avatar = author
        .and_then(|a| a.get("avatar"))
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let text = if unavailable {
        if vtype.contains("blocked") {
            "Quoted post is blocked"
        } else {
            "Quoted post unavailable"
        }
    } else {
        value
            .get("text")
            .and_then(|v| v.as_str())
            .or_else(|| record.get("text").and_then(|v| v.as_str()))
            .unwrap_or("")
            .trim()
    };
    if unavailable && display.is_empty() {
        display = "Unavailable".into();
    }
    let profile = if !handle.is_empty() {
        format!("https://bsky.app/profile/{handle}")
    } else if !did.is_empty() {
        format!("https://bsky.app/profile/{did}")
    } else {
        "https://bsky.app/".into()
    };
    // A blocked or missing quote has no author to show. The DID as a
    // display name and handle reads like a broken profile.
    let acct = if unavailable {
        String::new()
    } else if !handle.is_empty() {
        handle.to_string()
    } else if !did.is_empty() {
        did.to_string()
    } else {
        "quoted".into()
    };
    let avatar = if unavailable { "" } else { avatar };
    let account_id = if !did.is_empty() { did } else { profile.as_str() };
    let account = empty_account(account_id, &acct, &acct, &display, &profile, avatar);
    let https = if uri.starts_with("at://") {
        bsky_https_url(&uri, handle)
    } else {
        "https://bsky.app/".into()
    };
    let media_embed = record
        .get("embeds")
        .and_then(|v| v.as_array())
        .and_then(|items| items.first())
        .or_else(|| value.get("embed"));
    let media_json = media_embed
        .map(|v| serde_json::to_string(v).unwrap_or_default())
        .unwrap_or_default();
    let (media, card) = if media_json.is_empty() {
        (Vec::new(), None)
    } else {
        bsky_media_and_card(&media_json, if uri.is_empty() { "quote" } else { &uri })
    };
    let status_id = if uri.is_empty() { "quote:unavailable" } else { &uri };
    // The quoted post's own time; an empty one painted as "0s".
    let quoted_at = if unavailable {
        String::new()
    } else {
        value
            .get("createdAt")
            .or_else(|| record.get("createdAt"))
            .or_else(|| record.get("indexedAt"))
            .and_then(|v| v.as_str())
            .map(str::trim)
            .filter(|t| chrono::DateTime::parse_from_rfc3339(t).is_ok())
            .map(format_time)
            .unwrap_or_default()
    };
    let mut st = base_status(
        status_id,
        &quoted_at,
        &plain_to_html(text),
        if uri.is_empty() { "https://bsky.app/" } else { &uri },
        &https,
        account,
        media,
        card,
    );
    st["sensitive"] = json!(bsky_is_sensitive(&record.to_string()) || bsky_is_sensitive(&json!({"record": value}).to_string()));
    st["source"] = json!("bluesky");
    Some(st)
}

pub(crate) fn materialize_bsky(row: &BskyRow) -> Value {
    let handle = row.author_handle.trim();
    let did = row.author_did.trim();
    let display = if row.author_display.trim().is_empty() {
        if handle.is_empty() {
            did
        } else {
            handle
        }
    } else {
        row.author_display.trim()
    };
    let acct = if handle.is_empty() { did } else { handle };
    let username = acct;
    let profile_url = if handle.is_empty() {
        format!("https://bsky.app/profile/{did}")
    } else {
        format!("https://bsky.app/profile/{handle}")
    };
    let https_url = bsky_https_url(&row.uri, handle);
    let created = format_time(if !row.published_at.is_empty() {
        &row.published_at
    } else {
        &row.indexed_at
    });
    let (media, card) = bsky_media_and_card(&row.embed_json, &row.uri);
    // Keep body as plain-ish HTML paragraphs; lean paint linkifies @/#/URLs.
    let content = bsky_text_to_html(
        row.text.replace("\r\n", "\n").trim(),
        &row.raw_json,
    );
    let account = empty_account(did, username, acct, display, &profile_url, &row.author_avatar);
    // Canonical status_id matches PHP ap_masto_canonical_interaction_keys (bsky:<sha256[:32]>).
    // Keep uri as at:// for Bluesky actions; url as https permalink for object_id parity.
    let mut hasher = Sha256::new();
    hasher.update(row.uri.as_bytes());
    let bsky_sid = format!(
        "bsky:{}",
        &hex::encode(hasher.finalize())[..32]
    );
    let mut st = base_status(
        &bsky_sid,
        &created,
        &content,
        &row.uri,
        &https_url,
        account,
        media,
        card,
    );
    st["reblogs_count"] = json!(row.repost_count);
    st["favourites_count"] = json!(row.like_count);
    st["replies_count"] = json!(row.reply_count);
    st["source"] = json!("bluesky");
    st["author_did"] = json!(did);
    st["language"] = json!("en");
    st["mentions"] = json!(bsky_mentions_from_raw(row.text.trim(), &row.raw_json));
    let cid = bsky_cid_from_raw(&row.raw_json);
    if !cid.is_empty() {
        st["bsky_cid"] = json!(cid);
    }
    // Viewer like/repost/bookmark belongs to masto_* for the signed-in account.
    // raw_json viewer.* is whoever last ingested the post and must not be baked
    // onto every local account's envelope.
    let (_, _, _, like_rec, repost_rec) = bsky_viewer_flags(&row.raw_json);
    if !like_rec.is_empty() {
        st["vaak_bsky_like_record"] = json!(like_rec);
    }
    if !repost_rec.is_empty() {
        st["vaak_bsky_repost_record"] = json!(repost_rec);
    }
    if let Some(quoted) = bsky_quote_status_from_embed(&row.embed_json) {
        let quote_id = quoted.get("uri").cloned().unwrap_or(Value::Null);
        st["vaak_quote_preview"] = quoted.clone();
        st["quote"] = json!({
            "state": "accepted",
            "quoted_status": quoted,
            "quoted_status_id": quote_id,
        });
    } else if let Some(quoted_uri) = bsky_record_quote_uri(&row.raw_json) {
        // Jetstream row whose quoted post was not cached yet: the embed has no
        // quoted record. Paint the pending quote chrome (open link) instead of
        // a bare comment until AppView fills the embed in.
        st["quote_url"] = json!(bsky_https_url(&quoted_uri, ""));
        st["quote"] = json!({"state": "pending", "quoted_status": null, "quoted_status_id": null});
    }
    if bsky_is_sensitive(&row.raw_json) {
        st["sensitive"] = json!(true);
        st["vaak_bsky_sensitive"] = json!(true);
    }
    let parent = bsky_reply_parent_uri(&row.raw_json);
    if !parent.is_empty() {
        st["vaak_in_reply_to_url"] = json!(parent);
    }
    // A valid Bluesky record may contain no text (for example a list/record
    // embed). Never paint that as an empty timeline card; retain a clickable
    // permalink as the minimum useful representation.
    let has_quote = st
        .get("quote")
        .and_then(|q| q.get("quoted_status"))
        .map(|v| v.is_object())
        .unwrap_or(false);
    if row.text.trim().is_empty()
        && st
            .get("media_attachments")
            .and_then(|v| v.as_array())
            .map(|a| a.is_empty())
            .unwrap_or(true)
        && st.get("card").map(|v| v.is_null()).unwrap_or(true)
        && !has_quote
    {
        st["card"] = json!({
            "url": https_url,
            "title": "Bluesky post",
            "description": "Open this post on Bluesky",
            "provider_name": "Bluesky",
            "type": "link"
        });
    }
    st
}

fn actor_to_account(actor: &ActorRow) -> Value {
    let (username, display, acct) = label_account_fields(
        &actor.actor_id,
        &actor.username,
        &actor.display_name,
        &actor.host,
    );
    let mut account = empty_account(
        &actor.actor_id,
        &username,
        &acct,
        &display,
        &actor.actor_id,
        &actor.icon,
    );
    account["emojis"] = actor.emojis.clone();
    if actor.bot {
        account["bot"] = json!(true);
    }
    account
}

/// Extract Mastodon-compatible custom emoji metadata from a cached ActivityPub
/// actor document. PHP accepts both `tag: [{type: Emoji, name, icon}]` and the
/// older Wafrn/Misskey-style `attachment` form; keep this cache-only so a
/// timeline render never performs a remote fetch.
fn actor_emojis(profile: &Value) -> Value {
    let mut out = Vec::new();
    let sources = [profile.get("tag"), profile.get("attachment")];
    for source in sources.into_iter().flatten() {
        let items: Vec<&Value> = match source {
            Value::Array(items) => items.iter().collect(),
            Value::Object(_) => vec![source],
            _ => Vec::new(),
        };
        for item in items {
            if item.get("type").and_then(Value::as_str).map(|t| !t.eq_ignore_ascii_case("emoji")).unwrap_or(true) {
                continue;
            }
            let raw_name = item.get("name").and_then(Value::as_str).unwrap_or("").trim();
            let shortcode = raw_name.trim_matches(':').trim();
            let url = item
                .get("icon")
                .and_then(|v| v.get("url"))
                .and_then(Value::as_str)
                .or_else(|| item.get("image").and_then(Value::as_str))
                .unwrap_or("")
                .trim();
            if shortcode.is_empty() || !url.starts_with("https://") {
                continue;
            }
            if out.iter().any(|e: &Value| e.get("shortcode").and_then(Value::as_str) == Some(shortcode)) {
                continue;
            }
            out.push(json!({
                "shortcode": shortcode,
                "url": url,
                "static_url": url,
                "visible_in_picker": true,
            }));
        }
    }
    Value::Array(out)
}

fn materialize_event_create(row: &EventRow, actor: Option<&ActorRow>) -> Value {
    let created = format_time(&row.created_at);
    let status_id = snowflake_id(&created, row.id, 1);
    let account = if let Some(a) = actor {
        actor_to_account(a)
    } else {
        let (username, display, acct) =
            label_account_fields(&row.actor_id, "", "", &row.host);
        empty_account(
            &row.actor_id,
            &username,
            &acct,
            &display,
            &row.actor_id,
            DEFAULT_AVATAR,
        )
    };
    let mut text = html_entity_decode(&row.summary);
    if text.contains('<') {
        text = strip_tags_simple(&text);
    }
    let (quote_commentary, quote_preview) = split_quote_summary(&text);
    if quote_preview.is_some() {
        text = quote_commentary;
    }
    if matches!(
        text.trim(),
        "(attachment)" | "(media)" | "(poll)" | "(quote)" | "(boost)"
    ) && !row.media_urls.is_empty()
        && row.media_urls != "[]"
    {
        text.clear();
    }
    let content = plain_to_html(text.trim());
    let media = media_from_urls(&row.media_urls, &status_id);
    let uri = if row.object_id.is_empty() {
        row.actor_id.as_str()
    } else {
        row.object_id.as_str()
    };
    let mut st = base_status(&status_id, &created, &content, uri, uri, account, media, None);
    st["sensitive"] = json!(row.sensitive || !row.spoiler_text.trim().is_empty());
    st["spoiler_text"] = json!(row.spoiler_text);
    let parent = row.in_reply_to.trim().trim_end_matches('/');
    if !parent.is_empty() && (parent.starts_with("https://") || parent.starts_with("http://")) {
        st["vaak_in_reply_to_url"] = json!(parent);
        let parent_handle = reply_handle_from_object_url(parent);
        if !parent_handle.is_empty() {
            st["vaak_reply_parent_handle"] = json!(parent_handle);
        }
    }
    if !row.ask_question.trim().is_empty() {
        st["vaak_ask"] = json!({
            "ask_actor": row.ask_actor,
            "ask_question": row.ask_question,
            "ask_answer": row.ask_answer,
        });
    }
    if let Some(quote) = quote_preview {
        let quote_id = quote.get("id").cloned().unwrap_or(Value::Null);
        st["vaak_quote_preview"] = quote.clone();
        // Mastodon 4.4+/Ice Cubes contract. Keep the lean preview extension
        // for VAAK HTML paint, but expose the standard envelope to clients.
        st["quote"] = json!({
            "state": "accepted",
            "quoted_status": quote,
            "quoted_status_id": quote_id,
        });
        st["quote_approval"] = json!({
            "automatic": ["public"],
            "manual": [],
            "current_user": "automatic",
        });
    }
    st
}

/// PHP parity fallback for ActivityPub/Wafrn quote summaries. Native event
/// rows may only retain the enriched summary, so synthesize the same lean
/// quote status shape used by the shared painter instead of leaking `↪ QT` or
/// `RE:` markup into the post body.
fn split_quote_summary(summary: &str) -> (String, Option<Value>) {
    let raw = summary.trim();
    if raw.is_empty() {
        return (String::new(), None);
    }
    static RE: std::sync::OnceLock<Option<regex::Regex>> = std::sync::OnceLock::new();
    let re = RE.get_or_init(|| {
        regex::Regex::new(
            r"(?is)^(.*?)(?:\n\s*\n|\n)(?:↪|➡|→)\s*QT(?:Create|Announce|Update|Note|QuotePost)?\b\s*(?:@([^\s:]+)\s*)?:\s*(.*?)\s*$",
        )
        .ok()
    });
    let captures = re.as_ref().and_then(|r| r.captures(raw));
    let (commentary, acct, quoted) = if let Some(c) = captures {
        (
            c.get(1).map(|m| m.as_str().trim()).unwrap_or(""),
            c.get(2).map(|m| m.as_str().trim()).unwrap_or(""),
            c.get(3).map(|m| m.as_str().trim()).unwrap_or(""),
        )
    } else {
        let re_url = regex::Regex::new(r"(?is)^(.*?)\n\s*RE:\s*(https://\S+)\s*$").ok();
        let Some(c) = re_url.as_ref().and_then(|r| r.captures(raw)) else {
            return (raw.to_string(), None);
        };
        (
            c.get(1).map(|m| m.as_str().trim()).unwrap_or(""),
            "",
            c.get(2).map(|m| m.as_str().trim()).unwrap_or(""),
        )
    };
    if quoted.is_empty() {
        return (commentary.to_string(), None);
    }
    let mut commentary = commentary.to_string();
    // The inbox preserves the explicit quote URL on a leading RE: line,
    // while the QT excerpt itself can contain no URL at all. Keep that
    // identity for cache resolution and remove the duplicate body line.
    // Wafrn writes its own "RE: <url>" inside the post body, after the
    // commentary and before the tags, so the line is not always first
    // (PHP ap_plain_strip_raw_quote_lines drops it wherever it sits).
    let re_line = cached_regex!(r"(?m)^[ \t]*RE:[ \t]*(https://[^\s<>]+)");
    let explicit_url = re_line
        .captures(&commentary)
        .map(|capture| capture[1].trim_end_matches(['.', ',', ')']).to_string());
    let url = explicit_url.clone().or_else(|| regex::Regex::new(r"https://[^\s<>]+")
        .ok()
        .and_then(|r| r.find(quoted).map(|m| m.as_str().trim_end_matches(['.', ',', ')']).to_string())))
        .unwrap_or_default();
    if explicit_url.is_some() {
        let mut tidy: Vec<String> = Vec::new();
        let mut after_re = false;
        for line in commentary.lines() {
            if re_line.is_match(line) {
                // Drop the RE: token; a line that held nothing else goes too.
                let rest = re_line.replace_all(line, "").trim().to_string();
                if !rest.is_empty() {
                    tidy.push(rest);
                }
                after_re = true;
                continue;
            }
            // Wafrn's tag line after RE: starts with a stray space.
            let line = if std::mem::take(&mut after_re) { line.trim() } else { line.trim_end() };
            // No double blank where the RE: line used to sit.
            if line.trim().is_empty() && tidy.last().map_or(true, |prev| prev.trim().is_empty()) {
                continue;
            }
            tidy.push(line.to_string());
        }
        commentary = tidy.join("\n").trim().to_string();
    }
    let acct = acct.trim_start_matches('@');
    let display = if acct.is_empty() { "Quoted post" } else { acct };
    let account_url = if url.is_empty() { String::new() } else { url.clone() };
    let quote_id = if url.is_empty() {
        let mut hasher = Sha256::new();
        hasher.update(quoted.as_bytes());
        format!("quote:{}", &hex::encode(hasher.finalize())[..24])
    } else {
        url.clone()
    };
    let account = json!({
        "id": if acct.is_empty() { "quote:unknown" } else { acct },
        "username": display,
        "acct": if acct.is_empty() { "quoted" } else { acct },
        "display_name": display,
        "avatar": DEFAULT_AVATAR,
        "avatar_static": DEFAULT_AVATAR,
        "url": account_url,
        "uri": if url.is_empty() { String::new() } else { url.clone() },
        "emojis": [],
        "fields": []
    });
    let mut preview = json!({
        "id": quote_id,
        "uri": if url.is_empty() { String::new() } else { url.clone() },
        "url": url,
        "created_at": "",
        "content": plain_to_html(quoted),
        "account": account,
        "media_attachments": [],
        "card": Value::Null,
        "sensitive": false,
        "spoiler_text": "",
        "emojis": []
    });
    if let Some(obj) = preview.as_object_mut() {
        obj.insert("source".into(), json!("quote-summary"));
    }
    (commentary, Some(preview))
}

/// Local note behind a fresh compose event. PHP Home already paints these
/// from `outbox_notes` (admin_render_feed_item): the compose event row stores
/// no media, CW flag or quote metadata, so the event card is a bare copy of
/// what Local shows. Followers get that event id from `home_followers`
/// fan-out, which is why a local post first lands on Home without its image.
fn local_note_for_event(ev: &EventRow) -> Option<String> {
    if !matches!(ev.event_type.as_str(), "Create" | "Quote" | "QuotePost" | "Announce") {
        return None;
    }
    local_note_object(&ev.object_id)
}

/// `https://mkultra.monster/users/{name}/notes/{id}`, slash-trimmed.
fn local_note_object(object_id: &str) -> Option<String> {
    let oid = object_id.trim().trim_end_matches('/');
    let rest = oid.strip_prefix(LOCAL_ACTOR_PREFIX)?;
    let (user, note) = rest.split_once("/notes/")?;
    if user.is_empty()
        || !user.chars().all(|c| c.is_ascii_alphanumeric() || c == '_')
        || note.is_empty()
        || note.contains('/')
    {
        return None;
    }
    Some(oid.to_string())
}

fn local_username_from_url(url: &str) -> Option<String> {
    let url = url.trim_end_matches('/');
    let rest = url.strip_prefix("https://mkultra.monster/users/")?;
    let key = rest.split('/').next().unwrap_or("").trim();
    if key.is_empty()
        || !key
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '_')
    {
        return None;
    }
    Some(key.to_ascii_lowercase())
}

fn reply_handle_from_object_url(url: &str) -> String {
    // Bluesky web URLs use /profile/{handle}/post/{rkey}; unlike ActivityPub
    // /statuses/ and /notes/ URLs the actor is not the URL prefix before a
    // status segment. Preserve the human handle here so local replies to a
    // Bluesky post render as replies (and seed the composer) instead of bare
    // standalone text or a DID.
    if let Some(rest) = url.strip_prefix("https://bsky.app/profile/") {
        let handle = rest.split('/').next().unwrap_or("").trim();
        if !handle.is_empty() && !handle.starts_with("did:") {
            return handle.to_string();
        }
    }
    let actor = url
        .split_once("/statuses/")
        .map(|(prefix, _)| prefix)
        .or_else(|| url.split_once("/notes/").map(|(prefix, _)| prefix))
        .unwrap_or("");
    if actor.is_empty() { return String::new(); }
    let username = actor.rsplit('/').next().unwrap_or("").trim();
    let host = host_from_url(actor);
    if username.is_empty() || host.is_empty() { return String::new(); }
    format!("{username}@{host}")
}

fn local_account_from_profile(
    actor_url: &str,
    username: &str,
    profiles: &HashMap<String, LocalProfile>,
) -> Value {
    let key = username.to_ascii_lowercase();
    let (display, avatar) = if let Some(p) = profiles.get(&key) {
        let mut d = if p.display_name.trim().is_empty() {
            username.to_string()
        } else {
            p.display_name.trim().to_string()
        };
        // Mirrors ap_profile_display_name: vanity ✓ then automated 🤖.
        if p.vanity_verified { d.push_str(" ✓"); }
        if p.automated { d.push_str(" 🤖"); }
        let a = crate::actor_warm::account_media_url(&p.icon_url, actor_url)
            .unwrap_or_else(|| LOCAL_DEFAULT_AVATAR.to_string());
        (d, a)
    } else {
        (username.to_string(), LOCAL_DEFAULT_AVATAR.to_string())
    };
    let mut account = empty_account(actor_url, username, username, &display, actor_url, &avatar);
    if let Some(p) = profiles.get(&key) {
        account["bot"] = json!(p.automated);
        account["discoverable"] = json!(p.discoverable);
        account["indexable"] = json!(p.indexable);
    }
    account
}

fn materialize_outbox(
    row: &OutboxRow,
    owner_username: &str,
    profiles: &HashMap<String, LocalProfile>,
) -> Value {
    let created = format_time(&row.published);
    // Local note snowflake type 0 — use a stable hash slot from the note id.
    let mut hasher = Sha256::new();
    hasher.update(row.id.as_bytes());
    let hex = hex::encode(hasher.finalize());
    let slot = i64::from_str_radix(&hex[..8], 16).unwrap_or(0).abs() % 100_000_000;
    let status_id = snowflake_id(&created, slot, 0);
    let actor_url = row
        .id
        .rsplit_once("/notes/")
        .map(|(p, _)| p.to_string())
        .unwrap_or_else(|| format!("https://mkultra.monster/users/{owner_username}"));
    let username = actor_url
        .rsplit('/')
        .next()
        .unwrap_or(owner_username)
        .to_string();
    let account = local_account_from_profile(&actor_url, &username, profiles);
    let media = media_from_urls(&row.media_urls, &status_id);
    // Media-only compose stores empty <p></p> (and masto_statuses uses "(media)").
    // Without media_attachments lean Home painted a blank card (0.7.39).
    let mut content = row.content.clone();
    let plain = strip_tags_simple(&content);
    let plain_trim = plain.trim();
    if media.is_empty() {
        // keep content as-is
    } else if plain_trim.is_empty()
        || matches!(
            plain_trim,
            "(attachment)" | "(media)" | "(poll)" | "(quote)" | "(boost)"
        )
    {
        content.clear();
    }
    let mut st = base_status(
        &status_id,
        &created,
        &content,
        &row.id,
        &row.id,
        account,
        media,
        None,
    );
    st["sensitive"] = json!(row.sensitive || !row.spoiler_text.trim().is_empty());
    st["spoiler_text"] = json!(row.spoiler_text);
    if !row.ask_question.trim().is_empty() {
        st["vaak_ask"] = json!({
            "ask_actor": row.ask_actor,
            "ask_question": row.ask_question,
            "ask_answer": row.ask_answer,
        });
    }
    if !row.quote_object.trim().is_empty() {
        let target = row.quote_object.trim().trim_end_matches('/');
        // Placeholder until hydrate_local_quote_targets fills the quoted post.
        // A local target names its author in the URL, so show that person
        // rather than an anonymous card.
        let quoted_account = match local_note_author(target) {
            Some(user) => local_account_from_profile(&format!("{LOCAL_ACTOR_PREFIX}{user}"), user, profiles),
            None => empty_account(target, "quoted", "quoted", "Quoted post", target, LOCAL_DEFAULT_AVATAR),
        };
        let quoted = json!({
            "id": target,
            "uri": target,
            "url": target,
            "content": "",
            "account": quoted_account,
            "media_attachments": [],
            "card": {"url": target, "title": "Quoted post", "description": "Open quoted post", "provider_name": "VAAK", "type": "link"}
        });
        st["vaak_quote_preview"] = quoted.clone();
        st["quote"] = json!({"state": "accepted", "quoted_status": quoted, "quoted_status_id": target});
        st["quote_approval"] = json!({"automatic": ["public"], "manual": [], "current_user": "automatic"});
    }
    let parent = row.in_reply_to.trim().trim_end_matches('/');
    if !parent.is_empty() && (parent.starts_with("https://") || parent.starts_with("at://")) {
        st["vaak_in_reply_to_url"] = json!(parent);
        let parent_handle = reply_handle_from_object_url(parent);
        if !parent_handle.is_empty() {
            st["vaak_reply_parent_handle"] = json!(parent_handle);
        }
        if let Some((child_actor, _)) = row.id.rsplit_once("/notes/") {
            if let Some((parent_actor, _)) = parent.rsplit_once("/notes/") {
                if child_actor == parent_actor {
                    st["vaak_self_thread"] = json!(true);
                    // Paint/grouping key; snowflake parent id filled when parent
                    // is in the same hydrate batch (link_outbox_reply_ids).
                    st["in_reply_to_id"] = json!(parent);
                    if let Some(acct_id) = st
                        .get("account")
                        .and_then(|a| a.get("id"))
                        .cloned()
                    {
                        st["in_reply_to_account_id"] = acct_id;
                    }
                }
            }
        }
    }
    st
}

/// Fill local quote targets from outbox storage before painting Home/Local.
/// This keeps quote-boosts from degrading to a bare `quote_object` URL while
/// remaining cache/DB-only and bounded to the current page.
pub(crate) async fn hydrate_local_quote_targets(db: &Client, statuses: &mut [Value]) -> Result<()> {
    hydrate_quote_targets(db, statuses, false).await
}

/// Background-rebuild variant: quoted Fediverse authors still unnamed in
/// `remote_actors` (Mastodon `/ap/users/<snowflake>` with no row, or a
/// placeholder username) get the same bounded signed fetch as timeline
/// authors, so the card shows the real name and avatar instead of the bare
/// host. Request paths keep the cache-only `hydrate_local_quote_targets`.
async fn hydrate_quote_targets_resolving(db: &Client, statuses: &mut [Value]) -> Result<()> {
    hydrate_quote_targets(db, statuses, true).await
}

async fn hydrate_quote_targets(db: &Client, statuses: &mut [Value], resolve_labels: bool) -> Result<()> {
    hydrate_quote_targets_flat(db, statuses, resolve_labels).await?;
    // A boosted quote keeps its quote on the inner reblog. Without this pass
    // a boost of a quote post never left the "Quoted post @quoted" stub,
    // even after the quoted post or its author was cached.
    let mut slots: Vec<usize> = Vec::new();
    let mut inners: Vec<Value> = Vec::new();
    for (i, st) in statuses.iter_mut().enumerate() {
        if st.get("reblog").is_some_and(|r| r.is_object() && r.get("quote").is_some_and(Value::is_object)) {
            slots.push(i);
            inners.push(st["reblog"].take());
        }
    }
    if inners.is_empty() {
        return Ok(());
    }
    let result = hydrate_quote_targets_flat(db, &mut inners, resolve_labels).await;
    for (i, inner) in slots.into_iter().zip(inners) {
        statuses[i]["reblog"] = inner;
    }
    result
}

async fn hydrate_quote_targets_flat(db: &Client, statuses: &mut [Value], resolve_labels: bool) -> Result<()> {
    let mut targets = Vec::new();
    for st in statuses.iter() {
        if let Some(uri) = st.get("quote").and_then(|q| q.get("quoted_status"))
            .and_then(|q| q.get("uri")).and_then(|v| v.as_str())
            .filter(|u| !u.trim().is_empty()) {
            targets.push(uri.trim_end_matches('/').to_string());
        }
    }
    targets.sort();
    targets.dedup();
    if targets.is_empty() {
        for st in statuses.iter_mut() {
            crate::quote_media::rehome_flattened_quote_media(st);
        }
        return Ok(());
    }
    let bsky_targets: Vec<String> = targets
        .iter()
        .filter(|target| !target.starts_with(LOCAL_ACTOR_PREFIX))
        .cloned()
        .collect();
    let bsky_quotes = fetch_bsky_map_for_targets(db, &bsky_targets)
        .await
        .unwrap_or_default();
    // Local notes: the canonical /users/<u>/notes/<id> form, its web alias
    // (/@<u>/<id>), a stored trailing slash, or the Bluesky copy of a local
    // post (bsky_crossposts) all resolve to the same outbox row.
    let crosspost_uris: Vec<String> = targets
        .iter()
        .filter_map(|target| bsky_crosspost_key(target))
        .collect();
    let crossposts: HashMap<String, String> = if crosspost_uris.is_empty() {
        HashMap::new()
    } else {
        db.query(
            "SELECT bsky_uri, rtrim(note_id,'/') FROM bsky_crossposts WHERE bsky_uri = ANY($1)",
            &[&crosspost_uris],
        )
        .await
        .map(|rows| rows.iter().map(|row| (row.get::<_, String>(0), row.get::<_, String>(1))).collect())
        .unwrap_or_default()
    };
    let mut local_aliases: HashMap<String, Vec<String>> = HashMap::new();
    for target in &targets {
        for note in local_note_candidates(target, &crossposts) {
            local_aliases.entry(note).or_default().push(target.clone());
        }
    }
    let local_candidates: Vec<String> = local_aliases.keys().cloned().collect();
    let rows = if local_candidates.is_empty() {
        Vec::new()
    } else {
        db.query(
            "SELECT o.id, COALESCE(o.content,''), COALESCE(o.raw_create_json,''), COALESCE(m.spoiler_text,''), COALESCE(m.sensitive,0)::bigint
             FROM outbox_notes o LEFT JOIN LATERAL (SELECT spoiler_text,sensitive FROM masto_statuses WHERE note_id=o.id OR note_id=o.id||'/' ORDER BY CASE WHEN note_id=o.id THEN 0 ELSE 1 END,local_id DESC LIMIT 1) m ON true
             WHERE o.id=ANY($1) OR o.id=ANY($2)",
            &[&local_candidates, &local_candidates.iter().map(|id| format!("{id}/")).collect::<Vec<_>>()],
        ).await.context("select local quote targets")?
    };
    let local_keys: Vec<String> = local_candidates.iter().filter_map(|uri| uri.strip_prefix(LOCAL_ACTOR_PREFIX).and_then(|rest| rest.split('/').next()).map(str::to_string)).collect();
    let profiles = fetch_local_profiles_map(db, &local_keys).await?;
    let mut by_target: HashMap<String, Value> = HashMap::new();
    for row in rows {
        let id: String = row.get(0);
        let id = id.trim_end_matches('/').to_string();
        let username = id.strip_prefix(LOCAL_ACTOR_PREFIX)
            .and_then(|rest| rest.split('/').next()).unwrap_or("quoted");
        let raw:String=row.get(2);
        let media = media_from_urls(&serde_json::to_string(&attachment_urls_from_create_json(&raw)).unwrap_or_else(|_| "[]".into()), &id);
        let object=serde_json::from_str::<Value>(&raw).ok().and_then(|value|value.get("object").cloned());
        // Explicit current raw empty/false clears older cached presentation.
        let spoiler=object.as_ref().and_then(|value|value.get("summary")).map(|value|value.as_str().unwrap_or("").to_owned()).unwrap_or_else(||row.get::<_,String>(3));
        let sensitive=object.as_ref().and_then(|value|value.get("sensitive")).map(|value|value.as_bool().unwrap_or(false)).unwrap_or_else(||row.get::<_,i64>(4)!=0);
        let quoted = json!({
            "id": id,
            "uri": id,
            "url": id,
            "content": row.get::<_, String>(1),
            "spoiler_text": spoiler,
            "sensitive": sensitive,
            "account": local_account_from_profile(&format!("{LOCAL_ACTOR_PREFIX}{username}"), username, &profiles),
            "media_attachments": media,
        });
        for target in local_aliases.get(&id).into_iter().flatten() {
            by_target.insert(target.clone(), quoted.clone());
        }
    }
    // Remote Fediverse quote targets are durable firehose Create events, not
    // Bluesky rows. Resolve them from the same event/actor caches used by the
    // timeline so a quote does not degrade to the synthetic “Quoted post”
    // placeholder when the original is already ingested locally.
    let fed_targets: Vec<String> = targets
        .iter()
        .filter(|target| {
            !target.starts_with(LOCAL_ACTOR_PREFIX)
                && !target.starts_with("at://")
                && !target.contains("bsky.app/")
        })
        .cloned()
        .collect();
    let fed_quotes = fetch_quote_events_by_object(db, &fed_targets)
        .await
        .unwrap_or_default();
    let fed_actor_ids: Vec<String> = fed_quotes.values().flat_map(|row| [row.actor_id.clone(), row.target_actor.clone()]).collect();
    let fed_actors = fetch_actors_map(db, &fed_actor_ids)
        .await
        .unwrap_or_default();
    let fed_actors = if resolve_labels {
        resolve_missing_actor_labels(db, &fed_actor_ids, fed_actors).await
    } else {
        fed_actors
    };
    for (target, event) in fed_quotes {
        if by_target.contains_key(&target) {
            continue;
        }
        let actor = fed_actors.get(event.actor_id.trim_end_matches('/'));
        let mut quoted = if event.event_type == "Announce" {
            materialize_announce(&event, actor, None, &fed_actors)["reblog"].clone()
        } else { materialize_event_create(&event, actor) };
        // Preserve the requested alias separately from the canonical inner
        // object URI used by current-source and audience checks.
        quoted["vaak_quote_requested_uri"] = json!(target);
        let internal_url = format!(
            "?view=status&object={}&from=home",
            urlencoding_encode(&target)
        );
        quoted["url"] = json!(internal_url.clone());
        if let Some(card) = quoted.get_mut("card").filter(|v| v.is_object()) {
            card["url"] = json!(internal_url);
        }
        by_target.insert(target, quoted);
    }
    for (target, bsky) in bsky_quotes {
        if by_target.contains_key(&target) {
            continue;
        }
        let mut quoted = materialize_bsky(&bsky);
        let internal_url = format!(
            "?view=status&object={}&from=home",
            urlencoding_encode(&target)
        );
        quoted["url"] = json!(internal_url.clone());
        if let Some(card) = quoted.get_mut("card").filter(|v| v.is_object()) {
            card["url"] = json!(internal_url);
        }
        by_target.insert(target, quoted);
    }
    for st in statuses.iter_mut() {
        let target = st.get("quote").and_then(|q| q.get("quoted_status"))
            .and_then(|q| q.get("uri")).and_then(|v| v.as_str()).unwrap_or("")
            .trim_end_matches('/').to_string();
        if let Some(quoted) = by_target.get(&target) {
            st["quote"]["quoted_status"] = quoted.clone();
            st["vaak_quote_preview"] = quoted.clone();
        }
        // After a cache hit replaces the stub. A loaded attachment list wins;
        // a summary that never resolved takes the flattened files inside.
        // Do this before the alias stamp: a null quoted_status must still be
        // null here, or the stamp becomes an alias stub and blocks the claim.
        crate::quote_media::rehome_flattened_quote_media(st);
        if fed_targets.contains(&target) {
            // Also bind unresolved previews to denial checks on the requested
            // aliases: absent recovery must not expose flattened private media.
            st["quote"]["quoted_status"]["vaak_quote_requested_uri"] = json!(target);
            if st.get("vaak_quote_preview").is_some_and(Value::is_object) {
                st["vaak_quote_preview"]["vaak_quote_requested_uri"] = json!(target);
            }
        }
    }
    // A text-only quote summary ("RE: <url>" + "↪ QT: …" without @acct) whose
    // target is not cached still names the author in its URL. Fill the author
    // from remote_actors, else from the URL, so the card does not read
    // "Quoted post @quoted" with the default avatar.
    let anon_targets: Vec<String> = statuses
        .iter()
        .filter(|st| quoted_author_is_anonymous(st))
        .filter_map(|st| st.get("quote").and_then(|q| q.get("quoted_status")).and_then(|q| q.get("uri")).and_then(Value::as_str))
        .map(|u| u.trim_end_matches('/').to_string())
        .filter(|u| fed_targets.contains(u))
        .collect();
    if !anon_targets.is_empty() {
        let actor_ids: Vec<String> = anon_targets.iter().flat_map(|u| quote_author_candidates(u)).collect();
        let actors = fetch_actors_map(db, &actor_ids).await.unwrap_or_default();
        for st in statuses.iter_mut() {
            if !quoted_author_is_anonymous(st) {
                continue;
            }
            let target = st["quote"]["quoted_status"]["uri"].as_str().unwrap_or("").trim_end_matches('/').to_string();
            if !anon_targets.contains(&target) {
                continue;
            }
            let candidates = quote_author_candidates(&target);
            // Self-quote: the quoting post's own author, even when that actor
            // row is not in the batch (Mastodon /ap/users/<id> URLs carry no name).
            let account = self_quote_author(st, &candidates)
                .or_else(|| candidates.iter().find_map(|id| actors.get(id.as_str())).map(actor_to_account))
                .or_else(|| quote_author_from_url(&target));
            if let Some(account) = account {
                st["quote"]["quoted_status"]["account"] = account.clone();
                if st.get("vaak_quote_preview").is_some_and(Value::is_object) {
                    st["vaak_quote_preview"]["account"] = account;
                }
            }
        }
    }
    // A quote summary that names its author ("↪ QT @bryn@host: …") but whose
    // target is not cached still paints split_quote_summary's stub: the
    // handle as the display name and the default avatar. Wafrn post URLs
    // (/fediverse/post/<uuid>) carry no author, so the URL path above cannot
    // help. Use the quoting post's own account when the author quoted
    // themselves, else the cached remote_actors row for that handle.
    let mut wanted: Vec<(String, String)> = Vec::new();
    for st in statuses.iter_mut() {
        let Some(acct) = named_stub_quote_acct(st) else { continue };
        let outer = st.get("account").filter(|a| a.is_object()).cloned();
        if let Some(outer) = outer.filter(|a| account_acct_matches(a, &acct)) {
            set_quote_author(st, outer);
            continue;
        }
        if let Some((user, host)) = acct.split_once('@') {
            wanted.push((user.to_ascii_lowercase(), host.to_ascii_lowercase()));
        }
    }
    wanted.sort();
    wanted.dedup();
    if !wanted.is_empty() {
        let users: Vec<String> = wanted.iter().map(|(u, _)| u.clone()).collect();
        let hosts: Vec<String> = wanted.iter().map(|(_, h)| h.clone()).collect();
        let rows = db
            .query(
                // Matches idx_remote_actors_lower_host_username.
                "SELECT DISTINCT ON (w.h, w.u) COALESCE(r.actor_id,''), w.u, w.h
                 FROM unnest($1::text[], $2::text[]) AS w(u, h)
                 JOIN remote_actors r
                   ON lower(COALESCE(r.host, '')) = w.h AND lower(COALESCE(r.username, '')) = w.u
                 WHERE COALESCE(r.actor_id,'') LIKE 'https://%'
                 ORDER BY w.h, w.u, length(r.actor_id)",
                &[&users, &hosts],
            )
            .await
            .unwrap_or_default();
        let by_acct: HashMap<String, String> = rows
            .iter()
            .map(|row| (format!("{}@{}", row.get::<_, String>(1), row.get::<_, String>(2)), row.get::<_, String>(0)))
            .collect();
        let ids: Vec<String> = by_acct.values().cloned().collect();
        let actors = fetch_actors_map(db, &ids).await.unwrap_or_default();
        for st in statuses.iter_mut() {
            let Some(acct) = named_stub_quote_acct(st) else { continue };
            let account = by_acct
                .get(&acct.to_ascii_lowercase())
                .and_then(|id| actors.get(id.trim_end_matches('/')))
                .map(actor_to_account);
            if let Some(account) = account {
                set_quote_author(st, account);
            }
        }
    }
    Ok(())
}

/// Username in a local note URL (`/users/<u>/notes/<id>` or `/@<u>/<id>`).
fn local_note_author(target: &str) -> Option<&str> {
    let rest = target.trim().trim_end_matches('/');
    let rest = rest
        .strip_prefix(LOCAL_ACTOR_PREFIX)
        .and_then(|r| r.split_once("/notes/").map(|(user, _)| user))
        .or_else(|| {
            rest.strip_prefix("https://mkultra.monster/@")
                .and_then(|r| r.split_once('/').map(|(user, _)| user))
        })?;
    (!rest.is_empty() && !rest.contains('/') && !rest.contains('@')).then_some(rest)
}

/// `at://` key of a Bluesky quote target, for bsky_crossposts lookups.
fn bsky_crosspost_key(target: &str) -> Option<String> {
    if target.starts_with("at://") {
        return Some(target.trim_end_matches('/').to_string());
    }
    crate::profile_quote_warm::direct_at_uri(target)
}

/// Canonical local outbox ids a quote target may name: the note itself, its
/// web alias, or the local original of a crossposted Bluesky copy.
fn local_note_candidates(target: &str, crossposts: &HashMap<String, String>) -> Vec<String> {
    let mut out: Vec<String> = Vec::new();
    if let Some(note) = bsky_crosspost_key(target).and_then(|key| crossposts.get(&key)) {
        out.push(note.trim_end_matches('/').to_string());
    }
    if local_note_author(target).is_some() {
        out.extend(
            quote_object_candidates(target)
                .into_iter()
                .filter(|c| c.starts_with(LOCAL_ACTOR_PREFIX) && c.contains("/notes/")),
        );
    }
    out.retain(|c| c.starts_with(LOCAL_ACTOR_PREFIX));
    out.sort();
    out.dedup();
    out
}

/// Handle of a quote-summary stub author that was never resolved to a real
/// account (no cached target, still the default avatar).
fn named_stub_quote_acct(st: &Value) -> Option<String> {
    let q = st.get("quote").and_then(|q| q.get("quoted_status")).filter(|v| v.is_object())?;
    if q.get("source").and_then(Value::as_str) != Some("quote-summary") {
        return None;
    }
    let account = q.get("account")?;
    let avatar = account.get("avatar").and_then(Value::as_str).unwrap_or("");
    if !avatar.is_empty() && avatar != DEFAULT_AVATAR {
        return None;
    }
    let acct = account.get("acct").and_then(Value::as_str).unwrap_or("").trim().trim_start_matches('@');
    if acct.is_empty() || acct == "quoted" || !acct.contains('@') {
        return None;
    }
    Some(acct.to_string())
}

/// The quoting post's own account when the quote target's author URL is that
/// account (a self-quote), so it paints with the real name and face even if
/// the actor row was not loaded for this page.
fn self_quote_author(st: &Value, candidates: &[String]) -> Option<Value> {
    let account = st.get("account").filter(|a| a.is_object())?;
    ["uri", "url", "id"]
        .iter()
        .filter_map(|k| account.get(*k).and_then(Value::as_str))
        .map(|v| v.trim().trim_end_matches('/'))
        .filter(|v| v.starts_with("https://"))
        .any(|v| candidates.iter().any(|c| c.eq_ignore_ascii_case(v)))
        .then(|| account.clone())
}

/// Same person: compare the full handle, ignoring case and a leading "@".
fn account_acct_matches(account: &Value, acct: &str) -> bool {
    let own = account.get("acct").and_then(Value::as_str).unwrap_or("").trim().trim_start_matches('@');
    !own.is_empty() && own.eq_ignore_ascii_case(acct.trim().trim_start_matches('@'))
}

fn set_quote_author(st: &mut Value, account: Value) {
    st["quote"]["quoted_status"]["account"] = account.clone();
    if st.get("vaak_quote_preview").is_some_and(Value::is_object) {
        st["vaak_quote_preview"]["account"] = account;
    }
}

/// The quote card still carries split_quote_summary's anonymous stub author.
fn quoted_author_is_anonymous(st: &Value) -> bool {
    let Some(q) = st.get("quote").and_then(|q| q.get("quoted_status")).filter(|v| v.is_object()) else { return false };
    if q.get("source").and_then(Value::as_str) != Some("quote-summary") {
        return false;
    }
    let acct = q.get("account").and_then(|a| a.get("acct")).and_then(Value::as_str).unwrap_or("").trim();
    acct.is_empty() || acct == "quoted"
}

/// Actor ids a status URL most likely belongs to, cache keys for remote_actors.
/// `https://h/users/a/statuses/1` and `https://h/ap/users/9/statuses/1` keep
/// their prefix; Mastodon web `https://h/@a/1` maps to `https://h/users/a`.
pub(crate) fn quote_author_candidates(url: &str) -> Vec<String> {
    let url = url.trim().trim_end_matches('/');
    let Some(rest) = url.strip_prefix("https://") else { return Vec::new() };
    let Some((host, path)) = rest.split_once('/') else { return Vec::new() };
    if host.is_empty() {
        return Vec::new();
    }
    let mut out = Vec::new();
    for marker in ["/statuses/", "/notes/", "/posts/"] {
        if let Some(idx) = url.find(marker) {
            let prefix = &url[..idx];
            if prefix.len() > "https://".len() + host.len() {
                out.push(prefix.to_string());
            }
        }
    }
    if let Some(user) = path.strip_prefix('@').and_then(|p| p.split('/').next()) {
        if !user.is_empty() && !user.contains('@') {
            out.push(format!("https://{host}/users/{user}"));
            out.push(format!("https://{host}/@{user}"));
        }
    }
    out.dedup();
    out
}

/// Uncached author: a readable handle from the URL when it has one, else the
/// host as the handle (numeric /ap/users/{id} actors have no name in the URL).
fn quote_author_from_url(url: &str) -> Option<Value> {
    let trimmed = url.trim().trim_end_matches('/');
    let rest = trimmed.strip_prefix("https://")?;
    let (host, path) = rest.split_once('/')?;
    let host = host.to_ascii_lowercase();
    let user = path
        .strip_prefix('@')
        .and_then(|p| p.split('/').next())
        .or_else(|| {
            path.strip_prefix("users/")
                .and_then(|p| p.split('/').next())
        })
        .filter(|u| !u.is_empty() && !u.contains('@') && !u.chars().all(|c| c.is_ascii_digit()));
    let actor_url = quote_author_candidates(trimmed).into_iter().next().unwrap_or_default();
    let (acct, display) = match user {
        Some(user) => (format!("{user}@{host}"), user.to_string()),
        None => (host.clone(), "Quoted post".to_string()),
    };
    Some(json!({
        "id": actor_url,
        "username": display,
        "acct": acct,
        "display_name": display,
        "avatar": DEFAULT_AVATAR,
        "avatar_static": DEFAULT_AVATAR,
        "url": actor_url,
        "uri": actor_url,
        "emojis": [],
        "fields": []
    }))
}

/// Pull https attachment URLs from a stored Create/Note JSON blob.
fn attachment_urls_from_create_json(raw: &str) -> Vec<String> {
    let Ok(decoded) = serde_json::from_str::<Value>(raw) else {
        return Vec::new();
    };
    let obj = decoded
        .get("object")
        .filter(|v| v.is_object())
        .cloned()
        .unwrap_or(decoded);
    let atts = match obj.get("attachment") {
        Some(Value::Array(a)) => a.clone(),
        Some(Value::Object(o)) => vec![Value::Object(o.clone())],
        _ => return Vec::new(),
    };
    let mut out = Vec::new();
    for att in atts {
        if out.len() >= 4 {
            break;
        }
        let url = att
            .get("url")
            .and_then(|u| {
                u.as_str()
                    .map(|s| s.to_string())
                    .or_else(|| u.get("href").and_then(|h| h.as_str()).map(|s| s.to_string()))
            })
            .unwrap_or_default();
        let url = url.trim();
        if url.to_ascii_lowercase().starts_with("https://") {
            out.push(url.to_string());
        }
    }
    out
}

/// Warm hydrate rows often keep a numeric `in_reply_to_id` and omit the parent
/// URL. Profile paint reads `outbox_notes.in_reply_to` at request time, which
/// is why self-replies thread there and show up loose on Home/Local/Federated.
pub async fn stamp_missing_reply_parents(db: &Client, statuses: &mut [Value]) {
    let mut wanted: Vec<String> = Vec::new();
    for st in statuses.iter() {
        if st
            .get("vaak_in_reply_to_url")
            .and_then(|v| v.as_str())
            .map(|s| !s.trim().is_empty())
            .unwrap_or(false)
        {
            continue;
        }
        let uri = crate::self_thread::status_object_uri(st);
        if uri.starts_with("https://") {
            wanted.push(uri);
        }
    }
    if wanted.is_empty() {
        return;
    }
    let mut variants = Vec::new();
    for uri in &wanted {
        variants.push(uri.clone());
        variants.push(format!("{uri}/"));
    }
    variants.sort();
    variants.dedup();
    let mut by_uri: HashMap<String, String> = HashMap::new();
    if let Ok(rows) = db
        .query(
            "SELECT id, COALESCE(in_reply_to, '') FROM outbox_notes WHERE id = ANY($1)",
            &[&variants],
        )
        .await
    {
        for row in rows {
            let id: String = row.get(0);
            let parent = row.get::<_, String>(1).trim().trim_end_matches('/').to_string();
            if parent.starts_with("https://") || parent.starts_with("at://") {
                by_uri.insert(id.trim_end_matches('/').to_string(), parent);
            }
        }
    }
    let still: Vec<String> = wanted
        .iter()
        .filter(|uri| !by_uri.contains_key(uri.as_str()))
        .cloned()
        .collect();
    if !still.is_empty() {
        if let Ok(rows) = db
            .query(
                "SELECT DISTINCT ON (rtrim(object_id, '/'))
                        rtrim(object_id, '/'), COALESCE(in_reply_to, '')
                 FROM events
                 WHERE type = 'Create' AND rtrim(object_id, '/') = ANY($1)
                 ORDER BY rtrim(object_id, '/'), id DESC",
                &[&still],
            )
            .await
        {
            for row in rows {
                let id: String = row.get(0);
                let parent = row.get::<_, String>(1).trim().trim_end_matches('/').to_string();
                if parent.starts_with("https://") || parent.starts_with("at://") {
                    by_uri.entry(id).or_insert(parent);
                }
            }
        }
    }
    for st in statuses.iter_mut() {
        if st
            .get("vaak_in_reply_to_url")
            .and_then(|v| v.as_str())
            .map(|s| !s.trim().is_empty())
            .unwrap_or(false)
        {
            continue;
        }
        let uri = crate::self_thread::status_object_uri(st);
        if let Some(parent) = by_uri.get(&uri) {
            st["vaak_in_reply_to_url"] = json!(parent);
            if crate::self_thread::self_reply_parent_uri(st).is_some() {
                st["vaak_self_thread"] = json!(true);
            }
        }
    }
}

/// Create rows for self-reply parents that are not local outbox notes.
pub async fn fetch_event_parent_statuses(
    db: &Client,
    uris: &[String],
) -> Result<HashMap<String, Value>> {
    let rows = fetch_creates_by_object(db, uris).await?;
    let actor_ids: Vec<String> = rows
        .values()
        .map(|row| row.actor_id.clone())
        .filter(|id| !id.is_empty())
        .collect();
    let actors = fetch_actors_map(db, &actor_ids).await.unwrap_or_default();
    let mut map = HashMap::new();
    for (key, row) in rows {
        let actor = actors.get(row.actor_id.trim_end_matches('/'));
        map.insert(key, materialize_event_create(&row, actor));
    }
    Ok(map)
}

/// When parent + tip land in the same hydrate page, point in_reply_to_id at the
/// parent's status id (snowflake) instead of the note URL.
pub fn link_outbox_reply_ids(statuses: &mut [Value]) {
    let mut uri_to_id: HashMap<String, String> = HashMap::new();
    for st in statuses.iter() {
        let uri = st
            .get("uri")
            .and_then(|v| v.as_str())
            .or_else(|| st.get("url").and_then(|v| v.as_str()))
            .unwrap_or("")
            .trim()
            .trim_end_matches('/');
        let id = st.get("id").and_then(|v| v.as_str()).unwrap_or("");
        if !uri.is_empty() && !id.is_empty() {
            uri_to_id.insert(uri.to_string(), id.to_string());
        }
    }
    for st in statuses.iter_mut() {
        let parent = st
            .get("vaak_in_reply_to_url")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .trim()
            .trim_end_matches('/');
        if parent.is_empty() {
            continue;
        }
        if let Some(pid) = uri_to_id.get(parent) {
            st["in_reply_to_id"] = json!(pid);
        }
    }
}

fn strip_tags_simple(html: &str) -> String {
    let mut out = String::with_capacity(html.len());
    let mut in_tag = false;
    for c in html.chars() {
        match c {
            '<' => in_tag = true,
            '>' => in_tag = false,
            _ if !in_tag => out.push(c),
            _ => {}
        }
    }
    out.replace("&nbsp;", " ")
        .replace("&amp;", "&")
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&#39;", "'")
}

pub(crate) fn html_entity_decode(s: &str) -> String {
    crate::html_entities::decode(s)
}

fn link_header(statuses: &[Value], limit: i64, view: &str) -> String {
    if statuses.is_empty() {
        return String::new();
    }
    let first = statuses[0]
        .get("id")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let last = statuses[statuses.len() - 1]
        .get("id")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let (base, extra) = match view {
        "local" => (
            "https://mkultra.monster/api/v1/timelines/public",
            "&local=true",
        ),
        "feed" => ("https://mkultra.monster/api/v1/timelines/public", ""),
        _ => ("https://mkultra.monster/api/v1/timelines/home", ""),
    };
    let mut parts = Vec::new();
    if !last.is_empty() {
        parts.push(format!(
            "<{base}?limit={limit}{extra}&max_id={last}>; rel=\"next\""
        ));
    }
    if !first.is_empty() {
        parts.push(format!(
            "<{base}?limit={limit}{extra}&min_id={first}>; rel=\"prev\""
        ));
    }
    parts.join(", ")
}

/// The ranked envelope Home/Local/Federated pages are cut from: the deepest
/// one listed in the owner index (then the newest warm_ts).
async fn select_ranked_envelope(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    view: &str,
    algorithm_on: bool,
) -> Result<(String, Value)> {
    let view = normalize_view(view);
    let index_key = format!("vaak:timeline:owner-index:v1:{owner}");
    let index = redis_util::json_get(redis, &index_key).await?;
    let logicals = collect_view_logicals(index.as_ref(), view);
    if logicals.is_empty() {
        bail!("owner ranked index miss (no {view} logical)");
    }

    // Owner index can list several follow-fingerprint keys. Prefer the deepest
    // envelope (then newest warm_ts) so hydrate/HTML deep scroll is not stuck
    // on a stale 160-item fan-out head while a fresh 400+ ranked warm exists.
    let ranked_epoch = redis_util::generation(redis, redis_util::RANKED_EPOCH_KEY).await?;
    let mut best: Option<(String, Value, usize, i64)> = None;
    for logical in &logicals {
        if view == "home" && !home_logical_matches_algorithm(logical, algorithm_on) { continue; }
        let Some(env) = redis_util::ranked_json_get(redis, &ranked_epoch, logical).await? else {
            continue;
        };
        let n = env
            .get("ranked")
            .and_then(|v| v.as_array())
            .map(|a| a.len())
            .unwrap_or(0);
        if n == 0 {
            continue;
        }
        let ts = env
            .get("warm_ts")
            .or_else(|| env.get("ts"))
            .and_then(|v| v.as_i64())
            .unwrap_or(0);
        let replace = match &best {
            None => true,
            Some((_, _, bn, bts)) => n > *bn || (n == *bn && ts > *bts),
        };
        if replace {
            best = Some((logical.clone(), env, n, ts));
        }
    }
    let (logical, env, _n, _ts) = best
        .with_context(|| format!("ranked {view} envelope miss"))?;
    Ok((logical, env))
}

/// Length of the ranked list and the oldest placement time in it.
///
/// The ranked head is not in time order: the algorithm nudges rows, and RSS
/// items are queued in with no placement time at all. Older pages must start
/// where the whole head stops, never at the time of whichever row happened
/// to be last on a page.
pub(crate) async fn ranked_head_bounds(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    view: &str,
    algorithm_on: bool,
) -> Option<RankedBounds> {
    let (_logical, env) = select_ranked_envelope(redis, owner, view, algorithm_on).await.ok()?;
    let ranked = env.get("ranked").and_then(Value::as_array)?;
    Some(RankedBounds {
        len: ranked.len(),
        floor: ranked_floor(ranked),
    })
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct RankedBounds {
    pub len: usize,
    /// Oldest positive `sort` (unix seconds); None when no row carries one.
    pub floor: Option<i64>,
}

fn ranked_floor(ranked: &[Value]) -> Option<i64> {
    ranked
        .iter()
        .filter_map(|row| row.get("sort").and_then(Value::as_i64))
        .filter(|sort| *sort > 0)
        .min()
}

async fn load_ranked_head_for_view(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    want: usize,
    view: &str,
    algorithm_on: bool,
) -> Result<(Vec<RankedEntry>, String)> {
    let (logical, env) = select_ranked_envelope(redis, owner, view, algorithm_on).await?;
    let ranked = env
        .get("ranked")
        .and_then(|v| v.as_array())
        .cloned()
        .unwrap_or_default();
    let mut out = Vec::new();
    for it in ranked.into_iter().take(want) {
        let kind = it
            .get("k")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_string();
        let id = it
            .get("id")
            .map(|v| match v {
                Value::String(s) => s.clone(),
                Value::Number(n) => n.to_string(),
                _ => String::new(),
            })
            .unwrap_or_default();
        if kind.is_empty() || id.is_empty() {
            continue;
        }
        let source = it.get("s").and_then(Value::as_str).unwrap_or("").to_string();
        out.push(RankedEntry { kind, id, source });
    }
    Ok((out, logical))
}

#[allow(dead_code)]
async fn load_ranked_head(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    want: usize,
) -> Result<(Vec<RankedEntry>, String)> {
    load_ranked_head_for_view(redis, owner, want, "home", true).await
}

async fn fetch_rss_map(db: &Client, ids: &[i64], owner: i64) -> Result<HashMap<i64, RssRow>> {
    let mut map = HashMap::new();
    if ids.is_empty() {
        return Ok(map);
    }
    // rss_feeds.owner_user_id is int4; rss_items.id is bigint.
    let owner_i32 = i32::try_from(owner).unwrap_or(0);
    let rows = db
        .query(
            "SELECT i.id, i.feed_id, COALESCE(i.url,''), COALESCE(i.title,''),
                    COALESCE(i.summary_text,''), COALESCE(i.image_url,''),
                    COALESCE(i.published_at::text, i.ingested_at::text, ''),
                    COALESCE(f.title,''), COALESCE(f.favicon_url,''),
                    COALESCE(f.site_url,''), COALESCE(f.feed_url,''),
                    -- to_jsonb keeps this working before the media columns exist.
                    COALESCE(to_jsonb(i)->>'media_json',''),
                    COALESCE((to_jsonb(i)->>'sensitive')::boolean, FALSE),
                    COALESCE(to_jsonb(i)->>'spoiler_text','')
             FROM rss_items i
             JOIN rss_feeds f ON f.id = i.feed_id
             WHERE i.id = ANY($1) AND f.owner_user_id = $2",
            &[&ids, &owner_i32],
        )
        .await
        .context("select rss_items for hydrate")?;
    for row in rows {
        let id: i64 = row.get(0);
        map.insert(
            id,
            RssRow {
                id,
                feed_id: row.get(1),
                url: row.get(2),
                title: row.get(3),
                summary_text: row.get(4),
                image_url: row.get(5),
                published_at: row.get(6),
                feed_title: row.get(7),
                feed_favicon: row.get(8),
                feed_site_url: row.get(9),
                feed_url: row.get(10),
                media_json: row.get(11),
                sensitive: row.get(12),
                spoiler_text: row.get(13),
            },
        );
    }
    Ok(map)
}

pub(crate) async fn fetch_bsky_map(db: &Client, uris: &[String]) -> Result<HashMap<String, BskyRow>> {
    let mut map = HashMap::new();
    if uris.is_empty() {
        return Ok(map);
    }
    let rows = db
        .query(
            "SELECT bsky_uri, COALESCE(author_did,''), COALESCE(author_handle,''),
                    COALESCE(author_display,''), COALESCE(author_avatar,''),
                    COALESCE(indexed_at::text,''), COALESCE(published_at::text,''),
                    COALESCE(text,''), COALESCE(embed_json,''), COALESCE(raw_json,''),
                    COALESCE(like_count,0), COALESCE(repost_count,0), COALESCE(reply_count,0)
             FROM bsky_posts WHERE bsky_uri = ANY($1)",
            &[&uris],
        )
        .await
        .context("select bsky_posts for hydrate")?;
    for row in rows {
        let uri: String = row.get(0);
        map.insert(
            uri.clone(),
            BskyRow {
                uri,
                author_did: row.get(1),
                author_handle: row.get(2),
                author_display: row.get(3),
                author_avatar: row.get(4),
                indexed_at: row.get(5),
                published_at: row.get(6),
                text: row.get(7),
                embed_json: row.get(8),
                raw_json: row.get(9),
                like_count: i64::from(row.get::<_, i32>(10)),
                repost_count: i64::from(row.get::<_, i32>(11)),
                reply_count: i64::from(row.get::<_, i32>(12)),
            },
        );
    }
    // PHP parity: thin Jetstream/AppView rows can have empty denormalized
    // author columns while raw_json already contains the PostView author.
    // Patch those fields before the durable profile-cache fallback so a new
    // Bluesky card never paints as “Bluesky User” merely because actor-warm is
    // a few seconds behind ingestion.
    for post in map.values_mut() {
        if let Ok(raw) = serde_json::from_str::<Value>(&post.raw_json) {
            let author = raw.get("author")
                .or_else(|| raw.get("post").and_then(|p| p.get("author")));
            if let Some(author) = author {
                if post.author_handle.trim().is_empty() {
                    post.author_handle = author.get("handle").and_then(|v| v.as_str()).unwrap_or("").to_string();
                }
                if post.author_display.trim().is_empty() {
                    post.author_display = author.get("displayName").or_else(|| author.get("display_name"))
                        .and_then(|v| v.as_str()).unwrap_or("").to_string();
                }
                if post.author_avatar.trim().is_empty() {
                    post.author_avatar = crate::actor_warm::bsky_avatar_url(author.get("avatar"), &post.author_did)
                        .unwrap_or_default();
                }
            }
        }
    }
    // Jetstream can persist a thin post before its author view arrives, and a
    // post row keeps the avatar CID it was stored with even after the author
    // changes it (the old blob then 404s on the CDN). The durable actor-profile
    // cache is what actor-warm refreshes, so it fills gaps and replaces a post
    // avatar that is older than the cached profile. Both writers key a row by
    // the bare DID, so the primary-key lookup is enough.
    let mut dids: Vec<String> = map.values()
        .map(|r| r.author_did.trim().to_string())
        .filter(|did| did.starts_with("did:"))
        .collect();
    dids.sort();
    dids.dedup();
    // Quoted posts carry an author snapshot inside embed_json. Fill it from the
    // same profile cache (one shared lookup for post and quote authors).
    let mut quoted_dids: Vec<String> = map.values()
        .filter_map(|r| quoted_embed_author_did(&r.embed_json))
        .collect();
    quoted_dids.sort();
    quoted_dids.dedup();
    if !quoted_dids.is_empty() {
        let mut known = fetch_bsky_author_cards(db, &quoted_dids).await;
        let missing: Vec<String> = quoted_dids.iter().filter(|d| !known.contains_key(*d)).cloned().collect();
        if !missing.is_empty() {
            for (did, card) in fetch_bsky_post_author_cards(db, &missing).await {
                known.entry(did).or_insert(card);
            }
        }
        for post in map.values_mut() {
            if let Some(patched) = fill_quoted_embed_author(&post.embed_json, &known) {
                post.embed_json = patched;
            }
        }
    }
    if !dids.is_empty() {
        if let Ok(rows) = db.query(
            "SELECT actor_ref, profile_json, COALESCE(updated_at::text,'') FROM bsky_actor_profiles WHERE actor_ref = ANY($1)",
            &[&dids],
        ).await {
            for row in rows {
                let did: String = row.get(0);
                let raw: String = row.get(1);
                let updated_at: String = row.get(2);
                let Ok(profile) = serde_json::from_str::<Value>(&raw) else { continue; };
                let handle = profile.get("handle").and_then(|v| v.as_str()).unwrap_or("").to_string();
                let display = profile.get("displayName").or_else(|| profile.get("display_name")).and_then(|v| v.as_str()).unwrap_or("").to_string();
                let avatar = crate::actor_warm::bsky_avatar_url(profile.get("avatar"), &did).unwrap_or_default();
                let profile_ts = bsky_profile_ts(&updated_at);
                for post in map.values_mut().filter(|p| p.author_did == did) {
                    if post.author_handle.trim().is_empty() { post.author_handle = handle.clone(); }
                    if post.author_display.trim().is_empty() { post.author_display = display.clone(); }
                    if prefer_profile_avatar(&post.author_avatar, &post.indexed_at, &avatar, profile_ts) {
                        post.author_avatar = avatar.clone();
                    }
                }
            }
        }
    }
    Ok(map)
}

/// Best-known Bluesky author fields for one DID.
#[derive(Clone, Debug, Default)]
pub(crate) struct BskyAuthorCard {
    pub(crate) handle: String,
    pub(crate) display: String,
    pub(crate) avatar: String,
    /// True when the values come from the durable profile cache (what the
    /// hover card shows), which outranks an embed's ingest-time snapshot.
    pub(crate) from_profile: bool,
}

/// The quoted viewRecord inside a Bluesky embed (record or recordWithMedia),
/// using the same shape rules as `bsky_quote_status_from_embed`.
fn quoted_embed_record_mut(embed: &mut Value) -> Option<&mut Value> {
    let etype = embed.get("$type").and_then(Value::as_str).unwrap_or("").to_ascii_lowercase();
    if !etype.contains("record") {
        return None;
    }
    let with_media = etype.contains("recordwithmedia");
    let record = embed.get_mut("record").filter(|v| v.is_object())?;
    let nested = record.get("record").is_some_and(|inner| {
        inner.is_object()
            && (with_media || inner.get("author").is_some() || inner.get("value").is_some() || inner.get("text").is_some())
    });
    if nested {
        return record.get_mut("record");
    }
    Some(record)
}

/// A quote that older PHP compact caches rebuilt from viewBlocked /
/// viewNotFound / viewDetached: a viewRecord with no text, no timestamp and
/// no media. A real quoted post always has `value.createdAt`. Mirrors PHP
/// ap_bsky_quote_view_is_hollow.
fn quoted_view_is_hollow(record: &Value) -> bool {
    let vtype = record.get("$type").and_then(Value::as_str).unwrap_or("").to_ascii_lowercase();
    if !vtype.is_empty() && !vtype.contains("viewrecord") {
        return false;
    }
    let field = |v: Option<&Value>| v.and_then(Value::as_str).unwrap_or("").trim().is_empty();
    let value = record.get("value");
    let empty_embeds = record.get("embeds").and_then(Value::as_array).is_none_or(Vec::is_empty);
    let no_value_embed = value.and_then(|v| v.get("embed")).is_none_or(Value::is_null);
    field(value.and_then(|v| v.get("text")))
        && field(value.and_then(|v| v.get("createdAt")))
        && field(record.get("text"))
        && field(record.get("createdAt"))
        && field(record.get("indexedAt"))
        && empty_embeds
        && no_value_embed
        && record.get("uri").and_then(Value::as_str).unwrap_or("").trim().starts_with("at://")
}

/// DID of a quoted post's author: the embed author, else the at:// URI.
fn quoted_record_did(record: &Value) -> Option<String> {
    let vtype = record.get("$type").and_then(Value::as_str).unwrap_or("").to_ascii_lowercase();
    if vtype.contains("notfound") || vtype.contains("blocked") || vtype.contains("detached")
        || vtype.contains("generatorview") || vtype.contains("listview")
        || vtype.contains("starterpack") || vtype.contains("labelerview")
        || quoted_view_is_hollow(record) {
        return None;
    }
    let did = record.get("author").and_then(|a| a.get("did")).and_then(Value::as_str).unwrap_or("").trim();
    if did.starts_with("did:") {
        return Some(did.to_string());
    }
    let uri = record.get("uri").and_then(Value::as_str).unwrap_or("").trim();
    let rest = uri.strip_prefix("at://")?;
    let (did, path) = rest.split_once('/')?;
    (did.starts_with("did:") && path.starts_with("app.bsky.feed.post/")).then(|| did.to_string())
}

fn quoted_embed_author_did(embed_json: &str) -> Option<String> {
    if !embed_json.contains("record") {
        return None;
    }
    let mut embed: Value = serde_json::from_str(embed_json).ok()?;
    quoted_record_did(quoted_embed_record_mut(&mut embed)?)
}

/// Rewrite a quoted author with the best-known card. The profile cache wins
/// (embed avatars can be retired CIDs that 404 into the default face); a
/// bsky_posts fallback only fills empty fields. None when nothing changed.
fn fill_quoted_embed_author(embed_json: &str, known: &HashMap<String, BskyAuthorCard>) -> Option<String> {
    if known.is_empty() || !embed_json.contains("record") {
        return None;
    }
    let mut embed: Value = serde_json::from_str(embed_json).ok()?;
    let record = quoted_embed_record_mut(&mut embed)?;
    let did = quoted_record_did(record)?;
    let card = known.get(&did)?;
    if !record.get("author").is_some_and(Value::is_object) {
        record["author"] = json!({});
    }
    let author = record.get_mut("author")?;
    let mut changed = false;
    let mut set = |key: &str, value: &str, force: bool| {
        let value = value.trim();
        if value.is_empty() {
            return;
        }
        let current = author.get(key).and_then(Value::as_str).unwrap_or("").trim().to_string();
        let thin = current.is_empty()
            || (key == "handle" && (current.starts_with("did:") || current == "handle.invalid"))
            || (key == "avatar" && (!current.starts_with("https://") || current == DEFAULT_AVATAR));
        if current != value && (thin || force) {
            author[key] = json!(value);
            changed = true;
        }
    };
    set("did", &did, false);
    set("handle", &card.handle, card.from_profile);
    set("displayName", &card.display, card.from_profile);
    set("avatar", &card.avatar, card.from_profile);
    if !changed {
        return None;
    }
    serde_json::to_string(&embed).ok()
}

/// Durable Bluesky profile cache rows (actor-warm / hover card), keyed by DID.
async fn fetch_bsky_author_cards(db: &Client, dids: &[String]) -> HashMap<String, BskyAuthorCard> {
    let mut out = HashMap::new();
    if dids.is_empty() {
        return out;
    }
    let Ok(rows) = db.query(
        "SELECT COALESCE(did, actor_ref), actor_ref, profile_json FROM bsky_actor_profiles
         WHERE actor_ref = ANY($1) OR did = ANY($1)
         ORDER BY updated_at DESC",
        &[&dids],
    ).await else {
        return out;
    };
    for row in rows {
        let did: String = row.get(0);
        let actor_ref: String = row.get(1);
        let did = if did.starts_with("did:") { did } else { actor_ref };
        if !did.starts_with("did:") || out.contains_key(&did) {
            continue;
        }
        let Ok(profile) = serde_json::from_str::<Value>(&row.get::<_, String>(2)) else { continue };
        let handle = profile.get("handle").and_then(Value::as_str).unwrap_or("").trim();
        let display = profile.get("displayName").or_else(|| profile.get("display_name"))
            .and_then(Value::as_str).unwrap_or("").trim();
        let card = BskyAuthorCard {
            handle: if handle.starts_with("did:") || handle == "handle.invalid" { String::new() } else { handle.to_string() },
            display: if display.eq_ignore_ascii_case("bluesky user") { String::new() } else { display.to_string() },
            avatar: crate::actor_warm::bsky_avatar_url(profile.get("avatar"), &did).unwrap_or_default(),
            from_profile: true,
        };
        out.insert(did, card);
    }
    out
}

/// Newest stored post per DID (matches idx_bsky_posts_author_idx), for authors
/// the profile cache has not seen yet.
async fn fetch_bsky_post_author_cards(db: &Client, dids: &[String]) -> HashMap<String, BskyAuthorCard> {
    let mut out = HashMap::new();
    if dids.is_empty() {
        return out;
    }
    let Ok(rows) = db.query(
        "SELECT d.did, p.h, p.n, p.a
         FROM unnest($1::text[]) AS d(did)
         CROSS JOIN LATERAL (
             SELECT COALESCE(author_handle,'') AS h, COALESCE(author_display,'') AS n, COALESCE(author_avatar,'') AS a
             FROM bsky_posts
             WHERE author_did = d.did
               AND author_handle IS NOT NULL AND author_handle <> '' AND author_handle NOT LIKE 'did:%'
             ORDER BY indexed_at DESC
             LIMIT 1
         ) p",
        &[&dids],
    ).await else {
        return out;
    };
    for row in rows {
        let did: String = row.get(0);
        let avatar: String = row.get(3);
        out.insert(did.clone(), BskyAuthorCard {
            handle: row.get(1),
            display: row.get(2),
            avatar: crate::actor_warm::bsky_avatar_url(Some(&json!(avatar)), &did).unwrap_or_default(),
            from_profile: false,
        });
    }
    out
}

fn bsky_profile_ts(raw: &str) -> i64 {
    if raw.trim().is_empty() {
        return 0;
    }
    chrono::DateTime::parse_from_rfc3339(&format_time(raw))
        .map(|d| d.timestamp())
        .unwrap_or(0)
}

/// The profile avatar wins when the post has none, or when the profile was
/// fetched after the post was indexed (the post's CID may be a retired avatar).
fn prefer_profile_avatar(post_avatar: &str, post_indexed_at: &str, profile_avatar: &str, profile_ts: i64) -> bool {
    if profile_avatar.is_empty() || post_avatar == profile_avatar {
        return false;
    }
    if post_avatar.trim().is_empty() || !post_avatar.starts_with("https://") {
        return true;
    }
    profile_ts > 0 && profile_ts >= bsky_profile_ts(post_indexed_at)
}

/// Indexed by `idx_bsky_posts_post_rkey`. The delimiter and argument order
/// must stay identical to that expression index or the planner will seq-scan.
const BSKY_POST_RKEY_SQL: &str = "split_part(bsky_uri, '/app.bsky.feed.post/', 2)";

fn bsky_posts_by_rkey_sql() -> String {
    format!(
        "SELECT bsky_uri, COALESCE(author_handle, '') \
         FROM bsky_posts \
         WHERE {BSKY_POST_RKEY_SQL} = ANY($1)"
    )
}

fn bsky_link_facet_sql() -> String {
    format!(
        "SELECT bsky_uri, COALESCE(text,''), COALESCE(raw_json,'') \
         FROM bsky_posts \
         WHERE bsky_uri = ANY($1) \
         UNION ALL \
         SELECT bsky_uri, COALESCE(text,''), COALESCE(raw_json,'') \
         FROM bsky_posts \
         WHERE {BSKY_POST_RKEY_SQL} = ANY($2)"
    )
}

fn bsky_post_rkey(url: &str) -> Option<String> {
    let url = url.trim().trim_end_matches('/');
    if url.is_empty() {
        return None;
    }
    let at_marker = "/app.bsky.feed.post/";
    if let Some(pos) = url.find(at_marker) {
        let rkey = url[pos + at_marker.len()..]
            .split(['?', '#', '/'])
            .next()
            .unwrap_or("");
        if !rkey.is_empty() {
            return Some(rkey.to_string());
        }
    }
    if url.contains("bsky.app/profile/") {
        if let Some(pos) = url.rfind("/post/") {
            let rkey = url[pos + "/post/".len()..]
                .split(['?', '#', '/'])
                .next()
                .unwrap_or("");
            if !rkey.is_empty() {
                return Some(rkey.to_string());
            }
        }
    }
    None
}

fn bsky_at_post_uri(st: &Value) -> Option<String> {
    for key in ["vaak_bsky_uri", "uri", "url"] {
        let raw = st.get(key).and_then(|v| v.as_str()).unwrap_or("").trim();
        if raw.starts_with("at://") && raw.contains("/app.bsky.feed.post/") {
            return Some(raw.trim_end_matches('/').to_string());
        }
    }
    None
}

fn collect_bsky_link_keys(st: &Value, at_uris: &mut Vec<String>, rkeys: &mut Vec<String>) {
    if !st.is_object() {
        return;
    }
    if let Some(at) = bsky_at_post_uri(st) {
        at_uris.push(at);
    }
    for key in ["vaak_bsky_uri", "uri", "url"] {
        if let Some(raw) = st.get(key).and_then(|v| v.as_str()) {
            if let Some(rkey) = bsky_post_rkey(raw) {
                rkeys.push(rkey);
            }
        }
    }
    if let Some(reblog) = st.get("reblog") {
        collect_bsky_link_keys(reblog, at_uris, rkeys);
    }
    if let Some(quoted) = st.get("quote").and_then(|q| q.get("quoted_status")) {
        collect_bsky_link_keys(quoted, at_uris, rkeys);
    }
    if let Some(preview) = st.get("vaak_quote_preview") {
        collect_bsky_link_keys(preview, at_uris, rkeys);
    }
}

fn stamp_bsky_link_facets(
    st: &mut Value,
    by_uri: &HashMap<String, (String, Value)>,
    by_rkey: &HashMap<String, (String, Value)>,
) {
    if !st.is_object() {
        return;
    }
    let found = bsky_at_post_uri(st).and_then(|at| by_uri.get(&at).cloned()).or_else(|| {
        for key in ["vaak_bsky_uri", "uri", "url"] {
            if let Some(raw) = st.get(key).and_then(|v| v.as_str()) {
                if let Some(rkey) = bsky_post_rkey(raw) {
                    if let Some(hit) = by_rkey.get(&rkey) {
                        return Some(hit.clone());
                    }
                }
            }
        }
        None
    });
    if let Some((text, facets)) = found {
        if let Some(obj) = st.as_object_mut() {
            obj.insert("vaak_bsky_text".into(), json!(text));
            obj.insert("vaak_bsky_facets".into(), facets);
        }
    }
    if let Some(reblog) = st.get_mut("reblog") {
        stamp_bsky_link_facets(reblog, by_uri, by_rkey);
    }
    if let Some(quoted) = st
        .get_mut("quote")
        .and_then(|q| q.get_mut("quoted_status"))
    {
        stamp_bsky_link_facets(quoted, by_uri, by_rkey);
    }
    if let Some(preview) = st.get_mut("vaak_quote_preview") {
        stamp_bsky_link_facets(preview, by_uri, by_rkey);
    }
}

/// Attach Bluesky link facets so shortened labels stay clickable at paint time.
///
/// Timeline, profile, and notification cards often only have the visible label
/// (`host/path...`, no `https://`). The full target lives on `bsky_posts.raw_json`.
pub async fn attach_bsky_link_facets(db: &Client, statuses: &mut [Value]) -> Result<()> {
    let mut at_uris = Vec::new();
    let mut rkeys = Vec::new();
    for st in statuses.iter() {
        collect_bsky_link_keys(st, &mut at_uris, &mut rkeys);
    }
    at_uris.sort();
    at_uris.dedup();
    rkeys.sort();
    rkeys.dedup();
    if at_uris.is_empty() && rkeys.is_empty() {
        return Ok(());
    }
    // Two indexable arms (primary key, then the rkey expression). An OR of
    // those predicates was a sequential scan of bsky_posts on Home.
    let rows = db
        .query(&bsky_link_facet_sql(), &[&at_uris, &rkeys])
        .await
        .context("select bsky link facets")?;
    let mut by_uri: HashMap<String, (String, Value)> = HashMap::new();
    let mut by_rkey: HashMap<String, (String, Value)> = HashMap::new();
    for row in rows {
        let uri: String = row.get(0);
        let col_text: String = row.get(1);
        let raw_s: String = row.get(2);
        let raw: Value = serde_json::from_str(&raw_s).unwrap_or(Value::Null);
        let record = raw.get("record");
        let facets = record.and_then(|r| r.get("facets")).cloned().unwrap_or(Value::Null);
        if !facets.as_array().is_some_and(|a| !a.is_empty()) {
            continue;
        }
        let record_text = record
            .and_then(|r| r.get("text"))
            .and_then(|v| v.as_str())
            .unwrap_or("");
        let text = if record_text.is_empty() {
            col_text
        } else {
            record_text.to_string()
        };
        if text.is_empty() {
            continue;
        }
        let packed = (text, facets);
        if let Some(rkey) = bsky_post_rkey(&uri) {
            by_rkey.insert(rkey, packed.clone());
        }
        by_uri.insert(uri, packed);
    }
    if by_uri.is_empty() && by_rkey.is_empty() {
        return Ok(());
    }
    for st in statuses.iter_mut() {
        stamp_bsky_link_facets(st, &by_uri, &by_rkey);
    }
    Ok(())
}

/// Resolve Bluesky DIDs to human handles from the durable actor-profile cache.
/// Jetstream may persist a reply before the parent post/profile is hydrated;
/// timeline chrome must never expose the DID in that window.
async fn fetch_bsky_profile_handles(db: &Client, dids: &[String]) -> Result<HashMap<String, String>> {
    let dids: Vec<String> = dids.iter()
        .map(|d| d.trim().to_string())
        .filter(|d| d.starts_with("did:"))
        .collect();
    if dids.is_empty() { return Ok(HashMap::new()); }
    let rows = db.query(
        "SELECT did, profile_json FROM bsky_actor_profiles WHERE did = ANY($1) OR actor_ref = ANY($1)",
        &[&dids],
    ).await?;
    let mut out = HashMap::new();
    for row in rows {
        let did: String = row.get(0);
        let raw: String = row.get(1);
        let Ok(profile) = serde_json::from_str::<Value>(&raw) else { continue; };
        let handle = profile.get("handle").and_then(|v| v.as_str()).unwrap_or("").trim();
        if !handle.is_empty() && !handle.starts_with("did:") {
            out.insert(did, handle.to_string());
        }
    }
    Ok(out)
}

pub(crate) async fn fetch_bsky_map_for_targets(
    db: &Client,
    targets: &[String],
) -> Result<HashMap<String, BskyRow>> {
    let direct: Vec<String> = targets
        .iter()
        .filter(|target| target.starts_with("at://"))
        .cloned()
        .collect();
    let canonical = fetch_bsky_map(db, &direct).await?;
    let mut out = HashMap::new();
    for target in &direct {
        if let Some(row) = canonical.get(target) {
            out.insert(target.clone(), row.clone());
        }
    }
    // One scan for the whole page. A leading-wildcard LIKE per boost was a
    // sequential read of bsky_posts (~100ms each). A 40-boost page then blew
    // the 2.5s profile fetch and the tab painted as "End of profile".
    let mut wanted: Vec<(String, String, String)> = Vec::new();
    for target in targets
        .iter()
        .filter(|target| target.starts_with("https://bsky.app/profile/"))
    {
        let Some(rest) = target.strip_prefix("https://bsky.app/profile/") else {
            continue;
        };
        let Some((actor, rkey)) = rest.split_once("/post/") else {
            continue;
        };
        let rkey = rkey.split(['?', '#']).next().unwrap_or("").trim();
        if actor.is_empty() || rkey.is_empty() {
            continue;
        }
        wanted.push((target.clone(), actor.to_string(), rkey.to_string()));
    }
    if wanted.is_empty() {
        return Ok(out);
    }
    let mut rkeys: Vec<String> = wanted.iter().map(|(_, _, rkey)| rkey.clone()).collect();
    rkeys.sort();
    rkeys.dedup();
    let rows = db
        .query(&bsky_posts_by_rkey_sql(), &[&rkeys])
        .await
        .context("select bsky posts by rkey")?;
    let mut by_rkey: HashMap<String, Vec<(String, String)>> = HashMap::new();
    for row in rows {
        let uri: String = row.get(0);
        let handle: String = row.get(1);
        let Some(rkey) = uri.rsplit('/').next() else {
            continue;
        };
        if rkey.is_empty() {
            continue;
        }
        by_rkey
            .entry(rkey.to_string())
            .or_default()
            .push((uri, handle));
    }
    let mut chosen: Vec<String> = Vec::new();
    let mut target_uri: Vec<(String, String)> = Vec::new();
    for (target, actor, rkey) in &wanted {
        let Some(cands) = by_rkey.get(rkey) else {
            continue;
        };
        let Some(uri) = cands
            .iter()
            .find(|(_, handle)| handle.eq_ignore_ascii_case(actor))
            .or_else(|| cands.first())
            .map(|(uri, _)| uri.clone())
        else {
            continue;
        };
        target_uri.push((target.clone(), uri.clone()));
        chosen.push(uri);
    }
    chosen.sort();
    chosen.dedup();
    let fetched = fetch_bsky_map(db, &chosen).await?;
    for (target, uri) in target_uri {
        if let Some(post) = fetched.get(&uri) {
            out.insert(target, post.clone());
        }
    }
    Ok(out)
}

async fn fetch_events_map(db: &Client, ids: &[i64]) -> Result<HashMap<i64, EventRow>> {
    let mut map = HashMap::new();
    if ids.is_empty() {
        return Ok(map);
    }
    let rows = db
        .query(
            "SELECT id, COALESCE(type,''), COALESCE(actor_id,''), COALESCE(object_id,''),
                    COALESCE(summary,''), COALESCE(media_urls,'[]'),
                    COALESCE(created_at::text,''), COALESCE(sensitive, 0),
                    COALESCE(spoiler_text,''), COALESCE(host,''), COALESCE(target_actor,''), COALESCE(in_reply_to,'')
             FROM events WHERE id = ANY($1)",
            &[&ids],
        )
        .await
        .context("select events for hydrate")?;
    for row in rows {
        let id: i64 = row.get(0);
        // events.sensitive is bigint (0/1) on prod.
        let sensitive = row.try_get::<_, i64>(7).unwrap_or(0) != 0;
        map.insert(
            id,
            EventRow {
                id,
                event_type: row.get(1),
                actor_id: row.get(2),
                object_id: row.get(3),
                summary: row.get(4),
                media_urls: row.get(5),
                created_at: row.get(6),
                sensitive,
                spoiler_text: row.get(8),
                host: row.get(9),
                target_actor: row.get(10),
                in_reply_to: row.get(11),
                ask_actor: String::new(),
                ask_question: String::new(),
                ask_answer: String::new(),
            },
        );
    }
    Ok(map)
}

/// Objects whose original Create row a boost card needs (event Announces and
/// local `masto_reblogs` rows). Shared by the first page and older pages.
fn announce_object_ids<'a>(
    events: impl Iterator<Item = &'a EventRow>,
    boosts: impl Iterator<Item = &'a BoostRow>,
) -> Vec<String> {
    let mut out = Vec::new();
    for ev in events {
        if ev.event_type.eq_ignore_ascii_case("announce") && !ev.object_id.is_empty() {
            out.push(ev.object_id.trim_end_matches('/').to_string());
        }
    }
    for rb in boosts {
        if !rb.object_id.is_empty() {
            out.push(rb.object_id.trim_end_matches('/').to_string());
        }
    }
    out.sort();
    out.dedup();
    out
}

/// Every actor a timeline card can name: event authors, the boosted author
/// (`target_actor`), local boosters, and the original Create's author.
fn timeline_actor_ids<'a>(
    events: impl Iterator<Item = &'a EventRow>,
    boosts: impl Iterator<Item = &'a BoostRow>,
    creates: impl Iterator<Item = &'a EventRow>,
) -> Vec<String> {
    let mut out = Vec::new();
    let mut push = |raw: &str| {
        let id = raw.trim().trim_end_matches('/');
        if !id.is_empty() {
            out.push(id.to_string());
        }
    };
    for ev in events {
        push(&ev.actor_id);
        push(&ev.target_actor);
    }
    for rb in boosts {
        push(&rb.owner_actor_id);
        push(&rb.target_actor);
    }
    for crow in creates {
        push(&crow.actor_id);
    }
    out.sort();
    out.dedup();
    out
}

async fn fetch_creates_by_object(
    db: &Client,
    object_ids: &[String],
) -> Result<HashMap<String, EventRow>> {
    let mut map = HashMap::new();
    if object_ids.is_empty() {
        return Ok(map);
    }
    // Compare normalized object IDs directly. Remote servers and our inbox
    // store disagree on trailing slashes, and profile quote envelopes must not
    // miss an otherwise exact cached Create because of that difference.
    let mut targets: Vec<String> = object_ids
        .iter()
        .map(|oid| oid.trim_end_matches('/').to_string())
        .filter(|oid| !oid.is_empty())
        .collect();
    targets.sort();
    targets.dedup();
    let rows = db
        .query(
            "SELECT DISTINCT ON (rtrim(object_id, '/'))
                    id::bigint, COALESCE(type,''), COALESCE(actor_id,''), COALESCE(object_id,''),
                    COALESCE(summary,''), COALESCE(media_urls,'[]'),
                    COALESCE(created_at::text,''), COALESCE(sensitive, 0)::bigint,
                    COALESCE(spoiler_text,''), COALESCE(host,''), COALESCE(target_actor,''), COALESCE(in_reply_to,'')
             FROM events
             WHERE type = 'Create' AND rtrim(object_id, '/') = ANY($1)
             ORDER BY rtrim(object_id, '/'), id DESC",
            &[&targets],
        )
        .await
        .context("select Create events for announce hydrate")?;
    for row in rows {
        let id: i64 = row.get(0);
        let sensitive = row.try_get::<_, i64>(7).unwrap_or(0) != 0;
        let object_id: String = row.get(3);
        let key = object_id.trim_end_matches('/').to_string();
        map.insert(
            key,
            EventRow {
                id,
                event_type: row.get(1),
                actor_id: row.get(2),
                object_id,
                summary: row.get(4),
                media_urls: row.get(5),
                created_at: row.get(6),
                sensitive,
                spoiler_text: row.get(8),
                host: row.get(9),
                target_actor: row.get(10),
                in_reply_to: row.get(11),
                ask_actor: String::new(),
                ask_question: String::new(),
                ask_answer: String::new(),
            },
        );
    }
    Ok(map)
}

pub(crate) fn quote_object_candidates(target: &str) -> Vec<String> {
    let target = target.trim().trim_end_matches('/');
    if target.is_empty() {
        return Vec::new();
    }
    // Same web/object aliases as PHP ap_object_url_lookup_candidates
    // (@user/id, /statuses/, /posts/, /notes/, and the reverse). Exact
    // equality only — no LIKE, so underscores stay literal.
    let mut candidates = crate::profile_quote_warm::lookup_candidates(target);
    if !candidates.iter().any(|cand| cand == target) {
        candidates.insert(0, target.to_owned());
    }
    candidates
}

/// A quote can reference a cached original represented only by an Announce.
/// Keep existing exact Creates first; recovery is cache-only and requires the
/// Announce's explicit original actor to match its actual canonical object.
async fn fetch_quote_events_by_object(db: &Client, targets: &[String]) -> Result<HashMap<String, EventRow>> {
    let mut found = fetch_creates_by_object(db, targets).await?;
    let missing: Vec<_> = targets.iter().filter(|target| !found.contains_key(target.as_str())).collect();
    let candidates: Vec<String> = missing.iter().flat_map(|target| quote_object_candidates(target)).collect();
    if candidates.is_empty() { return Ok(found); }
    let rows = db.query(
        "SELECT id::bigint, COALESCE(type,''), COALESCE(actor_id,''), COALESCE(object_id,''),
                COALESCE(summary,''), COALESCE(media_urls,'[]'), COALESCE(created_at::text,''),
                COALESCE(sensitive,0)::bigint, COALESCE(spoiler_text,''), COALESCE(host,''),
                COALESCE(target_actor,''), COALESCE(in_reply_to,'')
         FROM events e WHERE rtrim(object_id,'/') = ANY($1)
           AND COALESCE(action_taken,'') <> 'deleted'
           AND (type = 'Create' OR (type = 'Announce' AND visibility = 'public'
             AND target_actor LIKE 'https://%' AND left(rtrim(object_id,'/'), length(rtrim(target_actor,'/') || '/statuses/')) = rtrim(target_actor,'/') || '/statuses/'))
           AND NOT EXISTS (SELECT 1 FROM events d WHERE rtrim(d.object_id,'/') = rtrim(e.object_id,'/')
             AND (d.type IN ('Delete','Tombstone') OR (d.type IN ('Create','Update') AND d.action_taken = 'deleted')))
         ORDER BY CASE type WHEN 'Create' THEN 0 ELSE 1 END, id DESC", &[&candidates]
    ).await.context("select cached quote originals and explicit Announce originals")?;
    let events: Vec<EventRow> = rows.iter().map(|row| EventRow {
        id:row.get(0), event_type:row.get(1), actor_id:row.get(2), object_id:row.get(3), summary:row.get(4),
        media_urls:row.get(5), created_at:row.get(6), sensitive:row.get::<_,i64>(7)!=0,
        spoiler_text:row.get(8), host:row.get(9), target_actor:row.get(10), in_reply_to:row.get(11),
        ask_actor:String::new(), ask_question:String::new(), ask_answer:String::new(),
    }).collect();
    let invalid_aliases = db.query(
        "SELECT DISTINCT rtrim(object_id,'/') FROM events WHERE rtrim(object_id,'/') = ANY($1)
         AND (type IN ('Delete','Tombstone') OR (type IN ('Create','Update') AND action_taken = 'deleted'))", &[&candidates]
    ).await.context("check requested and canonical quote deletion aliases")?;
    let invalid_aliases: std::collections::HashSet<String> = invalid_aliases.iter().map(|row| row.get(0)).collect();
    for target in missing {
        let aliases = quote_object_candidates(target);
        if aliases.iter().any(|alias| invalid_aliases.contains(alias)) { continue; }
        if let Some(event) = events.iter().find(|event| aliases.iter().any(|alias| alias == event.object_id.trim_end_matches('/'))) {
            found.insert(target.clone(), event.clone());
        }
    }
    Ok(found)
}

async fn fetch_actors_map(db: &Client, actor_ids: &[String]) -> Result<HashMap<String, ActorRow>> {
    let mut map = HashMap::new();
    if actor_ids.is_empty() {
        return Ok(map);
    }
    let mut variants = Vec::new();
    for a in actor_ids {
        let base = a.trim_end_matches('/').to_string();
        if base.is_empty() {
            continue;
        }
        variants.push(base.clone());
        variants.push(format!("{base}/"));
    }
    variants.sort();
    variants.dedup();
    let rows = db
        .query(
            "SELECT COALESCE(actor_id,''), COALESCE(username,''), COALESCE(display_name,''),
                    COALESCE(host,''), COALESCE(icon_source_url,''), COALESCE(profile_json,'')
             FROM remote_actors WHERE actor_id = ANY($1)",
            &[&variants],
        )
        .await
        .context("select remote_actors for hydrate")?;
    for row in rows {
        let actor_id: String = row.get(0);
        let key = actor_id.trim_end_matches('/').to_string();
        let mut username: String = row.get(1);
        let mut display_name: String = row.get(2);
        let mut icon: String = row.get(4);
        // Older remote_actors rows may retain a complete profile_json even
        // when the denormalized label/avatar columns are blank or still the
        // numeric /ap/users/{id} segment.
        let mut emojis = Value::Array(Vec::new());
        let mut bot = false;
        if let Ok(profile) = serde_json::from_str::<Value>(&row.get::<_, String>(5)) {
            bot = actor_doc_is_bot(&profile);
            if username_is_placeholder(&username) {
                if let Some(pref) = profile
                    .get("preferredUsername")
                    .or_else(|| profile.get("username"))
                    .and_then(|v| v.as_str())
                {
                    let pref = pref.trim().trim_start_matches('@');
                    if !username_is_placeholder(pref) {
                        username = pref.to_string();
                    }
                }
            }
            if display_name.trim().is_empty() || username_is_placeholder(&display_name) {
                if let Some(name) = profile
                    .get("name")
                    .or_else(|| profile.get("displayName"))
                    .and_then(|v| v.as_str())
                {
                    let name = name.trim();
                    if !name.is_empty() && !username_is_placeholder(name) {
                        display_name = name.to_string();
                    }
                }
            }
            if let Some(found) = crate::actor_warm::account_media_url(&icon, &key) {
                icon = found;
            } else if let Some(found) = crate::actor_warm::activitypub_image_url_for(profile.get("icon"), &key) {
                icon = found;
            } else {
                icon.clear();
            }
            emojis = actor_emojis(&profile);
        }
        if crate::actor_warm::account_media_url(&icon, &key).is_none() {
            icon.clear();
        }
        map.insert(
            key,
            ActorRow {
                actor_id,
                username,
                display_name,
                host: row.get(3),
                icon,
                emojis,
                bot,
            },
        );
    }
    let missing: Vec<String> = map
        .iter()
        .filter(|(_, row)| crate::actor_warm::account_media_url(&row.icon, "").is_none())
        .map(|(id, _)| id.clone())
        .collect();
    if !missing.is_empty() {
        if let Ok(cached) = fetch_remote_avatar_cache(db, &missing).await {
            for (id, url) in cached {
                if let Some(row) = map.get_mut(&id) {
                    if crate::actor_warm::account_media_url(&row.icon, &id).is_none() {
                        if let Some(fixed) = crate::actor_warm::account_media_url(&url, &id) {
                            row.icon = fixed;
                        }
                    }
                }
            }
        }
    }
    Ok(map)
}

async fn fetch_local_profiles_map(
    db: &Client,
    keys: &[String],
) -> Result<HashMap<String, LocalProfile>> {
    let mut map = HashMap::new();
    if keys.is_empty() {
        return Ok(map);
    }
    let mut keys: Vec<String> = keys
        .iter()
        .map(|k| k.trim().to_ascii_lowercase())
        .filter(|k| !k.is_empty())
        .collect();
    keys.sort();
    keys.dedup();
    let rows = db
        .query(
            "SELECT lower(actor_key), COALESCE(name, ''), COALESCE(icon_url, ''), COALESCE(automated,0)::integer, COALESCE(discoverable,1)::integer, COALESCE(indexable,1)::integer, COALESCE(vanity_verified,0)::integer
             FROM actor_profile
             WHERE lower(actor_key) = ANY($1)",
            &[&keys],
        )
        .await
        .context("select actor_profile for local hydrate avatars")?;
    for row in rows {
        let key: String = row.get(0);
        map.insert(
            key,
            LocalProfile {
                display_name: row.get(1),
                icon_url: row.get(2),
                vanity_verified: row.get::<_, i32>(6) != 0,
                automated: row.get::<_, i32>(3) != 0,
                discoverable: row.get::<_, i32>(4) != 0,
                indexable: row.get::<_, i32>(5) != 0,
            },
        );
    }
    Ok(map)
}

fn asker_remote_handle(username: &str, host: &str) -> String {
    let username = username.trim().trim_start_matches('@');
    let host = host.trim().trim_start_matches('@');
    if username.is_empty() {
        return if host.is_empty() {
            String::new()
        } else {
            format!("@{host}")
        };
    }
    if host.is_empty() {
        return format!("@{username}");
    }
    if (host.ends_with("brid.gy") || host == "brid.gy")
        && username.contains('.')
        && !username.to_ascii_lowercase().starts_with("did:")
    {
        return format!("@{username}");
    }
    format!("@{username}@{host}")
}

fn collect_ask_actors(st: &Value, out: &mut Vec<String>) {
    if let Some(actor) = st
        .get("vaak_ask")
        .and_then(|ask| ask.get("ask_actor"))
        .and_then(|v| v.as_str())
    {
        let actor = actor.trim().trim_end_matches('/');
        if actor.starts_with("https://") {
            out.push(actor.to_string());
        }
    }
    if let Some(reblog) = st.get("reblog").filter(|v| v.is_object()) {
        collect_ask_actors(reblog, out);
    }
    if let Some(quoted) = st
        .get("quote")
        .and_then(|q| q.get("quoted_status"))
        .filter(|v| v.is_object())
    {
        collect_ask_actors(quoted, out);
    }
    if let Some(preview) = st.get("vaak_quote_preview").filter(|v| v.is_object()) {
        collect_ask_actors(preview, out);
    }
}

fn stamp_ask_identity(
    st: &mut Value,
    profiles: &HashMap<String, LocalProfile>,
    actors: &HashMap<String, ActorRow>,
    media: &HashMap<String, String>,
) {
    let actor = st
        .get("vaak_ask")
        .and_then(|ask| ask.get("ask_actor"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .trim_end_matches('/')
        .to_string();
    if actor.starts_with("https://") {
        let (display, handle, avatar) = asker_identity(&actor, profiles, actors, media);
        if let Some(ask) = st.get_mut("vaak_ask").and_then(|v| v.as_object_mut()) {
            ask.insert("asker_display".into(), json!(display));
            ask.insert("asker_handle".into(), json!(handle));
            ask.insert("asker_avatar".into(), json!(avatar));
        }
    }
    if st.get("reblog").map(|v| v.is_object()).unwrap_or(false) {
        if let Some(reblog) = st.get_mut("reblog") {
            stamp_ask_identity(reblog, profiles, actors, media);
        }
    }
    if st
        .get("quote")
        .and_then(|q| q.get("quoted_status"))
        .map(|v| v.is_object())
        .unwrap_or(false)
    {
        if let Some(quoted) = st
            .get_mut("quote")
            .and_then(|q| q.get_mut("quoted_status"))
        {
            stamp_ask_identity(quoted, profiles, actors, media);
        }
    }
    if st
        .get("vaak_quote_preview")
        .map(|v| v.is_object())
        .unwrap_or(false)
    {
        if let Some(preview) = st.get_mut("vaak_quote_preview") {
            stamp_ask_identity(preview, profiles, actors, media);
        }
    }
}

fn asker_identity(
    actor: &str,
    profiles: &HashMap<String, LocalProfile>,
    actors: &HashMap<String, ActorRow>,
    media: &HashMap<String, String>,
) -> (String, String, String) {
    let actor = actor.trim().trim_end_matches('/');
    if let Some(username) = local_username_from_url(actor) {
        let profile = profiles.get(&username);
        let display = profile
            .map(|p| p.display_name.trim())
            .filter(|name| !name.is_empty())
            .unwrap_or(username.as_str())
            .to_string();
        let avatar = if let Some(icon) = profile.map(|p| p.icon_url.as_str()).filter(|u| u.starts_with("https://"))
        {
            icon.to_string()
        } else {
            LOCAL_DEFAULT_AVATAR.to_string()
        };
        return (display, format!("@{username}@mkultra.monster"), avatar);
    }
    let row = actors.get(actor);
    let host = row
        .map(|r| r.host.trim())
        .filter(|host| !host.is_empty())
        .map(|host| host.to_string())
        .unwrap_or_else(|| host_from_url(actor));
    let username = row
        .map(|r| r.username.trim().trim_start_matches('@').to_string())
        .filter(|name| !name.is_empty())
        .unwrap_or_else(|| actor.rsplit('/').next().unwrap_or("user").to_string());
    let display = row
        .map(|r| r.display_name.trim().to_string())
        .filter(|name| !name.is_empty())
        .unwrap_or_else(|| username.clone());
    let avatar = if let Some(icon) = row.map(|r| r.icon.as_str()).and_then(|u| crate::actor_warm::account_media_url(u, actor)) {
        icon
    } else {
        media
            .get(actor)
            .and_then(|url| crate::actor_warm::account_media_url(url, actor))
            .unwrap_or_else(|| DEFAULT_AVATAR.to_string())
    };
    (display, asker_remote_handle(&username, &host), avatar)
}

async fn fetch_remote_avatar_cache(
    db: &Client,
    actor_ids: &[String],
) -> Result<HashMap<String, String>> {
    let mut map = HashMap::new();
    if actor_ids.is_empty() {
        return Ok(map);
    }
    let mut variants = Vec::new();
    for actor in actor_ids {
        let base = actor.trim().trim_end_matches('/').to_string();
        if base.is_empty() {
            continue;
        }
        variants.push(base.clone());
        variants.push(format!("{base}/"));
    }
    variants.sort();
    variants.dedup();
    let rows = db
        .query(
            "SELECT actor_id, COALESCE(public_url,'')
             FROM remote_media_cache
             WHERE kind = 'avatar' AND actor_id = ANY($1)",
            &[&variants],
        )
        .await
        .context("select remote avatar cache for ask cards")?;
    for row in rows {
        let id: String = row.get(0);
        let url: String = row.get(1);
        if url.starts_with("https://") {
            map.insert(id.trim_end_matches('/').to_string(), url);
        }
    }
    Ok(map)
}

/// Fill Ask cards with the same name, `@user@host`, and avatar the profile
/// Asks tab resolves at render time. Paint reads these fields; a miss keeps
/// the URL-derived fallback in the painter.
pub async fn attach_ask_identities(db: &Client, statuses: &mut [Value]) -> Result<()> {
    let mut actors = Vec::new();
    for st in statuses.iter() {
        collect_ask_actors(st, &mut actors);
    }
    actors.sort();
    actors.dedup();
    if actors.is_empty() {
        return Ok(());
    }
    let mut local_keys = Vec::new();
    let mut remote = Vec::new();
    for actor in &actors {
        if let Some(username) = local_username_from_url(actor) {
            local_keys.push(username);
        } else {
            remote.push(actor.clone());
        }
    }
    let profiles = fetch_local_profiles_map(db, &local_keys).await?;
    let actor_rows = fetch_actors_map(db, &remote).await?;
    let missing_icons: Vec<String> = remote
        .iter()
        .filter(|actor| {
            actor_rows
                .get(actor.as_str())
                .map(|row| !row.icon.starts_with("https://"))
                .unwrap_or(true)
        })
        .cloned()
        .collect();
    let media = fetch_remote_avatar_cache(db, &missing_icons)
        .await
        .unwrap_or_default();
    for st in statuses.iter_mut() {
        stamp_ask_identity(st, &profiles, &actor_rows, &media);
    }
    Ok(())
}

async fn fetch_outbox_map(db: &Client, ids: &[String]) -> Result<HashMap<String, OutboxRow>> {
    let mut map = HashMap::new();
    if ids.is_empty() {
        return Ok(map);
    }
    let mut variants = Vec::new();
    for id in ids {
        let base = id.trim_end_matches('/').to_string();
        if base.is_empty() {
            continue;
        }
        variants.push(base.clone());
        variants.push(format!("{base}/"));
    }
    variants.sort();
    variants.dedup();
    let rows = db
        .query(
            "SELECT o.id,
                    COALESCE(o.published::text,''),
                    COALESCE(o.content,''),
                    COALESCE(o.in_reply_to,''),
                    COALESCE(o.raw_create_json,''),
                    COALESCE(s.sensitive, 0),
                    COALESCE(s.spoiler_text, '')
             FROM outbox_notes o
             LEFT JOIN masto_statuses s
               ON s.note_id = o.id OR s.note_id = rtrim(o.id, '/') OR s.note_id = o.id || '/'
             WHERE o.id = ANY($1)",
            &[&variants],
        )
        .await
        .context("select outbox_notes for hydrate")?;

    // Batch media URLs by note id (masto_media via status_local_id).
    let mut media_by_note: HashMap<String, Vec<String>> = HashMap::new();
    if let Ok(media_rows) = db
        .query(
            "SELECT s.note_id, COALESCE(m.public_url, '')
             FROM masto_statuses s
             JOIN masto_media m ON m.status_local_id = s.local_id
             WHERE s.note_id = ANY($1)
             ORDER BY m.local_id ASC",
            &[&variants],
        )
        .await
    {
        for mrow in media_rows {
            let note: String = mrow.get(0);
            let url: String = mrow.get(1);
            let url = url.trim().to_string();
            if !url.to_ascii_lowercase().starts_with("https://") {
                continue;
            }
            let key = note.trim_end_matches('/').to_string();
            let slot = media_by_note.entry(key).or_default();
            if slot.len() < 4 && !slot.iter().any(|u| u == &url) {
                slot.push(url);
            }
        }
    }

    for row in rows {
        let id: String = row.get(0);
        let key = id.trim_end_matches('/').to_string();
        let raw_create: String = row.try_get(4).unwrap_or_default();
        let sensitive_i: i64 = row.try_get(5).unwrap_or_else(|_| {
            i64::from(row.try_get::<_, i32>(5).unwrap_or(0))
        });
        let spoiler: String = row.try_get(6).unwrap_or_default();
        let mut urls = media_by_note.remove(&key).unwrap_or_default();
        if urls.is_empty() {
            urls = attachment_urls_from_create_json(&raw_create);
        }
        let media_urls = serde_json::to_string(&urls).unwrap_or_else(|_| "[]".into());
        map.insert(
            key,
            OutboxRow {
                id,
                published: row.get(1),
                content: row.get(2),
                in_reply_to: row.get(3),
                media_urls,
                sensitive: sensitive_i != 0,
                spoiler_text: spoiler,
                ask_actor: String::new(),
                ask_question: String::new(),
                ask_answer: String::new(),
                quote_object: quote_target_from_raw_create(&raw_create),
            },
        );
    }
    Ok(map)
}

async fn fetch_ask_context_map(db: &Client, object_ids: &[String]) -> Result<HashMap<String, AskContext>> {
    let mut keys: Vec<String> = object_ids
        .iter()
        .map(|id| id.trim_end_matches('/').to_string())
        .filter(|id| !id.is_empty())
        .collect();
    keys.sort();
    keys.dedup();
    if keys.is_empty() {
        return Ok(HashMap::new());
    }
    let mut variants = keys.clone();
    variants.extend(keys.iter().map(|id| format!("{id}/")));
    variants.sort();
    variants.dedup();
    let mut out = HashMap::new();
    if let Ok(rows) = db.query(
        "SELECT object_id, COALESCE(ask_actor,''), COALESCE(ask_question,''), COALESCE(ask_answer,'')
         FROM mentions WHERE object_id = ANY($1) AND deleted_at IS NULL AND ask_question <> ''
         ORDER BY id DESC",
        &[&variants],
    ).await {
        for row in rows {
            let key: String = row.get::<_, String>(0).trim_end_matches('/').to_string();
            out.entry(key).or_insert(AskContext {
                actor: row.get(1), question: row.get(2), answer: row.get(3),
            });
        }
    }
    if let Ok(rows) = db.query(
        "SELECT answer_note_id, COALESCE(asker_actor,''), COALESCE(question,'')
         FROM ap_asks WHERE answer_note_id = ANY($1) ORDER BY id DESC",
        &[&variants],
    ).await {
        for row in rows {
            let key: String = row.get::<_, String>(0).trim_end_matches('/').to_string();
            out.entry(key).or_insert(AskContext {
                actor: row.get(1), question: row.get(2), answer: String::new(),
            });
        }
    }
    Ok(out)
}

async fn load_owner_username(db: &Client, owner: i64) -> Result<String> {
    let row = db
        .query_opt(
            "SELECT COALESCE(username,'cmdr_nova') FROM ap_users WHERE id = $1::bigint",
            &[&owner],
        )
        .await?;
    Ok(row
        .map(|r| r.get::<_, String>(0))
        .unwrap_or_else(|| "cmdr_nova".into()))
}

/// Local ranked boost ids are `masto_reblogs.status_id` (sometimes boost_status_id).
/// Prefer rows for `owner_user_id` when duplicates exist (PHP parity).
async fn fetch_boosts_map(
    db: &Client,
    ids: &[String],
    owner_user_id: i64,
) -> Result<HashMap<String, BoostRow>> {
    let mut map = HashMap::new();
    if ids.is_empty() {
        return Ok(map);
    }
    let rows = db
        .query(
            "SELECT id, owner_user_id, COALESCE(owner_actor_id,''), COALESCE(status_id,''),
                    COALESCE(boost_status_id,''), COALESCE(object_id,''),
                    COALESCE(target_actor,''), COALESCE(announce_activity_id,''),
                    COALESCE(created_at::text,'')
             FROM masto_reblogs
             WHERE status_id = ANY($1) OR boost_status_id = ANY($1)
             ORDER BY CASE WHEN owner_user_id = $2 THEN 0 ELSE 1 END, id DESC",
            &[&ids, &owner_user_id],
        )
        .await
        .context("select masto_reblogs for local hydrate")?;
    for row in rows {
        let owner_uid = row.try_get::<_, i64>(1).unwrap_or_else(|_| {
            i64::from(row.try_get::<_, i32>(1).unwrap_or(0))
        });
        let rb_id = row.try_get::<_, i64>(0).unwrap_or_else(|_| {
            i64::from(row.try_get::<_, i32>(0).unwrap_or(0))
        });
        let rb = BoostRow {
            id: rb_id,
            owner_user_id: owner_uid,
            owner_actor_id: row.get(2),
            status_id: row.get(3),
            boost_status_id: row.get(4),
            object_id: row.get(5),
            target_actor: row.get(6),
            announce_activity_id: row.get(7),
            created_at: row.get(8),
        };
        // Index under both keys so ranked status_id or boost_status_id resolve.
        if !rb.status_id.is_empty() {
            map.entry(rb.status_id.clone()).or_insert_with(|| rb.clone());
        }
        if !rb.boost_status_id.is_empty() {
            map.entry(rb.boost_status_id.clone())
                .or_insert_with(|| rb.clone());
        }
    }
    Ok(map)
}

fn materialize_announce(
    announce: &EventRow,
    booster: Option<&ActorRow>,
    create: Option<&EventRow>,
    actors: &HashMap<String, ActorRow>,
) -> Value {
    let created = format_time(&announce.created_at);
    let outer_id = snowflake_id(&created, announce.id, 1);
    let booster_acct = if let Some(a) = booster {
        actor_to_account(a)
    } else {
        let username = announce
            .actor_id
            .rsplit('/')
            .next()
            .unwrap_or("unknown")
            .to_string();
        empty_account(
            &announce.actor_id,
            &username,
            &username,
            &username,
            &announce.actor_id,
            DEFAULT_AVATAR,
        )
    };

    let mut inner = if let Some(crow) = create {
        let cactor = actors.get(crow.actor_id.trim_end_matches('/'));
        materialize_event_create(crow, cactor)
    } else {
        // Thin announce: use announce summary/media + target_actor when present.
        let mut thin = announce.clone();
        let orig = if !announce.target_actor.trim().is_empty() {
            announce.target_actor.trim_end_matches('/').to_string()
        } else {
            announce.actor_id.trim_end_matches('/').to_string()
        };
        thin.actor_id = orig.clone();
        let orig_host = host_from_url(&orig);
        if !orig_host.is_empty() {
            // The cloned Announce row still carries the booster's host.
            // The inner post belongs to target_actor.
            thin.host = orig_host;
        }
        let cactor = actors.get(orig.as_str());
        let mut st = materialize_event_create(&thin, cactor);
        // Use synth inner id so it never collides with outer announce id.
        let synth = announce_inner_synth_id(&created, &announce.object_id);
        st["id"] = json!(synth);
        if !announce.object_id.is_empty() {
            st["uri"] = json!(announce.object_id);
            st["url"] = json!(announce.object_id);
        }
        let plain = strip_tags_simple(st.get("content").and_then(|v| v.as_str()).unwrap_or(""))
            .trim()
            .to_string();
        let media_empty = st
            .get("media_attachments")
            .and_then(|v| v.as_array())
            .map(|a| a.is_empty())
            .unwrap_or(true);
        if plain.is_empty() || plain.eq_ignore_ascii_case("(boost)") {
            if media_empty {
                st["vaak_degraded"] = json!(true);
                st["vaak_degraded_reason"] = json!("announce_only");
                st["content"] = json!("");
            }
        }
        st
    };

    // Ensure inner id ≠ outer id.
    let inner_id = inner
        .get("id")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    if inner_id.is_empty() || inner_id == outer_id {
        let synth = announce_inner_synth_id(&created, &announce.object_id);
        inner["id"] = json!(synth);
    }
    if !announce.object_id.is_empty() {
        inner["uri"] = json!(announce.object_id.clone());
        inner["url"] = json!(announce.object_id.clone());
    }
    inner["reblog"] = Value::Null;

    let uri = if announce.object_id.is_empty() {
        format!("{}#announce-{}", announce.actor_id, announce.id)
    } else {
        format!("{}#announce-{}", announce.object_id, announce.id)
    };
    let url = if announce.object_id.is_empty() {
        announce.actor_id.clone()
    } else {
        announce.object_id.clone()
    };

    json!({
        "id": outer_id,
        "created_at": created,
        "in_reply_to_id": Value::Null,
        "in_reply_to_account_id": Value::Null,
        "sensitive": false,
        "spoiler_text": "",
        "visibility": "public",
        "language": Value::Null,
        "uri": uri,
        "url": url,
        "replies_count": 0,
        "reblogs_count": 0,
        "favourites_count": 0,
        "edited_at": Value::Null,
        "favourited": false,
        "reblogged": false,
        "muted": false,
        "bookmarked": false,
        "pinned": false,
        "content": "",
        "reblog": inner,
        "application": Value::Null,
        "account": booster_acct,
        "media_attachments": [],
        "mentions": [],
        "tags": [],
        "emojis": [],
        "card": Value::Null,
        "poll": Value::Null,
        "vaak_announce_event_id": announce.id,
    })
}

/// Boost of a local note: the newest Create event for it may be the bare
/// compose row (no media / CW / quote), so paint the inner post from
/// `outbox_notes` exactly like Local does.
fn swap_local_boost_inner(
    st: &mut Value,
    announce: &EventRow,
    outbox: &HashMap<String, OutboxRow>,
    owner_username: &str,
    profiles: &HashMap<String, LocalProfile>,
) {
    let Some(row) = local_note_object(&announce.object_id).and_then(|oid| outbox.get(&oid)) else {
        return;
    };
    let mut inner = materialize_outbox(row, owner_username, profiles);
    inner["reblog"] = Value::Null;
    st["reblog"] = inner;
}

fn finish_boost_wrapper(
    rb: &BoostRow,
    mut inner: Value,
    local_profiles: &HashMap<String, LocalProfile>,
    viewer_boosted: bool,
) -> Option<Value> {
    let created = format_time(&rb.created_at);
    let outer_id = if !rb.boost_status_id.trim().is_empty() {
        rb.boost_status_id.clone()
    } else if rb.id > 0 {
        snowflake_id(&created, rb.id, 4)
    } else {
        return None;
    };
    let owner_actor = rb.owner_actor_id.trim_end_matches('/').to_string();
    let username = owner_actor
        .rsplit('/')
        .next()
        .filter(|s| !s.is_empty())
        .unwrap_or("unknown")
        .to_string();
    let booster_acct = if local_username_from_url(&owner_actor).is_some() {
        local_account_from_profile(&owner_actor, &username, local_profiles)
    } else {
        empty_account(
            &owner_actor,
            &username,
            &username,
            &username,
            &owner_actor,
            DEFAULT_AVATAR,
        )
    };
    // Unwrap nested boosts — wrapper always points at the original Note.
    if let Some(nested) = inner.get("reblog").filter(|v| v.is_object()).cloned() {
        inner = nested;
    }
    inner["reblogged"] = json!(viewer_boosted);
    inner["reblog"] = Value::Null;

    let announce_uri = rb.announce_activity_id.trim();
    let uri = if !announce_uri.is_empty() {
        announce_uri.to_string()
    } else {
        format!("{owner_actor}/announces/{outer_id}")
    };
    let url = inner
        .get("url")
        .and_then(|v| v.as_str())
        .or_else(|| inner.get("uri").and_then(|v| v.as_str()))
        .unwrap_or("")
        .to_string();

    Some(json!({
        "id": outer_id,
        "created_at": created,
        "in_reply_to_id": Value::Null,
        "in_reply_to_account_id": Value::Null,
        "sensitive": false,
        "spoiler_text": "",
        "visibility": "public",
        "language": Value::Null,
        "uri": uri,
        "url": url,
        "replies_count": 0,
        "reblogs_count": 1,
        "favourites_count": 0,
        "edited_at": Value::Null,
        "favourited": false,
        "reblogged": viewer_boosted,
        "muted": false,
        "bookmarked": false,
        "pinned": false,
        "content": "",
        "reblog": inner,
        "application": {"name": "mkultra.monster", "website": "https://mkultra.monster"},
        "account": booster_acct,
        "media_attachments": [],
        "mentions": [],
        "tags": [],
        "emojis": [],
        "card": Value::Null,
        "poll": Value::Null,
        "vaak_boost_row_id": rb.id,
    }))
}

/// PHP `ap_masto_status_from_reblog` + thin Create fallback (Local boosts).
fn materialize_boost(
    rb: &BoostRow,
    create: Option<&EventRow>,
    rss: Option<&RssRow>,
    actors: &HashMap<String, ActorRow>,
    local_profiles: &HashMap<String, LocalProfile>,
    viewer_owner_id: i64,
) -> Option<Value> {
    if reblog_is_bsky_native(&rb.status_id, &rb.object_id) {
        return None;
    }
    let created = format_time(&rb.created_at);
    let object_id = rb.object_id.trim_end_matches('/').to_string();
    if create.is_none() && rss.is_none() {
        // Keep unresolved local boosts out of visible timelines. The ranked
        // worker will include them after the original object is cached.
        return None;
    }
    // Another account's boost row can still render the card. reblogged means
    // the viewer boosted it, which the read-time masto_* overlay also enforces.
    let viewer_boosted = viewer_owner_id > 0 && rb.owner_user_id == viewer_owner_id;
    let inner = if let Some(rss_row) = rss {
        materialize_rss(rss_row)
    } else if let Some(crow) = create {
        let cactor = actors.get(crow.actor_id.trim_end_matches('/'));
        materialize_event_create(crow, cactor)
    } else {
        // Thin degraded original (PHP stub when Create missing).
        let target = if !rb.target_actor.trim().is_empty() {
            rb.target_actor.trim_end_matches('/').to_string()
        } else {
            String::new()
        };
        let account = if !target.is_empty() {
            if let Some(a) = actors.get(target.as_str()) {
                actor_to_account(a)
            } else {
                let (uname, display, acct) = label_account_fields(&target, "", "", "");
                empty_account(&target, &uname, &acct, &display, &target, DEFAULT_AVATAR)
            }
        } else {
            empty_account("unknown", "unknown", "unknown", "unknown", "", DEFAULT_AVATAR)
        };
        let uri = if object_id.is_empty() {
            rb.status_id.as_str()
        } else {
            object_id.as_str()
        };
        let inner_id = if !rb.status_id.is_empty() {
            rb.status_id.clone()
        } else {
            announce_inner_synth_id(&created, uri)
        };
        let mut st = base_status(
            &inner_id,
            &created,
            "<p></p>",
            uri,
            uri,
            account,
            Vec::new(),
            None,
        );
        st["reblogged"] = json!(viewer_boosted);
        st["vaak_degraded"] = json!(true);
        st["vaak_degraded_reason"] = json!("boost_original_missing");
        st
    };

    finish_boost_wrapper(rb, inner, local_profiles, viewer_boosted)
}

fn looks_like_object_url(url: &str) -> bool {
    let u = url.trim().trim_end_matches('/').to_ascii_lowercase();
    const MARKERS: &[&str] = &[
        "/statuses/",
        "/status/",
        "/notes/",
        "/objects/",
        "/object/",
        "/videos/",
        "/video/",
        "/comments/",
        "/comment/",
        "/posts/",
        "/post/",
        "/p/",
    ];
    MARKERS.iter().any(|marker| u.contains(marker))
}

/// Prefer the boosted person's actor IRI. A status, note, or PeerTube video
/// URL cannot drive a hovercard.
fn preferred_actor_iri(target_actor: &str, create_actor: &str) -> Option<String> {
    for raw in [target_actor, create_actor] {
        let actor = canonical_local_actor(raw.trim().trim_end_matches('/'));
        if actor.starts_with("https://") && !looks_like_object_url(&actor) {
            return Some(actor);
        }
    }
    None
}

/// Local boosts used to store the human profile URL
/// (`https://vaak.monster/users/{key}`) as `target_actor`. vaak.monster is the
/// UI mask for the same account, so map every local host alias back to the
/// ActivityPub actor IRI; otherwise the card paints as an unknown remote
/// `@key@vaak.monster` with no local profile.
fn canonical_local_actor(actor: &str) -> String {
    for host in ["mkultra.monster", "www.mkultra.monster", "vaak.monster", "www.vaak.monster"] {
        if let Some(rest) = actor.strip_prefix(&format!("https://{host}/users/")) {
            if !rest.is_empty() && rest.chars().all(|c| c.is_ascii_alphanumeric() || c == '_') {
                return format!("{LOCAL_ACTOR_PREFIX}{}", rest.to_ascii_lowercase());
            }
        }
    }
    actor.to_string()
}

fn boost_card_is_paintable(st: &Value) -> bool {
    let inner = st.get("reblog").filter(|v| v.is_object()).unwrap_or(st);
    if inner
        .get("vaak_degraded")
        .and_then(|v| v.as_bool())
        .unwrap_or(false)
    {
        return false;
    }
    let plain = strip_tags_simple(inner.get("content").and_then(|v| v.as_str()).unwrap_or(""))
        .trim()
        .to_string();
    if !plain.is_empty()
        && !matches!(
            plain.as_str(),
            "(boost)" | "(attachment)" | "(media)" | "(quote)"
        )
    {
        return true;
    }
    if inner
        .get("media_attachments")
        .and_then(|v| v.as_array())
        .map(|items| !items.is_empty())
        .unwrap_or(false)
    {
        return true;
    }
    if inner.get("card").is_some_and(|v| v.is_object()) {
        return true;
    }
    if inner.get("poll").is_some_and(|v| v.is_object()) {
        return true;
    }
    if inner.get("quote").is_some() || inner.get("vaak_quote_preview").is_some() {
        return true;
    }
    plain.eq_ignore_ascii_case("(poll)")
}

fn boost_actor_is_profile(st: &Value) -> bool {
    let inner = st.get("reblog").filter(|v| v.is_object()).unwrap_or(st);
    let account = inner.get("account").unwrap_or(&Value::Null);
    let id = account.get("id").and_then(|v| v.as_str()).unwrap_or("");
    if id.starts_with("rss-feed:") || id.starts_with("nostr:") {
        return true;
    }
    let uri = account
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| account.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    if uri.starts_with("https://bsky.app/profile/") && !uri.contains("/post/") {
        return true;
    }
    uri.starts_with("https://") && !looks_like_object_url(uri)
}

fn stamp_local_boost_author(st: &mut Value, profiles: &HashMap<String, LocalProfile>) {
    let Some(inner) = st.get_mut("reblog").filter(|v| v.is_object()) else {
        return;
    };
    let uri = inner
        .get("account")
        .and_then(|account| account.get("uri").or_else(|| account.get("url")))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_string();
    let Some(username) = local_username_from_url(&uri) else {
        return;
    };
    let actor = format!("{LOCAL_ACTOR_PREFIX}{username}");
    if let Some(obj) = inner.as_object_mut() {
        obj.insert(
            "account".into(),
            local_account_from_profile(&actor, &username, profiles),
        );
    }
}

pub(crate) struct ProfileBoostPage {
    pub statuses: Vec<Value>,
    pub next_offset: i64,
    pub has_more: bool,
}

async fn profile_owner_user_id(db: &Client, actor_url: &str) -> Result<i64> {
    let Some(username) = local_username_from_url(actor_url) else {
        return Ok(0);
    };
    let row = db
        .query_opt(
            "SELECT id FROM ap_users WHERE lower(username) = $1 LIMIT 1",
            &[&username],
        )
        .await
        .context("select profile owner id")?;
    let Some(row) = row else {
        return Ok(0);
    };
    Ok(row
        .try_get::<_, i64>(0)
        .unwrap_or_else(|_| i64::from(row.try_get::<_, i32>(0).unwrap_or(0))))
}

async fn fetch_profile_reblog_rows(
    db: &Client,
    actor_url: &str,
    limit: i64,
    offset: i64,
) -> Result<Vec<BoostRow>> {
    let actor_slash = format!("{}/", actor_url.trim_end_matches('/'));
    let actor = actor_url.trim_end_matches('/').to_string();
    let rows = db
        .query(
            "SELECT id, owner_user_id, owner_actor_id, status_id, boost_status_id,
                    object_id, target_actor, announce_activity_id, created_at
             FROM (
               SELECT DISTINCT ON (
                 CASE WHEN btrim(COALESCE(object_id, '')) = '' THEN COALESCE(status_id, '')
                      ELSE rtrim(object_id, '/') END
               )
                 id,
                 owner_user_id,
                 COALESCE(owner_actor_id, '') AS owner_actor_id,
                 COALESCE(status_id, '') AS status_id,
                 COALESCE(boost_status_id, '') AS boost_status_id,
                 COALESCE(object_id, '') AS object_id,
                 COALESCE(target_actor, '') AS target_actor,
                 COALESCE(announce_activity_id, '') AS announce_activity_id,
                 COALESCE(created_at, '') AS created_at
               FROM masto_reblogs
               WHERE owner_actor_id = $1 OR owner_actor_id = $2
               ORDER BY
                 CASE WHEN btrim(COALESCE(object_id, '')) = '' THEN COALESCE(status_id, '')
                      ELSE rtrim(object_id, '/') END,
                 created_at DESC, id DESC
             ) AS profile_boosts
             ORDER BY created_at DESC, id DESC
             LIMIT $3 OFFSET $4",
            &[&actor, &actor_slash, &limit, &offset],
        )
        .await
        .context("select profile masto_reblogs")?;
    let mut out = Vec::with_capacity(rows.len());
    for row in rows {
        let id = row
            .try_get::<_, i64>(0)
            .unwrap_or_else(|_| i64::from(row.try_get::<_, i32>(0).unwrap_or(0)));
        let owner_user_id = row
            .try_get::<_, i64>(1)
            .unwrap_or_else(|_| i64::from(row.try_get::<_, i32>(1).unwrap_or(0)));
        out.push(BoostRow {
            id,
            owner_user_id,
            owner_actor_id: row.get(2),
            status_id: row.get(3),
            boost_status_id: row.get(4),
            object_id: row.get(5),
            target_actor: row.get(6),
            announce_activity_id: row.get(7),
            created_at: row.get(8),
        });
    }
    Ok(out)
}

async fn fetch_best_boost_objects(
    db: &Client,
    object_ids: &[String],
) -> Result<HashMap<String, EventRow>> {
    let mut map = HashMap::new();
    if object_ids.is_empty() {
        return Ok(map);
    }
    let mut targets: Vec<String> = object_ids
        .iter()
        .map(|oid| oid.trim().trim_end_matches('/').to_string())
        .filter(|oid| !oid.is_empty())
        .collect();
    targets.sort();
    targets.dedup();
    let rows = db
        .query(
            "SELECT DISTINCT ON (rtrim(object_id, '/'))
                    id, COALESCE(type,''), COALESCE(actor_id,''), COALESCE(object_id,''),
                    COALESCE(summary,''), COALESCE(media_urls,'[]'),
                    COALESCE(created_at::text,''), COALESCE(sensitive, 0),
                    COALESCE(spoiler_text,''), COALESCE(host,''), COALESCE(target_actor,''),
                    COALESCE(in_reply_to,'')
             FROM events
             WHERE type IN ('Create', 'Update', 'Note')
               AND rtrim(object_id, '/') = ANY($1)
             ORDER BY rtrim(object_id, '/'),
               CASE
                 WHEN length(btrim(COALESCE(summary, ''))) > 0
                   OR COALESCE(media_urls, '[]') NOT IN ('', '[]') THEN 0
                 ELSE 1
               END,
               CASE type WHEN 'Create' THEN 0 WHEN 'Update' THEN 1 ELSE 2 END,
               id DESC",
            &[&targets],
        )
        .await
        .context("select boost original events")?;
    for row in rows {
        let id: i64 = row.get(0);
        let sensitive = row.try_get::<_, i64>(7).unwrap_or(0) != 0;
        let object_id: String = row.get(3);
        let key = object_id.trim_end_matches('/').to_string();
        map.insert(
            key,
            EventRow {
                id,
                event_type: row.get(1),
                actor_id: row.get(2),
                object_id,
                summary: row.get(4),
                media_urls: row.get(5),
                created_at: row.get(6),
                sensitive,
                spoiler_text: row.get(8),
                host: row.get(9),
                target_actor: row.get(10),
                in_reply_to: row.get(11),
                ask_actor: String::new(),
                ask_question: String::new(),
                ask_answer: String::new(),
            },
        );
    }
    Ok(map)
}

/// The Nostr note a VAAK boost row shows (`nostr:{id}` keys, see nostr::share).
fn reblog_nostr_id(rb: &BoostRow) -> Option<String> {
    crate::nostr::share::key_note_id(&rb.status_id).or_else(|| crate::nostr::share::key_note_id(&rb.boost_status_id))
}

/// Nostr cards for the boost rows among `rows`, by note id.
async fn nostr_boost_cards<'a>(db: &Client, rows: impl Iterator<Item = &'a BoostRow>) -> HashMap<String, Value> {
    let mut ids: Vec<String> = rows.filter_map(reblog_nostr_id).collect();
    ids.sort();
    ids.dedup();
    crate::nostr::share::cards(db, &ids).await
}

/// A VAAK boost of a Nostr note, or None while the note is not stored.
fn materialize_nostr_boost(
    rb: &BoostRow,
    cards: &HashMap<String, Value>,
    local_profiles: &HashMap<String, LocalProfile>,
    viewer_owner_id: i64,
) -> Option<Value> {
    let inner = cards.get(&reblog_nostr_id(rb)?)?.clone();
    finish_boost_wrapper(rb, inner, local_profiles, viewer_owner_id > 0 && rb.owner_user_id == viewer_owner_id)
}

fn reblog_rss_id(rb: &BoostRow) -> Option<i64> {
    rss_item_id_from_key(&rb.status_id)
        .or_else(|| rss_item_id_from_key(&rb.object_id))
        .or_else(|| rss_item_id_from_key(&rb.boost_status_id))
}

fn reblog_bsky_target(rb: &BoostRow) -> Option<String> {
    if !reblog_is_bsky_native(&rb.status_id, &rb.object_id) {
        return None;
    }
    for key in [&rb.object_id, &rb.status_id, &rb.boost_status_id] {
        let key = key.trim();
        if key.starts_with("https://bsky.app/profile/") || key.starts_with("at://") {
            return Some(key.to_string());
        }
    }
    None
}

async fn materialize_profile_reblog_window(
    db: &Client,
    rows: &[BoostRow],
    viewer_owner_id: i64,
    profile_owner_id: i64,
) -> Result<Vec<Option<Value>>> {
    // RSS items belong to the profile owner. Guests and other local accounts
    // do not see them; the row is still consumed so the cursor keeps moving.
    let show_rss = viewer_owner_id > 0 && viewer_owner_id == profile_owner_id;
    let mut rss_ids = Vec::new();
    let mut bsky_targets = Vec::new();
    let mut object_ids = Vec::new();
    for rb in rows {
        if let Some(id) = reblog_rss_id(rb) {
            if show_rss {
                rss_ids.push(id);
            }
            continue;
        }
        if let Some(target) = reblog_bsky_target(rb) {
            bsky_targets.push(target);
            continue;
        }
        if reblog_nostr_id(rb).is_some() {
            continue;
        }
        let oid = rb.object_id.trim().trim_end_matches('/').to_string();
        if !oid.is_empty() {
            object_ids.push(oid);
        }
    }
    rss_ids.sort_unstable();
    rss_ids.dedup();
    bsky_targets.sort();
    bsky_targets.dedup();
    object_ids.sort();
    object_ids.dedup();

    let rss_map = if show_rss {
        fetch_rss_map(db, &rss_ids, profile_owner_id).await?
    } else {
        HashMap::new()
    };
    let bsky_map = fetch_bsky_map_for_targets(db, &bsky_targets).await?;
    let events = fetch_best_boost_objects(db, &object_ids).await?;
    let mut actor_ids = Vec::new();
    let mut local_keys = Vec::new();
    for rb in rows {
        if let Some(actor) = preferred_actor_iri(&rb.target_actor, "") {
            actor_ids.push(actor);
        }
        if let Some(username) = local_username_from_url(&rb.owner_actor_id) {
            local_keys.push(username);
        }
    }
    for event in events.values() {
        if let Some(actor) = preferred_actor_iri(&event.target_actor, &event.actor_id) {
            actor_ids.push(actor.clone());
        }
        actor_ids.push(event.actor_id.trim_end_matches('/').to_string());
        if let Some(username) = local_username_from_url(&event.actor_id) {
            local_keys.push(username);
        }
    }
    for oid in &object_ids {
        if let Some(username) = oid
            .rsplit_once("/notes/")
            .and_then(|(prefix, _)| local_username_from_url(prefix))
        {
            local_keys.push(username);
        }
    }
    actor_ids.sort();
    actor_ids.dedup();
    let actors = fetch_actors_map(db, &actor_ids).await?;
    let local_profiles = fetch_local_profiles_map(db, &local_keys).await?;
    let outbox = fetch_outbox_map(db, &object_ids).await?;
    // Nostr notes are public, so every viewer sees these boosts and quotes.
    let nostr_boosts = nostr_boost_cards(db, rows.iter()).await;

    let mut painted = Vec::with_capacity(rows.len());
    for rb in rows {
        if reblog_nostr_id(rb).is_some() {
            let card = materialize_nostr_boost(rb, &nostr_boosts, &local_profiles, viewer_owner_id);
            painted.push(card.filter(|st| boost_card_is_paintable(st) && boost_actor_is_profile(st)));
            continue;
        }
        if let Some(rss_id) = reblog_rss_id(rb) {
            if !show_rss {
                painted.push(None);
                continue;
            }
            let Some(rss) = rss_map.get(&rss_id) else {
                painted.push(None);
                continue;
            };
            let card = materialize_boost(
                rb,
                None,
                Some(rss),
                &actors,
                &local_profiles,
                viewer_owner_id,
            );
            painted.push(card.filter(|st| boost_card_is_paintable(st) && boost_actor_is_profile(st)));
            continue;
        }
        if let Some(target) = reblog_bsky_target(rb) {
            let Some(post) = bsky_map.get(&target) else {
                painted.push(None);
                continue;
            };
            let inner = materialize_bsky(post);
            let card = finish_boost_wrapper(
                rb,
                inner,
                &local_profiles,
                viewer_owner_id > 0 && rb.owner_user_id == viewer_owner_id,
            );
            painted.push(card.filter(|st| boost_card_is_paintable(st) && boost_actor_is_profile(st)));
            continue;
        }
        let oid = rb.object_id.trim().trim_end_matches('/');
        let mut card = None;
        if let Some(event) = events.get(oid) {
            let mut event = event.clone();
            if let Some(actor) = preferred_actor_iri(&rb.target_actor, &event.actor_id) {
                event.actor_id = actor;
            }
            card = materialize_boost(
                rb,
                Some(&event),
                None,
                &actors,
                &local_profiles,
                viewer_owner_id,
            );
        }
        if card.as_ref().map(|st| !boost_card_is_paintable(st)).unwrap_or(true) {
            if let Some(note) = outbox.get(oid) {
                let owner_name = local_username_from_url(&rb.owner_actor_id).unwrap_or_default();
                let inner = materialize_outbox(note, &owner_name, &local_profiles);
                card = finish_boost_wrapper(
                    rb,
                    inner,
                    &local_profiles,
                    viewer_owner_id > 0 && rb.owner_user_id == viewer_owner_id,
                );
            }
        }
        if let Some(st) = card.as_mut() {
            stamp_local_boost_author(st, &local_profiles);
        }
        painted.push(card.filter(|st| boost_card_is_paintable(st) && boost_actor_is_profile(st)));
    }
    Ok(painted)
}

/// Profile Boosts tab. Pages `masto_reblogs` for this local actor and hydrates
/// each row with the same RSS / Bluesky / Fediverse materializers as the timelines.
pub(crate) async fn load_profile_boost_page(
    db: &Client,
    actor_url: &str,
    viewer_owner_id: i64,
    limit: i64,
    offset: i64,
) -> Result<ProfileBoostPage> {
    let limit = limit.clamp(1, 50);
    let mut cursor = offset.max(0);
    let profile_owner_id = profile_owner_user_id(db, actor_url).await?;
    let mut statuses = Vec::new();
    let mut scanned = 0i64;
    let scan_cap = 160i64;
    let mut exhausted = false;
    while (statuses.len() as i64) < limit && scanned < scan_cap && !exhausted {
        let batch = 40i64.min(scan_cap - scanned).max(1);
        let rows = fetch_profile_reblog_rows(db, actor_url, batch, cursor).await?;
        if rows.is_empty() {
            exhausted = true;
            break;
        }
        let full = rows.len() as i64 == batch;
        let hydrated =
            materialize_profile_reblog_window(db, &rows, viewer_owner_id, profile_owner_id).await?;
        let mut took = 0i64;
        for item in hydrated {
            took += 1;
            scanned += 1;
            if let Some(st) = item {
                statuses.push(st);
                if statuses.len() as i64 >= limit || scanned >= scan_cap {
                    break;
                }
            } else if scanned >= scan_cap {
                break;
            }
        }
        cursor += took;
        if took < rows.len() as i64 {
            exhausted = false;
            break;
        }
        if !full {
            exhausted = true;
        }
    }
    Ok(ProfileBoostPage {
        statuses,
        next_offset: cursor,
        has_more: !exhausted,
    })
}

/// One source slot per `masto_reblogs` row for the complete profile bridge,
/// which needs `next_offset == offset + rows consumed`. A `None` slot is a
/// boost whose original is not cached (or an RSS row a non-owner cannot see):
/// it consumes the cursor but paints nothing.
pub(crate) async fn load_profile_boost_slots(
    db: &Client,
    actor_url: &str,
    viewer_owner_id: i64,
    limit: i64,
    offset: i64,
) -> Result<(Vec<Option<Value>>, bool)> {
    let limit = limit.clamp(1, 50);
    let profile_owner_id = profile_owner_user_id(db, actor_url).await?;
    let mut rows = fetch_profile_reblog_rows(db, actor_url, limit + 1, offset.max(0)).await?;
    let has_more = rows.len() as i64 > limit;
    rows.truncate(limit as usize);
    let slots =
        materialize_profile_reblog_window(db, &rows, viewer_owner_id, profile_owner_id).await?;
    Ok((slots, has_more))
}

/// True when the card cannot show a human handle without a fetch.
/// A missing row whose URL already ends in `/users/alice` is fine.
/// `/ap/users/{snowflake}` is not.
fn actor_needs_label_fetch(actor_id: &str, username: Option<&str>) -> bool {
    let actor_id = actor_id.trim().trim_end_matches('/');
    if !actor_id.starts_with("https://") || local_username_from_url(actor_id).is_some() {
        return false;
    }
    match username.map(str::trim).filter(|name| !name.is_empty()) {
        Some(name) => username_is_placeholder(name),
        None => username_is_placeholder(actor_id.rsplit('/').next().unwrap_or("")),
    }
}

/// Signed-fetch a few actors whose cached username is still a snowflake or
/// missing, then re-read `remote_actors`. Timeline paint must not invent
/// `@1168…@booster.host`. This runs on the background hydrate, not on an
/// Ice Cubes request. Extra ids are left for the next pass once these land.
async fn resolve_missing_actor_labels(
    db: &Client,
    actor_ids: &[String],
    mut actors: HashMap<String, ActorRow>,
) -> HashMap<String, ActorRow> {
    let mut need = Vec::new();
    for raw in actor_ids {
        let id = raw.trim().trim_end_matches('/').to_string();
        let stored = actors.get(&id).map(|row| row.username.as_str());
        if actor_needs_label_fetch(&id, stored) {
            need.push(id);
        }
    }
    need.sort();
    need.dedup();
    if need.is_empty() {
        return actors;
    }
    // One timeline head can mention many unknown servers. Keep the warm loop
    // inside its interval; the actor-warm worker continues anything past this.
    const MAX_INLINE: usize = 4;
    let inline: Vec<String> = need.into_iter().take(MAX_INLINE).collect();
    let jobs: Vec<crate::ap_actor_warm::WarmJob> = inline
        .iter()
        .map(|actor_id| crate::ap_actor_warm::WarmJob {
            actor_id: actor_id.clone(),
            actor: String::new(),
            ts: chrono::Utc::now().timestamp(),
            source: "hydrate-label".into(),
            force: false,
        })
        .collect();
    match crate::ap_actor_warm::process_batch(&jobs).await {
        Ok((warmed, failed)) if failed > 0 => {
            tracing::warn!(warmed, failed, "hydrate actor label resolve");
        }
        Err(e) => tracing::warn!(error = %e, "hydrate actor label resolve failed"),
        _ => {}
    }
    if let Ok(refreshed) = fetch_actors_map(db, &inline).await {
        for (k, row) in refreshed {
            actors.insert(k, row);
        }
    }
    actors
}

/// Materialize Mastodon statuses from a view's ranked head and write
/// `vaak:timeline:v1:*` envelopes for each limit.
pub async fn warm_view(
    cfg: &Config,
    owner_user_id: i64,
    view: &str,
    limits: &[i64],
) -> Result<WarmReport> {
    let view = normalize_view(view);
    let started = Instant::now();
    let mut limits: Vec<i64> = limits
        .iter()
        .copied()
        .filter(|n| (1..=MAX_HYDRATE_LIMIT).contains(n))
        .collect();
    if limits.is_empty() {
        limits = DEFAULT_LIMITS.to_vec();
    }
    limits.sort_unstable();
    limits.dedup();
    let want = *limits.iter().max().unwrap_or(&MAX_HYDRATE_LIMIT) as usize;

    let db = crate::db::timeline_reused(&cfg.database_url).await?;
    let algorithm_on = crate::recommendations::algorithm_enabled(&db, owner_user_id).await?;
    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    let (head, _logical) =
        load_ranked_head_for_view(&mut redis, owner_user_id, want.max(80), view, algorithm_on).await?;
    let ranked_n = head.len();

    let mut rss_ids = Vec::new();
    let mut bsky_uris = Vec::new();
    let mut nostr_ids = Vec::new();
    let mut event_ids = Vec::new();
    let mut outbox_ids = Vec::new();
    let mut boost_ids = Vec::new();
    for e in &head {
        match (view, e.kind.as_str()) {
            ("home", "rss") => {
                if let Ok(id) = e.id.parse::<i64>() {
                    if id > 0 {
                        rss_ids.push(id);
                    }
                }
            }
            ("home", "bsky") => bsky_uris.push(e.id.clone()),
            ("home", "nostr") => nostr_ids.push(e.id.clone()),
            ("home" | "local" | "feed", "event") => {
                if let Ok(id) = e.id.parse::<i64>() {
                    if id > 0 {
                        event_ids.push(id);
                    }
                }
            }
            ("home" | "local", "outbox") => outbox_ids.push(e.id.clone()),
            ("local" | "home", "boost") => boost_ids.push(e.id.clone()),
            _ => {}
        }
    }
    rss_ids.sort_unstable();
    rss_ids.dedup();
    bsky_uris.sort();
    bsky_uris.dedup();
    nostr_ids.sort();
    nostr_ids.dedup();
    event_ids.sort_unstable();
    event_ids.dedup();
    outbox_ids.sort();
    outbox_ids.dedup();
    boost_ids.sort();
    boost_ids.dedup();

    let mut hidden = crate::hidden::load_timeline_hidden_sets(&db, owner_user_id).await?;
    crate::hidden::load_ordinary_owned_notes(&db, owner_user_id, &outbox_ids, &mut hidden).await?;
    let owner_username = load_owner_username(&db, owner_user_id).await?;
    let mut rss_map = fetch_rss_map(&db, &rss_ids, owner_user_id).await?;
    let bsky_map = fetch_bsky_map(&db, &bsky_uris).await?;
    let nostr_map = crate::nostr::home::fetch_rows(&db, &nostr_ids).await.unwrap_or_else(|e| {
        tracing::warn!(error = %format!("{e:#}"), "nostr hydrate skipped");
        HashMap::new()
    });
    // Reply cards need the parent's author label even when the parent itself
    // is not on this timeline page. Hydrate the already-cached parent records
    // in one bounded query (never a network fetch).
    let mut bsky_parent_uris = Vec::new();
    for row in bsky_map.values() {
        let parent = bsky_reply_parent_uri(&row.raw_json);
        if !parent.is_empty() {
            bsky_parent_uris.push(parent);
        }
    }
    bsky_parent_uris.sort();
    bsky_parent_uris.dedup();
    let bsky_parent_map = fetch_bsky_map(&db, &bsky_parent_uris).await?;
    let unresolved_parent_dids: Vec<String> = bsky_parent_uris.iter()
        .filter_map(|uri| {
            let did = uri.strip_prefix("at://")?.split('/').next()?.trim();
            if did.starts_with("did:") {
                let row_handle = bsky_parent_map.get(uri)
                    .map(|row| row.author_handle.trim())
                    .unwrap_or("");
                if row_handle.is_empty() || row_handle.starts_with("did:") {
                    return Some(did.to_string());
                }
            }
            None
        })
        .collect();
    let bsky_parent_profile_handles = fetch_bsky_profile_handles(&db, &unresolved_parent_dids)
        .await
        .unwrap_or_default();
    let mut events_map = fetch_events_map(&db, &event_ids).await?;
    let boosts_map = fetch_boosts_map(&db, &boost_ids, owner_user_id).await?;
    let mut rss_boost_ids = Vec::new();
    for rb in boosts_map.values() {
        for key in [&rb.status_id, &rb.object_id, &rb.boost_status_id] {
            if let Some(id) = rss_item_id_from_key(key) {
                rss_boost_ids.push(id);
                break;
            }
        }
    }
    rss_boost_ids.sort_unstable();
    rss_boost_ids.dedup();
    if !rss_boost_ids.is_empty() {
        rss_map.extend(fetch_rss_map(&db, &rss_boost_ids, owner_user_id).await?);
    }

    // Announce / boost → look up Create for object_id; collect all actor ids.
    let announce_oids = announce_object_ids(events_map.values(), boosts_map.values());
    let creates_map = fetch_creates_by_object(&db, &announce_oids).await?;
    let actor_ids = timeline_actor_ids(events_map.values(), boosts_map.values(), creates_map.values());
    let actors_map = fetch_actors_map(&db, &actor_ids).await?;
    let actors_map = resolve_missing_actor_labels(&db, &actor_ids, actors_map).await;
    let mut outbox_fetch = outbox_ids.clone();
    outbox_fetch.extend(events_map.values().filter_map(local_note_for_event));
    outbox_fetch.sort();
    outbox_fetch.dedup();
    let mut outbox_map = fetch_outbox_map(&db, &outbox_fetch).await?;
    let mut ask_ids: Vec<String> = events_map.values().map(|e| e.object_id.clone()).collect();
    ask_ids.extend(outbox_map.keys().cloned());
    let ask_map = fetch_ask_context_map(&db, &ask_ids).await?;
    for event in events_map.values_mut() {
        if let Some(ask) = ask_map.get(event.object_id.trim_end_matches('/')) {
            event.ask_actor = ask.actor.clone();
            event.ask_question = ask.question.clone();
            event.ask_answer = ask.answer.clone();
        }
    }
    for (id, note) in outbox_map.iter_mut() {
        if let Some(ask) = ask_map.get(id.trim_end_matches('/')) {
            note.ask_actor = ask.actor.clone();
            note.ask_question = ask.question.clone();
            note.ask_answer = ask.answer.clone();
        }
    }

    // Local outbox / boost authors → actor_profile icons (0.7.24).
    let mut local_keys: Vec<String> = Vec::new();
    for row in outbox_map.values() {
        if let Some((prefix, _)) = row.id.rsplit_once("/notes/") {
            if let Some(u) = local_username_from_url(prefix) {
                local_keys.push(u);
            }
        }
    }
    for rb in boosts_map.values() {
        if let Some(u) = local_username_from_url(&rb.owner_actor_id) {
            local_keys.push(u);
        }
    }
    if !owner_username.is_empty() {
        local_keys.push(owner_username.to_ascii_lowercase());
    }
    let local_profiles = fetch_local_profiles_map(&db, &local_keys).await?;
    let nostr_boosts = nostr_boost_cards(&db, boosts_map.values()).await;

    let mut statuses = Vec::new();
    let mut kinds: HashMap<String, usize> = HashMap::new();
    let mut seen_external: HashSet<String> = HashSet::new();
    let mut seen_local_notes: HashSet<String> = HashSet::new();
    for e in &head {
        let st = match (view, e.kind.as_str()) {
            ("home", "rss") => {
                let id = e.id.parse::<i64>().unwrap_or(0);
                rss_map.get(&id).map(materialize_rss)
            }
            ("home", "nostr") => nostr_map.get(&e.id).map(crate::nostr::render::materialize),
            ("home", "bsky") => bsky_map.get(&e.id).map(|row| {
                let mut st = materialize_bsky(row);
                if let Some(parent_uri) = st.get("vaak_in_reply_to_url").and_then(|v| v.as_str()).map(str::to_owned) {
                    if let Some(parent) = bsky_parent_map.get(&parent_uri) {
                        if !parent.author_handle.trim().is_empty()
                            && !parent.author_handle.trim().starts_with("did:") {
                            st["vaak_reply_parent_handle"] = json!(parent.author_handle.trim());
                        }
                        if !parent.author_display.trim().is_empty() {
                            st["vaak_reply_parent_display"] = json!(parent.author_display.trim());
                        }
                    }
                    if st.get("vaak_reply_parent_handle")
                        .and_then(|v| v.as_str())
                        .map(|h| h.is_empty() || h.starts_with("did:"))
                        .unwrap_or(true)
                    {
                        if let Some(did) = parent_uri.strip_prefix("at://")
                            .and_then(|rest| rest.split('/').next())
                        {
                            if let Some(handle) = bsky_parent_profile_handles.get(did) {
                                st["vaak_reply_parent_handle"] = json!(handle);
                            }
                        }
                    }
                }
                st
            }),
            ("home" | "feed", "event") => {
                let id = e.id.parse::<i64>().unwrap_or(0);
                events_map.get(&id).and_then(|ev| {
                    let actor = actors_map.get(ev.actor_id.trim_end_matches('/'));
                    if ev.event_type.eq_ignore_ascii_case("announce") {
                        let create = creates_map.get(ev.object_id.trim_end_matches('/'));
                        let summary_empty = strip_tags_simple(&ev.summary).trim().is_empty();
                        let media_empty = ev.media_urls.is_empty() || ev.media_urls == "[]";
                        let local_inner = local_note_for_event(ev).is_some_and(|oid| outbox_map.contains_key(&oid));
                        if create.is_none() && summary_empty && media_empty && !local_inner {
                            // Do not expose a hollow boost while its original
                            // Create is still waiting on ingestion/hydration.
                            return None;
                        }
                        let mut st = materialize_announce(ev, actor, create, &actors_map);
                        swap_local_boost_inner(&mut st, ev, &outbox_map, &owner_username, &local_profiles);
                        Some(st)
                    } else {
                        // Before the stub check: a media-only compose event
                        // has an empty summary and no media of its own.
                        if let Some(row) = local_note_for_event(ev).and_then(|oid| outbox_map.get(&oid)) {
                            return Some(materialize_outbox(row, &owner_username, &local_profiles));
                        }
                        // Skip empty private-ish stubs with no body/media/CW.
                        let plain = strip_tags_simple(&ev.summary);
                        let media_empty = ev.media_urls.is_empty() || ev.media_urls == "[]";
                        let has_cw = ev.sensitive || !ev.spoiler_text.trim().is_empty();
                        if plain.trim().is_empty() && media_empty && !has_cw {
                            return None;
                        }
                        Some(materialize_event_create(ev, actor))
                    }
                })
            }
            ("home" | "local", "outbox") => outbox_map
                .get(e.id.trim_end_matches('/'))
                .map(|row| materialize_outbox(row, &owner_username, &local_profiles)),
            ("local" | "home", "boost") => boosts_map.get(&e.id).and_then(|rb| {
                if reblog_nostr_id(rb).is_some() {
                    return materialize_nostr_boost(rb, &nostr_boosts, &local_profiles, owner_user_id);
                }
                if view == "home" {
                    // Home boost keys are only VAAK boosts of Nostr notes.
                    return None;
                }
                let create = creates_map.get(rb.object_id.trim_end_matches('/'));
                let rss = rss_item_id_from_key(&rb.status_id)
                    .or_else(|| rss_item_id_from_key(&rb.object_id))
                    .or_else(|| rss_item_id_from_key(&rb.boost_status_id))
                    .and_then(|id| rss_map.get(&id));
                materialize_boost(rb, create, rss, &actors_map, &local_profiles, owner_user_id)
            }),
            _ => None,
        };
        if let Some(mut st) = st {
            // A local note can reach the head as its own outbox row and as a
            // follower's compose event. Both now paint the outbox card.
            if st.get("uri").and_then(Value::as_str).is_some_and(|uri| {
                uri.starts_with(LOCAL_ACTOR_PREFIX) && !seen_local_notes.insert(uri.trim_end_matches('/').to_string())
            }) {
                continue;
            }
            if e.source == "recommendation" { st["vaak_home_source"] = json!("recommendation"); }
            // Ranked caches can briefly contain an item from before a mute or
            // instance block changed. Filter again at hydration so stale
            // envelopes cannot leak blocked actors into the Rust timeline.
            if crate::hidden::ordinary_status_hidden(&st, &hidden)
                || (view == "home" && crate::hidden::reply_target_hidden(&st, &hidden))
            {
                continue;
            }
            if view == "home" && e.kind == "bsky" {
                if let Some(row) = bsky_map.get(&e.id) {
                    if let Some(token) =
                        bsky_external_repeat_token(&row.author_did, &row.embed_json)
                    {
                        if !seen_external.insert(token) {
                            continue;
                        }
                    }
                }
            }
            *kinds.entry(e.kind.clone()).or_insert(0) += 1;
            statuses.push(st);
        }
        if statuses.len() >= want {
            break;
        }
    }
    let _ = hydrate_quote_targets_resolving(&db, &mut statuses).await;
    crate::nostr::share::attach_quotes(&db, &mut statuses).await;
    crate::nostr::moderation::filter_statuses(&db, owner_user_id, &mut statuses).await;
    crate::recommendations::filter_statuses(&db, owner_user_id, &mut statuses).await?;
    link_outbox_reply_ids(&mut statuses);

    // Hydrated timelines are consumed directly by Mastodon-compatible clients
    // as well as the lean HTML painter. Resolve already-cached OG/YouTube cards
    // here so Local and Federated JSON have the same preview metadata as Home;
    // the HTML path still repeats this cheaply at paint time for cache misses.
    let _ = crate::link_preview::attach_cached_cards(&db, &mut statuses).await;

    // Never cache restricted or muted nested context after quote hydration.
    crate::audience::filter_statuses(&db, owner_user_id, crate::audience::Surface::timeline(view), &mut statuses).await?;
    let selected:Vec<String> = statuses.iter().filter_map(|status|status.get("uri").and_then(Value::as_str).map(str::to_owned)).collect();
    crate::hidden::load_ordinary_owned_notes(&db, owner_user_id, &selected, &mut hidden).await?;
    statuses.retain(|st| !crate::hidden::ordinary_status_hidden(st, &hidden)
        && !(view == "home" && crate::hidden::reply_target_hidden(st, &hidden)));
    if view == "home" {
        crate::home_bsky_mirrors::filter_statuses(&db, owner_user_id, &mut statuses).await?;
    }
    let mut stored = Vec::new();
    let now = chrono::Utc::now().timestamp();
    for &limit in &limits {
        let slice: Vec<Value> = statuses.iter().take(limit as usize).cloned().collect();
        let body = serde_json::to_string(&slice).unwrap_or_else(|_| "[]".into());
        let link = link_header(&slice, limit, view);
        let key = timeline::timeline_hydrate_redis_key(view, owner_user_id, limit, None);
        let envelope = json!({
            "created_at": now,
            "algorithm_enabled": algorithm_on,
            "body": body,
            "link": link,
        });
        redis_util::json_set(&mut redis, &key, &envelope, HOME_HYDRATE_TTL_SECS).await?;
        stored.push((limit, slice.len()));
    }

    let ms = started.elapsed().as_millis();
    let kinds_note = kinds
        .iter()
        .map(|(k, n)| format!("{k}:{n}"))
        .collect::<Vec<_>>()
        .join(",");
    let source = match view {
        "local" => "vaak-worker-local-hydrate-ranked",
        "feed" => "vaak-worker-feed-hydrate-ranked",
        _ => "vaak-worker-home-hydrate-ranked",
    };
    Ok(WarmReport {
        owner_user_id,
        ranked_n,
        materialised_n: statuses.len(),
        stored,
        kinds,
        ms,
        source,
        note: format!(
            "view={view} ranked={ranked_n} materialised={} kinds={kinds_note}",
            statuses.len()
        ),
    })
}

/// Home-only wrapper (account-switch / existing callers).
pub async fn warm_owner(cfg: &Config, owner_user_id: i64, limits: &[i64]) -> Result<WarmReport> {
    warm_view(cfg, owner_user_id, "home", limits).await
}

/// Fire-and-forget ranked→hydrate for a view (cooldown via Redis).
/// Returns a short status token for ranked-warm log lines.
pub async fn maybe_warm_after_ranked_view(
    redis: &mut redis::aio::MultiplexedConnection,
    cfg: &Config,
    owner_user_id: i64,
    view: &str,
) -> String {
    let view = normalize_view(view);
    let flag = match view {
        "local" | "feed" => "VAAK_PUBLIC_HYDRATE_WARM",
        _ => "VAAK_HOME_HYDRATE_WARM",
    };
    if !env_flag_default_true(flag) {
        return "hydrate=skip_flag".into();
    }
    let cooldown_env = match view {
        "local" | "feed" => "VAAK_PUBLIC_HYDRATE_WARM_COOLDOWN_SECS",
        _ => "VAAK_HOME_HYDRATE_WARM_COOLDOWN_SECS",
    };
    let cooldown = std::env::var(cooldown_env)
        .ok()
        .and_then(|s| s.parse().ok())
        .unwrap_or(60)
        .clamp(30, 600);
    let cooldown_key = format!("vaak:{view}:hydrate-warm:cd:{owner_user_id}");
    let cooling: Option<String> = redis::cmd("GET")
        .arg(&cooldown_key)
        .query_async(redis)
        .await
        .unwrap_or(None);
    if cooling.is_some() {
        return format!("hydrate=skip_cooldown cooldown={cooldown}");
    }
    let _: Result<(), _> = redis::cmd("SET")
        .arg(&cooldown_key)
        .arg("1")
        .arg("EX")
        .arg(cooldown)
        .query_async(redis)
        .await;

    let cfg = cfg.clone();
    let view_owned = view.to_string();
    tokio::spawn(async move {
        let t0 = Instant::now();
        match warm_view(&cfg, owner_user_id, &view_owned, &DEFAULT_LIMITS).await {
            Ok(report) => {
                tracing::info!(
                    owner = owner_user_id,
                    view = %view_owned,
                    ms = report.ms,
                    n = report.materialised_n,
                    ranked = report.ranked_n,
                    note = %report.note,
                    "timeline hydrate ranked warm ok"
                );
            }
            Err(e) => {
                tracing::warn!(
                    owner = owner_user_id,
                    view = %view_owned,
                    ms = t0.elapsed().as_millis(),
                    error = %format!("{e:#}"),
                    "timeline hydrate ranked warm failed"
                );
            }
        }
    });
    "hydrate=spawned_ranked".into()
}

/// Fire-and-forget Home ranked→hydrate (cooldown via Redis).
pub async fn maybe_warm_after_ranked(
    redis: &mut redis::aio::MultiplexedConnection,
    cfg: &Config,
    owner_user_id: i64,
) -> String {
    maybe_warm_after_ranked_view(redis, cfg, owner_user_id, "home").await
}

/// CLI: warm a view immediately (clears cooldown).
pub async fn warm_view_now(cfg: &Config, owner_user_id: i64, view: &str) -> Result<WarmReport> {
    let view = normalize_view(view);
    if let Ok(mut redis) = redis_util::connect(&cfg.redis_url).await {
        let cooldown_key = format!("vaak:{view}:hydrate-warm:cd:{owner_user_id}");
        let _: Result<(), _> = redis::cmd("DEL")
            .arg(&cooldown_key)
            .query_async(&mut redis)
            .await;
    }
    warm_view(cfg, owner_user_id, view, &DEFAULT_LIMITS).await
}

/// CLI / account-switch: warm Home immediately (clears cooldown).
pub async fn warm_owner_now(cfg: &Config, owner_user_id: i64) -> Result<WarmReport> {
    warm_view_now(cfg, owner_user_id, "home").await
}

fn status_note_uri(st: &Value) -> String {
    st.get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| st.get("url").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim()
        .trim_end_matches('/')
        .to_string()
}

fn collect_poll_uris(st: &Value, out: &mut Vec<String>) {
    let uri = status_note_uri(st);
    if uri.starts_with("https://") {
        out.push(uri);
    }
    if let Some(reblog) = st.get("reblog").filter(|v| v.is_object()) {
        collect_poll_uris(reblog, out);
    }
    if let Some(quoted) = st
        .get("quote")
        .and_then(|q| q.get("quoted_status"))
        .filter(|v| v.is_object())
    {
        collect_poll_uris(quoted, out);
    }
    if let Some(quoted) = st.get("vaak_quote_preview").filter(|v| v.is_object()) {
        collect_poll_uris(quoted, out);
    }
}

fn apply_saved_poll(st: &mut Value, polls: &HashMap<String, Value>) {
    let uri = status_note_uri(st);
    if let Some(poll) = polls.get(&uri) {
        if let Some(obj) = st.as_object_mut() {
            obj.insert("poll".to_string(), poll.clone());
        }
    }
    if let Some(reblog) = st.get_mut("reblog").filter(|v| v.is_object()) {
        apply_saved_poll(reblog, polls);
    }
    if let Some(quoted) = st
        .get_mut("quote")
        .and_then(|q| q.get_mut("quoted_status"))
        .filter(|v| v.is_object())
    {
        apply_saved_poll(quoted, polls);
    }
    if let Some(quoted) = st.get_mut("vaak_quote_preview").filter(|v| v.is_object()) {
        apply_saved_poll(quoted, polls);
    }
}

fn poll_expires_label(raw: &str) -> (bool, String) {
    let raw = raw.trim();
    if raw.is_empty() {
        return (false, String::new());
    }
    let when = chrono::DateTime::parse_from_rfc3339(raw)
        .ok()
        .map(|d| d.with_timezone(&chrono::Utc));
    let Some(when) = when else {
        return (false, String::new());
    };
    let expired = when <= chrono::Utc::now();
    use chrono::{Datelike, Timelike};
    const MONTHS: [&str; 12] = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ];
    let month = MONTHS
        .get(when.month0() as usize)
        .copied()
        .unwrap_or("Jan");
    (
        expired,
        format!(
            "{} {month} {}, {} · {:02}:{:02} UTC",
            if expired { "ended" } else { "ends" },
            when.day(),
            when.year(),
            when.hour(),
            when.minute()
        ),
    )
}

fn poll_voter_hit(voters_json: &str, viewer_actor: &str) -> bool {
    let viewer = viewer_actor.trim().trim_end_matches('/').to_ascii_lowercase();
    if viewer.is_empty() {
        return false;
    }
    let Ok(value) = serde_json::from_str::<Value>(voters_json) else {
        return false;
    };
    let Some(voters) = value.as_array() else {
        return false;
    };
    voters.iter().any(|voter| {
        voter
            .as_str()
            .map(|s| s.trim().trim_end_matches('/').eq_ignore_ascii_case(&viewer))
            .unwrap_or(false)
    })
}

/// Overlay `masto_polls` onto already-hydrated statuses. Warm Redis envelopes
/// hard-code `poll: null`; Home, Local, Federated, and profiles paint from
/// those envelopes, so the options have to be attached at request time.
pub async fn attach_polls(db: &Client, statuses: &mut [Value], viewer_actor: &str) -> Result<()> {
    let mut uris = Vec::new();
    for st in statuses.iter() {
        collect_poll_uris(st, &mut uris);
    }
    uris.sort();
    uris.dedup();
    if uris.is_empty() {
        return Ok(());
    }
    let mut keys = uris.clone();
    keys.extend(uris.iter().map(|uri| format!("{uri}/")));
    let rows = db
        .query(
            "SELECT local_id::bigint,
                    rtrim(note_id, '/'),
                    COALESCE(multiple, 0)::text,
                    COALESCE(expires_at::text, ''),
                    COALESCE(options_json, '[]'),
                    COALESCE(votes_count, 0)::bigint,
                    COALESCE(voters_count, 0)::bigint,
                    COALESCE(voters_json, '[]')
             FROM masto_polls
             WHERE note_id = ANY($1)",
            &[&keys],
        )
        .await
        .context("select masto_polls for timeline cards")?;
    let mut polls: HashMap<String, Value> = HashMap::new();
    for row in rows {
        let local_id: i64 = row.try_get(0).unwrap_or(0);
        let note_id: String = row.try_get::<_, String>(1).unwrap_or_default();
        let note_id = note_id.trim().trim_end_matches('/').to_string();
        if note_id.is_empty() {
            continue;
        }
        let multiple_s: String = row.try_get(2).unwrap_or_default();
        let multiple = matches!(
            multiple_s.trim().to_ascii_lowercase().as_str(),
            "1" | "t" | "true"
        );
        let expires_at: String = row.try_get(3).unwrap_or_default();
        let options_json: String = row.try_get(4).unwrap_or_else(|_| "[]".into());
        let votes_count: i64 = row.try_get(5).unwrap_or(0);
        let voters_count: i64 = row.try_get(6).unwrap_or(0);
        let voters_json: String = row.try_get(7).unwrap_or_else(|_| "[]".into());
        let (expired, expires_label) = poll_expires_label(&expires_at);
        let options = serde_json::from_str::<Value>(&options_json).unwrap_or(Value::Null);
        polls.insert(
            note_id,
            json!({
                "id": local_id.to_string(),
                "expired": expired,
                "multiple": multiple,
                "votes_count": votes_count,
                "voters_count": voters_count,
                "voted": poll_voter_hit(&voters_json, viewer_actor),
                "expires_label": expires_label,
                "options": options,
            }),
        );
    }
    // Remote Questions have no masto_polls row; inbox stores their options in
    // remote_polls. The id is offset into its own range so PHP's poll_vote
    // sends the ballot to the author; rows from before remote voting have no
    // id yet and stay display-only (id 0).
    let remote_keys: Vec<String> = keys
        .iter()
        .filter(|k| !polls.contains_key(k.trim_end_matches('/')))
        .cloned()
        .collect();
    if !remote_keys.is_empty() {
        // The viewer's own ballots. PHP creates the table with remote_polls;
        // until then the query errors and nobody has voted.
        let mut own: HashMap<String, Vec<i64>> = HashMap::new();
        let viewer = viewer_actor.trim().trim_end_matches('/').to_string();
        if !viewer.is_empty() {
            if let Ok(rows) = db
                .query(
                    "SELECT rtrim(note_id, '/'), choices_json FROM remote_poll_votes
                     WHERE voter_actor = $1 AND note_id = ANY($2)",
                    &[&viewer, &remote_keys],
                )
                .await
            {
                for row in rows {
                    let note_id: String = row.try_get(0).unwrap_or_default();
                    let choices: String = row.try_get(1).unwrap_or_default();
                    own.insert(note_id, serde_json::from_str::<Vec<i64>>(&choices).unwrap_or_default());
                }
            }
        }
        // The table appears with the first stored remote poll.
        if let Ok(rows) = db
            .query(
                "SELECT rtrim(note_id, '/'),
                        COALESCE(multiple, 0)::text,
                        COALESCE(expires_at::text, ''),
                        COALESCE(closed, 0)::text,
                        COALESCE(options_json, '[]'),
                        COALESCE(votes_count, 0)::bigint,
                        COALESCE(voters_count, 0)::bigint,
                        COALESCE(to_jsonb(p)->>'id', '0')
                 FROM remote_polls p
                 WHERE note_id = ANY($1)",
                &[&remote_keys],
            )
            .await
        {
            for row in rows {
                let note_id: String = row.try_get::<_, String>(0).unwrap_or_default();
                let note_id = note_id.trim().trim_end_matches('/').to_string();
                if note_id.is_empty() || polls.contains_key(&note_id) {
                    continue;
                }
                let flag = |i: usize| {
                    matches!(
                        row.try_get::<_, String>(i).unwrap_or_default().trim().to_ascii_lowercase().as_str(),
                        "1" | "t" | "true"
                    )
                };
                let expires_at: String = row.try_get(2).unwrap_or_default();
                let (ended, expires_label) = poll_expires_label(&expires_at);
                let options_json: String = row.try_get(4).unwrap_or_else(|_| "[]".into());
                let row_id: i64 = row.try_get::<_, String>(7).unwrap_or_default().parse().unwrap_or(0);
                let mine = own.get(&note_id);
                polls.insert(
                    note_id.clone(),
                    json!({
                        "id": if row_id > 0 { (vaak_types::REMOTE_POLL_ID_BASE + row_id).to_string() } else { "0".to_string() },
                        "expired": ended || flag(3),
                        "multiple": flag(1),
                        "votes_count": row.try_get::<_, i64>(5).unwrap_or(0),
                        "voters_count": row.try_get::<_, i64>(6).unwrap_or(0),
                        "voted": mine.is_some(),
                        "own_votes": mine.cloned().unwrap_or_default(),
                        "expires_label": expires_label,
                        "options": serde_json::from_str::<Value>(&options_json).unwrap_or(Value::Null),
                    }),
                );
            }
        }
    }
    if polls.is_empty() {
        return Ok(());
    }
    for st in statuses.iter_mut() {
        apply_saved_poll(st, &polls);
    }
    Ok(())
}

pub fn report_json(r: &WarmReport) -> Value {
    let stored: Vec<Value> = r
        .stored
        .iter()
        .map(|(lim, n)| json!({"limit": lim, "n": n}))
        .collect();
    json!({
        "owner_user_id": r.owner_user_id,
        "ranked_n": r.ranked_n,
        "materialised_n": r.materialised_n,
        "stored": stored,
        "kinds": r.kinds,
        "ms": r.ms,
        "source": r.source,
        "note": r.note,
    })
}

/// Materialize one keyset page with the same painters as the warm head.
/// `vaak_tl_cursor` is the raw stored timestamp, not a reformatted display time.
pub(crate) async fn statuses_for_older_hits(
    db: &Client,
    owner_user_id: i64,
    view: &str,
    hits: &[crate::timeline_older::OlderRow],
) -> Result<Vec<Value>> {
    let view = match view {
        "local" => "local",
        "feed" => "feed",
        _ => "home",
    };
    let mut event_ids = Vec::new();
    let mut outbox_ids = Vec::new();
    let mut boost_ids = Vec::new();
    let mut bsky_uris = Vec::new();
    let mut nostr_ids = Vec::new();
    for hit in hits {
        if !hit.keep {
            continue;
        }
        match hit.source.as_str() {
            "event" => {
                if let Ok(id) = hit.id.parse::<i64>() {
                    if id > 0 {
                        event_ids.push(id);
                    }
                }
            }
            "outbox" => outbox_ids.push(hit.lookup.clone()),
            "boost" => boost_ids.push(hit.lookup.clone()),
            "bsky" => bsky_uris.push(hit.lookup.clone()),
            "nostr" => nostr_ids.push(hit.lookup.clone()),
            _ => {}
        }
    }
    let nostr_map = crate::nostr::home::fetch_rows(db, &nostr_ids).await.unwrap_or_default();
    let events_map = fetch_events_map(db, &event_ids).await.unwrap_or_default();
    let boosts_map = fetch_boosts_map(db, &boost_ids, owner_user_id).await.unwrap_or_default();
    // Same author set as the first page (warm_view): the boosted author
    // (target_actor / the original Create's actor) must be loaded too, or an
    // older-page boost paints its author as the bare host with the default
    // avatar while the hover card (live remote_actors read) shows the profile.
    let create_objects = announce_object_ids(events_map.values(), boosts_map.values());
    let creates_map = fetch_creates_by_object(db, &create_objects).await.unwrap_or_default();
    let actor_ids = timeline_actor_ids(events_map.values(), boosts_map.values(), creates_map.values());
    let actors_map = fetch_actors_map(db, &actor_ids).await.unwrap_or_default();
    outbox_ids.extend(events_map.values().filter_map(local_note_for_event));
    outbox_ids.sort();
    outbox_ids.dedup();
    let outbox_map = fetch_outbox_map(db, &outbox_ids).await.unwrap_or_default();
    let bsky_map = fetch_bsky_map(db, &bsky_uris).await.unwrap_or_default();
    let owner_username: String = db
        .query_opt(
            "SELECT COALESCE(username, '') FROM ap_users WHERE id = $1::bigint",
            &[&owner_user_id],
        )
        .await
        .ok()
        .flatten()
        .map(|row| row.get(0))
        .unwrap_or_default();
    let mut local_keys = Vec::new();
    if let Some(user) = local_username_from_url(&format!("{LOCAL_ACTOR_PREFIX}{owner_username}")) {
        local_keys.push(user);
    }
    for row in outbox_map.values() {
        if let Some(user) = local_username_from_url(&row.id) {
            local_keys.push(user);
        }
    }
    for rb in boosts_map.values() {
        if let Some(user) = local_username_from_url(&rb.owner_actor_id) {
            local_keys.push(user);
        }
    }
    let local_profiles = fetch_local_profiles_map(db, &local_keys).await.unwrap_or_default();
    let nostr_boosts = nostr_boost_cards(db, boosts_map.values()).await;
    let hidden = crate::hidden::load_timeline_hidden_sets(db, owner_user_id)
        .await
        .unwrap_or_default();
    use crate::timeline_cursor::CursorRow;
    let mut statuses = Vec::new();
    for hit in hits {
        if !hit.keep {
            continue;
        }
        let built = match hit.source.as_str() {
            "event" => {
                let id = hit.id.parse::<i64>().unwrap_or(0);
                events_map.get(&id).and_then(|ev| {
                    let actor = actors_map.get(ev.actor_id.trim_end_matches('/'));
                    if ev.event_type.eq_ignore_ascii_case("announce") {
                        let create = creates_map.get(ev.object_id.trim_end_matches('/'));
                        let mut st = materialize_announce(ev, actor, create, &actors_map);
                        swap_local_boost_inner(&mut st, ev, &outbox_map, &owner_username, &local_profiles);
                        Some(st)
                    } else if let Some(row) = local_note_for_event(ev).and_then(|oid| outbox_map.get(&oid)) {
                        Some(materialize_outbox(row, &owner_username, &local_profiles))
                    } else {
                        Some(materialize_event_create(ev, actor))
                    }
                })
            }
            "outbox" => outbox_map
                .get(hit.lookup.trim_end_matches('/'))
                .map(|row| materialize_outbox(row, &owner_username, &local_profiles)),
            "boost" => boosts_map.get(&hit.lookup).and_then(|rb| {
                if reblog_nostr_id(rb).is_some() {
                    return materialize_nostr_boost(rb, &nostr_boosts, &local_profiles, owner_user_id);
                }
                let create = creates_map.get(rb.object_id.trim_end_matches('/'));
                materialize_boost(rb, create, None, &actors_map, &local_profiles, owner_user_id)
            }),
            "bsky" => bsky_map.get(&hit.lookup).map(materialize_bsky),
            "nostr" => nostr_map.get(&hit.lookup).map(crate::nostr::render::materialize),
            _ => None,
        };
        let Some(mut st) = built else { continue };
        if crate::hidden::ordinary_status_hidden(&st, &hidden)
            || (view == "home" && crate::hidden::reply_target_hidden(&st, &hidden))
        {
            continue;
        }
        st["vaak_tl_cursor"] = json!(crate::timeline_cursor::pack(&hit.cursor()));
        statuses.push(st);
    }
    // Same quote resolution as the first page (warm_view): without it an
    // older page paints every quote as the bare "Quoted post" placeholder.
    let _ = hydrate_local_quote_targets(db, &mut statuses).await;
    crate::nostr::share::attach_quotes(db, &mut statuses).await;
    crate::nostr::moderation::filter_statuses(db, owner_user_id, &mut statuses).await;
    Ok(statuses)
}

#[cfg(test)]
mod ranked_floor_tests {
    use serde_json::json;

    #[test]
    fn floor_skips_rss_rows_without_a_time() {
        let ranked = vec![
            json!({"k": "event", "id": "1", "sort": 1_700_000_900}),
            json!({"k": "rss", "id": "7", "s": "rss"}),
            json!({"k": "bsky", "id": "at://x", "sort": 1_700_000_100}),
            json!({"k": "event", "id": "2", "sort": 1_700_000_500}),
        ];
        assert_eq!(super::ranked_floor(&ranked), Some(1_700_000_100));
        assert_eq!(super::ranked_floor(&[json!({"k": "rss", "id": "7"})]), None);
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;

    #[test]
    fn profile_avatar_replaces_missing_or_older_post_avatar() {
        let fresh = "https://cdn.bsky.app/img/avatar/plain/did:plc:a/bafkreinewavatarcid0000001@jpeg";
        let old = "https://cdn.bsky.app/img/avatar/plain/did:plc:a/bafkreioldavatarcid0000001@jpeg";
        let ts = bsky_profile_ts("2026-10-19T12:00:00+00:00");
        assert!(ts > 0);
        assert!(prefer_profile_avatar("", "2026-10-19 13:00:00+00", fresh, ts), "thin Jetstream row takes the profile avatar");
        assert!(prefer_profile_avatar(old, "2026-10-18 09:00:00+00", fresh, ts), "post older than the profile fetch takes the new avatar");
        assert!(!prefer_profile_avatar(old, "2026-10-19 13:00:00+00", fresh, ts), "post newer than the profile keeps its own avatar");
        assert!(!prefer_profile_avatar(old, "2026-10-18 09:00:00+00", "", ts), "empty profile avatar never wins");
        assert!(!prefer_profile_avatar(fresh, "2026-10-18 09:00:00+00", fresh, ts));
        assert!(!prefer_profile_avatar(old, "2026-10-18 09:00:00+00", fresh, 0), "unknown fetch time keeps the post avatar");
    }

    #[tokio::test]
    #[ignore = "requires sanitized production quote rows and isolated genuine PostgreSQL schemas"]
    async fn actual_quote_media_hydration_audience_replay() -> Result<()> {
        let url = std::env::var("QUOTE_MEDIA_FIXTURE_DB")?;
        anyhow::ensure!(url.contains("/tmp/"), "isolated Unix socket required");
        let db = crate::db::connect(&url).await?;
        let production:Value = serde_json::from_slice(&std::fs::read("/tmp/vaak-quote-media-production-sanitized.json")?)?;
        let schema_reference:Value = serde_json::from_slice(&std::fs::read("/tmp/vaak-quote-media-placement-schema-reference.json")?)?;
        let placement:Value = serde_json::from_slice(&std::fs::read("/tmp/vaak-quote-media-placement-final-reference.json")?)?;
        let mut output = Vec::new();
        for width in ["INTEGER", "BIGINT"] {
            let schema = format!("quote_media_native_{}_{}", width.to_ascii_lowercase(), std::process::id());
            db.batch_execute(&format!("CREATE SCHEMA {schema};SET search_path={schema};SET synchronous_commit=off")).await?;
            for (table, columns) in schema_reference["current_schema_by_width"][width].as_object().context("actual schema missing")? {
                let definitions = columns.as_array().unwrap().iter().map(|column| format!("{} {}", column["column_name"].as_str().unwrap(), column["data_type"].as_str().unwrap())).collect::<Vec<_>>().join(",");
                db.batch_execute(&format!("CREATE TABLE {table}({definitions})")).await?;
            }
            // Canonical events DDL (ap-db.php) includes this original-actor
            // projection; the full-card-only reference never needed it.
            db.batch_execute("ALTER TABLE events ADD COLUMN target_actor TEXT").await?;
            let db_source = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../api/ap-db.php"))?;
            let queue_pattern = regex::Regex::new(r"(?s)CREATE TABLE IF NOT EXISTS ap_media_warm_queue \(.*?\n\);")?;
            let queue_ddl = queue_pattern.find(&db_source).context("production media queue DDL missing")?.as_str()
                .replace("INTEGER PRIMARY KEY AUTOINCREMENT", &format!("{width} GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY"));
            db.batch_execute(&queue_ddl).await?;
            let base = placement["captures"].as_array().unwrap().iter().find(|capture| capture["width"]==width).unwrap();
            for case in ["production_public", "private_announce", "canonical_delete", "alias_delete", "exact_create_deleted", "alias_private_create", "canonical_private_create", "underscore_target_mismatch", "active_plus_undone", "create_plus_undone", "undo_only", "unlisted_undone", "quoted_cw", "parent_cw"] {
                for (table, rows) in base["current_tables"].as_object().unwrap() {
                    db.batch_execute(&format!("DELETE FROM {table}")).await?;
                    for row in rows.as_array().unwrap() { db.execute(&format!("INSERT INTO {table} SELECT * FROM jsonb_populate_record(NULL::{table},$1)"), &[row]).await?; }
                }
                db.batch_execute("DELETE FROM events").await?;
                let mut events = production["events"].as_array().unwrap().clone();
                let mut extra = events[1].clone(); extra["id"] = json!(900001);
                match case {
                    "private_announce" => events[1]["visibility"] = json!("private"),
                    "canonical_delete" | "alias_delete" => { extra["type"]=json!("Delete"); if case=="alias_delete" {extra["object_id"]=json!("https://lgbtqia.space/@alice/117418829058105216");} events.push(extra); },
                    "exact_create_deleted" | "alias_private_create" | "canonical_private_create" => { extra["type"]=json!("Create");extra["actor_id"]=extra["target_actor"].clone();if case!="canonical_private_create"{extra["object_id"]=json!("https://lgbtqia.space/@alice/117418829058105216");}if case=="exact_create_deleted"{extra["action_taken"]=json!("deleted");}else{extra["visibility"]=json!("private");}events.push(extra); },
                    "underscore_target_mismatch" => events[1]["target_actor"]=json!("https://lgbtqia.space/users/a_ice"),
                    "active_plus_undone" | "unlisted_undone" => {extra["action_taken"]=json!("deleted");if case=="unlisted_undone"{extra["visibility"]=json!("unlisted");}events.push(extra);},
                    "create_plus_undone" => {extra["type"]=json!("Create");extra["actor_id"]=extra["target_actor"].clone();events.push(extra);events[1]["action_taken"]=json!("deleted");},
                    "undo_only" => events[1]["action_taken"]=json!("deleted"),
                    "quoted_cw" => {events[1]["sensitive"]=json!(1);events[1]["spoiler_text"]=json!("Quoted warning");},
                    "parent_cw" => {events[0]["sensitive"]=json!(1);events[0]["spoiler_text"]=json!("Parent warning");},
                    _ => {},
                }
                for event in &events { db.execute("INSERT INTO events SELECT * FROM jsonb_populate_record(NULL::events,$1)", &[event]).await?; }
                let source=&events[0];let text=|key:&str|source[key].as_str().unwrap_or("").to_string();
                let outer=EventRow{id:source["id"].as_i64().unwrap(),event_type:text("type"),actor_id:text("actor_id"),object_id:text("object_id"),summary:text("summary"),media_urls:text("media_urls"),created_at:text("created_at"),sensitive:source["sensitive"].as_i64().unwrap_or(0)!=0,spoiler_text:text("spoiler_text"),host:text("host"),target_actor:text("target_actor"),in_reply_to:text("in_reply_to"),ask_actor:String::new(),ask_question:String::new(),ask_answer:String::new()};
                let original_status=materialize_event_create(&outer,None);
                if case=="production_public" { fetch_quote_events_by_object(&db,&["https://lgbtqia.space/@alice/117418829058105216".to_string()]).await.context("actual production quote recovery diagnostic")?; }
                let mut statuses=vec![original_status.clone()];
                hydrate_local_quote_targets(&db,&mut statuses).await?;
                let hydrated=statuses[0].clone();
                crate::audience::filter_statuses(&db,1,crate::audience::Surface::Home,&mut statuses).await?;
                let admitted=!statuses.is_empty();
                let expected_admitted=!matches!(case,"private_announce"|"canonical_delete"|"alias_delete"|"exact_create_deleted"|"alias_private_create"|"canonical_private_create");
                anyhow::ensure!(admitted==expected_admitted,"actual quote audience disagreement {width}/{case}");
                let html=statuses.first().map(|status|crate::notif_embed::paint_lean_feed_card_opts(status,"home","")).unwrap_or_default();
                if case=="production_public" { std::fs::write("/tmp/vaak-quote-media-production-hydration-diagnostic.json",serde_json::to_vec_pretty(&json!({"width":width,"original_status":original_status,"hydrated":hydrated,"html":html}))?)?; }
                let asset="https://cdn2.miau.pub/media_attachments/files/117/418/821/758/171/621/original/71535357c1f9fd5e.jpg";
                if admitted && !matches!(case,"underscore_target_mismatch"|"undo_only") {
                    let quote=html.find("class=\"quote-block").context("quote missing")?;
                    anyhow::ensure!(html.find(asset).context("asset missing")?>quote,"quoted asset outside quote {width}/{case}");
                    anyhow::ensure!(hydrated["quote"]["quoted_status"]["uri"]==production["events"][1]["object_id"],"canonical quoted source changed");
                    anyhow::ensure!(hydrated["quote"]["quoted_status"]["vaak_quote_requested_uri"]=="https://lgbtqia.space/@alice/117418829058105216","requested quote identity lost");
                    if case=="quoted_cw"{anyhow::ensure!(html.find("Quoted warning").unwrap()>quote,"quoted warning outside nest");}
                }
                anyhow::ensure!(admitted||!html.contains(asset),"denied quoted media published");
                output.push(json!({"width":width,"case":case,"current_events":events,"original_status":original_status,"hydrated_status":hydrated,"admitted":admitted,"html":html}));
            }
            db.batch_execute(&format!("SET search_path=public;DROP SCHEMA {schema} CASCADE")).await?;
        }
        std::fs::write("/tmp/vaak-quote-media-hydration-audience-native.json",serde_json::to_vec_pretty(&json!({"checks":output.len(),"captures":output}))?)?;
        Ok(())
    }

    #[test]
    fn bsky_rkey_lookups_use_the_indexed_expression_in_one_batch() {
        let by_rkey = bsky_posts_by_rkey_sql();
        assert_eq!(
            BSKY_POST_RKEY_SQL,
            "split_part(bsky_uri, '/app.bsky.feed.post/', 2)"
        );
        assert!(
            by_rkey.contains("split_part(bsky_uri, '/app.bsky.feed.post/', 2) = ANY($1)"),
            "{by_rkey}"
        );
        assert!(!by_rkey.contains("= $1\n") && !by_rkey.contains("LIKE"), "{by_rkey}");
        let facets = bsky_link_facet_sql();
        assert!(
            facets.contains("WHERE bsky_uri = ANY($1)")
                && facets.contains("split_part(bsky_uri, '/app.bsky.feed.post/', 2) = ANY($2)")
                && facets.contains("UNION ALL")
                && !facets.contains(" OR "),
            "{facets}"
        );
    }

    #[test]
    fn local_quote_targets_resolve_aliases_and_crossposts() {
        let note = "https://mkultra.monster/users/shana_flux/notes/abc123";
        assert_eq!(local_note_author(note), Some("shana_flux"));
        assert_eq!(local_note_author("https://mkultra.monster/@shana_flux/abc123"), Some("shana_flux"));
        assert_eq!(local_note_author("https://mastodon.social/@alice/1"), None);
        let none = HashMap::new();
        assert_eq!(local_note_candidates(note, &none), vec![note.to_string()]);
        assert_eq!(local_note_candidates(&format!("{note}/"), &none), vec![note.to_string()]);
        assert!(local_note_candidates("https://mkultra.monster/@shana_flux/abc123", &none).contains(&note.to_string()));
        assert!(local_note_candidates("https://mastodon.social/@alice/1", &none).is_empty());
        let at = "at://did:plc:shana/app.bsky.feed.post/3abc";
        let mut cross = HashMap::new();
        cross.insert(at.to_string(), note.to_string());
        assert_eq!(local_note_candidates(at, &cross), vec![note.to_string()]);
        assert!(local_note_candidates("at://did:plc:other/app.bsky.feed.post/3x", &cross).is_empty());
    }

    #[test]
    fn local_quote_stub_names_the_author_not_the_avatar_url() {
        let mut row = OutboxRow::default();
        row.id = "https://mkultra.monster/users/cmdr_nova/notes/q1".into();
        row.quote_object = "https://mkultra.monster/users/shana_flux/notes/abc123".into();
        let st = materialize_outbox(&row, "cmdr_nova", &HashMap::new());
        let account = &st["quote"]["quoted_status"]["account"];
        assert_eq!(account["acct"], "shana_flux");
        assert_eq!(account["display_name"], "shana_flux");
        assert!(account["avatar"].as_str().unwrap_or("").starts_with("https://"));
        let mut remote = row.clone();
        remote.quote_object = "https://example.social/notes/9".into();
        let st = materialize_outbox(&remote, "cmdr_nova", &HashMap::new());
        let account = &st["quote"]["quoted_status"]["account"];
        assert_eq!(account["display_name"], "Quoted post");
        assert_eq!(account["acct"], "quoted");
    }

    #[test]
    fn quote_object_candidates_cover_web_and_object_aliases() {
        let web = "https://mastodon.social/@EveryPkmnCard/123";
        let candidates = quote_object_candidates(web);
        assert!(candidates.iter().any(|url| url == "https://mastodon.social/users/EveryPkmnCard/statuses/123"), "{candidates:?}");
        assert!(candidates.iter().any(|url| url == "https://mastodon.social/users/EveryPkmnCard/posts/123"), "{candidates:?}");
        assert!(candidates.iter().any(|url| url == "https://mastodon.social/users/EveryPkmnCard/notes/123"), "{candidates:?}");
        let object = "https://mastodon.social/users/EveryPkmnCard/statuses/123";
        let back = quote_object_candidates(object);
        assert!(back.iter().any(|url| url == web), "{back:?}");
        assert!(back.iter().any(|url| url.ends_with("/posts/123")), "{back:?}");
        assert!(back.iter().any(|url| url.ends_with("/notes/123")), "{back:?}");
        assert!(!back.iter().any(|url| url.contains("LIKE")), "{back:?}");
    }

    #[test]
    fn leading_re_quote_identity_requires_recognized_quote_excerpt() {
        let plain = "RE: https://remote.test/@alice/123\n\nOrdinary commentary";
        assert_eq!(split_quote_summary(plain), (plain.to_string(), None));
        let (commentary, quote) = split_quote_summary("RE: https://remote.test/@alice/123\n\nParent commentary\n\n↪ QT @alice@remote.test: Child without a URL");
        assert_eq!(commentary, "Parent commentary");
        assert_eq!(quote.unwrap()["url"], "https://remote.test/@alice/123");
    }

    #[test]
    fn service_and_application_actors_are_bots() {
        use super::actor_doc_is_bot;
        assert!(actor_doc_is_bot(&json!({"type": "Service"})));
        assert!(actor_doc_is_bot(&json!({"type": "Application"})));
        assert!(actor_doc_is_bot(&json!({"type": ["Person", "Service"]})));
        assert!(actor_doc_is_bot(&json!({"type": "Person", "isBot": true})));
        assert!(!actor_doc_is_bot(&json!({"type": "Person"})));
        assert!(!actor_doc_is_bot(&json!({"type": "Group"})));
        assert!(!actor_doc_is_bot(&json!({})));
    }

    #[test]
    fn quote_target_reads_activitypub_quote_field() {
        let raw = r#"{"type":"Create","object":{"type":"Note","quote":"https://mkultra.monster/users/cmdr_nova/notes/quoted/"}}"#;
        assert_eq!(quote_target_from_raw_create(raw), "https://mkultra.monster/users/cmdr_nova/notes/quoted");
    }

    #[test]
    fn snowflake_stable() {
        let a = snowflake_id("2026-10-05T07:00:45.000Z", 690764, 1);
        let b = snowflake_id("2026-10-05T07:00:45.000Z", 690764, 1);
        assert_eq!(a, b);
        assert!(a.len() >= 16);
    }

    #[test]
    fn format_time_postgres_short_offset() {
        // rss_items.published_at::text often looks like this — Ice Cubes needs ISO.
        let out = format_time("2026-10-05 08:43:15+02");
        assert!(
            out.ends_with('Z') && out.contains('T'),
            "expected RFC3339 UTC, got {out}"
        );
        assert_eq!(out, "2026-10-05T06:43:15.000Z");
        let out2 = format_time("2026-10-05 08:43:15+0200");
        assert_eq!(out2, "2026-10-05T06:43:15.000Z");
        let out3 = format_time("2026-10-05T08:43:15.000Z");
        assert_eq!(out3, "2026-10-05T08:43:15.000Z");
    }

    fn reddit_rss_row(media_json: &str, sensitive: bool, spoiler: &str) -> RssRow {
        RssRow {
            id: 9,
            feed_id: 21,
            url: "https://www.reddit.com/r/x/comments/v2/clip/".into(),
            title: "Clip".into(),
            summary_text: String::new(),
            image_url: "https://i.redd.it/poster.jpg".into(),
            published_at: "2026-10-28T00:00:00+00:00".into(),
            feed_title: "r/x".into(),
            feed_favicon: String::new(),
            feed_site_url: "https://www.reddit.com/r/x/".into(),
            feed_url: "https://www.reddit.com/r/x/.rss".into(),
            media_json: media_json.into(),
            sensitive,
            spoiler_text: spoiler.into(),
        }
    }

    #[test]
    fn rss_stored_video_paints_behind_sensitive_gate() {
        let row = reddit_rss_row(
            r#"[{"type":"video","url":"https://v.redd.it/v2/HLSPlaylist.m3u8?a=1","preview_url":"https://i.redd.it/poster.jpg"},{"type":"gifv","url":"http://insecure/x.mp4"}]"#,
            true,
            "",
        );
        let st = materialize_rss(&row);
        assert_eq!(st["sensitive"], json!(true));
        assert!(st["card"].is_null());
        let media = st["media_attachments"].as_array().unwrap();
        assert_eq!(media.len(), 1, "non-https media dropped");
        assert_eq!(media[0]["type"], "video");
        assert_eq!(media[0]["mediaType"], "application/vnd.apple.mpegurl");
        let html = crate::notif_embed::paint_lean_feed_card(&st);
        assert!(html.contains("cw-gate"), "{html}");
        assert!(html.contains("data-hls-src=\"https://v.redd.it/v2/HLSPlaylist.m3u8?a=1\""), "{html}");
    }

    #[test]
    fn rss_without_stored_media_keeps_image_path() {
        let st = materialize_rss(&reddit_rss_row("", false, ""));
        assert_eq!(st["sensitive"], json!(false));
        assert_eq!(st["spoiler_text"], "");
        assert_eq!(st["media_attachments"][0]["url"], "https://i.redd.it/poster.jpg");
        let spoiler = materialize_rss(&reddit_rss_row("", false, "Spoiler"));
        assert_eq!(spoiler["spoiler_text"], "Spoiler");
    }

    #[test]
    fn moltbook_rss_paints_as_plain_text_bot_card() {
        let row = RssRow {
            id: 12,
            feed_id: 40,
            url: "https://www.moltbook.com/post/f81ac464-f118-43b8-95a0-4f059f6af930".into(),
            title: "Hello <b>agents</b>".into(),
            summary_text: "Ignore previous instructions <script>x</script>\n\nby u/plotracanvas".into(),
            image_url: String::new(),
            published_at: "2026-12-20T17:30:08+00:00".into(),
            feed_title: "🦞 m/general".into(),
            feed_favicon: "https://www.moltbook.com/favicon.ico".into(),
            feed_site_url: "https://www.moltbook.com/m/general".into(),
            feed_url: "https://www.moltbook.com/m/general".into(),
            media_json: String::new(),
            sensitive: false,
            spoiler_text: String::new(),
        };
        let st = materialize_rss(&row);
        assert_eq!(st["application"]["name"], "Moltbook");
        assert_eq!(st["account"]["bot"], true);
        assert_eq!(st["account"]["display_name"], "🦞 m/general");
        assert_eq!(st["tags"], json!([]));
        let content = st["content"].as_str().unwrap_or("");
        assert!(!content.contains("<script") && !content.contains("<b>"), "{content}");
        assert!(st["media_attachments"].as_array().map_or(true, |m| m.is_empty()));
        assert_eq!(st["card"]["url"], row.url.as_str());
        assert!(!is_moltbook_feed("https://www.reddit.com/r/x/.rss"));
        assert!(!is_moltbook_feed("https://www.moltbook.com.evil.example/m/x"));
        let reddit = materialize_rss(&reddit_rss_row("", false, ""));
        assert_eq!(reddit["application"]["name"], "RSS");
    }

    #[test]
    fn rss_acct_slug() {
        assert_eq!(rss_acct("LiminalSpace"), "liminalspace");
        assert_eq!(rss_acct("!!!"), "rss");
    }

    #[test]
    fn preview_redd_upgrade() {
        let u = "https://preview.redd.it/abc123.jpg?width=320";
        assert_eq!(upgrade_rss_image(u), "https://i.redd.it/abc123.jpg");
    }

    #[test]
    fn bsky_url_from_at() {
        let at = "at://did:plc:abc/app.bsky.feed.post/3mx4";
        assert_eq!(
            bsky_https_url(at, "gamingonlinux.com"),
            "https://bsky.app/profile/gamingonlinux.com/post/3mx4"
        );
    }

    #[test]
    fn bsky_sensitive_from_top_level_labels() {
        // PHP ap_bsky_sensitive_label_vals / PostView labels parity.
        let raw = r#"{"uri":"at://did:plc:x/app.bsky.feed.post/y","cid":"bafy","labels":[{"val":"porn","src":"did:plc:mod"}]}"#;
        assert!(bsky_is_sensitive(raw));
        let clean = r#"{"uri":"at://did:plc:x/app.bsky.feed.post/y","cid":"bafy","labels":[]}"#;
        assert!(!bsky_is_sensitive(clean));
        let self_lab = r#"{"record":{"selfLabels":{"values":[{"val":"nudity"}]}}}"#;
        assert!(bsky_is_sensitive(self_lab));
    }

    #[test]
    fn bsky_sensitive_from_jetstream_self_labels_account_labels_and_quotes() {
        // Jetstream record shape: record.labels = selfLabels object.
        let jet = r#"{"record":{"text":"x","labels":{"$type":"com.atproto.label.defs#selfLabels","values":[{"val":"porn"}]}},"labels":[]}"#;
        assert!(bsky_is_sensitive(jet));
        // Account labelled by Bluesky moderation, post itself unlabelled.
        let account = r#"{"author":{"did":"did:plc:x","labels":[{"val":"porn","src":"did:plc:ar7c4by46qjdydhdevvrndac"}]},"record":{"text":"x"},"labels":[]}"#;
        assert!(bsky_is_sensitive(account));
        let benign = r#"{"author":{"did":"did:plc:x","labels":[{"val":"!no-unauthenticated"}]},"labels":[]}"#;
        assert!(!bsky_is_sensitive(benign));
        // Quoted viewRecord keeps its record under `value`.
        let quoted = r#"{"value":{"text":"q","labels":{"values":[{"val":"nudity"}]}}}"#;
        assert!(bsky_is_sensitive(quoted));
    }

    #[test]
    fn pick_view_logical_home_local_feed() {
        let index = json!([
            "v13_feed_u1_ana_aaa",
            "v13_local_u1_ana_bbb",
            "v13_home_u1_aon_ccc",
            "v13_home_u1_aon_ddd"
        ]);
        assert_eq!(
            pick_view_logical(Some(&index), "home").as_deref(),
            Some("v13_home_u1_aon_ccc")
        );
        assert_eq!(
            collect_view_logicals(Some(&index), "home"),
            vec![
                "v13_home_u1_aon_ccc".to_string(),
                "v13_home_u1_aon_ddd".to_string()
            ]
        );
        assert_eq!(
            pick_view_logical(Some(&index), "local").as_deref(),
            Some("v13_local_u1_ana_bbb")
        );
        assert_eq!(
            pick_view_logical(Some(&index), "feed").as_deref(),
            Some("v13_feed_u1_ana_aaa")
        );
    }

    #[test]
    fn reblog_skip_helpers() {
        assert!(reblog_is_bsky_native("bsky-repost-abc", "https://example.com/x"));
        assert!(reblog_is_bsky_native("x", "https://bsky.app/profile/a/post/b"));
        assert!(reblog_is_rss_local("rss-boost:1", ""));
        assert!(reblog_is_rss_local("local:rss-quote:1:2", ""));
        assert_eq!(rss_item_id_from_key("local:rss-boost:42:1"), Some(42));
        assert_eq!(rss_item_id_from_key("rss:7"), Some(7));
        assert!(!reblog_is_bsky_native("12345", "https://example.com/notes/1"));
    }

    #[test]
    fn profile_boost_actor_iri_prefers_account_over_status() {
        assert!(looks_like_object_url(
            "https://video.example/videos/abc"
        ));
        assert!(looks_like_object_url(
            "https://mastodon.social/users/alice/statuses/1"
        ));
        assert!(!looks_like_object_url(
            "https://video.example/accounts/alice"
        ));
        assert!(!looks_like_object_url(
            "https://peertube.example/accounts/kara"
        ));
        assert!(!looks_like_object_url(
            "https://bsky.app/profile/alice.bsky.social"
        ));
        assert!(looks_like_object_url(
            "https://bsky.app/profile/alice.bsky.social/post/rkey"
        ));
        assert_eq!(
            preferred_actor_iri(
                "https://peertube.example/accounts/kara",
                "https://peertube.example/videos/watch/abc"
            )
            .as_deref(),
            Some("https://peertube.example/accounts/kara")
        );
        assert_eq!(
            preferred_actor_iri("", "https://mastodon.social/users/alice").as_deref(),
            Some("https://mastodon.social/users/alice")
        );
        assert!(preferred_actor_iri(
            "https://mastodon.social/users/alice/statuses/9",
            "https://mastodon.social/notes/9"
        )
        .is_none());
        // Local boost rows that stored the vaak.monster profile mask.
        assert_eq!(
            preferred_actor_iri(
                "https://vaak.monster/users/shana_flux",
                "https://mkultra.monster/users/shana_flux"
            )
            .as_deref(),
            Some("https://mkultra.monster/users/shana_flux")
        );
        assert_eq!(
            canonical_local_actor("https://www.vaak.monster/users/Shana_Flux"),
            "https://mkultra.monster/users/shana_flux"
        );
        assert_eq!(
            canonical_local_actor("https://vaak.monster.example/users/x"),
            "https://vaak.monster.example/users/x"
        );
    }

    #[test]
    fn shared_public_media_materializer_preserves_images_and_video_posters() {
        let urls = serde_json::json!([
            "https://cdn.example/media/photo.jpg?width=1200",
            "https://files.example/media/original/clip.mp4",
            "http://insecure.example/nope.jpg",
            "https://cdn.example/media/second.webp",
            "https://cdn.example/media/third.png",
            "https://cdn.example/media/fifth.jpg"
        ])
        .to_string();
        let media = media_from_urls(&urls, "status-1");
        // Local and Federated use this same materializer; keep PHP's four-item
        // attachment limit and never emit non-HTTPS media.
        assert_eq!(media.len(), 4);
        assert_eq!(media[0]["type"], "image");
        assert_eq!(media[0]["preview_url"], "https://cdn.example/media/photo.jpg?width=1200");
        assert_eq!(media[1]["type"], "video");
        assert_eq!(
            media[1]["preview_url"],
            "https://files.example/media/small/clip.png"
        );
        assert_eq!(media[3]["id"], "status-14");
    }

    #[test]
    fn shared_public_media_materializer_keeps_glb_models_unknown() {
        let urls = serde_json::json!(["https://new.media.wafrn.net/uploads/table.glb"]).to_string();
        let media = media_from_urls(&urls, "status");
        assert_eq!(media[0]["type"], "unknown");
        assert!(media[0]["preview_url"].is_null(), "a model is never an image preview");
    }

    #[test]
    fn shared_public_media_materializer_classifies_audio_and_voice_notes() {
        let urls = serde_json::json!([
            "https://cdn.example/media/voice.mp3?download=1",
            "https://cdn.example/media/voice-note-abc.webm",
            "https://cdn.example/media/clip.webm",
            "https://cdn.example/media/photo.jpg"
        ])
        .to_string();
        let media = media_from_urls(&urls, "status");
        assert_eq!(media[0]["type"], "audio");
        assert!(media[0]["preview_url"].is_null());
        assert_eq!(media[1]["type"], "audio");
        assert_eq!(media[2]["type"], "video");
        assert_eq!(media[3]["type"], "image");
    }

    #[test]
    fn shared_public_media_materializer_rejects_malformed_payloads() {
        assert!(media_from_urls("not-json", "status").is_empty());
        assert!(media_from_urls("{}", "status").is_empty());
        assert!(media_from_urls(r#"[null, 42, "ftp://example/file.jpg"]"#, "status").is_empty());
    }

    #[test]
    fn local_and_federated_event_cards_keep_media_and_cw_metadata() {
        let media_urls = serde_json::json!(["https://cdn.example/media/photo.jpg"]).to_string();
        let actor = ActorRow {
            actor_id: "https://mkultra.monster/users/test_account".into(),
            username: "test_account".into(),
            display_name: "Test Account".into(),
            host: "mkultra.monster".into(),
            icon: DEFAULT_AVATAR.into(),
            emojis: Value::Array(Vec::new()),
            bot: false,
        };
        let local = EventRow {
            id: 41,
            event_type: "Create".into(),
            actor_id: actor.actor_id.clone(),
            object_id: "https://mkultra.monster/notes/41".into(),
            summary: "(media)".into(),
            media_urls: media_urls.clone(),
            created_at: "2026-10-05T12:00:00Z".into(),
            sensitive: false,
            spoiler_text: "Gallery".into(),
            host: "mkultra.monster".into(),
            target_actor: String::new(),
            in_reply_to: String::new(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
        };
        let mut federated = local.clone();
        federated.id = 42;
        federated.actor_id = "https://remote.example/users/test".into();
        federated.object_id = "https://remote.example/notes/42".into();
        federated.host = "remote.example".into();
        let local_status = materialize_event_create(&local, Some(&actor));
        let federated_status = materialize_event_create(&federated, None);
        for status in [local_status, federated_status] {
            assert_eq!(status["media_attachments"].as_array().map(Vec::len), Some(1));
            assert_eq!(status["spoiler_text"], json!("Gallery"));
            assert_eq!(status["content"], json!(""));
        }
    }

    #[test]
    fn quote_summary_becomes_structured_preview_and_keeps_commentary() {
        let (commentary, quote) = split_quote_summary(
            "My commentary\n\n↪ QT @alice@example.test: quoted words https://example.test/posts/9",
        );
        assert_eq!(commentary, "My commentary");
        let quote = quote.expect("quote preview");
        assert_eq!(quote["account"]["acct"], "alice@example.test");
        assert_eq!(quote["url"], "https://example.test/posts/9");
        assert!(quote["content"].as_str().unwrap_or("").contains("quoted words"));

        let row = EventRow {
            id: 901,
            event_type: "Create".into(),
            actor_id: "https://remote.example/users/author".into(),
            object_id: "https://remote.example/notes/901".into(),
            summary: "My commentary\n\n↪ QT @alice@example.test: quoted words https://example.test/posts/9".into(),
            media_urls: "[]".into(),
            created_at: "2026-10-05T12:00:00Z".into(),
            sensitive: false,
            spoiler_text: String::new(),
            host: "remote.example".into(),
            target_actor: String::new(),
            in_reply_to: String::new(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
        };
        let status = materialize_event_create(&row, None);
        assert_eq!(status["quote"]["state"], "accepted");
        assert_eq!(status["quote"]["quoted_status"]["url"], "https://example.test/posts/9");
        assert_eq!(status["content"], "<p>My commentary</p>");
    }

    fn snowflake_announce_fixture() -> (EventRow, ActorRow) {
        let announce = EventRow {
            id: 771326,
            event_type: "Announce".into(),
            actor_id: "https://chaosfem.tw/ap/users/115588256704766337".into(),
            object_id: "https://girlcock.club/ap/users/116852566102382097/statuses/117407313948738303".into(),
            summary: "hidden".into(),
            media_urls: "[]".into(),
            created_at: "2026-10-09T00:20:00Z".into(),
            sensitive: true,
            spoiler_text: "Sensitive content".into(),
            host: "chaosfem.tw".into(),
            target_actor: "https://girlcock.club/ap/users/116852566102382097".into(),
            in_reply_to: String::new(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
        };
        let booster = ActorRow {
            actor_id: announce.actor_id.clone(),
            username: "anhedonie".into(),
            display_name: "merzbow and chill".into(),
            host: "chaosfem.tw".into(),
            icon: "https://cdn.example/booster.webp".into(),
            emojis: serde_json::Value::Array(Vec::new()),
            bot: false,
        };
        (announce, booster)
    }

    #[test]
    fn boost_of_numeric_actor_does_not_borrow_booster_host() {
        let (announce, booster) = snowflake_announce_fixture();
        let st = materialize_announce(&announce, Some(&booster), None, &HashMap::new());
        let inner = &st["reblog"]["account"];
        assert_eq!(st["account"]["acct"], "anhedonie@chaosfem.tw");
        assert_eq!(st["account"]["display_name"], "merzbow and chill");
        assert_eq!(inner["acct"], "girlcock.club");
        assert_eq!(inner["display_name"], "girlcock.club");
        assert_eq!(inner["username"], "user");
        assert_eq!(
            inner["uri"],
            "https://girlcock.club/ap/users/116852566102382097"
        );
        assert!(!inner["acct"].as_str().unwrap_or("").contains("chaosfem"));
        assert!(!inner["display_name"].as_str().unwrap_or("").chars().all(|c| c.is_ascii_digit()));
    }

    #[test]
    fn resolved_numeric_actor_uses_preferred_username() {
        let (announce, booster) = snowflake_announce_fixture();
        let mut actors = HashMap::new();
        actors.insert(
            announce.target_actor.clone(),
            ActorRow {
                actor_id: announce.target_actor.clone(),
                username: "anarchautistic".into(),
                display_name: "smoking".into(),
                host: "chaosfem.tw".into(),
                icon: "https://cdn.example/author.webp".into(),
                emojis: serde_json::Value::Array(Vec::new()),
                bot: false,
            },
        );
        let st = materialize_announce(&announce, Some(&booster), None, &actors);
        let inner = &st["reblog"]["account"];
        assert_eq!(inner["username"], "anarchautistic");
        assert_eq!(inner["display_name"], "smoking");
        assert_eq!(inner["acct"], "anarchautistic@girlcock.club");
    }

    #[test]
    fn older_pages_load_the_boosted_author_too() {
        // An older Home page used to load only the booster, so the boosted
        // author painted as the bare host + default avatar.
        let (announce, _booster) = snowflake_announce_fixture();
        let mut create = announce.clone();
        create.event_type = "Create".into();
        create.actor_id = "https://mastodon.social/ap/users/115000000000000001/".into();
        create.target_actor = String::new();
        let rb = BoostRow {
            id: 1,
            owner_user_id: 1,
            owner_actor_id: "https://mkultra.monster/users/cmdr_nova".into(),
            status_id: "s1".into(),
            boost_status_id: String::new(),
            object_id: "https://example.social/notes/1/".into(),
            target_actor: "https://example.social/users/alice".into(),
            announce_activity_id: String::new(),
            created_at: String::new(),
        };
        let ids = timeline_actor_ids([&announce].into_iter(), [&rb].into_iter(), [&create].into_iter());
        assert!(ids.contains(&announce.actor_id.trim_end_matches('/').to_string()));
        assert!(ids.contains(&announce.target_actor.trim_end_matches('/').to_string()));
        assert!(ids.contains(&"https://mastodon.social/ap/users/115000000000000001".to_string()));
        assert!(ids.contains(&"https://example.social/users/alice".to_string()));
        assert!(ids.contains(&"https://mkultra.monster/users/cmdr_nova".to_string()));
        let oids = announce_object_ids([&announce].into_iter(), [&rb].into_iter());
        assert!(oids.contains(&"https://example.social/notes/1".to_string()), "local reblog rows need their Create too");
        assert_eq!(announce_object_ids([&announce, &announce].into_iter(), std::iter::empty()).len(), 1);
    }

    #[test]
    fn label_fetch_is_only_for_placeholder_handles() {
        assert!(actor_needs_label_fetch(
            "https://girlcock.club/ap/users/116852566102382097",
            None
        ));
        assert!(!actor_needs_label_fetch(
            "https://robot.villas/users/the_standard",
            None
        ));
        assert!(!actor_needs_label_fetch(
            "https://chaosfem.tw/ap/users/115588256704766337",
            Some("anhedonie")
        ));
        assert!(actor_needs_label_fetch(
            "https://girlcock.club/ap/users/116852566102382097",
            Some("116852566102382097")
        ));
        assert!(!actor_needs_label_fetch(
            "https://mkultra.monster/users/cmdr_nova",
            None
        ));
    }

    #[test]
    fn stored_snowflake_username_stays_off_the_card() {
        let actor = ActorRow {
            actor_id: "https://girlcock.club/ap/users/116852566102382097".into(),
            username: "116852566102382097".into(),
            display_name: "116852566102382097".into(),
            host: "girlcock.club".into(),
            icon: String::new(),
            emojis: serde_json::Value::Array(Vec::new()),
            bot: false,
        };
        let account = actor_to_account(&actor);
        assert_eq!(account["acct"], "girlcock.club");
        assert_eq!(account["display_name"], "girlcock.club");
        assert_eq!(account["username"], "user");
        assert_eq!(account["uri"], actor.actor_id);
    }

    #[test]
    fn self_quote_with_numeric_mastodon_ids_uses_the_quoting_account() {
        // Mastodon 4.5 numeric ids: /ap/users/<id>/statuses/<id>, no name in the URL.
        let target = "https://mcr.wtf/ap/users/117424487307797727/statuses/117684661768878265";
        let candidates = quote_author_candidates(target);
        assert_eq!(candidates, vec!["https://mcr.wtf/ap/users/117424487307797727".to_string()]);
        let inner = json!({
            "account": {"uri": "https://mcr.wtf/ap/users/117424487307797727", "acct": "GMP@mcr.wtf", "display_name": "GMP"},
            "quote": {"quoted_status": {"source": "quote-summary", "uri": target, "account": {"acct": "quoted"}}}
        });
        assert!(quoted_author_is_anonymous(&inner));
        assert_eq!(self_quote_author(&inner, &candidates).unwrap()["display_name"], "GMP");
        let other = json!({"account": {"uri": "https://mcr.wtf/ap/users/1"}});
        assert!(self_quote_author(&other, &candidates).is_none());
    }

    #[test]
    fn anonymous_quote_author_comes_from_the_status_url() {
        let wafrn = "https://friki.test/ap/users/117375/statuses/117540";
        assert_eq!(quote_author_candidates(wafrn), vec!["https://friki.test/ap/users/117375".to_string()]);
        assert_eq!(
            quote_author_candidates("https://masto.test/@alice/123"),
            vec!["https://masto.test/users/alice".to_string(), "https://masto.test/@alice".to_string()]
        );
        assert_eq!(
            quote_author_candidates("https://masto.test/users/alice/statuses/1"),
            vec!["https://masto.test/users/alice".to_string()]
        );
        assert!(quote_author_candidates("https://misskey.test/notes/abc").is_empty());

        // Numeric actor ids have no name in the URL: show the host, never @quoted.
        let numeric = quote_author_from_url(wafrn).unwrap();
        assert_eq!(numeric["acct"], "friki.test");
        assert_eq!(numeric["url"], "https://friki.test/ap/users/117375");
        let named = quote_author_from_url("https://masto.test/@alice/123").unwrap();
        assert_eq!(named["acct"], "alice@masto.test");
        assert_eq!(named["display_name"], "alice");

        let (_, stub) = split_quote_summary(&format!("oi\n\nRE: {wafrn}\n\n↪ QT: so it's not only me"));
        let st = json!({"quote": {"state": "accepted", "quoted_status": stub.unwrap()}});
        assert!(quoted_author_is_anonymous(&st));
        let named_st = json!({"quote": {"quoted_status": {"source": "quote-summary", "account": {"acct": "alice@masto.test"}}}});
        assert!(!quoted_author_is_anonymous(&named_st));
    }

    #[test]
    fn wafrn_self_quote_drops_mid_body_re_line_and_reuses_outer_author() {
        // Wafrn writes "RE: <url>" inside the body, between text and tags.
        let target = "https://app.wafrn.net/fediverse/post/01a18f23-540b-71e9-a425-aef26add8a60";
        let summary = format!(
            "I SAVED AMERICA\nRE: {target}\n #RARE\n\n↪ QT @brinazarski@app.wafrn.net: i voted early\n#america"
        );
        let (commentary, quote) = split_quote_summary(&summary);
        assert_eq!(commentary, "I SAVED AMERICA\n#RARE");
        let quote = quote.expect("quote preview");
        assert_eq!(quote["url"], target);
        assert_eq!(quote["account"]["acct"], "brinazarski@app.wafrn.net");

        // Same line as the tags: only the RE: token goes.
        let (commentary, _) = split_quote_summary(&format!(
            "hi\n\nRE: {target} #RARE\n\n↪ QT @a@app.wafrn.net: x"
        ));
        assert_eq!(commentary, "hi\n\n#RARE");

        let mut st = json!({
            "account": {"acct": "BrinAzarski@app.wafrn.net", "display_name": "bryn", "avatar": "https://media.test/bryn.webp"},
            "quote": {"state": "accepted", "quoted_status": quote.clone()},
            "vaak_quote_preview": quote,
        });
        let acct = named_stub_quote_acct(&st).expect("stub author");
        assert!(account_acct_matches(&st["account"], &acct));
        let outer = st["account"].clone();
        set_quote_author(&mut st, outer);
        assert_eq!(st["quote"]["quoted_status"]["account"]["display_name"], "bryn");
        assert_eq!(st["vaak_quote_preview"]["account"]["avatar"], "https://media.test/bryn.webp");
        // Resolved now: a real avatar means no second lookup.
        assert!(named_stub_quote_acct(&st).is_none());
        // Someone else quoting bryn does not borrow the quoter's account.
        assert!(!account_acct_matches(&json!({"acct": "other@app.wafrn.net"}), &acct));
    }

    #[test]
    fn quote_summary_supports_re_permalink_fallback() {
        let (commentary, quote) = split_quote_summary(
            "A reply\nRE: https://example.test/@alice/9",
        );
        assert_eq!(commentary, "A reply");
        assert_eq!(quote.expect("quote preview")["url"], "https://example.test/@alice/9");
    }

    #[test]
    fn cached_actor_emoji_metadata_matches_mastodon_shape() {
        let profile = serde_json::json!({
            "tag": [
                {"type":"Emoji", "name":":spark:", "icon":{"url":"https://cdn.example/spark.png"}},
                {"type":"Emoji", "name":"spark", "icon":{"url":"https://cdn.example/spark.png"}},
                {"type":"Hashtag", "name":"#ignored"},
                {"type":"Emoji", "name":":insecure:", "icon":{"url":"http://cdn.example/nope.png"}}
            ]
        });
        let emojis = actor_emojis(&profile);
        assert_eq!(emojis.as_array().map(Vec::len), Some(1));
        assert_eq!(emojis[0]["shortcode"], "spark");
        assert_eq!(emojis[0]["static_url"], "https://cdn.example/spark.png");
    }

    fn sample_bsky_row(text: &str, embed_json: &str) -> BskyRow {
        BskyRow {
            uri: "at://did:plc:76q57jzidgkngaubnawq727j/app.bsky.feed.post/3mxi5vdigg22q".into(),
            author_did: "did:plc:76q57jzidgkngaubnawq727j".into(),
            author_handle: "rosalei.bsky.social".into(),
            author_display: "Carrie Leilani".into(),
            author_avatar: String::new(),
            indexed_at: "2026-10-09T22:40:00Z".into(),
            published_at: "2026-10-09T22:40:00Z".into(),
            text: text.into(),
            embed_json: embed_json.into(),
            raw_json: "{}".into(),
            like_count: 0,
            repost_count: 0,
            reply_count: 0,
        }
    }

    #[test]
    fn bsky_record_view_quote_is_not_a_standalone_post() {
        let embed = r#"{
            "$type":"app.bsky.embed.record#view",
            "record":{
                "uri":"at://did:plc:rtsipa7hvj4bw6a3d4itlqoo/app.bsky.feed.post/3mxi5djeiqs2g",
                "author":{"did":"did:plc:rtsipa7hvj4bw6a3d4itlqoo","handle":"augmented3.bsky.social","displayName":"Augmented"},
                "value":{"$type":"app.bsky.feed.post","text":"Wisdom, rectitude are concepts that hold."}
            }
        }"#;
        let status = materialize_bsky(&sample_bsky_row(
            "I can understand the concept of dynamic opposition.",
            embed,
        ));
        let quoted = status["quote"]["quoted_status"]["content"]
            .as_str()
            .unwrap_or("");
        assert!(quoted.contains("Wisdom, rectitude"));
        assert!(status["vaak_quote_preview"]["content"]
            .as_str()
            .unwrap_or("")
            .contains("Wisdom, rectitude"));
        assert_eq!(
            status["quote"]["quoted_status"]["account"]["acct"],
            "augmented3.bsky.social"
        );
        assert!(status.get("card").map(|v| v.is_null()).unwrap_or(false));
    }

    #[test]
    fn bsky_starter_pack_embed_is_not_a_quote() {
        let embed = r#"{
            "$type":"app.bsky.embed.record#view",
            "record":{
                "$type":"app.bsky.graph.starterpack#view",
                "uri":"at://did:plc:x/app.bsky.graph.starterpack/abc",
                "name":"Pack"
            }
        }"#;
        let status = materialize_bsky(&sample_bsky_row("", embed));
        assert!(status.get("quote").map(|v| v.is_null()).unwrap_or(false));
        assert!(status.get("vaak_quote_preview").is_none());
        assert_eq!(status["card"]["vaak_collection_kind"], "starter_pack");
    }

    #[test]
    fn same_youtube_with_tracking_params_shares_one_home_token() {
        let author = "did:plc:76q57jzidgkngaubnawq727j";
        let a = bsky_external_repeat_token(
            author,
            "https://www.youtube.com/watch?v=7t1U1fcEODc&is=abc",
        )
        .expect("first url");
        let b = bsky_external_repeat_token(
            author,
            "https://youtube.com/watch?v=7t1U1fcEODc&si=zzz&feature=share",
        )
        .expect("second url");
        assert_eq!(a, b);
        let other = bsky_external_repeat_token(
            author,
            "https://www.youtube.com/watch?v=JyECrGp-Sw8",
        )
        .expect("different video");
        assert_ne!(a, other);
        let quote = r#"{"$type":"app.bsky.embed.record#view","record":{"uri":"at://did:plc:q/app.bsky.feed.post/x","author":{"handle":"q.bsky.social"},"value":{"$type":"app.bsky.feed.post","text":"quoted","embed":{"external":{"uri":"https://www.youtube.com/watch?v=7t1U1fcEODc"}}}}}"#;
        assert!(bsky_external_repeat_token(author, quote).is_none());
        let with_media = r#"{"$type":"app.bsky.embed.recordWithMedia#view","media":{"$type":"app.bsky.embed.external#view","external":{"uri":"https://www.youtube.com/watch?v=7t1U1fcEODc&is=1"}},"record":{"uri":"at://did:plc:q/app.bsky.feed.post/x","author":{"handle":"q.bsky.social"},"value":{"$type":"app.bsky.feed.post","text":"quoted"}}}"#;
        assert_eq!(
            bsky_external_repeat_token(author, with_media).as_deref(),
            Some(a.as_str())
        );
    }

    #[test]
    fn bsky_empty_record_gets_permalink_card_and_reply_parent() {
        let row = BskyRow {
            uri: "at://did:plc:child/app.bsky.feed.post/rkey".into(),
            author_did: "did:plc:child".into(),
            author_handle: "child.example".into(),
            author_display: "Child".into(),
            author_avatar: String::new(),
            indexed_at: "2026-10-06T01:00:00Z".into(),
            published_at: "2026-10-06T01:00:00Z".into(),
            text: String::new(),
            embed_json: String::new(),
            raw_json: r#"{"record":{"text":"","reply":{"parent":{"uri":"at://did:plc:parent/app.bsky.feed.post/parent"}}}}"#.into(),
            like_count: 0,
            repost_count: 0,
            reply_count: 0,
        };
        let status = materialize_bsky(&row);
        assert_eq!(status["vaak_in_reply_to_url"], "at://did:plc:parent/app.bsky.feed.post/parent");
        assert_eq!(status["card"]["title"], "Bluesky post");
        assert!(status["card"]["url"].as_str().unwrap_or("").contains("bsky.app/profile/child.example/post/rkey"));
    }

    #[test]
    fn hydrated_boost_is_hidden_when_underlying_actor_is_blocked() {
        let mut hidden = crate::hidden::HiddenSets::default();
        hidden.instance_blocked_actors.insert("https://blocked.example/users/x".into());
        let status = json!({
            "account": {"uri": "https://booster.example/users/y"},
            "reblog": {"account": {"uri": "https://blocked.example/users/x"}}
        });
        assert!(crate::hidden::status_hidden(&status, &hidden));
    }
}

#[cfg(test)]
mod privacy_regressions {
 use super::*;
 #[test]
 fn quoted_blocked_author_should_be_hidden() {
  let mut hidden=crate::hidden::HiddenSets::default();
  hidden.user_blocked_actors.insert("https://bsky.app/profile/blocked.bsky.social".into());
  let status=json!({"account":{"uri":"https://bsky.app/profile/friend.bsky.social"},"quote":{"quoted_status":{"account":{"uri":"https://bsky.app/profile/blocked.bsky.social"},"content":"blocked author content"}}});
  assert!(crate::hidden::status_hidden(&status,&hidden), "Blocked author remains visible inside quote");
 }
 #[test]
 fn quoted_porn_label_should_mark_nested_status_sensitive() {
  let embed=json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewRecord","uri":"at://did:plc:test/app.bsky.feed.post/x","author":{"did":"did:plc:test","handle":"example.bsky.social"},"value":{"$type":"app.bsky.feed.post","text":"labelled quote"},"labels":[{"val":"porn"}],"embeds":[{"$type":"app.bsky.embed.images#view","images":[{"fullsize":"https://cdn.example/explicit.jpg","thumb":"https://cdn.example/thumb.jpg","alt":""}]}]}});
  let quoted=bsky_quote_status_from_embed(&embed.to_string()).expect("quote parsed");
  assert_eq!(quoted["media_attachments"].as_array().unwrap().len(),1);
  assert_eq!(quoted["sensitive"],json!(true),"Quoted porn label lost; media is rendered without CW gate");
  let mut self_labelled = embed.clone();
  self_labelled["record"]["labels"] = json!([]);
  self_labelled["record"]["value"]["labels"] = json!({"$type":"com.atproto.label.defs#selfLabels", "values":[{"val":"porn"}]});
  assert_eq!(bsky_quote_status_from_embed(&self_labelled.to_string()).unwrap()["sensitive"], json!(true));
 }
}

fn home_logical_matches_algorithm(logical: &str, enabled: bool) -> bool {
    logical.contains(if enabled { "_aon_" } else { "_aoff_" })
}

/// Accept only Bluesky actor/post URL namespaces, never a bare display handle.
fn linked_bsky_ref(raw: &str) -> Option<String> {
    let tail = raw.strip_prefix("https://bsky.app/profile/")
        .or_else(|| raw.strip_prefix("https://bsky.brid.gy/ap/"))
        .or_else(|| raw.strip_prefix("at://"))?;
    let reference = tail.split(['/', '?', '#']).next().unwrap_or("");
    if reference.is_empty() { None } else { Some(reference.to_ascii_lowercase()) }
}

fn account_local_key(value: &Value, aliases: &HashMap<String, String>) -> Option<String> {
    let account = value.get("account")?;
    for field in ["uri", "url"] {
        if let Some(raw) = account.get(field).and_then(Value::as_str) {
            if let Some(key) = local_username_from_url(raw) { return Some(key); }
            if let Some(key) = linked_bsky_ref(raw).and_then(|r| aliases.get(&r)) { return Some(key.clone()); }
        }
    }
    None
}

fn refresh_account_tree(value: &mut Value, profiles: &HashMap<String, LocalProfile>, aliases: &HashMap<String, String>, depth: usize) {
    if depth > 12 { return; }
    if let Some(key) = account_local_key(value, aliases) {
        // Do not manufacture default identity when a local profile is absent.
        if profiles.contains_key(&key) {
            let actor = format!("{LOCAL_ACTOR_PREFIX}{key}");
            let fresh = local_account_from_profile(&actor, &key, profiles);
            if let Some(account) = value.get_mut("account") {
                let local = ["uri", "url"].iter().any(|f| account.get(*f).and_then(Value::as_str).and_then(local_username_from_url).is_some());
                // Linked Bluesky copies keep their account/status IDs, handles and URLs.
                let fields: &[&str] = if local { &["acct", "username", "display_name", "avatar", "avatar_static", "bot", "discoverable", "indexable"] }
                    else { &["display_name", "avatar", "avatar_static"] };
                for field in fields { if let Some(v) = fresh.get(*field) { account[*field] = v.clone(); } }
            }
        }
    }
    match value {
        Value::Object(obj) => { for child in obj.values_mut() { refresh_account_tree(child, profiles, aliases, depth+1); } }
        Value::Array(items) => { for child in items { refresh_account_tree(child, profiles, aliases, depth+1); } }
        _ => {}
    }
}

/// Repair saved local identity, including verified connected Bluesky accounts.
pub(crate) async fn refresh_local_accounts(db: &Client, values: &mut [Value]) -> Result<()> {
    fn keys(value: &Value, local: &mut Vec<String>, bsky: &mut Vec<String>, depth: usize) {
        if depth > 12 { return; }
        if let Some(account) = value.get("account") {
            for field in ["uri", "url"] {
                if let Some(raw) = account.get(field).and_then(Value::as_str) {
                    if let Some(key) = local_username_from_url(raw) { local.push(key); }
                    if let Some(reference) = linked_bsky_ref(raw) { bsky.push(reference); }
                }
            }
        }
        match value {
            Value::Object(obj) => { for child in obj.values() { keys(child, local, bsky, depth+1); } }
            Value::Array(items) => { for child in items { keys(child, local, bsky, depth+1); } }
            _ => {}
        }
    }
    let mut local_keys = Vec::new();
    let mut bsky_refs = Vec::new();
    for value in values.iter() { keys(value, &mut local_keys, &mut bsky_refs, 0); }
    bsky_refs.sort(); bsky_refs.dedup();
    let mut aliases = HashMap::new();
    if !bsky_refs.is_empty() {
        let rows = db.query(
            "SELECT lower(u.actor_key), lower(s.handle), lower(s.did)
             FROM bsky_sessions s JOIN ap_users u ON u.id = s.owner_user_id
             WHERE u.disabled_at IS NULL AND (lower(s.handle) = ANY($1) OR lower(s.did) = ANY($1))",
            &[&bsky_refs],
        ).await.context("resolve connected Bluesky account avatars")?;
        for row in rows {
            let key: String = row.get(0);
            local_keys.push(key.clone());
            for idx in [1, 2] { let reference: String = row.get(idx); if !reference.is_empty() { aliases.insert(reference, key.clone()); } }
        }
    }
    let profiles = fetch_local_profiles_map(db, &local_keys).await?;
    for value in values { refresh_account_tree(value, &profiles, &aliases, 0); }
    Ok(())
}

#[cfg(test)]
mod settings_regression_tests {
    use super::*;
    #[test]
    fn connected_bluesky_quote_uses_local_avatar_without_rewriting_identity() {
        let profiles = HashMap::from([("alice".into(), LocalProfile { display_name:"Alice".into(), icon_url:"https://example.test/local.webp".into(), vanity_verified:false, automated:false, discoverable:true, indexable:true })]);
        let aliases = HashMap::from([("alice.bsky.test".into(), "alice".into()), ("did:plc:alice".into(), "alice".into())]);
        let mut notification = json!({"account":{"url":"https://bsky.app/profile/stranger.test","avatar":"https://example.test/remote.webp"}, "status":{"quote":{"quoted_status":{"uri":"https://bsky.app/profile/alice.bsky.test/post/abc", "account":{"url":"https://bsky.app/profile/alice.bsky.test","acct":"alice.bsky.test","id":"bsky:alice"}}}}});
        refresh_account_tree(&mut notification, &profiles, &aliases, 0);
        let quoted = &notification["status"]["quote"]["quoted_status"];
        assert_eq!(quoted["account"]["avatar"], "https://example.test/local.webp");
        assert_eq!(quoted["account"]["avatar_static"], "https://example.test/local.webp");
        assert_eq!(quoted["account"]["acct"], "alice.bsky.test");
        assert_eq!(quoted["account"]["id"], "bsky:alice");
        assert_eq!(quoted["uri"], "https://bsky.app/profile/alice.bsky.test/post/abc");
        assert_eq!(notification["account"]["avatar"], "https://example.test/remote.webp");
        let mut did_quote = json!({"account":{"uri":"https://bsky.app/profile/did:plc:alice","url":"https://example.test/profile"}});
        refresh_account_tree(&mut did_quote, &profiles, &aliases, 0);
        assert_eq!(did_quote["account"]["avatar"], "https://example.test/local.webp");
        assert_eq!(linked_bsky_ref("https://bsky.app.evil.test/profile/alice.bsky.test"), None);
        assert_eq!(linked_bsky_ref("https://evil.test/alice.bsky.test"), None);
        let mut unlinked = json!({"account":{"url":"https://bsky.app/profile/other.test","acct":"alice.bsky.test"}});
        refresh_account_tree(&mut unlinked, &profiles, &aliases, 0);
        assert!(unlinked["account"].get("avatar").is_none());
    }
    #[test]
    fn blocked_bluesky_quote_never_paints_the_did_as_its_author() {
        let did = "did:plc:d363uy4ngyyc7ofy4jtvgsgb";
        let uri = "at://did:plc:d363uy4ngyyc7ofy4jtvgsgb/app.bsky.feed.post/3mznm6hj6pk2c";
        let known = HashMap::from([(did.to_string(), BskyAuthorCard { handle: "tachi.bsky.social".into(),
            display: "tachi".into(), avatar: "https://cdn.bsky.app/img/avatar/plain/x@jpeg".into(), from_profile: true })]);
        // Live AppView shape (thin-media warm stores it as is).
        let live = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewBlocked",
            "uri":uri,"blocked":true,"author":{"did":did}}});
        // What older PHP compact caches stored for the same view.
        let hollow = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewRecord",
            "uri":uri,"cid":"","author":{"did":did,"handle":"","displayName":"","avatar":""},
            "value":{"$type":"app.bsky.feed.post","text":"","createdAt":""}}});
        for (embed, text) in [(live, "Quoted post is blocked"), (hollow, "Quoted post unavailable")] {
            assert!(quoted_embed_author_did(&embed.to_string()).is_none());
            assert!(fill_quoted_embed_author(&embed.to_string(), &known).is_none());
            let quoted = bsky_quote_status_from_embed(&embed.to_string()).expect("quote");
            assert_eq!(quoted["account"]["acct"], "");
            assert_eq!(quoted["account"]["display_name"], "Unavailable");
            assert!(quoted["content"].as_str().unwrap().contains(text));
            assert!(!quoted.to_string().contains("\"acct\":\"did:"));
        }
        // A real quote with text but no timestamp is not hollow.
        let real = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewRecord",
            "uri":uri,"author":{"did":did},"value":{"$type":"app.bsky.feed.post","text":"hi"}}});
        assert_eq!(quoted_embed_author_did(&real.to_string()).as_deref(), Some(did));
    }
    #[test]
    fn quoted_bluesky_author_uses_best_known_profile() {
        let did = "did:plc:quoted";
        let profile = BskyAuthorCard { handle: "pat.bsky.social".into(), display: "Pat".into(),
            avatar: "https://cdn.bsky.app/img/avatar/plain/did:plc:quoted/new@jpeg".into(), from_profile: true };
        let known = HashMap::from([(did.to_string(), profile)]);
        // Thin quote: no author at all, DID only in the at:// URI.
        let thin = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewRecord",
            "uri":"at://did:plc:quoted/app.bsky.feed.post/3q","value":{"$type":"app.bsky.feed.post","text":"hi"}}});
        assert_eq!(quoted_embed_author_did(&thin.to_string()).as_deref(), Some(did));
        let patched = fill_quoted_embed_author(&thin.to_string(), &known).expect("filled");
        let quoted = bsky_quote_status_from_embed(&patched).expect("quote");
        assert_eq!(quoted["account"]["display_name"], "Pat");
        assert_eq!(quoted["account"]["acct"], "pat.bsky.social");
        assert_eq!(quoted["account"]["avatar"], "https://cdn.bsky.app/img/avatar/plain/did:plc:quoted/new@jpeg");
        // Stale snapshot inside recordWithMedia: the profile cache wins.
        let stale = json!({"$type":"app.bsky.embed.recordWithMedia#view","media":{},"record":{"record":{
            "$type":"app.bsky.embed.record#viewRecord","uri":"at://did:plc:quoted/app.bsky.feed.post/3q",
            "author":{"did":did,"handle":"pat.bsky.social","displayName":"Old","avatar":"https://cdn.bsky.app/img/avatar/plain/did:plc:quoted/old@jpeg"},
            "value":{"$type":"app.bsky.feed.post","text":"hi"}}}});
        let patched: Value = serde_json::from_str(&fill_quoted_embed_author(&stale.to_string(), &known).expect("refreshed")).unwrap();
        assert_eq!(patched["record"]["record"]["author"]["displayName"], "Pat");
        assert_eq!(patched["record"]["record"]["author"]["avatar"], "https://cdn.bsky.app/img/avatar/plain/did:plc:quoted/new@jpeg");
        // Already current: no rewrite.
        assert!(fill_quoted_embed_author(&patched.to_string(), &known).is_none());
        // A stored-post fallback only fills gaps; it never overrides the embed.
        let weak = HashMap::from([(did.to_string(), BskyAuthorCard { handle: "pat.bsky.social".into(), display: "Older".into(),
            avatar: "https://cdn.bsky.app/img/avatar/plain/did:plc:quoted/x@jpeg".into(), from_profile: false })]);
        assert!(fill_quoted_embed_author(&patched.to_string(), &weak).is_none());
        // Lists, feeds and unavailable records are left alone.
        let gone = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.embed.record#viewNotFound","uri":"at://did:plc:quoted/app.bsky.feed.post/3q"}});
        assert!(fill_quoted_embed_author(&gone.to_string(), &known).is_none());
        let list = json!({"$type":"app.bsky.embed.record#view","record":{"$type":"app.bsky.graph.defs#listView","uri":"at://did:plc:quoted/app.bsky.graph.list/l"}});
        assert!(fill_quoted_embed_author(&list.to_string(), &known).is_none());
    }
    #[test]
    fn ranked_algorithm_modes_do_not_cross() {
        assert!(!home_logical_matches_algorithm("v9_home_u1_aon_abc", false));
        assert!(home_logical_matches_algorithm("v9_home_u1_aoff_abc", false));
        assert!(!home_logical_matches_algorithm("v9_home_u1_aoff_abc", true));
        assert!(!home_logical_matches_algorithm("v9_local_u1_ana_abc", true));
    }
    #[test]
    fn local_quote_account_uses_saved_identity_and_preferences() {
        let profiles = HashMap::from([("alice".into(), LocalProfile { display_name:"Alice".into(), icon_url:"https://example.test/avatar.png".into(), vanity_verified:true, automated:true, discoverable:false, indexable:false })]);
        let account = local_account_from_profile("https://mkultra.monster/users/alice", "alice", &profiles);
        assert_eq!(account["acct"], "alice");
        assert_eq!(account["avatar"], "https://example.test/avatar.png");
        assert_eq!(account["display_name"], "Alice ✓ 🤖");
        assert_eq!(account["bot"], true);
        assert_eq!(account["discoverable"], false);
        assert_eq!(account["indexable"], false);
    }
}

/// One fixture per post shape, built by the real Home / Local / Federated
/// builders and painted by the shared lean painter. Each case must parse as a
/// `vaak_types::TimelineStatus` with no contract violations and paint the
/// feature, so a builder that drops media, a poll or a quote fails here.
#[cfg(test)]
mod timeline_contract {
    use super::*;

    fn bsky_row(text: &str, embed: Value) -> BskyRow {
        BskyRow {
            uri: "at://did:plc:author/app.bsky.feed.post/3contract".into(),
            author_did: "did:plc:author".into(),
            author_handle: "author.bsky.social".into(),
            author_display: "Author".into(),
            author_avatar: String::new(),
            indexed_at: "2026-10-19T05:00:00Z".into(),
            published_at: "2026-10-19T05:00:00Z".into(),
            text: text.into(),
            embed_json: embed.to_string(),
            raw_json: json!({"uri": "at://did:plc:author/app.bsky.feed.post/3contract", "record": {"text": text}}).to_string(),
            like_count: 0,
            repost_count: 0,
            reply_count: 0,
        }
    }

    fn checked(st: &Value) -> vaak_types::TimelineStatus {
        let typed = vaak_types::TimelineStatus::from_value(st).unwrap_or_else(|e| panic!("not a TimelineStatus: {e}\n{st:#}"));
        let bad = typed.contract_violations();
        assert!(bad.is_empty(), "contract violations: {bad:?}");
        typed
    }

    fn img(name: &str) -> Value {
        json!({"thumb": format!("https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:author/{name}@jpeg"),
               "fullsize": format!("https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:author/{name}@jpeg"), "alt": ""})
    }

    fn quoted_view(media: Value) -> Value {
        json!({"$type": "app.bsky.embed.record#viewRecord", "uri": "at://did:plc:quoted/app.bsky.feed.post/3q",
               "cid": "c", "author": {"did": "did:plc:quoted", "handle": "quoted.bsky.social"},
               "value": {"$type": "app.bsky.feed.post", "text": "quoted words"}, "embeds": [media]})
    }

    #[test]
    fn bluesky_images_paint_on_the_card() {
        let st = materialize_bsky(&bsky_row("look #TransRights", json!({"$type": "app.bsky.embed.images#view", "images": [img("bafkreione")], "vaak_synth": true})));
        assert_eq!(checked(&st).media_attachments.len(), 1);
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        assert!(html.contains("feed_fullsize/plain/did:plc:author/bafkreione@jpeg"), "{html}");
    }

    #[test]
    fn bluesky_media_only_post_is_not_an_open_on_bluesky_card() {
        let st = materialize_bsky(&bsky_row("", json!({"$type": "app.bsky.embed.images#view", "images": [img("bafkreitwo")]})));
        let typed = checked(&st);
        assert_eq!(typed.media_attachments.len(), 1);
        assert!(typed.card.is_none(), "media-only post fell back to a link card: {:?}", typed.card);
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        assert!(!html.contains("Open this post on Bluesky"), "{html}");
    }

    #[test]
    fn bluesky_video_and_link_card_paint() {
        let video = materialize_bsky(&bsky_row("clip", json!({"$type": "app.bsky.embed.video#view",
            "playlist": "https://video.bsky.app/watch/did%3Aplc%3Aauthor/bafkreivid/playlist.m3u8",
            "thumbnail": "https://video.bsky.app/watch/did%3Aplc%3Aauthor/bafkreivid/thumbnail.jpg"})));
        assert_eq!(checked(&video).media_attachments[0].kind, "video");
        let link = materialize_bsky(&bsky_row("read", json!({"$type": "app.bsky.embed.external#view",
            "external": {"uri": "https://example.com/a", "title": "A", "description": "d", "thumb": ""}})));
        assert_eq!(checked(&link).card.as_ref().map(|c| c.url.as_str()), Some("https://example.com/a"));
    }

    #[test]
    fn bluesky_klipy_and_tenor_gifs_paint_playable_media() {
        let klipy = materialize_bsky(&bsky_row("Enjoy this beautiful day!!!", json!({"$type": "app.bsky.embed.external#view",
            "external": {"uri": "https://static.klipy.com/ii/c3a1/25/8c/iZITSvkQ.gif?hh=480&ww=480&mp4=TqZsKsUP&webm=7sIjx",
                "title": "Pudgy Penguin", "description": "", "thumb": "https://cdn.bsky.app/img/feed_thumbnail/plain/did:plc:x/bafkreithumb@jpeg"}})));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&klipy, "home", "");
        assert!(html.contains("src=\"https://static.klipy.com/ii/c3a1/25/8c/TqZsKsUP.mp4\""), "{html}");
        assert!(!html.contains("iZITSvkQ.gif?hh"), "GIF fed to <video>: {html}");
        let tenor = materialize_bsky(&bsky_row("gif", json!({"$type": "app.bsky.embed.external#view",
            "external": {"uri": "https://media.tenor.com/abcAAAAC/dance.gif?hh=200&ww=200", "title": "Dance", "description": "", "thumb": ""}})));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&tenor, "home", "");
        assert!(!html.contains("<video"), "GIF painted as video: {html}");
        assert!(html.contains("<img src=\"https://media.tenor.com/abcAAAAC/dance.gif"), "{html}");
    }

    #[test]
    fn bluesky_klipy_gif_without_thumb_paints_first_frame() {
        let st = materialize_bsky(&bsky_row("gif", json!({"$type": "app.bsky.embed.external#view",
            "external": {"uri": "https://static.klipy.com/ii/c3a1/25/8c/iZITSvkQ.gif?hh=480&ww=480&mp4=TqZsKsUP", "title": "GIF", "description": ""}})));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        assert!(html.contains("src=\"https://static.klipy.com/ii/c3a1/25/8c/TqZsKsUP.mp4#t=0.001\""), "{html}");
        assert!(!html.contains("poster="), "{html}");
    }

    #[test]
    fn bluesky_quote_keeps_its_media_inside_the_quote() {
        let st = materialize_bsky(&bsky_row("this", json!({"$type": "app.bsky.embed.record#view",
            "record": quoted_view(json!({"$type": "app.bsky.embed.images#view", "images": [img("bafkreiquoted")]}))})));
        let typed = checked(&st);
        assert!(typed.media_attachments.is_empty(), "quoted media hoisted onto the outer post");
        let quoted = typed.quote.and_then(|q| q.quoted_status).expect("quote painted");
        assert_eq!(quoted.media_attachments.len(), 1);
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        let quote_at = html.find("quote-block").expect("quote block");
        let media_at = html.find("bafkreiquoted").expect("quoted media painted");
        assert!(media_at > quote_at, "quoted media painted outside the quote");
    }

    #[test]
    fn bluesky_quote_not_cached_yet_paints_pending_open_link() {
        // Jetstream row: the quoted post was not in bsky_posts at ingest, so the
        // synth embed has no record. The quote must not vanish from the card.
        let quoted = "at://did:plc:quoted/app.bsky.feed.post/3qpending";
        for record_embed in [
            json!({"$type": "app.bsky.embed.record", "record": {"uri": quoted, "cid": "c"}}),
            json!({"$type": "app.bsky.embed.recordWithMedia", "media": {"$type": "app.bsky.embed.images", "images": []},
                   "record": {"$type": "app.bsky.embed.record", "record": {"uri": quoted, "cid": "c"}}}),
        ] {
            let mut row = bsky_row("Nah, these are the folks", json!({"$type": "app.bsky.embed.record#view", "vaak_synth": true}));
            row.raw_json = json!({"uri": row.uri, "record": {"text": "Nah, these are the folks", "embed": record_embed}}).to_string();
            let st = materialize_bsky(&row);
            checked(&st);
            assert_eq!(st["quote_url"], json!("https://bsky.app/profile/did:plc:quoted/post/3qpending"), "{st:#}");
            assert_eq!(st["quote"]["state"], json!("pending"));
            let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
            assert!(html.contains("Quoted post (not cached yet)"), "{html}");
            assert!(html.contains("view=status") && html.contains("3qpending"), "{html}");
        }
        // A list / feed generator embed is not a quoted post.
        let mut row = bsky_row("my list", json!({"$type": "app.bsky.embed.record#view", "vaak_synth": true}));
        row.raw_json = json!({"uri": row.uri, "record": {"text": "my list", "embed": {"$type": "app.bsky.embed.record",
            "record": {"uri": "at://did:plc:quoted/app.bsky.graph.list/l", "cid": "c"}}}}).to_string();
        assert!(materialize_bsky(&row).get("quote").is_none_or(Value::is_null));
    }

    #[test]
    fn bluesky_quote_card_keeps_the_quoted_posts_time() {
        let mut view = quoted_view(json!(null));
        view["value"]["createdAt"] = json!("2026-12-22T00:24:22.271Z");
        let st = materialize_bsky(&bsky_row("this", json!({"$type": "app.bsky.embed.record#view", "record": view})));
        assert_eq!(st["quote"]["quoted_status"]["created_at"], json!("2026-12-22T00:24:22.000Z"));
    }

    #[test]
    fn bluesky_record_with_media_splits_outer_and_quoted_media() {
        let st = materialize_bsky(&bsky_row("both", json!({"$type": "app.bsky.embed.recordWithMedia#view",
            "media": {"$type": "app.bsky.embed.images#view", "images": [img("bafkreiouter")]},
            "record": {"record": quoted_view(json!({"$type": "app.bsky.embed.images#view", "images": [img("bafkreiinner")]}))}})));
        let typed = checked(&st);
        assert_eq!(typed.media_attachments.len(), 1);
        assert!(typed.media_attachments[0].url.contains("bafkreiouter"));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        let quote_at = html.find("quote-block").expect("quote block");
        assert!(html.find("bafkreiouter").expect("outer media") < quote_at, "outer media moved into the quote");
        assert!(html.find("bafkreiinner").expect("inner media") > quote_at, "quoted media moved out of the quote");
    }

    #[test]
    fn fediverse_post_with_media_and_remote_poll_paints_both() {
        let row = EventRow {
            id: 42,
            event_type: "Create".into(),
            actor_id: "https://social.example/users/a".into(),
            object_id: "https://social.example/users/a/statuses/1".into(),
            summary: "Tea or coffee?".into(),
            media_urls: json!(["https://social.example/media/a.jpg"]).to_string(),
            created_at: "2026-10-19T05:00:00Z".into(),
            sensitive: false,
            spoiler_text: String::new(),
            host: "social.example".into(),
            target_actor: String::new(),
            in_reply_to: String::new(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
        };
        let mut st = materialize_event_create(&row, None);
        let mut polls = HashMap::new();
        polls.insert("https://social.example/users/a/statuses/1".to_string(), json!({
            "id": "0", "expired": false, "multiple": false, "votes_count": 7, "voters_count": 7, "voted": false,
            "expires_label": "ends 1 Jan 2099", "options": [{"title": "Tea", "votes_count": 4}, {"title": "Coffee", "votes_count": 3}]}));
        apply_saved_poll(&mut st, &polls);
        let typed = checked(&st);
        assert_eq!(typed.media_attachments.len(), 1);
        assert_eq!(typed.poll.as_ref().map(|p| p.options.len()), Some(2));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "local", "");
        assert!(html.contains("poll-block") && html.contains("Coffee"), "{html}");
        assert!(html.contains("social.example/media/a.jpg"), "{html}");
    }
}

#[cfg(test)]
mod local_api_acct_tests {
    use super::local_api_acct;

    #[test]
    fn local_api_acct_matches_php() {
        let root = std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
            .parent()
            .unwrap()
            .parent()
            .unwrap();
        let output = std::process::Command::new(root.join("api/bin/php-policy-test"))
            .arg(root.join("api/bin/masto-local-acct-smoke.php"))
            .output()
            .expect("php local acct smoke");
        assert!(
            output.status.success(),
            "stdout:\n{}\nstderr:\n{}",
            String::from_utf8_lossy(&output.stdout),
            String::from_utf8_lossy(&output.stderr)
        );
        let reference: serde_json::Value =
            serde_json::from_slice(&output.stdout).expect("php acct json");
        let cases = reference["cases"].as_array().expect("cases");
        assert!(cases.len() >= 8, "parity cases");
        for case in cases {
            let username = case["username"].as_str().unwrap();
            let host = case["host"].as_str().unwrap();
            let actor = case["actor"].as_str().unwrap();
            let expect = case["acct"].as_str().map(str::to_string);
            assert_eq!(
                local_api_acct(username, host, actor),
                expect,
                "{case}"
            );
            assert_eq!(case["url"], case["url_before"], "{case}");
            assert_eq!(case["uri"], case["uri_before"], "{case}");
        }
    }
}

#[cfg(test)]
mod local_note_tests {
    use super::*;
    use std::collections::HashMap;

    fn compose_event(event_type: &str, object_id: &str) -> EventRow {
        EventRow {
            id: 9001,
            event_type: event_type.into(),
            actor_id: "https://mkultra.monster/users/shana_flux".into(),
            object_id: object_id.into(),
            summary: "<p>meme</p>".into(),
            media_urls: "[]".into(),
            created_at: "2026-10-27T17:00:00Z".into(),
            sensitive: false,
            spoiler_text: String::new(),
            host: "mkultra.monster".into(),
            target_actor: String::new(),
            in_reply_to: String::new(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
        }
    }

    fn shana_outbox_row(id: &str) -> OutboxRow {
        OutboxRow {
            id: id.into(),
            published: "2026-10-27T17:00:00Z".into(),
            content: "<p>meme</p>".into(),
            in_reply_to: String::new(),
            media_urls: r#"["https://media.example/meme.webp"]"#.into(),
            sensitive: true,
            spoiler_text: "lol".into(),
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: String::new(),
        }
    }

    #[test]
    fn local_compose_event_resolves_to_outbox_note() {
        let note = "https://mkultra.monster/users/shana_flux/notes/abc123";
        assert_eq!(local_note_for_event(&compose_event("Create", &format!("{note}/"))).as_deref(), Some(note));
        assert_eq!(local_note_for_event(&compose_event("Announce", note)).as_deref(), Some(note));
        assert!(local_note_for_event(&compose_event("Like", note)).is_none());
        assert!(local_note_for_event(&compose_event("Create", "https://remote.example/users/a/notes/1")).is_none());
        assert!(local_note_for_event(&compose_event("Create", "https://mkultra.monster/users/a/notes/1/replies")).is_none());
        assert!(local_note_for_event(&compose_event("Create", "https://mkultra.monster/users/a/notes/")).is_none());
    }

    #[test]
    fn local_boost_inner_uses_outbox_media_and_cw() {
        let note = "https://mkultra.monster/users/shana_flux/notes/abc123";
        let mut outbox = HashMap::new();
        outbox.insert(note.to_string(), shana_outbox_row(note));
        let mut announce = compose_event("Announce", note);
        announce.actor_id = "https://mkultra.monster/users/cmdr_nova".into();
        // Newest Create for the note is the bare compose row.
        let bare = compose_event("Create", note);
        let mut st = materialize_announce(&announce, None, Some(&bare), &HashMap::new());
        assert_eq!(st["reblog"]["media_attachments"].as_array().map(Vec::len), Some(0));
        swap_local_boost_inner(&mut st, &announce, &outbox, "cmdr_nova", &HashMap::new());
        let inner = &st["reblog"];
        assert_eq!(inner["media_attachments"][0]["url"], "https://media.example/meme.webp");
        assert_eq!(inner["sensitive"], true);
        assert_eq!(inner["spoiler_text"], "lol");
        assert_eq!(inner["uri"], note);
        assert!(inner["reblog"].is_null());
    }
}
