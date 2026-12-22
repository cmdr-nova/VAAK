//! Viewer interaction flags for Mastodon-shaped statuses (0.7.19).
//!
//! Axum Home/Profile lean paint and `/api/v1/timelines/home` read warm hydrate
//! envelopes that historically hard-coded favourited/reblogged/bookmarked to
//! false. PHP cards call `ap_masto_status_flags_prefetch` on every paint; this
//! module is the Rust parity so likes/boosts/bookmarks survive refresh and stay
//! consistent with Ice Cubes + Bluesky-synced `masto_*` rows.

use std::collections::{HashMap, HashSet};

use anyhow::{Context, Result};
use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tokio_postgres::Client;

pub(crate) fn trim_slash(s: &str) -> &str {
    s.trim().trim_end_matches('/')
}

pub(crate) fn push_key(set: &mut HashSet<String>, raw: &str) {
    let t = raw.trim();
    if t.is_empty() {
        return;
    }
    set.insert(t.to_string());
    let trimmed = trim_slash(t);
    if !trimmed.is_empty() {
        set.insert(trimmed.to_string());
        set.insert(format!("{trimmed}/"));
    }
}

fn bsky_status_key(at_uri: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(at_uri.as_bytes());
    let digest = hex::encode(hasher.finalize());
    format!("bsky:{}", &digest[..32.min(digest.len())])
}

/// `https://bsky.app/profile/{actor}/post/{rkey}` -> (actor, rkey). The actor
/// is a DID or a lowercased handle.
fn bsky_permalink(raw: &str) -> Option<(String, String)> {
    let rest = trim_slash(raw).strip_prefix("https://bsky.app/profile/")?;
    let mut parts = rest.split('/');
    let actor = parts.next().unwrap_or("").replace("%3A", ":").replace("%3a", ":");
    if parts.next() != Some("post") {
        return None;
    }
    let rkey = parts.next().unwrap_or("").split(['?', '#']).next().unwrap_or("");
    if actor.is_empty() || rkey.is_empty() || parts.next().is_some() {
        return None;
    }
    let actor = if actor.starts_with("did:") { actor } else { actor.to_ascii_lowercase() };
    Some((actor, rkey.to_string()))
}

/// Collect status_id + object_id lookup keys for one status (and nested reblog).
pub(crate) fn collect_keys(st: &Value, status_ids: &mut HashSet<String>, object_ids: &mut HashSet<String>) {
    let id = st
        .get("id")
        .and_then(|v| v.as_str())
        .map(str::to_string)
        .or_else(|| st.get("id").and_then(|v| v.as_i64()).map(|n| n.to_string()))
        .unwrap_or_default();
    if !id.is_empty() {
        push_key(status_ids, &id);
        // Bluesky hydrate historically used at:// as id; masto_* rows use bsky:<hash>.
        if id.starts_with("at://") {
            push_key(status_ids, &bsky_status_key(&id));
            push_key(object_ids, &id);
        }
        if id.starts_with("bsky:") || id.starts_with("rss:") {
            push_key(object_ids, &id);
        }
    }

    for key in ["uri", "url"] {
        if let Some(v) = st.get(key).and_then(|v| v.as_str()) {
            push_key(object_ids, v);
            if v.starts_with("at://") {
                push_key(status_ids, &bsky_status_key(v));
                push_key(object_ids, v);
            }
        }
    }

    // Bluesky https permalink often stored as object_id in masto_favourites.
    if let Some(https) = st
        .get("url")
        .and_then(|v| v.as_str())
        .filter(|u| u.contains("bsky.app/"))
    {
        push_key(object_ids, https);
    }

    // A Bluesky mention in Notifications carries only its bsky.app permalink.
    // A like from Home is stored under the at:// URI (bsky:<hash> status id),
    // so a DID permalink also gets its at:// keys. Handle permalinks are
    // resolved from bsky_posts in load_twins.
    for key in ["vaak_bsky_uri", "bsky_uri", "uri", "url"] {
        let Some(raw) = st.get(key).and_then(|v| v.as_str()) else { continue };
        let at = if raw.starts_with("at://") {
            Some(trim_slash(raw).to_string())
        } else {
            bsky_permalink(raw).and_then(|(actor, rkey)| {
                actor.starts_with("did:").then(|| format!("at://{actor}/app.bsky.feed.post/{rkey}"))
            })
        };
        if let Some(at) = at.filter(|at| at.contains("/app.bsky.feed.post/")) {
            push_key(status_ids, &bsky_status_key(&at));
            push_key(object_ids, &at);
        }
    }

    if let Some(inner) = st.get("reblog").filter(|v| v.is_object()) {
        collect_keys(inner, status_ids, object_ids);
    }
}

fn at_record_did(uri: &str) -> Option<&str> {
    let rest = uri.trim().strip_prefix("at://")?;
    let did = rest.split('/').next().unwrap_or("");
    if did.starts_with("did:") {
        Some(did)
    } else {
        None
    }
}

/// Keep a baked Bluesky like/repost record only when this owner still has the
/// action and the record URI belongs to their DID. Shared raw_json viewer
/// state is the ingesting account's, so another local account must not undo it.
fn keep_bsky_record(uri: &str, active: bool, viewer_did: Option<&str>) -> bool {
    if !active {
        return false;
    }
    match (viewer_did, at_record_did(uri)) {
        (Some(viewer), Some(record)) => viewer == record,
        _ => false,
    }
}

fn scrub_bsky_record(st: &mut Value, key: &str, active: bool, viewer_did: Option<&str>) {
    let keep = st
        .get(key)
        .and_then(|v| v.as_str())
        .map(|uri| keep_bsky_record(uri, active, viewer_did))
        .unwrap_or(false);
    if !keep {
        if let Some(obj) = st.as_object_mut() {
            obj.remove(key);
        }
    }
}

/// Fediverse and Bluesky copies of one post (Wafrn and other dual-publishers
/// write the Note URL into the Bluesky record's `fediverseId`; VAAK keeps the
/// pair in `bsky_post_links`). Keyed both ways by slash-trimmed id.
pub type Twins = HashMap<String, Vec<String>>;

fn remember_twin(twins: &mut Twins, a: &str, b: &str) {
    let a = trim_slash(a);
    let b = trim_slash(b);
    if a.is_empty() || b.is_empty() || a == b {
        return;
    }
    let list = twins.entry(a.to_string()).or_default();
    if !list.iter().any(|v| v == b) {
        list.push(b.to_string());
    }
}

/// Add the other copy's keys so a like/boost/bookmark on either copy shows
/// on both (a mention in Notifications is often the fediverse copy while
/// Home shows the Bluesky one).
pub(crate) fn expand_twins(twins: &Twins, status_ids: &mut HashSet<String>, object_ids: &mut HashSet<String>) {
    if twins.is_empty() {
        return;
    }
    // Chains are short (handle permalink -> at:// -> Wafrn Note).
    for _ in 0..3 {
        let mut extra = Vec::new();
        for key in object_ids.iter() {
            if let Some(list) = twins.get(trim_slash(key)) {
                extra.extend(list.iter().filter(|t| !object_ids.contains(t.as_str())).cloned());
            }
        }
        if extra.is_empty() {
            break;
        }
        for key in extra {
            if key.starts_with("at://") {
                push_key(status_ids, &bsky_status_key(&key));
            }
            push_key(object_ids, &key);
        }
    }
}

/// at:// URI this status resolves to through a handle permalink, when the
/// status itself carries none (Bluesky mentions in Notifications). Painters
/// read `vaak_bsky_uri` for the card's data-uri, which the live sync matches.
fn resolved_at_uri(st: &Value, twins: &Twins) -> Option<String> {
    for key in ["vaak_bsky_uri", "bsky_uri", "uri"] {
        if st.get(key).and_then(|v| v.as_str()).is_some_and(|v| v.starts_with("at://")) {
            return None;
        }
    }
    for key in ["url", "uri"] {
        let Some(raw) = st.get(key).and_then(|v| v.as_str()) else { continue };
        if bsky_permalink(raw).is_none() {
            continue;
        }
        if let Some(at) = twins
            .get(trim_slash(raw))
            .and_then(|list| list.iter().find(|t| t.starts_with("at://")))
        {
            return Some(at.clone());
        }
    }
    None
}

/// Lookup keys for `bsky_post_links`: at:// URIs, and https object ids
/// (plus Wafrn's Note form of an activity id).
fn twin_lookup_keys(object_ids: &HashSet<String>) -> (Vec<String>, Vec<String>) {
    let mut at = HashSet::new();
    let mut https = HashSet::new();
    for key in object_ids {
        let key = trim_slash(key);
        if key.starts_with("at://") {
            at.insert(key.to_string());
        } else if key.starts_with("https://") && !key.starts_with("https://bsky.app/") {
            https.insert(key.to_string());
            https.insert(format!("{key}/"));
            let canonical = crate::wafrn_crosspost::post_identity(key);
            if !canonical.is_empty() {
                https.insert(format!("{canonical}/"));
                https.insert(canonical);
            }
        }
    }
    (at.into_iter().collect(), https.into_iter().collect())
}

/// Handle permalinks (`bsky.app/profile/name.example/post/rkey`) to at://
/// URIs, from cached posts. Uses the bsky_posts rkey expression index.
async fn load_handle_permalinks(db: &Client, object_ids: &HashSet<String>, twins: &mut Twins) -> Vec<String> {
    let mut wanted: HashMap<String, Vec<(String, String)>> = HashMap::new();
    for key in object_ids {
        let key = trim_slash(key);
        if let Some((actor, rkey)) = bsky_permalink(key) {
            if !actor.starts_with("did:") {
                wanted.entry(rkey).or_default().push((actor, key.to_string()));
            }
        }
    }
    if wanted.is_empty() {
        return Vec::new();
    }
    let rkeys: Vec<String> = wanted.keys().cloned().collect();
    let Ok(rows) = db
        .query(
            "SELECT bsky_uri, lower(COALESCE(author_handle, '')) FROM bsky_posts
             WHERE split_part(bsky_uri, '/app.bsky.feed.post/', 2) = ANY($1)",
            &[&rkeys],
        )
        .await
    else {
        return Vec::new();
    };
    let mut found = Vec::new();
    for row in rows {
        let uri: String = row.get(0);
        let handle: String = row.get(1);
        let Some(rkey) = uri.split("/app.bsky.feed.post/").nth(1) else { continue };
        let Some(links) = wanted.get(rkey) else { continue };
        for (actor, permalink) in links {
            if !handle.is_empty() && handle == *actor {
                remember_twin(twins, permalink, &uri);
                remember_twin(twins, &uri, permalink);
                found.push(uri.clone());
            }
        }
    }
    found
}

pub async fn load_twins(db: &Client, object_ids: &HashSet<String>) -> Twins {
    let mut twins = Twins::new();
    let resolved = load_handle_permalinks(db, object_ids, &mut twins).await;
    let mut keys = object_ids.clone();
    for uri in resolved {
        push_key(&mut keys, &uri);
    }
    let object_ids = &keys;
    let (at, https) = twin_lookup_keys(object_ids);
    if at.is_empty() && https.is_empty() {
        return twins;
    }
    let rows = db
        .query(
            "SELECT bsky_uri, fediverse_id FROM bsky_post_links
             WHERE fediverse_id IS NOT NULL AND fediverse_id <> ''
               AND (bsky_uri = ANY($1) OR fediverse_id = ANY($2))",
            &[&at, &https],
        )
        .await;
    let Ok(rows) = rows else {
        // Missing table on a fresh box: no twins, flags still apply.
        return twins;
    };
    for row in rows {
        let uri: String = row.get(0);
        let fedi: Option<String> = row.get(1);
        let Some(fedi) = fedi else { continue };
        let fedi = trim_slash(&fedi).to_string();
        if !uri.starts_with("at://") || !fedi.starts_with("https://") {
            continue;
        }
        remember_twin(&mut twins, &uri, &fedi);
        remember_twin(&mut twins, &fedi, &uri);
        // The status may carry Wafrn's activity id; map that form too.
        for key in object_ids {
            let key = trim_slash(key);
            if key.starts_with("https://") && crate::wafrn_crosspost::post_identity(key) == fedi {
                remember_twin(&mut twins, key, &uri);
            }
        }
    }
    twins
}

#[cfg(test)]
fn apply_one(
    st: &mut Value,
    fav: &HashSet<String>,
    bm: &HashSet<String>,
    rb: &HashSet<String>,
    viewer_did: Option<&str>,
) {
    apply_one_with_twins(st, fav, bm, rb, viewer_did, &Twins::new());
}

fn apply_one_with_twins(
    st: &mut Value,
    fav: &HashSet<String>,
    bm: &HashSet<String>,
    rb: &HashSet<String>,
    viewer_did: Option<&str>,
    twins: &Twins,
) {
    if let Some(at) = resolved_at_uri(st, twins) {
        st["vaak_bsky_uri"] = json!(at);
    }
    let mut sids = HashSet::new();
    let mut oids = HashSet::new();
    collect_keys(st, &mut sids, &mut oids);
    expand_twins(twins, &mut sids, &mut oids);
    let favourited = sids.iter().any(|k| fav.contains(k)) || oids.iter().any(|k| fav.contains(k));
    let bookmarked = sids.iter().any(|k| bm.contains(k)) || oids.iter().any(|k| bm.contains(k));
    let reblogged = sids.iter().any(|k| rb.contains(k)) || oids.iter().any(|k| rb.contains(k));
    // Authoritative for this owner. Warm envelopes bake another account's
    // Bluesky viewer.like / a boost row as true and never undo it.
    st["favourited"] = json!(favourited);
    st["bookmarked"] = json!(bookmarked);
    st["reblogged"] = json!(reblogged);
    scrub_bsky_record(st, "vaak_bsky_like_record", favourited, viewer_did);
    scrub_bsky_record(st, "vaak_bsky_repost_record", reblogged, viewer_did);
    if let Some(inner) = st.get_mut("reblog").filter(|v| v.is_object()) {
        // Nested original keeps its own viewer flags (PHP applies recursively).
        let mut nested = inner.clone();
        apply_one_with_twins(&mut nested, fav, bm, rb, viewer_did, twins);
        *inner = nested;
    }
}

/// The account's own reaction emoji on a liked post (`masto_favourites.emoji`)
/// as `vaak_my_reaction`; a plain like or no like clears it.
fn stamp_reaction(st: &mut Value, react: &std::collections::HashMap<String, String>, twins: &Twins) {
    let mut emoji = String::new();
    if st.get("favourited").and_then(Value::as_bool) == Some(true) && !react.is_empty() {
        let mut sids = HashSet::new();
        let mut oids = HashSet::new();
        collect_keys(st, &mut sids, &mut oids);
        expand_twins(twins, &mut sids, &mut oids);
        if let Some(found) = sids.iter().chain(oids.iter()).find_map(|k| react.get(k)) {
            emoji = found.clone();
        }
    }
    if let Some(map) = st.as_object_mut() {
        if emoji.is_empty() {
            map.remove("vaak_my_reaction");
        } else {
            map.insert("vaak_my_reaction".into(), json!(emoji));
        }
    }
    if let Some(inner) = st.get_mut("reblog").filter(|v| v.is_object()) {
        stamp_reaction(inner, react, twins);
    }
}

async fn load_viewer_did(db: &Client, owner: i64) -> Option<String> {
    if owner < 1 {
        return None;
    }
    let row = db
        .query_opt(
            "SELECT did FROM bsky_sessions WHERE owner_user_id = $1::bigint",
            &[&owner],
        )
        .await
        .ok()??;
    let did: String = row.try_get(0).ok()?;
    if did.starts_with("did:") {
        Some(did)
    } else {
        None
    }
}

async fn load_hits(
    db: &Client,
    owner: i64,
    status_ids: &[String],
    object_ids: &[String],
) -> Result<Hits> {
    let mut fav = HashSet::new();
    let mut bm = HashSet::new();
    let mut rb = HashSet::new();
    let mut react = std::collections::HashMap::new();
    if owner < 1 {
        return Ok((fav, bm, rb, react));
    }

    let fav_status = async {
        if status_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT status_id FROM masto_favourites
             WHERE owner_user_id = $1::bigint AND status_id = ANY($2)",
            &[&owner, &status_ids],
        ).await.context("select masto_favourites by status_id")
    };
    let bm_status = async {
        if status_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT status_id FROM masto_bookmarks
             WHERE owner_user_id = $1::bigint AND status_id = ANY($2)",
            &[&owner, &status_ids],
        ).await.context("select masto_bookmarks by status_id")
    };
    let rb_status = async {
        if status_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT status_id FROM masto_reblogs
             WHERE owner_user_id = $1::bigint AND status_id = ANY($2)",
            &[&owner, &status_ids],
        ).await.context("select masto_reblogs by status_id")
    };
    let fav_object = async {
        if object_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT object_id FROM masto_favourites
             WHERE owner_user_id = $1::bigint AND object_id = ANY($2)",
            &[&owner, &object_ids],
        ).await.context("select masto_favourites by object_id")
    };
    let bm_object = async {
        if object_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT object_id FROM masto_bookmarks
             WHERE owner_user_id = $1::bigint AND object_id = ANY($2)",
            &[&owner, &object_ids],
        ).await.context("select masto_bookmarks by object_id")
    };
    let rb_object = async {
        if object_ids.is_empty() { return Ok(Vec::new()); }
        db.query(
            "SELECT object_id FROM masto_reblogs
             WHERE owner_user_id = $1::bigint AND object_id = ANY($2)",
            &[&owner, &object_ids],
        ).await.context("select masto_reblogs by object_id")
    };
    // Own emoji reactions (masto_favourite_reactions). Missing table or a
    // failed read shows plain hearts, never an error.
    let reactions = async {
        if status_ids.is_empty() && object_ids.is_empty() { return Ok::<_, anyhow::Error>(Vec::new()); }
        Ok(db.query(
            "SELECT status_id, object_id, emoji FROM masto_favourite_reactions
             WHERE owner_user_id = $1::bigint AND (status_id = ANY($2) OR object_id = ANY($3))",
            &[&owner, &status_ids, &object_ids],
        ).await.unwrap_or_default())
    };
    let (fav_status, bm_status, rb_status, fav_object, bm_object, rb_object, reactions) = tokio::try_join!(
        fav_status, bm_status, rb_status, fav_object, bm_object, rb_object, reactions,
    )?;
    for row in reactions {
        let emoji: String = row.get(2);
        let sid: String = row.get(0);
        let oid: String = row.get(1);
        remember_reaction(&mut react, &sid, Some(emoji.clone()));
        if !oid.is_empty() {
            remember_reaction(&mut react, &oid, Some(emoji));
        }
    }
    for row in fav_status {
        let sid: String = row.get(0);
        push_key(&mut fav, &sid);
    }
    for row in bm_status {
        let sid: String = row.get(0);
        push_key(&mut bm, &sid);
    }
    for row in rb_status {
        let sid: String = row.get(0);
        push_key(&mut rb, &sid);
    }
    for row in fav_object {
        let oid: Option<String> = row.get(0);
        if let Some(oid) = oid { push_key(&mut fav, &oid); }
    }
    for row in bm_object {
        let oid: Option<String> = row.get(0);
        if let Some(oid) = oid { push_key(&mut bm, &oid); }
    }
    for row in rb_object {
        let oid: Option<String> = row.get(0);
        if let Some(oid) = oid { push_key(&mut rb, &oid); }
    }

    Ok((fav, bm, rb, react))
}

type Hits = (HashSet<String>, HashSet<String>, HashSet<String>, std::collections::HashMap<String, String>);

fn remember_reaction(react: &mut std::collections::HashMap<String, String>, raw: &str, emoji: Option<String>) {
    let Some(emoji) = emoji.filter(|e| !e.is_empty()) else { return };
    let mut keys = HashSet::new();
    push_key(&mut keys, raw);
    for key in keys {
        react.insert(key, emoji.clone());
    }
}

/// Overlay this owner's fav/boost/bookmark state onto Mastodon-shaped statuses.
///
/// Always writes true and false. A miss is not "leave the envelope alone":
/// hydrate bakes boost cards and the ingesting Bluesky account's viewer
/// flags as true, and that stuck state survived logout and account switch.
pub async fn apply_to_statuses(db: &Client, owner_user_id: i64, statuses: &mut [Value]) -> Result<()> {
    if statuses.is_empty() {
        return Ok(());
    }
    let viewer_did_fut = load_viewer_did(db, owner_user_id);
    let hits_fut = async {
        if owner_user_id > 0 {
            let mut status_ids = HashSet::new();
            let mut object_ids = HashSet::new();
            for st in statuses.iter() {
                if st.is_object() {
                    collect_keys(st, &mut status_ids, &mut object_ids);
                }
            }
            if status_ids.is_empty() && object_ids.is_empty() {
                Ok::<_, anyhow::Error>((HashSet::new(), HashSet::new(), HashSet::new(), Default::default(), Twins::new()))
            } else {
                let twins = load_twins(db, &object_ids).await;
                expand_twins(&twins, &mut status_ids, &mut object_ids);
                let sid_list: Vec<String> = status_ids.into_iter().collect();
                let oid_list: Vec<String> = object_ids.into_iter().collect();
                let (fav, bm, rb, react) = load_hits(db, owner_user_id, &sid_list, &oid_list).await?;
                Ok((fav, bm, rb, react, twins))
            }
        } else {
            Ok::<_, anyhow::Error>((HashSet::new(), HashSet::new(), HashSet::new(), Default::default(), Twins::new()))
        }
    };
    let (viewer_did, hits) = tokio::join!(viewer_did_fut, hits_fut);
    let (fav, bm, rb, react, twins) = hits?;
    let did = viewer_did.as_deref();
    for st in statuses.iter_mut() {
        if st.is_object() {
            apply_one_with_twins(st, &fav, &bm, &rb, did, &twins);
            stamp_reaction(st, &react, &twins);
        }
    }
    // Every painter that gets viewer flags also gets the same engagement
    // totals, so a post shows the same numbers on Home, profiles, threads
    // and Notifications. Guests (owner 0) load twins here.
    let twins = if owner_user_id > 0 {
        twins
    } else {
        let mut object_ids = HashSet::new();
        let mut status_ids = HashSet::new();
        for st in statuses.iter() {
            if st.is_object() {
                collect_keys(st, &mut status_ids, &mut object_ids);
            }
        }
        load_twins(db, &object_ids).await
    };
    crate::engagement_counts::apply(db, statuses, &twins).await;
    // Warm envelopes keep a post's text from before an edit; paint the
    // stored edit instead (one read, local notes only).
    crate::local_edits::apply(db, statuses).await;
    Ok(())
}

/// Same overlay for self-thread parents keyed by URI.
pub async fn apply_to_status_map(
    db: &Client,
    owner_user_id: i64,
    statuses: &mut std::collections::HashMap<String, Value>,
) -> Result<()> {
    if statuses.is_empty() {
        return Ok(());
    }
    let keys: Vec<String> = statuses.keys().cloned().collect();
    let mut vals = Vec::with_capacity(keys.len());
    for key in &keys {
        if let Some(value) = statuses.get(key) {
            vals.push(value.clone());
        }
    }
    apply_to_statuses(db, owner_user_id, &mut vals).await?;
    for (key, value) in keys.into_iter().zip(vals) {
        statuses.insert(key, value);
    }
    Ok(())
}

/// Convenience: connect and apply (Home HTML / profile HTML paint paths).
pub async fn apply_to_statuses_with_cfg(
    database_url: &str,
    owner_user_id: i64,
    statuses: &mut [Value],
) -> Result<()> {
    if statuses.is_empty() {
        return Ok(());
    }
    let db = crate::db::connect(database_url).await?;
    apply_to_statuses(&db, owner_user_id, statuses).await
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn bsky_at_uri_expands_hash_status_key() {
        let st = json!({
            "id": "at://did:plc:abc/app.bsky.feed.post/xyz",
            "uri": "at://did:plc:abc/app.bsky.feed.post/xyz",
            "url": "https://bsky.app/profile/did:plc:abc/post/xyz",
            "favourited": false
        });
        let mut sids = HashSet::new();
        let mut oids = HashSet::new();
        collect_keys(&st, &mut sids, &mut oids);
        assert!(sids.iter().any(|k| k.starts_with("bsky:")));
        assert!(oids.contains("https://bsky.app/profile/did:plc:abc/post/xyz"));
    }

    #[test]
    fn apply_one_marks_by_object_id() {
        let mut st = json!({
            "id": "1791",
            "uri": "https://example.com/users/a/statuses/1",
            "url": "https://example.com/users/a/statuses/1",
            "favourited": false,
            "bookmarked": false,
            "reblogged": false
        });
        let mut fav = HashSet::new();
        push_key(&mut fav, "https://example.com/users/a/statuses/1");
        let bm = HashSet::new();
        let rb = HashSet::new();
        apply_one(&mut st, &fav, &bm, &rb, None);
        assert_eq!(st["favourited"], json!(true));
        assert_eq!(st["bookmarked"], json!(false));
        assert_eq!(st["reblogged"], json!(false));
    }

    #[test]
    fn apply_one_clears_baked_flags_and_foreign_bsky_records() {
        let mut st = json!({
            "id": "announce-wrapper",
            "uri": "https://mkultra.monster/users/cmdr_nova/announces/1",
            "favourited": true,
            "bookmarked": true,
            "reblogged": true,
            "vaak_bsky_like_record": "at://did:plc:other/app.bsky.feed.like/abc",
            "vaak_bsky_repost_record": "at://did:plc:other/app.bsky.feed.repost/abc",
            "reblog": {
                "id": "1791",
                "uri": "https://example.com/users/a/statuses/1",
                "favourited": true,
                "reblogged": true,
                "bookmarked": false
            }
        });
        apply_one(
            &mut st,
            &HashSet::new(),
            &HashSet::new(),
            &HashSet::new(),
            Some("did:plc:me"),
        );
        assert_eq!(st["favourited"], json!(false));
        assert_eq!(st["bookmarked"], json!(false));
        assert_eq!(st["reblogged"], json!(false));
        assert!(st.get("vaak_bsky_like_record").is_none());
        assert!(st.get("vaak_bsky_repost_record").is_none());
        assert_eq!(st["reblog"]["favourited"], json!(false));
        assert_eq!(st["reblog"]["reblogged"], json!(false));
    }

    #[test]
    fn twin_copy_shares_like_both_ways() {
        let fedi = "https://mu.social/fediverse/post/abc";
        let at = "at://did:plc:wafrn/app.bsky.feed.post/xyz";
        let mut twins = Twins::new();
        remember_twin(&mut twins, at, fedi);
        remember_twin(&mut twins, fedi, at);

        // Liked on Bluesky (Home): the fediverse mention in Notifications shows it.
        let mut fav = HashSet::new();
        push_key(&mut fav, &bsky_status_key(at));
        let mut mention = json!({ "id": "5511", "uri": fedi, "url": fedi });
        apply_one_with_twins(&mut mention, &fav, &HashSet::new(), &HashSet::new(), None, &twins);
        assert_eq!(mention["favourited"], json!(true));
        assert_eq!(mention["reblogged"], json!(false));

        // Bookmarked on the fediverse copy: the Bluesky card shows it.
        let mut bm = HashSet::new();
        push_key(&mut bm, fedi);
        let mut card = json!({ "id": at, "uri": at, "url": "https://bsky.app/profile/did:plc:wafrn/post/xyz" });
        apply_one_with_twins(&mut card, &HashSet::new(), &bm, &HashSet::new(), None, &twins);
        assert_eq!(card["bookmarked"], json!(true));
        assert_eq!(card["favourited"], json!(false));

        // No link, no sharing.
        let mut other = json!({ "id": "77", "uri": "https://mu.social/fediverse/post/other" });
        apply_one_with_twins(&mut other, &fav, &bm, &HashSet::new(), None, &twins);
        assert_eq!(other["favourited"], json!(false));
        assert_eq!(other["bookmarked"], json!(false));
    }

    #[test]
    fn bluesky_mention_permalink_matches_home_like() {
        // Liked on Home: stored as bsky:<hash of at://> + did permalink.
        let at = "at://did:plc:glam/app.bsky.feed.post/3mabc";
        let mut fav = HashSet::new();
        push_key(&mut fav, &bsky_status_key(at));
        push_key(&mut fav, "https://bsky.app/profile/did:plc:glam/post/3mabc");

        // Notifications: a mention row carries only the handle permalink.
        let handle_url = "https://bsky.app/profile/glamgothcollective.mu.social/post/3mabc";
        let mut twins = Twins::new();
        remember_twin(&mut twins, handle_url, at);
        remember_twin(&mut twins, at, handle_url);
        let mut mention = json!({ "id": "116", "uri": handle_url, "url": handle_url });
        apply_one_with_twins(&mut mention, &fav, &HashSet::new(), &HashSet::new(), None, &twins);
        assert_eq!(mention["favourited"], json!(true));
        assert_eq!(mention["vaak_bsky_uri"], json!(at));

        // DID permalinks need no lookup.
        let did_url = "https://bsky.app/profile/did:plc:glam/post/3mabc";
        let mut by_did = json!({ "id": "117", "uri": did_url, "url": did_url });
        let mut only_hash = HashSet::new();
        push_key(&mut only_hash, &bsky_status_key(at));
        apply_one_with_twins(&mut by_did, &only_hash, &HashSet::new(), &HashSet::new(), None, &Twins::new());
        assert_eq!(by_did["favourited"], json!(true));

        // Unresolved handle permalink stays as it was.
        let mut other = json!({ "id": "118", "uri": "https://bsky.app/profile/x.example/post/zz", "url": "https://bsky.app/profile/x.example/post/zz" });
        apply_one_with_twins(&mut other, &fav, &HashSet::new(), &HashSet::new(), None, &twins);
        assert_eq!(other["favourited"], json!(false));
        assert!(other.get("vaak_bsky_uri").is_none());
    }

    #[test]
    fn permalink_parser() {
        assert_eq!(
            bsky_permalink("https://bsky.app/profile/Name.Example/post/3abc/"),
            Some(("name.example".to_string(), "3abc".to_string()))
        );
        assert_eq!(
            bsky_permalink("https://bsky.app/profile/did%3Aplc%3Ax/post/3abc"),
            Some(("did:plc:x".to_string(), "3abc".to_string()))
        );
        assert_eq!(bsky_permalink("https://bsky.app/profile/name.example"), None);
        assert_eq!(bsky_permalink("https://bsky.app/profile/a/post/1/liked-by"), None);
    }

    #[test]
    fn twin_lookup_keys_cover_wafrn_activity_ids() {
        let mut oids = HashSet::new();
        push_key(&mut oids, "https://mu.social/fediverse/activity/post/abc");
        push_key(&mut oids, "at://did:plc:x/app.bsky.feed.post/1");
        push_key(&mut oids, "https://bsky.app/profile/did:plc:x/post/1");
        let (at, https) = twin_lookup_keys(&oids);
        assert_eq!(at, vec!["at://did:plc:x/app.bsky.feed.post/1".to_string()]);
        assert!(https.contains(&"https://mu.social/fediverse/post/abc".to_string()));
        assert!(https.contains(&"https://mu.social/fediverse/activity/post/abc".to_string()));
        assert!(!https.iter().any(|k| k.contains("bsky.app")));
    }

    #[test]
    fn apply_one_keeps_own_bsky_like_record_only_while_favourited() {
        let uri = "at://did:plc:author/app.bsky.feed.post/xyz";
        let mut st = json!({
            "id": "bsky:abc",
            "uri": uri,
            "url": "https://bsky.app/profile/did:plc:author/post/xyz",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "vaak_bsky_like_record": "at://did:plc:me/app.bsky.feed.like/abc"
        });
        let mut fav = HashSet::new();
        push_key(&mut fav, "bsky:abc");
        apply_one(&mut st, &fav, &HashSet::new(), &HashSet::new(), Some("did:plc:me"));
        assert_eq!(st["favourited"], json!(true));
        assert_eq!(
            st["vaak_bsky_like_record"],
            json!("at://did:plc:me/app.bsky.feed.like/abc")
        );

        let mut cleared = st.clone();
        apply_one(
            &mut cleared,
            &HashSet::new(),
            &HashSet::new(),
            &HashSet::new(),
            Some("did:plc:me"),
        );
        assert_eq!(cleared["favourited"], json!(false));
        assert!(cleared.get("vaak_bsky_like_record").is_none());
    }

    #[test]
    fn own_reaction_is_stamped_only_on_liked_posts() {
        let mut react = std::collections::HashMap::new();
        react.insert("https://m.test/notes/1".to_string(), "🔥".to_string());
        let mut liked = json!({"id": "5", "uri": "https://m.test/notes/1", "favourited": true});
        stamp_reaction(&mut liked, &react, &Twins::new());
        assert_eq!(liked["vaak_my_reaction"], json!("🔥"));
        let mut unliked = json!({"id": "5", "uri": "https://m.test/notes/1", "favourited": false, "vaak_my_reaction": "🔥"});
        stamp_reaction(&mut unliked, &react, &Twins::new());
        assert!(unliked.get("vaak_my_reaction").is_none());
    }
}
