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
//! The drain checks the `events` row with that action.
//!
//! Second slice: for a public text-only `Note` (no attachment, image, poll,
//! quote, nested object or 3D model notice, so `ap_enrich_activity_for_feed`
//! fetches nothing and adds nothing), the prediction also carries the fields
//! `ap_metrics_record` stores: `log {json}` / `local_observe {json}`, see
//! [`row_fields`]. Media and the fan-out are later slices.

use serde_json::{json, Value};
use sha2::{Digest as _, Sha256};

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

/// The stored prediction: the result, plus the row fields when this slice
/// can derive them (`log {"s":…}`).
pub(crate) fn predict_stored(doc: &Value) -> Option<String> {
    let result = predict(doc)?;
    Some(match result {
        "log" | "local_observe" => match row_fields(doc) {
            Some(f) => format!("{result} {f}"),
            None => result.to_string(),
        },
        _ => result.to_string(),
    })
}

/// First 16 hex chars of sha256, as PHP `substr(hash('sha256', $s), 0, 16)`.
fn short_hash(s: &str) -> String {
    hex::encode(Sha256::digest(s.as_bytes()))[..16].to_string()
}

/// PHP `!empty($v)` for a decoded JSON value.
fn php_truthy(v: Option<&Value>) -> bool {
    match v {
        None | Some(Value::Null) => false,
        Some(Value::Bool(b)) => *b,
        Some(Value::Number(n)) => n.as_f64().is_some_and(|f| f != 0.0),
        Some(Value::String(s)) => !s.is_empty() && s != "0",
        Some(Value::Array(a)) => !a.is_empty(),
        Some(Value::Object(o)) => !o.is_empty(),
    }
}

fn tags(obj: &serde_json::Map<String, Value>) -> Vec<&Value> {
    match obj.get("tag") {
        Some(Value::Array(list)) => list.iter().collect(),
        Some(t @ Value::Object(o)) if o.contains_key("type") || o.contains_key("href") => vec![t],
        Some(Value::Object(o)) => o.values().collect(),
        _ => Vec::new(),
    }
}

/// The `events` columns `ap_metrics_record` writes for a public text-only
/// Note, as compact JSON: `s` summary hash (plain text, 4000 chars) or null,
/// `r` in_reply_to or null, `cw` spoiler hash or null, `sen` sensitive,
/// `v` visibility, `m` media (always null here). None outside that shape.
pub(crate) fn row_fields(doc: &Value) -> Option<String> {
    let Some(Value::Object(obj)) = doc.get("object") else { return None };
    if obj.get("type").and_then(Value::as_str) != Some("Note") {
        return None;
    }
    let content = crate::library::card::php_trim(obj.get("content").and_then(Value::as_str)?);
    if content.is_empty() || crate::library::body::looks_like_as2(content) {
        return None;
    }
    // Anything that could add media, a fetch, a poll or a quote line. Empty
    // values do nothing in PHP (`isset`/`!empty`): Mastodon sends
    // `"attachment": []` and `"quote": null` on every text post.
    let blocked = ["attachment", "image", "object", "oneOf", "anyOf", "quote", "quoteUri", "quoteUrl", "_misskey_quote"];
    if blocked.iter().any(|k| nonempty(obj.get(*k))) {
        return None;
    }
    if doc.get("object").and_then(as_id).is_some_and(|id| id.trim_end_matches('/').ends_with("/QuotePost")) {
        return None;
    }
    if tags(obj).iter().any(|t| {
        t.get("rel").is_some() || t.get("type").and_then(Value::as_str) == Some("3DModelNotice")
    }) {
        return None;
    }
    let plain: String = crate::library::body::html_to_plain(content).chars().take(4000).collect();
    let summary = (!plain.is_empty()).then(|| short_hash(&plain));

    let reply = obj
        .get("inReplyTo")
        .and_then(as_id)
        .map(|r| crate::library::card::php_trim(&r).to_string())
        .filter(|r| r.starts_with("https://") && r.len() <= 800)
        .map(|r| r.trim_end_matches('/').to_string());

    let mut spoiler = String::new();
    if let Some(raw) = obj.get("summary").and_then(Value::as_str) {
        if !crate::library::card::php_trim(raw).is_empty() {
            let text = crate::library::body::html_to_plain(raw);
            spoiler = crate::library::card::php_trim(&text).chars().take(500).collect();
        }
    }
    let sensitive = php_truthy(obj.get("sensitive")) || !spoiler.is_empty();
    let cw = (!spoiler.is_empty()).then(|| short_hash(&spoiler));
    Some(
        json!({"s": summary, "r": reply, "cw": cw, "sen": sensitive, "v": visibility(doc), "m": Value::Null})
            .to_string(),
    )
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
    fn row_fields_for_text_notes() {
        let note = json!({"type": "Note", "content": "<p>hi <b>there</b></p>", "inReplyTo": "https://r.test/n/0/", "summary": "spoilers", "sensitive": false});
        let stored = predict_stored(&create(note, json!([PUB]), json!([]))).unwrap();
        let (result, fields) = stored.split_once(' ').unwrap();
        assert_eq!(result, "log");
        let f: Value = serde_json::from_str(fields).unwrap();
        assert_eq!(f["s"], json!(short_hash("hi there")));
        assert_eq!(f["r"], json!("https://r.test/n/0"));
        assert_eq!(f["cw"], json!(short_hash("spoilers")));
        assert_eq!(f["sen"], json!(true));
        assert_eq!(f["v"], json!("public"));
        // Unlisted, no CW, sensitive as a string.
        let quiet = json!({"type": "Note", "content": "x", "sensitive": "1"});
        let f = row_fields(&create(quiet, json!(["https://r.test/f"]), json!([PUB]))).unwrap();
        let f: Value = serde_json::from_str(&f).unwrap();
        assert_eq!((f["cw"].clone(), f["sen"].clone(), f["v"].clone(), f["r"].clone()), (Value::Null, json!(true), json!("unlisted"), Value::Null));
    }

    #[test]
    fn row_fields_skip_media_quotes_and_polls() {
        for extra in [
            json!({"attachment": [{"type": "Document", "url": "https://r.test/a.png"}]}),
            json!({"image": "https://r.test/a.png"}),
            json!({"quoteUrl": "https://r.test/n/2"}),
            json!({"oneOf": [{"type": "Note", "name": "a"}]}),
            json!({"tag": [{"type": "Link", "rel": "https://misskey-hub.net/ns#_misskey_quote", "href": "https://r.test/n/2"}]}),
        ] {
            let mut note = json!({"type": "Note", "content": "x"});
            for (k, v) in extra.as_object().unwrap() {
                note[k] = v.clone();
            }
            assert_eq!(predict_stored(&create(note, json!([PUB]), json!([]))).as_deref(), Some("log"));
        }
        assert_eq!(row_fields(&create(json!({"type": "Article", "content": "x"}), json!([PUB]), json!([]))), None);
        // Mastodon's text post: empty attachment list, null quote and summary.
        let masto = json!({"type": "Note", "content": "<p>plain</p>", "attachment": [], "quote": null, "summary": null, "sensitive": false, "tag": []});
        assert!(row_fields(&create(masto, json!([PUB]), json!([]))).is_some());
        // Other results carry no fields.
        let text = json!({"type": "Note", "content": "<p>quiet</p>"});
        assert_eq!(predict_stored(&create(text, json!(["https://r.test/f"]), json!([]))).as_deref(), Some("private_firehose_skipped"));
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
