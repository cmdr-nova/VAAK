//! Local mkultra profile tab HTML fill (0.7.18).
//!
//! Parity with PHP `ap_local_profile_tab_page` + lean Home paint, so own and
//! peer local Profiles use the same action bar as Home.

use anyhow::{Context, Result};
use serde_json::{json, Value};
use tokio_postgres::Client;

use crate::config::Config;
use crate::db;
use crate::notif_embed::paint_lean_feed_card_opts;
use crate::self_thread::{
    missing_self_reply_parent_uris, paint_feed_units, plan_feed_paint_units,
};

const DEFAULT_AVATAR: &str = "https://mkultra.monster/img/avatar/local-default.webp";
const LOCAL_ACTOR_PREFIX: &str = "https://mkultra.monster/users/";

/// Canonical PHP profile selection is an Announce ledger page. Preserve the
/// complete selected SQL row and its ordinal before any materialization or
/// audience/card omission; presentation cannot change the consumed cursor.
async fn fetch_profile_boost_sources(
    db: &Client,
    actor_key: &str,
    actor_url: &str,
    limit: i64,
    offset: i64,
) -> Result<Vec<Value>> {
    let actor_key = actor_key.trim().to_ascii_lowercase();
    if actor_key.is_empty() { return Ok(Vec::new()); }
    let canonical_actor = format!("{LOCAL_ACTOR_PREFIX}{}", urlencoding_encode(&actor_key));
    let requested_actor = actor_url.trim().trim_end_matches('/');
    let actor = if requested_actor.is_empty() { canonical_actor.as_str() } else { requested_actor };
    let actor_slash = format!("{actor}/");
    let rows = db.query(
        "SELECT to_jsonb(profile_events) FROM (
           SELECT DISTINCT ON (object_id) * FROM events
           WHERE type = 'Announce' AND (actor_id = $1 OR actor_id = $2)
           ORDER BY object_id,
             CASE WHEN action_taken = 'boost_ok' THEN 0 ELSE 1 END,
             created_at DESC, id DESC
         ) AS profile_events
         ORDER BY created_at DESC, id DESC LIMIT $3 OFFSET $4",
        &[&actor, &actor_slash, &limit, &offset],
    ).await.context("select canonical local profile Announce ledger")?;
    Ok(rows.into_iter().map(|row| row.get(0)).collect())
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

#[derive(Debug, Clone)]
pub struct ProfileHtmlReport {
    pub html: String,
    pub count: usize,
    pub has_more: bool,
    pub next_offset: usize,
    pub source: String,
}

/// Parse `https://mkultra.monster/users/{username}` → lowercase username.
fn parse_local_actor(actor_url: &str) -> Option<String> {
    let trimmed = actor_url.trim().trim_end_matches('/');
    let rest = trimmed.strip_prefix(LOCAL_ACTOR_PREFIX)?;
    if rest.is_empty() || rest.contains('/') {
        return None;
    }
    let key = rest.to_ascii_lowercase();
    if !key
        .chars()
        .all(|c| c.is_ascii_alphanumeric() || c == '_')
    {
        return None;
    }
    Some(key)
}

fn format_published(raw: &str) -> String {
    let t = raw.trim();
    if t.is_empty() {
        return chrono::Utc::now()
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(t) {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S.000Z")
            .to_string();
    }
    // PG timestamp without TZ → treat as UTC.
    let normalized = t.replace(' ', "T");
    if let Ok(dt) = chrono::NaiveDateTime::parse_from_str(&normalized, "%Y-%m-%dT%H:%M:%S%.f") {
        return dt.format("%Y-%m-%dT%H:%M:%S.000Z").to_string();
    }
    if let Ok(dt) = chrono::NaiveDateTime::parse_from_str(&normalized, "%Y-%m-%dT%H:%M:%S") {
        return dt.format("%Y-%m-%dT%H:%M:%S.000Z").to_string();
    }
    format!("{}Z", normalized.trim_end_matches('Z'))
}

fn empty_account(actor_url: &str, username: &str, display: &str, avatar: &str) -> Value {
    let owned = crate::actor_warm::account_media_url(avatar, actor_url);
    let av = owned.as_deref().unwrap_or(DEFAULT_AVATAR);
    json!({
        "id": actor_url,
        "username": username,
        "acct": username,
        "display_name": display,
        "locked": false,
        "bot": false,
        "discoverable": false,
        "group": false,
        "created_at": chrono::Utc::now().format("%Y-%m-%dT%H:%M:%S.000Z").to_string(),
        "note": "",
        "url": actor_url,
        "uri": actor_url,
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

/// Mastodon-style video attachments need an image poster; browsers ignore an
/// MP4 used directly as `<video poster>`. Keep profile tabs in parity with the
/// Home hydrate path.
fn guess_video_preview(url: &str) -> Option<String> {
    let re = regex::Regex::new(
        r"(?i)^(https://.+)/original/([^/?#]+)\.(mp4|m4v|mov|webm)([?#].*)?$",
    ).ok()?;
    let c = re.captures(url)?;
    Some(format!("{}/small/{}.png", &c[1], &c[2]))
}

fn media_from_raw_create(raw: &str) -> Vec<Value> {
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
            .and_then(|v| {
                v.as_str()
                    .map(str::to_string)
                    .or_else(|| v.get("href").and_then(|h| h.as_str()).map(str::to_string))
            })
            .unwrap_or_default();
        if !url.starts_with("https://") {
            continue;
        }
        let mt = att
            .get("mediaType")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .to_ascii_lowercase();
        let atype = att.get("type").and_then(|v| v.as_str()).unwrap_or("");
        let kind = if crate::library::card::is_model(&url, &mt) {
            "unknown"
        } else if mt.starts_with("video/") || atype.eq_ignore_ascii_case("Video") {
            "video"
        } else if mt.starts_with("audio/") || atype.eq_ignore_ascii_case("Audio") {
            "audio"
        } else {
            "image"
        };
        let preview = if kind == "video" {
            guess_video_preview(&url)
        } else if kind == "unknown" {
            None
        } else {
            Some(url.clone())
        };
        out.push(json!({
            "id": url,
            "type": kind,
            "url": url,
            "preview_url": preview.unwrap_or_default(),
            "remote_url": Value::Null,
            "preview_remote_url": Value::Null,
            "text_url": Value::Null,
            "description": Value::Null,
            "blurhash": Value::Null,
        }));
    }
    out
}

struct OutboxPaintRow {
    id: String,
    published: String,
    content: String,
    raw_create_json: String,
    in_reply_to: String,
    local_id: Option<i64>,
    spoiler_text: String,
    sensitive: bool,
    visibility: String,
    content_text: String,
    pinned: bool,
    ask_actor: String,
    ask_question: String,
    ask_answer: String,
    quote_object: String,
}

/// Quote metadata lives in the canonical raw Create payload, not in
/// `masto_statuses`; keep profile rendering in parity with timeline rendering.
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

async fn load_viewer_actor(db: &Client, owner_id: i64) -> Result<String> {
    let row = db
        .query_opt(
            "SELECT COALESCE(NULLIF(trim(actor_id), ''), ''), COALESCE(username, '')
             FROM ap_users WHERE id = $1::bigint LIMIT 1",
            &[&owner_id],
        )
        .await
        .context("select viewer ap_users")?;
    let Some(row) = row else {
        return Ok(String::new());
    };
    let actor_id: String = row.get(0);
    if actor_id.starts_with("https://") {
        return Ok(actor_id.trim_end_matches('/').to_string());
    }
    let username: String = row.get(1);
    if username.is_empty() {
        return Ok(String::new());
    }
    Ok(format!(
        "{}{}",
        LOCAL_ACTOR_PREFIX,
        username.to_ascii_lowercase()
    ))
}

async fn load_profile_account(db: &Client, username: &str, actor_url: &str) -> Value {
    let mut display = username.to_string();
    let mut avatar = DEFAULT_AVATAR.to_string();
    if let Ok(Some(row)) = db
        .query_opt(
            "SELECT COALESCE(name, ''), COALESCE(icon_url, '')
             FROM actor_profile WHERE lower(actor_key) = lower($1) LIMIT 1",
            &[&username],
        )
        .await
    {
        let name: String = row.get(0);
        let icon: String = row.get(1);
        if !name.trim().is_empty() {
            display = name.trim().to_string();
        }
        if icon.starts_with("https://") {
            avatar = icon;
        }
    }
    empty_account(actor_url, username, &display, &avatar)
}

/// Resolve local quote targets in one bounded query so profile quote cards
/// show the quoted post body/media instead of only a transport URL.
async fn hydrate_local_quote_targets(db: &Client, statuses: &mut [Value]) -> Result<()> {
    let mut targets = Vec::new();
    for st in statuses.iter() {
        if let Some(uri) = st
            .get("quote")
            .and_then(|q| q.get("quoted_status"))
            .and_then(|q| q.get("uri"))
            .and_then(|v| v.as_str())
            .filter(|u| !u.trim().is_empty())
        {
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
    let bsky_quotes = crate::home_hydrate_ranked::fetch_bsky_map_for_targets(db, &bsky_targets)
        .await
        .unwrap_or_default();
    let local_targets: Vec<String> = targets
        .iter()
        .filter(|target| target.starts_with(LOCAL_ACTOR_PREFIX))
        .cloned()
        .collect();
    let rows = db.query(
        "SELECT id, COALESCE(content, ''), COALESCE(raw_create_json, '') FROM outbox_notes WHERE id = ANY($1) AND COALESCE(visibility, 'public') IN ('public','unlisted')",
        &[&local_targets],
    ).await.context("select local quote targets")?;
    let mut by_target = std::collections::HashMap::new();
    for row in rows {
        let id: String = row.get(0);
        let id = id.trim_end_matches('/').to_string();
        let username = id.strip_prefix(LOCAL_ACTOR_PREFIX)
            .and_then(|rest| rest.split('/').next()).unwrap_or("quoted");
        let media = media_from_raw_create(&row.get::<_, String>(2));
        by_target.insert(id.clone(), json!({
            "id": id,
            "uri": id,
            "url": id,
            "content": row.get::<_, String>(1),
            "account": empty_account(&format!("{LOCAL_ACTOR_PREFIX}{username}"), username, username, DEFAULT_AVATAR),
            "media_attachments": media,
        }));
    }
    for (target, bsky) in bsky_quotes {
        let mut quoted = crate::home_hydrate_ranked::materialize_bsky(&bsky);
        // Keep the canonical at:// URI for identity/actions, but make the
        // quote card itself resolve inside VAAK rather than opening Bluesky.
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
            .trim_end_matches('/');
        if let Some(quoted) = by_target.get(target) {
            st["quote"]["quoted_status"] = quoted.clone();
            st["vaak_quote_preview"] = quoted.clone();
        }
        crate::quote_media::rehome_flattened_quote_media(st);
    }
    crate::home_hydrate_ranked::refresh_local_accounts(db, statuses).await?;
    Ok(())
}

async fn fetch_outbox_tab(
    db: &Client,
    prefix: &str,
    tab: &str,
    limit: i64,
    offset: i64,
) -> Result<Vec<OutboxPaintRow>> {
    let like = crate::profile_source::outbox_prefix_pattern(prefix);
    // Match the PHP profile page provider. NULL and blank in_reply_to are
    // posts, and so is a self-reply (a thread continuation), which the
    // self-thread planner below groups under its parent. Every reply,
    // self-replies included, is on Replies. LIMIT/OFFSET apply after that.
    let rows = match tab {
        "media" => {
            db.query(
                "SELECT id, COALESCE(published::text, ''), COALESCE(content, ''),
                        COALESCE(raw_create_json, ''), COALESCE(in_reply_to, '')
                 FROM outbox_notes
                 WHERE id LIKE $1 ESCAPE '!' AND COALESCE(visibility, 'public') = 'public' AND raw_create_json LIKE '%\"attachment\"%'
                 ORDER BY published DESC
                 LIMIT $2 OFFSET $3",
                &[&like, &limit, &offset],
            )
            .await
            .context("select outbox media tab")?
        }
        "replies" => {
            debug_assert_eq!(
                crate::profile_source::PROFILE_REPLIES_REPLY_SQL,
                "TRIM(COALESCE(in_reply_to, '')) <> ''"
            );
            db.query(
                "SELECT id, COALESCE(published::text, ''), COALESCE(content, ''),
                        COALESCE(raw_create_json, ''), COALESCE(in_reply_to, '')
                 FROM outbox_notes
                 WHERE id LIKE $1 ESCAPE '!' AND COALESCE(visibility, 'public') = 'public'
                   AND TRIM(COALESCE(in_reply_to, '')) <> ''
                 ORDER BY published DESC
                 LIMIT $2 OFFSET $3",
                &[&like, &limit, &offset],
            )
            .await
            .context("select outbox replies tab")?
        }
        _ => {
            debug_assert_eq!(
                crate::profile_source::PROFILE_POSTS_REPLY_SQL,
                "(TRIM(COALESCE(in_reply_to, '')) = '' OR TRIM(in_reply_to) LIKE (rtrim($1, '%') || 'notes/%') ESCAPE '!')"
            );
            db.query(
                "SELECT id, COALESCE(published::text, ''), COALESCE(content, ''),
                        COALESCE(raw_create_json, ''), COALESCE(in_reply_to, '')
                 FROM outbox_notes
                 WHERE id LIKE $1 ESCAPE '!' AND COALESCE(visibility, 'public') = 'public'
                   AND (TRIM(COALESCE(in_reply_to, '')) = '' OR TRIM(in_reply_to) LIKE (rtrim($1, '%') || 'notes/%') ESCAPE '!')
                 ORDER BY published DESC
                 LIMIT $2 OFFSET $3",
                &[&like, &limit, &offset],
            )
            .await
            .context("select outbox posts tab")?
        }
    };

    let mut out = Vec::with_capacity(rows.len());
    let mut note_ids = Vec::new();
    for row in &rows {
        let id: String = row.get(0);
        note_ids.push(id.trim_end_matches('/').to_string());
        note_ids.push(format!("{}/", id.trim_end_matches('/')));
        out.push(OutboxPaintRow {
            id,
            published: row.get(1),
            content: row.get(2),
            raw_create_json: row.get(3),
            in_reply_to: row.get(4),
            local_id: None,
            spoiler_text: String::new(),
            sensitive: false,
            visibility: "public".into(),
            content_text: String::new(),
            pinned: false,
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: String::new(),
        });
    }
    if note_ids.is_empty() {
        return Ok(out);
    }

    // PHP profile parity: resolve structured Ask context from the same
    // mentions/ap_asks records used by the canonical Ask card renderer.
    let mut asks: std::collections::HashMap<String, (String, String, String)> = std::collections::HashMap::new();
    if let Ok(rows) = db.query(
        "SELECT object_id, COALESCE(ask_actor,''), COALESCE(ask_question,''), COALESCE(ask_answer,'')
         FROM mentions WHERE object_id = ANY($1) AND deleted_at IS NULL AND ask_question <> '' ORDER BY id DESC",
        &[&note_ids],
    ).await {
        for row in rows {
            let key: String = row.get::<_, String>(0).trim_end_matches('/').to_string();
            asks.entry(key).or_insert((row.get(1), row.get(2), row.get(3)));
        }
    }
    if let Ok(rows) = db.query(
        "SELECT answer_note_id, COALESCE(asker_actor,''), COALESCE(question,'')
         FROM ap_asks WHERE answer_note_id = ANY($1) ORDER BY id DESC",
        &[&note_ids],
    ).await {
        for row in rows {
            let key: String = row.get::<_, String>(0).trim_end_matches('/').to_string();
            asks.entry(key).or_insert((row.get(1), row.get(2), String::new()));
        }
    }
    for row in &mut out {
        if let Some((actor, question, answer)) = asks.get(row.id.trim_end_matches('/')) {
            row.ask_actor = actor.clone();
            row.ask_question = question.clone();
            row.ask_answer = answer.clone();
        }
    }
    note_ids.sort();
    note_ids.dedup();

    let masto = db
        .query(
            "SELECT note_id, local_id::bigint, COALESCE(spoiler_text, ''), COALESCE(sensitive, 0)::bigint,
                    COALESCE(visibility, 'public'), COALESCE(content_text, '')
             FROM masto_statuses
             WHERE note_id = ANY($1)",
            &[&note_ids],
        )
        .await
        .context("select masto_statuses for profile")?;

    let mut by_note: std::collections::HashMap<String, (i64, String, bool, String, String)> =
        std::collections::HashMap::new();
    let mut local_ids: Vec<i64> = Vec::new();
    for row in masto {
        let note_id: String = row.get(0);
        let local_id: i64 = row.get(1);
        // The projection accepts both declared INTEGER and BIGINT schemas.
        let sens_i: i64 = row.get(3);
        let key = note_id.trim_end_matches('/').to_string();
        by_note.insert(
            key,
            (
                local_id,
                row.get(2),
                sens_i != 0,
                row.get(4),
                row.get(5),
            ),
        );
        local_ids.push(local_id);
    }

    let mut pinned: std::collections::HashSet<i64> = std::collections::HashSet::new();
    if !local_ids.is_empty() {
        if let Ok(prows) = db
            .query(
                "SELECT status_local_id FROM masto_pins WHERE status_local_id = ANY($1)",
                &[&local_ids],
            )
            .await
        {
            for prow in prows {
                let lid: i64 = prow.get(0);
                pinned.insert(lid);
            }
        }
    }

    for row in &mut out {
        let key = row.id.trim_end_matches('/').to_string();
        if let Some((lid, spoiler, sens, vis, ctext)) = by_note.get(&key) {
            row.local_id = Some(*lid);
            row.spoiler_text = spoiler.clone();
            row.sensitive = *sens;
            row.visibility = vis.clone();
            row.content_text = ctext.clone();
            row.quote_object = quote_target_from_raw_create(&row.raw_create_json);
            row.pinned = pinned.contains(lid);
        }
    }
    Ok(out)
}

fn materialize_outbox_status(row: &OutboxPaintRow, account: &Value) -> Value {
    let created = format_published(&row.published);
    let content = if !row.content.trim().is_empty() {
        row.content.clone()
    } else if !row.content_text.trim().is_empty() {
        format!("<p>{}</p>", html_escape_text(&row.content_text))
    } else {
        String::new()
    };
    let sid = row
        .local_id
        .map(|n| n.to_string())
        .unwrap_or_else(|| row.id.clone());
    let uri = row.id.trim_end_matches('/');
    // Same typed shape as Home / Local / Federated (vaak-types).
    let mut typed = vaak_types::TimelineStatus::base(&sid, &created, &content, uri, uri, account.clone());
    typed.sensitive = row.sensitive || !row.spoiler_text.trim().is_empty();
    typed.spoiler_text = row.spoiler_text.clone();
    if !row.visibility.is_empty() {
        typed.visibility = row.visibility.clone();
    }
    typed.pinned = row.pinned;
    let (media, bad) = vaak_types::TimelineStatus::media_from_values(media_from_raw_create(&row.raw_create_json));
    for e in bad {
        tracing::warn!(%uri, error = %e, "profile media dropped: not a timeline shape");
    }
    typed.media_attachments = media;
    let mut st = typed.to_value();
    if !row.ask_question.trim().is_empty() {
        st["vaak_ask"] = json!({
            "ask_actor": row.ask_actor,
            "ask_question": row.ask_question,
            "ask_answer": row.ask_answer,
        });
    }
    if !row.quote_object.trim().is_empty() {
        let target = row.quote_object.trim().trim_end_matches('/');
        let quoted_account = empty_account(target, "quoted", "Quoted post", DEFAULT_AVATAR);
        // Placeholder until hydrate_local_quote_targets fills the quoted post.
        let mut stub = vaak_types::TimelineStatus::base(target, "", "", target, target, quoted_account);
        stub.card = serde_json::from_value(json!({"url": target, "title": "Quoted post", "description": "Open quoted post", "provider_name": "VAAK", "type": "link"})).ok();
        let quoted = stub.to_value();
        st["vaak_quote_preview"] = quoted.clone();
        st["quote"] = json!({"state": "accepted", "quoted_status": quoted, "quoted_status_id": target});
        st["quote_approval"] = json!({"automatic": ["public"], "manual": [], "current_user": "automatic"});
    }
    let parent = row.in_reply_to.trim().trim_end_matches('/');
    if !parent.is_empty() && parent.starts_with("https://") {
        st["vaak_in_reply_to_url"] = json!(parent);
        if let Some((child_actor, _)) = row.id.rsplit_once("/notes/") {
            if let Some((parent_actor, _)) = parent.rsplit_once("/notes/") {
                if child_actor == parent_actor {
                    st["vaak_self_thread"] = json!(true);
                    st["in_reply_to_id"] = json!(parent);
                    if let Some(acct_id) = account.get("id").cloned() {
                        st["in_reply_to_account_id"] = acct_id;
                    }
                }
            }
        }
    }
    st
}

fn html_escape_text(s: &str) -> String {
    s.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

/// Build local profile tab HTML (posts / replies / media / boosts).
/// Boosts tab page for the complete profile bridge: the durable
/// `masto_reblogs` history (Fediverse, local, Bluesky, RSS, Nostr) painted with
/// the lean Home card, one source slot per row. The Announce ledger in
/// `events` only keeps the retention window and never held Bluesky reposts.
pub(crate) struct LeanBoostPage {
    pub cards: Vec<(usize, String)>,
    pub source_count: usize,
    pub next_offset: i64,
    pub has_more: bool,
}

const BOOST_SLOT_KEY: &str = "vaak_profile_slot";

pub(crate) async fn lean_boost_page(
    db: &Client,
    actor_url: &str,
    viewer_owner_id: i64,
    limit: i64,
    offset: i64,
) -> Result<LeanBoostPage> {
    let offset = offset.max(0);
    let (slots, has_more) = crate::home_hydrate_ranked::load_profile_boost_slots(
        db,
        actor_url,
        viewer_owner_id,
        limit,
        offset,
    )
    .await?;
    let source_count = slots.len();
    let mut statuses: Vec<Value> = Vec::new();
    for (slot, item) in slots.into_iter().enumerate() {
        if let Some(mut st) = item {
            st[BOOST_SLOT_KEY] = json!(slot);
            statuses.push(st);
        }
    }
    let viewer_actor = if viewer_owner_id > 0 {
        load_viewer_actor(db, viewer_owner_id).await?
    } else {
        String::new()
    };
    if !statuses.is_empty() {
        let _ = hydrate_local_quote_targets(db, &mut statuses).await;
        let _ = crate::home_hydrate_ranked::hydrate_local_quote_targets(db, &mut statuses).await;
        let _ = crate::interaction_flags::apply_to_statuses(db, viewer_owner_id, &mut statuses).await;
        if viewer_owner_id > 0 {
            if let Ok(moderation) = crate::hidden::load_viewer_moderation(db, viewer_owner_id).await {
                crate::notif_embed::stamp_viewer_moderation(&mut statuses, &moderation);
            }
        }
        let _ = crate::link_preview::attach_cached_cards(db, &mut statuses).await;
        let _ = crate::home_hydrate_ranked::attach_polls(db, &mut statuses, &viewer_actor).await;
        let _ = crate::home_hydrate_ranked::attach_bsky_link_facets(db, &mut statuses).await;
        let _ = crate::home_hydrate_ranked::attach_ask_identities(db, &mut statuses).await;
        let _ = crate::status_emoji::attach_custom_emojis(db, &mut statuses).await;
        let mut hidden = crate::hidden::load_timeline_hidden_sets(db, viewer_owner_id).await?;
        crate::audience::filter_statuses(db, viewer_owner_id, crate::audience::Surface::Profile, &mut statuses).await?;
        let selected: Vec<String> = statuses
            .iter()
            .filter_map(|status| status.get("uri").and_then(Value::as_str).map(str::to_owned))
            .collect();
        crate::hidden::load_ordinary_owned_notes(db, viewer_owner_id, &selected, &mut hidden).await?;
        statuses.retain(|st| !crate::hidden::ordinary_status_hidden_on_profile(st, &hidden));
    }
    let mut cards = Vec::with_capacity(statuses.len());
    for mut st in statuses {
        let Some(slot) = st
            .as_object_mut()
            .and_then(|obj| obj.remove(BOOST_SLOT_KEY))
            .and_then(|v| v.as_u64())
            .map(|v| v as usize)
            .filter(|slot| *slot < source_count)
        else {
            continue;
        };
        let html = paint_lean_feed_card_opts(&st, "remote_profile", &viewer_actor);
        if !html.trim().is_empty() {
            cards.push((slot, html));
        }
    }
    // Source order, one card per slot (the bridge checks strictly increasing ordinals).
    cards.sort_by_key(|(slot, _)| *slot);
    cards.dedup_by_key(|(slot, _)| *slot);
    Ok(LeanBoostPage {
        cards,
        source_count,
        next_offset: offset + source_count as i64,
        has_more,
    })
}

pub async fn profile_html_fill(
    cfg: &Config,
    viewer_owner_id: i64,
    actor_url: &str,
    tab: &str,
    limit: i64,
    offset: i64,
) -> Result<Option<ProfileHtmlReport>> {
    // The legacy lean route cannot establish a guest presentation capability.
    // Public guest callers use PHP until the private read-only profile path is
    // independently bound and verified.
    if viewer_owner_id <= 0 { return Ok(None); }
    let Some(username) = parse_local_actor(actor_url) else {
        return Ok(None);
    };
    let actor = format!("{LOCAL_ACTOR_PREFIX}{username}");
    let mut tab = tab.trim().to_ascii_lowercase();
    if !matches!(tab.as_str(), "posts" | "replies" | "boosts" | "media") {
        tab = "posts".into();
    }
    let limit = limit.clamp(1, 50);
    let offset = offset.max(0);
    let fetch_n = limit + 1;

    let db = db::connect(&cfg.database_url).await?;
    let viewer_actor = if viewer_owner_id > 0 {
        load_viewer_actor(&db, viewer_owner_id).await?
    } else {
        String::new()
    };
    let account = load_profile_account(&db, &username, &actor).await;
    let prefix = format!("{actor}/");

    let mut statuses: Vec<Value> = Vec::new();
    let mut has_more = false;
    let mut boost_cursor: Option<i64> = None;

    if tab == "boosts" {
        // Durable masto_reblogs history, hydrated like Home/Local (RSS, Bluesky,
        // cached Fediverse creates). The cursor counts source rows, including
        // ones skipped because the original is not cached.
        let page = crate::home_hydrate_ranked::load_profile_boost_page(
            &db,
            &actor,
            viewer_owner_id,
            limit,
            offset,
        )
        .await?;
        statuses = page.statuses;
        has_more = page.has_more;
        boost_cursor = Some(page.next_offset);
    } else {
        let mut rows = fetch_outbox_tab(&db, &prefix, &tab, fetch_n, offset).await?;
        if rows.len() as i64 > limit {
            has_more = true;
            rows.truncate(limit as usize);
        }
        for row in &rows {
            statuses.push(materialize_outbox_status(row, &account));
        }
    }

    if statuses.is_empty() {
        // An empty Axum body makes PHP fall back to the short Announce list.
        // Keep the source cursor on the wire when this page had nothing to paint.
        if tab == "boosts" {
            if has_more || offset > 0 {
                return Ok(Some(ProfileHtmlReport {
                    html: "<!--profile-boosts-skip-->".into(),
                    count: 0,
                    has_more,
                    next_offset: boost_cursor.unwrap_or(offset).max(0) as usize,
                    source: "axum-profile-html".into(),
                }));
            }
            return Ok(Some(ProfileHtmlReport {
                html: "<div class=\"empty\">No boosts yet.</div>".into(),
                count: 0,
                has_more: false,
                next_offset: 0,
                source: "axum-profile-html".into(),
            }));
        }
        return Ok(None);
    }

    let _ = hydrate_local_quote_targets(&db, &mut statuses).await;
    // Profile timelines have a separate painter from Home/Local/Federated.
    // Reuse the canonical quote resolver so remote Fediverse targets already
    // present in the event cache render as full posts here too.
    let _ = crate::home_hydrate_ranked::hydrate_local_quote_targets(&db, &mut statuses).await;

    // Live fav/boost/bookmark from masto_* (same as Home lean / Ice Cubes, 0.7.19).
    // owner 0 still clears baked flags so a signed-out profile does not keep
    // another account's like or boost.
    let _ = crate::interaction_flags::apply_to_statuses(&db, viewer_owner_id, &mut statuses).await;
    if viewer_owner_id > 0 {
        if let Ok(moderation) =
            crate::hidden::load_viewer_moderation(&db, viewer_owner_id).await
        {
            crate::notif_embed::stamp_viewer_moderation(&mut statuses, &moderation);
        }
    }
    // Cached OG/YouTube cards (PHP `ap_link_preview_card_for_status_text` parity).
    let _ = crate::link_preview::attach_cached_cards(&db, &mut statuses).await;

    // Self-thread: nest reply under parent when both are local own-notes.
    let mut extra_parents = std::collections::HashMap::new();
    if tab == "posts" {
        let need = missing_self_reply_parent_uris(&statuses);
        if !need.is_empty() {
            if let Ok(fetched) = fetch_outbox_statuses_by_uris(&db, &need).await {
                extra_parents = fetched;
            }
            let _ = crate::interaction_flags::apply_to_status_map(
                &db,
                viewer_owner_id,
                &mut extra_parents,
            )
            .await;
        }
        // Point in_reply_to_id at parent status id when parent is present.
        crate::home_hydrate_ranked::link_outbox_reply_ids(&mut statuses);
    }
    let _ = crate::home_hydrate_ranked::attach_polls(&db, &mut statuses, &viewer_actor).await;
    let _ = crate::home_hydrate_ranked::attach_bsky_link_facets(&db, &mut statuses).await;
    let _ = crate::home_hydrate_ranked::attach_ask_identities(&db, &mut statuses).await;
    let _ = crate::status_emoji::attach_custom_emojis(&db, &mut statuses).await;
    if !extra_parents.is_empty() {
        let keys: Vec<String> = extra_parents.keys().cloned().collect();
        let mut vals = Vec::with_capacity(keys.len());
        for key in &keys {
            if let Some(value) = extra_parents.remove(key) {
                vals.push(value);
            }
        }
        let _ = crate::home_hydrate_ranked::attach_polls(&db, &mut vals, &viewer_actor).await;
        let _ = crate::home_hydrate_ranked::attach_ask_identities(&db, &mut vals).await;
        let _ = crate::status_emoji::attach_custom_emojis(&db, &mut vals).await;
        for (key, value) in keys.into_iter().zip(vals) {
            extra_parents.insert(key, value);
        }
    }
    // Apply after quote and self-thread hydration, including off-page parents.
    let source_count = statuses.len();
    let mut hidden = crate::hidden::load_timeline_hidden_sets(&db, viewer_owner_id).await?;
    crate::audience::filter_statuses(&db, viewer_owner_id, crate::audience::Surface::Profile, &mut statuses).await?;
    let selected:Vec<String> = statuses.iter().filter_map(|status|status.get("uri").and_then(Value::as_str).map(str::to_owned)).collect();
    crate::hidden::load_ordinary_owned_notes(&db, viewer_owner_id, &selected, &mut hidden).await?;
    statuses.retain(|st| !crate::hidden::ordinary_status_hidden_on_profile(st, &hidden));
    crate::audience::filter_parents(&db, viewer_owner_id, crate::audience::Surface::Profile, &mut extra_parents).await?;
    let units = plan_feed_paint_units(&statuses, &extra_parents);
    let paint = |st: &Value, from: &str, viewer: &str| paint_lean_feed_card_opts(st, from, viewer);
    let (html, painted) = paint_feed_units(&units, "remote_profile", &viewer_actor, &paint);
    if painted == 0 {
        if tab == "boosts" {
            return Ok(Some(ProfileHtmlReport {
                html: "<!--profile-boosts-skip-->".into(),
                count: 0,
                has_more,
                next_offset: boost_cursor.unwrap_or(offset).max(0) as usize,
                source: "axum-profile-html".into(),
            }));
        }
        return Ok(Some(ProfileHtmlReport {
            html: "<!--profile-filtered-->".into(), count: 0, has_more,
            next_offset: offset.max(0) as usize + source_count,
            source: "axum-profile-html".into(),
        }));
    }

    let next_offset = if let Some(cursor) = boost_cursor {
        cursor.max(0) as usize
    } else {
        // Same rule as Home: collapsed self-reply parents still consume a row.
        (offset as usize) + source_count
    };
    Ok(Some(ProfileHtmlReport {
        html,
        count: painted,
        has_more,
        next_offset,
        source: "axum-profile-html".into(),
    }))
}

/// Load local outbox notes by URI for self-thread parent hydrate.
pub async fn fetch_outbox_statuses_by_uris(
    db: &Client,
    uris: &[String],
) -> Result<std::collections::HashMap<String, Value>> {
    let mut map = std::collections::HashMap::new();
    if uris.is_empty() {
        return Ok(map);
    }
    let mut variants = Vec::new();
    for u in uris {
        let base = u.trim().trim_end_matches('/');
        if base.is_empty() {
            continue;
        }
        variants.push(base.to_string());
        variants.push(format!("{base}/"));
    }
    variants.sort();
    variants.dedup();
    if variants.is_empty() {
        return Ok(map);
    }
    let rows = db
        .query(
            "SELECT id, COALESCE(published::text, ''), COALESCE(content, ''),
                    COALESCE(raw_create_json, ''), COALESCE(in_reply_to, '')
             FROM outbox_notes WHERE id = ANY($1)",
            &[&variants],
        )
        .await
        .context("select outbox parents for self-thread")?;
    let mut paint_rows = Vec::new();
    for row in rows {
        paint_rows.push(OutboxPaintRow {
            id: row.get(0),
            published: row.get(1),
            content: row.get(2),
            raw_create_json: row.get(3),
            in_reply_to: row.get(4),
            local_id: None,
            spoiler_text: String::new(),
            sensitive: false,
            visibility: "public".into(),
            content_text: String::new(),
            pinned: false,
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: String::new(),
        });
    }
    // Same quote target the profile loader reads; without it a self-thread
    // parent that quoted a post painted as a plain note.
    for r in &mut paint_rows {
        r.quote_object = quote_target_from_raw_create(&r.raw_create_json);
    }
    let mut note_ids = Vec::new();
    for r in &paint_rows {
        note_ids.push(r.id.trim_end_matches('/').to_string());
        note_ids.push(format!("{}/", r.id.trim_end_matches('/')));
    }
    if !note_ids.is_empty() {
        if let Ok(masto) = db
            .query(
                "SELECT note_id, local_id, COALESCE(spoiler_text, ''), COALESCE(sensitive, 0),
                        COALESCE(visibility, 'public'), COALESCE(content_text, '')
                 FROM masto_statuses WHERE note_id = ANY($1)",
                &[&note_ids],
            )
            .await
        {
            let mut by_note = std::collections::HashMap::new();
            for m in masto {
                let note_id: String = m.get(0);
                let sens_i: i64 = m.get(3);
                by_note.insert(
                    note_id.trim_end_matches('/').to_string(),
                    (
                        m.get::<_, i64>(1),
                        m.get::<_, String>(2),
                        sens_i != 0,
                        m.get::<_, String>(4),
                        m.get::<_, String>(5),
                    ),
                );
            }
            for r in &mut paint_rows {
                let key = r.id.trim_end_matches('/').to_string();
                if let Some((lid, spoiler, sens, vis, ctext)) = by_note.get(&key) {
                    r.local_id = Some(*lid);
                    r.spoiler_text = spoiler.clone();
                    r.sensitive = *sens;
                    r.visibility = vis.clone();
                    r.content_text = ctext.clone();
                }
            }
        }
    }
    let mut keys = Vec::with_capacity(paint_rows.len());
    let mut vals = Vec::with_capacity(paint_rows.len());
    for r in &paint_rows {
        let key = r.id.trim_end_matches('/').to_string();
        let username = key
            .strip_prefix(LOCAL_ACTOR_PREFIX)
            .and_then(|rest| rest.split('/').next())
            .unwrap_or("unknown");
        let actor = format!("{LOCAL_ACTOR_PREFIX}{username}");
        let account = load_profile_account(db, username, &actor).await;
        keys.push(key);
        vals.push(materialize_outbox_status(r, &account));
    }
    let _ = hydrate_local_quote_targets(db, &mut vals).await;
    for (key, val) in keys.into_iter().zip(vals) {
        map.insert(key, val);
    }
    Ok(map)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    #[ignore = "requires PROFILE_TEST_DATABASE_URL for temporary tables"]
    async fn literal_profile_owner_in_both_providers() -> Result<()> {
        let url = std::env::var("PROFILE_TEST_DATABASE_URL")?;
        let (db, connection) = tokio_postgres::connect(&url, tokio_postgres::NoTls).await?;
        tokio::spawn(connection);
        db.batch_execute(r#"
            CREATE TEMP TABLE outbox_notes (id text, published text, content text,
                raw_create_json text, in_reply_to text, visibility text);
            CREATE TEMP TABLE masto_statuses (note_id text, local_id bigint,
                spoiler_text text, sensitive integer, visibility text, content_text text);
            INSERT INTO outbox_notes
            SELECT 'https://mkultra.monster/users/' || name || '/notes/' || suffix,
                   stamp, '', raw, parent, 'public'
            FROM (VALUES ('a_b'), ('axb')) actors(name)
            CROSS JOIN (VALUES
                ('post','1','{"attachment":[]}',NULL),
                ('reply','2','{}','https://mkultra.monster/users/axb/notes/post'),
                ('thread','3','{}','https://mkultra.monster/users/a_b/notes/post')
            ) notes(suffix,stamp,raw,parent);
        "#).await?;
        let prefix = "https://mkultra.monster/users/a_b/";
        for (tab, suffixes) in [
            ("posts", vec!["thread", "post"]),
            ("replies", vec!["thread", "reply"]),
            ("media", vec!["post"]),
        ] {
            let expected: Vec<_> = suffixes.iter().map(|s| format!("{prefix}notes/{s}")).collect();
            let painted = fetch_outbox_tab(&db, prefix, tab, 10, 0).await?;
            assert_eq!(painted.into_iter().map(|row| row.id).collect::<Vec<_>>(), expected);
            let selected = crate::profile_source::select(&db, "a_b", prefix, tab, 10, 0).await?;
            let ids: Vec<_> = selected.rows().iter().map(|row| row["id"].as_str().unwrap()).collect();
            assert_eq!(ids, expected);
        }
        Ok(())
    }

    /// Seeded by hand: a cached Fediverse boost, an uncached one, and a cached
    /// Bluesky repost (see the PR for the seed SQL). Run with
    /// BOOSTS_TEST_DATABASE_URL against a schema built by pg-ci-schema.php.
    #[tokio::test]
    #[ignore = "requires seeded PostgreSQL fixture"]
    async fn lean_boost_page_keeps_one_slot_per_reblog_row() -> Result<()> {
        let url = std::env::var("BOOSTS_TEST_DATABASE_URL")?;
        let (db, connection) = tokio_postgres::connect(&url, tokio_postgres::NoTls).await?;
        tokio::spawn(connection);
        let actor = "https://mkultra.monster/users/cmdr_nova";
        let page = lean_boost_page(&db, actor, 1, 12, 0).await?;
        assert_eq!(page.source_count, 3);
        assert_eq!(page.next_offset, 3);
        assert!(!page.has_more);
        let slots: Vec<usize> = page.cards.iter().map(|(slot, _)| *slot).collect();
        assert_eq!(slots, vec![0, 2], "uncached original consumes slot 1 without a card");
        assert!(page.cards[0].1.contains("Hello from alice"));
        assert!(page.cards[1].1.contains("Bluesky hello"));
        assert!(!page.cards.iter().any(|(_, html)| html.contains("vaak_profile_slot")));
        let second = lean_boost_page(&db, actor, 2, 2, 0).await?;
        assert_eq!((second.source_count, second.next_offset, second.has_more), (2, 2, true));
        Ok(())
    }

    /// Profiles build statuses separately from Home; they must meet the same
    /// vaak-types contract and paint with the same painter.
    #[test]
    fn profile_post_meets_the_timeline_contract() {
        let row = OutboxPaintRow {
            id: "https://mkultra.monster/users/fixture/notes/1".into(),
            published: "2026-10-19T05:00:00Z".into(),
            content: "<p>hello</p>".into(),
            raw_create_json: json!({"object": {"attachment": [{"type": "Document", "mediaType": "image/png",
                "url": "https://mkultra.monster/media/a.png", "name": "alt"}]}}).to_string(),
            in_reply_to: String::new(),
            local_id: Some(7),
            spoiler_text: String::new(),
            sensitive: false,
            visibility: "public".into(),
            content_text: "hello".into(),
            pinned: true,
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: "https://social.example/users/b/statuses/9".into(),
        };
        let account = empty_account("https://mkultra.monster/users/fixture", "fixture", "Fixture", "");
        let st = materialize_outbox_status(&row, &account);
        let typed = vaak_types::TimelineStatus::from_value(&st).expect("profile status is a TimelineStatus");
        assert!(typed.contract_violations().is_empty(), "{:?}", typed.contract_violations());
        assert_eq!(typed.media_attachments.len(), 1);
        assert!(typed.pinned);
        assert!(typed.quote.and_then(|q| q.quoted_status).is_some(), "quote placeholder missing");
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "outbox", "");
        assert!(html.contains("mkultra.monster/media/a.png") && html.contains("quote-block"), "{html}");
    }

    #[tokio::test]
    async fn legacy_guest_profiles_require_readonly_php_without_io() -> Result<()> {
        let cfg=Config{database_url:"invalid connection deliberately unavailable".into(),redis_url:String::new(),redis_queue_url:String::new(),jetstream_state:std::path::PathBuf::new(),default_owner_id:1,bsky_public_api:String::new(),notif_cache_dir:std::path::PathBuf::new(),phyrian_mutation_token:None,phyrian_bridge_url:String::new(),phyrian_bridge_secret:None};
        for tab in ["posts","replies","boosts","media"] {
            assert!(profile_html_fill(&cfg,0,"https://mkultra.monster/users/fixture",tab,12,0).await?.is_none());
        }
        Ok(())
    }

    #[tokio::test]
    #[ignore = "requires genuine current Boosts edge/caller captures and isolated PostgreSQL"]
    async fn actual_profile_boost_contract_replay() -> Result<()> {
        let url=std::env::var("PROFILE_FIXTURE_DB")?;
        anyhow::ensure!(url.contains("/tmp/"),"isolated Unix socket required");
        let db=crate::db::connect(&url).await?;
        let reference:Value=serde_json::from_slice(&std::fs::read(std::env::var("PROFILE_BOOST_REFERENCE")?)?)?;
        let mut output=Vec::new();
        for width in ["INTEGER","BIGINT"] {
            let schema=format!("profile_boost_contract_{}_{}",width.to_ascii_lowercase(),std::process::id());
            db.batch_execute(&format!("CREATE SCHEMA {schema};SET search_path={schema};SET synchronous_commit=off")).await?;
            for (table,columns) in reference["current_schema_by_width"][width].as_object().context("actual schema missing")? {
                let definitions=columns.as_array().unwrap().iter().map(|column|format!("{} {}",column["column_name"].as_str().unwrap(),column["data_type"].as_str().unwrap())).collect::<Vec<_>>().join(",");
                db.batch_execute(&format!("CREATE TABLE {table}({definitions})")).await?;
            }
            for (cohort, records) in [("provider",&reference["captures"]),("caller",&reference["callers"])] {
                for capture in records.as_array().context("captures missing")?.iter().filter(|row|row["width"]==width) {
                    for (table,rows) in capture["current_tables"].as_object().unwrap() {
                        db.batch_execute(&format!("DELETE FROM {table}")).await?;
                        for row in rows.as_array().unwrap(){db.execute(&format!("INSERT INTO {table} SELECT * FROM jsonb_populate_record(NULL::{table},$1)"),&[row]).await?;}
                    }
                    let (key,actor)=if cohort=="provider"{(capture["input"]["key"].as_str().unwrap(),capture["input"]["actor"].as_str().unwrap())}else{(capture["profile_key"].as_str().unwrap(),capture["actor"].as_str().unwrap())};
                    let pages=if cohort=="provider"{vec![("provider",&capture["page"],capture["paging"]["limit"].as_i64().unwrap(),capture["paging"]["offset"].as_i64().unwrap())]}else if capture["effective_tab"]=="boosts"{
                        // Root-blocked append never enters a provider. This
                        // source-level gate does not manufacture that call.
                        let mut pages=vec![("full",&capture["full_selected"],12,0)];
                        if capture["append"]["page"].is_object(){pages.push(("append",&capture["append"]["page"],10,3));}
                        pages
                    }else{Vec::new()};
                    for (caller,expected,limit,offset) in pages {
                        let limit=limit.clamp(1,50);let offset=offset.max(0);
                        let mut rows=fetch_profile_boost_sources(&db,key,actor,limit+1,offset).await?;
                        let has_more=rows.len()as i64>limit;rows.truncate(limit as usize);
                        let next_offset=offset+rows.len()as i64;
                        anyhow::ensure!(Value::Array(rows.clone())==expected["items"] && has_more==expected["has_more"].as_bool().unwrap() && next_offset==expected["next_offset"].as_i64().unwrap(),"actual Boosts rawsource/order/cursor mismatch {width}/{cohort}/{caller}/{key}/{actor}/{offset}");
                        output.push(json!({"width":width,"state":capture["state"],"owner":capture["owner"],"cohort":cohort,"caller":caller,"actor_key":key,"requested_actor":actor,"limit":limit,"offset":offset,"selected_sources":rows,"source_count":rows.len(),"has_more":has_more,"next_offset":next_offset}));
                    }
                }
            }
            db.batch_execute(&format!("SET search_path=public;DROP SCHEMA {schema} CASCADE")).await?;
        }
        std::fs::write(std::env::var("PROFILE_BOOST_NATIVE_OUTPUT")?,serde_json::to_vec_pretty(&json!({"checks":output.len(),"captures":output,"scope":"actual canonical private Boosts provider and supplied effective caller page selection; not hide decision, admission, HTML or HTTP proof"}))?)?;
        Ok(())
    }

    #[tokio::test]
    #[ignore = "requires the retained four-tab extra72 artifact via PROFILE_BOOST_LEGACY_REFERENCE and isolated PostgreSQL"]
    async fn actual_profile_boost_provider_replay() -> Result<()> {
        let url = std::env::var("PROFILE_FIXTURE_DB")?;
        anyhow::ensure!(url.contains("/tmp/"), "isolated Unix socket required");
        let db = crate::db::connect(&url).await?;
        let reference: Value = serde_json::from_slice(&std::fs::read(std::env::var("PROFILE_BOOST_LEGACY_REFERENCE")?)?)?;
        let mut output = Vec::new();
        for width in ["INTEGER", "BIGINT"] {
            let schema = format!("profile_boost_native_{}_{}", width.to_ascii_lowercase(), std::process::id());
            db.batch_execute(&format!("CREATE SCHEMA {schema};SET search_path={schema};SET synchronous_commit=off")).await?;
            for (table, columns) in reference["current_schema_by_width"][width].as_object().context("actual schema missing")? {
                let definitions = columns.as_array().context("columns missing")?.iter().map(|column| format!("{} {}", column["column_name"].as_str().unwrap(), column["data_type"].as_str().unwrap())).collect::<Vec<_>>().join(",");
                db.batch_execute(&format!("CREATE TABLE {table}({definitions})")).await?;
            }
            for capture in reference["captures"].as_array().context("captures missing")?.iter().filter(|row| row["width"] == width && row["requested_tab"] == "boosts") {
                for (table, rows) in capture["current_tables"].as_object().context("current tables missing")? {
                    db.batch_execute(&format!("DELETE FROM {table}")).await?;
                    for row in rows.as_array().unwrap() { db.execute(&format!("INSERT INTO {table} SELECT * FROM jsonb_populate_record(NULL::{table},$1)"), &[row]).await?; }
                }
                let actor = capture["actor"].as_str().context("actor missing")?;
                let offset = capture["paging"]["offset"].as_i64().context("offset missing")?;
                for (caller, expected, limit, page_offset, selected_tab) in [
                    ("provider", &capture["producer"], capture["paging"]["limit"].as_i64().context("limit missing")?, offset, "boosts"),
                    ("full", &capture["full_selected"], 12, 0, "boosts"),
                    ("append", &capture["append"]["page"], 10, offset, capture["append"]["effective_tab"].as_str().context("effective tab missing")?),
                ] {
                    // Hidden tab fallback belongs to the caller, not this
                    // provider. Its Posts branch has its own genuine gate.
                    if selected_tab != "boosts" { continue; }
                    let limit = limit.clamp(1,50);
                    let page_offset = page_offset.max(0);
                    let actor_key = parse_local_actor(actor).context("local actor key missing")?;
                    let mut rows = fetch_profile_boost_sources(&db, &actor_key, actor, limit+1, page_offset).await?;
                    let has_more = rows.len() as i64 > limit;
                    rows.truncate(limit as usize);
                    let next_offset = page_offset + rows.len() as i64;
                    let ids: Vec<Value> = rows.iter().map(|row|row["id"].clone()).collect();
                    let expected_ids: Vec<Value> = expected["items"].as_array().context("actual items missing")?.iter().map(|row|row["id"].clone()).collect();
                    anyhow::ensure!(ids==expected_ids && has_more==expected["has_more"].as_bool().context("has more missing")? && next_offset==expected["next_offset"].as_i64().context("next offset missing")?, "actual Boosts selection/cursor disagreement {width}/{caller}/{page_offset}");
                    output.push(json!({"width":width,"owner":capture["owner"],"actor":actor,"caller":caller,"limit":limit,"offset":page_offset,"ids":ids,"selected_sources":rows,"source_count":rows.len(),"has_more":has_more,"next_offset":next_offset}));
                }
            }
            db.batch_execute(&format!("SET search_path=public;DROP SCHEMA {schema} CASCADE")).await?;
        }
        std::fs::write(std::env::var("PROFILE_BOOST_NATIVE_OUTPUT")?,serde_json::to_vec_pretty(&json!({"checks":output.len(),"captures":output,"scope":"actual private Announce source selection; not card admission or HTTP parity"}))?)?;
        Ok(())
    }

    #[tokio::test]
    #[ignore = "requires genuine PHP profile provider captures and isolated PostgreSQL"]
    async fn actual_profile_outbox_provider_replay() -> Result<()> {
        let url = std::env::var("PROFILE_FIXTURE_DB")?;
        anyhow::ensure!(url.contains("/tmp/"), "isolated Unix socket required");
        let db = crate::db::connect(&url).await?;
        let reference: Value = serde_json::from_slice(&std::fs::read(std::env::var("PROFILE_PROVIDER_REFERENCE")?)?)?;
        let mut output = Vec::new();
        for width in ["INTEGER", "BIGINT"] {
            let schema = format!("profile_provider_native_{}_{}", width.to_ascii_lowercase(), std::process::id());
            db.batch_execute(&format!("CREATE SCHEMA {schema};SET search_path={schema};SET synchronous_commit=off")).await?;
            for (table, columns) in reference["current_schema_by_width"][width].as_object().context("actual schema missing")? {
                let definitions = columns.as_array().context("columns missing")?.iter().map(|column| format!("{} {}", column["column_name"].as_str().unwrap(), column["data_type"].as_str().unwrap())).collect::<Vec<_>>().join(",");
                db.batch_execute(&format!("CREATE TABLE {table}({definitions})")).await?;
            }
            for capture in reference["captures"].as_array().context("captures missing")?.iter().filter(|row| row["width"] == width && row["requested_tab"] != "boosts") {
                for (table, rows) in capture["current_tables"].as_object().context("current tables missing")? {
                    db.batch_execute(&format!("DELETE FROM {table}")).await?;
                    for row in rows.as_array().unwrap() {
                        db.execute(&format!("INSERT INTO {table} SELECT * FROM jsonb_populate_record(NULL::{table},$1)"), &[row]).await?;
                    }
                }
                let actor = capture["actor"].as_str().context("actor missing")?;
                let prefix = format!("{actor}/");
                let tab = capture["requested_tab"].as_str().unwrap();
                let offset = capture["paging"]["offset"].as_i64().unwrap();
                for (caller, expected, limit, page_offset, selected_tab) in [
                    ("provider", &capture["producer"], capture["paging"]["limit"].as_i64().unwrap(), offset, tab),
                    ("full", &capture["full_selected"], 12, 0, tab),
                    ("append", &capture["append"]["page"], 10, offset, capture["append"]["effective_tab"].as_str().unwrap()),
                ] {
                    // Retain the original selection SQL as a diagnostic only;
                    // corrected admission uses the actual private fetch below.
                    let old_selection = if selected_tab == "posts" || selected_tab == "replies" {
                        let old_predicate = if selected_tab == "posts" { "(in_reply_to IS NULL OR btrim(in_reply_to) = '' OR in_reply_to LIKE $2)" } else { "in_reply_to IS NOT NULL AND btrim(in_reply_to) <> '' AND in_reply_to NOT LIKE $2" };
                        let like = format!("{prefix}%");
                        let self_like = format!("{prefix}notes/%");
                        let old_rows = db.query(&format!("SELECT id FROM outbox_notes WHERE id LIKE $1 AND COALESCE(visibility, 'public') = 'public' AND {old_predicate} ORDER BY published DESC LIMIT $3 OFFSET $4"), &[&like, &self_like, &(limit + 1), &page_offset]).await?;
                        let old_has_more = old_rows.len() as i64 > limit;
                        let old_ids = old_rows.iter().take(limit as usize).map(|row| row.get::<_, String>(0)).collect::<Vec<_>>();
                        json!({"ids":old_ids,"has_more":old_has_more,"next_offset":page_offset + old_ids.len() as i64,"scope":"preserved original selection SQL diagnostic; not old painter/admission proof"})
                    } else { Value::Null };
                    let mut rows = fetch_outbox_tab(&db, &prefix, selected_tab, limit + 1, page_offset).await?;
                    let has_more = rows.len() as i64 > limit;
                    rows.truncate(limit as usize);
                    let ids = rows.iter().map(|row| row.id.clone()).collect::<Vec<_>>();
                    let expected_ids = expected["items"].as_array().context("actual items missing")?.iter().map(|row| row["id"].as_str().unwrap().to_string()).collect::<Vec<_>>();
                    let next_offset = page_offset + rows.len() as i64;
                    output.push(json!({"width":width,"owner":capture["owner"],"actor":actor,"requested_tab":tab,"selected_tab":selected_tab,"caller":caller,"limit":limit,"offset":page_offset,"ids":ids,"source_count":rows.len(),"has_more":has_more,"next_offset":next_offset,"original_selection_diagnostic":old_selection}));
                    anyhow::ensure!(ids == expected_ids && has_more == expected["has_more"].as_bool().unwrap() && next_offset == expected["next_offset"].as_i64().unwrap(), "actual profile source/cursor disagreement: {width}/{caller}/{tab}/{offset}");
                }
            }
            for capture in reference["alias_controls"].as_array().context("alias controls missing")?.iter().filter(|row| row["width"] == width && row["tab"] != "boosts") {
                for (table, rows) in capture["current_tables"].as_object().context("alias current tables missing")? {
                    db.batch_execute(&format!("DELETE FROM {table}")).await?;
                    for row in rows.as_array().unwrap() {
                        db.execute(&format!("INSERT INTO {table} SELECT * FROM jsonb_populate_record(NULL::{table},$1)"), &[row]).await?;
                    }
                }
                let key = capture["input"]["key"].as_str().unwrap().trim().to_ascii_lowercase();
                let prefix = format!("https://mkultra.monster/users/{key}/");
                let tab = capture["tab"].as_str().unwrap();
                let mut rows = fetch_outbox_tab(&db, &prefix, tab, 4, 0).await?;
                let has_more = rows.len() > 3;
                rows.truncate(3);
                let ids = rows.iter().map(|row| row.id.clone()).collect::<Vec<_>>();
                let expected = &capture["page"];
                let expected_ids = expected["items"].as_array().unwrap().iter().map(|row| row["id"].as_str().unwrap().to_string()).collect::<Vec<_>>();
                let next_offset = rows.len() as i64;
                anyhow::ensure!(ids == expected_ids && has_more == expected["has_more"].as_bool().unwrap() && next_offset == expected["next_offset"].as_i64().unwrap(), "actual alias source/cursor disagreement: {width}/{tab}");
                output.push(json!({"width":width,"input":capture["input"],"selected_tab":tab,"caller":"provider_alias","ids":ids,"source_count":rows.len(),"has_more":has_more,"next_offset":next_offset}));
            }
            db.batch_execute(&format!("SET search_path=public;DROP SCHEMA {schema} CASCADE")).await?;
        }
        std::fs::write(std::env::var("PROFILE_PROVIDER_NATIVE_OUTPUT")?, serde_json::to_vec_pretty(&json!({"comparisons":output.len(),"captures":output}))?)?;
        Ok(())
    }

    #[test]
    fn quote_target_reads_nested_quote_url() {
        let raw = r#"{"object":{"quote":{"url":"https://example.test/posts/42/"}}}"#;
        assert_eq!(quote_target_from_raw_create(raw), "https://example.test/posts/42");
    }

    #[test]
    fn parses_local_actor() {
        assert_eq!(
            parse_local_actor("https://mkultra.monster/users/cmdr_nova"),
            Some("cmdr_nova".into())
        );
        assert_eq!(
            parse_local_actor("https://mkultra.monster/users/Valerie/"),
            Some("valerie".into())
        );
        assert_eq!(
            parse_local_actor("https://example.com/users/x"),
            None
        );
        assert_eq!(
            parse_local_actor("https://mkultra.monster/users/x/notes/1"),
            None
        );
    }

    #[test]
    fn materialize_uses_local_id_and_content() {
        let account = empty_account(
            "https://mkultra.monster/users/cmdr_nova",
            "cmdr_nova",
            "Nova",
            DEFAULT_AVATAR,
        );
        let row = OutboxPaintRow {
            id: "https://mkultra.monster/users/cmdr_nova/notes/n1".into(),
            published: "2026-10-05 12:00:00".into(),
            content: "<p>hello</p>".into(),
            raw_create_json: String::new(),
            in_reply_to: String::new(),
            local_id: Some(12345),
            spoiler_text: "cw".into(),
            sensitive: true,
            visibility: "public".into(),
            content_text: "fallback".into(),
            pinned: true,
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: String::new(),
        };
        let st = materialize_outbox_status(&row, &account);
        assert_eq!(st["id"], json!("12345"));
        assert_eq!(st["content"], json!("<p>hello</p>"));
        assert_eq!(st["spoiler_text"], json!("cw"));
        assert_eq!(st["pinned"], json!(true));
        assert_eq!(st["sensitive"], json!(true));
    }

    #[test]
    fn self_thread_parent_keeps_quote_from_raw_create() {
        let account = empty_account(
            "https://mkultra.monster/users/cmdr_nova",
            "cmdr_nova",
            "Nova",
            DEFAULT_AVATAR,
        );
        let raw = r#"{"object":{"quote":"https://example.test/posts/42"}}"#;
        let row = OutboxPaintRow {
            id: "https://mkultra.monster/users/cmdr_nova/notes/n2".into(),
            published: "2026-10-05 12:00:00".into(),
            content: "<p>look</p>".into(),
            raw_create_json: raw.into(),
            in_reply_to: String::new(),
            local_id: Some(1),
            spoiler_text: String::new(),
            sensitive: false,
            visibility: "public".into(),
            content_text: String::new(),
            pinned: false,
            ask_actor: String::new(),
            ask_question: String::new(),
            ask_answer: String::new(),
            quote_object: quote_target_from_raw_create(raw),
        };
        let st = materialize_outbox_status(&row, &account);
        assert_eq!(st["quote"]["quoted_status_id"], json!("https://example.test/posts/42"));
        assert!(st.get("vaak_quote_preview").is_some());
    }

    #[test]
    fn profile_video_attachment_gets_image_poster() {
        let raw = r#"{"object":{"attachment":{"type":"Video","mediaType":"video/mp4","url":"https://files.example/original/clip.mp4"}}}"#;
        let media = media_from_raw_create(raw);
        assert_eq!(media[0]["type"], json!("video"));
        assert_eq!(media[0]["preview_url"], json!("https://files.example/small/clip.png"));
    }

    #[test]
    fn profile_media_parser_keeps_four_valid_attachments_after_bad_urls() {
        let raw = r#"{"object":{"attachment":[
          {"type":"Image","mediaType":"image/jpeg","url":"http://bad.example/a.jpg"},
          {"type":"Image","mediaType":"image/jpeg","url":"https://files.example/a.jpg"},
          {"type":"Image","mediaType":"image/jpeg","url":"https://files.example/b.jpg"},
          {"type":"Image","mediaType":"image/jpeg","url":"https://files.example/c.jpg"},
          {"type":"Image","mediaType":"image/jpeg","url":"https://files.example/d.jpg"},
          {"type":"Image","mediaType":"image/jpeg","url":"https://files.example/e.jpg"}
        ]}}"#;
        let media = media_from_raw_create(raw);
        assert_eq!(media.len(), 4);
        assert_eq!(media[0]["url"], json!("https://files.example/a.jpg"));
        assert_eq!(media[3]["url"], json!("https://files.example/d.jpg"));
    }
}
