//! Cutover F8 relay shadow: relay-forwarded Creates.
//!
//! Most Creates reach the shared inbox through a relay, signed by the relay
//! rather than the author. PHP never trusts that body: the drain refetches
//! the post from its origin (`ap_inbox_refetch_forwarded_create`) and routes
//! the origin copy, or drops the delivery as `forward_dropped`.
//!
//! With `VAAK_INBOX_ROUTE_RELAY_SHADOW=<percent>` (and the route shadow on),
//! that share of relay-forwarded Creates on the shared inbox gets the same
//! refetch here, before the row is spooled: the object's URL on the claimed
//! actor's host, not a blocked host, every address public, a GET signed as
//! the instance owner (`inbox_key_fetch::signed_get`, no redirects, 256 KiB),
//! and `inbox_origin::forwarded_create` on the answer. The prediction for the
//! rebuilt activity is stored with the row as `origin <prediction>`:
//! `origin forward_dropped`, or the F8 Create prediction (`origin log {…}`
//! with the switch gate checked against the origin copy). `origin unknown_*`
//! (a slow origin, no signing key) and `origin unpredicted` (a copy the F8
//! slices leave alone) carry no prediction. The drain compares
//! (`inbox_drain_create_origin_note`). Rust writes nothing else; PHP still
//! does its own fetch, so a sampled post is fetched twice.

use std::time::Duration;

use serde_json::{json, Map, Value};
use sha2::{Digest as _, Sha256};
use tokio_postgres::Client;

/// A slower origin leaves the row without a prediction (`unknown_timeout`).
const FETCH_DEADLINE: Duration = Duration::from_secs(5);

/// The percent (0 to 100) of relay-forwarded Creates to refetch; 0 when unset.
pub(crate) fn sample_pct() -> u32 {
    std::env::var("VAAK_INBOX_ROUTE_RELAY_SHADOW").ok().and_then(|v| v.trim().parse::<u32>().ok()).unwrap_or(0).min(100)
}

/// Whether this body falls in the sample (by its hash, so a repeat delivery
/// of the same body is picked the same way).
pub(crate) fn sampled(body: &[u8], pct: u32) -> bool {
    match pct {
        0 => false,
        100.. => true,
        _ => u32::from(Sha256::digest(body)[0]) * 100 / 256 < pct,
    }
}

pub(crate) enum Origin {
    Copy(Value),
    Dropped,
    Unknown(&'static str),
}

/// `ap_inbox_refetch_forwarded_create`.
pub(crate) async fn refetch(posted: &Map<String, Value>, blocked: &[String]) -> Origin {
    let Some((url, host)) = crate::inbox_origin::forwarded_create_url(posted) else { return Origin::Dropped };
    if crate::inbox_accept::host_blocked(&host, blocked) {
        return Origin::Dropped;
    }
    let Some(addrs) = crate::inbox_key_fetch::public_addrs(&host).await else { return Origin::Dropped };
    let Some(signer) = crate::inbox_key_fetch::signer(None) else { return Origin::Unknown("signer") };
    let got = match tokio::time::timeout(FETCH_DEADLINE, crate::inbox_key_fetch::signed_get(&signer, &url, &addrs)).await {
        Err(_) => return Origin::Unknown("timeout"),
        // PHP's failed curl is status 0: no copy.
        Ok(Err(_)) => return Origin::Dropped,
        Ok(Ok(got)) => got,
    };
    let mut fetches = Map::new();
    fetches.insert(url, json!({"status": got.status, "doc": origin_doc(got.body.as_deref())}));
    match crate::inbox_origin::forwarded_create(posted, &fetches) {
        Some(activity) => Origin::Copy(activity),
        None => Origin::Dropped,
    }
}

/// `ap_inbox_origin_fetch_live`'s document: a JSON object with a `type`,
/// `id` or `actor` (PHP `isset`), else null.
fn origin_doc(body: Option<&[u8]>) -> Value {
    body.and_then(|b| serde_json::from_slice::<Value>(b).ok())
        .filter(|doc| doc.as_object().is_some_and(|o| ["type", "id", "actor"].iter().any(|k| o.get(*k).is_some_and(|v| !v.is_null()))))
        .unwrap_or(Value::Null)
}

/// The stored prediction for a relay-forwarded Create, or None when the body
/// is not a Create.
pub(crate) async fn predict(db: &Client, blocked: &[String], body: &[u8]) -> Option<String> {
    let posted: Value = serde_json::from_slice(body).ok()?;
    let obj = posted.as_object()?;
    if !obj.get("type").and_then(Value::as_str).is_some_and(|t| t.eq_ignore_ascii_case("Create")) {
        return None;
    }
    Some(match refetch(obj, blocked).await {
        Origin::Dropped => "origin forward_dropped".to_string(),
        Origin::Unknown(why) => format!("origin unknown_{why}"),
        Origin::Copy(activity) => {
            // The origin copy stands in for an author-signed delivery.
            let actor = activity.get("actor").and_then(Value::as_str).unwrap_or_default().to_string();
            match crate::inbox_route_shadow::predict_create(db, &activity, &actor).await {
                Some(r) => format!("origin {r}"),
                None => "origin unpredicted".to_string(),
            }
        }
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sample_edges() {
        assert!(!sampled(b"x", 0));
        assert!(sampled(b"x", 100));
        let hits = (0..2000).filter(|i| sampled(format!("body {i}").as_bytes(), 20)).count();
        assert!((300..500).contains(&hits), "about a fifth sampled, got {hits}");
        assert_eq!(sampled(b"same", 50), sampled(b"same", 50));
    }

    #[test]
    fn origin_doc_needs_an_object_with_a_type_id_or_actor() {
        assert_eq!(origin_doc(Some(br#"{"type":"Note","id":"https://a.test/n"}"#))["type"], "Note");
        assert_eq!(origin_doc(Some(br#"{"id":"https://a.test/n"}"#))["id"], "https://a.test/n");
        assert!(origin_doc(Some(br#"{"type":null,"content":"x"}"#)).is_null());
        assert!(origin_doc(Some(br#"["type"]"#)).is_null());
        assert!(origin_doc(Some(b"<html>")).is_null());
        assert!(origin_doc(None).is_null());
    }

    #[test]
    fn forwarded_url_is_the_object_on_the_actor_host() {
        let posted = json!({"type": "Create", "actor": "https://A.test/users/a", "object": {"id": "https://a.test/n/1#frag", "type": "Note"}});
        assert_eq!(
            crate::inbox_origin::forwarded_create_url(posted.as_object().unwrap()),
            Some(("https://a.test/n/1".to_string(), "a.test".to_string()))
        );
        let elsewhere = json!({"type": "Create", "actor": "https://a.test/users/a", "object": "https://b.test/n/1"});
        assert_eq!(crate::inbox_origin::forwarded_create_url(elsewhere.as_object().unwrap()), None);
    }
}
