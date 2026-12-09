//! Shadow prediction for incoming `Create` (Rust cutover F8, first slice).
//!
//! `Create` is most of the inbox (about 57% of deliveries). After the block
//! checks, `ap_route_verified_activity` sends it down its generic tail:
//!
//! - it touches a local account (`ap_activity_touches_local`) and is public:
//!   `local_observe` (`ap_local_observe` stores mentions and replies);
//! - it touches a local account and is not public: poll votes, direct
//!   messages, followers-only posts from followed accounts. Not predicted yet;
//! - it does not touch a local account and is public: `log`, the firehose row
//!   timelines read;
//! - it does not touch a local account and is not public: `log` with media,
//!   else `private_firehose_skipped`. Predicted only for a plain `Note` with
//!   text and nothing that could carry media (attachment, image, nested
//!   object, poll options), so the remote fetch `ap_enrich_activity_for_feed`
//!   may do cannot add any.
//!
//! The prediction is the result only; the drain checks the `events` row with
//! that action. Summary text, media and the fan-out are later slices.

use serde_json::Value;

use crate::inbox_route_shadow::{as_id, audience_values, is_public_audience};

/// `ap_activity_touches_local`.
pub(crate) fn touches_local(doc: &Value) -> bool {
    // PHP re-encodes the decoded body with JSON_UNESCAPED_SLASHES; serde does
    // the same for slashes. Unicode escaping differs, which no ASCII pattern
    // below can see.
    let blob = serde_json::to_string(doc).unwrap_or_default();
    if blob.contains("https://mkultra.monster/users/cmdr_nova") || blob.contains("acct:cmdr_nova@mkultra.monster") {
        return true;
    }
    if has_local_url(&blob) || has_local_acct(&blob) {
        return true;
    }
    if audience_values(doc).iter().any(|id| id == "https://mkultra.monster/users/cmdr_nova" || id.contains("mkultra.monster/users/")) {
        return true;
    }
    let Some(Value::Object(obj)) = doc.get("object") else { return false };
    let Some(tags) = obj.get("tag") else { return false };
    let items: Vec<&Value> = match tags {
        Value::Array(list) => list.iter().collect(),
        Value::Object(o) => o.values().collect(),
        _ => return false,
    };
    items.into_iter().any(|t| {
        let Value::Object(t) = t else { return false };
        if t.get("type").and_then(Value::as_str) != Some("Mention") {
            return false;
        }
        let name = t.get("name").map(php_string).unwrap_or_default().to_lowercase();
        let href = t.get("href").and_then(as_id);
        href.is_some_and(|h| h.contains("mkultra.monster/users/")) || name.ends_with("@mkultra.monster")
    })
}

/// `#https://mkultra\.monster/users/[A-Za-z0-9_]+#`.
fn has_local_url(blob: &str) -> bool {
    const P: &str = "https://mkultra.monster/users/";
    blob.match_indices(P)
        .any(|(i, _)| blob.as_bytes().get(i + P.len()).is_some_and(|b| b.is_ascii_alphanumeric() || *b == b'_'))
}

/// `/acct:[A-Za-z0-9_]+@mkultra\.monster/i`.
fn has_local_acct(blob: &str) -> bool {
    let lower = blob.to_ascii_lowercase();
    let b = lower.as_bytes();
    lower.match_indices("@mkultra.monster").any(|(at, _)| {
        let mut i = at;
        while i > 0 && (b[i - 1].is_ascii_alphanumeric() || b[i - 1] == b'_') {
            i -= 1;
        }
        i < at && i >= 5 && &lower[i - 5..i] == "acct:"
    })
}

/// `(string) $v` for a JSON scalar.
fn php_string(v: &Value) -> String {
    match v {
        Value::String(s) => s.clone(),
        Value::Number(n) => n.to_string(),
        Value::Bool(true) => "1".to_string(),
        _ => String::new(),
    }
}

/// The ids of a to/cc field the way `ap_visibility_from_to_cc` reads them.
fn ids(v: Option<&Value>) -> Vec<String> {
    let items: Vec<&Value> = match v {
        Some(Value::String(s)) if !s.is_empty() => return vec![s.clone()],
        Some(Value::Array(list)) => list.iter().collect(),
        Some(Value::Object(o)) => o.values().collect(),
        _ => return Vec::new(),
    };
    items
        .into_iter()
        .filter_map(|item| match item {
            Value::String(s) if !s.is_empty() => Some(s.clone()),
            Value::Array(_) | Value::Object(_) => as_id(item).filter(|s| !s.is_empty()),
            _ => None,
        })
        .collect()
}

/// `ap_visibility_from_activity`: public when to names Public, unlisted when
/// cc does, else private; the activity's fields and an embedded object's.
pub(crate) fn visibility(doc: &Value) -> &'static str {
    let mut to = ids(doc.get("to"));
    let mut cc = ids(doc.get("cc"));
    if let Some(obj @ Value::Object(_)) = doc.get("object") {
        to.extend(ids(obj.get("to")));
        cc.extend(ids(obj.get("cc")));
    }
    if to.iter().any(|id| is_public_audience(id)) {
        "public"
    } else if cc.iter().any(|id| is_public_audience(id)) {
        "unlisted"
    } else {
        "private"
    }
}

fn nonempty(v: Option<&Value>) -> bool {
    match v {
        None | Some(Value::Null) => false,
        Some(Value::Array(a)) => !a.is_empty(),
        Some(Value::Object(o)) => !o.is_empty(),
        Some(Value::String(s)) => !s.is_empty(),
        Some(_) => true,
    }
}

/// A private Note that can carry no media: text, and none of the fields
/// `ap_extract_media_urls` or the poll and quote paths read.
fn plain_text_note(doc: &Value) -> bool {
    let Some(Value::Object(obj)) = doc.get("object") else { return false };
    if obj.get("type").and_then(Value::as_str) != Some("Note") {
        return false;
    }
    let text = obj.get("content").and_then(Value::as_str).unwrap_or("");
    if text.trim().is_empty() || strip_tags(text).trim().is_empty() {
        return false;
    }
    !["attachment", "image", "object", "oneOf", "anyOf"].iter().any(|k| nonempty(obj.get(*k)))
        && !doc.get("object").and_then(as_id).is_some_and(|id| id.trim_end_matches('/').ends_with("/QuotePost"))
}

fn strip_tags(html: &str) -> String {
    let mut out = String::with_capacity(html.len());
    let mut in_tag = false;
    for c in html.chars() {
        match c {
            '<' => in_tag = true,
            '>' if in_tag => in_tag = false,
            _ if !in_tag => out.push(c),
            _ => {}
        }
    }
    out
}

/// The predicted router result for a `Create`, or None (not a Create, no
/// actor, or a case this slice leaves alone).
pub(crate) fn predict(doc: &Value) -> Option<&'static str> {
    if doc.get("type")?.as_str()? != "Create" {
        return None;
    }
    doc.get("actor").and_then(as_id)?;
    let public = audience_values(doc).iter().any(|id| is_public_audience(id));
    if touches_local(doc) {
        return public.then_some("local_observe");
    }
    if public {
        // Public only through bto/bcc reads as private to the event row; leave it.
        return (visibility(doc) != "private").then_some("log");
    }
    plain_text_note(doc).then_some("private_firehose_skipped")
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    const PUB: &str = "https://www.w3.org/ns/activitystreams#Public";

    fn create(object: Value, to: Value, cc: Value) -> Value {
        json!({"type": "Create", "actor": "https://r.test/users/a", "to": to, "cc": cc, "object": object})
    }

    #[test]
    fn public_firehose_posts_are_logged() {
        let note = json!({"type": "Note", "id": "https://r.test/n/1", "content": "<p>hi</p>"});
        assert_eq!(predict(&create(note.clone(), json!([PUB]), json!([]))), Some("log"));
        assert_eq!(predict(&create(note.clone(), json!(["https://r.test/users/a/followers"]), json!(["as:Public"]))), Some("log"));
        // Public only through bcc: the row reads private, leave it.
        let mut doc = create(note, json!([]), json!([]));
        doc["bcc"] = json!([PUB]);
        assert_eq!(predict(&doc), None);
    }

    #[test]
    fn local_mentions_and_replies_touch_local() {
        let reply = json!({"type": "Note", "content": "x", "inReplyTo": "https://mkultra.monster/users/luna/notes/1"});
        assert_eq!(predict(&create(reply.clone(), json!([PUB]), json!([]))), Some("local_observe"));
        assert_eq!(predict(&create(reply, json!(["https://r.test/f"]), json!([]))), None);
        let tagged = json!({"type": "Note", "content": "x", "tag": [{"type": "Mention", "name": "@Luna@MKULTRA.monster"}]});
        assert_eq!(predict(&create(tagged, json!([PUB]), json!([]))), Some("local_observe"));
        let acct = json!({"type": "Note", "content": "see acct:Shana_Flux@mkultra.monster"});
        assert_eq!(predict(&create(acct, json!([PUB]), json!([]))), Some("local_observe"));
        // The host alone is not a local account.
        let page = json!({"type": "Note", "content": "https://mkultra.monster/blog"});
        assert_eq!(predict(&create(page, json!([PUB]), json!([]))), Some("log"));
    }

    #[test]
    fn private_firehose_only_for_plain_text_notes() {
        let to = json!(["https://r.test/users/a/followers"]);
        let text = json!({"type": "Note", "content": "<p>quiet</p>"});
        assert_eq!(predict(&create(text, to.clone(), json!([]))), Some("private_firehose_skipped"));
        for extra in [json!({"attachment": [{"type": "Image"}]}), json!({"image": {"url": "https://r.test/a.png"}}), json!({"oneOf": [{}]})] {
            let mut note = json!({"type": "Note", "content": "x"});
            for (k, v) in extra.as_object().unwrap() {
                note[k] = v.clone();
            }
            assert_eq!(predict(&create(note, to.clone(), json!([]))), None);
        }
        assert_eq!(predict(&create(json!({"type": "Note", "content": "<p></p>"}), to.clone(), json!([]))), None);
        assert_eq!(predict(&create(json!({"type": "Question", "content": "x"}), to.clone(), json!([]))), None);
        assert_eq!(predict(&create(json!("https://r.test/n/1"), to, json!([]))), None);
    }

    #[test]
    fn only_creates_with_actors() {
        assert_eq!(predict(&json!({"type": "Update", "actor": "https://r.test/a", "to": [PUB], "object": {}})), None);
        assert_eq!(predict(&json!({"type": "Create", "to": [PUB], "object": {"type": "Note", "content": "x"}})), None);
    }

    #[test]
    fn acct_pattern_needs_a_name() {
        assert!(has_local_acct("x acct:a_1@MKULTRA.MONSTER y"));
        assert!(!has_local_acct("acct:@mkultra.monster"));
        assert!(!has_local_acct("luna@mkultra.monster"));
        assert!(has_local_url("\"https://mkultra.monster/users/a\""));
        assert!(!has_local_url("https://mkultra.monster/users/"));
    }
}
