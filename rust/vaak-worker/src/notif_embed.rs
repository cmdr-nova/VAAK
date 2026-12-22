//! Mentions nested-card HTML fragments (`vaak:notif-embed:v2:*`).
//!
//! 0.6.89–0.6.90: Redis read + PHP lean paint.
//! 0.6.91: on miss, resolve status JSON from the owner's Mentions Redis
//! envelopes and paint a lean nest card in Rust (no poll/ask/link-preview).

use anyhow::Result;
use chrono::{DateTime, Utc};
use redis::AsyncCommands;
use serde_json::Value;
use sha2::{Digest, Sha256};

pub const EMBED_TTL_SECS: u64 = 180;

pub fn frag_key(
    owner_id: i64,
    uri: &str,
    hide_header: bool,
    favourited: bool,
    reblogged: bool,
    bookmarked: bool,
    status_id: &str,
) -> String {
    let uri = uri.trim().trim_end_matches('/');
    let flag_bits = format!(
        "{}{}{}",
        if favourited { "1" } else { "0" },
        if reblogged { "1" } else { "0" },
        if bookmarked { "1" } else { "0" }
    );
    let logical = format!(
        "{owner_id}|{uri}|h{}|f{flag_bits}|id{status_id}",
        if hide_header { "1" } else { "0" }
    );
    let mut hasher = Sha256::new();
    hasher.update(logical.as_bytes());
    format!("vaak:notif-embed:v2:{}", hex::encode(hasher.finalize()))
}

fn uri_eq(a: &str, b: &str) -> bool {
    a.trim().trim_end_matches('/') == b.trim().trim_end_matches('/')
}

/// Find a Mastodon-shaped status in the owner's warm Mentions Redis envelopes.
pub async fn find_status_in_notif_envelopes(
    redis: &mut redis::aio::MultiplexedConnection,
    owner_id: i64,
    uri: &str,
) -> Result<Option<Value>> {
    let epoch = crate::notif_list::list_epoch(redis, owner_id)
        .await
        .unwrap_or_default();
    let (server, user) = crate::notif_list::epoch_parts(&epoch);
    let prefix = format!("vaak:notifications:v4:{owner_id}:{server}:{user}:");
    // The index is the owner's current pages. KEYS would walk the whole DB.
    let keys: Vec<String> = redis::cmd("SMEMBERS")
        .arg(crate::redis_util::notification_list_index_key(owner_id))
        .query_async(redis)
        .await
        .unwrap_or_default();
    for key in keys {
        if !key.starts_with(&prefix) {
            continue;
        }
        if key.contains(":unread:") {
            continue;
        }
        let raw: Option<String> = redis.get(&key).await.ok().flatten();
        let Some(raw) = raw else { continue };
        let Ok(payload) = serde_json::from_str::<Value>(&raw) else {
            continue;
        };
        let items = payload
            .get("items")
            .and_then(|v| v.as_array())
            .cloned()
            .unwrap_or_default();
        for item in items {
            let Some(st) = item.get("status") else {
                continue;
            };
            if !st.is_object() {
                continue;
            }
            let st_uri = st
                .get("uri")
                .and_then(|v| v.as_str())
                .or_else(|| st.get("url").and_then(|v| v.as_str()))
                .unwrap_or("");
            if uri_eq(st_uri, uri) {
                return Ok(Some(st.clone()));
            }
            // Unwrap reblog wrapper when the outer uri is empty / mismatch.
            if let Some(inner) = st.get("reblog").filter(|v| v.is_object()) {
                let inner_uri = inner
                    .get("uri")
                    .and_then(|v| v.as_str())
                    .or_else(|| inner.get("url").and_then(|v| v.as_str()))
                    .unwrap_or("");
                if uri_eq(inner_uri, uri) {
                    return Ok(Some(inner.clone()));
                }
            }
        }
    }
    Ok(None)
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
    // Collapse common entities enough for body plain / empty checks.
    out.replace("&nbsp;", " ")
        .replace("&amp;", "&")
        .replace("&lt;", "<")
        .replace("&gt;", ">")
        .replace("&quot;", "\"")
        .replace("&#39;", "'")
        .replace("&#039;", "'")
        .replace("&apos;", "'")
}

/// True when Mastodon/AP `content` looks like markup we should paint as HTML.
fn content_looks_like_html(s: &str) -> bool {
    let t = s.trim();
    t.contains('<') && (t.contains("</") || t.contains("/>") || t.contains("<p") || t.contains("<a "))
}

fn looks_like_status_url(url: &str) -> bool {
    let u = url.trim();
    if u.is_empty() {
        return false;
    }
    lazy_regex_is_match(
        r"(?i)^https://[^/]+/(?:users/[^/]+|@[^/]+)/(?:statuses|posts)/",
        u,
    ) || lazy_regex_is_match(r"(?i)^https://bsky\.app/profile/[^/]+/post/", u)
        || lazy_regex_is_match(r"(?i)^https://[^/]+/ap/(?:users|actors?)/[^/]+/statuses/", u)
        || lazy_regex_is_match(r"(?i)^https://[^/]+/@[^/]+/\d+", u)
}

fn urls_loosely_equivalent(a: &str, b: &str) -> bool {
    let na = a.trim().trim_end_matches('/').to_ascii_lowercase();
    let nb = b.trim().trim_end_matches('/').to_ascii_lowercase();
    if na.is_empty() || nb.is_empty() {
        return false;
    }
    if na == nb {
        return true;
    }
    // Same host + trailing numeric snowflake (GTS @handle/id ↔ /users/…/statuses/id).
    let snow = |u: &str| -> Option<String> {
        u.rsplit('/')
            .next()
            .filter(|s| !s.is_empty() && s.chars().all(|c| c.is_ascii_digit()))
            .map(|s| s.to_string())
    };
    match (snow(&na), snow(&nb)) {
        (Some(sa), Some(sb)) if sa == sb => {
            let ha = na.split('/').nth(2).unwrap_or("");
            let hb = nb.split('/').nth(2).unwrap_or("");
            !ha.is_empty() && ha == hb
        }
        _ => false,
    }
}

fn attr_value<'a>(tag: &'a str, name: &str) -> Option<&'a str> {
    let dq = format!("{name}=\"");
    if let Some(i) = tag.find(&dq) {
        let rest = &tag[i + dq.len()..];
        if let Some(end) = rest.find('"') {
            return Some(&rest[..end]);
        }
    }
    let sq = format!("{name}='");
    if let Some(i) = tag.find(&sq) {
        let rest = &tag[i + sq.len()..];
        if let Some(end) = rest.find('\'') {
            return Some(&rest[..end]);
        }
    }
    None
}

fn class_list_has(classes: &str, want: &str) -> bool {
    classes
        .split_whitespace()
        .any(|c| c.eq_ignore_ascii_case(want))
}

fn strip_trailing_url_punct(url: &str) -> (&str, &str) {
    let bytes = url.as_bytes();
    let mut end = bytes.len();
    while end > 0 {
        match bytes[end - 1] {
            b'.' | b',' | b';' | b':' | b'!' | b'?' | b')' | b']' | b'}' | b'\'' | b'"' => {
                end -= 1;
            }
            _ => break,
        }
    }
    if end == 0 || end == bytes.len() {
        (url, "")
    } else {
        (&url[..end], &url[end..])
    }
}

fn rewrite_anchor_open(tag: &str, from: &str) -> String {
    let href_raw = attr_value(tag, "href").unwrap_or("").trim();
    let href = html_entity_decode_basic(href_raw);
    let classes = attr_value(tag, "class").unwrap_or("");
    let is_mention = class_list_has(classes, "mention") && !class_list_has(classes, "hashtag");
    let is_hashtag = class_list_has(classes, "hashtag");
    let from_q = if from.is_empty() { "home" } else { from };
    let profile_surface = from_q.contains("profile");

    if is_hashtag {
        let tag_name = percent_decode_basic(
            href
                .trim_end_matches('/')
                .rsplit('/')
                .next()
                .unwrap_or("")
                .trim_start_matches('#'),
        );
        let q = if tag_name.is_empty() {
            href.clone()
        } else {
            format!("#{tag_name}")
        };
        let new_href = format!(
            "?view=search&q={}&type=statuses",
            urlencoding_encode(&q)
        );
        return format!("<a class=\"hashtag\" href=\"{}\">", esc(&new_href));
    }

    if is_mention && href.starts_with("https://") {
        let new_href = format!(
            "?view=remote_profile&actor={}&from={}",
            urlencoding_encode(&href),
            urlencoding_encode(from_q)
        );
        return format!("<a class=\"mention\" href=\"{}\">", esc(&new_href));
    }

    if href.starts_with("https://") {
        if looks_like_status_url(&href) {
            let new_href = crate::library::actions::in_app_status_href(&href, from_q);
            let target = if profile_surface {
                " target=\"_blank\" rel=\"noopener noreferrer\""
            } else {
                ""
            };
            return format!("<a class=\"status-link\" href=\"{}\"{}>", esc(&new_href), target);
        }
        return format!(
            "<a class=\"ext-link\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">",
            esc(&href)
        );
    }

    if href.starts_with('?') || href.starts_with('/') {
        if is_mention {
            return format!("<a class=\"mention\" href=\"{}\">", esc(&href));
        }
        if is_hashtag {
            return format!("<a class=\"hashtag\" href=\"{}\">", esc(&href));
        }
        return format!("<a class=\"ext-link\" href=\"{}\">", esc(&href));
    }
    tag.to_string()
}

fn html_entity_decode_basic(s: &str) -> String {
    s.replace("&amp;", "&")
        .replace("&quot;", "\"")
        .replace("&#39;", "'")
        .replace("&#039;", "'")
        .replace("&apos;", "'")
        .replace("&lt;", "<")
        .replace("&gt;", ">")
}

/// Decode %XX sequences so hashtag path segments are not double-encoded in search q=.
fn percent_decode_basic(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out: Vec<u8> = Vec::with_capacity(bytes.len());
    let mut i = 0usize;
    while i < bytes.len() {
        if bytes[i] == b'%' && i + 2 < bytes.len() {
            let h1 = bytes[i + 1];
            let h2 = bytes[i + 2];
            let hex = |c: u8| -> Option<u8> {
                match c {
                    b'0'..=b'9' => Some(c - b'0'),
                    b'a'..=b'f' => Some(c - b'a' + 10),
                    b'A'..=b'F' => Some(c - b'A' + 10),
                    _ => None,
                }
            };
            if let (Some(a), Some(b)) = (hex(h1), hex(h2)) {
                out.push((a << 4) | b);
                i += 3;
                continue;
            }
        }
        out.push(bytes[i]);
        i += 1;
    }
    String::from_utf8(out).unwrap_or_else(|_| s.to_string())
}

fn parse_acct_mention(after: &str) -> Option<(&str, &str)> {
    // user@host where host has a dot TLD
    let user_end = after
        .find(|c: char| !(c.is_ascii_alphanumeric() || c == '_'))?;
    if user_end == 0 {
        return None;
    }
    if after.as_bytes().get(user_end) != Some(&b'@') {
        return None;
    }
    let user = &after[..user_end];
    let host_part = &after[user_end + 1..];
    let host_len = host_part
        .chars()
        .take_while(|c| c.is_ascii_alphanumeric() || *c == '.' || *c == '-')
        .count();
    if host_len < 3 {
        return None;
    }
    let host = &host_part[..host_len];
    if !host.contains('.') || host.starts_with('.') || host.ends_with('.') {
        return None;
    }
    // Require a letter TLD-ish (≥2 alpha at end)
    let tld = host.rsplit('.').next().unwrap_or("");
    if tld.len() < 2 || !tld.chars().all(|c| c.is_ascii_alphabetic()) {
        return None;
    }
    Some((user, host))
}

fn parse_dotted_handle(after: &str) -> Option<&str> {
    // Bluesky / Bridgy: alice.bsky.social or custom.domain — must contain a dot.
    let mut len = 0usize;
    let mut has_dot = false;
    for (i, c) in after.char_indices() {
        if c.is_ascii_alphanumeric() || c == '-' {
            len = i + c.len_utf8();
        } else if c == '.' {
            has_dot = true;
            len = i + 1;
        } else {
            break;
        }
    }
    if !has_dot || len < 3 {
        return None;
    }
    // Trim trailing dots
    let mut handle = &after[..len];
    while handle.ends_with('.') {
        handle = &handle[..handle.len() - 1];
    }
    if !handle.contains('.') || handle.len() < 3 {
        return None;
    }
    // Must not be followed by more handle chars
    let next = after[len..].chars().next();
    if let Some(c) = next {
        if c.is_ascii_alphanumeric() || c == '_' || c == '.' || c == '@' {
            return None;
        }
    }
    // First char alphanumeric
    let first = handle.chars().next()?;
    if !first.is_ascii_alphanumeric() {
        return None;
    }
    Some(handle)
}

fn parse_bare_handle(after: &str) -> Option<&str> {
    let mut len = 0usize;
    for (i, c) in after.char_indices() {
        if c.is_ascii_alphanumeric() || c == '_' {
            len = i + c.len_utf8();
        } else {
            break;
        }
    }
    if len < 2 || len > 32 {
        return None;
    }
    let next = after[len..].chars().next();
    if let Some(c) = next {
        if c.is_ascii_alphanumeric() || c == '_' || c == '.' || c == '@' {
            return None;
        }
    }
    Some(&after[..len])
}

fn parse_hashtag_token(after: &str) -> Option<&str> {
    let tag_char = |c: char| c.is_alphanumeric() || c == '_';
    let mut len = 0usize;
    let mut chars = 0usize;
    for (i, c) in after.char_indices() {
        if tag_char(c) {
            len = i + c.len_utf8();
            chars += 1;
            if chars > 100 {
                break;
            }
        } else {
            break;
        }
    }
    if chars == 0 {
        return None;
    }
    // Bluesky tags may hold inner hyphens (#valerie-flux): keep each
    // "-word" run, like the PHP painter, but never a trailing hyphen.
    while after[len..].starts_with('-') && after[len + 1..].chars().next().is_some_and(tag_char) {
        len += 1;
        while let Some(c) = after[len..].chars().next().filter(|c| tag_char(*c)) {
            len += c.len_utf8();
        }
    }
    Some(&after[..len])
}

/// First scheme-less `host/path` in `rest` that is safe to prefix with https://.
///
/// Bluesky often shows `bsky.app/profile/…` or `example.com/a/b` with no scheme.
/// A token that still contains `...` or `…` is a shortened label, not a URL:
/// linking it would send people to a made-up address. Those need a facet URI.
fn find_bare_host_path(rest: &str) -> Option<usize> {
    let bytes = rest.as_bytes();
    let mut i = 0usize;
    while i < bytes.len() {
        let b = bytes[i];
        // Hosts are ASCII. Stepping one byte into ‘ or ↩ panics on the slice.
        if !b.is_ascii() {
            i += 1;
            while i < bytes.len() && (bytes[i] & 0b1100_0000) == 0b1000_0000 {
                i += 1;
            }
            continue;
        }
        let boundary = i == 0
            || !matches!(
                bytes[i - 1],
                b'a'..=b'z'
                    | b'A'..=b'Z'
                    | b'0'..=b'9'
                    | b'_'
                    | b'@'
                    | b'/'
                    | b'.'
                    | b'-'
                    | b'%'
                    | b'='
            );
        if boundary {
            if let Some(len) = match_bare_host_path(&rest[i..]) {
                if len > 0 {
                    return Some(i);
                }
            }
        }
        i += 1;
    }
    None
}

fn match_bare_host_path(s: &str) -> Option<usize> {
    let bytes = s.as_bytes();
    let first = *bytes.first()?;
    if !first.is_ascii_alphanumeric() {
        return None;
    }
    let mut i = 0usize;
    let mut dots = 0usize;
    let mut label_len = 0usize;
    let mut saw_alpha = false;
    while i < bytes.len() {
        let c = bytes[i];
        if c.is_ascii_alphanumeric() || c == b'-' {
            if c.is_ascii_alphabetic() {
                saw_alpha = true;
            }
            label_len += 1;
            if label_len > 63 {
                return None;
            }
            i += 1;
            continue;
        }
        if c == b'.' {
            if label_len == 0 {
                return None;
            }
            dots += 1;
            label_len = 0;
            i += 1;
            continue;
        }
        break;
    }
    if dots < 1 || label_len < 2 || !saw_alpha {
        return None;
    }
    let host = &s[..i];
    let tld = host.rsplit('.').next().unwrap_or("");
    if tld.len() < 2 || !tld.chars().all(|c| c.is_ascii_alphabetic()) {
        return None;
    }
    if bytes.get(i) != Some(&b'/') {
        return None;
    }
    let mut end = i + 1;
    if end >= bytes.len() {
        return None;
    }
    while end < bytes.len() {
        let c = bytes[end];
        if c.is_ascii_whitespace() || c == b'<' || c == b'>' || c == b'"' || c == b'\'' {
            break;
        }
        end += 1;
    }
    if end <= i + 1 {
        return None;
    }
    let raw = &s[..end];
    // `host/path...` is a shortened Bluesky label. Stripping the dots would
    // invent https://host/path and drop the fact that the target was cut off.
    if raw.contains("...") || raw.contains('…') || raw.contains("..") {
        return None;
    }
    let (core, _) = strip_trailing_url_punct(raw);
    if core.len() <= i + 1 {
        return None;
    }
    Some(core.len())
}

/// Linkify bare URLs, @mentions, and #hashtags in a text segment.
/// Parity target: PHP `admin_linkify_body_html` (lean — no DB mention resolution).
fn linkify_text_segment(text: &str, from: &str) -> String {
    let mut out = String::new();
    let mut rest = text;
    loop {
        let Some(tick) = rest.find('`') else {
            out.push_str(&linkify_text_segment_raw(rest, from));
            break;
        };
        let after = &rest[tick + 1..];
        if let Some(close) = after.find('`') {
            let inner = &after[..close];
            if !inner.is_empty()
                && !inner.contains('\n')
                && !inner.contains('\r')
                && !inner.trim().is_empty()
            {
                out.push_str(&linkify_text_segment_raw(&rest[..tick], from));
                out.push_str("<code>");
                out.push_str(inner);
                out.push_str("</code>");
                rest = &after[close + 1..];
                continue;
            }
        }
        out.push_str(&linkify_text_segment_raw(&rest[..tick + 1], from));
        rest = &rest[tick + 1..];
    }
    out
}

fn linkify_text_segment_raw(text: &str, from: &str) -> String {
    if !text.contains("http://")
        && !text.contains("https://")
        && !text.contains("www.")
        && !text.contains('@')
        && !text.contains('#')
        && find_bare_host_path(text).is_none()
    {
        return text.to_string();
    }
    let from_q = if from.is_empty() { "home" } else { from };
    let mut out = String::with_capacity(text.len() + 64);
    let mut i = 0usize;
    while i < text.len() {
        let rest = &text[i..];
        // Find earliest hit among URL / @ / #
        let mut cand: Option<(usize, LinkifyKind)> = None;
        let consider = |cand: &mut Option<(usize, LinkifyKind)>, at: usize, kind: LinkifyKind| {
            if cand.as_ref().map(|(c, _)| at < *c).unwrap_or(true) {
                *cand = Some((at, kind));
            }
        };

        for (pat, needs_https) in [("https://", false), ("http://", false), ("www.", true)] {
            if let Some(p) = rest.find(pat) {
                if needs_https {
                    let prev = rest.get(..p).unwrap_or("");
                    if prev.ends_with("https://") || prev.ends_with("http://") {
                        continue;
                    }
                }
                consider(&mut cand, p, LinkifyKind::Url { needs_https });
            }
        }
        if let Some(p) = find_bare_host_path(rest) {
            consider(&mut cand, p, LinkifyKind::Url { needs_https: true });
        }

        let bytes = rest.as_bytes();
        let mut ai = 0usize;
        while ai < bytes.len() {
            if bytes[ai] == b'@' {
                let prev_ok = ai == 0 || {
                    let c = rest[..ai].chars().next_back().unwrap_or(' ');
                    !(c.is_ascii_alphanumeric() || c == '_' || c == '@' || c == '/')
                };
                if prev_ok {
                    let after = &rest[ai + 1..];
                    if let Some((user, host)) = parse_acct_mention(after) {
                        let len = 1 + user.len() + 1 + host.len();
                        consider(
                            &mut cand,
                            ai,
                            LinkifyKind::Mention {
                                raw: rest[ai..ai + len].to_string(),
                                href_kind: MentionHref::Acct {
                                    user: user.to_string(),
                                    host: host.to_string(),
                                },
                            },
                        );
                        break;
                    }
                    if let Some(handle) = parse_dotted_handle(after) {
                        let len = 1 + handle.len();
                        consider(
                            &mut cand,
                            ai,
                            LinkifyKind::Mention {
                                raw: rest[ai..ai + len].to_string(),
                                href_kind: MentionHref::BskyHandle {
                                    handle: handle.to_string(),
                                },
                            },
                        );
                        break;
                    }
                    if let Some(user) = parse_bare_handle(after) {
                        let len = 1 + user.len();
                        consider(
                            &mut cand,
                            ai,
                            LinkifyKind::Mention {
                                raw: rest[ai..ai + len].to_string(),
                                href_kind: MentionHref::Bare {
                                    user: user.to_string(),
                                },
                            },
                        );
                        break;
                    }
                }
            }
            if bytes[ai] == b'#' {
                let prev_ok = ai == 0 || {
                    let c = rest[..ai].chars().next_back().unwrap_or(' ');
                    !(c.is_ascii_alphanumeric() || c == '_' || c == '&' || c == '/' || c == '%')
                };
                if prev_ok {
                    let after = &rest[ai + 1..];
                    if let Some(tag) = parse_hashtag_token(after) {
                        let len = 1 + tag.len();
                        consider(
                            &mut cand,
                            ai,
                            LinkifyKind::Hashtag {
                                raw: rest[ai..ai + len].to_string(),
                                tag: tag.to_string(),
                            },
                        );
                        break;
                    }
                }
            }
            ai += 1;
        }

        let Some((rel, kind)) = cand else {
            out.push_str(rest);
            break;
        };
        out.push_str(&rest[..rel]);
        let after = &rest[rel..];
        match kind {
            LinkifyKind::Url { needs_https } => {
                let end = after
                    .find(|c: char| c.is_whitespace() || c == '<' || c == '>' || c == '"')
                    .unwrap_or(after.len());
                let raw_tok = &after[..end];
                if raw_tok.contains("...") || raw_tok.contains('…') {
                    out.push_str(raw_tok);
                    i += rel + end;
                    continue;
                }
                let (core, trail) = strip_trailing_url_punct(raw_tok);
                let mut href = if needs_https {
                    format!("https://{core}")
                } else {
                    core.to_string()
                };
                href = html_entity_decode_basic(&href);
                if href.contains("...") || href.contains('…') || !href.starts_with("http") {
                    out.push_str(&after[..core.len()]);
                    out.push_str(trail);
                    i += rel + core.len() + trail.len();
                    continue;
                }
                let label = esc(core);
                let anchor = if looks_like_status_url(&href) {
                    let new_href = crate::library::actions::in_app_status_href(&href, from_q);
                    let target = if from_q.contains("profile") {
                        " target=\"_blank\" rel=\"noopener noreferrer\""
                    } else {
                        ""
                    };
                    format!("<a class=\"status-link\" href=\"{}\"{}>{label}</a>", esc(&new_href), target)
                } else {
                    format!(
                        "<a class=\"ext-link\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">{label}</a>",
                        esc(&href)
                    )
                };
                out.push_str(&anchor);
                out.push_str(trail);
                i += rel + core.len() + trail.len();
            }
            LinkifyKind::Mention { raw, href_kind } => {
                let href = match href_kind {
                    MentionHref::Acct { user, host } => {
                        let actor = format!("https://{host}/users/{user}");
                        format!(
                            "?view=remote_profile&actor={}&from={}",
                            urlencoding_encode(&actor),
                            urlencoding_encode(from_q)
                        )
                    }
                    MentionHref::BskyHandle { handle } => {
                        let actor = format!("https://bsky.app/profile/{}", handle);
                        format!(
                            "?view=remote_profile&actor={}&from={}",
                            urlencoding_encode(&actor),
                            urlencoding_encode(from_q)
                        )
                    }
                    MentionHref::Bare { user } => {
                        format!(
                            "?view=search&q={}&type=accounts&resolve=1",
                            urlencoding_encode(&format!("@{user}"))
                        )
                    }
                };
                out.push_str(&format!(
                    "<a class=\"mention\" href=\"{}\">{}</a>",
                    esc(&href),
                    esc(&raw)
                ));
                i += rel + raw.len();
            }
            LinkifyKind::Hashtag { raw, tag } => {
                let href = format!(
                    "?view=search&q={}&type=statuses",
                    urlencoding_encode(&format!("#{tag}"))
                );
                out.push_str(&format!(
                    "<a class=\"hashtag\" href=\"{}\">{}</a>",
                    esc(&href),
                    esc(&raw)
                ));
                i += rel + raw.len();
            }
        }
    }
    out
}

#[derive(Clone)]
enum MentionHref {
    Acct { user: String, host: String },
    BskyHandle { handle: String },
    Bare { user: String },
}

#[derive(Clone)]
enum LinkifyKind {
    Url { needs_https: bool },
    Mention { raw: String, href_kind: MentionHref },
    Hashtag { raw: String, tag: String },
}

/// Tighten Mastodon HTML breaks for feed bodies.
///
/// Collapse runs of 3+ `<br>` down to two (paragraph split marker).
fn collapse_html_breaks(html: &str) -> String {
    let mut out = html.to_string();
    for _ in 0..4 {
        let next = lazy_regex_replace_all(r"(?i)(<br\s*/?>\s*){3,}", &out, "<br><br>");
        if next == out {
            break;
        }
        out = next;
    }
    out
}

fn is_blank_html_segment(seg: &str) -> bool {
    let t = lazy_regex_replace_all(r"(?i)<br\s*/?>", seg, " ");
    let t = lazy_regex_replace_all(r"(?i)&nbsp;", &t, " ");
    strip_tags(&t).trim().is_empty()
}

fn is_void_html_tag(name: &str) -> bool {
    matches!(
        name,
        "br" | "hr" | "img" | "input" | "meta" | "source" | "wbr" | "area" | "col" | "embed" | "track"
    )
}

fn html_tag_name(tag: &str) -> String {
    let lower = tag.to_ascii_lowercase();
    let body = if lower.starts_with("</") {
        &lower[2..]
    } else if lower.starts_with('<') {
        &lower[1..]
    } else {
        return String::new();
    };
    body.chars()
        .take_while(|c| c.is_ascii_alphanumeric())
        .collect()
}

fn match_leading_br(s: &str) -> Option<usize> {
    let lower_prefix: String = s.chars().take(12).collect::<String>().to_ascii_lowercase();
    if !lower_prefix.starts_with("<br") {
        return None;
    }
    let bytes = s.as_bytes();
    if bytes.len() < 3 || !s[..3].eq_ignore_ascii_case("<br") {
        return None;
    }
    let mut i = 3usize;
    while i < bytes.len() && bytes[i].is_ascii_whitespace() {
        i += 1;
    }
    if i < bytes.len() && bytes[i] == b'/' {
        i += 1;
    }
    if i >= bytes.len() || bytes[i] != b'>' {
        return None;
    }
    i += 1;
    while i < bytes.len() && bytes[i].is_ascii_whitespace() {
        i += 1;
    }
    Some(i)
}

fn match_leading_double_br(s: &str) -> Option<usize> {
    let mut matched = 0usize;
    let mut rest = s;
    let mut count = 0usize;
    while let Some(n) = match_leading_br(rest) {
        matched += n;
        rest = &rest[n..];
        count += 1;
        if count >= 2 {
            while let Some(n2) = match_leading_br(rest) {
                matched += n2;
                rest = &rest[n2..];
            }
            return Some(matched);
        }
    }
    None
}

/// Split `inner` on double-`<br>` only at nesting depth 0 (not inside `<a>`/`<span>`/…).
fn split_on_top_level_double_br(inner: &str) -> Vec<String> {
    let mut parts: Vec<String> = Vec::new();
    let mut cur = String::new();
    let mut i = 0usize;
    let mut depth: i32 = 0;
    while i < inner.len() {
        if inner.as_bytes()[i] == b'<' {
            if depth == 0 {
                if let Some(n) = match_leading_double_br(&inner[i..]) {
                    let piece = cur.trim();
                    if !piece.is_empty() && !is_blank_html_segment(piece) {
                        parts.push(piece.to_string());
                    }
                    cur.clear();
                    i += n;
                    continue;
                }
            }
            if let Some(end_rel) = inner[i..].find('>') {
                let tag_end = i + end_rel + 1;
                let tag = &inner[i..tag_end];
                let lower = tag.to_ascii_lowercase();
                let name = html_tag_name(tag);
                if lower.starts_with("</") {
                    if !is_void_html_tag(&name) {
                        depth = (depth - 1).max(0);
                    }
                } else {
                    let self_closing = lower.trim_end().ends_with("/>") || is_void_html_tag(&name);
                    if !name.is_empty() && !self_closing {
                        depth += 1;
                    }
                }
                cur.push_str(tag);
                i = tag_end;
                continue;
            }
        }
        let ch = inner[i..].chars().next().unwrap_or('\0');
        cur.push(ch);
        i += ch.len_utf8();
    }
    let piece = cur.trim();
    if !piece.is_empty() && !is_blank_html_segment(piece) {
        parts.push(piece.to_string());
    }
    parts
}

fn rewrite_p_inner_double_breaks(open_p: &str, inner: &str) -> String {
    let parts = split_on_top_level_double_br(inner);
    if parts.len() <= 1 {
        let mut out = String::with_capacity(open_p.len() + inner.len() + 4);
        out.push_str(open_p);
        out.push_str(inner);
        out.push_str("</p>");
        return out;
    }
    let mut out = String::with_capacity(inner.len() + 16);
    for part in parts {
        out.push_str("<p>");
        out.push_str(&part);
        out.push_str("</p>");
    }
    out
}

/// Force VAAK paragraph shape across remote software dialects.
///
/// Mastodon often emits one `<p>` with top-level `<br><br>` for paragraphs.
/// Convert those safe double-breaks into sibling `<p>` tags. Never split inside
/// nested tags (`<a>`, `<span>`, …) or across sibling block boundaries.
fn normalize_feed_paragraphs(html: &str) -> String {
    let mut html = collapse_html_breaks(html.trim());
    html = lazy_regex_replace_all(r"(?i)<p(?:\s[^>]*)?>\s*(?:<br\s*/?>\s*)*</p>", &html, "");

    let mut out = String::with_capacity(html.len() + 16);
    let mut i = 0usize;
    while i < html.len() {
        if html.as_bytes()[i] == b'<' {
            if let Some(end_rel) = html[i..].find('>') {
                let tag_end = i + end_rel + 1;
                let tag = &html[i..tag_end];
                let lower = tag.to_ascii_lowercase();
                if lower.starts_with("<p>") || lower.starts_with("<p ") {
                    let open = tag;
                    let mut j = tag_end;
                    let mut d: i32 = 1;
                    let mut found = None;
                    while j < html.len() {
                        if html.as_bytes()[j] != b'<' {
                            j += html[j..].chars().next().map(|c| c.len_utf8()).unwrap_or(1);
                            continue;
                        }
                        let Some(er) = html[j..].find('>') else {
                            break;
                        };
                        let te = j + er + 1;
                        let t = &html[j..te];
                        let tl = t.to_ascii_lowercase();
                        if tl.starts_with("</p") {
                            d -= 1;
                            if d == 0 {
                                found = Some((tag_end, j, te));
                                break;
                            }
                        } else if tl.starts_with("<p>") || tl.starts_with("<p ") {
                            d += 1;
                        }
                        j = te;
                    }
                    if let Some((inner_start, inner_end, after)) = found {
                        let inner = &html[inner_start..inner_end];
                        out.push_str(&rewrite_p_inner_double_breaks(open, inner));
                        i = after;
                        continue;
                    }
                }
                out.push_str(tag);
                i = tag_end;
                continue;
            }
        }
        let ch = html[i..].chars().next().unwrap_or('\0');
        out.push(ch);
        i += ch.len_utf8();
    }

    if !out.to_ascii_lowercase().contains("<p") {
        let parts = split_on_top_level_double_br(&out);
        if parts.len() > 1 {
            let mut wrapped = String::new();
            for part in parts {
                wrapped.push_str("<p>");
                wrapped.push_str(&part);
                wrapped.push_str("</p>");
            }
            return wrapped;
        }
    }
    out
}

/// Space between paragraph breaks on feed cards.
///
/// The page stylesheet uses the same `0.45em`. Stamping it on every paragraph
/// after the first keeps the gap when that stylesheet is tightened again.
const FEED_PARAGRAPH_GAP: &str = "0.45em";

fn inject_paragraph_gap(tag: &str) -> String {
    let lower = tag.to_ascii_lowercase();
    if lower.contains("margin-top:") {
        return tag.to_string();
    }
    if let Some(rel) = lower.find("style=\"") {
        let insert_at = rel + "style=\"".len();
        let mut s = String::with_capacity(tag.len() + FEED_PARAGRAPH_GAP.len() + 12);
        s.push_str(&tag[..insert_at]);
        s.push_str("margin-top:");
        s.push_str(FEED_PARAGRAPH_GAP);
        s.push(';');
        s.push_str(&tag[insert_at..]);
        return s;
    }
    if let Some(idx) = tag.rfind('>') {
        let mut s = String::with_capacity(tag.len() + FEED_PARAGRAPH_GAP.len() + 24);
        s.push_str(&tag[..idx]);
        s.push_str(" style=\"margin-top:");
        s.push_str(FEED_PARAGRAPH_GAP);
        s.push_str("\">");
        return s;
    }
    tag.to_string()
}

/// Add the feed paragraph gap to every `<p>` after the first.
fn stamp_paragraph_gaps(html: &str) -> String {
    let mut out = String::with_capacity(html.len() + 48);
    let mut i = 0usize;
    let mut seen_p = false;
    while i < html.len() {
        if html.as_bytes()[i] == b'<' {
            if let Some(end_rel) = html[i..].find('>') {
                let tag_end = i + end_rel + 1;
                let tag = &html[i..tag_end];
                let lower = tag.to_ascii_lowercase();
                let name = html_tag_name(tag);
                if !lower.starts_with("</") && name == "p" {
                    if seen_p {
                        out.push_str(&inject_paragraph_gap(tag));
                    } else {
                        out.push_str(tag);
                        seen_p = true;
                    }
                } else {
                    out.push_str(tag);
                }
                i = tag_end;
                continue;
            }
        }
        let ch = html[i..].chars().next().unwrap_or('\0');
        out.push(ch);
        i += ch.len_utf8();
    }
    out
}

fn facet_anchor(href: &str, label_html: &str) -> String {
    format!(
        "<a class=\"ext-link\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">{label_html}</a>",
        esc(href)
    )
}

fn html_escape_min(s: &str) -> String {
    s.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
}

/// Swap shortened Bluesky labels for anchors whose href is the facet URI.
///
/// The label may be `bsky.app/profile/name...` with no scheme. The facet URI
/// is the full `https://` target. A truncated label is never used as the href.
fn apply_bsky_facet_anchors(content: &str, status: &Value) -> String {
    let text = status
        .get("vaak_bsky_text")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let Some(facets) = status.get("vaak_bsky_facets").and_then(|v| v.as_array()) else {
        return content.to_string();
    };
    if text.is_empty() || facets.is_empty() || content.is_empty() {
        return content.to_string();
    }
    let bytes = text.as_bytes();
    let mut reps: Vec<(String, String)> = Vec::new();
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
        let uri = facet.get("features").and_then(|v| v.as_array()).and_then(|features| {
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
        // Bluesky sometimes stores a facet end a few bytes past the text we
        // kept (a trailing ellipsis that did not fit). Clamp a small overshoot
        // so the visible label still links. A range that starts past the text
        // is a different post and stays plain.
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
        let label = &text[start..end];
        if label.len() < 8 || !label.contains('.') || !label.contains('/') {
            continue;
        }
        if content.contains(&format!("href=\"{}\"", esc(uri))) {
            continue;
        }
        reps.push((label.to_string(), uri.to_string()));
    }
    if reps.is_empty() {
        return content.to_string();
    }
    reps.sort_by_key(|(label, _)| std::cmp::Reverse(label.len()));
    replace_labels_outside_anchors(content, &reps)
}

fn replace_labels_outside_anchors(html: &str, reps: &[(String, String)]) -> String {
    let mut out = String::new();
    let mut rest = html;
    while !rest.is_empty() {
        let lower = rest.to_ascii_lowercase();
        let a_rel = lower.find("<a ").or_else(|| lower.find("<a>"));
        if let Some(a_rel) = a_rel {
            if let Some(close_rel) = lower[a_rel..].find("</a>") {
                let close = a_rel + close_rel + "</a>".len();
                out.push_str(&replace_labels_plain(&rest[..a_rel], reps));
                out.push_str(&rest[a_rel..close]);
                rest = &rest[close..];
                continue;
            }
        }
        out.push_str(&replace_labels_plain(rest, reps));
        break;
    }
    out
}

fn replace_labels_plain(text: &str, reps: &[(String, String)]) -> String {
    let mut out = String::new();
    let mut i = 0usize;
    while i < text.len() {
        let mut best: Option<(usize, usize, String, String)> = None;
        for (label, href) in reps {
            let mut consider = |start: usize, matched: &str, label_html: String| {
                let end = start + matched.len();
                let replace = match &best {
                    Some((prev, _, _, _)) => start < *prev,
                    None => true,
                };
                if replace {
                    best = Some((start, end, href.clone(), label_html));
                }
            };
            if let Some(p) = text[i..].find(label) {
                consider(i + p, label, esc(label));
            }
            let escaped = html_escape_min(label);
            if escaped != *label {
                if let Some(p) = text[i..].find(&escaped) {
                    let html = escaped.clone();
                    consider(i + p, &escaped, html);
                }
            }
        }
        let Some((start, end, href, label_html)) = best else {
            out.push_str(&text[i..]);
            break;
        };
        out.push_str(&text[i..start]);
        out.push_str(&facet_anchor(&href, &label_html));
        i = end;
    }
    out
}

/// Prepare Mastodon/AP content HTML for lean feed paint: normalize paragraphs,
/// rewrite mention/hashtag/ext anchors in-app, and linkify bare URLs.
/// Swap known `:shortcode:` text for custom-emoji images in text nodes only,
/// so attribute values (alt/title/href) are never rewritten.
fn emoji_text_nodes(html: &str, map: &std::collections::HashMap<String, String>) -> String {
    if map.is_empty() || !html.contains(':') {
        return html.to_string();
    }
    let mut out = String::with_capacity(html.len() + 128);
    let mut rest = html;
    while !rest.is_empty() {
        let Some(start) = rest.find('<') else {
            out.push_str(&crate::library::body::emojis(rest, map, false));
            break;
        };
        out.push_str(&crate::library::body::emojis(&rest[..start], map, false));
        let Some(end_rel) = rest[start..].find('>') else {
            out.push_str(&rest[start..]);
            break;
        };
        out.push_str(&rest[start..start + end_rel + 1]);
        rest = &rest[start + end_rel + 1..];
    }
    out
}

fn prepare_feed_body_html(html: &str, from: &str) -> String {
    let collapsed = normalize_feed_paragraphs(html);
    let mut out = String::with_capacity(collapsed.len() + 64);
    let mut rest = collapsed.as_str();
    let mut in_anchor = false;
    while !rest.is_empty() {
        if let Some(start) = rest.find('<') {
            if start > 0 {
                let text = &rest[..start];
                if in_anchor {
                    out.push_str(text);
                } else {
                    out.push_str(&linkify_text_segment(text, from));
                }
            }
            if let Some(end_rel) = rest[start..].find('>') {
                let tag_end = start + end_rel + 1;
                let tag = &rest[start..tag_end];
                let lower = tag.to_ascii_lowercase();
                if lower.starts_with("<a ") || lower.starts_with("<a>") {
                    out.push_str(&rewrite_anchor_open(tag, from));
                    in_anchor = true;
                } else if lower.starts_with("</a") {
                    out.push_str("</a>");
                    in_anchor = false;
                } else {
                    out.push_str(tag);
                }
                rest = &rest[tag_end..];
            } else {
                if in_anchor {
                    out.push_str(rest);
                } else {
                    out.push_str(&linkify_text_segment(rest, from));
                }
                break;
            }
        } else {
            if in_anchor {
                out.push_str(rest);
            } else {
                out.push_str(&linkify_text_segment(rest, from));
            }
            break;
        }
    }
    stamp_paragraph_gaps(&out)
}

fn youtube_id_ok(id: &str) -> bool {
    let id = id.trim_end_matches(|c: char| !(c.is_ascii_alphanumeric() || c == '_' || c == '-'));
    id.len() >= 6
        && id.len() <= 20
        && id
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '-')
}

/// Extract a YouTube video id from watch / youtu.be / shorts / embed URLs.
fn youtube_id_from_url(url: &str) -> Option<String> {
    let url = url.trim();
    if url.is_empty() {
        return None;
    }
    let lower = url.to_ascii_lowercase();
    if let Some(pos) = lower.find("youtu.be/") {
        let rest = &url[pos + "youtu.be/".len()..];
        let id = rest.split(['?', '#', '/']).next().unwrap_or("");
        if youtube_id_ok(id) {
            return Some(id.to_string());
        }
    }
    if let Some(pos) = lower.find("youtube.com/shorts/") {
        let rest = &url[pos + "youtube.com/shorts/".len()..];
        let id = rest.split(['?', '#', '/']).next().unwrap_or("");
        if youtube_id_ok(id) {
            return Some(id.to_string());
        }
    }
    if let Some(pos) = lower
        .find("youtube.com/embed/")
        .or_else(|| lower.find("youtube-nocookie.com/embed/"))
    {
        let marker_len = if lower[pos..].starts_with("youtube-nocookie.com/embed/") {
            "youtube-nocookie.com/embed/".len()
        } else {
            "youtube.com/embed/".len()
        };
        let rest = &url[pos + marker_len..];
        let id = rest.split(['?', '#', '/']).next().unwrap_or("");
        if youtube_id_ok(id) {
            return Some(id.to_string());
        }
    }
    if lower.contains("youtube.com/watch") {
        if let Some(vpos) = lower.find("v=") {
            let rest = &url[vpos + 2..];
            let id = rest.split(['&', '#', '/', '?']).next().unwrap_or("");
            if youtube_id_ok(id) {
                return Some(id.to_string());
            }
        }
    }
    None
}

fn first_https_urls_from_text(text_or_html: &str) -> Vec<String> {
    let plain = strip_tags(text_or_html)
        .replace("&amp;", "&")
        .replace("&quot;", "\"")
        .replace("&#39;", "'");
    let mut out = Vec::new();
    let bytes = plain.as_str();
    let mut search_from = 0usize;
    while let Some(rel) = bytes[search_from..].find("https://") {
        let start = search_from + rel;
        let tail = &bytes[start..];
        let end_rel = tail
            .find(|c: char| c.is_whitespace() || "<>\"'".contains(c))
            .unwrap_or(tail.len());
        let mut url = tail[..end_rel].trim_end_matches(|c: char| ".,);]!?'\"".contains(c));
        if let Some(second) = url[8..].find("https://") {
            url = &url[..8 + second];
        }
        url = url.trim_end_matches(|c: char| ".,);]!?'\"/".contains(c));
        if url.starts_with("https://") && !out.iter().any(|u| u == url) {
            out.push(url.to_string());
        }
        search_from = start + end_rel.max(1);
        if search_from >= bytes.len() {
            break;
        }
    }
    out
}

fn youtube_watch_url(id: &str) -> String {
    format!("https://www.youtube.com/watch?v={id}")
}

fn youtube_thumb_url(id: &str) -> String {
    format!("https://i.ytimg.com/vi/{id}/hqdefault.jpg")
}

/// Resolve YouTube preview data from status.card and/or body URLs.
fn youtube_preview_from_status(st: &Value) -> Option<(String, String, String, String)> {
    let card = st.get("card").filter(|v| v.is_object());
    if let Some(card) = card {
        let curl = card.get("url").and_then(|v| v.as_str()).unwrap_or("");
        if let Some(id) = youtube_id_from_url(curl) {
            let title = card
                .get("title")
                .and_then(|v| v.as_str())
                .unwrap_or("")
                .trim();
            let image = card
                .get("image")
                .and_then(|v| v.as_str())
                .filter(|s| s.starts_with("https://"))
                .unwrap_or("")
                .to_string();
            let title = if title.is_empty() {
                "YouTube video".to_string()
            } else {
                title.to_string()
            };
            let image = if image.is_empty() {
                youtube_thumb_url(&id)
            } else {
                image
            };
            return Some((id.clone(), youtube_watch_url(&id), title, image));
        }
    }
    let content = st.get("content").and_then(|v| v.as_str()).unwrap_or("");
    for url in first_https_urls_from_text(content) {
        if let Some(hit) = youtube_hit(&url) {
            return Some(hit);
        }
    }
    // Facet hrefs survive in content HTML (`<a href="https://youtu.be/...">`)
    // after strip_tags drops them. A shortened label has no https:// at all;
    // the facet URI is the only complete target.
    if let Some(hit) = youtube_from_hrefs(content) {
        return Some(hit);
    }
    if let Some(hit) = youtube_from_facets(st) {
        return Some(hit);
    }
    None
}

fn youtube_hit(url: &str) -> Option<(String, String, String, String)> {
    if url.contains("...") || url.contains('…') {
        return None;
    }
    let id = youtube_id_from_url(url)?;
    Some((
        id.clone(),
        youtube_watch_url(&id),
        "YouTube video".to_string(),
        youtube_thumb_url(&id),
    ))
}

fn youtube_from_hrefs(html: &str) -> Option<(String, String, String, String)> {
    let lower = html.to_ascii_lowercase();
    let mut search = 0usize;
    while let Some(rel) = lower[search..].find("href=") {
        let start = search + rel + "href=".len();
        let quote = html.as_bytes().get(start).copied().unwrap_or(0);
        if quote != b'"' && quote != b'\'' {
            search = start.max(search + 1);
            continue;
        }
        let val_start = start + 1;
        if val_start > html.len() {
            break;
        }
        let rest = &html[val_start..];
        let end_rel = rest.find(quote as char).unwrap_or(rest.len());
        let url = rest[..end_rel].replace("&amp;", "&");
        if let Some(hit) = youtube_hit(&url) {
            return Some(hit);
        }
        search = val_start + end_rel;
        if search >= html.len() {
            break;
        }
    }
    None
}

fn youtube_from_facets(st: &Value) -> Option<(String, String, String, String)> {
    let facets = st.get("vaak_bsky_facets").and_then(|v| v.as_array())?;
    for facet in facets {
        let uri = facet.get("features").and_then(|v| v.as_array()).and_then(|features| {
            features.iter().find_map(|feature| {
                let kind = feature.get("$type").and_then(|v| v.as_str()).unwrap_or("");
                if kind.ends_with("#link") {
                    feature.get("uri").and_then(|v| v.as_str())
                } else {
                    None
                }
            })
        });
        if let Some(uri) = uri {
            if let Some(hit) = youtube_hit(uri) {
                return Some(hit);
            }
        }
    }
    None
}

/// Full-width 16:9 click-to-play YouTube card (PHP `ap_link_preview_html` parity + wide layout).
fn paint_youtube_link_card(id: &str, url: &str, title: &str, image: &str) -> String {
    let title = if title.trim().is_empty() {
        "YouTube video"
    } else {
        title.trim()
    };
    let image = if image.starts_with("https://") {
        image
    } else {
        // fallback path constructed by caller usually; keep safe
        return String::new();
    };
    format!(
        "<div class=\"link-card youtube-link-card youtube-link-card--wide\" data-youtube-id=\"{id}\" data-youtube-url=\"{url}\">\
         <button type=\"button\" class=\"youtube-link-card__play\" data-youtube-play aria-label=\"Play YouTube video\">\
         <img src=\"{img}\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\">\
         <span class=\"youtube-link-card__play-icon\" aria-hidden=\"true\">▶</span></button>\
         <div class=\"link-card__body\">\
         <div class=\"link-card__provider\">YouTube</div>\
         <div class=\"link-card__title\">{title}</div>\
         <a class=\"youtube-link-card__open\" href=\"{url}\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">Open on YouTube</a>\
         </div></div>",
        id = esc(id),
        url = esc(url),
        img = esc(image),
        title = esc(title),
    )
}

fn paint_link_card_html(card: &Value) -> String {
    let url = card
        .get("url")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    if !url.starts_with("https://") && !url.starts_with("http://") {
        return String::new();
    }
    if let Some(id) = youtube_id_from_url(url) {
        let title = card.get("title").and_then(|v| v.as_str()).unwrap_or("");
        let image = card
            .get("image")
            .and_then(|v| v.as_str())
            .filter(|s| s.starts_with("https://"))
            .map(|s| s.to_string())
            .unwrap_or_else(|| youtube_thumb_url(&id));
        return paint_youtube_link_card(&id, &youtube_watch_url(&id), title, &image);
    }
    let title = card.get("title").and_then(|v| v.as_str()).unwrap_or("").trim();
    let desc = card
        .get("description")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let provider = card
        .get("provider_name")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let image = card
        .get("image")
        .and_then(|v| v.as_str())
        .filter(|s| s.starts_with("https://"))
        .unwrap_or("");
    let desc_html = if desc.is_empty() {
        String::new()
    } else {
        format!("<div class=\"link-card__desc\">{}</div>", esc(desc))
    };
    let prov_html = if provider.is_empty() {
        String::new()
    } else {
        format!("<div class=\"link-card__provider\">{}</div>", esc(provider))
    };
    let img_html = if image.is_empty() {
        String::new()
    } else {
        format!(
            "<div class=\"link-card__media\"><img src=\"{}\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\"></div>",
            esc(image)
        )
    };
    let title_html = if title.is_empty() {
        esc(url)
    } else {
        esc(title)
    };
    format!(
        "<a class=\"link-card\" href=\"{url}\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">{img}<div class=\"link-card__body\">{prov}<div class=\"link-card__title\">{title}</div>{desc}</div></a>",
        url = esc(url),
        img = img_html,
        prov = prov_html,
        title = title_html,
        desc = desc_html
    )
}

fn paint_collection_card(card: &Value) -> String {
    let kind = card
        .get("vaak_collection_kind")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    if kind.is_empty() {
        return String::new();
    }
    let title = card.get("title").and_then(|v| v.as_str()).unwrap_or("Collection");
    let desc = card.get("description").and_then(|v| v.as_str()).unwrap_or("");
    let provider = card.get("provider_name").and_then(|v| v.as_str()).unwrap_or("VAAK collection");
    format!(
        "<div class=\"link-card bsky-collection-card\" role=\"group\"><div class=\"link-card__body\"><div class=\"link-card__provider\">{}</div><div class=\"link-card__title\">{}</div><div class=\"link-card__desc\">{}</div></div></div>",
        esc(provider), esc(title), esc(desc)
    )
}

fn status_has_media(st: &Value) -> bool {
    st.get("media_attachments")
        .and_then(|v| v.as_array())
        .map(|a| !a.is_empty())
        .unwrap_or(false)
}

fn quote_url_for_dedupe(st: &Value) -> String {
    if let Some(q) = st
        .get("quote")
        .filter(|v| v.is_object())
        .or_else(|| st.get("vaak_quote_preview").filter(|v| v.is_object()))
    {
        if let Some(qs) = q.get("quoted_status").filter(|v| v.is_object()) {
            let displayed = crate::quote_media::displayed_quoted_status(qs);
            let u = displayed
                .get("url")
                .and_then(|v| v.as_str())
                .or_else(|| displayed.get("uri").and_then(|v| v.as_str()))
                .unwrap_or("");
            if !u.is_empty() {
                return u.to_string();
            }
        }
        for key in ["url", "uri", "quote_url"] {
            if let Some(u) = q.get(key).and_then(|v| v.as_str()).filter(|s| !s.is_empty()) {
                return u.to_string();
            }
        }
    }
    String::new()
}

/// Normalize Mastodon/Wafrn quote envelopes to the actual quoted status.
///
/// Different ActivityPub servers expose the nested object as either
/// `quote.quoted_status`, `quote.status`, or directly as `quote`.  PHP's
/// entity layer unwraps these before painting; keeping the same rule here
/// prevents blank quote cards and preserves attachment media when a server
/// puts it on the outer envelope.
fn quote_preview_status<'a>(quote: &'a Value) -> &'a Value {
    quote
        .get("quoted_status")
        .filter(|v| v.is_object())
        .or_else(|| quote.get("status").filter(|v| v.is_object()))
        .unwrap_or(quote)
}

fn normalized_quote_preview(quote: &Value) -> Value {
    let mut nested = crate::quote_media::displayed_quoted_status(quote_preview_status(quote));
    // Some Wafrn/Mastodon bridges keep attachment previews on the envelope,
    // not on quoted_status.  PHP merges those before entity serialization;
    // do the same so quote media is not silently lost in Axum cards.
    let nested_empty = nested
        .get("media_attachments")
        .and_then(|v| v.as_array())
        .map(|a| a.is_empty())
        .unwrap_or(true);
    if nested_empty {
        if let Some(media) = quote.get("media_attachments").filter(|v| v.is_array()) {
            if !media.as_array().map(|a| a.is_empty()).unwrap_or(true) {
                nested["media_attachments"] = media.clone();
            }
        }
    }
    nested
}

/// A quoted status the painter can show: it names an author or carries a
/// body or media. State-only envelopes (`{"state":"pending","quoted_status":null}`
/// from PHP's `ap_masto_quote_entity` when the target is not cached) and
/// alias-only stubs are not, and used to paint as an empty "?" / "@?" card.
fn quote_status_paintable(q: &Value) -> bool {
    let account = q.get("account").filter(|v| v.is_object());
    let named = account.is_some_and(|a| {
        ["acct", "display_name", "username"].iter().any(|key| {
            a.get(*key)
                .and_then(Value::as_str)
                .map(|v| v.trim().trim_start_matches('@'))
                .is_some_and(|v| !v.is_empty() && v != "?")
        })
    });
    let body = q
        .get("content")
        .and_then(Value::as_str)
        .is_some_and(|c| !strip_tags(c).trim().is_empty());
    let media = q
        .get("media_attachments")
        .and_then(Value::as_array)
        .is_some_and(|a| !a.is_empty());
    named || body || media
}

/// Best known URL of an unresolved quote target: the status `quote_url` PHP
/// sets beside a pending envelope, then whatever the envelope still names.
fn unresolved_quote_url(status: &Value, quote: &Value) -> String {
    let https = |v: Option<&Value>| {
        v.and_then(Value::as_str)
            .map(str::trim)
            .filter(|u| u.starts_with("https://"))
            .map(str::to_string)
    };
    let nested = quote.get("quoted_status").filter(|v| v.is_object());
    https(status.get("quote_url"))
        .or_else(|| https(quote.get("quoted_status_id")))
        .or_else(|| nested.and_then(|q| https(q.get("vaak_quote_requested_uri"))))
        .or_else(|| nested.and_then(|q| https(q.get("uri"))))
        .or_else(|| nested.and_then(|q| https(q.get("url"))))
        .or_else(|| https(quote.get("url")))
        .or_else(|| https(quote.get("uri")))
        .or_else(|| https(status.get("vaak_quote_preview").and_then(|p| p.get("url"))))
        .unwrap_or_default()
}

/// A remote account flagged `bot` (its actor document is a Service or
/// Application) gets the same 🤖 local automated accounts show. Local names
/// already carry it in `display_name`, and RSS feed accounts are bots by
/// construction, so neither gets a second badge.
fn remote_bot_badge_due(account: &Value, display: &str) -> bool {
    account.get("bot").and_then(Value::as_bool).unwrap_or(false)
        && !display.contains('🤖')
        && !account.get("id").and_then(Value::as_str).unwrap_or("").starts_with("rss-feed:")
}

/// Target URL of a quote this card would paint as pending ("not cached
/// yet"), or None when the card has no quote or its quoted post is cached.
/// Only the `quote` envelope counts: a summary preview alone still means the
/// target itself was never fetched, which is what Home warms.
pub(crate) fn unresolved_quote_target(status: &Value) -> Option<String> {
    let q_raw = status.get("quote").filter(|v| v.is_object())?;
    // Rejected, revoked, deleted or unauthorized quotes are final: fetching
    // the target again cannot make them paintable.
    let state = q_raw.get("state").and_then(Value::as_str).unwrap_or("");
    if !matches!(state, "" | "pending" | "accepted") {
        return None;
    }
    // A text-only quote summary paints, but it is not the cached post: it
    // lacks the author's avatar and media, so it still needs a warm.
    let summary_only = q_raw
        .get("quoted_status")
        .and_then(|q| q.get("source"))
        .and_then(Value::as_str)
        == Some("quote-summary");
    if !summary_only && quote_status_paintable(&normalized_quote_preview(q_raw)) {
        return None;
    }
    let url = unresolved_quote_url(status, q_raw);
    (!url.is_empty()).then_some(url)
}

/// `data-href` (and link role) for a painted quote card: the same target its
/// timestamp opens. Fediverse, local and Bluesky posts open the in-app thread;
/// Nostr notes have no in-app thread view, so they open njump in a new tab.
fn quote_open_attrs(quoted: &Value, from: &str) -> String {
    let from_q = if from.is_empty() { "mentions" } else { from };
    let nostr = quoted
        .get("url")
        .and_then(Value::as_str)
        .filter(|u| u.starts_with("https://") && crate::nostr::render::is_nostr_status(quoted));
    let (href, external) = if let Some(open) = nostr {
        (open.to_string(), true)
    } else {
        let uri = resolvable_status_uri(quoted);
        if uri.is_empty() {
            return String::new();
        }
        (crate::library::actions::in_app_status_href(&status_open_ref(quoted, &uri), from_q), false)
    };
    if href.is_empty() || href == "#" {
        return String::new();
    }
    format!(
        " data-href=\"{}\"{} role=\"link\" tabindex=\"0\" aria-label=\"Open quoted post\"",
        esc(&href),
        if external { " data-quote-external=\"1\"" } else { "" }
    )
}

/// Nested quote inside a timeline card. A resolved quote paints as a lean
/// embed; an unresolved one paints PHP's pending/unavailable quote chrome
/// (`admin_render_masto_status_card`) instead of an anonymous empty card.
fn paint_nested_quote(status: &Value, q_raw: &Value, from: &str, viewer_actor: &str) -> String {
    // The whole card opens the quoted post's thread (vaak-03.js). Inner
    // links, media and buttons keep their own behavior there.
    let wrap_for = |quoted: &Value, inner: String| {
        let open = quote_open_attrs(quoted, from);
        format!(
            "<div class=\"quote-block{}\"{open} style=\"margin-top:.55rem;background:transparent;border:0;padding:0;border-radius:0;color:inherit\">{inner}</div>",
            if open.is_empty() { "" } else { " quote-block--openable" }
        )
    };
    let q = normalized_quote_preview(q_raw);
    if quote_status_paintable(&q) {
        return wrap_for(&q, paint_lean_embed_from(&q, false, from, viewer_actor, false));
    }
    // `quote` wins over `vaak_quote_preview`, so a pending envelope used to
    // hide a usable preview. Fall back to it before giving up.
    if let Some(preview) = status.get("vaak_quote_preview").filter(|v| v.is_object() && *v != q_raw) {
        let p = normalized_quote_preview(preview);
        if quote_status_paintable(&p) {
            return wrap_for(&p, paint_lean_embed_from(&p, false, from, viewer_actor, false));
        }
        let text = preview.get("text").and_then(Value::as_str).unwrap_or("").trim();
        if !text.is_empty() {
            // Summary snippet only: paint it as the quoted author's card
            // (PHP builds the same status from vaak_quote_preview).
            let field = |key: &str| preview.get(key).and_then(Value::as_str).unwrap_or("").trim().to_string();
            let url = {
                let own = field("url");
                if own.starts_with("https://") { own } else { unresolved_quote_url(status, q_raw) }
            };
            let display = {
                let d = field("display");
                if d.is_empty() { field("display_name") } else { d }
            };
            let mut account = serde_json::json!({
                "acct": field("acct").trim_start_matches('@'),
                "display_name": display,
            });
            let avatar = field("avatar");
            if avatar.starts_with("https://") {
                account["avatar"] = Value::String(avatar.clone());
                account["avatar_static"] = Value::String(avatar);
            }
            let synthetic = serde_json::json!({
                "uri": url,
                "url": url,
                "content": format!("<p>{}</p>", esc(text)),
                "created_at": field("created_at"),
                "account": account,
                "media_attachments": [],
            });
            return wrap_for(&synthetic, paint_lean_embed_from(&synthetic, false, from, viewer_actor, false));
        }
    }
    let url = unresolved_quote_url(status, q_raw);
    let state = q_raw.get("state").and_then(Value::as_str).unwrap_or("");
    let gone = matches!(state, "deleted" | "rejected" | "revoked" | "unauthorized");
    let mut html = if url.is_empty() || gone {
        String::from("<div class=\"quote-block quote-block--unresolved\" style=\"margin-top:.55rem\">")
    } else {
        format!(
            "<div class=\"quote-block quote-block--unresolved quote-block--openable\" data-href=\"{}\" role=\"link\" tabindex=\"0\" aria-label=\"Open quoted post\" style=\"margin-top:.55rem\">",
            esc(&crate::library::actions::in_app_status_href(&url, from))
        )
    };
    if url.is_empty() || gone {
        html.push_str("<div class=\"meta\" style=\"margin-top:.3rem\">Quoted post unavailable</div>");
        if !url.is_empty() {
            html.push_str(&format!(
                "<div class=\"meta\" style=\"margin-top:.35rem\"><a href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">Open original</a></div>",
                esc(&url)
            ));
        }
    } else {
        // The status view may fetch the target (detail quote hydration);
        // timelines stay cache-only.
        html.push_str(&format!(
            "<div class=\"meta\" style=\"margin-top:.35rem\"><a href=\"{}\">Quoted post (not cached yet) — open</a> · <a href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">Open original</a></div>",
            esc(&crate::library::actions::in_app_status_href(&url, from)),
            esc(&url)
        ));
    }
    html.push_str("</div>");
    html
}

fn paint_status_link_card(st: &Value) -> String {
    if status_has_media(st) {
        return String::new();
    }
    let painted_quote = quote_url_for_dedupe(st);
    let has_structured_quote = st.get("quote").filter(|v| v.is_object()).is_some()
        || st.get("vaak_quote_preview").filter(|v| v.is_object()).is_some();
    if let Some(card) = st.get("card").filter(|v| v.is_object()) {
        if card.get("vaak_collection_kind").is_some() {
            return paint_collection_card(card);
        }
        let card_url = card.get("url").and_then(|v| v.as_str()).unwrap_or("");
        let suppress_status_card = (has_structured_quote && looks_like_status_url(card_url))
            || (!painted_quote.is_empty()
                && (urls_loosely_equivalent(card_url, &painted_quote)
                    // Bridgy/AppView may expose a different permalink for the
                    // same quoted status. Once a structured quote owns a status
                    // URL, do not paint a second generic status card beneath it.
                    || looks_like_status_url(card_url)));
        if !card_url.is_empty() && suppress_status_card
        {
            // Fall through — body may still have a YouTube URL to preview.
        } else {
            let painted = paint_link_card_html(card);
            if !painted.is_empty() {
                return painted;
            }
        }
    }
    // Hydrate often leaves card=null; PHP looked up link_preview_cards at paint.
    // Synthesize a usable YouTube click-to-play card from the body URL.
    if let Some((id, url, title, image)) = youtube_preview_from_status(st) {
        if !painted_quote.is_empty() && urls_loosely_equivalent(&url, &painted_quote) {
            return String::new();
        }
        return paint_youtube_link_card(&id, &url, &title, &image);
    }
    String::new()
}

/// Immutable compiled patterns shared by the lean card painter. Only patterns
/// are retained; each call still evaluates its current input.
fn literal_regex(pattern: &'static str) -> Option<&'static regex::Regex> {
    static PATTERNS: std::sync::OnceLock<std::collections::HashMap<&'static str, regex::Regex>> = std::sync::OnceLock::new();
    PATTERNS.get_or_init(|| {
        [
            r"(?i)^https://[^/]+/(?:users/[^/]+|@[^/]+)/(?:statuses|posts)/",
            r"(?i)^https://bsky\.app/profile/[^/]+/post/",
            r"(?i)^https://[^/]+/ap/(?:users|actors?)/[^/]+/statuses/",
            r"(?i)^https://[^/]+/@[^/]+/\d+",
            r"(?i)(<br\s*/?>\s*){3,}",
            r"(?i)<br\s*/?>",
            r"(?i)&nbsp;",
            r"(?i)<p(?:\s[^>]*)?>\s*(?:<br\s*/?>\s*)*</p>",
        ].into_iter().filter_map(|p| regex::Regex::new(p).ok().map(|r| (p,r))).collect()
    }).get(pattern)
}

#[cfg(test)]
thread_local! { static LEGACY_LITERAL_REGEX: std::cell::Cell<bool> = const { std::cell::Cell::new(false) }; }

fn lazy_regex_is_match(pattern: &'static str, hay: &str) -> bool {
    #[cfg(test)]
    if LEGACY_LITERAL_REGEX.with(|v| v.get()) { return regex::Regex::new(pattern).map(|re|re.is_match(hay)).unwrap_or(false); }
    literal_regex(pattern).map(|re| re.is_match(hay)).unwrap_or_else(||regex::Regex::new(pattern).map(|re|re.is_match(hay)).unwrap_or(false))
}

fn lazy_regex_replace_all(pattern: &'static str, hay: &str, rep: &str) -> String {
    #[cfg(test)]
    if LEGACY_LITERAL_REGEX.with(|v| v.get()) { return regex::Regex::new(pattern).map(|re|re.replace_all(hay,rep).into_owned()).unwrap_or_else(|_|hay.to_string()); }
    literal_regex(pattern).map(|re| re.replace_all(hay, rep).into_owned()).unwrap_or_else(||regex::Regex::new(pattern).map(|re|re.replace_all(hay,rep).into_owned()).unwrap_or_else(|_|hay.to_string()))
}

fn relative_time(created_at: &str) -> String {
    let Ok(dt) = DateTime::parse_from_rfc3339(created_at) else {
        return String::new();
    };
    let now = Utc::now();
    let secs = (now - dt.with_timezone(&Utc)).num_seconds().max(0);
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

fn is_bsky(st: &Value, acct: &str, uri: &str) -> bool {
    let source = st.get("source").and_then(|v| v.as_str()).unwrap_or("");
    if source == "bluesky" || st.get("bsky_post").is_some() {
        return true;
    }
    if uri.starts_with("at://") || uri.contains("bsky.app/") {
        return true;
    }
    let sid = st.get("id").and_then(|v| v.as_str()).unwrap_or("");
    if sid.starts_with("bsky:") {
        return true;
    }
    acct.to_ascii_lowercase().ends_with("@bsky.app")
}

fn is_rss(st: &Value) -> bool {
    if st.get("vaak_rss_item_id").and_then(|v| v.as_i64()).unwrap_or(0) > 0 {
        return true;
    }
    let source = st.get("source").and_then(|v| v.as_str()).unwrap_or("");
    if source == "rss" {
        return true;
    }
    let sid = st.get("id").and_then(|v| v.as_str()).unwrap_or("");
    sid.starts_with("rss:")
}

fn is_local_uri(uri: &str) -> bool {
    uri.trim()
        .to_ascii_lowercase()
        .starts_with("https://mkultra.monster/")
}

fn json_flag(st: &Value, key: &str) -> bool {
    match st.get(key) {
        Some(Value::Bool(b)) => *b,
        Some(Value::Number(n)) => n.as_i64().unwrap_or(0) != 0,
        Some(Value::String(s)) => matches!(s.as_str(), "1" | "true" | "True" | "yes"),
        _ => false,
    }
}

fn json_count(st: &Value, key: &str) -> i64 {
    st.get(key)
        .and_then(|v| v.as_i64())
        .or_else(|| {
            st.get(key)
                .and_then(|v| v.as_u64())
                .map(|u| u as i64)
        })
        .or_else(|| {
            st.get(key)
                .and_then(|v| v.as_f64())
                .map(|f| f as i64)
        })
        .or_else(|| {
            st.get(key)
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse().ok())
        })
        .unwrap_or(0)
        .max(0)
}

/// PHP `admin_format_compact_count` parity.
fn format_compact_count(n: i64) -> String {
    crate::library::actions::compact_count(n)
}

/// " (1.2K)" for an aria-label, empty for 0.
fn count_suffix(n: i64) -> String {
    let label = format_compact_count(n);
    if label.is_empty() { String::new() } else { format!(" ({label})") }
}

fn action_count_html(n: i64) -> String {
    let label = format_compact_count(n);
    if label.is_empty() {
        String::new()
    } else {
        format!("<span class=\"action-count\" aria-hidden=\"true\">{}</span>", esc(&label))
    }
}

fn reply_cw_query(spoiler: &str, sensitive: bool) -> String {
    let spoiler = spoiler.trim();
    if spoiler.is_empty() && !sensitive {
        return String::new();
    }
    let mut q = String::new();
    if !spoiler.is_empty() {
        let clipped: String = spoiler.chars().take(500).collect();
        q.push_str(&format!("&cw={}", urlencoding_encode(&clipped)));
    }
    if sensitive || !spoiler.is_empty() {
        q.push_str("&sensitive=1");
    }
    q
}

fn resolvable_status_uri(status: &Value) -> String {
    let raw = status
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| status.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    let trimmed = raw.trim();
    let stripped = crate::library::actions::strip_announce_fragment(trimmed);
    let base = if stripped.len() != trimmed.len() { stripped } else { trimmed };
    base.trim_end_matches('/').to_string()
}

/// Status-view id for Open, timestamps, and Copy link.
/// Boost fragments are already gone. Bluesky at:// ids become the DID web URL.
fn status_open_ref(status: &Value, uri: &str) -> String {
    if uri.starts_with("at://") || uri.starts_with("bsky:") {
        let converted = bsky_https_object_ref(status, uri);
        if converted.starts_with("https://") && converted != "https://bsky.app/" {
            return converted.trim_end_matches('/').to_string();
        }
    }
    uri.to_string()
}

fn bsky_https_object_ref(st: &Value, uri: &str) -> String {
    let url = st.get("url").and_then(|v| v.as_str()).unwrap_or("").trim();
    if url.starts_with("https://bsky.app/") {
        return url.trim_end_matches('/').to_string();
    }
    if uri.starts_with("https://bsky.app/") {
        return uri.trim_end_matches('/').to_string();
    }
    if let Some(rest) = uri.strip_prefix("at://") {
        let parts: Vec<&str> = rest.split('/').collect();
        // at://did:plc:…/app.bsky.feed.post/rkey
        if parts.len() >= 3 {
            let actor = parts[0];
            let rkey = parts[parts.len() - 1];
            if !actor.is_empty() && !rkey.is_empty() {
                return format!("https://bsky.app/profile/{actor}/post/{rkey}");
            }
        }
    }
    uri.trim_end_matches('/').to_string()
}

/// AT post URI for Bluesky actions.
///
/// Mention rows usually store the public `https://bsky.app/...` permalink on
/// `uri` and keep `at://` on `vaak_bsky_uri` (the mentions.activity_id). DID
/// web URLs convert locally. Handle web URLs stay unresolved here; the boost
/// button still paints with `data-object-ref` and the click handler resolves
/// the record.
fn bsky_at_uri(st: &Value, uri: &str) -> String {
    fn post_at(raw: &str) -> Option<String> {
        let s = raw.trim().trim_end_matches('/');
        if s.is_empty() {
            return None;
        }
        if s.starts_with("at://") && s.contains("/app.bsky.feed.post/") {
            let cut = s.split(['?', '#']).next().unwrap_or(s);
            return Some(cut.to_string());
        }
        let web = s.strip_prefix("https://bsky.app/profile/")?;
        let mut parts = web.split('/');
        let actor = parts.next().unwrap_or("");
        let kind = parts.next().unwrap_or("");
        let rkey = parts.next().unwrap_or("");
        if kind != "post" || !actor.starts_with("did:") || rkey.is_empty() {
            return None;
        }
        let rkey = rkey.split(['?', '#']).next().unwrap_or(rkey);
        Some(format!("at://{actor}/app.bsky.feed.post/{rkey}"))
    }
    let extra = [
        st.get("vaak_bsky_uri").and_then(|v| v.as_str()),
        st.get("bsky_uri").and_then(|v| v.as_str()),
        st.get("uri").and_then(|v| v.as_str()),
        st.get("url").and_then(|v| v.as_str()),
    ];
    if let Some(at) = post_at(uri) {
        return at;
    }
    for candidate in extra.into_iter().flatten() {
        if let Some(at) = post_at(candidate) {
            return at;
        }
    }
    String::new()
}

/// Render reply context even when the parent was not included in the current
/// timeline page.  The API still carries the canonical parent URL in
/// `vaak_in_reply_to_url`; relying only on `in_reply_to_id` made those posts
/// look like standalone posts in the native Rust timeline.
fn paint_reply_context(status: &Value, from: &str) -> String {
    if status.get("vaak_ask").is_some() {
        return String::new();
    }
    let mut parent = status
        .get("vaak_in_reply_to_url")
        .and_then(|v| v.as_str())
        .or_else(|| status.get("in_reply_to").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim_end_matches('/')
        .to_string();
    if parent.is_empty() {
        if let Some(candidate) = status.get("in_reply_to_id").and_then(|v| v.as_str()) {
            let candidate = candidate.trim().trim_end_matches('/');
            if candidate.starts_with("https://") || candidate.starts_with("at://") {
                parent = candidate.to_string();
            }
        }
    }
    if parent.starts_with("at://") {
        let parts: Vec<&str> = parent[5..].split('/').collect();
        if parts.len() >= 3 && !parts[0].is_empty() && !parts[2].is_empty() {
            parent = format!(
                "https://bsky.app/profile/{}/post/{}",
                parts[0], parts[2]
            );
        }
    }
    if !parent.starts_with("https://") {
        return String::new();
    }
    // Nostr notes have no in-app status view; open the parent on njump.
    if parent.starts_with("https://njump.me/") {
        return format!(
            "<div class=\"meta reply-context\" style=\"margin:.35rem 0 .5rem\">↩ in reply to <a href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">a Nostr note</a></div>",
            esc(&parent)
        );
    }
    let cached_parent_label = status
        .get("vaak_reply_parent_handle")
        .and_then(|v| v.as_str())
        .or_else(|| status.get("vaak_reply_parent_display").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim();
    // A thin Jetstream row can carry the parent DID as its temporary handle.
    // Never render that implementation identifier to users; the hydration
    // pass will replace it with the cached actor handle when available.
    let cached_parent_label = if cached_parent_label.trim_start_matches('@').starts_with("did:") {
        ""
    } else {
        cached_parent_label
    };
    let parent_label = if !cached_parent_label.is_empty() {
        cached_parent_label
    } else if let Some(rest) = parent.strip_prefix("https://bsky.app/profile/") {
        let candidate = rest.split('/').next().unwrap_or("").trim();
        if candidate.starts_with("did:") { "" } else { candidate }
    } else if let Some(pos) = parent.find("/users/") {
        parent[pos + 7..].split('/').next().unwrap_or("").trim()
    } else {
        ""
    };
    let return_view = if from.is_empty() { "home" } else { from };
    let href = crate::library::actions::in_app_status_href(&parent, return_view);
    let parent_label = parent_label.trim_start_matches('@');
    let parent_label = if parent_label.starts_with("did:") { "" } else { parent_label };
    let label = if parent_label.is_empty() {
        "the parent post".to_string()
    } else {
        format!("@{}", esc(parent_label))
    };
    format!(
        "<div class=\"meta reply-context\" style=\"margin:.35rem 0 .5rem\">↩ in reply to <a href=\"{}\">{}</a></div>",
        esc(&href),
        label
    )
}

fn remote_object_href(uri: &str, url_hint: &str) -> String {
    let hint = url_hint.trim();
    if hint.starts_with("https://") && !hint.contains("bridgy") {
        return hint.to_string();
    }
    uri.to_string()
}

fn interaction_form(
    action_base: &str,
    action: &str,
    return_view: &str,
    status_id: &str,
    object_id: &str,
    target_actor: &str,
    btn_class: &str,
    title: &str,
    aria: &str,
    icon: &str,
    count_html: &str,
    extra_attrs: &str,
) -> String {
    let mut fields = format!(
        "<input type=\"hidden\" name=\"action\" value=\"{a}\">\
         <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"status_id\" value=\"{sid}\">\
         <input type=\"hidden\" name=\"object_id\" value=\"{oid}\">",
        a = esc(action),
        rv = esc(return_view),
        sid = esc(status_id),
        oid = esc(object_id),
    );
    if !target_actor.is_empty() {
        fields.push_str(&format!(
            "<input type=\"hidden\" name=\"target_actor\" value=\"{}\">",
            esc(target_actor)
        ));
    }
    format!(
        "<form method=\"post\" action=\"{base}\" style=\"display:inline\">{fields}\
         <button class=\"{cls}\" type=\"submit\" title=\"{title}\" aria-label=\"{aria}\"{extra}>{icon}{count}</button></form>",
        base = esc(action_base),
        fields = fields,
        cls = btn_class,
        title = esc(title),
        aria = esc(aria),
        extra = extra_attrs,
        icon = icon,
        count = count_html,
    )
}

/// Standard base64 (no padding crate) for edit data-* attrs.
fn b64_encode(s: &str) -> String {
    const TABLE: &[u8] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let bytes = s.as_bytes();
    let mut out = String::with_capacity((bytes.len() + 2) / 3 * 4);
    let mut i = 0;
    while i + 3 <= bytes.len() {
        let n = ((bytes[i] as u32) << 16) | ((bytes[i + 1] as u32) << 8) | (bytes[i + 2] as u32);
        out.push(TABLE[((n >> 18) & 63) as usize] as char);
        out.push(TABLE[((n >> 12) & 63) as usize] as char);
        out.push(TABLE[((n >> 6) & 63) as usize] as char);
        out.push(TABLE[(n & 63) as usize] as char);
        i += 3;
    }
    match bytes.len() - i {
        1 => {
            let n = (bytes[i] as u32) << 16;
            out.push(TABLE[((n >> 18) & 63) as usize] as char);
            out.push(TABLE[((n >> 12) & 63) as usize] as char);
            out.push('=');
            out.push('=');
        }
        2 => {
            let n = ((bytes[i] as u32) << 16) | ((bytes[i + 1] as u32) << 8);
            out.push(TABLE[((n >> 18) & 63) as usize] as char);
            out.push(TABLE[((n >> 12) & 63) as usize] as char);
            out.push(TABLE[((n >> 6) & 63) as usize] as char);
            out.push('=');
        }
        _ => {}
    }
    out
}

/// Local URI under the viewer's actor (or no known viewer, so ownership is unknown).
fn viewer_owns_uri(uri: &str, viewer_actor: &str) -> bool {
    let viewer = viewer_actor.trim().trim_end_matches('/');
    let uri = uri.trim().trim_end_matches('/');
    viewer.is_empty() || uri == viewer || uri.starts_with(&format!("{viewer}/"))
}

fn is_own_note(uri: &str, viewer_actor: &str) -> bool {
    let viewer = viewer_actor.trim().trim_end_matches('/');
    if viewer.is_empty() || uri.is_empty() {
        return false;
    }
    let prefix = format!("{viewer}/notes/");
    uri.starts_with(&prefix)
}

fn status_account_actor(status: &Value) -> String {
    let account = status.get("account").unwrap_or(&Value::Null);
    account
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| account.get("url").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim()
        .trim_end_matches('/')
        .to_string()
}

/// Build the PHP-compatible reply mention seed from the parent author and any
/// structured participants already present on the status. Handles are
/// normalized and deduplicated so repeated replies do not grow duplicate
/// @mentions in the composer.
fn reply_mention_query(status: &Value, viewer_actor: &str) -> String {
    // Compare against the viewer's actual account key, not the whole actor URL
    // (a substring check would incorrectly drop unrelated handles).
    let viewer = viewer_actor.trim().trim_end_matches('/');
    let viewer_key = viewer
        .rsplit_once("/users/")
        .map(|(_, name)| name)
        .or_else(|| viewer.rsplit_once("/profile/").map(|(_, name)| name))
        .unwrap_or(viewer)
        .trim_matches('/')
        .to_ascii_lowercase();
    // Our accounts answer on every local host alias (vaak.monster mentions
    // name the same person as mkultra.monster ones).
    let viewer_keys = [
        viewer_key.clone(),
        format!("{viewer_key}@mkultra.monster"),
        format!("{viewer_key}@www.mkultra.monster"),
        format!("{viewer_key}@vaak.monster"),
        format!("{viewer_key}@www.vaak.monster"),
    ];
    let mut handles: Vec<String> = Vec::new();
    let mut seen = std::collections::HashSet::new();
    let mut push = |raw: &str| {
        let mut h = raw.trim().trim_start_matches('@').to_string();
        if h.is_empty() { return; }
        if h.ends_with("@bsky.app") {
            h.truncate(h.len().saturating_sub("@bsky.app".len()));
        }
        let key = h.to_ascii_lowercase();
        if key.is_empty()
            || key.starts_with("did:")
            || viewer_keys.iter().any(|candidate| candidate == &key)
            || !seen.insert(key)
        {
            return;
        }
        handles.push(h);
    };
    // A hydrated Bluesky reply can expose the parent handle separately. Put
    // that first so the direct recipient is always preserved, then add the
    // status author and any remaining chain participants.
    if let Some(parent) = status.get("vaak_reply_parent_handle").and_then(|v| v.as_str()) { push(parent); }
    if let Some(account) = status.get("account") {
        if let Some(acct) = account.get("acct").and_then(|v| v.as_str()) { push(acct); }
    }
    if let Some(mentions) = status.get("mentions").and_then(|v| v.as_array()) {
        for mention in mentions {
            if let Some(acct) = mention.get("acct").and_then(|v| v.as_str()) { push(acct); }
            else if let Some(username) = mention.get("username").and_then(|v| v.as_str()) { push(username); }
        }
    }
    if handles.is_empty() { return String::new(); }
    format!("&mention={}", urlencoding_encode(&handles.join(",")))
}

/// Stamp mute/block flags onto statuses (and nested reblogs) for lean ⋯ menus.
pub fn stamp_viewer_moderation(statuses: &mut [Value], moderation: &crate::hidden::ViewerModeration) {
    for st in statuses.iter_mut() {
        stamp_viewer_moderation_tree(st, moderation);
    }
}

/// Stamp the status the notification card paints, plus a nested reblog or quote.
pub fn stamp_viewer_moderation_tree(
    status: &mut Value,
    moderation: &crate::hidden::ViewerModeration,
) {
    stamp_moderation_at(status, moderation, 0);
}

fn stamp_moderation_at(status: &mut Value, moderation: &crate::hidden::ViewerModeration, depth: usize) {
    if depth > 16 { return; }
    stamp_viewer_moderation_one(status, moderation);
    for field in ["reblog", "quote", "vaak_quote_preview"] {
        let Some(child) = status.get_mut(field).filter(|v| v.is_object()) else { continue; };
        if child.get("quoted_status").is_some() {
            if let Some(st) = child.get_mut("quoted_status") { stamp_moderation_at(st, moderation, depth + 1); }
        } else if child.get("status").is_some() {
            if let Some(st) = child.get_mut("status") { stamp_moderation_at(st, moderation, depth + 1); }
        } else { stamp_moderation_at(child, moderation, depth + 1); }
    }
}

fn stamp_viewer_moderation_one(status: &mut Value, moderation: &crate::hidden::ViewerModeration) {
    if let Some(obj) = status.as_object_mut() {
        obj.insert("_vaak_auto_unblur_sensitive".into(), Value::Bool(moderation.auto_unblur_sensitive));
    }
    let actor = status_account_actor(status);
    if actor.is_empty() || !actor.starts_with("https://") {
        return;
    }
    let obj = match status.as_object_mut() {
        Some(o) => o,
        None => return,
    };
    obj.insert(
        "_vaak_viewer_muted".to_string(),
        Value::Bool(moderation.is_muted(&actor)),
    );
    obj.insert(
        "_vaak_viewer_deprioritized".to_string(),
        Value::Bool(moderation.is_deprioritized(&actor)),
    );
    if moderation.is_self_bsky(&actor) {
        obj.insert("_vaak_viewer_self".to_string(), Value::Bool(true));
    }
    if let Some(id) = moderation.block_id(&actor) {
        obj.insert("_vaak_viewer_blocked".to_string(), Value::Bool(true));
        obj.insert("_vaak_viewer_block_id".to_string(), Value::from(id));
    } else {
        obj.insert("_vaak_viewer_blocked".to_string(), Value::Bool(false));
        obj.insert("_vaak_viewer_block_id".to_string(), Value::from(0));
    }
}

/// Personal Block / Mute / Report overflow — PHP `block_quick_actions` (user items).
fn paint_moderation_overflow(
    from_q: &str,
    actor_ref: &str,
    object_id: &str,
    viewer_actor: &str,
    status: &Value,
) -> String {
    let actor = actor_ref.trim().trim_end_matches('/');
    let viewer = viewer_actor.trim().trim_end_matches('/');
    if actor.is_empty() || !actor.starts_with("https://") {
        return String::new();
    }
    // Guests and self: no personal moderation chrome.
    // Deprioritize is one of those actions — it is never offered on your own
    // posts, including a linked Bluesky profile stamped `_vaak_viewer_self`.
    if viewer.is_empty() || actor.eq_ignore_ascii_case(viewer) || json_flag(status, "_vaak_viewer_self")
    {
        return String::new();
    }
    // Own note URL as belt-and-suspenders (boost of self, etc.).
    if is_own_note(object_id, viewer) {
        return String::new();
    }

    let muted = json_flag(status, "_vaak_viewer_muted");
    let deprioritized = json_flag(status, "_vaak_viewer_deprioritized");
    let blocked = json_flag(status, "_vaak_viewer_blocked");
    let block_id = status
        .get("_vaak_viewer_block_id")
        .and_then(|v| v.as_i64())
        .unwrap_or(0);
    let object_raw = crate::library::actions::strip_announce_fragment(object_id.trim()).trim_end_matches('/');
    let object = if object_raw.starts_with("https://") {
        object_raw
    } else {
        status
            .get("url")
            .and_then(|v| v.as_str())
            .filter(|u| u.starts_with("https://"))
            .map(|u| crate::library::actions::strip_announce_fragment(u.trim()).trim_end_matches('/'))
            .filter(|u| u.starts_with("https://"))
            .unwrap_or(object_raw)
    };
    let action_base = format!("/vaak/?view={}", urlencoding_encode(from_q));
    let is_bsky_object = object.to_ascii_lowercase().contains("bsky.app");

    let mut menu = String::new();
    // Direct messages are an ActivityPub/Fediverse action. Keep the Rust
    // timeline overflow in parity with PHP, while never routing Bluesky
    // actors through the Fediverse DM composer.
    let is_bsky_actor = actor.to_ascii_lowercase().contains("bsky.app")
        || actor.to_ascii_lowercase().starts_with("https://bsky.")
        || actor.to_ascii_lowercase().starts_with("at://");
    if !blocked && !is_bsky_actor {
        menu.push_str(&format!(
            "<a class=\"menu-action\" href=\"?view=dms&amp;peer={}\">DM</a>",
            esc(&urlencoding_encode(actor))
        ));
    }
    if object.starts_with("https://") {
        let open = crate::library::actions::in_app_status_href(object, from_q);
        menu.push_str(&format!(
            "<a class=\"menu-action\" href=\"{}\">Open</a>",
            esc(&open)
        ));
        let remote = remote_object_href(object, status.get("url").and_then(Value::as_str).unwrap_or(""));
        menu.push_str(&crate::library::actions::external_menu_anchor(
            &remote,
            if is_bsky_object { "Open on Bluesky" } else { "Remote" },
        ));
        menu.push_str(&crate::library::actions::copy_link_button(object, from_q));
    }
    if !object.starts_with("https://") {
        menu.push_str(&crate::library::actions::copy_link_button(object_id, from_q));
    }

    // Block for me
    if blocked && block_id > 0 {
        menu.push_str(&format!(
            "<form method=\"post\" action=\"{base}\">\
             <input type=\"hidden\" name=\"action\" value=\"user_block_remove\">\
             <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
             <input type=\"hidden\" name=\"return_from\" value=\"{rv}\">\
             <input type=\"hidden\" name=\"return_actor\" value=\"{actor}\">\
             <input type=\"hidden\" name=\"id\" value=\"{id}\">\
             <button class=\"menu-action\" type=\"submit\" title=\"Hide from your timelines only\">Unblock</button></form>",
            base = esc(&action_base),
            rv = esc(from_q),
            actor = esc(actor),
            id = block_id,
        ));
    } else {
        menu.push_str(&format!(
            "<form method=\"post\" action=\"{base}\">\
             <input type=\"hidden\" name=\"action\" value=\"user_block_add\">\
             <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
             <input type=\"hidden\" name=\"return_from\" value=\"{rv}\">\
             <input type=\"hidden\" name=\"return_actor\" value=\"{actor}\">\
             <input type=\"hidden\" name=\"target\" value=\"{actor}\">\
             <button class=\"menu-action\" type=\"submit\" title=\"Hide from your timelines only\">Block</button></form>",
            base = esc(&action_base),
            rv = esc(from_q),
            actor = esc(actor),
        ));
    }

    // Mute for me
    menu.push_str(&format!(
        "<form method=\"post\" action=\"{base}\">\
         <input type=\"hidden\" name=\"action\" value=\"{action}\">\
         <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"return_from\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"return_actor\" value=\"{actor}\">\
         <input type=\"hidden\" name=\"actor_id\" value=\"{actor}\">\
         <button class=\"menu-action\" type=\"submit\" title=\"Hide from your Home / Federated / Notifications\">{label}</button></form>",
        base = esc(&action_base),
        action = if muted { "unmute_remote" } else { "mute_remote" },
        rv = esc(from_q),
        actor = esc(actor),
        label = if muted { "Unmute" } else { "Mute" },
    ));

    // Home soft-rank. Still visible on Local, Federated, and notifications.
    // Own posts already returned above, and PHP rejects a self target.
    menu.push_str(&format!(
        "<form method=\"post\" action=\"{base}\">\
         <input type=\"hidden\" name=\"action\" value=\"{action}\">\
         <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"return_from\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"return_actor\" value=\"{actor}\">\
         <input type=\"hidden\" name=\"actor_id\" value=\"{actor}\">\
         <button class=\"menu-action\" type=\"submit\" title=\"Soft-rank on Home only. Still shows on Federated, Local, and notifications\">{label}</button></form>",
        base = esc(&action_base),
        action = if deprioritized {
            "undeprioritize_remote"
        } else {
            "deprioritize_remote"
        },
        rv = esc(from_q),
        actor = esc(actor),
        label = if deprioritized {
            "Stop deprioritizing"
        } else {
            "Deprioritize on Home"
        },
    ));

    // Report user (composer prefilled with actor + optional post)
    let mut report_q = format!(
        "?view=report&report_target={}",
        urlencoding_encode(actor)
    );
    if object.starts_with("https://") {
        report_q.push_str("&report_object=");
        report_q.push_str(&urlencoding_encode(object));
    }
    if !from_q.is_empty() {
        report_q.push_str("&from=");
        report_q.push_str(&urlencoding_encode(from_q));
    }
    menu.push_str(&format!(
        "<a class=\"menu-action\" href=\"{}\">Report user</a>",
        esc(&report_q)
    ));

    format!(
        "<details class=\"post-action-menu\"><summary class=\"icon-btn\" title=\"More actions\" aria-label=\"More actions\">⋯</summary>\
         <div class=\"post-action-menu__body\">{menu}</div></details>"
    )
}

/// Resolve `masto_statuses.local_id` for Delete forms.
/// Profile Axum paints the real DB PK as status `id`; Home/Local hydrate paints
/// Mastodon snowflakes. Never send a snowflake as `local_id` — PHP
/// `ap_delete_local_status` would miss and skip the `note_id` fallback when
/// the posted value is &gt; 0. Digit ids below the snowflake floor (&lt; 2e6,
/// matching PHP `ap_masto_*`) are treated as real PKs; otherwise `0` so PHP
/// resolves via `note_id`.
fn own_post_local_id(status: &Value, sid: &str) -> String {
    if let Some(n) = status
        .get("vaak_local_id")
        .and_then(|v| v.as_i64())
        .filter(|&n| n > 0)
    {
        return n.to_string();
    }
    if let Some(n) = status
        .get("vaak_local_id")
        .and_then(|v| v.as_str())
        .and_then(|s| s.parse::<i64>().ok())
        .filter(|&n| n > 0)
    {
        return n.to_string();
    }
    if !sid.is_empty() && sid.chars().all(|c| c.is_ascii_digit()) {
        if let Ok(n) = sid.parse::<u64>() {
            if n > 0 && n < 2_000_000 {
                return sid.to_string();
            }
        }
    }
    "0".to_string()
}

/// Own-post Delete + overflow (Open/Edit/Pin/Note) — PHP `admin_own_post_action_bar` tail.
fn paint_own_post_controls(status: &Value, from_q: &str, uri: &str, sid: &str) -> String {
    let spoiler = status
        .get("spoiler_text")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let sensitive = json_flag(status, "sensitive") || !spoiler.is_empty();
    let pinned = json_flag(status, "pinned");
    let content_html = status.get("content").and_then(|v| v.as_str()).unwrap_or("");
    let plain = strip_tags(content_html).trim().to_string();
    let local_id = own_post_local_id(status, sid);
    // Absolute /vaak/ — relative ?view= from some soft-nav paths can miss the admin POST.
    let action_base = format!("/vaak/?view={}", urlencoding_encode(from_q));

    let mut out = String::new();
    // Confirm + AJAX fade handled in capture-phase JS (data-vaak-ajax-delete).
    out.push_str(&format!(
        "<form method=\"post\" action=\"{base}\" style=\"display:inline\" data-vaak-ajax-delete=\"1\">\
         <input type=\"hidden\" name=\"action\" value=\"delete_status\">\
         <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"local_id\" value=\"{lid}\">\
         <input type=\"hidden\" name=\"note_id\" value=\"{nid}\">\
         <button class=\"icon-btn\" type=\"submit\" title=\"Delete post\" aria-label=\"Delete post\" style=\"color:var(--danger)\">\
         <i class=\"ph ph-trash\" aria-hidden=\"true\"></i></button></form>",
        base = esc(&action_base),
        rv = esc(from_q),
        lid = esc(&local_id),
        nid = esc(uri),
    ));

    let open_href = crate::library::actions::in_app_status_href(uri, from_q);
    let edit_href = format!(
        "?view={}&compose=1&edit_note={}",
        urlencoding_encode(from_q),
        urlencoding_encode(uri)
    );
    let pin_action = if pinned { "unpin_status" } else { "pin_status" };
    let pin_label = if pinned {
        "Unpin from profile"
    } else {
        "Pin to profile"
    };
    let pin_title = if pinned {
        "Remove this post from your profile pins"
    } else {
        "Pin on your HTML profile (up to 5; Bluesky uses the newest)"
    };
    let pin_cls = if pinned {
        "menu-action on"
    } else {
        "menu-action"
    };

    let mut menu = String::new();
    menu.push_str(&format!(
        "<a class=\"menu-action\" href=\"{}\">Open</a>",
        esc(&open_href)
    ));
    menu.push_str(&crate::library::actions::copy_link_button(uri, from_q));
    menu.push_str(&format!(
        "<a class=\"menu-action js-edit-post\" href=\"{href}\" data-note-id=\"{nid}\" \
         data-return-view=\"{rv}\" data-content-b64=\"{cb}\" data-spoiler-b64=\"{sb}\" data-sensitive=\"{sens}\">Edit</a>",
        href = esc(&edit_href),
        nid = esc(uri),
        rv = esc(from_q),
        cb = esc(&b64_encode(&plain)),
        sb = esc(&b64_encode(spoiler)),
        sens = if sensitive { "1" } else { "0" },
    ));
    menu.push_str(&format!(
        "<form method=\"post\" action=\"{base}\" style=\"display:inline\">\
         <input type=\"hidden\" name=\"action\" value=\"{act}\">\
         <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
         <input type=\"hidden\" name=\"note_id\" value=\"{nid}\">\
         <button class=\"{cls}\" type=\"submit\" title=\"{title}\">{label}</button></form>",
        base = esc(&action_base),
        act = pin_action,
        rv = esc(from_q),
        nid = esc(uri),
        cls = pin_cls,
        title = esc(pin_title),
        label = esc(pin_label),
    ));
    menu.push_str(&format!(
        "<a class=\"menu-action\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">Note</a>",
        esc(uri)
    ));
    out.push_str(&format!(
        "<details class=\"post-action-menu\"><summary class=\"icon-btn\" title=\"More actions\" aria-label=\"More actions\">⋯</summary>\
         <div class=\"post-action-menu__body\">{menu}</div></details>"
    ));
    out
}

/// Timeline action bar — PHP `admin_render_masto_status_card` / own-post bar parity.
/// Home, profiles, outbox, and Notifications (replies and quote-boosts) get the
/// full bar, including the overflow menu when the viewer actor is known.
fn paint_lean_timeline_actions(status: &Value, from: &str, viewer_actor: &str) -> String {
    let from_q = if from.is_empty() { "home" } else { from };
    let account = status.get("account").cloned().unwrap_or(Value::Null);
    let acct = account
        .get("acct")
        .and_then(|v| v.as_str())
        .unwrap_or("?");
    let actor_ref = account
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| account.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    let uri_owned = resolvable_status_uri(status);
    let uri = uri_owned.as_str();
    let url_hint = status.get("url").and_then(|v| v.as_str()).unwrap_or("");
    let sid = status
        .get("id")
        .and_then(|v| v.as_str())
        .map(|s| s.to_string())
        .or_else(|| status.get("id").and_then(|v| v.as_i64()).map(|n| n.to_string()))
        .unwrap_or_default();
    // A boost card can arrive as an Announce/reblog wrapper.  Interactions
    // must target the underlying status, not the synthetic wrapper ID/URI.
    // This is especially important for boosting an already-boosted post.
    let interaction = status
        .get("reblog")
        .filter(|v| v.is_object())
        .unwrap_or(status);
    let interaction_uri_owned = resolvable_status_uri(interaction);
    let interaction_uri = if interaction_uri_owned.is_empty() { uri } else { interaction_uri_owned.as_str() };
    let interaction_sid = interaction
        .get("id")
        .and_then(|v| v.as_str())
        .map(|s| s.to_string())
        .or_else(|| interaction.get("id").and_then(|v| v.as_i64()).map(|n| n.to_string()))
        .unwrap_or_else(|| sid.clone());
    let interaction_actor_ref = interaction
        .get("account")
        .and_then(|a| a.get("uri").and_then(|v| v.as_str()))
        .or_else(|| interaction.get("account").and_then(|a| a.get("url").and_then(|v| v.as_str())))
        .unwrap_or(actor_ref);
    let fav = json_flag(status, "favourited");
    let boosted = json_flag(status, "reblogged");
    let bm = json_flag(status, "bookmarked");
    let spoiler = status
        .get("spoiler_text")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let sensitive = json_flag(status, "sensitive") || !spoiler.is_empty();
    let fav_n = json_count(status, "favourites_count");
    let rb_n = json_count(status, "reblogs_count");
    let qt_n = json_count(status, "quotes_count");
    let rp_n = json_count(status, "replies_count");
    let rss = is_rss(status);
    let bsky = is_bsky(status, acct, uri);
    let local = !rss && !bsky && is_local_uri(uri);
    let is_own = is_own_note(uri, viewer_actor);
    let eng_attr = if is_own { "data-own-eng" } else { "data-eng" };
    let action_base = format!("?view={}", urlencoding_encode(from_q));
    let cw_q = reply_cw_query(spoiler, sensitive);

    let mut actions = String::new();

    if crate::nostr::render::is_nostr_status(interaction) {
        // Nostr note (or a VAAK boost of one): VAAK holds no key, so every
        // Nostr action is signed by the viewer's browser extension (nostr::act).
        actions.push_str(&nostr_card_actions(interaction, &action_base, from_q));
    } else if rss {
        let rss_item = status
            .get("vaak_rss_item_id")
            .and_then(|v| v.as_i64())
            .unwrap_or(0);
        let rss_feed = status
            .get("vaak_rss_feed_id")
            .and_then(|v| v.as_i64())
            .unwrap_or(0);
        if rss_item > 0 {
            let q_cls = if json_flag(status, "vaak_rss_quoted") {
                "icon-btn on"
            } else {
                "icon-btn"
            };
            actions.push_str(&format!(
                "<form method=\"post\" action=\"{base}\" style=\"display:inline\">\
                 <input type=\"hidden\" name=\"action\" value=\"rss_quote\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
                 <input type=\"hidden\" name=\"item_id\" value=\"{item}\">\
                 <button class=\"{cls}\" type=\"submit\" title=\"Quote boost (VAAK only)\" aria-label=\"Quote boost\"><i class=\"ph ph-quotes\" aria-hidden=\"true\"></i></button></form>",
                base = esc(&action_base),
                rv = esc(from_q),
                item = rss_item,
                cls = q_cls,
            ));
        }
        let boost_cls = if boosted { "icon-btn on" } else { "icon-btn" };
        actions.push_str(&interaction_form(
            &action_base,
            if boosted {
                "unreblog_status"
            } else {
                "reblog_status"
            },
            from_q,
            &sid,
            &sid,
            "",
            boost_cls,
            if boosted {
                "Undo boost (VAAK only)"
            } else {
                "Boost (VAAK only)"
            },
            if boosted { "Undo boost" } else { "Boost" },
            "<i class=\"ph ph-repeat\" aria-hidden=\"true\"></i>",
            "",
            &format!(
                " aria-pressed=\"{}\"",
                if boosted { "true" } else { "false" }
            ),
        ));
        // Keep RSS actions in the same interaction order as other timeline
        // cards: Favourite immediately precedes Bookmark.
        let fav_cls = if fav { "icon-btn on" } else { "icon-btn" };
        let fav_icon = if fav {
            "<i class=\"ph-fill ph-heart\" aria-hidden=\"true\"></i>"
        } else {
            "<i class=\"ph ph-heart\" aria-hidden=\"true\"></i>"
        };
        actions.push_str(&interaction_form(
            &action_base,
            if fav {
                "unfavourite_status"
            } else {
                "favourite_status"
            },
            from_q,
            &sid,
            &sid,
            "",
            fav_cls,
            if fav { "Unlike" } else { "Like (VAAK only)" },
            if fav { "Unlike" } else { "Like" },
            fav_icon,
            "",
            "",
        ));
        let bm_cls = if bm { "icon-btn on" } else { "icon-btn" };
        let bm_icon = if bm {
            "<i class=\"ph-fill ph-bookmark-simple\" aria-hidden=\"true\"></i>"
        } else {
            "<i class=\"ph ph-bookmark-simple\" aria-hidden=\"true\"></i>"
        };
        actions.push_str(&interaction_form(
            &action_base,
            if bm {
                "unbookmark_status"
            } else {
                "bookmark_status"
            },
            from_q,
            &sid,
            &sid,
            "",
            bm_cls,
            if bm { "Bookmark folders" } else { "Bookmark" },
            if bm { "Bookmark folders" } else { "Bookmark" },
            bm_icon,
            "",
            &format!(" data-bm-picker=\"{}\"", if bm { "1" } else { "0" }),
        ));
        let mut overflow = String::new();
        if uri.starts_with("http://") || uri.starts_with("https://") {
            overflow.push_str(&format!(
                "<a class=\"menu-action\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">Open</a>",
                esc(uri)
            ));
            overflow.push_str(&crate::library::actions::copy_link_button(uri, from_q));
        }
        if rss_feed > 0 {
            overflow.push_str(&format!(
                "<form method=\"post\" action=\"?view={rv}\" onsubmit=\"return confirm('Remove this RSS feed from your Home mix?');\">\
                 <input type=\"hidden\" name=\"action\" value=\"rss_remove_feed\">\
                 <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
                 <input type=\"hidden\" name=\"feed_id\" value=\"{fid}\">\
                 <button class=\"menu-action\" type=\"submit\" style=\"color:var(--danger)\">Remove feed</button></form>",
                rv = esc(from_q),
                fid = rss_feed,
            ));
        }
        if !overflow.is_empty() {
            actions.push_str(&format!(
                "<details class=\"post-action-menu\"><summary class=\"icon-btn\" title=\"More actions\" aria-label=\"More actions\">⋯</summary>\
                 <div class=\"post-action-menu__body\">{overflow}</div></details>"
            ));
        }
    } else {
        // Reply (Fediverse + Bluesky + local)
        if !uri.is_empty() {
            let reply_target = if bsky {
                bsky_https_object_ref(status, interaction_uri)
            } else {
                interaction_uri.to_string()
            };
            let mut reply_href = format!(
                "?view={}&compose=1&reply_to={}",
                urlencoding_encode(from_q),
                urlencoding_encode(&reply_target)
            );
            if !local && actor_ref.starts_with("https://") {
                reply_href.push_str(&format!("&to={}", urlencoding_encode(actor_ref)));
            }
            reply_href.push_str(&reply_mention_query(status, viewer_actor));
            reply_href.push_str(&cw_q);
            actions.push_str(&format!(
                "<a class=\"icon-btn{}\" href=\"{}\" title=\"Reply\" aria-label=\"Reply{}\"><i class=\"ph ph-arrow-bend-up-left\" aria-hidden=\"true\"></i>{}</a>",
                if rp_n > 0 { " has-count" } else { "" },
                esc(&reply_href),
                count_suffix(rp_n),
                action_count_html(rp_n)
            ));
        }

        if bsky && !uri.is_empty() {
            let at = bsky_at_uri(status, uri);
            let object_ref = bsky_https_object_ref(status, uri);
            let cid = status
                .get("bsky_cid")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            let like_rec = status
                .get("vaak_bsky_like_record")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            let repost_rec = status
                .get("vaak_bsky_repost_record")
                .and_then(|v| v.as_str())
                .unwrap_or("");
            // Active state is this viewer's masto_* row only. vaak_bsky_*_record
            // is the ingesting account's appview viewer state and must not mark
            // the button after logout, unlike, or an account switch.
            let reposted = boosted;
            let liked = fav;
            let bm_sid = if sid.is_empty() && !at.is_empty() {
                let mut hasher = Sha256::new();
                hasher.update(at.as_bytes());
                let digest = hex::encode(hasher.finalize());
                format!("bsky:{}", &digest[..32.min(digest.len())])
            } else {
                sid.clone()
            };
            let bm_oid = if object_ref.is_empty() {
                uri
            } else {
                object_ref.as_str()
            };

            let qt_cls = if qt_n > 0 {
                "icon-btn has-count"
            } else {
                "icon-btn"
            };
            actions.push_str(&format!(
                "<a class=\"{cls}\" href=\"?view={view}&amp;compose=1&amp;quote_object={qo}\" data-eng=\"1\" data-eng-count=\"{n}\" title=\"Quote\" aria-label=\"Quote\"><i class=\"ph ph-quotes\" aria-hidden=\"true\"></i>{count}</a>",
                cls = qt_cls,
                view = urlencoding_encode(from_q),
                qo = urlencoding_encode(&object_ref),
                n = qt_n,
                count = action_count_html(qt_n),
            ));
            // https://bsky.app permalinks are enough: the click handler
            // accepts data-object-ref without an at:// and resolves the CID.
            let can_boost = !at.is_empty() || object_ref.starts_with("https://bsky.app/");
            if can_boost {
                let rb_cls = format!(
                    "icon-btn bsky-action{}{}",
                    if reposted { " on" } else { "" },
                    if rb_n > 0 { " has-count" } else { "" }
                );
                actions.push_str(&format!(
                    "<button type=\"button\" class=\"{cls}\" data-bsky-action=\"repost\" data-uri=\"{uri}\" data-cid=\"{cid}\" data-record-uri=\"{rec}\" data-object-ref=\"{oref}\" data-return-view=\"{rv}\" data-eng=\"1\" data-eng-count=\"{n}\" title=\"{title}\" aria-label=\"{aria}\" aria-pressed=\"{pressed}\"><i class=\"ph ph-repeat\" aria-hidden=\"true\"></i>{count}</button>",
                    cls = rb_cls,
                    uri = esc(&at),
                    cid = esc(cid),
                    rec = esc(repost_rec),
                    oref = esc(&object_ref),
                    rv = esc(from_q),
                    n = rb_n,
                    title = if reposted { "Undo boost" } else { "Boost" },
                    aria = if reposted { "Undo boost" } else { "Boost" },
                    pressed = if reposted { "true" } else { "false" },
                    count = action_count_html(rb_n),
                ));
            }
            let like_cls = format!(
                "icon-btn bsky-action{}{}",
                if liked { " on" } else { "" },
                if fav_n > 0 { " has-count" } else { "" }
            );
            let like_icon = if liked {
                "<i class=\"ph-fill ph-heart\" aria-hidden=\"true\"></i>"
            } else {
                "<i class=\"ph ph-heart\" aria-hidden=\"true\"></i>"
            };
            actions.push_str(&format!(
                "<button type=\"button\" class=\"{cls}\" data-bsky-action=\"like\" data-uri=\"{uri}\" data-cid=\"{cid}\" data-record-uri=\"{rec}\" data-object-ref=\"{oref}\" data-return-view=\"{rv}\" data-eng=\"1\" data-eng-count=\"{n}\" title=\"{title}\" aria-label=\"{aria}\" aria-pressed=\"{pressed}\">{icon}{count}</button>",
                cls = like_cls,
                uri = esc(&at),
                cid = esc(cid),
                rec = esc(like_rec),
                oref = esc(&object_ref),
                rv = esc(from_q),
                n = fav_n,
                title = if liked { "Unlike" } else { "Like on Bluesky" },
                aria = if liked { "Unlike" } else { "Like on Bluesky" },
                pressed = if liked { "true" } else { "false" },
                icon = like_icon,
                count = action_count_html(fav_n),
            ));
            let bm_cls = format!("icon-btn bsky-action{}", if bm { " on" } else { "" });
            let bm_icon = if bm {
                "<i class=\"ph-fill ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            } else {
                "<i class=\"ph ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            };
            actions.push_str(&format!(
                "<button type=\"button\" class=\"{cls}\" data-bsky-action=\"bookmark\" data-uri=\"{uri}\" data-cid=\"{cid}\" data-status-id=\"{sid}\" data-object-id=\"{oid}\" data-object-ref=\"{oref}\" data-return-view=\"{rv}\" data-bm-picker=\"{pick}\" title=\"{title}\" aria-label=\"{aria}\" aria-pressed=\"{pressed}\">{icon}</button>",
                cls = bm_cls,
                uri = esc(&at),
                cid = esc(cid),
                sid = esc(&bm_sid),
                oid = esc(bm_oid),
                oref = esc(&object_ref),
                rv = esc(from_q),
                pick = if bm { "1" } else { "0" },
                title = if bm { "Bookmark folders" } else { "Bookmark" },
                aria = if bm { "Bookmark folders" } else { "Bookmark" },
                pressed = if bm { "true" } else { "false" },
                icon = bm_icon,
            ));
        } else if !interaction_sid.is_empty() && !interaction_uri.is_empty() {
            // Fediverse / local (PHP remote branch; local skips Bite)
            let qt_cls = if qt_n > 0 {
                "icon-btn has-count"
            } else {
                "icon-btn"
            };
            actions.push_str(&format!(
                "<a class=\"{cls}\" href=\"?view={view}&amp;compose=1&amp;quote_object={qo}&amp;quote_status_id={qs}\" {eng}=\"1\" data-eng-count=\"{n}\" title=\"Quote\" aria-label=\"Quote\"><i class=\"ph ph-quotes\" aria-hidden=\"true\"></i>{count}</a>",
                cls = qt_cls,
                view = urlencoding_encode(from_q),
                qo = urlencoding_encode(interaction_uri),
                qs = urlencoding_encode(&interaction_sid),
                eng = eng_attr,
                n = qt_n,
                count = action_count_html(qt_n),
            ));
            let boost_cls = format!(
                "icon-btn{}{}",
                if boosted { " on" } else { "" },
                if rb_n > 0 { " has-count" } else { "" }
            );
            actions.push_str(&interaction_form(
                &action_base,
                if boosted {
                    "unreblog_status"
                } else {
                    "reblog_status"
                },
                from_q,
                &interaction_sid,
                interaction_uri,
                interaction_actor_ref,
                &boost_cls,
                if boosted { "Undo boost" } else { "Boost" },
                if boosted { "Undo boost" } else { "Boost" },
                "<i class=\"ph ph-repeat\" aria-hidden=\"true\"></i>",
                &action_count_html(rb_n),
                &format!(" {eng_attr}=\"1\" data-eng-count=\"{rb_n}\""),
            ));
            // Bite any Fediverse post, including other local accounts' notes;
            // never the viewer's own posts.
            if !is_own && !(local && viewer_owns_uri(uri, viewer_actor)) {
                actions.push_str(&format!(
                    "<form method=\"post\" action=\"{base}\" style=\"display:inline\" onsubmit=\"return confirm('Bite this post?');\">\
                     <input type=\"hidden\" name=\"action\" value=\"bite_remote\">\
                     <input type=\"hidden\" name=\"return_view\" value=\"{rv}\">\
                     <input type=\"hidden\" name=\"bite_kind\" value=\"post\">\
                     <input type=\"hidden\" name=\"target\" value=\"{target}\">\
                     <button class=\"icon-btn\" type=\"submit\" title=\"Bite (Wafrn)\" aria-label=\"Bite\"><i class=\"ph ph-tooth\" aria-hidden=\"true\"></i></button></form>",
                    base = esc(&action_base),
                    rv = esc(from_q),
                    target = esc(uri),
                ));
            }
            let fav_cls = format!(
                "icon-btn{}{}",
                if fav { " on" } else { "" },
                if fav_n > 0 { " has-count" } else { "" }
            );
            // An emoji reaction shows the emoji where the filled heart goes.
            let my_reaction = if fav {
                crate::notif::reaction_emoji(status.get("vaak_my_reaction").and_then(Value::as_str).unwrap_or(""))
            } else {
                String::new()
            };
            let fav_icon = if !my_reaction.is_empty() && !my_reaction.starts_with(':') {
                format!("<span class=\"react-emoji\" aria-hidden=\"true\">{}</span>", esc(&my_reaction))
            } else if fav {
                "<i class=\"ph-fill ph-heart\" aria-hidden=\"true\"></i>".to_string()
            } else {
                "<i class=\"ph ph-heart\" aria-hidden=\"true\"></i>".to_string()
            };
            let fav_cls = if my_reaction.is_empty() { fav_cls } else { format!("{fav_cls} reacted") };
            actions.push_str(&interaction_form(
                &action_base,
                if fav {
                    "unfavourite_status"
                } else {
                    "favourite_status"
                },
                from_q,
                &interaction_sid,
                interaction_uri,
                actor_ref,
                &fav_cls,
                if my_reaction.is_empty() { if fav { "Unlike" } else { "Like" } } else { "Remove reaction" },
                if my_reaction.is_empty() { if fav { "Unlike" } else { "Like" } } else { "Remove reaction" },
                &fav_icon,
                &action_count_html(fav_n),
                &format!(" {eng_attr}=\"1\" data-eng-count=\"{fav_n}\""),
            ));
            let bm_cls = if bm { "icon-btn on" } else { "icon-btn" };
            let bm_icon = if bm {
                "<i class=\"ph-fill ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            } else {
                "<i class=\"ph ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            };
            actions.push_str(&interaction_form(
                &action_base,
                if bm {
                    "unbookmark_status"
                } else {
                    "bookmark_status"
                },
                from_q,
                &interaction_sid,
                interaction_uri,
                "",
                bm_cls,
                if bm { "Bookmark folders" } else { "Bookmark" },
                if bm { "Bookmark folders" } else { "Bookmark" },
                bm_icon,
                "",
                &format!(
                    " {eng_attr}=\"1\" data-bm-picker=\"{}\"",
                    if bm { "1" } else { "0" }
                ),
            ));
        }

        if is_own && !uri.is_empty() {
            actions.push_str(&paint_own_post_controls(status, from_q, uri, &sid));
        } else if !uri.is_empty() {
            // Personal Block / Mute / Report (+ Open / Remote) — PHP block_quick_actions.
            let link_uri = status_open_ref(status, uri);
            let mod_menu =
                paint_moderation_overflow(from_q, actor_ref, &link_uri, viewer_actor, status);
            if !mod_menu.is_empty() {
                // + Add to list sits beside the ⋯ menu wherever personal
                // moderation is offered (signed in, not your own post).
                actions.push_str(&vaak_types::list_add_button_html(actor_ref));
                actions.push_str(&mod_menu);
            } else {
                actions.push_str(&crate::library::actions::read_only_overflow(&link_uri,from_q,&remote_object_href(&link_uri,url_hint)));
            }
        }
    }

    if actions.is_empty() {
        let link_uri = status_open_ref(status, uri);
        return if link_uri.is_empty(){String::new()}else{format!("<div class=\"tweet-actions\">{}</div>",crate::library::actions::read_only_overflow(&link_uri,from_q,&remote_object_href(&link_uri,url_hint)))};
    }

    format!("<div class=\"tweet-actions\">{actions}</div>")
}

/// True when a URL can be used as an HTML `<video poster>` (image, not the video).
fn is_image_poster_url(url: &str) -> bool {
    let url = url.trim();
    if !url.starts_with("https://") {
        return false;
    }
    let path = url
        .split(['?', '#'])
        .next()
        .unwrap_or(url)
        .to_ascii_lowercase();
    if [".mp4", ".webm", ".mov", ".m4v", ".m3u8", ".mp3", ".m4a", ".aac", ".ogg", ".wav", ".flac"]
        .iter()
        .any(|ext| path.ends_with(ext))
    {
        return false;
    }
    if [".png", ".jpg", ".jpeg", ".gif", ".webp", ".avif"]
        .iter()
        .any(|ext| path.ends_with(ext))
    {
        return true;
    }
    // Bluesky CDN thumbs /playlist sibling thumbnail.jpg often omit sniffable
    // Content-Type but are still usable posters.
    url.contains("cdn.bsky.app/")
        || url.contains("/img/")
        || url.contains("thumbnail")
        || url.contains("/small/")
}

/// Mastodon-family hosts keep a still under `/small/*.png` next to `/original/*.mp4`.
fn guess_video_poster_url(url: &str) -> String {
    let url = url.trim();
    if !url.starts_with("https://") {
        return String::new();
    }
    // Same idea as PHP admin_guess_video_poster_url.
    let re = match regex::Regex::new(
        r"(?i)^(https://.+)/original/([^/?#]+)\.(mp4|m4v|mov|webm)([?#].*)?$",
    ) {
        Ok(re) => re,
        Err(_) => return String::new(),
    };
    if let Some(c) = re.captures(url) {
        return format!("{}/small/{}.png", &c[1], &c[2]);
    }
    // Bluesky HLS playlist → sibling thumbnail.jpg
    if url.contains("video.bsky.app/") {
        if let Some(idx) = url.find("/playlist.m3u8") {
            return format!("{}thumbnail.jpg", &url[..idx + 1]);
        }
    }
    String::new()
}

fn video_poster_attr(url: &str, preview: &str) -> String {
    let mut poster = preview.trim().to_string();
    if !is_image_poster_url(&poster) {
        poster = guess_video_poster_url(url);
    }
    if is_image_poster_url(&poster) {
        format!(" poster=\"{}\"", esc(&poster))
    } else {
        String::new()
    }
}

/// URL-only media projections (Home/Local/Federated hydrate) do not keep MIME.
/// Voice notes named `voice-note-*.webm` are audio, not video squares.
pub(crate) fn media_kind_from_url(url: &str) -> &'static str {
    let path = url
        .split(['?', '#'])
        .next()
        .unwrap_or(url)
        .trim()
        .to_ascii_lowercase();
    if path.is_empty() {
        return "unknown";
    }
    let file = path.rsplit('/').next().unwrap_or(&path);
    if file.starts_with("voice-note") {
        return "audio";
    }
    if path.ends_with(".glb") || path.ends_with(".gltf") {
        return "model";
    }
    if [".png", ".jpg", ".jpeg", ".gif", ".webp", ".avif"]
        .iter()
        .any(|ext| path.ends_with(ext))
    {
        return "unknown";
    }
    if [".mp3", ".m4a", ".aac", ".ogg", ".oga", ".wav", ".flac", ".opus"]
        .iter()
        .any(|ext| path.ends_with(ext))
    {
        return "audio";
    }
    if [".mp4", ".webm", ".mov", ".m4v", ".m3u8"]
        .iter()
        .any(|ext| path.ends_with(ext))
    {
        return "video";
    }
    if path.contains("/audio/") || path.contains("/voice/") {
        return "audio";
    }
    "unknown"
}

fn attachment_paint_kind(att: &Value, url: &str) -> &'static str {
    let sniffed = media_kind_from_url(url);
    if sniffed == "audio" {
        return "audio";
    }
    let declared = att
        .get("type")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    let mime = att
        .get("mime")
        .or_else(|| att.get("mediaType"))
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    if mime.starts_with("audio/") || declared == "audio" {
        return "audio";
    }
    if sniffed == "model" || matches!(mime.as_str(), "model/gltf-binary" | "model/gltf+json") {
        return "model";
    }
    // A GIF file inside <video> never plays (black box, crossed-out play
    // icon); paint it as an animated image whatever the type says.
    if url.split(['?', '#']).next().unwrap_or("").to_ascii_lowercase().ends_with(".gif") {
        return "image";
    }
    if declared == "gifv" {
        return "gifv";
    }
    if declared == "video" || sniffed == "video" {
        return "video";
    }
    "image"
}

fn media_row_html(st: &Value) -> String {
    let quote = st.get("quote").filter(|value| value.is_object())
        .or_else(|| st.get("vaak_quote_preview").filter(|value| value.is_object()));
    let atts = quote.map(|quote| crate::quote_media::outer_attachments_for_quote(st, &normalized_quote_preview(quote)))
        .unwrap_or_else(|| crate::quote_media::outer_attachments(st));
    let mut cells = Vec::new();
    for att in atts.iter().take(4) {
        let url = att
            .get("url")
            .and_then(|v| v.as_str())
            .or_else(|| att.get("preview_url").and_then(|v| v.as_str()))
            .unwrap_or("");
        if !url.starts_with("https://") {
            continue;
        }
        let atype = attachment_paint_kind(att, url);
        let preview = att
            .get("preview_url")
            .and_then(|v| v.as_str())
            .unwrap_or("");
        if atype == "video" || atype == "gifv" {
            let poster = video_poster_attr(url, preview);
            let is_hls = url
                .split(['?', '#'])
                .next()
                .unwrap_or(url)
                .to_ascii_lowercase()
                .ends_with(".m3u8")
                || url.contains("video.bsky.app/");
            let source = if is_hls {
                format!(" data-hls-src=\"{}\"", esc(url))
            } else {
                // `poster` is the rendered attribute; empty means no image poster.
                format!(" src=\"{}\"", esc(&crate::library::card::first_frame_src(url, &poster)))
            };
            // preload=metadata helps progressive MP4s show a first frame when
            // no image poster is available (PHP parity).
            cells.push(format!(
                "<video class=\"media-video\"{} controls loop playsinline preload=\"metadata\"{} referrerpolicy=\"no-referrer\"></video>",
                source,
                poster
            ));
        } else if atype == "model" {
            let alt = att
                .get("description")
                .and_then(|v| v.as_str())
                .map(str::trim)
                .unwrap_or("");
            cells.push(crate::library::card::model_cell(url, alt));
        } else if atype == "audio" {
            cells.push(format!(
                "<div class=\"media-audio-card\" role=\"group\" aria-label=\"Audio post\"><img class=\"media-audio-art\" src=\"/api/assets/audio-post-default.jpg\" alt=\"\" loading=\"lazy\" decoding=\"async\"><audio class=\"media-audio\" src=\"{}\" controls preload=\"metadata\"></audio></div>",
                esc(url)
            ));
        } else {
            cells.push(format!(
                "<button type=\"button\" class=\"media-lightbox-trigger\" data-full=\"{u}\" title=\"View image\"><img src=\"{u}\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\" decoding=\"async\"></button>",
                u = esc(url)
            ));
        }
    }
    if cells.is_empty() {
        return String::new();
    }
    let n = cells.len();
    // `media-count-N` matches PHP timeline CSS (grid + single-video min-height).
    format!(
        "<div class=\"media-row media-count-{n}\">{}</div>",
        cells.join("")
    )
}

/// PHP `admin_poll_block_html` markup. Options come from `status.poll`, filled
/// at paint time from `masto_polls` so a warm hydrate envelope can stay stale.
fn poll_block_html(st: &Value, from: &str) -> String {
    let Some(poll) = st.get("poll").filter(|v| v.is_object()) else {
        return String::new();
    };
    let Some(options) = poll.get("options").and_then(|v| v.as_array()) else {
        return String::new();
    };
    let mut opts: Vec<(String, i64)> = Vec::new();
    for opt in options {
        let title = opt
            .get("title")
            .and_then(|v| v.as_str())
            .or_else(|| opt.get("name").and_then(|v| v.as_str()))
            .unwrap_or("")
            .trim();
        if title.is_empty() {
            continue;
        }
        let votes = opt
            .get("votes_count")
            .and_then(|v| v.as_i64())
            .unwrap_or(0);
        opts.push((title.to_string(), votes));
    }
    if opts.is_empty() {
        return String::new();
    }
    let poll_id = poll
        .get("id")
        .and_then(|v| v.as_i64())
        .or_else(|| {
            poll.get("id")
                .and_then(|v| v.as_str())
                .and_then(|s| s.parse::<i64>().ok())
        })
        .unwrap_or(0);
    let expired = json_flag(poll, "expired");
    let voted = json_flag(poll, "voted");
    let multiple = json_flag(poll, "multiple");
    // The viewer's choices (remote polls attach them; local ones send none).
    let own_votes: Vec<i64> = poll
        .get("own_votes")
        .and_then(|v| v.as_array())
        .map(|a| a.iter().filter_map(|v| v.as_i64()).collect())
        .unwrap_or_default();
    let mut votes_count = poll
        .get("votes_count")
        .and_then(|v| v.as_i64())
        .unwrap_or(0);
    if votes_count <= 0 {
        votes_count = opts.iter().map(|(_, n)| *n).sum();
    }
    let voters_count = poll
        .get("voters_count")
        .and_then(|v| v.as_i64())
        .unwrap_or(0);
    let note_id = st
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| st.get("url").and_then(|v| v.as_str()))
        .unwrap_or("")
        .trim_end_matches('/');
    let show_results = expired || voted || poll_id <= 0;
    let can_vote = poll_id > 0 && !expired && !voted && note_id.starts_with("https://");
    let return_view = {
        let raw = from.trim();
        if raw.is_empty() { "home" } else { raw }
    };
    let label = if expired {
        "Poll · closed"
    } else if voted {
        "Poll · voted"
    } else {
        "Poll"
    };
    let mut html = format!(
        "<div class=\"poll-block\" data-note-id=\"{}\"{}>",
        esc(note_id),
        if poll_id > 0 {
            format!(" data-poll-id=\"{poll_id}\"")
        } else {
            String::new()
        }
    );
    html.push_str(&format!("<span class=\"poll-label\">{}</span>", esc(label)));
    if can_vote {
        let input_type = if multiple { "checkbox" } else { "radio" };
        html.push_str(&format!(
            "<form method=\"post\" action=\"?view={view}\" class=\"poll-vote-form\">\
             <input type=\"hidden\" name=\"action\" value=\"poll_vote\">\
             <input type=\"hidden\" name=\"poll_id\" value=\"{poll_id}\">\
             <input type=\"hidden\" name=\"note_id\" value=\"{note}\">\
             <input type=\"hidden\" name=\"return_view\" value=\"{view}\">",
            view = esc(return_view),
            note = esc(note_id),
        ));
        for (i, (title, _)) in opts.iter().enumerate() {
            html.push_str(&format!(
                "<label class=\"poll-opt poll-opt--vote\"><input type=\"{input_type}\" name=\"choices[]\" value=\"{i}\"><span>{}</span></label>",
                esc(title)
            ));
        }
        html.push_str(
            "<button class=\"btn btn-ghost\" type=\"submit\" style=\"margin-top:.4rem;padding:.3rem .7rem;font-size:.82rem\">Vote</button></form>",
        );
    } else {
        for (i, (title, votes)) in opts.iter().enumerate() {
            let pct = if show_results && votes_count > 0 {
                ((*votes as f64 / votes_count as f64) * 100.0).round() as i64
            } else {
                0
            };
            let own = own_votes.contains(&(i as i64));
            html.push_str(&format!(
                "<div class=\"poll-opt{}{}\"><div class=\"poll-opt-bar\" style=\"width:{pct}%\"></div><span class=\"poll-opt-text\">{}</span>{}",
                if show_results { " poll-opt--result" } else { "" },
                if own { " poll-opt--own" } else { "" },
                esc(title),
                if own { "<span class=\"poll-opt-own\" title=\"Your vote\">✓</span>" } else { "" }
            ));
            if show_results {
                html.push_str(&format!(
                    "<span class=\"poll-opt-count\">{pct}% · {votes}</span>"
                ));
            }
            html.push_str("</div>");
        }
    }
    let mut meta = Vec::new();
    if show_results {
        meta.push(format!(
            "{votes_count} vote{}",
            if votes_count == 1 { "" } else { "s" }
        ));
        if voters_count > 0 {
            meta.push(format!(
                "{voters_count} voter{}",
                if voters_count == 1 { "" } else { "s" }
            ));
        }
    }
    if let Some(when) = poll.get("expires_label").and_then(|v| v.as_str()) {
        let when = when.trim();
        if !when.is_empty() {
            meta.push(when.to_string());
        }
    }
    if !meta.is_empty() {
        html.push_str(&format!(
            "<div class=\"poll-meta\">{}</div>",
            esc(&meta.join(" · "))
        ));
    }
    html.push_str("</div>");
    html
}

/// Render the canonical VAAK/Wafrn Ask wire fragment as one timeline card.
/// Ask answers are ordinary Notes whose content starts with an asker/`asked`
/// paragraph and a blockquote; without this normalization the lean painter
/// flattens the question and answer into one undifferentiated paragraph.
fn ask_card_parts(content: &str) -> Option<(String, String)> {
    let re = regex::Regex::new(
        r#"(?is)^\s*<p[^>]*>(.*?)\s*<a[^>]*>asked</a>\s*</p>\s*<blockquote[^>]*>(.*?)</blockquote>\s*(.*)$"#,
    ).ok()?;
    // Wafrn's own Note HTML (utils/activitypub/postToJSONLD.ts): the asker
    // is plain text, `@user@host` or `anonymous`, with no link on "asked".
    let wafrn = regex::Regex::new(
        r#"(?is)^\s*<p[^>]*>\s*(anonymous|@[^\s<]+)\s+asked\s*</p>\s*<blockquote[^>]*>(.*?)</blockquote>\s*(.*)$"#,
    ).ok()?;
    let (header, question, answer) = if let Some(caps) = re.captures(content.trim()).or_else(|| wafrn.captures(content.trim())) {
        let header = strip_tags(caps.get(1)?.as_str()).trim().to_string();
        let question = html_entity_decode_basic(strip_tags(caps.get(2)?.as_str()).trim());
        let answer = html_entity_decode_basic(&strip_tags(caps.get(3).map(|m| m.as_str()).unwrap_or(""))).trim().to_string();
        (header, question, strip_wafrn_ask_footer(&answer))
    } else {
        // Wafrn's federated form is often plain text after ActivityPub
        // normalization: "@asker@host asked\n\nquestion\n\nanswer".
        // Block boundaries become line breaks first, or `<p>anonymous asked
        // </p><p>question</p>` would flatten onto one line and never match.
        let blocks = regex::Regex::new(r"(?i)</?(?:p|blockquote|div)[^>]*>|<br\s*/?>").ok()?;
        let broken = blocks.replace_all(content, "\n\n");
        let plain = html_entity_decode_basic(&strip_tags(&broken));
        let plain = regex::Regex::new(r"[ \t]*\n[ \t\n]*\n[ \t]*").ok()?.replace_all(&plain, "\n\n").into_owned();
        let compact = regex::Regex::new(r"(?is)^\s*(.{1,240}?)\s+asked\s*\n+(.+)$").ok()?;
        let caps = compact.captures(plain.trim())?;
        let header = caps.get(1)?.as_str().trim().to_string();
        let anonymous = header.trim().eq_ignore_ascii_case("anonymous");
        if !header.contains('@') && !anonymous { return None; }
        let rest = caps.get(2)?.as_str().trim();
        let (question, answer) = if let Some((q, a)) = rest.split_once("\n\n") {
            (q.trim().to_string(), a.trim().to_string())
        } else {
            (rest.to_string(), String::new())
        };
        (header, question, strip_wafrn_ask_footer(&answer))
    };
    if header.is_empty() || question.is_empty() {
        return None;
    }
    let card = ask_question_card("", &ask_label_block("", &header, ""), &question);
    Some((card, answer))
}

/// Wafrn ends federated asks with "To properly see this ask, check the post
/// in the original instance". The card already shows the ask.
fn strip_wafrn_ask_footer(answer: &str) -> String {
    let Ok(re) = regex::Regex::new(
        r"(?is)\s*To properly see this ask,\s*check the post in the original instance\.?\s*$",
    ) else {
        return answer.trim().to_string();
    };
    re.replace(answer, "").trim().to_string()
}

fn ask_host_from_url(url: &str) -> String {
    let rest = url
        .trim()
        .strip_prefix("https://")
        .or_else(|| url.trim().strip_prefix("http://"))
        .unwrap_or("");
    let host = rest.split(['/', '?', '#']).next().unwrap_or("");
    let host = host.split('@').next_back().unwrap_or(host);
    host.split(':').next().unwrap_or(host).to_ascii_lowercase()
}

fn ask_label_block(actor: &str, display: &str, handle: &str) -> String {
    let handle = handle.trim();
    let name = {
        let display = display.trim();
        if !display.is_empty() {
            display.to_string()
        } else if !handle.is_empty() {
            handle.to_string()
        } else {
            "Someone".to_string()
        }
    };
    let mut inner = esc(&name);
    if !handle.is_empty() && !name.eq_ignore_ascii_case(handle) {
        inner.push_str(
            " <span class=\"ask-handle\" style=\"font-weight:500;opacity:.85\">",
        );
        inner.push_str(&esc(handle));
        inner.push_str("</span>");
    }
    inner.push_str(" asked");
    if actor.starts_with("https://") {
        format!(
            "<a class=\"ask-label\" href=\"{}\" style=\"display:inline-block;font-weight:700;margin-bottom:.4rem;color:var(--primary,#ff70c7);text-decoration:none\">{}</a>",
            esc(actor.trim().trim_end_matches('/')),
            inner
        )
    } else {
        format!(
            "<div class=\"ask-label\" style=\"font-weight:700;margin-bottom:.4rem;color:var(--primary,#ff70c7)\">{}</div>",
            inner
        )
    }
}

fn ask_avatar_html(url: &str) -> String {
    if !url.starts_with("https://") {
        return String::new();
    }
    format!(
        "<img class=\"ask-avatar\" src=\"{}\" alt=\"\" width=\"32\" height=\"32\" loading=\"lazy\" referrerpolicy=\"no-referrer\" style=\"border-radius:50%;object-fit:cover;flex:0 0 auto\">",
        esc(url)
    )
}

fn ask_question_card(avatar_html: &str, label_html: &str, question: &str) -> String {
    format!(
        "<div class=\"ask-container\" style=\"display:flex;gap:.65rem;align-items:flex-start;margin:.35rem 0 .65rem;padding:.7rem .8rem;border:1px solid var(--primary,#ff70c7);border-radius:8px;background:var(--primary-dim,rgba(255,112,199,.12))\">{avatar}<div class=\"ask-body\" style=\"min-width:0;flex:1 1 auto\">{label}<blockquote class=\"ask-text\" style=\"margin:0;padding:.15rem 0 .15rem .75rem;border-left:3px solid var(--primary,#ff70c7);white-space:pre-wrap\">{question}</blockquote></div></div>",
        avatar = avatar_html,
        label = label_html,
        question = esc(question).replace('\n', "<br>")
    )
}

fn ask_card_from_status(status: &Value) -> Option<(String, String)> {
    let ask = status.get("vaak_ask")?.as_object()?;
    let question = ask.get("ask_question")?.as_str()?.trim();
    if question.is_empty() { return None; }
    let actor = ask.get("ask_actor").and_then(|v| v.as_str()).unwrap_or("").trim().trim_end_matches('/');
    let stamped_display = ask.get("asker_display").and_then(|v| v.as_str()).unwrap_or("").trim();
    let stamped_handle = ask.get("asker_handle").and_then(|v| v.as_str()).unwrap_or("").trim();
    let stamped_avatar = ask.get("asker_avatar").and_then(|v| v.as_str()).unwrap_or("").trim();
    let (display, handle, avatar) = if !stamped_display.is_empty()
        || !stamped_handle.is_empty()
        || !stamped_avatar.is_empty()
    {
        (
            stamped_display.to_string(),
            stamped_handle.to_string(),
            stamped_avatar.to_string(),
        )
    } else if actor.starts_with("https://") {
        let username = actor.rsplit('/').next().filter(|s| !s.is_empty()).unwrap_or("user");
        let host = ask_host_from_url(actor);
        let handle = if host.is_empty() {
            format!("@{username}")
        } else {
            format!("@{username}@{host}")
        };
        (
            username.to_string(),
            handle,
            "https://mkultra.monster/img/avatar/default.webp".to_string(),
        )
    } else {
        ("Someone".to_string(), String::new(), String::new())
    };
    let answer = ask.get("ask_answer").and_then(|v| v.as_str()).unwrap_or("").trim();
    let card = ask_question_card(
        &ask_avatar_html(&avatar),
        &ask_label_block(actor, &display, &handle),
        question,
    );
    let answer = if !answer.is_empty() {
        answer.to_string()
    } else if let Some((_baked_question, baked_answer)) = ask_card_parts(status.get("content").and_then(Value::as_str).unwrap_or("")) {
        // Imported/Wafrn bodies can already contain the question. Keep only
        // the parser's answer rather than duplicating that question card.
        baked_answer
    } else if status.get("uri").and_then(Value::as_str).is_some_and(|uri|uri.starts_with("https://mkultra.monster/users/")&&uri.contains("/notes/")) {
        // Local ap_asks has no stored answer field. Current normalized note
        // content is the answer; existing answer paint still sanitizes/links it.
        status.get("content").and_then(Value::as_str).unwrap_or("").trim().to_string()
    } else { String::new() };
    Some((card, answer))
}

/// Profile Asks paint the answer as the post body under the question card.
/// The timeline used to add a divider and a second quote bar around it.
fn ask_answer_html(answer: &str, from: &str) -> String {
    let answer = answer.trim();
    if answer.is_empty() {
        return String::new();
    }
    if content_looks_like_html(answer) {
        let prepared = prepare_feed_body_html(answer, from);
        return format!("<div class=\"body feed-body feed-body--html\">{prepared}</div>");
    }
    let linked = linkify_text_segment(&esc(answer), from);
    format!("<div class=\"body feed-body\" style=\"white-space:pre-wrap\">{linked}</div>")
}

/// Drop the Ice Cubes parent teaser (`↩` + up to 140 chars, then a blank line)
/// from a Mentions reply. The card already has "in reply to @user".
fn strip_mentions_reply_bake(content: &str) -> String {
    let trimmed = content.trim();
    if trimmed.is_empty() {
        return String::new();
    }
    let plain = strip_tags(trimmed);
    if !plain.trim().starts_with('↩') {
        return trimmed.to_string();
    }
    if let Some(rest) = drop_leading_reply_bake_paragraph(trimmed) {
        return rest;
    }
    if let Some(idx) = plain.find("\n\n") {
        let rest = plain[idx..].trim();
        if !rest.is_empty() {
            return rest.to_string();
        }
    }
    trimmed.to_string()
}

/// `<p>↩ parent…</p>` then the reply. Leave the content alone when nothing
/// remains, so a post that is only the teaser does not become a blank card.
fn drop_leading_reply_bake_paragraph(html: &str) -> Option<String> {
    let trim = html.trim_start();
    let lower = trim.to_ascii_lowercase();
    if !lower.starts_with("<p") {
        return None;
    }
    let close = lower.find("</p>")?;
    let first_plain = strip_tags(&trim[..close]);
    if !first_plain.trim().starts_with('↩') {
        return None;
    }
    let rest = trim[close + 4..].trim();
    if rest.is_empty() {
        return None;
    }
    Some(rest.to_string())
}

fn json_id(value: &Value) -> String {
    match value.get("id") {
        Some(Value::String(s)) => {
            let trimmed = s.trim().trim_end_matches('/');
            if trimmed.is_empty() {
                String::new()
            } else {
                trimmed.to_string()
            }
        }
        Some(Value::Number(n)) => n.to_string(),
        _ => String::new(),
    }
}

fn announce_event_id(status: &Value) -> String {
    match status.get("vaak_announce_event_id") {
        Some(Value::String(s)) => {
            let trimmed = s.trim().trim_end_matches('/');
            if trimmed.is_empty() || trimmed == "0" {
                String::new()
            } else {
                trimmed.to_string()
            }
        }
        Some(Value::Number(n)) => {
            let id = n.as_i64().unwrap_or(0);
            if id > 0 {
                id.to_string()
            } else {
                String::new()
            }
        }
        _ => String::new(),
    }
}

fn strip_open_attr(head: &str, name: &str) -> String {
    let needle = format!(" {name}=\"");
    let Some(start) = head.find(&needle) else {
        return head.to_string();
    };
    let val_start = start + needle.len();
    let Some(end_rel) = head[val_start..].find('"') else {
        return head.to_string();
    };
    let end = val_start + end_rel + 1;
    format!("{}{}", &head[..start], &head[end..])
}

fn rewrite_open_attr(head: &str, name: &str, value: &str) -> String {
    let safe = value.replace(['"', '<', '>'], "");
    let stripped = strip_open_attr(head, name);
    if safe.is_empty() {
        return stripped;
    }
    format!("{stripped} {name}=\"{safe}\"")
}

/// A boost card's identity is the boost, not the original post. PHP emits the
/// same `boost:` key, status id, and announce id.
pub(crate) fn retarget_boost_card(
    html: String,
    boost_id: &str,
    announce_id: &str,
    sort_ts: i64,
) -> String {
    let boost_id = boost_id.trim().trim_end_matches('/');
    let announce_id = announce_id.trim().trim_end_matches('/');
    if boost_id.is_empty() && announce_id.is_empty() {
        return html;
    }
    let Some(start) = html.find("<article") else {
        return html;
    };
    let Some(rel) = html[start..].find('>') else {
        return html;
    };
    let gt = start + rel;
    let key = if !boost_id.is_empty() {
        format!("boost:{boost_id}")
    } else {
        format!("boost:{announce_id}")
    };
    let mut head = html[start..gt].to_string();
    head = rewrite_open_attr(&head, "data-timeline-key", &key);
    head = strip_open_attr(&head, "data-note-id");
    if !boost_id.is_empty() {
        head = rewrite_open_attr(&head, "data-status-id", boost_id);
    } else {
        head = strip_open_attr(&head, "data-status-id");
    }
    if !announce_id.is_empty() {
        head = rewrite_open_attr(&head, "data-announce-id", announce_id);
    }
    if sort_ts > 0 {
        head = rewrite_open_attr(&head, "data-sort", &sort_ts.to_string());
    }
    let mut out = String::with_capacity(html.len() + 32);
    out.push_str(&html[..start]);
    out.push_str(&head);
    out.push_str(&html[gt..]);
    out
}

/// Lean Mentions nest HTML — classes match PHP `notif-status-embed` chrome.
/// Full post actions (reply, quote, boost, like, bookmark). Overflow needs a
/// viewer actor; [`paint_lean_embed_from`] is the path that has one.
pub fn paint_lean_embed(status: &Value, hide_header: bool) -> String {
    paint_lean_embed_from(status, hide_header, "mentions", "", true)
}

/// Logs a status that breaks the shared timeline contract (non-https media,
/// an empty poll, a quote whose media won't paint) instead of letting the card
/// silently lose it. Painting continues either way.
pub(crate) fn warn_card_contract(status: &Value, surface: &str) {
    for violation in vaak_types::check_timeline_status(status) {
        let uri = status.get("uri").and_then(Value::as_str).unwrap_or("");
        tracing::warn!(surface, uri, %violation, "card breaks the timeline contract");
    }
}

/// Lean status card HTML with `from=` deep-link context (Mentions nest or Home fill).
///
/// `show_actions` is false for a post nested inside a quote-boost. The action
/// bar belongs to the quoting post, on Notifications and on timelines.
pub fn paint_lean_embed_from(
    status: &Value,
    hide_header: bool,
    from: &str,
    viewer_actor: &str,
    show_actions: bool,
) -> String {
    // Flattened quote files live on the parent until paint. Rehome a clone so
    // the quoted card owns them and the caller's status JSON stays put.
    let rehomed_status = if status.get("quote").is_some_and(Value::is_object)
        || status.get("vaak_quote_preview").is_some_and(Value::is_object)
    {
        let mut cloned = status.clone();
        crate::quote_media::rehome_flattened_quote_media(&mut cloned);
        Some(cloned)
    } else {
        None
    };
    let status = rehomed_status.as_ref().unwrap_or(status);
    // A nested quote (show_actions false) is checked with its outer card.
    if show_actions {
        warn_card_contract(status, from);
    }
    let account = status.get("account").cloned().unwrap_or(Value::Null);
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
    let actor_ref = account
        .get("uri")
        .and_then(|v| v.as_str())
        .or_else(|| account.get("url").and_then(|v| v.as_str()))
        .unwrap_or("");
    // Custom emoji come from hydrate (status_emoji::attach_custom_emojis).
    let body_emoji = vaak_types::emoji::status_emoji_map(status);
    let name_emoji = vaak_types::emoji::account_emoji_map(&account);
    let mut display_html = crate::library::body::emojis(display, &name_emoji, true);
    if remote_bot_badge_due(&account, display) {
        display_html.push_str(" <span class=\"automated-badge\" title=\"Automated account\" aria-label=\"Automated account\">🤖</span>");
    }
    let uri_owned = resolvable_status_uri(status);
    let uri = uri_owned.as_str();
    let created = status
        .get("created_at")
        .and_then(|v| v.as_str())
        .unwrap_or("");
    let when = relative_time(created);
    let raw_content = status.get("content").and_then(|v| v.as_str()).unwrap_or("");
    // Mentions nests already show "in reply to @user". Legacy envelopes baked a
    // parent teaser into content; do not paint that twice.
    let baked_content = if hide_header && from == "mentions" {
        strip_mentions_reply_bake(raw_content)
    } else {
        raw_content.to_string()
    };
    let content_html = baked_content.as_str();
    let plain = strip_tags(content_html).trim().to_string();
    let spoiler = status
        .get("spoiler_text")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim();
    let sensitive = status
        .get("sensitive")
        .and_then(|v| v.as_bool())
        .unwrap_or(false)
        || !spoiler.is_empty();
    let bsky = is_bsky(status, acct, uri);
    let visibility = status
        .get("visibility")
        .and_then(|v| v.as_str())
        .unwrap_or("public");
    let rss = status
        .get("source")
        .and_then(|v| v.as_str())
        .map(|v| v.eq_ignore_ascii_case("rss"))
        .unwrap_or(false);
    // Bluesky has no audience levels (every post is world-readable); RSS
    // items are feed entries, not posts with an audience.
    let vis_badge = if rss {
        String::new()
    } else {
        vaak_types::visibility_badge_html(if bsky { "public" } else { visibility })
    };
    let hover_meta = if rss {
        format!(
            " data-profile-hover-source=\"rss\" data-profile-hover-label=\"{}\"",
            esc(if display.is_empty() { acct } else { display })
        )
    } else {
        String::new()
    };

    let mut article_classes = String::from("tweet");
    if hide_header {
        article_classes.push_str(" tweet-embed-nohd");
    }
    if bsky {
        article_classes.push_str(" tweet-bsky");
    }

    // Stable identity attrs for client newer=1 / scroll dedupe (PHP parity:
    // data-rss-item on shared cards). Lean paint historically omitted these, so
    // PHP-rendered newer polls of the same RSS item slipped past textContent keys.
    let mut article_attrs = String::new();
    let rss_item_id = status
        .get("vaak_rss_item_id")
        .and_then(|v| v.as_i64())
        .filter(|n| *n > 0)
        .or_else(|| {
            status
                .get("id")
                .and_then(|v| v.as_str())
                .and_then(|id| id.strip_prefix("rss:")?.parse::<i64>().ok())
                .filter(|n| *n > 0)
        });
    if let Some(rid) = rss_item_id {
        article_attrs.push_str(&format!(
            " data-rss-item=\"{rid}\" data-timeline-key=\"rss:{rid}\""
        ));
    } else if bsky {
        // data-bsky-uri is an at:// fallback for the click handler. HTTPS
        // permalinks stay on the button's data-object-ref, not this attribute.
        let at = bsky_at_uri(status, uri);
        if at.starts_with("at://") {
            article_attrs.push_str(&format!(" data-bsky-uri=\"{}\"", esc(&at)));
        }
        // Wafrn (and other dual-publishers) twin: the browser treats the
        // fediverse copy's id as already seen when this card is on screen.
        if let Some(twin) = status
            .get("vaak_fedi_twin")
            .and_then(Value::as_str)
            .filter(|twin| twin.starts_with("https://"))
        {
            article_attrs.push_str(&format!(" data-fedi-twin=\"{}\"", esc(twin)));
        }
        if uri.starts_with("at://") {
            article_attrs.push_str(&format!(" data-timeline-key=\"bsky:{}\"", esc(uri)));
        } else {
            let sid = json_id(status);
            if !sid.is_empty() {
                article_attrs.push_str(&format!(" data-timeline-key=\"{}\"", esc(&sid)));
            } else if at.starts_with("at://") {
                article_attrs.push_str(&format!(" data-timeline-key=\"bsky:{}\"", esc(&at)));
            }
        }
    } else {
        let sid = json_id(status);
        if !sid.is_empty() {
            article_attrs.push_str(&format!(" data-timeline-key=\"{}\"", esc(&sid)));
        }
    }
    // The other painter may lead with the URI or the local id. Carry both so
    // the browser can drop a poll row that is already on screen.
    let sid = json_id(status);
    if !sid.is_empty() && !article_attrs.contains(" data-status-id=\"") {
        article_attrs.push_str(&format!(" data-status-id=\"{}\"", esc(&sid)));
    }
    let note_id = uri.trim().trim_end_matches('/');
    if !note_id.is_empty() && !article_attrs.contains(" data-note-id=\"") {
        article_attrs.push_str(&format!(" data-note-id=\"{}\"", esc(note_id)));
    }
    let sort_ts = crate::timeline::status_created_ts(status);
    if sort_ts > 0 && !article_attrs.contains(" data-sort=\"") {
        article_attrs.push_str(&format!(" data-sort=\"{sort_ts}\""));
    }
    // A headerless embed (the notification row is its header) has no
    // timestamp link, so it carries a hidden one: the browser opens it when
    // the card is clicked or tapped (vaak-03.js post card handler).
    let mut open_link = String::new();
    if hide_header && !uri.is_empty() {
        if let Some(open) = status
            .get("url")
            .and_then(|v| v.as_str())
            .filter(|u| u.starts_with("https://") && crate::nostr::render::is_nostr_status(status))
        {
            open_link = format!(
                "<a class=\"tweet-open-link\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\" hidden tabindex=\"-1\" aria-hidden=\"true\"></a>",
                esc(open)
            );
        } else {
            let from_q = if from.is_empty() { "mentions" } else { from };
            let open = crate::library::actions::in_app_status_href(&status_open_ref(status, uri), from_q);
            if !open.is_empty() && open != "#" {
                open_link = format!(
                    "<a class=\"tweet-open-link\" href=\"{}\" hidden tabindex=\"-1\" aria-hidden=\"true\"></a>",
                    esc(&open)
                );
            }
        }
    }

    let mut inner = open_link;

    if !hide_header {
        let av = if avatar.starts_with("https://") {
            avatar
        } else {
            "https://mkultra.monster/img/avatar/default.webp"
        };
        let from_q = if from.is_empty() { "mentions" } else { from };
        let profile_href = if actor_ref.starts_with("https://") {
            format!(
                "?view=remote_profile&actor={}&from={}",
                urlencoding_encode(actor_ref),
                urlencoding_encode(from_q)
            )
        } else {
            String::new()
        };
        // Nostr authors have no VAAK profile page: name and avatar open
        // their profile on Nostr (njump) in a new tab instead.
        let nostr_profile = nostr_profile_url(status, &account);
        let av_img = format!(
            "<img class=\"tweet-av\" src=\"{}\" alt=\"\" width=\"40\" height=\"40\" loading=\"lazy\" decoding=\"async\" referrerpolicy=\"no-referrer\" onerror=\"this.onerror=null;this.src='https://mkultra.monster/img/avatar/default.webp'\" data-profile-hover-actor=\"{}\"{}>",
            esc(av),
            esc(actor_ref),
            hover_meta
        );
        let av_block = if let Some(open) = nostr_profile {
            format!(
                "<a href=\"{0}\" target=\"_blank\" rel=\"noopener noreferrer\" aria-label=\"Open profile on Nostr\" data-profile-hover-actor=\"{0}\" data-profile-hover-source=\"nostr\" style=\"text-decoration:none\">{1}</a>",
                esc(open),
                av_img.replace(&format!(" data-profile-hover-actor=\"{}\"", esc(actor_ref)), "")
            )
        } else if !profile_href.is_empty() {
            format!(
                "<a href=\"{}\" data-profile-hover-actor=\"{}\"{} style=\"text-decoration:none\">{}</a>",
                esc(&profile_href),
                esc(actor_ref),
                hover_meta,
                av_img
            )
        } else {
            av_img
        };
        let who = if let Some(open) = nostr_profile {
            format!(
                "<a class=\"who\" href=\"{0}\" target=\"_blank\" rel=\"noopener noreferrer\" data-profile-hover-actor=\"{0}\" data-profile-hover-source=\"nostr\" style=\"color:inherit;text-decoration:none\">{1}</a><a class=\"meta\" href=\"{0}\" target=\"_blank\" rel=\"noopener noreferrer\" data-profile-hover-actor=\"{0}\" data-profile-hover-source=\"nostr\" style=\"color:var(--muted);text-decoration:none\"> @{2}</a>",
                esc(open),
                display_html,
                esc(acct)
            )
        } else if !profile_href.is_empty() {
            format!(
                "<a class=\"who\" href=\"{}\" data-profile-hover-actor=\"{}\"{} style=\"color:inherit;text-decoration:none\">{}</a><a class=\"meta\" href=\"{}\" data-profile-hover-actor=\"{}\"{} style=\"color:var(--muted);text-decoration:none\"> @{}</a>",
                esc(&profile_href),
                esc(actor_ref),
                hover_meta,
                display_html,
                esc(&profile_href),
                esc(actor_ref),
                hover_meta,
                esc(acct)
            )
        } else {
            format!(
                "<span class=\"who\">{}</span><span class=\"meta\"> @{}</span>",
                display_html,
                esc(acct)
            )
        };
        // Network source tags (Bluesky / RSS) omitted — they only crowded the header.
        let nostr_url = status
            .get("url")
            .and_then(|v| v.as_str())
            .filter(|u| u.starts_with("https://") && crate::nostr::render::is_nostr_status(status));
        let when_html = if when.is_empty() {
            String::new()
        } else if let Some(open) = nostr_url {
            format!(
                "<a class=\"meta tweet-time\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\" title=\"Open on Nostr\"> · {}</a>",
                esc(open),
                esc(&when)
            )
        } else if !uri.is_empty() {
            let status_href = crate::library::actions::in_app_status_href(&status_open_ref(status, uri), from_q);
            format!(
                "<a class=\"meta tweet-time\" href=\"{}\" title=\"Open post\"> · {}</a>",
                esc(&status_href),
                esc(&when)
            )
        } else {
            format!("<span class=\"meta\"> · {}</span>", esc(&when))
        };
        inner.push_str(&format!(
            "<div class=\"tweet-hd\">{av}<div class=\"tweet-hd-main tweet-hd-main--fedi\"><div>{who}{when}</div></div>{vis}</div>",
            av = av_block,
            who = who,
            when = when_html,
            vis = vis_badge
        ));
    } else {
        // Nest chips: keep audience only (no Bluesky/RSS network badges).
        let chips = vis_badge;
        if !chips.is_empty() {
            inner.push_str(&format!(
                "<div class=\"meta meta-row tweet-embed-chips\" style=\"margin:.15rem 0 .35rem\">{chips}</div>"
            ));
        }
    }

    let mut body_inner = String::new();
    // Keep reply-shaped cards visibly threaded even when their parent was
    // hydrated on a different page (or is remote and cache-only).
    body_inner.push_str(&paint_reply_context(status, from));
    // Prefer original status HTML (mentions/hashtags/links + correct entities).
    // strip_tags+esc dropped <a> and double-encoded &#039; / &quot; into visible codes (0.7.13).
    // 0.7.14: rewrite anchors in-app, linkify bare URLs, tighten breaks, paint OG cards.
    let facet_html = apply_bsky_facet_anchors(content_html.trim(), status);
    let content_trim = facet_html.as_str();
    let poll_html = poll_block_html(status, from);
    // Local poll posts store the sentinel "(poll)" when the question text is empty.
    let poll_sentinel = !poll_html.is_empty() && plain.trim() == "(poll)";
    if poll_sentinel {
        // The poll block below is the post.
    } else if let Some((ask_html, answer)) = ask_card_from_status(status)
        .or_else(|| ask_card_parts(content_trim))
    {
        body_inner.push_str(&ask_html);
        body_inner.push_str(&ask_answer_html(&answer, from));
    } else if content_looks_like_html(content_trim) {
        let prepared = emoji_text_nodes(&prepare_feed_body_html(content_trim, from), &body_emoji);
        let prepared = crate::tag_fold::fold(&prepared);
        body_inner.push_str(&format!(
            "<div class=\"body feed-body feed-body--html\">{prepared}</div>"
        ));
    } else if !plain.is_empty() {
        let linked = emoji_text_nodes(&linkify_text_segment(&esc(&plain), from), &body_emoji);
        let linked = crate::tag_fold::fold(&linked);
        body_inner.push_str(&format!(
            "<div class=\"body feed-body\" style=\"white-space:pre-wrap\">{linked}</div>"
        ));
    }
    body_inner.push_str(&media_row_html(status));
    body_inner.push_str(&poll_html);
    body_inner.push_str(&paint_status_link_card(status));

    // Match PHP's degraded-card contract: a queued/partially hydrated object
    // must never collapse into an empty article. Media-only posts remain
    // paintable above; this message is only used when no body, media, quote,
    // or link card is available yet.
    if body_inner.trim().is_empty() && json_flag(status, "vaak_degraded") {
        let reason = status
            .get("vaak_degraded_reason")
            .and_then(|v| v.as_str())
            .unwrap_or("empty_shell");
        let message = match reason {
            "announce_only" | "boost_original_missing" => "Loading boosted post…",
            "half_parsed" => "This post only partially parsed on VAAK.",
            _ => "Loading post…",
        };
        body_inner.push_str(&format!(
            "<div class=\"body feed-body meta vaak-degraded\"><span class=\"vaak-degraded-status\">{}</span></div>",
            esc(message)
        ));
    }

    // Nested quote preview when present (lean — no link-card / poll / ask).
    if let Some(q_raw) = status
        .get("quote")
        .filter(|v| v.is_object())
        .or_else(|| status.get("vaak_quote_preview").filter(|v| v.is_object()))
    {
        // The quoted post is context. Its reply, boost, like, and overflow
        // rows stay on the quote-boost that contains it.
        let quote_from = if from.is_empty() { "mentions" } else { from };
        body_inner.push_str(&paint_nested_quote(status, q_raw, quote_from, viewer_actor));
    }

    // Older Bluesky envelopes used a synthetic warning as spoiler text.
    let generated_warning = bsky && json_flag(status, "vaak_bsky_sensitive") && spoiler == "Sensitive content";
    let auto_unblur = (spoiler.is_empty() || generated_warning) && json_flag(status, "_vaak_auto_unblur_sensitive");
    if sensitive && !auto_unblur && !body_inner.is_empty() {
        let label = if spoiler.is_empty() {
            "Sensitive content".to_string()
        } else {
            spoiler.to_string()
        };
        inner.push_str(&format!(
            "<details class=\"cw-gate\"><summary class=\"cw-summary\">{}</summary><div class=\"cw-body\">{}</div></details>",
            crate::library::body::emojis(&label, &body_emoji, true),
            body_inner
        ));
    } else {
        inner.push_str(&body_inner);
    }

    // Full action bar on Home / Local / Federated / profiles / outbox and
    // Notifications. PHP's notification cards expose the same interaction
    // set as timeline cards: reply, quote, boost, favourite, and bookmark.
    // Nested quotes pass show_actions=false so only the quote-boost is actionable.
    // The Open fallback is an action row too; a quoted post keeps its timestamp link.
    // Nostr cards keep their signed actions on every surface (Bookmarks too).
    if show_actions
        && (matches!(from, "home" | "local" | "feed" | "remote_profile" | "outbox" | "mentions")
            || crate::nostr::render::is_nostr_status(status))
    {
        inner.push_str(&paint_lean_timeline_actions(status, from, viewer_actor));
    } else if show_actions && !uri.is_empty() {
        let from_q = if from.is_empty() { "mentions" } else { from };
        let link_uri = status_open_ref(status, uri);
        inner.push_str(&format!("<div class=\"tweet-actions\">{}</div>",crate::library::actions::read_only_overflow(&link_uri,from_q,&remote_object_href(&link_uri,status.get("url").and_then(Value::as_str).unwrap_or("")))));
    }

    let wrap_class = if hide_header {
        "notif-status-embed notif-status-embed--nohd"
    } else {
        "notif-status-embed"
    };
    format!(
        "<div class=\"{wrap}\"><article class=\"{ac}\"{attrs}>{inner}</article></div>",
        wrap = wrap_class,
        ac = article_classes,
        attrs = article_attrs,
        inner = inner
    )
}

/// Lean Home feed card: boost chrome + status body (no notif-embed wrap).
#[allow(dead_code)] // public helper; call sites use opts with from/viewer
pub fn paint_lean_feed_card(status: &Value) -> String {
    paint_lean_feed_card_opts(status, "home", "")
}

/// Lean feed card with `from=` + viewer actor (own-post Delete/Edit/Pin overflow).
/// Nostr card actions, in the same order as other posts: reply, quote,
/// boost, like, bookmark, ⋯. The `data-nostr-*` buttons are wired by the
/// page script, which asks the signer extension to sign; the bookmark is a
/// VAAK-only `masto_bookmarks` row like an RSS bookmark.
/// A Nostr card's account opens on Nostr (njump), never a VAAK profile.
fn nostr_profile_url<'a>(status: &Value, account: &'a Value) -> Option<&'a str> {
    if !crate::nostr::render::is_nostr_status(status) {
        return None;
    }
    account.get("url").and_then(|v| v.as_str()).filter(|u| u.starts_with("https://"))
}

/// Follow / Unfollow on Nostr. `who` names the person in the label (empty
/// keeps the plain label); the browser keeps those labels when it flips the
/// button and names `toast_name` in the confirmation.
fn nostr_follow_item(pubkey: &str, following: bool, who: &str, toast_name: &str) -> String {
    if !crate::nostr::event::is_hex64(pubkey) {
        return String::new();
    }
    let (follow, unfollow) = if who.is_empty() {
        ("Follow on Nostr".to_string(), "Unfollow on Nostr".to_string())
    } else {
        (format!("Follow {who} on Nostr"), format!("Unfollow {who} on Nostr"))
    };
    let toast_name = if toast_name.is_empty() { who } else { toast_name };
    format!(
        "<button type=\"button\" class=\"menu-action\" data-nostr-act=\"{act}\" data-nostr-target=\"{pubkey}\" data-nostr-follow-label=\"{fl}\" data-nostr-unfollow-label=\"{ul}\" data-nostr-name=\"{tn}\">{label}</button>",
        act = if following { "unfollow" } else { "follow" },
        fl = esc(&follow),
        ul = esc(&unfollow),
        tn = esc(toast_name),
        label = esc(if following { &unfollow } else { &follow }),
    )
}

/// A display name short enough for a menu label, without `:emoji:` codes.
fn nostr_menu_name(raw: &str) -> String {
    let mut words: Vec<String> = Vec::new();
    for word in raw.split_whitespace() {
        let mut kept = String::new();
        let mut rest = word;
        // Drop :shortcode: runs (NIP-30 custom emoji paint as images elsewhere).
        while let Some(start) = rest.find(':') {
            let after = &rest[start + 1..];
            match after.find(':') {
                Some(end) if end > 0 && after[..end].chars().all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '-' || c == '+') => {
                    kept.push_str(&rest[..start]);
                    rest = &after[end + 1..];
                }
                _ => break,
            }
        }
        kept.push_str(rest);
        if !kept.is_empty() {
            words.push(kept);
        }
    }
    let name = words.join(" ");
    if name.chars().count() > 24 {
        format!("{}…", name.chars().take(23).collect::<String>().trim_end())
    } else {
        name
    }
}

fn nostr_card_actions(status: &Value, action_base: &str, from_q: &str) -> String {
    let hex = |key: &str| {
        status
            .get(key)
            .and_then(|v| v.as_str())
            .filter(|v| crate::nostr::event::is_hex64(v))
            .unwrap_or("")
            .to_string()
    };
    let note = hex("vaak_nostr_event_id");
    let author = hex("vaak_nostr_pubkey");
    let liked = json_flag(status, "vaak_nostr_liked");
    let reposted = json_flag(status, "vaak_nostr_reposted");
    let mine = json_flag(status, "vaak_nostr_mine");
    let bm = json_flag(status, "bookmarked");
    let zappable = json_flag(status, "vaak_nostr_zappable");
    let zap_sats = status.get("vaak_nostr_zap_sats").and_then(|v| v.as_i64()).unwrap_or(0);
    // Home only carries notes from people the viewer follows.
    let following = status.get("vaak_nostr_following").and_then(|v| v.as_bool()).unwrap_or(true);
    // Set by paint_lean_feed_card_opts on a Nostr repost: the reposter.
    let booster = status
        .get("vaak_nostr_booster")
        .filter(|b| b.get("pubkey").and_then(|v| v.as_str()).is_some_and(crate::nostr::event::is_hex64))
        .filter(|b| b.get("pubkey").and_then(|v| v.as_str()) != Some(author.as_str()));
    let account = status.get("account").cloned().unwrap_or(Value::Null);
    let author_url = nostr_profile_url(status, &account);
    let author_display = nostr_menu_name(
        account
            .get("display_name")
            .and_then(|v| v.as_str())
            .filter(|s| !s.trim().is_empty())
            .or_else(|| account.get("acct").and_then(|v| v.as_str()))
            .unwrap_or(""),
    );
    let fav_n = json_count(status, "favourites_count");
    let rb_n = json_count(status, "reblogs_count");
    let rp_n = json_count(status, "replies_count");
    let qt_n = json_count(status, "quotes_count");
    let has = |n: i64| if n > 0 { " has-count" } else { "" };
    let mut out = String::new();
    if !note.is_empty() {
        out.push_str(&format!(
            "<button type=\"button\" class=\"icon-btn{rp_has}\" data-nostr-act=\"reply\" data-nostr-target=\"{note}\" title=\"Reply on Nostr\" aria-label=\"Reply on Nostr{rp_label}\"><i class=\"ph ph-arrow-bend-up-left\" aria-hidden=\"true\"></i>{rp_count}</button>\
             <button type=\"button\" class=\"icon-btn{qt_has}\" data-nostr-act=\"quote\" data-nostr-target=\"{note}\" title=\"Quote on Nostr\" aria-label=\"Quote on Nostr{qt_label}\"><i class=\"ph ph-quotes\" aria-hidden=\"true\"></i>{qt_count}</button>",
            rp_has = has(rp_n),
            rp_label = count_suffix(rp_n),
            rp_count = action_count_html(rp_n),
            qt_has = has(qt_n),
            qt_label = count_suffix(qt_n),
            qt_count = action_count_html(qt_n),
        ));
        out.push_str(&format!(
            "<button type=\"button\" class=\"icon-btn{on}{rb_has}\" data-nostr-act=\"repost\" data-nostr-target=\"{note}\" data-eng-count=\"{rb_n}\" aria-pressed=\"{pressed}\" title=\"{label}\" aria-label=\"{label}\"><i class=\"ph ph-repeat\" aria-hidden=\"true\"></i>{rb_count}</button>",
            on = if reposted { " on" } else { "" },
            rb_has = has(rb_n),
            pressed = if reposted { "true" } else { "false" },
            label = if reposted { "Undo repost" } else { "Repost on Nostr" },
            rb_count = action_count_html(rb_n),
        ));
        // Zap sits where Bite sits on other posts (NIP-57, nostr::zap): only
        // when the author names a Lightning address. Own notes show the sats.
        if zappable && !mine {
            out.push_str(&format!(
                "<button type=\"button\" class=\"icon-btn\" data-nostr-act=\"zap\" data-nostr-target=\"{note}\" title=\"Zap (Lightning tip)\" aria-label=\"Zap\"><i class=\"ph ph-lightning\" aria-hidden=\"true\"></i></button>"
            ));
        } else if mine && zap_sats > 0 {
            out.push_str(&format!(
                "<span class=\"icon-btn has-count nostr-zap-total\" role=\"img\" title=\"{zap_sats} sats in zaps\" aria-label=\"{zap_sats} sats in zaps\"><i class=\"ph-fill ph-lightning\" aria-hidden=\"true\"></i>{count}</span>",
                count = action_count_html(zap_sats)
            ));
        }
        out.push_str(&format!(
            "<button type=\"button\" class=\"icon-btn{on}{fav_has}\" data-nostr-act=\"like\" data-nostr-target=\"{note}\" data-eng-count=\"{fav_n}\" aria-pressed=\"{pressed}\" title=\"{label}\" aria-label=\"{label}\"><i class=\"{icon} ph-heart\" aria-hidden=\"true\"></i>{fav_count}</button>",
            on = if liked { " on" } else { "" },
            fav_has = has(fav_n),
            fav_count = action_count_html(fav_n),
            pressed = if liked { "true" } else { "false" },
            label = if liked { "Unlike on Nostr" } else { "Like on Nostr" },
            icon = if liked { "ph-fill" } else { "ph" },
        ));
        let sid = format!("nostr:{note}");
        out.push_str(&interaction_form(
            action_base,
            if bm { "unbookmark_status" } else { "bookmark_status" },
            from_q,
            &sid,
            &sid,
            "",
            if bm { "icon-btn on" } else { "icon-btn" },
            if bm { "Bookmark folders" } else { "Bookmark (VAAK only)" },
            if bm { "Bookmark folders" } else { "Bookmark" },
            if bm {
                "<i class=\"ph-fill ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            } else {
                "<i class=\"ph ph-bookmark-simple\" aria-hidden=\"true\"></i>"
            },
            "",
            &format!(" data-bm-picker=\"{}\"", if bm { "1" } else { "0" }),
        ));
    }
    let open = status.get("url").and_then(|v| v.as_str()).unwrap_or("");
    let mut menu = String::new();
    if open.starts_with("https://") {
        menu.push_str(&format!(
            "<a class=\"menu-action\" href=\"{0}\" target=\"_blank\" rel=\"noopener noreferrer\">Open on Nostr</a>\
             <button type=\"button\" class=\"menu-action\" data-copy-value=\"{0}\" title=\"Copy link to post\">Copy link</button>",
            esc(open)
        ));
    }
    if mine && !note.is_empty() {
        menu.push_str(&format!(
            "<button type=\"button\" class=\"menu-action\" data-nostr-act=\"delete\" data-nostr-target=\"{note}\" style=\"color:var(--danger)\">Delete on Nostr</button>"
        ));
    } else if !author.is_empty() {
        // On a repost the menu names both people, so it is clear whose
        // profile opens and who gets followed.
        let author_name = booster.map(|_| author_display.clone()).unwrap_or_default();
        if let Some(open) = author_url {
            let label = if author_name.is_empty() { "Open profile on Nostr".to_string() } else { format!("Open {author_name}'s profile on Nostr") };
            menu.push_str(&format!(
                "<a class=\"menu-action\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">{}</a>",
                esc(open),
                esc(&label)
            ));
        }
        menu.push_str(&nostr_follow_item(&author, following, &author_name, ""));
        // Mute edits the viewer's NIP-51 list (signed like a follow); Hide
        // and the admin Block stay on VAAK. Report is NIP-56 on the note.
        menu.push_str(&format!(
            "<button type=\"button\" class=\"menu-action\" data-nostr-act=\"mute\" data-nostr-target=\"{author}\">Mute on Nostr</button>\
             <button type=\"button\" class=\"menu-action\" data-nostr-vaak=\"nostr_hide\" data-nostr-target=\"{author}\">Hide on VAAK</button>"
        ));
        if !note.is_empty() {
            menu.push_str(&format!(
                "<button type=\"button\" class=\"menu-action\" data-nostr-act=\"report\" data-nostr-target=\"{note}\">Report on Nostr</button>"
            ));
        }
        menu.push_str(&format!(
            "<button type=\"button\" class=\"menu-action nostr-admin-only\" data-nostr-vaak=\"nostr_block\" data-nostr-target=\"{author}\" style=\"color:var(--danger)\">Block on VAAK</button>"
        ));
    }
    if let Some(b) = booster {
        let name = nostr_menu_name(b.get("name").and_then(|v| v.as_str()).unwrap_or(""));
        let who = if name.is_empty() { "booster".to_string() } else { format!("booster {name}") };
        if let Some(open) = b.get("url").and_then(|v| v.as_str()).filter(|u| u.starts_with("https://")) {
            menu.push_str(&format!(
                "<a class=\"menu-action\" href=\"{}\" target=\"_blank\" rel=\"noopener noreferrer\">{}</a>",
                esc(open),
                esc(&format!("Open {who}'s profile on Nostr"))
            ));
        }
        let pk = b.get("pubkey").and_then(|v| v.as_str()).unwrap_or("");
        let b_following = b.get("following").and_then(|v| v.as_bool()).unwrap_or(true);
        if !json_flag(b, "mine") {
            menu.push_str(&nostr_follow_item(pk, b_following, &who, if name.is_empty() { "the booster" } else { &name }));
        }
    }
    if !mine && !author.is_empty() {
        // Nostr keys can go on moderation lists (hidden in VAAK).
        out.push_str(&vaak_types::list_add_button_html(&format!("nostr:{author}")));
    }
    if !menu.is_empty() {
        out.push_str(&format!(
            "<details class=\"post-action-menu\"><summary class=\"icon-btn\" title=\"More actions\" aria-label=\"More actions\">⋯</summary><div class=\"post-action-menu__body\">{menu}</div></details>"
        ));
    }
    out
}

pub fn paint_lean_feed_card_opts(status: &Value, from: &str, viewer_actor: &str) -> String {
    let from_q = if from.is_empty() { "home" } else { from };
    let mut st = status.clone();
    let outer_id = json_id(&st);
    let outer_announce = announce_event_id(&st);
    let outer_sort = crate::timeline::status_created_ts(&st);
    let mut boost_header = String::new();
    let content_empty = {
        let c = st.get("content").and_then(|v| v.as_str()).unwrap_or("");
        strip_tags(c).trim().is_empty()
    };
    if content_empty {
        if let Some(inner) = st.get("reblog").filter(|v| v.is_object()).cloned() {
            let booster = st.get("account").cloned().unwrap_or(Value::Null);
            let booster_acct = booster
                .get("acct")
                .and_then(|v| v.as_str())
                .unwrap_or("Someone");
            let booster_name = booster
                .get("display_name")
                .and_then(|v| v.as_str())
                .filter(|s| !s.is_empty())
                .unwrap_or(booster_acct);
            let boost_when = st
                .get("created_at")
                .and_then(|v| v.as_str())
                .map(relative_time)
                .unwrap_or_default();
            let booster_ref = booster
                .get("uri")
                .and_then(|v| v.as_str())
                .or_else(|| booster.get("url").and_then(|v| v.as_str()))
                .unwrap_or("");
            let booster_nostr = nostr_profile_url(&st, &booster);
            let booster_label = if let Some(open) = booster_nostr {
                format!(
                    "<a href=\"{0}\" target=\"_blank\" rel=\"noopener noreferrer\" data-profile-hover-actor=\"{0}\" data-profile-hover-source=\"nostr\" style=\"color:inherit;text-decoration:none\">{1}</a>",
                    esc(open),
                    esc(booster_name)
                )
            } else if booster_ref.starts_with("https://") {
                format!(
                    "<a href=\"?view=remote_profile&amp;actor={}&amp;from={}\" data-profile-hover-actor=\"{}\" style=\"color:inherit;text-decoration:none\">{}</a>",
                    urlencoding_encode(booster_ref),
                    urlencoding_encode(from_q),
                    esc(booster_ref),
                    esc(booster_name)
                )
            } else {
                esc(booster_name)
            };
            let when_bit = if boost_when.is_empty() {
                String::new()
            } else {
                format!(" · {}", esc(&boost_when))
            };
            boost_header = format!(
                "<div class=\"meta meta-row\" style=\"color:var(--primary)\"><i class=\"ph ph-repeat\" aria-hidden=\"true\"></i> {booster_label} boosted{when_bit}</div>"
            );
            let mut inner = inner;
            // A Nostr repost: hand the reposter to the card menu so it can
            // offer the booster's profile and follow next to the author's.
            let booster_pk = st.get("vaak_nostr_pubkey").and_then(|v| v.as_str()).unwrap_or("");
            if let (Some(open), true) = (booster_nostr, crate::nostr::event::is_hex64(booster_pk)) {
                inner["vaak_nostr_booster"] = serde_json::json!({
                    "pubkey": booster_pk,
                    "name": booster_name,
                    "url": open,
                    "following": st.get("vaak_nostr_following").and_then(|v| v.as_bool()).unwrap_or(true),
                    "mine": json_flag(&st, "vaak_nostr_mine"),
                });
            }
            st = inner;
        }
    }
    // Feed cards use the embed painter with header, then unwrap the outer embed div
    // so timeline items stay `<article class="tweet">` peers (matching PHP).
    // Boost chrome must live *inside* that article with class tweet-boost — wrapping
    // in a div breaks `.timeline-feed #timeline-items > article.tweet` separators.
    let painted = paint_lean_embed_from(&st, false, from_q, viewer_actor, true);
    let article = if let Some(start) = painted.find("<article") {
        if let Some(end) = painted.rfind("</article>") {
            painted[start..end + "</article>".len()].to_string()
        } else {
            painted
        }
    } else {
        painted
    };
    if boost_header.is_empty() {
        return article;
    }
    // Match PHP admin_render_masto_status_card: <article class="tweet tweet-boost">…
    let with_class = if let Some(idx) = article.find("class=\"tweet") {
        let mut s = String::with_capacity(article.len() + 16);
        s.push_str(&article[..idx]);
        s.push_str("class=\"tweet tweet-boost");
        s.push_str(&article[idx + "class=\"tweet".len()..]);
        s
    } else if let Some(gt) = article.find('>') {
        let mut s = String::with_capacity(article.len() + 32);
        s.push_str(&article[..gt]);
        s.push_str(" class=\"tweet tweet-boost\"");
        s.push_str(&article[gt..]);
        s
    } else {
        format!("<article class=\"tweet tweet-boost\">{article}</article>")
    };
    let boosted = if let Some(gt) = with_class.find('>') {
        let mut out = String::with_capacity(with_class.len() + boost_header.len());
        out.push_str(&with_class[..=gt]);
        out.push_str(&boost_header);
        out.push_str(&with_class[gt + 1..]);
        out
    } else {
        format!("<article class=\"tweet tweet-boost\">{boost_header}{with_class}</article>")
    };
    retarget_boost_card(boosted, &outer_id, &outer_announce, outer_sort)
}

/// Minimal URL-encode for query values (uri / actor).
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

pub async fn set_embed_html(
    redis: &mut redis::aio::MultiplexedConnection,
    key: &str,
    html: &str,
) -> Result<()> {
    let _: () = redis::cmd("SET")
        .arg(key)
        .arg(html)
        .arg("EX")
        .arg(EMBED_TTL_SECS)
        .query_async(redis)
        .await?;
    Ok(())
}

/// One round trip for the fragments of a page that was actually returned.
pub async fn set_embed_html_many(
    redis: &mut redis::aio::MultiplexedConnection,
    entries: &[(String, String)],
) -> Result<()> {
    if entries.is_empty() {
        return Ok(());
    }
    let mut pipe = redis::pipe();
    for (key, html) in entries {
        pipe.cmd("SET")
            .arg(key)
            .arg(html)
            .arg("EX")
            .arg(EMBED_TTL_SECS)
            .ignore();
    }
    let _: () = pipe.query_async(redis).await?;
    Ok(())
}

#[cfg(test)]
mod tests {
    #[test]
    fn posterless_video_gets_first_frame_fragment() {
        let bare = super::media_row_html(&serde_json::json!({"media_attachments":[{"type":"video","url":"https://media.example/v/clip.mp4"}]}));
        assert!(bare.contains(" src=\"https://media.example/v/clip.mp4#t=0.001\""), "{bare}");
        let masto = super::media_row_html(&serde_json::json!({"media_attachments":[{"type":"video","url":"https://m.example/original/clip.mp4"}]}));
        assert!(masto.contains(" src=\"https://m.example/original/clip.mp4\"") && masto.contains("poster=\"https://m.example/small/clip.png\""), "{masto}");
    }
    #[test]
    #[ignore = "finite painter timing comparison, no source or authority IO"]
    fn literal_regex_same_card_paint_cohort() {
        let inputs = (0..50).map(|i| serde_json::json!({
            "id": i.to_string(), "uri": format!("https://example.test/users/x/statuses/{i}"),
            "content": "<p dir=\"auto\">α &amp; β&nbsp;<br><br><br>second <a href=\"https://bsky.app/profile/x/post/y\">link</a></p><p><br></p>",
            "created_at":"2000-01-01T00:00:00Z", "visibility":"public",
            "account":{"acct":"x@example.test","display_name":"X","uri":"https://example.test/users/x","avatar":"https://example.test/a.png"},
            "media_attachments":[], "card":null
        })).collect::<Vec<_>>();
        let mut outputs = Vec::new();
        let mut timings = Vec::new();
        for legacy in [true, false] {
            LEGACY_LITERAL_REGEX.with(|v| v.set(legacy));
            let start = std::time::Instant::now();
            let html = inputs.iter().map(|s|super::paint_lean_feed_card_opts(s,"home","https://mkultra.monster/users/viewer")).collect::<Vec<_>>();
            timings.push(start.elapsed().as_micros()); outputs.push(html);
        }
        LEGACY_LITERAL_REGEX.with(|v| v.set(false));
        assert_eq!(outputs[0],outputs[1]);
        eprintln!("literal_regex_paint_cohort cards=50 exact_html=true legacy_us={} cached_us={}",timings[0],timings[1]);
    }

    use super::*;
    use serde_json::json;

    #[test]
    fn frag_key_parity_shape() {
        let k = frag_key(1, "https://example.com/a/", true, false, false, false, "");
        assert!(k.starts_with("vaak:notif-embed:v2:"));
        assert_eq!(k.len(), "vaak:notif-embed:v2:".len() + 64);
    }

    #[test]
    fn paint_renders_custom_emoji_in_body_name_and_cw() {
        let st = json!({
            "id": "1",
            "uri": "https://transfem.social/notes/asjpkdwk5a7i2ob1",
            "content": "<p>You're all wonderful :menhera_happy_hearts: <img alt=\":menhera_happy_hearts:\" src=\"https://x.test/a.png\"> :nope:</p>",
            "spoiler_text": "cw :menhera_happy_hearts:",
            "sensitive": true,
            "created_at": "2026-10-20T04:00:00.000Z",
            "emojis": [{"shortcode": "menhera_happy_hearts", "url": "https://cdn.transfem.social/e/m.webp"}],
            "account": {
                "acct": "ari@transfem.social",
                "display_name": "Ari :verifiedtrans: <b>",
                "uri": "https://transfem.social/users/9x",
                "emojis": [{"shortcode": "verifiedtrans", "url": "https://cdn.transfem.social/e/v.webp"}]
            },
            "media_attachments": []
        });
        let html = paint_lean_embed_from(&st, false, "home", "", true);
        let img = "<img class=\"custom-emoji\" src=\"https://cdn.transfem.social/e/m.webp\"";
        // Once in the body text, once in the CW label; the existing alt is untouched.
        assert_eq!(html.matches(img).count(), 2, "{html}");
        assert!(html.contains("alt=\":menhera_happy_hearts:\" src=\"https://x.test/a.png\""), "{html}");
        assert!(html.contains(":nope:"), "{html}");
        assert!(html.contains("src=\"https://cdn.transfem.social/e/v.webp\""), "{html}");
        assert!(html.contains("&lt;b&gt;") && !html.contains("Ari :verifiedtrans:"), "{html}");
    }

    #[test]
    fn paint_hides_header_and_keeps_html_body() {
        let st = json!({
            "id": "1",
            "uri": "https://example.com/users/x/notes/1",
            "content": "<p>hi <b>there</b> &amp; stuff</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "x@example.com",
                "display_name": "X <script>",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_embed(&st, true);
        assert!(html.contains("notif-status-embed--nohd"));
        assert!(html.contains("tweet-embed-nohd"));
        // Status HTML is painted as HTML (links/markup), not strip+esc plain.
        assert!(html.contains("<b>there</b>"));
        assert!(html.contains("&amp; stuff") || html.contains("& stuff"));
        assert!(!html.contains("<script>"));
        assert!(html.contains("title=\"Reply\""), "mention embed must keep reply: {html}");
        assert!(html.contains("reblog_status"), "mention embed must keep boost: {html}");
        assert!(html.contains("view=status") || html.contains("quote_object="), "{html}");
    }

    #[test]
    fn paint_keeps_links_and_avoids_double_escaped_entities() {
        let st = json!({
            "id": "1",
            "uri": "https://example.com/users/x/statuses/1",
            "content": "<p>&quot;whatever you do, don&#039;t look&quot; — <a href=\"https://example.com/u/bob\" class=\"mention\">@bob</a></p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "x",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(
            html.contains("class=\"mention\"") && html.contains("@bob"),
            "mention link must survive: {html}"
        );
        assert!(
            !html.contains("&amp;quot;") && !html.contains("&amp;#039;"),
            "must not double-escape entities into visible codes: {html}"
        );
        assert!(html.contains("&quot;") || html.contains('\"') || html.contains("whatever"));
        assert!(
            html.contains("class=\"meta tweet-time\"") && html.contains("title=\"Open post\""),
            "timestamp must deep-link to the status: {html}"
        );
    }

    #[test]
    fn header_shows_audience_top_right_for_every_level() {
        let card = |visibility: &str, uri: &str| {
            paint_lean_feed_card(&json!({
                "id": "1", "uri": uri, "visibility": visibility,
                "content": "<p>hi</p>", "created_at": "2026-10-05T05:00:00.000Z",
                "account": {"acct": "x", "display_name": "X", "avatar": "https://example.com/a.png",
                    "uri": "https://example.com/users/x"},
                "media_attachments": []
            }))
        };
        for (vis, label) in [("public", "Public"), ("unlisted", "Silent public"),
            ("private", "Followers-only"), ("local", "Local only")] {
            let html = card(vis, "https://example.com/users/x/statuses/1");
            let badge = vaak_types::visibility_badge_html(vis);
            assert!(html.contains(&format!("</div></div>{badge}</div>")), "{label} badge closes the header: {html}");
            assert_eq!(html.matches("title=\"Audience\"").count(), 1, "{html}");
        }
        let bsky = card("unlisted", "at://did:plc:abc/app.bsky.feed.post/1");
        assert!(bsky.contains("tweet-vis--public") && !bsky.contains("tweet-vis--unlisted"), "Bluesky is always Public: {bsky}");
    }

    #[test]
    fn prepare_rewrites_mentions_hashtags_and_bare_urls() {
        let html = concat!(
            "<p><span class=\"h-card\"><a href=\"https://hachyderm.io/users/sigsegv\" class=\"u-url mention\">@<span>sigsegv</span></a></span> ",
            "see <a href=\"https://mkultra.monster/tags/rust\" class=\"mention hashtag\" rel=\"tag\">#<span>rust</span></a> ",
            "and https://example.com/path.</p>"
        );
        let out = prepare_feed_body_html(html, "home");
        assert!(out.contains("view=remote_profile"), "mention in-app: {out}");
        assert!(out.contains("view=search") && out.contains("rust"), "hashtag search: {out}");
        assert!(out.contains("class=\"ext-link\"") && out.contains("https://example.com/path"), "bare url: {out}");
        assert!(!out.contains("<br><br>") && !out.contains("<br /><br"), "{out}");
    }

    #[test]
    fn profile_status_links_open_in_new_tab_but_home_links_stay_in_app() {
        let body = "<p>See <a href=\"https://mkultra.monster/users/x/statuses/42\">this post</a></p>";
        let profile = prepare_feed_body_html(body, "remote_profile");
        assert!(profile.contains("class=\"status-link\"") && profile.contains("target=\"_blank\""), "{profile}");
        let home = prepare_feed_body_html(body, "home");
        assert!(home.contains("class=\"status-link\"") && !home.contains("target=\"_blank\""), "{home}");
    }

    #[test]
    fn hyphenated_https_host_stays_one_link_and_backticks_become_code() {
        let raw = "https://doc.rust-lang.org/cargo/reference/timings.html";
        let out = linkify_text_segment(raw, "status");
        assert!(
            out.contains("href=\"https://doc.rust-lang.org/cargo/reference/timings.html\""),
            "{out}"
        );
        assert!(!out.contains("rust-https://"), "{out}");
        assert!(!out.contains("https://lang.org"), "{out}");
        let html = prepare_feed_body_html(
            "<p>run `cargo build --timings`. docs at <a href=\"https://doc.rust-lang.org/cargo/reference/timings.html\" target=\"_blank\" rel=\"nofollow noopener noreferrer\">https://doc.rust-lang.org/cargo/reference/timings.html</a></p>",
            "status",
        );
        assert!(html.contains("<code>cargo build --timings</code>"), "{html}");
        assert!(!html.contains("`cargo"), "{html}");
        assert!(
            html.contains("https://doc.rust-lang.org/cargo/reference/timings.html"),
            "{html}"
        );
        assert!(!html.contains("rust-https://"), "{html}");
        assert!(!html.contains("https://lang.org"), "{html}");
    }

    #[test]
    fn linkifies_scheme_less_host_paths_and_keeps_truncated_labels_plain() {
        let out = linkify_text_segment(
            "see bsky.app/profile/alice.bsky.social/post/3abc and skytrace.aly.town/profile/did:...",
            "home",
        );
        assert!(
            out.contains("bsky.app/profile/alice.bsky.social/post/3abc")
                && (out.contains("https://bsky.app/profile/alice.bsky.social/post/3abc")
                    || out.contains("https%3A%2F%2Fbsky.app%2Fprofile%2Falice.bsky.social%2Fpost%2F3abc")),
            "complete scheme-less url: {out}"
        );
        assert!(
            out.contains("skytrace.aly.town/profile/did:...")
                && !out.contains("skytrace.aly.town/profile/did\""),
            "truncated label must not become a fake url: {out}"
        );
        assert!(
            !out.contains("href=\"https://skytrace.aly.town"),
            "truncated label must stay plain: {out}"
        );
    }

    #[test]
    fn linkify_survives_multibyte_text_around_urls() {
        let curly = "5 Burning Questions We Have About the Ending of ‘Carrie’";
        let arrow = "↩ I like how Clearsky doesn't appear to work anymore";
        let mixed = "‘note’ bsky.app/profile/alice.bsky.social/post/3abc then skytrace.aly.town/profile/did:...";
        for sample in [curly, arrow, mixed] {
            let _ = linkify_text_segment(sample, "home");
            let _ = prepare_feed_body_html(&format!("<p>{sample}</p>"), "home");
        }
        let out = linkify_text_segment(mixed, "home");
        assert!(
            out.contains("https://bsky.app/profile/alice.bsky.social/post/3abc")
                || out.contains("https%3A%2F%2Fbsky.app%2Fprofile%2Falice.bsky.social%2Fpost%2F3abc"),
            "{out}"
        );
        assert!(!out.contains("href=\"https://skytrace.aly.town"), "{out}");
    }

    #[test]
    fn facet_uri_makes_truncated_bluesky_label_clickable() {
        let st = json!({
            "vaak_bsky_text": "see bsky.app/profile/maxm...",
            "vaak_bsky_facets": [{
                "index": {"byteStart": 4, "byteEnd": 28},
                "features": [{
                    "$type": "app.bsky.richtext.facet#link",
                    "uri": "https://bsky.app/profile/maxmuller94.bsky.social/post/3mlthxg6gjk2e"
                }]
            }]
        });
        let html = apply_bsky_facet_anchors("see bsky.app/profile/maxm...", &st);
        assert!(
            html.contains("href=\"https://bsky.app/profile/maxmuller94.bsky.social/post/3mlthxg6gjk2e\""),
            "{html}"
        );
        assert!(html.contains(">bsky.app/profile/maxm...</a>"), "{html}");
        assert!(!html.contains("href=\"https://bsky.app/profile/maxm..."), "{html}");
        let painted = paint_lean_embed_from(
            &json!({
                "id": "1",
                "uri": "at://did:plc:example/app.bsky.feed.post/abc",
                "content": "<p>see bsky.app/profile/maxm...</p>",
                "created_at": "2026-10-07T12:00:00.000Z",
                "account": {"acct": "fox.bsky.social", "display_name": "Fox", "url": "https://bsky.app/profile/fox.bsky.social"},
                "vaak_bsky_text": "see bsky.app/profile/maxm...",
                "vaak_bsky_facets": st["vaak_bsky_facets"]
            }),
            true,
            "mentions",
            "",
            true,
        );
        assert!(
            painted.contains("bsky.app/profile/maxm...</a>")
                && (painted.contains("https://bsky.app/profile/maxmuller94.bsky.social/post/3mlthxg6gjk2e")
                    || painted.contains("https%3A%2F%2Fbsky.app%2Fprofile%2Fmaxmuller94.bsky.social%2Fpost%2F3mlthxg6gjk2e")),
            "{painted}"
        );
        assert!(painted.contains("margin:0 0 0.45em") || !painted.contains("0.35em"), "{painted}");
    }

    #[test]
    fn bsky_youtube_facet_overshoot_links_visible_label() {
        let text = "watch youtube.com/watch?v=ujkD...";
        let st = json!({
            "vaak_bsky_text": text,
            "vaak_bsky_facets": [{
                "index": {"byteStart": 6, "byteEnd": text.len() + 3},
                "features": [{
                    "$type": "app.bsky.richtext.facet#link",
                    "uri": "https://youtube.com/watch?v=ujkD4SxPKOI&is=abc"
                }]
            }]
        });
        let html = apply_bsky_facet_anchors(text, &st);
        assert!(html.contains("href=\"https://youtube.com/watch?v=ujkD4SxPKOI&amp;is=abc\""), "{html}");
        assert!(html.contains(">youtube.com/watch?v=ujkD...</a>"), "{html}");
        let far = json!({
            "vaak_bsky_text": text,
            "vaak_bsky_facets": [{
                "index": {"byteStart": 6, "byteEnd": text.len() + 400},
                "features": [{
                    "$type": "app.bsky.richtext.facet#link",
                    "uri": "https://youtube.com/watch?v=ujkD4SxPKOI"
                }]
            }]
        });
        let plain = apply_bsky_facet_anchors(text, &far);
        assert!(!plain.contains("href=\"https://youtube.com"), "{plain}");
    }

    #[test]
    fn bsky_youtube_facet_paints_playable_card() {
        let st = json!({
            "id": "1",
            "uri": "at://did:plc:example/app.bsky.feed.post/abc",
            "content": "<p>youtube.com/watch?v=ujkD...</p>",
            "created_at": "2026-10-08T12:00:00.000Z",
            "account": {
                "acct": "fox.bsky.social",
                "display_name": "Fox",
                "url": "https://bsky.app/profile/fox.bsky.social"
            },
            "media_attachments": [],
            "vaak_bsky_text": "youtube.com/watch?v=ujkD...",
            "vaak_bsky_facets": [{
                "index": {"byteStart": 0, "byteEnd": 27},
                "features": [{
                    "$type": "app.bsky.richtext.facet#link",
                    "uri": "https://youtube.com/watch?v=ujkD4SxPKOI&is=abc"
                }]
            }]
        });
        let html = paint_lean_embed_from(&st, false, "home", "", true);
        assert!(html.contains("data-youtube-id=\"ujkD4SxPKOI\""), "{html}");
        assert!(html.contains("data-youtube-play"), "{html}");
        assert!(html.contains("youtube-link-card"), "{html}");
        assert!(html.contains(">youtube.com/watch?v=ujkD...</a>"), "{html}");
        assert!(!html.contains("href=\"https://youtube.com/watch?v=ujkD..."), "{html}");
        let mut with_media = st.clone();
        with_media["media_attachments"] = json!([{
            "type": "image",
            "url": "https://example.com/a.jpg"
        }]);
        let media_html = paint_lean_embed_from(&with_media, false, "home", "", true);
        assert!(!media_html.contains("youtube-link-card"), "{media_html}");
        assert!(media_html.contains(">youtube.com/watch?v=ujkD...</a>"), "{media_html}");
    }

    #[test]
    fn linkifies_plain_handles_and_hashtags() {
        let out = linkify_text_segment(
            "hi @alice@mastodon.social and @bob.bsky.social see #fediverse",
            "home",
        );
        assert!(out.contains("class=\"mention\"") && out.contains("@alice@mastodon.social"), "{out}");
        assert!(out.contains("view=remote_profile") && out.contains("mastodon.social"), "{out}");
        assert!(
            out.contains("@bob.bsky.social")
                && (out.contains("bsky.app/profile") || out.contains("bsky.app%2Fprofile")),
            "{out}"
        );
        assert!(out.contains("class=\"hashtag\"") && out.contains("#fediverse"), "{out}");
        assert!(out.contains("view=search") && out.contains("type=statuses"), "{out}");
    }

    #[test]
    fn hyphenated_hashtags_stay_whole() {
        let out = linkify_text_segment("#valerie-flux #opensim #trail- end", "home");
        assert!(out.contains("q=%23valerie-flux") && out.contains(">#valerie-flux</a>"), "{out}");
        assert!(out.contains(">#trail</a>- end"), "{out}");
        assert_eq!(parse_hashtag_token("a-b-c d"), Some("a-b-c"));
        assert_eq!(parse_hashtag_token("abc--d"), Some("abc"));
    }

    #[test]
    fn home_feed_card_paints_fedi_action_bar() {
        let st = json!({
            "id": "12345",
            "uri": "https://mastodon.social/users/x/statuses/1",
            "url": "https://mastodon.social/@x/1",
            "content": "<p>hello @bob@example.com #hi</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "favourites_count": 3,
            "reblogs_count": 1,
            "quotes_count": 0,
            "account": {
                "acct": "x@mastodon.social",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://mastodon.social/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "home",
            "https://mkultra.monster/users/viewer",
        );
        assert!(html.contains("icon-btn"), "expected action icons: {html}");
        assert!(html.contains("favourite_status") || html.contains("ph-heart"), "{html}");
        assert!(html.contains("reblog_status") || html.contains("ph-repeat"), "{html}");
        assert!(html.contains("bite_remote") && html.contains("ph-tooth"), "{html}");
        assert!(html.contains("bookmark_status") || html.contains("ph-bookmark"), "{html}");
        assert!(html.contains("compose=1") && html.contains("reply_to="), "{html}");
        assert!(html.contains("view=dms&amp;peer="), "Fediverse overflow should offer DM: {html}");
        assert!(!html.contains(">Open</a></div>"), "Home should not be Open-only: {html}");
    }

    #[test]
    fn mentions_reply_preserves_authored_paragraphs_after_one_generated_teaser() {
        let status = json!({
            "id":"fixture-reply", "uri":"https://reply.test/notes/1",
            "vaak_in_reply_to_url":"https://mkultra.monster/users/fixture/notes/1",
            "content":"<p>↩ First parent paragraph. Second parent paragraph.</p>\n<p>↩ Authored reply begins with an arrow.</p>\n<p>Second authored paragraph repeats Second parent paragraph.</p>",
            "account":{"acct":"reply@reply.test","uri":"https://reply.test/users/reply"},
            "media_attachments":[]
        });
        let html = paint_lean_embed_from(&status,true,"mentions","https://mkultra.monster/users/fixture",true);
        assert!(!html.contains("First parent paragraph."), "generated teaser leaked: {html}");
        assert!(html.contains("Authored reply begins with an arrow."), "author text removed: {html}");
        assert!(html.contains("Second authored paragraph repeats Second parent paragraph."), "legitimate repeated parent-like text removed: {html}");
    }

    #[test]
    fn mentions_reply_drops_baked_parent_preview() {
        let st = json!({
            "id": "1791368209200001230",
            "uri": "https://gts.ghp.social/users/ghp/statuses/01M4AXV8J1JSAQ2FT16GVHR6B3",
            "url": "https://gts.ghp.social/users/ghp/statuses/01M4AXV8J1JSAQ2FT16GVHR6B3",
            "content": "<p>↩ i don&#039;t know what &quot;snac&quot; is but hey at least its posts kind of display properly on here</p>\n<p><span class=\"h-card\"><a class=\"mention\" href=\"https://mkultra.monster/users/cmdr_nova\">@<span>cmdr_nova</span></a></span>&quot;A simple, minimalistic ActivityPub instance written in portable C&quot;</p>",
            "created_at": "2026-10-07T10:14:00.000Z",
            "vaak_in_reply_to_url": "https://mkultra.monster/users/cmdr_nova/notes/a3784809cd039060",
            "account": {
                "acct": "ghp@gts.ghp.social",
                "display_name": "Gerold",
                "uri": "https://gts.ghp.social/users/ghp",
                "avatar": "https://example.com/a.png"
            },
            "media_attachments": []
        });
        let html = paint_lean_embed_from(
            &st,
            true,
            "mentions",
            "https://mkultra.monster/users/cmdr_nova",
            true,
        );
        assert!(html.contains("in reply to"), "{html}");
        assert!(html.contains("@cmdr_nova"), "{html}");
        assert!(
            html.contains("A simple, minimalistic ActivityPub instance"),
            "the reply body must stay: {html}"
        );
        assert!(
            !html.contains("i don") && !html.contains("display properly"),
            "baked parent preview must not be painted beside in-reply-to: {html}"
        );
        let home = paint_lean_embed_from(&st, false, "home", "", true);
        assert!(
            home.contains("display properly"),
            "Home must keep the teaser; only Mentions nests strip it: {home}"
        );
    }

    #[test]
    fn reply_seed_includes_chain_participants_once_and_skips_viewer() {
        let st = json!({
            "account": {"acct": "author@remote.example"},
            "vaak_reply_parent_handle": "parent.example",
            "mentions": [
                {"acct": "author@remote.example"},
                {"acct": "parent.example"},
                {"acct": "viewer@mkultra.monster"},
                {"acct": "alice.bsky.social@bsky.app"}
            ]
        });
        let query = reply_mention_query(&st, "https://mkultra.monster/users/viewer");
        assert_eq!(
            query,
            "&mention=parent.example%2Cauthor%40remote.example%2Calice.bsky.social",
            "reply seeds must be stable, deduplicated, and viewer-safe"
        );
    }

    #[test]
    fn reply_seed_skips_viewer_on_vaak_monster_alias() {
        let st = json!({
            "account": {"acct": "shana_flux"},
            "mentions": [{"acct": "cmdr_nova@vaak.monster"}]
        });
        let query = reply_mention_query(&st, "https://mkultra.monster/users/cmdr_nova");
        assert_eq!(query, "&mention=shana_flux");
    }

    #[test]
    fn boosted_card_targets_underlying_status_and_keeps_reply_context() {
        let st = json!({
            "id": "announce-wrapper",
            "uri": "https://remote.example/announce/99",
            "content": "",
            "created_at": "2026-10-05T05:00:00.000Z",
            "reblogged": false,
            "account": {"acct": "booster@remote.example", "display_name": "Booster", "uri": "https://remote.example/users/booster"},
            "reblog": {
                "id": "12345",
                "uri": "https://origin.example/users/author/statuses/12345",
                "content": "<p>reply-shaped post</p>",
                "created_at": "2026-10-05T04:00:00.000Z",
                "in_reply_to_id": "https://origin.example/users/author/statuses/1",
                "vaak_in_reply_to_url": "https://origin.example/users/author/statuses/1",
                "account": {"acct": "author@origin.example", "display_name": "Author", "uri": "https://origin.example/users/author"},
                "media_attachments": []
            }
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("reply-context") && html.contains("in reply to"), "{html}");
        assert!(html.contains("name=\"object_id\" value=\"https://origin.example/users/author/statuses/12345\""), "boost must target original object: {html}");
        assert!(!html.contains("value=\"https://remote.example/announce/99\""), "wrapper URI leaked into action: {html}");
    }

    #[test]
    fn bsky_reply_context_converts_at_uri() {
        let st = json!({
            "id": "bsky:reply",
            "uri": "at://did:plc:child/app.bsky.feed.post/child",
            "content": "<p>reply</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "source": "bluesky",
            "vaak_in_reply_to_url": "at://did:plc:parent/app.bsky.feed.post/parent",
            "account": {"acct": "child.bsky.social", "display_name": "Child", "uri": "https://bsky.app/profile/child.bsky.social"},
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("in reply to"), "{html}");
        assert!(html.contains("bsky.app%2Fprofile%2Fdid%3Aplc%3Aparent%2Fpost%2Fparent"), "{html}");
    }

    #[test]
    fn home_feed_card_paints_bsky_action_bar() {
        let st = json!({
            "id": "bsky:abc",
            "uri": "at://did:plc:test/app.bsky.feed.post/rkey1",
            "url": "https://bsky.app/profile/did:plc:test/post/rkey1",
            "content": "<p>hello @alice.bsky.social</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "source": "bluesky",
            "bsky_cid": "cid123",
            "favourited": true,
            "reblogged": false,
            "bookmarked": false,
            "favourites_count": 2,
            "reblogs_count": 0,
            "sensitive": true,
            "spoiler_text": "Sensitive content",
            "account": {
                "acct": "test.bsky.social",
                "display_name": "Test",
                "avatar": "https://example.com/a.png",
                "uri": "https://bsky.app/profile/test.bsky.social"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("bsky-action"), "{html}");
        assert!(html.contains("data-bsky-action=\"like\""), "{html}");
        assert!(html.contains("data-bsky-action=\"repost\""), "{html}");
        assert!(html.contains("data-bsky-action=\"bookmark\""), "{html}");
        assert!(html.contains("cw-gate"), "Bluesky sensitive must gate: {html}");
        assert!(html.contains("class=\"mention\"") && html.contains("@alice.bsky.social"), "{html}");
        assert!(html.contains("aria-pressed=\"true\""), "stored like must stay pressed: {html}");
    }

    #[test]
    fn bsky_ingest_record_does_not_mark_another_account() {
        let st = json!({
            "id": "bsky:abc",
            "uri": "at://did:plc:test/app.bsky.feed.post/rkey1",
            "url": "https://bsky.app/profile/did:plc:test/post/rkey1",
            "content": "<p>hello</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "source": "bluesky",
            "bsky_cid": "cid123",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "vaak_bsky_like_record": "at://did:plc:other/app.bsky.feed.like/abc",
            "vaak_bsky_repost_record": "at://did:plc:other/app.bsky.feed.repost/abc",
            "account": {
                "acct": "test.bsky.social",
                "display_name": "Test",
                "avatar": "https://example.com/a.png",
                "uri": "https://bsky.app/profile/test.bsky.social"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(!html.contains("Unlike"), "foreign like record must not stick: {html}");
        assert!(!html.contains("Undo boost"), "foreign repost record must not stick: {html}");
        assert!(html.contains("aria-pressed=\"false\""), "{html}");
    }

    #[test]
    fn home_feed_card_paints_rss_local_actions() {
        let st = json!({
            "id": "rss:9",
            "uri": "https://example.com/feed/post",
            "content": "<p>rss item</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "source": "rss",
            "vaak_rss_item_id": 9,
            "vaak_rss_feed_id": 3,
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "account": {
                "acct": "example.com",
                "display_name": "Example",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("rss_quote") || html.contains("ph-quotes"), "{html}");
        assert!(html.contains("reblog_status") || html.contains("Boost (VAAK only)"), "{html}");
        assert!(html.contains("favourite_status") || html.contains("ph-heart"), "{html}");
        let favourite_pos = html.find("value=\"favourite_status\"").expect("RSS favourite action");
        let bookmark_pos = html.find("value=\"bookmark_status\"").expect("RSS bookmark action");
        assert!(favourite_pos < bookmark_pos, "RSS Favourite must precede Bookmark: {html}");
        assert!(!html.contains("bite_remote"), "RSS must not Bite: {html}");
        assert!(
            html.contains("data-rss-item=\"9\""),
            "RSS cards need data-rss-item for client dedupe: {html}"
        );
        assert!(
            html.contains("data-timeline-key=\"rss:9\""),
            "RSS cards need data-timeline-key: {html}"
        );
    }

    #[test]
    fn video_poster_guesses_mastodon_small_png() {
        let mp4 = "https://files.mastodon.social/media_attachments/files/1/2/original/abc.mp4";
        let poster = guess_video_poster_url(mp4);
        assert_eq!(
            poster,
            "https://files.mastodon.social/media_attachments/files/1/2/small/abc.png"
        );
        assert!(is_image_poster_url(&poster));
        assert!(!is_image_poster_url(mp4));

        let st = json!({
            "id": "1",
            "uri": "https://example.com/users/x/statuses/1",
            "content": "<p>clip</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "x",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/x"
            },
            "media_attachments": [{
                "id": "m1",
                "type": "video",
                "url": mp4,
                "preview_url": mp4
            }]
        });
        let html = paint_lean_feed_card(&st);
        assert!(
            html.contains("poster=\"https://files.mastodon.social/media_attachments/files/1/2/small/abc.png\""),
            "{html}"
        );
        assert!(
            !html.contains("poster=\"https://files.mastodon.social/media_attachments/files/1/2/original/abc.mp4\""),
            "must not use mp4 as poster: {html}"
        );
    }

    #[test]
    fn bluesky_hls_video_uses_lazy_hls_source() {
        let playlist = "https://video.bsky.app/watch/did:plc:test/3abc/playlist.m3u8";
        let st = json!({
            "id": "bsky:test-video",
            "uri": "at://did:plc:test/app.bsky.feed.post/3abc",
            "content": "<p>video</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {"acct": "test.bsky.social", "display_name": "Test", "avatar": "https://example.com/a.png", "uri": "https://bsky.app/profile/test.bsky.social"},
            "media_attachments": [{"type": "video", "url": playlist, "preview_url": "https://video.bsky.app/watch/did:plc:test/3abc/thumbnail.jpg"}]
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("data-hls-src=\"https://video.bsky.app/watch/did:plc:test/3abc/playlist.m3u8\""), "{html}");
        assert!(!html.contains(" src=\"https://video.bsky.app/watch/did:plc:test/3abc/playlist.m3u8\""), "HLS must be attached by hls.js: {html}");
    }

    #[test]
    fn collapse_consecutive_breaks() {
        // Double <br> inside one <p> → real sibling paragraphs (VAAK shape).
        let para = prepare_feed_body_html("<p>one<br />\n<br />\ntwo</p>", "home");
        let lower = para.to_ascii_lowercase();
        assert!(
            lower.matches("<p>").count() + lower.matches("<p ").count() >= 2,
            "double br should become separate p tags: {para}"
        );
        assert!(
            para.contains("margin-top:0.45em"),
            "paragraph break keeps 0.45em: {para}"
        );
        assert!(
            !lower.contains("<br><br>") && !lower.contains("<br /><br"),
            "should not leave double br: {para}"
        );
        assert!(para.contains("one") && para.contains("two"), "{para}");

        let tight = prepare_feed_body_html("<p>one<br /><br /><br />two</p>", "home");
        let lower_t = tight.to_ascii_lowercase();
        assert!(
            lower_t.matches("<p>").count() + lower_t.matches("<p ").count() >= 2,
            "3+ breaks should still become paragraphs: {tight}"
        );
        assert!(tight.contains("one") && tight.contains("two"), "{tight}");

        // Soft single <br> stays inside one paragraph.
        let soft = prepare_feed_body_html("<p>one<br />two</p>", "home");
        let soft_l = soft.to_ascii_lowercase();
        assert_eq!(soft_l.matches("<p>").count(), 1, "soft br stays one p: {soft}");
        assert!(soft_l.contains("<br"), "soft br preserved: {soft}");
        assert!(
            !soft.contains("margin-top:"),
            "a single paragraph does not add the break gap: {soft}"
        );
    }

    #[test]
    fn strips_empty_paragraph_spacers() {
        let html = prepare_feed_body_html("<p>one</p><p></p><p><br></p><p>two</p>", "home");
        let lower = html.to_ascii_lowercase();
        assert!(!lower.contains("<p></p>"), "empty p removed: {html}");
        assert!(html.contains("one") && html.contains("two"), "{html}");
    }

    #[test]
    fn does_not_explode_brbr_inside_anchor() {
        let html = prepare_feed_body_html(
            "<p>hello <a href=\"https://x.test/1\">title<br><br>subtitle</a> end</p>",
            "home",
        );
        assert!(
            html.contains("href=\"https://x.test/1\"") && html.contains("</a>"),
            "anchor preserved: {html}"
        );
        assert!(
            html.contains("title<br><br>subtitle") || html.contains("title<br /><br />subtitle"),
            "double br inside anchor kept (not split): {html}"
        );
        // Must not close </p> before </a>.
        let a_at = html.find("<a ").expect("a");
        let close_a = html.find("</a>").expect("/a");
        let mid = &html[a_at..close_a];
        assert!(
            !mid.to_ascii_lowercase().contains("</p>"),
            "must not split inside anchor: {html}"
        );
        assert_eq!(
            html.to_ascii_lowercase().matches("<p>").count()
                + html.to_ascii_lowercase().matches("<p ").count(),
            html.to_ascii_lowercase().matches("</p>").count(),
            "balanced p tags: {html}"
        );
    }

    #[test]
    fn does_not_explode_sibling_paragraphs() {
        let html = prepare_feed_body_html("<p>a</p><p>b<br><br>c</p>", "home");
        let lower = html.to_ascii_lowercase();
        assert_eq!(
            lower.matches("<p>").count() + lower.matches("<p ").count(),
            lower.matches("</p>").count(),
            "{html}"
        );
        // Second paragraph splits safely; first stays intact.
        assert!(html.contains("<p>a</p>"), "{html}");
        assert!(html.contains(">b</p>") && html.contains(">c</p>"), "{html}");
        assert_eq!(html.matches("margin-top:0.45em").count(), 2, "{html}");
        assert!(!html.contains("<p>b<p>"), "no nested p smash: {html}");
    }

    #[test]
    fn splits_p_with_attributes() {
        let html = prepare_feed_body_html("<p dir=\"auto\">one<br><br>two</p>", "home");
        assert!(
            html.to_ascii_lowercase().matches("<p>").count()
                + html.to_ascii_lowercase().matches("<p ").count()
                >= 2,
            "{html}"
        );
        assert!(html.contains("one") && html.contains("two"), "{html}");
        assert!(!html.contains("<p dir=\"auto\">one<p>"), "{html}");
    }

    #[test]
    fn paints_link_card_when_no_media() {
        let st = json!({
            "id": "1",
            "uri": "https://example.com/users/x/statuses/1",
            "content": "<p>check https://mag.moe/1/</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "x",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/x"
            },
            "media_attachments": [],
            "card": {
                "url": "https://mag.moe/1/",
                "title": "Mag art",
                "description": "A gallery",
                "provider_name": "mag.moe",
                "image": "https://mag.moe/thumb.jpg"
            }
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("class=\"link-card\""), "missing link-card: {html}");
        assert!(html.contains("Mag art"), "{html}");
        assert!(html.contains("feed-body--html"), "{html}");
        assert!(html.contains("class=\"ext-link\""), "bare url should linkify: {html}");
    }

    #[test]
    fn paints_full_width_youtube_from_body_url_without_card() {
        let st = json!({
            "id": "1",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "content": "<p>watch https://youtu.be/z6hGTNMgl28?si=Rg2HeQfcZQFT7Z5B</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": [],
            "card": null
        });
        let html = paint_lean_feed_card(&st);
        assert!(
            html.contains("youtube-link-card--wide") && html.contains("data-youtube-id=\"z6hGTNMgl28\""),
            "youtube wide card: {html}"
        );
        assert!(html.contains("data-youtube-play"), "click-to-play: {html}");
        assert!(
            html.contains("i.ytimg.com/vi/z6hGTNMgl28/hqdefault.jpg"),
            "thumb: {html}"
        );
        assert!(html.contains("Open on YouTube"), "{html}");
    }

    #[test]
    fn paints_youtube_from_card_with_title() {
        let st = json!({
            "id": "1",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "content": "<p>ep</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": [],
            "card": {
                "url": "https://www.youtube.com/watch?v=z6hGTNMgl28",
                "title": "The World is Empty",
                "provider_name": "YouTube",
                "image": "https://i.ytimg.com/vi/z6hGTNMgl28/hqdefault.jpg"
            }
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("The World is Empty"), "{html}");
        assert!(html.contains("youtube-link-card--wide"), "{html}");
        assert!(!html.contains("class=\"link-card__media\""), "must not use side thumb: {html}");
    }

    #[test]
    fn paints_starter_pack_as_inline_collection_card() {
        let st = json!({
            "id": "bsky:starter",
            "uri": "at://did:plc:test/app.bsky.feed.post/starter",
            "content": "",
            "account": {"acct": "creator.bsky.social", "display_name": "Creator"},
            "card": {
                "url": "",
                "title": "Bluesky Starter Pack",
                "description": "A starter pack shared from Bluesky",
                "provider_name": "VAAK collection",
                "vaak_collection_kind": "starter_pack"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("bsky-collection-card"), "{html}");
        assert!(html.contains("Bluesky Starter Pack"), "{html}");
        assert!(!html.contains("Bluesky post"), "{html}");
    }

    #[test]
    fn skips_link_card_when_quote_url_matches() {
        let st = json!({
            "id": "1",
            "uri": "https://example.com/users/x/statuses/1",
            "content": "<p>qt</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "x",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/x"
            },
            "media_attachments": [],
            "card": {
                "url": "https://eigenmagic.net/@daedalus/117356806278610958",
                "title": "JP",
                "description": "",
                "provider_name": "eigenmagic.net"
            },
            "quote": {
                "media_attachments": [{"type":"image","url":"https://example.com/outer.jpg","preview_url":"https://example.com/outer.jpg"}],
                "quoted_status": {
                    "uri": "https://eigenmagic.net/@daedalus/117356806278610958",
                    "url": "https://eigenmagic.net/@daedalus/117356806278610958",
                    "content": "<p>nested</p>",
                    "account": {
                        "acct": "daedalus@eigenmagic.net",
                        "display_name": "JP",
                        "avatar": "https://example.com/a.png",
                        "uri": "https://eigenmagic.net/users/daedalus"
                    },
                    "media_attachments": []
                }
            }
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("quote-block"), "{html}");
        assert!(html.contains("nested"), "quoted_status envelope must render its nested body: {html}");
        assert!(html.contains("outer.jpg"), "envelope media must survive quote normalization: {html}");
        assert!(!html.contains("class=\"link-card\""), "should dedupe OG card: {html}");
        assert_eq!(
            html.matches("class=\"tweet-actions\"").count(),
            1,
            "timeline quote-boosts keep actions on the quoting post only: {html}"
        );
    }

    /// Boost of a Misskey/Sharkey CW quote whose target is not cached: PHP
    /// hands over a state-only `pending` envelope plus `quote_url`.
    fn pending_quote_boost(quote: Value, quote_url: Option<&str>) -> Value {
        let mut inner = json!({
            "id": "inner", "uri": "https://misskey.test/notes/abc", "url": "https://misskey.test/notes/abc",
            "content": "", "spoiler_text": "Boost CW - Urgent mutual aid", "sensitive": true,
            "account": {"acct": "maddy@misskey.test", "display_name": "Maddy", "uri": "https://misskey.test/users/m"},
            "media_attachments": [], "quote": quote
        });
        if let Some(url) = quote_url { inner["quote_url"] = json!(url); }
        json!({
            "id": "outer", "uri": "https://misskey.test/notes/abc#announce-1", "content": "",
            "account": {"acct": "ahri@enby.test", "display_name": "Ahri Enby", "uri": "https://enby.test/users/ahri"},
            "media_attachments": [], "reblog": inner
        })
    }

    #[test]
    fn remote_bot_accounts_get_the_robot_badge_once() {
        let card = |account: Value| {
            paint_lean_feed_card(&json!({"id": "1", "uri": "https://m.test/@b/1", "url": "https://m.test/@b/1", "content": "<p>beep</p>", "created_at": "2026-11-01T00:00:00.000Z", "account": account}))
        };
        let bot = card(json!({"id": "https://m.test/users/b", "acct": "b@m.test", "display_name": "Beep", "bot": true, "uri": "https://m.test/users/b"}));
        assert_eq!(bot.matches("🤖").count(), 1, "{bot}");
        let person = card(json!({"id": "https://m.test/users/p", "acct": "p@m.test", "display_name": "Pat", "bot": false, "uri": "https://m.test/users/p"}));
        assert!(!person.contains("🤖"));
        let local = card(json!({"id": "1", "acct": "shana_flux", "display_name": "Shana 🤖", "bot": true, "uri": "https://mkultra.monster/users/shana_flux"}));
        assert_eq!(local.matches("🤖").count(), 1, "local names already carry the badge");
        let rss = card(json!({"id": "rss-feed:3", "acct": "feed", "display_name": "Feed", "bot": true}));
        assert!(!rss.contains("🤖"), "RSS feeds stay unbadged");
    }

    #[test]
    fn pending_quote_envelope_never_paints_an_anonymous_card() {
        let target = "https://misskey.test/notes/target1";
        let st = pending_quote_boost(json!({"state":"pending","quoted_status":null,"quoted_status_id":null}), Some(target));
        let html = paint_lean_feed_card(&st);
        assert!(!html.contains("@?"), "empty quote must not paint as @?: {html}");
        assert!(!html.contains(">?<"), "empty quote must not paint a ? name: {html}");
        assert!(html.contains("Quoted post (not cached yet) — open"), "{html}");
        assert!(html.contains(&urlencoding_encode(target)), "in-app open link: {html}");
        assert!(html.contains("Boost CW - Urgent mutual aid"), "CW stays: {html}");
    }

    #[test]
    fn headerless_embeds_carry_their_open_target() {
        let st = json!({
            "id": "m1", "uri": "https://mastodon.test/notes/m1", "url": "https://mastodon.test/notes/m1",
            "created_at": "2026-11-09T06:00:00Z", "content": "<p>hi @me</p>",
            "account": {"acct": "a@mastodon.test", "display_name": "A", "uri": "https://mastodon.test/users/a"},
            "media_attachments": [],
        });
        // The notification row is the header, so the card itself names the post.
        let bare = paint_lean_embed_from(&st, true, "mentions", "", true);
        let link = bare.find("class=\"tweet-open-link\" href=\"").expect(&bare) + 30;
        let at = link;
        let href = &bare[at..at + bare[at..].find('"').unwrap()];
        assert!(href.contains("view=status") && href.contains(&urlencoding_encode("https://mastodon.test/notes/m1")), "{bare}");
        assert!(!bare[link..].split('>').next().unwrap().contains("target="), "{bare}");
        // A card with a header opens through its timestamp link instead.
        let full = paint_lean_embed_from(&st, false, "mentions", "", true);
        assert!(!full.contains("tweet-open-link") && full.contains("tweet-time"), "{full}");
    }

    #[test]
    fn quote_cards_open_their_thread_on_every_source() {
        let quoting = |quoted: serde_json::Value| json!({
            "id": "q1", "uri": "https://mastodon.test/notes/q1", "url": "https://mastodon.test/notes/q1",
            "created_at": "2026-11-08T07:00:00Z", "content": "<p>look</p>",
            "account": {"acct": "a@mastodon.test", "display_name": "A", "uri": "https://mastodon.test/users/a"},
            "media_attachments": [],
            "quote": {"state": "accepted", "quoted_status": quoted},
        });
        let author = json!({"acct": "b@mastodon.test", "display_name": "B", "uri": "https://mastodon.test/users/b"});
        let opener = |html: &str| -> String {
            let at = html.find("quote-block--openable").unwrap_or_else(|| panic!("quote card not openable: {html}"));
            let tail = &html[at..];
            let start = tail.find("data-href=\"").expect(html) + 11;
            tail[start..start + tail[start..].find('"').unwrap()].to_string()
        };
        // Fediverse and local quotes open the in-app thread, like the timestamp.
        let fedi = paint_lean_feed_card(&quoting(json!({
            "id": "t1", "uri": "https://mastodon.test/notes/t1", "created_at": "2026-11-08T06:00:00Z",
            "content": "<p>quoted</p>", "account": author.clone(), "media_attachments": []})));
        assert!(opener(&fedi).contains("view=status") && opener(&fedi).contains(&urlencoding_encode("https://mastodon.test/notes/t1")), "{fedi}");
        let local = paint_lean_feed_card(&quoting(json!({
            "id": "t2", "uri": "https://mkultra.monster/users/shana_flux/notes/abc", "created_at": "2026-11-08T06:00:00Z",
            "content": "<p>quoted</p>", "account": {"acct": "shana_flux", "display_name": "Shana"}, "media_attachments": []})));
        assert!(opener(&local).starts_with("/vaak/@shana_flux/abc"), "{local}");
        // Bluesky opens the in-app thread for the post.
        let bsky = paint_lean_feed_card(&quoting(json!({
            "id": "bsky:x", "uri": "at://did:plc:abc/app.bsky.feed.post/3kx", "url": "https://bsky.app/profile/did:plc:abc/post/3kx",
            "source": "bluesky", "created_at": "2026-11-08T06:00:00Z", "content": "<p>sky</p>",
            "account": {"acct": "c.bsky.social", "display_name": "C"}, "media_attachments": []})));
        assert!(opener(&bsky).contains("view=status"), "{bsky}");
        assert!(!bsky.contains("data-quote-external"), "{bsky}");
        // Nostr has no in-app thread view: the card opens njump in a new tab.
        let njump = "https://njump.me/note1xyz";
        let nostr = paint_lean_feed_card(&quoting(json!({
            "id": format!("nostr:{}", "a".repeat(64)), "uri": njump, "url": njump, "source": "nostr",
            "created_at": "2026-11-08T06:00:00Z", "content": "<p>zap</p>",
            "account": {"acct": "max@towardsliberty.com", "display_name": "Max"}, "media_attachments": []})));
        assert_eq!(opener(&nostr), njump, "{nostr}");
        assert!(nostr.contains("data-quote-external=\"1\""), "{nostr}");
        // Not cached yet still opens the in-app status view (which fetches it).
        let target = "https://misskey.test/notes/target1";
        let pending = paint_lean_feed_card(&pending_quote_boost(json!({"state":"pending","quoted_status":null}), Some(target)));
        assert!(opener(&pending).contains(&urlencoding_encode(target)), "{pending}");
        // Gone quotes have nothing to open.
        let gone = paint_lean_feed_card(&pending_quote_boost(json!({"state":"deleted","quoted_status":null}), Some(target)));
        assert!(!gone.contains("quote-block--openable"), "{gone}");
    }

    #[test]
    fn unresolved_quote_without_url_or_gone_says_unavailable() {
        let html = paint_lean_feed_card(&pending_quote_boost(json!({"state":"pending","quoted_status":null}), None));
        assert!(html.contains("Quoted post unavailable") && !html.contains("@?"), "{html}");
        let html = paint_lean_feed_card(&pending_quote_boost(
            json!({"state":"deleted","quoted_status":null}), Some("https://misskey.test/notes/gone")));
        assert!(html.contains("Quoted post unavailable") && html.contains("Open original"), "{html}");
        assert!(!html.contains("not cached yet"), "{html}");
    }

    #[test]
    fn alias_only_quote_stub_uses_its_requested_uri() {
        let target = "https://misskey.test/notes/stub";
        let html = paint_lean_feed_card(&pending_quote_boost(
            json!({"state":"accepted","quoted_status":{"vaak_quote_requested_uri":target}}), None));
        assert!(!html.contains("@?") && html.contains("not cached yet") && html.contains(&urlencoding_encode(target)), "{html}");
    }

    #[test]
    fn pending_quote_falls_back_to_summary_preview() {
        let mut st = pending_quote_boost(json!({"state":"pending","quoted_status":null}), Some("https://misskey.test/notes/p"));
        st["reblog"]["vaak_quote_preview"] = json!({"acct":"@helper@misskey.test","display":"Helper","avatar":"https://misskey.test/av.webp","text":"Rent is due, any help counts","url":"https://misskey.test/notes/p"});
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("Rent is due, any help counts") && html.contains("@helper@misskey.test"), "{html}");
        assert!(html.contains("https://misskey.test/av.webp") && html.contains("Helper"), "{html}");
        assert!(!html.contains("@?") && !html.contains("not cached yet"), "{html}");
    }

    #[test]
    fn flattened_quote_media_stays_inside_quote_warning_on_shared_surfaces() {
        let status = json!({
            "id":"outer", "uri":"https://outer.test/users/a/statuses/1", "content":"commentary",
            "account":{"acct":"a","display_name":"A"},
            "media_attachments":[{"type":"image","url":"https://media.test/parent.jpg"},{"type":"image","url":"https://media.test/quoted.jpg"}],
            "quote":{"quoted_status":{"id":"quoted","uri":"https://quoted.test/users/b/statuses/2","content":"quoted text","account":{"acct":"b","display_name":"B"},"sensitive":true,"spoiler_text":"Quoted warning","media_attachments":[{"type":"image","url":"https://media.test/quoted.jpg"}]}}
        });
        for surface in ["home", "local", "feed", "remote_profile", "outbox", "mentions"] {
            let html = paint_lean_feed_card_opts(&status, surface, "");
            let quote = html.find("class=\"quote-block").unwrap();
            assert!(html.find("https://media.test/parent.jpg").unwrap() < quote, "parent asset lost on {surface}");
            assert!(html.find("https://media.test/quoted.jpg").unwrap() > quote, "quoted asset escaped nest on {surface}");
            assert!(html.find("Quoted warning").unwrap() > quote, "quoted warning escaped nest on {surface}");
            assert_eq!(html.matches("class=\"media-row media-count-1\"").count(), 2, "distinct parent and quoted rows on {surface}");
        }
        let mut parent_warning = status.clone();
        parent_warning["sensitive"] = json!(true);
        parent_warning["spoiler_text"] = json!("Parent warning");
        parent_warning["_vaak_auto_unblur_sensitive"] = json!(true);
        let html = paint_lean_feed_card(&parent_warning);
        let parent_gate = html.find("Parent warning").unwrap();
        let quote = html.find("class=\"quote-block").unwrap();
        assert!(parent_gate < quote);
        assert!(html[quote..].find("</details>").is_some(), "quoted content stays within explicit parent warning");
        assert_eq!(html.matches("class=\"cw-gate\"").count(), 2, "parent and child warnings remain separate");
        parent_warning["spoiler_text"] = json!("");
        let html = paint_lean_feed_card(&parent_warning);
        assert_eq!(html.matches("class=\"cw-gate\"").count(), 1, "auto-unblur opens generic parent sensitivity but keeps child's explicit warning");
        let mut unresolved = status;
        unresolved["quote"]["quoted_status"]["media_attachments"] = json!([]);
        let html = paint_lean_feed_card(&unresolved);
        assert!(html.find("https://media.test/quoted.jpg").unwrap() < html.find("class=\"quote-block").unwrap(), "unproved ownership must not move parent media");
    }

    #[test]
    fn quote_summary_media_paints_inside_the_quote_card() {
        let account = |acct: &str, uri: &str| json!({
            "acct": acct, "display_name": acct, "avatar": "https://example.com/a.png", "uri": uri
        });
        let mut status = json!({
            "id": "outer",
            "uri": "https://roddie.social/users/roddie/statuses/1",
            "url": "https://roddie.social/users/roddie/statuses/1",
            "content": "<p>Paint me like one of your French girls</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": account("roddie@roddie.social", "https://roddie.social/users/roddie"),
            "media_attachments": [{"type":"image","url":"https://media.test/ambipom.jpg","preview_url":"https://media.test/ambipom.jpg"}],
            "quote": {"state":"accepted","quoted_status":{
                "source":"quote-summary",
                "id":"https://mastodon.social/@EveryPkmnCard/9",
                "uri":"https://mastodon.social/@EveryPkmnCard/9",
                "url":"https://mastodon.social/@EveryPkmnCard/9",
                "content":"<p>Ambipom</p>",
                "account": account("EveryPkmnCard@mastodon.social", "https://mastodon.social/users/EveryPkmnCard"),
                "media_attachments": []
            }}
        });
        let html = paint_lean_feed_card(&status);
        let quote = html.find("class=\"quote-block").expect(&html);
        let media = html.find("https://media.test/ambipom.jpg").expect(&html);
        assert!(media > quote, "summary image painted as the quoting post's media: {html}");
        assert!(html.contains("Ambipom"), "{html}");
        assert!(html.contains("EveryPkmnCard@mastodon.social"), "{html}");

        status["quote"]["quoted_status"]["content"] = json!("");
        status["quote"]["quoted_status"]["sensitive"] = json!(true);
        status["quote"]["quoted_status"]["spoiler_text"] = json!("Card back");
        status["media_attachments"] = json!([
            {"type":"image","url":"https://media.test/one.jpg"},
            {"type":"gifv","url":"https://media.test/two.mp4"},
            {"type":"video","url":"https://media.test/three.mp4"},
            {"type":"audio","url":"https://media.test/four.mp3"}
        ]);
        let html = paint_lean_feed_card(&status);
        let quote = html.find("class=\"quote-block").expect(&html);
        for url in ["https://media.test/one.jpg", "https://media.test/two.mp4", "https://media.test/three.mp4", "https://media.test/four.mp3"] {
            assert!(html.find(url).expect(url) > quote, "{url} left the quote: {html}");
        }
        assert!(html[quote..].contains("Card back") || html[quote..].contains("cw-gate"), "quoted warning left the card: {html}");
        assert_eq!(html[..quote].matches("class=\"media-row").count(), 0, "quoting post painted the quoted files: {html}");
    }

    #[test]
    fn suppresses_alternate_status_card_under_structured_quote() {
        assert!(looks_like_status_url("https://bridge.example/users/y/statuses/99"));
        let mut st = json!({
            "id": "2", "uri": "https://example.com/users/x/statuses/2",
            "content": "<p>qt</p>", "created_at": "2026-10-05T05:00:00.000Z",
            "account": {"acct":"x","display_name":"X","avatar":"https://example.com/a.png","uri":"https://example.com/users/x"},
            "media_attachments": [],
            "card": {"url":"https://bridge.example/users/y/statuses/99","title":"quoted"},
            "quote": {"quoted_status": {"url":"https://origin.example/@y/99","content":"<p>nested</p>","account":{"acct":"y","display_name":"Y","avatar":"https://example.com/a.png"},"media_attachments":[]}}
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("quote-block"), "{html}");
        assert!(!html.contains("class=\"link-card\""), "alternate status card should be suppressed: {html}");
        st["card"]["url"] = json!("https://example.org/article");
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("class=\"link-card\""), "unrelated article card should remain: {html}");
    }

    #[test]
    fn remote_profile_gets_icon_btn_actions() {
        let st = json!({
            "id": "99",
            "uri": "https://mastodon.social/users/x/statuses/1",
            "url": "https://mastodon.social/@x/1",
            "content": "<p>profile post</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "account": {
                "acct": "x@mastodon.social",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://mastodon.social/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(&st, "remote_profile", "");
        assert!(html.contains("icon-btn"), "remote_profile must get actions: {html}");
        assert!(html.contains("favourite_status") || html.contains("ph-heart"), "{html}");
        assert!(html.contains("view=remote_profile"), "{html}");
        assert!(html.contains("data-profile-hover-actor=\"https://mastodon.social/users/x\""), "hover actor missing: {html}");
        assert!(!html.contains(">Open</a></div>"), "must not be Open-only: {html}");
    }

    #[test]
    fn remote_note_gets_block_mute_report_overflow() {
        let st = json!({
            "id": "99",
            "uri": "https://mastodon.social/users/x/statuses/99",
            "url": "https://mastodon.social/users/x/statuses/99",
            "content": "<p>hi</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "_vaak_viewer_muted": false,
            "_vaak_viewer_blocked": false,
            "_vaak_viewer_block_id": 0,
            "account": {
                "acct": "x@mastodon.social",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://mastodon.social/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "home",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(html.contains("post-action-menu"), "⋯ menu: {html}");
        assert!(html.contains("user_block_add") || html.contains("Block for me"), "{html}");
        assert!(html.contains("mute_remote") || html.contains("Mute for me"), "{html}");
        assert!(
            html.contains("view=report")
                && html.contains("report_target=")
                && html.contains("report_object="),
            "Report with post ref: {html}"
        );
        assert!(
            html.contains("deprioritize_remote") && html.contains("Deprioritize on Home"),
            "Deprioritize on Home: {html}"
        );
        assert!(!html.contains("delete_status"), "must not Delete peer: {html}");
    }

    #[test]
    fn deprioritized_actor_offers_stop_and_own_posts_do_not() {
        let mut st = json!({
            "id": "99",
            "uri": "https://mastodon.social/users/x/statuses/99",
            "url": "https://mastodon.social/users/x/statuses/99",
            "content": "<p>hi</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "_vaak_viewer_muted": false,
            "_vaak_viewer_blocked": false,
            "_vaak_viewer_deprioritized": true,
            "account": {
                "acct": "x@mastodon.social",
                "display_name": "X",
                "avatar": "https://example.com/a.png",
                "uri": "https://mastodon.social/users/x"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "feed",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(html.contains("undeprioritize_remote"), "{html}");
        assert!(html.contains("Stop deprioritizing"), "{html}");
        assert!(
            !html.contains("value=\"deprioritize_remote\""),
            "stop form must not also add: {html}"
        );
        st["_vaak_viewer_self"] = json!(true);
        let html = paint_lean_feed_card_opts(
            &st,
            "local",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(!html.contains("deprioritize_remote"), "own bluesky/self: {html}");
        assert!(!html.contains("undeprioritize_remote"), "own bluesky/self: {html}");
    }

    #[test]
    fn wafrn_glb_model_paints_viewer_card_not_image() {
        let st = json!({
            "id": "m1",
            "uri": "https://app.wafrn.net/fediverse/post/01a25598",
            "url": "https://app.wafrn.net/fediverse/post/01a25598",
            "content": "<p>Table</p>",
            "created_at": "2026-12-08T12:19:50.000Z",
            "account": {
                "acct": "Charlotte@app.wafrn.net",
                "display_name": "Charlotte",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://app.wafrn.net/fediverse/blog/Charlotte"
            },
            "media_attachments": [{
                "type": "unknown",
                "url": "https://new.media.wafrn.net/uploads/table.glb",
                "preview_url": null,
                "description": "A low poly table"
            }]
        });
        let html = paint_lean_feed_card_opts(&st, "home", "");
        assert!(html.contains("class=\"media-model-card\" data-model-src=\"https://new.media.wafrn.net/uploads/table.glb\""), "{html}");
        assert!(html.contains("aria-label=\"A low poly table\""), "{html}");
        assert!(!html.contains("media-lightbox-trigger"), "glb must not paint as an image: {html}");
        assert_eq!(media_kind_from_url("https://h.example/a/B.GLB?x=1"), "model");
    }

    #[test]
    fn audio_only_and_poll_cards_render_on_timelines() {
        let audio = json!({
            "id": "a1",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/audio1",
            "url": "https://mkultra.monster/users/cmdr_nova/notes/audio1",
            "content": "<p></p>",
            "created_at": "2026-10-07T12:00:00.000Z",
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": [{
                "type": "image",
                "url": "https://media.example/mkultra/media/2026/10/07/clip.mp3",
                "preview_url": "https://media.example/mkultra/media/2026/10/07/clip.mp3"
            }]
        });
        let html = paint_lean_feed_card_opts(&audio, "local", "");
        assert!(html.contains("media-audio-card"), "{html}");
        assert!(html.contains("audio-post-default.jpg"), "{html}");
        assert!(html.contains("class=\"media-audio\""), "{html}");
        assert!(!html.contains("media-lightbox-trigger"), "mp3 must not paint as an image: {html}");

        let poll = json!({
            "id": "p1",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/poll1",
            "url": "https://mkultra.monster/users/cmdr_nova/notes/poll1",
            "content": "<p>(poll)</p>",
            "created_at": "2026-10-07T12:00:00.000Z",
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": [],
            "poll": {
                "id": "4",
                "expired": false,
                "multiple": false,
                "votes_count": 4,
                "voters_count": 3,
                "voted": false,
                "expires_label": "ends Oct 8, 2026 · 02:39 UTC",
                "options": [
                    {"title": "ew what the hell", "votes_count": 2},
                    {"title": "i love napkins", "votes_count": 2}
                ]
            }
        });
        let html = paint_lean_feed_card_opts(
            &poll,
            "home",
            "https://mkultra.monster/users/someone",
        );
        assert!(html.contains("poll-block"), "{html}");
        assert!(html.contains("poll_vote"), "{html}");
        assert!(html.contains("ew what the hell"), "{html}");
        assert!(html.contains("i love napkins"), "{html}");
        assert!(!html.contains("(poll)"), "sentinel text should stay hidden: {html}");
        assert!(
            html.contains("Deprioritize on Home"),
            "another person's poll keeps the overflow action: {html}"
        );
    }

    #[test]
    fn own_note_with_viewer_gets_delete_edit_pin() {
        let st = json!({
            "id": "4242",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "url": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "content": "<p>my post</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "spoiler_text": "",
            "sensitive": false,
            "pinned": false,
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "home",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(html.contains("delete_status"), "own note Delete: {html}");
        assert!(
            html.contains("name=\"local_id\" value=\"4242\""),
            "profile-style small id is real local_id: {html}"
        );
        assert!(html.contains("js-edit-post") && html.contains("edit_note="), "Edit: {html}");
        assert!(html.contains("pin_status") || html.contains("Pin to profile"), "Pin: {html}");
        assert!(html.contains("post-action-menu"), "overflow: {html}");
        assert!(!html.contains("deprioritize_remote"), "own post must not deprioritize: {html}");
        assert!(!html.contains("undeprioritize_remote"), "own post must not deprioritize: {html}");
        assert!(!html.contains("bite_remote"), "own must not Bite: {html}");
        assert!(html.contains("data-own-eng") || html.contains("ph-heart"), "{html}");
        assert!(
            html.contains("action=\"/vaak/?view=home\""),
            "absolute /vaak/ delete action: {html}"
        );
    }

    #[test]
    fn timeline_snowflake_id_does_not_become_local_id() {
        let st = json!({
            "id": "1791191756040454296",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "url": "https://mkultra.monster/users/cmdr_nova/notes/abc",
            "content": "<p></p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {
                "acct": "cmdr_nova",
                "display_name": "Nova",
                "avatar": "https://mkultra.monster/img/avatar/local-default.webp",
                "uri": "https://mkultra.monster/users/cmdr_nova"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "local",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(html.contains("delete_status"), "own note Delete: {html}");
        assert!(
            html.contains("name=\"local_id\" value=\"0\""),
            "snowflake must not be posted as local_id: {html}"
        );
        assert!(
            !html.contains("name=\"local_id\" value=\"1791191756040454296\""),
            "must not send snowflake: {html}"
        );
        assert!(
            html.contains("name=\"note_id\" value=\"https://mkultra.monster/users/cmdr_nova/notes/abc\""),
            "note_id present for PHP resolve: {html}"
        );
    }

    #[test]
    fn other_local_note_skips_delete_when_viewer_differs() {
        let st = json!({
            "id": "55",
            "uri": "https://mkultra.monster/users/valerie/notes/xyz",
            "url": "https://mkultra.monster/users/valerie/notes/xyz",
            "content": "<p>peer post</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "favourited": false,
            "reblogged": false,
            "bookmarked": false,
            "account": {
                "acct": "valerie",
                "display_name": "Valerie",
                "avatar": "https://mkultra.monster/img/avatar/default.webp",
                "uri": "https://mkultra.monster/users/valerie"
            },
            "media_attachments": []
        });
        let html = paint_lean_feed_card_opts(
            &st,
            "remote_profile",
            "https://mkultra.monster/users/cmdr_nova",
        );
        assert!(html.contains("icon-btn"), "still has actions: {html}");
        assert!(!html.contains("delete_status"), "must not Delete peer note: {html}");
        assert!(!html.contains("js-edit-post"), "must not Edit peer note: {html}");
        assert!(!html.contains("pin_status"), "must not Pin peer note: {html}");
        assert!(html.contains("bite_remote") && html.contains("ph-tooth"), "local peer can be bitten: {html}");
    }

    #[test]
    fn media_only_cw_posts_keep_media_inside_the_cw_gate() {
        let st = json!({
            "id": "media-only-1",
            "uri": "https://example.com/users/a/statuses/1",
            "content": "",
            "created_at": "2026-10-05T05:00:00.000Z",
            "sensitive": true,
            "spoiler_text": "Gallery",
            "account": {
                "acct": "a@example.com",
                "display_name": "A",
                "avatar": "https://example.com/a.png",
                "uri": "https://example.com/users/a"
            },
            "media_attachments": [{
                "type": "image",
                "url": "https://example.com/media/photo.jpg",
                "preview_url": "https://example.com/media/photo.jpg"
            }]
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("cw-gate"), "media-only post should be gated: {html}");
        assert!(html.contains("photo.jpg"), "media must remain inside the gate: {html}");
    }

    #[test]
    fn queued_degraded_cards_never_render_as_empty_articles() {
        let st = json!({
            "id": "queued-1",
            "uri": "https://remote.example/users/a/statuses/1",
            "content": "",
            "created_at": "2026-10-05T05:00:00.000Z",
            "vaak_degraded": true,
            "vaak_degraded_reason": "empty_shell",
            "account": {"acct": "a@remote.example", "display_name": "A", "uri": "https://remote.example/users/a"},
            "media_attachments": []
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("vaak-degraded-status"), "queued status needs a visible state: {html}");
        assert!(html.contains("Loading post"), "queued status needs a loading label: {html}");
    }

    #[test]
    fn timeline_ask_uses_structured_php_context() {
        let st = json!({
            "id": "ask-1",
            "uri": "https://mkultra.monster/users/cmdr_nova/notes/ask-1",
            "content": "<p>legacy flattened ask</p>",
            "created_at": "2026-10-05T05:00:00.000Z",
            "account": {"acct":"cmdr_nova","display_name":"Cmdr Nova","avatar":"https://example.com/a.png","uri":"https://mkultra.monster/users/cmdr_nova"},
            "media_attachments": [],
            "vaak_ask": {
                "ask_actor":"https://example.com/users/asker",
                "ask_question":"What is VAAK?",
                "ask_answer":"A social wire.",
                "asker_display":"Asker Name",
                "asker_handle":"@asker@example.com",
                "asker_avatar":"https://example.com/asker.png"
            }
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("ask-avatar"), "{html}");
        assert!(html.contains("https://example.com/asker.png"), "{html}");
        assert!(html.contains("Asker Name"), "{html}");
        assert!(html.contains("@asker@example.com"), "{html}");
        assert!(html.contains("ask-handle"), "{html}");
        assert!(html.contains("What is VAAK?"), "{html}");
        assert!(html.contains("A social wire."), "{html}");
        assert!(!html.contains("ask-divider"), "{html}");
        assert!(!html.contains("ask-answer"), "{html}");
        assert!(html.contains("feed-body"), "{html}");
        assert!(html.find("ask-container").unwrap() < html.find("feed-body").unwrap(), "{html}");
        assert!(!html.contains("legacy flattened ask"), "{html}");
    }

    #[test]
    fn timeline_ask_parses_plain_wafrn_compact_form() {
        let st = json!({
            "uri": "https://app.wafrn.net/fediverse/post/ask",
            "content": "@asker@example.test asked\n\nWhat is VAAK?\n\nA social bridge.",
            "account": {"acct": "wafrn@example.test", "display_name": "Wafrn User"}
        });
        let html = paint_lean_embed(&st, false);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("What is VAAK?"), "{html}");
        assert!(html.contains("A social bridge."), "{html}");
        assert!(html.contains("@asker@example.test asked"), "{html}");
        assert!(!html.contains("ask-divider"), "{html}");
        assert!(!html.contains("ask-answer"), "{html}");
        assert!(html.find("ask-container").unwrap() < html.find("feed-body").unwrap(), "{html}");
    }

    #[test]
    fn timeline_ask_parses_wafrn_note_html() {
        // Exact shape of Wafrn's postToJSONLD.ts ask content.
        let st = json!({
            "uri": "https://app.wafrn.net/fediverse/post/html-ask",
            "content": "<p>anonymous asked </p> <blockquote>Desktop Stripper</blockquote> <p><a href=\"https://www.youtube.com/watch?v=CiVtoO65BRY\">https://www.youtube.com/watch?v=CiVtoO65BRY</a></p> <p>To properly see this ask, <a href=\"https://app.wafrn.net/fediverse/post/html-ask\">check the post in the original instance</a></p>",
            "account": {"acct": "admin@app.wafrn.net", "display_name": "Wafrn"}
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("Desktop Stripper"), "{html}");
        assert!(html.contains("youtube.com/watch?v=CiVtoO65BRY"), "{html}");
        assert!(!html.contains("To properly see this ask"), "{html}");
        assert!(html.find("ask-container").unwrap() < html.find("feed-body").unwrap(), "{html}");

        let named = json!({
            "uri": "https://app.wafrn.net/fediverse/post/html-ask-2",
            "content": "<p>@fox@app.wafrn.net asked </p><blockquote>crows?</blockquote><p>yes</p>",
            "account": {"acct": "admin@app.wafrn.net", "display_name": "Wafrn"}
        });
        let html = paint_lean_feed_card(&named);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("@fox@app.wafrn.net"), "{html}");

        // Ordinary posts that merely start with "... asked" stay plain.
        let plain = json!({
            "uri": "https://example.test/notes/1",
            "content": "<p>My cat asked</p><blockquote>for food</blockquote>",
            "account": {"acct": "a@example.test", "display_name": "A"}
        });
        assert!(!paint_lean_feed_card(&plain).contains("ask-container"));
    }

    #[test]
    fn timeline_ask_parses_wafrn_paragraph_form() {
        // Same ask after a sanitizer turned the blockquote into a paragraph.
        let st = json!({
            "uri": "https://app.wafrn.net/fediverse/post/p-ask",
            "content": "<p>anonymous asked</p><p>Desktop Stripper</p><p>https://www.youtube.com/watch?v=CiVtoO65BRY</p>",
            "account": {"acct": "admin@app.wafrn.net", "display_name": "Wafrn"}
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("Desktop Stripper</blockquote>"), "{html}");
    }

    #[test]
    fn bluesky_wafrn_twin_carries_fedi_alias() {
        let st = json!({
            "id": "bsky:abc",
            "uri": "at://did:plc:wafrn/app.bsky.feed.post/3abc",
            "source": "bluesky",
            "content": "Anonymous asked: Desktop Stripper\n\nhttps://www.youtube.com/watch?v=CiVtoO65BRY",
            "account": {"acct": "wafrn.net", "display_name": "Wafrn", "id": "did:plc:wafrn"},
            "vaak_fedi_twin": "https://app.wafrn.net/fediverse/post/html-ask"
        });
        let html = paint_lean_feed_card(&st);
        assert!(html.contains("data-fedi-twin=\"https://app.wafrn.net/fediverse/post/html-ask\""), "{html}");
    }

    #[test]
    fn timeline_ask_parses_anonymous_wafrn_compact_form() {
        let st = json!({
            "uri": "https://app.wafrn.net/fediverse/post/anonymous-ask",
            "content": "anonymous asked\n\nthoughts on crows and ravens?\n\ngive them shiny stuff",
            "account": {"acct": "admin@app.wafrn.net", "display_name": "Wafrn"}
        });
        let html = paint_lean_embed(&st, false);
        assert!(html.contains("ask-container"), "{html}");
        assert!(html.contains("thoughts on crows and ravens?"), "{html}");
        assert!(html.contains("give them shiny stuff"), "{html}");
        assert!(html.contains("anonymous asked"), "{html}");
        assert!(!html.contains("ask-divider"), "{html}");
        assert!(html.find("ask-container").unwrap() < html.find("feed-body").unwrap(), "{html}");
    }

    fn account(acct: &str, uri: &str) -> serde_json::Value {
        json!({"acct": acct, "display_name": acct, "uri": uri, "url": uri, "avatar": "https://example.test/a.png"})
    }

    fn image(url: &str) -> serde_json::Value {
        json!({"type": "image", "url": url, "preview_url": url})
    }

    fn assert_quote_media_inside(html: &str, quoted: &str, parent: Option<&str>) {
        let quote = html.find("class=\"quote-block").unwrap_or_else(|| panic!("missing quote: {html}"));
        let media = html.find(quoted).unwrap_or_else(|| panic!("missing quoted media: {html}"));
        assert!(media > quote, "quoted media rendered outside the quote: {html}");
        assert!(!html[..quote].contains(quoted), "quoted media also rendered outside the quote: {html}");
        if let Some(parent) = parent {
            let at = html.find(parent).unwrap_or_else(|| panic!("missing parent media: {html}"));
            assert!(at < quote, "parent media moved into the quote: {html}");
        }
    }

    fn assert_copy(html: &str, object: &str, view: &str) {
        let value = if let Some((key, id)) = crate::library::actions::local_note_parts(object) {
            format!("data-copy-value=\"https://mkultra.monster/vaak/@{key}/{id}\"")
        } else {
            format!(
                "data-copy-value=\"https://mkultra.monster/vaak/?view=status&amp;object={}&amp;from={}\"",
                urlencoding_encode(object),
                urlencoding_encode(view)
            )
        };
        assert!(html.contains(&value), "copy link missing for {object} on {view}: {html}");
        assert!(html.contains(">Copy link</button>"), "{html}");
        assert!(!html.contains("%23announce-") && !html.contains("#announce-"), "boost wrapper id leaked: {html}");
    }

    #[test]
    fn timeline_quote_boost_combinations_keep_media_links_and_copy() {
        let viewer = "https://mkultra.monster/users/fixture";
        let quote_post = "https://quoter.example/users/quoter/statuses/2";
        let original = "https://origin.example/users/author/statuses/1";
        let local_note = "https://mkultra.monster/users/alice/notes/abc";
        let own_note = "https://mkultra.monster/users/fixture/notes/ownquote";
        let bsky = "https://bsky.app/profile/did:plc:quoted/post/rkey";
        let quoted_media = "https://media.test/quoted.jpg";
        let parent_media = "https://media.test/parent.jpg";

        let boost_of_quote = json!({
            "id": "announce-wrapper",
            "uri": format!("{quote_post}#announce-7"),
            "url": format!("{quote_post}#announce-7"),
            "content": "",
            "account": account("booster@remote.example", "https://remote.example/users/booster"),
            "media_attachments": [],
            "reblog": {
                "id": "2",
                "uri": quote_post,
                "url": quote_post,
                "content": "<p>commentary from the quoter</p>",
                "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
                "media_attachments": [image(parent_media), image(quoted_media)],
                "quote": {"quoted_status": {
                    "id": "1",
                    "uri": original,
                    "url": original,
                    "content": "<p>original with media</p>",
                    "account": account("author@origin.example", "https://origin.example/users/author"),
                    "media_attachments": [image(quoted_media)]
                }}
            }
        });
        let quote_of_boost = json!({
            "id": "quote-of-boost",
            "uri": quote_post,
            "url": quote_post,
            "content": "<p>commentary from the quoter</p>",
            "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
            "media_attachments": [image(quoted_media)],
            "quote": {"quoted_status": {
                "id": "announce-wrapper",
                "uri": format!("{original}#announce-9"),
                "url": format!("{original}#announce-9"),
                "content": "",
                "account": account("booster@remote.example", "https://remote.example/users/booster"),
                "media_attachments": [],
                "reblog": {
                    "id": "1",
                    "uri": original,
                    "url": original,
                    "content": "<p>original with media</p>",
                    "account": account("author@origin.example", "https://origin.example/users/author"),
                    "media_attachments": [image(quoted_media)]
                }
            }}
        });
        let plain_quote = json!({
            "id": "plain-quote",
            "uri": quote_post,
            "url": quote_post,
            "content": "<p>commentary from the quoter</p>",
            "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
            "media_attachments": [],
            "quote": {"quoted_status": {
                "id": "1", "uri": original, "url": original, "content": "<p>original with media</p>",
                "account": account("author@origin.example", "https://origin.example/users/author"),
                "media_attachments": [image(quoted_media)]
            }}
        });
        let bsky_quote = json!({
            "id": "bsky-quote",
            "uri": quote_post,
            "url": quote_post,
            "content": "<p>commentary from the quoter</p>",
            "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
            "media_attachments": [],
            "quote": {"quoted_status": {
                "id": "bsky:rkey",
                "uri": "at://did:plc:quoted/app.bsky.feed.post/rkey",
                "url": bsky,
                "source": "bluesky",
                "content": "<p>bluesky original</p>",
                "account": account("quoted.bsky.social", "https://bsky.app/profile/did:plc:quoted"),
                "media_attachments": [image(quoted_media)]
            }}
        });
        let bsky_boost_quote = json!({
            "id": "quote-of-bsky-boost",
            "uri": quote_post,
            "url": quote_post,
            "content": "<p>commentary from the quoter</p>",
            "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
            "media_attachments": [image(quoted_media)],
            "quote": {"quoted_status": {
                "content": "",
                "uri": "at://did:plc:booster/app.bsky.feed.post/boost#announce-4",
                "url": "https://bsky.app/profile/did:plc:booster/post/boost#announce-4",
                "media_attachments": [],
                "account": account("booster.bsky.social", "https://bsky.app/profile/did:plc:booster"),
                "reblog": {
                    "uri": "at://did:plc:quoted/app.bsky.feed.post/rkey",
                    "url": bsky,
                    "content": "<p>bluesky original</p>",
                    "account": account("quoted.bsky.social", "https://bsky.app/profile/did:plc:quoted"),
                    "media_attachments": [image(quoted_media)]
                }
            }}
        });
        let local_quote = json!({
            "id": "local-quote",
            "uri": quote_post,
            "url": quote_post,
            "content": "<p>commentary from the quoter</p>",
            "account": account("quoter@quoter.example", "https://quoter.example/users/quoter"),
            "media_attachments": [],
            "quote": {"quoted_status": {
                "id": "abc", "uri": local_note, "url": local_note, "content": "<p>local original</p>",
                "account": account("alice", "https://mkultra.monster/users/alice"),
                "media_attachments": [image(quoted_media)]
            }}
        });
        let own_boost = json!({
            "id": "own-announce",
            "uri": format!("{own_note}#announce-3"),
            "content": "",
            "account": account("fixture", viewer),
            "reblog": {
                "id": "8",
                "uri": own_note,
                "url": own_note,
                "content": "<p>my quote</p>",
                "account": account("fixture", viewer),
                "media_attachments": [image(quoted_media)],
                "quote": {"quoted_status": {
                    "uri": original, "url": original, "content": "<p>original with media</p>",
                    "account": account("author@origin.example", "https://origin.example/users/author"),
                    "media_attachments": [image(quoted_media)]
                }}
            }
        });

        fn stamp_created(value: &mut serde_json::Value) {
            if let Some(obj) = value.as_object_mut() {
                if obj.contains_key("uri") {
                    obj.entry("created_at").or_insert_with(|| json!("2026-10-05T05:00:00.000Z"));
                }
                for child in obj.values_mut() {
                    stamp_created(child);
                }
            }
        }
        let mut fixtures = [
            boost_of_quote, quote_of_boost, plain_quote, bsky_quote, bsky_boost_quote, local_quote, own_boost,
        ];
        for fixture in &mut fixtures {
            stamp_created(fixture);
        }
        let boost_of_quote = &fixtures[0];
        let quote_of_boost = &fixtures[1];
        let plain_quote = &fixtures[2];
        let bsky_quote = &fixtures[3];
        let bsky_boost_quote = &fixtures[4];
        let local_quote = &fixtures[5];
        let own_boost = &fixtures[6];

        for view in ["home", "local", "feed"] {
            let boosted = paint_lean_feed_card_opts(&boost_of_quote, view, viewer);
            assert_quote_media_inside(&boosted, quoted_media, Some(parent_media));
            assert_copy(&boosted, quote_post, view);
            assert!(boosted.contains("commentary from the quoter"), "{boosted}");
            assert!(!boosted.contains("announce/"), "{boosted}");

            let quoted_boost = paint_lean_feed_card_opts(&quote_of_boost, view, viewer);
            assert_quote_media_inside(&quoted_boost, quoted_media, None);
            assert_copy(&quoted_boost, quote_post, view);
            assert!(quoted_boost.contains(&format!("object={}&amp;from={view}", urlencoding_encode(original))) || quoted_boost.contains(&format!("object={}&from={view}", urlencoding_encode(original))), "{quoted_boost}");

            let plain = paint_lean_feed_card_opts(&plain_quote, view, viewer);
            assert_quote_media_inside(&plain, quoted_media, None);
            assert_copy(&plain, quote_post, view);

            let bluesky = paint_lean_feed_card_opts(&bsky_quote, view, viewer);
            assert_quote_media_inside(&bluesky, quoted_media, None);
            assert_copy(&bluesky, quote_post, view);
            assert!(bluesky.contains(&urlencoding_encode(bsky)), "bluesky quote did not open the original: {bluesky}");

            let bluesky_boost = paint_lean_feed_card_opts(&bsky_boost_quote, view, viewer);
            assert_quote_media_inside(&bluesky_boost, quoted_media, None);
            assert_copy(&bluesky_boost, quote_post, view);
            assert!(bluesky_boost.contains(&urlencoding_encode(bsky)), "{bluesky_boost}");

            let local = paint_lean_feed_card_opts(&local_quote, view, viewer);
            assert_quote_media_inside(&local, quoted_media, None);
            assert_copy(&local, quote_post, view);
            assert!(local.contains("/vaak/@alice/abc"), "{local}");

            let own = paint_lean_feed_card_opts(&own_boost, view, viewer);
            assert_quote_media_inside(&own, quoted_media, None);
            assert_copy(&own, own_note, view);
            assert!(own.contains("/vaak/@fixture/ownquote"), "{own}");
        }

        let mut unresolved = plain_quote.clone();
        unresolved["media_attachments"] = json!([image(parent_media), image(quoted_media)]);
        unresolved["quote"]["quoted_status"]["media_attachments"] = json!([]);
        let html = paint_lean_feed_card_opts(&unresolved, "home", viewer);
        let quote = html.find("class=\"quote-block").unwrap();
        assert!(html.find(quoted_media).unwrap() < quote, "unproved parent media moved inside: {html}");
    }

}

#[cfg(test)]
mod privacy_settings_tests {
    use super::*;
    use serde_json::json;
    #[test]
    fn auto_unblur_applies_to_sensitive_media_but_keeps_explicit_warnings() {
        let mut st = json!({"uri":"https://remote.test/posts/1","content":"<p>body</p>","sensitive":true,"spoiler_text":"","account":{"uri":"https://remote.test/users/a","acct":"a"}});
        let mut moderation = crate::hidden::ViewerModeration::default();
        stamp_viewer_moderation_tree(&mut st, &moderation);
        assert!(paint_lean_feed_card(&st).contains("cw-gate"));
        moderation.auto_unblur_sensitive = true;
        stamp_viewer_moderation_tree(&mut st, &moderation);
        assert!(!paint_lean_feed_card(&st).contains("cw-gate"));
        st["spoiler_text"] = json!("Explicit warning");
        assert!(paint_lean_feed_card(&st).contains("cw-gate"));
    }
    #[test]
    fn preference_reaches_quotes_inside_boosts() {
        let mut st = json!({"reblog":{"quote":{"quoted_status":{"content":"nested", "sensitive":true}}}});
        let mut moderation = crate::hidden::ViewerModeration::default();
        moderation.auto_unblur_sensitive = true;
        stamp_viewer_moderation_tree(&mut st, &moderation);
        assert_eq!(st["reblog"]["quote"]["quoted_status"]["_vaak_auto_unblur_sensitive"], json!(true));
    }
}

/// Notifications and Mentions paint with paint_lean_embed_from. These pin the
/// shared media/quote/poll contract on that path too.
#[cfg(test)]
mod notification_contract {
    use super::*;
    use serde_json::json;

    const IMG: &str = "https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:abc/bafkreiaaa@jpeg";
    const QIMG: &str = "https://cdn.bsky.app/img/feed_fullsize/plain/did:plc:q/bafkreiqqq@jpeg";

    fn status(id: &str, media: Value) -> Value {
        json!({
            "id": id, "uri": format!("https://social.example/notes/{id}"), "url": format!("https://social.example/notes/{id}"),
            "content": "<p>look</p>", "created_at": "2026-10-19T05:00:00.000Z",
            "account": {"acct": "a@social.example", "display_name": "A", "avatar": "https://social.example/a.png", "uri": "https://social.example/users/a"},
            "media_attachments": media
        })
    }

    #[test]
    fn notification_embed_paints_media() {
        let st = status("1", json!([{"id": "m1", "type": "image", "url": IMG, "preview_url": IMG}]));
        assert!(vaak_types::check_timeline_status(&st).is_empty());
        let html = paint_lean_embed_from(&st, false, "mentions", "", true);
        assert!(html.contains(IMG), "{html}");
    }

    #[test]
    fn notification_embed_keeps_quote_media_in_the_quote() {
        let mut st = status("1", json!([]));
        st["quote"] = json!({"state": "accepted", "quoted_status": status("2", json!([{"id": "q1", "type": "image", "url": QIMG, "preview_url": QIMG}]))});
        assert!(vaak_types::check_timeline_status(&st).is_empty());
        let html = paint_lean_embed_from(&st, false, "mentions", "", true);
        let at = html.find(QIMG).unwrap_or_else(|| panic!("quoted image must paint: {html}"));
        let quote = html.find("quote").unwrap_or_else(|| panic!("quote block: {html}"));
        assert!(quote < at, "quoted image must sit inside the quote: {html}");
    }

    #[test]
    fn notification_embed_paints_a_remote_poll_read_only() {
        let mut st = status("1", json!([]));
        st["poll"] = json!({"id": "0", "expired": false, "multiple": false, "votes_count": 4, "voters_count": 4,
            "voted": false, "expires_label": "", "options": [{"title": "yes", "votes_count": 3}, {"title": "no", "votes_count": 1}]});
        assert!(vaak_types::check_timeline_status(&st).is_empty());
        let html = paint_lean_embed_from(&st, false, "mentions", "", true);
        assert!(html.contains("poll-block") && html.contains("yes"), "{html}");
        assert!(!html.contains("poll_vote"), "a remote poll has no local vote form: {html}");
    }

    #[test]
    fn notification_embed_paints_the_viewers_remote_poll_vote() {
        let mut st = status("1", json!([]));
        let id = (vaak_types::REMOTE_POLL_ID_BASE + 7).to_string();
        st["poll"] = json!({"id": id, "expired": false, "multiple": true, "votes_count": 5, "voters_count": 4,
            "voted": true, "own_votes": [1], "expires_label": "", "options": [{"title": "yes", "votes_count": 3}, {"title": "no", "votes_count": 2}]});
        assert!(vaak_types::check_timeline_status(&st).is_empty());
        let html = paint_lean_embed_from(&st, false, "home", "", true);
        assert!(html.contains("Poll · voted") && !html.contains("poll-vote-form"), "{html}");
        let mine = html.find("poll-opt--own").unwrap_or_else(|| panic!("own choice marked: {html}"));
        assert!(html[mine..].contains("no") && !html[mine..].contains("yes"), "only the chosen option is marked: {html}");
        st["poll"]["voted"] = json!(false);
        st["poll"]["own_votes"] = json!([]);
        let html = paint_lean_embed_from(&st, false, "home", "", true);
        assert!(html.contains("poll-vote-form") && html.contains(&format!("value=\"{id}\"")), "an open remote poll takes votes: {html}");
    }
}
