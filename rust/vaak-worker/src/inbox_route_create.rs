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
//! [`row_fields`].
//!
//! Third slice: a Note with plain media attachments (a `url` or `href`
//! string each, as Mastodon, Misskey and most servers send) also predicts the
//! `media_urls` list `ap_extract_media_urls` stores. Anything that list could
//! differ on is left alone: a `Link` attachment (it adds to the summary), a
//! `url` array (PHP scores renditions), a 3D model, an unusual URL, or no
//! usable URL at all (PHP then fetches the post). The fan-out is a later slice.
//!
//! Switch step 0 ([`gate`]): which `log` Creates the first write switch
//! would take. Only shadowed: the prediction carries `"e": "ok"` or the
//! reason Rust would hand the delivery to PHP, and the drain counts both
//! against what PHP stored.

use serde_json::{json, Value};
use sha2::{Digest as _, Sha256};

use crate::inbox_route_delete::Routed;
use crate::inbox_route_shadow::{as_id, audience_values, is_public_audience};

/// Queue Redis list `inbox-spool-drain.php` runs the PHP half of a routed
/// Create from (search index, quote targets).
pub(crate) const CREATE_POST_QUEUE: &str = "vaak:queue:inbox_create_post";

pub(crate) fn enabled() -> bool {
    std::env::var("VAAK_INBOX_ROUTE_CREATE").is_ok_and(|v| v.trim() == "1")
}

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

/// Switch step 0: whether the first Create write switch would take this
/// delivery, or why it would leave it to PHP. Only for a `log` prediction
/// with row fields (public Note, plain text or media). What each rule keeps
/// on PHP: `relayed` (PHP refetches from the origin), `object_host` (the
/// Note lives on another host), `bridge` (Bridgy copies feed the link
/// dedupe index), `emoji` (custom emoji ingest), `local_ref` (any mention
/// of this server, a wider net than `touches_local`).
pub(crate) fn gate(doc: &Value, key_id: &str) -> Result<(), &'static str> {
    use crate::inbox_accept::host_of;
    let actor = doc.get("actor").and_then(as_id).ok_or("no_actor")?;
    let actor_host = host_of(&actor).ok_or("no_actor")?;
    if host_of(key_id).as_deref() != Some(actor_host.as_str()) {
        return Err("relayed");
    }
    let object = doc.get("object").and_then(as_id).ok_or("object_host")?;
    if host_of(&object).as_deref() != Some(actor_host.as_str()) {
        return Err("object_host");
    }
    if actor_host == "brid.gy" || actor_host.ends_with(".brid.gy") {
        return Err("bridge");
    }
    if let Some(Value::Object(obj)) = doc.get("object") {
        // ap_as2_emoji_items (any type ending in Emoji), and the bare
        // :shortcode: lookups ap_emoji_shortcodes_in queues from content + CW.
        if tags(obj).iter().any(|t| t.get("type").and_then(Value::as_str).is_some_and(|k| k.ends_with("Emoji"))) {
            return Err("emoji");
        }
        let text = ["content", "summary"].iter().filter_map(|k| obj.get(*k).and_then(Value::as_str)).collect::<Vec<_>>().join(" ");
        if shortcode_re().is_match(&text) {
            return Err("emoji");
        }
        // ap_bsky_index_as2_note_links: blueskyUri or an at:// url.
        if nonempty(obj.get("blueskyUri")) || obj.get("url").is_some_and(|u| u.to_string().contains("at://")) {
            return Err("bsky_link");
        }
    }
    if serde_json::to_string(doc).unwrap_or_default().to_ascii_lowercase().contains("mkultra.monster") {
        return Err("local_ref");
    }
    Ok(())
}

/// `ap_emoji_shortcodes_in`.
fn shortcode_re() -> &'static regex::Regex {
    static RE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    RE.get_or_init(|| regex::Regex::new(r":[A-Za-z0-9_-]{1,80}:").unwrap())
}

/// The stored prediction with the gate verdict added (`"e"`).
pub(crate) fn with_gate(stored: &str, verdict: &str) -> String {
    let Some(json) = stored.strip_prefix("log ") else { return stored.to_string() };
    let Ok(Value::Object(mut fields)) = serde_json::from_str::<Value>(json) else { return stored.to_string() };
    fields.insert("e".to_string(), Value::String(verdict.to_string()));
    format!("log {}", Value::Object(fields))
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

/// `(string) $v` for a type or mediaType; None when PHP would cast an array.
fn php_str(v: Option<&Value>) -> Option<String> {
    match v {
        None | Some(Value::Null) => Some(String::new()),
        Some(Value::String(s)) => Some(s.clone()),
        Some(Value::Bool(b)) => Some(if *b { "1".into() } else { String::new() }),
        Some(Value::Number(n)) => Some(n.to_string()),
        _ => None,
    }
}

/// A URL `ap_profile_sanitize_https_url` passes unchanged. Only the plain
/// shape is accepted (https, a DNS host, no userinfo, no spaces or control
/// bytes, at most 800 bytes); anything else returns None and the caller
/// leaves the post alone rather than guess PHP's `parse_url`.
fn plain_https_url(url: &str) -> Option<&str> {
    let rest = url.strip_prefix("https://")?;
    if url.len() > 800 || url.bytes().any(|b| b <= b' ' || b >= 0x7f) {
        return None;
    }
    let host = rest.split(['/', '?', '#']).next().unwrap_or("");
    let name = host.split(':').next().unwrap_or("");
    let ok_chars = !name.is_empty() && name.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'.' || b == b'-');
    let ip_like = name.bytes().all(|b| b.is_ascii_digit() || b == b'.');
    let port_ok = host.split_once(':').map_or(true, |(_, p)| !p.is_empty() && p.bytes().all(|b| b.is_ascii_digit()));
    (ok_chars && !ip_like && name.contains('.') && port_ok).then_some(url)
}

fn media_ext(url: &str) -> bool {
    static RE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    RE.get_or_init(|| regex::Regex::new(r"(?i)\.(jpe?g|png|gif|webp|avif|mp4|webm|mov|m4v)(\?|#|$)").unwrap()).is_match(url)
}

fn model_ext(url: &str) -> bool {
    static RE: std::sync::OnceLock<regex::Regex> = std::sync::OnceLock::new();
    RE.get_or_init(|| regex::Regex::new(r"(?i)\.(glb|gltf)(\?|#|$)").unwrap()).is_match(url)
}

/// `ap_extract_media_urls` over `attachment`, for the shapes this slice
/// covers: `Some(null)` without attachments, `Some([urls])` for plain media,
/// None for anything PHP could treat differently (see the module notes).
///
/// With `links`, a `Link` attachment that does not look like media is left
/// out (PHP adds its URL to the summary, see `link_card`); a post whose only
/// attachments are such links has no media. PHP then refetches the post for
/// media (`ap_enrich_activity_for_feed`) and, with the same copy, finds none.
fn media_urls(att: Option<&Value>, links: bool) -> Option<Option<Vec<String>>> {
    let items: Vec<&Value> = match att {
        None | Some(Value::Null) => return Some(None),
        Some(Value::Array(list)) if list.is_empty() => return Some(None),
        Some(Value::Array(list)) => list.iter().collect(),
        Some(o @ Value::Object(m)) if m.contains_key("type") || m.contains_key("url") || m.contains_key("href") => vec![o],
        _ => return None,
    };
    let mut urls: Vec<String> = Vec::new();
    let (mut skipped_links, mut others) = (0usize, 0usize);
    for item in items {
        let Value::Object(m) = item else {
            others += 1;
            continue;
        };
        let kind = php_str(m.get("type"))?;
        let mt = php_str(m.get("mediaType"))?.to_lowercase();
        if kind.eq_ignore_ascii_case("link") {
            if !links {
                return None;
            }
            // A Link PHP could take for media stays PHP's.
            let url = match (m.get("href"), m.get("url")) {
                (Some(Value::String(h)), _) => Some(h.as_str()),
                (_, Some(Value::String(u))) => Some(u.as_str()),
                (_, None) => None,
                _ => return None,
            };
            if kind != "Link" || mt.starts_with("image/") || mt.starts_with("video/") || url.is_some_and(|u| media_ext(u) || model_ext(u)) {
                return None;
            }
            skipped_links += 1;
            continue;
        }
        others += 1;
        if mt.starts_with("model/") {
            return None;
        }
        let url: Option<String> = match (m.get("href"), m.get("url")) {
            (Some(Value::String(h)), _) => Some(h.clone()),
            (_, None) => None,
            (_, Some(Value::String(u))) => Some(u.clone()),
            (_, Some(Value::Object(l))) => match l.get("href") {
                Some(Value::String(h)) => Some(h.clone()),
                _ => return None,
            },
            (_, Some(Value::Array(_))) => return None,
            (_, Some(_)) => None,
        };
        if url.as_deref().is_some_and(model_ext) {
            return None;
        }
        let looks_media = if matches!(kind.as_str(), "Image" | "Document" | "Video") {
            !(kind == "Document"
                && !mt.is_empty()
                && !mt.starts_with("image/")
                && !mt.starts_with("video/")
                && !url.as_deref().is_some_and(media_ext))
        } else {
            mt.starts_with("image/") || mt.starts_with("video/") || url.as_deref().is_some_and(media_ext)
        };
        let Some(url) = url.filter(|u| looks_media && !u.is_empty()) else { continue };
        if urls.len() >= 4 {
            continue;
        }
        let clean = plain_https_url(&url)?.to_string();
        if !urls.contains(&clean) {
            urls.push(clean);
        }
    }
    // No usable URL with attachments present: PHP fetches the post instead.
    if urls.is_empty() {
        return (skipped_links > 0 && others == 0).then_some(None);
    }
    Some(Some(urls))
}

/// The `events` row `ap_metrics_record` writes for a public text-only (or
/// plain media) Note, or None outside that shape.
#[derive(Debug, Clone, PartialEq)]
pub(crate) struct Row {
    /// Plain text, 4000 characters; None when empty.
    pub summary: Option<String>,
    pub reply: Option<String>,
    /// Plain CW text, 500 characters; empty without one.
    pub spoiler: String,
    pub sensitive: bool,
    pub visibility: &'static str,
    /// Media URLs; None without attachments.
    pub media: Option<Vec<String>>,
}

/// The row's columns as compact JSON for the shadow: `s` summary hash or
/// null, `r` in_reply_to or null, `cw` spoiler hash or null, `sen`
/// sensitive, `v` visibility, `m` media URLs (null without attachments).
pub(crate) fn row_fields(doc: &Value) -> Option<String> {
    // The shadow predicts link-card posts too (link card slice).
    let r = row_opts(doc, true)?;
    let cw = (!r.spoiler.is_empty()).then(|| short_hash(&r.spoiler));
    Some(
        json!({"s": r.summary.as_deref().map(short_hash), "r": r.reply, "cw": cw, "sen": r.sensitive, "v": r.visibility, "m": r.media})
            .to_string(),
    )
}

pub(crate) fn row(doc: &Value) -> Option<Row> {
    row_opts(doc, links_enabled())
}

/// `VAAK_INBOX_ROUTE_CREATE_LINKS=1`: the Create switches also store posts
/// with a link card (`Link` attachments).
pub(crate) fn links_enabled() -> bool {
    std::env::var("VAAK_INBOX_ROUTE_CREATE_LINKS").is_ok_and(|v| v.trim() == "1")
}

/// `ap_as2_text_summary`'s `$link`: the first `Link` attachment's `href`
/// (else `url`) string that is https, or None.
fn link_card(obj: &serde_json::Map<String, Value>) -> Option<String> {
    let items: Vec<&Value> = match obj.get("attachment") {
        Some(Value::Array(list)) => list.iter().collect(),
        Some(o @ Value::Object(m)) if ["type", "href", "url"].iter().any(|k| m.get(*k).is_some_and(|v| !v.is_null())) => vec![o],
        Some(Value::Object(m)) => m.values().collect(),
        _ => Vec::new(),
    };
    items.into_iter().find_map(|item| {
        let Value::Object(m) = item else { return None };
        if !php_str(m.get("type")).is_some_and(|t| t.eq_ignore_ascii_case("link")) {
            return None;
        }
        let candidate = match (m.get("href"), m.get("url")) {
            (Some(Value::String(h)), _) => h.as_str(),
            (_, Some(Value::String(u))) => u.as_str(),
            _ => "",
        };
        candidate.starts_with("https://").then(|| candidate.to_string())
    })
}

/// PHP `htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE)` for valid UTF-8.
fn html_escape(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for c in s.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            _ => out.push(c),
        }
    }
    out
}

pub(crate) fn row_opts(doc: &Value, links: bool) -> Option<Row> {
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
    let blocked = ["image", "object", "oneOf", "anyOf", "quote", "quoteUri", "quoteUrl", "_misskey_quote"];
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
    let media = media_urls(obj.get("attachment"), links)?;
    // ap_as2_text_summary: the link card's URL as a last paragraph, unless
    // the text already has it.
    let mut body = content.to_string();
    if links {
        if let Some(link) = link_card(obj).filter(|l| !strip_tags(content).contains(l.as_str())) {
            body.push_str(&format!("<p>{}</p>", html_escape(&link)));
        }
    }
    let plain: String = crate::library::body::html_to_plain(&body).chars().take(4000).collect();
    let summary = (!plain.is_empty()).then_some(plain);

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
    Some(Row { summary, reply, spoiler, sensitive, visibility: visibility(doc), media })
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

/// The `route_defer_create_*` name for a gate reason.
fn defer_name(why: &str) -> &'static str {
    match why {
        "relayed" => "create_relayed",
        "object_host" => "create_object_host",
        "bridge" => "create_bridge",
        "emoji" => "create_emoji",
        "bsky_link" => "create_bsky_link",
        "local_ref" => "create_local_ref",
        _ => "create_gate",
    }
}

/// Switch step 1: store a gated public Create, or say why PHP keeps it.
#[allow(clippy::too_many_arguments)]
pub(crate) async fn route(
    db: &mut tokio_postgres::Client,
    redis: &mut redis::aio::ConnectionManager,
    queue_url: &str,
    blocked_domains: &[String],
    ip: &str,
    key_id: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
) -> Routed {
    let Ok(doc) = serde_json::from_slice::<Value>(body) else { return Routed::Defer("create_body") };
    route_doc(db, redis, queue_url, blocked_domains, ip, key_id, key_id, path, sig_path, kind, body, &doc).await
}

/// Store `doc` (the delivered activity, or a relayed post's origin copy) the
/// way step 1 does. `gate_key` is the signer the gate checks against the
/// actor; `key_id` and `body` are the delivery's own, for the spool row, the
/// host notes and `bytes`, as PHP keeps them.
#[allow(clippy::too_many_arguments)]
async fn route_doc(
    db: &mut tokio_postgres::Client,
    redis: &mut redis::aio::ConnectionManager,
    queue_url: &str,
    blocked_domains: &[String],
    ip: &str,
    key_id: &str,
    gate_key: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
    doc: &Value,
) -> Routed {
    let doc = doc.clone();
    if predict(&doc) != Some("log") {
        return Routed::Defer("create_not_log");
    }
    let Some(r) = row(&doc) else {
        // Link card slice: counted apart while its switch is off.
        return Routed::Defer(if row_opts(&doc, true).is_some() { "create_link_card" } else { "create_shape" });
    };
    if r.summary.is_none() {
        // PHP fetches a post with no text.
        return Routed::Defer("create_thin");
    }
    if let Err(why) = gate(&doc, gate_key) {
        return Routed::Defer(defer_name(why));
    }
    if !crate::inbox_route_like::fanout_queue_on() {
        return Routed::Defer("create_fanout_off");
    }
    let (Some(actor), Some(object)) = (doc.get("actor").and_then(as_id), doc.get("object").and_then(as_id)) else {
        return Routed::Defer("create_shape");
    };
    let actor_host = crate::inbox_accept::host_of(&actor).unwrap_or_default();
    if crate::inbox_accept::host_blocked(&actor_host, blocked_domains) {
        return Routed::Defer("create_blocked");
    }
    if !crate::inbox_route_delete::schema_ok(db).await {
        return Routed::Defer("create_schema");
    }
    match crate::inbox_route_delete::actor_block_values(db).await {
        Ok(values) if !crate::inbox_route_delete::actor_block_defers(&values, &actor, &actor_host) => {}
        Ok(_) => return Routed::Defer("create_actor_block"),
        Err(_) => return Routed::Defer("create_db"),
    }
    match apply(db, &r, &actor, &actor_host, &object, ip, key_id, path, sig_path, kind, body).await {
        Ok(None) => Routed::Defer("create_existing_row"),
        Ok(Some((spool_id, event_id))) => {
            crate::inbox_route_delete::notes_after_commit(db, key_id, kind, Some("Create"), &actor, Some(object.as_str())).await;
            crate::inbox_route_like::fanout_jobs(db, redis, queue_url, event_id, "Create", &actor, &object, r.visibility).await;
            post_job(queue_url, event_id).await;
            let who = crate::inbox_route_delete::short(&actor);
            crate::inbox_route_delete::log_routed(spool_id, kind, body.len(), key_id, format!("log create actor={who} event={event_id}"));
            Routed::Done { spool_id, result: "log" }
        }
        Err(e) => {
            tracing::warn!(error = %e, "inbox Create routing failed; spooling for PHP");
            Routed::Defer("create_error")
        }
    }
}

/// `VAAK_INBOX_ROUTE_CREATE_RELAYED=1`: relay-forwarded Creates on the
/// shared inbox are stored from Rust's own origin copy.
pub(crate) fn relayed_enabled() -> bool {
    std::env::var("VAAK_INBOX_ROUTE_CREATE_RELAYED").is_ok_and(|v| v.trim() == "1")
}

/// Relay switch: refetch a relay-forwarded Create from its origin, as
/// `ap_inbox_refetch_forwarded_create` does, and store the copy like a
/// direct delivery. Any miss (no copy, a slow origin, a relay no longer
/// accepted, anything step 1 defers) leaves the delivery to PHP, which
/// fetches again.
#[allow(clippy::too_many_arguments)]
pub(crate) async fn route_relayed(
    db: &mut tokio_postgres::Client,
    redis: &mut redis::aio::ConnectionManager,
    queue_url: &str,
    blocked_domains: &[String],
    ip: &str,
    key_id: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
) -> (Routed, Option<Value>) {
    let Ok(posted) = serde_json::from_slice::<Value>(body) else { return (Routed::Defer("relay_create_body"), None) };
    let Some(obj) = posted.as_object() else { return (Routed::Defer("relay_create_body"), None) };
    // ap_relay_is_accepted_key, read now rather than from the key mirror.
    let key_host = crate::inbox_accept::host_of(key_id).unwrap_or_default();
    if !crate::inbox_key_fetch::relay_host(db, &key_host).await {
        return (Routed::Defer("relay_create_not_accepted"), None);
    }
    let copy = match crate::inbox_route_relay::refetch(obj, blocked_domains).await {
        crate::inbox_route_relay::Origin::Copy(copy) => copy,
        crate::inbox_route_relay::Origin::Dropped => return (Routed::Defer("relay_create_no_copy"), None),
        crate::inbox_route_relay::Origin::Unknown(_) => return (Routed::Defer("relay_create_fetch_slow"), None),
    };
    let actor = copy.get("actor").and_then(Value::as_str).unwrap_or_default().to_string();
    // A deferred post keeps its copy: the shadow predicts PHP's result for it.
    match route_doc(db, redis, queue_url, blocked_domains, ip, key_id, &actor, path, sig_path, kind, body, &copy).await {
        Routed::Defer(why) => (Routed::Defer(relay_defer_name(why)), Some(copy)),
        done => (done, None),
    }
}

/// `route_defer_relay_<reason>`: a step 1 deferral of a relayed post.
fn relay_defer_name(why: &str) -> &'static str {
    match why {
        "create_not_log" => "relay_create_not_log",
        "create_shape" => "relay_create_shape",
        "create_thin" => "relay_create_thin",
        "create_object_host" => "relay_create_object_host",
        "create_bridge" => "relay_create_bridge",
        "create_emoji" => "relay_create_emoji",
        "create_bsky_link" => "relay_create_bsky_link",
        "create_local_ref" => "relay_create_local_ref",
        "create_fanout_off" => "relay_create_fanout_off",
        "create_blocked" => "relay_create_blocked",
        "create_schema" => "relay_create_schema",
        "create_actor_block" => "relay_create_actor_block",
        "create_existing_row" => "relay_create_existing_row",
        "create_db" => "relay_create_db",
        "create_error" => "relay_create_error",
        "create_link_card" => "relay_create_link_card",
        _ => "relay_create_other",
    }
}

/// The events row and the finished spool row, in one transaction; None when
/// a Create row of the object already exists (PHP backfills those).
#[allow(clippy::too_many_arguments)]
async fn apply(
    db: &mut tokio_postgres::Client,
    r: &Row,
    actor: &str,
    actor_host: &str,
    object: &str,
    ip: &str,
    key_id: &str,
    path: &str,
    sig_path: &str,
    kind: &str,
    body: &[u8],
) -> anyhow::Result<Option<(i64, i64)>> {
    let text = std::str::from_utf8(body)?;
    let trimmed = object.trim_end_matches('/');
    let slash = format!("{trimmed}/");
    let now = crate::fanout_delivery::iso(crate::inbox_route_delete::now_unix());
    let media = r.media.as_ref().map(serde_json::to_string).transpose()?;
    let bytes = body.len() as i64;
    let tx = db.transaction().await?;
    // Two copies of one post (a retry, a second inbox) must not both insert.
    tx.execute("SELECT pg_advisory_xact_lock(hashtext($1))", &[&trimmed]).await?;
    let exists = tx
        .query_opt("SELECT 1 FROM events WHERE type = 'Create' AND object_id IN ($1, $2, $3) LIMIT 1", &[&object, &trimmed, &slash])
        .await?
        .is_some();
    if exists {
        tx.rollback().await?;
        return Ok(None);
    }
    let event_id: i64 = tx
        .query_one(
            "INSERT INTO events (created_at, type, actor_id, object_id, target_actor, host, bytes, action_taken, summary, media_urls,
                                 in_reply_to, spoiler_text, sensitive, visibility)
             VALUES ($1, 'Create', $2, $3, NULL, $4, $5::bigint, 'log', $6, $7, $8, $9, CASE WHEN $10::bool THEN 1 ELSE 0 END, $11)
             RETURNING id",
            &[&now, &actor, &object, &actor_host, &bytes, &r.summary, &media, &r.reply, &r.spoiler, &r.sensitive, &r.visibility],
        )
        .await?
        .get::<_, i64>(0);
    let spool_id = crate::inbox_route_delete::insert_spool_done(&tx, ip, key_id, path, sig_path, kind, text, "log").await?;
    tx.commit().await?;
    Ok(Some((spool_id, event_id)))
}

/// Hand the new row to PHP for search and quote targets.
async fn post_job(queue_url: &str, event_id: i64) {
    let job = json!({"event_id": event_id}).to_string();
    let mut c = match crate::inbox_accept::redis_conn(queue_url).await {
        Ok(c) => c,
        Err(e) => {
            tracing::warn!(error = %e, "create post job not queued");
            return;
        }
    };
    let r: redis::RedisResult<()> =
        redis::pipe().lpush(CREATE_POST_QUEUE, &job).ignore().expire(CREATE_POST_QUEUE, 86_400).ignore().query_async(&mut c).await;
    if let Err(e) = r {
        tracing::warn!(error = %e, "create post job not queued");
    }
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
            json!({"attachment": [{"type": "Link", "href": "https://r.test/card.png"}]}),
            json!({"attachment": [{"type": "Link", "mediaType": "image/png", "href": "https://r.test/card"}]}),
            json!({"attachment": [{"type": "link", "href": "https://r.test/card"}]}),
            json!({"attachment": [{"type": "Link", "href": "https://r.test/card"}, {"type": "PropertyValue", "name": "x"}]}),
            json!({"attachment": [{"type": "Document", "url": [{"href": "https://r.test/a.png"}]}]}),
            json!({"attachment": [{"type": "Document", "url": "https://r.test/m.glb"}]}),
            json!({"attachment": [{"type": "Document", "mediaType": "application/pdf", "url": "https://r.test/a.pdf"}]}),
            json!({"attachment": [{"type": "Image", "url": "https://127.0.0.1/a.png"}]}),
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
    fn link_cards_append_the_url_like_php() {
        let card = |content: &str, att: Value| {
            let note = json!({"type": "Note", "content": content, "attachment": att});
            row_opts(&create(note, json!([PUB]), json!([])), true)
        };
        // A Link-only card: the URL becomes a last paragraph, no media.
        let r = card("<p>look</p>", json!([{"type": "Link", "href": "https://news.test/a?b=1&c=2", "mediaType": "text/html"}])).unwrap();
        assert_eq!(r.summary.as_deref(), Some("look\n\nhttps://news.test/a?b=1&c=2"));
        assert_eq!(r.media, None);
        // Already in the text: nothing appended.
        let r = card("<p>see https://news.test/a</p>", json!([{"type": "Link", "href": "https://news.test/a"}])).unwrap();
        assert_eq!(r.summary.as_deref(), Some("see https://news.test/a"));
        // With real media the card adds text and the image stays media.
        let r = card("<p>x</p>", json!([{"type": "Image", "url": "https://files.test/a.png"}, {"type": "Link", "url": "https://news.test/b"}])).unwrap();
        assert_eq!(r.summary.as_deref(), Some("x\n\nhttps://news.test/b"));
        assert_eq!(r.media, Some(vec!["https://files.test/a.png".to_string()]));
        // Not https: no card text (PHP's str_starts_with check).
        let r = card("<p>x</p>", json!([{"type": "Link", "href": "http://news.test/c"}])).unwrap();
        assert_eq!(r.summary.as_deref(), Some("x"));
        // The switch path leaves cards alone unless the links switch is on.
        assert!(row_opts(&create(json!({"type": "Note", "content": "x", "attachment": [{"type": "Link", "href": "https://n.test/d"}]}), json!([PUB]), json!([])), false).is_none());
    }

    #[test]
    fn row_fields_media_urls() {
        let m = |att: Value| -> Value {
            let note = json!({"type": "Note", "content": "<p>pic</p>", "attachment": att});
            let f: Value = serde_json::from_str(&row_fields(&create(note, json!([PUB]), json!([]))).unwrap()).unwrap();
            f["m"].clone()
        };
        // Mastodon image + gifv (Document video/mp4), in order, deduped.
        assert_eq!(
            m(json!([
                {"type": "Document", "mediaType": "image/jpeg", "url": "https://files.r.test/a.jpg", "name": "alt"},
                {"type": "Document", "mediaType": "video/mp4", "url": "https://files.r.test/b.mp4"},
                {"type": "Document", "mediaType": "image/jpeg", "url": "https://files.r.test/a.jpg"}
            ])),
            json!(["https://files.r.test/a.jpg", "https://files.r.test/b.mp4"])
        );
        // A single object, a Link-shaped url, an href, and the four-file cap.
        assert_eq!(m(json!({"type": "Image", "url": "https://r.test/1.png"})), json!(["https://r.test/1.png"]));
        assert_eq!(m(json!([{"type": "Image", "url": {"type": "Link", "href": "https://r.test/2.png"}}])), json!(["https://r.test/2.png"]));
        assert_eq!(m(json!([{"type": "Audio", "href": "https://r.test/3.webm"}])), json!(["https://r.test/3.webm"]));
        let five: Vec<Value> = (1..=5).map(|i| json!({"type": "Image", "url": format!("https://r.test/{i}.png")})).collect();
        assert_eq!(m(json!(five)).as_array().unwrap().len(), 4);
        // An audio file with no media hint is not media, but it is the only one: PHP fetches.
        let note = json!({"type": "Note", "content": "x", "attachment": [{"type": "Audio", "url": "https://r.test/a.mp3"}]});
        assert_eq!(row_fields(&create(note, json!([PUB]), json!([]))), None);
    }

    #[test]
    fn gate_rules() {
        let doc = |actor: &str, object: Value| json!({"type": "Create", "actor": actor, "object": object, "to": [PUB]});
        let note = |id: &str| json!({"id": id, "type": "Note", "content": "<p>hi</p>"});
        let key = "https://a.example/users/x#main-key";
        assert_eq!(gate(&doc("https://a.example/users/x", note("https://a.example/n/1")), key), Ok(()));
        assert_eq!(gate(&doc("https://a.example/users/x", note("https://a.example/n/1")), "https://relay.example/actor#k"), Err("relayed"));
        assert_eq!(gate(&doc("https://a.example/users/x", note("https://b.example/n/1")), key), Err("object_host"));
        assert_eq!(
            gate(&doc("https://bsky.brid.gy/r/x", note("https://bsky.brid.gy/n/1")), "https://bsky.brid.gy/r/x#key"),
            Err("bridge")
        );
        let mut emoji = note("https://a.example/n/1");
        emoji["tag"] = json!([{"type": "Emoji", "name": ":blob:"}]);
        assert_eq!(gate(&doc("https://a.example/users/x", emoji), key), Err("emoji"));
        let mut misskey = note("https://a.example/n/1");
        misskey["tag"] = json!([{"type": "MisskeyEmoji", "name": ":x:"}]);
        assert_eq!(gate(&doc("https://a.example/users/x", misskey), key), Err("emoji"));
        let mut bare = note("https://a.example/n/1");
        bare["content"] = json!("<p>hi :party_blob:</p>");
        assert_eq!(gate(&doc("https://a.example/users/x", bare), key), Err("emoji"));
        let mut time = note("https://a.example/n/1");
        time["content"] = json!("<p>at 10:30 ok</p>");
        assert_eq!(gate(&doc("https://a.example/users/x", time), key), Ok(()));
        let mut bsky = note("https://a.example/n/1");
        bsky["url"] = json!([{"type": "Link", "href": "at://did:plc:x/app.bsky.feed.post/1"}]);
        assert_eq!(gate(&doc("https://a.example/users/x", bsky), key), Err("bsky_link"));
        let mut link = note("https://a.example/n/1");
        link["content"] = json!("<p>see https://MKULTRA.monster/blog</p>");
        assert_eq!(gate(&doc("https://a.example/users/x", link), key), Err("local_ref"));
        assert_eq!(gate(&json!({"type": "Create", "object": note("https://a.example/n/1")}), key), Err("no_actor"));
    }

    #[test]
    fn with_gate_adds_the_verdict() {
        let s = with_gate(r#"log {"s":"ab","m":null}"#, "ok");
        let v: Value = serde_json::from_str(s.strip_prefix("log ").unwrap()).unwrap();
        assert_eq!(v["e"], "ok");
        assert_eq!(v["s"], "ab");
        assert_eq!(with_gate("local_observe", "ok"), "local_observe");
        assert_eq!(with_gate("log", "ok"), "log");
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
