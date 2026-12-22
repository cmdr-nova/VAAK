//! Mentions fill HTML from warm Redis notification envelopes (0.7.1+).
//!
//! Serves the soft-nav / hard-shell fill partial without PHP
//! `admin_render_notification_stream` (~11s p50 on prod). Nested cards reuse
//! `notif_embed::paint_lean_embed` in-process (no per-card HTTP).
//! 0.7.3: like/boost avatar-stack grouping (presentation-only).
//! Scroll reuses the warm head past `max_id`.
//! When the warm list is cold (every new notification bumps the list epoch and
//! clears the projection, and the warm loop refills on its own schedule), the
//! page is read from the database here (`notif_page::load_notification_page`,
//! the same keyset page the Mastodon API serves for older pages) instead of
//! handing PHP a miss that re-renders every card. Rollback:
//! `VAAK_MENTIONS_HTML_DB=0` on the shadow-http worker.

use std::collections::HashSet;

use anyhow::Result;
use serde_json::Value;

use crate::config::Config;
use crate::notif_embed::{self, paint_lean_embed_from};


#[derive(Debug, Clone)]
pub struct MentionsHtmlReport {
    pub html: String,
    pub next_max_id: String,
    pub has_more: bool,
    pub tip_id: String,
    pub count: usize,
    pub source: String,
    pub redis_key: String,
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

fn strip_tags(html: &str) -> String {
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

fn relative_time(created_at: &str) -> String {
    use chrono::{DateTime, Utc};
    let Ok(dt) = DateTime::parse_from_rfc3339(created_at) else {
        return String::new();
    };
    let secs = (Utc::now() - dt.with_timezone(&Utc)).num_seconds().max(0);
    if secs < 60 {
        return "just now".into();
    }
    if secs < 3600 {
        return format!("{}m", secs / 60);
    }
    if secs < 86400 {
        return format!("{}h", secs / 3600);
    }
    if secs < 86400 * 30 {
        return format!("{}d", secs / 86400);
    }
    format!("{}mo", secs / (86400 * 30))
}

/// What a like / boost landed on. Bluesky likes can target a custom feed,
/// list or starter pack; their status URL is that page, not a post.
fn liked_subject_noun(status_uri: &str) -> &'static str {
    let Some(rest) = status_uri.strip_prefix("https://bsky.app/") else {
        return "post";
    };
    if rest.starts_with("starter-pack/") {
        return "starter pack";
    }
    if let Some(profile) = rest.strip_prefix("profile/") {
        let mut parts = profile.split('/');
        let _actor = parts.next();
        match parts.next() {
            Some("feed") => return "feed",
            Some("lists") => return "list",
            _ => {}
        }
    }
    "post"
}

fn type_label(n_type: &str, status_uri: &str) -> String {
    match n_type {
        "follow" => "👤 followed you".into(),
        "favourite" => format!("★ liked your {}", liked_subject_noun(status_uri)),
        "reblog" => format!("🔁 boosted your {}", liked_subject_noun(status_uri)),
        "mention" => "＠ mentioned you".into(),
        "quote" => "💬 quoted your post".into(),
        "poll" => "📊 poll ended".into(),
        "update" => "✏️ edited a post you liked".into(),
        "status" => "✉ posted".into(),
        "phyrian_imprint" => "◈ offered you a Phyrian imprint".into(),
        "phyrian_resonance" => "◈ wants to exchange Phyrian resonance".into(),
        "bite" => {
            if status_uri.contains("/bites-received/") || status_uri.is_empty() {
                "🦷 bit you".into()
            } else {
                "🦷 bit your post".into()
            }
        }
        other => other.to_string(),
    }
}

/// Sats in a zap notification (`vaak_zap_sats`, 0 for anything else).
fn zap_sats_of(n: &Value) -> i64 {
    if n.get("type").and_then(Value::as_str) != Some("favourite") {
        return 0;
    }
    n.get("vaak_zap_sats").and_then(Value::as_i64).filter(|s| *s > 0).unwrap_or(0)
}

/// The emoji of an emoji-reaction notification (`vaak_emoji_reaction`):
/// its name (a Unicode emoji or `:shortcode:`) and picture URL ("" for none).
fn reaction_of(n: &Value) -> Option<(String, String)> {
    if n.get("type").and_then(Value::as_str) != Some("favourite") {
        return None;
    }
    let r = n.get("vaak_emoji_reaction")?;
    let name = r.get("name").and_then(Value::as_str).unwrap_or("").trim();
    if name.is_empty() {
        return None;
    }
    let url = r.get("url").and_then(Value::as_str).unwrap_or("");
    let url = if url.starts_with("https://") { url } else { "" };
    Some((name.to_string(), url.to_string()))
}

/// The reaction emoji as HTML: a custom emoji's picture, else the text.
fn reaction_html(name: &str, url: &str) -> String {
    if url.is_empty() {
        return esc(name);
    }
    format!(
        "<img class=\"custom-emoji notif-reaction-emoji\" src=\"{u}\" alt=\"{n}\" title=\"{n}\" loading=\"lazy\" decoding=\"async\">",
        u = esc(url),
        n = esc(name)
    )
}

/// "reacted 🔥 to your post", as HTML.
fn reaction_label_html(name: &str, url: &str, noun: &str) -> String {
    format!("reacted {} to your {}", reaction_html(name, url), esc(noun))
}

/// "1 sat", "21 sats", "2,100 sats" (PHP `admin_zap_sats_label`).
fn sats_label(sats: i64) -> String {
    let digits = sats.to_string();
    let mut out = String::new();
    for (i, c) in digits.chars().enumerate() {
        if i > 0 && (digits.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(c);
    }
    format!("{out} {}", if sats == 1 { "sat" } else { "sats" })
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

fn digits_only(id: &str) -> String {
    id.chars().filter(|c| c.is_ascii_digit()).collect()
}

fn status_uri_of(n: &Value) -> String {
    n.get("status")
        .and_then(|st| {
            st.get("uri")
                .and_then(|v| v.as_str())
                .or_else(|| st.get("url").and_then(|v| v.as_str()))
        })
        .unwrap_or("")
        .trim()
        .trim_end_matches('/')
        .to_string()
}

/// Presentation group key for like/boost stacks (parity with PHP
/// `admin_notification_group_key`). Twin Fedi/Bluesky URI canonicalization
/// is best-effort on the trimmed uri/url already present in the envelope.
fn notification_group_key(row: &Value) -> Option<String> {
    let n_type = row.get("type").and_then(|v| v.as_str()).unwrap_or("");
    if n_type != "favourite" && n_type != "reblog" {
        return None;
    }
    let status_key = status_uri_of(row);
    if status_key.is_empty() {
        return None;
    }
    // Zaps, and each reaction emoji, stack apart from plain likes of the same post.
    if let Some((name, _)) = reaction_of(row) {
        return Some(format!("react:{name}:{status_key}"));
    }
    let kind = if zap_sats_of(row) > 0 { "zap" } else { n_type };
    Some(format!("{kind}:{status_key}"))
}

fn account_identity_key(acct: &Value) -> String {
    let ref_uri = acct
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| acct.get("url").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim()
        .trim_end_matches('/');
    if ref_uri.is_empty() {
        if let Some(id) = acct.get("id").and_then(|v| v.as_str()) {
            return format!("id:{id}");
        }
        return "anon".into();
    }
    // Local VAAK actors collapse by username path.
    if let Some(rest) = ref_uri.strip_prefix("https://mkultra.monster/users/") {
        let user = rest.split('/').next().unwrap_or(rest);
        return format!("vaak:{}", user.to_ascii_lowercase());
    }
    if let Some(rest) = ref_uri.strip_prefix("https://mkultra.monster/@") {
        let user = rest.split('/').next().unwrap_or(rest);
        return format!("vaak:{}", user.to_ascii_lowercase());
    }
    // Bluesky profile / DID — same handle/DID share a key (no DB twin lookup).
    if let Some(rest) = ref_uri.strip_prefix("https://bsky.app/profile/") {
        let handle = rest.split('/').next().unwrap_or(rest);
        return format!("bsky:{}", handle.to_ascii_lowercase());
    }
    if ref_uri.starts_with("did:") {
        return format!("bsky:{}", ref_uri.to_ascii_lowercase());
    }
    ref_uri.to_ascii_lowercase()
}

fn account_is_local(acct: &Value) -> bool {
    let ref_uri = acct
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| acct.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    ref_uri.starts_with("https://mkultra.monster/users/")
        || ref_uri.starts_with("https://mkultra.monster/@")
}

struct GroupedNotif {
    row: Value,
    count: usize,
    accounts: Vec<Value>,
    /// All the sats in a zap stack, repeat zaps by one person included.
    zap_sats: i64,
}

/// Collapse repeated favourite/reblog rows for the same status. Presentation
/// only — does not change unread IDs or pagination tips (computed on raw items).
#[cfg(test)]
fn group_notification_rows(rows: &[Value]) -> Vec<GroupedNotif> {
    group_notification_rows_with_facts(rows, &GroupingFacts::default())
}

fn group_notification_rows_with_facts(rows: &[Value], facts: &GroupingFacts) -> Vec<GroupedNotif> {
    use std::collections::HashMap;
    let mut out: Vec<GroupedNotif> = Vec::new();
    let mut index: HashMap<String, usize> = HashMap::new();
    let mut seen_idents: HashMap<usize, HashMap<String, bool>> = HashMap::new();

    for row in rows {
        if !row.is_object() {
            continue;
        }
        let acct = row.get("account").cloned().unwrap_or(Value::Null);
        let ident = if acct.is_object() {
            resolved_identity(&acct, facts)
        } else {
            format!("anon:{}", out.len())
        };
        let group_key = resolved_group_key(row, facts);
        let map_key = group_key
            .clone()
            .unwrap_or_else(|| format!("single:{}", row.get("id").and_then(|v| v.as_str()).unwrap_or("x")));

        if group_key.is_none() || !index.contains_key(&map_key) {
            let mut accounts = Vec::new();
            if acct.is_object() {
                accounts.push(acct);
            }
            let idx = out.len();
            index.insert(map_key, idx);
            let mut idents = HashMap::new();
            idents.insert(ident, true);
            seen_idents.insert(idx, idents);
            out.push(GroupedNotif {
                row: row.clone(),
                count: 1,
                accounts,
                zap_sats: zap_sats_of(row),
            });
            continue;
        }
        let idx = *index.get(&map_key).expect("index");
        out[idx].zap_sats += zap_sats_of(row);
        let idents = seen_idents.entry(idx).or_default();
        if !idents.contains_key(&ident) {
            out[idx].count += 1;
            idents.insert(ident, true);
            if acct.is_object() && out[idx].accounts.len() < 6 {
                out[idx].accounts.push(acct);
            }
        } else if acct.is_object() && account_is_local(&acct) {
            // Prefer local VAAK face over Bluesky twin for the same identity.
            for existing in out[idx].accounts.iter_mut() {
                if resolved_identity(existing, facts) == ident && !account_is_local(existing) {
                    *existing = acct.clone();
                    if let Some(obj) = out[idx].row.as_object_mut() {
                        obj.insert("account".into(), acct);
                    }
                    break;
                }
            }
        }
    }
    out
}

fn hover_attr_for_account(acct: &Value) -> String {
    let uri = acct.get("uri").and_then(|v| v.as_str()).unwrap_or("");
    let url = acct.get("url").and_then(|v| v.as_str()).unwrap_or("");
    let actor = follow_target(uri, url);
    if actor.starts_with("https://") {
        format!(" data-profile-hover-actor=\"{}\"", esc(&actor))
    } else {
        String::new()
    }
}

fn avatar_img_html(acct: &Value) -> String {
    let avatar = acct
        .get("avatar")
        .and_then(|v| v.as_str())
        .or_else(|| acct.get("avatar_static").and_then(|v| v.as_str()))
        .unwrap_or("");
    let av_src = if avatar.starts_with("https://") {
        avatar
    } else {
        "https://mkultra.monster/img/avatar/default.webp"
    };
    format!(
        "<img class=\"tweet-av\" src=\"{}\" alt=\"\" width=\"40\" height=\"40\" loading=\"lazy\" decoding=\"async\" referrerpolicy=\"no-referrer\"{} onerror=\"this.onerror=null;this.src='https://mkultra.monster/img/avatar/default.webp'\">",
        esc(av_src),
        hover_attr_for_account(acct)
    )
}

fn profile_href_for(acct: &Value) -> String {
    let actor_ref = acct
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| acct.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    if actor_ref.starts_with("https://") {
        format!(
            "?view=remote_profile&actor={}&from=mentions",
            urlencoding_encode(actor_ref)
        )
    } else {
        String::new()
    }
}

fn paint_grouped_card(g: &GroupedNotif, viewer_actor: &str) -> String {
    let n_type = g.row.get("type").and_then(|v| v.as_str()).unwrap_or("favourite");
    let status_uri = g
        .row
        .get("status")
        .and_then(|st| st.get("uri").and_then(Value::as_str).or_else(|| st.get("url").and_then(Value::as_str)))
        .unwrap_or("");
    let noun = liked_subject_noun(status_uri);
    let label = if let Some((name, url)) = reaction_of(&g.row) {
        reaction_label_html(&name, &url, noun)
    } else if g.zap_sats > 0 {
        esc(&format!("zapped your post · {}", sats_label(g.zap_sats)))
    } else if n_type == "reblog" {
        esc(&format!("boosted your {noun}"))
    } else {
        esc(&format!("liked your {noun}"))
    };
    let created = g.row.get("created_at").and_then(|v| v.as_str()).unwrap_or("");
    let when = relative_time(created);
    let mut stack = String::from(
        "<div class=\"notification-avatar-stack\" style=\"display:flex;align-items:center;min-width:3rem\">",
    );
    for acct in g.accounts.iter().take(6) {
        let href = profile_href_for(acct);
        let img = avatar_img_html(acct);
        if href.is_empty() {
            stack.push_str(&img);
        } else {
            stack.push_str(&format!(
                "<a href=\"{}\" aria-label=\"Open profile\" style=\"margin-right:-.35rem\">{}</a>",
                esc(&href),
                img
            ));
        }
    }
    stack.push_str("</div>");

    let mut body = String::new();
    if let Some(st) = g.row.get("status").filter(|v| v.is_object()) {
        let uri = status_uri_of(&g.row);
        if !uri.is_empty() {
            body.push_str(&paint_lean_embed_from(st, false, "mentions", viewer_actor, true));
        }
    }

    format!(
        "<article class=\"tweet tweet-notif tweet-notif-grouped\">\
         <div class=\"tweet-hd\" style=\"align-items:center\">{stack}\
         <div class=\"tweet-hd-main\"><div class=\"meta\" style=\"color:var(--primary)\">{count} people {label}</div>\
         <div class=\"meta\">{when}</div></div></div>{body}</article>",
        stack = stack,
        count = g.count,
        label = label,
        when = esc(&when),
        body = body
    )
}

fn follow_key(raw: &str) -> String {
    raw.trim().trim_end_matches('/').to_ascii_lowercase()
}

fn percent_decode(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' && i + 2 < bytes.len() {
            if let Ok(v) = u8::from_str_radix(
                std::str::from_utf8(&bytes[i + 1..i + 3]).unwrap_or(""),
                16,
            ) {
                out.push(v);
                i += 3;
                continue;
            }
        }
        out.push(bytes[i]);
        i += 1;
    }
    String::from_utf8_lossy(&out).into_owned()
}

/// `https://host/@user` web profile, with nothing after the handle.
fn is_web_at_profile(url: &str) -> bool {
    let key = url.trim().trim_end_matches('/');
    let Some(rest) = key.strip_prefix("https://") else {
        return false;
    };
    let Some((_, path)) = rest.split_once('/') else {
        return false;
    };
    let Some(user) = path.strip_prefix('@') else {
        return false;
    };
    !user.is_empty() && !user.contains('/')
}

/// PHP `admin_account_actor_ref`: prefer the ActivityPub actor, and turn a
/// `/@user` web URL into `/users/user` before posting follow_remote.
fn follow_target(uri: &str, url: &str) -> String {
    let uri = uri.trim().trim_end_matches('/');
    let url = url.trim().trim_end_matches('/');
    if uri.starts_with("https://") && !is_web_at_profile(uri) {
        return uri.to_string();
    }
    if url.starts_with("https://") {
        if let Some(users) = at_profile_to_users(url) {
            return users;
        }
        return url.to_string();
    }
    if let Some(users) = at_profile_to_users(uri) {
        return users;
    }
    if !uri.is_empty() {
        uri.to_string()
    } else {
        url.to_string()
    }
}

fn at_profile_to_users(url: &str) -> Option<String> {
    if !is_web_at_profile(url) {
        return None;
    }
    let key = url.trim().trim_end_matches('/');
    let rest = key.strip_prefix("https://")?;
    let (host, path) = rest.split_once('/')?;
    let user = percent_decode(path.strip_prefix('@')?);
    if host.is_empty() || user.is_empty() || user.contains('/') {
        return None;
    }
    Some(format!("https://{host}/users/{}", urlencoding_encode(&user)))
}

fn follow_aliases(key: &str) -> Vec<String> {
    let mut out = Vec::new();
    if let Some(did) = key.strip_prefix("did:") {
        if !did.is_empty() && !did.contains('/') {
            out.push(format!("https://bsky.app/profile/{key}"));
        }
    }
    let Some(rest) = key.strip_prefix("https://") else {
        return out;
    };
    let Some((host, path)) = rest.split_once('/') else {
        return out;
    };
    if host == "bsky.app" {
        if let Some(ident) = path.strip_prefix("profile/") {
            let ident = percent_decode(ident);
            if ident.starts_with("did:") && !ident.contains('/') {
                out.push(ident);
            }
        }
    }
    let user = if let Some(user) = path.strip_prefix('@') {
        Some(percent_decode(user))
    } else if let Some(user) = path.strip_prefix("users/") {
        Some(percent_decode(user))
    } else {
        None
    };
    if let Some(user) = user {
        // Numeric segments are Mastodon snowflakes, not handles.
        if !user.is_empty()
            && !user.contains('/')
            && !user.chars().all(|c| c.is_ascii_digit())
        {
            let user = urlencoding_encode(&user).to_ascii_lowercase();
            if path.starts_with('@') {
                out.push(format!("https://{host}/users/{user}"));
            } else {
                out.push(format!("https://{host}/@{user}"));
            }
        }
    }
    out
}

fn remember_follow(set: &mut HashSet<String>, raw: &str) {
    let key = follow_key(raw);
    if key.is_empty() {
        return;
    }
    let aliases = follow_aliases(&key);
    set.insert(key);
    for alias in aliases {
        set.insert(alias);
    }
}

fn already_following(set: &HashSet<String>, actor: &str) -> bool {
    let key = follow_key(actor);
    if key.is_empty() {
        return false;
    }
    if set.contains(&key) {
        return true;
    }
    follow_aliases(&key).iter().any(|alias| set.contains(alias))
}

fn same_actor(a: &str, b: &str) -> bool {
    let a = follow_key(a);
    let b = follow_key(b);
    if a.is_empty() || b.is_empty() {
        return false;
    }
    a == b || follow_aliases(&a).iter().any(|alias| alias == &b)
}

/// Actor ids this viewer already follows. Query errors leave the set empty so
/// the Follow back button still renders; a repeat follow is a no-op server-side.
async fn load_viewer_follows_on(
    db: &tokio_postgres::Client,
    owner_user_id: i64,
    viewer_actor: &str,
) -> HashSet<String> {
    let mut set = HashSet::new();
    let owner = viewer_actor.trim().trim_end_matches('/').to_string();
    let owner_slash = format!("{owner}/");
    let ap_follows = async {
        if owner.starts_with("https://") {
            db.query(
                "SELECT actor_id FROM following WHERE owner_actor_id = $1 OR owner_actor_id = $2",
                &[&owner, &owner_slash],
            )
            .await
            .ok()
        } else {
            None
        }
    };
    let graph = async {
        if owner_user_id > 0 {
            db.query(
                "SELECT target_did FROM bsky_graph_sync WHERE owner_user_id = $1 AND kind = 'follow'",
                &[&owner_user_id],
            )
            .await
            .ok()
        } else {
            None
        }
    };
    // Handle URLs are optional. A missing table must not hide Follow back.
    let viewers = async {
        if owner_user_id > 0 {
            db.query(
                "SELECT actor_ref FROM bsky_actor_viewers WHERE owner_user_id = $1 AND COALESCE(following_uri, '') <> ''",
                &[&owner_user_id],
            )
            .await
            .ok()
        } else {
            None
        }
    };
    // Bluesky follow notifications name the follower by handle URL
    // (https://bsky.app/profile/<handle>), while the graph only stores DIDs.
    // Map followed DIDs to their cached handles so Follow back hides.
    let handles = async {
        if owner_user_id > 0 {
            db.query(
                "SELECT p.profile_json::jsonb->>'handle' FROM bsky_graph_sync g \
                 JOIN bsky_actor_profiles p ON p.actor_ref = g.target_did \
                 WHERE g.owner_user_id = $1 AND g.kind = 'follow'",
                &[&owner_user_id],
            )
            .await
            .ok()
        } else {
            None
        }
    };
    let (ap_rows, graph_rows, viewer_rows, handle_rows) = tokio::join!(ap_follows, graph, viewers, handles);
    if let Some(rows) = ap_rows {
        for row in rows {
            let aid: String = row
                .try_get::<_, Option<String>>(0)
                .ok()
                .flatten()
                .unwrap_or_default();
            remember_follow(&mut set, &aid);
        }
    }
    if let Some(rows) = graph_rows {
        for row in rows {
            let did: String = row
                .try_get::<_, Option<String>>(0)
                .ok()
                .flatten()
                .unwrap_or_default();
            remember_follow(&mut set, did.trim());
        }
    }
    if let Some(rows) = viewer_rows {
        for row in rows {
            let actor_ref: String = row
                .try_get::<_, Option<String>>(0)
                .ok()
                .flatten()
                .unwrap_or_default();
            remember_follow(&mut set, &actor_ref);
        }
    }
    if let Some(rows) = handle_rows {
        for row in rows {
            let handle: String = row
                .try_get::<_, Option<String>>(0)
                .ok()
                .flatten()
                .unwrap_or_default();
            remember_bsky_handle(&mut set, &handle);
        }
    }
    set
}

/// A followed Bluesky account's handle, as the profile URL follow events use.
fn remember_bsky_handle(set: &mut HashSet<String>, handle: &str) {
    let handle = handle.trim().trim_start_matches('@');
    if handle.is_empty()
        || handle.starts_with("did:")
        || !handle.contains('.')
        || !handle.chars().all(|c| c.is_ascii_alphanumeric() || c == '.' || c == '-')
    {
        return;
    }
    remember_follow(set, &format!("https://bsky.app/profile/{handle}"));
}

fn paint_notif_card(n: &Value, viewer_actor: &str) -> String {
    paint_notif_card_follows(n, viewer_actor, &HashSet::new())
}

/// Follow back on Nostr: the shared Nostr button (`data-nostr-act`), which
/// signs a kind 3 edit and flips between these two labels.
fn nostr_follow_back_html(pubkey: &str, following: bool, name: &str) -> String {
    format!(
        "<button type=\"button\" class=\"btn btn-ghost{cls}\" data-nostr-act=\"{act}\" data-nostr-target=\"{pubkey}\" data-nostr-follow-label=\"Follow back\" data-nostr-unfollow-label=\"Following\" data-nostr-name=\"{name}\" title=\"{title}\" style=\"padding:.25rem .7rem;font-size:.8rem\">{label}</button>",
        cls = if following { " btn-following" } else { "" },
        act = if following { "unfollow" } else { "follow" },
        name = esc(name),
        title = if following { "Following on Nostr — click to unfollow" } else { "Follow back on Nostr" },
        label = if following { "Following" } else { "Follow back" },
    )
}

fn paint_notif_card_follows(n: &Value, viewer_actor: &str, following: &HashSet<String>) -> String {
    let n_type = n.get("type").and_then(|v| v.as_str()).unwrap_or("mention");
    let account = n.get("account").cloned().unwrap_or(Value::Null);
    let mut account = account;
    if account_is_local(&account) {
        let acct = account.get("acct").and_then(Value::as_str).unwrap_or("");
        if !acct.is_empty() && !acct.contains('@') { account["acct"] = Value::from(format!("{acct}@mkultra.monster")); }
    }
    let acct = account
        .get("acct")
        .and_then(|v| v.as_str())
        .unwrap_or("?");
    let display = account
        .get("display_name")
        .and_then(|v| v.as_str())
        .filter(|s| !s.is_empty())
        .unwrap_or(acct);
    let avatar = account
        .get("avatar")
        .and_then(|v| v.as_str())
        .or_else(|| account.get("avatar_static").and_then(|v| v.as_str()))
        .unwrap_or("");
    let account_uri = account.get("uri").and_then(|v| v.as_str()).unwrap_or("");
    let account_url = account.get("url").and_then(|v| v.as_str()).unwrap_or("");
    let actor_ref = if !account_uri.is_empty() {
        account_uri
    } else {
        account_url
    };
    let created = n.get("created_at").and_then(|v| v.as_str()).unwrap_or("");
    let when = relative_time(created);
    let status = n.get("status").filter(|v| v.is_object());
    let status_uri = status
        .and_then(|st| {
            st.get("uri")
                .and_then(|v| v.as_str())
                .or_else(|| st.get("url").and_then(|v| v.as_str()))
        })
        .unwrap_or("")
        .trim_end_matches('/');
    let zap_sats = zap_sats_of(n);
    let label = if let Some((name, url)) = reaction_of(n) {
        reaction_label_html(&name, &url, liked_subject_noun(status_uri))
    } else if zap_sats > 0 {
        esc(&format!("⚡ zapped your post · {}", sats_label(zap_sats)))
    } else {
        esc(&type_label(n_type, status_uri))
    };

    let profile_href = if actor_ref.starts_with("https://") {
        format!(
            "?view=remote_profile&actor={}&from=mentions",
            urlencoding_encode(actor_ref)
        )
    } else {
        String::new()
    };

    let av_src = if avatar.starts_with("https://") {
        avatar
    } else {
        "https://mkultra.monster/img/avatar/default.webp"
    };
    let hover = hover_attr_for_account(&account);
    let av_img = format!(
        "<img class=\"tweet-av\" src=\"{}\" alt=\"\" width=\"40\" height=\"40\" loading=\"lazy\" decoding=\"async\" referrerpolicy=\"no-referrer\"{} onerror=\"this.onerror=null;this.src='https://mkultra.monster/img/avatar/default.webp'\">",
        esc(av_src),
        hover
    );
    // A Nostr notifier (nostr::notif) has no in-app profile: open njump.
    let nostr_profile = (account_uri.starts_with("nostr:") && account_url.starts_with("https://")).then_some(account_url);
    let av_block = if !profile_href.is_empty() {
        format!(
            "<a href=\"{}\" aria-label=\"Open profile\" style=\"text-decoration:none\"{hover}>{}</a>",
            esc(&profile_href),
            av_img
        )
    } else if let Some(href) = nostr_profile {
        format!("<a href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\" aria-label=\"Open on Nostr\" style=\"text-decoration:none\">{av_img}</a>", esc(href))
    } else {
        av_img
    };
    let who = if let (true, Some(href)) = (profile_href.is_empty(), nostr_profile) {
        format!(
            "<a class=\"who\" href=\"{h}\" target=\"_blank\" rel=\"noopener noreferrer\" style=\"color:inherit;text-decoration:none\">{d}</a><span class=\"meta\"> @{a}</span>",
            h = esc(href),
            d = esc(display),
            a = esc(acct)
        )
    } else if !profile_href.is_empty() {
        format!(
            "<a class=\"who\" href=\"{h}\" style=\"color:inherit;text-decoration:none\"{hover}>{d}</a><a class=\"meta\" href=\"{h}\" style=\"color:var(--muted);text-decoration:none\"{hover}> @{a}</a>",
            h = esc(&profile_href),
            d = esc(display),
            a = esc(acct)
        )
    } else {
        format!("<span class=\"who\">{}</span>", esc(acct))
    };
    let when_html = if when.is_empty() {
        String::new()
    } else {
        format!("<span class=\"meta\"> · {}</span>", esc(&when))
    };

    let mut body = String::new();

    // Phyrian Accept/Deny (no CSRF on these forms in PHP today).
    if n_type == "phyrian_imprint" || n_type == "phyrian_resonance" {
        let req_id = n
            .get("phyrian_request_id")
            .and_then(|v| v.as_i64())
            .unwrap_or(0);
        let kind = if n_type == "phyrian_imprint" {
            "imprint"
        } else {
            "resonance exchange"
        };
        body.push_str(&format!(
            "<div class=\"meta\" style=\"margin:.45rem 0 .65rem\">Pending Phyrian {} request. <a href=\"?view=phyrian\">Open Phyrian hub</a></div>",
            esc(kind)
        ));
        if req_id > 0 {
            body.push_str(&format!(
                "<div class=\"composer-actions\" style=\"justify-content:flex-start;gap:.5rem;flex-wrap:wrap\">\
                 <form method=\"post\" action=\"?view=mentions\" style=\"display:inline\">\
                 <input type=\"hidden\" name=\"action\" value=\"phyrian_accept\">\
                 <input type=\"hidden\" name=\"request_id\" value=\"{req_id}\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"mentions\">\
                 <button class=\"btn btn-primary\" type=\"submit\">Accept</button></form>\
                 <form method=\"post\" action=\"?view=mentions\" style=\"display:inline\">\
                 <input type=\"hidden\" name=\"action\" value=\"phyrian_deny\">\
                 <input type=\"hidden\" name=\"request_id\" value=\"{req_id}\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"mentions\">\
                 <button class=\"btn btn-ghost\" type=\"submit\">Deny</button></form></div>"
            ));
        }
    } else if let Some(st) = status {
        let hide_header = matches!(n_type, "mention" | "quote");
        // Prefer nest card for types that carry a status.
        if matches!(
            n_type,
            "mention" | "quote" | "favourite" | "reblog" | "update" | "poll" | "status" | "bite"
        ) && !status_uri.is_empty()
        {
            body.push_str(&paint_lean_embed_from(st, hide_header, "mentions", viewer_actor, true));
        } else {
            let plain = strip_tags(st.get("content").and_then(|v| v.as_str()).unwrap_or(""))
                .trim()
                .to_string();
            let mut snip = plain;
            if snip.chars().count() > 280 {
                snip = snip.chars().take(280).collect::<String>() + "…";
            }
            if !snip.is_empty() {
                body.push_str(&format!(
                    "<div class=\"body feed-body notification-post\">{}</div>",
                    esc(&snip)
                ));
            }
        }
    }

    let mut actions = String::new();
    // The avatar and name above already open the profile. A card that shows a
    // post (mention, quote, like, boost…) has its own action row, so a second
    // "Profile" button there is just a stray link. Follow-type rows keep it.
    if !profile_href.is_empty() && status.is_none() {
        actions.push_str(&format!(
            "<a class=\"btn btn-ghost\" href=\"{}\" style=\"padding:.25rem .7rem;font-size:.8rem\">Profile</a>",
            esc(&profile_href)
        ));
    }
    // New follower rows: follow them back without leaving Notifications.
    // Same queued follow_remote form as the PHP Mentions fallback (Fediverse and Bluesky).
    // A Nostr follower (nostr::notif::dress_entities): follow back with the
    // viewer's signer, like the card menus, not VAAK's fediverse follow.
    let nostr_follower = account
        .get("vaak_nostr_pubkey")
        .and_then(Value::as_str)
        .filter(|pk| n_type == "follow" && crate::nostr::event::is_hex64(pk));
    if let Some(pk) = nostr_follower {
        if account.get("vaak_nostr_can_follow").and_then(Value::as_bool).unwrap_or(false) {
            actions.push_str(&nostr_follow_back_html(
                pk,
                account.get("vaak_nostr_following").and_then(Value::as_bool).unwrap_or(false),
                display,
            ));
        }
    } else if n_type == "follow" {
        let actor = follow_target(account_uri, account_url);
        let viewer = viewer_actor.trim().trim_end_matches('/');
        if actor.starts_with("https://")
            && !same_actor(&actor, viewer)
            && already_following(following, &actor)
        {
            // Keep the control in place: Following, click to unfollow (same
            // queued unfollow_remote form and label as the profile header).
            actions.push_str(&format!(
                "<form method=\"post\" action=\"?view=mentions\" style=\"display:inline\" onsubmit=\"return confirm('Unfollow this account?');\">\
                 <input type=\"hidden\" name=\"action\" value=\"unfollow_remote\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"mentions\">\
                 <input type=\"hidden\" name=\"actor_id\" value=\"{actor}\">\
                 <button class=\"btn btn-ghost btn-following\" type=\"submit\" title=\"Following — click to unfollow\" style=\"padding:.25rem .7rem;font-size:.8rem\">Following</button></form>",
                actor = esc(&actor),
            ));
        } else if actor.starts_with("https://") && !same_actor(&actor, viewer) {
            actions.push_str(&format!(
                "<form method=\"post\" action=\"?view=mentions\" style=\"display:inline\">\
                 <input type=\"hidden\" name=\"action\" value=\"follow_remote\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"mentions\">\
                 <input type=\"hidden\" name=\"actor_id\" value=\"{actor}\">\
                 <button class=\"btn btn-ghost\" type=\"submit\" style=\"padding:.25rem .7rem;font-size:.8rem\">Follow back</button></form>",
                actor = esc(&actor),
            ));
        }
    }
    // Status notifications paint their complete interaction bar inside the
    // shared lean embed above. Keeping a second reply-only bar here caused
    // Rust Notifications to lose quote/boost/favourite/bookmark parity and
    // produced duplicate reply buttons when the embed was present.
    if !actions.is_empty() {
        body.push_str(&format!(
            "<div class=\"tweet-actions\">{actions}</div>"
        ));
    }

    format!(
        "<article class=\"tweet tweet-notif tweet-notif-{ty}\">\
         <div class=\"tweet-hd\">{av}<div class=\"tweet-hd-main\"><div>{who}{when}</div>\
         <div class=\"meta meta-row\" style=\"color:var(--primary)\">{label}</div></div></div>\
         {body}</article>",
        ty = esc(n_type),
        av = av_block,
        who = who,
        when = when_html,
        label = label,
        body = body
    )
}

// HTML-only page facts. JSON notification clients retain notif_list's resolver.
struct HtmlPage {
    items: Vec<Value>,
    primary_count: usize,
    next_max_id: String,
    source: String,
    redis_key: String,
    /// Set by the database page, which knows whether older rows exist even
    /// when a scan cap returned a short page. Redis pages infer it.
    has_more: Option<bool>,
}

/// Stamp a card with its newest notification id and like/boost group so an
/// open Notifications page can put only newer cards on top (vaak-09.js
/// `vaakMergeNewNotifications`). Phyrian rows carry no numeric id.
fn tag_notif_card(card: String, row: &Value, facts: &GroupingFacts) -> String {
    let raw = row.get("id").and_then(Value::as_str).unwrap_or("");
    let id = if raw.starts_with("phyrian") { String::new() } else { digits_only(raw) };
    if id.is_empty() || !card.starts_with("<article ") {
        return card;
    }
    let group = resolved_group_key(row, facts)
        .map(|g| format!(" data-notif-group=\"{}\"", esc(&g)))
        .unwrap_or_default();
    format!("<article data-notif-id=\"{id}\"{group} {}", &card["<article ".len()..])
}

/// Database page on a warm-list miss (default on). `VAAK_MENTIONS_HTML_DB=0`
/// restores the old behaviour: a miss goes back to PHP.
fn db_page_enabled() -> bool {
    match std::env::var("VAAK_MENTIONS_HTML_DB") {
        Ok(v) if !v.trim().is_empty() => !matches!(v.trim().to_ascii_lowercase().as_str(), "0" | "false" | "off" | "no"),
        _ => true,
    }
}

/// Envelope written after a database page so a reload inside the TTL reads it
/// as the exact key. Same shape and TTL as the Mastodon API database page.
fn db_page_envelope(items: &[Value], has_more: bool, next_cursor: &str, now: i64) -> Value {
    serde_json::json!({
        "ts": now,
        "items": items,
        "source": "vaak-worker-db",
        "has_more": has_more,
        "next_cursor": next_cursor,
    })
}

/// A short page with more rows behind it (scan cap) is not cached: an exact
/// key read infers has_more from a full page only.
fn db_page_cacheable(count: usize, limit: usize, has_more: bool) -> bool {
    count >= limit || !has_more
}

/// Build the page from the database when no warm envelope covers it. The list
/// epoch is read before the query, so a notification that lands during the
/// read is never written back under the newer epoch.
async fn html_page_from_database(
    db: &tokio_postgres::Client,
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    limit: i64,
    types: &[String],
    max_id: Option<&str>,
) -> Result<Option<HtmlPage>> {
    let epoch = crate::notif_list::list_epoch(redis, owner).await;
    let outcome = crate::notif_page::load_notification_page(db, owner, limit, types, &[], max_id, None).await?;
    let crate::notif_page::PageOutcome::Page { mut items, has_more, next_cursor } = outcome else {
        return Ok(None);
    };
    items.truncate(limit as usize);
    let key = crate::notif_list::notifications_list_redis_key(owner, limit, max_id, None, types, &[], epoch.as_deref().unwrap_or(""));
    if let Some(epoch) = epoch.as_deref() {
        let still = crate::notif_list::list_epoch(redis, owner).await;
        if still.as_deref() == Some(epoch) && db_page_cacheable(items.len(), limit as usize, has_more) {
            let envelope = db_page_envelope(&items, has_more, &next_cursor, chrono::Utc::now().timestamp());
            if crate::redis_util::json_set(redis, &key, &envelope, 600).await.is_ok() {
                let _ = crate::redis_util::remember_notification_page(redis, &key, 600).await;
            }
        }
    }
    let primary_count = items.len();
    let next_max_id = if has_more { digits_only(&next_cursor) } else { String::new() };
    Ok(Some(HtmlPage {
        items,
        primary_count,
        next_max_id,
        source: "vaak-worker-db:cold".into(),
        redis_key: key,
        has_more: Some(has_more),
    }))
}

fn raw_page(payload: Value, key: String, source_suffix: &str, limit: usize, cursor: Option<&str>, from_head: bool) -> Result<Option<HtmlPage>> {
    let Some(raw) = payload.get("items").and_then(Value::as_array) else { return Ok(None); };
    // Malformed envelopes are not authoritative quiet-account pages.
    if raw.iter().any(|n| !n.is_object() || n.get("id").and_then(Value::as_str).is_none()) { return Ok(None); }
    let mut items = if from_head {
        if let Some(cursor) = cursor {
            let Some(tail) = crate::notif_list::full_page_after_cursor(raw, &digits_only(cursor), limit as i64) else { return Ok(None); };
            tail
        } else {
            if raw.len() < limit { return Ok(None); }
            raw.clone()
        }
    } else { raw.clone() };
    items.truncate(limit);
    let primary_count = items.len();
    let next_max_id = items.iter().rev().find_map(|n| {
        let raw = n.get("id")?.as_str()?;
        let id = digits_only(raw);
        (!raw.starts_with("phyrian") && !id.is_empty()).then_some(id)
    }).unwrap_or_default();
    let source = payload.get("source").and_then(Value::as_str).filter(|s| !s.is_empty()).unwrap_or("redis");
    Ok(Some(HtmlPage { items, primary_count, next_max_id, source: format!("{source}:{source_suffix}"), redis_key: key, has_more: None }))
}

async fn html_page_selected(
    redis: &mut redis::aio::MultiplexedConnection,
    owner: i64,
    limit: i64,
    types: &[String],
    max_id: Option<&str>,
) -> Result<Option<HtmlPage>> {
    let epoch = crate::notif_list::list_epoch(redis, owner).await.unwrap_or_default();
    let exact = crate::notif_list::notifications_list_redis_key(owner, limit, max_id, None, types, &[], &epoch);
    let mut keys = vec![exact.clone()];
    let mut heads = Vec::new();
    for alt in crate::notif_list::warm_head_limits(limit) {
        if max_id.is_none() && alt == limit { continue; }
        let key = crate::notif_list::notifications_list_redis_key(owner, alt, None, None, types, &[], &epoch);
        heads.push(key.clone());
        keys.push(key);
    }
    // One MGET. A parsed exact envelope that raw_page rejects stays a miss for
    // the caller and does not fall through to a warm head. Unparseable JSON is
    // a miss, matching json_get.
    let payloads = crate::redis_util::json_mget(redis, &keys).await?;
    if let Some(payload) = payloads.first().cloned().flatten() {
        return raw_page(payload, exact, "exact-raw", limit as usize, max_id, false);
    }
    // Select source consumption before policy admission. Never refill a selected
    // raw page from older visible rows after a notifier becomes hidden.
    for (index, key) in heads.into_iter().enumerate() {
        let Some(payload) = payloads.get(index + 1).cloned().flatten() else { continue; };
        if let Some(page) = raw_page(payload, key, if max_id.is_some() { "max-raw" } else { "head-raw" }, limit as usize, max_id, true)? {
            return Ok(Some(page));
        }
    }
    Ok(None)
}

#[derive(Default)]
struct GroupingFacts {
    identities: std::collections::HashMap<String, String>,
    statuses: std::collections::HashMap<String, String>,
}

fn account_ref(acct: &Value) -> String {
    acct.get("uri").and_then(Value::as_str).or_else(|| acct.get("url").and_then(Value::as_str)).unwrap_or("").trim().trim_end_matches('/').to_string()
}
fn resolved_identity(acct: &Value, facts: &GroupingFacts) -> String {
    facts.identities.get(&account_ref(acct)).cloned().unwrap_or_else(|| account_identity_key(acct))
}
fn resolved_group_key(n: &Value, facts: &GroupingFacts) -> Option<String> {
    let kind = n.get("type").and_then(Value::as_str).unwrap_or("");
    if !matches!(kind, "favourite" | "reblog") { return None; }
    let uri = status_uri_of(n);
    if uri.is_empty() { return None; }
    let status = facts.statuses.get(&uri).unwrap_or(&uri);
    if let Some((name, _)) = reaction_of(n) {
        return Some(format!("react:{name}:{status}"));
    }
    let kind = if zap_sats_of(n) > 0 { "zap" } else { kind };
    Some(format!("{kind}:{status}"))
}
fn unique_fact(map: &mut std::collections::HashMap<String, String>, key: String, value: String) -> Result<()> {
    if let Some(old) = map.insert(key, value.clone()) { anyhow::ensure!(old == value, "ambiguous notification grouping fact"); }
    Ok(())
}
fn bsky_profile_ref(raw: &str) -> Option<String> {
    if raw.starts_with("did:") { return Some(raw.to_string()); }
    raw.strip_prefix("https://bsky.app/profile/").map(|s| percent_decode(s.split('/').next().unwrap_or(s)))
}
async fn grouping_facts(db: &tokio_postgres::Client, items: &[Value]) -> Result<GroupingFacts> {
    let mut facts = GroupingFacts::default();
    let refs: Vec<String> = items.iter().filter_map(|n| n.get("account").map(account_ref)).collect();
    let local: Vec<String> = refs.iter().filter(|s| s.starts_with("https://mkultra.monster/users/")).cloned().collect();
    let bsky: Vec<String> = refs.iter().filter_map(|s| bsky_profile_ref(s)).collect();
    let handles: Vec<String> = bsky.iter().map(|s| s.to_ascii_lowercase()).collect();
    let local_rows = async {
        if local.is_empty() { Ok(Vec::new()) } else {
            db.query("SELECT rtrim(actor_id, '/'), id::text FROM ap_users WHERE rtrim(actor_id, '/') = ANY($1)", &[&local]).await
        }
    };
    let bsky_rows = async {
        if bsky.is_empty() { Ok(Vec::new()) } else {
            db.query("SELECT owner_user_id::text, did, lower(handle) FROM bsky_sessions WHERE did = ANY($1) OR lower(handle) = ANY($2)", &[&bsky, &handles]).await
        }
    };
    let (local_rows, bsky_rows) = tokio::try_join!(local_rows, bsky_rows)?;
    for row in local_rows {
        unique_fact(&mut facts.identities, row.get(0), format!("vaak:{}", row.get::<_, String>(1)))?;
    }
    if !bsky.is_empty() {
        let rows = bsky_rows;
        for reference in &refs {
            let Some(probe) = bsky_profile_ref(reference) else { continue; };
            for row in &rows {
                let did: String = row.get(1); let handle: String = row.get(2);
                if (probe.starts_with("did:") && probe == did) || (!probe.starts_with("did:") && probe.to_ascii_lowercase() == handle) {
                    unique_fact(&mut facts.identities, reference.clone(), format!("vaak:{}", row.get::<_, String>(0)))?;
                }
            }
        }
    }
    let mut probes = std::collections::HashMap::<String, String>::new();
    for item in items {
        if notification_group_key(item).is_none() { continue; }
        let uri = status_uri_of(item);
        if uri.starts_with("at://did:") { probes.insert(uri.clone(), uri); }
        else if let Some(rest) = uri.strip_prefix("https://bsky.app/profile/") {
            let fields: Vec<_> = rest.split('/').collect();
            // Handle-to-DID resolution may require producer/network facts not in
            // this bounded renderer. Preserve whole PHP recovery for that case.
            anyhow::ensure!(fields.len() == 3 && fields[0].starts_with("did:") && fields[1] == "post", "unsupported notification status grouping alias");
            let at = format!("at://{}/app.bsky.feed.post/{}", fields[0], fields[2]);
            probes.insert(uri, at);
        } else if uri.starts_with("at://") {
            anyhow::bail!("unsupported notification status grouping repo");
        }
    }
    if !probes.is_empty() {
        let ats: Vec<String> = probes.values().cloned().collect();
        let (cross, links) = tokio::try_join!(
            async { db.query("SELECT bsky_uri, note_id FROM bsky_crossposts WHERE bsky_uri = ANY($1)", &[&ats]).await },
            async { db.query("SELECT bsky_uri, COALESCE(fediverse_id, ap_object_id, '') FROM bsky_post_links WHERE bsky_uri = ANY($1)", &[&ats]).await },
        )?;
        let mut mapped = std::collections::HashMap::new();
        for row in cross { let note: String = row.get(1); if note.starts_with("https://") { unique_fact(&mut mapped, row.get(0), note.trim_end_matches('/').to_string())?; } }
        for row in links {
            let at: String = row.get(0); let note: String = row.get(1);
            if !mapped.contains_key(&at) && note.starts_with("https://") && note.contains("/notes/") { unique_fact(&mut mapped, at, note.trim_end_matches('/').to_string())?; }
        }
        for (uri, at) in probes { if let Some(note) = mapped.get(&at) { facts.statuses.insert(uri, note.clone()); } }
    }
    Ok(facts)
}

async fn active_viewer_actor(db: &tokio_postgres::Client, owner: i64) -> Result<String> {
    let row = db.query_opt("SELECT actor_id FROM ap_users WHERE id::bigint=$1 AND disabled_at IS NULL", &[&owner]).await?.ok_or_else(|| anyhow::anyhow!("inactive notification owner"))?;
    let actor: String = row.try_get::<_, Option<String>>(0)?.unwrap_or_default();
    anyhow::ensure!(actor.starts_with("https://"), "notification owner actor missing");
    Ok(actor.trim_end_matches('/').to_string())
}

async fn require_active_owner(db: &tokio_postgres::Client, owner: i64) -> Result<()> {
    let active: bool = db.query_one("SELECT EXISTS(SELECT 1 FROM ap_users WHERE id::bigint=$1 AND disabled_at IS NULL)", &[&owner]).await?.get(0);
    anyhow::ensure!(active, "notification owner no longer active");
    Ok(())
}

// Canonical grouping never grants visibility to an original or mapped source.
// Recheck both source forms after all other awaited enrichment/cache writes.
async fn final_page_admission(db: &tokio_postgres::Client, owner: i64, items: &mut Vec<Value>, facts: &GroupingFacts) -> Result<()> {
    require_active_owner(db, owner).await?;
    let mut checks = Vec::new();
    let mut required = vec![1_usize; items.len()];
    for (index, item) in items.iter().enumerate() {
        let mut original = item.clone(); original["_html_source_index"] = Value::from(index); original["_html_original"] = Value::Bool(true); checks.push(original);
        let uri = status_uri_of(item);
        if let Some(canonical) = facts.statuses.get(&uri).filter(|key| key.as_str() != uri.as_str()) {
            let mut canonical_item = item.clone(); canonical_item["_html_source_index"] = Value::from(index); canonical_item["_html_original"] = Value::Bool(false);
            if let Some(status) = canonical_item.get_mut("status") { status["uri"] = Value::from(canonical.clone()); status["url"] = Value::from(canonical.clone()); }
            checks.push(canonical_item); required[index] += 1;
        }
    }
    crate::audience::filter_notifications(db, owner, &mut checks).await?;
    let mut granted = vec![0_usize; items.len()];
    let mut refreshed = std::collections::HashMap::new();
    for mut item in checks {
        let index = item["_html_source_index"].as_u64().ok_or_else(|| anyhow::anyhow!("notification source index lost"))? as usize;
        anyhow::ensure!(index < items.len(), "notification source index changed");
        item.as_object_mut().ok_or_else(|| anyhow::anyhow!("invalid admitted notification"))?.remove("_html_source_index");
        granted[index] += 1;
        let original = item.get("_html_original").and_then(Value::as_bool) == Some(true);
        item.as_object_mut().unwrap().remove("_html_original");
        if original { refreshed.insert(index, item); }
    }
    *items = (0..items.len()).filter(|index| granted[*index] == required[*index]).filter_map(|index| refreshed.remove(&index)).collect();
    Ok(())
}

/// Grouped like/boost/zap stacks paint natively (`paint_grouped_card`) unless
/// `VAAK_MENTIONS_GROUPED_NATIVE=0`. The stack's nested card is the same lean
/// embed that single like/boost rows already get here; handing the whole page
/// to PHP instead re-rendered every card in PHP (~1 s each, 5-25 s fills).
fn grouped_cards_native() -> bool {
    match std::env::var("VAAK_MENTIONS_GROUPED_NATIVE") {
        Ok(v) if !v.trim().is_empty() => !matches!(v.trim().to_ascii_lowercase().as_str(), "0" | "false" | "off" | "no"),
        _ => true,
    }
}

/// Pages holding a favourite/reblog group that PHP paints when grouped cards
/// are switched back to PHP. This uses only the envelope, before identity or
/// status alias facts are loaded.
fn page_needs_php_grouped_cards(items: &[Value]) -> bool {
    group_notification_rows_with_facts(items, &GroupingFacts::default())
        .iter()
        .any(|grouped| grouped.count > 1 && grouped.row.get("status").is_some_and(Value::is_object))
}

/// Build Mentions fill HTML from the warm Redis list (404-equivalent via Result miss).
pub async fn mentions_html_fill(
    cfg: &Config,
    owner_user_id: i64,
    limit: i64,
    types: &[String],
    max_id: Option<&str>,
) -> Result<Option<MentionsHtmlReport>> {
    let limit = limit.clamp(1, 60);
    let mut redis = crate::redis_util::connect(&cfg.redis_url).await?;
    let selected = html_page_selected(&mut redis, owner_user_id, limit, types, max_id).await?;
    if selected.is_none() && !db_page_enabled() {
        return Ok(None);
    }
    // Rollback switch only: with VAAK_MENTIONS_GROUPED_NATIVE=0, grouped
    // like/boost pages go back to PHP. Decided from the raw envelope before
    // opening a database connection.
    if let Some(page) = selected.as_ref() {
        if !grouped_cards_native() && page_needs_php_grouped_cards(&page.items) {
            return Ok(None);
        }
    }
    let policy_db = crate::db::notif_reused(&cfg.database_url).await?;
    let mut report = match selected {
        Some(page) => page,
        None => {
            // Cold list: read the page here instead of a PHP hydrate plus a
            // PHP paint of every nested card.
            let Some(page) = html_page_from_database(&policy_db, &mut redis, owner_user_id, limit, types, max_id).await? else {
                return Ok(None);
            };
            if !grouped_cards_native() && page_needs_php_grouped_cards(&page.items) {
                return Ok(None);
            }
            page
        }
    };
    let phyrian = max_id.is_none() && types.is_empty();
    let ((), pending) = tokio::try_join!(
        require_active_owner(&policy_db, owner_user_id),
        async {
            if phyrian {
                let pending: bool = policy_db.query_one(
                    "SELECT EXISTS(SELECT 1 FROM phyrian_requests WHERE to_owner_id::bigint=$1 AND status='pending')",
                    &[&owner_user_id],
                ).await?.get(0);
                Ok(pending)
            } else {
                Ok(false)
            }
        },
    )?;
    // A pending first-All Phyrian offer still needs the actual PHP producer.
    if pending { return Ok(None); }
    crate::audience::filter_notifications(&policy_db, owner_user_id, &mut report.items).await?;
    // The warm head is PHP-built; Nostr cards get the stored note (links,
    // media, quotes) and the notifier's Nostr profile here.
    crate::nostr::notif::dress_entities(&policy_db, owner_user_id, &mut report.items).await;

    // Replies and quote-boosts need the signed-in actor or the ⋯ menu is omitted.
    let viewer_actor = active_viewer_actor(&policy_db, owner_user_id).await?;
    if let Ok(moderation) = crate::hidden::load_viewer_moderation(&policy_db, owner_user_id).await {
        for item in report.items.iter_mut() {
            if let Some(st) = item.get_mut("status") {
                notif_embed::stamp_viewer_moderation_tree(st, &moderation);
            }
        }
    }
    // Notification envelopes do not carry this viewer's fav/boost/bookmark.
    let mut nested = Vec::new();
    let mut nested_at = Vec::new();
    for (idx, item) in report.items.iter().enumerate() {
        if let Some(st) = item.get("status").filter(|v| v.is_object()) {
            nested.push(st.clone());
            nested_at.push(idx);
        }
    }
    if !nested.is_empty() {
        let _ = crate::interaction_flags::apply_to_statuses(
            &policy_db,
            owner_user_id,
            &mut nested,
        )
        .await;
        crate::nostr::act::stamp_viewer_flags(&policy_db, owner_user_id, &mut nested).await;
        let _ = crate::home_hydrate_ranked::attach_bsky_link_facets(&policy_db, &mut nested).await;
        let _ = crate::home_hydrate_ranked::attach_ask_identities(&policy_db, &mut nested).await;
        let _ = crate::status_emoji::attach_custom_emojis(&policy_db, &mut nested).await;
        for (idx, st) in nested_at.into_iter().zip(nested) {
            if let Some(slot) = report.items[idx].get_mut("status") {
                *slot = st;
            }
        }
    }

    let mut html = String::with_capacity(report.items.len() * 800);
    let next_max_id = report.next_max_id.clone();

    // Facts are presentation-only. The last awaited grant covers both the
    // original status and any canonical alias before HTML is returned.
    let (following, facts) = tokio::try_join!(
        async { Ok::<_, anyhow::Error>(load_viewer_follows_on(&policy_db, owner_user_id, &viewer_actor).await) },
        grouping_facts(&policy_db, &report.items),
    )?;
    anyhow::ensure!(active_viewer_actor(&policy_db, owner_user_id).await? == viewer_actor, "notification owner actor changed");
    final_page_admission(&policy_db, owner_user_id, &mut report.items, &facts).await?;
    let tip_id = report.items.iter().find_map(|item| {
        let raw = item.get("id")?.as_str()?;
        let kind = item.get("type").and_then(Value::as_str).unwrap_or("");
        let digits = digits_only(raw);
        (!raw.starts_with("phyrian") && !kind.starts_with("phyrian_") && !digits.is_empty()).then_some(digits)
    }).unwrap_or_default();

    let grouped_rows = group_notification_rows_with_facts(&report.items, &facts);
    // Grouped stacks use the same lean nested card as single like rows. Only
    // the rollback switch sends them back to PHP (after alias facts merged rows).
    if !grouped_cards_native()
        && grouped_rows.iter().any(|grouped| grouped.count > 1 && grouped.row.get("status").is_some_and(Value::is_object))
    {
        return Ok(None);
    }
    // Fragment cache is a side effect of a page we actually return. A miss
    // must not publish HTML that skipped the final audience grant.
    {
        let mut embeds = Vec::new();
        for item in &report.items {
            if !item.is_object() {
                continue;
            }
            if let Some(st) = item.get("status").filter(|v| v.is_object()) {
                let n_type = item.get("type").and_then(|v| v.as_str()).unwrap_or("");
                let hide = matches!(n_type, "mention" | "quote");
                let uri = st
                    .get("uri")
                    .and_then(|v| v.as_str())
                    .or_else(|| st.get("url").and_then(|v| v.as_str()))
                    .unwrap_or("")
                    .trim_end_matches('/');
                let sid = st.get("id").and_then(|v| v.as_str()).unwrap_or("");
                let fav = st.get("favourited").and_then(|v| v.as_bool()).unwrap_or(false);
                let reblog = st.get("reblogged").and_then(|v| v.as_bool()).unwrap_or(false);
                let bookmarked = st.get("bookmarked").and_then(|v| v.as_bool()).unwrap_or(false);
                if !uri.is_empty() {
                    let key = notif_embed::frag_key(owner_user_id, uri, hide, fav, reblog, bookmarked, sid);
                    let frag = paint_lean_embed_from(st, hide, "mentions", &viewer_actor, true);
                    embeds.push((key, frag));
                }
            }
        }
        let _ = notif_embed::set_embed_html_many(&mut redis, &embeds).await;
    }
    // Like/boost avatar-stack grouping (0.7.3) — parity with PHP stream.
    for grouped in grouped_rows {
        let card = if grouped.count > 1 {
            paint_grouped_card(&grouped, &viewer_actor)
        } else {
            paint_notif_card_follows(&grouped.row, &viewer_actor, &following)
        };
        html.push_str(&tag_notif_card(card, &grouped.row, &facts));
    }

    let has_more = report.has_more.unwrap_or(report.primary_count as i64 >= limit) && !next_max_id.is_empty();
    Ok(Some(MentionsHtmlReport {
        html,
        next_max_id,
        has_more,
        tip_id,
        count: report.items.len(),
        source: if report.source.is_empty() {
            "axum-mentions-html".into()
        } else {
            format!("axum-mentions-html:{}", report.source)
        },
        redis_key: report.redis_key,
    }))
}

#[cfg(test)]
#[path = "mentions_html_tests.rs"]
mod tests;

#[cfg(test)]
#[path = "notif_page_bench.rs"]
mod notif_page_bench;

#[cfg(test)]
#[path = "mentions_html_cold_db.rs"]
mod mentions_html_cold_db;
