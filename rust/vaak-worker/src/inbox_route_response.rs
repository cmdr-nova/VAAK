//! Shadow prediction for incoming `Accept` and `Reject` (Rust cutover F7).
//!
//! These answer something we sent: a quote request (FEP-044f), a relay
//! `Follow` of Public, or a local account's `Follow` of a remote account.
//! `ap_route_verified_activity` tries them in that order:
//!
//! 1. `ap_quote_response_handle`: the object is an embedded `QuoteRequest`, or
//!    a string `https://mkultra.monster/users/…/quote`. Its exact result needs
//!    remote fetches (the quoted note, the QuoteAuthorization), so the
//!    prediction is only the family, `quote`; the drain agrees on any
//!    `quote_*` result.
//! 2. `ap_relay_handle_accept` / `_reject`: the Follow id (a string object, or
//!    an embedded `Follow`'s https id) matches `ap_relays.follow_activity_id`:
//!    `relay_accepted {relay_id}` / `relay_rejected {relay_id}`.
//! 3. `ap_follow_response_apply`: an embedded Follow by a local actor whose
//!    object matches the signer (same id or host), or a string Follow id found
//!    in `following.follow_activity_id` with a matching followed actor:
//!    `follow_accepted {owner} {followed}` / `follow_rejected {owner}
//!    {followed}`. An Accept of a Follow *of* a local actor is
//!    `follow_accept_ack`.
//!
//! Anything else is `response_none`: PHP falls through to its later branches.

use serde_json::Value;
use tokio_postgres::Client;

use crate::inbox_route_shadow::as_id;

/// What the classification needs from the database, decided without it.
#[derive(Debug, PartialEq)]
pub(crate) enum Response {
    Quote,
    /// The relay Follow id to look up, then the follow step after it.
    Lookup { accept: bool, relay_id: Option<String>, follow: Follow },
}

#[derive(Debug, PartialEq)]
pub(crate) enum Follow {
    /// Embedded Follow by a local actor; `ok` when the signer matches its object.
    Outbound { owner: String, followed: String, ok: bool },
    /// Embedded Follow of a local actor.
    Ack,
    /// A Follow id to find in `following`; the signer is checked against its row.
    ById { follow_id: String, signer: String },
    None,
}

/// `ap_follow_state_id`: an https string (trimmed, trailing slash dropped) or
/// an object's `id`, else "".
fn state_id(v: &Value) -> String {
    match v {
        Value::String(s) => {
            let s = s.trim();
            if s.starts_with("https://") { s.trim_end_matches('/').to_string() } else { String::new() }
        }
        Value::Object(o) => o.get("id").map(state_id).unwrap_or_default(),
        _ => String::new(),
    }
}

/// `ap_follow_actor_is_local`: `https://mkultra.monster/users/{key}`.
fn actor_is_local(id: &str) -> bool {
    let id = id.trim().trim_end_matches('/');
    let Some(rest) = id.strip_prefix("https://") else { return false };
    let (host, path) = rest.split_once('/').map_or((rest, ""), |(h, p)| (h, p));
    if !host.eq_ignore_ascii_case("mkultra.monster") {
        return false;
    }
    let Some(key) = path.strip_prefix("users/") else { return false };
    !key.is_empty() && key.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'_')
}

fn host_of(id: &str) -> String {
    id.strip_prefix("https://")
        .or_else(|| id.strip_prefix("http://"))
        .map(|r| r.split(['/', '?', '#']).next().unwrap_or(""))
        .map(|h| h.rsplit_once('@').map_or(h, |(_, h)| h))
        .map(|h| h.split(':').next().unwrap_or("").to_ascii_lowercase())
        .unwrap_or_default()
}

/// `ap_follow_response_actor_matches`.
pub(crate) fn actor_matches(signer: &str, followed: &str) -> bool {
    let a = signer.trim().trim_end_matches('/');
    let b = followed.trim().trim_end_matches('/');
    if a.is_empty() || b.is_empty() || !a.starts_with("https://") {
        return false;
    }
    if a == b {
        return true;
    }
    let left = host_of(a);
    !left.is_empty() && left == host_of(b)
}

/// `ap_relay_follow_id_from_accept_object`.
fn relay_follow_id(object: &Value) -> Option<String> {
    match object {
        Value::String(s) if s.starts_with("https://") => Some(s.trim_end_matches('/').to_string()),
        Value::Object(o) if o.get("type").and_then(Value::as_str) == Some("Follow") => {
            let id = o.get("id")?.as_str()?;
            id.starts_with("https://").then(|| id.to_string())
        }
        _ => None,
    }
}

fn is_quote(object: &Value) -> bool {
    match object {
        Value::String(s) => {
            s.starts_with("https://mkultra.monster/users/") && s.trim_end_matches('/').ends_with("/quote")
        }
        Value::Object(o) => o.get("type").and_then(Value::as_str) == Some("QuoteRequest"),
        _ => false,
    }
}

/// `ap_follow_response_classify` + the outbound/ack parts of `_apply`.
fn follow_step(doc: &Value, accept: bool) -> Follow {
    let signer = doc.get("actor").map(state_id).unwrap_or_default();
    match doc.get("object") {
        Some(Value::Object(o))
            if o.get("type").and_then(Value::as_str).is_some_and(|t| t.eq_ignore_ascii_case("Follow")) =>
        {
            let inner_actor = o.get("actor").map(state_id).unwrap_or_default();
            let inner_object = o.get("object").map(state_id).unwrap_or_default();
            if !inner_actor.is_empty() && actor_is_local(&inner_actor) {
                let ok = !inner_object.is_empty() && actor_matches(&signer, &inner_object);
                return Follow::Outbound { owner: inner_actor, followed: inner_object, ok };
            }
            if !inner_object.is_empty() && actor_is_local(&inner_object) {
                return if accept { Follow::Ack } else { Follow::None };
            }
            Follow::None
        }
        Some(Value::String(s)) if s.trim().starts_with("https://") => {
            Follow::ById { follow_id: s.trim().trim_end_matches('/').to_string(), signer }
        }
        _ => Follow::None,
    }
}

/// Classify an `Accept`/`Reject` body, or None for any other activity (or one
/// without an actor, which PHP never routes here).
pub(crate) fn classify(doc: &Value) -> Option<Response> {
    let accept = match doc.get("type")?.as_str()? {
        "Accept" => true,
        "Reject" => false,
        _ => return None,
    };
    doc.get("actor").and_then(as_id)?;
    let object = doc.get("object").unwrap_or(&Value::Null);
    if is_quote(object) {
        return Some(Response::Quote);
    }
    Some(Response::Lookup { accept, relay_id: relay_follow_id(object), follow: follow_step(doc, accept) })
}

fn verb(accept: bool) -> &'static str {
    if accept { "accepted" } else { "rejected" }
}

/// The prediction string for a classified response.
pub(crate) async fn predict(db: &Client, r: &Response) -> anyhow::Result<String> {
    let (accept, relay_id, follow) = match r {
        Response::Quote => return Ok("quote".to_string()),
        Response::Lookup { accept, relay_id, follow } => (*accept, relay_id, follow),
    };
    if let Some(id) = relay_id {
        let slash = format!("{id}/");
        if let Some(row) = db
            .query_opt(
                "SELECT id::bigint FROM ap_relays WHERE follow_activity_id = $1 OR follow_activity_id = $2 LIMIT 1",
                &[id, &slash],
            )
            .await?
        {
            return Ok(format!("relay_{} {}", verb(accept), row.get::<_, i64>(0)));
        }
    }
    Ok(match follow {
        Follow::Outbound { owner, followed, ok: true } => format!("follow_{} {owner} {followed}", verb(accept)),
        Follow::Ack => "follow_accept_ack".to_string(),
        Follow::ById { follow_id, signer } => {
            let row = db
                .query_opt(
                    "SELECT owner_actor_id, actor_id FROM following WHERE follow_activity_id = $1 LIMIT 1",
                    &[follow_id],
                )
                .await?;
            match row {
                Some(row) => {
                    let owner = row.get::<_, String>(0).trim_end_matches('/').to_string();
                    let followed = row.get::<_, String>(1).trim_end_matches('/').to_string();
                    if !owner.is_empty() && !followed.is_empty() && actor_matches(signer, &followed) {
                        format!("follow_{} {owner} {followed}", verb(accept))
                    } else {
                        "response_none".to_string()
                    }
                }
                None => "response_none".to_string(),
            }
        }
        _ => "response_none".to_string(),
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    const ME: &str = "https://mkultra.monster/users/cmdr_nova";

    #[test]
    fn only_accept_and_reject_with_an_actor() {
        assert_eq!(classify(&json!({"type": "Follow", "actor": "https://r.test/u/a"})), None);
        assert_eq!(classify(&json!({"type": "Accept", "object": "https://r.test/f/1"})), None);
        assert_eq!(classify(&json!({"type": "accept", "actor": "https://r.test/u/a"})), None);
    }

    #[test]
    fn quote_requests_come_first() {
        let embedded = json!({"type": "Accept", "actor": "https://r.test/u/a", "object": {"type": "QuoteRequest", "id": "https://r.test/x"}});
        assert_eq!(classify(&embedded), Some(Response::Quote));
        let by_uri = json!({"type": "Reject", "actor": "https://r.test/u/a", "object": format!("{ME}/notes/1/quote/")});
        assert_eq!(classify(&by_uri), Some(Response::Quote));
        let foreign = json!({"type": "Accept", "actor": "https://r.test/u/a", "object": "https://r.test/notes/1/quote"});
        assert!(matches!(classify(&foreign), Some(Response::Lookup { .. })));
    }

    #[test]
    fn outbound_follow_checks_the_signer() {
        let doc = |signer: &str| {
            json!({"type": "Accept", "actor": signer, "object": {"type": "follow", "id": "https://mkultra.monster/f/1", "actor": ME, "object": "https://r.test/u/b/"}})
        };
        let Some(Response::Lookup { accept: true, relay_id, follow }) = classify(&doc("https://r.test/u/b")) else { panic!() };
        // "follow" is not "Follow": the relay step does not take it, the follow step does.
        assert_eq!(relay_id, None);
        assert_eq!(follow, Follow::Outbound { owner: ME.into(), followed: "https://r.test/u/b".into(), ok: true });
        let Some(Response::Lookup { follow, .. }) = classify(&doc("https://r.test/actor")) else { panic!() };
        assert!(matches!(follow, Follow::Outbound { ok: true, .. }), "same host matches");
        let Some(Response::Lookup { follow, .. }) = classify(&doc("https://other.test/u/b")) else { panic!() };
        assert!(matches!(follow, Follow::Outbound { ok: false, .. }));
    }

    #[test]
    fn ack_only_for_accept() {
        let doc = |t: &str| {
            json!({"type": t, "actor": "https://r.test/u/a", "object": {"type": "Follow", "id": "https://r.test/f/1", "actor": "https://r.test/u/a", "object": ME}})
        };
        let Some(Response::Lookup { relay_id, follow, .. }) = classify(&doc("Accept")) else { panic!() };
        assert_eq!(relay_id.as_deref(), Some("https://r.test/f/1"));
        assert_eq!(follow, Follow::Ack);
        let Some(Response::Lookup { follow, .. }) = classify(&doc("Reject")) else { panic!() };
        assert_eq!(follow, Follow::None);
    }

    #[test]
    fn string_objects_look_up_by_id() {
        let doc = json!({"type": "Reject", "actor": {"id": "https://r.test/u/a/"}, "object": " https://mkultra.monster/follows/9/ "});
        let Some(Response::Lookup { accept: false, relay_id, follow }) = classify(&doc) else { panic!() };
        // The relay step does not trim surrounding spaces (it needs an https prefix).
        assert_eq!(relay_id, None);
        assert_eq!(
            follow,
            Follow::ById { follow_id: "https://mkultra.monster/follows/9".into(), signer: "https://r.test/u/a".into() }
        );
    }

    #[test]
    fn local_actor_shapes() {
        assert!(actor_is_local(ME));
        assert!(actor_is_local("https://MKULTRA.monster/users/a_1/"));
        assert!(!actor_is_local("https://mkultra.monster/users/a/notes/1"));
        assert!(!actor_is_local("https://vaak.monster/users/a"));
        assert!(!actor_is_local("http://mkultra.monster/users/a"));
    }
}
