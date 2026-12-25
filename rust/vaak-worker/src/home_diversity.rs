//! Home build only. These keys live in worker memory, never in Redis or the API.
//! See docs/12.25-recommendation-diversity.md for window and fallback semantics.
use serde_json::Value;
use std::collections::{HashMap, VecDeque};

const WINDOW: usize = 20;
const LIMITS: [usize; 3] = [2, 4, 4]; // author, Fediverse host, first hashtag
const MAX_RUN: usize = 2;

#[derive(Clone, Debug, Default)]
pub(crate) struct Keys([String; 3]);

impl Keys {
    pub(crate) fn new(author: &str, text: &str) -> Self {
        let author = author.trim().trim_end_matches('/');
        // A Bluesky DID identifies an author, not a shared bsky.app host.
        let host = reqwest::Url::parse(author)
            .ok()
            .and_then(|url| url.host_str().map(str::to_ascii_lowercase))
            .unwrap_or_default();
        let tag = crate::hashtags::extract(text)
            .into_iter()
            .next()
            .unwrap_or_default();
        Self([author.to_owned(), host, tag])
    }
}

// Only recommendation IDs enter this map: numeric event IDs and AT URIs.
pub(crate) type Candidates = HashMap<String, Keys>;

/// Keep placement timestamps and organic order intact for fan-out and paging.
/// The last 19 accepted suggestions plus the candidate form the rolling window.
pub(crate) fn apply(ranked: &mut Vec<Value>, candidates: &Candidates) -> usize {
    if candidates.is_empty() {
        return 0;
    }
    let mixed = ranked.iter().any(|row| row["s"] != "recommendation");
    let mut recent: VecDeque<&Keys> = VecDeque::with_capacity(WINDOW);
    let mut run = 0;
    let before = ranked.len();
    let empty = Keys::default();
    ranked.retain(|row| {
        if row["s"] != "recommendation" {
            run = 0;
            return true;
        }
        if mixed && run >= MAX_RUN {
            return false;
        }
        let keys = row["id"]
            .as_str()
            .and_then(|id| candidates.get(id))
            .unwrap_or(&empty);
        for (i, key) in keys.0.iter().enumerate() {
            if !key.is_empty()
                && recent.iter().filter(|prev| prev.0[i] == *key).count() >= LIMITS[i]
            {
                return false;
            }
        }
        run += 1;
        recent.push_back(keys);
        if recent.len() == WINDOW {
            recent.pop_front();
        }
        true
    });
    before - ranked.len()
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn matches_php_ranked_home_windows() {
        let cases: Vec<Value> = serde_json::from_str(include_str!(
            "../../../api/fixtures/recommendations/diversity.json"
        ))
        .unwrap();
        for case in cases {
            let mut ranked = Vec::new();
            let mut candidates = Candidates::new();
            let mut expected = Vec::new();
            for (i, author) in case["authors"].as_array().unwrap().iter().enumerate() {
                let actor = author.as_str().unwrap();
                let id = if actor.starts_with("did:") {
                    format!("at://{actor}/app.bsky.feed.post/{i}")
                } else {
                    (i + 1).to_string()
                };
                let entry = if actor == "follow" {
                    json!({"id": id, "s": "following", "k":"event"})
                } else {
                    let text = case["texts"][i].as_str().unwrap_or("");
                    candidates.insert(id.clone(), Keys::new(actor, text));
                    if actor.starts_with("did:") {
                        crate::home_discovery::ranked_bsky(&id, "", 100, true)
                    } else {
                        json!({"id": id, "s":"recommendation", "k":"event"})
                    }
                };
                if !case["skip"].as_array().unwrap().contains(&json!(i)) {
                    expected.push(entry.clone());
                }
                ranked.push(entry);
            }
            let skipped = apply(&mut ranked, &candidates);
            assert_eq!(skipped, case["skip"].as_array().unwrap().len());
            assert_eq!(ranked, expected, "{}", case["name"]);
        }
    }
}
