//! A record key locates candidates in the expression index. Only the complete
//! repository URI, or a unique cached handle plus key, identifies a post.
use std::collections::HashMap;

const COLLECTION: &str = "/app.bsky.feed.post/";

pub(crate) fn parts(raw: &str) -> Option<(String, String)> {
    let raw = raw.trim().split(['?', '#']).next()?.trim_end_matches('/');
    let raw = raw.strip_prefix("https://bsky.brid.gy/r/").unwrap_or(raw);
    let raw = raw
        .strip_prefix("https://bsky.brid.gy/convert/ap/")
        .unwrap_or(raw);
    let (actor, key) = if let Some(at) = raw.strip_prefix("at://") {
        at.split_once(COLLECTION)?
    } else {
        raw.strip_prefix("https://bsky.app/profile/")?
            .split_once("/post/")?
    };
    let actor = crate::hidden::raw_percent_decode(actor);
    let key = crate::hidden::raw_percent_decode(key);
    if actor.is_empty()
        || key.is_empty()
        || key.len() > 512
        || matches!(key.as_str(), "." | "..")
        || !key
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b"._~:-".contains(&b))
    {
        return None;
    }
    let actor = if actor.starts_with("did:") {
        if actor.len() <= 4
            || actor.contains(['/', '?', '#'])
            || actor.chars().any(char::is_whitespace)
        {
            return None;
        }
        actor
    } else {
        if !actor
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b"._-".contains(&b))
        {
            return None;
        }
        actor.to_ascii_lowercase()
    };
    Some((actor, key))
}

fn profile_refs(handle: &str, did: &str) -> [String; 4] {
    [
        handle.to_owned(),
        format!("https://bsky.app/profile/{handle}"),
        did.to_owned(),
        format!("https://bsky.app/profile/{did}"),
    ]
}

#[derive(Default)]
pub(crate) struct Owners(HashMap<(String, String), Option<String>>);

impl Owners {
    pub(crate) fn observe(&mut self, uri: &str, handle: &str) {
        if handle.is_empty() || !uri.starts_with("at://did:") {
            return;
        }
        let Some((did, key)) = parts(uri) else { return };
        if uri != format!("at://{did}{COLLECTION}{key}") {
            return;
        }
        // A handle may have changed hands. A second DID makes the alias
        // unusable, even when only one candidate has facets or a local twin.
        self.0
            .entry((handle.to_ascii_lowercase(), key))
            .and_modify(|old| {
                if old.as_deref() != Some(uri) {
                    *old = None;
                }
            })
            .or_insert_with(|| Some(uri.to_owned()));
    }

    /// Historical post metadata is not a lease on a handle. Check both
    /// directions using one primary-key batch for the requested page only.
    /// An unreadable profile cache disables aliases, never explicit DIDs.
    pub(crate) async fn confirm(&mut self, db: &tokio_postgres::Client) {
        let mut refs = Vec::new();
        for ((handle, _), uri) in &self.0 {
            if let Some((did, _)) = uri.as_deref().and_then(parts) {
                refs.extend(profile_refs(handle, &did));
            }
        }
        if refs.is_empty() {
            return;
        }
        refs.sort();
        refs.dedup();
        let Ok(rows) = db
            .query(
                "SELECT actor_ref, COALESCE(did,''), profile_json, updated_at
             FROM bsky_actor_profiles WHERE actor_ref = ANY($1)",
                &[&refs],
            )
            .await
        else {
            self.0.clear();
            return;
        };
        let now = chrono::Utc::now().timestamp();
        let mut claims = HashMap::new();
        for row in rows {
            let stamp = chrono::DateTime::parse_from_rfc3339(row.get(3))
                .ok()
                .map(|d| d.timestamp());
            if stamp.is_some_and(|s| s < now - 86400) {
                continue;
            }
            let profile: serde_json::Value = serde_json::from_str(row.get(2)).unwrap_or_default();
            let did: String = row.get(1);
            let valid =
                stamp.is_some_and(|s| s <= now + 60) && profile["did"].as_str() == Some(&did);
            let handle = profile["handle"]
                .as_str()
                .unwrap_or_default()
                .to_ascii_lowercase();
            claims.insert(row.get::<_, String>(0), valid.then_some((did, handle)));
        }
        self.0.retain(|(handle, _), uri| {
            let Some((did, _)) = uri.as_deref().and_then(parts) else {
                return false;
            };
            let mut confirmed = false;
            for key in profile_refs(handle, &did) {
                match claims.get(&key) {
                    None => continue,
                    Some(Some((d, h))) if d == &did && h == handle => confirmed = true,
                    _ => return false,
                }
            }
            confirmed
        });
    }

    pub(crate) fn resolve(&self, url: &str) -> Option<String> {
        let (actor, key) = parts(url)?;
        if actor.starts_with("did:") {
            return Some(format!("at://{actor}{COLLECTION}{key}"));
        }
        self.0.get(&(actor, key))?.clone()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn ambiguous_handles_never_select_the_first_or_last_repository() {
        let alice = "at://did:plc:a/app.bsky.feed.post/a_b";
        let bob = "at://did:plc:b/app.bsky.feed.post/a_b";
        let web = "https://bsky.app/profile/Alice.test/post/a_b?ref=x";
        let mut owners = Owners::default();
        owners.observe(bob, "bob.test");
        assert_eq!(owners.resolve(web), None);
        owners.observe(alice, "alice.test");
        owners.observe(alice, "ALICE.test");
        assert_eq!(owners.resolve(web).as_deref(), Some(alice));
        owners.observe(bob, "Alice.test");
        owners.observe(alice, "alice.test");
        assert_eq!(owners.resolve(web), None);
        assert_eq!(
            owners
                .resolve("https://bsky.app/profile/did%3Aplc%3Aa/post/a_b")
                .as_deref(),
            Some(alice)
        );
        assert_eq!(owners.resolve(bob).as_deref(), Some(bob));
        assert_eq!(
            owners.resolve("https://bsky.app/profile/bob.test/post/a%2Fb"),
            None
        );
    }
}
