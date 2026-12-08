//! Stored Nostr notes → the shared timeline status shape Home paints.
//!
//! Notes are plain text. Links become anchors, image and video links become
//! attachments (with NIP-92 `imeta` alt text when present), `nostr:` mentions
//! link out to njump.me, and NIP-36 content warnings fold the card. The card
//! is read-only: ids start with `nostr:` and the painter shows only Open and
//! Copy link (notif_embed `is_nostr`).

use serde_json::{json, Value};

use super::bech32;

const DEFAULT_AVATAR: &str = "https://mkultra.monster/img/avatar/default.webp";
const VIEWER: &str = "https://njump.me/";
const MAX_MEDIA: usize = 4;

#[derive(Debug, Clone, Default)]
pub struct NostrRow {
    pub id: String,
    pub pubkey: String,
    pub created_at: i64,
    pub content: String,
    pub tags: Value,
    pub name: String,
    pub display_name: String,
    pub picture: String,
    pub nip05: String,
    /// Set on a kind 6 repost: the note it reposts.
    pub reposted: Option<Box<NostrRow>>,
}

fn esc(s: &str) -> String {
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

pub fn short_npub(npub: &str) -> String {
    if npub.len() <= 20 {
        return npub.to_string();
    }
    format!("{}…{}", &npub[..10], &npub[npub.len() - 6..])
}

fn media_type(url: &str, mime: &str) -> Option<&'static str> {
    let mime = mime.to_ascii_lowercase();
    if mime.starts_with("image/") {
        return Some("image");
    }
    if mime.starts_with("video/") {
        return Some("video");
    }
    let path = url.split(['?', '#']).next().unwrap_or(url).to_ascii_lowercase();
    if [".png", ".jpg", ".jpeg", ".gif", ".webp", ".avif"].iter().any(|e| path.ends_with(e)) {
        Some("image")
    } else if [".mp4", ".webm", ".mov", ".m4v"].iter().any(|e| path.ends_with(e)) {
        Some("video")
    } else {
        None
    }
}

/// NIP-92 `imeta` entries by URL: (mime, alt, blurhash).
fn imeta(tags: &Value) -> std::collections::HashMap<String, (String, String, String)> {
    let mut out = std::collections::HashMap::new();
    for tag in tags.as_array().into_iter().flatten().filter_map(Value::as_array) {
        if tag.first().and_then(Value::as_str) != Some("imeta") {
            continue;
        }
        let (mut url, mut mime, mut alt, mut hash) = (String::new(), String::new(), String::new(), String::new());
        for part in tag.iter().skip(1).filter_map(Value::as_str) {
            let (k, v) = part.split_once(' ').unwrap_or((part, ""));
            match k {
                "url" => url = v.trim().to_string(),
                "m" => mime = v.trim().to_string(),
                "alt" => alt = v.trim().chars().take(1500).collect(),
                "blurhash" => hash = v.trim().chars().take(100).collect(),
                _ => {}
            }
        }
        if url.starts_with("https://") {
            out.insert(url, (mime, alt, hash));
        }
    }
    out
}

fn trim_url_tail(raw: &str) -> &str {
    raw.trim_end_matches(|c: char| ".,;:!?)]}\"'".contains(c))
}

enum Piece {
    Text(String),
    Link(String),
    Mention { label: String, href: String },
}

/// Split text into plain runs, https links and `nostr:` references.
fn tokenize(text: &str) -> Vec<Piece> {
    let mut out = Vec::new();
    let mut plain = String::new();
    let mut rest = text;
    while !rest.is_empty() {
        let next_http = rest.find("https://").or_else(|| rest.find("http://"));
        let next_nostr = rest.find("nostr:");
        let at = match (next_http, next_nostr) {
            (Some(a), Some(b)) => a.min(b),
            (Some(a), None) | (None, Some(a)) => a,
            (None, None) => {
                plain.push_str(rest);
                break;
            }
        };
        plain.push_str(&rest[..at]);
        rest = &rest[at..];
        let end = rest.find(|c: char| c.is_whitespace() || c == '<' || c == '>').unwrap_or(rest.len());
        let token = trim_url_tail(&rest[..end]);
        let consumed = token.len().max(1);
        if let Some(entity) = token.strip_prefix("nostr:") {
            match bech32::decode_entity(entity) {
                Some((hrp, hex)) => {
                    if !plain.is_empty() {
                        out.push(Piece::Text(std::mem::take(&mut plain)));
                    }
                    let label = match hrp.as_str() {
                        "npub" | "nprofile" => format!("@{}", short_npub(&bech32::npub(&hex))),
                        _ => "note".to_string(),
                    };
                    out.push(Piece::Mention { label, href: format!("{VIEWER}{entity}") });
                }
                None => plain.push_str(token),
            }
        } else if token.len() > 8 && !token.contains(['"', '\'']) {
            if !plain.is_empty() {
                out.push(Piece::Text(std::mem::take(&mut plain)));
            }
            out.push(Piece::Link(token.to_string()));
        } else {
            plain.push_str(&rest[..consumed]);
        }
        rest = &rest[consumed..];
    }
    if !plain.is_empty() {
        out.push(Piece::Text(plain));
    }
    out
}

fn text_html(s: &str) -> String {
    esc(s).replace('\n', "<br>")
}

/// `(content html, media attachments)` for one note.
pub fn content_and_media(status_id: &str, content: &str, tags: &Value) -> (String, Vec<Value>) {
    let meta = imeta(tags);
    let mut media = Vec::new();
    let mut media_urls = std::collections::HashSet::new();
    let mut html = String::new();
    for piece in tokenize(content.trim()) {
        match piece {
            Piece::Text(t) => html.push_str(&text_html(&t)),
            Piece::Mention { label, href } => html.push_str(&format!(
                "<a href=\"{}\" target=\"_blank\" rel=\"nofollow noopener noreferrer\" class=\"u-url mention\">{}</a>",
                esc(&href),
                esc(&label)
            )),
            Piece::Link(url) => {
                let described = meta.contains_key(&url);
                let (mime, alt, hash) = meta.get(&url).cloned().unwrap_or_default();
                // An `imeta` entry marks the link as attached media even
                // without a file extension (Bluesky getBlob links from
                // bridges); with no `m` it is almost always a picture.
                let kind = if !url.starts_with("https://") {
                    None
                } else if described && mime.is_empty() {
                    media_type(&url, "").or(Some("image"))
                } else {
                    media_type(&url, &mime)
                };
                if let Some(kind) = kind {
                    if media.len() < MAX_MEDIA && media_urls.insert(url.clone()) {
                        media.push(json!({
                            "id": format!("{status_id}-m{}", media.len() + 1),
                            "type": kind,
                            "url": url,
                            "preview_url": if kind == "image" { Value::String(url.clone()) } else { Value::Null },
                            "remote_url": url,
                            "description": if alt.is_empty() { Value::Null } else { Value::String(alt) },
                            "blurhash": if hash.is_empty() { Value::Null } else { Value::String(hash) },
                        }));
                        continue;
                    }
                }
                let shown = url.trim_start_matches("https://").trim_start_matches("http://");
                let shown: String = if shown.chars().count() > 48 {
                    format!("{}…", shown.chars().take(47).collect::<String>())
                } else {
                    shown.to_string()
                };
                html.push_str(&format!(
                    "<a href=\"{}\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">{}</a>",
                    esc(&url),
                    esc(&shown)
                ));
            }
        }
    }
    // Media links usually sit on their own lines; drop the breaks they leave.
    let mut html = html.trim().to_string();
    while html.ends_with("<br>") {
        html.truncate(html.len() - 4);
        html = html.trim_end().to_string();
    }
    while let Some(rest) = html.strip_prefix("<br>") {
        html = rest.trim_start().to_string();
    }
    let html = html.replace("<br><br><br>", "<br><br>");
    let body = if html.is_empty() { String::new() } else { format!("<p>{html}</p>") };
    (body, media)
}

fn content_warning(tags: &Value) -> Option<String> {
    tags.as_array()?
        .iter()
        .filter_map(Value::as_array)
        .find(|t| t.first().and_then(Value::as_str) == Some("content-warning"))
        .map(|t| t.get(1).and_then(Value::as_str).unwrap_or("").trim().chars().take(200).collect())
}

pub fn account(row: &NostrRow) -> Value {
    let npub = bech32::npub(&row.pubkey);
    let short = short_npub(&npub);
    let nip05 = row.nip05.trim().trim_start_matches("_@").to_string();
    let acct = if !nip05.is_empty() && nip05.contains('.') && !nip05.contains(char::is_whitespace) { nip05 } else { short.clone() };
    // A profile with only a NIP-05 address still reads better as its name
    // part than as an npub.
    let nip05_name = row.nip05.trim().split_once('@').map(|(n, _)| n.trim()).filter(|n| !n.is_empty() && *n != "_").unwrap_or("");
    let display = [row.display_name.trim(), row.name.trim(), nip05_name].into_iter().find(|s| !s.is_empty()).unwrap_or(&short).to_string();
    let username = if row.name.trim().is_empty() { short.clone() } else { row.name.trim().to_string() };
    let avatar = if row.picture.starts_with("https://") { row.picture.as_str() } else { DEFAULT_AVATAR };
    json!({
        "id": format!("nostr:{}", row.pubkey),
        "username": username,
        "acct": acct,
        "display_name": display,
        "url": format!("{VIEWER}{npub}"),
        // Not https on purpose: the card must not open a fediverse profile.
        "uri": format!("nostr:{npub}"),
        "avatar": avatar,
        "avatar_static": avatar,
        "header": "",
        "header_static": "",
        "note": "Nostr",
        "bot": false,
        "locked": false,
        "followers_count": 0,
        "following_count": 0,
        "statuses_count": 0,
        "emojis": [],
        "fields": [],
    })
}

fn iso_time(ts: i64) -> String {
    chrono::DateTime::from_timestamp(ts, 0)
        .unwrap_or_else(chrono::Utc::now)
        .format("%Y-%m-%dT%H:%M:%S.000Z")
        .to_string()
}

/// The note a NIP-18 quote points at: its first `q` tag with an event id.
pub fn quote_target(tags: &Value) -> Option<String> {
    tags.as_array()?
        .iter()
        .filter_map(Value::as_array)
        .filter(|t| t.first().and_then(Value::as_str) == Some("q"))
        .filter_map(|t| t.get(1).and_then(Value::as_str))
        .map(str::to_ascii_lowercase)
        .find(|id| super::event::is_hex64(id))
}

/// The relay the quote's `q` tag hints the quoted note lives on, if any.
pub fn quote_hint(tags: &Value) -> String {
    tags.as_array()
        .into_iter()
        .flatten()
        .filter_map(Value::as_array)
        .filter(|t| t.first().and_then(Value::as_str) == Some("q"))
        .find_map(|t| t.get(2).and_then(Value::as_str))
        .unwrap_or("")
        .to_string()
}

/// The first `nostr:note1…` / `nostr:nevent1…` reference in a note's text.
fn inline_quote_target(content: &str) -> Option<String> {
    content.split(|c: char| c.is_whitespace()).find_map(|token| {
        let entity = trim_url_tail(token).strip_prefix("nostr:")?;
        let (hrp, hex) = bech32::decode_entity(entity)?;
        matches!(hrp.as_str(), "note" | "nevent").then_some(hex)
    })
}

/// The note a quote points at: its NIP-18 `q` tag, or, when it has none,
/// the first note reference in its text. Clients wrote quotes that way
/// before `q` tags existed, and several still do.
pub fn quoted_note(content: &str, tags: &Value) -> Option<String> {
    quote_target(tags).or_else(|| inline_quote_target(content))
}

/// Drop the `nostr:note1…` / `nostr:nevent1…` reference to `quoted` that a
/// quote's text carries; the quoted card shows it instead.
fn strip_quote_reference(content: &str, quoted: &str) -> String {
    let mut out = String::with_capacity(content.len());
    for (i, part) in content.split(' ').enumerate() {
        let mut kept = String::new();
        for (j, line) in part.split('\n').enumerate() {
            let points_at_quote = trim_url_tail(line)
                .strip_prefix("nostr:")
                .and_then(bech32::decode_entity)
                .is_some_and(|(hrp, hex)| matches!(hrp.as_str(), "note" | "nevent") && hex == quoted);
            if j > 0 {
                kept.push('\n');
            }
            if !points_at_quote {
                kept.push_str(line);
            }
        }
        if i > 0 {
            out.push(' ');
        }
        out.push_str(&kept);
    }
    out.trim().to_string()
}

pub fn materialize(row: &NostrRow) -> Value {
    if let Some(inner) = &row.reposted {
        return repost_wrapper(row, materialize(inner));
    }
    let status_id = format!("nostr:{}", row.id);
    let note = bech32::note(&row.id);
    let url = format!("{VIEWER}{note}");
    let quoted = quoted_note(&row.content, &row.tags);
    let text = match &quoted {
        Some(q) => strip_quote_reference(&row.content, q),
        None => row.content.clone(),
    };
    let (content, media) = content_and_media(&status_id, &text, &row.tags);
    let mut st = vaak_types::TimelineStatus::base(&status_id, &iso_time(row.created_at), &content, &format!("nostr:{note}"), &url, account(row));
    let (typed_media, bad) = vaak_types::TimelineStatus::media_from_values(media);
    for e in bad {
        tracing::warn!(id = %row.id, error = %e, "nostr media dropped: not a timeline shape");
    }
    st.media_attachments = typed_media;
    if let Some(reason) = content_warning(&row.tags) {
        st.sensitive = true;
        st.spoiler_text = if reason.is_empty() { "Content warning".into() } else { reason };
    }
    let mut v = st.to_value();
    v["application"] = json!({"name": "Nostr", "website": Value::Null});
    v["source"] = json!("nostr");
    v["vaak_nostr_event_id"] = json!(row.id);
    v["vaak_nostr_pubkey"] = json!(row.pubkey);
    if let Some(q) = quoted {
        v["vaak_nostr_quote_id"] = json!(q);
    }
    v
}

/// A kind 6 repost as a boost card: the reposter on the outside, the
/// note inside, the same shape a VAAK boost wrapper has.
fn repost_wrapper(row: &NostrRow, mut inner: Value) -> Value {
    let status_id = format!("nostr:{}", row.id);
    let url = inner.get("url").and_then(Value::as_str).unwrap_or("").to_string();
    let uri = format!("nostr:{}", bech32::note(&row.id));
    let st = vaak_types::TimelineStatus::base(&status_id, &iso_time(row.created_at), "", &uri, &url, account(row));
    let mut v = st.to_value();
    inner["reblog"] = Value::Null;
    v["reblog"] = inner;
    v["reblogs_count"] = json!(1);
    v["application"] = json!({"name": "Nostr", "website": Value::Null});
    v["source"] = json!("nostr");
    v["vaak_nostr_event_id"] = json!(row.id);
    v["vaak_nostr_pubkey"] = json!(row.pubkey);
    v["vaak_nostr_repost"] = json!(true);
    v
}

pub fn is_nostr_status(st: &Value) -> bool {
    st.get("source").and_then(Value::as_str) == Some("nostr")
        || st.get("id").and_then(Value::as_str).is_some_and(|id| id.starts_with("nostr:"))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(content: &str, tags: Value) -> NostrRow {
        NostrRow {
            id: "0".repeat(63) + "1",
            pubkey: "7e7e9c42a91bfef19fa929e5fda1b72e0ebc1a4c1141673e2794234d86addf4e".into(),
            created_at: 1_800_000_000,
            content: content.into(),
            tags,
            ..Default::default()
        }
    }

    #[test]
    fn text_links_media_and_mentions() {
        let content = "gm <b>&\nhttps://example.com/a.jpg\nread https://example.com/post?x=1). and nostr:npub10elfcs4fr0l0r8af98jlmgdh9c8tcxjvz9qkw038js35mp4dma8qzvjptg\nnostr:nsecbogus";
        let tags = json!([["imeta", "url https://example.com/a.jpg", "m image/jpeg", "alt a cat"]]);
        let (html, media) = content_and_media("nostr:x", content, &tags);
        assert!(html.starts_with("<p>gm &lt;b&gt;&amp;<br>"), "{html}");
        assert!(html.contains("<a href=\"https://example.com/post?x=1\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">example.com/post?x=1</a>)."), "{html}");
        assert!(html.contains("href=\"https://njump.me/npub10elfcs4fr0l0r8af98jlmgdh9c8tcxjvz9qkw038js35mp4dma8qzvjptg\""), "{html}");
        assert!(html.contains(">@npub10elfc…zvjptg</a>"), "{html}");
        assert!(html.contains("nostr:nsecbogus"), "{html}");
        assert!(!html.contains("a.jpg"), "{html}");
        assert_eq!(media.len(), 1);
        assert_eq!(media[0]["type"], "image");
        assert_eq!(media[0]["description"], "a cat");
    }

    #[test]
    fn imeta_marks_extensionless_links_as_media_and_other_links_stay_clickable() {
        let blob = "https://chalciporus.us-west.host.bsky.network/xrpc/com.atproto.sync.getBlob?did=did:plc:abc&cid=bafkreia";
        let other = "https://chalciporus.us-west.host.bsky.network/xrpc/com.atproto.sync.getBlob?did=did:plc:abc&cid=bafkreib";
        let content = format!("hi #kigurumi\n\n{blob}\n{other}");
        let tags = json!([["imeta", format!("url {blob}")]]);
        let (html, media) = content_and_media("s", &content, &tags);
        assert_eq!(media.len(), 1, "{media:?}");
        assert_eq!(media[0]["type"], "image");
        assert_eq!(media[0]["url"], blob);
        assert!(!html.contains("bafkreia"), "attached media leaves the text: {html}");
        assert!(html.contains("<a href=\"https://chalciporus.us-west.host.bsky.network/xrpc/com.atproto.sync.getBlob?did=did:plc:abc&amp;cid=bafkreib\" target=\"_blank\""), "{html}");
    }

    #[test]
    fn javascript_and_quotes_never_become_links() {
        let (html, media) = content_and_media("s", "x javascript:alert(1) https://a.example/\"onmouseover=\"y", &json!([]));
        assert!(!html.contains("href=\"javascript"), "{html}");
        assert!(!html.contains("\"onmouseover"), "{html}");
        assert!(media.is_empty());
    }

    #[test]
    fn status_shape_and_content_warning() {
        let mut r = row("hello", json!([["content-warning", "spoilers"]]));
        r.display_name = "Nova".into();
        r.nip05 = "_@mkultra.monster".into();
        r.picture = "https://img.example/a.png".into();
        let st = materialize(&r);
        assert_eq!(st["id"], format!("nostr:{}", r.id));
        assert_eq!(st["source"], "nostr");
        assert!(st["url"].as_str().unwrap().starts_with("https://njump.me/note1"));
        assert!(st["uri"].as_str().unwrap().starts_with("nostr:note1"));
        assert_eq!(st["spoiler_text"], "spoilers");
        assert_eq!(st["sensitive"], true);
        assert_eq!(st["account"]["display_name"], "Nova");
        assert_eq!(st["account"]["acct"], "mkultra.monster");
        assert_eq!(st["account"]["avatar"], "https://img.example/a.png");
        assert!(!st["account"]["uri"].as_str().unwrap().starts_with("https://"));
        assert!(is_nostr_status(&st));
        assert!(vaak_types::check_timeline_status(&st).is_empty(), "{:?}", vaak_types::check_timeline_status(&st));
    }

    #[test]
    fn nip05_only_profile_shows_its_name_part() {
        let mut r = row("x", json!([]));
        r.nip05 = "yotsu@nostr.example".into();
        assert_eq!(materialize(&r)["account"]["display_name"], "yotsu");
        r.nip05 = "_@nostr.example".into();
        assert_eq!(materialize(&r)["account"]["display_name"], "npub10elfc…zvjptg");
    }

    #[test]
    fn missing_profile_falls_back_to_short_npub() {
        let st = materialize(&row("x", json!([])));
        assert_eq!(st["account"]["display_name"], "npub10elfc…zvjptg");
        assert_eq!(st["account"]["acct"], "npub10elfc…zvjptg");
        assert_eq!(st["account"]["avatar"], DEFAULT_AVATAR);
        assert_eq!(st["created_at"], "2027-01-15T08:00:00.000Z");
    }

    #[test]
    fn home_card_signs_through_the_extension_and_opens_on_nostr() {
        let mut r = row("hello nostr", json!([["content-warning", "spoilers"]]));
        r.display_name = "Alice".into();
        let st = materialize(&r);
        let html = crate::notif_embed::paint_lean_embed_from(&st, false, "home", "", true);
        let njump = st["url"].as_str().unwrap();
        assert!(njump.starts_with("https://njump.me/note1"), "{njump}");
        assert!(html.contains("Open on Nostr"), "{html}");
        assert!(html.contains(&format!("href=\"{njump}\" target=\"_blank\"")), "{html}");
        assert!(!html.contains("data-eng=\"1\""), "no VAAK engagement buttons: {html}");
        assert!(html.contains(&format!("data-nostr-act=\"reply\" data-nostr-target=\"{}\"", r.id)), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"like\" data-nostr-target=\"{}\"", r.id)), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"unfollow\" data-nostr-target=\"{}\"", r.pubkey)), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"mute\" data-nostr-target=\"{}\"", r.pubkey)), "{html}");
        assert!(html.contains(&format!("data-nostr-vaak=\"nostr_hide\" data-nostr-target=\"{}\"", r.pubkey)), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"report\" data-nostr-target=\"{}\"", r.id)), "{html}");
        assert!(html.contains("nostr-admin-only\" data-nostr-vaak=\"nostr_block\""), "{html}");
        assert!(!html.contains("compose=1"), "no VAAK reply or quote links: {html}");
        // Same order as other posts: reply, quote, boost, like, bookmark, ⋯.
        let at = |needle: &str| html.find(needle).unwrap_or_else(|| panic!("{needle} missing: {html}"));
        let order = [
            at("data-nostr-act=\"reply\""),
            at("data-nostr-act=\"quote\""),
            at("data-nostr-act=\"repost\""),
            at("data-nostr-act=\"like\""),
            at("value=\"bookmark_status\""),
            at("post-action-menu"),
        ];
        assert!(order.windows(2).all(|w| w[0] < w[1]), "action order {order:?}: {html}");
        assert!(html.contains(&format!("name=\"status_id\" value=\"nostr:{}\"", r.id)), "VAAK bookmark key: {html}");
        assert!(!html.contains("Delete on Nostr"), "{html}");
        assert!(!html.contains("view=status"), "links stay off the in-app status view: {html}");
        assert!(html.contains(&format!("data-copy-value=\"{njump}\"")), "copy gives the njump link: {html}");
        assert!(html.contains("spoilers"), "{html}");
        assert!(html.contains("Alice"), "{html}");

        let mut liked = st.clone();
        liked["vaak_nostr_liked"] = json!(true);
        liked["vaak_nostr_following"] = json!(false);
        let html = crate::notif_embed::paint_lean_embed_from(&liked, false, "home", "", true);
        assert!(html.contains("aria-pressed=\"true\" title=\"Unlike on Nostr\""), "{html}");
        assert!(html.contains(">Follow on Nostr</button>"), "{html}");

        let mut own = st.clone();
        own["vaak_nostr_mine"] = json!(true);
        own["vaak_nostr_reposted"] = json!(true);
        own["bookmarked"] = json!(true);
        let html = crate::notif_embed::paint_lean_embed_from(&own, false, "home", "", true);
        assert!(html.contains(&format!("data-nostr-act=\"delete\" data-nostr-target=\"{}\"", r.id)), "{html}");
        assert!(!html.contains("Follow on Nostr"), "no follow on your own note: {html}");
        assert!(!html.contains("Mute on Nostr") && !html.contains("Report on Nostr"), "no mute or report on your own note: {html}");
        assert!(html.contains("aria-pressed=\"true\" title=\"Undo repost\""), "{html}");
        assert!(html.contains("value=\"unbookmark_status\""), "{html}");
    }

    #[test]
    fn repost_paints_as_a_boost_of_the_note() {
        let mut note = row("hello from bob", json!([]));
        note.display_name = "Bob".into();
        let mut repost = row("", json!([["e", note.id.clone()]]));
        repost.id = "9".repeat(64);
        repost.pubkey = "ab".repeat(32);
        repost.display_name = "Alice".into();
        repost.reposted = Some(Box::new(note.clone()));
        let st = materialize(&repost);
        assert_eq!(st["id"], format!("nostr:{}", repost.id));
        assert_eq!(st["content"], "");
        assert_eq!(st["account"]["display_name"], "Alice");
        assert_eq!(st["reblog"]["id"], format!("nostr:{}", note.id));
        assert_eq!(st["reblog"]["account"]["display_name"], "Bob");
        assert_eq!(st["vaak_nostr_pubkey"], repost.pubkey);
        assert!(vaak_types::check_timeline_status(&st).is_empty(), "{:?}", vaak_types::check_timeline_status(&st));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&st, "home", "");
        assert!(html.contains("Alice"), "booster header: {html}");
        assert!(html.contains("hello from bob"), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"like\" data-nostr-target=\"{}\"", note.id)), "actions target the note: {html}");

        // Booster and author names open their Nostr profiles, with hover cards.
        let booster_url = st["account"]["url"].as_str().unwrap().to_string();
        let author_url = st["reblog"]["account"]["url"].as_str().unwrap().to_string();
        assert!(booster_url.starts_with("https://njump.me/npub1"), "{booster_url}");
        assert!(
            html.contains(&format!("<a href=\"{booster_url}\" target=\"_blank\" rel=\"noopener noreferrer\" data-profile-hover-actor=\"{booster_url}\" data-profile-hover-source=\"nostr\" style=\"color:inherit;text-decoration:none\">Alice</a> boosted")),
            "booster name links to Nostr: {html}"
        );
        assert!(html.contains(&format!("class=\"who\" href=\"{author_url}\" target=\"_blank\"")), "author name links to Nostr: {html}");
        assert!(!html.contains("data-profile-hover-actor=\"nostr:"), "hover uses the https profile: {html}");
        assert!(!html.contains("view=remote_profile"), "{html}");

        // The menu names both people and offers both follows.
        assert!(html.contains(&format!("href=\"{author_url}\" target=\"_blank\" rel=\"noopener noreferrer\">Open Bob&#39;s profile on Nostr</a>")), "{html}");
        assert!(html.contains(&format!("href=\"{booster_url}\" target=\"_blank\" rel=\"noopener noreferrer\">Open booster Alice&#39;s profile on Nostr</a>")), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"unfollow\" data-nostr-target=\"{}\"", repost.pubkey)), "booster follow item: {html}");
        assert!(html.contains(">Unfollow booster Alice on Nostr</button>"), "{html}");
        assert!(html.contains(">Unfollow Bob on Nostr</button>"), "{html}");
        assert!(html.contains("data-nostr-follow-label=\"Follow booster Alice on Nostr\""), "{html}");
        assert!(html.contains("data-nostr-name=\"Alice\""), "toast names the booster: {html}");

        let mut fresh = st.clone();
        fresh["vaak_nostr_following"] = json!(false);
        fresh["reblog"]["vaak_nostr_following"] = json!(false);
        let html = crate::notif_embed::paint_lean_feed_card_opts(&fresh, "home", "");
        assert!(html.contains(">Follow booster Alice on Nostr</button>"), "{html}");
        assert!(html.contains(">Follow Bob on Nostr</button>"), "{html}");

        let mut own = st.clone();
        own["vaak_nostr_mine"] = json!(true);
        let html = crate::notif_embed::paint_lean_feed_card_opts(&own, "home", "");
        assert!(!html.contains("booster Alice on Nostr</button>"), "no follow on your own repost: {html}");
    }

    #[test]
    fn vaak_boost_of_a_nostr_note_keeps_the_nostr_actions() {
        let mut note = row("hello https://example.com/page", json!([]));
        note.display_name = "Bob".into();
        let inner = materialize(&note);
        let wrapper = json!({
            "id": format!("nostr-boost:{}:7", note.id),
            "created_at": "2026-11-03T07:50:00.000Z",
            "content": "",
            "uri": "local:nostr-boost:x",
            "url": inner["url"].clone(),
            "visibility": "public",
            "account": {"id": "7", "acct": "nagisaka", "username": "nagisaka", "display_name": "Nagisaka", "url": "https://mkultra.monster/users/nagisaka", "uri": "https://mkultra.monster/users/nagisaka", "avatar": ""},
            "reblog": inner,
            "media_attachments": [],
        });
        let html = crate::notif_embed::paint_lean_feed_card_opts(&wrapper, "home", "");
        assert!(html.contains("Nagisaka</a> boosted"), "{html}");
        assert!(html.contains(&format!("data-nostr-act=\"like\" data-nostr-target=\"{}\"", note.id)), "{html}");
        assert!(!html.contains("favourite_status") && !html.contains("ph-tooth") && !html.contains("reblog_status"), "no VAAK like/boost/bite: {html}");
        assert!(html.contains("<a class=\"ext-link\" href=\"https://example.com/page\" target=\"_blank\""), "links stay links: {html}");
    }

    #[test]
    fn menu_names_drop_emoji_codes_and_stay_short() {
        let mut note = row("hi", json!([]));
        note.display_name = "Bob".into();
        let mut repost = row("", json!([]));
        repost.id = "9".repeat(64);
        repost.pubkey = "ab".repeat(32);
        repost.display_name = "スカイラー :fillyDab: and a really long tail of words".into();
        repost.reposted = Some(Box::new(note));
        let html = crate::notif_embed::paint_lean_feed_card_opts(&materialize(&repost), "home", "");
        assert!(html.contains(">Unfollow booster スカイラー and a really long… on Nostr</button>"), "{html}");
    }

    #[test]
    fn quote_drops_its_reference_and_names_the_target() {
        let target = "ab".repeat(32);
        let text = format!("look at this\n\nnostr:{}", bech32::note(&target));
        let st = materialize(&row(&text, json!([["q", target, "wss://nos.lol", "aa"]])));
        assert_eq!(st["vaak_nostr_quote_id"], target);
        assert_eq!(st["content"], "<p>look at this</p>");
        let other = "cd".repeat(32);
        let st = materialize(&row(&format!("x nostr:{}", bech32::note(&other)), json!([["q", target]])));
        assert!(st["content"].as_str().unwrap().contains("njump.me/note1"), "other references stay: {}", st["content"]);
    }

    #[test]
    fn a_bare_note_reference_is_a_quote_too() {
        let target = "ef".repeat(32);
        let st = materialize(&row(&format!("worth reading nostr:{}", bech32::note(&target)), json!([])));
        assert_eq!(st["vaak_nostr_quote_id"], target);
        assert_eq!(st["content"], "<p>worth reading</p>");
        // An npub mention is not a quote.
        let st = materialize(&row(&format!("hi nostr:{}", bech32::npub(&target)), json!([])));
        assert!(st.get("vaak_nostr_quote_id").is_none(), "{st}");
    }

    #[test]
    fn the_q_tag_relay_hint_is_read() {
        let target = "ab".repeat(32);
        assert_eq!(quote_hint(&json!([["q", target, "wss://nos.lol", "aa"]])), "wss://nos.lol");
        assert_eq!(quote_hint(&json!([["q", "ab".repeat(32)]])), "");
        assert_eq!(quote_hint(&json!([["e", "ab".repeat(32), "wss://nos.lol"]])), "");
    }
}
