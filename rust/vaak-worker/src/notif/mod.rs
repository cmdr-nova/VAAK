//! Shadow notification unread badge (parity with PHP ap_masto_notifications_unread_state).

use anyhow::{Context, Result};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use tokio_postgres::Client;

use crate::config::Config;
use crate::hidden;
use crate::redis_util;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct UnreadState {
    pub count: i64,
    pub last_read_id: String,
    pub latest_unread_id: String,
    pub latest_id: String,
    pub scan: i64,
    pub owner_user_id: i64,
    pub mention_kept: i64,
    pub mention_skipped: i64,
    pub follow_kept: i64,
    pub hidden_skipped: i64,
    pub update_kept: i64,
    pub source: String,
    /// Newest-first snowflakes considered for this scan. Not part of the cache JSON.
    #[serde(default, skip)]
    pub scanned_ids: Vec<String>,
}

pub async fn compute_unread(db: &Client, owner_user_id: i64, scan: i64) -> Result<UnreadState> {
    let scan = scan.clamp(1, 80);
    let last_read = load_last_read_id(db, owner_user_id).await?;
    let owner_actor = load_owner_actor_id(db, owner_user_id).await?;
    let owner_actor_trim = owner_actor.trim_end_matches('/').to_string();
    let mut hidden = hidden::load_hidden_sets(db, owner_user_id).await?;
    hidden::expand_bsky_identities(db, &mut hidden).await;
    let subscriptions = hidden::load_post_subscriptions(db, owner_user_id).await?;

    let mut ids: Vec<String> = Vec::new();
    // Light notification shapes for the Bluesky sender / twin filter below.
    let mut sender_items: Vec<serde_json::Value> = Vec::new();
    let mut mention_kept = 0_i64;
    let mut mention_skipped = 0_i64;
    let mut follow_kept = 0_i64;
    let mut hidden_skipped = 0_i64;
    let mut update_kept = 0_i64;

    let mention_rows = db
        .query(
            "SELECT id::bigint, created_at, activity_id, activity_type, type,
                    object_id, owner_actor_id, actor_id, content, in_reply_to
             FROM mentions
             WHERE owner_user_id = $1::bigint AND deleted_at IS NULL
             ORDER BY id DESC
             LIMIT 250",
            &[&owner_user_id],
        )
        .await
        .context("select mentions")?;
    let mut mention_targets = Vec::new();
    for row in &mention_rows {
        let object_id: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
        let target = mention_target_object_id(&object_id);
        if !target.is_empty() {
            mention_targets.push(target);
        }
    }
    let missing_local = match missing_local_note_uris(db, &mention_targets).await {
        Ok(set) => set,
        Err(err) => {
            tracing::warn!(error = %err, "notification missing-note check skipped");
            std::collections::HashSet::new()
        }
    };
    let status_texts = if hidden.muted_phrases.is_empty() {
        std::collections::HashMap::new()
    } else {
        match status_texts_for_notes(db, &mention_targets).await {
            Ok(map) => map,
            Err(err) => {
                tracing::warn!(error = %err, "notification muted-text check skipped");
                std::collections::HashMap::new()
            }
        }
    };
    let mut seen_activity = std::collections::HashSet::new();
    for row in mention_rows {
        let activity_id: String = row
            .try_get::<_, Option<String>>(2)?
            .unwrap_or_default()
            .trim()
            .to_string();
        if !activity_id.is_empty() && !seen_activity.insert(activity_id.clone()) {
            mention_skipped += 1;
            continue;
        }

        let id: i64 = row.get(0);
        let created: Option<String> = row.try_get(1).ok().flatten();
        let activity_type: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
        let obj_type: String = row.try_get::<_, Option<String>>(4)?.unwrap_or_default();
        let object_id: String = row.try_get::<_, Option<String>>(5)?.unwrap_or_default();
        let owner_actor_id: String = row.try_get::<_, Option<String>>(6)?.unwrap_or_default();
        let actor_id: String = row.try_get::<_, Option<String>>(7)?.unwrap_or_default();
        let content: String = row.try_get::<_, Option<String>>(8)?.unwrap_or_default();
        let in_reply_to: String = row.try_get::<_, Option<String>>(9)?.unwrap_or_default();

        let our_prefix = {
            let o = owner_actor_id.trim_end_matches('/');
            if o.is_empty() {
                owner_actor_trim.as_str()
            } else {
                o
            }
        };

        let actor_trim = actor_id.trim_end_matches('/');
        if !actor_trim.is_empty() && hidden.is_hidden(actor_trim) {
            hidden_skipped += 1;
            mention_skipped += 1;
            continue;
        }

        let kind = mention_notif_type(
            &activity_type,
            &obj_type,
            &object_id,
            &actor_id,
            &content,
            &in_reply_to,
            our_prefix,
            &activity_id,
            &subscriptions,
        );

        let kind = match kind {
            Some(k) => k,
            None if activity_type.eq_ignore_ascii_case("update") => {
                // Update of a post we favourited (Note-like only).
                let obj = obj_type.to_ascii_lowercase();
                if !matches!(obj.as_str(), "note" | "article" | "page" | "question" | "") {
                    mention_skipped += 1;
                    continue;
                }
                if object_id.contains("/videos/") || object_id.contains("/w/") {
                    mention_skipped += 1;
                    continue;
                }
                let our_note = object_id.starts_with(&format!("{our_prefix}/notes/"))
                    || object_id.starts_with(&format!("{our_prefix}/statuses/"));
                if our_note {
                    mention_skipped += 1;
                    continue;
                }
                match hidden::is_favourited(db, owner_user_id, &object_id).await? {
                    true => {
                        update_kept += 1;
                        "update"
                    }
                    false => {
                        mention_skipped += 1;
                        continue;
                    }
                }
            }
            None => {
                mention_skipped += 1;
                continue;
            }
        };

        let target = mention_target_object_id(&object_id);
        if is_local_vaak_note(&target) && missing_local.contains(&target) {
            mention_skipped += 1;
            continue;
        }
        if !hidden.muted_phrases.is_empty() {
            let (body, spoiler) = status_texts.get(&target).map(|pair| (pair.0.as_str(), pair.1.as_str())).unwrap_or(("", ""));
            if hidden::texts_match_muted_phrases(&hidden.muted_phrases, &[content.as_str(), body, spoiler]) {
                hidden_skipped += 1;
                mention_skipped += 1;
                continue;
            }
        }

        // Snowflake type 5 = mention/fav/boost/quote/update row in mentions table.
        let nid = snowflake_id(created.as_deref(), id, 5);
        sender_items.push(serde_json::json!({
            "id": nid,
            "type": kind,
            "activity_id": activity_id,
            "actor_id": actor_id,
            "object_id": object_id,
            "row": { "id": id },
        }));
        ids.push(nid);
        mention_kept += 1;
    }

    // PHP retains legacy follow events when the current follower set is empty.
    // Bluesky follows are independent of ActivityPub follower membership.
    let follower_rows = db.query(
        "SELECT actor_id FROM followers WHERE owner_actor_id = $1 OR owner_actor_id = $2",
        &[&owner_actor_trim, &format!("{owner_actor_trim}/")],
    ).await.context("select current followers")?;
    let mut followers = std::collections::HashSet::new();
    for row in follower_rows {
        let actor: Option<String> = row.try_get(0)?;
        if let Some(actor) = actor {
            let actor = actor.trim().trim_end_matches('/');
            if !actor.is_empty() { followers.insert(actor.to_string()); }
        }
    }

    // Linked VAAK user -> Bluesky account (PHP ap_bsky_twin_local_actor_id).
    let twin_rows = db.query(
        "SELECT s.handle, s.did, u.actor_id FROM bsky_sessions s JOIN ap_users u ON u.id = s.owner_user_id",
        &[],
    ).await.context("select linked bluesky accounts")?;
    let mut twins = std::collections::HashMap::new();
    for row in twin_rows {
        let local: Option<String> = row.try_get(2)?;
        let local = local.unwrap_or_default().trim_end_matches('/').to_string();
        if local.is_empty() { continue; }
        for col in 0..2 {
            let key: Option<String> = row.try_get(col)?;
            let key = key.unwrap_or_default().trim().to_lowercase();
            if !key.is_empty() { twins.insert(key, local.clone()); }
        }
    }

    let follow_rows = db
        .query(
            "SELECT id::bigint, created_at, actor_id, action_taken FROM events
             WHERE type = 'Follow'
               AND action_taken IN ('local_accept_followback', 'bsky_follow', 'nostr_follow')
               AND (target_actor = $1 OR target_actor = $2)
             ORDER BY id DESC
             LIMIT 100",
            &[&owner_actor_trim, &format!("{owner_actor_trim}/")],
        )
        .await
        .context("select follow events")?;
    for row in follow_rows {
        let id: i64 = row.get(0);
        let created: Option<String> = row.try_get(1).ok().flatten();
        let actor_id: String = row
            .try_get::<_, Option<String>>(2)?
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        let action: String = row.try_get::<_, Option<String>>(3)?.unwrap_or_default();
        if action == "local_accept_followback" && !actor_id.is_empty()
            && !followers.is_empty() && !followers.contains(&actor_id) {
            continue;
        }
        // A linked VAAK user's Bluesky twin following too is not news.
        if action == "bsky_follow" {
            if let Some(local) = bsky_twin_local_actor(&actor_id, &twins) {
                if followers.contains(local) {
                    continue;
                }
            }
        }
        // Skip self.
        if !actor_id.is_empty() && actor_id == owner_actor_trim {
            continue;
        }
        if !actor_id.is_empty() && hidden.is_hidden(&actor_id) {
            hidden_skipped += 1;
            continue;
        }
        // Snowflake type 6 = follow event.
        let nid = snowflake_id(created.as_deref(), id, 6);
        sender_items.push(serde_json::json!({
            "id": nid,
            "type": "follow",
            "actor_id": actor_id,
        }));
        ids.push(nid);
        follow_kept += 1;
    }

    // The Notifications list drops Wafrn/Bridgy twin mentions and senders
    // blocked or muted on Bluesky (hidden::drop_bsky_hidden_notifications).
    // The badge must drop the same rows: opening Notifications marks read up
    // to the newest row the list shows, so a newer row the list hides stayed
    // unread forever and the badge came back on every other page.
    let before = sender_items.len();
    if let Err(err) = hidden::drop_bsky_hidden_notifications(db, owner_user_id, &mut sender_items).await {
        tracing::warn!(error = %err, "notification badge bluesky hide check skipped");
    } else if sender_items.len() != before {
        let kept: std::collections::HashSet<&str> = sender_items
            .iter()
            .filter_map(|item| item.get("id").and_then(serde_json::Value::as_str))
            .collect();
        let dropped = ids.iter().filter(|nid| !kept.contains(nid.as_str())).count() as i64;
        hidden_skipped += dropped;
        ids.retain(|nid| kept.contains(nid.as_str()));
    }

    // Newest-first by snowflake length then lexicographic (matches PHP).
    ids.sort_by(|a, b| b.len().cmp(&a.len()).then_with(|| b.cmp(a)));
    ids.truncate(scan as usize);

    let mut count = 0_i64;
    let mut latest_id = String::new();
    let mut latest_unread_id = String::new();
    let mut scanned_ids = Vec::with_capacity(ids.len());
    for nid_raw in &ids {
        let nid = digits_only(nid_raw);
        scanned_ids.push(nid.clone());
        if latest_id.is_empty() {
            latest_id = nid.clone();
        }
        if snowflake_is_unread(&nid, &last_read) {
            count += 1;
            if latest_unread_id.is_empty() {
                latest_unread_id = nid;
            }
        }
    }

    Ok(UnreadState {
        count,
        last_read_id: last_read,
        latest_unread_id,
        latest_id,
        scan,
        owner_user_id,
        mention_kept,
        mention_skipped,
        follow_kept,
        hidden_skipped,
        update_kept,
        source: "vaak-worker-shadow".into(),
        scanned_ids,
    })
}

/// Same rule as PHP `ap_notification_is_local_note` / `ap_bsky_is_local_note_id`.
pub(crate) fn is_local_vaak_note(uri: &str) -> bool {
    let uri = uri.trim().trim_end_matches('/');
    uri.starts_with("https://mkultra.monster/users/") && uri.contains("/notes/")
}

/// Same suffix strip as PHP `ap_notification_target_object_id`.
pub(crate) fn mention_target_object_id(object_id: &str) -> String {
    let object_id = object_id.trim().trim_end_matches('/');
    static KIND: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    let kind = KIND.get_or_init(|| {
        regex::Regex::new(r"(?i)^(https://.+?)#(like|reblog|update|quote|bite|webmention|zap)-[a-z0-9]+$").unwrap()
    });
    if let Some(caps) = kind.captures(object_id) {
        return caps[1].trim_end_matches('/').to_string();
    }
    static ANNOUNCE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    let announce = ANNOUNCE.get_or_init(|| regex::Regex::new(r"#announce-\d+$").unwrap());
    announce.replace(object_id, "").trim_end_matches('/').to_string()
}

pub(crate) fn collect_local_note_uris(value: &serde_json::Value, out: &mut Vec<String>, depth: usize, envelope: bool) {
    if depth > 16 || !value.is_object() {
        return;
    }
    for field in ["uri", "url", "id"] {
        if let Some(uri) = value.get(field).and_then(|item| item.as_str()) {
            let uri = uri.trim().trim_end_matches('/');
            if is_local_vaak_note(uri) {
                out.push(uri.to_string());
            }
        }
    }
    if envelope {
        if let Some(status) = value.get("status").filter(|item| item.is_object()) {
            collect_local_note_uris(status, out, depth, false);
        }
    }
    if let Some(reblog) = value.get("reblog").filter(|item| item.is_object()) {
        collect_local_note_uris(reblog, out, depth + 1, false);
    }
    for field in ["quote", "vaak_quote_preview"] {
        if let Some(quote) = value.get(field).filter(|item| item.is_object()) {
            let nested = quote.get("quoted_status").or_else(|| quote.get("status")).filter(|item| item.is_object()).unwrap_or(quote);
            collect_local_note_uris(nested, out, depth + 1, false);
        }
    }
}

pub(crate) fn item_targets_missing_local(item: &serde_json::Value, missing: &std::collections::HashSet<String>) -> bool {
    if missing.is_empty() {
        return false;
    }
    let mut uris = Vec::new();
    collect_local_note_uris(item, &mut uris, 0, true);
    uris.iter().any(|uri| missing.contains(uri))
}

pub(crate) async fn missing_local_notes_in_items(db: &Client, items: &[serde_json::Value]) -> std::collections::HashSet<String> {
    let mut uris = Vec::new();
    for item in items {
        collect_local_note_uris(item, &mut uris, 0, true);
    }
    if uris.is_empty() {
        return std::collections::HashSet::new();
    }
    match missing_local_note_uris(db, &uris).await {
        Ok(set) => set,
        Err(err) => {
            tracing::warn!(error = %err, "notification missing-note check skipped");
            std::collections::HashSet::new()
        }
    }
}

pub(crate) async fn missing_local_note_uris(db: &Client, uris: &[String]) -> Result<std::collections::HashSet<String>> {
    let mut local: Vec<String> = uris.iter().map(|uri| uri.trim().trim_end_matches('/').to_string()).filter(|uri| is_local_vaak_note(uri)).collect();
    local.sort();
    local.dedup();
    let mut present = std::collections::HashSet::new();
    if local.is_empty() {
        return Ok(present);
    }
    for batch in local.chunks(200) {
        let selected = batch.to_vec();
        for row in db.query(
            "SELECT rtrim(note_id, '/') FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)",
            &[&selected],
        ).await.context("notification local notes in masto_statuses")? {
            present.insert(row.get::<_, String>(0));
        }
        for row in db.query(
            "SELECT rtrim(id, '/') FROM outbox_notes WHERE rtrim(id, '/') = ANY($1)",
            &[&selected],
        ).await.context("notification local notes in outbox")? {
            present.insert(row.get::<_, String>(0));
        }
    }
    Ok(local.into_iter().filter(|uri| !present.contains(uri)).collect())
}

async fn status_texts_for_notes(db: &Client, uris: &[String]) -> Result<std::collections::HashMap<String, (String, String)>> {
    let mut keys: Vec<String> = uris.iter().map(|uri| uri.trim().trim_end_matches('/').to_string()).filter(|uri| uri.starts_with("https://")).collect();
    keys.sort();
    keys.dedup();
    let mut out = std::collections::HashMap::new();
    if keys.is_empty() {
        return Ok(out);
    }
    for batch in keys.chunks(200) {
        let selected = batch.to_vec();
        for row in db.query(
            "SELECT rtrim(note_id, '/'), COALESCE(content_text, ''), COALESCE(spoiler_text, '') FROM masto_statuses WHERE rtrim(note_id, '/') = ANY($1)",
            &[&selected],
        ).await.context("notification muted status text")? {
            out.insert(row.get(0), (row.get(1), row.get(2)));
        }
    }
    Ok(out)
}

/// PHP `ap_masto_mention_is_quote_of_ours`. The `RE:` form is hardcoded to
/// cmdr_nova's notes, matching PHP. A bare link is not a quote.
pub(crate) fn quote_of_ours(activity: &str, obj: &str, object_id: &str, content: &str) -> bool {
    if activity == "quote" || activity == "quotepost" || obj == "quote" || obj == "quotepost" {
        return true;
    }
    if object_id.contains("#quote-") {
        return true;
    }
    let plain = crate::home_hydrate_ranked::html_entity_decode(&{
        let mut out = String::with_capacity(content.len());
        let mut tag = false;
        for ch in content.chars() {
            if ch == '<' {
                tag = true;
            } else if ch == '>' {
                tag = false;
            } else if !tag {
                out.push(ch);
            }
        }
        out
    });
    let plain = plain.trim();
    if plain.contains("↪ QT") {
        return true;
    }
    static RE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    let re = RE.get_or_init(|| {
        regex::Regex::new(r"(?i)^RE:\s*https://mkultra\.monster/users/cmdr_nova/notes/[a-f0-9]+").unwrap()
    });
    re.is_match(plain)
}

/// Thin port of PHP `ap_masto_mention_notif_type` — returns Some(kind) when the
/// row should count toward the badge. `update` returns None so the caller can
/// run the favourites lookup.
/// A mentions row staged by `nostr::notif` (PHP `ap_masto_mention_is_nostr`).
pub(crate) fn is_nostr(activity_id: &str, actor_id: &str, object_id: &str) -> bool {
    activity_id.starts_with("nostr:") || actor_id.starts_with("https://njump.me/") || object_id.starts_with("https://njump.me/")
}

/// Sats in a Nostr zap notification (0 otherwise); `nostr::notif` stores a
/// zap's object_id as `{note}#zap-{sats}s{hash}` (PHP `ap_masto_mention_zap_sats`).
pub(crate) fn zap_sats(object_id: &str) -> i64 {
    static ZAP: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    if !object_id.starts_with("https://njump.me/") {
        return 0;
    }
    ZAP.get_or_init(|| regex::Regex::new(r"#zap-([1-9][0-9]{0,14})s[a-f0-9]{12}$").unwrap())
        .captures(object_id)
        .and_then(|c| c[1].parse().ok())
        .unwrap_or(0)
}

/// The emoji an `EmojiReact` row stores as its content (PHP
/// ap_reaction_from_activity): one Unicode emoji or a `:shortcode:`, else "".
pub(crate) fn reaction_emoji(content: &str) -> String {
    static CODE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    let s = content.trim();
    if s.is_empty() || s.len() > 66 {
        return String::new();
    }
    if CODE.get_or_init(|| regex::Regex::new(r"^:[A-Za-z0-9_+\-]{1,64}:$").unwrap()).is_match(s) {
        return s.to_string();
    }
    // Unicode emoji: at most a few scalars, none of them ASCII text or space.
    let plain = s.len() <= 48
        && s.chars().count() <= 12
        && s.chars().all(|c| !c.is_whitespace() && !c.is_control() && (!c.is_ascii() || matches!(c, '#' | '*' | '0'..='9')))
        && s.chars().any(|c| !c.is_ascii());
    if plain { s.to_string() } else { String::new() }
}

pub(crate) fn mention_notif_type(
    activity_type: &str,
    obj_type: &str,
    object_id: &str,
    actor_id: &str,
    content: &str,
    in_reply_to: &str,
    our_prefix: &str,
    activity_id: &str,
    subscriptions: &std::collections::HashSet<String>,
) -> Option<&'static str> {
    let activity = activity_type.to_ascii_lowercase();
    let obj = obj_type.to_ascii_lowercase();
    let actor = actor_id.trim_end_matches('/');
    let our = our_prefix.trim_end_matches('/');

    if object_id.contains("#webmention-") || activity == "webmention" {
        return Some("mention");
    }
    if !actor.is_empty() && actor == our {
        return None;
    }

    let is_bsky = activity_id.starts_with("at://")
        || actor.starts_with("https://bsky.app/")
        || object_id.starts_with("https://bsky.app/")
        || object_id.starts_with("bsky:");

    // Nostr rows (nostr::notif) are typed the same way: they come from the
    // user's own linked key, never addressed to a VAAK note URL.
    if is_bsky || is_nostr(activity_id, actor, object_id) {
        // A Nostr zap (NIP-57) is a like with sats (`zap_sats`).
        if activity == "like" || obj == "like" || activity == "zap" || obj == "zap" {
            return Some("favourite");
        }
        if activity == "announce" || obj == "announce" {
            return Some("reblog");
        }
        if activity == "quote"
            || activity == "quotepost"
            || obj == "quote"
            || obj == "quotepost"
            || object_id.contains("#quote-")
            || content.contains("↪ QT")
        {
            return Some("quote");
        }
        if activity == "create" || activity == "mention" || obj == "note" || !content.is_empty() {
            return Some("mention");
        }
        return None;
    }

    if activity == "like" || obj == "like" || activity == "emojireact" {
        return Some("favourite");
    }
    if activity == "bite" || obj == "bite" {
        return Some("bite");
    }
    if activity == "announce" || obj == "announce" {
        let our_note = object_id.starts_with(&format!("{our}/notes/"))
            || object_id.starts_with(&format!("{our}/statuses/"));
        return Some(if our_note { "reblog" } else { "mention" });
    }
    if quote_of_ours(&activity, &obj, object_id, content) {
        return Some("quote");
    }
    // Caller handles Update + favourite lookup.
    if activity == "update" {
        return None;
    }
    if matches!(
        obj.as_str(),
        "person" | "application" | "service" | "group"
    ) {
        return None;
    }
    if matches!(obj.as_str(), "note" | "article" | "page" | "question" | "") || !content.is_empty()
    {
        let reply = in_reply_to.trim_end_matches('/');
        if !reply.is_empty() && reply.starts_with(&format!("{our}/notes/")) {
            return Some("mention");
        }
        if hidden::content_addresses_local(content, our) {
            return Some("mention");
        }
        if !actor.is_empty() && subscriptions.contains(actor) {
            return Some("status");
        }
        return None;
    }
    None
}

/// PHP `ap_masto_snowflake_id`: seconds * 1e9 + (type%10)*1e8 + (dbId%1e8).
/// Local actor whose connected Bluesky account is `actor_id`
/// (`https://bsky.app/profile/{handle|did}`), keyed by lowercase handle/DID.
pub(crate) fn bsky_twin_local_actor<'a>(
    actor_id: &str,
    twins: &'a std::collections::HashMap<String, String>,
) -> Option<&'a String> {
    let rest = actor_id.trim_end_matches('/').strip_prefix("https://bsky.app/profile/")?;
    if rest.is_empty() || rest.contains(['/', '?', '#']) {
        return None;
    }
    let decoded = rest.replace("%3A", ":").replace("%3a", ":");
    twins.get(&decoded.trim_start_matches('@').to_lowercase())
}

pub fn snowflake_id(created_at: Option<&str>, db_id: i64, type_num: i64) -> String {
    let secs = created_at
        .and_then(parse_epoch_secs)
        .unwrap_or_else(|| chrono::Utc::now().timestamp());
    let v = secs * 1_000_000_000 + (type_num.rem_euclid(10) * 100_000_000) + db_id.rem_euclid(100_000_000);
    v.to_string()
}

async fn load_last_read_id(db: &Client, owner_user_id: i64) -> Result<String> {
    let row = db
        .query_opt(
            "SELECT last_read_id FROM masto_markers
             WHERE owner_user_id = $1::bigint AND timeline = 'notifications'
             LIMIT 1",
            &[&owner_user_id],
        )
        .await
        .context("select masto_markers")?;
    let Some(row) = row else {
        return Ok("0".to_string());
    };
    let last: Option<String> = row.try_get(0).ok().flatten();
    let last = last.unwrap_or_else(|| "0".to_string());
    let digits: String = last.chars().filter(|c| c.is_ascii_digit()).collect();
    Ok(if digits.is_empty() {
        "0".into()
    } else {
        digits
    })
}

async fn load_owner_actor_id(db: &Client, owner_user_id: i64) -> Result<String> {
    let row = db.query_opt(
        "SELECT actor_id FROM ap_users WHERE id = $1::bigint AND disabled_at IS NULL LIMIT 1",
        &[&owner_user_id],
    ).await.context("select current notification owner")?
        .context("notification owner missing or disabled")?;
    let actor: Option<String> = row.try_get(0)?;
    let actor = actor.context("notification owner actor missing")?;
    anyhow::ensure!(actor.starts_with("https://"), "notification owner actor invalid");
    Ok(actor.trim_end_matches('/').to_string())
}

pub(crate) fn parse_epoch_secs(s: &str) -> Option<i64> {
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(s) {
        return Some(dt.timestamp());
    }
    if let Ok(dt) = chrono::DateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S%.f%z") {
        return Some(dt.timestamp());
    }
    if let Ok(dt) = chrono::DateTime::parse_from_str(s, "%Y-%m-%dT%H:%M:%S%.f%z") {
        return Some(dt.timestamp());
    }
    // PHP strtotime-friendly: "2026-10-02 18:52:59+00"
    if let Ok(dt) = chrono::DateTime::parse_from_str(s, "%Y-%m-%d %H:%M:%S%z") {
        return Some(dt.timestamp());
    }
    None
}

fn live_redis_key(owner_user_id: i64, scan: i64, last_read: &str, epoch: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(last_read.as_bytes());
    let hash = hex::encode(hasher.finalize());
    let epoch = crate::redis_util::generation_token(epoch);
    format!("vaak:notifications:v1:unread:{owner_user_id}:{epoch}:{scan}:{hash}")
}

fn shadow_redis_key(owner_user_id: i64, scan: i64, last_read: &str, epoch: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(last_read.as_bytes());
    let hash = hex::encode(hasher.finalize());
    let epoch = crate::redis_util::generation_token(epoch);
    format!("vaak:shadow:notifications:v1:unread:{owner_user_id}:{epoch}:{scan}:{hash}")
}

fn digits_only(raw: &str) -> String {
    let nid: String = raw.chars().filter(|c| c.is_ascii_digit()).collect();
    if nid.is_empty() {
        "0".into()
    } else {
        nid
    }
}

fn snowflake_is_unread(nid: &str, last_read: &str) -> bool {
    if nid.is_empty() || nid == "0" {
        return false;
    }
    if nid.len() == last_read.len() {
        nid > last_read
    } else {
        nid.len() > last_read.len()
    }
}

fn unread_cache_payload(state: &UnreadState) -> serde_json::Value {
    serde_json::json!({
        "c": state.count,
        "u": state.latest_unread_id,
        "l": state.latest_id,
        "ts": chrono::Utc::now().timestamp(),
        "source": state.source,
        "mention_kept": state.mention_kept,
        "mention_skipped": state.mention_skipped,
        "follow_kept": state.follow_kept,
        "hidden_skipped": state.hidden_skipped,
        "update_kept": state.update_kept,
    })
}

/// Compute + write Redis. When `live`, also writes the production notif key + file cache.
pub async fn compute_and_cache(
    cfg: &Config,
    owner_user_id: i64,
    compare: bool,
    live: bool,
) -> Result<serde_json::Value> {
    let db = crate::db::connect(&cfg.database_url).await?;
    let mut state = compute_unread(&db, owner_user_id, 80).await?;
    if live {
        state.source = "vaak-worker-live".into();
    }

    let mut redis = redis_util::connect(&cfg.redis_url).await?;
    // Publish the current eligible scan independently of list page size or warmth.
    // Recheck owner and marker before either cache is changed.
    load_owner_actor_id(&db, owner_user_id).await?;
    anyhow::ensure!(load_last_read_id(&db, owner_user_id).await? == state.last_read_id,
        "notification read marker changed during scan");
    let unread_epoch = redis_util::generation(
        &mut redis,
        &redis_util::notification_unread_epoch_key(owner_user_id),
    )
    .await
    .unwrap_or_default();
    let raw_state = state.clone();
    let shadow_payload = unread_cache_payload(&raw_state);
    let shadow_key = shadow_redis_key(owner_user_id, raw_state.scan, &raw_state.last_read_id, &unread_epoch);
    redis_util::json_set(&mut redis, &shadow_key, &shadow_payload, 120).await?;

    let live_key = live_redis_key(owner_user_id, state.scan, &state.last_read_id, &unread_epoch);
    if live {
        let payload = unread_cache_payload(&state);
        redis_util::json_set(&mut redis, &live_key, &payload, 45).await?;
        write_file_cache(cfg, owner_user_id, &state.last_read_id, &payload)?;
        tracing::info!(%live_key, count = state.count, "notif live cache written");
    }

    if compare {
        let live_cache = redis_util::json_get(&mut redis, &live_key).await?;
        tracing::info!(%shadow_key, live = ?live_cache, "notif compare");
        Ok(serde_json::json!({
            "shadow": raw_state,
            "live_mode": live,
            "shadow_redis_key": shadow_key,
            "live_redis_key": live_key,
            "live_cache": live_cache,
        }))
    } else {
        let mut v = serde_json::to_value(&state)?;
        if let Some(obj) = v.as_object_mut() {
            obj.insert("live_mode".into(), serde_json::json!(live));
            obj.insert("live_redis_key".into(), serde_json::json!(live_key));

        }
        Ok(v)
    }
}

fn write_file_cache(
    cfg: &Config,
    owner_user_id: i64,
    last_read: &str,
    payload: &serde_json::Value,
) -> Result<()> {
    use sha1::{Digest, Sha1};
    let mut hasher = Sha1::new();
    hasher.update(last_read.as_bytes());
    let hash12 = hex::encode(hasher.finalize());
    let hash12 = &hash12[..12.min(hash12.len())];
    let dir = &cfg.notif_cache_dir;
    if !dir.is_dir() {
        return Ok(());
    }
    let name = format!("notif_unread_{owner_user_id}_{hash12}.json");
    // owner_user_id is an i64, so this name cannot leave the cache directory.
    // Rejecting ".." is the path-traversal check CodeQL recognizes.
    if name.contains("..") {
        return Ok(());
    }
    let path = dir.join(name);
    let lean = serde_json::json!({
        "c": payload.get("c").cloned().unwrap_or(serde_json::json!(0)),
        "u": payload.get("u").cloned().unwrap_or(serde_json::json!("")),
        "l": payload.get("l").cloned().unwrap_or(serde_json::json!("")),
        "ts": payload.get("ts").cloned().unwrap_or(serde_json::json!(0)),
    });
    std::fs::write(&path, serde_json::to_vec(&lean)?)
        .with_context(|| format!("write {}", path.display()))?;
    Ok(())
}

/// One-shot CLI run: prints the full payload for whoever ran it.
pub async fn run_once(
    cfg: &Config,
    owner_user_id: i64,
    compare: bool,
    live: bool,
) -> Result<UnreadState> {
    let body = compute_and_cache(cfg, owner_user_id, compare, live).await?;
    println!("{}", serde_json::to_string_pretty(&body)?);
    unread_state_from(body)
}

/// Loop run: same work, nothing on stdout. Under systemd stdout lands in
/// journald and syslog, and the pretty payload was ~15 lines per owner every
/// 20 s: about 4 M syslog lines (1 GB) a day.
async fn run_quiet(cfg: &Config, owner_user_id: i64, compare: bool, live: bool) -> Result<UnreadState> {
    unread_state_from(compute_and_cache(cfg, owner_user_id, compare, live).await?)
}

fn unread_state_from(body: serde_json::Value) -> Result<UnreadState> {
    if let Ok(state) = serde_json::from_value::<UnreadState>(body.clone()) {
        Ok(state)
    } else if let Some(shadow) = body.get("shadow") {
        Ok(serde_json::from_value(shadow.clone())?)
    } else {
        anyhow::bail!("unexpected notif payload shape");
    }
}

/// Local account ids for multi-user badge refresh (`disabled_at IS NULL`).
pub async fn list_local_owner_ids(db: &Client) -> Result<Vec<i64>> {
    let rows = db
        .query(
            "SELECT id::bigint FROM ap_users
             WHERE disabled_at IS NULL
             ORDER BY id ASC",
            &[],
        )
        .await
        .context("select ap_users for notif badge")?;
    Ok(rows.iter().map(|r| r.get::<_, i64>(0)).collect())
}

pub async fn run_loop(
    cfg: &Config,
    owner_user_id: i64,
    interval_secs: u64,
    compare: bool,
    live: bool,
) -> Result<()> {
    let interval = std::time::Duration::from_secs(interval_secs.max(5));
    // owner_user_id <= 0 → refresh every non-disabled local account each tick
    // (multi-user cutover). Positive id keeps the single-owner soak path.
    loop {
        let owners: Vec<i64> = if owner_user_id > 0 {
            vec![owner_user_id]
        } else {
            match crate::db::connect(&cfg.database_url).await {
                Ok(db) => match list_local_owner_ids(&db).await {
                    Ok(ids) if !ids.is_empty() => ids,
                    Ok(_) => {
                        tracing::warn!("notif loop: no local ap_users; sleeping");
                        vec![]
                    }
                    Err(e) => {
                        tracing::error!(error = %e, "notif loop: list owners failed");
                        vec![]
                    }
                },
                Err(e) => {
                    tracing::error!(error = %e, "notif loop: db connect failed");
                    vec![]
                }
            }
        };
        for owner in owners {
            match run_quiet(cfg, owner, compare, live).await {
                // debug: one line per owner every 20 s; RUST_LOG=debug brings it back.
                Ok(state) => tracing::debug!(
                    owner,
                    count = state.count,
                    latest = %state.latest_id,
                    live,
                    "notif ok"
                ),
                Err(e) => tracing::error!(owner, error = %e, "notif failed"),
            }
        }
        tokio::time::sleep(interval).await;
    }
}

#[cfg(test)]
mod tests {
    use super::{snowflake_id, snowflake_is_unread};

    #[test]
    fn bluesky_twin_maps_handle_and_did_to_local_actor() {
        let mut twins = std::collections::HashMap::new();
        twins.insert("valerie.bsky.mkultra.monster".to_string(), "https://mkultra.monster/users/cmdr_nova".to_string());
        twins.insert("did:plc:abc".to_string(), "https://mkultra.monster/users/cmdr_nova".to_string());
        let local = "https://mkultra.monster/users/cmdr_nova";
        assert_eq!(super::bsky_twin_local_actor("https://bsky.app/profile/Valerie.bsky.mkultra.monster", &twins).map(String::as_str), Some(local));
        assert_eq!(super::bsky_twin_local_actor("https://bsky.app/profile/did%3Aplc%3Aabc/", &twins).map(String::as_str), Some(local));
        assert!(super::bsky_twin_local_actor("https://bsky.app/profile/someone.bsky.social", &twins).is_none());
        assert!(super::bsky_twin_local_actor("https://mkultra.monster/users/cmdr_nova", &twins).is_none());
    }

    #[test]
    fn snowflake_matches_php_shape() {
        // seconds * 1e9 + type*1e8 + dbId
        // 2026-10-02T18:52:59Z ≈ use fixed: 1790967179 if that is the unix — we
        // just assert structure from a known seconds value via RFC3339 parse.
        let id = snowflake_id(Some("2026-10-02T18:52:59Z"), 1018, 5);
        let n: i64 = id.parse().unwrap();
        assert_eq!(n % 100_000_000, 1018);
        assert_eq!((n % 1_000_000_000) / 100_000_000, 5);
    }

    #[test]
    fn unread_marker_compares_large_decimal_ids_without_float_loss() {
        assert!(snowflake_is_unread("1000000000000000001", "1000000000000000000"));
        assert!(!snowflake_is_unread("1000000000000000000", "1000000000000000000"));
        assert!(!snowflake_is_unread("999999999999999999", "1000000000000000000"));
        assert!(snowflake_is_unread("42", "0"));
        assert!(!snowflake_is_unread("0", "0"));
    }

    /// Cases shared with api/bin/notif-deleted-undo-mute-smoke.php.
    #[test]
    fn deleted_local_target_and_muted_words_match_php() {
        use serde_json::json;
        let note = "https://mkultra.monster/users/ada/notes/post1";
        assert_eq!(super::mention_target_object_id(&format!("{note}#like-0123456789ab")), note);
        assert_eq!(super::mention_target_object_id(&format!("{note}#reblog-abcdef012345")), note);
        assert_eq!(super::mention_target_object_id(&format!("{note}#quote-deadbeef0000")), note);
        assert_eq!(super::mention_target_object_id(&format!("{note}/#announce-4")), note);
        assert!(super::is_local_vaak_note(note));
        assert!(!super::is_local_vaak_note("https://remote.test/users/ada/notes/post1"));
        assert!(!super::is_local_vaak_note("https://bsky.app/profile/ada/post/abc"));
        let missing = std::collections::HashSet::from([note.to_string()]);
        let gone = json!({"id":"1","type":"favourite","status":{"uri":note,"content":"hello"}});
        let remote = json!({"id":"2","type":"mention","status":{"uri":"https://remote.test/users/ada/notes/post1","content":"hello"}});
        let live = json!({"id":"3","type":"mention","status":{"uri":"https://mkultra.monster/users/ada/notes/live","content":"hello"}});
        assert!(super::item_targets_missing_local(&gone, &missing));
        assert!(!super::item_targets_missing_local(&remote, &missing));
        assert!(!super::item_targets_missing_local(&live, &missing));
        assert!(!super::item_targets_missing_local(&gone, &std::collections::HashSet::new()));
        let phrases = vec!["spoiler phrase".to_string(), "cats & dogs".to_string()];
        assert!(crate::hidden::texts_match_muted_phrases(&phrases, &["<p>SPOILER <em>phrase</em></p>", ""]));
        assert!(crate::hidden::texts_match_muted_phrases(&phrases, &["fine", "Cats &amp; dogs"]));
        assert!(!crate::hidden::texts_match_muted_phrases(&phrases, &["A clean post", ""]));
        assert!(!crate::hidden::texts_match_muted_phrases(&[], &["spoiler phrase"]));
        let nested = json!({"status":{"content":"clean","quote":{"quoted_status":{"content":"spoiler phrase"}}}});
        let mut hidden = crate::hidden::HiddenSets { muted_phrases: phrases.clone(), ..Default::default() };
        assert!(crate::hidden::status_hidden(nested.get("status").unwrap(), &hidden));
        hidden.muted_phrases.clear();
        assert!(!crate::hidden::status_hidden(nested.get("status").unwrap(), &hidden));
    }

    #[test]
    fn reaction_emoji_takes_emoji_and_shortcodes_only() {
        assert_eq!(super::reaction_emoji(" 🔥 "), "🔥");
        assert_eq!(super::reaction_emoji("👍🏽"), "👍🏽");
        assert_eq!(super::reaction_emoji("👩‍💻"), "👩‍💻");
        assert_eq!(super::reaction_emoji(":blob_cat:"), ":blob_cat:");
        assert_eq!(super::reaction_emoji("nice post"), "");
        assert_eq!(super::reaction_emoji("<p>hi</p>"), "");
        assert_eq!(super::reaction_emoji("🔥 lol"), "");
        assert_eq!(super::reaction_emoji(""), "");
    }
}
