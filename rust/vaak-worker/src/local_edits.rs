//! Edited local posts, painted with their current text.
//!
//! Home, Local and Federated (web and the Mastodon API) are painted from warm
//! hydrate envelopes in Redis that hold whole status JSON. An edit changes
//! `outbox_notes.content` and `masto_statuses.edited_at` but none of those
//! envelopes, so every viewer kept seeing the old text until the next rewarm
//! (minutes on a busy Home). This pass runs with the viewer-flag overlay on
//! every painter: for each local note that has been edited it puts back the
//! stored text, CW, sensitive flag and `edited_at`. One indexed read per
//! paint, and only for local note URIs on the page.

use std::collections::{HashMap, HashSet};

use serde_json::{json, Value};
use tokio_postgres::Client;

const LOCAL_ACTOR_PREFIX: &str = "https://mkultra.monster/users/";

#[derive(Debug, Clone, PartialEq)]
pub(crate) struct Edited {
    pub content: String,
    pub spoiler_text: String,
    pub sensitive: bool,
    pub edited_at: String,
}

fn local_note_key(raw: &str) -> Option<String> {
    let t = raw.trim().trim_end_matches('/');
    let rest = t.strip_prefix(LOCAL_ACTOR_PREFIX)?;
    let (user, note) = rest.split_once("/notes/")?;
    if user.is_empty() || note.is_empty() || note.contains('/') || note.contains('#') {
        return None;
    }
    Some(t.to_string())
}

/// The status objects a card paints text from: the status itself, the post
/// inside a boost, and a quoted post.
fn for_each_target<'a>(st: &'a mut Value, f: &mut dyn FnMut(&'a mut Value)) {
    let Some(obj) = st.as_object_mut() else { return };
    // Split borrows: take the nested parts out by key.
    let mut reblog = None;
    let mut quoted = None;
    let mut preview = None;
    for (k, v) in obj.iter_mut() {
        match k.as_str() {
            "reblog" if v.is_object() => reblog = Some(v),
            "quote" => {
                if let Some(q) = v.get_mut("quoted_status").filter(|q| q.is_object()) {
                    quoted = Some(q);
                }
            }
            "vaak_quote_preview" if v.is_object() => preview = Some(v),
            _ => {}
        }
    }
    if let Some(r) = reblog {
        f(r);
    }
    if let Some(q) = quoted {
        f(q);
    }
    if let Some(p) = preview {
        f(p);
    }
}

fn status_key(st: &Value) -> Option<String> {
    for field in ["uri", "url", "id"] {
        if let Some(k) = st.get(field).and_then(Value::as_str).and_then(local_note_key) {
            return Some(k);
        }
    }
    None
}

fn collect(statuses: &[Value]) -> HashSet<String> {
    let mut keys = HashSet::new();
    for st in statuses {
        if let Some(k) = status_key(st) {
            keys.insert(k);
        }
        for nested in ["reblog", "vaak_quote_preview"] {
            if let Some(k) = st.get(nested).and_then(status_key) {
                keys.insert(k);
            }
        }
        if let Some(k) = st.get("quote").and_then(|q| q.get("quoted_status")).and_then(status_key) {
            keys.insert(k);
        }
    }
    keys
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
    out
}

/// Overwrite one status with its edited fields. Same media-only rule as
/// `home_hydrate_ranked::materialize_outbox`: a placeholder body beside media
/// paints as no text.
pub(crate) fn apply_one(st: &mut Value, edit: &Edited) {
    let has_media = st
        .get("media_attachments")
        .and_then(Value::as_array)
        .is_some_and(|a| !a.is_empty());
    let mut content = edit.content.clone();
    let plain = strip_tags(&content);
    let plain = plain.trim();
    if has_media
        && (plain.is_empty()
            || matches!(plain, "(attachment)" | "(media)" | "(poll)" | "(quote)" | "(boost)"))
    {
        content.clear();
    } else if content.trim().is_empty() {
        content = "<p></p>".to_string();
    }
    st["content"] = json!(content);
    st["spoiler_text"] = json!(edit.spoiler_text);
    st["sensitive"] = json!(edit.sensitive || !edit.spoiler_text.trim().is_empty());
    st["edited_at"] = json!(edit.edited_at);
}

pub(crate) fn apply_map(statuses: &mut [Value], edits: &HashMap<String, Edited>) {
    if edits.is_empty() {
        return;
    }
    for st in statuses.iter_mut() {
        if let Some(e) = status_key(st).and_then(|k| edits.get(&k)) {
            apply_one(st, e);
        }
        let mut nested: Vec<&mut Value> = Vec::new();
        for_each_target(st, &mut |v| nested.push(v));
        for v in nested {
            if let Some(e) = status_key(v).and_then(|k| edits.get(&k)) {
                apply_one(v, e);
            }
        }
    }
}

fn truthy(v: &Value) -> bool {
    match v {
        Value::Bool(b) => *b,
        Value::Number(n) => n.as_i64().unwrap_or(0) != 0,
        Value::String(s) => matches!(s.trim(), "1" | "t" | "true"),
        _ => false,
    }
}

/// Mastodon-style ISO time from the stored `gmdate('c')` text.
fn iso(raw: &str) -> String {
    let t = raw.trim();
    if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(t) {
        return dt
            .with_timezone(&chrono::Utc)
            .format("%Y-%m-%dT%H:%M:%S%.3fZ")
            .to_string();
    }
    t.to_string()
}

async fn load(db: &Client, keys: &HashSet<String>) -> HashMap<String, Edited> {
    let mut out = HashMap::new();
    if keys.is_empty() {
        return out;
    }
    let mut ids: Vec<String> = Vec::with_capacity(keys.len() * 2);
    for k in keys {
        ids.push(k.clone());
        ids.push(format!("{k}/"));
    }
    // masto_statuses.note_id is unique and indexed; outbox_notes.id is the PK.
    let rows = match db
        .query(
            "SELECT m.note_id, to_jsonb(m) AS m, COALESCE(o.content, '') AS content
               FROM masto_statuses m
               LEFT JOIN outbox_notes o ON o.id = rtrim(m.note_id, '/')
              WHERE m.note_id = ANY($1)
                AND COALESCE(m.edited_at::text, '') <> ''",
            &[&ids],
        )
        .await
    {
        Ok(rows) => rows,
        Err(e) => {
            tracing::debug!("local_edits: {e}");
            return out;
        }
    };
    for row in rows {
        let note: String = row.get(0);
        let m: Value = row.get(1);
        let content: String = row.get(2);
        let key = note.trim().trim_end_matches('/').to_string();
        let edited_at = m.get("edited_at").and_then(Value::as_str).unwrap_or("").to_string();
        // No outbox row means nothing to paint from: keep the envelope's copy.
        if edited_at.trim().is_empty() || content.trim().is_empty() {
            continue;
        }
        out.insert(
            key,
            Edited {
                content,
                spoiler_text: m.get("spoiler_text").and_then(Value::as_str).unwrap_or("").to_string(),
                sensitive: m.get("sensitive").map(truthy).unwrap_or(false),
                edited_at: iso(&edited_at),
            },
        );
    }
    out
}

/// Put each edited local post's current text on the page's statuses.
pub async fn apply(db: &Client, statuses: &mut [Value]) {
    let keys = collect(statuses);
    if keys.is_empty() {
        return;
    }
    let edits = load(db, &keys).await;
    apply_map(statuses, &edits);
}

#[cfg(test)]
mod tests {
    use super::*;

    fn edit(text: &str) -> Edited {
        Edited {
            content: text.to_string(),
            spoiler_text: String::new(),
            sensitive: false,
            edited_at: "2026-12-14T18:00:00.000Z".into(),
        }
    }

    #[test]
    fn keys_only_local_notes() {
        assert_eq!(
            local_note_key("https://mkultra.monster/users/cmdr_nova/notes/abc/").as_deref(),
            Some("https://mkultra.monster/users/cmdr_nova/notes/abc")
        );
        assert!(local_note_key("https://mastodon.social/users/x/statuses/1").is_none());
        assert!(local_note_key("https://mkultra.monster/users/a/notes/abc#announce-9").is_none());
        assert!(local_note_key("at://did:plc:x/app.bsky.feed.post/1").is_none());
    }

    #[test]
    fn overlays_top_boost_and_quote() {
        let note = "https://mkultra.monster/users/cmdr_nova/notes/abc";
        let mut statuses = vec![
            json!({"uri": note, "content": "<p>old</p>", "spoiler_text": "", "sensitive": false, "edited_at": null, "media_attachments": []}),
            json!({"uri": "https://x.example/b/1", "content": "", "reblog": {"uri": note, "content": "<p>old</p>", "media_attachments": []}}),
            json!({"uri": "https://x.example/q/1", "content": "<p>mine</p>", "quote": {"state": "accepted", "quoted_status": {"uri": note, "content": "<p>old</p>"}}}),
            json!({"uri": "https://mkultra.monster/users/cmdr_nova/notes/other", "content": "<p>keep</p>"}),
        ];
        let mut edits = HashMap::new();
        edits.insert(note.to_string(), edit("<p>new</p>"));
        apply_map(&mut statuses, &edits);
        assert_eq!(statuses[0]["content"], "<p>new</p>");
        assert_eq!(statuses[0]["edited_at"], "2026-12-14T18:00:00.000Z");
        assert_eq!(statuses[1]["reblog"]["content"], "<p>new</p>");
        assert_eq!(statuses[1]["content"], "");
        assert_eq!(statuses[2]["quote"]["quoted_status"]["content"], "<p>new</p>");
        assert_eq!(statuses[2]["content"], "<p>mine</p>");
        assert_eq!(statuses[3]["content"], "<p>keep</p>");
        let keys = collect(&statuses);
        assert!(keys.contains(note));
    }

    #[test]
    fn media_placeholder_paints_empty_and_cw_sets_sensitive() {
        let mut st = json!({"uri": "u", "content": "<p>x</p>", "media_attachments": [{"id": "1"}]});
        let mut e = edit("<p>(media)</p>");
        e.spoiler_text = "spoilers".into();
        apply_one(&mut st, &e);
        assert_eq!(st["content"], "");
        assert_eq!(st["sensitive"], true);
        assert_eq!(st["spoiler_text"], "spoilers");
    }

    #[test]
    fn iso_from_php_c_format() {
        assert_eq!(iso("2026-12-14T18:00:05+00:00"), "2026-12-14T18:00:05.000Z");
    }
}
