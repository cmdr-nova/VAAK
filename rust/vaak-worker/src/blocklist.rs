//! Server block-list subscriptions: fetch and read a shared domain block list
//! for api/ap-blocklist-sync.php, which applies it with the usual server-block
//! side effects (ap_block_upsert / ap_block_remove).
//!
//! `POST /internal/blocklist/fetch` `{protocol_version:1, url}` answers
//! `{ok:true, format, entries:[{domain, severity, comment}], skipped}` or
//! `{ok:false, reason}`. Read formats:
//! - Mastodon's domain-block CSV export (`#domain,#severity,...`), the format
//!   shared lists (Oliphant, Garden Fence, FediSeer exports) are published in;
//! - plain text, one domain per line, `#` comments.
//!
//! Only https, public addresses (checked before connecting, then pinned), at
//! most 3 redirects (each checked again), 4 MB and 20 000 entries.
//! Obfuscated entries (`exa*ple.com`) can't be matched and are skipped.

use axum::{
    body::Bytes,
    http::{HeaderMap, StatusCode},
    response::{IntoResponse, Response},
};
use serde::Deserialize;
use serde_json::{json, Value};
use std::time::Duration;

const MAX_BYTES: usize = 4 * 1024 * 1024;
const MAX_ENTRIES: usize = 20_000;
const MAX_REDIRECTS: usize = 3;

#[derive(Deserialize)]
struct Request {
    protocol_version: i64,
    url: String,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub(crate) struct Entry {
    pub domain: String,
    /// "suspend" (block) or "silence" (mute). Lists' "noop" rows are dropped.
    pub severity: &'static str,
    pub comment: String,
}

pub(crate) async fn fetch_route(headers: HeaderMap, bytes: Bytes) -> Response {
    if !crate::admin_read::token_ok(&headers) {
        return StatusCode::NOT_FOUND.into_response();
    }
    let Ok(req) = serde_json::from_slice::<Request>(&bytes) else {
        return StatusCode::BAD_REQUEST.into_response();
    };
    if req.protocol_version != 1 || !req.url.starts_with("https://") || req.url.len() > 2000 {
        return StatusCode::BAD_REQUEST.into_response();
    }
    match fetch(&req.url).await {
        Ok(body) => {
            let (format, entries, skipped) = parse(&body);
            reply(json!({
                "ok": true,
                "format": format,
                "skipped": skipped,
                "entries": entries.iter().map(|e| json!({"domain": e.domain, "severity": e.severity, "comment": e.comment})).collect::<Vec<_>>(),
            }))
        }
        Err(reason) => reply(json!({"ok": false, "reason": reason})),
    }
}

fn reply(mut body: Value) -> Response {
    body["protocol_version"] = json!(1);
    axum::Json(body).into_response()
}

/// The list's text, following at most 3 redirects, each to a checked public
/// https address. The reason is a short code PHP shows the admin.
async fn fetch(start: &str) -> Result<String, &'static str> {
    let mut url = reqwest::Url::parse(start).map_err(|_| "bad_url")?;
    for _ in 0..=MAX_REDIRECTS {
        if url.scheme() != "https" || !url.username().is_empty() || url.password().is_some() {
            return Err("bad_url");
        }
        if url.port().is_some_and(|p| p != 443) {
            return Err("bad_url");
        }
        let host = url.host_str().ok_or("bad_url")?.to_ascii_lowercase();
        let addrs = match crate::direct_preview::eligible_addrs(url.as_str(), &crate::direct_preview::SystemDns).await {
            Ok(Some(addrs)) => addrs,
            Ok(None) => return Err("private_address"),
            Err(_) => return Err("dns_failed"),
        };
        let pinned: Vec<std::net::SocketAddr> = addrs.iter().map(|ip| std::net::SocketAddr::new(*ip, 443)).collect();
        let client = reqwest::Client::builder()
            .redirect(reqwest::redirect::Policy::none())
            .timeout(Duration::from_secs(20))
            .connect_timeout(Duration::from_secs(5))
            .resolve_to_addrs(&host, &pinned)
            .user_agent("VAAK block-list sync (+https://mkultra.monster/vaak/)")
            .build()
            .map_err(|_| "client")?;
        let mut res = client.get(url.clone()).send().await.map_err(|_| "unreachable")?;
        if res.status().is_redirection() {
            let next = res
                .headers()
                .get(reqwest::header::LOCATION)
                .and_then(|v| v.to_str().ok())
                .and_then(|loc| url.join(loc).ok())
                .ok_or("bad_redirect")?;
            url = next;
            continue;
        }
        if !res.status().is_success() {
            return Err("http_error");
        }
        if res.content_length().is_some_and(|n| n as usize > MAX_BYTES) {
            return Err("too_large");
        }
        let mut body: Vec<u8> = Vec::new();
        while let Some(chunk) = res.chunk().await.map_err(|_| "unreachable")? {
            if body.len() + chunk.len() > MAX_BYTES {
                return Err("too_large");
            }
            body.extend_from_slice(&chunk);
        }
        return String::from_utf8(body).map_err(|_| "not_text");
    }
    Err("too_many_redirects")
}

/// (format, entries, skipped rows) for a list's text.
pub(crate) fn parse(body: &str) -> (&'static str, Vec<Entry>, usize) {
    let body = body.trim_start_matches('\u{feff}');
    let mut lines = body.lines().map(str::trim).filter(|l| !l.is_empty());
    let first = lines.clone().next().unwrap_or("");
    let header: Vec<String> = split_csv(first).iter().map(|h| h.trim().trim_start_matches('#').to_ascii_lowercase()).collect();
    let csv = header.first().is_some_and(|h| h == "domain") && first.contains(',');
    let mut seen = std::collections::HashSet::new();
    let mut entries = Vec::new();
    let mut skipped = 0;
    if csv {
        let col = |name: &str| header.iter().position(|h| h == name);
        let (sev_col, comment_col) = (col("severity"), col("public_comment").or_else(|| col("comment")));
        lines.next();
        for line in lines {
            let cells = split_csv(line);
            let severity = match sev_col.and_then(|i| cells.get(i)).map(|s| s.trim().to_ascii_lowercase()).as_deref() {
                None | Some("") | Some("suspend") => "suspend",
                Some("silence") | Some("limit") => "silence",
                _ => {
                    skipped += 1;
                    continue;
                }
            };
            let comment = comment_col.and_then(|i| cells.get(i)).map(|s| clip(s, 300)).unwrap_or_default();
            push(&mut entries, &mut seen, &mut skipped, cells.first().map(String::as_str).unwrap_or(""), severity, comment);
            if entries.len() >= MAX_ENTRIES {
                break;
            }
        }
        return ("mastodon_csv", entries, skipped);
    }
    for line in lines {
        if line.starts_with('#') || line.starts_with("//") || line.starts_with('!') {
            continue;
        }
        let domain = line.split(|c: char| c.is_whitespace() || c == ',' || c == ';').next().unwrap_or("");
        push(&mut entries, &mut seen, &mut skipped, domain, "suspend", String::new());
        if entries.len() >= MAX_ENTRIES {
            break;
        }
    }
    ("plain", entries, skipped)
}

fn push(entries: &mut Vec<Entry>, seen: &mut std::collections::HashSet<String>, skipped: &mut usize, raw: &str, severity: &'static str, comment: String) {
    match normalize_domain(raw) {
        Some(domain) if seen.insert(domain.clone()) => entries.push(Entry { domain, severity, comment }),
        Some(_) => {}
        None => *skipped += 1,
    }
}

/// A plain lower-case host name, or None (obfuscated, IP, wildcard-only,
/// one label, or not a host at all). `*.example.com` means example.com.
pub(crate) fn normalize_domain(raw: &str) -> Option<String> {
    let mut d = raw.trim().trim_matches('"').trim().to_ascii_lowercase();
    if let Some(rest) = d.strip_prefix("https://").or_else(|| d.strip_prefix("http://")) {
        d = rest.split('/').next().unwrap_or("").to_string();
    }
    let d = d.trim_start_matches("*.").trim_start_matches('.').trim_end_matches('.');
    if d.is_empty() || d.len() > 253 || !d.contains('.') || d.parse::<std::net::IpAddr>().is_ok() {
        return None;
    }
    let ok = d.split('.').all(|label| {
        !label.is_empty()
            && label.len() <= 63
            && !label.starts_with('-')
            && !label.ends_with('-')
            && label.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
    });
    ok.then(|| d.to_string())
}

fn clip(s: &str, max: usize) -> String {
    s.trim().chars().filter(|c| !c.is_control()).take(max).collect()
}

/// One CSV line (RFC 4180 quoting, no embedded newlines).
fn split_csv(line: &str) -> Vec<String> {
    let mut out = Vec::new();
    let mut cur = String::new();
    let mut quoted = false;
    let mut chars = line.chars().peekable();
    while let Some(c) = chars.next() {
        match c {
            '"' if quoted && chars.peek() == Some(&'"') => {
                cur.push('"');
                chars.next();
            }
            '"' => quoted = !quoted,
            ',' if !quoted => out.push(std::mem::take(&mut cur)),
            _ => cur.push(c),
        }
    }
    out.push(cur);
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_mastodon_csv_exports() {
        let body = "\u{feff}#domain,#severity,#reject_media,#reject_reports,#public_comment,#obfuscate\n\
            bad.example,suspend,true,true,\"Harassment, spam\",false\n\
            Loud.Example,silence,false,false,,false\n\
            meh.example,noop,false,false,,false\n\
            exa*ple.com,suspend,true,true,,true\n\
            bad.example,suspend,true,true,dupe,false\n";
        let (format, entries, skipped) = parse(body);
        assert_eq!(format, "mastodon_csv");
        assert_eq!(entries, vec![
            Entry { domain: "bad.example".into(), severity: "suspend", comment: "Harassment, spam".into() },
            Entry { domain: "loud.example".into(), severity: "silence", comment: String::new() },
        ]);
        assert_eq!(skipped, 2, "noop and obfuscated rows are skipped");
    }

    #[test]
    fn reads_csv_without_hash_headers_or_severity() {
        let (format, entries, _) = parse("domain,comment\nspam.example,bots\n");
        assert_eq!(format, "mastodon_csv");
        assert_eq!(entries[0], Entry { domain: "spam.example".into(), severity: "suspend", comment: "bots".into() });
    }

    #[test]
    fn reads_plain_lists() {
        let (format, entries, skipped) = parse("# my list\n\nbad.example\n*.worse.example  # wildcard\nhttps://x.example/about\n127.0.0.1\nlocalhost\n");
        assert_eq!(format, "plain");
        let names: Vec<_> = entries.iter().map(|e| e.domain.as_str()).collect();
        assert_eq!(names, ["bad.example", "worse.example", "x.example"]);
        assert_eq!(skipped, 2);
    }

    #[test]
    fn normalizes_domains() {
        assert_eq!(normalize_domain(" Example.COM. ").as_deref(), Some("example.com"));
        assert_eq!(normalize_domain("xn--bcher-kva.example").as_deref(), Some("xn--bcher-kva.example"));
        for bad in ["", "com", "a..b", "-a.com", "exa*ple.com", "1.2.3.4", "a b.com", "<script>.com"] {
            assert_eq!(normalize_domain(bad), None, "{bad}");
        }
    }
}
